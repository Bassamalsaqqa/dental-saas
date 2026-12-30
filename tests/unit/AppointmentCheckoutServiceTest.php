<?php

namespace Tests\Unit;

use App\Services\AppointmentCheckoutService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use DomainException;

final class AppointmentCheckoutServiceTest extends CIUnitTestCase
{
    protected $db;
    private array $clinicIds = [];
    private array $patientIds = [];
    private array $appointmentIds = [];
    private array $examinationIds = [];
    private array $treatmentIds = [];
    private array $chargeLineIds = [];
    private array $procedureIds = [];
    private array $invoiceIds = [];
    private array $receiptIds = [];

    private array $usageIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = Database::connect();
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            foreach (['examination_note_addenda','examination_note_signatures'] as $table) {
                if ($this->examinationIds) {
                    $this->db->table($table)->whereIn('examination_id', $this->examinationIds)->delete();
                }
            }
            $this->deleteRows('clinical_procedures', $this->procedureIds);
            $this->deleteRows('clinical_charge_lines', $this->chargeLineIds);
            $this->deleteRows('finance_payments', $this->receiptIds);
            $this->deleteRows('finances', $this->invoiceIds);
            $this->deleteRows('inventory_usage', $this->usageIds);
            $this->deleteRows('treatments', $this->treatmentIds);
            $this->deleteRows('examinations', $this->examinationIds);
            $this->deleteRows('appointments', $this->appointmentIds);
            $this->deleteRows('patients', $this->patientIds);
            $this->deleteRows('clinics', $this->clinicIds);
        }

        parent::tearDown();
    }

    public function testErrorExcludesIndirectAndLateChargesButKeepsHistoryAndReplacement(): void
    {
        [$clinic,$patient,$visit] = $this->createVisitFixture();
        $exam = $this->createExamination($clinic,$patient,$visit);
        $treatment = $this->createTreatment($clinic,$patient,$exam);
        $line = $this->createChargeLine($clinic,$patient,$visit,$exam,$treatment,'55.00','ILS');
        $this->db->table('clinical_charge_lines')->where('id',$line)->update(['examination_id'=>null]);
        $charges = new \App\Services\ClinicalChargeLineService(new \App\Models\ClinicalChargeLineModel($this->db));
        $note = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $record = $this->db->table('examinations')->where('id',$exam)->get()->getRowArray();
        $sig = $note->sign($clinic,$exam,901,'Doctor',$note::revision($record))['signature'];
        $review = \App\Services\ExaminationError::review($this->db,$clinic,$exam,$sig['content_hash']);
        self::assertSame(1, $review['charges']);
        self::assertTrue($charges->prepareInvoiceSelection($clinic,$patient,[$line])['success']);
        foreach ([
            fn() => $note->markEnteredInError($clinic+1,$exam,901,'Doctor',$review['revision']),
            fn() => $note->addAddendum($clinic,$exam,901,'Doctor',\App\Services\ExaminationError::REASON,\App\Services\ExaminationError::BODY),
        ] as $invalid) {
            try { $invalid(); self::fail('Invalid correction accepted'); } catch (DomainException) {}
        }
        $note->markEnteredInError($clinic,$exam,901,'Doctor',$review['revision']);
        self::assertFalse($charges->prepareInvoiceSelection($clinic,$patient,[$line])['success']);
        $checkout = new AppointmentCheckoutService($this->db);
        self::assertSame([], $checkout->review($clinic,$visit)['examinations']);
        $this->db->table('treatments')->where('id',$treatment)->update(['deleted_at'=>date('Y-m-d H:i:s')]);
        self::assertFalse($charges->prepareInvoiceSelection($clinic,$patient,[$line])['success']);
        $archived = $checkout->review($clinic,$visit);
        self::assertNotEmpty($archived['money_trail']['charge_lines'][0]['entered_in_error']);
        self::assertSame([], $archived['invoiceable_charge_line_ids']);
        $this->db->table('treatments')->where('id',$treatment)->update(['deleted_at'=>null]);
        $replacement = $this->createExamination($clinic,$patient,$visit);
        $valid = $this->createChargeLine($clinic,$patient,$visit,$replacement,null,'65.00','ILS');
        $result = $checkout->review($clinic,$visit);
        self::assertSame([$replacement],array_map('intval',array_column($result['examinations'],'id')));
        self::assertSame([$valid],$result['invoiceable_charge_line_ids']);
        self::assertTrue($charges->prepareInvoiceSelection($clinic,$patient,[$valid])['success']);
        $this->db->table('treatments')->where('id',$treatment)->update(['status'=>'active']);
        $this->db->table('clinical_charge_lines')->where('id',$line)->update(['status'=>'planned']);
        self::assertSame([], $charges->plannedCharges($clinic,$patient));
        $late = $this->createTreatment($clinic,$patient,$exam);
        $row = $this->db->table('treatments')->where('id',$late)->get()->getRowArray();
        self::assertFalse($charges->syncTreatmentChargeLine($clinic,$row,['charge_enabled'=>'1','charge_unit_price'=>'55.00'])['success']);
        self::assertSame(2, $this->db->table('clinical_charge_lines')->where('clinic_id',$clinic)->countAllResults());
    }

    public function testInventoryRequiresTheSamePatientAtExaminationAndCheckout(): void
    {
        [$clinic,$patient,$visit] = $this->createVisitFixture();
        $exam = $this->createExamination($clinic,$patient,$visit);
        $other = $this->db->table('patients')->where('id',$patient)->get()->getRowArray();
        unset($other['id']);
        $other['patient_id'] = 'CHK'.substr($this->token(), -8);
        $other['phone'] = (string)random_int(100000000,999999999);
        self::assertTrue($this->db->table('patients')->insert($other));
        $second = $this->patientIds[] = (int)$this->db->insertID();
        $treatments = $lines = [];
        foreach ([$patient,$second] as $owner) {
            $treatment = $treatments[$owner] = $this->createTreatment($clinic,$owner,$exam);
            $lines[$owner] = $this->createChargeLine($clinic,$patient,$visit,$exam,$treatment,'25.00','ILS');
            self::assertTrue($this->db->table('inventory_usage')->insert([
                'clinic_id'=>$clinic,'treatment_id'=>$treatment,'usage_date'=>'2026-07-30','items_used'=>'[]',
                'recorded_by'=>1,'notes'=>$owner === $patient ? 'included' : 'private',
                'total_cost'=>$owner === $patient ? '3.00' : '789.00',
            ]));
            $this->usageIds[] = (int)$this->db->insertID();
        }
        $service = new \App\Services\MoneyTrailService($this->db,false);
        foreach ([$service->forExamination($clinic,$exam),
            $service->forTreatment($clinic,$treatments[$patient]),
            (new AppointmentCheckoutService($this->db))->review($clinic,$visit)['money_trail']] as $trail) {
            self::assertSame(['included'],array_column($trail['inventory_usage_rows'],'notes'));
            self::assertSame(3.0,(float)$trail['inventory_usage_rows'][0]['total_cost']);
        }
        // A stale treatment ID must still match the patient at the final inventory read.
        $inventory = new \ReflectionMethod($service, 'inventoryUsage');
        self::assertSame([], $inventory->invoke($service,$clinic,$patient,[$treatments[$second]]));
        self::assertSame([], $service->forExamination($clinic,$exam,[
            'patient_id'=>0,'document_ids'=>[],'charge_ids'=>[],
        ])['inventory_usage_rows']);
        self::assertSame([], $service->forChargeLines($clinic,array_values($lines),'appointment_checkout',0)['inventory_usage_rows']);

        // With two individually valid owners, checkout cannot infer one patient from the lines.
        self::assertTrue($this->db->table('clinical_charge_lines')->where('id',$lines[$second])->update(['patient_id'=>$second]));
        $mixed = $service->forChargeLines($clinic,array_values($lines),'appointment_checkout');
        self::assertCount(2,$mixed['charge_lines']);
        self::assertSame([], $mixed['inventory_usage_rows']);
    }

    public function testCorrectedWorkLeavesClinicalQueueButKeepsIndirectInvoiceAndReceipt(): void
    {
        [$clinic,$patient,$visit] = $this->createVisitFixture();
        $exam = $this->createExamination($clinic,$patient,$visit);
        $treatment = $this->createTreatment($clinic,$patient,$exam);
        $this->db->table('treatments')->where('id',$treatment)->update(['status'=>'active']);
        self::assertTrue($this->db->table('clinical_procedures')->insert([
            'clinic_id'=>$clinic,'patient_id'=>$patient,'appointment_id'=>$visit,'treatment_id'=>$treatment,
            'provider_type'=>'none','procedure_name'=>'Synthetic','status'=>'scheduled',
            'created_by'=>1,'updated_by'=>1,'status_changed_by'=>1,'status_changed_at'=>date('Y-m-d H:i:s'),
        ]));
        $this->procedureIds[] = (int)$this->db->insertID();
        $line = $this->createChargeLine($clinic,$patient,$visit,$exam,$treatment,'55.00','ILS');
        self::assertTrue($this->db->table('finances')->insert([
            'clinic_id'=>$clinic,'patient_id'=>$patient,'transaction_id'=>'REV'.bin2hex(random_bytes(6)),
            'transaction_type'=>'invoice','payment_status'=>'partial','service_type'=>'treatment','amount'=>'55.00',
            'amount_original'=>'55.00','exchange_rate'=>'1','currency'=>'ILS','payment_method'=>'cash',
            'transaction_date'=>'2026-07-30','total_amount'=>'55.00','amount_paid'=>'20.00','balance_due'=>'35.00',
        ]));
        $invoice = $this->invoiceIds[] = (int)$this->db->insertID();
        $this->db->table('clinical_charge_lines')->where('id',$line)->update([
            'examination_id'=>null, 'status'=>'invoiced', 'finance_id'=>$invoice,
        ]);
        $note = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $record = $this->db->table('examinations')->where('id',$exam)->get()->getRowArray();
        $tip = $note->sign($clinic,$exam,901,'Doctor',$note::revision($record))['signature']['content_hash'];
        $review = fn() => \App\Services\ExaminationError::review($this->db,$clinic,$exam,$tip);
        $first = $review();
        self::assertTrue($this->db->table('finance_payments')->insert([
            'clinic_id'=>$clinic,'finance_id'=>$invoice,'type'=>'payment','amount'=>'20.00','amount_original'=>'20.00',
            'currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash','payment_date'=>'2026-07-30','created_by'=>1,
        ]));
        $receipt = $this->receiptIds[] = (int)$this->db->insertID();
        $current = $review();
        self::assertNotSame($first['revision'],$current['revision']);
        self::assertSame(1,$current['documents']);
        $trail = (new \App\Services\MoneyTrailService($this->db,false))->forExamination($clinic,$exam,$current);
        self::assertSame($invoice,(int)$trail['finance_rows'][0]['id']);
        self::assertSame($receipt,(int)$trail['payment_rows'][0]['id']);
        self::assertSame([], $trail['provider_payouts']);
        $checkout = new AppointmentCheckoutService($this->db);
        $before = $checkout->review($clinic,$visit);
        self::assertCount(1, $before['money_trail']['payment_rows']);
        $this->db->table('clinical_charge_lines')->where('id',$line)->update([
            'appointment_id'=>null, 'treatment_id'=>null, 'source_entity_type'=>'examination', 'source_entity_id'=>$exam,
        ]);
        $sourceOnly = $checkout->review($clinic,$visit);
        self::assertSame($before['money_trail']['payment_rows'], $sourceOnly['money_trail']['payment_rows']);
        $current = $review();
        self::assertSame('needs_review',$before['clinical_state']);
        $note->markEnteredInError($clinic,$exam,901,'Doctor',$current['revision']);
        $after = $checkout->review($clinic,$visit);
        self::assertSame([], $after['procedures']);
        self::assertSame([], $after['treatments']);
        self::assertSame('not_recorded',$after['clinical_state']);
        self::assertSame($before['money_trail']['payment_rows'],$after['money_trail']['payment_rows']);
        self::assertSame($before['settlement_state'],$after['settlement_state']);
        $replacement = $this->createExamination($clinic,$patient,$visit);
        $valid = $this->createTreatment($clinic,$patient,$replacement);
        $mixed = $checkout->review($clinic,$visit);
        self::assertSame([$valid],array_map('intval',array_column($mixed['treatments'],'id')));
        self::assertSame('reviewed',$mixed['clinical_state']);
        $expected = $before['money_trail']['finance_rows'];
        self::assertCount(1, $expected);
        $expected[0] = array_replace($expected[0], [
            'entered_in_error'=>'1', 'description'=>lang('Finance.affectedCharge'),
            'service_type'=>'', 'service_details'=>'', 'notes'=>'',
        ]);
        self::assertSame($expected, $mixed['money_trail']['finance_rows']);
        self::assertCount(1, $mixed['money_trail']['payment_rows']);
        $other = $this->db->table('patients')->where('id',$patient)->get()->getRowArray();
        unset($other['id']);
        $other['patient_id'] = 'OTHER'.bin2hex(random_bytes(4));
        self::assertTrue($this->db->table('patients')->insert($other));
        $otherId = $this->patientIds[] = (int)$this->db->insertID();
        $this->db->table('finances')->where('id',$invoice)->update(['patient_id'=>$otherId]);
        $mismatch = $checkout->review($clinic,$visit);
        self::assertSame('needs_review', $mismatch['billing_state']);
        $invalid = $mismatch['money_trail'];
        foreach (['finance_rows','payment_rows','provider_payouts'] as $key) self::assertSame([], $invalid[$key]);
        self::assertSame([], $review()['document_ids']);
    }

    public function testReviewAggregatesSameVisitClinicalWorkAndOpenCharges(): void
    {
        [$clinicId, $patientId, $appointmentId] = $this->createVisitFixture();
        $examinationId = $this->createExamination($clinicId, $patientId);
        $treatmentId = $this->createTreatment($clinicId, $patientId, $examinationId);
        $chargeLineId = $this->createChargeLine($clinicId, $patientId, $appointmentId, $examinationId, $treatmentId, '150.00', 'ILS');

        $review = (new AppointmentCheckoutService($this->db))->review($clinicId, $appointmentId);

        $this->assertSame('patient_date_context', $review['link_basis']);
        $this->assertSame([$examinationId], array_map('intval', array_column($review['examinations'], 'id')));
        $this->assertSame([$treatmentId], array_map('intval', array_column($review['treatments'], 'id')));
        $this->assertSame([$chargeLineId], $review['invoiceable_charge_line_ids']);
        $this->assertSame('reviewed', $review['clinical_state']);
        $this->db->table('treatments')->where('id',$treatmentId)->update(['status'=>'active']);
        $active = (new AppointmentCheckoutService($this->db))->review($clinicId, $appointmentId);
        $this->assertSame('needs_review', $active['clinical_state']);
        $this->assertSame([], $active['invoiceable_charge_line_ids']);
        $this->assertSame('ready_to_invoice', $review['billing_state']);
        $this->assertSame('no_invoice', $review['settlement_state']);
        $this->assertSame(1, $review['summary']['open_charge_lines']);
        $this->assertSame(150.0, $review['summary']['open_charge_amount']);
        $this->assertSame('ILS', $review['invoiceable_currency']);
        $this->assertFalse($review['has_mixed_invoiceable_currencies']);
    }

    public function testReviewBlocksCombinedInvoiceWhenOpenChargesUseDifferentCurrencies(): void
    {
        [$clinicId, $patientId, $appointmentId] = $this->createVisitFixture();
        $examinationId = $this->createExamination($clinicId, $patientId);
        $treatmentId = $this->createTreatment($clinicId, $patientId, $examinationId);
        $this->createChargeLine($clinicId, $patientId, $appointmentId, $examinationId, $treatmentId, '100.00', 'ILS');
        $this->createChargeLine($clinicId, $patientId, $appointmentId, $examinationId, null, '25.00', 'USD');

        $review = (new AppointmentCheckoutService($this->db))->review($clinicId, $appointmentId);

        $this->assertTrue($review['has_mixed_invoiceable_currencies']);
        $this->assertNull($review['invoiceable_currency']);
        $this->assertCount(2, $review['invoiceable_charge_line_ids']);
        $this->assertNull($review['summary']['open_charge_amount']);
        $this->assertEqualsCanonicalizing(['100.00 ILS','25.00 USD'],explode(' · ',$review['summary']['open_charge_amount_display']));
    }

    public function testConflictingSourceChargesDoNotPromptAnInvoice(): void
    {
        [$clinic,$patient,$visit] = $this->createVisitFixture();
        $exam = $this->createExamination($clinic,$patient);
        $treatment = $this->createTreatment($clinic,$patient,$exam);
        $first = $this->createChargeLine($clinic,$patient,$visit,$exam,$treatment,'55.00','ILS');
        $other = $this->createChargeLine($clinic,$patient,$visit,$exam,$treatment,'60.00','ILS');
        $service = new \App\Services\ClinicalChargeLineService(new \App\Models\ClinicalChargeLineModel($this->db));
        foreach ([['status'=>'planned'], ['status'=>'invoiced','source_entity_type'=>'manual']] as $state) {
            $this->db->table('clinical_charge_lines')->where('id',$other)->update($state);
            $review = (new AppointmentCheckoutService($this->db))->review($clinic,$visit);
            self::assertSame('needs_review', $review['billing_state']);
            self::assertSame([], $review['invoiceable_charge_line_ids']);
            self::assertSame(0, $review['summary']['open_charge_lines']);
            self::assertFalse($service->prepareInvoiceSelection($clinic,$patient,[$first])['success']);
        }
    }

    public function testUnquotableCurrencyKeepsRecordedZero(): void
    {
        [$clinicId, $patientId, $appointmentId] = $this->createVisitFixture();
        $examinationId = $this->createExamination($clinicId, $patientId);
        $this->createChargeLine($clinicId, $patientId, $appointmentId, $examinationId, null, '0.00', 'CAD');
        $service = new AppointmentCheckoutService($this->db);
        $review = $service->review($clinicId,$appointmentId);
        self::assertNull($review['invoiceable_currency']);
        self::assertSame(0.0,$review['summary']['open_charge_amount']);
        self::assertSame('0.00 CAD',$review['summary']['captured_charges_display']);
        self::assertSame([], $review['invoiceable_charge_line_ids']);
        $this->createChargeLine($clinicId, $patientId, $appointmentId, $examinationId, null, '1.00', '');
        $review = $service->review($clinicId,$appointmentId);
        self::assertNull($review['invoiceable_currency']);
        self::assertNull($review['summary']['open_charge_amount']);
    }

    public function testExplicitAppointmentExaminationOverridesDateOnlyAssociationLabel(): void
    {
        [$clinicId, $patientId, $appointmentId] = $this->createVisitFixture();
        $examinationId = $this->createExamination($clinicId, $patientId, $appointmentId);
        $this->createExamination($clinicId, $patientId);

        $review = (new AppointmentCheckoutService($this->db))->review($clinicId, $appointmentId);

        $this->assertSame('explicit', $review['link_basis']);
        $this->assertSame([$examinationId], array_map('intval', array_column($review['examinations'], 'id')));
    }

    public function testReviewRejectsAppointmentOutsideActiveClinic(): void
    {
        [$clinicId, , $appointmentId] = $this->createVisitFixture();
        [$otherClinicId] = $this->createVisitFixture();
        $this->assertNotSame($clinicId, $otherClinicId);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Appointment not found in the active clinic.');

        (new AppointmentCheckoutService($this->db))->review($otherClinicId, $appointmentId);
    }

    private function createVisitFixture(): array
    {
        $token = $this->token();
        $now = date('Y-m-d H:i:s');
        $this->db->table('clinics')->insert([
            'name' => 'Checkout Clinic ' . $token,
            'slug' => 'checkout-' . strtolower($token),
            'uuid' => $this->uuid(),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $clinicId = (int) $this->db->insertID();
        $this->clinicIds[] = $clinicId;

        $this->db->table('patients')->insert([
            'clinic_id' => $clinicId,
            'patient_id' => 'CHK' . substr($token, -8),
            'first_name' => 'Checkout',
            'last_name' => 'Patient',
            'phone' => (string) random_int(100000000, 999999999),
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $patientId = (int) $this->db->insertID();
        $this->patientIds[] = $patientId;

        $this->db->table('appointments')->insert([
            'clinic_id' => $clinicId,
            'patient_id' => $patientId,
            'appointment_id' => 'APT' . substr($token, -8),
            'appointment_date' => '2026-07-30',
            'appointment_time' => '09:00:00',
            'duration' => 30,
            'appointment_type' => 'treatment',
            'chair_name' => 'Chair 1',
            'status' => 'checkout',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $appointmentId = (int) $this->db->insertID();
        $this->appointmentIds[] = $appointmentId;

        return [$clinicId, $patientId, $appointmentId];
    }

    private function createExamination(int $clinicId, int $patientId, ?int $appointmentId = null): int
    {
        $token = $this->token();
        $this->db->table('examinations')->insert([
            'clinic_id' => $clinicId,
            'patient_id' => $patientId,
            'appointment_id' => $appointmentId,
            'examination_id' => 'EXC' . substr($token, -8),
            'examination_date' => '2026-07-30 09:05:00',
            'examination_type' => 'follow_up',
            'chief_complaint' => 'Checkout review fixture',
            'status' => 'completed',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $id = (int) $this->db->insertID();
        $this->examinationIds[] = $id;
        return $id;
    }

    private function createTreatment(int $clinicId, int $patientId, int $examinationId): int
    {
        $token = $this->token();
        $this->db->table('treatments')->insert([
            'clinic_id' => $clinicId,
            'patient_id' => $patientId,
            'examination_id' => $examinationId,
            'treatment_id' => 'TRC' . substr($token, -8),
            'treatment_name' => 'Checkout Treatment',
            'treatment_type' => 'cleaning',
            'status' => 'completed',
            'start_date' => '2026-07-30',
            'end_date' => '2026-07-30',
            'completion_date' => '2026-07-30 10:00:00',
            'estimated_duration' => 30,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $id = (int) $this->db->insertID();
        $this->treatmentIds[] = $id;
        return $id;
    }

    private function createChargeLine(
        int $clinicId,
        int $patientId,
        int $appointmentId,
        int $examinationId,
        ?int $treatmentId,
        string $amount,
        string $currency
    ): int {
        $this->db->table('clinical_charge_lines')->insert([
            'clinic_id' => $clinicId,
            'patient_id' => $patientId,
            'appointment_id' => $appointmentId,
            'examination_id' => $examinationId,
            'treatment_id' => $treatmentId,
            'source_entity_type' => $treatmentId ? 'treatment' : 'examination',
            'source_entity_id' => $treatmentId ?: $examinationId,
            'provider_type' => 'none',
            'procedure_name' => 'Checkout charge',
            'quantity' => '1.00',
            'unit_price' => $amount,
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'net_production_amount' => $amount,
            'currency' => $currency,
            'service_date' => '2026-07-30',
            'charge_date' => '2026-07-30',
            'status' => 'completed',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $id = (int) $this->db->insertID();
        $this->chargeLineIds[] = $id;
        return $id;
    }

    private function deleteRows(string $table, array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids !== [] && $this->db->tableExists($table)) {
            $this->db->table($table)->whereIn('id', $ids)->delete();
        }
    }

    private function token(): string
    {
        return str_replace('.', '', uniqid('checkout', true));
    }

    private function uuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff)
        );
    }
}
