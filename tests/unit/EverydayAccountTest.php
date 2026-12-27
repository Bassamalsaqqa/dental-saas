<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ImpersonationVisit;
use App\Libraries\StudioContext;
use App\Services\FinanceDocumentSummary;
use App\Services\FinanceWebMoney;
use App\Services\ProviderEarnings;
use CodeIgniter\Test\CIUnitTestCase;

final class EverydayAccountTest extends CIUnitTestCase
{
    public function testOnePercentageRequiresConsistentCompletionEvidence(): void
    {
        $completed = ['completed_by_provider'=>5, 'completion_basis'=>'completed'];
        $collected = ['completion_basis'=>'collected'] + $completed;
        self::assertSame('collected', ProviderEarnings::percentageBasis(5, 'collected', []));
        self::assertSame('completed', ProviderEarnings::percentageBasis(5, 'collected', [$completed,$completed]));
        self::assertSame('collected', ProviderEarnings::percentageBasis(5, 'completed', [$collected]));
        foreach ([[], [[]], [$completed, []], [$completed,$collected], [['completed_by_provider'=>6] + $completed]] as $charges) {
            try {
                ProviderEarnings::percentageBasis(5, 'completed', $charges);
                self::fail('Missing or mixed evidence must not earn a percentage.');
            } catch (\DomainException $error) {
                self::assertSame(lang('Finance.reviewCommissionWork'), $error->getMessage());
            }
        }
        $position = ['corrected_charge_cents'=>100000, 'cash_net_cents'=>40000,
            'incoming_allocations_cents'=>0, 'outgoing_allocations_cents'=>0];
        $paid = ['split_value'=>'30', 'provider_paid_amount'=>'300.00', 'status'=>'paid'];
        self::assertSame([], ProviderEarnings::projection($paid, $position));
        $paid['earning_basis'] = 'collected';
        self::assertSame('120.00', ProviderEarnings::projection($paid, $position)['revised_share']);
        $paid['earning_basis'] = 'completed';
        self::assertSame('300.00', ProviderEarnings::projection($paid, $position)['revised_share']);
        $position['corrected_charge_cents'] = 80000;
        self::assertSame(['revised_share'=>'240.00','overpayment'=>'60.00'], ProviderEarnings::projection($paid, $position));
        self::assertSame('300.00', $paid['provider_paid_amount']);
    }

    public function testOnlyProvenInvoiceVoidsMoveToHistory(): void
    {
        $actions = new \App\Services\PatientLedgerActions(false, false, false, false);
        $invoice = ['id'=>1, 'transaction_type'=>'invoice', 'booked_currency'=>'ILS'];
        $original = ['id'=>2, 'finance_id'=>1, 'type'=>'payment', 'amount'=>'100.00', 'booked_unit'=>'ILS'];
        $void = ['id'=>3, 'type'=>'void', 'related_payment_id'=>2] + $original;
        $rows = static fn(array $entries) => $actions->rows([$invoice], $entries,
            ['invoices'=>[1=>['due'=>10000]]], [], [], [], []);
        [$visible, $history] = $rows([$original, $void]);
        self::assertSame(['finance-1'], array_column($visible, 'row_id'));
        self::assertSame(['settlement-2'], array_column($history, 'row_id'));
        self::assertSame(lang('Finance.receiptVoided'), $history[0]['status_label']);
        [, $pair] = $rows([$original, $void, ['id'=>4] + $original, ['id'=>5, 'related_payment_id'=>4] + $void]);
        self::assertEqualsCanonicalizing([2,4], array_column($pair, 'payment_id'));
        foreach ([
            [$original, ['amount'=>'100.001'] + $void],
            [$original, ['amount'=>'75.00'] + $void, ['id'=>4, 'type'=>'refund', 'amount'=>'25.00'] + $void],
            [$original, ['booked_unit'=>null] + $void],
            [$original, ['related_payment_id'=>null] + $void],
        ] as $entries) {
            [$visible, $history] = $rows($entries);
            self::assertCount(count($entries) + 1, $visible);
            self::assertSame([], $history);
        }
    }

    public function testDirectVoidRequiresAnExactMatchingChild(): void
    {
        $actions = new \App\Services\PatientLedgerActions(false, false, false, false);
        $receipt = ['id'=>7, 'transaction_type'=>'payment', 'booked_currency'=>'ILS', 'total_amount'=>'50.00',
            'standalone_receipt'=>['currency'=>'ILS','void_base'=>'50.00','net_base'=>'0.00']];
        foreach (['50.00'=>1, '49.99'=>0, '50.000000000000001'=>0, '5e1'=>0] as $amount=>$count) {
            [$visible, $history] = $actions->rows([$receipt], [['id'=>8, 'finance_id'=>7, 'type'=>'void',
                'amount'=>$amount, 'booked_unit'=>'ILS']], [], [], [], [], []);
            self::assertCount($count, $history);
            if (!$count) self::assertSame('unknown', array_column($visible, 'receipt_status', 'row_id')['finance-7']['key']);
        }
    }

    public function testDeleteRequiresProvenFunds(): void
    {
        $today = '2026-12-27';
        $actions = new \App\Services\PatientLedgerActions(true, true, false, false, 7, $today);
        $ops = static fn(?int $free, array $receipt = [], array $changes = [], array $targets = [2=>true]) => $actions->document(
            $changes + ['transaction_type'=>'payment', 'standalone_receipt'=>$receipt + ['allocated_invoices'=>[1]], 'created_by'=>7,
                'paid_date'=>$today, 'transaction_date'=>$today], 'paid', null, null, $free, $targets
        )['operations'];
        foreach (['move', 'release'] as $operation) {
            self::assertContains($operation, $ops(0, ['allocated_base'=>'10.00']));
            self::assertContains($operation, $ops(1000, ['allocated_base'=>'5.00']));
            self::assertNotContains($operation, $ops(1000, ['allocated_base'=>'0.00']));
            self::assertNotContains($operation, $ops(1000));
        }
        foreach ([[], [1=>true]] as $targets) {
            $operations = $ops(0, ['allocated_base'=>'10.00'], [], $targets);
            self::assertNotContains('move', $operations);
            self::assertContains('release', $operations);
        }
        self::assertContains('move', $ops(0, ['allocated_base'=>'10.00','allocated_invoices'=>[1,2]], [], [1=>true]));
        self::assertNotContains('replace', $ops(1000));
        foreach (['created_by'=>8, 'paid_date'=>'2026-12-26', 'transaction_date'=>'2026-12-26'] as $field=>$value) {
            self::assertNotContains('void', $ops(1000, [], [$field=>$value]));
            self::assertContains('refund', $ops(1000, [], [$field=>$value]));
        }
        self::assertNotContains('void', $ops(null));
        self::assertNotContains('void', $ops(null, ['allocated_base'=>'10.00']));
        self::assertContains('void', $ops(1000));
        self::assertContains('void', $ops(0, ['allocated_base'=>'10.00']));
    }

    public function testInvoiceDiscountRoundsOnceAndCannotCompound(): void
    {
        self::assertSame('200.00', FinanceWebMoney::invoiceDiscount(1000, '20', 'percent', []));
        self::assertSame('0.01', FinanceWebMoney::invoiceDiscount(0.05, '10', 'percent', []));
        self::assertSame('9999999999.99', FinanceWebMoney::invoiceDiscount(9999999999.99, '100', 'percent', []));
        self::assertSame('0.50', FinanceWebMoney::invoiceDiscount(100, '.5', 'percent', []));
        self::assertSame('9.75', FinanceWebMoney::invoiceDiscount(100, '9.75', null, []));
        $reduced = [['discount_amount'=>'0.01']];
        self::assertSame('0', FinanceWebMoney::invoiceDiscount(50, '', 'amount', $reduced));
        foreach ([['100.01','percent',[]], ['-1','amount',[]], ['1.001','percent',[]], ['1','unknown',[]],
            ['5','amount',$reduced], ['1','percent',$reduced]] as [$value, $mode, $rows]) {
            try {
                FinanceWebMoney::invoiceDiscount(100, $value, $mode, $rows);
                self::fail('Invalid or duplicate discount accepted');
            } catch (\DomainException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testOperatorAndClinicAreBoundToTheVisit(): void
    {
        $visit = ImpersonationVisit::create(8, 4);
        session()->set(['active_clinic_id'=>4, 'user_id'=>8, 'global_mode'=>false,
            'impersonated_clinic_id'=>4, 'is_impersonating'=>true, 'impersonation_visit'=>$visit]);
        self::assertTrue(ImpersonationVisit::allowsClinicWork(true));
        self::assertFalse(ImpersonationVisit::allowsClinicWork(false));
        $marker = StudioContext::marker();
        session()->set('impersonation_visit', ImpersonationVisit::create(8, 4));
        self::assertNotSame($marker, StudioContext::marker());
        foreach (['user_id'=>7, 'active_clinic_id'=>5, 'global_mode'=>true, 'impersonated_clinic_id'=>5,
            'impersonation_visit'=>null, 'is_impersonating'=>false] as $key=>$value) {
            $before = session($key);
            session()->set($key, $value);
            self::assertFalse(ImpersonationVisit::allowsClinicWork(true), $key);
            session()->set($key, $before);
        }
        session()->set(['is_impersonating'=>false, 'impersonated_clinic_id'=>null, 'impersonation_visit'=>null]);
        self::assertTrue(ImpersonationVisit::allowsClinicWork(false));
    }

    public function testReplacementAtAndAboveTheRemainingCapacity(): void
    {
        $position = \App\Services\InvoiceCorrectionPosition::calculate(50000, 0, 25000, 0);
        $review = static fn(int $amount) => \App\Services\InvoicePaymentCorrection::balances($position, 20000, $amount, unit:'ILS');
        self::assertSame('0.00', $review(45000)['due_after']);
        try {
            $review(45001);
            self::fail('Excess accepted');
        } catch (\App\Services\FinanceSettlementConflict $error) {
            self::assertSame('RECEIPT_DUE_EXCEEDED', $error->reason);
            self::assertSame('450.00 ILS', $error->replacementMaximum);
        }
        foreach ([[30000, '400.00'], [30001, '399.99'], [51000, '200.00']] as [$cash, $limit]) {
            $position = \App\Services\InvoiceCorrectionPosition::calculate(50000, 0, $cash, 0);
            try {
                \App\Services\InvoicePaymentCorrection::balances($position, 20000, 45001, unit:'USD');
                self::fail('Excess accepted');
            } catch (\App\Services\FinanceSettlementConflict $error) {
                self::assertSame($limit.' USD', $error->replacementMaximum);
            }
        }
        try {
            $position = \App\Services\InvoiceCorrectionPosition::calculate(50000, 0, 20000, 50001);
            \App\Services\InvoicePaymentCorrection::balances($position, 20000, 20001, unit:'ILS');
            self::fail('Adjustment surplus accepted');
        } catch (\App\Services\FinanceSettlementConflict $error) {
            self::assertSame('RECEIPT_NONCASH_SURPLUS', $error->reason);
            self::assertNull($error->replacementMaximum);
        }
    }

    public function testExcessReplacementReportsTheLimitBeforeProjectionOverflow(): void
    {
        $max = \App\Services\InvoiceCorrectionMoney::MAX_CENTS;
        foreach ([[50000, 25000, 0, 45000], [$max, 25000, 10000, $max - 5000]] as [$gross, $cash, $outgoing, $limit]) {
            $position = \App\Services\InvoiceCorrectionPosition::calculate($gross, 0, $cash, 0, $outgoing);
            $review = static fn(int $amount) => \App\Services\InvoicePaymentCorrection::balances($position, 20000, $amount, unit:'ILS');
            self::assertSame('0.00', $review($limit)['credit_after']);
            try {
                $review($max);
                self::fail('Excess accepted');
            } catch (\App\Services\FinanceSettlementConflict $error) {
                self::assertSame('RECEIPT_DUE_EXCEEDED', $error->reason);
                self::assertSame(\App\Services\InvoiceCorrectionMoney::decimal($limit).' ILS', $error->replacementMaximum);
            }
        }
    }

    public function testReversalsUsePostedCashLessOutgoingCredit(): void
    {
        $entries = [['id'=>5, 'type'=>'payment', 'amount'=>'100.00', 'payment_date'=>'2026-12-26'],
            ['id'=>6, 'type'=>'adjustment', 'amount'=>'50.00']];
        $position = ['payment_count'=>2, 'cash'=>'100.00', 'outgoing'=>'20.01', 'history_unknown'=>0];
        $available = static fn($row) => \App\Services\FinanceObligationReadService::reversiblePayments($row, $entries);
        self::assertSame('79.99', $available($position)[5]['amount']);
        foreach (['history_unknown'=>1, 'payment_count'=>1, 'cash'=>null, 'outgoing'=>'100.00'] as $key=>$value) {
            self::assertSame([], $available([$key=>$value] + $position));
        }
    }

    public function testClassifiedAndSameDayCreditsUseOneLookup(): void
    {
        $today = '2026-12-26';
        $rows = $events = [];
        foreach ([1,2,3,4,5,6] as $id) {
            $date = in_array($id, [1,4], true) ? $today : '2026-09-19';
            $rows[$id] = ['id'=>$id, 'clinic_id'=>7, 'patient_id'=>9, 'transaction_type'=>'payment',
                'paid_date'=>$date, 'transaction_date'=>$date, 'total_amount'=>'100.00'];
        }
        foreach ([2=>'patient_advance', 3=>'separate_income', 4=>'patient_advance'] as $id=>$kind) {
            $events[] = ['entity_id'=>$id, 'metadata'=>json_encode(['classification'=>$kind,
                'receipt_terms_hash'=>\App\Services\ReceiptAllocation::classificationTermsHash($rows[$id])])];
        }
        $rows[7] = ['id'=>7, 'total_amount'=>'0.001'] + $rows[1];
        $rows[4]['patient_id'] = 10;
        $events[] = ['entity_id'=>5, 'metadata'=>'{'];
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $latest = $this->createMock(\CodeIgniter\Database\BaseBuilder::class);
        $query = $this->createMock(\CodeIgniter\Database\BaseBuilder::class);
        $db->expects(self::once())->method('table')->with('activity_logs')->willReturn($latest);
        $latest->expects(self::once())->method('where')->with(['clinic_id'=>7,'entity_type'=>'finance','action'=>'receipt_classify'])->willReturnSelf();
        $latest->expects(self::once())->method('whereIn')->with('entity_id', array_keys($rows))->willReturnSelf();
        $latest->method('select')->willReturnSelf();
        $latest->method('groupBy')->willReturnSelf();
        $db->expects(self::once())->method('newQuery')->willReturn($query);
        $query->method('fromSubquery')->with($latest, 'latest')->willReturnSelf();
        $query->method('select')->willReturnSelf();
        $query->method('join')->willReturnSelf();
        $result = $this->createMock(\CodeIgniter\Database\BaseResult::class);
        $query->expects(self::once())->method('get')->willReturn($result);
        $result->method('getResultArray')->willReturn($events);
        $service = new \App\Services\ReceiptAllocation($db);
        self::assertSame([1=>10000,2=>10000,3=>0], $service->patientCredits(7, $rows, $today, []));
    }

    public function testRestrictedZeroDoesNotProveReceiptIntegrity(): void
    {
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->expects(self::never())->method('table');
        $service = new \App\Services\ReceiptAllocation($db);
        $row = ['id'=>1, 'clinic_id'=>7, 'transaction_type'=>'payment', 'standalone_receipt'=>['available_base'=>'0.00']];
        $bad = ['standalone_receipt'=>['available_base'=>'-1.00']] + $row;
        self::assertSame([], $service->patientCredits(7, [$bad], '2026-12-26', []));
        foreach (['ambiguous_legacy_refund','ledger_mismatch','currency_unverified'] as $reason) {
            self::assertSame([], $service->patientCredits(7, [$row], '2026-12-26', [1=>$reason]));
        }
        foreach (['already_voided','restricted_no_refund'] as $reason) {
            self::assertSame([1=>0], $service->patientCredits(7, [$row], '2026-12-26', [1=>$reason]));
        }
        self::assertSame([], $service->patientCredits(8, [$row], '2026-12-26', []));
    }

    public function testMistakenReceiptIsReversedOnceWithoutReturningCash(): void
    {
        $rows = [['id'=>4,'transaction_type'=>'invoice','total_amount'=>'8600.00','booked_currency'=>'ILS']];
        foreach (['800.00','500.00','390.00'] as $i=>$amount) {
            $rows[] = ['id'=>$i+1,'transaction_type'=>'payment','total_amount'=>$amount,'booked_currency'=>'ILS',
                'standalone_receipt'=>['void_base'=>$i === 1 ? '500.00' : '0.00','refund_base'=>'0.00']];
        }
        $positions = [4=>['id'=>4,'currency'=>'ILS','remaining'=>'7410.00','history_unknown'=>0,'payment_count'=>0]];
        $void = ['finance_id'=>2,'transaction_type'=>'payment','type'=>'void','amount'=>'500.00','booked_unit'=>'ILS'];
        $read = static fn($docs, $events) => FinanceDocumentSummary::patientAccount(
            $docs, $events, $positions, 'ILS', '2026-12-26', [1=>0,2=>0,3=>0]
        );
        $account = $read($rows, [$void]);
        self::assertSame(741000, $account['net_cents']);
        self::assertSame('1,190.00 ILS', $account['amounts']['Finance.netCashReceived']);
        self::assertNull($read($rows, [])['net_cents']);
        self::assertNull($read($rows, [$void,$void])['net_cents']);
        $rows[2]['standalone_receipt']['void_base'] = '499.99';
        self::assertNull($read($rows, [$void])['net_cents']);
    }

    public function testInvoiceCreditAndRefundUnits(): void
    {
        $invoice = ['id'=>4,'transaction_type'=>'invoice','total_amount'=>'1000.00','booked_currency'=>'ILS'];
        $positions = [4=>['id'=>4,'currency'=>'ILS','remaining'=>'0.00','patient_credit'=>'200.00','payment_count'=>0,'history_unknown'=>0]];
        $summary = static fn($rows) => FinanceDocumentSummary::patientAccount($rows, [], $positions, 'ILS', '2026-12-26');
        self::assertSame(-20000, $summary([$invoice])['net_cents']);
        $unpaid = ['remaining'=>'800.00', 'corrected_charge'=>'800.00', 'credits'=>'200.00', 'patient_credit'=>'0.00'] + $positions[4];
        $account = FinanceDocumentSummary::patientAccount([$invoice], [], [4=>$unpaid], 'ILS', '2026-12-26');
        self::assertSame('pending', $account['invoices'][4]['status']);
        self::assertSame('800.00 ILS', $account['amounts']['UI.patientTotalBilled']);
        foreach ([null, 'USD'] as $unit) {
            $refund = ['id'=>5,'transaction_type'=>'refund','total_amount'=>'20.00','booked_currency'=>$unit];
            self::assertNull($summary([$invoice, $refund])['net_cents']);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['8600.00', [80000,50000,39000], 691000])]
    #[\PHPUnit\Framework\Attributes\TestWith(['6910.00', [0,0,0], 691000])]
    #[\PHPUnit\Framework\Attributes\TestWith(['7410.00', [0,50000,0], 691000])]
    #[\PHPUnit\Framework\Attributes\TestWith(['7410.00', [0,0,0], 741000])]
    #[\PHPUnit\Framework\Attributes\TestWith(['0.00', [0,50000,0], -50000])]
    public function testOnlyFreeMoneyOffsetsOutstandingInvoices(string $due, array $available, int $net): void
    {
        $rows = [['id'=>4, 'transaction_type'=>'invoice','total_amount'=>'8600.00','booked_currency'=>'ILS']];
        foreach (['800.00','500.00','390.00'] as $i=>$amount) {
            $rows[] = ['id'=>$i+1,'transaction_type'=>'payment','total_amount'=>$amount,'booked_currency'=>'ILS'];
        }
        $positions = [4=>['id'=>4,'currency'=>'ILS','remaining'=>$due,'history_unknown'=>0,'payment_count'=>0]];
        $summary = static fn($docs, $credits) => FinanceDocumentSummary::patientAccount(
            $docs, [], $positions, 'ILS', '2026-12-26', $credits
        );
        $credits = array_combine([1,2,3], $available);
        $account = $summary($rows, $credits);
        self::assertSame($net, $account['net_cents']);
        self::assertSame(array_sum($available), $account['available_cents']);
        self::assertNull($summary($rows, [])['net_cents']);
        $rows[1]['booked_currency'] = 'USD';
        self::assertNull($summary($rows, $credits)['net_cents']);
        $rows[1]['booked_currency'] = null;
        self::assertNull($summary($rows, $credits)['net_cents']);
        $rows[1]['booked_currency'] = 'ILS';
        $rows[0]['booked_currency'] = null;
        $partial = $summary($rows, $credits);
        self::assertNull($partial['net_cents']);
        self::assertSame('1,690.00 ILS', $partial['amounts']['Finance.moneyReceived']);
    }
}
