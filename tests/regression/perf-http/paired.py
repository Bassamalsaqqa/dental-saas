"""Matched, warm history-v1 only. Each consecutive triple is one block half."""
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import signal
import subprocess
import sys
import tempfile

import collect
import history
import isolate as host

pins = ('da549587e98955840865391024e08d14261297d0', '30d2e422e76c2ed695eb349c6b0c13980ef8c033')
root, here = host.repo, host.here
reference = json.loads((here/'history-v1-hydration/24-verified.json').read_bytes())


def git(*args):
    return subprocess.check_output(['git', *args], cwd=root)


def verify(path, pin):
    for item in git('ls-tree', '-rz', pin, '--', *inputs).split(b'\0')[:-1]:
        meta, name = item.split(b'\t', 1)
        file = path/name.decode()
        assert not file.is_symlink()
        raw = file.read_bytes()
        assert hashlib.sha1(b'blob %d\0' % len(raw)+raw).hexdigest() == meta.split()[2].decode()


inputs = ('app', 'system', 'tests', 'scripts', 'public', 'writable', 'composer.lock', 'composer.json', 'spark')


def prepare(path, pin):
    path.mkdir()
    archive = git('archive', pin, '--', *inputs)
    subprocess.run(['tar','-xf','-'], input=archive, check=True, cwd=path)
    verify(path, pin)
    shutil.copytree(root/'vendor', path/'vendor')
    assert host.fingerprint(path/'vendor') == host.fingerprint(root/'vendor')
    return dict(collect.source(), commit=pin, tree=git('rev-parse',pin+'^{tree}').decode().strip())


def select(path):
    host.repo, host.here = path, path/'tests/regression/perf-http'


def read(path):
    return json.loads(path.read_bytes(), object_pairs_hook=collect.unique)


def run(out, scratch):
    assert git('rev-parse',pins[1]+'^').decode().strip() == pins[0]
    initial = collect.source()
    assert initial['harness'] == reference['source']['harness']
    roots = [scratch/key for key in 'AB']
    sources = [prepare(path, pin) for path, pin in zip(roots, pins)]
    for pin in pins:
        assert not git('diff','--name-only',pin,'HEAD','--','tests/regression/provider-live/check.php',
                       *['tests/regression/perf-http/'+f for f in
                         'collect.py isolate.py router.php fixture.php mixed.py mixed.php history.py history.php'.split()])
    records = [dict(run=secrets.token_hex(16),inventory={}) for _ in pins]
    dirs = [out/key for key in 'AB']
    for folder in dirs:
        folder.mkdir()

    def save(i, name, **data):
        record = records[i]
        record['inventory'][name] = collect.write(dirs[i]/name, dict(run=record['run'],file=name,**data))

    for n in history.profiles:
        select(roots[0])
        with host.profile(n, history.version) as (directory, env, donor):
            assert donor == reference['donor']
            client = collect.Client(directory, env)
            client.setup()
            assert client.fixture['identity'] == reference['before']['identity']
            client.check()
            host.stop(host.web_port)
            select(roots[1])
            host.web(env)
            client.check()
            host.stop(host.web_port)
            rows = {}
            for block in range(10):
                for i in ((0,1) if block % 2 == 0 else (1,0)):
                    select(roots[i])
                    host.web(env)
                    for route in history.routes:
                        collect.validate_row(client.probe(route))
                    for _ in range(3):
                        for route in history.routes:
                            cell = rows.setdefault((i,route),[])
                            try:
                                row = client.probe(route)
                                collect.validate_row(row)
                                cell.append(row)
                            except Exception:
                                cell.append(dict(ok=False))
                                raise
                            finally:
                                save(i, f'{n}-{route}-warm.json', rows=cell)
                    host.identity(host.web_port)
                    host.stop(host.web_port)
            host.web(env)
            stats, body = client.request('/snapshot')
            after = json.loads(body, object_pairs_hook=collect.unique)
            assert stats['status'] == 200 and after == client.fixture
        assert not directory.exists() and not host.listeners(3307) and not host.listeners(57591)
        select(root)
        assert collect.source() == initial
        for key in ('focus','other'):
            del client.fixture[key], after[key]
        for i, pin in enumerate(pins):
            verify(roots[i], pin)
            save(i,f'{n}-verified.json',before=client.fixture,after=after,donor=donor,source=sources[i])
    return records


def report(out, records):
    collect.modes = ('warm',)
    for key, record in zip('AB', records, strict=True):
        folder = out/key
        summary = collect.accept(folder,record,history.version)
        collect.write(folder/'summary.json',summary)
    differences = {}
    for n in history.profiles:
        a,b = [read(out/k/f'{n}-verified.json') for k in 'AB']
        assert a['before'] == b['before'] and a['donor'] == b['donor'] == reference['donor']
        for data,pin in zip((a,b),pins):
            assert data['source'] == dict(reference['source'],commit=pin,tree=git('rev-parse',pin+'^{tree}').decode().strip())
            assert data['before']['identity'] == reference['before']['identity']
        for route in history.routes:
            name = f'{n}-{route}-warm'
            left,right = [read(out/k/(name+'.json'))['rows'] for k in 'AB']
            delta = [dict(ok=True, **{f:y[f]-x[f] for f in collect.fields}) for x,y in zip(left,right)]
            differences[name] = collect.summarize(delta)
    collect.write(out/'differences.json',differences)


if __name__ == '__main__':
    os.umask(0o077)
    for sig in (signal.SIGINT,signal.SIGTERM,signal.SIGHUP):
        signal.signal(sig,host.cancel)
    out = Path(sys.argv[1]).resolve()
    if sys.argv[2:] == ['--summary']:
        pair = read(out/'complete.json')
        assert pair == {k:read(out/k/'complete.json') for k in 'AB'}
        report(out,list(pair[k] for k in 'AB'))
    else:
        assert len(sys.argv) == 2
        out.mkdir()
        with tempfile.TemporaryDirectory(dir=Path.home(),prefix='paired-') as tmp:
            records = run(out,Path(tmp))
        report(out,records)
        for k,record in zip('AB',records):
            collect.write(out/k/'complete.json',record)
        collect.write(out/'complete.json',dict(zip('AB',records)))
