"""Independent directory oracle for mixed-v1. Keys never leave private scratch."""
import json
from pathlib import Path


def directory(n, keys, origin):
    suppliers, staff = keys['suppliers'], keys['staff']
    assert type(staff) is int and staff > 0
    assert len(suppliers) == len(set(suppliers.values())) == n
    rows = []
    for i in range(n):
        prefix = f'Partner{i:05d} '
        name = prefix+'Supplier'
        supplier = suppliers[name]
        assert type(supplier) is int and supplier > 0
        rows.append(dict(id=0 if i else staff, name=prefix+'Clinical', type='clinical_provider',
                         activity_count=1, outstanding=20, status='balance_due',
                         show_link=bool(i), link=origin+'/finance/payouts' if i else None))
        rows.append(dict(id=supplier, name=name, type='supplier', activity_count=1,
                         outstanding=100, status='active', link=origin+f'/inventory/suppliers/{supplier}'))
    return rows


def verify(page, rows, start, length, kind, search):
    scoped = [r for r in rows if r['type'] == kind] if kind else rows
    matches = [r for r in scoped if search.lower() in r['name'].lower()] if search else scoped
    expected = matches[start:][:min(200,length)]
    for key, value in dict(draw=1, recordsTotal=len(scoped), recordsFiltered=len(matches)).items():
        assert type(page[key]) is int and page[key] == value, key
    assert isinstance(page['data'], list) and len(page['data']) == len(expected)
    for actual, wanted in zip(page['data'], expected):
        for key, value in wanted.items():
            assert type(actual[key]) is type(value) and actual[key] == value, key


def check(client, origin, unique):
    keys = json.loads((Path(client.env['DENTA_LIVE'])/'oracle').read_bytes(), object_pairs_hook=unique)
    client.directory = directory(client.n, keys, origin)
    client.probe('providers')
    for kind in ('','supplier','clinical_provider'):
        end = (client.n if kind else 2*client.n) - 100
        client.mixed(kind=kind)
        client.mixed(start=end,kind=kind)
    for length in (99,101,199,200,201):
        client.mixed(length=length)
    client.mixed(start=-1)
    for term in ('partner00000','Partner00001 Clinical','Partner00001 Supplier','ForeignSentinel'):
        client.mixed(search=term)


def check_history(timeline):
    # Newest first, the payout and its invoice occupy two of the 100 slots.
    nodes = timeline.split('class="patient-timeline-node"')[1:]
    assert 'Partner00000 Clinical' in nodes[0] and 'PERF0I0' in nodes[0]
    assert all('/finance/' in node for node in nodes[:2])
    assert all('VisitPerf' in node for node in nodes[2:])
