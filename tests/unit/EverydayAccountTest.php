<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ImpersonationVisit;
use App\Libraries\StudioContext;
use App\Services\FinanceDocumentSummary;
use CodeIgniter\Test\CIUnitTestCase;

final class EverydayAccountTest extends CIUnitTestCase
{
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
