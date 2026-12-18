"""MARIADB_BASE=/path/to/private/usr python3 -B tests/regression/administrator/run.py"""
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import sys

here = Path(__file__).resolve().parent
sys.path.insert(0, str(here.parent/'perf-http'))
import isolate

if sys.argv[1:] not in ([], ['--dispatch'], ['--clinical-files'], ['--clinical-browser']):
    raise SystemExit('Usage: run.py [--dispatch|--clinical-files|--clinical-browser]')

for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
    signal.signal(sig, isolate.cancel)
os.umask(0o077)
source = Path.home()/'.denta-dec12-perf-profile-cSjbt1dM'
baseline = json.loads((isolate.here/'mixed-v1-baseline/100-verified.json').read_bytes())
isolate.capacity()
isolate.donor(source)
assert shutil.disk_usage(source.parent).free > sum(p.stat().st_size for p in source.rglob('*')) + 512*1024**2
assert isolate.fingerprint(source/'data') == baseline['donor']
with isolate.profile(100, 'administrator', start_web=False) as (work, env, digest):
    assert digest == baseline['donor']
    isolate.identity(isolate.db_port)
    isolate.capacity()
    env.update(PROVIDER_DB_PID=env['PERF_PID'])
    command = ['php', 'vendor/phpunit/phpunit/phpunit', '--bootstrap', here/'bootstrap.php',
               '--fail-on-skipped', '--no-coverage', '--no-logging', '--do-not-cache-result',
               '--filter', 'testProfileDesignation|testAdministrator(Contention|TransactionBoundary|AuditRollback)|testControlPlaneAdministrator(Handoff|Restore|DisabledRestore)',
               'tests/unit/P0MembershipMutationReviewTest.php']
    if sys.argv[1:] == ['--dispatch']:
        env['OFFLINE_DISPATCH'] = '1'
        command = command[:command.index('--filter')] + [here/'OfflineDispatchTest.php']
    elif sys.argv[1:]:
        env['CLINICAL_HTTP'] = '1'
        isolate.web(env)
        isolate.identity(isolate.web_port)
        command = command[:command.index('--filter')] + ['tests/unit/ClinicalFileAuthorizationTest.php']
        if sys.argv[1] == '--clinical-browser':
            env.update(CLINICAL_BROWSER='1', NODE_PATH=os.environ['NODE_PATH'], CHROMIUM=os.environ['CHROMIUM'])
    # Keep descendants inside the run's own process group, including on a PHPUnit timeout.
    with subprocess.Popen(command, cwd=isolate.repo, env=env, start_new_session=True) as suite:
        try:
            assert suite.wait(timeout=240) == 0
        finally:
            try:
                os.killpg(suite.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            else:
                suite.wait(timeout=5)
                raise RuntimeError('Administrator worker group did not exit cleanly')
    isolate.identity(isolate.db_port)
    isolate.checkpoint()
assert not work.exists() and not isolate.listeners(3307) and not isolate.listeners(57591)
