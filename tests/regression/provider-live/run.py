"""Linux-only standalone supervisor. Never embed in a process with other children."""
import ctypes
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time

here = Path(__file__).resolve().parent
repo = here.parents[2]
sys.path.insert(0, str(here.parent / 'perf-http'))
import isolate

DB, WEB = isolate.db_port, isolate.web_port
children = isolate.children


def assets(src, w):
    # Only an independently reviewed URL -> filename + SHA256 inventory in Git
    # can authorize executable bytes. Never generate it from this donor.
    manifest = subprocess.run(['git', 'show', 'HEAD:tests/regression/provider-live/assets.json'],
                              cwd=repo, capture_output=True, timeout=5)
    if manifest.returncode:
        raise RuntimeError('Missing reviewed provider-live/assets.json in HEAD')
    approved = json.loads(manifest.stdout)
    assert approved and isinstance(approved, dict)
    cache = src/'static-cache'
    assert cache.is_dir() and not cache.is_symlink()
    target = w/'static-cache'
    target.mkdir()
    mapping = {}
    for url, entry in approved.items():
        name = entry['file']
        assert re.fullmatch(r'[A-Za-z0-9_-][A-Za-z0-9._-]*', name)
        file = cache/name
        assert file.is_file() and not file.is_symlink() and file.stat().st_nlink == 1
        content = file.read_bytes()
        assert hashlib.sha256(content).hexdigest() == entry['sha256']
        with (target/name).open('xb') as output:
            output.write(content)
        mapping[url] = name
    (w/'static-map.json').write_text(json.dumps(mapping))


def subreaper():
    # PR_SET_CHILD_SUBREAPER keeps orphaned setsid() grandchildren here.
    assert not Path('/proc/thread-self/children').read_text().strip()
    if ctypes.CDLL(None).prctl(36, 1, 0, 0, 0):
        raise RuntimeError('Cannot supervise detached processes')


def adopted():
    known = {p.pid for p in children.values() if p.returncode is None}
    return set(map(int, Path('/proc/thread-self/children').read_text().split())) - known


def reap_exited():
    # Chromium helpers may exit during earlier cases of the same PHPUnit run.
    for pid in adopted():
        os.waitpid(pid, os.WNOHANG)


def drain():
    # Single-threaded, no asynchronous waits. A live direct child cannot have
    # its PID recycled until we reap it. Repeat for newly orphaned generations.
    start = time.monotonic()
    while True:
        pending = adopted()
        if not pending:
            return
        elapsed = time.monotonic() - start
        if elapsed >= 8:
            raise TimeoutError('Descendants remain')
        for pid in pending:
            if os.waitpid(pid, os.WNOHANG)[0] == 0:
                try:
                    os.kill(pid, signal.SIGTERM if elapsed < 3 else signal.SIGKILL)
                except ProcessLookupError:
                    pass
        time.sleep(.05)


def spawn(key, args, env, log):
    isolate.checkpoint()
    assert key not in children
    proc = subprocess.Popen(args, cwd=repo, env=env, stdout=log, stderr=log, start_new_session=True)
    children[key] = proc
    isolate.checkpoint()
    return proc


def launch(port, args, env, w):
    assert not isolate.listeners(port)
    with (w/f'{port}.log').open('w') as log:
        proc = spawn(port, args, env, log)
    deadline = time.monotonic()+15
    while time.monotonic() < deadline:
        isolate.checkpoint()
        assert proc.poll() is None
        if isolate.listeners(port):
            isolate.identity(port)
            return proc.pid
        time.sleep(.1)
    raise TimeoutError(port)


def capacity():
    isolate.capacity()
    # The shared PERF guard reserves room for PHP and MariaDB only.
    if sum(len(os.listdir(p)) for p in Path('/proc').glob('[0-9]*/task')) >= 550:
        raise RuntimeError('Insufficient additional Chromium headroom')


def runner(w, env, args, seconds):
    capacity()
    for port in list(children):
        isolate.identity(port)
    assert int((w/'m.pid').read_text()) == children[DB].pid
    log = w/'runner.log'
    with log.open('w') as output:
        proc = spawn('test', ['php','scripts/safe_test_runner.php',*args], env, output)
    deadline = time.monotonic()+seconds
    while proc.poll() is None:
        isolate.checkpoint()
        reap_exited()
        if time.monotonic() >= deadline:
            raise TimeoutError('Test runner')
        time.sleep(.1)
    assert proc.returncode == 0
    del children['test']
    drain()


def stop(key, w):
    proc = children.get(key)
    if proc is None:
        return
    alive = proc.poll() is None
    pid_ok = False
    if key == DB:
        try:
            pid_file = w/'m.pid'
            pid_ok = (not pid_file.is_symlink() and pid_file.is_file()
                      and pid_file.read_bytes().strip() == str(proc.pid).encode())
        except OSError:
            pass  # Missing identity evidence must not prevent stopping the owned child.
    if alive:
        try:
            proc.terminate()
        except OSError:
            proc.kill()
            proc.wait(timeout=5)
            raise
    try:
        code = proc.wait(timeout=20 if key == DB else 5)
    except subprocess.TimeoutExpired:
        proc.kill()
        proc.wait(timeout=5)
        raise
    assert not Path(f'/proc/{proc.pid}').exists()
    if key != 'test':
        assert not isolate.listeners(key)
        assert alive and code == (0 if key == DB else -signal.SIGTERM)
    if key == DB:
        assert pid_ok and not (w/'m.pid').exists()
        assert 'Shutdown complete' in (w/f'{DB}.log').read_text().splitlines()[-1]
    del children[key]


def shutdown(w, original):
    failures = []
    for action in (lambda: stop('test', w), drain, lambda: stop(WEB, w), lambda: stop(DB, w), drain):
        try:
            action()
        except BaseException as error:
            failures.append(error)
    if failures:
        raise RuntimeError('Uncertain shutdown, private scratch retained') from failures[0]
    assert not children and not adopted()
    # No unreaped children, including any missed during concurrent reparenting.
    try:
        os.waitpid(-1, os.WNOHANG)
    except ChildProcessError:
        pass
    else:
        raise RuntimeError('Unexpected child')
    assert not w.is_symlink() and os.path.samestat(original, w.stat()) and w.stat().st_uid == os.getuid()
    shutil.rmtree(w)


def exercise(w, src, cfg):
    assets(src, w)
    base = Path(os.environ['MARIADB_BASE']).resolve(strict=True)
    node_path = os.environ['NODE_PATH']
    data = w/'data'
    env = dict(cfg, HOME=str(w), TMPDIR=str(w), PATH=os.environ['PATH'], NODE_PATH=node_path,
               PLAYWRIGHT_BROWSERS_PATH=str(Path.home()/'.cache/ms-playwright'), DENTA_LIVE=str(w),
               CI_ENVIRONMENT='testing', WRITEPATH=str(w/'runtime'))
    env.update({'session.savePath': str(w/'runtime/session'), 'database.tests.port': '3307',
                'app.baseURL': 'http://127.0.0.1:57591/'})
    assert 'PHP_CLI_SERVER_WORKERS' not in env
    shutil.copytree(src/'data', data)
    for folder in ('session','uploads','logs','cache'):
        (w/'runtime'/folder).mkdir(parents=True)
    capacity()
    pid = launch(3307, [base/'sbin/mariadbd','--no-defaults',f'--basedir={base}',f'--datadir={data}',
        f'--socket={w}/m.sock', f'--pid-file={w}/m.pid','--bind-address=127.0.0.1','--port=3307',
        '--skip-name-resolve','--event-scheduler=OFF','--innodb-buffer-pool-size=64M','--max-connections=12'],
        dict(env, LD_LIBRARY_PATH=str(base/'lib/x86_64-linux-gnu')), w)
    assert int((w/'m.pid').read_text()) == pid
    env['PROVIDER_DB_PID'] = str(pid)
    runner(w, env, ['--check-only'], 30)
    result = (w/'runner.log').read_text()
    assert 'Target Database Status:   EXISTS' in result and 'Target database exists and is verified' in result
    launch(WEB, ['php','-S','127.0.0.1:57591','-t','public',here/'router.php'], env, w)
    runner(w, env, ['--no-coverage','--no-logging','--do-not-cache-result','--filter',
                    'testLiveProviderRecovery','tests/unit/FinanceSalaryWorkflowHttpTest.php'], 1500)
    assert re.search(r'OK \(4 tests, [0-9]+ assertions\)', (w/'runner.log').read_text())


def main():
    os.umask(0o077)
    for sig in (signal.SIGTERM, signal.SIGINT, signal.SIGHUP):
        signal.signal(sig, isolate.cancel)
    subreaper()
    capacity()
    src = Path(os.environ['DENTA_DONOR']).resolve(strict=True)
    cfg = isolate.donor(src)
    w = Path(tempfile.mkdtemp(prefix='provider-', dir=Path.home()))
    original = w.stat()
    try:
        exercise(w, src, cfg)
    finally:
        shutdown(w, original)
    isolate.checkpoint()
    print('Provider matrix passed, owned processes stopped and scratch retired')


if __name__ == '__main__':
    main()
