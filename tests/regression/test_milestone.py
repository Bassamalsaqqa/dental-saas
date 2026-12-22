"""Keep completion claims separate from a complete inventory. Run with python3 -B."""
from pathlib import Path
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'scripts'))
from verify_milestone import ROOT, reconcile, validate_state


class RegisterTest(unittest.TestCase):
    brief = (ROOT / 'docs/DENTA_FINAL_MILESTONE.md').read_bytes()
    register = (ROOT / 'docs/WORK_PROGRAM.md').read_text()

    def test_coverage_and_anchors(self):
        result = reconcile(self.brief, self.register)
        self.assertEqual([len(items) for items in result.values()], [136, 27, 40, 12])
        self.assertEqual(result['journeys']['J38'][1].split()[:4], ['REL-01', 'REL-02', 'REL-03', 'QA-05'])
        with self.assertRaises(ValueError):
            reconcile(self.brief + b'changed', self.register)

    def test_invalid_entries(self):
        for old, new in [('BASE-01 ', ''), ('BASE-01 ', 'BASE-01 BASE-01 '),
                         ('|IN_PROGRESS|', '|DONE|'), ('#recovery-and-evidence)', '#unknown-heading)'),
                         ('Revision C §12.2 ·', 'Revision C §123.45 ·'),
                         ('Resume when ', 'Maybe '), ('|VERIFIED|', '|VERIFIED|unknown · ')]:
            # The release narrative may cite the same heading as an indexed row.
            intro, marker, index = self.register.partition('## Task index')
            with self.subTest(change=(old, new)):
                self.assertIn(old, index)
                with self.assertRaises(ValueError):
                    reconcile(self.brief, intro + marker + index.replace(old, new, 1))

    def test_dispositions(self):
        reference = '5b69670e66b9287d8d977738744dfb45576346ed'
        record = ' · [record](PROJECT_STATE.md#recovery-and-evidence) · '
        for state, outcome in [('VERIFIED', 'reviewed result'), ('NOT_APPLICABLE', 'Not applicable because that client is excluded')]:
            validate_state('sample', state, reference + record + outcome)
            for invalid in ('passed', '0' * 40 + ' · [record](PROJECT_STATE.md) · result',
                            reference + ' · [outside](../AGENTS.md) · result'):
                with self.subTest(state=state, detail=invalid), self.assertRaises(ValueError):
                    validate_state('sample', state, invalid)
        for state, detail in [
                ('NOT_APPLICABLE', reference + record + 'reviewed result'),
                ('VERIFIED', '3d1c49be120c91f021c28585c5c5d470fed57f89' + record + 'annotated tag'),
                ('DEFERRED', 'Revision C §12.2 · unsupported · Resume when requested'),
                ('DEFERRED', 'Owner decision TBD · unsupported · Resume when requested')]:
            with self.subTest(state=state), self.assertRaises(ValueError):
                validate_state('REL-01', state, detail)
        validate_state('sample', 'READY', 'Pending review')


if __name__ == '__main__':
    unittest.main()
