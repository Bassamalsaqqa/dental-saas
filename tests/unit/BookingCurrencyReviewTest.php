<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\BookingCurrencyReview;
use PHPUnit\Framework\TestCase;

final class BookingCurrencyReviewTest extends TestCase
{
    private const HISTORY = ['clinic_id'=>7, 'from'=>'2026-09-01', 'through'=>'2026-09-19',
        'unit'=>'ILS', 'source'=>'synthetic-clinic-ledger'];
    private const RECEIPT = ['clinic_id'=>7, 'booking_day'=>'2026-09-19', 'amount'=>'800.00',
        'currency'=>'ILS', 'exchange_rate'=>'1.000000', 'related_units'=>[]];

    public function testPreviewIsRepeatableAndNeverCombinesUncertainOrForeignAmounts(): void
    {
        $ranges = [self::HISTORY, ['from'=>'2026-09-20','through'=>'2026-09-30','unit'=>'USD'] + self::HISTORY];
        $rows = [
            ['id'=>1], ['id'=>2,'booking_day'=>'2026-09-01','amount'=>'0.01'],
            ['id'=>3,'related_units'=>['USD']], ['id'=>4,'booking_day'=>'2026-10-01'],
            ['id'=>5,'booking_day'=>'2026-09-20','booked_currency'=>'USD'],
            ['id'=>6,'booking_day'=>'2026-09-20'], ['id'=>7,'related_units'=>[null]],
            ['id'=>8,'amount'=>'0.009'], ['id'=>9,'booked_currency'=>'UNKNOWN'],
            ['id'=>10,'booking_day'=>'2026-02-30'],
        ];
        $rows = array_map(static fn($row) => $row + self::RECEIPT, $rows);
        $report = BookingCurrencyReview::preview(7, $ranges, $rows);
        self::assertSame($report, BookingCurrencyReview::preview(7, $ranges, $rows));
        self::assertSame(['inferable'=>2,'contradictory'=>1,'unresolved'=>6,'verified'=>1], $report['counts']);
        self::assertSame(['inferable'=>['ILS'=>80001],'verified'=>['USD'=>80000]], $report['totals_cents']);
        self::assertSame(['synthetic-clinic-ledger'], $report['rows'][1]['sources']);
        self::assertNull($report['rows'][3]['unit']);
        self::assertSame('unresolved', BookingCurrencyReview::preview(7, [], [$rows[0]])['rows'][1]['status']);
        $overlap = [['unit'=>'USD'] + self::HISTORY, self::HISTORY];
        self::assertSame('contradictory', BookingCurrencyReview::preview(7, $overlap, [$rows[0]])['rows'][1]['status']);
    }

    public function testRejectsWrongClinicDuplicateRecordsAndBadEvidence(): void
    {
        $row = ['id'=>1] + self::RECEIPT;
        foreach ([[[], [$row,$row]], [[], [['clinic_id'=>8] + $row]],
            [[['clinic_id'=>8] + self::HISTORY], [$row]], [[['source'=>''] + self::HISTORY], [$row]]] as [$history,$rows]) {
            try {
                BookingCurrencyReview::preview(7, $history, $rows);
                self::fail('Unsafe review input was accepted');
            } catch (\InvalidArgumentException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }
}
