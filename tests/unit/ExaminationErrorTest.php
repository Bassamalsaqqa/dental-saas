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
