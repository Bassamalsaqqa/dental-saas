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
import receipt_recovery


def workspace_timings(env, render, language):
    """First and second request to a fresh PHP process, sharing the same warm synthetic SQL store."""
    import collect
    import statistics

    routes = (
        'dashboard', 'patients', 'patient/create', 'appointments', 'appointment/calendar',
        'appointment/create', 'examination/create', 'treatment/create', 'prescription/create', 'odontogram',
        'finance', 'finance/statements', 'finance/create', 'reports', 'providers',
        'inventory', 'inventory/expired', 'inventory/low-stock', 'settings?tab=hours',
        'settings?tab=communications&subtab=whatsapp',
    )
    for route in routes:
        samples = {'cold': [], 'warm': []}
        for _ in range(30):
            isolate.stop(isolate.web_port)
            isolate.web(env)
            cpu = Path('/proc') / str(isolate.children[isolate.web_port].pid) / 'schedstat'
            for group in samples.values():
                start = int(cpu.read_text().split()[0])
                row = render(route)
                elapsed = int(cpu.read_text().split()[0]) - start
                assert elapsed > 0
                collect.validate_row(row)
                group.append((row, elapsed / 1e6))
        for mode, group in samples.items():
            data = collect.summarize([row for row, _ in group])
            times = sorted(t for _, t in group)
            data['php_cpu_ms'] = [statistics.median(times), times[28], times[-1]]
            print(json.dumps(dict(route=route, lang=language, mode=mode, **data)), flush=True)


def workspace(work, env):
    import collect
    pages = {
        'dashboard': ('Clinic day', 'يوم العيادة'),
        'appointments': ('Your appointment desk', 'مواعيد العيادة'),
        'appointments?view=all&status=recent_missed': ('Your appointment desk', 'مواعيد العيادة'),
        'patients': ('Patient Registry', 'سجل المرضى'),
        'examinations': ('Examination Management', 'إدارة الفحوصات'),
        'treatments': ('Treatment Management', 'إدارة العلاجات'),
        'prescriptions': ('Prescription Management', 'إدارة الوصفات'),
        'finance': ('Money &amp; billing', 'المالية والفواتير'),
        'finance/transfers': ('Account transfers', 'تحويل بين الحسابات'),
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
        'profile': ('My profile', 'ملفي الشخصي'),
        'settings': ('Clinic Profile', 'ملف العيادة'),
        'settings?tab=communications&subtab=whatsapp': ('WhatsApp', 'واتساب'),
        'settings?tab=hours': ('Clinic hours &amp; booking', 'ساعات العيادة والحجز'),
        'settings/channels': ('Delivery status', 'حالة الإرسال'),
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
    if os.environ.get('DENTA_WORKSPACE_EDITOR') == '1':
        env['WORKSPACE_EDITOR'] = '1'
    isolate.web(env)
    isolate.identity(isolate.web_port)
    client = collect.Client(work, env)
    client.setup()
    check_actions = os.environ.get('DENTA_VALIDATE_ACTIONS') == '1'
    report_cases = {}
    if check_actions:
        assert env.get('WORKSPACE_EDITOR') == '1'
        from urllib.parse import urlencode
        for kind, extra in [('patients', {}), ('examinations', {'examination_type':'initial'}),
                            ('appointments', {'appointment_status':'cancelled'}), ('treatments', {'treatment_status':'active'})]:
            filters = dict(report_type=kind, patient_id=client.fixture['focus'], date_mode='custom',
                           custom_from='2026-12-01', custom_to='2026-12-14', **extra)
            target = 'reports?' + urlencode(filters)
            pages[target] = pages['reports']
            report_cases[target] = filters
    browser = os.environ.get('DENTA_WORKSPACE_BROWSER') == '1'
    screens = []
    for language, direction in [('en', 'ltr'), ('ar', 'rtl')]:
        client.request('/language/switch/' + language)
        def render(page, exercise=False):
            titles = pages[page]
            stats, html = client.request('/' + page)
            if page == 'inventory/usage' and env.get('WORKSPACE_EDITOR') != '1':
                # A viewer can review existing use but may not record a movement.
                assert stats['status'] == 302 and stats['errors'] == 0, (page, language, stats)
                return
            assert stats['status'] == 200 and stats['errors'] == 0, (page, language, stats)
            assert f'<html lang="{language}" dir="{direction}">' in html and '<main' in html, (page, language)
            heading = re.search(r'<h1\b[^>]*>([^<]*)', html)
            assert heading and heading[1].strip() == titles[int(language == 'ar')], (page, language)
            assert 'ForeignSentinel' not in html, (page, language)
            if check_actions and page.startswith('reports'):
                match = re.search(r'id="reports-ui-config">([^<]+)</script>', html)
                assert match and 'data-report-print' in html, (page, language)
                applied = json.loads(match[1])['filters']
                assert ('id="patientFilter"' in html) == (page != 'reports')
                for name, value in report_cases.get(page, {'report_type': 'overview'}).items():
                    assert str(applied[name]) == str(value), (page, language, name)
            if exercise and os.environ.get('DENTA_WORKSPACE_REFLOW') == '1':
                screens.append([language, page, html])
            if exercise and page == 'inventory' and (browser or os.environ.get('DENTA_STOCK_BROWSER') == '1'):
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
                if exercise and browser and page.endswith('whatsapp'):
                    subprocess.run(['node', here.parent/'WhatsAppClinicSettings.cjs', '--workspace', language],
                                   input=html, text=True, check=True, timeout=35)
            if page == 'dashboard':
                evidence = work/'staff-check'
                assert json.loads(evidence.read_text()) == [True, True]
                evidence.unlink()
            return dict(stats, ok=True)

        for page in pages:
            render(page, exercise=True)
        if os.environ.get('DENTA_WORKSPACE_TIMING') == '1':
            workspace_timings(env, render, language)
        for table in tables:
            stats, body = client.request('/' + table + '?draw=17&start=0&length=5&search%5Bvalue%5D=ForeignSentinel')
            assert stats['status'] == 200 and stats['errors'] == 0, table
            result = json.loads(body)
            assert result['draw'] == 17 and result['recordsFiltered'] == 0 and result['data'] == [], table
        assert json.loads(client.request('/snapshot')[1]) == client.fixture
        print(language, len(pages), 'signed-in pages and staff selection passed')
    return screens


traces = {'--trace-role': 'assign admin role disabled', '--trace-grant': 'assign grant'}
trace = traces.get(sys.argv[1]) if len(sys.argv) == 2 else None
recovery_flags = tuple([flag] for flag in receipt_recovery.MODES)
if not trace and sys.argv[1:] not in ([], ['--assistant'], ['--routes'], ['--receipt-links'], *recovery_flags, ['--platform'], ['--clinic-detail'], ['--role-names'], ['--preferences'], ['--chart'], ['--review'], ['--inventory-benchmark'], ['--inventory-baseline'], ['--booking-race'], ['--history'], ['--workspace'], ['--workflows'], ['--stock'], ['--clinical-money'], ['--journeys'], ['--registration'], ['--api'], ['--finance-boundary'], ['--adjustment'], ['--dispatch'], ['--whatsapp'], ['--finance-csv'], ['--provider-recovery'], ['--clinical-files'], ['--clinical-browser']):
    raise SystemExit('Usage: run.py [--assistant|--routes|--receipt-links|--receipt-recovery|--receipt-recovery-clean|--receipt-recovery-upgrade|--receipt-recovery-incompatible|--platform|--clinic-detail|--role-names|--preferences|--chart|--review|--inventory-benchmark|--inventory-baseline|--booking-race|--history|--workspace|--workflows|--stock|--clinical-money|--journeys|--registration|--api|--finance-boundary|--adjustment|--dispatch|--whatsapp|--finance-csv|--provider-recovery|--clinical-files|--clinical-browser|--trace-role|--trace-grant]')

for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
    signal.signal(sig, isolate.cancel)
os.umask(0o077)
source = Path.home()/'.denta-dec12-perf-profile-cSjbt1dM'
baseline = json.loads((isolate.here/'mixed-v1-baseline/100-verified.json').read_bytes())
if len(sys.argv) == 2 and sys.argv[1] in receipt_recovery.MODES:
    receipt_recovery.run_recovery(sys.argv[1], isolate, source, baseline)
    raise SystemExit(0)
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
        screens = workspace(work, env)
    elif sys.argv[1:] == ['--assistant']:
        import secrets
        env['assistant.synthetic'] = 'true'
        env['encryption.key'] = secrets.token_hex(32)
        command = command[:command.index('--filter')] + ['--fail-on-empty-test-suite', here/'OfflineAssistantSql.php']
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
    elif sys.argv[1:] in (['--inventory-benchmark'], ['--inventory-baseline']):
        env['INVENTORY_BENCHMARK'] = 'current'
        if sys.argv[1] == '--inventory-baseline':
            ref = 'a58e321e0d5a011902374950da8d48db789fcd24'
            env['INVENTORY_BENCHMARK'] = ref[:8]
            for path in ('app/Models/InventoryBatchModel.php', 'app/Controllers/Inventory.php'):
                with (work/'runtime'/Path(path).name).open('xb') as output:
                    subprocess.run(['git', 'show', f'{ref}:{path}'], cwd=isolate.repo,
                                   stdout=output, timeout=10, check=True)
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', here/'InventoryBenchmark.php']
    elif sys.argv[1:] == ['--receipt-links']:
        env['DENTA_RECEIPT_TEST'] = '1'
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + ['--fail-on-empty-test-suite', 'tests/unit/ReceiptAllocationTest.php']
    elif sys.argv[1:] == ['--platform']:
        cases = ('testRestoreUtcWindowWithCompetingRows', 'testDirectoryLabelUsesCanonicalPlatformAuthority',
                 'testPlatformProjectionPreservesDurationRules', 'testPlanRenamePreservesLegacyFlagsAndStaleEditorCannotWrite',
                 'testPlanRetriesIsolateTheDialogPageAndEditorAcrossTabsAndLanguages',
                 'testIndependentPlanCreatesReturnOnlyTheirOwnSavedRecord',
                 'testSubscriptionInvoiceReceipts', 'testSubscriptionInvoiceTabIsolation', 'testSubscriptionInvoiceLimitsAndEvidence',
                 'testSubscriptionInvoiceAtomicFailures', 'testSubscriptionInvoiceNumberingAndRetries',
                 'testSubscriptionInvoiceRaces', 'testPlanRequestRoutesInBothLocales',
                 'testPlanRequestDecisionsContendOnSameRowInBothDirections',
                 'testPlanRequestAuditFailureAndLostCommitAcknowledgement',
                 'testDirectStartRequiresReviewedSubscriptionSet',
                 'testDirectStartFromEmptyClinicRejectsStaleAndForeignReviews',
                 'testPlanRequestLockedAuthorityAndCompetingStart',
                 'testClinicStatusRejectsStaleReviewWithoutChangingClinicSubscriptionOrAudit',
                 'testLockedBoundaryClinicMutationsRollbackAndUncertainty',
                 'testLockedBoundaryHistoryAndIdentity',
                 'testLockedBoundaryRejectsReplacementWithIdenticalTokens',
                 'testPlatformAccountReviewAcrossTabs with data set #[01]',
                 'testPlatformAccountWithoutLogin with data set #[01]',
                 'testPlatformAccountProspectiveAuthority with data set #[01]',
                 'testActualRegisteredLoginAndClinicSelectRoutesToDashboard',
                 'testActualRegisteredControlPlaneImpersonationRouteToDashboard',
                 'testDirectoryPagesMatchStableFullSortAndReviewTargets',
                 'testPlatformDirectoryAccountReview', 'testPlatformStatusAuditFailure',
                 'testCreationCommitsCompleteOnboardingWithoutTenantContext',
                 'testRequiredModelFailuresRollBackAllWrites',
                 'testFailedDatabaseStatementCannotCommitEarlierWrites',
                 'testNestedCallRejectsWithoutCommittingCallerWork',
                 'testEmailCheckUsesAuthorizedControlPlaneRoute',
                 'testUnauthenticatedEmailCheckDoesNotDiscloseUsers',
                 'testExistingUserIsReusedWithoutPasswordOrProfileChanges',
                 'testDisabledUserAndSuperadminTargetsAreRejectedWithoutWrites',
                 'testInvalidEmailIsRejectedServerSideWithoutWrites',
                 'testAuthenticatedNonSuperadminCannotUseGlobalEmailCheck',
                 'testAuthorizedCreatePostCommitsAndRedirects',
                 'testEmailCheckDatabaseFailureReturnsSanitizedJson',
                 'testLocalizedFailureAndRenderedOnboardingJavaScript',
                 'testRetiredPlanCannotBeAssignedAfterAdministratorReview',
                 'testPlatformRoleFormsKeepTheChosenRecordAfterAnotherTabOpens',
                 'testSameNamePlanReviewAndRetirement', 'testQueueFailureWithNoRemainingPlan',
                 'testEmailLookupRequiresCreateAuthorityAndReturnsNoForeignProfile',
                 'testRoleDemotionImmediatelyRevokesOnlyThisClinicAndPreservesHistoricalGrant',
                 'testRemovingClinicAccessRequiresDeleteWhileStatusEditingRequiresEdit',
                 'testMembershipReactivationCannotEnableAnInvalidRole',
                 'testRoleEditPreservesDecisionIdsAndDatesAcrossDescriptionAndGrantChanges',
                 'testProtectedGlobalRoleRenameCannotClaimClinicIdentitiesOrBlockLegacyEdits',
                 'testOldMembershipFormsCannotRestorePriorAccessOrActOnAnotherClinic',
                 'testRoleOffersRejectChangedGrantsAcrossTenantFormsAndAliases',
                 'testReactivationChecksTheStoredRoleEvenWhenOnlyItsGrantsChanged',
                 'testPlatformMembershipReviewsProtectAddChangeAndRemove with data set #[01]',
                 'testExistingIdentityLinkingRequiresGenuineGlobalControlPlaneAndPreservesIdentity',
                 'testRealPlatformPostLinksPreservesAndReactivates with data set #[01]',
                 'testAddMembershipSuccessfullyLinksUserToClinicWithValidInputs',
                 'testAddMembershipPreventsDuplicateActiveMembershipWithoutIdentityChange',
                 'testAddMembershipReactivatesInactiveMembership',
                 'testAddMembershipRejectsMalformedClinicIdAndRoleId',
                 'testAddMembershipRejectsWrongScopeAndInactiveRoles',
                 'testClinicRoleEditRecoveryAndReopen with data set #[01]',
                 'testClinicRoleEditOnlyRedirect with data set #[01]',
                 'testUserManagementRendersMembershipOnlyFormsInEnglishAndArabic')
        command[command.index('--filter') + 1] = '/::(?:' + '|'.join(cases) + ')$/'
        command.extend(['tests/unit/ControlPlaneSuperAdminDisplayTest.php', here/'OfflinePlatformSql.php',
                        'tests/unit/PR1ReviewCorrectionRegressionTest.php', 'tests/unit/P0ReviewBoundaryAcceptanceTest.php',
                        here/'OfflinePlatformBillingSql.php', here/'OfflinePlatformDirectorySql.php',
                        'tests/unit/TenantDashboardSubscriptionTimezoneTest.php',
                        'tests/unit/ControlPlaneOnboardingBehaviorTest.php'])
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--clinic-detail']:
        # Only synthetic fixture DML and rendering. Exclude the migration and Node subprocess.
        cases = (
            'testGetControlPlaneClinicWithHealthyAdmin',
            'testGetControlPlaneClinicWithUnassignedAdmin',
            'testGetControlPlaneClinicWithDisabledAdmin',
            'testControlPlaneFilterFailsClosedWithoutGlobalMode',
            'testPostAssignAdminSucceeds',
            'testPostReplaceAdminWithDemote',
            'testPostReplaceAdminWithKeepRole',
            'testPostRestoreAdminSucceeds',
            'testShowRecoversGracefullyFromInvoiceQueryFailure',
            'testShowWithEmptyInvoicesRendersNormalEmptyState',
            'testRegistryAndDetailParityExplicitActiveDesignation',
            'testRegistryAndDetailParityDisabledAdminRetainsIdentity',
            'testRegistryAndDetailParityReactivatedUserWithInactiveMembership',
            'testRegistryAndDetailParityNoDesignationFallbackDeterministic',
            'testUserDetailContextualDesignateAdminSucceeds',
            'testUserDetailContextualDesignateAdminReplacesExistingAdminWithDemote',
            'testUserDetailContextualDesignateAdminRejectsCrossClinic',
            'testUserDetailContextualDesignateAdminRejectsDisabledUser',
            'testUserDetailContextualRestoreAdminSucceeds',
            'testSuspensionAndReactivationNeverAltersDesignatedAdminSetting',
            'testFallbackCandidateUserProfileShowsConfirmDesignationNotPrimaryAdmin',
            'testPostingConfirmDesignationPersistsSettingAndAuditWithoutDuplicatingMembership',
            'testViewingFallbackCandidatePerformsZeroMutationOnSettings',
            'testInactiveMembershipFallbackCandidateCannotBeDesignated',
            'testReplaceAdminFailsClosedOnOmittedEmptyZeroOrStaleExpectedAdminId',
            'testReplaceAdminFailsClosedOnMissingOrInvalidPreviousAdminAction',
            'testRestoreAdminFailsClosedOnOmittedOrMismatchedExpectedDesignatedAdminId',
            'testLocalizedUIAndAccessibleDialogContractInEnglishAndArabic',
            'testDesignateEndpointRejectsAlreadyDesignatedDegradedUserWithoutRestoring',
            'testReplaceAdminDemoteToStaffPreservesInactiveMembershipStatusViaController',
            'testLocalizedServiceOutcomeFlashMessagesInEnglishAndArabic',
            'testSubscriptionFeedbackIsolatedAcrossTabsAndLanguageSwitch',
            'testStartSubscriptionRejectsInvalidDurationWithZeroMutation',
            'testLateRequiredWriteFailureRollsBackTransactionEntirely',
            'testStartAndApproveSubscriptionsSucceedWithAtomicTransactions',
            'testExtendSubscriptionDetectsStaleConcurrentSubmissionAndRecomputesFromLockedState',
            'testUpdateSubscriptionDatesDetectsStaleConcurrentModification',
            'testStartSubscriptionRejectsInactivePlanWithZeroMutation',
            'testErrorResponsesNeverLeakRawExceptionTextInEnglishAndArabic',
            'testExtendSubscriptionMandatoryConcurrencyBoundary',
            'testCancelSubscriptionMandatoryConcurrencyBoundary',
            'testUpdateSubscriptionDatesMandatoryConcurrencyBoundary',
        )
        command[command.index('--filter') + 1] = '/::(?:' + '|'.join(cases) + ')$/'
        command[-1:] = ['tests/unit/ControlPlaneClinicDetailTest.php', 'tests/unit/TenantDashboardSubscriptionTimezoneTest.php']
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--role-names']:
        # The only mode that exercises the opted-in role name DDL. Always a fresh private copy.
        env['DENTA_ROLE_NAMES_TRIAL'] = '1'
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', here/'OfflineRoleNamesSql.php']
    elif sys.argv[1:] == ['--booking-race']:
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', 'tests/unit/PhaseBConcurrencyTest.php']
    elif sys.argv[1:] in (['--workflows'], ['--stock'], ['--clinical-money']):
        suites = ('ClinicalHandoffWorkflowHttp', 'PrescriptionWorkflow', 'PrescriptionIsolation', 'ClinicalProcedureLifecycleService',
                  'ClinicalDocumentationQueueService', 'AcceptedTreatmentQueueService',
                  'AppointmentCheckoutService', 'AppointmentReschedulabilityPolicy', 'InventoryMovementLedger', 'ReportPaging',
                  'Issue29PostCommitAndSlotAdvice', 'AppointmentScheduleAmendmentSql',
                  'ClinicalAppointmentContextService', 'DoctorIdentityWorkflow', 'ScheduleImpactWorkflow')
        if sys.argv[1:] == ['--stock']:
            suites = ('InventoryMovementLedger',)
        elif sys.argv[1:] == ['--clinical-money']:
            suites = ('ClinicalFinanceBridge', 'AppointmentCheckoutService')
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', *(f'tests/unit/{name}Test.php' for name in suites)]
        command[1] = 'scripts/safe_test_runner.php'
    elif sys.argv[1:] == ['--chart']:
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', 'tests/unit/ChartOutputHttpTest.php']
    elif sys.argv[1:] == ['--preferences']:
        classes = ('PhaseBSettings', 'ScheduleImpactWorkflow', 'ScheduleImpactIndependentReview', 'ClinicRoomLifecycle')
        methods = {
            'PR3IndependentTemporal': 'testEnglishArabicRecheckMarksOngoingAndNeverOffersItsReschedule',
            'TenantDashboardSubscriptionTimezone': 'testSettingsClinicSwitchRejectsStaleForms',
            'TenantBackupContainment': 'testOrdinarySettingsViewEnglishRendersManagedAdvisoryAndNoLegacyControls',
            'B09DiagnosticPrivacy': 'testSettingsModelAndControllerNeverLogRawSecretsOrSettingValues',
            'ReportAdmission': 'testMultipartLogoCannotSkipValidationOrFallThroughToRemoval',
        }
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', '--filter',
            '/(?:' + '|'.join(classes) + ')Test::test|::(?:' + '|'.join(methods.values()) + ')$/',
            *(f'tests/unit/{name}Test.php' for name in (*classes, *methods))]
    elif sys.argv[1:] == ['--review']:
        # Actual edit forms, conflicting tabs and failed validation. Keep the routed cases explicit.
        cases = (
            'testRoutedEnglishArabicNotesOnlyPreserveInactiveProviderAndCalendarIncludesEntireDay',
            'testPatientUpdateFailureDoesNotLogPatientPhiOrValidationValuesAndSuccessPreservesAudit',
            'testExaminationStoreSuccessPreservesAuditAndDoesNotLogClinicalPayload',
            'testExaminationStoreFailureLogsOnlySafeEventAndFieldKeysWithoutPayloadOrInputErrors',
            'testExaminationAjaxEndpointsRedactRawExceptionsAndPreserveLocalizedJsonContract',
            'testPatientListDebugAndStatsPathsNeverLogRecordsOrLeakExceptions',
            'testSettingsModelAndControllerNeverLogRawSecretsOrSettingValues',
            'testAppointmentCalendarEventsRedactsTraceAndRawExceptionWhilePreservingLocalizedContract',
            'testInventoryAndPrescriptionEndpointsRedactTracesDebugInfoAndRawSqlErrors',
            'testExaminationUpdateAndCompleteRedactSqlErrorsAndPreserveUserNotice',
            'testAppointmentCalendarEventsRedactsInArabicLocale',
            'testExaminationStoreRedactsConnectionErrorsFromFlashWhilePreservingFieldValidation',
            'testPatientStoreGuardedDbBoundarySafeRollbackAndDbErrorsRedaction',
            'testCalendarAndDataTablesEndpointsCatchThrowableErrorUnderDbDebugFalse',
            'testInventoryServicesSanitizeExceptionAndModelErrorDiagnostics',
            'testPatientStoreChecksTransactionOwnershipAuditWriteAndCommitConfirmation',
            'testNonAjaxStoreAndUpdateFlashSerializableErrorsWithoutClosureCrash',
            'testLockedLegacyEmptyAndNullChairUpdateAllowsNotesOnlyAndRejectsUnlockedOrForeign',
            'testPatientUpdateAndStoreFlashSerializableErrorsAndViewsConsumeThem',
            'testPatientRetryRefusesAnotherRecordAndDropsDraftAfterConcurrentEdit',
            'testPatientStoreAndUpdateValidationLocalizationAndStudioRenderingEnAr',
            'testIssue29ControllerAdviceUncertaintyAndDialogInitialDate',
        )
        suites = ('PR2SlotAdviceReview', 'PhaseBReviewScheduling', 'B09DiagnosticPrivacy', 'B03B04B05BookingAndValidation')
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', '--filter',
            '/PR2SlotAdviceReviewTest::test|::(?:' + '|'.join(cases) + ')$/',
            *(f'tests/unit/{name}Test.php' for name in suites)]
    elif sys.argv[1:] == ['--journeys']:
        # Keep this exact. Adjacent methods include legacy DDL and separate process harnesses.
        cases = (
            'testTenantRoleFormsAreTabBoundAndSelfEditsReturnToAnAccessibleScreen',
            'testOldRoleEditorCannotRestoreFinanceEvenAcrossValidationOrAnotherClinic',
            'testAccessValidationKeepsOnlyIdentityAndFocusInBothLanguages',
            'testProfileExplainsAccountScopeAndKeepsOnlyTheFourReviewedFieldsOnRetry',
            'testProfilePasswordChangeRequiresCurrentProofAndLeavesContactReviewIndependent',
            'testStaffRetryCannotReplacePersonalDetailsOrAnotherTab',
            'testCreationRetryRequiresANewSelectionAfterRoleChanges with data set #[0-3]',
            'testRoleReaderAndEditReturnRespectSeparateViewAndActionPermissions',
            'testPatientStatisticsUseOneQueryPerClinic',
            'testPatientWorkspaceUsesCurrentClinicPlanAndRosterAndCountsEveryTreatment',
            'testUploadRecoveryReturnsToSubmittedPatientAndTabOnly',
            'testPatientWhatsAppChangeKeepsWithdrawalsAndRejectsStaleContact',
            'testPrescriptionReassignmentChecksBothPatientsAndAudit',
            'testKioskMasksCollidingNamesOnOppositePages',
            'testExaminationCalendarIdentifiesOnlyReviewedRangeAndSignedRecords',
            'testEditRetryCompletionAndSigningRequireTheRenderedExamination',
            'testUnreviewedChangesCannotReachWriterOrSignatureEvenWithinOneSecond',
            'testMovedFinalCorrectionAndUnsignedNames',
            'testSignedArchiveAndReplay',
            'testDoctorLoginRosterQuotaAndDeparture with data set #[0-9]',
            'testStaleAdviceCannotOverrideMembershipOrRoomRetirement',
            'testStageRequiresTheReviewedBookingEvenWhenStatusIsUnchanged with data set #[0-3]',
            'testNonAjaxTransitionRedirectsToDashboard',
            'testIndependentSessionReplayReturns409',
            'testInvalidTransitionReturns422',
            'testValidLegacyCallerWithoutExpectedStatus',
            'testCompletionGuardRequiresCheckoutOverride',
            'testCompletionWithLongOverrideMetadataPreservation',
            'testReceptionHandoffThroughNoChargeCheckout with data set #[01]',
            'testMissedVisitRecoveryRebooksSamePatientOnce with data set #[0-3]',
            'testSameDayBookingFromPatient with data set #[01]',
            'testFourDuplicateNamedDoctorsHaveIndependentStableCapacity',
            'testCheckoutPreservesLinkedInvoiceAndReceipt with data set #[0-3]',
            'testContractDraftAndBaselineFailureAreAtomic',
            'testUnsignedAgreementPreservesFrozenPlanAndRejectsStaleEdits',
            'testStaleAppointmentRemovalRequiresFreshConfirmation',
            'testAppointmentRemovalLostAcknowledgementRequiresReview',
            'testStaffConsentPreservesReviewedContentAndExactRetry',
            'testJournalRecoveryDistinguishesRollbackFromCommittedSignature',
            'testConcurrentSameRequestPaymentReplaysOriginalReceipt',
            'testCompetingPaymentsRejectStaleSettlement',
        )
        suites = ('PatientWorkflowRoutingHttp', 'AppointmentTransitionRoutingHttp', 'ExaminationPrintHttp',
                  'ContractConsentWorkflow', 'FinanceSettlementConcurrency', 'PhaseBUpdatePreservation',
                  'P0MembershipMutationReview', 'PR3SameClinicSchedulingRace', 'ExaminationNoteGovernanceService')
        command[1] = 'scripts/safe_test_runner.php'
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', '--filter', '/::(?:' + '|'.join(cases) + ')$/',
            *(f'tests/unit/{name}Test.php' for name in suites)]
    elif sys.argv[1:] == ['--history']:
        command[1] = 'scripts/safe_test_runner.php'
        command[command.index('--filter') + 1] = (
            'testProfileAndFullEditProtectClinicalEvidence|testUnrelatedExamEditPreservesEarlierNarrative|'
            'testExamCompletionPreservesSavedNotes|testBearerPatientAndExaminationMutationBoundaries|'
            'testVisitToSignedNoteAndCorrection|testRemovalAliasesProtectRetainedHistory|'
            'testPatientDirectoryRemovalUsesOnlyTheReviewedRowAndDeletePermission|'
            'testPatientRemovalNeedsCurrentDetailsAndPreservesLinkedDenial|'
            'testExaminationRemovalUsesIndependentCurrentDetailsAcrossAliases|ActivityLogAvailabilitySqlTest::test')
        command[-1] = 'tests/unit/PatientWorkflowRoutingHttpTest.php'
        command.append('tests/unit/ActivityLogAvailabilitySqlTest.php')
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--registration']:
        # The audit fault case installs a trigger. Select only the DML scenarios.
        command[1] = 'scripts/safe_test_runner.php'
        command[command.index('--filter') + 1] = (
            '/::test(?:IntakeCannotFollowTheOperatorToAnotherClinic|InvalidNativeSubmissionReturnsRedirectAndInsertsZeroRows|'
            'NativeAndQuickRegistrationRetriesStayInTheirOwnTabs|RegistrationRetryCannotBeOpenedInAnotherClinic|'
            'ValidSaveOnlyCreatesExactlyOnePatientAndRedirects|'
            'ValidSaveAndBookCreatesExactlyOnePatientAndRedirectsToAppointmentCreate|'
            'SharedPhoneNeedsReviewOnlyForAuthorizedIntake|'
            'AssistedCsvRegistrationReconcilesConfirmedPatientsBySourceRow|'
            'BookingPermissionLossAfterIntake|CreateOnlyIntakeAfterPermissionLoss|'
            'QuickIntakeAjaxValidationFailureReturnsJson|AppApiV1ValidationFailureReturns422Json|'
            'FalseCommitAndRollbackFailureThroughRoutedPatientStoreEmitUncertainWithoutIdOrBooking)$/')
        command[-1] = 'tests/unit/PatientRegistrationNavigationRouteTest.php'
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--api']:
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', 'tests/unit/AppApiFoundationTest.php', 'tests/unit/AppApiPatientsTest.php']
    elif sys.argv[1:] == ['--adjustment']:
        env['ADJUSTMENT_FIXTURE'] = 'migration-47'
        command[1] = 'scripts/safe_test_runner.php'
        command[command.index('--filter') + 1] = '/::testAdjustmentSchemaAndPersistence$/'
        command[-1] = 'tests/unit/FinanceSalaryWorkflowHttpTest.php'
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] in (['--finance-csv'], ['--finance-boundary']):
        # Other methods in this suite include DDL. Keep this selection exact.
        command[1] = 'scripts/safe_test_runner.php'
        command[command.index('--filter') + 1] = (
            '/::(?:testFinanceDocumentCsvBatchesAndCleanup|testFinanceCsvNativeDenialReplay|'
            'testFinanceCsvRoutesMatchEveryAnalysisPageAndReplay)$/')
        if sys.argv[1:] == ['--finance-boundary']:
            cases = (
                'testInvoiceNoteRetryStaysOnItsDocumentAcrossLanguageSwitch',
                'testDirectPaymentRetrySeparatesTabsAndReturnsToPatient',
                'testHistoricalRateFirstExpensePaymentOnEditAndReplay',
                'testExpenseValidationRetryKeepsOriginalReviewAndRejectsStaleTabs',
                'testExpenseEditPreservesBookingAndRequiresExplicitRepresentablePayments',
                'testExpenseRetryAfterBaseChangeReturnsOriginalReceiptAndRejectsChangedTerms',
                'testTreatmentEditRejectsUnseenChargeOrUsage with data set #[01]',
                'testDiscountedInvoiceMixedMethodPartialReceiptsAndPrint',
                'testInvoiceEvidenceInBothLanguagesAndPrint',
                'testLinkedRefundVoidAndClosePreserveBookedReceiptProofAndReplay',
                'testVoidDuplicateRestoresInvoiceAndBlocksUnsupportedExcess',
                'testRefundRequiresAnExactReceiptAndCompatibleOutgoingAccountAfterReplay',
                'testProviderCutsPaymentAndHistoryUseRegisteredWriters',
                'testWebPrecisionIsCheckedAfterExactPaymentReplay',
                'testLegacyTreatmentPatientFollowsBilledAndUsageEvidence',
                'testLedgerAndSupplierUseIndependentBookedUnits',
                'testSupplierDirectoryAndDetailUseTheSamePostedBalancesAsStatements',
                'testStrictClinicalSelectionsBeforeInvoiceFallback',
                'testOpenTreatmentChargeEditRepeatAndVoid',
                'testRoutedStockMovementEvidence',
                'testDoctorVisitStockInvoiceAndReceiptShareSourceRecords with data set #[0-3]',
                'testStockReceiptBillHandoffDoesNotCreateDuplicateDocuments',
                'testUndatedExpenseIsUnknownAcrossWindowsUntilDatedOrSuperseded',
                'testCashConsumersUseDatedLegacyReceiptsRefundVoidAndExcludeNoncashAndTransfers',
                'testReceivableUsesDatedRefundVoidAndCreditEvidence',
                'testStatementPagesAndBatchesRetainFullScope',
                'testStatementsShareUnpaginatedDatedPositionsAndCurrencyEvidence',
                'testHistoricalBalancesAgainstIndependentExpectedDocumentsAndEvents',
                'testFinanceCreationRetriesSeparateTabsAndDialogTemplates',
                'testFinanceTransferAndIncomeRetriesUseTheirOwnRoutes',
                'testInvalidSalarySubmissionPreservesOldInputAndInsertsZeroPayments',
                'testZeroPartialSalaryCannotCreateAnObligationOrReceipt',
                'testProviderCreateRecoveryRequiresIntentionalPayment',
                'testProviderCreateRecoveryRejectsInterruptedRows',
                'testProviderCreateRecoveryIsScopedToPickerAndSession with data set #[0-5]',
                'testEmployeeSelectionIsExplicitAndSurvivesDeactivation',
                'testSalaryInitialStatesPersistWithDatedReceipts with data set "(?:unpaid|paid)"',
                'testStatementHeadingAndEligibilityShareAccountSnapshot',
                'testSalaryStatementSelectionSurvivesModalRefreshButCannotPayRenamedBill',
                'testTreasuryAndOwnerTotalsAtDatedCutoffs',
                'testTransferStoreRetryMismatchAndUnchangedExternalCash',
                'testTransferReversalRestoresBothLegsReplaysAndBlocksSecondActor',
                'testTransferReversalDeniesStaleUnauthorizedInactiveAndFutureDate',
                'testTransferTimezoneAndBookedUnitProvenance',
                'testTransferRollbackAndMigrationConstraints',
                'testTransferViewerEditorWithoutReportsSeesReversalButNotDrawer',
                'testTransferReversePreviewSameKeyCannotOverwriteChangedRevision',
                'testCreateBindsRenderedCurrencyButReplaysOriginalAfterChange',
                'testFinanceViewOnlyOverviewWithReportsDisabledKeepsOtherAuthoritiesDenied',
                'testDetailedFinanceReportPermissionDoesNotOverrideDisabledPlan',
                'testPreferenceChangeDoesNotRelabelRecordedBookingCurrency',
                'testStaleTreatmentRemovalRequiresFreshConfirmation',
                'testCompletionOwnsTransitionsAndActivity',
                'testStandaloneUsageAuditFailureRollsBackAllEvidence',
                'testMovementContractsAndTransactionOwnership',
                'testStockCostsAndUnconfirmedCommit',
            )
            command[command.index('--filter') + 1] = '/::(?:' + '|'.join(cases) + ')$/'
        command[-1] = 'tests/unit/FinanceSalaryWorkflowHttpTest.php'
        if sys.argv[1:] == ['--finance-boundary']:
            command.append('tests/unit/ClinicTreasuryReconciliationTest.php')
        command.insert(2, '--fail-on-empty-test-suite')
    elif sys.argv[1:] == ['--provider-recovery']:
        # Only synthetic HTTP submissions. Browser traffic is intercepted and served from this checkout.
        env.update(DENTA_CHARGE_BROWSER='local-assets', NODE_PATH=os.environ['NODE_PATH'], CHROMIUM=os.environ['CHROMIUM'])
        command[1] = 'scripts/safe_test_runner.php'
        command[command.index('--filter') + 1] = (
            '/::testProviderRecoveryBrowser with data set "(?:en|ar)-(?:390|820|1366)-'
            '(?:studioMethod|drawerMethod|interrupt|date|paymentOff|splitOff)"$/'
        )
        command[-1] = 'tests/unit/FinanceSalaryWorkflowHttpTest.php'
        # Each case launches a browser. Stop early if the local browser or asset bridge is unavailable.
        command[2:2] = ['--fail-on-empty-test-suite', '--stop-on-error', '--stop-on-failure']
    elif sys.argv[1:] == ['--whatsapp']:
        env['OFFLINE_WHATSAPP'] = '1'
        # These cases exercise local policy, contact and rejected submissions only.
        # Never select provider configuration or a valid review for an actual send here.
        cases = (
            'testSettingsTestWhatsAppChannelRequiresAjax',
            'testSettingsTestWhatsAppChannelRejectsMissingClinic',
            'testSettingsUpdateChannelConfigRejectsWhatsAppTenantTemplateMutation',
            'testPatientWhatsAppIdentityRequiresAjax',
            'testPatientWhatsAppIdentityRejectsInvalidNumber',
            'testPatientWhatsAppIdentityNormalizesAndSavesValidNumber',
            'testPatientWhatsAppIdentityRejectsMissingRevision',
            'testWhatsAppTenantPolicyPersistsTriggerToggles',
            'testControlPlaneRotateSecretRejectsKeyOutsideAllowlist',
            'testControlPlanePolicyAndEmergencyPauseUpsertTenantPolicy',
            'testControlPlaneReviewRequiresGlobalMode',
            'testControlPlaneSendTestRejectsInvalidClinicId',
            'testControlPlaneSendTestRejectsInvalidTemplateComponentsJsonBeforeEnqueue',
        )
        command = command[:command.index('--filter')] + [
            '--fail-on-empty-test-suite', '--filter', '/OfflineWhatsAppSql::test|::(?:' + '|'.join(cases) + ')$/',
            here/'OfflineWhatsAppSql.php', 'tests/unit/WhatsAppPhase5EndpointsTest.php']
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
    if 'INVENTORY_BENCHMARK' in env:
        measured = json.loads((work/'runtime/inventory-benchmark.json').read_text())
        assert [m['route'] for m in measured] == ['getInventoryData', 'getInventoryStats']
        assert all(m['build'] == env['INVENTORY_BENCHMARK'] and m['warm'] == 30 for m in measured)
    isolate.identity(isolate.db_port)
    isolate.checkpoint()
assert not work.exists() and not isolate.listeners(3307) and not isolate.listeners(57591)
if 'INVENTORY_BENCHMARK' in env:
    for record in measured:
        print(json.dumps(record))
if sys.argv[1:] == ['--workspace'] and screens:
    # Process only in memory, after retiring the HTTP and SQL fixture.
    subprocess.run(['node', here/'WorkspaceReflow.cjs'], input=json.dumps(screens),
                   text=True, check=True, timeout=240)
