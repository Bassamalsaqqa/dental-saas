"""Offline tests. No database or listeners."""
import signal
import subprocess
import sys
import unittest
from unittest.mock import patch

import collect
import isolate


class CollectorTest(unittest.TestCase):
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
