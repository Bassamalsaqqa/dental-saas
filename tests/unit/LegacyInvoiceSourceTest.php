<?php

namespace Tests\Unit;

use App\Services\ExaminationError;
use App\Services\MoneyTrailService;
use CodeIgniter\Test\CIUnitTestCase;

final class LegacyInvoiceSourceTest extends CIUnitTestCase
{
    #[\PHPUnit\Framework\Attributes\TestWith(['en', 'ar'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar', 'en'])]
    public function testDisplayCopySurvivesLocaleChange(string $read, string $write): void
    {
        $language = service('language');
        $previous = $language->getLocale();
        try {
            $language->setLocale($read);
            $copy = MoneyTrailService::concealDocument([]);
            $language->setLocale($write);
            self::assertNotSame($copy['description'], lang('Finance.affectedCharge'));
            self::assertSame([], MoneyTrailService::preserveConcealedDetails($copy));
            self::assertSame($write, $language->getLocale());
            $this->expectException(\DomainException::class);
            MoneyTrailService::preserveConcealedDetails(['description'=>$copy['description'].' ']);
        } finally {
            $language->setLocale($previous);
        }
    }

    public function testConcealedPaymentRoundTripCannotReplaceEvidence(): void
    {
        $original = ['description'=>'Private', 'notes'=>'Evidence', 'service_type'=>'treatment', 'service_details'=>'Source'];
        $copy = MoneyTrailService::concealDocument($original);
        self::assertSame(['id'=>1], MoneyTrailService::preserveConcealedDetails($copy + ['id'=>1]));
        self::assertSame([], MoneyTrailService::preserveConcealedDetails([]));
        foreach ($original as $field=>$hidden) {
            foreach ([$hidden, 'Replacement', null] as $value) {
                try {
                    MoneyTrailService::preserveConcealedDetails([$field=>$value]);
                    self::fail('Only the displayed placeholder may round-trip');
                } catch (\DomainException $error) {
                    self::assertSame(lang('Finance.sourceReviewRequired'), $error->getMessage());
                }
            }
        }
        self::assertSame('Evidence', $original['notes']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['qa_'])]
    public function testLegacyInvoiceAndCorrectionLinks(string $prefix): void
    {
        $db = \Config\Database::connect(['DBDriver'=>'SQLite3', 'database'=>':memory:', 'DBPrefix'=>$prefix, 'DBDebug'=>true], false);
        $db->query("CREATE TABLE {$prefix}finances (id, clinic_id, patient_id, examination_id, source_entity_type, source_entity_id)");
        $db->query("CREATE TABLE {$prefix}examination_note_addenda (clinic_id, examination_id, reason)");
        $db->query("CREATE TABLE {$prefix}patients (id, clinic_id, deleted_at)");
        $db->query("CREATE TABLE {$prefix}examinations (id, clinic_id, patient_id)");
        $db->query("CREATE TABLE {$prefix}treatments (id, clinic_id, patient_id, examination_id)");
        $db->query("INSERT INTO {$prefix}patients VALUES (7,1,NULL)");
        $db->query("INSERT INTO {$prefix}examinations VALUES (9,1,7)");
        $db->query("INSERT INTO {$prefix}treatments VALUES (3,1,7,9), (4,2,7,9), (5,1,8,9)");
        $db->query("INSERT INTO {$prefix}examination_note_addenda VALUES (1,9,?), (2,10,?)", [ExaminationError::REASON,ExaminationError::REASON]);
        $trail = new MoneyTrailService($db);
        foreach ([[9,null,null,true],[null,'examination',9,true],[null,'treatment',3,true],
            [null,'manual',9,false],[null,'examination',10,false],[null,'treatment',4,false],[null,'treatment',5,false]] as $id=>$case) {
            [$exam,$type,$source,$blocked] = $case;
            $row = ['id'=>$id+1,'clinic_id'=>1,'patient_id'=>7,'examination_id'=>$exam,
                'source_entity_type'=>$type,'source_entity_id'=>$source];
            $db->table('finances')->insert($row);
            self::assertSame($blocked,$trail->documentNeedsReview($row));
            self::assertSame([],$trail->correctionSources($row,true,true));
        }
        helper('navigation');
        $db->query("INSERT INTO {$prefix}examinations VALUES (11,1,7)");
        $links = $trail->correctionSources(['id'=>8,'clinic_id'=>1,'patient_id'=>7,'source_entity_type'=>'examination',
            'source_entity_id'=>11],true,true);
        self::assertCount(1,$links);
        self::assertStringContainsString('examination/11',array_key_first($links));
        $db->query("CREATE TABLE {$prefix}clinical_charge_lines (clinic_id,patient_id,finance_id,treatment_id,examination_id,source_entity_type,source_entity_id)");
        $db->resetDataCache();
        $db->query("INSERT INTO {$prefix}clinical_charge_lines VALUES (1,7,4,NULL,NULL,'treatment',3),
            (1,7,4,NULL,11,'examination',11), (1,7,5,3,NULL,NULL,NULL), (2,7,6,NULL,9,NULL,NULL)");
        $rows = [];
        foreach (range(1,7) as $id) {
            $rows[] = ['id'=>$id, 'description'=>'copied', 'service_type'=>'copied'];
        }
        $visible = $trail->displayDocuments(1, $rows);
        foreach ($visible as $row) {
            self::assertSame($row['id'] > 5, $row['description'] === 'copied');
            self::assertSame($row['id'] > 5, $row['service_type'] === 'copied');
        }
        self::assertSame('copied', $rows[0]['description']);
        foreach (['id','status','currency','net_production_amount'] as $field) {
            $db->query("ALTER TABLE {$prefix}clinical_charge_lines ADD $field");
        }
        foreach (['payment_status','total_amount','amount_paid','balance_due','currency'] as $field) {
            $db->query("ALTER TABLE {$prefix}finances ADD $field");
        }
        $db->query("UPDATE {$prefix}clinical_charge_lines SET id=rowid");
        $db->query("CREATE TABLE {$prefix}finance_payments (id,clinic_id,finance_id)");
        $db->resetDataCache();
        $review = ExaminationError::review($db, 1, 9, 'tip');
        self::assertSame([1,3], $review['charge_ids']);
        self::assertSame([1,2,3,4,5], $review['document_ids']);
        $db->query("INSERT INTO {$prefix}finance_payments VALUES (1,1,3)");
        self::assertNotSame($review['revision'], ExaminationError::review($db, 1, 9, 'tip')['revision']);
        $db->close();
    }
}
