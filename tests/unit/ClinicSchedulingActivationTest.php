<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Services\{ClinicSchedulingConfigurationService, ScheduleImpactService, ProviderDirectoryService};
use CodeIgniter\Database\{BaseConnection, BaseBuilder, BaseResult};
use CodeIgniter\Test\CIUnitTestCase;

/** Mocked connections only: no SQL, HTTP or service startup. */
final class ClinicSchedulingActivationTest extends CIUnitTestCase
{
    public function testReadinessRejectsSchemaDoctorsAndInactiveRooms(): void
    {
        foreach (['schemaMissing', 'doctorsMissing', 'roomsMissing', 'ready'] as $case) {
            $db = $this->createMock(BaseConnection::class);
            $directory = $this->createMock(ProviderDirectoryService::class);
            $directory->method('isSchemaReadyForMode')->with('clinic_only')->willReturn($case !== 'schemaMissing');
            $directory->method('listForClinic')->with(7)->willReturn($case === 'doctorsMissing' ? [['is_bookable'=>false]] : [['is_bookable'=>true]]);
            $db->method('tableExists')->with('clinic_rooms')->willReturn(true);
            $result = $this->createMock(BaseResult::class);
            $result->method('getResultArray')->willReturn([['id'=>1,'is_active'=>$case === 'ready' ? 1 : 0]]);
            $db->method('query')->willReturn($result);
            $impact = new ScheduleImpactService($db, null, $directory);
            try {
                $impact->assertClinicOnlyResources(7);
                self::assertSame('ready', $case);
            } catch (\DomainException $error) { self::assertSame($case, $error->getMessage()); }
        }
    }

    private function harness(string $failure = ''): array
    {
        $db = $this->createMock(BaseConnection::class);
        $depth = new \ReflectionProperty(BaseConnection::class, 'transDepth');
        $depth->setValue($db, 0);
        $db->method('__get')->willReturnCallback(fn($key) => $key === 'transDepth' ? $depth->getValue($db) : null);
        $events = new \ArrayObject();
        $db->method('transBegin')->willReturnCallback(function () use ($depth,$db,$events) { $depth->setValue($db,1);$events[]='begin';return true; });
        $db->method('transRollback')->willReturnCallback(function () use ($depth,$db,$events) { $depth->setValue($db,0);$events[]='rollback';return true; });
        $db->method('transCommit')->willReturnCallback(function () use ($depth,$db,$events) { $depth->setValue($db,0);$events[]='commit';return true; });
        $db->method('transStatus')->willReturn(true);
        $db->method('tableExists')->willReturn(true);
        $db->method('fieldExists')->willReturn(true);
        $result = $this->createMock(BaseResult::class);
        $result->method('getRowArray')->willReturnOnConsecutiveCalls(['id'=>7,'status'=>'active'], ['setting_value'=>'legacy','setting_type'=>'string'], ['setting_value'=>'0','setting_type'=>'string']);
        $result->method('getResultArray')->willReturn([]);
        $db->method('query')->willReturn($result);
        $builder = $this->getMockBuilder(BaseBuilder::class)->disableOriginalConstructor()->onlyMethods(['where','get','insert'])->getMock();
        $builder->method('where')->willReturnSelf();$builder->method('get')->willReturn($result);
        $builder->method('insert')->willReturnCallback(function ($payload) use ($events) { $events[]=['write'=>$payload['setting_key']];return true; });
        $db->method('table')->willReturn($builder);
        $dto=['scheduling_mode'=>'clinic_only','dynamic_doctor_scheduling_enabled'=>'1','working_hours_start'=>'09:00','working_hours_end'=>'17:00','working_days'=>['monday'],'appointment_duration'=>'30'];
        $impact=$this->createMock(ScheduleImpactService::class);
        $impact->method('lockState')->willReturnCallback(function () use ($events) {$events[]='lock';});
        $impact->method('validateProposedHoursDto')->willReturn($dto);
        $impact->method('generateReport')->willReturn(['after_conflicts_count'=>0]);
        $impact->method('validateProofAndDispositions')->willReturnCallback(function (...$args) use ($events,$failure) {
            $events[]='proof'; return $failure === 'staleProof' ? 'staleProof' : null;
        });
        $impact->method('recordAuditEvidence')->willReturnCallback(function () use ($events) {$events[]='impactAudit';});
        $impact->method('consumeProof')->willReturnCallback(function () use ($events) {$events[]='consume';});
        $service=new class($db,$impact) extends ClinicSchedulingConfigurationService {
            public $events; public string $failure;
            protected function isSchemaReadyForMode(string $mode): bool { return $this->failure !== 'schemaMissing'; }
            protected function canEditScheduling(BaseConnection $db,int $clinicId,int $actorId): bool { $this->events[]='authority';return $this->failure !== 'forbidden'; }
            protected function auditHours(int $clinicId,int $actorId,bool $enabled): void { $this->events[]='audit';if($this->failure==='audit')throw new \RuntimeException('Audit failed'); }
        };
        $service->events=$events;$service->failure=$failure;
        return [$service,$dto,$events];
    }

    public function testActivationWritesOnlyHoursAndModeAfterProofAndAuditsBeforeCommit(): void
    {
        [$service,$dto,$events]=$this->harness();
        $result=$service->configureHours(7,$dto,11,['token'=>str_repeat('a',64),'acknowledged'=>true]);
        self::assertTrue($result['success'],json_encode([$result,$events]));
        $all=$events->getArrayCopy();
        self::assertSame(['begin','lock','authority','proof'],array_slice($all,0,4));
        self::assertSame(['impactAudit','audit','commit','consume'],array_slice($all,-4));
        $keys=array_column(array_filter($all,'is_array'),'write');
        self::assertSame(array_keys($dto),$keys); // Never touches profiles/advanced overrides or appointments.
    }

    public function testAuthorityMissingProofStaleProofAndAuditFailureRollBack(): void
    {
        foreach (['forbidden','schemaMissing','missingProof','staleProof','audit'] as $failure) {
            [$service,$dto,$events]=$this->harness($failure);
            $proof=$failure==='missingProof'?null:['token'=>str_repeat('a',64),'acknowledged'=>true];
            $result=$service->configureHours(7,$dto,11,$proof);
            self::assertFalse($result['success'],$failure);
            $all=$events->getArrayCopy();self::assertSame('rollback',end($all));
            self::assertNotContains('commit',$all);self::assertNotContains('consume',$all);
            if ($failure==='missingProof') self::assertNotContains('proof',$all);
            if ($failure!=='audit') self::assertSame([],array_filter($all,'is_array'));
        }
    }
}
