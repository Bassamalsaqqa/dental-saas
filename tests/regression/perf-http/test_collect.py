"""Offline tests. No database or listeners."""
import contextlib
import hashlib
import json
import signal
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

import collect
import isolate


class CollectorTest(unittest.TestCase):
    def test_database_listener_can_precede_pid_file(self):
        proc = Mock(pid=2468)
        proc.poll.return_value = None
        pid_file = Mock()
        pid_file.is_file.side_effect = [False, True, True]
        pid_file.stat.side_effect = [Mock(st_size=0), Mock(st_size=5)]
        with patch.dict(isolate.children, clear=True), \
                patch.object(isolate.subprocess, 'Popen', return_value=proc), \
                patch.object(isolate, 'listeners', side_effect=[[], ['local'], ['local'], ['local']]), \
                patch.object(isolate, 'identity') as identity, patch.object(isolate.time, 'sleep') as sleep:
            self.assertEqual(proc.pid, isolate.launch(isolate.db_port, [], {}, pid_file=pid_file))
            self.assertEqual(3, identity.call_count)
            self.assertEqual(2, sleep.call_count)

    def test_nearest_rank(self):
        rows = [dict.fromkeys(collect.fields, i) | {'ok': True} for i in range(30,0,-1)]
        report = collect.summarize(rows + [{'ok': False}])
        self.assertEqual((31,1), (report['n'], report['failures']))
        for field in collect.fields:
            self.assertEqual([15.5,29,30], report[field])
        self.assertEqual(dict(n=1,failures=1), collect.summarize([{'ok': False}]))

    def test_independent_cleanup(self):
        with patch.object(isolate,'stop',side_effect=[TimeoutError(),None]) as stop:
            with self.assertRaises(RuntimeError):
                isolate.shutdown()
            self.assertEqual([isolate.web_port,isolate.db_port], [c.args[0] for c in stop.call_args_list])

    def test_signal_reaps_owned_child(self):
        previous = signal.signal(signal.SIGTERM,isolate.cancel)
        try:
            with patch.object(isolate,'listeners',return_value=[]):
                proc = subprocess.Popen([sys.executable,'-c','import time; time.sleep(10)'])
                isolate.children[isolate.web_port] = proc
                try:
                    signal.raise_signal(signal.SIGTERM)
                    with self.assertRaises(InterruptedError):
                        isolate.checkpoint()
                finally:
                    isolate.shutdown()
                self.assertEqual(-signal.SIGTERM,proc.returncode)
                self.assertFalse(isolate.children)
        finally:
            signal.signal(signal.SIGTERM,previous)
            isolate.cancelled = False

    def test_timeout_forces_reap_and_flags_uncertainty(self):
        with patch.object(isolate,'children',{}) as children:
            from unittest.mock import Mock
            proc = Mock()
            proc.poll.return_value = None
            proc.wait.side_effect = [subprocess.TimeoutExpired('child',15), -signal.SIGKILL]
            children[isolate.web_port] = proc
            with self.assertRaises(RuntimeError):
                isolate.shutdown()
            proc.terminate.assert_called_once()
            proc.kill.assert_called_once()
            self.assertEqual(2,proc.wait.call_count)
            self.assertIn(isolate.web_port,children)


def fixture(n):
    counts = dict(patients=[n,1], suppliers=[n,1], appointments=[collect.sizes[n],0],
                  finances=[0,0], provider_payouts=[0,0], finance_payments=[0,0], provider_payout_payments=[0,0])
    return dict(focus=1, other=2, visits=collect.sizes[n], counts=counts,
                hashes={key:['a'*64,'b'*64] for key in counts},
                identity=dict(schema='a'*64,indexes='b'*64,migrations='c'*64,php='8.4.29',database='11.4.1-MariaDB'))


class EvidenceTest(unittest.TestCase):
    def test_debian_database_version_preserves_provenance(self):
        snapshot = fixture(100)
        version = '11.8.6-MariaDB-0+deb13u1 from Debian'
        snapshot['identity']['database'] = version
        collect.validate_snapshot(snapshot, 100)
        self.assertEqual(snapshot['identity']['database'], version)
        for key in ('database', 'php'):
            invalid = fixture(100)
            invalid['identity'][key] = version + (' extra' if key == 'database' else '')
            with self.assertRaises(AssertionError):
                collect.validate_snapshot(invalid, 100)

    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.out = Path(directory.name)
        self.enterContext(patch.object(isolate,'cancelled',False))
        self.enterContext(patch.object(isolate,'web'))
        self.enterContext(patch.object(isolate,'stop'))
        self.enterContext(patch.object(isolate,'profile',self.profile))
        self.enterContext(patch.object(collect,'source',return_value=dict(
            commit='a'*40,tree='b'*40,harness='c'*64,python='3.13.5',system='Linux',machine='x86_64')))
        self.client = self.enterContext(patch.object(collect,'Client')).return_value
        self.row = dict.fromkeys(collect.fields,1) | dict(status=200,ok=True,errors=0)
        self.client.probe.return_value = self.row
        self.failure = None

    @contextlib.contextmanager
    def profile(self,n):
        self.client.fixture = fixture(n)
        self.client.request.return_value = ({'status':200},json.dumps(self.client.fixture))
        yield self.out, {}, 'd'*64
        if self.failure == 'cleanup':
            raise RuntimeError
        if self.failure == 'cancel':
            isolate.cancel()

    def test_failure(self):
        for failure in ('setup','sample','cleanup','cancel'):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as directory:
                out = Path(directory)
                self.failure = failure
                self.client.setup.side_effect = RuntimeError if failure == 'setup' else None
                self.client.probe.side_effect = RuntimeError if failure == 'sample' else None
                with self.assertRaises((RuntimeError,InterruptedError)):
                    collect.run(out)
                for name in ('100-verified.json','complete.json','summary.json'):
                    self.assertFalse((out/name).exists())
                if failure == 'sample':
                    self.assertFalse(json.loads((out/'100-patient-cold.json').read_text())['rows'][0]['ok'])
                with self.assertRaises(FileNotFoundError):
                    collect.report(out)

    def test_cancel_after_validation(self):
        accept = collect.accept

        def cancel_after(*args):
            result = accept(*args)
            isolate.cancel()
            return result

        with patch.object(collect,'accept',cancel_after), self.assertRaises(InterruptedError):
            collect.run(self.out)
        self.assertFalse((self.out/'complete.json').exists())
        self.assertFalse((self.out/'summary.json').exists())

    def test_cancel_before_completion(self):
        write = collect.write

        def publish(path, value):
            result = write(path, value)
            if path.name == 'summary.json':
                isolate.cancel()
            return result

        with patch.object(collect,'write',publish), self.assertRaises(InterruptedError):
            collect.run(self.out)
        isolate.cancelled = False
        with self.assertRaises(FileNotFoundError):
            collect.report(self.out)

    def test_inventory(self):
        collect.run(self.out)
        collect.report(self.out)
        summary = self.out/'summary.json'
        self.assertEqual(16,len(json.loads(summary.read_text())))
        summary.unlink()
        cell = self.out/'100-data-cold.json'
        raw = cell.read_bytes()
        cell.unlink()
        with self.assertRaises(AssertionError):
            collect.report(self.out)
        for replacement in (b'{', raw+b' ', (self.out/'100-data-warm.json').read_bytes()):
            cell.write_bytes(replacement)
            with self.assertRaises(AssertionError):
                collect.report(self.out)
        cell.write_bytes(raw)
        (self.out/'extra.json').touch()
        with self.assertRaises(AssertionError):
            collect.report(self.out)
        self.assertFalse(summary.exists())

    def test_semantics_even_with_updated_hash(self):
        collect.run(self.out)
        record = json.loads((self.out/'complete.json').read_text())
        for name, edits in [
            ('100-verified.json', [
                lambda d: d.update(run='1'*32), lambda d: d.pop('after'),
                lambda d: d['after']['hashes'].pop('patients'),
                lambda d: d['after']['hashes']['patients'].reverse(),
                lambda d: d.update(donor='e'*64),
                lambda d: d['source'].update(harness='a'*64),
                lambda d: [d[k]['identity'].update(indexes='f'*64) for k in ('before','after')],
                lambda d: [d[k]['counts'].update(patients=[10,1]) for k in ('before','after')]]),
            ('100-data-cold.json', [
                lambda d: d['rows'].pop(), lambda d: d.update(file='100-data-warm.json'),
                lambda d: d['rows'][0].update(ok=False)])]:
            path = self.out/name
            raw = path.read_bytes()
            for edit in edits:
                data = json.loads(raw)
                edit(data)
                path.write_text(json.dumps(data))
                record['inventory'][name] = hashlib.sha256(path.read_bytes()).hexdigest()
                with self.assertRaises(AssertionError):
                    collect.accept(self.out,record)
            path.write_bytes(raw)
            record['inventory'][name] = hashlib.sha256(raw).hexdigest()

    def test_metrics(self):
        for key,value in dict(errors=1,queries=0,bytes=True,peak_bytes=1.2,status=302,ttfb_ms=2,
                              wall_ms=float('nan'),guard_ms=-1,app_ms='1',db_ms=float('inf'),ok=1).items():
            with self.subTest(key=key), self.assertRaises(AssertionError):
                collect.validate_row(self.row | {key:value})

    def test_bad_args(self):
        for args in ([],['--summary'],['x','--report'],['x','--summary','y']):
            with self.assertRaises(SystemExit):
                collect.main(args)


class ContractTest(unittest.TestCase):
    def test_asset_change_between_profiles(self):
        def git(args, **kwargs):
            if args[1] == 'status' and 'public/assets' in args and changed:
                return ' M public/assets/style.css'
            return ''

        with patch.object(collect.subprocess, 'check_output', git):
            changed = False
            collect.source()
            changed = True
            with self.assertRaises(AssertionError):
                collect.source()

    def test_navigation(self):
        for location in ('https://example.test/dashboard','/x/dashboard','/dashboard?x','//evil/dashboard',''):
            with self.assertRaises(AssertionError):
                collect.navigation('/auth/login',True,302,[location])
        collect.navigation('/auth/login',True,303,[collect.origin+'/dashboard'])
        with self.assertRaises(AssertionError):
            collect.navigation('/patient/2',None,404,['/auth/login'])
        client = collect.Client(Path('.'),{})
        client.jar = [Mock()]
        client.jar[0].name = 'ci_session_saas'
        client.fixture = fixture(100)
        client.n = 100
        client.probe = Mock()
        for status,body in ((302,''),(403,''),(404,'ForeignSentinel'),(200,'')):
            client.request = Mock(return_value=({'status':status},body))
            with self.assertRaises(AssertionError):
                client.check()
        for queries,errors in [(0,0),(1,1)]:
            client.request = Mock(return_value=(dict(status=404,queries=queries,errors=errors),''))
            with self.assertRaises(AssertionError):
                client.check()
        client.request = Mock(return_value=(dict(status=404,queries=1,errors=0),''))
        client.check()
        self.assertEqual(('patient',),client.probe.call_args_list[0].args)

    def test_copy(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            src = root/'src'
            src.mkdir()
            (src/'file').write_text('synthetic')
            self.assertEqual(isolate.fingerprint(src),isolate.copy_data(src,root/'copy'))
            with patch.object(isolate.shutil,'copytree',side_effect=lambda _,dest: dest.mkdir()):
                with self.assertRaises(AssertionError):
                    isolate.copy_data(src,root/'bad')

    def test_worker_pid(self):
        with patch.object(isolate,'children',{isolate.db_port:Mock(pid=123)}), \
                patch.object(isolate,'identity'), patch.object(isolate,'launch') as launch:
            env = {'PERF_PID':'123'}
            for _ in range(2):
                isolate.web(env)
                self.assertEqual(dict(env,PROVIDER_DB_PID='123'),launch.call_args.args[-1])
            env['PERF_PID'] = '456'
            with self.assertRaises(AssertionError):
                isolate.web(env)
