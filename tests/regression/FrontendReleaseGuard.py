"""Offline integration checks. Only an ephemeral Git index is written."""
import json
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]


def check(*options, expected=0, env=None):
    run = subprocess.run(['php', 'scripts/ci/frontend_rebuild_guard.php', *options],
                         cwd=ROOT, env=env, capture_output=True, text=True, check=False)
    assert run.returncode == expected, (run.stderr, run.stdout[:850])
    return json.loads(run.stdout)


def main():
    report = check()
    assert not report['failures'] and not report['campaign_complete']
    assert report['view_files_present'] == report['ledger_entries'] == 321
    assert report['unfinished_views'] >= 61
    assert any('unfinished view' in m for m in check('--final', expected=1)['failures'])
    prior = check('--pr33', expected=1)
    assert prior['source_candidate'].startswith('a6fce016') and prior['ledger_entries'] == 317
    assert any('Committed source changed' in message for message in prior['failures'])
    old = check('--pr22', expected=1)
    assert old['release'].startswith('29dce746') and old['ledger_entries'] == 290
    assert any('Unregistered view' in m for m in old['failures'])
    with tempfile.TemporaryDirectory() as folder:
        env = dict(os.environ, GIT_INDEX_FILE=str(Path(folder) / 'index'))

        def git(*args):
            return subprocess.check_output(['git', *args], cwd=ROOT, env=env, text=True).strip()

        git('read-tree', 'HEAD')
        check(env=env)
        example = 'app/Services/Unexpected.php'
        other = git('rev-parse', 'HEAD:README.md')
        changed = [example, 'app/Filters/StudioSubmissionFilter.php', 'app/Views/dashboard/index.php',
                   'docs/UI_REBUILD_LOCK.json', 'docs/UI_CLINIC_DAY_COVERAGE.csv', 'public/assets/css/tailwind.css']
        for path in changed:
            git('update-index', '--add', '--cacheinfo', f'100644,{other},{path}')
        removed = 'app/Config/Routes.php'
        git('update-index', '--force-remove', '--', removed)
        failures = check(env=env, expected=1)['failures']
        for path in [*changed, removed]:
            assert any(path in message for message in failures), path
    print('Current source, historical comparison, acceptance and staged drift checks passed')


if __name__ == '__main__':
    main()
