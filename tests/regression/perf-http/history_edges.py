"""Untimed history-v1 controls. Run separately from collect.py."""
import base64
import json
import os
from pathlib import Path
import signal

import collect
import history
import isolate


def check(client):
    visits = [event for event in client.events if event[1] == 1]
    assert visits[0][:3] == visits[1][:3] and visits[0][3] > visits[1][3]
    assert visits[1][0] == visits[2][0] and visits[1][2] < visits[2][2]
    for offset in (1, 2):
        day, rank, order, pk, _ = visits[offset-1]
        cursor = dict(event_at=f'{day} 00:00:00', source_rank=rank, source_order=order, id=pk)
        token = base64.urlsafe_b64encode(json.dumps(cursor).encode()).decode().rstrip('=')
        url = collect.origin+client.patient+'?tab=appointments&history_before='+token
        while url:
            stats, body = client.request(url.removeprefix(collect.origin))
            assert stats['status'] == 200 and not stats['errors']
            _, url = history.verify(client, collect.origin, body, 'appointments', offset)
            offset += 100

    for locale, label in [('en', 'Each batch checks up to 100 records.'),
                          ('ar', 'يُفحص ما يصل إلى 100 سجل في كل دفعة.')]:
        for suffix in ('', '&history_q=SparseNeedle'):
            stats, body = client.request(client.patient+'?tab=timeline&lang='+locale+suffix)
            assert stats['status'] == 200 and not stats['errors']
            assert body.count(label) == 4, locale
            assert body.count('class="patient-timeline-node"') == (0 if suffix else 100)


if __name__ == '__main__':
    os.umask(0o077)
    for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
        signal.signal(sig, isolate.cancel)
    baseline = json.loads((isolate.here/'history-v1-baseline/325-verified.json').read_bytes())
    assert isolate.fingerprint(Path.home()/'.denta-dec12-perf-profile-cSjbt1dM/data') == baseline['donor']
    with isolate.profile(325, history.version) as (directory, env, donor):
        assert donor == baseline['donor']
        client = collect.Client(directory, env)
        client.setup()
        assert client.fixture['identity'] == baseline['before']['identity']
        check(client)
        stats, body = client.request('/snapshot')
        assert stats['status'] == 200 and json.loads(body, object_pairs_hook=collect.unique) == client.fixture
