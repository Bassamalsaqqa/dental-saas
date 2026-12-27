<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ClinicWorkflowFormatter;
use App\Services\FinanceBookedCurrency;
use App\Services\FinanceCashReadService;
use App\Services\FinanceSettlementConflict;
use App\Services\FinanceTransferService;
use CodeIgniter\Test\TestResponse;
use Config\Database;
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
            if ($this->db->tableExists($table)) {
                $this->db->table($table)->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->delete();
            }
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
            'expected_currency' => 'ILS',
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

        $reader = new FinanceCashReadService($this->db, $this->clinic);
        foreach (['2026-10-31', '2026-11-02', '2026-11-04'] as $cutoff) {
            $ledger = $reader->ledger($this->clinic, null, $cutoff);
            $expected = (new \App\Services\FinanceTreasuryService())->summarizeClosingBalances(
                $ledger['treasury_rows'], $ledger['summary']['undated_expense_accounts']);
            self::assertSame($expected, $reader->closingBalances($this->clinic, $cutoff));
        }
        $this->login();
        $october = $this->get('/finance/stats?start_date=2026-10-01&end_date=2026-10-31');
        $stats = json_decode($october->getJSON(),true,512,JSON_THROW_ON_ERROR);
        self::assertSame([240,100,140], [$stats['billed'],$stats['money_received'],$stats['patients_owe']]);
        $november = $this->get('/finance/reports?start_date=2026-11-01&end_date=2026-11-04');
        $november->assertSee(lang('Finance.profitCostGap'));
        $november->assertSee(lang('Finance.billedThisPeriod'));
        $novemberStats = $this->get('/finance/stats?start_date=2026-11-01&end_date=2026-11-04');
        self::assertSame(0, json_decode($novemberStats->getJSON(),true,512,JSON_THROW_ON_ERROR)['billed']);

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

    public function testTransferStoreRetryMismatchAndUnchangedExternalCash(): void
    {
        $invoice = $this->document('invoice', 100, ['patient_id' => $this->patient]);
        $bill = $this->document('expense', 25, ['counterparty_name' => 'Synthetic utility', 'expense_category' => 'utilities']);
        $this->settle($invoice, '2026-11-01', '100.00', 'cash', 'safe_cash');
        $this->settle($bill, '2026-11-01', '25.00', 'bank_transfer', 'bank');

        $rows = fn (string $table, int $clinicId = 0) => $this->db->table($table)
            ->where('clinic_id', $clinicId ?: $this->clinic)->orderBy('id')->get()->getResultArray();
        $beforeFinances = $rows('finances');
        $beforePayments = $rows('finance_payments');

        $service = new FinanceTransferService($this->db);
        $clientKey = bin2hex(random_bytes(16));
        $payload = [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash',
            'to_account' => 'bank',
            'amount' => '40.25',
            'transfer_date' => '2026-11-02',
            'transfer_type' => 'cash_deposit_to_bank',
            'notes' => 'Safe drop',
        ];

        $created = $service->create($this->clinic, $this->actor, $payload, $clientKey);
        self::assertFalse($created['replayed']);
        self::assertSame(4025, $created['amount_cents']);
        self::assertSame('40.25', $created['amount']);
        self::assertSame('ILS', $created['booked_currency']);

        $replayed = $service->create($this->clinic, $this->actor, $payload, $clientKey);
        self::assertTrue($replayed['replayed']);
        self::assertSame($created['id'], $replayed['id']);
        self::assertCount(1, $rows('finance_liquidity_transfers'));
        self::assertSame(1, $this->db->table('activity_logs')->where([
            'clinic_id' => $this->clinic,
            'entity_type' => FinanceTransferService::ENTITY_TYPE,
            'action' => FinanceTransferService::OP_CREATE,
            'entity_id' => $created['id'],
        ])->countAllResults());

        $this->expectConflict('SETTLEMENT_IDENTITY_CONFLICT', 409, fn () => $service->create(
            $this->clinic,
            $this->actor,
            ['amount' => '40.50'] + $payload,
            $clientKey
        ));
        $this->expectConflict('SETTLEMENT_IDENTITY_CONFLICT', 409, fn () => $service->create(
            $this->clinic,
            $this->actor,
            ['to_account' => 'undeposited_checks'] + $payload,
            $clientKey
        ));
        $this->expectConflict('SETTLEMENT_CONTEXT_REQUIRED', 400, fn () => $service->create(
            $this->clinic,
            $this->actor,
            $payload,
            'invalid-key'
        ));

        self::assertSame($beforeFinances, $rows('finances'));
        self::assertSame($beforePayments, $rows('finance_payments'));
        $this->assertReport('2026-11-01', '2026-11-02', [100, 25, 75, 0, 0], [
            'safe_cash' => [59.75, 100, 40.25, 59.75],
            'bank' => [15.25, 40.25, 25, 15.25],
            'undeposited_checks' => [0, 0, 0, 0],
            'totals' => [75, 100, 25, 75],
        ]);
        $this->assertReport('2026-11-02', '2026-11-02', [0, 0, 75, 0, 0], [
            'safe_cash' => [59.75, 0, 40.25, -40.25],
            'bank' => [15.25, 40.25, 0, 40.25],
            'undeposited_checks' => [0, 0, 0, 0],
            'totals' => [75, 0, 0, 0],
        ], (int) $created['id']);
    }

    public function testCreateBindsRenderedCurrencyButReplaysOriginalAfterChange(): void
    {
        $service = new FinanceTransferService($this->db);
        $this->login();
        $initialPage = $this->get('/finance/transfers');
        $initialPage->assertOK();
        $initialBody = (string) $initialPage->getBody();
        self::assertStringContainsString('name="expected_currency" value="ILS"', $initialBody);
        self::assertStringContainsString('<bdi dir="ltr">ILS</bdi>', $initialBody);

        $key = bin2hex(random_bytes(16));
        $terms = [
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '10.25',
            'transfer_type' => 'internal_transfer', 'transfer_date' => '2026-11-02',
        ];
        $ils = ['expected_currency' => 'ILS'] + $terms;
        $this->expectConflict('TRANSFER_CURRENCY_CHANGED', 409, fn () =>
            $service->create($this->clinic, $this->actor, $terms, $key));
        $original = $service->create($this->clinic, $this->actor, $ils, $key);

        // Pre-binding historical completed request stored input_hash without expected_currency.
        $legacyKey = bin2hex(random_bytes(16));
        $legacyTerms = [
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '8.50',
            'transfer_date' => '2026-11-02', 'transfer_type' => 'internal_transfer', 'notes' => 'Legacy',
        ];
        $legacyDurable = FinanceTransferService::createKey($this->clinic, $this->actor, $legacyKey);
        $legacyResult = [
            'id' => 990001, 'operation' => FinanceTransferService::OP_CREATE,
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '8.50', 'amount_cents' => 850,
            'transfer_date' => '2026-11-02', 'transfer_type' => 'internal_transfer', 'booked_currency' => 'ILS',
            'recorded_at' => '2026-11-02T10:00:00+00:00', 'request_key' => $legacyDurable, 'client_request_key' => $legacyKey,
        ];
        $legacyJson = json_encode($legacyResult, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $legacyHash = hash('sha256', json_encode([$this->actor, $legacyTerms], JSON_THROW_ON_ERROR));
        self::assertTrue($this->db->table('finance_settlement_requests')->insert([
            'clinic_id' => $this->clinic, 'actor_id' => $this->actor,
            'operation' => FinanceTransferService::OP_CREATE,
            'target_hash' => hash('sha256', json_encode([FinanceTransferService::OP_CREATE, $this->clinic], JSON_THROW_ON_ERROR)),
            'request_key' => $legacyDurable, 'input_hash' => $legacyHash, 'expected_revision' => $legacyHash,
            'result_json' => $legacyJson, 'terms_hash' => hash('sha256', $legacyJson),
            'created_at' => '2026-11-02 10:00:00', 'completed_at' => '2026-11-02 10:00:00',
        ]));

        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['setting_value' => 'USD']);

        $nextKey = bin2hex(random_bytes(16));
        $this->expectConflict('TRANSFER_CURRENCY_CHANGED', 409, fn () =>
            $service->create($this->clinic, $this->actor, $ils, $nextKey));
        $rejected = $this->submit('/finance/transfers/store', ['request_key' => $nextKey] + $ils);
        $rejected->assertRedirect();
        parse_str(parse_url($rejected->getRedirectUrl(), PHP_URL_QUERY), $query);
        $retry = \App\Libraries\FormRetry::take(session(), 'finance/transfers', $query['retry'], true);
        self::assertSame('FinanceTransfer.currencyChanged', $retry['errors']['amount']);
        self::assertSame('ILS', $retry['draft']['expected_currency']);
        self::assertSame($nextKey, $retry['draft']['request_key']);

        $retryPage = $this->withSession($_SESSION)->get('/finance/transfers?retry=' . $retry['languageRetry']);
        $retryPage->assertOK();
        $retryBody = (string) $retryPage->getBody();
        self::assertStringContainsString('name="expected_currency" value="USD"', $retryBody);
        self::assertStringContainsString('<bdi dir="ltr">USD</bdi>', $retryBody);
        self::assertStringContainsString('name="request_key" value="' . $nextKey . '"', $retryBody);
        self::assertStringNotContainsString('value="10.25"', $retryBody);
        self::assertStringContainsString(lang('FinanceTransfer.currencyChanged'), $retryBody);
        self::assertStringNotContainsString('FinanceTransfer.', $retryBody);

        $replay = $service->create($this->clinic, $this->actor, $ils, $key);
        $original['replayed'] = true;
        self::assertSame($original, $replay);
        $usd = ['expected_currency' => 'USD'] + $terms;
        foreach ([$usd, $terms] as $changed) {
            $this->expectConflict('SETTLEMENT_IDENTITY_CONFLICT', 409, fn () =>
                $service->create($this->clinic, $this->actor, $changed, $key));
        }

        // Historical pre-binding request replays without unit or with original ILS, never USD or changed terms.
        self::assertSame($legacyResult + ['replayed' => true], $service->create($this->clinic, $this->actor, $legacyTerms, $legacyKey));
        self::assertSame($legacyResult + ['replayed' => true], $service->create($this->clinic, $this->actor, ['expected_currency' => 'ILS'] + $legacyTerms, $legacyKey));
        $this->expectConflict('SETTLEMENT_IDENTITY_CONFLICT', 409, fn () =>
            $service->create($this->clinic, $this->actor, ['expected_currency' => 'USD'] + $legacyTerms, $legacyKey));
        $this->expectConflict('SETTLEMENT_IDENTITY_CONFLICT', 409, fn () =>
            $service->create($this->clinic, $this->actor, ['amount' => '8.75'] + $legacyTerms, $legacyKey));

        self::assertSame(1, $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults());
        self::assertSame('USD', $service->create($this->clinic, $this->actor, $usd, $nextKey)['booked_currency']);

        // Unavailable clinic currency preserves completed replay while disabling new bookings with localized recovery.
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['setting_value' => 'ZZZ']);
        self::assertSame($original, $service->create($this->clinic, $this->actor, $ils, $key));
        $blockedKey = bin2hex(random_bytes(16));
        $unavailable = $this->submit('/finance/transfers/store', ['request_key' => $blockedKey] + $ils);
        $unavailable->assertRedirect();
        parse_str(parse_url($unavailable->getRedirectUrl(), PHP_URL_QUERY), $uQuery);
        $uPage = $this->withSession($_SESSION)->get('/finance/transfers?retry=' . $uQuery['retry']);
        $uPage->assertOK();
        $uBody = (string) $uPage->getBody();
        self::assertStringContainsString(lang('FinanceTransfer.createCurrencyUnavailable'), $uBody);
        self::assertStringNotContainsString(lang('FinanceTransfer.currencyChanged'), $uBody);
        self::assertStringNotContainsString('value="10.25"', $uBody);
        self::assertStringContainsString('class="button primary" disabled>', $uBody);
        self::assertSame(2, $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults());
    }

    public function testTransferReversalRestoresBothLegsReplaysAndBlocksSecondActor(): void
    {
        $invoice = $this->document('invoice', 100, ['patient_id' => $this->patient]);
        $today = ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();
        $this->settle($invoice, $today, '100.00', 'cash', 'safe_cash');

        $service = new FinanceTransferService($this->db);
        $original = $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash',
            'to_account' => 'bank',
            'amount' => '60.25',
            'transfer_date' => $today,
            'transfer_type' => 'cash_deposit_to_bank',
            'notes' => 'Entered by mistake',
        ], bin2hex(random_bytes(16)));
        $origRowBefore = $this->db->table('finance_liquidity_transfers')->where('id', $original['id'])->get()->getRowArray();

        $key = bin2hex(random_bytes(16));
        $preview = $service->reverse($this->clinic, $this->actor, (int) $original['id'], [
            'key' => $key,
            'reason' => 'Wrong deposit',
        ]);
        self::assertSame(0, $this->db->transDepth, 'Preview must release write locks');
        self::assertSame(6025, $preview['amount_cents']);
        self::assertSame('0.00', $preview['money_changed']);
        self::assertArrayNotHasKey('before', $preview);
        self::assertArrayNotHasKey('after', $preview);
        self::assertSame(['bank' => '-60.25', 'safe_cash' => '60.25'], $preview['deltas']);

        // Unrelated account activity between preview and confirmation does not invalidate immutable transfer delta.
        $otherInv = $this->document('invoice', 15, ['patient_id' => $this->patient]);
        $this->settle($otherInv, $today, '15.00', 'cash', 'safe_cash');

        $confirmed = $service->reverse($this->clinic, $this->actor, (int) $original['id'], [
            'key' => $key,
            'reason' => 'Wrong deposit',
        ], $preview['current']);
        self::assertFalse($confirmed['replayed']);
        self::assertSame('bank', $confirmed['from_account']);
        self::assertSame('safe_cash', $confirmed['to_account']);
        self::assertSame('60.25', $confirmed['amount']);
        self::assertSame('internal_transfer', $confirmed['transfer_type']);
        self::assertSame($origRowBefore, $this->db->table('finance_liquidity_transfers')->where('id', $original['id'])->get()->getRowArray());

        // Durable compensating identity row exists independently of activity_logs.
        self::assertSame(1, $this->db->table('finance_settlement_requests')->where([
            'clinic_id' => $this->clinic,
            'operation' => FinanceTransferService::OP_COMPENSATION,
            'request_key' => FinanceTransferService::compensatingKey($this->clinic, (int) $confirmed['id']),
        ])->countAllResults());

        // Exact replay returns the same compensating entry without writing again.
        $replayed = $service->reverse($this->clinic, $this->actor, (int) $original['id'], [
            'key' => $key,
            'reason' => 'Wrong deposit',
        ], $preview['current']);
        self::assertTrue($replayed['replayed']);
        self::assertSame($confirmed['id'], $replayed['id']);
        self::assertSame(2, $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults());

        // Reusing the same key with a different reason conflicts.
        $this->expectConflict('SETTLEMENT_IDENTITY_CONFLICT', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $original['id'],
            ['key' => $key, 'reason' => 'Different reason'],
            $preview['current']
        ));

        // Reversing the compensating row itself is rejected.
        $this->expectConflict('TRANSFER_IS_REVERSAL', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $confirmed['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Undo reversal']
        ));

        // Reversal map links both sides cleanly.
        $transfers = $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->get()->getResultArray();
        $map = $service->reversalMap($this->clinic, $transfers);
        self::assertTrue($map['available']);
        self::assertSame((int) $confirmed['id'], $map['reversed_by'][(int) $original['id']]['compensating_id']);
        self::assertSame((int) $original['id'], $map['reverses'][(int) $confirmed['id']]['original_id']);

        // Different second actor cannot reverse again or replay the first actor's key.
        $secondActor = $this->newUser('SecondCashier');
        $this->membership($secondActor, $this->clinic, $this->role);
        $secondEmail = (string) $this->db->table('users')->where('id', $secondActor)->get()->getRow('email');
        session()->set(['user_id' => $secondActor, 'identity' => $secondEmail, 'active_clinic_id' => $this->clinic, 'global_mode' => false, 'is_impersonating' => false]);
        $this->expectConflict('TRANSFER_ALREADY_REVERSED', 409, fn () => $service->reverse(
            $this->clinic,
            $secondActor,
            (int) $original['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Second actor attempt']
        ));
        $this->expectConflict('SETTLEMENT_IDENTITY_CONFLICT', 409, fn () => $service->reverse(
            $this->clinic,
            $secondActor,
            (int) $original['id'],
            ['key' => $key, 'reason' => 'Wrong deposit'],
            $preview['current']
        ));
        $this->login();

        // Both legs net to 0 and never inflate operating totals (external cash is 100.00 + 15.00 = 115.00).
        $this->assertReport($today, $today, [115, 0, 115, 0, 0], [
            'safe_cash' => [115, 175.25, 60.25, 115],
            'bank' => [0, 60.25, 60.25, 0],
            'undeposited_checks' => [0, 0, 0, 0],
            'totals' => [115, 115, 0, 115],
        ]);
        $daily = (new FinanceCashReadService($this->db, $this->clinic))->dailyOwnerReceipts($this->clinic, $today);
        self::assertSame(11500, $daily['day']['totals']['gross']);
        self::assertSame(11500, $daily['day']['totals']['net']);
        self::assertSame(0, $daily['day']['cash']['cashTransfers']);

        // Unrelated activity_logs rows are not locked while reversing another transfer.
        $this->db->table('activity_logs')->insert([
            'clinic_id' => $this->clinic,
            'user_id' => $this->actor,
            'action' => 'create',
            'entity_type' => 'patient',
            'entity_id' => $this->patient,
            'description' => 'Unrelated audit row',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $unrelatedLogId = (int) $this->db->insertID();
        $second = $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash',
            'to_account' => 'bank',
            'amount' => '10.00',
            'transfer_date' => $today,
            'transfer_type' => 'cash_deposit_to_bank',
            'notes' => 'Concurrent lock check',
        ], bin2hex(random_bytes(16)));
        $observer = Database::connect(null, false);
        try {
            $observer->query('SET SESSION innodb_lock_wait_timeout = 1');
            $observer->transBegin();
            $observer->query('SELECT id FROM activity_logs WHERE id = ? FOR UPDATE', [$unrelatedLogId]);
            $this->db->query('SET SESSION innodb_lock_wait_timeout = 2');
            $k2 = bin2hex(random_bytes(16));
            $pv2 = $service->reverse($this->clinic, $this->actor, (int) $second['id'], ['key' => $k2, 'reason' => 'No broad audit lock']);
            $res2 = $service->reverse($this->clinic, $this->actor, (int) $second['id'], ['key' => $k2, 'reason' => 'No broad audit lock'], $pv2['current']);
            self::assertFalse($res2['replayed']);
            $observer->transRollback();
        } finally {
            if ($observer->transDepth > 0) {
                $observer->transRollback();
            }
            $observer->close();
            $this->db->query('SET SESSION innodb_lock_wait_timeout = 10');
        }
    }

    public function testTransferPreviewAndReversalRequireTheSameValidPlatformVisit(): void
    {
        $admin = $this->platformOperator();
        $visit = fn() => \App\Libraries\ImpersonationVisit::create($admin, $this->clinic);
        session()->set([
            'user_id' => $admin, 'identity' => $this->db->table('users')->where('id', $admin)->get()->getRow('email'),
            'is_impersonating' => true, 'impersonated_clinic_id' => $this->clinic, 'impersonation_visit' => $visit(),
        ]);
        $service = new FinanceTransferService($this->db);
        $original = $service->create($this->clinic, $admin, [
            'expected_currency' => 'ILS', 'from_account' => 'safe_cash', 'to_account' => 'bank',
            'amount' => '25.00', 'transfer_date' => ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate(),
            'transfer_type' => 'cash_deposit_to_bank',
        ], bin2hex(random_bytes(16)));
        $path = "/finance/transfers/{$original['id']}/reverse";
        $terms = ['key' => bin2hex(random_bytes(16)), 'reason' => 'Wrong transfer'];
        $preview = $this->submitPreservingTempdata($path, $terms);
        self::assertStringContainsString('review_transfer=' . $terms['key'], $preview->getRedirectUrl());
        session()->set('impersonation_visit', $visit());
        $confirm = ['key' => $terms['key'], 'confirm' => '1'];
        $count = fn() => $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults();
        $this->submitPreservingTempdata($path, $confirm)->assertRedirect();
        self::assertSame(1, $count());
        $this->submitPreservingTempdata($path, $terms)->assertRedirect();
        $this->submitPreservingTempdata($path, $confirm)->assertRedirect();
        self::assertSame(2, $count());
    }

    public function testTransferReversalDeniesStaleUnauthorizedInactiveAndFutureDate(): void
    {
        $service = new FinanceTransferService($this->db);
        $today = ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();
        $original = $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash',
            'to_account' => 'bank',
            'amount' => '25.00',
            'transfer_date' => $today,
            'transfer_type' => 'cash_deposit_to_bank',
            'notes' => 'Initial note',
        ], bin2hex(random_bytes(16)));

        $key = bin2hex(random_bytes(16));
        $preview = $service->reverse($this->clinic, $this->actor, (int) $original['id'], ['key' => $key, 'reason' => 'Stale check']);
        $this->db->table('finance_liquidity_transfers')->where('id', $original['id'])->update(['notes' => 'Changed externally']);
        $this->expectConflict('SETTLEMENT_STALE', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $original['id'],
            ['key' => $key, 'reason' => 'Stale check'],
            $preview['current']
        ));

        // Impersonation and global mode denied.
        session()->set('is_impersonating', true);
        $this->expectConflict('TRANSFER_UNAUTHORIZED', 403, fn () => $service->reverse($this->clinic, $this->actor, (int) $original['id'], ['key' => bin2hex(random_bytes(16)), 'reason' => 'Blocked']));
        session()->set(['is_impersonating' => false, 'global_mode' => true]);
        $this->expectConflict('TRANSFER_UNAUTHORIZED', 403, fn () => $service->reverse($this->clinic, $this->actor, (int) $original['id'], ['key' => bin2hex(random_bytes(16)), 'reason' => 'Blocked']));
        $this->login();

        // Inactive subscription fails cleanly under lock (never PageNotFoundException).
        $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinic)->update(['end_at' => '2020-01-01 00:00:00']);
        $this->expectConflict('TRANSFER_SUBSCRIPTION_INACTIVE', 403, fn () => $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '5.00',
            'transfer_date' => $today, 'transfer_type' => 'internal_transfer',
        ], bin2hex(random_bytes(16))));
        $this->expectConflict('TRANSFER_SUBSCRIPTION_INACTIVE', 403, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $original['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Expired plan']
        ));
        $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinic)->update(['end_at' => null, 'status' => 'active']);

        // Suspended clinic fails closed under clinic lock.
        $this->db->table('clinics')->where('id', $this->clinic)->update(['status' => 'suspended']);
        $this->expectConflict('TRANSFER_UNAUTHORIZED', 403, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $original['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Suspended clinic']
        ));
        $this->db->table('clinics')->where('id', $this->clinic)->update(['status' => 'active']);

        // Revoked finance.edit permission denied.
        $editPerm = (int) $this->db->table('permissions')->where(['module' => 'finance', 'action' => 'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id' => $this->role, 'permission_id' => $editPerm])->delete();
        $this->expectConflict('TRANSFER_UNAUTHORIZED', 403, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $original['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Revoked edit']
        ));
        $this->db->table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $editPerm, 'granted' => 1]);

        // Future-dated original blocked ahead of transfer date.
        $futureDate = (new \DateTimeImmutable($today))->modify('+2 days')->format('Y-m-d');
        $future = $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '15.00',
            'transfer_date' => $futureDate, 'transfer_type' => 'internal_transfer',
        ], bin2hex(random_bytes(16)));
        $this->expectConflict('TRANSFER_FUTURE_DATE', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $future['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Too early']
        ));

        // Finance-linked transfer requires manual review.
        $invoice = $this->document('invoice', 50, ['patient_id' => $this->patient]);
        $this->db->table('finance_liquidity_transfers')->insert([
            'clinic_id' => $this->clinic, 'from_account' => 'safe_cash', 'to_account' => 'bank',
            'amount' => '12.00', 'transfer_date' => $today, 'transfer_type' => 'internal_transfer',
            'related_finance_id' => $invoice, 'created_by' => $this->actor,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $linkedId = (int) $this->db->insertID();
        $this->expectConflict('TRANSFER_FINANCE_LINKED', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            $linkedId,
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Linked row']
        ));

        // Cross-clinic transfer is concealed as not found.
        $this->db->table('finance_liquidity_transfers')->insert([
            'clinic_id' => $this->otherClinic, 'from_account' => 'safe_cash', 'to_account' => 'bank',
            'amount' => '12.00', 'transfer_date' => $today, 'transfer_type' => 'internal_transfer',
            'created_by' => $this->actor, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $otherId = (int) $this->db->insertID();
        $this->expectConflict('TRANSFER_NOT_FOUND', 404, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            $otherId,
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Wrong clinic']
        ));
    }

    public function testTransferTimezoneAndBookedUnitProvenance(): void
    {
        $service = new FinanceTransferService($this->db);
        $clinicToday = ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();

        // Same-second transfer created at the exact timestamp of settings.currency update uses recorded booked unit provenance.
        $created = $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash',
            'to_account' => 'bank',
            'amount' => '18.75',
            'transfer_date' => '',
            'transfer_type' => 'internal_transfer',
        ], bin2hex(random_bytes(16)));
        self::assertSame($clinicToday, $created['transfer_date']);
        $ftCreatedAt = (string) $this->db->table('finance_liquidity_transfers')->where('id', $created['id'])->get()->getRow('created_at');
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['setting_value' => 'ILS', 'created_at' => $ftCreatedAt, 'updated_at' => $ftCreatedAt]);
        $expr = (new FinanceBookedCurrency($this->db))->transfer($this->clinic, 'ft');
        $provenance = $this->db->table('finance_liquidity_transfers ft')
            ->select("{$expr} AS booked_currency", false)
            ->where(['ft.clinic_id' => $this->clinic, 'ft.id' => $created['id']])
            ->get(1)->getRow('booked_currency');
        self::assertSame('ILS', $provenance);

        $preview = $service->reverse($this->clinic, $this->actor, (int) $created['id'], [
            'key' => bin2hex(random_bytes(16)),
            'reason' => 'Same-second unit proof',
        ]);
        self::assertSame('ILS', $preview['currency']);
        self::assertSame($clinicToday, $preview['effective_date']);

        // Clinic timezone (not server UTC) controls default transfer_date and effective reversal date.
        $this->setting('timezone', 'Pacific/Kiritimati');
        $kiritimatiToday = (new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d');
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['setting_value' => 'ILS', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $tzTransfer = $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '7.50',
            'transfer_date' => '', 'transfer_type' => 'internal_transfer',
        ], bin2hex(random_bytes(16)));
        self::assertSame($kiritimatiToday, $tzTransfer['transfer_date']);
        $tzPreview = $service->reverse($this->clinic, $this->actor, (int) $tzTransfer['id'], [
            'key' => bin2hex(random_bytes(16)), 'reason' => 'Timezone check',
        ]);
        self::assertSame($kiritimatiToday, $tzPreview['effective_date']);
        $this->setting('timezone', 'Asia/Hebron');

        // Legacy transfer predating currency setting with no recorded booked_currency is rejected.
        $this->db->table('finance_liquidity_transfers')->insert([
            'clinic_id' => $this->clinic, 'from_account' => 'safe_cash', 'to_account' => 'bank',
            'amount' => '9.00', 'transfer_date' => '2025-01-01', 'transfer_type' => 'internal_transfer',
            'created_by' => $this->actor, 'created_at' => '2025-01-01 08:00:00', 'updated_at' => '2025-01-01 08:00:00',
        ]);
        $legacyId = (int) $this->db->insertID();
        $this->expectConflict('TRANSFER_CURRENCY_UNAVAILABLE', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            $legacyId,
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'No unit proof']
        ));

        // Mismatched current currency blocks reversing an ILS transfer.
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['setting_value' => 'USD', 'updated_at' => date('Y-m-d H:i:s', time() + 1)]);
        $this->expectConflict('TRANSFER_CURRENCY_UNAVAILABLE', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $created['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Unit mismatch']
        ));

        // Invalid/unknown currency setting blocks create and reverse cleanly.
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['setting_value' => 'ZZZ']);
        $this->expectConflict('TRANSFER_CURRENCY_UNAVAILABLE', 409, fn () => $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '5.00',
            'transfer_date' => $clinicToday, 'transfer_type' => 'internal_transfer',
        ], bin2hex(random_bytes(16))));
    }

    public function testTransferRollbackAndMigrationConstraints(): void
    {
        // Schema engines and unique idempotency index.
        foreach (['clinics', 'finances', 'activity_logs', 'finance_liquidity_transfers', 'finance_settlement_requests'] as $table) {
            $engine = $this->db->query(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
                [$this->db->prefixTable($table)]
            )->getRow('ENGINE');
            self::assertSame('INNODB', strtoupper((string) $engine), $table);
        }
        $unique = $this->db->query(
            'SELECT COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX',
            [$this->db->prefixTable('finance_settlement_requests'), 'uq_settlement_clinic_request']
        )->getResultArray();
        self::assertSame(['clinic_id', 'request_key'], array_column($unique, 'COLUMN_NAME'));
        self::assertSame([0, 0], array_map(static fn ($r) => (int) $r['NON_UNIQUE'], $unique));

        $service = new FinanceTransferService($this->db);
        $today = ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();
        $orig = $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '20.00',
            'transfer_date' => $today, 'transfer_type' => 'internal_transfer',
        ], bin2hex(random_bytes(16)));

        // Direct duplicate settlement key violates unique constraint.
        $this->db->table('finance_settlement_requests')->insert([
            'clinic_id' => $this->clinic, 'actor_id' => $this->actor,
            'operation' => FinanceTransferService::OP_REVERSE,
            'target_hash' => hash('sha256', 't'),
            'request_key' => FinanceTransferService::reverseKey($this->clinic, (int) $orig['id']),
            'input_hash' => hash('sha256', 'i'),
            'expected_revision' => hash('sha256', 'r'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $dupFailed = false;
        try {
            $inserted = $this->db->table('finance_settlement_requests')->insert([
                'clinic_id' => $this->clinic, 'actor_id' => $this->actor,
                'operation' => FinanceTransferService::OP_REVERSE,
                'target_hash' => hash('sha256', 't'),
                'request_key' => FinanceTransferService::reverseKey($this->clinic, (int) $orig['id']),
                'input_hash' => hash('sha256', 'i'),
                'expected_revision' => hash('sha256', 'r'),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $dupFailed = $inserted === false;
        } catch (\Throwable) {
            $dupFailed = true;
        }
        $this->db->resetTransStatus();
        self::assertTrue($dupFailed, 'Unique index must reject duplicate (clinic_id, request_key)');

        // Incomplete claim (completed_at IS NULL) fails closed without writing a compensating transfer.
        $this->expectConflict('TRANSFER_ALREADY_REVERSED', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $orig['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Incomplete claim']
        ));
        self::assertSame(1, $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults());

        // Deleting a compensating transfer's audit row still blocks reversing it and preserves reversalMap via durable compensatingKey.
        $orig2 = $service->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash', 'to_account' => 'bank', 'amount' => '11.00',
            'transfer_date' => $today, 'transfer_type' => 'internal_transfer',
        ], bin2hex(random_bytes(16)));
        $k2 = bin2hex(random_bytes(16));
        $pv2 = $service->reverse($this->clinic, $this->actor, (int) $orig2['id'], ['key' => $k2, 'reason' => 'Durable test']);
        $comp2 = $service->reverse($this->clinic, $this->actor, (int) $orig2['id'], ['key' => $k2, 'reason' => 'Durable test'], $pv2['current']);
        $this->db->table('activity_logs')->where([
            'clinic_id' => $this->clinic,
            'entity_type' => FinanceTransferService::ENTITY_TYPE,
            'action' => FinanceTransferService::OP_REVERSE,
            'entity_id' => (int) $comp2['id'],
        ])->delete();
        $this->expectConflict('TRANSFER_IS_REVERSAL', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $comp2['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Audit row removed']
        ));
        $this->expectConflict('TRANSFER_ALREADY_REVERSED', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            (int) $orig2['id'],
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Original audit row removed']
        ));
        $mapAfterDelete = $service->reversalMap($this->clinic, [['id' => (int) $orig2['id']], ['id' => (int) $comp2['id']]]);
        self::assertSame((int) $comp2['id'], $mapAfterDelete['reversed_by'][(int) $orig2['id']]['compensating_id']);
        self::assertSame((int) $orig2['id'], $mapAfterDelete['reverses'][(int) $comp2['id']]['original_id']);

        // Legacy compensating row identifiable only via indexed activity_logs entity_id is also blocked.
        $this->db->table('finance_liquidity_transfers')->insert([
            'clinic_id' => $this->clinic, 'from_account' => 'bank', 'to_account' => 'safe_cash',
            'amount' => '7.00', 'transfer_date' => $today, 'transfer_type' => 'internal_transfer',
            'created_by' => $this->actor, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $legacyCompId = (int) $this->db->insertID();
        $this->db->table('activity_logs')->insert([
            'clinic_id' => $this->clinic, 'user_id' => $this->actor,
            'action' => FinanceTransferService::OP_REVERSE,
            'entity_type' => FinanceTransferService::ENTITY_TYPE,
            'entity_id' => $legacyCompId,
            'description' => 'Synthetic legacy compensating row',
            'metadata' => json_encode(['original_transfer_id' => (int) $orig['id']]),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->expectConflict('TRANSFER_IS_REVERSAL', 409, fn () => $service->reverse(
            $this->clinic,
            $this->actor,
            $legacyCompId,
            ['key' => bin2hex(random_bytes(16)), 'reason' => 'Legacy compensation']
        ));
        self::assertSame(4, $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults());
        self::assertSame(0, $this->db->transDepth);
    }

    public function testTransferViewerEditorWithoutReportsSeesReversalButNotDrawer(): void
    {
        $reportsPerm = (int) $this->db->table('permissions')->where(['module' => 'finance', 'action' => 'reports'])->get()->getRow('id');
        self::assertGreaterThan(0, $reportsPerm);
        $this->db->table('role_permissions')->where(['role_id' => $this->role, 'permission_id' => $reportsPerm])->delete();

        try {
            $today = ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();
            $invoice = $this->document('invoice', 100, ['patient_id' => $this->patient]);
            $this->settle($invoice, $today, '100.00', 'cash', 'safe_cash');

            $created = (new FinanceTransferService($this->db))->create($this->clinic, $this->actor, [
                'expected_currency' => 'ILS',
                'from_account' => 'safe_cash',
                'to_account' => 'bank',
                'amount' => '30.00',
                'transfer_date' => $today,
                'transfer_type' => 'cash_deposit_to_bank',
                'notes' => 'Viewer editor check',
            ], bin2hex(random_bytes(16)));
            $tid = (int) $created['id'];

            $this->login();
            $page = $this->get('/finance/transfers');
            $page->assertOK();
            $body = (string) $page->getBody();

            // Reports-only cash drawer must stay hidden without finance:reports.
            self::assertStringNotContainsString(lang('FinanceTransfer.drawerSummary'), $body);
            self::assertStringNotContainsString(lang('FinanceTransfer.closingBalances', ['date' => $today]), $body);
            self::assertStringNotContainsString(lang('FinanceTransfer.drawerChangeToday', ['date' => $today]), $body);
            self::assertStringNotContainsString('70.00 ILS', $body);
            self::assertStringNotContainsString('100.00 ILS', $body);

            // Authorized viewer/editor must still see the valid booked-unit transfer and its reversal form.
            self::assertStringContainsString('30.00 ILS', $body);
            self::assertStringContainsString("finance/transfers/{$tid}/reverse", $body);
            self::assertStringContainsString(lang('FinanceTransfer.reviewReverse'), $body);

            // Preview redirect keeps the immutable delta confirmation visible while keeping drawer figures hidden.
            $key = bin2hex(random_bytes(16));
            $preview = $this->submitPreservingTempdata("/finance/transfers/{$tid}/reverse", [
                'key' => $key,
                'reason' => 'No reports access',
            ]);
            $preview->assertRedirect();
            self::assertStringContainsString('review_transfer=' . $key, $preview->getRedirectUrl());

            $reviewPage = $this->withSession($_SESSION)->withHeaders([])->get("/finance/transfers?review_transfer={$key}");
            $reviewPage->assertOK();
            $reviewBody = (string) $reviewPage->getBody();
            self::assertStringContainsString('-30.00 ILS', $reviewBody);
            self::assertStringContainsString('+30.00 ILS', $reviewBody);
            self::assertStringContainsString('name="confirm" value="1"', $reviewBody);
            self::assertStringNotContainsString(lang('FinanceTransfer.drawerSummary'), $reviewBody);
            self::assertStringNotContainsString('70.00 ILS', $reviewBody);
            self::assertStringNotContainsString('100.00 ILS', $reviewBody);
        } finally {
            $this->db->table('role_permissions')->insert([
                'role_id' => $this->role, 'permission_id' => $reportsPerm, 'granted' => 1,
            ]);
        }
    }

    public function testTransferReversePreviewSameKeyCannotOverwriteChangedRevision(): void
    {
        $today = ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();
        $created = (new FinanceTransferService($this->db))->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash',
            'to_account' => 'bank',
            'amount' => '22.50',
            'transfer_date' => $today,
            'transfer_type' => 'cash_deposit_to_bank',
            'notes' => 'Original note',
        ], bin2hex(random_bytes(16)));
        $tid = (int) $created['id'];
        $scope = 'transfer_review_' . \App\Libraries\StudioContext::marker() . '_';

        // 1. State change (notes updated) with same key, transfer ID, and reason must not overwrite preview revision.
        $key = bin2hex(random_bytes(16));
        $reason = 'Wrong transfer';
        $this->login();
        $first = $this->submitPreservingTempdata("/finance/transfers/{$tid}/reverse", ['key' => $key, 'reason' => $reason]);
        $first->assertRedirect();
        self::assertStringContainsString('review_transfer=' . $key, $first->getRedirectUrl());
        $firstReview = session()->getTempdata($scope . $key);
        self::assertIsArray($firstReview);
        $firstRevision = (string) ($firstReview['preview']['current'] ?? '');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $firstRevision);

        $this->db->table('finance_liquidity_transfers')->where(['clinic_id' => $this->clinic, 'id' => $tid])
            ->update(['notes' => 'Changed after preview']);

        $second = $this->submitPreservingTempdata("/finance/transfers/{$tid}/reverse", ['key' => $key, 'reason' => $reason]);
        $second->assertRedirect();
        self::assertStringNotContainsString('review_transfer=' . $key, $second->getRedirectUrl());
        self::assertSame($firstRevision, (string) (session()->getTempdata($scope . $key)['preview']['current'] ?? ''));

        $confirm = $this->submitPreservingTempdata("/finance/transfers/{$tid}/reverse", ['key' => $key, 'confirm' => '1']);
        $confirm->assertRedirect();
        self::assertSame(1, $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults());
        self::assertSame(0, $this->db->table('finance_settlement_requests')->where([
            'clinic_id' => $this->clinic,
            'operation' => FinanceTransferService::OP_REVERSE,
        ])->countAllResults());

        // 2. Effective date change across clinic timezone rollover with same key/transfer/reason must not overwrite preview revision.
        $pastDate = (new \DateTimeImmutable($today))->modify('-2 days')->format('Y-m-d');
        $pastTransfer = (new FinanceTransferService($this->db))->create($this->clinic, $this->actor, [
            'expected_currency' => 'ILS',
            'from_account' => 'safe_cash',
            'to_account' => 'bank',
            'amount' => '14.00',
            'transfer_date' => $pastDate,
            'transfer_type' => 'cash_deposit_to_bank',
            'notes' => 'Past transfer for timezone rollover',
        ], bin2hex(random_bytes(16)));
        $pastTid = (int) $pastTransfer['id'];
        $key2 = bin2hex(random_bytes(16));
        try {
            $this->setting('timezone', 'Pacific/Niue');
            $niueFirst = $this->submitPreservingTempdata("/finance/transfers/{$pastTid}/reverse", ['key' => $key2, 'reason' => $reason]);
            $niueFirst->assertRedirect();
            self::assertStringContainsString('review_transfer=' . $key2, $niueFirst->getRedirectUrl());
            $niueReview = session()->getTempdata($scope . $key2);
            self::assertIsArray($niueReview);
            $niueRevision = (string) ($niueReview['preview']['current'] ?? '');
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $niueRevision);
            $kiritimatiToday = (new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d');
            self::assertNotSame($kiritimatiToday, (string) ($niueReview['preview']['effective_date'] ?? ''));

            // Pacific/Kiritimati (UTC+14) and Pacific/Niue (UTC-11) are always on different calendar dates.
            $this->setting('timezone', 'Pacific/Kiritimati');
            $rolled = $this->submitPreservingTempdata("/finance/transfers/{$pastTid}/reverse", ['key' => $key2, 'reason' => $reason]);
            $rolled->assertRedirect();
            self::assertStringNotContainsString('review_transfer=' . $key2, $rolled->getRedirectUrl());
            self::assertSame($niueRevision, (string) (session()->getTempdata($scope . $key2)['preview']['current'] ?? ''));

            $confirm2 = $this->submitPreservingTempdata("/finance/transfers/{$pastTid}/reverse", ['key' => $key2, 'confirm' => '1']);
            $confirm2->assertRedirect();
            self::assertSame(2, $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults());
            self::assertSame(0, $this->db->table('finance_settlement_requests')->where([
                'clinic_id' => $this->clinic,
                'operation' => FinanceTransferService::OP_REVERSE,
            ])->countAllResults());
        } finally {
            $this->setting('timezone', 'Asia/Hebron');
        }
    }

    private function expectConflict(string $reason, int $status, callable $fn): void
    {
        try {
            $fn();
        } catch (FinanceSettlementConflict $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame($status, $e->httpStatus);
            self::assertSame(0, $this->db->transDepth, 'Failed transfer operation must leave no open transaction');
            return;
        }
        self::fail("Expected FinanceSettlementConflict({$reason}, {$status})");
    }

    private int $docSeq = 0;

    private function document(string $type, int $amount, array $fields): int
    {
        $seq = ++$this->docSeq;
        // finances.transaction_id is VARCHAR(20) UNIQUE (LegacyBaseSchema.php:140);
        // keep first call intact and fit subsequent discriminators strictly within 20 chars
        // while preserving PhaseBFixture's 12-hex suffix and clinic-scoped cleanup ownership.
        $txId = $seq === 1
            ? $type[0] . $this->prefix
            : $type[0] . $seq . '_' . substr($this->prefix, 7, 12);
        self::assertLessThanOrEqual(20, strlen($txId));
        self::assertTrue($this->db->table('finances')->insert($fields + [
            'clinic_id' => $this->clinic, 'created_by' => $this->actor, 'transaction_type' => $type,
            'transaction_id' => $txId, 'payment_status' => 'pending', 'payment_method' => 'cash',
            'currency' => 'ILS', 'exchange_rate' => 1, 'amount_original' => $amount, 'amount' => $amount,
            'total_amount' => $amount, 'balance_due' => $amount, 'amount_paid' => 0,
            'transaction_date' => '2026-10-30', 'created_at' => '2026-10-30 10:00:00',
        ]));
        return (int) $this->db->insertID();
    }

    private function submit(string $path, array $input): TestResponse
    {
        $this->login();
        return $this->submitPreservingTempdata($path, $input);
    }

    private function submitPreservingTempdata(string $path, array $input): TestResponse
    {
        $token = service('security')->getHash();
        $config = config('Security');
        return $this->withSession($_SESSION)->withHeaders([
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
        foreach (['movement'=>2, 'balances'=>3] as $group=>$count) {
            self::assertCount(1, $xpath->query("//h2[@id='summary-$group']/bdi[@dir='ltr']"));
            self::assertCount($count, $xpath->query("//dl[@aria-labelledby='summary-$group']/div/dt/a[@href]"));
        }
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
