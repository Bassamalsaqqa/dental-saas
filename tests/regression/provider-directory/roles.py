"""Authenticated parity on an unmeasured, private copy only."""
import http.client
import json
from pathlib import Path
import re
import subprocess
import urllib.parse
import urllib.request

import collect
import isolate


def read(client, path, denied=False, form=None, status=200):
    isolate.identity(isolate.web_port)
    req = urllib.request.Request(collect.origin+path, headers={'X-Perf': client.env['PERF_KEY']})
    client.jar.add_cookie_header(req)
    conn = http.client.HTTPConnection('127.0.0.1', 57591, timeout=20)
    try:
        if form is None:
            conn.request('GET', path, headers=dict(req.header_items()))
        else:
            assert path == '/finance/payouts/data'
            headers = dict(req.header_items())
            headers.update({'X-Requested-With':'XMLHttpRequest','Content-Type':'application/x-www-form-urlencoded',
                            'Origin':collect.origin,'Referer':collect.origin+'/finance/payouts'})
            conn.request('POST',path,urllib.parse.urlencode(dict(form,csrf_test_name=client.csrf)),headers)
        response = conn.getresponse()
        body = response.read().decode()
        client.jar.extract_cookies(response, req)
        if denied:
            # PermissionFilter's navigation denial, distinct from the probe's bare 403.
            assert response.status in (302, 303) and response.getheader('Location') in ('/', collect.origin+'/')
        else:
            assert response.status == status and not response.getheader('Location'), response.status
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


def payout(client, scope, term='', denied=False):
    form = {'scope':scope,'draw':7,'start':0,'length':200,'search[value]':term}
    body = read(client,'/finance/payouts/data',form=form,status=403 if denied else 200)
    data = json.loads(body,object_pairs_hook=collect.unique)
    if 'csrf_token' in data:
        client.csrf = data.pop('csrf_token')
    if denied:
        assert 'data' not in data
        return data
    assert data['draw'] == 7 and data['recordsTotal'] == 100
    assert data['recordsFiltered'] == len(data['data'])
    return data['data']


def identities(client, role, rows, clinical, scope):
    assert scope and payout(client,scope+'x',denied=True) == {'success':False}
    allocations = payout(client,scope)
    assert len(allocations) == len({r['id'] for r in allocations}) == 100
    assert all(re.fullmatch('[a-f0-9]{64}', r['allocation_reference']) for r in allocations)
    assert len({r['allocation_reference'] for r in allocations}) == len(allocations)
    assert [r['id'] for r in allocations] == sorted((r['id'] for r in allocations),reverse=True)
    by_invoice = {r['transaction_id']:r for r in allocations}
    assert set(by_invoice) == {f'PERF0I{i}' for i in range(100)}
    assert sorted(r['currency'] for r in payout(client,scope,'Partner00098 Clinical')) == ['ILS','USD']
    assert len({row['id'] for row in rows[:4]}) == 4
    for i,token in enumerate(('Alpha','Bravo','Charlie','Delta')):
        local = i < 2
        row = rows[i]
        assert row['id'] > 0
        path = '/users/'+str(row['id'])
        profile = local and role == 'profile'
        assert row == dict(clinical[i],show_link=profile,link=collect.origin+path if profile else None)
        body = read(client,path,denied=role=='finance',status=200 if local else 404)
        if profile:
            assert 'Current'+token in body
        expected = f'Partner{i:05d} '+('Current' if local else 'Snapshot')+token
        assert row['name'] == expected and row['contact'] == (f'5558810{i}' if local else '')
        assert row['outstanding_label'] == '20.00 ILS' and row['activity_count'] == 1
        allocation = by_invoice[f'PERF0I{i}']
        assert allocation['provider_name'] == expected and allocation['provider_type'] == 'user'
        assert allocation['provider_balance_due'] == 20 and allocation['currency'] == 'ILS'
        assert allocation['created_at'] == row['last_activity'] == '2026-10-25 11:00:00'
        for term in ('Current'+token, 'Snapshot'+token, 'contact'+token, f'5558810{i}'):
            snapshot = term.startswith('Snapshot')
            form = {'type':'clinical_provider','draw':1,'start':0,'length':200,'search[value]':term}
            stats,raw = client.request('/providers/data',form)
            assert stats['status'] == 200 and not stats['errors']
            result = json.loads(raw,object_pairs_hook=collect.unique)
            assert result['recordsTotal'] == 99 and result['recordsFiltered'] == int(local or snapshot)
            assert result['data'] == ([row] if local or snapshot else [])
            # The payout table searches names and snapshots only.
            match = snapshot or (local and term.startswith('Current'))
            assert payout(client,scope,term) == ([allocation] if match else [])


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
            assert payout(client,'invalid',denied=True)['error']['code'] == 'forbidden'
        else:
            assert rows[4:] == clinical[4:] and set(stats['currency_buckets']) == {'ILS','USD'}
            assert stats['outstanding_balance'] is None and stats['outstanding_label'] == '1,980.00 ILS / 20.00 USD'
            read(client, detail, denied=True)
            assert all(not r['show_link'] and r['link'] is None for r in clinical[:4])
            shell = read(client, '/finance/payouts')
            config = json.loads(re.search(r'id="money-workspace-config">([^<]+)</script>', shell)[1],
                                object_pairs_hook=collect.unique)
            assert config['mode'] == 'payouts' and config['dataUrl'] == collect.origin+'/finance/payouts/data'
            client.csrf = re.search(r'name="csrf-token" content="([^"]+)"',shell)[1]
            identities(client,role,rows,clinical,config['reviewScope'])
        assert page(client) == rows

    isolate.identity(isolate.db_port)
    report = subprocess.run(['php', Path(__file__).with_name('reports.php')], cwd=isolate.repo,
                            env=dict(env, PROVIDER_DB_PID=env['PERF_PID']), timeout=30, capture_output=True)
    assert report.returncode == 0, re.findall(rb'reports.php[:(](\d+)', report.stdout+report.stderr)
    expected = ['Partner00000 CurrentAlpha', 'Partner00001 CurrentBravo', 'Partner00002 SnapshotCharlie',
                'Partner00003 SnapshotDelta', 'Partner00004 Clinical', None]
    for i, (ids, label) in enumerate(zip(json.loads(report.stdout), expected, strict=True)):
        detail = read(operator, '/finance/'+str(ids['id']))
        stats, trail = operator.request('/patient/'+str(ids['patient_id'])+'?tab=finances')
        assert stats['status'] == 200 and not stats['errors']
        for body in (detail, trail):
            assert f'PERF0I{i}' in body and '20.00 ILS' in body
            assert 'CurrentCharlie' not in body and 'CurrentDelta' not in body
        assert (label or 'Outside Provider') in detail, i
        assert '<td>'+(label or 'Provider')+'</td>' in trail, i

    isolate.identity(isolate.db_port)
    result = subprocess.run(['php', Path(__file__).with_name('allocations.php')], cwd=isolate.repo,
                            env=dict(env, PROVIDER_DB_PID=env['PERF_PID']), timeout=30, capture_output=True)
    assert result.returncode == 0, re.findall(rb'(?:Parity failure at |allocations.php[:(]|allocations.php on line )(\d+)',
                                              result.stdout+result.stderr)
    invoice, expected = json.loads(result.stdout, object_pairs_hook=collect.unique)
    (directory/'inspect-batch').touch(exist_ok=False)
    detail = read(operator, '/finance/'+str(invoice))
    assert 'CurrentCharlie' not in detail and 'CurrentDelta' not in detail
    for i, label in enumerate(['Partner00000 CurrentAlpha','Partner00001 CurrentBravo','LineSnapshot2','LineSnapshot3']):
        line = detail.split(f'ParityLine{i}</div>', 1)[1].split('</tr>', 1)[0]
        assert f'>{label}</td>' in line and '25.00' in line
    assert json.loads((directory/'batch').read_bytes(), object_pairs_hook=collect.unique) == expected
