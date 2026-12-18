"""Run with NODE_PATH for installed Playwright, MARIADB_BASE for the disposable MariaDB distribution,
and DENTA_DONOR for the stopped December profile fixture. Requires cached sandboxed Chromium.
"""
import json
import os
from pathlib import Path
import shutil
import signal
import socket
import subprocess
import tempfile
import time

if not __debug__:
    raise RuntimeError('Safety checks require Python assertions')
os.umask(0o077)
here = Path(__file__).resolve().parent
repo = here.parents[2]
src = Path(os.environ['DENTA_DONOR']).resolve()
base = Path(os.environ['MARIADB_BASE']).resolve()
assert src.name == '.denta-dec12-perf-profile-cSjbt1dM'
assert json.loads((src/'teardown.json').read_text()) == {'maria': 0, 'web': -15}
assert 'Shutdown complete' in (src/'maria.log').read_text().splitlines()[-1]
assert not (repo/'.env').exists()
assert all(not p.stat().st_mode & 0o077 for p in (src, src/"runtime-config.json", src/"data"))
for p in [src, src/'runtime-config.json', src/'data', *(src/'data').rglob('*')]:
    assert p.stat().st_uid == os.getuid() and not p.is_symlink()
assert sorted(p.name for p in (src/'data').iterdir() if p.is_dir()) == [
    'democa_dental_saas_test', 'mysql', 'performance_schema', 'sys']
for path in Path('/proc').glob('[0-9]*/cmdline'):
    try:
        if path.stat().st_uid == os.getuid():
            assert str(src/'data').encode() not in path.read_bytes()
    except (FileNotFoundError, ProcessLookupError):
        continue
cfg = json.loads((src/'runtime-config.json').read_text())
assert cfg['database.tests.hostname'] == '127.0.0.1'
assert cfg['database.tests.database'] == 'democa_dental_saas_test'
assert cfg['database.tests.DBDriver'] == 'MySQLi' and cfg['database.tests.DBPrefix'] == ''
for port in (3307, 57591):
    with socket.socket() as sock:
        sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        sock.bind(('127.0.0.1', port))

node_path = os.environ["NODE_PATH"]
w = Path(tempfile.mkdtemp(prefix='provider-', dir=Path.home()))
data = w/'data'
env = dict(cfg, HOME=str(w), TMPDIR=str(w), PATH=os.environ['PATH'], NODE_PATH=node_path,
           PLAYWRIGHT_BROWSERS_PATH=str(Path.home()/'.cache/ms-playwright'), DENTA_LIVE=str(w),
           CI_ENVIRONMENT='testing', WRITEPATH=str(w/'runtime'))
env.update({'session.savePath': str(w/'runtime/session'), 'database.tests.port': '3307',
            'app.baseURL': 'http://127.0.0.1:57591/'})
services = []

def listeners(port):
    return subprocess.check_output(['ss','-Hlnpt','sport','=',str(port)], text=True).splitlines()

def launch(port, args, **extra):
    with (w/f'{port}.log').open('w') as log:
        proc = subprocess.Popen(args, cwd=repo, env={**env, **extra}, stdout=log, stderr=log)
    services.append((proc, port))
    for _ in range(100):
        assert proc.poll() is None
        rows = listeners(port)
        if rows:
            assert len(rows) == 1 and f'127.0.0.1:{port} ' in rows[0] and f'pid={proc.pid},' in rows[0]
            assert Path(f'/proc/{proc.pid}').stat().st_uid == os.getuid()
            return proc.pid
        time.sleep(.1)
    raise TimeoutError(port)

def stop(*_):
    raise SystemExit(1)

signal.signal(signal.SIGTERM, stop)
try:
    shutil.copytree(src/'data', data)
    for folder in ('session','uploads','logs','cache'):
        (w/'runtime'/folder).mkdir(parents=True)
    for name in ('static-map.json','static-cache'):
        (w/name).symlink_to(src/name)
    pid = launch(3307, [base/'sbin/mariadbd','--no-defaults',f'--basedir={base}',f'--datadir={data}',
        f'--socket={w}/m.sock', f'--pid-file={w}/m.pid','--bind-address=127.0.0.1','--port=3307',
        '--skip-name-resolve','--event-scheduler=OFF','--innodb-buffer-pool-size=64M','--max-connections=12'],
        LD_LIBRARY_PATH=str(base/'lib/x86_64-linux-gnu'))
    assert int((w/'m.pid').read_text()) == pid
    runner = ['php','scripts/safe_test_runner.php']
    result = subprocess.check_output(runner+['--check-only'], cwd=repo, env=env, text=True)
    assert 'Target Database Status:   EXISTS' in result and 'Target database exists and is verified' in result
    print('Verified CLI EXISTS', flush=True)
    launch(57591, ['php','-d','opcache.enable_cli=1','-S','127.0.0.1:57591','-t','public',here/'router.php'])
    subprocess.run(runner+['--no-coverage','--no-logging','--do-not-cache-result','--filter',
        'testLiveProviderRecovery','tests/unit/FinanceSalaryWorkflowHttpTest.php'], cwd=repo, env=env, check=True)
finally:
    for proc, port in reversed(services):
        proc.terminate()
        proc.wait(timeout=30)
        assert not listeners(port) and not Path(f'/proc/{proc.pid}').exists()
    shutil.rmtree(w)
    print('Owned listeners stopped and scratch retired')
