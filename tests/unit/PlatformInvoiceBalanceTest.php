<?php

namespace Tests\Unit;

use App\Services\PlatformInvoiceOverview as Overview;
use PHPUnit\Framework\TestCase;

final class PlatformInvoiceBalanceTest extends TestCase
{
    private const INVOICE = [
        'id'=>58, 'clinic_id'=>7, 'status'=>'sent', 'currency'=>'ILS', 'total_amount'=>'100.00',
        'invoice_number'=>'SAAS-2026-0042', 'issue_date'=>'2026-11-18', 'due_date'=>'2026-12-18',
        'paid_at'=>null, 'updated_at'=>'2026-12-19 12:01:00',
    ];
    private const SIXTY = ['id'=>102, 'invoice_id'=>58, 'status'=>'completed', 'amount'=>'60.00'];
    private const FORTY = ['id'=>104, 'invoice_id'=>58, 'status'=>'completed', 'amount'=>'40.00'];

    public function testPartialThenFinalPaymentKeepsOverdueContextAndHistory(): void
    {
        $open = ['status'=>'overdue'] + self::INVOICE;
        $one = Overview::position($open, [self::SIXTY]);
        self::assertSame([6000,4000,true,true], [$one['paid'], $one['due'], $one['partial'], $one['payable']]);
        $closed = ['status'=>'paid', 'paid_at'=>'2026-12-20 16:00:00'] + self::INVOICE;
        $two = Overview::position($closed, [self::FORTY,self::SIXTY]);
        self::assertSame([10000,0,false,false], [$two['paid'], $two['due'], $two['partial'], $two['payable']]);
        self::assertSame('100.00', Overview::amount($two['paid']));
        self::assertSame(4000, Overview::position($open, [['status'=>'failed'] + self::FORTY, self::SIXTY])['due']);
    }

    public function testCurrentAndHistoricalDisagreementsDoNotInviteAnotherPayment(): void
    {
        foreach ([
            [['status'=>'paid'], [self::SIXTY]],
            [['status'=>'cancelled'], []],
            [['status'=>'void'], []],
            [['currency'=>''], [self::SIXTY]],
            [[], [['amount'=>'100.01'] + self::SIXTY]],
            [[], [['status'=>'pending'] + self::SIXTY]],
            [[], [['status'=>'refunded'] + self::SIXTY]],
            [[], [['amount'=>'0.00'] + self::SIXTY]],
            [[], [['amount'=>'-1.00'] + self::SIXTY]],
            [['paid_at'=>'2026-12-08'], [self::SIXTY]],
        ] as [$facts,$payments]) {
            $position = Overview::position($facts + self::INVOICE, $payments);
            self::assertFalse($position['payable']);
            self::assertNull($position['due']);
        }
    }

    public function testTheDisplayedBalanceMatchesTheGroupedReadModel(): void
    {
        $grouped = ['payment_count'=>1, 'payment_total'=>'60.00', 'payment_issues'=>0] + self::INVOICE;
        self::assertSame(Overview::position(self::INVOICE, [self::SIXTY]), Overview::position($grouped));
        [$list, $stats] = Overview::summarize([
            $grouped, ['currency'=>'USD', 'payment_total'=>'22.50'] + $grouped,
            ['currency'=>null] + $grouped, ['status'=>'void'] + $grouped,
        ], '2026-12');
        self::assertSame(['ILS'=>4000, 'USD'=>7750], $stats['remaining']);
        self::assertSame(4000, $list[0]['position']['due']);
        self::assertSame(1, $stats['unknown_currency']);
        self::assertSame(1, $stats['review']);
    }

    public function testHistoricalQuantitiesKeepTheirLineAmounts(): void
    {
        self::assertSame(5000, Overview::lineAmount(0.5, 10000));
        self::assertSame(1234, Overview::lineAmount('1.00', 1234));
        self::assertSame(2222, Overview::lineAmount('1.8008', 1234));
        self::assertSame(1, Overview::lineAmount('0.50', 1));
        self::assertSame(3, Overview::lineAmount('2.999999999999999', 1));
        self::assertNull(Overview::lineAmount('3 test', 1));
        self::assertNull(Overview::lineAmount('999999999999999', 99999999999999));
    }

    public function testFullDecimalRangeAndSameSecondChanges(): void
    {
        self::assertSame(99999999999999, Overview::cents('999999999999.99'));
        self::assertSame('999,999,999,999.99', Overview::amount(99999999999999));
        foreach (['1.001','1.000', '1e2', '1000000000000.00', '1,001', null, []] as $bad) {
            self::assertNull(Overview::cents($bad));
        }
        $revision = Overview::revision(self::INVOICE, [], 5);
        foreach (['clinic_id'=>8, 'status'=>'overdue', 'total_amount'=>'99.00', 'currency'=>'EUR'] as $key=>$value) {
            self::assertNotSame($revision, Overview::revision([$key=>$value] + self::INVOICE, [], 5));
        }
        self::assertNotSame($revision, Overview::revision(self::INVOICE, [], 6));
        self::assertNotSame($revision, Overview::revision(self::INVOICE, [self::SIXTY], 5));
    }
}
