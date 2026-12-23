"""Isolated PR #34 R5 receipt-recovery rehearsal orchestration.

Called from tests/regression/administrator/run.py before the shared single-profile
context so each phase runs on its own fresh disposable MariaDB copy using normal
repository paths and tests/regression/perf-http/isolate.py safeguards.
"""
from __future__ import annotations

import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time

BASE_REF = 'c2cd99065a58f6697001b4aace9f9a666c82e986'
PRE_RELEASE_REF = '2417a4bf'
CANDIDATE_MIGRATION = 'app/Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php'
CANDIDATE_MIGRATION_SHA256 = '7bd86ee5d465bed9dddd1cf9a5b3751a9bc6213d3788e2058c383753b083594b'
PRE_RELEASE_SHA256 = '9d98b4568bf7a65c582f5a6e769f40ee22a6c2642b98821edf8695edc23b23e7'
TEST_FILE = 'tests/regression/administrator/OfflineReceiptRecoverySql.php'
BOOTSTRAP_REL = 'tests/regression/administrator/bootstrap.php'

MODES: dict[str, tuple[str, ...]] = {
    '--receipt-recovery': ('clean', 'upgrade', 'incompatible-2417a4bf'),
    '--receipt-recovery-clean': ('clean',),
    '--receipt-recovery-upgrade': ('upgrade',),
    '--receipt-recovery-incompatible': ('incompatible-2417a4bf',),
}

FILTER_MAP: dict[str, str] = {
    'clean': 'testCleanSchemaBootstrapAndEmptyTableFallback',
    'upgrade': 'testPopulatedBaseUpgradeRecoveryAndRepairForward',
    'incompatible-2417a4bf': 'testIncompatiblePreRelease2417a4bfSchemaStopsBeforeWrites',
}

HARNESS_FILES: tuple[str, ...] = (
    'tests/regression/administrator/run.py',
    'tests/regression/administrator/receipt_recovery.py',
    TEST_FILE,
    BOOTSTRAP_REL,
    'tests/regression/perf-http/isolate.py',
    'tests/regression/perf-http/mixed-v1-baseline/100-verified.json',
    'tests/regression/provider-live/check.php',
    'scripts/TestDatabasePreflight.php',
    'scripts/safe_test_runner.php',
    'scripts/provision_test_db.php',
)

SOURCE_FILES: tuple[str, ...] = (
    'app/Config/FinanceCheckout.php',
    CANDIDATE_MIGRATION,
    'app/Database/Migrations/2026-10-29-120000_WidenTreatmentTypeStorage.php',
    'app/Database/StagedMigrations/2026-12-09-190000_CreateClinicEmployeePayees.php',
    'app/Services/ReceiptAllocation.php',
    'app/Services/StandaloneReceiptProjection.php',
    'app/Services/InvoiceCorrectionService.php',
    'app/Services/InvoiceCorrectionReadService.php',
    'app/Services/FinanceCashReadService.php',
    'app/Services/FinanceStatementReadService.php',
    'app/Services/FinanceObligationReadService.php',
    'app/Services/FinanceBookedCurrency.php',
    'app/Controllers/Finance.php',
    'app/Models/FinanceModel.php',
)


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open('rb') as stream:
        for chunk in iter(lambda: stream.read(131072), b''):
            digest.update(chunk)
    return digest.hexdigest()


def collect_hashes(repo: Path, rel_paths: tuple[str, ...]) -> dict[str, str]:
    hashes: dict[str, str] = {}
    for rel in rel_paths:
        target = repo / rel
        if not target.is_file() or target.is_symlink():
            raise RuntimeError(f'Required file missing or symlinked for hash manifest: {rel}')
        hashes[rel] = sha256_file(target)
    return hashes


def is_within(path: Path, parent: Path) -> bool:
    try:
        path.resolve().relative_to(parent.resolve())
    except ValueError:
        return False
    return True


def validate_summary_path(repo: Path, raw_path: str | None) -> Path | None:
    if raw_path is None or raw_path == '':
        return None
    candidate = Path(raw_path).expanduser()
    if candidate.is_symlink():
        raise RuntimeError('DENTA_R5_SUMMARY_PATH must not be a symlink')
    if not candidate.parent.is_dir():
        raise RuntimeError(f'DENTA_R5_SUMMARY_PATH parent directory does not exist: {candidate.parent}')
    resolved = candidate.parent.resolve(strict=True) / candidate.name
    if is_within(resolved, repo):
        raise RuntimeError('DENTA_R5_SUMMARY_PATH must be outside the repository checkout')
    if resolved.exists():
        raise RuntimeError(f'DENTA_R5_SUMMARY_PATH already exists; refusing to overwrite: {resolved}')
    return resolved


def allocate_summary_path(repo: Path, validated: Path | None, flag: str, home: Path | None = None) -> Path:
    if validated is not None:
        return validated
    root = (home or Path.home()).resolve(strict=True)
    if is_within(root, repo):
        raise RuntimeError('Default private report directory must be outside the repository checkout')
    report_dir = Path(tempfile.mkdtemp(prefix='denta-r5-report-', dir=root))
    report_dir.chmod(0o700)
    suffix = flag.removeprefix('--')
    return report_dir / f'{suffix}-{time.time_ns()}.json'


def write_private_json(path: Path, payload: dict) -> None:
    data = (json.dumps(payload, indent=2) + '\n').encode('utf-8')
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(fd, 'wb') as stream:
            stream.write(data)
    except BaseException:
        try:
            path.unlink(missing_ok=True)
        except OSError:
            pass
        raise


def validate_phase_report(
    report_path: Path,
    phase: str,
    expected_test_sha256: str,
    expected_migration_sha256: str,
) -> dict:
    if not report_path.is_file() or report_path.is_symlink():
        raise RuntimeError(f'Phase {phase} exited 0 without writing required report: {report_path}')
    report = json.loads(report_path.read_text(encoding='utf-8'))
    if not isinstance(report, dict):
        raise RuntimeError(f'Phase {phase} report must be a JSON object')
    if report.get('phase') != phase:
        raise RuntimeError(f'Phase report mismatch: expected {phase!r}, got {report.get("phase")!r}')
    if report.get('test_file_sha256') != expected_test_sha256:
        raise RuntimeError(f'Phase {phase} report test_file_sha256 mismatch')
    if report.get('candidate_migration_sha256') != expected_migration_sha256:
        raise RuntimeError(f'Phase {phase} report candidate_migration_sha256 mismatch')
    return report


def verify_mariadb_runtime(source: Path) -> Path:
    raw_base = os.environ.get('MARIADB_BASE', '')
    if not raw_base:
        raise SystemExit('MARIADB_BASE environment variable is required')
    base = Path(raw_base).resolve(strict=True)
    version = (source / 'data/mariadb_upgrade_info').read_text(encoding='utf-8').strip()
    binary = subprocess.check_output(
        [base / 'sbin/mariadbd', '--no-defaults', '--version'],
        env={'LD_LIBRARY_PATH': str(base / 'lib/x86_64-linux-gnu')},
        text=True,
        timeout=5,
    )
    if version != '11.8.6-MariaDB' or f' Ver {version}-' not in binary:
        raise SystemExit(f'Administrator donor requires matching MariaDB 11.8.6 runtime (got {version})')
    return base


def pre_release_migration_bytes(repo: Path) -> bytes:
    raw = subprocess.check_output(
        ['git', 'show', f'{PRE_RELEASE_REF}:{CANDIDATE_MIGRATION}'],
        cwd=repo,
        timeout=10,
    )
    digest = hashlib.sha256(raw).hexdigest()
    if digest != PRE_RELEASE_SHA256:
        raise SystemExit(f'Unexpected {PRE_RELEASE_REF} migration SHA-256: {digest}')
    return raw


def git_metadata(repo: Path) -> dict:
    head_sha = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=repo, text=True, timeout=5).strip()
    head_tree = subprocess.check_output(['git', 'rev-parse', 'HEAD^{tree}'], cwd=repo, text=True, timeout=5).strip()
    status_out = subprocess.check_output(['git', 'status', '--porcelain'], cwd=repo, text=True, timeout=10)
    dirty_files = [line[3:] for line in status_out.splitlines() if len(line) > 3]
    return {
        'head_sha': head_sha,
        'head_tree': head_tree,
        'dirty': bool(dirty_files),
        'dirty_files': dirty_files,
    }


def _run_phpunit(
    repo: Path,
    env: dict,
    phase: str,
    report_path: Path,
    expected_test_sha256: str,
    expected_migration_sha256: str,
    timeout: int = 240,
) -> dict:
    if report_path.exists():
        raise RuntimeError(f'Report already exists: {report_path}')
    command = [
        'php', 'scripts/safe_test_runner.php',
        '--bootstrap', str(repo / BOOTSTRAP_REL),
        '--fail-on-skipped', '--fail-on-empty-test-suite',
        '--no-coverage', '--no-logging', '--do-not-cache-result',
        '--filter', FILTER_MAP[phase],
        TEST_FILE,
    ]
    with subprocess.Popen(command, cwd=repo, env=env, start_new_session=True) as proc:
        try:
            code = proc.wait(timeout=timeout)
        finally:
            try:
                os.killpg(proc.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            else:
                proc.wait(timeout=5)
                raise RuntimeError('Receipt recovery worker group did not exit cleanly')
    if code != 0:
        raise RuntimeError(f'Phase {phase} failed with exit code {code}')
    return validate_phase_report(report_path, phase, expected_test_sha256, expected_migration_sha256)


def _run_assisted_clean_bootstrap(repo: Path, isolate_mod, env: dict) -> dict:
    verify = [
        'php', '-r',
        'require "vendor/autoload.php"; require "tests/regression/administrator/bootstrap.php"; verifyProviderCopy();',
    ]
    subprocess.run(verify, cwd=repo, env=env, check=True, timeout=20)
    isolate_mod.identity(isolate_mod.db_port)
    provision = ['php', 'scripts/provision_test_db.php']
    initial = subprocess.run(provision + ['--reset'], cwd=repo, env=env, stderr=subprocess.PIPE, text=True, timeout=180)
    if initial.returncode == 0:
        return {
            'bootstrap_mode': 'clean_reset_unassisted',
            'stock_treatment_ddl_guard_hit': False,
            'continued_in_new_session': False,
            'staged_employee_prerequisite_applied': False,
        }

    print(initial.stderr, flush=True)
    if (
        initial.returncode != 1
        or 'CRITICAL ERROR: Migration failed: Treatment storage migration requires a healthy standalone DDL session.' not in initial.stderr
        or '2026-10-29-120000_WidenTreatmentTypeStorage.php:17' not in initial.stderr
    ):
        raise RuntimeError(f'Unexpected provision_test_db.php --reset failure (exit {initial.returncode})')

    isolate_mod.identity(isolate_mod.db_port)
    check = verify[:-1] + [verify[-1] + r'''
        $db = \Config\Database::connect('tests');
        $last = $db->table('migrations')->orderBy('id', 'DESC')->get()->getRow('version');
        if ($last !== '2026-10-28-120000' || $db->tableExists('finance_receipt_links')) {
            throw new RuntimeException('Unexpected interrupted migration position: ' . (string) $last);
        }
    ''']
    subprocess.run(check, cwd=repo, env=env, check=True, timeout=20)
    prerequisite = verify[:-1] + [verify[-1] + r'''
        $db = \Config\Database::connect('tests');
        if ($db->tableExists('clinic_employees') || $db->tableExists('finance_employee_payees')) {
            throw new RuntimeException('Unexpected staged employee tables');
        }
        require APPPATH . 'Database/StagedMigrations/2026-12-09-190000_CreateClinicEmployeePayees.php';
        (new \App\Database\Migrations\CreateClinicEmployeePayees(\Config\Database::forge('tests')))->up();
    ''']
    subprocess.run(prerequisite, cwd=repo, env=env, check=True, timeout=30)
    print('Assisted clean bootstrap: staged employee FK prerequisite applied on disposable copy', flush=True)
    print('Assisted clean bootstrap: continuing pending migrations in a new session without reset', flush=True)
    subprocess.run(provision, cwd=repo, env=env, check=True, timeout=180)
    return {
        'bootstrap_mode': 'assisted_clean_bootstrap',
        'stock_treatment_ddl_guard_hit': True,
        'continued_in_new_session': True,
        'staged_employee_prerequisite_applied': True,
    }


def _preflight_phase(isolate_mod, source: Path, baseline_donor: str) -> None:
    isolate_mod.checkpoint()
    if isolate_mod.listeners(isolate_mod.db_port):
        raise RuntimeError(f'Port {isolate_mod.db_port} already in use before provisioning')
    if isolate_mod.listeners(isolate_mod.web_port):
        raise RuntimeError(f'Port {isolate_mod.web_port} already in use before provisioning')
    isolate_mod.capacity()
    isolate_mod.donor(source)
    donor_bytes = sum(p.stat().st_size for p in source.rglob('*'))
    if shutil.disk_usage(source.parent).free <= donor_bytes + 512 * 1024**2:
        raise RuntimeError('Insufficient free disk space for disposable recovery copy')
    if isolate_mod.fingerprint(source / 'data') != baseline_donor:
        raise RuntimeError('Donor datadir fingerprint mismatch before provisioning')


def _run_phase(
    phase: str,
    repo: Path,
    isolate_mod,
    source: Path,
    baseline_donor: str,
    pre_release_bytes: bytes | None,
    expected_test_sha256: str,
    expected_migration_sha256: str,
) -> dict:
    _preflight_phase(isolate_mod, source, baseline_donor)

    with isolate_mod.profile(100, 'administrator', start_web=False) as (work, env, digest):
        if digest != baseline_donor:
            raise RuntimeError('Copied datadir fingerprint mismatch inside profile')
        isolate_mod.identity(isolate_mod.db_port)
        isolate_mod.capacity()
        run_env = dict(
            env,
            PROVIDER_DB_PID=env['PERF_PID'],
            DENTA_R5_RECOVERY_TRIAL='1',
            DENTA_R5_RECOVERY_PHASE=phase,
        )
        report_path = work / 'runtime' / f'r5-{phase}.json'
        run_env['DENTA_R5_REPORT_PATH'] = str(report_path)

        bootstrap_info: dict | None = None
        if phase == 'clean':
            bootstrap_info = _run_assisted_clean_bootstrap(repo, isolate_mod, run_env)
        elif phase == 'incompatible-2417a4bf':
            if pre_release_bytes is None:
                raise RuntimeError('Pre-release 2417a4bf migration bytes required')
            snap = work / 'runtime' / 'pre_release_2417a4bf_LinkStandaloneReceipts.php'
            fd = os.open(snap, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            with os.fdopen(fd, 'wb') as stream:
                stream.write(pre_release_bytes)
            run_env['DENTA_R5_PRE_RELEASE_MIGRATION'] = str(snap)

        result = _run_phpunit(
            repo,
            run_env,
            phase,
            report_path,
            expected_test_sha256,
            expected_migration_sha256,
        )
        if bootstrap_info is not None:
            result.update(bootstrap_info)
        isolate_mod.identity(isolate_mod.db_port)
        isolate_mod.checkpoint()

    if work.exists():
        raise RuntimeError(f'Disposable scratch dir still present: {work}')
    if isolate_mod.listeners(isolate_mod.db_port) or isolate_mod.listeners(isolate_mod.web_port):
        raise RuntimeError('Owned recovery ports remained bound after shutdown')
    if isolate_mod.fingerprint(source / 'data') != baseline_donor:
        raise RuntimeError('Donor datadir fingerprint changed after recovery phase')
    return result


def run_recovery(flag: str, isolate_mod, source: Path, baseline: dict) -> Path:
    repo = isolate_mod.repo
    phases = MODES[flag]
    os.umask(0o077)
    verify_mariadb_runtime(source)

    lock_path = Path.home() / '.denta-r5-recovery.lock'
    if is_within(lock_path, repo):
        raise RuntimeError('Recovery lock file must stay outside the repository')
    lock_fd = os.open(lock_path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    try:
        try:
            fcntl.flock(lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise SystemExit('Another R5 receipt-recovery run already holds .denta-r5-recovery.lock')

        validated_summary = validate_summary_path(repo, os.environ.get('DENTA_R5_SUMMARY_PATH'))
        harness_hashes = collect_hashes(repo, HARNESS_FILES)
        source_hashes = collect_hashes(repo, SOURCE_FILES)
        if source_hashes[CANDIDATE_MIGRATION] != CANDIDATE_MIGRATION_SHA256:
            raise SystemExit(
                f'Candidate migration SHA-256 mismatch: expected {CANDIDATE_MIGRATION_SHA256}, '
                f'got {source_hashes[CANDIDATE_MIGRATION]}'
            )
        pre_release_bytes = (
            pre_release_migration_bytes(repo)
            if 'incompatible-2417a4bf' in phases
            else None
        )
        git_meta = git_metadata(repo)
        started = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime())

        results: dict[str, dict] = {}
        for phase in phases:
            print(f'=== R5 receipt-recovery phase: {phase} ===', flush=True)
            results[phase] = _run_phase(
                phase,
                repo,
                isolate_mod,
                source,
                baseline['donor'],
                pre_release_bytes,
                harness_hashes[TEST_FILE],
                source_hashes[CANDIDATE_MIGRATION],
            )
            print(json.dumps(results[phase], indent=2), flush=True)

        summary = {
            'mode': flag,
            'phases': list(phases),
            **git_meta,
            'base_ref': BASE_REF,
            'pre_release_ref': PRE_RELEASE_REF,
            'pre_release_migration_sha256': PRE_RELEASE_SHA256,
            'candidate_migration_sha256': source_hashes[CANDIDATE_MIGRATION],
            'donor_fingerprint': baseline['donor'],
            'source_hashes': source_hashes,
            'harness_hashes': harness_hashes,
            'started_utc': started,
            'finished_utc': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
            'donor_unchanged': True,
            'caveats': {
                'clean': (
                    'Assisted bootstrap when stock provision_test_db.php --reset stops at '
                    'WidenTreatmentTypeStorage.php:17: re-verifies ownership in a new session, '
                    'applies staged CreateClinicEmployeePayees prerequisite, then continues pending migrations without reset.'
                ),
                'upgrade': (
                    'Reconstructed main horizon (2026-12-20-000001) snapshotted with candidate readers; '
                    'original later rows use direct SQL inserts with manual invoice updates, plus one real routed '
                    'ordinary payment posted through /finance/store while receiptLinksEnabled=false.'
                ),
                'incompatible-2417a4bf': (
                    'Draft pre-release schema 2417a4bf must be refused without DDL changes or writes.'
                ),
            },
            'results': results,
        }
        summary_path = allocate_summary_path(repo, validated_summary, flag)
        write_private_json(summary_path, summary)
        print(f'R5 recovery report written to {summary_path}', flush=True)
        return summary_path
    finally:
        os.close(lock_fd)
