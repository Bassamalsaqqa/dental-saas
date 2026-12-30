"""Isolated process-loss tests. Uses a local state machine with no network or application."""
import json
import os
from pathlib import Path
import runpy
import subprocess
import sys
import tempfile
import time
import unittest

SCRIPT = Path(__file__).resolve().parents[2] / 'scripts/release_operator.py'
operator = runpy.run_path(str(SCRIPT))
digest = operator['digest']
ADAPTER = b"""
from pathlib import Path
import json,sys,time
command, seal = sys.argv[1:]
path = Path('state')
state = path.read_text()
if command != 'observe':
    with open('commands', 'a') as log:
        log.write(command+'\\n')
    allowed = {'deploy':'ready', 'resume':'held', 'reconcile':'interrupted_auth', 'postflight':'public_pending'}
    if allowed[command] != state: sys.exit(3)
    if command == 'deploy':
        path.write_text('held')
        sys.exit(7)
    state = 'complete'
    path.write_text(state)
    if Path('hold-on-return').exists(): state = 'hold'
print(json.dumps(dict(release=seal, state=state, maintenance=state in ('held','interrupted_auth'),
                      entered=int(time.time())-600)))
"""


class Operator(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.folder = Path(self.temp.name).resolve()
        self.write('adapter.py', ADAPTER)
        self.write('state', b'ready')
        self.evidence = dict(base='a'*40, candidate='b'*40, tree='c'*40, adapter=digest(ADAPTER),
                             session=dict(destroy=False, rotation=300, expiry=7200), rotation_at=428,
                             predecessor_retained=True, passed={k: True for k in operator['SCENARIOS']})
        self.seal()

    def write(self, name, data):
        path = self.folder / name
        path.write_bytes(data)
        path.chmod(0o600)
        return digest(data)

    def seal(self):
        rehearsal = self.write('rehearsal.json', json.dumps(self.evidence).encode())
        self.packet = {k: self.evidence[k] for k in ('base','candidate','tree','adapter','session')}
        self.packet.update(rehearsal=rehearsal, checkpoint='d'*64, captured=int(time.time()), alert_after=300)
        self.pin = self.write('release.json', json.dumps(self.packet).encode())

    def invoke(self, command, expected=0):
        # No real operational alerts from negative tests.
        harness = ("import sys,runpy,syslog;syslog.syslog=lambda *args:None;"
                   "sys.argv=sys.argv[1:];runpy.run_path(sys.argv[0],run_name='__main__')")
        result = subprocess.run([sys.executable, '-IB', '-c', harness, str(SCRIPT), command, str(self.folder), self.pin],
                                capture_output=True, timeout=10)
        self.assertEqual(result.returncode, expected, result.stderr)

    def test_takeover_from_a_new_process_and_repeat(self):
        self.invoke('preflight')
        self.invoke('deploy', 2)
        self.invoke('watch', 2)
        self.invoke('deploy', 2)
        self.invoke('recover')
        self.invoke('recover')
        self.invoke('watch')
        self.assertEqual((self.folder/'commands').read_text().splitlines(), ['deploy', 'resume'])

    def test_lost_auth_and_lost_public_receipt(self):
        for state in ('interrupted_auth', 'public_pending'):
            self.write('state', state.encode())
            self.invoke('recover')
        self.assertEqual((self.folder/'commands').read_text().splitlines(), ['reconcile','postflight'])

    def test_unfinished_public_checks_and_explicit_hold_escalate(self):
        self.write('state', b'public_pending')
        self.invoke('watch', 2)
        self.write('hold-on-return', b'yes')
        self.invoke('recover', 2)
        self.assertEqual((self.folder/'state').read_text(), 'complete')

    def test_refuse_unknown_state_and_changed_artifacts(self):
        self.invoke('recover', 2)
        self.write('state', b'hold')
        self.invoke('recover', 2)
        self.invoke('watch', 2)
        self.write('adapter.py', ADAPTER + b'\n')
        self.invoke('deploy', 2)
        self.assertFalse((self.folder/'commands').exists())

    def test_rehearsal_must_match_effective_configuration(self):
        for item in ({'rotation_at': 299}, {'predecessor_retained': False},
                     {'passed': dict(self.evidence['passed'], expired_sessions=False)}):
            with self.assertRaises(operator['Hold']):
                operator['validate'](self.packet, dict(self.evidence, **item), time.time())
        self.evidence['session']['destroy'] = True
        self.evidence['predecessor_retained'] = False
        self.seal()
        self.invoke('preflight')
        self.packet['captured'] -= 86400
        self.pin = self.write('release.json', json.dumps(self.packet).encode())
        self.invoke('deploy', 2)
        self.assertFalse((self.folder/'commands').exists())


if __name__ == '__main__':
    unittest.main()
