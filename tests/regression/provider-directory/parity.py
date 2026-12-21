"""Run with the perf-http environment, separately from timing and on a fresh copy."""
import json
import os
from pathlib import Path
import re
import signal
import subprocess
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]/'perf-http'))
import collect
import isolate
import mixed
import roles


def history(timeline, invoice):
    mixed.check_history(timeline)
    payout, bill = timeline.split('class="patient-timeline-node"')[1:3]
    for node in (payout, bill):
        assert re.findall(r'href="[^"]*/finance/(\d+)(?=[?"])', node) == [str(invoice)]
    assert 'class="patient-timeline-title">Invoice · PERF0I0</div>' in bill
    assert 'Invoice · PERF0I0</div>' not in payout


def labels(rows):
    for row in rows:
        clinical = row['type'] == 'clinical_provider'
        assert row['outstanding'] == (20 if clinical else 100)
        assert row['outstanding_label'] == ('20.00 ILS' if clinical else '100.00')


class Controls(unittest.TestCase):
    def test_invoice(self):
        node = 'class="patient-timeline-node" href="/finance/7" '
        payout = node+'Partner00000 Clinical PERF0I0'
        bill = node+'class="patient-timeline-title">Invoice · PERF0I0</div>'
        history(payout+bill, 7)
        for bad in (payout, bill.replace('/7', '/8')):
            with self.assertRaises(AssertionError):
                history(payout+bad, 7)

    def test_label(self):
        for bad in ('20.00 USD', '20.00', '21.00 ILS'):
            with self.assertRaises(AssertionError):
                labels([dict(type='clinical_provider', outstanding=20, outstanding_label=bad)])


def run():
    for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
        signal.signal(sig, isolate.cancel)
    baseline = json.loads((isolate.here/'mixed-v1-baseline/100-verified.json').read_bytes())
    assert isolate.fingerprint(Path.home()/'.denta-dec12-perf-profile-cSjbt1dM/data') == baseline['donor']
    # These checks compare content only. Historical timing runs still require the original server.
    identity = dict(baseline['before']['identity'])
    if sys.argv[1:] == ['--mariadb-11.8']:
        source = Path.home()/'.denta-dec12-perf-profile-cSjbt1dM'
        isolate.donor(source)
        version = (source/'data/mariadb_upgrade_info').read_text().strip()
        base = Path(os.environ['MARIADB_BASE']).resolve(strict=True)
        binary = subprocess.check_output([base/'sbin/mariadbd', '--no-defaults', '--version'],
            env={'LD_LIBRARY_PATH':str(base/'lib/x86_64-linux-gnu')}, text=True, timeout=5)
        if version != '11.8.6-MariaDB' or f' Ver {version}-' not in binary:
            raise SystemExit('Require the matching 11.8.6 MariaDB runtime and stopped donor')
        identity['database'] = '11.8.6-MariaDB-0+deb13u1 from Debian'
    elif sys.argv[1:]:
        raise SystemExit('Usage: parity.py [--mariadb-11.8]')
    with isolate.profile(100, 'mixed-v1') as (directory, env, donor):
        assert donor == baseline['donor']
        client = collect.Client(directory, env)
        client.setup()
        assert client.fixture['identity'] == identity
        client.check()
        isolate.identity(isolate.db_port)
        result = subprocess.run(['php', Path(__file__).resolve().with_name('money.php')],
                                cwd=isolate.repo, env=dict(env, PROVIDER_DB_PID=env['PERF_PID']),
                                timeout=60, capture_output=True)
        if result.returncode != 0 or result.stdout.strip() != b'OK':
            # Emit only a test line number, never the database exception or row contents.
            lines = re.findall(rb'(?:Parity failure at |money.php[:(]|money.php on line )(\d+)',
                               result.stdout + result.stderr)
            raise AssertionError((result.returncode, lines))
        stats, body = client.request(client.patient)
        assert stats['status'] == 200 and not stats['errors']
        history(body.split('id="timeline-content"', 1)[1].split('</ul>', 1)[0], int((directory/'invoice').read_text()))
        for start in (0, 99, 100, 199, -1):
            stats, body = client.request('/providers/data', dict(draw=1, start=start, length=100))
            assert stats['status'] == 200 and not stats['errors']
            page = json.loads(body, object_pairs_hook=collect.unique)
            mixed.verify(page, client.directory, start, 100, '', '')
            labels(page['data'])
        stats, body = client.request('/snapshot')
        assert stats['status'] == 200 and json.loads(body, object_pairs_hook=collect.unique) == client.fixture
        roles.check(directory, env, client)


if __name__ == '__main__':
    os.umask(0o077)
    run()
