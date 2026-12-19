"""Single-worker disposable profile supervisor. Run only on a quiet Linux host."""
import contextlib
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import signal
import socket
import subprocess
import tempfile
import time

if not __debug__:
    raise RuntimeError('Assertions required')
here = Path(__file__).resolve().parent
repo = here.parents[2]
db_port, web_port = 3307, 57591
children = {}
cancelled = False


def cancel(*_):
    global cancelled
    cancelled = True


def checkpoint():
    if cancelled:
        raise InterruptedError


def capacity():
    checkpoint()
    tasks = sum(len(os.listdir(p)) for p in Path('/proc').glob('[0-9]*/task') if p.exists())
    print('Visible threads', tasks, flush=True)
    # Local fork refusals near 750. Reserve headroom for MariaDB and the shared host.
    if tasks >= 710:
        raise RuntimeError('Insufficient observed process headroom')


def donor(src):
    assert src.name == '.denta-dec12-perf-profile-cSjbt1dM'
    assert json.loads((src/'teardown.json').read_text()) == {'maria': 0, 'web': -15}
    assert 'Shutdown complete' in (src/'maria.log').read_text().splitlines()[-1]
    assert not (repo/'.env').exists()
    assert all(not p.stat().st_mode & 0o077 for p in (src, src/"runtime-config.json", src/"data"))
    for p in [src, src/'runtime-config.json', src/'data', *(src/'data').rglob('*')]:
        assert p.stat().st_uid == os.getuid() and not p.is_symlink()
    assert sorted(p.name for p in (src/'data').iterdir() if p.is_dir()) == [
        'democa_dental_saas_test', 'mysql', 'performance_schema', 'sys']
    for p in src.rglob('*'):
        assert p.stat().st_uid == os.getuid() and not p.is_symlink()
        if p.is_file():
            assert p.stat().st_nlink == 1
    prefix = str(src)+'/'
    for proc in Path('/proc').glob('[0-9]*'):
        try:
            if proc.stat().st_uid != os.getuid():
                continue
            assert prefix.encode() not in (proc/'cmdline').read_bytes()
            assert prefix not in (proc/'maps').read_text()
            for fd in [proc/'cwd', *list((proc/'fd').iterdir())]:
                try:
                    assert not (os.readlink(fd)+'/').startswith(prefix)
                except FileNotFoundError:
                    continue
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

    return cfg


def listeners(port):
    return subprocess.check_output(['ss','-Hlnpt','sport','=',str(port)], timeout=4, text=True).splitlines()


def identity(port):
    proc = children[port]
    assert proc.poll() is None
    rows = listeners(port)
    assert len(rows) == 1 and f'127.0.0.1:{port} ' in rows[0] and f'pid={proc.pid},' in rows[0]
    assert Path(f'/proc/{proc.pid}').stat().st_uid == os.getuid()


def launch(port, args, env, pid_file=None):
    checkpoint()
    assert port not in children and not listeners(port)
    proc = subprocess.Popen(args, cwd=repo, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    children[port] = proc
    # Fresh MariaDB copies can take longer than the PHP listener to start.
    for _ in range(400 if port == db_port else 100):
        checkpoint()
        assert proc.poll() is None
        if listeners(port):
            identity(port)
            # MariaDB can bind before it publishes the PID. Keep the existing deadline.
            if pid_file is None or (pid_file.is_file() and pid_file.stat().st_size):
                return proc.pid
        time.sleep(.05)
    raise TimeoutError(port)


def stop(port):
    if port not in children:
        return
    proc = children[port]
    alive = proc.poll() is None
    if alive:
        proc.terminate()
    try:
        code = proc.wait(timeout=15)
    except subprocess.TimeoutExpired:
        proc.kill()
        proc.wait(timeout=5)
        raise
    assert alive and code == (0 if port == db_port else -signal.SIGTERM)
    assert not listeners(port) and not Path(f'/proc/{proc.pid}').exists()
    del children[port]


def shutdown():
    failures = []
    for port in (web_port, db_port):
        try:
            stop(port)
        except Exception as error:
            failures.append(error)
    if failures:
        raise RuntimeError('Shutdown uncertain') from ExceptionGroup('stop failures', failures)


def web(env):
    identity(db_port)
    assert env['PERF_PID'] == str(children[db_port].pid)
    env = dict(env, PROVIDER_DB_PID=env['PERF_PID'])
    launch(web_port, ['php','-d','opcache.enable_cli=0','-S','127.0.0.1:57591','-t','public',here/'router.php'], env)


def fingerprint(root):
    digest = hashlib.sha256()
    for path in sorted(root.rglob('*')):
        checkpoint()
        assert not path.is_symlink()
        digest.update(path.relative_to(root).as_posix().encode() + b'\0')
        if path.is_dir():
            digest.update(b'D')
        else:
            assert path.is_file()
            with path.open('rb') as stream:
                digest.update(b'F' + hashlib.file_digest(stream, 'sha256').digest())
    return digest.hexdigest()


def copy_data(source, data):
    before = fingerprint(source)
    shutil.copytree(source, data)
    assert before == fingerprint(data) == fingerprint(source)
    return before


@contextlib.contextmanager
def profile(n, workload="legacy", *, start_web=True):
    capacity()
    src = Path.home()/'.denta-dec12-perf-profile-cSjbt1dM'
    base = Path(os.environ['MARIADB_BASE']).resolve(strict=True)
    cfg = donor(src)
    w = Path(tempfile.mkdtemp(prefix='perf-http-', dir=Path.home()))
    inode = w.stat().st_ino
    data = w/'data'
    try:
        env = dict(cfg, HOME=str(w), TMPDIR=str(w), PATH=os.environ['PATH'], DENTA_LIVE=str(w),
                   CI_ENVIRONMENT='testing', WRITEPATH=str(w/'runtime'), PERF_SIZE=str(n), PERF_WORKLOAD=workload,
                   PERF_KEY=secrets.token_hex(), PERF_PASSWORD=secrets.token_hex(18))
        env.update({'session.savePath': str(w/'runtime/session'), 'database.tests.port': '3307',
                    'app.baseURL': 'http://127.0.0.1:57591/'})
        assert 'PHP_CLI_SERVER_WORKERS' not in env
        digest = copy_data(src/'data', data)
        for folder in ('session','uploads','logs','cache'):
            (w/'runtime'/folder).mkdir(parents=True)
        capacity()
        pid = launch(db_port, [base/'sbin/mariadbd','--no-defaults',f'--basedir={base}',f'--datadir={data}',
            f'--socket={w}/m.sock', f'--pid-file={w}/m.pid','--bind-address=127.0.0.1','--port=3307',
            '--skip-name-resolve','--event-scheduler=OFF','--innodb-buffer-pool-size=64M','--max-connections=12',
            '--innodb-read-io-threads=1','--innodb-write-io-threads=1'],
            dict(env, LD_LIBRARY_PATH=str(base/'lib/x86_64-linux-gnu')), pid_file=w/'m.pid')
        assert int((w/'m.pid').read_text()) == pid
        env['PERF_PID'] = str(pid)
        result = subprocess.run(['php','scripts/safe_test_runner.php','--check-only'], cwd=repo,
                                env=env, capture_output=True, text=True, timeout=20, check=True)
        assert 'Target Database Status:   EXISTS' in result.stdout and 'Target database exists and is verified' in result.stdout
        if start_web:
            web(env)
        yield w, env, digest
    finally:
        try:
            shutdown()
            assert not children and not w.is_symlink() and w.stat().st_ino == inode
            assert w.stat().st_uid == os.getuid() and not (w/'m.pid').exists()
            shutil.rmtree(w)
            print('Owned services stopped and scratch retired', flush=True)
        except BaseException:
            print('Inspect retained scratch', w, flush=True)
            raise
