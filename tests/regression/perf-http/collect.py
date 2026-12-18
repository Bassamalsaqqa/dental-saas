"""Serial loopback collector. No redirects, replay or external subrequests."""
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


class Client:
    def __init__(self, directory, env):
        self.jar = http.cookiejar.CookieJar()
        self.env = env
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
        conn = http.client.HTTPConnection('127.0.0.1', 57591, timeout=15)
        try:
            start = time.perf_counter_ns()
            conn.request('GET' if body is None else 'POST', path, body, dict(req.header_items()))
            assert conn.sock.recv(1, socket.MSG_PEEK)
            first = time.perf_counter_ns()
            response = conn.getresponse()
            payload = response.read()
            end = time.perf_counter_ns()
            self.jar.extract_cookies(response, req)
            if path == '/auth/login' and form:
                assert response.getheader('Location','').endswith('/dashboard')
        finally:
            conn.close()
        stats = dict(ttfb_ms=(first-start)/1e6, wall_ms=(end-start)/1e6, bytes=len(payload), status=response.status)
        if path not in ('/fixture','/snapshot'):
            stats.update(json.loads(self.sample.read_text()))
            self.sample.unlink()
        return stats, payload.decode()

    def setup(self):
        stats, data = self.request('/fixture', {})
        assert stats['status'] == 200
        self.fixture = json.loads(data)
        self.patient = '/patient/'+str(self.fixture['focus'])
        stats, login = self.request("/auth/login")
        assert stats["status"] == 200
        self.csrf = re.search(r'name="csrf_test_name"\s+value="([^"]+)"', login)[1]
        stats, _ = self.request('/auth/login', dict(identity='perf_operator@example.test', password=self.env['PERF_PASSWORD']))
        assert stats['status'] in (302,303) and any(c.name == 'ci_session_saas' for c in self.jar)
        self.n = int(self.env['PERF_SIZE'])

    def probe(self, route, offset=0, cursor=''):
        path = dict(patient=self.patient, timeline=self.patient+'?tab=timeline'+cursor,
                    providers='/providers', data='/providers/data')[route]
        form = dict(draw=1, length=100, start=offset) if route == 'data' else None
        stats, body = self.request(path, form)
        assert stats['status'] == 200 and stats['queries'] > 0 and stats['errors'] == 0, (route, stats)
        assert 'ForeignSentinel' not in body
        if route == 'data':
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
            assert actual == list(range(offset,min(offset+100,self.fixture['visits'])))
            match = re.search(r'history_before=([A-Za-z0-9_-]+)', timeline)
            assert bool(match) == (offset+100 < self.fixture['visits'])
            if match and route == 'timeline' and offset >= 0 and self.checking:
                self.probe(route, offset+100, '&history_before='+match[1])
        return dict(stats, ok=True)

    def check(self):
        self.checking = True
        stats, body = self.request('/patient/'+str(self.fixture['other']))
        assert stats['status'] in (302,303,403,404) and 'ForeignSentinel' not in body
        for route in ('patient','timeline','providers','data'):
            self.probe(route)
        self.probe('data',self.n-100)
        self.checking = False


def run(out):
    for n in (100,10000):
        with host.profile(n) as (directory, env):
            client = Client(directory, env)
            client.setup()
            client.check()
            print(n, 'correctness passed', flush=True)
            for route in ('patient','timeline','providers','data'):
                for mode in ('cold','warm'):
                    rows = []
                    if mode == 'warm':
                        client.probe(route)
                    for _ in range(30):
                        if mode == 'cold':
                            host.stop(host.web_port)
                            host.web(env)
                        try:
                            rows.append(client.probe(route))
                        except Exception:
                            rows.append(dict(ok=False))
                            raise
                        finally:
                            with (out/f'{n}-{route}-{mode}.json').open('w') as file:
                                json.dump(rows,file,indent=1)
                    print(n, route, mode, summarize(rows)['wall_ms'], flush=True)
            assert json.loads(client.request('/snapshot')[1]) == client.fixture
            (out/f'{n}-verified.json').write_text(json.dumps(dict(hashes=client.fixture['hashes'],
                patients=n, suppliers=n, visits=client.fixture['visits']), indent=2))


def report(out):
    cells = {p.stem:summarize(json.loads(p.read_text())) for p in sorted(out.glob('*-*-*.json'))}
    (out/'summary.json').write_text(json.dumps(cells,indent=2))


if __name__ == '__main__':
    os.umask(0o077)
    for sig in (signal.SIGINT,signal.SIGTERM,signal.SIGHUP):
        signal.signal(sig,host.cancel)
    target = host.Path(sys.argv[1])
    if len(sys.argv) == 3 and sys.argv[2] == '--summary':
        report(target)
    else:
        target.mkdir()
        try:
            run(target)
        finally:
            report(target)
