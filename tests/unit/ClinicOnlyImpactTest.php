<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Services\{ScheduleImpactService, ClinicSchedulingSettings, ProviderScheduleService};
use CodeIgniter\Database\{BaseConnection, BaseBuilder, BaseResult};
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\I18n\Time;

/** Mocked SQL replies only: verifies semantic digests, compliance and retained exact snapshots. */
final class ClinicOnlyImpactTest extends CIUnitTestCase
{
    private BaseConnection $memoryDb;
    private array $rooms;
    private array $appointments;
    private string $mode;
    private array $review;

    protected function setUp(): void
    {
        parent::setUp();
        Time::setTestNow('2026-12-02 08:00:00','UTC');
        $this->mode='clinic_only';
        $this->review=[];
        $this->rooms=[['id'=>31,'clinic_id'=>7,'is_active'=>1,'name'=>'Room original'],['id'=>91,'clinic_id'=>8,'is_active'=>1,'name'=>'Foreign']];
        $this->appointments=[['id'=>40,'clinic_id'=>7,'patient_id'=>5,'appointment_date'=>'2026-12-02','appointment_time'=>'10:00:00','duration'=>30,
            'provider_user_id'=>11,'room_id'=>31,'room_name_snapshot'=>'Room snapshot','chair_name'=>'Doctor snapshot','status'=>'scheduled','notes'=>'']];
        $this->memoryDb=$this->createMock(BaseConnection::class);
        $this->memoryDb->method('fieldExists')->willReturn(true);
        $this->memoryDb->method('tableExists')->willReturnCallback(fn($t)=>in_array($t,['clinic_rooms','clinic_provider_profiles'],true));
        $this->memoryDb->method('query')->willReturnCallback(function ($sql,$params=[]) {
            if (str_contains($sql,'FROM clinic_rooms')) return $this->rowsResult(array_values(array_filter($this->rooms,fn($r)=>$r['clinic_id']===$params[0])));
            if (str_contains($sql,'FROM appointments')) return $this->rowsResult($this->appointments);
            if (str_contains($sql,'FROM clinics')) return $this->rowsResult([['id'=>7,'status'=>'active']]);
            if (str_contains($sql,'FROM settings')) return $this->rowsResult([['setting_key'=>'scheduling_mode','setting_value'=>$this->mode,'setting_type'=>'string']]);
            return $this->rowsResult([]);
        });
        $this->memoryDb->method('table')->willReturnCallback(function ($table) {
            $builder=$this->getMockBuilder(BaseBuilder::class)->disableOriginalConstructor()->onlyMethods(['select','where','whereIn','orderBy','get'])->getMock();
            $filters=[];
            foreach (['select','whereIn','orderBy'] as $method) $builder->method($method)->willReturnSelf();
            $builder->method('where')->willReturnCallback(function ($key,$value=null) use ($builder,&$filters) { foreach (is_array($key)?$key:[$key=>$value] as $k=>$v) $filters[$k]=$v;return $builder; });
            $builder->method('get')->willReturnCallback(function () use ($table,&$filters) {
                if ($table==='clinic_provider_profiles') return $this->rowsResult([]);
                if (($filters['setting_key']??null)==='timezone') return $this->rowsResult([['setting_value'=>'UTC','setting_type'=>'string']]);
                if (($filters['setting_key']??null)==='scheduling_mode') return $this->rowsResult([['setting_value'=>$this->mode,'setting_type'=>'string']]);
                if (isset($filters['setting_key'])) return $this->rowsResult([]);
                return $this->rowsResult([['setting_key'=>'scheduling_mode','setting_value'=>$this->mode,'setting_type'=>'string']]);
            });
            return $builder;
        });
    }
    protected function tearDown(): void { Time::setTestNow();parent::tearDown(); }
    private function rowsResult(array $rows): BaseResult
    {
        $result=$this->createMock(BaseResult::class);
        $result->method('getResultArray')->willReturn($rows);$result->method('getRowArray')->willReturn($rows[0]??null);return $result;
    }
    private function service(): ScheduleImpactService
    {
        $service=$this->getMockBuilder(ScheduleImpactService::class)->disableOriginalConstructor()->onlyMethods(['getLatestAuditRecord'])->getMock();
        $service->method('getLatestAuditRecord')->willReturnCallback(fn()=> $this->review);
        foreach (['db'=>$this->memoryDb,'clinicSettings'=>new ClinicSchedulingSettings($this->memoryDb),'scheduleService'=>$this->createMock(ProviderScheduleService::class)] as $key=>$value) {
            (new \ReflectionProperty(ScheduleImpactService::class,$key))->setValue($service,$value);
        }
        return $service;
    }
    private function digest(ScheduleImpactService $service): string { return $service->computeStateDigest($this->memoryDb,7,new \DateTimeImmutable('2026-12-02 08:00:00',new \DateTimeZone('UTC'))); }
    private function configurationDigest(ScheduleImpactService $service): string { return (new \ReflectionMethod(ScheduleImpactService::class,'configurationDigest'))->invoke($service,7); }

    public function testStateAndRetentionConfigurationDigestsBindModeRoomAndAssignmentWithoutForeignRoomLeakage(): void
    {
        $service=$this->service(); $initial=$this->digest($service);$config=$this->configurationDigest($service);
        $this->rooms[1]['name']='Foreign change';
        self::assertSame($initial,$this->digest($service));self::assertSame($config,$this->configurationDigest($service));
        foreach (['name'=>'Renamed','is_active'=>0] as $key=>$value) {
            $old=$this->rooms[0][$key];$this->rooms[0][$key]=$value;
            self::assertNotSame($initial,$this->digest($service));self::assertNotSame($config,$this->configurationDigest($service));
            $this->rooms[0][$key]=$old;
        }
        $this->appointments[0]['room_id']=32;self::assertNotSame($initial,$this->digest($service));
        $this->appointments[0]['room_id']=31;$this->mode='advanced';
        self::assertNotSame($initial,$this->digest($service));self::assertNotSame($config,$this->configurationDigest($service));
    }

    public function testRetainedExceptionRequiresExactRoomSnapshotAndConfiguration(): void
    {
        $service=$this->service();
        $item=$this->appointments[0];$item['appointment_id']=40;$item['stored_appointment_time']=$item['appointment_time'];$item['scheduling_mode']='clinic_only';
        $this->review=['configuration_digest'=>$this->configurationDigest($service),'affected_items'=>[$item],
            'dispositions'=>[40=>['action'=>'retain','reason'=>'Owner reviewed']], 'review_id'=>'synthetic','actor_user_id'=>42,'applied_at'=>'2026-12-02 08:00:00'];
        self::assertArrayHasKey(40,$service->getRetainedExceptions(7));
        foreach (['room_id'=>32,'room_name_snapshot'=>'Changed','appointment_time'=>'10:00:01'] as $key=>$value) {
            $old=$this->appointments[0][$key];$this->appointments[0][$key]=$value;
            self::assertSame([],$service->getRetainedExceptions(7));$this->appointments[0][$key]=$old;
        }
        $this->rooms[0]['is_active']=0;self::assertSame([],$service->getRetainedExceptions(7));
        $this->rooms[0]['is_active']=1;$this->mode='advanced';self::assertSame([],$service->getRetainedExceptions(7));
    }

    public function testClinicOnlyComplianceUsesEligibilityBookabilityAndActiveRoomButRetainsAdvancedLeave(): void
    {
        $service=$this->service();
        $users=[11=>['id'=>11,'active'=>1,'membership_status'=>'active','role_is_active'=>1,'role_slug'=>'doctor','role_clinic_id'=>7,'is_doctor'=>1]];
        $profiles=[11=>['is_bookable'=>true,'is_clinician'=>false,'weekly_hours'=>[],'exceptions'=>['2026-12-02'=>[]]]];
        $hours=['start'=>'09:00','end'=>'17:00','days'=>['wednesday']];
        $evaluate=function ($mode='clinic_only') use ($service,&$users,&$profiles,$hours) {
            return (new \ReflectionMethod(ScheduleImpactService::class,'evaluateAppointmentCompliance'))->invoke($service,$this->memoryDb,7,$this->appointments[0],$hours,true,[],null,null,new \DateTimeZone('UTC'),$users,$profiles,$mode,array_column($this->rooms,null,'id'),true);
        };
        self::assertTrue($evaluate()['compliant']);self::assertFalse($evaluate('advanced')['compliant']);
        $profiles[11]['is_bookable']=false;self::assertSame('PROVIDER_NOT_BOOKABLE',$evaluate()['code']);$profiles[11]['is_bookable']=true;
        $users[11]['role_clinic_id']=8;self::assertSame('PROVIDER_INACTIVE_OR_INVALID',$evaluate()['code']);$users[11]['role_clinic_id']=7;
        foreach ([null,91,999] as $room) { $this->appointments[0]['room_id']=$room;self::assertSame('ROOM_NOT_AVAILABLE',$evaluate()['code']); }
        $this->appointments[0]['room_id']=31;$this->rooms[0]['is_active']=0;self::assertSame('ROOM_NOT_AVAILABLE',$evaluate()['code']);
    }
}
