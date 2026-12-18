"""Independent F16 oracle. Only generated primary keys come from private scratch."""
import base64
import datetime
import html
import json
import re

version = 'history-v1'
profiles = {24: (6,8,6,4), 325: (101,103,101,20)}
tables = ('examinations','appointments','treatments','prescriptions')
routes = ('history-v1-patient','history-v1-timeline')


def counts(n):
    result = dict(patients=[2000,1], suppliers=[2000,1], clinic_users=[1,0], roles=[1,0],
                  role_permissions=[4,0], clinical_charge_lines=[0,0], finances=[0,0],
                  provider_payouts=[0,0], finance_payments=[0,0], provider_payout_payments=[0,0])
    result.update({table:[size+1,1] for table,size in zip(tables,profiles[n])})
    return result


def oracle(n, keys):
    assert keys.keys() == set(tables)
    events = []
    for rank, table in enumerate(tables):
        ids = keys[table]
        assert len(ids) == len(set(ids)) == profiles[n][rank]
        assert all(type(i) is int and i > 0 for i in ids)
        for i, pk in enumerate(ids):
            day = datetime.date(2026,1,1) - datetime.timedelta(days=i//4)
            order = (50400,32400,32400,43200)[i%4] if rank == 1 else 0
            events.append((day,rank,order,pk,f'RecordR{rank}X{i}'))
    events.sort(key=lambda e: (-e[0].toordinal(),e[1],e[2],-e[3]))
    if n == 325:
        assert events[204][-1] == 'RecordR1X62'
    return events


def section(body, tab, latest, events, offset=0, sparse=False):
    fragment = body.split(f'id="{tab}-content"',1)[1]
    nav, content = fragment.split('</nav>',1)
    links = [html.unescape(s) for s in re.findall(r'<a [^>]*href="([^"]+)"',nav)]
    batch = events[offset:offset+100]
    more = offset+100 < len(events)
    assert len(links) == 1+more and links[0] == latest
    assert ('More records remain' in nav) == more
    assert ('End of retained history.' in nav) == (not more)
    visible = [e for e in batch if not sparse or e[-1] == 'RecordR1X62']
    assert ('No matches in this batch.' in nav) == (not visible)
    if tab == 'timeline':
        content = content.split('</ul>',1)[0]
        actual = re.findall(r'class="patient-timeline-description">([^<]*)</p>',content)
        assert content.count('class="patient-timeline-node"') == len(visible)
        assert actual == [e[-1]+(' SparseNeedle' if e[-1]=='RecordR1X62' else '') for e in visible]
        paths = re.findall(r'<a href="([^"]+)" class="patient-timeline-link"',content)
    else:
        content = content.split('class="tab-content',1)[0].split('</table>',1)[0]
        assert content.count('class="patient-record-row"') == len(visible)
        paths = re.findall(r'class="patient-record-row" data-href="([^"]+)"',content)
    assert len(paths) == len(visible)
    for path, (_,rank,_,pk,_) in zip(paths,visible):
        assert path.split('?')[0].endswith(f'/{tables[rank][:-1]}/{pk}')
    if more:
        day,rank,order,pk,_ = batch[-1]
        assert links[1].startswith(latest+'&history_before=')
        token = links[1].split('history_before=')[1]
        assert re.fullmatch('[a-zA-Z0-9_-]+',token)
        cursor = json.loads(base64.urlsafe_b64decode(token+'=='))
        assert cursor == dict(event_at=f'{day} 00:00:00',source_rank=rank,source_order=order,id=pk)
        return links[1]


def verify(client, origin, body, active='timeline', offset=0, sparse=False):
    assert 'Focus0' in body and 'PERFP0' in body
    assert 'NeighborSentinel' not in body and 'ForeignSentinel' not in body
    for tab in ('timeline',*tables[:3]):
        events = client.events if tab == 'timeline' else [e for e in client.events if tables[e[1]] == tab]
        latest = origin+client.patient+'?tab='+tab+('&history_q=SparseNeedle' if sparse else '')
        older = section(body,tab,latest,events,offset if active == tab else 0,sparse)
        if tab == active:
            result = latest,older
    return result


def check(client, origin):
    def page(url, tab, offset, sparse):
        assert url.startswith(origin+client.patient+'?')
        stats, body = client.request(url[len(origin):])
        assert stats['status'] == 200 and stats['queries'] and not stats['errors']
        links = verify(client,origin,body,tab,offset,sparse)
        if tab == 'timeline' and client.n == 325 and not sparse and not offset:
            nav = body.split('id="timeline-content"',1)[1].split('</nav>',1)[0]
            print('100 timeline rows with 25 label:', 'Showing up to 25 matching records.' in nav, flush=True)
        return links

    for tab in ('timeline',*tables[:3]):
        for sparse in ([False,True] if tab == 'timeline' else [False]):
            url = origin+client.patient+'?tab='+tab+('&history_q=SparseNeedle' if sparse else '')
            offset = 0
            while url:
                latest,url = page(url,tab,offset,sparse)
                offset += 100
            if offset > 100:
                page(latest,tab,0,sparse)
    for query, reason in [('history_before=!', 'cursor'),('history_before=e30','selection'),
                          ('history_q%5B%5D=a','filter'),('history_start=2026-02-30','date'),
                          ('history_start=2026-01-02&history_end=2026-01-01','date range')]:
        stats, body = client.request(client.patient+'?tab=timeline&'+query)
        assert stats['status'] == 400 and body.strip() == f'Invalid history {reason}.'
        assert stats['queries'] and not stats['errors']
