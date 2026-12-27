<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Libraries\ApiRuntimeContext;
use App\Libraries\BookingPatient;
use App\Services\{AppointmentSchedulingService, ClinicSchedulingSettings, ClinicScheduleAvailabilityService, ClinicRoomDirectoryService, ProviderDirectoryService, PermissionService, ScheduleImpactService};
use CodeIgniter\Database\{BaseConnection, BaseBuilder, BaseResult};
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;

/** Mock connection/in-memory rows only. No SQL server, HTTP, schema execution or services. */
final class ClinicOnlyBookingTest extends CIUnitTestCase
{
    private BaseConnection $memoryDb;
    private array $rows;
    private array $queries;
    private array $writes;
    private array $settings;
    private int $timezoneReads = 0;
    private bool $commitFails = false;
    private bool $eligible = true;
    private bool $failReservations = false;
    private bool $schemaReady = true;
    private array $rooms;

    protected function setUp(): void
    {
        parent::setUp();
        Time::setTestNow('2026-12-02 08:00:00', 'UTC');
        ApiRuntimeContext::clear();
        $this->rows = $this->queries = $this->writes = [];
        $this->rooms = [['id'=>31,'clinic_id'=>7,'name'=>'Room original','is_active'=>1]];
        $this->settings = ['scheduling_mode'=>'clinic_only','dynamic_doctor_scheduling_enabled'=>'1','timezone'=>'UTC',
            'working_hours_start'=>'09:00','working_hours_end'=>'17:00','working_days'=>['wednesday','thursday']];
        $settings = $this->getMockBuilder(\App\Services\SettingsService::class)
            ->disableOriginalConstructor()->onlyMethods(['get'])->getMock();
        $settings->method('get')->willReturnCallback(fn ($key, $default = null) => $this->settings[$key] ?? $default);
        \Config\Services::injectMock('settings', $settings);
        $this->memoryDb = $this->createMock(ClinicOnlyMemoryConnection::class);
        $this->memoryDb->transDepth = 0;
        $this->memoryDb->method('transBegin')->willReturnCallback(function () { $this->memoryDb->transDepth = 1; return true; });
        $this->memoryDb->method('transCommit')->willReturnCallback(function () {
            if ($this->commitFails) return false;
            $this->memoryDb->transDepth = 0;
            return true;
        });
        $this->memoryDb->method('transRollback')->willReturnCallback(function () {
            $this->memoryDb->transDepth = 0;
            if ($this->commitFails) $this->rows = $this->writes = [];
            return true;
        });
        $this->memoryDb->method('transStatus')->willReturn(true);
        $this->memoryDb->method('fieldExists')->willReturn(true);
        $this->memoryDb->method('tableExists')->willReturn(false);
        $this->memoryDb->method('insertID')->willReturn(50);
        $this->memoryDb->method('query')->willReturnCallback(function ($sql, $params = []) {
            $this->queries[] = [$sql,$params];
            $data = [];
            if (str_starts_with($sql, 'test-reservations:')) {
                $filters=json_decode(substr($sql,18,-11),true);
                return $this->rowsResult(array_values(array_filter($this->rows,fn($row)=>
                    $row['clinic_id']===$filters['clinic_id'] && $row['appointment_date']===$filters['appointment_date']
                    && !in_array($row['status'],$filters['not_status'],true) && $row['id']!==($filters['id !=']??0))));
            }
            if (str_contains($sql,'FROM clinics')) $data = [['id'=>7,'status'=>'active']];
            elseif (str_contains($sql,'FROM patients')) $data = [['id'=>5,'status'=>'active','first_name'=>'Synthetic','last_name'=>'Patient']];
            elseif (str_contains($sql,'FROM clinic_rooms')) $data = array_values(array_filter($this->rooms, fn($r) => $r['clinic_id']===$params[0] && $r['id']===$params[1]));
            elseif (str_contains($sql,'SELECT * FROM appointments')) $data = array_values(array_filter($this->rows, fn($r) => $r['id']===$params[0] && $r['clinic_id']===$params[1]));
            elseif (str_contains($sql,'SELECT provider_user_id FROM appointments')) $data = $this->rows;
            elseif (str_contains($sql,'FROM appointments')) {
                $data = array_values(array_filter($this->rows, function ($r) use ($params,$sql) {
                    return $r['clinic_id']===$params[0] && $r['appointment_date']===$params[1]
                        && !in_array($r['status'],['cancelled','no_show'],true)
                        && ($r['provider_user_id']===null || $r['provider_user_id']===$params[2]
                            || (str_contains($sql,'room_id = ?') && ($r['room_id']===null || $r['room_id']===$params[3])))
                        && (!str_contains($sql,'id != ?') || $r['id']!==end($params));
                }));
            } elseif (str_contains($sql,'COUNT(*)')) $data = [['c'=>0]];
            return $this->rowsResult($data);
        });
        $this->memoryDb->method('table')->willReturnCallback(function ($table) {
            $builder = $this->getMockBuilder(BaseBuilder::class)->disableOriginalConstructor()
                ->onlyMethods(['getCompiledSelect','select','where','whereNotIn','groupStart','groupEnd','orWhere','get','insert','update'])->getMock();
            $filters = []; $resourceIds = [];
            $builder->method('select')->willReturnSelf();
            $builder->method('getCompiledSelect')->willReturnCallback(function () use (&$filters) {
                return 'test-reservations:'.json_encode($filters);
            });
            foreach (['groupStart','groupEnd'] as $method) $builder->method($method)->willReturnSelf();
            $builder->method('where')->willReturnCallback(function ($key,$value=null) use ($builder,&$filters,&$resourceIds) {
                foreach (is_array($key)?$key:[$key=>$value] as $k=>$v) {
                    if ($k==='provider_user_id') $resourceIds[$k]=$v; else $filters[$k]=$v;
                }
                return $builder;
            });
            $builder->method('orWhere')->willReturnCallback(function ($key,$value=null) use ($builder,&$resourceIds) { $resourceIds[$key]=$value; return $builder; });
            $builder->method('whereNotIn')->willReturnCallback(function ($key,$value) use ($builder,&$filters) { $filters['not_'.$key]=$value; return $builder; });
            $builder->method('get')->willReturnCallback(function () use ($table,&$filters,&$resourceIds) {
                if ($table==='appointments' && $this->failReservations) throw new \RuntimeException('Unavailable');
                if ($table==='settings') {
                    $key=$filters['setting_key'];
                    if ($key === 'timezone') ++$this->timezoneReads;
                    if (!array_key_exists($key,$this->settings)) return $this->rowsResult([]);
                    $value=$this->settings[$key];
                    return $this->rowsResult([['setting_value'=>is_array($value)?json_encode($value):$value,'setting_type'=>is_array($value)?'json':'string']]);
                }
                $rows=$table==='clinic_rooms'?$this->rooms:$this->rows;
                return $this->rowsResult(array_values(array_filter($rows,function ($r) use (&$filters,&$resourceIds) {
                    foreach ($filters as $k=>$v) {
                        if ($k==='not_status') { if (in_array($r['status'],$v,true)) return false; }
                        elseif ($k==='id !=') { if ($r['id']===$v) return false; }
                        elseif (($r[$k]??null)!==$v) return false;
                    }
                    if (!$resourceIds) return true;
                    return ($r['provider_user_id']??null)===($resourceIds['provider_user_id']??null)
                        || $r['provider_user_id']===null
                        || (isset($resourceIds['room_id']) && ($r['room_id']===null || $r['room_id']===$resourceIds['room_id']));
                })));
            });
            $builder->method('insert')->willReturnCallback(function ($data) use ($table) { $this->writes[]=[$table,$data]; $this->rows[]=$data+['id'=>50]; return true; });
            $builder->method('update')->willReturnCallback(function ($data) use ($table,&$filters) { $this->writes[]=[$table,$data]; foreach ($this->rows as &$row) if ($row['id']===$filters['id']) $row=array_replace($row,$data); return true; });
            return $builder;
        });
    }

    protected function tearDown(): void
    {
        \Config\Services::resetSingle('settings');
        Time::setTestNow();
        ApiRuntimeContext::clear();
        parent::tearDown();
    }

    public function testClinicTimeFormatChangesOnlySlotDisplay(): void
    {
        $service = $this->service();
        foreach (['1:00 PM', '13:00'] as $display) {
            $slots = $service->availableSlots(7, '2026-12-02', 30, 11, roomId: 31);
            $byTime = array_column($slots, null, 'value');
            self::assertSame('13:00', $byTime['13:00']['value']);
            self::assertSame($display, $byTime['13:00']['display']);
            $this->settings['time_format'] = '24';
        }
    }
    private function rowsResult(array $data): BaseResult
    {
        $result=$this->createMock(BaseResult::class);
        $result->method('getRowArray')->willReturn($data[0]??null);
        $result->method('getResultArray')->willReturn($data);
        $result->method('getRow')->willReturnCallback(fn($column=0)=>is_string($column)?($data[0][$column]??null):($data[0]??null));
        return $result;
    }
    private function service(): AppointmentSchedulingService
    {
        $permissions=$this->createMock(PermissionService::class); $permissions->method('hasPermission')->willReturn(true);
        $directory=$this->createMock(ProviderDirectoryService::class);
        $directory->method('isSchemaReady')->willReturn(true); $directory->method('bookingSchemaReady')->willReturnCallback(fn () => $this->schemaReady);
        $directory->method('findBookable')->willReturnCallback(fn($clinic,$user)=>$this->eligible && $clinic===7 && $user===11 ? ['user_id'=>11,'name'=>'Doctor original','is_bookable'=>true] : null);
        $directory->method('getBookingContextForPresentation')->willReturnCallback(fn()=>['queue_ready'=>$this->schemaReady] + $directory->getBookingContext(7));
        $directory->method('getBookingContext')->willReturnCallback(fn()=>[
            'schema_ready'=>$this->schemaReady,
            'providers'=>$this->eligible ? [['user_id'=>11,'name'=>'Doctor original'],['user_id'=>13,'name'=>'Other']] : [],
            'rooms'=>array_filter($this->rooms,fn($room)=>$room['clinic_id']===7 && $room['is_active']),
        ]);
        $ref=new \ReflectionClass(ClinicOnlyBookingHarness::class);
        $service=$ref->newInstanceWithoutConstructor();
        foreach (['db'=>$this->memoryDb,'permissionService'=>$permissions,'directoryService'=>$directory,'clinicSettings'=>new ClinicSchedulingSettings($this->memoryDb)] as $key=>$value) $ref->getProperty($key)->setValue($service,$value);
        return $service;
    }
    private function input(array $changes=[]): array { return array_replace(['patient_id'=>5,'appointment_date'=>'2026-12-02','appointment_time'=>'10:00','duration'=>30,'appointment_type'=>'consultation','provider_user_id'=>11,'room_id'=>31],$changes); }
    private function booked(array $changes=[]): array { return array_replace($this->input(),['id'=>40,'clinic_id'=>7,'status'=>'scheduled','chair_name'=>'Doctor snapshot','room_name_snapshot'=>'Room snapshot','notes'=>'','created_by'=>99,'signed_by'=>98],$changes); }

    public function testWalkInRequiresVerifiedAvailabilityAndTimeToFinish(): void
    {
        $service = $this->service();
        $read = fn() => $service->walkInResources(7, ['id'=>77, 'duration'=>30]);
        foreach (['08:59'=>'closed', '16:30'=>'available', '16:31'=>'short', '17:00'=>'closed'] as $time=>$state) {
            Time::setTestNow("2026-12-02 $time:00", 'UTC');
            self::assertSame($state, $read()['state']);
        }
        Time::setTestNow('2026-12-02 23:45:00', 'UTC');
        $this->settings['working_hours_end'] = '23:59';
        self::assertSame(['state'=>'short'], $read());
        Time::setTestNow('2026-12-02 10:00:00', 'UTC');
        $this->rows = [$this->booked()];
        self::assertSame('busy', $read()['state']);
        self::assertSame(['providers'=>0,'rooms'=>0], $read()['free']);
        $this->failReservations = true;
        self::assertSame(['state'=>'failed'], $read());
        $this->failReservations = false;
        $this->settings['working_hours_end'] = 'bad';
        self::assertSame(['state'=>'failed'], $read());
        $this->settings['working_hours_end'] = '17:00';
        $this->eligible = false;
        self::assertSame(['state'=>'setup','doctor_missing'=>true,'room_missing'=>false], $read());
        $this->rooms = [];
        self::assertSame(['state'=>'setup','doctor_missing'=>true,'room_missing'=>true], $read());
        $this->schemaReady = false;
        self::assertSame(['state'=>'failed'], $read());
        self::assertSame([], $this->writes);
    }

    public function testWalkInChoicesAndRecoveryInBothLanguages(): void
    {
        $render = static function (array $walk_in_resources, array $grants = [], array $chair = []): string {
            $walk_in_setup = true;
            $v4Can = static fn($module, $action) => in_array("$module.$action", $grants, true);
            $visitDestination = 'appointment/77?return_to=dashboard';
            $transition_retry = compact('chair');
            ob_start();
            include APPPATH.'Views/appointment/partials/walk_in_chair.php';
            return html_entity_decode(ob_get_clean());
        };
        Time::setTestNow('2026-12-02 10:00:00', 'UTC');
        $resources = $this->service()->walkInResources(7, ['id'=>77, 'duration'=>30]);
        foreach (['en','ar'] as $locale) {
            \Config\Services::language()->setLocale($locale);
            foreach (['failed'=>'Failed','short'=>'Short','closed'=>'Closed'] as $state=>$label) {
                $html = $render(compact('state'));
                self::assertStringContainsString(lang('Studio.walkIn'.$label), $html);
                self::assertStringNotContainsString('<select', $html);
                self::assertStringContainsString('return_to=dashboard#assign-chair', $html);
            }
            $missing = ['state'=>'setup','doctor_missing'=>true,'room_missing'=>true];
            self::assertStringContainsString(lang('DoctorScheduling.askManager'), $render($missing));
            $html = $render($missing, ['settings.view','users.create']);
            self::assertStringContainsString('users/create?from=hours', $html);
            self::assertStringNotContainsString('setting-room-name-new', $html);
            self::assertStringNotContainsString('resume_booking', $html);
            $html = $render($resources);
            self::assertSame(2, substr_count($html, ' required'));
            self::assertStringNotContainsString(' selected', $html);
            $busy = $resources;
            $busy['rooms'][0]['busy'] = true;
            $busy['free']['rooms'] = 0;
            $busy['state'] = 'busy';
            $html = $render($busy, [], ['provider_user_id'=>11, 'room_id'=>31]);
            self::assertStringContainsString('value="11" selected', $html);
            self::assertStringContainsString('value="31" disabled', $html);
            self::assertStringContainsString(lang('Studio.walkInOccupied'), $html);
        }
        \Config\Services::language()->setLocale('en');
    }

    public function testWebEditComparesTheLockedVisitBeforeNotesOrSchedulingWrites(): void
    {
        $service = $this->service();
        $reviewed = \App\Libraries\AppointmentEditReview::revision($this->booked());
        foreach ([['notes'=>'Newer note'], ['status'=>'arrived'], ['appointment_time'=>'11:00'],
            ['provider_user_id'=>13], ['room_id'=>32], ['duration'=>45]] as $change) {
            $current = $this->booked($change);
            foreach ([['notes'=>'Older note'], $this->input(['appointment_time'=>'12:00'])] as $input) {
                $this->rows = [$current];
                $result = $service->updateForClinic(7, 40, $input, 42, 'session', $reviewed);
                self::assertSame('RECORD_CHANGED', $result['code']);
                self::assertSame(['SELECT * FROM appointments WHERE id = ? AND clinic_id = ? FOR UPDATE', [40, 7]], end($this->queries));
                self::assertSame([], $this->writes);
                self::assertSame([$current], $this->rows);
                self::assertSame(0, $this->memoryDb->transDepth);
            }
        }
        $this->rows = [$this->booked()];
        self::assertSame('RECORD_CHANGED', $service->updateForClinic(7, 40, ['notes'=>'Missing'], 42, 'session', '')['code']);
        self::assertSame([], $this->writes);
        self::assertTrue($service->updateForClinic(7, 40, ['notes'=>'Reviewed'], 42, 'session', $reviewed)['success']);
        self::assertSame('Reviewed', $this->rows[0]['notes']);
    }

    public function testPendingRegistrationRunsOnlyAfterSlotChecksAndCannotBeReused(): void
    {
        session()->set(['user_id'=>42, 'active_clinic_id'=>7, 'active_clinic_membership_id'=>12]);
        $reference = BookingPatient::stage(['first_name'=>'Synthetic','created_by'=>42], false);
        $pending = BookingPatient::fromSession($reference);
        self::assertNotNull($pending);
        $service = $this->service();
        $input = $this->input(['patient_id'=>$pending]);
        session()->set('active_clinic_id', 8);
        self::assertNull(BookingPatient::fromSession($reference));
        self::assertFalse($service->createForClinic(7, $input, 42)['success']);
        session()->set('active_clinic_id', 7);
        self::assertFalse($service->createForClinic(7, $input, 42, 'bearer')['success']);
        self::assertFalse($service->createForClinic(7, $input + ['clinical_procedure_id'=>123], 42)['success']);
        $this->rows = [$this->booked()];
        self::assertSame('SLOT_UNAVAILABLE', $service->createForClinic(7, $input, 42)['code']);
        self::assertSame(0, $service->registrations);
        self::assertNotNull(BookingPatient::fromSession($reference));
        $this->rows = [];
        $service->rejectRegistration = true;
        self::assertSame('PATIENT_REVIEW', $service->createForClinic(7, $input, 42)['code']);
        self::assertSame([], $this->writes);
        self::assertSame(0, $this->memoryDb->transDepth);
        $service->rejectRegistration = false;
        $this->commitFails = true;
        self::assertSame('EXECUTION_ERROR', $service->createForClinic(7, $input, 42)['code']);
        self::assertNotNull(BookingPatient::fromSession($reference));
        self::assertSame(0, $this->memoryDb->transDepth);
        self::assertSame([], $this->writes);
        $this->commitFails = false;
        $result = $service->createForClinic(7, $input, 42);
        self::assertTrue($result['success'], json_encode($result));
        self::assertSame(88, $result['appointment']['patient_id']);
        self::assertNull(BookingPatient::fromSession($reference));
        self::assertFalse($service->createForClinic(7, $input, 42)['success']);
        self::assertCount(1, $this->writes);
        session()->remove(['user_id','active_clinic_id','active_clinic_membership_id']);
    }

    public function testCanonicalCreatesDoctorAndRoomSnapshotsAndPreservesProvenanceOnReschedule(): void
    {
        $service=$this->service();
        $created=$service->createForClinic(7,$this->input(['created_by'=>777]),42);
        self::assertTrue($created['success'],json_encode($created));
        self::assertSame(11,$this->writes[0][1]['provider_user_id']); self::assertSame(31,$this->writes[0][1]['room_id']);
        self::assertSame('Room original',$this->writes[0][1]['room_name_snapshot']); self::assertSame(42,$this->writes[0][1]['created_by']);
        $this->rows=[$this->booked()];
        $updated=$service->updateForClinic(7,40,['appointment_time'=>'11:00'],42);
        self::assertTrue($updated['success'],json_encode($updated));
        foreach (['chair_name'=>'Doctor snapshot','room_name_snapshot'=>'Room snapshot','created_by'=>99,'signed_by'=>98] as $k=>$v) self::assertSame($v,$this->rows[0][$k]);
        self::assertStringContainsString('FROM clinics',$this->queries[0][0]);
        self::assertSame(0,$this->memoryDb->transDepth);
    }

    public function testAdviceReadsTimezoneOncePerDayAndRejectsGapsFoldsAndCrossings(): void
    {
        $service = $this->service();
        $this->settings['working_hours_start'] = '00:00';
        $this->settings['working_days'] = ['friday', 'sunday'];
        $day = fn($date) => array_column($service->availableSlots(7, $date, 30, partialAdvice:true), 'value');
        self::assertContains('02:15', $day('2026-03-27'));
        self::assertSame(1, $this->timezoneReads);
        $this->settings['timezone'] = 'Asia/Jerusalem';
        foreach (['2026-03-27'=>['01:45','02:15'], '2026-10-25'=>['00:45','01:15']] as $date=>$invalid) {
            $times = $day($date);
            self::assertContains('04:00', $times);
            foreach ($invalid as $time) self::assertNotContains($time, $times);
        }
        self::assertSame(3, $this->timezoneReads);
    }

    public function testPartialAdviceRequiresOneEligiblePairForTheWholeInterval(): void
    {
        $this->rooms[] = ['id'=>32,'clinic_id'=>7,'is_active'=>1,'name'=>'Room 2'];
        $service = $this->service();
        $slots = fn ($doctor=null, $room=null) => array_column($service->availableSlots(
            7, '2026-12-02', 30, $doctor, roomId:$room, partialAdvice:true
        ), null, 'value');
        $this->rows = [$this->booked(['duration'=>15])];
        $free = $slots()['10:00'];
        self::assertNull($free['provider_user_id']);
        self::assertNull($free['room_id']);
        self::assertSame([13], $free['available_provider_ids']);
        self::assertSame([32], $free['available_room_ids']);
        $this->rows = [$this->booked(['appointment_time'=>'10:15', 'duration'=>30])];
        $later = $slots();
        self::assertSame([13], $later['10:00']['available_provider_ids']);
        self::assertSame([32], $later['10:00']['available_room_ids']);
        self::assertSame([31,32], $later['10:45']['available_room_ids']);
        $this->rows = [$this->booked(['duration'=>15])];
        self::assertArrayHasKey('10:00', $slots(13));
        self::assertArrayHasKey('10:00', $slots(null,32));
        self::assertArrayNotHasKey('10:00', $slots(11));
        self::assertArrayNotHasKey('10:00', $slots(null,31));
        self::assertSame([], $slots(0));
        self::assertSame([], $slots(null,99));
        self::assertSame([], $service->availableSlots(7,'2026-12-02',30));
        foreach ([[13,31],[11,32]] as [$doctor,$room]) {
            $this->rows[1] = $this->booked(['id'=>41,'appointment_time'=>'10:15','duration'=>15,
                'provider_user_id'=>$doctor,'room_id'=>$room]);
            $day = $slots();
            self::assertArrayNotHasKey('10:00', $day);
            self::assertArrayHasKey('10:30', $day);
        }
        self::assertSame([], $this->writes);
    }

    public function testIndependentDoctorAndRoomConflictsMatchReadOnlyAdviceAndReleaseAdjacency(): void
    {
        foreach ([[11,32],[12,31],[null,32],[12,null]] as [$doctor,$room]) {
            $this->rows=[$this->booked(['provider_user_id'=>$doctor,'room_id'=>$room])];
            $service=$this->service();
            self::assertSame('SLOT_UNAVAILABLE',$service->createForClinic(7,$this->input(['exclude_id'=>40,'edit_context'=>str_repeat('a',64)]),42)['code']);
            $writeCount=count($this->writes);
            $slots=$service->availableSlots(7,'2026-12-02',30,11,40,null,'forged',31);
            self::assertNotContains('10:00',array_column($slots,'value'));
            self::assertContains('10:30',array_column($slots,'value'));
            self::assertSame($writeCount,count($this->writes));
            self::assertSame(0,$this->memoryDb->transDepth);
        }
        $this->rooms[]=['id'=>32,'clinic_id'=>7,'is_active'=>1,'name'=>'Room 2'];
        $this->rows=[$this->booked(['provider_user_id'=>12,'room_id'=>32])];
        self::assertTrue($this->service()->createForClinic(7,$this->input(),42)['success']);
    }

    public function testForeignBookingsAndReleasedStatusesDoNotBlockButForeignOrRetiredResourcesFail(): void
    {
        foreach ([['clinic_id'=>8],['status'=>'cancelled'],['status'=>'no_show']] as $change) {
            $this->rows=[$this->booked($change)]; self::assertTrue($this->service()->createForClinic(7,$this->input(),42)['success']);
        }
        foreach ([['clinic_id'=>8],['is_active'=>0]] as $change) {
            $this->rooms=[array_replace(['id'=>31,'clinic_id'=>7,'is_active'=>1,'name'=>'Room'],$change)];
            self::assertSame('ROOM_NOT_AVAILABLE',$this->service()->createForClinic(7,$this->input(),42)['code']);
            self::assertSame([],$this->service()->availableSlots(7,'2026-12-02',30,11,null,null,null,31));
        }
        $this->eligible=false;
        self::assertSame('PROVIDER_NOT_AVAILABLE',$this->service()->createForClinic(7,$this->input(),42)['code']);
        self::assertSame([],$this->service()->availableSlots(7,'2026-12-02',30,11,null,null,null,31));
    }

    public function testRoomOnlyConflictUsesLocalizedRoomAwareCopy(): void
    {
        $this->rows = [$this->booked(['provider_user_id' => 12, 'room_id' => 31])];
        foreach (['en', 'ar'] as $locale) {
            \Config\Services::language()->setLocale($locale);
            $result = $this->service()->createForClinic(7, $this->input(), 42);
            self::assertSame('SLOT_UNAVAILABLE', $result['code']);
            self::assertSame(lang('DoctorSchedulingOutcome.clinicOnlyUnavailable', [], $locale), $result['message']);
            self::assertStringContainsString($locale === 'ar' ? 'الغرفة' : 'room', $result['message']);
            self::assertArrayNotHasKey('room_conflict_possible', $result);
        }
        \Config\Services::language()->setLocale('en');
    }

    public function testStrictAdviceSeparatesInvalidResourcesAndSchemaFromAnEmptyDay(): void
    {
        $service = $this->service();
        $advice = fn (?int $doctor, ?int $room, string $date = '2026-12-02'): array =>
            $service->availableSlots(7, $date, 30, $doctor, roomId: $room, requireBookableResources: true);

        self::assertNotEmpty($advice(11, 31));
        self::assertSame([], $advice(11, 31, '2026-12-04'));
        $this->rooms[] = ['id'=>32,'clinic_id'=>8,'name'=>'Foreign','is_active'=>1];
        $this->rooms[] = ['id'=>33,'clinic_id'=>7,'name'=>'Retired','is_active'=>0];
        foreach ([[11, null], [11, 32], [11, 33], [11, 34], [12, 31], [null, 31]] as [$doctor, $room]) {
            try {
                $advice($doctor, $room, '2026-12-04');
                self::fail('Ineligible resource must fail even on a closed day.');
            } catch (\DomainException $exception) {
                self::assertSame('RESOURCE_UNAVAILABLE', $exception->getMessage());
            }
        }

        $this->schemaReady = false;
        try {
            $advice(11, 31);
            self::fail('Clinic-only slot advice requires the room schema.');
        } catch (\DomainException $exception) {
            self::assertSame('SCHEMA_NOT_READY', $exception->getMessage());
        }
        self::assertSame([], $this->writes);
    }

    public function testRequiredResourcesInvalidIntervalsAndNotesOnlyRetirement(): void
    {
        foreach ([['provider_user_id'=>null,'code'=>'PROVIDER_REQUIRED'],['room_id'=>null,'code'=>'ROOM_REQUIRED'],['room_id'=>'1e2','code'=>'INVALID_ROOM'],['appointment_time'=>'10:00:01','code'=>'INVALID_TIME'],['duration'=>0,'code'=>'INVALID_DURATION'],['appointment_time'=>'23:45','code'=>'CROSS_MIDNIGHT']] as $change) {
            $code=$change['code'];unset($change['code']); self::assertSame($code,$this->service()->createForClinic(7,$this->input($change),42)['code']);
        }
        $this->rows=[$this->booked(['status'=>'completed'])]; $before=$this->rows[0]; $this->rooms[0]['is_active']=0; $this->eligible=false;
        self::assertTrue($this->service()->updateForClinic(7,40,['notes'=>'Preserved'],42)['success']);
        foreach ($before as $key=>$value) if ($key!=='notes') self::assertSame($value,$this->rows[0][$key]);
        self::assertSame('PAST_APPOINTMENT_LOCKED',$this->service()->updateForClinic(7,40,['room_id'=>32],42)['code']);
        self::assertSame('PAST_APPOINTMENT_LOCKED',$this->service()->updateForClinic(7,40,['provider_user_id'=>12],42)['code']);
    }

    public function testLegacyModeCannotReschedulePopulatedRoomAndBearerCannotBorrowSlotExclusion(): void
    {
        $this->rows=[$this->booked()];
        $service=$this->service();
        ApiRuntimeContext::setUserId(42); ApiRuntimeContext::setClinicId(7);
        session()->set(['active_clinic_id'=>7,'global_mode'=>false,'appointment_slot_edit_contexts'=>[
            '7:40'=>['actor_id'=>42,'expires_at'=>time()+600,'digest'=>hash('sha256',str_repeat('a',64))]
        ]]);
        self::assertNotContains('10:00',array_column($service->availableSlots(7,'2026-12-02',30,11,40,null,str_repeat('a',64),31),'value'));
        ApiRuntimeContext::clear();
        $this->settings['scheduling_mode']='legacy'; $this->settings['dynamic_doctor_scheduling_enabled']='0';
        $this->rows=[$this->booked(['provider_user_id'=>null])];
        self::assertSame('PROVIDER_REQUIRED',$service->updateForClinic(7,40,['appointment_time'=>'11:00'],42)['code']);
        self::assertTrue($service->updateForClinic(7,40,['notes'=>'Room identity preserved after downgrade'],42)['success']);
        self::assertSame(31,$this->rows[0]['room_id']); self::assertSame('Room snapshot',$this->rows[0]['room_name_snapshot']);
        session()->remove('appointment_slot_edit_contexts');
    }

    public function testMalformedStoredIntervalsFailClosedAndNoImplicitModeActivation(): void
    {
        foreach ([['appointment_time'=>'10:00:01'],['appointment_time'=>'garbage'],['duration'=>0],['appointment_time'=>'23:50','duration'=>30]] as $change) {
            $this->rows=[$this->booked($change)];
            self::assertSame('SLOT_UNAVAILABLE',$this->service()->createForClinic(7,$this->input(),42)['code']);
            self::assertSame([],$this->service()->availableSlots(7,'2026-12-02',30,11,null,null,null,31));
        }
        $service=(new \ReflectionClass(ScheduleImpactService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ScheduleImpactService::class,'clinicSettings'))->setValue($service,new ClinicSchedulingSettings($this->memoryDb));
        $dto=['working_hours_start'=>'09:00','working_hours_end'=>'17:00','working_days'=>['wednesday'],'appointment_duration'=>30];
        self::assertArrayNotHasKey('scheduling_mode',$service->validateProposedHoursDto($dto,7));
        foreach ([['scheduling_mode'=>'clinic_only','dynamic_doctor_scheduling_enabled'=>'0'],['dynamic_doctor_scheduling_enabled'=>'0']] as $change) {
            try { $service->validateProposedHoursDto($dto+$change,7); self::fail('Accepted conflicting mode/flag'); }
            catch (\DomainException $e) { self::assertSame('invalidInput',$e->getMessage()); }
        }
        self::assertSame([],$this->writes);
    }
}

/** Only unrelated authority/side-effect dependencies are replaced. Actual booking, locking SQL,
 * temporal, room, overlap, snapshot, notes and persistence branches execute above. */
class ClinicOnlyBookingHarness extends AppointmentSchedulingService
{
    public int $registrations = 0;
    public bool $rejectRegistration = false;
    protected function registerPatient(BookingPatient $pending, int $clinic, int $actor): ?int
    {
        if ($this->db->transDepth !== 1 || $clinic !== 7 || $actor !== 42) {
            throw new \LogicException('Incorrect intake scope');
        }
        $this->registrations++;
        return $this->rejectRegistration ? null : 88;
    }
    protected function validateContextAuth(int $clinicId,int $actorId,string $context): ?array { return null; }
    protected function revalidateActorUnderLock(int $clinicId,int $actorId,string $action): ?array { return null; }
    protected function checkSubscriptionStanding(int $clinicId): ?array { return null; }
    protected function writeActivityLog(int $clinicId,int $actorId,string $action,int $recordId,string $description,string $now, ?array $metadata = null): void {}
}

abstract class ClinicOnlyMemoryConnection extends BaseConnection
{
    public $transDepth = 0;
}
