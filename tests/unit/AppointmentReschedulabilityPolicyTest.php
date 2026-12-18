<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AppointmentReschedulabilityService;
use App\Services\AppointmentSchedulingService;
use App\Services\AppointmentSlotEditContext;
use Tests\Support\ScheduleImpactFixture;

final class AppointmentReschedulabilityPolicyTest extends ScheduleImpactFixture
{
    private function book(array $extra = []): int
    {
        $result = (new AppointmentSchedulingService($this->db))->createForClinic($this->clinic, $this->payload($extra), $this->actor);
        $this->assertTrue($result['success'], json_encode($result));
        return (int) $result['id'];
    }

    public function testFutureScheduledAppointmentIsReschedulableAndProofIssuesAndResolves(): void
    {
        $id = $this->book();
        $this->assertTrue(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id));

        $context = new AppointmentSlotEditContext($this->db);
        $token = $context->issue($this->clinic, $id);
        $this->assertNotNull($token);
        $this->assertSame($id, $context->resolve($this->clinic, $id, $token));
    }

    public function testCompletedAppointmentDeniesReschedulingAndEditProofFailsClosed(): void
    {
        $id = $this->book();
        $context = new AppointmentSlotEditContext($this->db);
        $token = $context->issue($this->clinic, $id);
        $this->assertNotNull($token);

        // Mark visit as completed
        $this->db->table('appointments')->where('id', $id)->update(['status' => 'completed']);

        $this->assertFalse(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id));
        $this->assertNull($context->issue($this->clinic, $id));
        $this->assertNull($context->resolve($this->clinic, $id, $token));
    }

    public function testPastAppointmentRemainsEligibleForCorrectionAndEditProof(): void
    {
        $id = $this->book();
        $context = new AppointmentSlotEditContext($this->db);
        $token = $context->issue($this->clinic, $id);
        $this->assertNotNull($token);

        // Move appointment to yesterday
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $this->db->table('appointments')->where('id', $id)->update(['appointment_date' => $yesterday]);

        $this->assertTrue(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id));
        $this->assertSame($id, $context->resolve($this->clinic, $id, $token));
        $this->assertNotNull($context->issue($this->clinic, $id));
    }

    public function testInactivePatientDeniesReschedulingAndEditProofFailsClosed(): void
    {
        $id = $this->book();
        $context = new AppointmentSlotEditContext($this->db);
        $token = $context->issue($this->clinic, $id);
        $this->assertNotNull($token);

        // Deactivate patient
        $this->db->table('patients')->where('id', $this->patient)->update(['status' => 'inactive']);

        $this->assertFalse(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id));
        $this->assertNull($context->issue($this->clinic, $id));
        $this->assertNull($context->resolve($this->clinic, $id, $token));
    }

    public function testHistoricalFlagDoesNotDisableProofForAssignedVisit(): void
    {
        $id = $this->book();
        $this->setting('dynamic_doctor_scheduling_enabled', false);
        $this->assertTrue(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id));
        $context = new AppointmentSlotEditContext($this->db);
        $token = $context->issue($this->clinic, $id);
        $this->assertNotNull($token);
        $this->assertSame($id, $context->resolve($this->clinic, $id, $token));
    }

    public function testLegacyNullAssignmentsAllowReschedulingProof(): void
    {
        $this->setting('dynamic_doctor_scheduling_enabled', false);
        $this->db->table('appointments')->insert($this->payload([
            'clinic_id'=>$this->clinic, 'appointment_id'=>'L'.bin2hex(random_bytes(8)), 'created_by'=>$this->actor,
            'chair_name'=>'Legacy room', 'provider_user_id'=>null, 'room_id'=>null, 'room_name_snapshot'=>null,
        ]));
        $id = (int)$this->db->insertID();
        $this->assertTrue(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id));
        $context = new AppointmentSlotEditContext($this->db);
        $token = $context->issue($this->clinic, $id);
        $this->assertNotNull($token);
        $this->assertSame($id, $context->resolve($this->clinic, $id, $token));
    }

    public function testClinicalLockTransitionsDenyResolveAfterLinkAdded(): void
    {
        // 1. Examination link
        $id1 = $this->book();
        $context = new AppointmentSlotEditContext($this->db);
        $token1 = $context->issue($this->clinic, $id1);
        $this->assertNotNull($token1);

        $this->db->table('examinations')->insert([
            'clinic_id' => $this->clinic,
            'appointment_id' => $id1,
            'patient_id' => $this->patient,
            'examination_date' => $this->futureWorkingDate(),
            'examination_id' => 'E'.bin2hex(random_bytes(8)),
            'chief_complaint' => 'Synthetic policy boundary',
            'created_by' => $this->actor,
        ]);
        $this->assertFalse(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id1));
        $this->assertNull($context->resolve($this->clinic, $id1, $token1));

        // 2. Clinical encounter procedure link
        $id2 = $this->book(['appointment_time' => '11:00']);
        $token2 = $context->issue($this->clinic, $id2);
        $this->assertNotNull($token2);

        $this->db->table('clinical_procedures')->insert([
            'procedure_name'=>'Synthetic procedure', 'created_by'=>$this->actor, 'updated_by'=>$this->actor,
            'created_at'=>date('Y-m-d H:i:s'), 'updated_at'=>date('Y-m-d H:i:s'),
            'clinic_id' => $this->clinic,
            'appointment_id' => $id2,
            'patient_id' => $this->patient,
            'status' => 'completed',
        ]);
        $this->assertFalse(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id2));
        $this->assertNull($context->resolve($this->clinic, $id2, $token2));

        // 3. Clinical charge line link
        $id3 = $this->book(['appointment_time' => '12:00']);
        $token3 = $context->issue($this->clinic, $id3);
        $this->assertNotNull($token3);

        $this->db->table('clinical_charge_lines')->insert([
            'clinic_id' => $this->clinic,
            'appointment_id' => $id3,
            'patient_id' => $this->patient,
            'unit_price' => '100.00',
        ]);
        $this->assertFalse(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id3));
        $this->assertNull($context->resolve($this->clinic, $id3, $token3));
    }

    public static function linkedStatuses(): iterable
    {
        yield 'accepted' => ['accepted'];
        yield 'scheduled' => ['scheduled'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('linkedStatuses')]
    public function testAcceptedProcedureFutureLinkAloneDoesNotLockRescheduling(string $status): void
    {
        $id = $this->book(['appointment_time' => '14:00']);
        $context = new AppointmentSlotEditContext($this->db);
        $original = $context->issue($this->clinic, $id);
        $this->assertNotNull($original);
        $this->db->table('clinical_procedures')->insert([
            'procedure_name'=>'Synthetic procedure', 'created_by'=>$this->actor, 'updated_by'=>$this->actor,
            'created_at'=>date('Y-m-d H:i:s'), 'updated_at'=>date('Y-m-d H:i:s'),
            'clinic_id' => $this->clinic,
            'appointment_id' => null,
            'scheduled_appointment_id' => $id,
            'patient_id' => $this->patient,
            'status' => $status,
        ]);

        $this->assertSame($status, $this->db->table('clinical_procedures')
            ->where(['clinic_id'=>$this->clinic, 'scheduled_appointment_id'=>$id])
            ->get()->getRow('status'));
        $this->assertSame($id, $context->resolve($this->clinic, $id, $original));
        $token = $context->issue($this->clinic, $id);
        $this->assertNotNull($token);

        $this->assertTrue(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id));
        $this->assertSame($id, $context->resolve($this->clinic, $id, $token));

        $service = new AppointmentSchedulingService($this->db);
        $past = $service->updateForClinic($this->clinic, $id, ['appointment_date'=>'2020-01-01'], $this->actor);
        $this->assertFalse($past['success']);
        $this->assertSame('PROCEDURE_REQUIRES_UPCOMING', $past['code']);
        $this->assertSame($this->futureWorkingDate(), $this->db->table('appointments')->where('id',$id)->get()->getRow('appointment_date'));
        $upcoming = $service->updateForClinic($this->clinic, $id, ['appointment_time'=>'15:00'], $this->actor);
        $this->assertTrue($upcoming['success'], json_encode($upcoming));
        $this->assertSame('15:00', substr($upcoming['appointment']['appointment_time'],0,5));
    }

    public function testUnbookableOldProviderDoesNotDenyRescheduling(): void
    {
        $id = $this->book(['appointment_time' => '15:00']);

        $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$this->providers[0]])->update(['status'=>'inactive']);
        $this->assertNull((new \App\Services\ProviderDirectoryService($this->db))->findBookable($this->clinic,$this->providers[0]));

        // Explicit reassignment to another doctor or time is legitimate, so rescheduling is allowed
        $this->assertTrue(AppointmentReschedulabilityService::isReschedulable($this->db, $this->clinic, $id));

        $context = new AppointmentSlotEditContext($this->db);
        $token = $context->issue($this->clinic, $id);
        $this->assertNotNull($token);
        $this->assertSame($id, $context->resolve($this->clinic, $id, $token));
    }
    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            foreach (['examinations','clinical_charge_lines'] as $table) $this->db->table($table)->where('clinic_id',$this->clinic)->delete();
        }
        parent::tearDown();
    }

}
