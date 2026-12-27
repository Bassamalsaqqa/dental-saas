<?php

namespace Tests\Unit;

use App\Models\ClinicalChargeLineModel;
use App\Services\AppointmentCheckoutCompletionService;
use App\Services\AppointmentCheckoutService;
use App\Services\ClinicalChargeLineService;
use App\Services\ExaminationError;
use PHPUnit\Framework\TestCase;

final class ExaminationErrorTest extends TestCase
{
    public function testOnlyTheReservedTerminalEntryMarksTheNote(): void
    {
        $entry = ['reason'=>ExaminationError::REASON, 'body'=>ExaminationError::BODY];
        $ordinary = ['reason'=>'Clarification', 'body'=>ExaminationError::REASON];
        self::assertFalse(ExaminationError::marked([$ordinary]));
        self::assertTrue(ExaminationError::marked([$ordinary, $entry]));
        foreach ([[$entry, $ordinary], [$entry, $entry], [['body'=>'Different'] + $entry]] as $history) {
            try {
                ExaminationError::marked($history);
                self::fail('Invalid terminal history accepted');
            } catch (\DomainException $error) {
                self::assertSame('Invalid correction history.', $error->getMessage());
            }
        }
    }

    public function testTerminalReasonUsesExactComparisonOnBothDrivers(): void
    {
        foreach (['SQLite3'=>'err.reason COLLATE BINARY', 'MySQLi'=>'BINARY err.reason'] as $driver=>$comparison) {
            $db = $this->createStub(\CodeIgniter\Database\BaseConnection::class);
            $db->method('getPlatform')->willReturn($driver);
            $db->method('tableExists')->willReturn(true);
            $db->method('prefixTable')->willReturnArgument(0);
            $db->method('escapeIdentifiers')->willReturnArgument(0);
            $db->method('escape')->willReturn("'".ExaminationError::REASON."'");
            self::assertSame("EXISTS (SELECT 1 FROM examination_note_addenda err WHERE err.clinic_id=7"
                ." AND err.examination_id IN (42) AND $comparison='".ExaminationError::REASON."')",
                ExaminationError::predicate($db, '7', '42'));
        }
    }

    public function testWrongFileAmendmentInvalidatesCorrectionApprovalEvenOnAMixedInvoice(): void
    {
        $db = $this->createStub(\CodeIgniter\Database\BaseConnection::class);
        $db->method('tableExists')->willReturn(false);
        $service = new \App\Services\InvoiceCorrectionService($db);
        self::assertFalse($service->supportsSchema());
        $preview = new \ReflectionMethod($service, 'previewState');
        $verify = new \ReflectionMethod($service, 'assertSource');
        $state = [
            'position'=>\App\Services\InvoiceCorrectionPosition::calculate(5500, 0, 2000, 0) + [
                'original'=>['currency'=>'ILS','exchange_rate'=>'1','payment_status'=>'partial'],
                'corrections'=>[],
            ],
            'booked_unit'=>'ILS', 'providers'=>[['id'=>8]], 'provider_payments'=>[['id'=>11,'amount'=>'6.00']],
            'clinical_lines'=>[['id'=>10],['id'=>20]],
        ];
        $payload = ['amount_original'=>'5.00', 'lines'=>[], 'reason'=>'Review', 'idempotency_key'=>str_repeat('a',32)];
        $summary = new \ReflectionMethod(\App\Services\MoneyTrailService::class, 'reviewSummary');
        $read = fn(string $direct, string $first, string $second) => $preview->invoke($service, 1, 2, 3, $payload,
            $state + ['source_review'=>$summary->invoke(null, [
                ['entered_in_error'=>$direct, 'charge_id'=>10, 'affected'=>$first],
                ['entered_in_error'=>$direct, 'charge_id'=>20, 'affected'=>$second],
            ])]);
        $original = $read('', '', '');
        self::assertTrue($original['requires_manager_approval']);
        self::assertSame($read('41,42','','41,42'), $read('42,41','','42,41'));
        foreach ([$read('','41',''), $read('','','41'), $read('41','','41'),
            $read('41,42','','41'), $read('41,42','','41,42')] as $changed) {
            self::assertSame($original['request_hash'], $changed['request_hash']);
            self::assertSame($original['projected_position'], $changed['projected_position']);
            self::assertSame($state['provider_payments'], $changed['provider_impact']['payments']);
            try {
                $verify->invoke($service, $original, $changed['source_hash']);
                self::fail('A stale review must not authorize a correction.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('Refresh', $error->getMessage());
            }
            $original = $changed;
        }
    }

    public function testHistoricalLinesRemainOpenButCannotBeQuoted(): void
    {
        $row = ['status'=>'completed','finance_id'=>null,'currency'=>'ILS','net_production_amount'=>'45.25'];
        $marked = ['entered_in_error'=>'1'] + $row;
        self::assertTrue(ClinicalChargeLineModel::isOpen($marked));
        self::assertFalse(ClinicalChargeLineModel::isInvoiceable($marked));
        self::assertTrue(ClinicalChargeLineModel::isInvoiceable($row));
        self::assertNull(ClinicalChargeLineService::invoiceQuote([$marked, $row]));
        self::assertSame(45.25, ClinicalChargeLineService::invoiceQuote([$row])['total']);
    }

    public function testCheckoutNeedsAnotherExam(): void
    {
        $checkout = new AppointmentCheckoutCompletionService(new AppointmentCheckoutService($this->createStub(\CodeIgniter\Database\BaseConnection::class)));
        $visit = ['id'=>2,'clinic_id'=>3,'patient_id'=>4,'status'=>'checkout'];
        $exam = ['appointment_id'=>2,'clinic_id'=>3,'patient_id'=>4,'status'=>'completed'];
        $review = ['appointment'=>$visit, 'examinations'=>[['entered_in_error'=>1] + $exam]];
        self::assertTrue($checkout->assessReview($review)['requires_examination']);
        $review['examinations'][] = $exam;
        self::assertFalse($checkout->assessReview($review)['requires_examination']);
    }
}
