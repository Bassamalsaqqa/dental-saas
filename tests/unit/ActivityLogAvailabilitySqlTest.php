<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Models\ActivityLogModel;
use Config\Database;
use Scripts\TestDatabasePreflight;
use Tests\Support\PhaseBFixture;

require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

/**
 * Guarded MariaDB integration tests for ActivityLogModel::availableRecords() and
 * /activity-log/{api,export} isolation across finance, finance_transfer, foreign,
 * unknown, and restricted-role cases. Run only via scripts/safe_test_runner.php.
 */
final class ActivityLogAvailabilitySqlTest extends PhaseBFixture
{
    private int $restrictedActor;
    private string $restrictedEmail;
    private int $restrictedRole;
    private int $foreignPatient;
    private int $localTransferId;
    private int $localCompTransferId;
    private int $foreignTransferId;
    private int $unknownTransferId;
    private int $localFinanceId;
    private int $foreignFinanceId;
    private int $unknownFinanceId;
    private int $localPaymentId;

    protected function setUp(): void
    {
        \Config\Services::resetSingle('settings');
        $config = new Database();
        $errors = TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default);
        if ($errors || $config->defaultGroup !== 'tests') {
            throw new \RuntimeException('Isolated tests configuration required.');
        }
        $db = Database::connect('tests');
        $liveErrors = TestDatabasePreflight::validateLiveConnection($db);
        if ($liveErrors) {
            throw new \RuntimeException(implode('; ', $liveErrors) . ' [configured tests port ' . (string) $config->tests['port'] . ']');
        }
        $ownership = TestDatabasePreflight::verifyOwnershipForReset($db);
        if (!$db->tableExists('_test_db_marker') || !$ownership['allowed']) {
            throw new \RuntimeException($ownership['reason']);
        }
        foreach (['finance_liquidity_transfers', 'finances', 'finance_payments', 'activity_logs'] as $table) {
            if (!$db->tableExists($table)) {
                throw new \RuntimeException("Required schema table missing: {$table}");
            }
        }
        parent::setUp();

        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json' => '{"exports":{"enabled":true}}',
        ]);
        $this->setting('currency', 'ILS');
        $this->grantModuleAction($this->role, 'activity_log', 'view');
        $this->grantModuleAction($this->role, 'finance', 'view');

        $this->restrictedActor = $this->newUser('LogOnly');
        $this->restrictedEmail = (string) $this->db->table('users')->where('id', $this->restrictedActor)->get()->getRow('email');
        $this->db->table('roles')->insert([
            'name' => $this->prefix . '_logonly',
            'slug' => $this->prefix . '_logonly',
            'clinic_id' => $this->clinic,
            'is_active' => 1,
            'is_system' => 0,
            'created_by' => $this->actor,
        ]);
        $this->restrictedRole = (int) $this->db->insertID();
        $this->grantModuleAction($this->restrictedRole, 'activity_log', 'view');
        $this->membership($this->restrictedActor, $this->clinic, $this->restrictedRole);

        $this->db->table('patients')->insert([
            'clinic_id' => $this->otherClinic,
            'patient_id' => $this->prefix . '_foreign',
            'first_name' => 'Foreign',
            'last_name' => 'Synthetic',
            'gender' => 'other',
            'status' => 'active',
            'created_by' => $this->actor,
        ]);
        $this->foreignPatient = (int) $this->db->insertID();

        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            $clinics = [$this->clinic, $this->otherClinic];
            foreach (['finance_payments', 'finance_liquidity_transfers', 'finances', 'activity_logs'] as $table) {
                if ($this->db->tableExists($table) && $this->db->fieldExists('clinic_id', $table)) {
                    $this->db->table($table)->whereIn('clinic_id', $clinics)->delete();
                }
            }
            if (isset($this->restrictedRole)) {
                $this->db->table('role_permissions')->where('role_id', $this->restrictedRole)->delete();
                $this->db->table('roles')->where('id', $this->restrictedRole)->delete();
            }
        }
        parent::tearDown();
    }

    public function testAvailableRecordsIsolatesTransfersAndFinanceByClinic(): void
    {
        $model = new ActivityLogModel($this->db);
        $rows = [
            ['entity_type' => 'finance_transfer', 'entity_id' => $this->localCompTransferId],
            ['entity_type' => 'finance_transfer', 'entity_id' => $this->foreignTransferId],
            ['entity_type' => 'finance_transfer', 'entity_id' => $this->unknownTransferId],
            ['entity_type' => 'finance_transfer', 'entity_id' => 0],
            ['entity_type' => 'finance_transfer', 'entity_id' => null],
            ['entity_type' => 'finance', 'entity_id' => $this->localFinanceId],
            ['entity_type' => 'finance', 'entity_id' => $this->foreignFinanceId],
            ['entity_type' => 'finance', 'entity_id' => $this->unknownFinanceId],
        ];

        $links = ['finance' => 'https://fixture.invalid/finance/', 'finance_transfer' => 'https://fixture.invalid/finance/transfers'];
        $localAvailable = $model->availableRecords($this->clinic, $rows, $links);
        self::assertSame([$this->localCompTransferId => $this->localCompTransferId], array_map('intval', $localAvailable['finance_transfer'] ?? []));
        self::assertSame([$this->localFinanceId => $this->localFinanceId], array_map('intval', $localAvailable['finance'] ?? []));

        // Foreign clinic sees only its own records, never the active clinic's records.
        $foreignAvailable = $model->availableRecords($this->otherClinic, $rows, $links);
        self::assertSame([$this->foreignTransferId => $this->foreignTransferId], array_map('intval', $foreignAvailable['finance_transfer'] ?? []));
        self::assertSame([$this->foreignFinanceId => $this->foreignFinanceId], array_map('intval', $foreignAvailable['finance'] ?? []));

        // Without finance_transfer permission link, no transfer lookup/resolution occurs.
        $financeOnly = $model->availableRecords($this->clinic, $rows, ['finance' => 'https://fixture.invalid/finance/']);
        self::assertArrayNotHasKey('finance_transfer', $financeOnly);
        self::assertSame([$this->localFinanceId => $this->localFinanceId], array_map('intval', $financeOnly['finance'] ?? []));
    }

    private function exportedCsv(string $query = ''): string
    {
        $response = $this->get('/activity-log/export' . $query);
        $response->assertStatus(200);
        self::assertStringStartsWith('text/csv', $response->response()->getHeaderLine('Content-Type'));
        return (string) $response->response()->getBody();
    }

    public function testActivityPermissionWithoutPlanExportGrantCannotExport(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update(['features_json'=>'{}']);
        $this->login('en');
        foreach (['', '?format=readable'] as $format) {
            $result = $this->withSession(session()->get())->get('/activity-log/export' . $format);
            $result->assertRedirectTo(base_url('activity-log'));
            self::assertSame('', $result->response()->getHeaderLine('Content-Disposition'));
        }
    }

    public function testAuthorizedRoleSeesOnlyClinicOwnedTransferAndFinanceDetailsInApiAndCsv(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $this->withSession(session()->get())->withHeaders(['Accept-Language' => $locale]);
            $api = $this->get('/activity-log/api?limit=100&offset=0');
            $api->assertStatus(200);
            $payload = json_decode((string) $api->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($payload['success']);
            $byEntity = $this->indexActivities($payload['activities']);

            // Foreign clinic's own activity row is never returned.
            self::assertArrayNotHasKey("finance_transfer:{$this->foreignTransferId}:transfer_create", $byEntity);

            // Local compensating transfer: full safe details + /finance/transfers link + IPv6, no private keys.
            $localTrf = $byEntity["finance_transfer:{$this->localCompTransferId}:transfer_reverse"];
            self::assertSame('2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd', $localTrf['ip_address']);
            self::assertSame(base_url('finance/transfers'), $localTrf['entity_url'] ?? null);
            self::assertStringContainsString('300.00 ILS', $localTrf['title']);
            self::assertSame((string) $this->localTransferId, $localTrf['details'][lang('ActivityLog.originalTransfer', [], $locale)] ?? null);
            self::assertSame((string) $this->localCompTransferId, $localTrf['details'][lang('ActivityLog.compensatingTransfer', [], $locale)] ?? null);
            self::assertSame('2026-12-20', $localTrf['details'][lang('ActivityLog.originalDate', [], $locale)] ?? null);
            self::assertSame('2026-12-22', $localTrf['details'][lang('ActivityLog.effectiveDate', [], $locale)] ?? null);
            self::assertSame('Wrong account selected', $localTrf['details'][lang('ActivityLog.enteredReason', [], $locale)] ?? null);

            // Local finance receipt_release: details + /finance/{id} link + invalid IP suppressed.
            $localFin = $byEntity["finance:{$this->localFinanceId}:receipt_release"];
            self::assertSame('', $localFin['ip_address']);
            self::assertSame(base_url('finance/' . $this->localFinanceId), $localFin['entity_url'] ?? null);
            self::assertStringContainsString('120.00 ILS', $localFin['title']);
            self::assertSame('2026-12-01', $localFin['details'][lang('ActivityLog.originalReceiptDate', [], $locale)] ?? null);
            self::assertSame('2026-12-03', $localFin['details'][lang('ActivityLog.effectiveDate', [], $locale)] ?? null);
            self::assertSame('120.00 ILS', $localFin['details'][lang('ActivityLog.availableAfter', [], $locale)] ?? null);
            self::assertSame('150.00 ILS', $localFin['details'][lang('ActivityLog.invoice', [], $locale) . ' #' . $this->localFinanceId . ' · ' . lang('ActivityLog.after', [], $locale)] ?? null);
            self::assertSame('Unlinked receipt', $localFin['details'][lang('ActivityLog.enteredReason', [], $locale)] ?? null);

            // Legacy payment enriched from clinic-owned finance_payments row.
            $legacyPay = $byEntity["finance:{$this->localFinanceId}:payment"];
            self::assertStringContainsString('45.00 ILS', $legacyPay['title']);

            // Foreign and unknown references logged in active clinic must fail closed (no details, no link).
            foreach ([
                "finance_transfer:{$this->foreignTransferId}:transfer_reverse",
                "finance_transfer:{$this->unknownTransferId}:transfer_reverse",
                "finance:{$this->foreignFinanceId}:receipt_release",
                "finance:{$this->unknownFinanceId}:receipt_release",
            ] as $key) {
                self::assertArrayHasKey($key, $byEntity);
                self::assertSame([], $byEntity[$key]['details']);
                self::assertArrayNotHasKey('entity_url', $byEntity[$key]);
            }

            $encodedApi = json_encode($payload, JSON_THROW_ON_ERROR);
            $readableCsv = $this->exportedCsv('?format=readable');
            $standardCsv = $this->exportedCsv();
            foreach ([$encodedApi, $readableCsv, $standardCsv] as $output) {
                foreach (['PRIVATE-KEY', 'PRIVATE-HASH', 'PRIVATE-NOTE', '777.00', '888.00', '555.00', '666.00', 'FOREIGN-TRF', 'FOREIGN-FIN', 'UNKNOWN-TRF', 'UNKNOWN-FIN'] as $forbidden) {
                    self::assertStringNotContainsString($forbidden, $output);
                }
            }
            self::assertStringContainsString('300.00 ILS', $readableCsv);
            self::assertStringContainsString('120.00 ILS', $readableCsv);
            self::assertStringContainsString('45.00 ILS', $readableCsv);
            self::assertStringContainsString('Wrong account selected', $readableCsv);
            self::assertStringContainsString('Unlinked receipt', $readableCsv);
            self::assertStringContainsString('2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd', $readableCsv);
        }
    }

    public function testRestrictedRoleWithoutFinanceViewSeesNoFinancialDetailsOrLinks(): void
    {
        foreach (['en', 'ar'] as $locale) {
            ApiRuntimeContext::clear();
            session()->set([
                'user_id' => $this->restrictedActor,
                'identity' => $this->restrictedEmail,
                'active_clinic_id' => $this->clinic,
                'global_mode' => false,
                'ui_locale' => $locale,
                'is_impersonating' => false,
            ]);
            $this->withSession(session()->get())->withHeaders(['Accept-Language' => $locale]);

            $api = $this->get('/activity-log/api?limit=100&offset=0');
            $api->assertStatus(200);
            $payload = json_decode((string) $api->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($payload['success']);
            foreach ($payload['activities'] as $activity) {
                self::assertSame([], $activity['details']);
                self::assertArrayNotHasKey('entity_url', $activity);
            }

            $encodedApi = json_encode($payload, JSON_THROW_ON_ERROR);
            $readableCsv = $this->exportedCsv('?format=readable');
            $standardCsv = $this->exportedCsv();
            foreach ([$encodedApi, $readableCsv, $standardCsv] as $output) {
                foreach ([
                    '300.00', '120.00', '45.00', '150.00', '30.00', '777.00', '888.00', '555.00', '666.00',
                    'Wrong account selected', 'Unlinked receipt',
                    'FOREIGN-TRF', 'FOREIGN-FIN', 'UNKNOWN-TRF', 'UNKNOWN-FIN',
                    'PRIVATE-KEY', 'PRIVATE-HASH', 'PRIVATE-NOTE',
                ] as $leak) {
                    self::assertStringNotContainsString($leak, $output);
                }
            }
            self::assertStringContainsString('2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd', $readableCsv);
        }
    }

    private function seedFixtures(): void
    {
        $now = '2026-12-22 10:00:00';
        $this->db->table('finance_liquidity_transfers')->insert([
            'clinic_id' => $this->clinic, 'from_account' => 'safe_cash', 'to_account' => 'bank',
            'amount' => '300.00', 'transfer_date' => '2026-12-20', 'transfer_type' => 'cash_deposit_to_bank',
            'notes' => 'PRIVATE-NOTE', 'related_finance_id' => null, 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->localTransferId = (int) $this->db->insertID();

        $this->db->table('finance_liquidity_transfers')->insert([
            'clinic_id' => $this->clinic, 'from_account' => 'bank', 'to_account' => 'safe_cash',
            'amount' => '300.00', 'transfer_date' => '2026-12-22', 'transfer_type' => 'internal_transfer',
            'notes' => 'PRIVATE-NOTE', 'related_finance_id' => null, 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->localCompTransferId = (int) $this->db->insertID();

        $this->db->table('finance_liquidity_transfers')->insert([
            'clinic_id' => $this->otherClinic, 'from_account' => 'safe_cash', 'to_account' => 'bank',
            'amount' => '777.00', 'transfer_date' => '2026-12-20', 'transfer_type' => 'cash_deposit_to_bank',
            'notes' => 'FOREIGN-TRF', 'related_finance_id' => null, 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->foreignTransferId = (int) $this->db->insertID();
        $this->unknownTransferId = $this->foreignTransferId + 10000;

        $this->localFinanceId = $this->insertFinance($this->clinic, $this->patient, '120.00', '2026-12-01');
        $this->foreignFinanceId = $this->insertFinance($this->otherClinic, $this->foreignPatient, '888.00', '2026-12-01');
        $this->unknownFinanceId = $this->foreignFinanceId + 10000;

        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $this->localFinanceId,
            'amount' => '45.00', 'currency' => 'ILS', 'amount_original' => '45.00', 'exchange_rate' => '1',
            'type' => 'payment', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'payment_date' => '2026-12-01', 'created_by' => $this->actor, 'created_at' => $now,
        ]);
        $this->localPaymentId = (int) $this->db->insertID();

        $logs = [
            [$this->clinic, 'finance_transfer', $this->localCompTransferId, 'transfer_reverse', '2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd', [
                'id' => $this->localCompTransferId, 'operation' => 'transfer_reverse',
                'original_transfer_id' => $this->localTransferId, 'compensating_transfer_id' => $this->localCompTransferId,
                'original_transfer_date' => '2026-12-20', 'transfer_date' => '2026-12-22',
                'from_account' => 'bank', 'to_account' => 'safe_cash', 'amount' => '300.00',
                'transfer_type' => 'internal_transfer', 'booked_currency' => 'ILS',
                'reason' => 'Wrong account selected', 'request_key' => 'PRIVATE-KEY', 'input_hash' => 'PRIVATE-HASH',
            ]],
            [$this->clinic, 'finance', $this->localFinanceId, 'receipt_release', '0.0.0.0', [
                'source_finance_id' => $this->localFinanceId, 'link_id' => 77, 'booked_currency' => 'ILS',
                'amount' => '120.00', 'amount_base' => '120.00',
                'original_receipt_date' => '2026-12-01', 'business_date' => '2026-12-03',
                'available_before' => '0.00', 'available_after' => '120.00',
                'balances' => [$this->localFinanceId => ['before' => '30.00', 'after' => '150.00']],
                'reason' => 'Unlinked receipt', 'request_key' => 'PRIVATE-KEY', 'input_hash' => 'PRIVATE-HASH',
            ]],
            [$this->clinic, 'finance', $this->localFinanceId, 'payment', '198.51.100.42', [
                'receipt_id' => $this->localPaymentId, 'booked_currency' => 'ILS',
            ]],
            [$this->clinic, 'finance_transfer', $this->foreignTransferId, 'transfer_reverse', '198.51.100.77', [
                'id' => $this->foreignTransferId, 'original_transfer_id' => $this->foreignTransferId,
                'amount' => '777.00', 'booked_currency' => 'ILS', 'from_account' => 'bank', 'to_account' => 'safe_cash',
                'reason' => 'FOREIGN-TRF', 'request_key' => 'PRIVATE-KEY',
            ]],
            [$this->clinic, 'finance_transfer', $this->unknownTransferId, 'transfer_reverse', '198.51.100.78', [
                'id' => $this->unknownTransferId, 'original_transfer_id' => $this->unknownTransferId,
                'amount' => '555.00', 'booked_currency' => 'ILS', 'from_account' => 'bank', 'to_account' => 'safe_cash',
                'reason' => 'UNKNOWN-TRF', 'request_key' => 'PRIVATE-KEY',
            ]],
            [$this->clinic, 'finance', $this->foreignFinanceId, 'receipt_release', '198.51.100.79', [
                'source_finance_id' => $this->foreignFinanceId, 'amount' => '888.00', 'booked_currency' => 'ILS',
                'reason' => 'FOREIGN-FIN', 'request_key' => 'PRIVATE-KEY',
            ]],
            [$this->clinic, 'finance', $this->unknownFinanceId, 'receipt_release', '198.51.100.80', [
                'source_finance_id' => $this->unknownFinanceId, 'amount' => '666.00', 'booked_currency' => 'ILS',
                'reason' => 'UNKNOWN-FIN', 'request_key' => 'PRIVATE-KEY',
            ]],
            // Foreign clinic's own activity row must stay completely invisible to the active clinic.
            [$this->otherClinic, 'finance_transfer', $this->foreignTransferId, 'transfer_create', '198.51.100.90', [
                'id' => $this->foreignTransferId, 'amount' => '777.00', 'booked_currency' => 'ILS', 'notes' => 'FOREIGN-TRF',
            ]],
        ];

        foreach ($logs as [$clinicId, $entityType, $entityId, $action, $ip, $meta]) {
            $this->db->table('activity_logs')->insert([
                'clinic_id' => $clinicId, 'user_id' => $this->actor, 'action' => $action,
                'entity_type' => $entityType, 'entity_id' => $entityId, 'description' => $action,
                'ip_address' => $ip, 'metadata' => json_encode($meta, JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function insertFinance(int $clinicId, int $patientId, string $amount, string $date): int
    {
        $this->db->table('finances')->insert([
            'clinic_id' => $clinicId, 'patient_id' => $patientId, 'created_by' => $this->actor,
            'transaction_type' => 'payment', 'transaction_id' => bin2hex(random_bytes(8)),
            'currency' => 'ILS', 'exchange_rate' => '1', 'amount_original' => $amount,
            'total_amount' => $amount, 'amount' => $amount, 'amount_paid' => $amount, 'balance_due' => '0.00',
            'payment_status' => 'paid', 'transaction_date' => $date, 'paid_date' => $date,
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'created_at' => $date . ' 10:00:00',
        ]);
        return (int) $this->db->insertID();
    }

    private function grantModuleAction(int $roleId, string $module, string $action): void
    {
        $permission = $this->db->table('permissions')->where(['module' => $module, 'action' => $action])->get()->getRowArray();
        if (!$permission) {
            $this->db->table('permissions')->insert(['name' => ucfirst($action) . ' ' . $module, 'module' => $module, 'action' => $action]);
            $permission = ['id' => (int) $this->db->insertID()];
        }
        $this->db->table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permission['id'], 'granted' => 1]);
    }

    private function indexActivities(array $activities): array
    {
        $indexed = [];
        foreach ($activities as $activity) {
            $key = ($activity['entity_type'] ?? '') . ':' . ($activity['entity_id'] ?? '') . ':' . ($activity['action'] ?? '');
            $indexed[$key] = $activity;
        }
        return $indexed;
    }
}
