"""MARIADB_BASE=/path/to/private/usr python3 -B tests/regression/administrator/run.py"""
import json
import os
import re
from pathlib import Path
import shutil
import signal
import subprocess
import sys

here = Path(__file__).resolve().parent
sys.path.insert(0, str(here.parent/'perf-http'))
import isolate


def workspace(work, env):
    import collect
    pages = {
        'dashboard': ('Clinic work', 'عمل العيادة'),
        'appointments': ('Your appointment desk', 'مواعيد العيادة'),
        'appointments?view=all&status=recent_missed': ('Your appointment desk', 'مواعيد العيادة'),
        'patients': ('Patient Registry', 'سجل المرضى'),
        'examinations': ('Examination Management', 'إدارة الفحوصات'),
        'treatments': ('Treatment Management', 'إدارة العلاجات'),
        'prescriptions': ('Prescription Management', 'إدارة الوصفات'),
        'finance': ('Money &amp; billing', 'المالية والفواتير'),
        'finance/transfers': ('Money Moves', 'حركة الأموال'),
        'finance/statements': ('Account statements', 'كشوف الحسابات'),
        'finance/create': ('Create Transaction', 'إنشاء المعاملة'),
        'finance/expenses/create': ('Record bill', 'تسجيل فاتورة'),
        'inventory/create': ('Add Item', 'إضافة صنف'),
        'inventory': ('Inventory', 'المخزون'),
        'inventory/templates': ('Template Catalog', 'كتالوج القوالب'),
        'inventory/usage': ('Inventory Usage', 'استخدام المخزون'),
        'inventory/usage-history': ('Usage History', 'سجل الاستخدام'),
        'inventory/movements': ('Movements', 'الحركات'),
        'inventory/low-stock': ('Low Stock Items', 'الأصناف منخفضة المخزون'),
        'inventory/expired': ('Expired Items', 'الأصناف المنتهية'),
        'inventory/reorder-list': ('Reorder List', 'قائمة إعادة الطلب'),
        'providers': ('Suppliers &amp; providers', 'الموردون ومقدمو الخدمة'),
        'reports': ('Reports', 'التقارير'),
        'users': ('User Management', 'إدارة المستخدمين'),
        'roles': ('Role Management', 'إدارة الأدوار'),
        'users/create': ('Create New User', 'إنشاء مستخدم جديد'),
        'roles/create': ('Create New Role', 'إنشاء دور جديد'),
        'notifications/ledger': ('Message delivery', 'سجل تسليم الرسائل'),
        'activity-log': ('Activity Log', 'سجل النشاط'),
        'profile': ('Profile Management', 'إدارة الملف الشخصي'),
        'settings': ('Settings', 'الإعدادات'),
        'settings?tab=communications&subtab=whatsapp': ('Settings', 'الإعدادات'),
        'settings?tab=hours': ('Settings', 'الإعدادات'),
        'settings/channels': ('Settings', 'الإعدادات'),
        'patient/create': ('Register New Patient', 'تسجيل مريض جديد'),
        'appointment/create': ('New Appointment', 'موعد جديد'),
        'appointment/calendar': ('Appointment Calendar', 'تقويم المواعيد'),
        'examination/create': ('New Examination', 'فحص جديد'),
        'treatment/create': ('Create New Treatment', 'إنشاء علاج جديد'),
        'prescription/create': ('New Prescription', 'وصفة جديدة'),
        'odontogram': ('Dental charts', 'مخططات الأسنان'),
    }
    tables = ['inventory/getUsageHistoryData', 'inventory/getLowStockData']
    env['WORKSPACE_PAGES'] = ' '.join([page for page in pages if '?' not in page] + tables)
    isolate.web(env)
    isolate.identity(isolate.web_port)
    client = collect.Client(work, env)
    client.setup()
    for language, direction in [('en', 'ltr'), ('ar', 'rtl')]:
        client.request('/language/switch/' + language)
        for page, titles in pages.items():
            stats, html = client.request('/' + page)
            assert stats['status'] == 200 and stats['errors'] == 0, (page, language, stats)
            assert f'<html lang="{language}" dir="{direction}">' in html and '<main' in html, (page, language)
            heading = re.search(r'<h1\b[^>]*>([^<]*)', html)
            assert heading and heading[1].strip() == titles[int(language == 'ar')], (page, language)
            assert 'ForeignSentinel' not in html, (page, language)
            if page == 'inventory' and os.environ.get('DENTA_STOCK_BROWSER') == '1':
                subprocess.run(['node', here/'StockRollover.cjs'], input=html, text=True, check=True, timeout=20)
            if page == 'inventory/low-stock':
                assert 'data-low-stock-source="' + collect.origin + '/inventory/getLowStockData"' in html
            if page == 'inventory/usage-history':
                assert 'data-usage-history-source="' + collect.origin + '/inventory/getUsageHistoryData"' in html
            if page.endswith('recent_missed'):
                assert 'value="recent_missed" selected' in html
            if page.startswith('settings'):
                tab = {'settings': 'clinic', 'settings/channels': 'communications&subtab=channels'}.get(page, page.partition('tab=')[2])
                assert re.search(r'settings[?]tab=' + re.escape(tab) + r'"\s+aria-current="page"', html), page
                assert ('data-wa-attempt' in html) == page.endswith('whatsapp'), page
            if page == 'dashboard':
                evidence = work/'staff-check'
                assert json.loads(evidence.read_text()) == [True, True]
                evidence.unlink()
        for table in tables:
            stats, body = client.request('/' + table + '?draw=17&start=0&length=5&search%5Bvalue%5D=ForeignSentinel')
            assert stats['status'] == 200 and stats['errors'] == 0, table
            result = json.loads(body)
            assert result['draw'] == 17 and result['recordsFiltered'] == 0 and result['data'] == [], table
        assert json.loads(client.request('/snapshot')[1]) == client.fixture
        print(language, len(pages), 'signed-in pages and staff selection passed')


traces = {'--trace-role': 'assign admin role disabled', '--trace-grant': 'assign grant'}
trace = traces.get(sys.argv[1]) if len(sys.argv) == 2 else None
if not trace and sys.argv[1:] not in ([], ['--routes'], ['--booking-race'], ['--history'], ['--workspace'], ['--workflows'], ['--registration'], ['--api'], ['--finance-boundary'], ['--dispatch'], ['--whatsapp'], ['--finance-csv'], ['--clinical-files'], ['--clinical-browser']):
    raise SystemExit('Usage: run.py [--routes|--booking-race|--history|--workspace|--workflows|--registration|--api|--finance-boundary|--dispatch|--whatsapp|--finance-csv|--clinical-files|--clinical-browser|--trace-role|--trace-grant]')

for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
    signal.signal(sig, isolate.cancel)
os.umask(0o077)
source = Path.home()/'.denta-dec12-perf-profile-cSjbt1dM'
baseline = json.loads((isolate.here/'mixed-v1-baseline/100-verified.json').read_bytes())
isolate.capacity()
isolate.donor(source)
assert shutil.disk_usage(source.parent).free > sum(p.stat().st_size for p in source.rglob('*')) + 512*1024**2
assert isolate.fingerprint(source/'data') == baseline['donor']
# A passing SQL preflight cannot establish physical datadir compatibility.
base = Path(os.environ['MARIADB_BASE']).resolve(strict=True)
version = (source/'data/mariadb_upgrade_info').read_text().strip()
binary = subprocess.check_output([base/'sbin/mariadbd', '--no-defaults', '--version'],
    env={'LD_LIBRARY_PATH': str(base/'lib/x86_64-linux-gnu')}, text=True, timeout=5)
if version != '11.8.6-MariaDB' or f' Ver {version}-' not in binary:
    raise SystemExit('Administrator donor requires matching MariaDB 11.8.6 runtime')
with isolate.profile(100, 'administrator', start_web=False) as (work, env, digest):
    assert digest == baseline['donor']
    isolate.identity(isolate.db_port)
    isolate.capacity()
    env.update(PROVIDER_DB_PID=env['PERF_PID'])
    command = ['php', 'vendor/phpunit/phpunit/phpunit', '--bootstrap', here/'bootstrap.php',
               '--fail-on-skipped', '--no-coverage', '--no-logging', '--do-not-cache-result',
               '--filter', 'testProfileDesignation|testAdministrator(Contention|TransactionBoundary|AuditRollback)|testControlPlaneAdministrator(Handoff|Restore|DisabledRestore)',
               'tests/unit/P0MembershipMutationReviewTest.php']
    if sys.argv[1:] == ['--workspace']:
        workspace(work, env)
    elif sys.argv[1:] == ['--routes']:
        # A framework error can render JSON and exit zero. Require the completion marker too.
        result = subprocess.run(['php', here/'RouteTargets.php', '--details'], cwd=isolate.repo, env=env,
                                capture_output=True, text=True, timeout=60)
        if result.returncode or not result.stderr.endswith('Route targets verified\n'):
            raise RuntimeError(result.stderr or 'Route inventory did not complete')
        print(result.stdout, end='')
        print(result.stderr, file=sys.stderr, end='')
    elif trace:
        env['ADMIN_WAIT_TRACE'] = '1'
        command[command.index('--filter') + 1] = f'/::testAdministratorContention with data set "{trace}"$/'
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--booking-race']:
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', 'tests/unit/PhaseBConcurrencyTest.php']
    elif sys.argv[1:] == ['--workflows']:
        suites = ('ClinicalHandoffWorkflowHttp', 'ClinicalProcedureLifecycleService',
                  'ClinicalDocumentationQueueService', 'AcceptedTreatmentQueueService',
                  'AppointmentCheckoutService', 'AppointmentReschedulabilityPolicy', 'InventoryMovementLedger', 'ReportPaging',
                  'Issue29PostCommitAndSlotAdvice')
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', *(f'tests/unit/{name}Test.php' for name in suites)]
        command[1] = 'scripts/safe_test_runner.php'
    elif sys.argv[1:] == ['--history']:
        command[1] = 'scripts/safe_test_runner.php'
        command[command.index('--filter') + 1] = 'testProfileAndFullEditProtectClinicalEvidence|testUnrelatedExamEditPreservesEarlierNarrative'
        command[-1] = 'tests/unit/PatientWorkflowRoutingHttpTest.php'
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--registration']:
        # The audit fault case installs a trigger. Select only the DML scenarios.
        command[1] = 'scripts/safe_test_runner.php'
        command[command.index('--filter') + 1] = (
            '/::test(?:InvalidNativeSubmissionReturnsRedirectAndInsertsZeroRows|'
            'ValidSaveOnlyCreatesExactlyOnePatientAndRedirects|'
            'ValidSaveAndBookCreatesExactlyOnePatientAndRedirectsToAppointmentCreate|'
            'SharedPhoneNeedsReviewOnlyForAuthorizedIntake|'
            'BookingPermissionLossAfterIntake|CreateOnlyIntakeAfterPermissionLoss|'
            'QuickIntakeAjaxValidationFailureReturnsJson|AppApiV1ValidationFailureReturns422Json|'
            'FalseCommitAndRollbackFailureThroughRoutedPatientStoreEmitUncertainWithoutIdOrBooking)$/')
        command[-1] = 'tests/unit/PatientRegistrationNavigationRouteTest.php'
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--api']:
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', 'tests/unit/AppApiFoundationTest.php', 'tests/unit/AppApiPatientsTest.php']
    elif sys.argv[1:] in (['--finance-csv'], ['--finance-boundary']):
        # Other methods in this suite include DDL. Keep this selection exact.
        command[1] = 'scripts/safe_test_runner.php'
        command[command.index('--filter') + 1] = (
            '/::(?:testFinanceDocumentCsvBatchesAndCleanup|testFinanceCsvNativeDenialReplay|'
            'testFinanceCsvRoutesMatchEveryAnalysisPageAndReplay)$/')
        if sys.argv[1:] == ['--finance-boundary']:
            cases = (
                'testHistoricalRateFirstExpensePaymentOnEditAndReplay',
                'testLinkedRefundVoidAndClosePreserveBookedReceiptProofAndReplay',
                'testLedgerAndSupplierUseIndependentBookedUnits',
                'testSupplierDirectoryAndDetailUseTheSamePostedBalancesAsStatements',
                'testStrictClinicalSelectionsBeforeInvoiceFallback',
                'testOpenTreatmentChargeEditRepeatAndVoid',
                'testRoutedStockMovementEvidence',
                'testDoctorVisitStockInvoiceAndReceiptShareSourceRecords',
                'testStockReceiptBillHandoffDoesNotCreateDuplicateDocuments',
                'testUndatedExpenseIsUnknownAcrossWindowsUntilDatedOrSuperseded',
                'testCashConsumersUseDatedLegacyReceiptsRefundVoidAndExcludeNoncashAndTransfers',
                'testReceivableUsesDatedRefundVoidAndCreditEvidence',
            )
            command[command.index('--filter') + 1] = '/::(?:' + '|'.join(cases) + ')$/'
        command[-1] = 'tests/unit/FinanceSalaryWorkflowHttpTest.php'
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--whatsapp']:
        env['OFFLINE_WHATSAPP'] = '1'
        command = command[:command.index('--filter')] + [here/'OfflineWhatsAppSql.php']
    elif sys.argv[1:] == ['--dispatch']:
        env['OFFLINE_DISPATCH'] = '1'
        command = command[:command.index('--filter')] + [here/'OfflineDispatchSql.php']
    elif sys.argv[1:]:
        env['CLINICAL_HTTP'] = '1'
        isolate.web(env)
        isolate.identity(isolate.web_port)
        command = command[:command.index('--filter')] + ['tests/unit/ClinicalFileAuthorizationTest.php']
        if sys.argv[1] == '--clinical-browser':
            env.update(CLINICAL_BROWSER='1', NODE_PATH=os.environ['NODE_PATH'], CHROMIUM=os.environ['CHROMIUM'])
    if sys.argv[1:] not in (['--workspace'], ['--routes']):
        # Keep descendants inside the run's own process group, including on a PHPUnit timeout.
        with subprocess.Popen(command, cwd=isolate.repo, env=env, start_new_session=True) as suite:
            try:
                assert suite.wait(timeout=240) == 0
            finally:
                try:
                    os.killpg(suite.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
                else:
                    suite.wait(timeout=5)
                    raise RuntimeError('Administrator worker group did not exit cleanly')
    isolate.identity(isolate.db_port)
    isolate.checkpoint()
assert not work.exists() and not isolate.listeners(3307) and not isolate.listeners(57591)
