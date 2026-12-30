<?php

declare(strict_types=1);

namespace Tests\unit;

$creationWorker = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__;
if ($creationWorker) {
    if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--creation-worker' || getcwd() !== dirname(__DIR__, 2)) {
        exit(2);
    }
    pcntl_alarm(25);
    require 'vendor/autoload.php';
    require 'system/Test/bootstrap.php';
}
require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

use App\Libraries\ApiRuntimeContext;
use App\Libraries\PatientHistoryReturn;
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
    private ?\Config\FinanceCheckout $originalCheckout = null;

    private function mockReceiptReview(): void
    {
        $this->originalCheckout = config('FinanceCheckout');
        $fixture = clone $this->originalCheckout;
        $fixture->receiptLinksEnabled = true;
        \CodeIgniter\Config\Factories::injectMock('config', 'FinanceCheckout', $fixture);
    }

    private function verifiedDatabase(): \CodeIgniter\Database\BaseConnection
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
        return $db;
    }

    protected function setUp(): void
    {
        $this->verifiedDatabase();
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
        if ($this->originalCheckout !== null) {
            \CodeIgniter\Config\Factories::injectMock('config', 'FinanceCheckout', $this->originalCheckout);
        }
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
        return $this->withSession()->withHeaders(array_merge([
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
            self::assertSame(6, $actions($control)->length);
            foreach (['refund', 'void', 'replace', 'transfer'] as $operation) {
                self::assertSame(1, $xpath->query("//a[contains(@href,'/finance/$control?') and @data-ledger-action='$operation']")->length);
            }
            self::assertStringContainsString('correct=1', $actions($control)->item(1)->getAttribute('href'));
            $detail = $this->withSession(session()->get())->get("finance/$control?correct=1");
            self::assertStringContainsString('data-rl-form="void"', $detail->getBody());
        } finally {
            $config->receiptLinksEnabled = $previous;
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['refund', '20.00', null], 'unlinked refund')]
    #[\PHPUnit\Framework\Attributes\TestWith(['void', '100.00', null], 'unlinked void')]
    #[\PHPUnit\Framework\Attributes\TestWith(['refund', '20.00', '80.00'], 'linked partial refund')]
    #[\PHPUnit\Framework\Attributes\TestWith(['void', '100.00', '0.00'], 'linked void')]
    #[\PHPUnit\Framework\Attributes\TestWith(['refund', '20.00', null, 'payment'], 'linked plus unexpected payment')]
    #[\PHPUnit\Framework\Attributes\TestWith(['refund', '20.00', null, 'refund'], 'linked plus unexpected refund')]
    public function testPatientCashSummaryRequiresReconciledReversals(
        string $type, string $amount, ?string $net, ?string $extra = null
    ): void
    {
        $today = gmdate('Y-m-d');
        $id = $this->insertFinance(['transaction_id' => 'CASH-HISTORY', 'transaction_date' => $today,
            'paid_date' => $today, 'created_at' => $today . ' 10:00:00']);
        $scope = ['clinic_id' => $this->clinic, 'finance_id' => $id];
        $linked = $net !== null || $extra !== null;
        if ($linked) {
            $path = "finance/$id/receipt-link";
            $terms = ['key' => bin2hex(random_bytes(16)), 'operation' => $type, 'reason' => 'Confirmed correction',
                'rendered_clinic_id' => (string) $this->clinic];
            if ($type === 'refund') {
                $terms += ['amount' => $amount, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash'];
            }
            $review = $this->webPost($path, $terms);
            self::assertStringContainsString('review_link=', $review->response()->getHeaderLine('Location'));
            $this->webPost($path, ['confirm' => '1'] + $terms);
        }
        if ($net === null) {
            $this->db->table('finance_payments')->insert($scope + [
                'type' => $extra ?? $type, 'amount' => $amount, 'currency' => 'ILS', 'amount_original' => $amount,
                'exchange_rate' => '1.000000', 'payment_date' => $today, 'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash', 'created_by' => $this->actor, 'created_at' => $today . ' 11:00:00',
            ]);
        }
        $events = fn() => $this->db->table('finance_payments')->where($scope)->orderBy('id')->get()->getResultArray();
        $before = $events();
        self::assertSame($extra ? [$amount, $amount] : [$amount], array_column($before, 'amount'));
        self::assertSame($extra ? [$type, $extra] : [$type], array_column($before, 'type'));
        self::assertSame((int) $linked, $this->db->table('finance_receipt_links')->where([
            'clinic_id' => $this->clinic, 'receipt_id' => $id, 'operation' => $type,
        ])->countAllResults());
        $trail = (new \App\Services\MoneyTrailService($this->db))->forPatient($this->clinic, $this->patient);
        self::assertSame($extra ? ['ILS', 'ILS'] : ['ILS'], array_column($trail['payment_rows'], 'booked_unit'));
        self::assertSame($net === null, !empty($trail['finance_rows'][0]['standalone_receipt_ambiguous']));
        self::assertSame(100.0, $trail['summary']['cash_received']);
        self::assertSame($net === null ? null : (float) $amount, $trail['summary']['refunded']);
        self::assertSame($net === null ? null : (float) $net, $trail['summary']['net_settled']);
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $page = $this->withSession()->get("patient/$this->patient?tab=finances");
            $page->assertStatus(200);
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            $xpath = new \DOMXPath($doc);
            $amounts = [];
            foreach ($xpath->query("//dl[contains(@class,'patient-statement')]/div") as $row) {
                $amounts[$xpath->evaluate('string(dt)', $row)] = $xpath->evaluate('string(dd)', $row);
            }
            $unknown = lang('Finance.historicalBalanceUnavailable', [], $locale);
            self::assertSame('100.00 ILS', $amounts[lang('Finance.grossCollections', [], $locale)]);
            self::assertSame($net === null ? $unknown : "$amount ILS", $amounts[lang('Finance.refundsAndVoids', [], $locale)]);
            self::assertSame($net === null ? $unknown : "$net ILS", $amounts[lang('Finance.netCashReceived', [], $locale)]);
            if ($net === null) {
                self::assertStringContainsString(lang('ReceiptLink.reasonUnlinkedPayments', [], $locale), $doc->textContent);
                self::assertStringNotContainsString(lang('ReceiptLink.reasonCurrencyUnverified', [], $locale), $doc->textContent);
            }
        }
        if ($extra) {
            foreach (["finance/$id", "finance/$id/invoice"] as $url) {
                $this->login('en');
                $page = $this->withSession()->get($url);
                $page->assertStatus(200);
                self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable', [], 'en'), $page->getBody(), $url);
                self::assertStringNotContainsString('data-rl-form="refund"', $page->getBody());
            }
        }
        if ($linked) {
            ApiRuntimeContext::clear();
            session()->destroy();
            $document = $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiToken, 'X-Clinic-Id' => (string) $this->clinic,
                'Accept' => 'application/json'])->get("api/v1/finances/$id");
            $document->assertStatus(200);
            $data = json_decode($document->getJSON(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($net, $data['standalone_receipt']['net_base']);
            self::assertSame($extra !== null, !empty($data['standalone_receipt_ambiguous']));
        }
        self::assertSame($before, $events());
    }

    public function testStandaloneCorrectionsMatchEvidenceAcrossPatientFinanceDayAndDetail(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update(['features_json' => '{"finance_reports":{"enabled":true}}']);
        $today = gmdate('Y-m-d');
        $base = ['transaction_date' => $today, 'paid_date' => $today, 'created_at' => $today . ' 10:00:00',
            'amount' => '89.50', 'amount_original' => '89.50', 'amount_paid' => '89.50', 'total_amount' => '89.50'];
        $cases = [
            'CURRENT' => [[], null], 'HISTORICAL' => [['transaction_date' => '2026-01-02'], null],
            'ORIGINAL-MISSING' => [['currency' => ''], 'reasonCurrencyUnverified'],
            'ORIGINAL-UNSUPPORTED' => [['currency' => 'BDT'], 'reasonCurrencyUnverified'],
            'ORIGINAL-DIFFERENT' => [['currency' => 'USD'], 'reasonCurrencyUnverified'],
            'FX' => [['currency' => 'USD', 'exchange_rate' => '3.580000', 'amount_original' => '25.00'], 'reasonFxConverted'],
            'PAYMENT' => [[], 'reasonUnlinkedPayments'], 'ADJUSTMENT' => [[], 'reasonUnlinkedPayments'],
            'VOID' => [[], 'reasonUnlinkedPayments'], 'PARTIAL' => [[], null],
        ];
        $ids = [];
        foreach ($cases as $name => [$changes]) {
            $id = $ids[$name] = $this->insertFinance(['transaction_id' => $name] + $changes + $base);
            if (in_array($name, ['PAYMENT', 'ADJUSTMENT', 'VOID'], true)) {
                $this->db->table('finance_payments')->insert([
                    'clinic_id' => $this->clinic, 'finance_id' => $id, 'type' => strtolower($name), 'currency' => 'ILS',
                    'amount' => '20.00', 'amount_original' => '20.00', 'exchange_rate' => '1.000000',
                    'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'payment_date' => $today,
                    'created_by' => $this->actor, 'created_at' => $today . ' 11:00:00', 'updated_at' => $today . ' 11:00:00',
                ]);
            }
        }
        $refund = ['key' => bin2hex(random_bytes(16)), 'operation' => 'refund', 'reason' => 'Verified partial refund',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'amount' => '20.00',
            'rendered_clinic_id' => (string) $this->clinic];
        $path = 'finance/' . $ids['PARTIAL'] . '/receipt-link';
        self::assertStringContainsString('review_link=', $this->webPost($path, $refund)->response()->getHeaderLine('Location'));
        $this->webPost($path, ['confirm' => '1'] + $refund);
        $list = $this->webPost('finance/getFinancesData', ['draw' => '1', 'start' => '0', 'length' => '50'],
            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $rows = array_column(json_decode($list->getJSON(), true, flags: JSON_THROW_ON_ERROR)['data'], null, 'id');
        self::assertSame('69.50 ILS', $rows[$ids['PARTIAL']]['receipt_net_formatted']);
        $get = function (string $path): \DOMXPath {
            $page = $this->withSession()->withHeaders([])->get($path);
            $page->assertStatus(200);
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            return new \DOMXPath($doc);
        };
        $ledger = $get("patient/$this->patient?tab=finances");
        $day = $get('finance?day_page=1');
        $expected = $offered = [];
        foreach ($cases as $name => [, $reason]) {
            $id = $ids[$name];
            $detail = $get("finance/$id?correct=1");
            $patientRow = $ledger->query("//div[@id='finances-content']//tr[contains(@data-href,'/finance/$id?') and not(contains(@data-href,'#receipt-links'))]")->item(0);
            self::assertNotNull($patientRow, $name);
            $daily = "//section[@id='finance-day-rows']//li[.//bdi[text()='$name']]";
            self::assertSame(1, $day->query($daily)->length, $name);
            self::assertSame('89.50 ILS', $rows[$id]['amount_formatted'], $name);
            $actions = [];
            foreach ($ledger->query(".//a[@data-ledger-action and @data-ledger-action!='view']", $patientRow) as $link) {
                $action = $link->getAttribute('data-ledger-action');
                $url = parse_url($link->getAttribute('href'));
                parse_str($url['query'] ?? '', $params);
                self::assertSame(parse_url(base_url("finance/$id"), PHP_URL_PATH), $url['path'], $name);
                self::assertSame('receipt-links', $url['fragment'] ?? null, $name);
                self::assertSame('1', $params['correct'] ?? null, $name);
                self::assertSame($action === 'correct' ? null : $action, $params['receipt_action'] ?? null, $name);
                $actions[] = $action;
            }
            self::assertEqualsCanonicalizing(match ($name) {
                'CURRENT' => ['refund', 'replace', 'transfer', 'void'],
                'PARTIAL' => ['refund'],
                'HISTORICAL' => ['correct'],
                default => [],
            }, $actions, $name);
            $expected[$name] = array_fill(0, 4, $reason === null);
            $offered[$name] = [
                $rows[$id]['can_correct_receipt'],
                $actions !== [],
                $day->query("$daily//a[contains(@href,'correct=1#receipt-links')]")->length === 1,
                $detail->query('//form[@data-rl-form]')->length > 0,
            ];
            if ($reason !== null) {
                self::assertStringContainsString(lang('ReceiptLink.' . $reason), $detail->document->textContent, $name);
                self::assertStringContainsString(lang('ReceiptLink.' . $reason), $patientRow->textContent, $name);
            }
        }
        self::assertSame($expected, $offered, 'Finance list, patient ledger, daily receipts, receipt detail');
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

    private function replacementTerms(): array
    {
        return [
            'request_key' => bin2hex(random_bytes(24)), 'patient_id' => (string) $this->secondPatient,
            'transaction_type' => 'payment', 'amount_original' => '89.50', 'currency' => 'ILS',
            'payment_method' => 'card', 'service_type' => 'consultation',
            'paid_date' => '2026-12-24', 'transaction_date' => '2026-12-24',
            'description' => 'Corrected collection',
        ];
    }

    private function paidInvoice(string $number, string $unit = 'ILS', string $rate = '1.000000', int $siblings = 1): array
    {
        $today = gmdate('Y-m-d');
        $invoice = $this->insertFinance(['transaction_type' => 'invoice', 'transaction_id' => $number,
            'currency' => $unit, 'paid_date' => $today, 'transaction_date' => $today]);
        $receipts = [];
        for ($n = 0; $n < $siblings; $n++) {
            $amount = number_format(100 / $siblings, 2, '.', '');
            $this->db->table('finance_payments')->insert([
                'clinic_id' => $this->clinic, 'finance_id' => $invoice, 'amount' => $amount,
                'currency' => $unit, 'amount_original' => $amount, 'exchange_rate' => $rate, 'type' => 'payment',
                'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'payment_date' => $today,
                'created_by' => $this->actor, 'created_at' => $today . ' 10:00:00', 'updated_at' => $today . ' 10:00:00',
            ]);
            $receipts[] = (int) $this->db->insertID();
        }
        foreach ([0, ...$receipts] as $receipt) {
            $this->db->table('activity_logs')->insert([
                'clinic_id' => $this->clinic, 'user_id' => $this->actor, 'entity_type' => 'finance', 'entity_id' => $invoice,
                'action' => $receipt ? 'payment' : 'create', 'description' => 'Synthetic booking',
                'metadata' => json_encode(['booked_currency' => $unit, 'receipt_id' => $receipt ?: null], JSON_THROW_ON_ERROR),
                'created_at' => $today . ' 10:00:00',
            ]);
        }
        return [$invoice, ...$receipts];
    }

    public function testLedgerHistoryReferenceRestoresOnlyValidatedFiltersForSamePatient(): void
    {
        $url = "patient/$this->patient/history-reference";
        $headers = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];
        $filters = ['q' => 'اختبار & ledger', 'start' => '2026-01-02', 'end' => '2026-12-25'];
        $page = $this->webPost($url, ['q' => '  ' . $filters['q'] . '  ', 'tab' => 'details', 'before' => 'ignored'] + $filters, $headers);
        $page->assertStatus(200);
        self::assertStringContainsString('no-store', $page->response()->getHeaderLine('Cache-Control'));
        self::assertFalse($page->response()->hasHeader('Location'));
        $body = json_decode($page->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['history_ref', 'csrf_token'], array_keys($body));
        self::assertNotEmpty($body['csrf_token']);
        $ref = $body['history_ref'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $ref);
        self::assertSame($filters, PatientHistoryReturn::restore(session(), $this->patient, $ref));
        self::assertNull(PatientHistoryReturn::restore(session(), $this->secondPatient, $ref));
        $same = $this->webPost($url, $filters, $headers);
        self::assertSame($ref, json_decode($same->getJSON(), true, flags: JSON_THROW_ON_ERROR)['history_ref']);
        $query = http_build_query(['history_q' => $filters['q'], 'history_start' => $filters['start'], 'history_end' => $filters['end']]);
        foreach (["history_ref=$ref", $query, 'ledger_query=' . bin2hex($filters['q']) . '&history_start=2026-01-02&history_end=2026-12-25'] as $args) {
            $get = $this->withSession()->withHeaders([])->get("patient/$this->patient?tab=finances&$args");
            $get->assertStatus(200);
            $doc = new \DOMDocument();
            $doc->loadHTML($get->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            foreach (['q' => 'historySearch', 'start' => 'startDate', 'end' => 'endDate'] as $key => $control) {
                self::assertSame($filters[$key], $doc->getElementById($control)->getAttribute('value'));
            }
        }
        $pending = $this->webPost($url, ['q' => 'pending'], $headers);
        $draft = json_decode($pending->getJSON(), true, flags: JSON_THROW_ON_ERROR)['history_ref'];
        foreach ([$draft, 'clear', str_repeat('0', 32)] as $suffix) {
            $get = $this->withSession()->withHeaders([])->get("patient/$this->patient?tab=finances&history_ref=$ref&ledger_draft=$suffix");
            $get->assertStatus(200);
            $doc = new \DOMDocument();
            $doc->loadHTML($get->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            self::assertSame($filters['q'], $doc->getElementById('historySearch')->getAttribute('value'));
            $panel = $doc->getElementById('finances-content');
            self::assertSame($ref, $panel->getAttribute('data-history-ref'));
            self::assertSame(PatientHistoryReturn::restoreLedgerDraft(session(), $this->patient, $suffix),
                json_decode($panel->getAttribute('data-ledger-draft'), true));
        }
        $empty = $this->webPost($url, ['q' => '  ', 'start' => ''], $headers);
        $empty->assertStatus(200);
        self::assertNull(json_decode($empty->getJSON(), true, flags: JSON_THROW_ON_ERROR)['history_ref']);
        session()->removeTempdata('patient_history_' . $ref);
        self::assertNull(PatientHistoryReturn::restore(session(), $this->patient, $ref));
    }

    public function testLedgerHistoryReferenceRequiresCsrf(): void
    {
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        $this->withSession()->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->post("patient/$this->patient/history-reference", ['q' => 'private', 'rendered_context' => StudioContext::marker()]);
    }

    public function testLedgerHistoryReferenceRejectsInvalidFiltersOrContext(): void
    {
        $url = "patient/$this->patient/history-reference";
        $headers = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];
        foreach ([['q' => ['nested']], ['q' => "invalid\nquery"], ['q' => "\xFF"], ['q' => str_repeat('x', 201)],
            ['start' => '2026-02-29'], ['end' => 'today'], ['start' => '2026-02-02', 'end' => '2026-02-01']] as $bad) {
            $this->webPost($url, $bad, $headers)->assertStatus(400);
        }
        $this->webPost($url, ['q' => 'private', 'rendered_context' => 'stale'], $headers)->assertStatus(403);
        $this->webPost($url, ['q' => 'private', 'rendered_context' => null], $headers)->assertStatus(403);
        $this->webPost($url, ['q' => 'private'])->assertStatus(403);
        $this->db->table('patients')->insert(['clinic_id' => $this->otherClinic, 'patient_id' => 'FOREIGN',
            'first_name' => 'Other', 'last_name' => 'Patient', 'gender' => 'other', 'status' => 'active', 'created_by' => $this->actor]);
        $other = (int) $this->db->insertID();
        $this->webPost("patient/$other/history-reference", ['q' => 'private'], $headers)->assertStatus(404);
        self::assertSame([], array_values(preg_grep('/^patient_history_/', session()->getTempKeys())));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['patients'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['finance'])]
    public function testLedgerHistoryReferenceRequiresBothViewPermissions(string $module): void
    {
        $id = $this->db->table('permissions')->where(['module' => $module, 'action' => 'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id' => $this->role, 'permission_id' => $id])->delete();
        $this->login();
        $page = $this->webPost("patient/$this->patient/history-reference", ['q' => 'private'],
            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $page->assertStatus(403);
        self::assertStringNotContainsString('history_ref', $page->getBody());
        self::assertSame([], array_values(preg_grep('/^patient_history_/', session()->getTempKeys())));
    }

    public function testReceiptBackPreservesOnlyTheSamePatientsLedgerContext(): void
    {
        $receipt = $this->insertFinance([]);
        $origin = "patient/$this->patient?tab=finances&ledger_sort=2&ledger_dir=asc&history_ref="
            . str_repeat('a', 32) . '&ledger_page=2';
        $valid = [$origin, $origin . '&ledger_draft=clear', $origin . '&ledger_draft=' . str_repeat('b', 32)];
        foreach ([...$valid, "patient/$this->secondPatient?tab=finances", "patients/$this->secondPatient",
            $origin . '&url=other', $origin . '&ledger_draft=raw'] as $path) {
            $html = $this->withSession()->get("finance/$receipt?return_to=" . rawurlencode($path))->getBody();
            $doc = new \DOMDocument();
            $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
            $links = new \DOMXPath($doc);
            $expected = base_url(in_array($path, $valid, true) ? $path : 'finance');
            self::assertGreaterThan(0, $links->query("//a[@href='$expected']")->length);
            if (!in_array($path, $valid, true)) {
                self::assertSame(0, $links->query("//a[@href='" . base_url($path) . "']")->length);
                self::assertStringNotContainsString(rawurlencode($path), $html);
            }
        }
    }

    public function testDocumentsAndPatientLedgerMatchReversalAuthorityAndExplainLoneIneligibleReceipt(): void
    {
        [$prior, $usd] = $this->paidInvoice('PRIOR', 'USD');
        [$current, $ils] = $this->paidInvoice('CURRENT');
        [$bad, $fx] = $this->paidInvoice('BAD-RATE', 'ILS', '1.500000');
        $get = fn(string $path) => $this->withSession()->withHeaders([])->get($path)->getBody();
        $ledger = $get("patient/$this->patient?tab=finances");
        self::assertStringContainsString("correct_receipt=$ils#receipt-$ils", $ledger);
        foreach ([[$prior, $usd, 'Finance.bookingConflict'], [$bad, $fx, 'ReceiptLink.reasonReversalEvidenceMissing']] as [$id, $receipt, $reason]) {
            self::assertStringNotContainsString("correct_receipt=$receipt#receipt-$receipt", $ledger);
            self::assertStringContainsString(lang($reason), $ledger);
            foreach (['', "?correct_receipt=$receipt"] as $suffix) {
                $html = $get("finance/$id$suffix");
                self::assertStringContainsString(lang($reason), $html);
                self::assertStringNotContainsString('data-finance-void-payment="' . $receipt . '"', $html);
                self::assertStringNotContainsString('data-preselect-receipt="' . $receipt . '"', $html);
            }
        }
        $control = $get("finance/$current?correct_receipt=$ils");
        self::assertStringContainsString('data-finance-void-payment="' . $ils . '"', $control);
        self::assertStringContainsString('data-preselect-receipt="' . $ils . '"', $control);
        $requests = new FinanceSettlementRequestService($this->db);
        $incompatible = $requests->issue($this->clinic, $this->actor, 'refund', [$prior]);
        self::assertTrue($incompatible['booking_conflict']);
        self::assertEmpty($incompatible['reversible']);
        self::assertArrayHasKey($ils, $requests->issue($this->clinic, $this->actor, 'refund', [$current])['reversible']);
    }

    public function testDrawerCountRechecksCashExcludesBankAndKeepsEveryConfirmedDifference(): void
    {
        $plan = $this->db->table('plans');
        $plan->where('id',$this->plan)->update(['features_json'=>'{"finance_reports":{"enabled":true}}']);
        $day = gmdate('Y-m-d');
        $dates = ['paid_date'=>$day,'transaction_date'=>$day];
        $this->insertFinance($dates + ['transaction_id'=>'CASH']);
        $this->insertFinance($dates + ['transaction_id'=>'BANK','payment_method'=>'card','liquidity_account'=>'bank']);
        $form = function (bool $mine = false): array {
            $page = $this->withSession()->get($mine ? 'finance?drawer=mine' : 'finance');
            $page->assertOK();
            $doc = new \DOMDocument();
            @$doc->loadHTML($page->getBody());
            $values = [];
            $xpath = new \DOMXPath($doc);
            foreach (['day-opening', 'day-counted', 'day-confirm'] as $id) {
                self::assertSame(1, $xpath->query("//section[@id='cash-count']//input[@id='$id' and not(ancestor::details)]")->length, $id);
            }
            foreach ($xpath->query("//form[@id='save-cash-count']//input") as $field) {
                $values[$field->getAttribute('name')] = $field->getAttribute('value');
            }
            self::assertArrayHasKey('revision', $values);
            self::assertSame($mine ? 'mine' : null, $values['drawer'] ?? null);
            return array_intersect_key($values, ['drawer'=>1]) + ['revision'=>$values['revision'], 'key'=>$values['key'], 'opening'=>'25.00',
                'counted'=>'120.50', 'confirmed'=>'1'];
        };
        $submit = fn ($terms) => $this->webPost('finance/cash-count', $terms)->assertRedirect();
        $history = fn () => $this->db->table('activity_logs')->where([
            'clinic_id'=>$this->clinic, 'entity_type'=>'cash_drawer', 'action'=>'count',
        ])->orderBy('id','DESC')->get()->getResultArray();
        $first = $form();
        $submit(['confirmed'=>'0'] + $first);
        self::assertSame([], $history());
        $submit($first);
        $submit($first);
        $submit(['counted'=>'0'] + $first);
        self::assertCount(1, $history());
        $event = $history()[0];
        self::assertSame($this->actor, (int)$event['user_id']);
        $count = json_decode($event['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$day,'ILS','125.00','-4.50'], [$count['day'],$count['currency'],$count['expected'],$count['difference']]);
        $stale = $form();
        $this->insertFinance($dates + ['transaction_id'=>'LATER']);
        $submit($stale);
        self::assertCount(1, $history());
        $second = ['counted'=>'225.00'] + $form();
        $submit($second);
        $submit($first);
        self::assertSame('alreadySaved', session('drawer_message'));
        $submit(['key'=>$first['key']] + $form());
        self::assertSame('changed', session('drawer_message'));
        self::assertCount(2, $history());
        self::assertSame('0.00', json_decode($history()[0]['metadata'], true)['difference']);
        $collector = $this->providers[0];
        $other = $this->insertFinance($dates + ['transaction_id'=>'OTHER', 'created_by'=>$collector]);
        $cashReader = new \App\Services\FinanceCashReadService($this->db);
        $cash = fn(int $drawer) => $cashReader->dailyOwnerReceipts($this->clinic, $day, drawer: $drawer)['day']['cash'];
        $before = $cash(0);
        $terms = ['key'=>bin2hex(random_bytes(16)), 'operation'=>'void', 'reason'=>'Wrong cash receipt',
            'rendered_clinic_id'=>(string)$this->clinic];
        $path = "finance/$other/receipt-link";
        $scope = "receipt_review_{$this->clinic}_{$this->actor}_{$other}_" . StudioContext::marker() . '_';
        $links = fn() => $this->db->table('finance_receipt_links')
            ->where(['clinic_id'=>$this->clinic, 'receipt_id'=>$other])->get()->getResultArray();
        foreach (['restricted'=>$terms, 'staleReview'=>['confirm'=>'1'] + $terms] as $message=>$input) {
            $response = $this->webPost($path, $input);
            $response->assertRedirect();
            parse_str((string)parse_url($response->response()->getHeaderLine('Location'), PHP_URL_QUERY), $query);
            self::assertArrayHasKey('draft', $query);
            self::assertSame($message, session()->getTempdata($scope.'draft_'.$query['draft'])['message'] ?? null);
            self::assertSame([], $links());
            self::assertSame($before, $cash(0));
        }

        $manager = $this->db->table('roles')->where(['slug'=>'practice_manager','is_system'=>1])->get()->getRow('id');
        self::assertNotEmpty($manager);
        $member = ['clinic_id'=>$this->clinic, 'user_id'=>$this->actor];
        $grants = [];
        try {
            foreach (['view', 'edit'] as $action) {
                $permission = $this->db->table('permissions')->where(['module'=>'finance', 'action'=>$action])->get()->getRow('id');
                self::assertNotEmpty($permission);
                $grant = ['role_id'=>$manager, 'permission_id'=>$permission];
                if (!$this->db->table('role_permissions')->where($grant)->countAllResults()) {
                    $this->db->table('role_permissions')->insert($grant + ['granted'=>1]);
                    $grants[] = $this->db->insertID();
                }
            }
            $this->db->table('clinic_users')->where($member)->update(['role_id'=>$manager]);
            $this->login();
            $terms['key'] = bin2hex(random_bytes(16));
            $preview = $this->webPost($path, $terms);
            $preview->assertRedirect();
            self::assertStringContainsString('review_link='.$terms['key'], $preview->response()->getHeaderLine('Location'));
            self::assertSame([], $links());
            $this->webPost($path, ['confirm'=>'1'] + $terms)->assertRedirect();
            self::assertSame('saved', session($scope.'message'));
            $posted = $links();
            self::assertCount(1, $posted);
            self::assertSame('void', $posted[0]['operation']);
            self::assertSame($this->actor, (int)$posted[0]['actor_id']);
        } finally {
            $this->db->table('clinic_users')->where($member)->update(['role_id'=>$this->role]);
            if ($grants) $this->db->table('role_permissions')->whereIn('id', $grants)->delete();
            $this->login();
        }
        // The linked reversal below exercises drawer attribution only.
        [$invoice, $receipt] = $this->paidInvoice('OTHER-INVOICE');
        $this->db->table('finance_payments')->where('id', $receipt)->update(['created_by'=>$collector]);
        $this->db->table('finance_payments')->insert([
            'clinic_id'=>$this->clinic, 'finance_id'=>$invoice, 'related_payment_id'=>$receipt,
            'type'=>'void', 'currency'=>'ILS', 'amount'=>'100.00', 'amount_original'=>'100.00', 'exchange_rate'=>'1.000000',
            'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$day,
            'created_by'=>$this->actor, 'created_at'=>$day.' 11:00:00', 'updated_at'=>$day.' 11:00:00',
        ]);
        $this->insertFinance($dates + ['transaction_id'=>'SECOND OPERATOR', 'created_by'=>$collector]);
        self::assertSame(30000, array_sum($cash(0)));
        self::assertSame(-20000, $cash($collector)['cashCorrections']);
        self::assertSame(0, $cash($this->actor)['cashCorrections']);
        $pending = $form();
        $mine = ['counted'=>'225.00'] + $form(true);
        $submit(['drawer'=>'mine'] + $pending);
        self::assertSame('changed', session('drawer_message'));
        $submit($mine);
        $submit($mine);
        self::assertSame('alreadySaved', session('drawer_message'));
        $counts = new \App\Services\CashCount($this->db);
        self::assertSame('225.00', $counts->latest($this->clinic, $day, $this->actor)['expected']);
        self::assertSame([], $counts->latest($this->clinic, $day, $collector));
        self::assertSame($second['key'], $counts->latest($this->clinic, $day)['key']);
        self::assertSame($pending['revision'], $form()['revision']);
        $plan->where('id',$this->plan)->update(['features_json'=>'{"finance_reports":{"enabled":false},"reports":false}']);
        $submit($pending);
        self::assertCount(3, $history());
        [$personal, $shared] = $history();
        foreach (['individual'=>$personal, 'shared'=>$shared] as $kind=>$record) {
            $activity = \App\Libraries\ActivityPresentation::present($record, false, true);
            self::assertSame(lang('FinanceDay.'.$kind), $activity['details'][lang('FinanceDay.count')]);
        }
        $this->db->table('activity_logs')->where('id', $personal['id'])->update(['metadata'=>'{"drawer":"mine"}']);
        foreach ([0, $this->actor] as $id) {
            self::assertArrayNotHasKey('last_count', $cashReader->dailyOwnerReceipts($this->clinic, $day, withCount:true, drawer:$id));
        }
    }

    public function testMixedLedgerReadsStayBatchedAndIncludeRefundsOutsideTheDay(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update(['features_json' => '{"finance_reports":{"enabled":true}}']);
        $today = gmdate('Y-m-d');
        [$invoice, $first, $second] = $this->paidInvoice('HISTORY', siblings: 2);
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $invoice, 'related_payment_id' => $first,
            'type' => 'refund', 'amount' => '50.00', 'currency' => 'ILS', 'amount_original' => '50.00',
            'exchange_rate' => '1.000000', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'payment_date' => gmdate('Y-m-d', strtotime('+1 day')), 'created_by' => $this->actor,
            'created_at' => $today . ' 11:00:00', 'updated_at' => $today . ' 11:00:00',
        ]);
        $this->insertFinance(['transaction_id' => 'MISSING', 'currency' => '', 'paid_date' => $today, 'transaction_date' => $today]);
        $linked = $this->insertFinance(['transaction_id' => 'LINKED', 'paid_date' => $today, 'transaction_date' => $today]);
        $terms = ['key' => bin2hex(random_bytes(16)), 'operation' => 'refund', 'reason' => 'Partial return',
            'rendered_clinic_id' => (string) $this->clinic, 'amount' => '20.00', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash'];
        $this->webPost("finance/$linked/receipt-link", $terms);
        $this->webPost("finance/$linked/receipt-link", ['confirm' => '1'] + $terms);
        self::assertSame(1, $this->db->table('finance_receipt_links')->where(['clinic_id' => $this->clinic, 'receipt_id' => $linked])->countAllResults());
        $counts = [];
        $pairs = 0;
        foreach ([1, 40] as $size) {
            while ($pairs < $size) {
                $pairs++;
                $this->insertFinance(['transaction_id' => "DIRECT-$pairs", 'paid_date' => $today, 'transaction_date' => $today]);
                $this->paidInvoice("INVOICE-$pairs");
            }
            foreach (['finance?day_page=1', "patient/$this->patient?tab=finances", 'finance/getFinancesData'] as $path) {
                $reads = ['links' => 0, 'children' => 0, 'clinic_dates' => 0];
                $total = 0;
                // Give both sizes the same cold schema cache, independent of the fixture setup queries.
                $this->db->resetDataCache();
                $listener = static function ($query) use (&$reads, &$total): void {
                    $total++;
                    $sql = str_replace('`', '', $query->getQuery());
                    if (preg_match('/FROM finance_receipt_links\s+WHERE .*receipt_id IN/is', $sql)) $reads['links']++;
                    if (preg_match('/FROM finance_payments\s+WHERE clinic_id = \d+\s+AND finance_id IN/i', $sql)) $reads['children']++;
                    if (str_contains($sql, "setting_key IN ('date_format','time_format','timezone')")) $reads['clinic_dates']++;
                };
                \CodeIgniter\Events\Events::on('DBQuery', $listener);
                try {
                    $list = $path === 'finance/getFinancesData';
                    $page = $list
                        ? $this->webPost($path, ['draw' => '1', 'start' => '0', 'length' => '100'],
                            ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
                        : $this->withSession()->withHeaders([])->get($path);
                } finally {
                    \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
                }
                $page->assertStatus(200);
                $counts[$size][$path] = $total;
                self::assertSame(1, $reads['links'], $path);
                // The patient trail already has the complete joined payment history.
                self::assertSame(str_starts_with($path, 'patient/') ? 0 : 1, $reads['children'], $path);
                self::assertSame(str_starts_with($path, 'patient/') ? 0 : 1, $reads['clinic_dates'], $path);
                if ($list) {
                    $rows = array_column(json_decode($page->getJSON(), true, flags: JSON_THROW_ON_ERROR)['data'], null, 'transaction_id');
                    self::assertFalse($rows['MISSING']['can_correct_receipt']);
                    self::assertTrue($rows['DIRECT-1']['can_correct_receipt']);
                    self::assertTrue($rows['LINKED']['can_correct_receipt']);
                } elseif ($size === 1 || $path === 'finance?day_page=1') {
                    self::assertSame(0, preg_match("/correct_receipt={$first}[&#]/", $page->getBody()), $path);
                    self::assertSame(1, preg_match("/correct_receipt={$second}[&#]/", $page->getBody()), $path);
                }
            }
        }
        foreach ($counts[1] as $path => $initial) {
            self::assertLessThanOrEqual($initial, $counts[40][$path], $path);
        }
    }

    public function testDailyReceiptsKeepCollidingPayoutAndPaymentIdsDistinct(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update(['features_json' => '{"finance_reports":{"enabled":true}}']);
        [$invoice, $first, $second] = $this->paidInvoice('DAILY', siblings: 2);
        [, $blocked] = $this->paidInvoice('PRIOR', 'USD');
        $today = gmdate('Y-m-d');
        $this->db->table('provider_payouts')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $invoice, 'patient_id' => $this->patient,
            'provider_type' => 'user', 'provider_user_id' => $this->actor, 'provider_name_snapshot' => 'Test provider',
            'split_mode' => 'percentage', 'split_value' => '40.00', 'gross_amount' => '100.00',
            'provider_share_amount' => '40.00', 'clinic_share_amount' => '60.00', 'provider_paid_amount' => '40.00',
            'provider_balance_due' => '0.00', 'status' => 'paid', 'currency' => 'ILS', 'created_by' => $this->actor,
            'created_at' => $today . ' 10:00:00', 'updated_at' => $today . ' 10:00:00',
        ]);
        $payout = (int) $this->db->insertID();
        $this->db->table('provider_payout_payments')->insert([
            'id' => $first, 'clinic_id' => $this->clinic, 'provider_payout_id' => $payout, 'amount' => '40.00',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'paid_date' => $today,
            'created_by' => $this->actor, 'created_at' => $today . ' 10:00:00',
        ]);
        $html = $this->withSession()->get('finance?day_page=1')->getBody();
        $doc = new \DOMDocument();
        $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($doc);
        $links = "//section[@id='finance-day-rows']//a";
        self::assertSame(1, $xpath->query("{$links}[contains(@href,'#provider-allocation-$payout')]")->length);
        self::assertSame(1, $xpath->query("{$links}[contains(@href,'#receipt-$first') and not(contains(@href,'correct_receipt='))]")->length);
        foreach ([$first, $second] as $receipt) {
            self::assertSame(1, $xpath->query("{$links}[contains(@href,'correct_receipt=$receipt') and contains(@href,'#receipt-$receipt')]")->length);
        }
        self::assertSame(0, $xpath->query("{$links}[contains(@href,'correct_receipt=$blocked') and contains(@href,'#receipt-$blocked')]")->length);
        $target = $this->withSession()->get("finance/$invoice")->getBody();
        self::assertStringContainsString('id="provider-allocation-' . $payout . '"', $target);
    }

    public function testInvoiceAndStandaloneShortcutsMatchDetailDuringValidatedVisits(): void
    {
        [$invoice, $first, $second] = $this->paidInvoice('VISIT-INVOICE', siblings: 2);
        [, $blocked] = $this->paidInvoice('VISIT-BAD-RATE', 'ILS', '1.500000');
        $today = gmdate('Y-m-d');
        $standalone = $this->insertFinance(['transaction_id' => 'VISIT-DIRECT', 'paid_date' => $today,
            'transaction_date' => $today, 'created_at' => $today . ' 10:00:00']);

        // Only this test's synthetic operator gets an assignment. Keep the ordinary editor
        // membership to exercise the fallback when a visit is stale or no longer authorized.
        $platformRole = (new \App\Services\PermissionService($this->db))->getSuperAdminRoleId();
        self::assertNotNull($platformRole);
        $assignment = ['user_id' => $this->actor, 'role_id' => $platformRole];
        $this->db->table('user_roles')->insert($assignment + ['assigned_by' => $this->actor, 'is_active' => 1]);
        $member = session()->get();
        $visit = ['is_impersonating'=>true, 'global_mode'=>false, 'impersonated_clinic_id'=>$this->clinic,
            'impersonation_visit'=>\App\Libraries\ImpersonationVisit::create($this->actor, $this->clinic)] + $member;
        $get = function (string $path, array $context): string {
            $page = $this->withSession($context)->withHeaders([])->get($path);
            $page->assertStatus(200);
            return $page->getBody();
        };
        $day = 'finance?day_page=1';
        self::assertStringNotContainsString('id="finance-day-rows"', $get($day, $visit));
        $this->db->table('plans')->where('id', $this->plan)->update(['features_json' => '{"finance_reports":{"enabled":true}}']);
        $paths = ["patient/$this->patient?tab=finances", $day];
        $detail = $get("finance/$invoice?correct_receipt=$first", $visit);
        self::assertStringContainsString('data-preselect-receipt="' . $first . '"', $detail);
        self::assertStringContainsString('data-finance-void-payment="' . $first . '"', $detail);
        $config = config('FinanceCheckout');
        $previous = $config->receiptLinksEnabled;
        $config->receiptLinksEnabled = true;
        try {
            $installed = $this->db->tableExists(\App\Services\ReceiptAllocation::TABLE);
            $directDetail = $get("finance/$standalone?correct=1", $visit);
            self::assertSame($installed, str_contains($directDetail, 'data-rl-form="void"'));
            $expected = $visible = [];
            foreach ($paths as $path) {
                $html = $get($path, $visit);
                self::assertStringContainsString('VISIT-DIRECT', $html);
                self::assertSame($path !== $day || $installed, str_contains($html, 'correct=1#receipt-links'));
                self::assertStringNotContainsString('correct_receipt=' . $blocked, $html);
                $doc = new \DOMDocument();
                $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
                $xpath = new \DOMXPath($doc);
                $expected[$path]['evidence warning'] = true;
                $visible[$path]['evidence warning'] = str_contains($doc->textContent, lang('ReceiptLink.reasonReversalEvidenceMissing'));
                foreach ([$first, $second] as $receipt) {
                    $link = "//a[contains(@href,'/finance/$invoice?') and contains(@href,'correct_receipt=$receipt')"
                        . " and contains(@href,'#receipt-$receipt')]";
                    if ($path !== $day) {
                        foreach (['refund','void'] as $op) {
                            self::assertSame(1, $xpath->query($link."[@data-ledger-action='$op']")->length);
                        }
                    }
                    $expected[$path][$receipt] = $path === $day ? 1 : 2;
                    $visible[$path][$receipt] = $xpath->query($link)->length;
                }
            }
            self::assertSame($expected, $visible);
        } finally {
            $config->receiptLinksEnabled = $previous;
        }
        $assertRestricted = static function (array $context) use ($paths, $get, $first): void {
            foreach ($paths as $path) {
                $html = $get($path, $context);
                self::assertStringContainsString("#receipt-$first", $html);
                self::assertStringNotContainsString('correct_receipt=', $html);
                self::assertStringNotContainsString('correct=1#receipt-links', $html);
            }
        };
        $assertRestricted(['impersonated_clinic_id' => null] + $visit);
        $assertRestricted(['impersonated_clinic_id' => $this->otherClinic] + $visit);
        foreach ($paths as $path) {
            foreach ([[['global_mode' => true], 403], [['active_clinic_id' => null], 422]] as [$invalid, $status]) {
                $this->withSession($invalid + $visit)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get($path)->assertStatus($status);
            }
        }

        $this->db->table('user_roles')->where($assignment)->update(['is_active' => 0]);
        $assertRestricted($visit);
        $revoke = function (string $action): void {
            $id = $this->db->table('permissions')->where(['module' => 'finance', 'action' => $action])->get()->getRow('id');
            $this->db->table('role_permissions')->where(['role_id' => $this->role, 'permission_id' => $id])->delete();
        };
        $revoke('reports');
        self::assertStringNotContainsString('id="finance-day-rows"', $get($day, $member));
        $revoke('view');
        $this->withSession($member)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get($day)->assertStatus(403);
        self::assertStringNotContainsString('VISIT-DIRECT', $get($paths[0], $member));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([['edit']], 'create and delete without edit')]
    #[\PHPUnit\Framework\Attributes\TestWith([['create', 'edit', 'delete']], 'finance view and reports only')]
    public function testTimelineTargetsEachReceiptAndViewOnlyDailyLedgerCannotCorrect(array $revoke): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update(['features_json' => '{"finance_reports":{"enabled":true}}']);
        $permissions = $this->db->table('permissions')->where('module', 'finance')->whereIn('action', $revoke)->get()->getResultArray();
        self::assertCount(count($revoke), $permissions);
        $this->db->table('role_permissions')->where('role_id', $this->role)->whereIn('permission_id', array_column($permissions, 'id'))->delete();
        [$invoice, $first, $second] = $this->paidInvoice('VIEW-ONLY', siblings: 2);
        $today = gmdate('Y-m-d');
        $standalone = $this->insertFinance(['transaction_id' => 'VIEW-DIRECT', 'paid_date' => $today, 'transaction_date' => $today]);
        $timeline = $this->withSession()->get("patient/$this->patient?tab=timeline")->getBody();
        $day = $this->withSession()->get('finance?day_page=1')->getBody();
        $detail = $this->withSession()->get("finance/$invoice?correct_receipt=$first")->getBody();
        $doc = new \DOMDocument();
        $doc->loadHTML($timeline, LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($doc);
        foreach ([$first, $second] as $receipt) {
            self::assertSame(1, $xpath->query("//div[@id='timeline-content']//a[contains(@href,'/finance/$invoice?') and contains(@href,'#receipt-$receipt')]")->length);
            self::assertStringContainsString("#receipt-$receipt", $day);
            self::assertStringContainsString('id="receipt-' . $receipt . '"', $detail);
            self::assertStringNotContainsString("correct_receipt=$receipt", $day);
            self::assertStringNotContainsString('data-finance-void-payment="' . $receipt . '"', $detail);
        }
        self::assertStringContainsString(lang('ReceiptLink.reasonViewOnly'), $day);
        self::assertStringContainsString('VIEW-DIRECT', $day);
        self::assertStringNotContainsString('class="finance-day-correct"', $day);
        self::assertStringNotContainsString('data-rl-form=', $this->withSession()->get("finance/$standalone?correct=1")->getBody());
    }

    public function testRestrictedContractSourceOffersNeitherAnUnentitledLinkNorAStandaloneReversal(): void
    {
        $id = $this->insertFinance(['source_entity_type' => 'contract', 'source_entity_id' => 19]);
        $page = $this->withSession()->get("finance/$id?return_to=patient%2F$this->patient%3Ftab%3Dfinances");
        $page->assertStatus(200);
        self::assertStringContainsString(lang('ReceiptLink.reasonContractLink'), $page->getBody());
        self::assertStringNotContainsString('/contracts/19', $page->getBody());
        self::assertStringNotContainsString("/finance/$id/receipt-link", $page->getBody());
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['refund'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['classify'])]
    public function testCompletedReceiptReviewRecoversWithoutReconfirmingOrConsumingReplay(string $operation): void
    {
        $this->mockReceiptReview();
        $today = gmdate('Y-m-d');
        $id = $this->insertFinance($operation === 'classify' ? [] : [
            'transaction_date' => $today, 'paid_date' => $today, 'created_at' => $today . ' 10:00:00',
        ]);
        $key = bin2hex(random_bytes(16));
        $path = "finance/$id/receipt-link";
        $terms = ['key' => $key, 'operation' => $operation, 'reason' => 'Verified correction',
            'rendered_clinic_id' => (string) $this->clinic];
        $terms += $operation === 'classify' ? ['classification' => 'patient_advance']
            : ['amount' => '20.00', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash'];
        $get = fn(string $ref) => $this->withSession()->withHeaders([])->get("finance/$id?review_link=$ref")->getBody();
        self::assertStringContainsString("review_link=$key", $this->webPost($path, $terms)->response()->getHeaderLine('Location'));
        self::assertStringContainsString('data-rl-confirm-form', $get($key));
        $confirm = ['key' => $key, 'confirm' => '1', 'rendered_clinic_id' => (string) $this->clinic];
        $this->webPost($path, $confirm);
        $flash = "receipt_review_{$this->clinic}_{$this->actor}_{$id}_" . StudioContext::marker() . '_message';
        foreach ([true, false] as $hasFlash) {
            if (!$hasFlash) session()->remove($flash);
            $body = $get($key);
            self::assertStringContainsString(lang('ReceiptLink.saved'), $body);
            self::assertStringNotContainsString('data-rl-confirm-form', $body);
            if ($operation === 'refund') self::assertStringContainsString('rl-history-item--refund', $body);
        }
        self::assertStringNotContainsString('draft=', $this->webPost($path, $confirm)->response()->getHeaderLine('Location'));
        $scope = ['clinic_id' => $this->clinic];
        $expected = (int) ($operation === 'refund');
        self::assertSame($expected, $this->db->table('finance_receipt_links')->where($scope + ['receipt_id' => $id])->countAllResults());
        self::assertSame($expected, $this->db->table('finance_payments')->where($scope + ['finance_id' => $id])->countAllResults());
        self::assertSame(1, $this->db->table('activity_logs')->where($scope + ['entity_type' => 'finance',
            'entity_id' => $id, 'action' => $operation === 'refund' ? 'refund' : 'receipt_classify'])->countAllResults());

        // A different pending review must survive a prior success from another tab on this same receipt.
        $next = bin2hex(random_bytes(16));
        self::assertStringContainsString("review_link=$next",
            $this->webPost($path, ['key' => $next] + $terms)->response()->getHeaderLine('Location'));
        session()->setFlashdata($flash, 'saved');
        $fresh = $get($next);
        self::assertStringContainsString('data-rl-confirm-form', $fresh);
        self::assertStringNotContainsString(lang('ReceiptLink.saved'), $fresh);
        self::assertStringNotContainsString('data-rl-confirm-form', $get($key));
        self::assertStringContainsString('data-rl-confirm-form', $get($next));
    }

    public function testSelectedInvoiceVoidKeepsItsGuidanceOffSiblingReceipts(): void
    {
        [$invoice, $first, $second] = $this->paidInvoice('VOID-GUIDANCE', siblings: 2);
        $headers = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];
        $response = $this->withSession()->withHeaders($headers)->get("finance/settlement-context?operation=void&targets=$invoice");
        $context = json_decode($response->getJSON(), true, flags: JSON_THROW_ON_ERROR)['context'];
        $void = $this->webPost("finance/$invoice/payments/$first/void", [
            'request_key' => $context['request_key'], 'settlement_revision' => $context['settlement_revision'],
            'notes' => 'Incorrect payment method',
        ], $headers);
        self::assertTrue(json_decode($void->getJSON(), true, flags: JSON_THROW_ON_ERROR)['success']);
        $get = fn(int $entry) => $this->withSession()->withHeaders([])->get("finance/$invoice?correct_receipt=$entry")->getBody();
        foreach ([$get($first), $get($first)] as $body) {
            self::assertStringContainsString(lang('ReceiptLink.voidInvoice'), $body);
            self::assertStringContainsString('href="#finance-settlement"', $body);
            self::assertStringNotContainsString(lang('ReceiptLink.recordVerifiedPayment'), $body);
            self::assertStringNotContainsString('data-finance-void-payment="' . $first . '"', $body);
        }
        $sibling = $get($second);
        self::assertStringContainsString('data-finance-void-payment="' . $second . '"', $sibling);
        self::assertStringNotContainsString(lang('ReceiptLink.voidInvoice'), $sibling);
    }

    public function testSelectedInvoiceVoidWithOverdrawnReceiptDoesNotSuggestReplacement(): void
    {
        [$invoice, $first, $second] = $this->paidInvoice('VOID-CONFLICT', siblings: 2);
        $today = gmdate('Y-m-d');
        // A legacy contradiction leaves 40.00 in aggregate cash, but the selected receipt was only 50.00.
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $invoice, 'related_payment_id' => $first,
            'type' => 'void', 'amount' => '60.00', 'currency' => 'ILS', 'amount_original' => '60.00',
            'exchange_rate' => '1.000000', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'payment_date' => $today, 'created_by' => $this->actor,
            'created_at' => $today . ' 11:00:00', 'updated_at' => $today . ' 11:00:00',
        ]);
        $page = $this->withSession()->withHeaders([])->get("finance/$invoice?correct_receipt=$first");
        $page->assertStatus(200);
        $body = $page->getBody();
        self::assertStringContainsString(lang('ReceiptLink.reasonSelectedReceiptUnavailable'), $body);
        self::assertStringNotContainsString(lang('ReceiptLink.voidInvoice'), $body);
        self::assertStringNotContainsString(lang('ReceiptLink.voidDuplicate'), $body);
        self::assertStringNotContainsString('data-finance-void-payment="' . $first . '"', $body);
        self::assertStringNotContainsString("correct_receipt=$second#receipt-$second", $body);
    }

    public function testReleasedInvoiceKeepsAuditOnlyNoteAndOriginalReceiptStaysLocked(): void
    {
        $invoice = $this->insertFinance(['transaction_type' => 'invoice', 'payment_status' => 'pending',
            'amount_paid' => '0.00', 'balance_due' => '100.00', 'paid_date' => null, 'transaction_id' => 'LINKED']);
        $receipt = $this->insertFinance(['transaction_id' => 'ADVANCE']);
        $path = "finance/$receipt/receipt-link";
        foreach (['apply' => 'target', 'release' => 'from'] as $operation => $field) {
            $terms = ['operation' => $operation, $field => (string) $invoice, 'amount' => '50.00',
                'reason' => 'Verified advance', 'classification' => 'patient_advance',
                'key' => bin2hex(random_bytes(16)), 'rendered_clinic_id' => (string) $this->clinic];
            $preview = $this->webPost($path, $terms);
            self::assertStringContainsString('review_link=', $preview->response()->getHeaderLine('Location'));
            $this->webPost($path, ['confirm' => '1'] + $terms);
            self::assertSame(1, $this->db->table('finance_receipt_links')->where(['clinic_id' => $this->clinic,
                'receipt_id' => $receipt, 'invoice_id' => $invoice, 'operation' => $operation])->countAllResults());
            $after = $this->withSession()->get("finance/$receipt?review_link=" . $terms['key'])->getBody();
            self::assertStringContainsString(lang('ReceiptLink.saved'), $after);
            self::assertStringNotContainsString('data-rl-confirm-form', $after);
            $document = $this->withSession()->get("finance/$invoice")->getBody();
            self::assertStringContainsString("/finance/$invoice/edit", $document);
            self::assertStringNotContainsString("/finance/$receipt/edit", $this->withSession()->get("finance/$receipt")->getBody());
        }
        $read = fn() => $this->db->table('finances')->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
        $before = $read();
        $edit = $this->withSession()->get("finance/$invoice/edit")->getBody();
        self::assertStringContainsString('<h1>' . lang('Finance.internalNote') . '</h1>', $edit);
        self::assertStringContainsString('>' . lang('Finance.saveInternalNote') . '</button>', $edit);
        self::assertStringContainsString('name="internal_note"', $edit);
        self::assertStringContainsString('name="rendered_context"', $edit);
        $response = $this->webPost("finance/$invoice/update", ['internal_note' => 'Reviewed released allocation']);
        self::assertStringNotContainsString('retry=', $response->response()->getHeaderLine('Location'));
        self::assertSame($before, $read());
        $audit = $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'finance',
            'entity_id' => $invoice, 'action' => 'update'])->get()->getRowArray();
        self::assertSame('Reviewed released allocation', json_decode($audit['metadata'], true)['internal_note']);
    }

    public function runCreationWorker(): void
    {
        self::setUpBeforeClass();
        \CodeIgniter\Test\CIUnitTestCase::setUp();
        $db = $this->verifiedDatabase();
        [$this->clinic, $this->actor, $this->email, $this->secondPatient, $key, $amount] =
            json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if (!preg_match('/^(phaseb_[a-f0-9]{12})_0@example\.test$/D', $this->email, $match)
            || !$db->table('clinics')->where(['id' => $this->clinic, 'slug' => $match[1] . 'a'])->countAllResults()
            || !$db->table('users')->where(['id' => $this->actor, 'email' => $this->email])->countAllResults()
            || !$db->table('patients')->where(['clinic_id' => $this->clinic, 'id' => $this->secondPatient, 'patient_id' => 'PAT-111'])->countAllResults()) {
            exit(2);
        }
        $db->query('SET SESSION innodb_lock_wait_timeout = 12');
        echo $db->query('SELECT CONNECTION_ID() id')->getRow('id'), PHP_EOL;
        fflush(STDOUT);
        $this->login();
        $terms = ['request_key' => $key, 'amount_original' => $amount] + $this->replacementTerms();
        $response = $this->webPost('finance/store', $terms)->response();
        if ($db->transDepth !== 0 || !$db->transStatus()) {
            exit(3);
        }
        echo $response->getHeaderLine('Location'), PHP_EOL;
        $db->close();
    }

    #[\PHPUnit\Framework\Attributes\RequiresFunction('pcntl_alarm')]
    #[\PHPUnit\Framework\Attributes\RequiresFunction('proc_open')]
    public function testSimultaneousReplacementAndConflictingRetry(): void
    {
        foreach ([false, true] as $conflict) {
            $key = bin2hex(random_bytes(24));
            $workers = $pipes = $ids = $results = [];
            try {
                self::assertTrue($this->db->transBegin());
                $blocker = (int) $this->db->query('SELECT CONNECTION_ID() id')->getRow('id');
                $this->db->query('SELECT id FROM clinics WHERE id=? FOR UPDATE', [$this->clinic]);
                foreach (['89.50', $conflict ? '95.00' : '89.50'] as $i => $amount) {
                    $workers[$i] = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . ini_get('mysqli.default_socket'),
                        __FILE__, '--creation-worker'], [['pipe','r'], ['pipe','w'], STDERR], $pipes[$i], ROOTPATH);
                    self::assertIsResource($workers[$i]);
                    fwrite($pipes[$i][0], json_encode([$this->clinic, $this->actor, $this->email, $this->secondPatient, $key, $amount], JSON_THROW_ON_ERROR) . "\n");
                    fclose($pipes[$i][0]);
                    stream_set_timeout($pipes[$i][1], 10);
                }
                foreach ($pipes as $pipe) {
                    $ids[] = (int) fgets($pipe[1]);
                }
                self::assertGreaterThan(0, min($ids));
                self::assertNotSame($ids[0], $ids[1]);
                $deadline = hrtime(true) + 6_000_000_000;
                do {
                    $waiting = $this->db->query('SELECT COUNT(DISTINCT r.trx_mysql_thread_id) AS n
                        FROM information_schema.INNODB_LOCK_WAITS w
                        JOIN information_schema.INNODB_TRX r ON r.trx_id = w.requesting_trx_id
                        JOIN information_schema.INNODB_TRX b ON b.trx_id = w.blocking_trx_id
                        WHERE r.trx_mysql_thread_id IN (?, ?) AND b.trx_mysql_thread_id = ?', [...$ids, $blocker])->getRow('n');
                    if ((int) $waiting === 2) break;
                    usleep(150000);
                } while (hrtime(true) < $deadline);
                self::assertSame(2, (int) $waiting, 'Both routed requests must be waiting on the clinic lock.');
                self::assertTrue($this->db->transCommit());
                foreach ($workers as $i => $worker) {
                    $results[] = trim((string) fgets($pipes[$i][1]));
                    fclose($pipes[$i][1]);
                    self::assertSame(0, proc_close($worker));
                    unset($workers[$i]);
                }
            } finally {
                if ($this->db->transDepth) $this->db->transRollback();
                foreach ($workers as $worker) {
                    if (is_resource($worker)) {
                        proc_terminate($worker);
                        proc_close($worker);
                    }
                }
            }
            self::assertSame((int) $conflict, count(array_filter($results, fn($url) => str_contains($url, 'retry='))));
            $expected = $conflict ? 2 : 1;
            $rows = $this->db->table('finances')->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
            self::assertCount($expected, $rows);
            $saved = end($rows);
            self::assertSame($conflict ? 1 : 2, count(array_filter($results, fn($url) => str_ends_with($url, '/finance/' . $saved['id']))));
            self::assertSame($expected, $this->db->table('finance_settlement_requests')->where('clinic_id', $this->clinic)
                ->where('completed_at !=', null)->countAllResults());
            self::assertSame($expected, $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic,
                'entity_type' => 'finance', 'action' => 'create'])->countAllResults());
        }
    }

    public function testStandaloneCreationFormsKeepOneKeyThroughFailedValidation(): void
    {
        $keys = [];
        foreach ([
            ['finance/create?transaction_type=payment', 'finance_create'],
            ['finance/income/create?transaction_type=payment', 'finance_create'],
            ['finance', 'studio_finance_transaction'],
            ["patient/$this->secondPatient?tab=finances", 'patientPaymentDrawer'],
        ] as [$path, $source]) {
            $readForm = function (string $url) use ($source): string {
                $page = $this->withSession()->withHeaders([])->get($url);
                $page->assertStatus(200);
                $doc = new \DOMDocument();
                $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
                $xpath = new \DOMXPath($doc);
                $form = "//form[contains(@action,'/finance/store')][.//input[@name='source_modal' and @value='$source']]";
                $keys = $xpath->query("$form//input[@type='hidden' and @name='request_key' and not(@disabled)]");
                self::assertSame(1, $keys->length, $url);
                self::assertSame(1, $xpath->query("$form//input[@name='creation_identity']")->length);
                $key = $keys->item(0)->getAttribute('value');
                self::assertMatchesRegularExpression('/^[a-f0-9]{48}$/D', $key);
                return $key;
            };
            $key = $readForm($path);
            self::assertNotContains($key, $keys);
            $keys[] = $key;
            $post = ['source_modal' => $source, 'creation_identity' => '1', 'request_key' => $key] + $this->replacementTerms();
            $action = str_starts_with($path, 'finance/income') ? 'finance/store?origin=income' : 'finance/store';
            $retry = $this->webPost($action, ['amount_original' => ''] + $post)->response()->getHeaderLine('Location');
            self::assertStringContainsString('retry=', $retry);
            self::assertSame($key, $readForm(ltrim(parse_url($retry, PHP_URL_PATH), '/') . '?' . parse_url($retry, PHP_URL_QUERY)));
            $first = $this->webPost($action, $post)->response()->getHeaderLine('Location');
            self::assertStringNotContainsString('retry=', $first);
            self::assertSame($first, $this->webPost($action, $post)->response()->getHeaderLine('Location'));
            self::assertSame(count($keys), $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true], 'creator retains view')]
    #[\PHPUnit\Framework\Attributes\TestWith([false], 'create only at retry')]
    public function testApiCreationRetryNeverExposesLaterChanges(bool $canView): void
    {
        ApiRuntimeContext::clear();
        session()->destroy();
        $headers = ['Authorization' => 'Bearer ' . $this->apiToken, 'X-Clinic-Id' => (string) $this->clinic, 'Accept' => 'application/json'];
        $post = fn(array $terms) => $this->withHeaders($headers)->withBodyFormat('json')->post('api/v1/finances', $terms);
        $terms = $this->replacementTerms() + ['amount_paid' => '89.50', 'liquidity_account' => 'bank', 'notes' => 'Original receipt'];
        $globals = service('superglobals');
        $previousIp = $globals->getServerArray()['REMOTE_ADDR'] ?? null;
        $globals->setServer('REMOTE_ADDR', '192.0.2.38');
        try {
            $first = $post($terms);
        } finally {
            if ($previousIp === null) $globals->unsetServer('REMOTE_ADDR');
            else $globals->setServer('REMOTE_ADDR', $previousIp);
        }
        $first->assertStatus(201);
        $original = json_decode($first->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        $id = (int) $original['id'];
        $audit = $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_id'=>$id, 'entity_type'=>'finance', 'action'=>'create'])->get()->getRowArray();
        self::assertSame('192.0.2.38', $audit['ip_address']);
        $metadata = json_decode($audit['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('api', $metadata['audit_context']['channel']);
        $at = $metadata['audit_context']['at'];
        $instant = \DateTimeImmutable::createFromFormat(DATE_ATOM, $at);
        self::assertNotFalse($instant);
        self::assertSame($at, $instant->format(DATE_ATOM));
        self::assertSame($audit['created_at'], $instant->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'));
        self::assertSame($original, $metadata['finance_after']);
        self::assertNotEmpty($metadata['booked_currency']);
        $path = "api/v1/finances/$id";
        $etag = $this->withHeaders($headers)->get($path)->response()->getHeaderLine('ETag');
        $this->withHeaders(['If-Match' => $etag] + $headers)->withBodyFormat('json')
            ->put($path, ['notes' => 'Later private note'])->assertStatus(200);
        if (!$canView) {
            $permissions = $this->db->table('permissions')->where('module', 'finance')->where('action !=', 'create')->get()->getResultArray();
            $this->db->table('role_permissions')->where('role_id', $this->role)->whereIn('permission_id', array_column($permissions, 'id'))->delete();
        }
        $this->withHeaders($headers)->get($path)->assertStatus($canView ? 200 : 403);
        $retry = $post(array_reverse($terms, true));
        $retry->assertStatus(201);
        self::assertSame($original, json_decode($retry->getJSON(), true, flags: JSON_THROW_ON_ERROR));
        $post(['notes' => 'Later private note'] + $terms)->assertStatus(409);
        $request = $this->db->table('finance_settlement_requests')->where(['clinic_id' => $this->clinic, 'operation' => 'finance_create'])->get()->getRowArray();
        self::assertSame((int) $audit['id'], json_decode($request['result_json'], true, flags: JSON_THROW_ON_ERROR)['api_audit_id']);
        self::assertStringNotContainsString('Original receipt', $request['result_json']);
        self::assertSame(['Later private note'], array_column($this->db->table('finances')->where('clinic_id', $this->clinic)->get()->getResultArray(), 'notes'));
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_id' => $id,
            'entity_type' => 'finance', 'action' => 'create'])->countAllResults());
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false], 'legacy completion')]
    #[\PHPUnit\Framework\Attributes\TestWith([true], 'unavailable creation evidence')]
    public function testApiCreationRetryWithoutOriginalEvidenceReturnsOnlyAcknowledgement(bool $withEvidence): void
    {
        $terms = $this->replacementTerms() + ['amount_paid' => '89.50', 'liquidity_account' => 'bank'];
        $requests = new FinanceSettlementRequestService($this->db);
        self::assertTrue($this->db->transBegin());
        $claim = $requests->claimCreation($this->clinic, $this->actor, $terms + [
            'clinic_id' => $this->clinic, 'payment_status' => 'paid', 'balance_due' => 0,
        ]);
        $id = $this->insertFinance(['patient_id' => $this->secondPatient, 'notes' => 'Later private note',
            'amount' => '89.50', 'amount_original' => '89.50', 'amount_paid' => '89.50', 'total_amount' => '89.50',
            'payment_method' => 'card', 'liquidity_account' => 'bank', 'paid_date' => '2026-12-24', 'transaction_date' => '2026-12-24']);
        if ($withEvidence) {
            $requests->completeCreation($claim, $id, 2147483647, ['id' => $id, 'notes' => 'Unavailable audit']);
        } else {
            $requests->completeCreation($claim, $id);
        }
        self::assertTrue($this->db->transCommit());
        ApiRuntimeContext::clear();
        session()->destroy();
        $retry = $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiToken, 'X-Clinic-Id' => (string) $this->clinic,
            'Accept' => 'application/json'])->withBodyFormat('json')->post('api/v1/finances', $terms);
        $retry->assertStatus(201);
        $result = json_decode($retry->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['id'], array_keys($result));
        self::assertSame($id, (int) $result['id']);
        self::assertSame(1, $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
    }

    public function testApiPeriodHonorsReceiptAndDocumentDatesAfterReplay(): void
    {
        $db = $this->db;
        if (!$db->tableExists('finance_periods')) self::markTestSkipped('Requires optional finance periods schema.');
        ApiRuntimeContext::clear();
        session()->destroy();
        $today = (new \App\Services\InvoiceCorrectionReadService($db))->currentDate($this->clinic);
        $past = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $headers = ['Authorization'=>'Bearer '.$this->apiToken, 'X-Clinic-Id'=>(string)$this->clinic, 'Accept'=>'application/json'];
        $post = fn($data) => $this->withHeaders($headers)->withBodyFormat('json')->post('api/v1/finances', $data);
        $terms = ['patient_id'=>$this->patient,'amount'=>'17.05'];
        $original = $terms + ['paid_date'=>$past, 'request_key'=>bin2hex(random_bytes(24))];
        $post($original)->assertStatus(201);
        $db->table('finance_periods')->insert(['clinic_id'=>$this->clinic,'through_day'=>$past]);
        $period = $db->insertID();
        try {
            $post($original)->assertStatus(201);
            foreach (['transaction_date','paid_date'] as $field) {
                $post($terms + [$field=>$past,'request_key'=>bin2hex(random_bytes(24))])->assertStatus(400);
            }
            foreach (['payment','invoice'] as $type) {
                $created = $post($terms + ['transaction_type'=>$type,'transaction_date'=>'','paid_date'=>'']);
                $created->assertStatus(201);
                self::assertSame($today,json_decode($created->getJSON(),true)['transaction_date']);
            }
            self::assertSame(3,$db->table('finances')->where('clinic_id',$this->clinic)->countAllResults());
        } finally {
            $db->table('finance_periods')->where(['clinic_id'=>$this->clinic,'id'=>$period])->delete();
        }
    }

    public function testMinimalApiPaymentPostsCreditOnceAndRetainsItTomorrow(): void
    {
        ApiRuntimeContext::clear();
        session()->destroy();
        $terms = ['patient_id'=>$this->patient, 'amount'=>'17.05', 'request_key'=>bin2hex(random_bytes(24))];
        $headers = ['Authorization'=>'Bearer ' . $this->apiToken, 'X-Clinic-Id'=>(string) $this->clinic, 'Accept'=>'application/json'];
        for ($request = 0; $request < 2; ++$request) {
            $response = $this->withHeaders($headers)->withBodyFormat('json')->post('api/v1/finances', $terms);
            $response->assertStatus(201);
        }
        $scope = ['clinic_id'=>$this->clinic, 'patient_id'=>$this->patient];
        $rows = $this->db->table('finances')->where($scope)->get()->getResultArray();
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame('17.05', $row['amount_paid']);
        self::assertSame('safe_cash', $row['liquidity_account']);
        self::assertNotEmpty($row['paid_date']);
        self::assertSame($row['paid_date'], $row['transaction_date']);
        $row['booked_currency'] = (new \App\Services\FinanceBookedCurrency($this->db))->documentUnit($this->clinic, (int) $row['id']);
        $next = (new \DateTimeImmutable($row['paid_date']))->modify('+1 day')->format('Y-m-d');
        $allocation = new \App\Services\ReceiptAllocation($this->db);
        $restrictions = $allocation->batchLedgerRestrictions($this->clinic, [$row], $next);
        self::assertSame([(int) $row['id']=>1705], $allocation->patientCredits($this->clinic, [$row], $next, $restrictions));
    }

    public function testApiStandaloneCreationReplayRejectsChangesAndPreservesLegacyClients(): void
    {
        ApiRuntimeContext::clear();
        session()->destroy();
        $headers = ['Authorization' => 'Bearer ' . $this->apiToken, 'X-Clinic-Id' => (string) $this->clinic, 'Accept' => 'application/json'];
        $post = fn(array $terms) => $this->withHeaders($headers)->withBodyFormat('json')->post('api/v1/finances', $terms);
        $terms = $this->replacementTerms() + ['amount_paid' => '89.50', 'liquidity_account' => 'bank'];
        $first = $post($terms);
        $first->assertStatus(201);
        $id = (int) json_decode($first->getJSON(), true, flags: JSON_THROW_ON_ERROR)['id'];
        $replay = $post(array_reverse($terms, true));
        $replay->assertStatus(201);
        self::assertSame($id, (int) json_decode($replay->getJSON(), true, flags: JSON_THROW_ON_ERROR)['id']);
        foreach (['amount_original' => '99.00', 'patient_id' => $this->patient, 'notes' => 'different', 'transaction_type' => 'adjustment'] as $field => $value) {
            $post([$field => $value] + $terms)->assertStatus(409);
        }
        foreach (['', null, ['bad']] as $badKey) {
            $post(['request_key' => $badKey] + $terms)->assertStatus(400);
        }
        self::assertSame(1, $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_id' => $id,
            'entity_type' => 'finance', 'action' => 'create'])->countAllResults());
        $post(['request_key' => bin2hex(random_bytes(24))] + $terms)->assertStatus(201);
        unset($terms['request_key']);
        $post($terms)->assertStatus(201);
        self::assertSame(3, $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true], 'original patient')]
    #[\PHPUnit\Framework\Attributes\TestWith([false], 'different patient')]
    public function testVerifiedReplacementBackPreservesOnlyTheOriginalPatientsLedger(bool $samePatient): void
    {
        $id = $this->insertFinance(['transaction_id' => 'VOID-RETURN']);
        $receipt = "finance/$id";
        $void = ['key' => bin2hex(random_bytes(16)), 'operation' => 'void', 'reason' => 'Verified error',
            'rendered_clinic_id' => (string) $this->clinic];
        $this->webPost("$receipt/receipt-link", $void);
        $this->webPost("$receipt/receipt-link", ['confirm' => '1'] + $void);

        $get = function (string $path): \DOMXPath {
            $page = $this->withSession()->withHeaders([])->get($path);
            $page->assertStatus(200);
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            return new \DOMXPath($doc);
        };
        $ledger = 'tab=finances&ledger_sort=2&ledger_dir=asc&history_ref=' . str_repeat('a', 32)
            . '&ledger_page=2&ledger_draft=' . str_repeat('b', 32);
        $origin = "patient/$this->patient?$ledger";
        $back = "string(//header[@class='fr-heading']//a/@href)";
        $start = "//section[@id='receipt-links']//a[contains(@href,'finance/create?')]/@href";
        $link = $get("$receipt?return_to=" . rawurlencode($origin))->evaluate("string($start)");
        self::assertSame(workflow_context_url('finance/create?transaction_type=payment', "$receipt?$ledger"), $link);
        $create = $get('finance/create?' . parse_url($link, PHP_URL_QUERY));
        $form = "//form[contains(@action,'/finance/store')][.//input[@name='source_modal' and @value='finance_create']]";
        $target = $create->evaluate("string($form//input[@name='return_to']/@value)");
        self::assertSame("$receipt?$ledger", $target);
        $cancel = $create->evaluate("string(//header[@class='money-heading']//a[@data-form-cancel]/@href)");
        self::assertSame(base_url($target), $cancel);
        $cancelled = $get($target);
        self::assertSame(base_url($origin), $cancelled->evaluate($back));
        self::assertSame($link, $cancelled->evaluate("string($start)"));

        $payload = ['source_modal' => 'finance_create', 'creation_identity' => '1',
            'request_key' => $create->evaluate("string($form//input[@name='request_key']/@value)"),
            'patient_id' => (string) ($samePatient ? $this->patient : $this->secondPatient),
            'return_to' => $target] + $this->replacementTerms();
        $saved = $this->webPost('finance/store', $payload)->response()->getHeaderLine('Location');
        if (!$samePatient) {
            $newId = $this->db->table('finances')->where(['clinic_id' => $this->clinic, 'patient_id' => $this->secondPatient])
                ->get()->getRow('id');
            self::assertNotEmpty($newId);
            self::assertSame(base_url("finance/$newId"), $saved);
            return;
        }
        self::assertSame(base_url($target), $saved);
        self::assertSame(base_url($origin), $get($target)->evaluate($back));
        foreach (["patient/$this->secondPatient?$ledger", $origin . '&q=private', $origin . '&return_to=finance'] as $invalid) {
            $page = $get("$receipt?return_to=" . rawurlencode($invalid));
            self::assertSame(workflow_context_url('finance/create?transaction_type=payment', $receipt), $page->evaluate("string($start)"));
        }
        self::assertSame(base_url('finance'), $get($target . '&q=private')->evaluate($back));
        self::assertSame(base_url('finance'), $get($target . '&return_to=finance')->evaluate($back));
        $permission = $this->db->table('permissions')->where(['module' => 'patients', 'action' => 'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id' => $this->role, 'permission_id' => $permission])->delete();
        $this->login();
        $restricted = $get($target);
        self::assertSame(base_url('finance'), $restricted->evaluate($back));
        self::assertSame('', $restricted->evaluate("string($start)"));
    }

    public function testExistingCreditCanBeReleasedReappliedAndVoidedWithoutAnotherCollection(): void
    {
        $this->mockReceiptReview();
        $today = gmdate('Y-m-d');
        $terms = ['transaction_date'=>$today, 'created_at'=>$today.' 10:00:00'];
        $receipt = $this->insertFinance($terms + ['transaction_id'=>'ADVANCE', 'paid_date'=>$today]);
        $invoice = $this->insertFinance($terms + [
            'transaction_id'=>'OPEN', 'transaction_type'=>'invoice', 'payment_status'=>'pending',
            'amount_paid'=>'0.00', 'balance_due'=>'100.00', 'paid_date'=>null,
        ]);
        $service = new \App\Services\ReceiptAllocation($this->db);
        $balance = fn() => (new \App\Services\InvoiceCorrectionService($this->db))
            ->position($this->clinic, $invoice)['outstanding_cents'];
        $cash = fn() => (new \App\Services\FinanceCashReadService($this->db))
            ->dailyOwnerReceipts($this->clinic, $today)['day']['totals']['net'];
        foreach (['account_apply'=>[0,10000], 'release'=>[10000,10000], 'reapply'=>[0,10000],
            'release_again'=>[10000,10000], 'void'=>[10000,0]] as $step=>$expected) {
            $apply = in_array($step, ['account_apply','reapply'], true);
            $input = ['key'=>bin2hex(random_bytes(16)), 'reason'=>'Synthetic credit correction'];
            if ($apply) {
                $input += ['operation'=>'account_apply', 'invoice'=>$invoice, 'unit'=>'ILS',
                    'splits'=>[['receipt'=>$receipt,'amount'=>'100.00']]];
            } else {
                $input += $step === 'void' ? ['operation'=>'void']
                    : ['operation'=>'release','from'=>$invoice,'amount'=>'100.00'];
            }
            $submit = fn($revision) => $apply
                ? $service->applyCredit($this->clinic, $this->actor, $this->patient, $input, $revision)
                : $service->execute($this->clinic, $this->actor, $receipt, $input, $revision);
            $revision = $submit(null)['current'];
            self::assertFalse($submit($revision)['replayed']);
            self::assertTrue($submit($revision)['replayed']);
            self::assertSame($expected, [$balance(), $cash()], $step);
            $scope = ['clinic_id'=>$this->clinic];
            $payments = $this->db->table('finance_payments')->where($scope)->get()->getResultArray();
            if ($step !== 'void') {
                self::assertSame([], $payments, $step);
            } else {
                self::assertCount(1, $payments);
                self::assertSame('void', $payments[0]['type']);
                self::assertSame($receipt, (int) $payments[0]['finance_id']);
                self::assertSame('100.00', $payments[0]['amount']);
            }
        }
        foreach (['receipt_apply'=>2,'receipt_release'=>2,'void'=>1] as $action=>$count) {
            self::assertSame($count, $this->db->table('activity_logs')->where($scope + ['action'=>$action])->countAllResults(), $action);
        }
    }

    public function testDisabledReceiptReviewRefusesChangesWithoutConsumingHistory(): void
    {
        $checkout = config('FinanceCheckout');
        $previous = $checkout->receiptLinksEnabled;
        $checkout->receiptLinksEnabled = false;
        try {
            $id = $this->insertFinance(['transaction_id'=>'DISABLED-REVIEW']);
            $scope = ['clinic_id'=>$this->clinic,'id'=>$id];
            $read = fn() => $this->db->table('finances')->where($scope)->get()->getRowArray();
            $original = $read();
            foreach (['classify','void'] as $operation) {
                $result = $this->webPost("finance/$id/receipt-link", [
                    'operation'=>$operation, 'key'=>bin2hex(random_bytes(16)),
                    'classification'=>'patient_advance', 'reason'=>'Review requested',
                    'rendered_clinic_id'=>(string)$this->clinic,
                ]);
                $result->assertStatus(403);
                self::assertStringContainsString(esc(lang('ReceiptLink.writesDisabled')), $result->getBody());
                self::assertSame($original, $read());
                self::assertSame(0, $this->db->table('finance_receipt_links')->where([
                    'clinic_id'=>$this->clinic, 'receipt_id'=>$id,
                ])->countAllResults());
            }
        } finally {
            $checkout->receiptLinksEnabled = $previous;
        }
    }

    public function testOperatorCannotVoidOwnHistoricalReceipt(): void
    {
        $this->mockReceiptReview();
        $id = $this->insertFinance(['transaction_id'=>'OWN-HISTORICAL']);
        $response = $this->webPost("finance/$id/receipt-link", [
            'key'=>bin2hex(random_bytes(16)), 'operation'=>'void', 'reason'=>'Wrong receipt',
            'rendered_clinic_id'=>(string)$this->clinic,
        ]);
        $response->assertRedirect();
        parse_str((string)parse_url($response->response()->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertArrayHasKey('draft', $query);
        $scope = "receipt_review_{$this->clinic}_{$this->actor}_{$id}_" . StudioContext::marker() . '_';
        self::assertSame('restricted', session()->getTempdata($scope.'draft_'.$query['draft'])['message'] ?? null);
        self::assertSame(0, $this->db->table('finance_receipt_links')->where([
            'clinic_id'=>$this->clinic, 'receipt_id'=>$id,
        ])->countAllResults());
    }

    public function testReplacementReplayPreservesOneCollectionAndIndependentNewPayments(): void
    {
        $this->mockReceiptReview();
        $today = gmdate('Y-m-d');
        $original = $this->insertFinance(['transaction_id' => 'ORIGINAL', 'transaction_date'=>$today, 'paid_date'=>$today]);
        $before = $this->db->table('finances')->where('id', $original)->get()->getRowArray();
        $void = ['key' => bin2hex(random_bytes(16)), 'operation' => 'void', 'reason' => 'Wrong patient',
            'rendered_clinic_id' => (string) $this->clinic];
        $path = "finance/$original/receipt-link";
        $preview = $this->webPost($path, $void);
        self::assertStringContainsString('review_link=', $preview->response()->getHeaderLine('Location'));
        foreach ([1, 2] as $attempt) {
            $confirmed = $this->webPost($path, ['confirm' => '1'] + $void);
            self::assertStringNotContainsString('draft=', $confirmed->response()->getHeaderLine('Location'));
        }
        self::assertSame(1, $this->db->table('finance_receipt_links')->where([
            'clinic_id' => $this->clinic, 'receipt_id' => $original, 'operation' => 'void',
        ])->countAllResults());
        foreach (["finance/$original?review_link=" . $void['key'], "finance/$original"] as $destination) {
            $body = $this->withSession()->withHeaders([])->get($destination)->getBody();
            self::assertStringContainsString(lang('ReceiptLink.voidDuplicate'), $body);
            self::assertStringContainsString(lang('ReceiptLink.voidRecordOnce'), $body);
            self::assertStringNotContainsString('data-rl-confirm-form', $body);
            $doc = new \DOMDocument();
            $doc->loadHTML($body, LIBXML_NONET | LIBXML_NOERROR);
            $links = new \DOMXPath($doc);
            $replacement = $links->query("//section[@id='receipt-links']//a[contains(@href,'finance/create?')]")->item(0);
            self::assertNotNull($replacement);
            parse_str(parse_url($replacement->getAttribute('href'), PHP_URL_QUERY), $query);
            self::assertEquals(['transaction_type' => 'payment', 'return_to' => "finance/$original"], $query);
        }

        $terms = $this->replacementTerms();
        $read = fn() => $this->db->table('finances')->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
        $post = fn(array $payload) => $this->webPost('finance/store', $payload)->response()->getHeaderLine('Location');
        $location = $post($terms);
        self::assertCount(2, $read());
        $replayLocation = $post(array_reverse($terms, true));
        $rows = $read();
        self::assertCount(2, $rows);
        self::assertSame($location, $replayLocation);
        self::assertSame($before, $rows[0]);
        self::assertSame([$this->secondPatient, '89.50', 'card', '2026-12-24'],
            [(int) $rows[1]['patient_id'], $rows[1]['amount'], $rows[1]['payment_method'], $rows[1]['paid_date']]);
        $audits = fn() => $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic,
            'entity_type' => 'finance', 'action' => 'create'])->countAllResults();
        self::assertSame(1, $audits());
        foreach (['amount_original' => '95.00', 'patient_id' => (string) $this->patient, 'payment_method' => 'cash',
            'paid_date' => '2026-12-23', 'notes' => 'Changed'] as $field => $value) {
            self::assertStringContainsString('retry=', $post([$field => $value] + $terms));
            self::assertSame($rows, $read());
        }
        $ledger = (new \App\Services\FinanceCashReadService($this->db))->ledger($this->clinic, null, '2099-12-31');
        foreach (['inflow_total' => 18950, 'outflow_total' => 10000, 'net_total' => 8950] as $field => $cents) {
            self::assertSame($cents, (int) round(100 * $ledger['summary'][$field]));
        }
        $statement = new \App\Services\FinanceStatementReadService($this->db);
        foreach ([$this->patient => 2, $this->secondPatient => 1] as $patient => $count) {
            $result = $statement->statement($this->clinic, 'patient', $patient, '2026-01-01', '2099-12-31', 'ILS');
            self::assertCount($count, $result['events']);
            self::assertSame([$patient], array_values(array_unique(array_column($result['events'], 'patient_id'))));
        }
        $post($this->replacementTerms());
        self::assertCount(3, $read());
        self::assertSame(2, $audits());
        unset($terms['request_key']);
        foreach ([['creation_identity' => '1'], ['request_key' => ''], ['request_key' => ['bad']]] as $invalid) {
            self::assertStringContainsString('retry=', $post($invalid + $terms));
            self::assertCount(3, $read());
        }
        $post($terms);
        self::assertCount(4, $read(), 'Older unkeyed clients still create a collection');
    }

    public function testPostedModelDeniesChangesToSettlementAndIdentityFields(): void
    {
        $leaks = [];
        foreach (['payment', 'refund', 'adjustment'] as $type) {
            $id = $this->insertFinance(['transaction_id' => 'MODEL-' . $type, 'transaction_type' => $type]);
            foreach (['paid_date' => '2026-12-23', 'amount_paid' => '75.00', 'payment_status' => 'partial',
                'balance_due' => '25.00', 'transaction_type' => 'expense', 'transaction_id' => 'CHANGED',
                'total_amount' => '75.00', 'source_entity_id' => 11, 'amount' => '75.00'] as $field => $value) {
                $this->db->transBegin();
                try {
                    if ((new \App\Models\FinanceModel($this->db))->update($id, [$field => $value])) {
                        $leaks[] = "$type.$field";
                    }
                } catch (\DomainException $expected) {
                    // The guard rejects this direct write before SQL mutation.
                } finally {
                    $this->db->transRollback();
                }
            }
        }
        self::assertSame([], $leaks);
    }

    public function testEmptyServiceTypeKeepsPostedValueOnBothTransports(): void
    {
        $id = $this->insertFinance([]);
        $read = fn() => $this->db->table('finances')->where('id', $id)->get()->getRowArray();
        $this->webPost("finance/$id/update", ['service_type' => '', 'notes' => 'Web',
            'parent_version' => FinanceSettlementRequestService::parentVersion($read())]);
        self::assertSame('Web', $read()['notes']);
        self::assertSame('consultation', $read()['service_type']);
        ApiRuntimeContext::clear();
        session()->destroy();
        $headers = ['Authorization' => 'Bearer ' . $this->apiToken, 'X-Clinic-Id' => (string) $this->clinic, 'Accept' => 'application/json'];
        $url = "api/v1/finances/$id";
        foreach (['', null] as $index => $blank) {
            $etag = $this->withHeaders($headers)->get($url)->response()->getHeaderLine('ETag');
            $this->withHeaders($headers + ['If-Match' => $etag])->withBodyFormat('json')
                ->put($url, ['service_type' => $blank, 'notes' => "API $index"])->assertStatus(200);
            self::assertSame("API $index", $read()['notes']);
            self::assertSame('consultation', $read()['service_type']);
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
        self::assertStringNotContainsString('data-finance-void-payment="', $html);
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

        [$current, $owned] = $this->paidInvoice('OWNED-TODAY');
        $control = $this->withSession()->withHeaders([])->get("finance/$current?correct_receipt=$owned");
        $control->assertOK();
        self::assertSame(1, substr_count($control->getBody(), 'data-finance-void-payment="' . $owned . '"'));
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

if ($creationWorker) {
    (new Issue36FinanceWorkflowHttpTest('runCreationWorker'))->runCreationWorker();
}
