<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Services\AppointmentSchedulingService;
use App\Services\AppointmentSlotEditContext;
use Tests\Support\PhaseBFixture;

final class PR2SlotAdviceReviewTest extends PhaseBFixture
{
    private function book(array $extra=[]): int
    {
        $result=(new AppointmentSchedulingService($this->db))->createForClinic($this->clinic,$this->payload($extra),$this->actor);
        $this->assertTrue($result['success'],json_encode($result)); return (int)$result['id'];
    }
    private function times(?int $exclude=null,?string $proof=null,?string $chair=null): array
    {
        return array_column((new AppointmentSchedulingService($this->db))->availableSlots($this->clinic,$this->futureWorkingDate(),30,$this->providers[0],$exclude,$chair,$proof),'value');
    }
    public function testArbitraryExclusionCannotHideBookingAndValidEditProofDoesNotAuthorizeCreation(): void
    {
        $id=$this->book();$before=$this->db->table('appointments')->where('id',$id)->get()->getRowArray();
        $this->assertNotContains('10:00',$this->times());
        $this->assertNotContains('10:00',$this->times($id));
        $proof=(new AppointmentSlotEditContext($this->db))->issue($this->clinic,$id);$this->assertNotNull($proof);
        $this->assertContains('10:00',$this->times($id,$proof));
        $this->assertNotContains('10:00',$this->times($id,str_repeat('0',64)));
        $result=(new AppointmentSchedulingService($this->db))->createForClinic($this->clinic,$this->payload(['exclude_id'=>$id,'edit_context'=>$proof]),$this->actor);
        $this->assertFalse($result['success']);$this->assertSame('SLOT_UNAVAILABLE',$result['code']);
        $this->assertSame($before,$this->db->table('appointments')->where('id',$id)->get()->getRowArray());
        $this->assertSame(1,$this->db->table('appointments')->where('clinic_id',$this->clinic)->countAllResults());
    }
    public function testProofBoundToAppointmentClinicSessionAndCurrentEditPermission(): void
    {
        $one=$this->book();$two=$this->book(['appointment_time'=>'11:00']);$contexts=new AppointmentSlotEditContext($this->db);
        $proof=$contexts->issue($this->clinic,$one);
        $this->assertNull($contexts->resolve($this->clinic,$two,$proof));
        $this->assertNull($contexts->resolve($this->otherClinic,$one,$proof));
        $this->assertNotContains('11:00',$this->times($two,$proof));
        ApiRuntimeContext::setUserId($this->actor);ApiRuntimeContext::setClinicId($this->clinic);
        $this->assertNull($contexts->resolve($this->clinic,$one,$proof));ApiRuntimeContext::clear();
        $permissionIds=array_column($this->db->table('permissions')->where('module','appointments')->whereIn('action',['edit','update'])->get()->getResultArray(),'id');
        $this->db->table('role_permissions')->where('role_id',$this->role)->whereIn('permission_id',$permissionIds)->delete();
        $this->assertNull($contexts->resolve($this->clinic,$one,$proof));
        $this->assertNotContains('10:00',$this->times($one,$proof));
        $this->assertNull($contexts->issue($this->clinic,$two));
    }
    public function testExpiredOrDifferentBrowserSessionProofIsIgnored(): void
    {
        $id=$this->book();$context=new AppointmentSlotEditContext($this->db);$proof=$context->issue($this->clinic,$id);
        $stored=session('appointment_slot_edit_contexts');$stored[$this->clinic.':'.$id]['expires_at']=time()-1;session()->set('appointment_slot_edit_contexts',$stored);
        $this->assertNotContains('10:00',$this->times($id,$proof));
        $fresh=$context->issue($this->clinic,$id);$this->assertContains('10:00',$this->times($id,$fresh));
        session()->remove('appointment_slot_edit_contexts');session()->destroy();$this->login();$this->assertNotContains('10:00',$this->times($id,$fresh));
    }
    public function testLegacyResourcesFollowSameAdvisoryExclusionBoundary(): void
    {
        $this->setting('dynamic_doctor_scheduling_enabled',false);$id=$this->book(['chair_name'=>'Legacy room']);
        $this->assertNotContains('10:00',$this->times($id,null,'Legacy room'));
        $proof=(new AppointmentSlotEditContext($this->db))->issue($this->clinic,$id);
        $this->assertContains('10:00',$this->times($id,$proof,'Legacy room'));
        $this->assertSame('Legacy room',$this->db->table('appointments')->where('id',$id)->get()->getRow('chair_name'));
        $this->assertNull($this->db->table('appointments')->where('id',$id)->get()->getRow('provider_user_id'));
    }
    public function testRoutedEditProofAllowsOnlyItsVerifiedAppointmentAndMalformedAdviceFailsClosed(): void
    {
        $id=$this->book();$date=$this->futureWorkingDate();$base='/appointment/available-time-slots?date='.$date.'&duration=30&provider_user_id='.$this->providers[0];
        $raw=$this->withSession(session()->get())->withHeaders([])->get($base.'&exclude_id='.$id);$raw->assertStatus(200);
        $decoded=json_decode($raw->response()->getBody(),true);$this->assertIsArray($decoded,$raw->response()->getBody());
        $this->assertNotContains('10:00',array_column($decoded,'value'));
        $edit=$this->withSession(session()->get())->withHeaders([])->get('/appointment/'.$id.'/edit');$edit->assertStatus(200);
        $this->assertSame(1,preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/',$edit->getBody(),$match));
        $config=json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
        $this->assertTrue($config['editing']??false);
        $this->assertTrue($config['reschedulable']??false);
        $this->assertSame('10:00',$config['originalTime']??null);
        $this->assertSame('10:00',$config['selectedTime']??null);
        $proof=$config['slotEditContext']??null;
        $this->assertIsString($proof);
        $this->assertSame(1,preg_match('/^[a-f0-9]{64}$/',$proof));
        $valid=$this->withSession(session()->get())->withHeaders([])->get($base.'&exclude_id='.$id.'&edit_context='.$proof);$valid->assertStatus(200);
        $this->assertContains('10:00',array_column(json_decode($valid->response()->getBody(),true),'value'));
        foreach(['exclude_id[]=1','exclude_id=1e2','exclude_id='.$id.'&edit_context[]=bad'] as $query){
            $response=$this->withSession(session()->get())->withHeaders([])->get($base.'&'.$query);$response->assertStatus(200);
            $this->assertNotContains('10:00',array_column(json_decode($response->response()->getBody(),true),'value'));
        }
    }

    public function testLegacyForgedChairAdviceReturns422AndEmptyChairAggregateTracksFreeResourceSet(): void
    {
        $this->setting('dynamic_doctor_scheduling_enabled',false);
        $this->setting('booking_chair_count',2);
        $this->setting('booking_chair_names',['Chair 1','Chair 2']);
        $date=$this->futureWorkingDate();
        $service=new AppointmentSchedulingService($this->db);

        // Forged/unconfigured chair advice fails 422 INVALID_CHAIR matching write path
        $forgedAdvice=$this->withSession(session()->get())->withHeaders([])->get('/appointment/available-time-slots?date='.$date.'&duration=30&chair_name=Forged+Chair');
        $forgedAdvice->assertStatus(422);
        $forgedJson=json_decode($forgedAdvice->response()->getBody(),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('INVALID_CHAIR',$forgedJson['code']??null);
        $this->assertSame([],$service->availableSlots($this->clinic,$date,30,null,null,'Forged Chair'));

        $forgedWrite=$service->createForClinic($this->clinic,$this->payload(['chair_name'=>'Forged Chair']),$this->actor);
        $this->assertFalse($forgedWrite['success']);
        $this->assertSame('INVALID_CHAIR',$forgedWrite['code']);

        // Two sequential overlaps on Chair 1 leave Chair 2 free for a 60m slot at 10:00
        $first=$service->createForClinic($this->clinic,$this->payload(['chair_name'=>'Chair 1','appointment_time'=>'10:00','duration'=>30]),$this->actor);
        $second=$service->createForClinic($this->clinic,$this->payload(['chair_name'=>'Chair 1','appointment_time'=>'10:30','duration'=>30]),$this->actor);
        $this->assertTrue($first['success']);$this->assertTrue($second['success']);

        $aggregate=$service->availableSlots($this->clinic,$date,60);
        $byTime=array_column($aggregate,null,'value');
        $this->assertArrayHasKey('10:00',$byTime);
        $this->assertSame(1,$byTime['10:00']['remaining_capacity']);
        $this->assertSame(2,$byTime['10:00']['chair_capacity']);

        // Conservative unknown legacy blocking: an unconfigured/retired chair booking at 10:00 blocks remaining Chair 2
        $legacy=$this->payload(['chair_name'=>'Retired Historical Chair','appointment_time'=>'10:00','duration'=>30]);
        unset($legacy['provider_user_id']);
        $legacy+=['clinic_id'=>$this->clinic,'appointment_id'=>'U'.bin2hex(random_bytes(8)),'created_by'=>$this->actor];
        $this->db->table('appointments')->insert($legacy);
        $blockedAggregate=$service->availableSlots($this->clinic,$date,60);
        $this->assertArrayNotHasKey('10:00',array_column($blockedAggregate,null,'value'));
    }

    public function testNonAjaxStoreAndUpdateValidationFlashSerializableErrorsWithout500(): void
    {
        $security=service('security');$hash=$security->getHash();$config=config('Security');
        $badCreate=$this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash])
            ->post('/appointment/store',['patient_id'=>$this->patient,'appointment_date'=>$this->futureWorkingDate(),'duration'=>30,'notes'=>'Preserved create note',$config->tokenName=>$hash]);
        $badCreate->assertRedirect();
        $this->assertIsArray(session('errors'));
        $this->assertArrayHasKey('appointment_time',session('errors'));
        $this->assertFalse(session('validation') instanceof \CodeIgniter\Validation\ValidationInterface);

        $id=$this->book();
        $badUpdate=$this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash])
            ->post('/appointment/'.$id.'/update',['patient_id'=>$this->patient,'appointment_date'=>$this->futureWorkingDate(),'duration'=>0,'appointment_type'=>'consultation','notes'=>'Preserved edit note',$config->tokenName=>$hash]);
        $badUpdate->assertRedirect();
        $this->assertIsArray(session('errors'));
        $this->assertArrayHasKey('appointment_time',session('errors'));
        $this->assertFalse(session('validation') instanceof \CodeIgniter\Validation\ValidationInterface);
    }

    public function testUnassignedAndLockedNotesOnlyEditsPreserveOriginalAssignments(): void
    {
        $date=$this->futureWorkingDate();
        $legacy=$this->payload(['appointment_date'=>$date,'appointment_time'=>'10:00']);
        unset($legacy['provider_user_id']);
        $legacy+=['clinic_id'=>$this->clinic,'chair_name'=>'Historical Chair','appointment_id'=>'L'.bin2hex(random_bytes(8)),'created_by'=>$this->actor];
        $this->db->table('appointments')->insert($legacy);
        $unassignedId=(int)$this->db->insertID();

        $edit=$this->withSession(session()->get())->withHeaders([])->get('/appointment/'.$unassignedId.'/edit');
        $edit->assertStatus(200);
        $this->assertSame(1,preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/',$edit->getBody(),$match));
        $config=json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('',$config['originalResource']);
        $this->assertSame('10:00',$config['originalTime']);

        $security=service('security');$hash=$security->getHash();$configSec=config('Security');
        $update=$this->withSession(session()->get())->withHeaders(['Cookie'=>$configSec->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash])
            ->post('/appointment/'.$unassignedId.'/update',[
                'patient_id'=>$this->patient,
                'appointment_type'=>'consultation',
                'provider_user_id'=>'',
                'appointment_date'=>$date,
                'duration'=>30,
                'appointment_time'=>'10:00',
                'notes'=>'Updated unassigned notes only',
                $configSec->tokenName=>$hash,
            ]);
        $update->assertRedirect();
        $row=$this->db->table('appointments')->where('id',$unassignedId)->get()->getRowArray();
        $this->assertNull($row['provider_user_id']);
        $this->assertSame('Updated unassigned notes only',$row['notes']);

        // Past locked visit: edit screen marks reschedulable=false and omits edit proof, while notes-only submit succeeds
        $this->db->table('appointments')->where('id',$unassignedId)->update(['appointment_date'=>'2020-01-01']);
        $lockedEdit=$this->withSession(session()->get())->withHeaders([])->get('/appointment/'.$unassignedId.'/edit');
        $lockedEdit->assertStatus(200);
        $this->assertSame(1,preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/',$lockedEdit->getBody(),$lockedMatch));
        $lockedConfig=json_decode($lockedMatch[1],true,512,JSON_THROW_ON_ERROR);
        $this->assertFalse($lockedConfig['reschedulable']);
        $this->assertNull($lockedConfig['slotEditContext']);
    }
}
