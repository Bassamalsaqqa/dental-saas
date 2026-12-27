<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Libraries\ClinicSettingsReview;
use App\Libraries\RecordChanged;
use App\Services\ClinicRoomLifecycleService;
use CodeIgniter\Database\{BaseConnection, BaseBuilder, BaseResult};
use CodeIgniter\Test\CIUnitTestCase;
use DomainException;

/** In-memory transaction orchestration only; no SQL or application services are started. */
final class ClinicRoomLifecycleTest extends CIUnitTestCase
{
    private function harness(?array $room = null): array
    {
        $db = $this->createMock(BaseConnection::class);
        (new \ReflectionProperty(BaseConnection::class, 'transDepth'))->setValue($db, 0);
        $db->method('__get')->willReturnCallback(fn($key) => $key === 'transDepth' ? (new \ReflectionProperty(BaseConnection::class, 'transDepth'))->getValue($db) : null);
        $events = new \ArrayObject();
        $db->method('transBegin')->willReturnCallback(function () use ($db, $events) { (new \ReflectionProperty(BaseConnection::class, 'transDepth'))->setValue($db, 1); $events[] = 'begin'; return true; });
        $db->method('transStatus')->willReturn(true);
        $db->method('transCommit')->willReturnCallback(function () use ($db, $events) { (new \ReflectionProperty(BaseConnection::class, 'transDepth'))->setValue($db, 0); $events[] = 'commit'; return true; });
        $db->method('transRollback')->willReturnCallback(function () use ($db, $events) { (new \ReflectionProperty(BaseConnection::class, 'transDepth'))->setValue($db, 0); $events[] = 'rollback'; return true; });
        $db->method('insertID')->willReturn(51);
        $db->method('table')->willReturnCallback(function ($table) use ($events, $room) {
            self::assertSame('clinic_rooms', $table); // No appointment/history/settings mutations.
            $builder = $this->getMockBuilder(BaseBuilder::class)->disableOriginalConstructor()->onlyMethods(['where', 'get', 'insert', 'update'])->getMock();
            $builder->method('where')->willReturnCallback(function ($where) use ($builder, $events) { $events[] = $where; return $builder; });
            $result = $this->createMock(BaseResult::class);
            $result->method('getRowArray')->willReturn($room);
            $builder->method('get')->willReturn($result);
            foreach (['insert', 'update'] as $method) $builder->method($method)->willReturnCallback(function ($payload) use ($events, $method) { $events[] = [$method => $payload]; return true; });
            return $builder;
        });
        $service = new class($db, $events) extends ClinicRoomLifecycleService {
            public bool $ready = true;
            public bool $allowed = true;
            public bool $auditOk = true;
            public ?\App\Services\ScheduleImpactService $impact = null;
            protected function impactService(): \App\Services\ScheduleImpactService { return $this->impact ?? parent::impactService(); }
            public function __construct(BaseConnection $db, private \ArrayObject $events) { parent::__construct($db); }
            protected function schemaReady(): bool { return $this->ready; }
            protected function lockState(int $clinicId, int $actorId): void { $this->events[] = ['lock' => [$clinicId, $actorId]]; }
            protected function authorize(int $clinicId, int $actorId): void { $this->events[] = 'authorize'; if (!$this->allowed) throw new DomainException('forbidden'); }
            protected function audit(int $clinicId, int $actorId, string $action, int $id, ?array $before, array $payload): void {
                $this->events[] = ['audit' => [$clinicId, $actorId, $action, $id, $before, $payload]];
                if (!$this->auditOk) throw new \RuntimeException('Audit failed');
            }
        };
        return [$service, $events, $db];
    }

    public function testRoomSuggestionBindsOnlyTheReviewedDoctorAndActiveRoomList(): void
    {
        $rooms = [['id'=>31,'name'=>'One'], ['id'=>32,'name'=>'Two']];
        $version = ClinicSettingsReview::roomPreference(7, 17, [17=>31], $rooms);
        self::assertSame($version, ClinicSettingsReview::roomPreference(7, 17, [17=>31,18=>32], array_reverse($rooms)));
        self::assertNotSame($version, ClinicSettingsReview::roomPreference(7, 17, [17=>32], $rooms));
        self::assertNotSame($version, ClinicSettingsReview::roomPreference(7, 17, [17=>31], [$rooms[0]]));
        self::assertNotSame($version, ClinicSettingsReview::roomPreference(7, 18, [18=>31], $rooms));
        self::assertNotSame($version, ClinicSettingsReview::roomPreference(8, 17, [17=>31], $rooms));
        [$service, $events] = $this->harness();
        $service->allowed = false;
        try {
            $service->prefer(7, 11, '17', '31', $version);
            self::fail('Missing settings access');
        } catch (DomainException $error) {
            self::assertSame('forbidden', $error->getMessage());
            self::assertSame(['begin', ['lock'=>[7,11]], 'authorize', 'rollback'], $events->getArrayCopy());
        }
    }

    public function testCreateUsesCanonicalLockBeforeAuthorityAndAuditsBeforeCommit(): void
    {
        [$s, $events] = $this->harness();
        $s->save(7, 11, 'create', null, '  غرفة ١  ');
        $e = $events->getArrayCopy();
        self::assertSame(['begin', ['lock' => [7, 11]], 'authorize'], array_slice($e, 0, 3));
        self::assertSame('غرفة ١', $e[3]['insert']['name']);
        self::assertSame(7, $e[3]['insert']['clinic_id']);
        self::assertSame([7, 11, 'create', 51, null], array_slice($e[4]['audit'], 0, 5));
        self::assertSame('commit', $e[5]);
    }

    public function testConcurrentSetupStopsAfterTheFirstActiveRoom(): void
    {
        foreach (['create'=>null, 'reactivate'=>2] as $action => $id) {
            [$service, $events] = $this->harness(['id'=>1, 'clinic_id'=>7, 'is_active'=>1]);
            try {
                $service->save(7, 11, $action, $id, 'Room 1', firstRoomOnly: true);
                self::fail('Stale setup must not add another room');
            } catch (DomainException $error) {
                self::assertSame('roomAlreadyReady', $error->getMessage());
            }
            self::assertSame(['begin', ['lock'=>[7, 11]], 'authorize',
                ['clinic_id'=>7, 'is_active'=>1], 'rollback'], $events->getArrayCopy());
        }
        [$service, $events] = $this->harness();
        $service->save(7, 11, 'create', null, 'Room 1', firstRoomOnly: true);
        self::assertSame('commit', $events[6]);
    }

    public function testRenameScopesStableIdAndLeavesSnapshotsUntouched(): void
    {
        $room = ['id' => 31, 'clinic_id' => 7, 'name' => 'Original', 'is_active' => 1];
        [$s, $events] = $this->harness($room);
        $s->save(7, 11, 'rename', '31', 'New name', revision: ClinicSettingsReview::room(7, $room));
        $e = $events->getArrayCopy();
        self::assertSame(['clinic_id' => 7, 'id' => 31], $e[3]);
        self::assertSame(['clinic_id' => 7, 'id' => 31], $e[4]);
        self::assertSame(['name', 'updated_at'], array_values(array_intersect(['name', 'updated_at'], array_keys($e[5]['update']))));
        self::assertCount(2, $e[5]['update']);
        self::assertSame(31, $e[6]['audit'][3]);
    }

    public function testReactivateDoesNotRename(): void
    {
        $room = ['id' => 31, 'clinic_id' => 7, 'name' => 'Original', 'is_active' => 0];
        [$s, $events] = $this->harness($room);
        $s->save(7, 11, 'reactivate', 31, ['untrusted'], revision: ClinicSettingsReview::room(7, $room));
        $payload = $events[5]['update'];
        self::assertSame(1, $payload['is_active']);
        self::assertArrayNotHasKey('name', $payload);
    }

    public function testStaleRoomNameOrStatusRollsBackBeforeWriteAndAudit(): void
    {
        $room = ['id' => 31, 'clinic_id' => 7, 'name' => 'Current', 'is_active' => 0];
        foreach ([null, [], ClinicSettingsReview::room(8, $room), ClinicSettingsReview::room(7, ['name' => 'Old'] + $room),
            ClinicSettingsReview::room(7, ['is_active' => 1] + $room), ClinicSettingsReview::room(7, ['id' => 32] + $room)] as $revision) {
            foreach (['rename', 'reactivate'] as $action) {
                [$s, $events] = $this->harness($room);
                try {
                    $s->save(7, 11, $action, 31, 'New name', revision: $revision);
                    self::fail('Stale room accepted');
                } catch (RecordChanged) {
                    self::assertSame(['begin', ['lock' => [7, 11]], 'authorize', ['clinic_id' => 7, 'id' => 31], 'rollback'], $events->getArrayCopy());
                }
            }
        }
    }

    public function testMissingForeignRoomRollsBack(): void
    {
        [$s, $events] = $this->harness();
        try { $s->save(7, 11, 'rename', 99, 'Name'); self::fail(); }
        catch (DomainException $e) { self::assertSame('invalidInput', $e->getMessage()); }
        self::assertSame('rollback', $events[count($events)-1]);
    }

    public function testSchemaAndAuthorityFailurePreventWrites(): void
    {
        foreach (['ready' => 'schemaMissing', 'allowed' => 'forbidden'] as $property => $error) {
            [$s, $events] = $this->harness(); $s->$property = false;
            try { $s->save(7, 11, 'create', null, 'Name'); self::fail(); }
            catch (DomainException $e) { self::assertSame($error, $e->getMessage()); }
            self::assertSame('rollback', $events[count($events)-1]);
            foreach ($events as $event) self::assertFalse(is_array($event) && isset($event['insert']));
        }
    }

    public function testAuditFailureRollsBackAndNeverCommits(): void
    {
        [$s, $events] = $this->harness(); $s->auditOk = false;
        try { $s->save(7, 11, 'create', null, 'Name'); self::fail(); }
        catch (\RuntimeException $e) { self::assertSame('Audit failed', $e->getMessage()); }
        self::assertNotContains('commit', $events->getArrayCopy());
        self::assertSame('rollback', $events[count($events)-1]);
    }

    public function testNestedTransactionIsNotOwnedOrRolledBack(): void
    {
        [$s, $events, $db] = $this->harness();
        (new \ReflectionProperty(BaseConnection::class, 'transDepth'))->setValue($db, 1);
        try { $s->save(7, 11, 'create', null, 'Name'); self::fail(); }
        catch (DomainException $e) { self::assertSame('saveFailed', $e->getMessage()); }
        self::assertCount(0, $events);
    }

    public function testRetirementAndInvalidNamesNeverStartTransaction(): void
    {
        [$s, $events] = $this->harness();
        foreach (['retire', 'delete', ['create']] as $action) {
            try { $s->save(7, 11, $action, 31, 'Name'); self::fail(); }
            catch (DomainException $e) { self::assertSame('retirementUnavailable', $e->getMessage()); }
        }
        foreach (['', "bad\nname", str_repeat('a', 101), ['Name']] as $name) {
            try { $s->save(7, 11, 'create', null, $name); self::fail(); }
            catch (DomainException $e) { self::assertSame('invalidName', $e->getMessage()); }
        }
        self::assertCount(0, $events);
    }
    public function testRetirementRequiresProofEvenWithNoAppointmentsAndNeverWritesWithoutIt(): void
    {
        [$s, $events] = $this->harness(['id'=>31,'clinic_id'=>7,'name'=>'Original','is_active'=>1]);
        $impact = $this->getMockBuilder(\App\Services\ScheduleImpactService::class)->disableOriginalConstructor()->onlyMethods(['validateRoomRetirementDto','generateReport','consumeProof'])->getMock();
        $impact->method('validateRoomRetirementDto')->with(['room_id'=>31],7)->willReturn(['room_id'=>31]);
        $impact->expects(self::never())->method('generateReport');
        $impact->expects(self::never())->method('consumeProof');
        $s->impact=$impact;
        try { $s->retire(7,11,['room_id'=>31]);self::fail(); }
        catch (DomainException $e) { self::assertSame('missingProof',$e->getMessage()); }
        self::assertSame(['begin',['lock'=>[7,11]],'authorize','rollback'],$events->getArrayCopy());
    }

    public function testRetirementProofAuditAndCommitOrderingAndStaleProofRollback(): void
    {
        foreach ([null,'staleProof','missingDisposition','reasonRequired','foreignDisposition','unacknowledgedImpact'] as $error) {
            [$s,$events]=$this->harness(['id'=>31,'clinic_id'=>7,'name'=>'Original','is_active'=>1]);
            $impact=$this->getMockBuilder(\App\Services\ScheduleImpactService::class)->disableOriginalConstructor()->onlyMethods(['validateRoomRetirementDto','generateReport','validateProofAndDispositions','recordAuditEvidence','consumeProof'])->getMock();
            $dto=['room_id'=>31];$report=['affected_appointment_ids'=>[40]];
            $dispositions=[40=>['action'=>'retain','reason'=>'Reviewed']];
            $impact->method('validateRoomRetirementDto')->with($dto,7)->willReturn($dto);
            $impact->method('generateReport')->with($this->anything(),7,'room_retirement',$dto,31)->willReturnCallback(function () use ($events,$report) { $events[]='report';return $report; });
            $impact->method('validateProofAndDispositions')->with($this->anything(),7,11,'room_retirement',$dto,31,str_repeat('a',64),true,$dispositions,$report)->willReturnCallback(function () use ($events,$error) { $events[]='proof';return $error; });
            $impact->expects($error===null?self::once():self::never())->method('recordAuditEvidence')->with($this->anything(),7,11,'room_retirement',31,$this->anything(),$dto,$report,$dispositions)->willReturnCallback(function () use ($events) { $events[]='evidence'; });
            $impact->expects($error===null?self::once():self::never())->method('consumeProof')->with(7,'room_retirement',31)->willReturnCallback(function () use ($events) { self::assertSame('commit',$events[count($events)-1]);$events[]='consume'; });
            $s->impact=$impact;
            try { $s->retire(7,11,$dto,['token'=>str_repeat('a',64),'acknowledged'=>true,'dispositions'=>$dispositions]);self::assertNull($error); }
            catch (DomainException $e) { self::assertSame($error,$e->getMessage()); }
            $e=$events->getArrayCopy();
            self::assertSame(['begin',['lock'=>[7,11]],'authorize','report','proof'],array_slice($e,0,5));
            if ($error!==null) self::assertSame('rollback',end($e));
            else { self::assertSame(0,$e[7]['update']['is_active']);self::assertSame('evidence',$e[8]);self::assertSame('retire',$e[9]['audit'][2]); }
        }
    }

}
