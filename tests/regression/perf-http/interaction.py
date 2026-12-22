"""Browser + private PHP + MariaDB. --smoke validates the harness, --paired compares PR32 and the current working files, --everyday samples both against PR33."""
import collections
import hashlib
import json
import math
import os
from pathlib import Path
import platform
import re
import shutil
import signal
import statistics
import subprocess
import sys
import tempfile
import time

import collect
import isolate as host
import paired

here, root = host.here, host.repo
baseline = 'a58e321e0d5a011902374950da8d48db789fcd24'
sys.path.insert(0, str(here.parent/'provider-live'))
import run as browser_guard

tasks = {f'{screen}-{mode}' for screen in ('dashboard','registry','timeline','statement','examination')
         for mode in ('first','repeat')} | {'registry-search','picker-open','picker-search'}


def source():
    # Include untracked application files and harness overlays. HEAD alone cannot identify this candidate.
    inputs = ('app','system','public/assets','scripts','composer.json','composer.lock','spark')
    paths = [root/os.fsdecode(p) for p in paired.git('ls-files','-z','--cached','--others','--exclude-standard',
                                                   '--',*inputs).split(b'\0') if p]
    harness = [here/f for f in ('interaction.py','interaction.cjs','router.php','fixture.php','collect.py',
                                'isolate.py','paired.py','mixed.php','mixed.py','history.py','history.php')]
    harness.extend(here.parent/'provider-live'/f for f in ('check.php','run.py'))

    def fingerprint(files):
        digest = hashlib.sha256()
        for file in sorted(files):
            host.checkpoint()
            assert file.is_file() and not file.is_symlink()
            digest.update(os.fsencode(file.relative_to(root)) + b'\0')
            with file.open('rb') as stream:
                digest.update(hashlib.file_digest(stream,'sha256').digest())
        return digest.hexdigest()

    return dict(base_commit=paired.git('rev-parse','HEAD').decode().strip(),
                base_tree=paired.git('rev-parse','HEAD^{tree}').decode().strip(),
                modified=bool(paired.git('--no-optional-locks','status','--porcelain','--',*inputs)),
                working_sha256=fingerprint(paths), harness_sha256=fingerprint(harness),
                vendor_sha256=host.fingerprint(root/'vendor'))


def prepare(old, candidate):
    # paired.prepare() requires a clean HEAD. Keep its archive/blob checks and shared vendor bytes.
    old.mkdir()
    archive = paired.git('archive',baseline,'--',*paired.inputs)
    subprocess.run(['tar','-xf','-'], input=archive, check=True, cwd=old)
    paired.verify(old, baseline)
    shutil.copytree(root/'vendor', old/'vendor')
    assert host.fingerprint(old/'vendor') == candidate['vendor_sha256']
    for name in ('router.php','fixture.php'):
        shutil.copyfile(here/name,old/'tests/regression/perf-http'/name)
    for name in ('tests/regression/provider-live/check.php','tests/regression/perf-http/mixed.php'):
        assert (root/name).read_bytes() == (old/name).read_bytes()
    return dict(commit=baseline, tree=paired.git('rev-parse',baseline+'^{tree}').decode().strip(),
                harness_sha256=candidate['harness_sha256'], vendor_sha256=candidate['vendor_sha256'])


def browser_capacity():
    # A neighbouring run can briefly occupy the browser reserve between blocks.
    # Wait outside the measured interval and always require both capacity checks.
    deadline = time.monotonic() + 1800
    while True:
        host.checkpoint()
        try:
            browser_guard.capacity()
            return
        except RuntimeError as error:
            if str(error) not in ('Insufficient observed process headroom',
                                  'Insufficient additional Chromium headroom') or time.monotonic() >= deadline:
                raise
        time.sleep(5)


def browser(work, options):
    browser_capacity()
    host.identity(host.db_port)
    host.identity(host.web_port)
    assert not browser_guard.adopted()
    env = {key:os.environ[key] for key in ('PATH','CHROMIUM','NODE_PATH')}
    env.update(HOME=str(work), TMPDIR=str(work))
    command = ['node','--v8-pool-size=1',here/'interaction.cjs']
    with subprocess.Popen(command, cwd=host.repo, env=env, start_new_session=True, text=True,
                          stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE) as proc:
        try:
            deadline = time.monotonic() + 300
            data = json.dumps(options)
            while True:
                host.checkpoint()
                remaining = deadline - time.monotonic()
                if remaining <= 0:
                    raise TimeoutError('Interaction browser')
                try:
                    stdout, stderr = proc.communicate(data, timeout=min(.5, remaining))
                    break
                except subprocess.TimeoutExpired:
                    data = None
            if proc.returncode:
                failure = re.search(r'^Interaction failed [a-z-]+ (?:en|ar) (?:1366|390) \w+$', stderr, re.M)
                raise RuntimeError(failure[0] if failure else 'Interaction browser failed')
        finally:
            # Stop the owned group before reaping the leader. Playwright can also detach Chromium
            # into its own session, so collect adopted descendants separately, excluding PHP and SQL.
            if proc.poll() is None:
                try:
                    os.killpg(proc.pid, signal.SIGTERM)
                    proc.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    os.killpg(proc.pid, signal.SIGKILL)
                    proc.wait(timeout=5)
                except ProcessLookupError:
                    proc.wait(timeout=5)
            browser_guard.drain()
    host.checkpoint()
    host.identity(host.web_port)
    host.identity(host.db_port)
    return [json.loads(line, object_pairs_hook=collect.unique) for line in stdout.splitlines()]


def observe(work, env, fixture, count, language, everyday=False):
    client = collect.Client(work, env)
    client.login()
    stats, _ = client.request('/language/switch/' + language)
    assert not stats['errors']
    stats, body = client.request('/patient/' + str(fixture['other']))
    assert stats['status'] == 404 and stats['queries'] > 0 and not stats['errors'] and 'ForeignSentinel' not in body
    options = dict(size=int(env['PERF_SIZE']), count=count, language=language, focus=fixture['focus'],
                   ids=paired.read(work/'interaction-ids'),
                   key=env['PERF_KEY'], cookies=[dict(name=c.name, value=c.value) for c in client.jar])
    trace = work/'interactions'
    assert not trace.exists()
    runtime, *groups = browser(work, dict(options, showCode=everyday or host.repo == root))
    assert runtime.keys() == {'node','chromium','playwright'}
    assert all(re.fullmatch(r'[0-9]+(?:\.[0-9]+)+[\w.+~-]*', v) for v in runtime.values())
    assert len(groups) == count * 2
    records = []
    for index, group in enumerate(groups):
        assert len(group) == len(tasks) and {row['name'] for row in group} == tasks
        for row in group:
            assert row.keys() == {'name','width','language','elapsed','calls','received','assets','blocked','overflow'}
            assert row['language'] == language and row['width'] == (1366,390)[index % 2]
            assert math.isfinite(row['elapsed']) and row['elapsed'] > 0
            assert all(type(row[k]) is int and row[k] >= 0 for k in ('received','assets','blocked','overflow'))
            assert row['received'] and row['calls']
            records.append(dict(repetition=index//2+1, **row))
    calls = collections.deque(map(json.loads, trace.read_text().splitlines()))
    for row in records:
        routes = row.pop('calls')
        row['requests'] = len(routes)
        samples = [calls.popleft() for _ in routes]
        assert sorted(routes) == sorted(url for url, _ in samples)
        assert all(not m['errors'] and type(m['queries']) is int and m['queries'] > 0 for _, m in samples)
        for key in ('queries', 'app_ms', 'db_ms'):
            assert all(math.isfinite(m[key]) and m[key] >= 0 for _, m in samples)
            row[key] = sum(m[key] for _, m in samples)
    assert not calls
    stats, body = client.request('/snapshot')
    assert stats['status'] == 200 and json.loads(body, object_pairs_hook=collect.unique) == fixture
    trace.unlink()
    return runtime, records


def preflight():
    # Same stopped donor and physical MariaDB compatibility check as the administrator runner.
    browser_capacity()
    donor = Path.home()/'.denta-dec12-perf-profile-cSjbt1dM'
    host.donor(donor)
    required = sum(p.stat().st_size for p in donor.rglob('*')) + 512*1024**2
    assert shutil.disk_usage(donor.parent).free > required
    expected = paired.read(here/'mixed-v1-baseline/100-verified.json')['donor']
    assert host.fingerprint(donor/'data') == expected
    base = Path(os.environ['MARIADB_BASE']).resolve(strict=True)
    version = (donor/'data/mariadb_upgrade_info').read_text().strip()
    binary = subprocess.check_output([base/'sbin/mariadbd','--no-defaults','--version'],
                                     env={'LD_LIBRARY_PATH':str(base/'lib/x86_64-linux-gnu')}, text=True, timeout=5)
    assert version == '11.8.6-MariaDB' and f' Ver {version}-' in binary
    return expected


def compare(smoke, old, candidate, everyday=False):
    sources = {'new':candidate}
    builds = {'new':root}
    if not smoke:
        label = 'pr33' if everyday else 'pr32'
        sources[label] = prepare(old, candidate)
        builds[label] = old
    donor = preflight()
    size = 100 if smoke or everyday else 10000
    results = []
    runtime = None
    with host.profile(size,'mixed-v1',start_web=False) as (work,env,digest):
        assert digest == donor
        env['PERF_INTERACTION'] = '1'
        host.web(env)
        init = collect.Client(work, env)
        init.setup()
        host.stop(host.web_port)
        try:
            for block in range(1 if smoke else 2 if everyday else 6):
                for build in list(builds)[::1 if block%2 else -1]:
                    paired.select(builds[build])
                    host.web(env)
                    for language in (['en','ar'] if block%2 else ['ar','en']):
                        print('Block',block,build,language, flush=True)
                        versions, rows = observe(work,env,init.fixture,1 if smoke else 3 if everyday else 5, language, everyday)
                        assert runtime is None or runtime == versions
                        runtime = versions
                        results.extend(dict(block=block,build=build,**row) for row in rows)
                    host.stop(host.web_port)
        finally:
            paired.select(root)
    host.checkpoint()
    assert not work.exists() and not host.children and not browser_guard.adopted()
    assert not host.listeners(host.db_port) and not host.listeners(host.web_port)
    runtime.update(python=platform.python_version(), system=platform.system(), machine=platform.machine(),
                   **init.fixture['identity'])
    return dict(mode='smoke' if smoke else 'everyday' if everyday else 'paired', workload='mixed-v1', size=size, donor=donor,
                builds=sources, runtime=runtime, samples=results)


def report(rows, smoke, everyday=False):
    groups = collections.defaultdict(list)
    for row in rows:
        groups[tuple(row[k] for k in ('name','language','width','build'))].append(row)
    assert len(groups) == 52 * (1 if smoke else 2)
    print('task,lang,width,build,n,p50_ms,p95_ms,php_ms,sql_ms,queries,body_bytes,asset_bytes,blocked,max_overflow')
    for key, group in sorted(groups.items()):
        assert len(group) == (1 if smoke else 6 if everyday else 30)
        times = sorted(r['elapsed'] for r in group)
        values = [statistics.median(r[f] for r in group)
                  for f in ('app_ms','db_ms','queries','received','assets','blocked')]
        print(*key,len(group),round(statistics.median(times),2),round(times[int(len(group)*.95)],2),
              *(round(v,2) for v in values),max(r['overflow'] for r in group),sep=',')


if __name__ == '__main__':
    assert __debug__ and sys.argv[1:] in (['--smoke'],['--paired'],['--everyday'])
    for sig in (signal.SIGINT,signal.SIGTERM,signal.SIGHUP):
        signal.signal(sig,host.cancel)
    smoke = sys.argv[1] == '--smoke'
    everyday = sys.argv[1] == '--everyday'
    if everyday:
        baseline = 'c2cd99065a58f6697001b4aace9f9a666c82e986'
    os.umask(0o077)
    browser_guard.subreaper()
    candidate = source()
    with tempfile.TemporaryDirectory(dir=Path.home(),prefix='studio-proof-') as tmp:
        evidence = compare(smoke,Path(tmp)/'reviewed',candidate,everyday)
    assert source() == candidate
    host.checkpoint()
    report(evidence['samples'], smoke, everyday)
    # Only the validated, deidentified measurements survive teardown. No routes, IDs, cookies or logs.
    out = Path(tempfile.mkdtemp(dir=Path.home(),prefix='studio-interaction-'))/'complete.json'
    assert not out.resolve().is_relative_to(root)
    digest = collect.write(out,evidence)
    print('Verified samples',out,'SHA256',digest)
