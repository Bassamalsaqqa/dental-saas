<?php

declare(strict_types=1);

namespace Tests\unit;

require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

use App\Libraries\ApiRuntimeContext;
use App\Libraries\StudioContext;
use App\Models\ApiTokenModel;
use App\Services\FinanceSettlementRequestService;

/**
 * Portable routed HTTP regression tests for Issue #36 finance workflows.
 *
 * Uses the existing isolated PhaseBFixture + TestDatabasePreflight contract;
 * run only against a preflight-verified synthetic database (never production).
 */
final class Issue36FinanceWorkflowHttpTest extends \Tests\Support\PhaseBFixture
{
    private int $secondPatient;
    private string $apiToken;

    protected function setUp(): void
    {
        \Config\Services::resetSingle('settings');
        $config = new \Config\Database();
        $errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default);
        if ($errors || $config->defaultGroup !== 'tests') {
            $this->markTestSkipped('Isolated tests database configuration required by TestDatabasePreflight.');
        }
        $db = \Config\Database::connect('tests');
        $liveErrors = \Scripts\TestDatabasePreflight::validateLiveConnection($db);
        if ($liveErrors) {
            $this->markTestSkipped(implode('; ', $liveErrors));
        }
        $ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
        if (!$db->tableExists('_test_db_marker') || !$ownership['allowed']) {
            $this->markTestSkipped($ownership['reason']);
        }

        parent::setUp();
        foreach (['view', 'create', 'edit', 'delete', 'reports'] as $action) {
            $permission = $this->db->table('permissions')->where(['module' => 'finance', 'action' => $action])->get()->getRowArray();
            if (!$permission) {
                $this->db->table('permissions')->insert(['name' => ucfirst($action) . ' finance', 'module' => 'finance', 'action' => $action]);
                $permission = ['id' => (int) $this->db->insertID()];
            }
            $this->db->table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $permission['id'], 'granted' => 1]);
        }

        $this->setting('currency', 'ILS');
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->setting('timezone', 'UTC');
        $this->setting('dynamic_doctor_scheduling_enabled', false);

        $this->db->table('patients')->where('id', $this->patient)->update([
            'first_name' => 'Amira',
            'last_name' => 'Saleh',
            'phone' => '0599111222',
        ]);
        $this->db->table('patients')->insert([
            'clinic_id' => $this->clinic,
            'patient_id' => 'PAT-111',
            'first_name' => 'Omar',
            'last_name' => 'Haddad',
            'phone' => '599111222',
            'gender' => 'male',
            'status' => 'active',
            'created_by' => $this->actor,
        ]);
        $this->secondPatient = (int) $this->db->insertID();

        $this->apiToken = bin2hex(random_bytes(24));
        (new ApiTokenModel($this->db))->insert([
            'user_id' => $this->actor,
            'name' => 'i36-http-synthetic',
            'token_hash' => hash('sha256', $this->apiToken),
            'expires_at' => '2030-12-31 23:59:59',
        ]);

        $this->login();
    }

    protected function tearDown(): void
    {
        if (!$this->db) {
            ApiRuntimeContext::clear();
            \CodeIgniter\Test\CIUnitTestCase::tearDown();
            return;
        }
        if (isset($this->clinic)) {
            foreach ([
                'finance_receipt_links', 'finance_settlement_requests', 'finance_payments',
                'provider_payout_payments', 'provider_payouts', 'finances', 'activity_logs',
            ] as $table) {
                if ($this->db->tableExists($table) && $this->db->fieldExists('clinic_id', $table)) {
                    $this->db->table($table)->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->delete();
                }
            }
        }
        parent::tearDown();
    }

    private function insertFinance(array $overrides): int
    {
        $now = '2026-12-25 10:00:00';
        $row = array_merge([
            'clinic_id' => $this->clinic,
            'patient_id' => $this->patient,
            'transaction_id' => 'TXN-000' . random_int(100, 999),
            'transaction_type' => 'payment',
            'payment_status' => 'paid',
            'currency' => 'ILS',
            'amount_original' => '100.00',
            'exchange_rate' => '1.000000',
            'amount' => '100.00',
            'discount_amount' => '0.00',
            'tax_percentage' => '0.00',
            'tax_amount' => '0.00',
            'total_amount' => '100.00',
            'amount_paid' => '100.00',
            'balance_due' => '0.00',
            'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash',
            'service_type' => 'consultation',
            'description' => 'Synthetic row',
            'notes' => 'Initial note',
            'transaction_date' => '2026-12-20',
            'paid_date' => '2026-12-20',
            'created_by' => $this->actor,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);
        $this->db->table('finances')->insert($row);
        return (int) $this->db->insertID();
    }

    private function insertClassification(int $financeId, string $classification = 'patient_advance'): void
    {
        $row = $this->db->table('finances')->where('id', $financeId)->get()->getRowArray();
        $meta = json_encode([
            'operation' => 'classify',
            'receipt_id' => $financeId,
            'classification' => $classification,
            'reason' => 'Verified advance',
            'request_key' => str_repeat('c', 32),
            'prior_audit_id' => null,
            'prior_classification' => null,
            'terms_snapshot' => [
                'clinic_id' => $this->clinic,
                'patient_id' => (int) $row['patient_id'],
                'transaction_type' => (string) $row['transaction_type'],
                'payment_status' => (string) $row['payment_status'],
                'amount' => (string) $row['amount'],
                'total_amount' => (string) $row['total_amount'],
                'amount_original' => (string) $row['amount_original'],
                'currency' => (string) $row['currency'],
                'exchange_rate' => (string) $row['exchange_rate'],
                'payment_method' => (string) $row['payment_method'],
                'liquidity_account' => (string) $row['liquidity_account'],
                'paid_date' => (string) $row['paid_date'],
                'transaction_date' => (string) $row['transaction_date'],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->table('activity_logs')->insert([
            'clinic_id' => $this->clinic,
            'user_id' => $this->actor,
            'entity_type' => 'finance',
            'entity_id' => $financeId,
            'action' => 'receipt_classify',
            'description' => 'Synthetic receipt classification',
            'metadata' => $meta,
            'created_at' => '2026-12-25 10:00:00',
            'updated_at' => '2026-12-25 10:00:00',
        ]);
    }

    private function webPost(string $path, array $data, array $headers = [])
    {
        $hash = csrf_hash();
        $tokenName = config('Security')->tokenName;
        return $this->withSession(session()->get())->withHeaders(array_merge([
            'Cookie' => config('Security')->cookieName . '=' . $hash,
            'X-CSRF-TOKEN' => $hash,
        ], $headers))->post($path, array_merge([
            $tokenName => $hash,
            'rendered_context' => StudioContext::marker(),
        ], $data));
    }

    public function testGetFinancesDataZeroSearchAndUnknownInvoiceCollectionGate(): void
    {
        $withZero = $this->insertFinance(['transaction_id' => 'TXN-000101']);
        $zeroFree = $this->insertFinance([
            'patient_id' => $this->secondPatient,
            'transaction_id' => 'TXN-111122',
            'description' => 'Plain',
            'notes' => 'Plain',
        ]);
        $openInvoice = $this->insertFinance([
            'transaction_id' => 'TXN-000301',
            'transaction_type' => 'invoice',
            'payment_status' => 'pending',
            'amount_paid' => '0.00',
            'balance_due' => '100.00',
            'paid_date' => null,
        ]);
        $unknownInvoice = $this->insertFinance([
            'transaction_id' => 'TXN-000302',
            'transaction_type' => 'invoice',
            'payment_status' => 'partial',
            'amount_paid' => '50.00',
            'balance_due' => '50.00',
            'paid_date' => null,
        ]);

        // Ensure zero-free row ID does not contain '0'.
        if (str_contains((string) $zeroFree, '0')) {
            $this->db->table('finances')->where('id', $zeroFree)->delete();
            $zeroFree = null;
        }

        $expectedTotal = $zeroFree !== null ? 4 : 3;
        $respZero = $this->webPost('finance/getFinancesData', [
            'draw' => '1', 'start' => '0', 'length' => '50', 'search' => ['value' => '0'],
        ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $respZero->assertStatus(200);
        $jsonZero = json_decode($respZero->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($expectedTotal, $jsonZero['recordsTotal']);
        self::assertSame(3, $jsonZero['recordsFiltered']);
        self::assertCount(3, $jsonZero['data']);

        $byId = [];
        foreach ($jsonZero['data'] as $row) {
            $byId[(int) $row['id']] = $row;
        }
        self::assertArrayHasKey($withZero, $byId);
        if ($zeroFree !== null) {
            self::assertArrayNotHasKey($zeroFree, $byId);
        }
        self::assertTrue($byId[$openInvoice]['can_record_payment']);
        self::assertFalse($byId[$unknownInvoice]['can_record_payment']);

        foreach (['', " \u{00A0} "] as $unfiltered) {
            $resp = $this->webPost('finance/getFinancesData', [
                'draw' => '1', 'start' => '0', 'length' => '50', 'search' => ['value' => $unfiltered],
            ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
            $resp->assertStatus(200);
            $json = json_decode($resp->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($expectedTotal, $json['recordsFiltered']);
        }
    }

    public function testMetadataOnlyEditSavesOrdinaryClassifiedAndLegacyPaymentsWithLockedAuditIdentity(): void
    {
        $ordinary = $this->insertFinance(['transaction_id' => 'TXN-000101', 'amount' => '100.00', 'total_amount' => '100.00', 'amount_original' => '100.00', 'amount_paid' => '100.00']);
        $classified = $this->insertFinance(['transaction_id' => 'TXN-000102', 'amount' => '150.00', 'total_amount' => '150.00', 'amount_original' => '150.00', 'amount_paid' => '150.00']);
        $this->insertClassification($classified);
        $legacy = $this->insertFinance(['transaction_id' => 'TXN-000103', 'service_type' => null, 'amount' => '60.00', 'total_amount' => '60.00', 'amount_original' => '60.00', 'amount_paid' => '60.00']);

        $editHtml = $this->withSession(session()->get())->get("finance/{$ordinary}/edit")->getBody();
        self::assertMatchesRegularExpression('/<select[^>]*id="entry-service"[^>]*>/i', $editHtml);
        preg_match('/<select[^>]*id="entry-service"[^>]*>/i', $editHtml, $svc);
        self::assertDoesNotMatchRegularExpression('/\brequired\b/i', $svc[0]);
        preg_match('/<select[^>]*id="examinationSelect"[^>]*>/i', $editHtml, $exam);
        self::assertMatchesRegularExpression('/\bdisabled\b/i', $exam[0]);
        self::assertDoesNotMatchRegularExpression('/\bname="examination_id"/i', $exam[0]);

        foreach ([[$ordinary, '100.00', 'treatment'], [$classified, '150.00', 'consultation'], [$legacy, '60.00', '']] as [$id, $expectedAmount, $svcVal]) {
            $before = $this->db->table('finances')->where('id', $id)->get()->getRowArray();
            $pv = FinanceSettlementRequestService::parentVersion($before);
            $resp = $this->webPost("finance/{$id}/update", [
                'parent_version' => $pv,
                'service_type' => $svcVal,
                'description' => "Updated {$id}",
                'notes' => "Saved note {$id}",
            ]);
            self::assertTrue(in_array($resp->response()->getStatusCode(), [302, 303], true));
            self::assertStringNotContainsString('/edit', (string) $resp->response()->getHeaderLine('Location'));

            $after = $this->db->table('finances')->where('id', $id)->get()->getRowArray();
            self::assertSame("Saved note {$id}", $after['notes']);
            self::assertSame($expectedAmount, $after['amount']);
            self::assertSame($before['patient_id'], $after['patient_id']);
            self::assertSame($before['paid_date'], $after['paid_date']);
            self::assertSame($before['currency'], $after['currency']);
            if ($id === $legacy) {
                self::assertNull($after['service_type']);
            }

            $audit = $this->db->table('activity_logs')->where(['entity_id' => $id, 'action' => 'update'])->orderBy('id', 'DESC')->get(1)->getRowArray();
            self::assertNotNull($audit);
            self::assertStringContainsString('Amira Saleh', (string) $audit['description']);
            self::assertStringContainsString('payment', (string) $audit['description']);
            self::assertStringContainsString($expectedAmount, (string) $audit['description']);
        }
    }

    public function testForgedFinancialFieldsRejectedWithoutAuditOrBalanceMutation(): void
    {
        $ordinary = $this->insertFinance(['transaction_id' => 'TXN-000101']);
        $classified = $this->insertFinance(['transaction_id' => 'TXN-000102', 'amount' => '150.00', 'total_amount' => '150.00', 'amount_original' => '150.00', 'amount_paid' => '150.00']);
        $this->insertClassification($classified);

        $auditBefore = $this->db->table('activity_logs')->where('action', 'update')->countAllResults();
        $cases = [
            [$ordinary, ['amount_original' => '999.00']],
            [$ordinary, ['patient_id' => (string) $this->secondPatient]],
            [$ordinary, ['paid_date' => '2026-12-01']],
            [$classified, ['amount_original' => '888.00']],
            [$classified, ['payment_method' => 'card']],
            [$classified, ['currency' => 'USD']],
        ];
        foreach ($cases as [$id, $forged]) {
            $before = $this->db->table('finances')->where('id', $id)->get()->getRowArray();
            $resp = $this->webPost("finance/{$id}/update", array_merge([
                'parent_version' => FinanceSettlementRequestService::parentVersion($before),
                'notes' => 'SHOULD_NOT_SAVE',
            ], $forged));
            self::assertStringContainsString('/edit', (string) $resp->response()->getHeaderLine('Location'));
        }

        self::assertSame($auditBefore, $this->db->table('activity_logs')->where('action', 'update')->countAllResults());
        self::assertSame('100.00', $this->db->table('finances')->where('id', $ordinary)->get()->getRow('amount'));
        self::assertSame('150.00', $this->db->table('finances')->where('id', $classified)->get()->getRow('amount'));
    }

    public function testApiV1StaleIfMatchReturns412AndForgedAmountReturns409(): void
    {
        $paymentId = $this->insertFinance(['transaction_id' => 'TXN-000101']);
        ApiRuntimeContext::clear();
        session()->destroy();

        $headers = ['Authorization' => 'Bearer ' . $this->apiToken, 'X-Clinic-Id' => (string) $this->clinic, 'Accept' => 'application/json'];
        $show = $this->withHeaders($headers)->get("api/v1/finances/{$paymentId}");
        $show->assertStatus(200);
        $etag = $show->response()->getHeaderLine('ETag');
        self::assertNotSame('', $etag);

        $stale = $this->withHeaders($headers + ['If-Match' => '"stale-etag-0000"'])
            ->withBodyFormat('json')
            ->put("api/v1/finances/{$paymentId}", ['notes' => 'Should fail']);
        $stale->assertStatus(412);

        $forged = $this->withHeaders($headers + ['If-Match' => $etag])
            ->withBodyFormat('json')
            ->put("api/v1/finances/{$paymentId}", ['amount_original' => '999.00']);
        $forged->assertStatus(409);
        self::assertSame('100.00', $this->db->table('finances')->where('id', $paymentId)->get()->getRow('amount'));
    }

    public function testWritesOnPatientLedgerSeparatesRecordedStatusFromCurrencyEvidence(): void
    {
        $config = config('FinanceCheckout');
        $previous = $config->receiptLinksEnabled;
        $config->receiptLinksEnabled = true;
        try {
            $ids = [];
            foreach (range(1, 3) as $number) {
                $ids[] = $this->insertFinance(['transaction_id' => "HIST-$number",
                    'created_at' => '2025-01-05 10:00:00', 'transaction_date' => '2025-01-05', 'paid_date' => '2025-01-05']);
            }
            $unknown = $this->insertFinance(['transaction_id' => 'UNVERIFIED', 'transaction_type' => 'invoice',
                'payment_status' => 'partial', 'amount_paid' => '50.00', 'balance_due' => '50.00', 'paid_date' => null]);
            $today = gmdate('Y-m-d');
            $control = $this->insertFinance(['transaction_id' => 'CONTROL', 'transaction_date' => $today, 'paid_date' => $today]);
            $tab = "patient/{$this->patient}?tab=finances";
            $page = $this->withSession(session()->get())->get($tab);
            $page->assertStatus(200);
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            $xpath = new \DOMXPath($doc);
            $actions = static fn(int $id) => $xpath->query("//div[@id='finances-content']//a[contains(@class,'patient-table-action') and contains(@href,'/finance/$id?')]");
            foreach ($ids as $id) {
                self::assertSame(1, $actions($id)->length);
                $link = $actions($id)->item(0);
                $row = $xpath->query('ancestor::tr', $link)->item(0);
                self::assertStringContainsString(lang('Finance.paid'), $row->textContent);
                self::assertStringContainsString(lang('ReceiptLink.reasonCurrencyUnverified'), $row->textContent);
                $target = $link->getAttribute('href');
                self::assertStringContainsString(rawurlencode($tab), $target);
                $detail = $this->withSession(session()->get())->get('finance/' . $id . '?' . parse_url($target, PHP_URL_QUERY));
                $detail->assertStatus(200);
                self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), $detail->getBody());
                self::assertStringContainsString(lang('ReceiptLink.reconcileEvidence'), $detail->getBody());
                self::assertStringNotContainsString('data-rl-form=', $detail->getBody());
            }
            self::assertSame(1, $actions($unknown)->length);
            self::assertStringContainsString(lang('ReceiptLink.invoiceBalanceUnavailableReason'), $page->getBody());
            self::assertSame(2, $actions($control)->length);
            self::assertStringContainsString('correct=1', $actions($control)->item(1)->getAttribute('href'));
            $detail = $this->withSession(session()->get())->get("finance/$control?correct=1");
            self::assertStringContainsString('data-rl-form="void"', $detail->getBody());
        } finally {
            $config->receiptLinksEnabled = $previous;
        }
    }

    public function testPostedDirectRefundAndAdjustmentAreDetailsOnlyOnBothTransports(): void
    {
        $ids = [];
        $read = fn(int $id) => $this->db->table('finances')
            ->where(['clinic_id' => $this->clinic, 'id' => $id])->get()->getRowArray();
        $terms = ['amount_original' => '311.00', 'payment_method' => 'card',
            'patient_id' => (string) $this->secondPatient, 'transaction_date' => '2026-12-02'];
        foreach (['refund', 'adjustment'] as $type) {
            $id = $this->insertFinance(['transaction_type' => $type, 'transaction_id' => 'HIST-' . $type]);
            $ids[] = $id;
            $before = $read($id);
            $edit = $this->withSession(session()->get())->get("finance/$id/edit");
            $edit->assertStatus(200);
            self::assertStringContainsString('name="notes"', $edit->getBody());
            self::assertDoesNotMatchRegularExpression('/name="(amount_original|patient_id|payment_method|transaction_date)"/', $edit->getBody());
            $base = ['parent_version' => FinanceSettlementRequestService::parentVersion($before),
                'transaction_type' => $type, 'currency' => 'ILS', 'service_type' => 'consultation'];
            $bad = $this->webPost("finance/$id/update", $base + $terms + ['notes' => 'rejected']);
            self::assertStringContainsString('/edit', $bad->response()->getHeaderLine('Location'));
            self::assertSame($before, $read($id));
            $audit = fn() => $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic,
                'entity_type' => 'finance', 'entity_id' => $id, 'action' => 'update'])->countAllResults();
            self::assertSame(0, $audit());
            $this->webPost("finance/$id/update", $base + ['notes' => 'verified']);
            self::assertSame(1, $audit());
            $after = $read($id);
            self::assertSame('verified', $after['notes']);
            self::assertSame([], array_diff_key(array_diff_assoc($after, $before), array_flip(['notes', 'updated_at'])));
        }

        ApiRuntimeContext::clear();
        session()->destroy();
        $headers = ['Authorization' => 'Bearer ' . $this->apiToken, 'X-Clinic-Id' => (string) $this->clinic, 'Accept' => 'application/json'];
        foreach ($ids as $id) {
            $before = $read($id);
            $url = "api/v1/finances/$id";
            $etag = $this->withHeaders($headers)->get($url)->response()->getHeaderLine('ETag');
            self::assertNotSame('', $etag);
            foreach ($terms + ['due_date' => '2026-12-03'] as $key => $value) {
                $this->withHeaders($headers + ['If-Match' => $etag])->withBodyFormat('json')
                    ->put($url, [$key => $value, 'notes' => 'rejected'])->assertStatus(409);
                self::assertSame($before, $read($id));
            }
            $this->withHeaders($headers + ['If-Match' => $etag])->withBodyFormat('json')
                ->put($url, ['notes' => 'API note'])->assertStatus(200);
            $after = $read($id);
            self::assertSame('API note', $after['notes']);
            self::assertSame([], array_diff_key(array_diff_assoc($after, $before), array_flip(['notes', 'updated_at'])));
        }
    }

    public function testOtherClinicDirectHistoryIsConcealedOnWebAndApi(): void
    {
        $id = $this->insertFinance(['clinic_id' => $this->otherClinic, 'patient_id' => null,
            'transaction_type' => 'refund', 'transaction_id' => 'HIST-OTHER']);
        $read = fn() => $this->db->table('finances')->where('id', $id)->get()->getRowArray();
        $before = $read();
        foreach ([
            fn() => $this->withSession(session()->get())->get("finance/$id/edit"),
            fn() => $this->webPost("finance/$id/update", ['notes' => 'rejected']),
        ] as $request) {
            try {
                $request()->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
        }
        ApiRuntimeContext::clear();
        session()->destroy();
        $headers = ['Authorization' => 'Bearer ' . $this->apiToken, 'X-Clinic-Id' => (string) $this->clinic,
            'Accept' => 'application/json'];
        $this->withHeaders($headers)->get("api/v1/finances/$id")->assertStatus(404);
        $this->withHeaders($headers + ['If-Match' => '"stale-etag-0000"'])->withBodyFormat('json')
            ->put("api/v1/finances/$id", ['notes' => 'rejected'])->assertStatus(404);
        self::assertSame($before, $read());
    }

    public function testPayoutLinkedPaymentKeepsAllocationAndRejectsFinancialChanges(): void
    {
        $id = $this->insertFinance(['transaction_id' => 'TXN-PAYOUT']);
        $this->db->table('provider_payouts')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $id, 'patient_id' => $this->patient,
            'provider_type' => 'user', 'provider_user_id' => $this->actor, 'provider_name_snapshot' => 'Test provider',
            'split_mode' => 'percentage', 'split_value' => '40.00', 'gross_amount' => '100.00',
            'provider_share_amount' => '40.00', 'clinic_share_amount' => '60.00', 'provider_paid_amount' => '0.00',
            'provider_balance_due' => '40.00', 'status' => 'pending', 'currency' => 'ILS', 'created_by' => $this->actor,
            'created_at' => '2026-12-25 10:00:00', 'updated_at' => '2026-12-25 10:00:00',
        ]);
        $read = fn() => $this->db->table('finances')->where('id', $id)->get()->getRowArray();
        $payout = fn() => $this->db->table('provider_payouts')->where('finance_id', $id)->get()->getResultArray();
        $before = $read();
        $allocation = $payout();
        self::assertCount(1, $allocation);
        $base = ['parent_version' => FinanceSettlementRequestService::parentVersion($before)];
        foreach ([['amount' => '120.00'], ['provider_split_value' => ['90.00']]] as $change) {
            $this->webPost("finance/$id/update", $base + $change + ['notes' => 'rejected']);
            self::assertSame($before, $read());
            self::assertSame($allocation, $payout());
        }
        $this->webPost("finance/$id/update", $base + ['notes' => 'receipt checked']);
        self::assertSame('receipt checked', $read()['notes']);
        self::assertSame($allocation, $payout());
        $this->webPost("finance/$id/update", $base + ['notes' => 'stale']);
        self::assertSame('receipt checked', $read()['notes']);
    }

    public function testServerBoundTargetedRefundRejectsOmissionSubstitutionAndMismatchWhilePreservingReplay(): void
    {
        $invoiceId = $this->insertFinance([
            'transaction_id' => 'TXN-000200',
            'transaction_type' => 'invoice',
            'transaction_date' => '2026-12-23',
            'paid_date' => '2026-12-23',
        ]);
        $now = '2026-12-25 10:00:00';
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $invoiceId, 'amount' => '50.00', 'currency' => 'ILS',
            'amount_original' => '50.00', 'exchange_rate' => '1.000000', 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $r1 = (int) $this->db->insertID();
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $invoiceId, 'amount' => '50.00', 'currency' => 'ILS',
            'amount_original' => '50.00', 'exchange_rate' => '1.000000', 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $r2 = (int) $this->db->insertID();

        $ctxResp = $this->withSession(session()->get())->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
            'X-Studio-Settlement' => 'document',
            'X-Studio-Target-Receipt' => (string) $r2,
        ])->get("finance/settlement-context?operation=refund&targets={$invoiceId}");
        $ctxResp->assertStatus(200);
        $ctxJson = json_decode($ctxResp->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($r2, (int) ($ctxJson['context']['target_receipt_id'] ?? 0));
        $rk = $ctxJson['context']['request_key'];
        $rev = $ctxJson['context']['settlement_revision'];

        $baseRefund = [
            'request_key' => $rk, 'settlement_revision' => $rev, 'amount' => '20.00',
            'payment_date' => '2026-12-23', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'notes' => 'Targeted refund verification',
        ];
        $hdrs = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json', 'X-Studio-Settlement' => 'document'];

        foreach ([
            $baseRefund,
            $baseRefund + ['related_payment_id' => (string) $r1],
            $baseRefund + ['expected_receipt_id' => (string) $r2, 'related_payment_id' => (string) $r1],
        ] as $bad) {
            $resp = $this->webPost("finance/{$invoiceId}/payments/refund", $bad, $hdrs);
            $resp->assertStatus(200);
            self::assertFalse(json_decode($resp->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);
        }
        self::assertSame(0, $this->db->table('finance_payments')->where(['finance_id' => $invoiceId, 'type' => 'refund'])->countAllResults());

        $exact = $baseRefund + ['expected_receipt_id' => (string) $r2, 'related_payment_id' => (string) $r2];
        $ok = $this->webPost("finance/{$invoiceId}/payments/refund", $exact, $hdrs);
        $ok->assertStatus(200);
        self::assertTrue(json_decode($ok->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);

        $replay = $this->webPost("finance/{$invoiceId}/payments/refund", $exact, $hdrs);
        $replayJson = json_decode($replay->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($replayJson['success'] && ($replayJson['request_replayed'] ?? false));

        $reused = $this->webPost("finance/{$invoiceId}/payments/refund", $baseRefund + ['related_payment_id' => (string) $r1], $hdrs);
        $reused->assertStatus(409);

        $refunds = $this->db->table('finance_payments')->where(['finance_id' => $invoiceId, 'type' => 'refund'])->get()->getResultArray();
        self::assertCount(1, $refunds);
        self::assertSame($r2, (int) $refunds[0]['related_payment_id']);
        self::assertSame('20.00', $refunds[0]['amount']);

        $origin = "patient/{$this->patient}?tab=finances";
        $document = $this->withSession(session()->get())->withHeaders([])
            ->get("finance/$invoiceId?correct_receipt=$r2&return_to=" . rawurlencode($origin));
        $document->assertStatus(200);
        $html = $document->getBody();
        self::assertSame(1, substr_count($html, 'data-finance-void-payment="' . $r2 . '"'));
        self::assertSame(1, preg_match('/data-preselect-receipt="' . $r2 . '"\s+data-settlement-review="([^"]+)"/', $html, $review));
        self::assertStringContainsString('30.00 ILS', $html);
        self::assertStringContainsString('review=payments&amp;return_to=' . rawurlencode($origin) . '#payment-history', $html);
        $next = $this->withSession(session()->get())->withHeaders($hdrs + [
            'X-Studio-Target-Receipt' => (string) $r2, 'X-Studio-Review' => $review[1],
        ])->get("finance/settlement-context?operation=refund&targets=$invoiceId");
        $next->assertStatus(200);
        $context = json_decode($next->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
        $again = ['request_key' => $context['request_key'], 'settlement_revision' => $context['settlement_revision'],
            'amount' => '5.00'] + $exact;
        $accepted = $this->webPost("finance/$invoiceId/payments/refund", $again, $hdrs);
        self::assertTrue(json_decode($accepted->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);
        $rows = $this->db->table('finance_payments')->where(['finance_id' => $invoiceId, 'type' => 'refund'])
            ->orderBy('id')->get()->getResultArray();
        self::assertSame(['20.00', '5.00'], array_column($rows, 'amount'));
        self::assertSame([$r2, $r2], array_map('intval', array_column($rows, 'related_payment_id')));
    }

    public function testTwoTabRefundBindingsResistCrossTabOverwriteAndLostBindingFallback(): void
    {
        $invoiceId = $this->insertFinance([
            'transaction_id' => 'TXN-000202',
            'transaction_type' => 'invoice',
            'transaction_date' => '2026-12-23',
            'paid_date' => '2026-12-23',
        ]);
        $now = '2026-12-25 10:00:00';
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $invoiceId, 'amount' => '50.00', 'currency' => 'ILS',
            'amount_original' => '50.00', 'exchange_rate' => '1.000000', 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $r11 = (int) $this->db->insertID();
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $invoiceId, 'amount' => '50.00', 'currency' => 'ILS',
            'amount_original' => '50.00', 'exchange_rate' => '1.000000', 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $r12 = (int) $this->db->insertID();

        $issue = function (?int $target = null) use ($invoiceId): array {
            $headers = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json', 'X-Studio-Settlement' => 'document'];
            if ($target !== null) {
                $headers['X-Studio-Target-Receipt'] = (string) $target;
            }
            $resp = $this->withSession(session()->get())->withHeaders($headers)
                ->get("finance/settlement-context?operation=refund&targets={$invoiceId}");
            $resp->assertStatus(200);
            return json_decode($resp->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
        };
        $hdrs = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json', 'X-Studio-Settlement' => 'document'];

        // Open Tab A targeting #12, then Tab B targeting #11 on the same invoice.
        $ctx12 = $issue($r12);
        $ctx11 = $issue($r11);
        self::assertSame($r12, (int) ($ctx12['target_receipt_id'] ?? 0));
        self::assertSame($r11, (int) ($ctx11['target_receipt_id'] ?? 0));

        // Submitting Tab A with omission, sibling #11 (with or without X-Studio-Settlement header) must fail closed.
        foreach ([
            [$hdrs, []],
            [$hdrs, ['related_payment_id' => (string) $r11]],
            [['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'], ['related_payment_id' => (string) $r11]],
        ] as [$reqHeaders, $extra]) {
            $bad = $this->webPost("finance/{$invoiceId}/payments/refund", [
                'request_key' => $ctx12['request_key'],
                'settlement_revision' => $ctx12['settlement_revision'],
                'amount' => '20.00', 'payment_date' => '2026-12-23', 'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash', 'notes' => 'Two-tab attack',
            ] + $extra, $reqHeaders);
            $bad->assertStatus(200);
            self::assertFalse(json_decode($bad->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);
        }
        self::assertSame(0, $this->db->table('finance_payments')->where(['finance_id' => $invoiceId, 'type' => 'refund'])->countAllResults());

        // Matching Tab A submission succeeds and keeps replay intact even after clearing session bindings.
        $exact = [
            'request_key' => $ctx12['request_key'], 'settlement_revision' => $ctx12['settlement_revision'],
            'expected_receipt_id' => (string) $r12, 'related_payment_id' => (string) $r12,
            'amount' => '20.00', 'payment_date' => '2026-12-23', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'notes' => 'Two-tab valid refund',
        ];
        $ok = $this->webPost("finance/{$invoiceId}/payments/refund", $exact, $hdrs);
        $ok->assertStatus(200);
        self::assertTrue(json_decode($ok->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);

        session()->remove(['studio_settlement_reviews', 'studio_settlement_refund_targets']);
        $replay = $this->webPost("finance/{$invoiceId}/payments/refund", $exact, $hdrs);
        $replayJson = json_decode($replay->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($replayJson['success'] && ($replayJson['request_replayed'] ?? false));

        // Fresh document refund with lost/expired binding fails closed (no silent untargeted fallback).
        $fresh = (new \App\Services\FinanceSettlementRequestService($this->db))->issue($this->clinic, $this->actor, 'refund', [$invoiceId]);
        $lost = $this->webPost("finance/{$invoiceId}/payments/refund", [
            'request_key' => $fresh['request_key'], 'settlement_revision' => $fresh['settlement_revision'],
            'related_payment_id' => (string) $r11, 'amount' => '10.00', 'payment_date' => '2026-12-23',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'notes' => 'Lost binding',
        ], $hdrs);
        $lost->assertStatus(200);
        self::assertFalse(json_decode($lost->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);

        // Legitimate untargeted document refund remains supported.
        $ctxUntargeted = $issue(null);
        $untargeted = $this->webPost("finance/{$invoiceId}/payments/refund", [
            'request_key' => $ctxUntargeted['request_key'], 'settlement_revision' => $ctxUntargeted['settlement_revision'],
            'related_payment_id' => (string) $r11, 'amount' => '10.00', 'payment_date' => '2026-12-23',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'notes' => 'Untargeted valid refund',
        ], $hdrs);
        $untargeted->assertStatus(200);
        self::assertTrue(json_decode($untargeted->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);

        // Eviction + stripped X-Studio-Settlement header MUST fail closed (never downgrade to untargeted).
        $evictInvId = $this->insertFinance([
            'transaction_id' => 'TXN-000204',
            'transaction_type' => 'invoice',
            'transaction_date' => '2026-12-23',
            'paid_date' => '2026-12-23',
        ]);
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $evictInvId, 'amount' => '50.00', 'currency' => 'ILS',
            'amount_original' => '50.00', 'exchange_rate' => '1.000000', 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $ev1 = (int) $this->db->insertID();
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $evictInvId, 'amount' => '50.00', 'currency' => 'ILS',
            'amount_original' => '50.00', 'exchange_rate' => '1.000000', 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $ev2 = (int) $this->db->insertID();
        $issueEv = function (?int $target = null) use ($evictInvId): array {
            $headers = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json', 'X-Studio-Settlement' => 'document'];
            if ($target !== null) {
                $headers['X-Studio-Target-Receipt'] = (string) $target;
            }
            $resp = $this->withSession(session()->get())->withHeaders($headers)
                ->get("finance/settlement-context?operation=refund&targets={$evictInvId}");
            $resp->assertStatus(200);
            return json_decode($resp->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
        };
        $ctxEvicted = $issueEv($ev1);
        $issueEv($ev2);
        for ($i = 0; $i < 130; $i++) {
            $unrelatedKey = 'v1.' . $this->clinic . '.' . $this->actor . '.refund.' . str_repeat('0', 16) . '.' . str_pad(dechex($i + 1), 32, '0', STR_PAD_LEFT);
            \App\Libraries\SettlementReview::rememberUntargetedRefund(999000 + $i, $unrelatedKey);
        }
        self::assertSame('expired', \App\Libraries\SettlementReview::refundBinding($evictInvId, $ctxEvicted['request_key'])['status']);
        $evictedStripped = $this->webPost("finance/{$evictInvId}/payments/refund", [
            'request_key' => $ctxEvicted['request_key'], 'settlement_revision' => $ctxEvicted['settlement_revision'],
            'related_payment_id' => (string) $ev2, 'amount' => '10.00', 'payment_date' => '2026-12-23',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'notes' => 'Evicted header stripped',
        ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $evictedStripped->assertStatus(200);
        self::assertFalse(json_decode($evictedStripped->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);
        self::assertSame(0, $this->db->table('finance_payments')->where(['finance_id' => $evictInvId, 'type' => 'refund'])->countAllResults());

        // Complete loss of BOTH binding stores + omitted X-Studio-Settlement header before an uncommitted targeted submit MUST fail closed.
        $ctxBothCleared = $issueEv($ev1);
        session()->remove(['studio_settlement_reviews', 'studio_settlement_refund_targets', 'studio_settlement_refund_evicted']);
        self::assertSame('missing', \App\Libraries\SettlementReview::refundBinding($evictInvId, $ctxBothCleared['request_key'])['status']);
        $bothClearedResp = $this->webPost("finance/{$evictInvId}/payments/refund", [
            'request_key' => $ctxBothCleared['request_key'], 'settlement_revision' => $ctxBothCleared['settlement_revision'],
            'related_payment_id' => (string) $ev2, 'amount' => '10.00', 'payment_date' => '2026-12-23',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'notes' => 'All binding stores cleared',
        ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $bothClearedResp->assertStatus(200);
        self::assertFalse(json_decode($bothClearedResp->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);
        self::assertSame(0, $this->db->table('finance_payments')->where(['finance_id' => $evictInvId, 'type' => 'refund'])->countAllResults());

        // Explicitly registered non-document refund context (via settlement-context without document header) remains supported.
        $nonDocResp = $this->withSession(session()->get())->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get("finance/settlement-context?operation=refund&targets={$evictInvId}");
        $nonDocResp->assertStatus(200);
        $nonDocCtx = json_decode($nonDocResp->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
        self::assertSame('non_document', \App\Libraries\SettlementReview::refundBinding($evictInvId, $nonDocCtx['request_key'])['status']);
        $nonDocPost = $this->webPost("finance/{$evictInvId}/payments/refund", [
            'request_key' => $nonDocCtx['request_key'], 'settlement_revision' => $nonDocCtx['settlement_revision'],
            'related_payment_id' => (string) $ev1, 'amount' => '10.00', 'payment_date' => '2026-12-23',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'notes' => 'Registered non-document refund',
        ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $nonDocPost->assertStatus(200);
        self::assertTrue(json_decode($nonDocPost->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);

        // Mixed eligible/ineligible picker filters out missing-currency, contradictory-rate, and unsupported-currency receipts while keeping verified receipt.
        $mixedId = $this->insertFinance([
            'transaction_id' => 'TXN-000203',
            'transaction_type' => 'invoice',
            'amount' => '200.00', 'total_amount' => '200.00', 'amount_original' => '200.00', 'amount_paid' => '200.00',
            'transaction_date' => '2026-12-23', 'paid_date' => '2026-12-23',
        ]);
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $mixedId, 'amount' => '50.00', 'currency' => null,
            'amount_original' => null, 'exchange_rate' => null, 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $badNull = (int) $this->db->insertID();
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $mixedId, 'amount' => '50.00', 'currency' => 'ILS',
            'amount_original' => '50.00', 'exchange_rate' => '2.000000', 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $badRate = (int) $this->db->insertID();
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $mixedId, 'amount' => '50.00', 'currency' => 'CAD',
            'amount_original' => '20.00', 'exchange_rate' => '2.500000', 'type' => 'payment', 'payment_method' => 'card',
            'liquidity_account' => 'bank', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $badUnsupportedCurrency = (int) $this->db->insertID();
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $mixedId, 'amount' => '50.00', 'currency' => 'ILS',
            'amount_original' => '50.00', 'exchange_rate' => '1.000000', 'type' => 'payment', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-12-23', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $goodReceipt = (int) $this->db->insertID();

        $mixedCtxResp = $this->withSession(session()->get())->withHeaders($hdrs)
            ->get("finance/settlement-context?operation=refund&targets={$mixedId}");
        $mixedCtxResp->assertStatus(200);
        $mixedCtx = json_decode($mixedCtxResp->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
        self::assertArrayNotHasKey($badNull, $mixedCtx['reversible']);
        self::assertArrayNotHasKey($badRate, $mixedCtx['reversible']);
        self::assertArrayNotHasKey($badUnsupportedCurrency, $mixedCtx['reversible']);
        self::assertArrayHasKey($goodReceipt, $mixedCtx['reversible']);

        // Contradictory-rate receipt void is refused by the locked writer (no fabricated 25 ILS original).
        $voidCtxResp = $this->withSession(session()->get())->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get("finance/settlement-context?operation=void&targets={$mixedId}");
        $voidCtxResp->assertStatus(200);
        $voidCtx = json_decode($voidCtxResp->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
        self::assertArrayNotHasKey($badRate, $voidCtx['reversible']);
        $voidBadRate = $this->webPost("finance/{$mixedId}/payments/{$badRate}/void", [
            'request_key' => $voidCtx['request_key'], 'settlement_revision' => $voidCtx['settlement_revision'],
            'notes' => 'Must refuse contradictory rate 2',
        ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $voidBadRate->assertStatus(200);
        self::assertFalse(json_decode($voidBadRate->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);
        self::assertSame(0, $this->db->table('finance_payments')->where(['finance_id' => $mixedId, 'type' => 'void'])->countAllResults());
    }
}
