"""Standalone offline checks. No listeners, browser, database or donor."""
import os
from pathlib import Path
import signal
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import Mock, patch

import run


class SupervisorTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        run.subreaper()

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.w = Path(self.tmp.name)
        self.original = self.w.stat()
        self.assertFalse(run.children)

    def test_cancel_during_partial_start(self):
        launch = subprocess.Popen

        def cancel(*args, **kwargs):
            proc = launch(*args, **kwargs)
            run.isolate.cancel()
            return proc

        with patch.object(run.isolate, 'listeners', return_value=[]), patch.object(subprocess, 'Popen', cancel):
            try:
                with self.assertRaises(InterruptedError):
                    run.launch(run.WEB, [sys.executable,'-c','import time; time.sleep(15)'], {}, self.w)
                proc = run.children[run.WEB]
            finally:
                run.isolate.cancelled = False
                run.shutdown(self.w, self.original)
            self.assertEqual(-signal.SIGTERM, proc.returncode)
            self.assertFalse(self.w.exists())

    def test_detached_orphan(self):
        code = """import os,time
if os.fork() == 0:
    os.setsid()
    time.sleep(15)
"""
        try:
            proc = run.spawn('test', [sys.executable,'-c',code], {}, subprocess.DEVNULL)
            self.assertEqual(0, proc.wait(timeout=3))
            self.assertEqual(1, len(run.adopted()))
        finally:
            run.shutdown(self.w, self.original)
        self.assertFalse(run.adopted())

    def test_unrelated_pid(self):
        with patch.object(run,'adopted',return_value={os.getppid()}), patch.object(os,'kill') as kill:
            with self.assertRaises(ChildProcessError):
                run.drain()
            kill.assert_not_called()

    def test_timeout_and_failed_cleanup(self):
        test = Mock(pid=99999999, returncode=None)
        test.poll.return_value = None
        test.wait.side_effect = [subprocess.TimeoutExpired('test',5),-9]
        web = Mock(pid=99999998, returncode=None)
        web.poll.return_value = None
        web.wait.return_value = -15
        db = Mock(pid=99999997, returncode=None)
        db.poll.return_value = None
        db.wait.return_value = 0
        with patch.dict(run.children, {'test':test,run.WEB:web,run.DB:db}), \
                patch.object(run.isolate,'listeners',side_effect=[['occupied'],[]]):
            with self.assertRaises(RuntimeError):
                run.shutdown(self.w, self.original)
            test.kill.assert_called_once()
            self.assertEqual(2, test.wait.call_count)
            web.terminate.assert_called_once()
            db.terminate.assert_called_once()
            self.assertTrue(self.w.exists())

    def test_missing_clean_shutdown_evidence(self):
        db = Mock(pid=99999997, returncode=None)
        db.poll.return_value = None
        pid = self.w/'m.pid'
        pid.write_text(str(db.pid))
        (self.w/'3307.log').write_text('Shutdown started')
        def finish(timeout):
            pid.unlink()
            return 0
        db.wait.side_effect = finish
        with patch.dict(run.children, {run.DB:db}), patch.object(run.isolate,'listeners',return_value=[]):
            with self.assertRaises(RuntimeError):
                run.shutdown(self.w, self.original)
            db.terminate.assert_called_once()
            self.assertTrue(self.w.exists())

    def test_scratch_identity(self):
        replacement = self.w/'replacement'
        replacement.mkdir()
        with self.assertRaises(AssertionError):
            run.shutdown(replacement, self.original)
        self.assertTrue(replacement.exists())

    def test_reject_unknown_cache(self):
        (self.w/'static-cache').mkdir()
        (self.w/'static-cache'/'app.js').write_text('unknown')
        output = self.w/'output'
        output.mkdir()
        with patch.object(subprocess,'run',return_value=Mock(returncode=0,
                stdout=b'{"https://example.invalid/app.js":{"file":"app.js","sha256":"bad"}}')):
            with self.assertRaises(AssertionError):
                run.assets(self.w, output)
        self.assertFalse((output/'static-map.json').exists())


if __name__ == '__main__':
    unittest.main()
