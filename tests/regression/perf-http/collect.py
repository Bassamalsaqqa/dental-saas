"""Serial loopback collector. No redirects, replay or external subrequests."""
import hashlib
import platform
import secrets
import subprocess
import http.client
import http.cookiejar
import json
import math
import os
import re
import signal
import socket
import statistics
import sys
import time
import urllib.parse
import urllib.request

import isolate as host
import mixed
import history

origin = 'http://127.0.0.1:57591'
fields = 'wall_ms ttfb_ms bytes app_ms guard_ms queries errors db_ms peak_bytes'.split()


def summarize(rows):
    good = [row for row in rows if row['ok']]
    result = dict(n=len(rows), failures=len(rows)-len(good))
    if good:
        for key in fields:
            values = sorted(row[key] for row in good)
            result[key] = [statistics.median(values), values[math.ceil(.95*len(values))-1], values[-1]]
    return result


def navigation(path, form, status, locations):
    if path in ('/language/switch/en', '/language/switch/ar') and form is None:
        assert status in (302,303) and locations in (['/settings'],[origin+'/settings'])
    elif path == '/auth/login' and form:
        assert status in (302,303) and locations in (['/dashboard'],[origin+'/dashboard'])
    elif path == '/inventory/usage' and status == 302 and form is None:
        assert locations in (['/inventory/usage-history'], [origin+'/inventory/usage-history'])
    else:
        assert not locations, (path.split('?')[0], status)


class Client:
    def __init__(self, directory, env):
        self.jar = http.cookiejar.CookieJar()
        self.env = env
        self.workload = env.get('PERF_WORKLOAD','legacy')
        self.sample = directory/'sample'

    def request(self, path, form=None):
        host.checkpoint()
        assert path.startswith('/') and not self.sample.exists()
        req = urllib.request.Request(origin+path, headers={'X-Perf': self.env['PERF_KEY']})
        self.jar.add_cookie_header(req)
        body = None
        if form is not None:
            if path != '/fixture':
                csrf = self.csrf
                form = dict(form, csrf_test_name=csrf)
            body = urllib.parse.urlencode(form).encode()
            req.add_header('Content-Type', 'application/x-www-form-urlencoded')
            req.add_header('Origin', origin)
            req.add_header('Referer', origin+path)
            if path == '/providers/data':
                req.add_header('X-Requested-With', 'XMLHttpRequest')
        timeout = 90 if path in ('/fixture','/snapshot') else 15
        if path == '/providers/data' and self.env.get('PERF_WORKLOAD') == 'mixed-v1':
            timeout = 180
        conn = http.client.HTTPConnection('127.0.0.1', 57591, timeout=timeout)
        try:
            start = time.perf_counter_ns()
            conn.request('GET' if body is None else 'POST', path, body, dict(req.header_items()))
            assert conn.sock.recv(1, socket.MSG_PEEK)
            first = time.perf_counter_ns()
            response = conn.getresponse()
            payload = response.read()
            end = time.perf_counter_ns()
            self.jar.extract_cookies(response, req)
            navigation(path, form, response.status, response.headers.get_all('Location', []))
        finally:
            conn.close()
        stats = dict(ttfb_ms=(first-start)/1e6, wall_ms=(end-start)/1e6, bytes=len(payload), status=response.status)
        if path not in ('/fixture','/snapshot'):
            metrics = json.loads(self.sample.read_text(), object_pairs_hook=unique)
            assert metrics.keys() == set(fields) - {'wall_ms','ttfb_ms','bytes'}
            stats.update(metrics)
            self.sample.unlink()
        return stats, payload.decode()

    def setup(self):
        stats, data = self.request('/fixture', {})
        assert stats['status'] == 200
        self.fixture = json.loads(data, object_pairs_hook=unique)
        validate_snapshot(self.fixture, int(self.env["PERF_SIZE"]), self.workload, private=True)
        if self.workload == history.version:
            keys = json.loads((self.sample.parent/'history').read_bytes(), object_pairs_hook=unique)
            self.events = history.oracle(int(self.env['PERF_SIZE']),keys)
        self.patient = '/patient/'+str(self.fixture['focus'])
        self.login()

    def login(self):
        stats, login = self.request("/auth/login")
        assert stats["status"] == 200
        self.csrf = re.search(r'name="csrf_test_name"\s+value="([^"]+)"', login)[1]
        stats, _ = self.request('/auth/login', dict(identity='perf_operator@example.test', password=self.env['PERF_PASSWORD']))
        assert stats['status'] in (302,303) and any(c.name == 'ci_session_saas' for c in self.jar)
        self.n = int(self.env['PERF_SIZE'])

    def mixed(self, start=0, length=100, kind='', search=''):
        form = dict(draw=1, start=start, length=length)
        if kind:
            form['type'] = kind
        if search:
            form['search[value]'] = search
        stats, body = self.request('/providers/data', form)
        row = dict(stats, ok=True)
        validate_row(row)
        assert 'ForeignSentinel' not in body
        mixed.verify(json.loads(body, object_pairs_hook=unique), self.directory, start, length, kind, search)
        return row

    def probe(self, route, offset=0, cursor=''):
        if route == 'mixed-v1':
            return self.mixed()
        if self.workload == history.version:
            route = route.removeprefix(history.version+'-')
        path = dict(patient=self.patient, timeline=self.patient+'?tab=timeline'+cursor,
                    providers='/providers', data='/providers/data')[route]
        form = dict(draw=1, length=100, start=offset) if route == 'data' else None
        stats, body = self.request(path, form)
        assert stats['status'] == 200 and stats['queries'] > 0 and stats['errors'] == 0, (route, stats)
        assert 'ForeignSentinel' not in body
        if self.workload == history.version:
            history.verify(self,origin,body)
        elif route == 'data':
            page = json.loads(body)
            assert page['draw'] == 1 and page['recordsTotal'] == page['recordsFiltered'] == self.n
            assert len(page['data']) == 100
            for i, row in enumerate(page['data'], offset):
                assert row['name'] == f'Partner{i:05d}' and row['type'] == 'supplier'
                assert row['outstanding'] == row['activity_count'] == 0 and row['status'] == 'active'
        elif route == 'providers':
            assert 'money-workspace' in body and 'studio-money.css' in body
            self.csrf = re.search(r'name="csrf-token" content="([^"]+)"', body)[1]
        else:
            assert 'Focus0' in body
            timeline = body.split('id="timeline-content"',1)[1].split('</ul>',1)[0]
            actual = list(map(int,re.findall(r'VisitPerf(\d+)', timeline)))
            limit = 100
            if self.env.get('PERF_WORKLOAD') == 'mixed-v1':
                assert route == 'patient' and offset == 0
                mixed.check_history(timeline)
                limit -= 2
            assert actual == list(range(offset,min(offset+limit,self.fixture['visits'])))
            match = re.search(r'history_before=([A-Za-z0-9_-]+)', timeline)
            assert bool(match) == (offset+limit < self.fixture['visits'])
            if match and route == 'timeline' and offset >= 0 and self.checking:
                self.probe(route, offset+100, '&history_before='+match[1])
        return dict(stats, ok=True)

    def check(self):
        self.checking = True

        def session():
            values = [c.value for c in self.jar if c.name == 'ci_session_saas']
            assert len(values) == 1 and values[0]
            return values[0]

        original = session()
        stats, body = self.request('/patient/'+str(self.fixture['other']))
        assert stats['status'] == 404 and 'ForeignSentinel' not in body
        assert stats['queries'] > 0 and stats['errors'] == 0
        assert session() == original
        self.probe('patient')
        if self.workload == history.version:
            assert session() == original
            history.check(self, origin)
            return
        assert session() == original
        if self.env.get('PERF_WORKLOAD') == 'mixed-v1':
            mixed.check(self, origin, unique)
            return
        for route in ('timeline','providers','data'):
            self.probe(route)
        self.probe('data',self.n-100)
        self.checking = False


sizes = {100: 24, 10000: 305}
routes = ('patient', 'timeline', 'providers', 'data')
modes = ('cold', 'warm')


def source():
    def git(*args):
        return subprocess.check_output(['git', *args], cwd=host.repo, text=True).strip()

    assert not git('status', '--porcelain', '--untracked-files=all', '--', 'app', 'public/assets', 'system', 'composer.lock',
                   'scripts', 'tests/regression/perf-http', 'tests/regression/provider-live/check.php')
    inputs = [host.here/name for name in ('collect.py','isolate.py','router.php','fixture.php','mixed.py','mixed.php','history.py','history.php')]
    inputs.append(host.here.parent/'provider-live/check.php')
    return dict(commit=git('rev-parse', 'HEAD'), tree=git('rev-parse', 'HEAD^{tree}'),
                harness=hashlib.sha256(b''.join(hashlib.sha256(p.read_bytes()).digest() for p in inputs)).hexdigest(),
                python=platform.python_version(), system=platform.system(), machine=platform.machine())


def write(path, value):
    temp = path.with_suffix('.tmp')
    raw = json.dumps(value, indent=2, allow_nan=False).encode()
    with temp.open('xb') as stream:
        stream.write(raw)
    if path.name in ('complete.json','summary.json') or path.name.endswith('-verified.json'):
        host.checkpoint()
    temp.replace(path)
    return hashlib.sha256(raw).hexdigest()


def unique(pairs):
    result = dict(pairs)
    assert len(result) == len(pairs)
    return result


def digest(value):
    assert re.fullmatch('[0-9a-f]{64}', value)


def validate_row(row):
    assert row.keys() == set(fields) | {'ok','status'} and row['ok'] is True
    assert type(row['status']) is int and row['status'] == 200
    for key in fields:
        value = row[key]
        if key.endswith('_ms'):
            assert type(value) in (float,int) and math.isfinite(value) and value >= 0
        else:
            assert type(value) is int and value >= 0
    assert row['queries'] and row['bytes'] and row['peak_bytes'] and not row['errors']
    assert row['ttfb_ms'] <= row['wall_ms']


def validate_snapshot(snapshot, n, workload="legacy", private=False):
    ids = {'focus','other'} if private or workload == "legacy" else set()
    assert snapshot.keys() == ids | {'visits','counts','hashes','identity'}
    for key in ids | {'visits'}:
        assert type(snapshot[key]) is int and snapshot[key] > 0
    if ids:
        assert snapshot['focus'] != snapshot['other']
    assert snapshot['visits'] == (n if workload == history.version else sizes[n])
    expected = dict(patients=[n,1], suppliers=[n,1], appointments=[snapshot['visits'],0],
                    finances=[0,0], provider_payouts=[0,0], finance_payments=[0,0], provider_payout_payments=[0,0])
    if workload == history.version:
        expected = history.counts(n)
    elif workload in (True,"mixed-v1"):
        expected.update(finances=[2*n,2], provider_payouts=[n,1], settings=[1,1], clinic_users=[2,0],
                        users=[1,0], activity_logs=[0,0], inventory=[0,0], inventory_supplier_links=[0,0])
    assert snapshot['counts'] == expected and snapshot['hashes'].keys() == expected.keys()
    for table in expected:
        assert all(type(v) is int for v in snapshot['counts'][table])
        pair = snapshot['hashes'][table]
        assert isinstance(pair,list) and len(pair) == 2
        for value in pair:
            digest(value)
    identity = snapshot['identity']
    assert identity.keys() == {'schema','indexes','migrations','php','database'}
    for key in ('schema','indexes','migrations'):
        digest(identity[key])
    for key in ('php','database'):
        version = identity[key]
        if key == 'database':
            version = version.removesuffix(' from Debian')
        assert re.fullmatch(r'[0-9]+(?:\.[0-9]+)+[\w.+~-]*', version)


def layout(workload):
    if workload == history.version:
        return history.profiles, history.routes
    if workload == 'mixed-v1':
        return sizes, ('mixed-v1',)
    assert workload == 'legacy'
    return sizes, routes


def accept(out, record, workload="legacy"):
    profiles, selected = layout(workload)
    cells = {f'{n}-{route}-{mode}.json' for n in profiles for route in selected for mode in modes}
    files = cells | {f'{n}-verified.json' for n in profiles}
    assert record.keys() == {'run','inventory'} and record['inventory'].keys() == files
    assert re.fullmatch('[0-9a-f]{32}',record['run'])
    assert all(p.is_file() and not p.is_symlink() for p in out.iterdir())
    assert {p.name for p in out.iterdir()} - {'complete.json','summary.json'} == files
    summary = {}
    common = None
    for name in sorted(files):
        raw = (out/name).read_bytes()
        assert hashlib.sha256(raw).hexdigest() == record['inventory'][name], name
        data = json.loads(raw, object_pairs_hook=unique)
        assert data['run'] == record['run'] and data['file'] == name
        if name in cells:
            assert data.keys() == {'run','file','rows'}
            assert isinstance(data['rows'],list) and len(data['rows']) == 30
            for row in data['rows']:
                validate_row(row)
            summary[name[:-5]] = summarize(data['rows'])
        else:
            assert data.keys() == {'run','file','before','after','donor','source'}
            for phase in ('before','after'):
                validate_snapshot(data[phase], int(name.split('-')[0]), workload)
            assert data['before'] == data['after']
            digest(data['donor'])
            src = data['source']
            assert src.keys() == {'commit','tree','harness','system','machine','python'}
            digest(src['harness'])
            for key in ('commit','tree'):
                assert re.fullmatch('[0-9a-f]{40}',src[key])
            for key in ('system','machine','python'):
                assert re.fullmatch(r'[\w.-]+',src[key])
            provenance = (src,data['donor'],data['before']['identity'])
            assert common is None or provenance == common
            common = provenance
    return summary


def run(out, workload="legacy"):
    run_id = secrets.token_hex(16)
    candidate = source()
    inventory = {}

    def save(name, **data):
        path = out/name
        inventory[name] = write(path, dict(run=run_id,file=name,**data))

    profiles, selected = layout(workload)
    for n in profiles:
        with (host.profile(n,workload) if workload != 'legacy' else host.profile(n)) as (directory, env, donor):
            client = Client(directory, env)
            client.setup()
            client.check()
            for route in selected:
                for mode in modes:
                    rows = []
                    name = f'{n}-{route}-{mode}.json'
                    if mode == 'warm':
                        client.probe(route)
                    for _ in range(30):
                        if mode == 'cold':
                            host.stop(host.web_port)
                            host.web(env)
                        try:
                            row = client.probe(route)
                            validate_row(row)
                            rows.append(row)
                        except Exception as error:
                            rows.append(dict(ok=False,error=type(error).__name__))
                            raise
                        finally:
                            save(name,rows=rows)
            stats, body = client.request('/snapshot')
            assert stats['status'] == 200
            after = json.loads(body, object_pairs_hook=unique)
            assert after == client.fixture
        host.checkpoint()
        assert source() == candidate
        if workload != 'legacy':
            for key in ('focus','other'):
                del client.fixture[key], after[key]
        save(f'{n}-verified.json',before=client.fixture,after=after,donor=donor,source=candidate)
    record = dict(run=run_id,inventory=inventory)
    summary = accept(out,record,workload)
    host.checkpoint()
    write(out/'summary.json',summary)
    host.checkpoint()
    write(out/'complete.json',record)


def report(out, workload="legacy"):
    record = json.loads((out/'complete.json').read_bytes(), object_pairs_hook=unique)
    summary = accept(out,record,workload)
    host.checkpoint()
    write(out/'summary.json',summary)


def main(args):
    workload = 'legacy'
    if args[:1] in (['--mixed-v1'],['--history-v1']):
        workload = args[0][2:]
        args = args[1:]
    if len(args) not in (1,2) or not args[0] or args[0].startswith('-') or args[1:] not in ([],['--summary']):
        raise SystemExit('usage: collect.py [--mixed-v1|--history-v1] NEW_DIRECTORY | EXISTING_DIRECTORY --summary')
    target = host.Path(args[0])
    if len(args) == 2:
        report(target,workload)
    else:
        target.mkdir()
        run(target,workload)


if __name__ == '__main__':
    os.umask(0o077)
    for sig in (signal.SIGINT,signal.SIGTERM,signal.SIGHUP):
        signal.signal(sig,host.cancel)
    main(sys.argv[1:])
