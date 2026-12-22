<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\TestResponse;
use PHPUnit\Framework\Attributes\RequiresFunction;
use Tests\Support\PhaseBFixture;

require_once __DIR__ . '/../_support/PhaseBFixture.php';

/** J26 / J28. Only the administrator supervisor's disposable synthetic copy. */
#[RequiresFunction('verifyProviderCopy')]
final class ClinicTreasuryReconciliationTest extends PhaseBFixture
{
    protected function setUp(): void
    {
        // PhaseBFixture commits its rows so the settlement routes can own their transactions.
        self::assertContains(dirname(__DIR__) . '/regression/administrator/bootstrap.php', get_included_files());
        self::assertSame('administrator', getenv('PERF_WORKLOAD'));
        \verifyProviderCopy();
        \Config\Services::resetSingle('settings');
        parent::setUp();

        foreach (['view', 'create', 'edit', 'reports'] as $action) {
            $permission = $this->db->table('permissions')->where(['module' => 'finance', 'action' => $action])->get()->getRow('id');
            self::assertNotEmpty($permission);
            self::assertTrue($this->db->table('role_permissions')->insert([
                'role_id' => $this->role, 'permission_id' => $permission, 'granted' => 1,
            ]));
        }
        $this->db->table('plans')->where('id', $this->plan)->update(['features_json' => '{"finance_reports":{"enabled":true}}']);
        $this->setting('currency', 'ILS');
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    protected function tearDown(): void
    {
        if (!isset($this->clinic)) {
            return;
        }
        while ($this->db->transDepth > 0) {
            self::assertTrue($this->db->transRollback());
        }
        foreach (['finance_settlement_requests', 'finance_liquidity_transfers', 'finance_payments', 'finances'] as $table) {
            $this->db->table($table)->where('clinic_id', $this->clinic)->delete();
        }
        parent::tearDown();
    }

    public function testTreasuryAndOwnerTotalsAtDatedCutoffs(): void
    {
        $invoice = $this->document('invoice', 240, ['patient_id' => $this->patient]);
        $bill = $this->document('expense', 80, ['counterparty_name' => 'Synthetic rent', 'expense_category' => 'rent']);
        $cash = $this->settle($invoice, '2026-10-31', '100.00', 'cash', 'safe_cash');
        $check = $this->settle($invoice, '2026-11-01', '12.50', 'check', 'undeposited_checks', [
            'currency' => 'USD', 'exchange_rate' => '4.00',
        ]);
        self::assertSame('50.00', $check['amount']);
        self::assertSame('USD', $check['currency']);

        $transfer = [
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '60.25',
            'transfer_type' => 'cash_deposit_to_bank', 'transfer_date' => '2026-11-02',
        ];
        $rows = fn (string $table) => $this->db->table($table)
            ->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
        $before = [$rows('finances'), $rows('finance_payments')];
        $invalid = $this->submit('/finance/transfers/store', ['to_account' => 'invalid'] + $transfer);
        $invalid->assertRedirect();
        $location = $invalid->getRedirectUrl();
        self::assertStringStartsWith(site_url('finance/transfers').'?retry=', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $retry = \App\Libraries\FormRetry::take(session(), 'finance/transfers', $query['retry'], false);
        self::assertArrayHasKey('to_account', $retry['errors']);
        self::assertSame('60.25', $retry['draft']['amount']);
        self::assertArrayNotHasKey('rendered_context', $retry['draft']);
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        self::assertSame([], $rows('finance_liquidity_transfers'));
        $this->submit('/finance/transfers/store', $transfer)->assertRedirectTo(base_url('finance/transfers'));
        $transfers = $rows('finance_liquidity_transfers');
        self::assertCount(1, $transfers);
        self::assertSame($before, [$rows('finances'), $rows('finance_payments')]);

        $this->settle($bill, '2026-11-03', '22.25', 'bank_transfer', 'bank');
        $refund = $this->settle($invoice, '2026-11-04', '10.50', 'cash', 'safe_cash', ['notes' => 'Synthetic returned funds', 'related_payment_id' => $cash['id']]);
        self::assertSame((int) $cash['id'], (int) $refund['related_payment_id']);
        $this->settle($invoice, '2026-11-05', '7.00', 'card', 'bank');

        // October cash carries forward. The Nov 5 payment changes today's balance only after these cutoffs.
        // Owner figures are received, paid, funds, patients owe, clinic owes. Account rows are closing, in, out, net.
        $this->assertReport('2026-11-01', '2026-11-01', [50, 0, 150, 90, 80], [
            'safe_cash' => [100, 0, 0, 0], 'bank' => [0, 0, 0, 0],
            'undeposited_checks' => [50, 50, 0, 50], 'totals' => [150, 50, 0, 50],
        ]);
        $this->assertReport('2026-11-02', '2026-11-02', [0, 0, 150, 90, 80], [
            'safe_cash' => [39.75, 0, 60.25, -60.25], 'bank' => [60.25, 60.25, 0, 60.25],
            'undeposited_checks' => [50, 0, 0, 0], 'totals' => [150, 0, 0, 0],
        ], (int) $transfers[0]['id']);
        $this->assertReport('2026-11-01', '2026-11-04', [50, 32.75, 117.25, 100.50, 57.75], [
            'safe_cash' => [29.25, 0, 70.75, -70.75], 'bank' => [38, 60.25, 22.25, 38],
            'undeposited_checks' => [50, 50, 0, 50], 'totals' => [117.25, 50, 32.75, 17.25],
        ]);
    }

    private function document(string $type, int $amount, array $fields): int
    {
        self::assertTrue($this->db->table('finances')->insert($fields + [
            'clinic_id' => $this->clinic, 'created_by' => $this->actor, 'transaction_type' => $type,
            'transaction_id' => $type[0] . $this->prefix, 'payment_status' => 'pending', 'payment_method' => 'cash',
            'currency' => 'ILS', 'exchange_rate' => 1, 'amount_original' => $amount, 'amount' => $amount,
            'total_amount' => $amount, 'balance_due' => $amount, 'amount_paid' => 0,
            'transaction_date' => '2026-10-30', 'created_at' => '2026-10-30 10:00:00',
        ]));
        return (int) $this->db->insertID();
    }

    private function submit(string $path, array $input): TestResponse
    {
        $this->login();
        $token = service('security')->getHash();
        $config = config('Security');
        return $this->withHeaders([
            'Cookie' => $config->cookieName . '=' . $token, 'X-CSRF-TOKEN' => $token, 'X-Requested-With' => 'XMLHttpRequest',
        ])->post($path, $input + [$config->tokenName => $token]);
    }

    private function settle(int $id, string $date, string $amount, string $method, string $account, array $extra = []): array
    {
        $this->login();
        $refund = isset($extra['related_payment_id']);
        $operation = $refund ? 'refund' : 'payment';
        $context = $this->get("/finance/settlement-context?operation=$operation&targets=$id");
        $context->assertOK();
        $wire = json_decode($context->getJSON(), true, flags: JSON_THROW_ON_ERROR)['context'];
        $response = $this->submit("/finance/$id/payments" . ($refund ? '/refund' : ''), $extra + [
            'request_key' => $wire['request_key'], 'settlement_revision' => $wire['settlement_revision'],
            'payment_date' => $date, 'payment_method' => $method, 'liquidity_account' => $account,
            'amount_original' => $amount, 'currency' => 'ILS', 'exchange_rate' => '1.00',
        ]);
        $response->assertOK();
        $result = json_decode($response->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($result['success'], $result['message'] ?? '');
        $receipts = $result['settlement_result']['receipts']['finance'];
        self::assertCount(1, $receipts);
        self::assertSame($id, (int) $receipts[0]['finance_id']);
        self::assertSame([$operation, $date, $method, $account, $amount], [
            $receipts[0]['type'], $receipts[0]['payment_date'], $receipts[0]['payment_method'],
            $receipts[0]['liquidity_account'], $receipts[0]['amount_original'],
        ]);
        return $receipts[0];
    }

    private function assertReport(string $start, string $end, array $owner, array $accounts, ?int $transferOnly = null): void
    {
        $this->login();
        $period = "?start_date=$start&end_date=$end";
        $response = $this->get('/finance/stats' . $period);
        $response->assertOK();
        $stats = json_decode($response->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$start, $end], [$stats['start_date'], $stats['end_date']]);
        foreach (['money_received', 'money_paid', 'recorded_funds', 'patients_owe', 'clinic_owes'] as $i => $key) {
            self::assertSame($owner[$i], $stats[$key], "$period $key");
        }

        $page = $this->get('/finance/reports' . $period);
        $page->assertOK();
        $dom = new \DOMDocument();
        @$dom->loadHTML((string) $page->getBody());
        $xpath = new \DOMXPath($dom);
        if ($transferOnly !== null) {
            self::assertSame([0, 0, 0], [$stats['gross_collections'], $stats['expenses_paid'], $stats['total_transactions']]);
            $legs = $xpath->query("//*[@id='analysis-events']//tr[td/a='TRF-$transferOnly']");
            self::assertCount(2, $legs);
        }
        $money = static fn ($amount) => number_format($amount, 2, '.', ',') . ' ILS';
        $summary = [];
        foreach ($xpath->query('//section[@class="money-partner-summary"]/dl/div') as $item) {
            $summary[$xpath->evaluate('string(dt/a)', $item)] = $xpath->evaluate('string(dd)', $item);
        }
        foreach (['moneyReceived', 'moneyPaid', 'recordedFunds', 'patientsOwe', 'clinicOwes'] as $i => $label) {
            self::assertSame($money($owner[$i]), $summary[lang('Finance.' . $label)], "$period $label");
        }
        $treasury = [];
        foreach ($xpath->query('//*[@id="analysis-treasury"]//tbody/tr') as $row) {
            $cells = array_map(static fn ($td) => trim($td->textContent), iterator_to_array($xpath->query('td', $row)));
            $label = array_shift($cells);
            $treasury[$label] = $cells;
        }
        foreach ($accounts as $key => $expected) {
            $label = lang($key === 'totals' ? 'Finance.totalLiquidFunds' : 'Finance.liquidityAccount.' . $key);
            self::assertSame(array_map($money, $expected), $treasury[$label], "$period $key");
        }
    }
}
