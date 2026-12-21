<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Services\AppointmentSchedulingService;
use App\Services\AppointmentSlotEditContext;
use Tests\Support\ScheduleImpactFixture;

final class PR2SlotAdviceReviewTest extends ScheduleImpactFixture
{
    private function book(array $extra=[]): int
    {
        $result=(new AppointmentSchedulingService($this->db))->createForClinic($this->clinic,$this->payload($extra),$this->actor);
        $this->assertTrue($result['success'],json_encode($result)); return (int)$result['id'];
    }
    private function times(?int $exclude=null,?string $proof=null,?string $chair=null): array
    {
        $times=array_column((new AppointmentSchedulingService($this->db))->availableSlots($this->clinic,$this->futureWorkingDate(),30,$this->providers[0],$exclude,$chair,$proof,$this->room),'value');
        $this->assertContains('10:30',$times);
        return $times;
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
    private function historicalVisit(string $chair): int
    {
        $this->db->table('appointments')->insert($this->payload([
            'clinic_id'=>$this->clinic, 'appointment_id'=>'L'.bin2hex(random_bytes(8)), 'created_by'=>$this->actor,
            'chair_name'=>$chair, 'provider_user_id'=>null, 'room_id'=>null, 'room_name_snapshot'=>null,
        ]));
        return (int)$this->db->insertID();
    }

    public function testLegacyResourcesFollowSameAdvisoryExclusionBoundary(): void
    {
        $this->setting('dynamic_doctor_scheduling_enabled',false);$id=$this->historicalVisit('Legacy room');
        $this->assertNotContains('10:00',$this->times($id,null,'Legacy room'));
        $proof=(new AppointmentSlotEditContext($this->db))->issue($this->clinic,$id);
        $this->assertContains('10:00',$this->times($id,$proof,'Legacy room'));
        $this->assertSame('Legacy room',$this->db->table('appointments')->where('id',$id)->get()->getRow('chair_name'));
        $this->assertNull($this->db->table('appointments')->where('id',$id)->get()->getRow('provider_user_id'));
    }
    public function testRoutedEditProofAllowsOnlyItsVerifiedAppointmentAndMalformedAdviceFailsClosed(): void
    {
        $id=$this->book();$date=$this->futureWorkingDate();$base='/appointment/available-time-slots?date='.$date.'&duration=30&provider_user_id='.$this->providers[0].'&room_id='.$this->room;
        $raw=$this->withSession(session()->get())->withHeaders([])->get($base.'&exclude_id='.$id);$raw->assertStatus(200);
        $decoded=json_decode($raw->response()->getBody(),true);$this->assertIsArray($decoded,$raw->response()->getBody());
        $this->assertContains('10:30',array_column($decoded,'value'));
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
            $times=array_column(json_decode($response->response()->getBody(),true),'value');
            $this->assertContains('10:30',$times);
            $this->assertNotContains('10:00',$times);
        }
    }

    public function testAdviceAndWritesRequireActiveLocalRoomAndRespectIndependentCapacity(): void
    {
        $service=new AppointmentSchedulingService($this->db);
        $date=$this->futureWorkingDate();
        [$doctor,$other]=$this->providers;
        $url='/appointment/available-time-slots?date='.$date.'&duration=30&provider_user_id='.$doctor;
        $this->assertContains('10:00',$this->times());
        $forged=$this->withSession(session()->get())->withHeaders([])->get(
            '/appointment/available-time-slots?date='.$date.'&duration=30&chair_name=Forged+Chair&room_id='.$this->room
        );
        $forged->assertStatus(422);
        $this->assertSame('INVALID_CHAIR',json_decode($forged->response()->getBody(),true)['code']);
        $this->assertSame([],$service->availableSlots($this->clinic,$date,30,chairName:'Forged Chair',roomId:$this->room));
        $badChair=$service->createForClinic($this->clinic,$this->payload(['chair_name'=>['Forged Chair']]),$this->actor);
        $this->assertFalse($badChair['success']);
        $this->assertSame('INVALID_CHAIR',$badChair['code']);
        $invalid=[null];
        foreach ([[$this->otherClinic,1],[$this->clinic,0]] as [$clinic,$active]) {
            $this->db->table('clinic_rooms')->insert(['clinic_id'=>$clinic,'name'=>'Unavailable','is_active'=>$active]);
            $invalid[]=(int)$this->db->insertID();
        }
        foreach ($invalid as $room) {
            $response=$this->withSession(session()->get())->withHeaders([])->get($url.($room===null?'':'&room_id='.$room));
            $response->assertStatus(422);
            $this->assertSame('RESOURCE_UNAVAILABLE',json_decode($response->response()->getBody(),true)['code']);
            $this->assertSame([],$service->availableSlots($this->clinic,$date,30,$doctor,roomId:$room));
            $payload=$this->payload(['room_id'=>$room,'chair_name'=>'Forged Chair']);
            if ($room===null) unset($payload['room_id']);
            $result=$service->createForClinic($this->clinic,$payload,$this->actor);
            $this->assertFalse($result['success']);
            $this->assertSame($room===null?'ROOM_REQUIRED':'ROOM_NOT_AVAILABLE',$result['code']);
        }
        $this->assertSame(0,$this->db->table('appointments')->where('clinic_id',$this->clinic)->countAllResults());
        $this->db->table('clinic_rooms')->insert(['clinic_id'=>$this->clinic,'name'=>'Second','is_active'=>1]);
        $second=(int)$this->db->insertID();
        $this->book();
        $this->book(['appointment_time'=>'10:30']);
        $slots=fn(int $provider,int $room)=>array_column(
            $service->availableSlots($this->clinic,$date,60,$provider,roomId:$room),null,'value'
        );
        foreach ([[$doctor,$second],[$other,$this->room]] as [$provider,$room]) {
            $busy=$slots($provider,$room);
            $this->assertArrayHasKey('11:00',$busy);
            $this->assertArrayNotHasKey('10:00',$busy);
            $result=$service->createForClinic($this->clinic,$this->payload([
                'provider_user_id'=>$provider,'room_id'=>$room,'duration'=>60,
            ]),$this->actor);
            $this->assertFalse($result['success']);
            $this->assertSame('SLOT_UNAVAILABLE',$result['code']);
        }
        $free=$slots($other,$second);
        $this->assertArrayHasKey('10:00',$free);
        $this->assertSame($other,$free['10:00']['provider_user_id']);
        $this->assertSame($second,$free['10:00']['room_id']);
        $this->assertSame(1,$free['10:00']['remaining_capacity']);
        $this->assertSame(1,$free['10:00']['chair_capacity']);
        $this->historicalVisit('Retired Historical Chair');
        $blocked=$slots($other,$second);
        $this->assertArrayNotHasKey('10:00',$blocked);
        $this->assertArrayHasKey('10:30',$blocked);
    }

    public function testBookingFormsRejectStaleClinicBeforeDraftIssuance(): void
    {
        $field = static function ($page): string {
            $page->assertStatus(200);
            $doc = new \DOMDocument();
            self::assertTrue($doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR));
            $nodes = (new \DOMXPath($doc))->query(
                "//form[contains(@class,'booking-form')]//input[@name='rendered_context']"
            );
            self::assertSame(1, $nodes->length);
            return $nodes->item(0)->getAttribute('value');
        };

        $before = $field($this->get('/appointment/create'));
        self::assertSame(\App\Libraries\StudioContext::marker(), $before);
        self::assertTrue($this->db->transBegin());
        try {
            // Same authorized operator, different membership. A permission denial would mask the bug.
            $name = $this->prefix . '_second';
            self::assertTrue($this->db->table('roles')->insert([
                'name'=>$name, 'slug'=>$name, 'clinic_id'=>$this->otherClinic, 'is_active'=>1,
                'is_system'=>0, 'created_by'=>$this->actor,
            ]));
            $otherRole = (int) $this->db->insertID();
            $permissions = $this->db->table('role_permissions')->select('permission_id, granted')
                ->where('role_id', $this->role)->get()->getResultArray();
            foreach ($permissions as $grant) {
                self::assertTrue($this->db->table('role_permissions')->insert(['role_id'=>$otherRole] + $grant));
            }
            $this->membership($this->actor, $this->otherClinic, $otherRole);
            session()->set([
                'active_clinic_id'=>$this->otherClinic, 'active_clinic_role_id'=>$otherRole,
                'active_clinic_membership_id'=>(int) $this->db->insertID(),
            ]);
            $current = $field($this->withSession()->withHeaders([])->get('/appointments/create'));
            self::assertNotSame($before, $current);
            $token = config('Security');
            foreach (['appointment', 'appointments'] as $route) {
                foreach ([false, true] as $ajax) {
                    $hash = csrf_hash();
                    $headers = ['Cookie'=>$token->cookieName.'='.$hash, $token->headerName=>$hash];
                    if ($ajax) {
                        $headers += ['X-Requested-With'=>'XMLHttpRequest', 'X-Studio-Context'=>$current];
                    }
                    $reply = $this->withSession()->withHeaders($headers)->post('/'.$route.'/store', [
                        'rendered_context'=>$before, 'notes'=>'Old clinic draft', $token->tokenName=>$hash,
                    ]);
                    if ($ajax) {
                        $reply->assertStatus(403);
                        $error = json_decode($reply->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
                        self::assertSame('tenant_context_changed', $error['error']['code'] ?? null, json_encode($error));
                    } else {
                        $reply->assertStatus(303);
                        self::assertSame(base_url('clinic/select'), $reply->getRedirectUrl());
                    }
                    self::assertStringNotContainsString('Old clinic draft', serialize(session()->get()));
                    self::assertSame($this->otherClinic, session('active_clinic_id'));
                }
            }
            self::assertSame(0, $this->db->table('appointments')
                ->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->countAllResults());
        } finally {
            self::assertTrue($this->db->transRollback());
        }
    }

    public function testNonAjaxStoreAndUpdateValidationFlashSerializableErrorsWithout500(): void
    {
        $security=service('security');$hash=$security->getHash();$config=config('Security');
        $badCreate=$this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash])
            ->post('/appointment/store', [
                'rendered_context' => \App\Libraries\StudioContext::marker(),
                'patient_id'=>$this->patient, 'appointment_date'=>$this->futureWorkingDate(),
                'duration'=>30, 'notes'=>'Preserved create note', $config->tokenName=>$hash,
            ]);
        $badCreate->assertRedirect();
        $bookingQuery = parse_url($badCreate->getRedirectUrl(), PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', $bookingQuery);
        self::assertSame(base_url('appointment/create?'.$bookingQuery), $badCreate->getRedirectUrl());
        self::assertNull(old('notes'));
        $this->assertFalse(session('validation') instanceof \CodeIgniter\Validation\ValidationInterface);

        $id = $this->book();
        $form = $this->reviewedForm("appointment/$id");
        $invalid = $form + $this->payload(['duration'=>0, 'notes'=>'Preserved edit note']);
        unset($invalid['appointment_time']);
        $badUpdate = $this->submitEdit($id, $invalid);
        $badUpdate->assertRedirect();
        $query = parse_url($badUpdate->getRedirectUrl(), PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^retry=[0-9a-f]{32}$/D', $query);
        self::assertIsString(serialize(session()->get()));
        $page = $this->withSession()->withHeaders([])->get("/appointment/$id/edit?$query");
        $page->assertStatus(200);
        self::assertTrue($page->seeXPath('//section[@role="alert" and @autofocus]//a[@href="#appointmentTime"]'));
        self::assertTrue($page->seeXPath('//select[@id="duration" and @aria-invalid="true"]'));
        self::assertStringContainsString('Preserved edit note', $page->getBody());
        self::assertStringNotContainsString('Preserved create note', $page->getBody());

        $booking = $this->withSession()->withHeaders([])->get("/appointment/create?$bookingQuery");
        $booking->assertStatus(200);
        self::assertTrue($booking->seeXPath('//select[@id="appointmentTime" and @aria-invalid="true"]'));
        self::assertStringContainsString('Preserved create note', $booking->getBody());
        self::assertStringNotContainsString('Preserved edit note', $booking->getBody());
    }

    private function submitEdit(int $id, array $fields, bool $ajax = false)
    {
        $config = config('Security');
        $hash = csrf_hash();
        $headers = ['Cookie'=>$config->cookieName . '=' . $hash, $config->headerName=>$hash];
        if ($ajax) $headers['X-Requested-With'] = 'XMLHttpRequest';
        return $this->withSession()->withHeaders($headers)
            ->post("/appointment/$id/update", $fields + [$config->tokenName=>$hash]);
    }

    public function testRoutedStaleNotesAndScheduleCannotOverwriteTheReviewedVisit(): void
    {
        $id = $this->book();
        $path = "appointment/$id";
        $first = $this->reviewedForm($path);
        $second = $this->reviewedForm($path);
        $draft = $second + $this->payload(['notes'=>'Unsubmitted note', 'appointment_time'=>'12:00']);
        $invalid = $this->submitEdit($id, ['duration'=>0] + $draft);
        $pending = parse_url($invalid->getRedirectUrl(), PHP_URL_QUERY);
        $this->submitEdit($id, $first + $this->payload(['notes'=>'Saved first', 'appointment_time'=>'11:00']))
            ->assertRedirectTo(base_url($path));
        $row = fn() => $this->db->table('appointments')->where(['id'=>$id, 'clinic_id'=>$this->clinic])->get()->getRowArray();
        $saved = $row();
        self::assertSame('11:00:00', $saved['appointment_time']);
        self::assertSame('Saved first', $saved['notes']);

        $conflict = $this->submitEdit($id, $draft);
        $conflict->assertRedirect();
        $retry = parse_url($conflict->getRedirectUrl(), PHP_URL_QUERY);
        self::assertNotSame($pending, $retry);
        foreach ([$pending, $retry] as $query) {
            session()->set('_ci_old_input', ['post'=>['notes'=>'Other tab', 'appointment_time'=>'13:00']]);
            $page = $this->withSession()->withHeaders([])->get("/$path/edit?$query");
            $page->assertStatus(200);
            self::assertTrue($page->seeXPath('//section[@role="alert" and @autofocus]'));
            self::assertStringContainsString(lang('AppointmentEdit.changed'), $page->getBody());
            self::assertStringContainsString('Saved first', $page->getBody());
            self::assertStringContainsString('"selectedTime":"11:00"', $page->getBody());
            self::assertStringNotContainsString('Unsubmitted note', $page->getBody());
            self::assertStringNotContainsString('Other tab', $page->getBody());
        }
        $latest = $this->reviewedForm($path);
        self::assertNotSame($first, $latest);
        foreach ([$first, [], ['record_revision'=>['bad']]] as $proof) {
            $failure = $this->submitEdit($id, $proof + $this->payload(['appointment_time'=>'11:00', 'notes'=>'Late edit']), true);
            $failure->assertStatus(409);
            $body = json_decode($failure->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('RECORD_CHANGED', $body['code']);
            self::assertTrue($body['requires_review']);
        }
        self::assertSame($saved, $row());
        self::assertSame(1, $this->db->table('activity_logs')->where([
            'clinic_id'=>$this->clinic, 'entity_type'=>'appointment', 'entity_id'=>$id, 'action'=>'update',
        ])->countAllResults());
        $this->submitEdit($id, $latest + $this->payload(['appointment_time'=>'11:00', 'notes'=>'Reviewed again', 'status'=>'completed']))
            ->assertRedirectTo(base_url($path));
        self::assertSame('Reviewed again', $row()['notes']);
        self::assertSame('scheduled', $row()['status']);
    }

    public function testUnassignedAndLockedNotesOnlyEditsPreserveOriginalAssignments(): void
    {
        $date=$this->futureWorkingDate();
        $unassignedId=$this->historicalVisit('Historical Chair');

        $edit=$this->withSession(session()->get())->withHeaders([])->get('/appointment/'.$unassignedId.'/edit');
        $edit->assertStatus(200);
        $this->assertSame(1,preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/',$edit->getBody(),$match));
        $config=json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('',$config['originalResource']);
        $this->assertSame('10:00',$config['originalTime']);

        $form = $this->reviewedForm("appointment/$unassignedId");
        $security=service('security');$hash=$security->getHash();$configSec=config('Security');
        $update=$this->withSession(session()->get())->withHeaders(['Cookie'=>$configSec->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash])
            ->post('/appointment/'.$unassignedId.'/update',$form + [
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

        $this->assertNull($row['room_id']);
        $this->assertNull($row['room_name_snapshot']);
        $this->assertSame('Historical Chair',$row['chair_name']);

        // Elapsed time alone does not lock an ordinary correction.
        $this->db->table('appointments')->where('id',$unassignedId)->update(['appointment_date'=>'2020-01-01']);
        $elapsed=$this->withSession(session()->get())->withHeaders([])->get('/appointment/'.$unassignedId.'/edit');
        $elapsed->assertStatus(200);
        $this->assertSame(1,preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/',$elapsed->getBody(),$match));
        $past=json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
        $this->assertTrue($past['reschedulable']);
        $this->assertSame($unassignedId,(new AppointmentSlotEditContext($this->db))->resolve($this->clinic,$unassignedId,$past['slotEditContext']));
        $this->db->table('appointments')->where('id',$unassignedId)->update(['status'=>'completed']);
        $lockedEdit=$this->withSession(session()->get())->withHeaders([])->get('/appointment/'.$unassignedId.'/edit');
        $lockedEdit->assertStatus(200);
        $this->assertSame(1,preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/',$lockedEdit->getBody(),$lockedMatch));
        $lockedConfig=json_decode($lockedMatch[1],true,512,JSON_THROW_ON_ERROR);
        $this->assertFalse($lockedConfig['reschedulable']);
        $this->assertNull($lockedConfig['slotEditContext']);
    }
}
