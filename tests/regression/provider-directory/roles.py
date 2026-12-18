"""Authenticated parity on an unmeasured, private copy only."""
import http.client
import json
from pathlib import Path
import re
import subprocess
import urllib.request

import collect
import isolate


def read(client, path, denied=False):
    isolate.identity(isolate.web_port)
    req = urllib.request.Request(collect.origin+path, headers={'X-Perf': client.env['PERF_KEY']})
    client.jar.add_cookie_header(req)
    conn = http.client.HTTPConnection('127.0.0.1', 57591, timeout=20)
    try:
        conn.request('GET', path, headers=dict(req.header_items()))
        response = conn.getresponse()
        body = response.read().decode()
        client.jar.extract_cookies(response, req)
        if denied:
            # PermissionFilter's navigation denial, distinct from the probe's bare 403.
            assert response.status in (302, 303) and response.getheader('Location') in ('/', collect.origin+'/')
        else:
            assert response.status == 200 and not response.getheader('Location')
        assert 'ForeignSentinel' not in body
        return body
    finally:
        conn.close()


def page(client, kind=''):
    stats, body = client.request('/providers/data', dict(draw=1, start=0, length=200, type=kind))
    assert stats['status'] == 200 and not stats['errors'] and 'ForeignSentinel' not in body
    data = json.loads(body, object_pairs_hook=collect.unique)
    assert data['recordsTotal'] == data['recordsFiltered'] == len(data['data'])
    return data['data']


def check(directory, env, operator):
    isolate.identity(isolate.db_port)
    result = subprocess.run(['php', Path(__file__).with_name('roles.php')], cwd=isolate.repo,
                            env=dict(env, PROVIDER_DB_PID=env['PERF_PID']), timeout=30, capture_output=True)
    assert result.returncode == 0 and result.stdout.strip() == b'OK'
    isolate.stop(isolate.web_port)
    isolate.launch(isolate.web_port, ['php','-d','opcache.enable_cli=0','-S','127.0.0.1:57591',
                   '-t','public',Path(__file__).resolve().with_name('router.php')], dict(env, PROVIDER_DB_PID=env['PERF_PID']))
    suppliers = page(operator, 'supplier')
    unknown, zero = suppliers[:2]
    assert unknown['outstanding'] is None and unknown['outstanding_label'] == 'Historical balance unavailable'
    assert type(zero['outstanding']) is int and zero['outstanding'] == 0 and zero['outstanding_label'] == '0.00'
    detail = '/inventory/suppliers/'+str(unknown['id'])
    statement = read(operator, detail)
    assert 'PERF0E0' in statement and unknown['outstanding_label'] in statement
    clinical = page(operator, 'clinical_provider')
    guest = clinical[-1]
    assert guest['name'] == 'Partner00098 Clinical' and guest['id'] == 0 and guest['activity_count'] == 2
    assert guest['outstanding'] is None and guest['outstanding_label'] == '20.00 ILS / 20.00 USD'
    assert guest['status'] == 'balance_due' and guest['link'] == collect.origin+'/finance/payouts'
    stats, body = operator.request('/providers/data', dict(draw=1, start=196, length=2))
    assert stats['status'] == 200 and not stats['errors']
    tail = json.loads(body, object_pairs_hook=collect.unique)
    assert tail['recordsFiltered'] == tail['recordsTotal'] == 199 and tail['data'] == [guest, suppliers[98]]
    sessions = set()
    for role in ('inventory','finance','profile'):
        client = collect.Client(directory, env)
        stats, login = client.request('/auth/login')
        assert stats['status'] == 200
        client.csrf = re.search(r'name="csrf_test_name"\s+value="([^"]+)"', login)[1]
        stats, _ = client.request('/auth/login', dict(identity=f'perf_{role}@example.test', password=env['PERF_PASSWORD']))
        assert stats['status'] in (302,303)
        session, = [c.value for c in client.jar if c.name == 'ci_session_saas']
        assert session and session not in sessions
        sessions.add(session)
        inventory = role == 'inventory'
        rows = page(client)
        assert len(rows) == (100 if inventory else 99)
        assert page(client, 'supplier') == (rows if inventory else [])
        assert page(client, 'clinical_provider') == ([] if inventory else rows)
        stats = json.loads(read(client, '/providers/stats'), object_pairs_hook=collect.unique)
        assert stats['total_combined'] == len(rows)
        assert stats['total_suppliers'] == stats['active_suppliers'] == (100 if inventory else 0)
        assert stats['total_providers'] == (0 if inventory else 99)
        if inventory:
            assert stats['outstanding_balance'] == 0 and stats['outstanding_label'] == '' and stats['currency_buckets'] == []
            for row, source in zip(rows, suppliers, strict=True):
                assert row['type'] == 'supplier' and row['id'] == source['id'] and row['name'] == source['name']
                assert row['outstanding'] is None and row['outstanding_label'] == '—' and row['activity_count'] == 0
            body = read(client, detail)
            assert unknown['name'] in body and 'PERF0E0' not in body and 'supplier-expenses' not in body
            read(client, '/finance/payouts', denied=True)
        else:
            assert rows[1:] == clinical[1:] and set(stats['currency_buckets']) == {'ILS','USD'}
            assert stats['outstanding_balance'] is None and stats['outstanding_label'] == '1,980.00 ILS / 20.00 USD'
            read(client, detail, denied=True)
            staff = rows[0]
            path = '/users/'+str(staff['id'])
            assert clinical[0]['show_link'] is False and clinical[0]['link'] is None
            expected = dict(clinical[0], show_link=True, link=collect.origin+path) if role == 'profile' else clinical[0]
            assert staff == expected
            body = read(client, path, denied=role == 'finance')
            if role == 'profile':
                assert 'Partner00000' in body
            shell = read(client, '/finance/payouts')
            config = json.loads(re.search(r'id="money-workspace-config">([^<]+)</script>', shell)[1],
                                object_pairs_hook=collect.unique)
            assert config['mode'] == 'payouts' and config['dataUrl'] == collect.origin+'/finance/payouts/data'
        assert page(client) == rows
