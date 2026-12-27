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
        'amount_original'=>'800.00', 'currency'=>'ILS', 'exchange_rate'=>'1.000000', 'related_units'=>[]];

    public function testPreviewIsRepeatableAndNeverCombinesUncertainOrForeignAmounts(): void
    {
        $ranges = [self::HISTORY, ['from'=>'2026-09-20','through'=>'2026-09-30','unit'=>'USD'] + self::HISTORY];
        $rows = [
            ['id'=>1], ['id'=>2,'booking_day'=>'2026-09-01','amount'=>'0.01','amount_original'=>'0.01'],
            ['id'=>3,'related_units'=>['USD']], ['id'=>4,'booking_day'=>'2026-10-01'],
            ['id'=>5,'booking_day'=>'2026-09-20','booked_currency'=>'USD','currency'=>'USD'],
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

    public function testIncompleteTenderBlocksItsWholeGroupWithoutHidingIndependentRows(): void
    {
        foreach (['currency','exchange_rate','amount_original'] as $missing) {
            $invalid = self::RECEIPT;
            unset($invalid[$missing]);
            $report = BookingCurrencyReview::preview(7, [self::HISTORY], [
                ['id'=>1,'finance_id'=>10] + self::RECEIPT,
                ['id'=>2,'finance_id'=>'10'] + $invalid,
                ['id'=>3,'finance_id'=>11,'currency'=>'USD','amount_original'=>'200.00','exchange_rate'=>'4.000000'] + self::RECEIPT,
                ['id'=>4,'finance_id'=>12,'exchange_rate'=>'2'] + self::RECEIPT,
            ]);
            self::assertSame([10=>'unresolved',12=>'unresolved'], $report['blocked_groups']);
            self::assertSame(['unresolved'=>3,'inferable'=>1], $report['counts']);
            self::assertSame(['inferable'=>['ILS'=>80000]], $report['totals_cents']);
        }
    }

    public function testGroupKeepsTypedIdsAndBlocksUnprovenSiblings(): void
    {
        $parent = ['id'=>1,'transaction_type'=>'invoice','created_at'=>'2026-09-18 10:00:00'] + self::RECEIPT;
        $receipt = ['id'=>1,'finance_id'=>1,'type'=>'payment','created_at'=>'2026-09-18 23:30:00'] + self::RECEIPT;
        $run = static fn(array $changes = [], array $settings = [], array $events = []) => BookingCurrencyReview::group(
            7, [self::HISTORY], new \DateTimeZone('UTC'), new \DateTimeZone('Asia/Hebron'),
            $parent, [$changes + $receipt], $settings, $events);
        $report = $run();
        self::assertSame($report, $run());
        self::assertSame(['2026-09-18','2026-09-19'], array_column($report['rows'], 'booking_day'));
        self::assertSame(['document.invoice'=>['inferable'=>['ILS'=>80000]], 'receipt.payment'=>['inferable'=>['ILS'=>80000]]],
            $report['totals_cents']);
        foreach ([['amount'=>'800.01'], ['created_at'=>'2026-09-19 23:30:00'], ['exchange_rate'=>'1.000001']] as $changes) {
            $blocked = $run($changes);
            self::assertSame(['unresolved'=>2], $blocked['counts']);
            self::assertSame([], $blocked['totals_cents']);
            self::assertSame('blocked_by_sibling', $blocked['rows'][0]['reason']);
        }
        $setting = ['clinic_id'=>7,'setting_key'=>'currency','setting_value'=>'ILS','created_at'=>'2026-09-01 00:00:00'];
        self::assertSame('verified', $run([], [$setting])['decision']);
        self::assertSame('inferable', $run([], [['updated_at'=>'2026-09-20 00:00:00'] + $setting])['decision']);
        foreach ([[$setting,$setting], [['updated_at'=>'0000-00-00 00:00:00'] + $setting],
            [['setting_value'=>'XYZ'] + $setting]] as $bad) {
            self::assertSame('unresolved', $run([], $bad)['decision']);
        }
        $audit = ['clinic_id'=>7,'entity_id'=>1,'entity_type'=>'finance','action'=>'currency_evidence'];
        foreach (['0', '[]', '{"booked_currency":"ILS","receipt_id":"01"}'] as $raw) {
            self::assertSame('unresolved', $run([], [], [['metadata'=>$raw] + $audit])['decision']);
        }
        self::assertSame('unresolved', $run([], [], [
            ['action'=>'payment','metadata'=>'{"booked_currency":"ILS"}'] + $audit,
        ])['decision']);
        foreach (['1.0','true','"01"','"1 "','9223372036854775808','"9223372036854775808"'] as $invalid) {
            $event = ['metadata'=>'{"booked_currency":"ILS","receipt_id":'.$invalid.'}'] + $audit;
            self::assertSame('unresolved', $run([], [$setting], [$event])['decision']);
        }
        $created = ['action'=>'create','metadata'=>'{"booked_currency":"ILS","receipt_id":1}'] + $audit;
        self::assertSame('unresolved', $run([], [$setting], [$created])['decision']);
        self::assertSame([0=>['ILS'],1=>['ILS']], \App\Services\FinanceBookedCurrency::bookingProof([$created], 'expense', [1=>$receipt]));
        self::assertSame('unresolved', $run([], [$setting], [['metadata'=>'{"booked_currency":null}'] + $audit])['decision']);
        $edit = ['action'=>'update','metadata'=>'{"booked_currency":null,"receipt_id":null}'] + $audit;
        self::assertSame('unresolved', $run([], [$setting], [$edit])['decision']);
        self::assertSame([], \App\Services\FinanceBookedCurrency::bookingProof([$edit], 'expense', []));
        foreach ([$edit['metadata'], '{}', '{"receipt_id":null}', '{', null] as $metadata) {
            self::assertNull(\App\Services\FinanceBookedCurrency::bookingProof([
                ['action'=>'UPDATE','metadata'=>$metadata],
            ], 'expense', []));
        }
        self::assertNull(\App\Services\FinanceBookedCurrency::bookingProof([[]], 'expense', []));
        foreach (['1x', true, 1.0, '01', '9999999999999999999999'] as $invalid) {
            try {
                $run(['finance_id'=>$invalid]);
                self::fail('Malformed parent accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
        $proof = $run([], [], [['metadata'=>'{"booked_currency":"ILS","receipt_id":1}'] + $audit]);
        self::assertSame(['attested_history','audit'], array_column($proof['rows'],'evidence'));
        self::assertSame('contradictory', $run([], [], [['metadata'=>'{"booked_currency":"EUR"}'] + $audit])['decision']);
        self::assertSame('unresolved', $run([], [], [['metadata'=>'{'] + $audit])['decision']);
    }

    public function testBookingEventsMustIdentifyTheActualSettlementType(): void
    {
        $base = ['clinic_id'=>7,'entity_id'=>1,'entity_type'=>'finance','metadata'=>'{"booked_currency":"ILS","receipt_id":1}'];
        $zone = new \DateTimeZone('UTC');
        $parent = ['id'=>1,'created_at'=>'2026-09-18 10:00:00'] + self::RECEIPT;
        $payment = ['finance_id'=>1] + $parent;
        foreach ([
            ['expense','create','payment'], ['expense','update','payment'], ['invoice','payment','payment'],
            ['payment','refund','refund'], ['payment','void','void'], ['invoice','write_off','adjustment'],
            ['invoice','currency_evidence','payment'], ['invoice','currency_evidence','refund'],
            ['invoice','currency_evidence','void'], ['invoice','currency_evidence','adjustment'],
        ] as [$document,$action,$type]) {
            $event = compact('action') + $base;
            $proof = \App\Services\FinanceBookedCurrency::bookingProof([$event,$event], $document, [1=>compact('type')]);
            self::assertSame(['ILS','ILS'], $proof[1]);
            self::assertSame($action === 'create', isset($proof[0]));
        }
        foreach ([
            ['invoice','update','payment'], ['expense','create','refund'], ['expense','update','refund'],
            ['invoice','refund','payment'], ['payment','void','refund'], ['invoice','payment','adjustment'],
            ['invoice','write_off','payment'],
        ] as [$document,$action,$type]) {
            $report = BookingCurrencyReview::group(7, [self::HISTORY], $zone, $zone,
                ['transaction_type'=>$document] + $parent, [compact('type') + $payment], [], [compact('action') + $base]);
            self::assertSame(['unresolved'=>2], $report['counts'], "$document $action $type");
            self::assertSame([], $report['totals_cents']);
        }
    }

    public function testAuditAndDatedSiblingConflictExcludesTheEntireGroup(): void
    {
        $zone = new \DateTimeZone('UTC');
        $parent = ['id'=>1,'transaction_type'=>'invoice','created_at'=>'2026-09-18 10:00:00',
            'currency'=>'USD','amount_original'=>'200.00','exchange_rate'=>'4.000000'] + self::RECEIPT;
        $payment = ['finance_id'=>1,'type'=>'payment'] + $parent;
        $event = ['clinic_id'=>7,'entity_id'=>1,'entity_type'=>'finance','action'=>'currency_evidence'];
        $setting = ['clinic_id'=>7,'setting_key'=>'currency','setting_value'=>'ILS','created_at'=>'2026-09-19 00:00:00'];
        $run = static fn(array $extra, ?array $settings = null) => BookingCurrencyReview::group(7, [], $zone, $zone, $parent,
            [$payment, ['id'=>2,'created_at'=>'2026-09-20 10:00:00'] + $payment], $settings ?? [$setting], [
                ['metadata'=>'{"booked_currency":"EUR"}'] + $event,
                ['metadata'=>'{"booked_currency":"EUR","receipt_id":1}'] + $event, ...$extra]);
        foreach ([[], [['metadata'=>'{"booked_currency":"ILS","receipt_id":2}'] + $event]] as $extra) {
            $report = $run($extra);
            self::assertSame(['contradictory'=>3], $report['counts']);
            self::assertSame([], $report['totals_cents']);
        }
        foreach ([[], [$setting,$setting], [['setting_value'=>'XYZ'] + $setting]] as $settings) {
            $report = $run([], $settings);
            self::assertSame('unresolved', $report['decision']);
            self::assertSame(['EUR','EUR',null], array_column($report['rows'], 'unit'));
            self::assertSame(['document.invoice'=>['verified'=>['EUR'=>80000]],
                'receipt.payment'=>['verified'=>['EUR'=>80000]]], $report['totals_cents']);
        }
        $recorded = $run([['metadata'=>'{"booked_currency":"EUR","receipt_id":2}'] + $event]);
        self::assertSame(['verified'=>3], $recorded['counts']);
        self::assertSame('foreign', $recorded['decision']);
    }

    public function testConflictingVerifiedSiblingsAndAmbiguousLocalTimeAreExcluded(): void
    {
        $report = BookingCurrencyReview::preview(7, [], [
            ['id'=>'1','finance_id'=>'2','booked_currency'=>'ILS'] + self::RECEIPT,
            ['id'=>2,'finance_id'=>2,'booked_currency'=>'USD','currency'=>'USD'] + self::RECEIPT,
        ]);
        self::assertSame(['contradictory'=>2], $report['counts']);
        self::assertSame([], $report['totals_cents']);
        $zone = new \DateTimeZone('America/New_York');
        $report = BookingCurrencyReview::group(7, [['through'=>'2026-11-01'] + self::HISTORY], $zone, $zone,
            ['id'=>1,'transaction_type'=>'invoice','created_at'=>'2026-11-01 01:30:00'] + self::RECEIPT, [], [], []);
        self::assertSame('unresolved', $report['decision']);
    }

    public function testConversionUsesExactStoredRateAndHalfCentBoundary(): void
    {
        foreach (['1.004999'=>'1.00','1.005000'=>'1.01','1.005001'=>'1.01'] as $rate=>$expected) {
            $row = ['id'=>1,'currency'=>'USD','amount_original'=>'1.00','exchange_rate'=>$rate,'amount'=>$expected] + self::RECEIPT;
            self::assertSame(['inferable'=>1], BookingCurrencyReview::preview(7,[self::HISTORY],[$row])['counts']);
            $row['amount'] = '1.02';
            self::assertSame(['unresolved'=>1], BookingCurrencyReview::preview(7,[self::HISTORY],[$row])['counts']);
        }
        $foreign = ['id'=>1,'booked_currency'=>'USD','currency'=>'USD'] + self::RECEIPT;
        self::assertSame([1=>'foreign'], BookingCurrencyReview::preview(7,[],[$foreign])['blocked_groups']);
    }

    public function testRejectsWrongClinicDuplicateRecordsAndBadEvidence(): void
    {
        $row = ['id'=>1] + self::RECEIPT;
        foreach ([[[], [$row,['id'=>2,'finance_id'=>1] + self::RECEIPT]], [[['source'=>"\xff"] + self::HISTORY], [$row]],
            [[], [$row,$row]], [[], [['clinic_id'=>8] + $row]],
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
