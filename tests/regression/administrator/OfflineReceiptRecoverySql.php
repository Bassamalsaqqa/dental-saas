<?php

declare(strict_types=1);

use App\Database\Migrations\LinkStandaloneReceipts;
use App\Libraries\ApiRuntimeContext;
use App\Libraries\FormRetry;
use App\Libraries\StudioContext;
use App\Models\FinanceModel;
use App\Services\ClinicWorkflowFormatter;
use App\Services\FinanceCashReadService;
use App\Services\FinanceObligationReadService;
use App\Services\FinanceSettlementConflict;
use App\Services\FinanceStatementReadService;
use App\Services\InvoiceCorrectionMoney as Money;
use App\Services\InvoiceCorrectionReadService;
use App\Services\InvoiceCorrectionService;
use App\Services\ReceiptAllocation;
use App\Services\StandaloneReceiptProjection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Isolated PR #34 R5 recovery rehearsal suite.
 *
 * Run through the repository's isolated administrator runner (never a normal
 * shell DB). Each phase runs in its own fresh disposable MariaDB 11.8.6 copy
 * with full preflight, ownership, donor fingerprint and free-port checks:
 *
 *   MARIADB_BASE=/path/to/private/usr \
 *     python3 -B tests/regression/administrator/run.py --receipt-recovery
 *
 * Single-phase flags:
 *   --receipt-recovery-clean        -> testCleanSchemaBootstrapAndEmptyTableFallback
 *   --receipt-recovery-upgrade      -> testPopulatedBaseUpgradeRecoveryAndRepairForward
 *   --receipt-recovery-incompatible -> testIncompatiblePreRelease2417a4bfSchemaStopsBeforeWrites
 *
 * Optional DENTA_R5_SUMMARY_PATH must point outside the repository checkout;
 * otherwise the runner writes a fresh mode-0600 JSON report outside the repo.
 *
 * Phase notes:
 * - clean: Assisted bootstrap. When stock scripts/provision_test_db.php --reset
 *   stops at WidenTreatmentTypeStorage.php:17 (last migration 2026-10-28-120000),
 *   the runner re-verifies ownership in a new session, applies the missing staged
 *   CreateClinicEmployeePayees::up() prerequisite before LinkDoctorEmployees, and
 *   continues provision_test_db.php without --reset.
 * - upgrade: Reconstructed main horizon (migrations through 2026-12-20-000001)
 *   snapshotted with candidate readers. Original later rows use direct SQL
 *   inserts with manual invoice updates, plus one real routed ordinary payment
 *   posted through /finance/store while receiptLinksEnabled=false.
 * - incompatible-2417a4bf: Refuses pre-release draft migration 2417a4bf (loaded
 *   from git show into a private runtime file, SHA-256 verified) without altering
 *   DDL or existing rows.
 */
final class OfflineReceiptRecoverySql extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const PRE_RELEASE_MIGRATION_SHA256 = '9d98b4568bf7a65c582f5a6e769f40ee22a6c2642b98821edf8695edc23b23e7';
    private const CANDIDATE_MIGRATION_SHA256 = '7bd86ee5d465bed9dddd1cf9a5b3751a9bc6213d3788e2058c383753b083594b';
    private const BASE_CUTOFF_VERSION = '2026-12-20-000001';

    private ?bool $originalReceiptLinksEnabled = null;
    private array $createdFiles = [];
    private array $createdClinics = [];
    private array $createdUsers = [];
    private array $createdRoles = [];
    private ?int $createdPlan = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('PERF_WORKLOAD') !== 'administrator' || getenv('DENTA_R5_RECOVERY_TRIAL') !== '1') {
            $this->markTestSkipped('Run through tests/regression/administrator/run.py --receipt-recovery on an isolated disposable copy.');
        }
        \Config\Services::resetSingle('settings');
        require_once dirname(__DIR__, 3) . '/scripts/TestDatabasePreflight.php';
        require_once dirname(__DIR__) . '/provider-live/check.php';
        $dbConfig = new \Config\Database();
        $errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($dbConfig->tests, $dbConfig->default);
        if ($errors || $dbConfig->defaultGroup !== 'tests') {
            throw new \RuntimeException('Isolated tests configuration required: ' . implode('; ', $errors));
        }
        $this->db = \Config\Database::connect('tests');
        $liveErrors = \Scripts\TestDatabasePreflight::validateLiveConnection($this->db);
        if ($liveErrors) {
            throw new \RuntimeException(implode('; ', $liveErrors));
        }
        $ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($this->db);
        if (!$this->db->tableExists('_test_db_marker') || !$ownership['allowed']) {
            throw new \RuntimeException($ownership['reason']);
        }
        verifyProviderCopy();
        self::assertSame(0, $this->db->transDepth);

        $checkoutConfig = config('FinanceCheckout');
        self::assertTrue(property_exists($checkoutConfig, 'receiptLinksEnabled'), 'FinanceCheckout::$receiptLinksEnabled missing');
        $this->originalReceiptLinksEnabled = $checkoutConfig->receiptLinksEnabled;
        self::assertFalse($checkoutConfig->receiptLinksEnabled, 'Default rollout switch must stay false.');
        self::assertFalse(ReceiptAllocation::writesEnabled(), 'ReceiptAllocation::writesEnabled() must default to false.');

        ApiRuntimeContext::clear();
        session()->destroy();
    }

    protected function tearDown(): void
    {
        ApiRuntimeContext::clear();
        while (isset($this->db) && $this->db->transDepth > 0) {
            $this->db->transRollback();
        }
        if ($this->originalReceiptLinksEnabled !== null) {
            config('FinanceCheckout')->receiptLinksEnabled = $this->originalReceiptLinksEnabled;
            $this->originalReceiptLinksEnabled = null;
        }
        foreach ($this->createdFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->createdFiles = [];
        session()->destroy();
        parent::tearDown();
    }

    private function requirePhase(string $expected): void
    {
        if (getenv('DENTA_R5_RECOVERY_PHASE') !== $expected) {
            $this->markTestSkipped("Skipped outside DENTA_R5_RECOVERY_PHASE={$expected}");
        }
    }

    private function report(string $phase, array $payload): void
    {
        $out = (string) getenv('DENTA_R5_REPORT_PATH');
        if ($out === '' || !is_dir(dirname($out)) || is_link($out)) {
            throw new \RuntimeException('DENTA_R5_REPORT_PATH must target a non-symlink file in an existing private runtime directory.');
        }
        $record = [
            'phase' => $phase,
            'test_file_sha256' => hash_file('sha256', __FILE__),
            'candidate_migration_sha256' => hash_file('sha256', APPPATH . 'Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php'),
        ] + $payload;
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents($out, $json, LOCK_EX) === false) {
            throw new \RuntimeException('Failed to write required R5 recovery report.');
        }
        @chmod($out, 0600);
    }

    private function newClinic(string $tag, string $currency = 'ILS'): int
    {
        $slug = 'r5-' . $tag . '-' . bin2hex(random_bytes(4));
        $this->db->table('clinics')->insert([
            'name' => 'Synthetic R5 ' . strtoupper($tag),
            'slug' => $slug,
            'uuid' => bin2hex(random_bytes(16)),
            'status' => 'active',
        ]);
        $clinicId = (int) $this->db->insertID();
        self::assertGreaterThan(0, $clinicId);
        $this->createdClinics[] = $clinicId;
        if ($this->createdPlan === null) {
            $this->db->table('plans')->insert([
                'name' => 'r5_plan_' . bin2hex(random_bytes(4)),
                'status' => 'active',
                'limits_json' => '{}',
                'features_json' => '{"finance_reports":{"enabled":true},"exports":{"enabled":true}}',
            ]);
            $this->createdPlan = (int) $this->db->insertID();
        }
        $this->db->table('clinic_subscriptions')->insert([
            'clinic_id' => $clinicId,
            'plan_id' => $this->createdPlan,
            'status' => 'active',
            'start_at' => '2020-01-01 00:00:00',
            'end_at' => null,
        ]);
        $this->setSetting($clinicId, 'currency', $currency);
        $this->setSetting($clinicId, 'timezone', 'Asia/Hebron');
        return $clinicId;
    }

    private function setSetting(int $clinicId, string $key, string $value): void
    {
        $this->db->table('settings')->insert([
            'clinic_id' => $clinicId,
            'setting_key' => $key,
            'setting_value' => $value,
            'setting_type' => 'string',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    private function newActor(int $clinicId): int
    {
        $uniq = bin2hex(random_bytes(5));
        $this->db->table('users')->insert([
            'ip_address' => '127.0.0.1',
            'username' => 'r5_' . $uniq,
            'email' => 'r5_' . $uniq . '@synthetic.invalid',
            'password' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            'active' => 1,
            'first_name' => 'Synthetic',
            'last_name' => 'Auditor',
            'created_on' => time(),
        ]);
        $userId = (int) $this->db->insertID();
        $this->createdUsers[] = $userId;

        $this->db->table('roles')->insert([
            'name' => 'r5_role_' . $uniq,
            'slug' => 'r5_role_' . $uniq,
            'clinic_id' => $clinicId,
            'is_active' => 1,
            'is_system' => 0,
            'created_by' => $userId,
        ]);
        $roleId = (int) $this->db->insertID();
        $this->createdRoles[] = $roleId;

        foreach (['view', 'create', 'edit', 'reports', 'export'] as $action) {
            $perm = $this->db->table('permissions')->where(['module' => 'finance', 'action' => $action])->get()->getRowArray();
            if (!$perm) {
                $this->db->table('permissions')->insert([
                    'name' => ucfirst($action) . ' finance',
                    'module' => 'finance',
                    'action' => $action,
                ]);
                $perm = ['id' => (int) $this->db->insertID()];
            }
            $this->db->table('role_permissions')->insert([
                'role_id' => $roleId,
                'permission_id' => $perm['id'],
                'granted' => 1,
            ]);
        }

        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinicId,
            'user_id' => $userId,
            'role_id' => $roleId,
            'status' => 'active',
        ]);
        return $userId;
    }

    private function newPatient(int $clinicId, int $actorId, string $tag): int
    {
        $this->db->table('patients')->insert([
            'clinic_id' => $clinicId,
            'patient_id' => 'R5P-' . $tag . '-' . bin2hex(random_bytes(3)),
            'first_name' => 'Synthetic',
            'last_name' => strtoupper($tag),
            'gender' => 'other',
            'status' => 'active',
            'created_by' => $actorId,
        ]);
        return (int) $this->db->insertID();
    }

    private function clinicToday(int $clinicId): string
    {
        return ClinicWorkflowFormatter::forClinic($this->db, $clinicId)->currentDate();
    }

    private function recordFinance(
        int $clinicId,
        int $patientId,
        int $actorId,
        string $type,
        float $amount,
        string $currency,
        string $date,
        array $overrides = []
    ): int {
        $isCashDoc = in_array($type, ['payment', 'refund'], true);
        $rate = $overrides['exchange_rate'] ?? ($currency === 'USD' ? '3.700000' : '1');
        $amountOriginal = $overrides['amount_original'] ?? number_format($amount, 2, '.', '');
        $row = $overrides + [
            'clinic_id' => $clinicId,
            'patient_id' => $patientId,
            'created_by' => $actorId,
            'transaction_type' => $type,
            'transaction_id' => 'R5-' . strtoupper(bin2hex(random_bytes(5))),
            'currency' => $currency,
            'exchange_rate' => $rate,
            'amount_original' => $amountOriginal,
            'total_amount' => number_format($amount, 2, '.', ''),
            'amount' => number_format($amount, 2, '.', ''),
            'amount_paid' => $isCashDoc ? number_format($amount, 2, '.', '') : '0.00',
            'balance_due' => $isCashDoc ? '0.00' : number_format($amount, 2, '.', ''),
            'payment_status' => $isCashDoc ? 'paid' : 'pending',
            'transaction_date' => $date,
            'paid_date' => $isCashDoc ? $date : null,
            'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash',
            'created_at' => $date . ' 09:00:00',
            'updated_at' => $date . ' 09:00:00',
        ];
        $this->db->table('finances')->insert($row);
        return (int) $this->db->insertID();
    }

    private function recordInvoicePayment(
        int $clinicId,
        int $invoiceId,
        int $actorId,
        string $amount,
        string $currency,
        string $date,
        string $type = 'payment',
        string $rate = '1'
    ): int {
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $clinicId,
            'finance_id' => $invoiceId,
            'amount' => $amount,
            'currency' => $currency,
            'amount_original' => $amount,
            'exchange_rate' => $rate,
            'type' => $type,
            'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash',
            'payment_date' => $date,
            'notes' => 'Synthetic R5 payment',
            'created_by' => $actorId,
            'created_at' => $date . ' 09:05:00',
            'updated_at' => $date . ' 09:05:00',
        ]);
        $pid = (int) $this->db->insertID();
        if ($type === 'payment') {
            $inv = $this->db->table('finances')->where(['clinic_id' => $clinicId, 'id' => $invoiceId])->get()->getRowArray();
            // A prior link already reduced the outstanding invoice without changing cash paid.
            $newPaid = Money::cents($inv['amount_paid']) + Money::cents($amount);
            $newDue = Money::cents($inv['balance_due']) - Money::cents($amount);
            self::assertGreaterThanOrEqual(0, $newDue);
            $this->db->table('finances')->where(['clinic_id' => $clinicId, 'id' => $invoiceId])->update([
                'amount_paid' => Money::decimal($newPaid),
                'balance_due' => Money::decimal($newDue),
                'payment_status' => ($newDue === 0) ? 'paid' : 'partial',
                'paid_date' => $newDue === 0 ? $date : null,
            ]);
        }
        return $pid;
    }

    private function storeSyntheticAttachment(int $clinicId, int $financeId, int $actorId): array
    {
        $dir = rtrim(WRITEPATH, '/\\') . '/uploads/r5-recovery-' . $clinicId;
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $content = "Synthetic PR34 R5 receipt evidence clinic={$clinicId} finance={$financeId}\n";
        $filename = 'synthetic-receipt-' . $financeId . '.txt';
        $path = $dir . '/' . $filename;
        file_put_contents($path, $content);
        $this->createdFiles[] = $path;
        $hash = hash('sha256', $content);

        $this->db->table('file_attachments')->insert([
            'clinic_id' => $clinicId,
            'file_name' => $filename,
            'original_name' => $filename,
            'file_path' => 'uploads/r5-recovery-' . $clinicId . '/' . $filename,
            'mime_type' => 'text/plain',
            'file_size' => strlen($content),
            'entity_type' => 'finance',
            'entity_id' => $financeId,
            'purpose' => 'attachment',
            'category' => 'receipt',
            'notes' => 'Synthetic R5 recovery check',
            'file_hash' => $hash,
            'created_by' => $actorId,
            'created_at' => '2026-12-20 10:00:00',
            'updated_at' => '2026-12-20 10:00:00',
        ]);
        return ['id' => (int) $this->db->insertID(), 'path' => $path, 'sha256' => $hash];
    }

    private function insertSyntheticAudit(int $clinicId, int $actorId, int $financeId, string $action, string $date): int
    {
        $this->db->table('activity_logs')->insert([
            'clinic_id' => $clinicId,
            'user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'finance',
            'entity_id' => $financeId,
            'description' => 'Synthetic R5 base history',
            'metadata' => json_encode(['synthetic' => true, 'tag' => 'r5-base'], JSON_THROW_ON_ERROR),
            'ip_address' => '127.0.0.1',
            'created_at' => $date . ' 09:10:00',
            'updated_at' => $date . ' 09:10:00',
        ]);
        return (int) $this->db->insertID();
    }

    private function asActor(int $clinicId, int $actorId, string $locale = 'en'): void
    {
        $email = (string) $this->db->table('users')->select('email')->where('id', $actorId)->get()->getRow('email');
        self::assertNotSame('', $email);
        \Config\Services::resetSingle('settings');
        \Config\Services::resetSingle('renderer');
        ApiRuntimeContext::clear();
        session()->set([
            'active_clinic_id' => $clinicId,
            'user_id' => $actorId,
            'identity' => $email,
            'is_impersonating' => false,
            'global_mode' => false,
            'ui_locale' => $locale,
        ]);
        $this->withSession(session()->get())->withHeaders([]);
    }

    /** Send exact form fields without synthetic defaults, matching ReceiptAllocationTest/PhaseBFixture. */
    private function postRenderedFields(string $path, array $fields)
    {
        \Config\Services::resetSingle('renderer');
        return $this->call('POST', $path, $fields);
    }

    private function submitLink(int $clinicId, int $id, array $post)
    {
        $hash = service('security')->getHash();
        $config = config('Security');
        $this->withSession()->withHeaders(['Cookie' => $config->cookieName . '=' . $hash, 'X-CSRF-TOKEN' => $hash]);
        return $this->postRenderedFields("/finance/$id/receipt-link", $post + [
            'rendered_clinic_id' => (string) $clinicId,
            'rendered_context' => StudioContext::marker(),
            $config->tokenName => $hash,
        ]);
    }

    private function snapshotState(array $clinicIds, array $invoiceIdsByClinic, array $patientIdsByClinic, array $datesByClinic, array $attachmentMeta): array
    {
        $clinicList = array_map('intval', $clinicIds);
        $grouped = $this->db->table('finances')
            ->select('clinic_id, currency, transaction_type, COUNT(*) AS cnt, SUM(amount_original) AS sum_original, SUM(amount) AS sum_amount, SUM(total_amount) AS sum_total, SUM(amount_paid) AS sum_paid, SUM(balance_due) AS sum_due')
            ->whereIn('clinic_id', $clinicList)
            ->groupBy('clinic_id, currency, transaction_type')
            ->orderBy('clinic_id, currency, transaction_type')
            ->get()->getResultArray();

        $paymentsGrouped = $this->db->table('finance_payments')
            ->select('clinic_id, currency, type, COUNT(*) AS cnt, SUM(amount) AS sum_amount')
            ->whereIn('clinic_id', $clinicList)
            ->groupBy('clinic_id, currency, type')
            ->orderBy('clinic_id, currency, type')
            ->get()->getResultArray();

        // Check relational integrity (zero orphan finance_payments or file_attachments).
        $orphanPayments = (int) $this->db->query(
            'SELECT COUNT(*) c FROM finance_payments fp LEFT JOIN finances f ON f.id = fp.finance_id AND f.clinic_id = fp.clinic_id WHERE fp.clinic_id IN (' . implode(',', $clinicList) . ') AND f.id IS NULL'
        )->getRow('c');
        $orphanAttachments = (int) $this->db->query(
            "SELECT COUNT(*) c FROM file_attachments fa LEFT JOIN finances f ON f.id = fa.entity_id AND f.clinic_id = fa.clinic_id WHERE fa.clinic_id IN (" . implode(',', $clinicList) . ") AND fa.entity_type = 'finance' AND f.id IS NULL"
        )->getRow('c');

        $financesDigest = $this->rowsDigest(
            $this->db->table('finances')->whereIn('clinic_id', $clinicList)->orderBy('id')->get()->getResultArray()
        );
        $paymentsDigest = $this->rowsDigest(
            $this->db->table('finance_payments')->whereIn('clinic_id', $clinicList)->orderBy('id')->get()->getResultArray()
        );
        $auditRows = $this->db->table('activity_logs')->whereIn('clinic_id', $clinicList)->orderBy('id')->get()->getResultArray();

        $fileHashes = [];
        foreach ($attachmentMeta as $item) {
            $fileHashes[$item['id']] = is_file($item['path']) ? hash_file('sha256', $item['path']) : null;
        }

        $balances = [];
        $cashTotals = [];
        $statements = [];
        $statementSummaries = [];
        $readSvc = new InvoiceCorrectionReadService($this->db);
        $corrSvc = new InvoiceCorrectionService($this->db);
        $oblSvc = new FinanceObligationReadService($this->db);
        $cashSvc = new FinanceCashReadService($this->db);
        $stmtSvc = new FinanceStatementReadService($this->db);
        foreach ($clinicList as $cid) {
            $today = $datesByClinic[$cid];
            $invs = $invoiceIdsByClinic[$cid] ?? [];
            $patientId = $patientIdsByClinic[$cid];
            $balances[$cid] = [
                'correction_service' => [],
                'read_service_as_of' => $invs ? $readSvc->positions($cid, $invs, $today) : [],
                'read_summary' => $readSvc->summary($cid, $today),
                'patient_positions' => $invs ? $oblSvc->patientPositions($cid, $patientId, $invs) : [],
            ];
            foreach ($invs as $invId) {
                $balances[$cid]['correction_service'][$invId] = $corrSvc->position($cid, $invId);
            }
            $day = $cashSvc->dailyOwnerReceipts($cid, $today);
            $cashTotals[$cid] = $day['day']['totals'] ?? null;
            $baseCurrency = (string) $this->db->table('settings')->where(['clinic_id' => $cid, 'setting_key' => 'currency'])->get()->getRow('setting_value');
            $stmt = $stmtSvc->statement($cid, 'patient', $patientId, $today, $today, $baseCurrency, true);
            $statements[$cid] = $this->rowsDigest($stmt);
            $currencies = $stmt['currencies'] ?? [];
            sort($currencies);
            $closingById = [];
            foreach ($stmt['rows'] ?? [] as $row) {
                $closingById[(int) $row['id']] = $row['closing'];
            }
            ksort($closingById);
            $settlementIds = array_map('intval', array_keys($stmt['current_settlements'] ?? []));
            sort($settlementIds);
            $usdNativeCents = 0;
            $usdBookedCents = 0;
            $ilsEventsBookedCents = 0;
            foreach ($stmt['events'] ?? [] as $event) {
                if (($event['currency'] ?? '') === 'USD') {
                    $usdNativeCents += Money::cents(number_format((float) $event['amount_original'], 2, '.', ''));
                    $usdBookedCents += Money::cents(number_format((float) $event['amount_base'], 2, '.', ''));
                } elseif (($event['currency'] ?? '') === 'ILS') {
                    $ilsEventsBookedCents += Money::cents(number_format((float) $event['amount_base'], 2, '.', ''));
                }
            }
            $statementSummaries[$cid] = [
                'totals' => $stmt['totals'] ?? [],
                'currencies' => $currencies,
                'rows_count' => (int) ($stmt['rows_count'] ?? 0),
                'events_count' => (int) ($stmt['events_count'] ?? 0),
                'rows_closing_by_id' => $closingById,
                'current_settlement_ids' => $settlementIds,
                'usd_events_native_cents' => $usdNativeCents,
                'usd_events_booked_cents' => $usdBookedCents,
                'ils_events_booked_cents' => $ilsEventsBookedCents,
            ];
        }

        return [
            'grouped_finances' => $grouped,
            'grouped_payments' => $paymentsGrouped,
            'orphan_payments' => $orphanPayments,
            'orphan_attachments' => $orphanAttachments,
            'finances_digest' => $financesDigest,
            'payments_digest' => $paymentsDigest,
            'attachment_digest' => $this->rowsDigest($this->db->table('file_attachments')
                ->whereIn('clinic_id', $clinicList)->orderBy('id')->get()->getResultArray()),
            'audit_count' => count($auditRows),
            'audit_digest' => $this->rowsDigest($auditRows),
            'file_hashes' => $fileHashes,
            'balances' => $balances,
            'cash_totals' => $cashTotals,
            'statement_digests' => $statements,
            'statement_summaries' => $statementSummaries,
        ];
    }

    private function rowsDigest(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function rejectConflict(callable $fn, string $expectedCode, int $expectedStatus): void
    {
        try {
            $fn();
            self::fail("Expected FinanceSettlementConflict({$expectedCode}, {$expectedStatus})");
        } catch (FinanceSettlementConflict $e) {
            self::assertSame(0, $this->db->transDepth);
            self::assertSame($expectedCode, $e->reason);
            self::assertSame($expectedStatus, $e->httpStatus);
        }
    }

    private function linkRequest(string $operation, array $extra = []): array
    {
        return $extra + [
            'operation' => $operation,
            'key' => bin2hex(random_bytes(16)),
            'reason' => 'Synthetic R5 recovery check',
        ];
    }

    /** Phase 1: clean schema bootstrap + empty-table fallback before first use + default-off switch. */
    public function testCleanSchemaBootstrapAndEmptyTableFallback(): void
    {
        $this->requirePhase('clean');

        self::assertTrue($this->db->tableExists(ReceiptAllocation::TABLE), 'Clean bootstrap must create finance_receipt_links.');
        $table = $this->db->escapeIdentifiers($this->db->prefixTable(ReceiptAllocation::TABLE));
        $ddl = (string) ($this->db->query("SHOW CREATE TABLE {$table}")->getRowArray()['Create Table'] ?? '');
        self::assertTrue(ReceiptAllocation::compatibleDefinition($ddl), 'Clean bootstrap DDL must satisfy compatibleDefinition().');
        self::assertSame(0, $this->db->table(ReceiptAllocation::TABLE)->countAllResults(), 'Table must start empty.');
        self::assertSame(
            self::CANDIDATE_MIGRATION_SHA256,
            hash_file('sha256', APPPATH . 'Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php')
        );

        // Migration down() must refuse to drop even when table is empty.
        require_once APPPATH . 'Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php';
        $migration = new LinkStandaloneReceipts();
        try {
            $migration->down();
            self::fail('LinkStandaloneReceipts::down() must refuse to drop table.');
        } catch (\LogicException) {
            self::assertTrue($this->db->tableExists(ReceiptAllocation::TABLE));
        }

        // Seed multi-clinic, multi-currency records with ZERO link rows.
        $clinicA = $this->newClinic('clean-a', 'ILS');
        $actorA = $this->newActor($clinicA);
        $patientA = $this->newPatient($clinicA, $actorA, 'a');
        $todayA = $this->clinicToday($clinicA);
        $invA = $this->recordFinance($clinicA, $patientA, $actorA, 'invoice', 500.00, 'ILS', $todayA);
        $this->recordInvoicePayment($clinicA, $invA, $actorA, '100.00', 'ILS', $todayA);
        $recA = $this->recordFinance($clinicA, $patientA, $actorA, 'payment', 200.00, 'ILS', $todayA);
        $usdRecA = $this->recordFinance($clinicA, $patientA, $actorA, 'payment', 185.00, 'USD', $todayA, [
            'exchange_rate' => '3.700000',
            'amount_original' => '50.00',
        ]);

        $clinicB = $this->newClinic('clean-b', 'ILS');
        $actorB = $this->newActor($clinicB);
        $patientB = $this->newPatient($clinicB, $actorB, 'b');
        $todayB = $this->clinicToday($clinicB);
        $invB = $this->recordFinance($clinicB, $patientB, $actorB, 'invoice', 300.00, 'ILS', $todayB);
        $recB = $this->recordFinance($clinicB, $patientB, $actorB, 'payment', 120.00, 'ILS', $todayB);

        // Verify empty-table fallback across every reader under ACTUAL default-off config.
        $financeModel = new FinanceModel($this->db);
        $proj = new StandaloneReceiptProjection($this->db);
        $recRowsA = $this->db->table('finances')->where('clinic_id', $clinicA)->whereIn('id', [$recA, $usdRecA])->orderBy('id')->get()->getResultArray();
        foreach ($proj->withBalances($recRowsA, $clinicA) as $row) {
            self::assertArrayNotHasKey('standalone_receipt', $row);
        }
        self::assertSame([], ReceiptAllocation::history($this->db, $clinicA, $recA));
        self::assertSame([], ReceiptAllocation::displayHistory($this->db, $clinicA, $recA));
        self::assertSame([], ReceiptAllocation::printHistory($this->db, $clinicA, $recA));
        self::assertFalse($financeModel->hasInvoiceCorrections($clinicA));
        self::assertFalse($financeModel->hasInvoiceCorrections($clinicB));
        self::assertSame(40000, (new InvoiceCorrectionService($this->db))->position($clinicA, $invA)['outstanding_cents']);
        self::assertSame(40000, (new InvoiceCorrectionReadService($this->db))->positions($clinicA, [$invA], $todayA)[$invA]['remaining_base_cents']);
        self::assertSame(400.0, (float) (new FinanceObligationReadService($this->db))->patientPositions($clinicA, $patientA, [$invA])[$invA]['remaining']);
        self::assertSame(300.0, (float) (new FinanceObligationReadService($this->db))->patientPositions($clinicB, $patientB, [$invB])[$invB]['remaining']);

        // Default-off switch enforced server-side.
        $this->asActor($clinicA, $actorA);
        $service = new ReceiptAllocation($this->db);
        $recARow = $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $recA])->get()->getRowArray();
        self::assertFalse($service->canOffer($clinicA, $recARow, $todayA));
        self::assertSame('receipt_links_disabled', $service->inspect($clinicA, $recARow, $todayA)['reason_code']);
        $this->rejectConflict(
            fn () => $service->execute($clinicA, $actorA, $recA, $this->linkRequest('apply', ['target' => (string) $invA, 'amount' => '50.00'])),
            'RECEIPT_LINKS_DISABLED',
            403
        );
        self::assertSame(0, $this->db->table(ReceiptAllocation::TABLE)->countAllResults());
        self::assertSame([], ReceiptAllocation::history($this->db, $clinicB, $recB));

        $this->report('clean', [
            'bootstrap_mode' => 'assisted_clean_bootstrap',
            'table_present' => true,
            'ddl_compatible' => true,
            'default_switch_off' => true,
            'empty_rows' => 0,
            'down_refused' => true,
            'clinics_verified' => [$clinicA, $clinicB],
        ]);
    }

    /** Phase 2: populated base c2cd9906 upgrade -> exact comparison -> stop & repair forward -> preserve normal payments & no rewrites. */
    public function testPopulatedBaseUpgradeRecoveryAndRepairForward(): void
    {
        $this->requirePhase('upgrade');

        // Bring the Dec 12 donor copy cleanly up to c2cd9906 base (strictly BEFORE 2026-12-22-000001).
        self::assertFalse($this->db->tableExists(ReceiptAllocation::TABLE), 'Base c2cd9906 fixture must not have finance_receipt_links.');
        $preApplied = [];
        $baseMigrations = glob(APPPATH . 'Database/Migrations/*.php') ?: [];
        sort($baseMigrations);
        $recorded = array_column(
            $this->db->tableExists('migrations') ? $this->db->table('migrations')->select('version')->get()->getResultArray() : [],
            'version'
        );
        $forge = \Config\Database::forge('tests');
        foreach ($baseMigrations as $file) {
            $name = basename($file, '.php');
            if (!preg_match('/^(\d{4}-\d{2}-\d{2}-\d{6})_(.+)$/', $name, $m)) {
                continue;
            }
            [$full, $version, $class] = [$m[0], $m[1], $m[2]];
            if ($version > self::BASE_CUTOFF_VERSION || in_array($version, $recorded, true)) {
                continue;
            }
            require_once $file;
            $fqcn = 'App\\Database\\Migrations\\' . $class;
            (new $fqcn($forge))->up();
            $this->db->table('migrations')->insert([
                'version' => $version,
                'class' => $fqcn,
                'group' => 'tests',
                'namespace' => 'App',
                'time' => time(),
                'batch' => 1,
            ]);
            $preApplied[] = $full;
        }
        $this->db->resetDataCache();
        self::assertFalse($this->db->tableExists(ReceiptAllocation::TABLE), 'c2cd9906 base must still lack finance_receipt_links.');

        // Populate realistic synthetic multi-clinic, multi-currency history + file attachment + audit row.
        $clinicA = $this->newClinic('upg-a', 'ILS');
        $actorA = $this->newActor($clinicA);
        $patientA = $this->newPatient($clinicA, $actorA, 'a');
        $todayA = $this->clinicToday($clinicA);
        $invA1 = $this->recordFinance($clinicA, $patientA, $actorA, 'invoice', 500.00, 'ILS', $todayA);
        $invA2 = $this->recordFinance($clinicA, $patientA, $actorA, 'invoice', 100.00, 'ILS', $todayA);
        $this->recordInvoicePayment($clinicA, $invA1, $actorA, '150.00', 'ILS', $todayA);
        $recA = $this->recordFinance($clinicA, $patientA, $actorA, 'payment', 200.00, 'ILS', $todayA);
        $usdRecA = $this->recordFinance($clinicA, $patientA, $actorA, 'payment', 370.00, 'USD', $todayA, [
            'exchange_rate' => '3.700000',
            'amount_original' => '100.00',
        ]);
        $expA = $this->recordFinance($clinicA, $patientA, $actorA, 'expense', 80.00, 'ILS', $todayA, [
            'counterparty_name' => 'Synthetic Supplier',
            'expense_category' => 'supplies',
        ]);
        $attachA = $this->storeSyntheticAttachment($clinicA, $recA, $actorA);
        $auditA = $this->insertSyntheticAudit($clinicA, $actorA, $recA, 'create', $todayA);

        $clinicB = $this->newClinic('upg-b', 'ILS');
        $actorB = $this->newActor($clinicB);
        $patientB = $this->newPatient($clinicB, $actorB, 'b');
        $todayB = $this->clinicToday($clinicB);
        $invB1 = $this->recordFinance($clinicB, $patientB, $actorB, 'invoice', 400.00, 'ILS', $todayB);
        $recB = $this->recordFinance($clinicB, $patientB, $actorB, 'payment', 150.00, 'ILS', $todayB);
        $attachB = $this->storeSyntheticAttachment($clinicB, $recB, $actorB);
        $this->insertSyntheticAudit($clinicB, $actorB, $recB, 'create', $todayB);

        $clinics = [$clinicA, $clinicB];
        $invoicesByClinic = [$clinicA => [$invA1, $invA2], $clinicB => [$invB1]];
        $patientsByClinic = [$clinicA => $patientA, $clinicB => $patientB];
        $datesByClinic = [$clinicA => $todayA, $clinicB => $todayB];
        $attachments = [$attachA, $attachB];

        // Absent-table readers must behave safely on base c2cd9906.
        self::assertSame([], ReceiptAllocation::history($this->db, $clinicA, $recA));
        self::assertFalse((new FinanceModel($this->db))->hasInvoiceCorrections($clinicA));
        $baseSnapshot = $this->snapshotState($clinics, $invoicesByClinic, $patientsByClinic, $datesByClinic, $attachments);
        self::assertSame(0, $baseSnapshot['orphan_payments']);
        self::assertSame(0, $baseSnapshot['orphan_attachments']);

        // Upgrade to candidate by running 2026-12-22-000001_LinkStandaloneReceipts.
        require_once APPPATH . 'Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php';
        $migration = new LinkStandaloneReceipts($forge);
        $migration->up();
        $this->db->table('migrations')->insert([
            'version' => '2026-12-22-000001',
            'class' => LinkStandaloneReceipts::class,
            'group' => 'tests',
            'namespace' => 'App',
            'time' => time(),
            'batch' => 2,
        ]);
        $this->db->resetDataCache();

        $table = $this->db->escapeIdentifiers($this->db->prefixTable(ReceiptAllocation::TABLE));
        $ddl = (string) ($this->db->query("SHOW CREATE TABLE {$table}")->getRowArray()['Create Table'] ?? '');
        self::assertTrue(ReceiptAllocation::compatibleDefinition($ddl));
        self::assertSame(0, $this->db->table(ReceiptAllocation::TABLE)->countAllResults());
        self::assertFalse(ReceiptAllocation::writesEnabled(), 'Upgrade must not activate writes.');

        // Post-upgrade snapshot MUST match base c2cd9906 snapshot identically (rows, amounts, balances, cash, statements, audit, files).
        $upgradedSnapshot = $this->snapshotState($clinics, $invoicesByClinic, $patientsByClinic, $datesByClinic, $attachments);
        self::assertSame($baseSnapshot, $upgradedSnapshot, 'Additive upgrade must preserve every row, amount, balance, statement, audit digest and file hash.');

        // Keep immutable snapshots of original base rows before exercising stop-and-repair-forward.
        $origRecA = $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $recA])->get()->getRowArray();
        $origUsdRecA = $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $usdRecA])->get()->getRowArray();
        $origRecB = $this->db->table('finances')->where(['clinic_id' => $clinicB, 'id' => $recB])->get()->getRowArray();
        $origAuditA = $this->db->table('activity_logs')->where('id', $auditA)->get()->getRowArray();
        $origExpA = $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $expA])->get()->getRowArray();

        $service = new ReceiptAllocation($this->db);
        $checkoutConfig = config('FinanceCheckout');
        try {
            // Enable writes briefly to post real allocations in BOTH clinics.
            $checkoutConfig->receiptLinksEnabled = true;

            $this->asActor($clinicA, $actorA);
            $applyA1 = $this->linkRequest('apply', ['target' => (string) $invA1, 'amount' => '100.00']);
            $previewA1 = $service->execute($clinicA, $actorA, $recA, $applyA1);
            $postedA1 = $service->execute($clinicA, $actorA, $recA, $applyA1, $previewA1['current']);
            self::assertFalse($postedA1['replayed']);

            $this->asActor($clinicB, $actorB);
            $applyB1 = $this->linkRequest('apply', ['target' => (string) $invB1, 'amount' => '50.00']);
            $previewB1 = $service->execute($clinicB, $actorB, $recB, $applyB1);
            $postedB1 = $service->execute($clinicB, $actorB, $recB, $applyB1, $previewB1['current']);
            self::assertFalse($postedB1['replayed']);

            $linksBeforeStop = $this->db->table(ReceiptAllocation::TABLE)->whereIn('clinic_id', $clinics)->orderBy('id')->get()->getResultArray();
            $auditBeforeStop = $this->db->table('activity_logs')->whereIn('clinic_id', $clinics)->orderBy('id')->get()->getResultArray();

            // STOP: disable writes. Verify all 5 operations rejected, readers remain exact, down() refuses.
            $checkoutConfig->receiptLinksEnabled = false;
            $this->asActor($clinicA, $actorA);
            $recARow = $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $recA])->get()->getRowArray();
            self::assertFalse($service->canOffer($clinicA, $recARow, $todayA));
            self::assertSame('receipt_links_disabled', $service->inspect($clinicA, $recARow, $todayA)['reason_code']);
            foreach ([
                $this->linkRequest('apply', ['target' => (string) $invA1, 'amount' => '50.00']),
                $this->linkRequest('move', ['from' => (string) $invA1, 'target' => (string) $invA2, 'amount' => '10.00']),
                $this->linkRequest('release', ['from' => (string) $invA1, 'amount' => '10.00']),
                $this->linkRequest('refund', ['amount' => '10.00', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'payment_date' => $todayA]),
                $this->linkRequest('void'),
            ] as $blocked) {
                $this->rejectConflict(fn () => $service->execute($clinicA, $actorA, $recA, $blocked), 'RECEIPT_LINKS_DISABLED', 403);
            }
            $directDisabled = $this->submitLink($clinicA, $recA, $this->linkRequest('apply', ['target' => (string) $invA1, 'amount' => '50.00']));
            self::assertSame(403, $directDisabled->response()->getStatusCode());
            self::assertStringContainsString(esc(lang('ReceiptLink.writesDisabled')), $directDisabled->response()->getBody());
            self::assertSame($linksBeforeStop, $this->db->table(ReceiptAllocation::TABLE)->whereIn('clinic_id', $clinics)->orderBy('id')->get()->getResultArray());
            self::assertSame(25000, (new InvoiceCorrectionService($this->db))->position($clinicA, $invA1)['outstanding_cents']);
            self::assertSame(25000, (new InvoiceCorrectionReadService($this->db))->positions($clinicA, [$invA1], $todayA)[$invA1]['remaining_base_cents']);
            self::assertSame(35000, (new InvoiceCorrectionService($this->db))->position($clinicB, $invB1)['outstanding_cents']);
            self::assertTrue((new FinanceModel($this->db))->hasInvoiceCorrections($clinicA));
            self::assertTrue((new FinanceModel($this->db))->hasInvoiceCorrections($clinicB));

            try {
                $migration->down();
                self::fail('down() must refuse to drop populated links.');
            } catch (\LogicException) {
                self::assertSame($linksBeforeStop, $this->db->table(ReceiptAllocation::TABLE)->whereIn('clinic_id', $clinics)->orderBy('id')->get()->getResultArray());
            }

            // Original later rows use direct SQL inserts with manual invoice updates while writes are DISABLED.
            $normalA = $this->recordFinance($clinicA, $patientA, $actorA, 'payment', 75.00, 'ILS', $todayA);
            $normalInvPayA = $this->recordInvoicePayment($clinicA, $invA1, $actorA, '25.00', 'ILS', $todayA);
            $normalUsdRecA = $this->recordFinance($clinicA, $patientA, $actorA, 'payment', 148.00, 'USD', $todayA, [
                'exchange_rate' => '3.700000',
                'amount_original' => '40.00',
            ]);
            $normalB = $this->recordFinance($clinicB, $patientB, $actorB, 'payment', 60.00, 'ILS', $todayB);
            self::assertGreaterThan(0, min($normalA, $normalInvPayA, $normalUsdRecA, $normalB));

            // Real routed ordinary payment through /finance/store while receiptLinksEnabled=false.
            $this->asActor($clinicA, $actorA);
            $priorPaymentIdsA = array_map(
                'intval',
                array_column(
                    $this->db->table('finances')->select('id')->where(['clinic_id' => $clinicA, 'transaction_type' => 'payment'])->get()->getResultArray(),
                    'id'
                )
            );
            $hash = service('security')->getHash();
            $sec = config('Security');
            $this->withSession()->withHeaders(['Cookie' => $sec->cookieName . '=' . $hash, 'X-CSRF-TOKEN' => $hash]);
            $routedPost = $this->postRenderedFields('/finance/store', [
                'patient_id' => (string) $patientA,
                'transaction_type' => 'payment',
                'amount_original' => '55.00',
                'currency' => 'ILS',
                'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash',
                'exchange_rate' => '1',
                'description' => 'Synthetic R5 routed recovery payment',
                'rendered_clinic_id' => (string) $clinicA,
                'service_type' => 'other',
                'paid_date' => $todayA,
                'transaction_date' => $todayA,
                'rendered_context' => StudioContext::marker(),
                $sec->tokenName => $hash,
            ]);
            $routedPost->assertRedirect();
            if (str_contains($routedPost->getRedirectUrl(), 'retry=')) {
                $retry = FormRetry::take(session(), 'finance/create', explode('retry=', $routedPost->getRedirectUrl())[1]);
                self::fail(json_encode([$retry['error'] ?? null, $retry['errors'] ?? []], JSON_UNESCAPED_UNICODE));
            }
            $allPaymentRowsA = $this->db->table('finances')
                ->where(['clinic_id' => $clinicA, 'transaction_type' => 'payment'])
                ->orderBy('id')->get()->getResultArray();
            $newPaymentRowsA = array_values(array_filter(
                $allPaymentRowsA,
                static fn (array $row): bool => !in_array((int) $row['id'], $priorPaymentIdsA, true)
            ));
            self::assertCount(1, $newPaymentRowsA, 'Routed /finance/store must create exactly one payment row.');
            $routedRowA = $newPaymentRowsA[0];
            $routedIdA = (int) $routedRowA['id'];
            self::assertSame('55.00', $routedRowA['total_amount']);
            self::assertSame('55.00', $routedRowA['amount_original']);
            self::assertSame('ILS', $routedRowA['currency']);
            self::assertSame(1.0, (float) $routedRowA['exchange_rate']);
            self::assertSame('safe_cash', $routedRowA['liquidity_account']);
            self::assertSame([], ReceiptAllocation::history($this->db, $clinicA, $routedIdA));
            self::assertSame(
                1,
                $this->db->table('activity_logs')
                    ->where(['clinic_id' => $clinicA, 'entity_type' => 'finance', 'entity_id' => $routedIdA, 'action' => 'create'])
                    ->countAllResults()
            );

            // Confirm pre-stop rows, links, audit, and files were NEVER rewritten.
            self::assertSame($origRecA, $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $recA])->get()->getRowArray());
            self::assertSame($origUsdRecA, $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $usdRecA])->get()->getRowArray());
            self::assertSame($origRecB, $this->db->table('finances')->where(['clinic_id' => $clinicB, 'id' => $recB])->get()->getRowArray());
            self::assertSame($origExpA, $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $expA])->get()->getRowArray());
            self::assertSame($origAuditA, $this->db->table('activity_logs')->where('id', $auditA)->get()->getRowArray());
            self::assertSame($linksBeforeStop, $this->db->table(ReceiptAllocation::TABLE)->whereIn('clinic_id', $clinics)->orderBy('id')->get()->getResultArray());
            self::assertSame(
                $auditBeforeStop,
                $this->db->table('activity_logs')->whereIn('id', array_column($auditBeforeStop, 'id'))->orderBy('id')->get()->getResultArray()
            );

            $beforeRepair = $this->snapshotState($clinics, $invoicesByClinic, $patientsByClinic, $datesByClinic, $attachments);
            self::assertSame(22500, $beforeRepair['balances'][$clinicA]['correction_service'][$invA1]['outstanding_cents']);
            self::assertCount(2, $linksBeforeStop);
            self::assertCount(4, $auditBeforeStop);
            self::assertSame(5, $beforeRepair['audit_count']);
            $laterReceipts = fn () => $this->db->table('finances')->whereIn('id', [$normalA, $normalUsdRecA, $routedIdA, $normalB])
                ->orderBy('id')->get()->getResultArray();
            $laterRows = $laterReceipts();
            self::assertCount(4, $laterRows);
            self::assertSame(['75.00', '148.00', '60.00', '55.00'], array_column($laterRows, 'total_amount'));
            self::assertSame('25.00', $this->db->table('finance_payments')
                ->where(['id' => $normalInvPayA, 'finance_id' => $invA1, 'clinic_id' => $clinicA])->get()->getRow('amount'));

            // REPAIR FORWARD: re-enable writes and apply remaining 100.00 on Clinic A receipt.
            $checkoutConfig->receiptLinksEnabled = true;
            $this->asActor($clinicA, $actorA);
            $applyA2 = $this->linkRequest('apply', ['target' => (string) $invA1, 'amount' => '100.00']);
            $previewA2 = $service->execute($clinicA, $actorA, $recA, $applyA2);
            $postedA2 = $service->execute($clinicA, $actorA, $recA, $applyA2, $previewA2['current']);
            self::assertFalse($postedA2['replayed']);

            // Verify conservation: 500 inv - 150 direct - 100 link1 - 25 normal - 100 link2 = 125 due.
            self::assertSame(12500, (new InvoiceCorrectionService($this->db))->position($clinicA, $invA1)['outstanding_cents']);
            $projA = (new StandaloneReceiptProjection($this->db))->withBalances([$origRecA], $clinicA)[0]['standalone_receipt'];
            self::assertSame('200.00', $projA['net_base']);
            self::assertSame('200.00', $projA['allocated_base']);
            self::assertSame('0.00', $projA['available_base']);

            // Clinic B remains isolated and intact: 400 inv - 50 link = 350 due; 150 rec -> 50 allocated, 100 free.
            self::assertSame(35000, (new InvoiceCorrectionService($this->db))->position($clinicB, $invB1)['outstanding_cents']);
            $projB = (new StandaloneReceiptProjection($this->db))->withBalances([$origRecB], $clinicB)[0]['standalone_receipt'];
            self::assertSame('50.00', $projB['allocated_base']);
            self::assertSame('100.00', $projB['available_base']);

            // Original rows & earlier link rows remain immutable (append-only); normal payments preserved.
            self::assertSame($origRecA, $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $recA])->get()->getRowArray());
            self::assertSame($origUsdRecA, $this->db->table('finances')->where(['clinic_id' => $clinicA, 'id' => $usdRecA])->get()->getRowArray());
            self::assertSame($origRecB, $this->db->table('finances')->where(['clinic_id' => $clinicB, 'id' => $recB])->get()->getRowArray());
            self::assertSame(
                $linksBeforeStop,
                $this->db->table(ReceiptAllocation::TABLE)->whereIn('id', array_column($linksBeforeStop, 'id'))->orderBy('id')->get()->getResultArray()
            );
            self::assertNotEmpty($auditBeforeStop);
            $auditPrefix = $this->db->table('activity_logs')->whereIn('id', array_column($auditBeforeStop, 'id'))->orderBy('id')->get()->getResultArray();
            self::assertSame($auditBeforeStop, $auditPrefix);

            $checkoutConfig->receiptLinksEnabled = false;
            $final = $this->snapshotState($clinics, $invoicesByClinic, $patientsByClinic, $datesByClinic, $attachments);
            self::assertSame($laterRows, $laterReceipts());
            self::assertSame($beforeRepair['payments_digest'], $final['payments_digest']);
            self::assertSame($baseSnapshot['attachment_digest'], $final['attachment_digest']);
            self::assertSame($beforeRepair['cash_totals'], $final['cash_totals']);
            self::assertSame(6, $final['audit_count']);
            self::assertSame(3, $this->db->table(ReceiptAllocation::TABLE)->countAllResults());
            self::assertSame(0, $final['orphan_payments']);
            self::assertSame(0, $final['orphan_attachments']);
            foreach ([$clinicA => [$invA1, 12500], $clinicB => [$invB1, 35000]] as $cid => [$inv, $due]) {
                self::assertSame($due, $final['balances'][$cid]['read_service_as_of'][$inv]['remaining_base_cents']);
                self::assertSame($due, Money::cents($final['balances'][$cid]['patient_positions'][$inv]['remaining']));
                self::assertIsInt($final['cash_totals'][$cid]['gross']);
            }

            // Assert native USD totals vs booked ILS totals separately across grouped rows and cash totals.
            $groupedByKey = [];
            foreach ($final['grouped_finances'] as $row) {
                $key = $row['clinic_id'] . ':' . $row['currency'] . ':' . $row['transaction_type'];
                $groupedByKey[$key] = $row;
            }
            $usdPayA = $groupedByKey[$clinicA . ':USD:payment'] ?? null;
            $ilsPayA = $groupedByKey[$clinicA . ':ILS:payment'] ?? null;
            $ilsPayB = $groupedByKey[$clinicB . ':ILS:payment'] ?? null;
            self::assertNotNull($usdPayA);
            self::assertNotNull($ilsPayA);
            self::assertNotNull($ilsPayB);
            self::assertArrayNotHasKey($clinicB . ':USD:payment', $groupedByKey);

            // Clinic A USD: native 100.00 + 40.00 = 140.00 USD; booked 370.00 + 148.00 = 518.00 ILS.
            self::assertSame('2', (string) $usdPayA['cnt']);
            self::assertSame('140.00', (string) $usdPayA['sum_original']);
            self::assertSame('518.00', (string) $usdPayA['sum_amount']);
            self::assertSame('518.00', (string) $usdPayA['sum_total']);
            // Clinic A ILS: 200.00 base + 75.00 direct + 55.00 routed = 330.00 ILS.
            self::assertSame('3', (string) $ilsPayA['cnt']);
            self::assertSame('330.00', (string) $ilsPayA['sum_original']);
            self::assertSame('330.00', (string) $ilsPayA['sum_total']);
            // Clinic B ILS: 150.00 base + 60.00 direct = 210.00 ILS.
            self::assertSame('2', (string) $ilsPayB['cnt']);
            self::assertSame('210.00', (string) $ilsPayB['sum_original']);
            self::assertSame('210.00', (string) $ilsPayB['sum_total']);

            // Daily cash totals are booked ILS (never mixing raw native USD with ILS).
            self::assertSame(102300, $final['cash_totals'][$clinicA]['gross']);
            self::assertSame(102300, $final['cash_totals'][$clinicA]['net']);
            self::assertSame(0, $final['cash_totals'][$clinicA]['corrections']);
            self::assertSame(0, $final['cash_totals'][$clinicA]['refunds']);
            self::assertNotSame(14000 + 33000 + 17500, $final['cash_totals'][$clinicA]['net']);
            self::assertSame(21000, $final['cash_totals'][$clinicB]['gross']);
            self::assertSame(21000, $final['cash_totals'][$clinicB]['net']);

            // Final statements must reflect exact closing balances, currencies, and native USD vs booked ILS events.
            $stmtA = $final['statement_summaries'][$clinicA];
            self::assertSame(['ILS' => ['opening' => 0.0, 'movement' => 225.0, 'closing' => 225.0]], $stmtA['totals']);
            self::assertSame(['ILS', 'USD'], $stmtA['currencies']);
            self::assertSame(2, $stmtA['rows_count']);
            $expectedClosingA = [$invA1 => 125.0, $invA2 => 100.0];
            ksort($expectedClosingA);
            self::assertSame($expectedClosingA, $stmtA['rows_closing_by_id']);
            self::assertSame(array_keys($expectedClosingA), $stmtA['current_settlement_ids']);
            self::assertSame(7, $stmtA['events_count']);
            self::assertSame(14000, $stmtA['usd_events_native_cents']);
            self::assertSame(51800, $stmtA['usd_events_booked_cents']);
            self::assertSame(50500, $stmtA['ils_events_booked_cents']);
            self::assertSame(
                $final['cash_totals'][$clinicA]['net'],
                $stmtA['usd_events_booked_cents'] + $stmtA['ils_events_booked_cents']
            );

            $stmtB = $final['statement_summaries'][$clinicB];
            self::assertSame(['ILS' => ['opening' => 0.0, 'movement' => 350.0, 'closing' => 350.0]], $stmtB['totals']);
            self::assertSame(['ILS'], $stmtB['currencies']);
            self::assertSame(1, $stmtB['rows_count']);
            self::assertSame([$invB1 => 350.0], $stmtB['rows_closing_by_id']);
            self::assertSame([$invB1], $stmtB['current_settlement_ids']);
            self::assertSame(2, $stmtB['events_count']);
            self::assertSame(0, $stmtB['usd_events_native_cents']);
            self::assertSame(0, $stmtB['usd_events_booked_cents']);
            self::assertSame(21000, $stmtB['ils_events_booked_cents']);

            // Synthetic attachment file hashes untouched end-to-end.
            foreach ($attachments as $item) {
                self::assertSame($item['sha256'], hash_file('sha256', $item['path']));
            }
        } finally {
            $checkoutConfig->receiptLinksEnabled = false;
        }

        $this->report('upgrade', [
            'horizon_mode' => 'reconstructed_main_horizon_with_candidate_readers',
            'horizon_cutoff_version' => self::BASE_CUTOFF_VERSION,
            'before' => $baseSnapshot,
            'before_repair' => $beforeRepair,
            'final' => $final,
            'pre_applied_to_c2cd9906' => $preApplied,
            'base_vs_upgrade_exact_match' => true,
            'default_switch_off' => true,
            'stop_blocked_all_five_ops' => true,
            'disabled_direct_post_blocked_403' => true,
            'down_refused_populated' => true,
            'normal_payments_preserved' => true,
            'direct_later_payments_method' => 'direct_sql_insert_and_manual_invoice_update',
            'normal_payments_method' => 'direct_sql_insert_and_manual_invoice_update_plus_routed_finance_store',
            'routed_payment_posted_while_disabled' => true,
            'routed_payment_id' => $routedIdA,
            'routed_payment_amount_ils' => '55.00',
            'historical_rows_immutable' => true,
            'clinic_a_remaining_cents' => 12500,
            'clinic_b_remaining_cents' => 35000,
            'usd_native_vs_booked_ils_verified' => true,
            'clinic_a_usd_native_cents' => 14000,
            'clinic_a_usd_booked_ils_cents' => 51800,
            'clinic_a_ils_payments_cents' => 33000,
            'clinic_a_direct_invoice_payments_cents' => 17500,
            'clinic_a_cash_net_ils_cents' => 102300,
            'clinic_b_cash_net_ils_cents' => 21000,
            'final_statements_verified' => true,
            'attachment_hashes_matched' => true,
        ]);
    }

    /** Phase 3: incompatible pre-release 2417a4bf schema stops before writes without altering DDL or data. */
    public function testIncompatiblePreRelease2417a4bfSchemaStopsBeforeWrites(): void
    {
        $this->requirePhase('incompatible-2417a4bf');

        $preReleaseFile = (string) getenv('DENTA_R5_PRE_RELEASE_MIGRATION');
        self::assertTrue($preReleaseFile !== '' && is_file($preReleaseFile), 'Pre-release 2417a4bf migration snapshot required.');
        self::assertSame(self::PRE_RELEASE_MIGRATION_SHA256, hash_file('sha256', $preReleaseFile), 'Pre-release migration hash mismatch.');
        self::assertFalse($this->db->tableExists(ReceiptAllocation::TABLE));

        // Apply exact pre-release 2417a4bf DDL (do NOT load candidate migration in this process).
        require_once $preReleaseFile;
        (new LinkStandaloneReceipts(\Config\Database::forge('tests')))->up();
        $this->db->resetDataCache();

        $table = $this->db->escapeIdentifiers($this->db->prefixTable(ReceiptAllocation::TABLE));
        $ddlBefore = (string) ($this->db->query("SHOW CREATE TABLE {$table}")->getRowArray()['Create Table'] ?? '');
        self::assertFalse(
            ReceiptAllocation::compatibleDefinition($ddlBefore),
            'Real MariaDB 11.8.6 SHOW CREATE TABLE for 2417a4bf MUST be rejected as incompatible.'
        );

        $clinic = $this->newClinic('pre2417', 'ILS');
        $actor = $this->newActor($clinic);
        $patient = $this->newPatient($clinic, $actor, 'p');
        $today = $this->clinicToday($clinic);
        $inv = $this->recordFinance($clinic, $patient, $actor, 'invoice', 500.00, 'ILS', $today);
        $invMoveTarget = $this->recordFinance($clinic, $patient, $actor, 'invoice', 100.00, 'ILS', $today);
        $rec = $this->recordFinance($clinic, $patient, $actor, 'payment', 200.00, 'ILS', $today);
        $this->db->table(ReceiptAllocation::TABLE)->insert([
            'clinic_id' => $clinic,
            'receipt_id' => $rec,
            'invoice_id' => $inv,
            'void_payment_id' => null,
            'actor_id' => $actor,
            'request_key' => bin2hex(random_bytes(16)),
            'input_hash' => hash('sha256', 'synthetic-2417a4bf'),
            'leg' => 1,
            'operation' => 'apply',
            'amount_base' => '100.00',
            'currency' => 'ILS',
            'reason' => 'Synthetic pre-release link',
            'business_date' => $today,
            'created_at' => $today . ' 09:00:00',
        ]);

        // SHOW CREATE includes the counter increment caused by the synthetic INSERT.
        $ddlBefore = $this->db->query("SHOW CREATE TABLE {$table}")->getRowArray()['Create Table'];
        $linksBefore = $this->db->table(ReceiptAllocation::TABLE)->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();
        $financesBefore = $this->db->table('finances')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();
        $paymentsBefore = $this->db->table('finance_payments')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();
        $auditBefore = $this->db->table('activity_logs')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();

        $this->asActor($clinic, $actor);
        $service = new ReceiptAllocation($this->db);

        // With default-off switch, writes are refused by the switch before schema changes.
        $this->rejectConflict(
            fn () => $service->execute($clinic, $actor, $rec, $this->linkRequest('apply', ['target' => (string) $inv, 'amount' => '20.00'])),
            'RECEIPT_LINKS_DISABLED',
            403
        );
        // Existing pre-release apply row remains readable without alteration.
        self::assertCount(1, ReceiptAllocation::history($this->db, $clinic, $rec));

        // Even with receiptLinksEnabled=true, schema guard MUST stop ALL writes with 503 BEFORE mutating anything.
        $checkoutConfig = config('FinanceCheckout');
        try {
            $checkoutConfig->receiptLinksEnabled = true;
            foreach ([
                $this->linkRequest('apply', ['target' => (string) $inv, 'amount' => '20.00']),
                $this->linkRequest('move', ['from' => (string) $inv, 'target' => (string) $invMoveTarget, 'amount' => '10.00']),
                $this->linkRequest('release', ['from' => (string) $inv, 'amount' => '10.00']),
                $this->linkRequest('refund', ['amount' => '10.00', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'payment_date' => $today]),
                $this->linkRequest('void'),
            ] as $op) {
                $this->rejectConflict(fn () => $service->execute($clinic, $actor, $rec, $op), 'RECEIPT_LINKS_SCHEMA_REQUIRED', 503);
            }
            $this->rejectConflict(
                fn () => $service->classify($clinic, $actor, $rec, 'patient_advance', 'Synthetic check', bin2hex(random_bytes(16))),
                'RECEIPT_LINKS_SCHEMA_REQUIRED',
                503
            );
        } finally {
            $checkoutConfig->receiptLinksEnabled = false;
        }

        // Assert zero writes, zero DDL changes, and zero alteration across ALL clinic rows.
        $ddlAfter = (string) ($this->db->query("SHOW CREATE TABLE {$table}")->getRowArray()['Create Table'] ?? '');
        self::assertSame($ddlBefore, $ddlAfter, 'Incompatible 2417a4bf schema must NOT be altered.');
        self::assertSame($linksBefore, $this->db->table(ReceiptAllocation::TABLE)->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray());
        self::assertSame($paymentsBefore, $this->db->table('finance_payments')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray());
        self::assertSame($auditBefore, $this->db->table('activity_logs')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray());
        self::assertSame(
            $financesBefore,
            $this->db->table('finances')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray()
        );

        // down() refuses on pre-release schema too.
        try {
            (new LinkStandaloneReceipts(\Config\Database::forge('tests')))->down();
            self::fail('2417a4bf down() must refuse to drop populated table.');
        } catch (\LogicException) {
            self::assertTrue($this->db->tableExists(ReceiptAllocation::TABLE));
        }

        $this->report('incompatible-2417a4bf', [
            'mode' => 'incompatible_draft_refusal',
            'pre_release_ref' => '2417a4bf',
            'pre_release_sha256' => self::PRE_RELEASE_MIGRATION_SHA256,
            'ddl_rejected_as_incompatible' => true,
            'ddl_unchanged' => true,
            'default_switch_blocked_403' => true,
            'schema_guard_blocked_all_ops_503' => true,
            'existing_row_readable' => true,
            'existing_rows_unaltered' => true,
            'down_refused' => true,
        ]);
    }
}
