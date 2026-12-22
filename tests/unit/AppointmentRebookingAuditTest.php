<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AppointmentRebooking;
use App\Services\AppointmentSchedulingService;
use App\Services\AppointmentStageReview;
use App\Services\PermissionService;
use CodeIgniter\Database\{BaseBuilder, BaseConnection, BaseResult};
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use PHPUnit\Framework\Attributes\TestWith;

/** No SQL or dispatch. Run the real booking guard and model callback on a mock connection. */
final class AppointmentRebookingAuditTest extends CIUnitTestCase
{
    #[TestWith(['cancelled'])]
    #[TestWith(['no_show'])]
    public function testAnotherTimeCannotReplaceTheSameVisit(string $stage): void
    {
        $source = ['clinic_id'=>7, 'id'=>40, 'status'=>$stage, 'patient_id'=>5, 'appointment_date'=>'2026-12-02',
            'appointment_time'=>'09:00', 'duration'=>30, 'appointment_type'=>'consultation'];
        $input = ['rebook_from'=>40, 'rebook_revision'=>AppointmentStageReview::revision($source),
            'appointment_time'=>'14:00', 'provider_user_id'=>11, 'room_id'=>31] + $source;
        unset($input['id'], $input['status'], $input['clinic_id']);

        $db = $this->createMock(RebookingConnection::class);
        $db->method('tableExists')->willReturn(false);
        $db->method('prefixTable')->willReturnArgument(0);
        $db->method('escapeIdentifiers')->willReturnArgument(0);
        $db->expects(self::never())->method('table');
        $db->expects(self::never())->method('transCommit');
        $db->expects(self::once())->method('transBegin')->willReturnCallback(function () use ($db) {
            $db->transDepth = 1;
            return true;
        });
        $db->expects(self::once())->method('transRollback')->willReturnCallback(function () use ($db) {
            $db->transDepth = 0;
            return true;
        });
        $reads = [];
        $db->method('query')->willReturnCallback(function ($sql, $params) use ($source, $db, &$reads) {
            $row = null;
            if (str_contains($sql, 'FROM clinics')) {
                $reads[] = 'clinic';
                self::assertStringContainsString('FOR UPDATE', $sql);
                $row = ['id'=>7, 'status'=>'active'];
            } elseif (str_contains($sql, 'FROM appointments WHERE')) {
                $reads[] = 'original';
                self::assertStringContainsString('FOR UPDATE', $sql);
                self::assertSame([40, 7], $params);
                $row = $source;
            } elseif (str_contains($sql, 'FROM patients')) {
                $reads[] = 'patient';
                self::assertSame([5, 7], $params);
                $row = ['id'=>5, 'status'=>'active'];
            } elseif (str_contains($sql, 'JOIN activity_logs')) {
                $reads[] = 'evidence';
                self::assertSame(1, $db->transDepth);
                self::assertSame([7, 5, '40'], $params);
                foreach (['e.clinic_id = a.clinic_id', 'e.entity_id = a.id', 'a.deleted_at IS NULL',
                    "e.entity_type = 'appointment'", "e.action = 'create'", '$.rebooked_from'] as $clause) {
                    self::assertStringContainsString($clause, $sql);
                }
                $row = ['id'=>51, 'appointment_time'=>'11:00', 'status'=>'scheduled'];
            }
            $result = $this->createMock(BaseResult::class);
            $result->method('getRowArray')->willReturn($row);
            $result->method('getResultArray')->willReturn([]);
            return $result;
        });

        self::assertNull(AppointmentRebooking::replacement($db, 8, $source));
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('hasPermission')->willReturn(true);
        $service = new RebookingHarness($db, $permissions);
        self::assertSame('FORBIDDEN', $service->createForClinic(7, $input, 42, 'bearer')['code']);
        $duplicate = $service->createForClinic(7, $input, 42);
        self::assertSame(['clinic', 'original', 'patient', 'evidence'], $reads);
        self::assertFalse($duplicate['success']);
        self::assertSame('REBOOK_ALREADY_BOOKED', $duplicate['code']);
        self::assertSame(51, $duplicate['replacement_id']);
        self::assertSame(lang('AppointmentRebooking.alreadyBooked'), $duplicate['message']);
        self::assertSame(0, $db->transDepth);
    }

    public function testAmendmentPreservesReasonAndSafeBeforeAndAfter(): void
    {
        $private = ['notes'=>'private', 'chair_name'=>'private', 'room_name_snapshot'=>'private', 'patient_id'=>99];
        $change = ['reason'=>'تعديل الوقت', 'revision'=>3, 'request_key'=>'private'];
        $metadata = RebookingHarness::scheduleAuditMetadata(['appointment_time'=>'11:00'] + $private,
            ['appointment_time'=>'10:00'] + $private, null, $change);
        self::assertSame(['appointment_time'=>'10:00'], $metadata['before']);
        self::assertSame(['appointment_time'=>'11:00'], $metadata['after']);
        self::assertSame($change['reason'], $metadata['reason']);
        self::assertSame(3, $metadata['schedule_revision']);
        self::assertStringNotContainsString('private', json_encode($metadata));
    }

    #[TestWith(['appointment/store', 'web', '2001:db8::21'])]
    #[TestWith(['api/v1/appointments', 'api', '192.0.2.12'])]
    public function testMandatoryAuditUsesRequestAndInjectedConnection(string $path, string $channel, string $ip): void
    {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getIPAddress')->willReturn($ip);
        $request->method('getPath')->willReturn($path);
        Services::injectMock('request', $request);
        try {
            $db = $this->createMock(RebookingConnection::class);
            $db->transDepth = 1;
            $db->method('insertID')->willReturn(63);
            $builder = $this->createMock(BaseBuilder::class);
            $db->expects(self::exactly(2))->method('table')->with('activity_logs')->willReturn($builder);
            $row = [];
            $builder->method('set')->willReturnCallback(function ($key, $value) use (&$row, $builder) {
                $row[$key] = $value;
                return $builder;
            });
            $builder->method('insert')->willReturn(true, false);
            $service = new RebookingHarness($db, $this->createMock(PermissionService::class));
            $service->audit();
            self::assertSame([7, 42, 51, 'appointment.create', $ip],
                [$row['clinic_id'], $row['user_id'], $row['entity_id'], $row['description'], $row['ip_address']]);
            $meta = json_decode($row['metadata'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(40, $meta['rebooked_from']);
            self::assertSame($channel, $meta['audit_context']['channel']);
            self::assertMatchesRegularExpression('/[+-]\d\d:\d\d$/', $meta['audit_context']['at']);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Required appointment audit failed.');
            $service->audit();
        } finally {
            Services::resetSingle('request');
        }
    }
}

abstract class RebookingConnection extends BaseConnection
{
    public $transDepth = 0;
    public array $dateFormat = ["datetime" => "Y-m-d H:i:s"];
}

final class RebookingHarness extends AppointmentSchedulingService
{
    public function __construct(BaseConnection $db, PermissionService $permissions)
    {
        $this->db = $db;
        $this->permissionService = $permissions;
    }

    protected function validateContextAuth(int $clinicId, int $actorId, string $context): ?array { return null; }
    protected function revalidateActorUnderLock(int $clinicId, int $actorId, string $action): ?array { return null; }
    protected function checkSubscriptionStanding(int $clinicId): ?array { return null; }

    public static function scheduleAuditMetadata(array $saved, ?array $before, ?array $source, ?array $amendment): array
    {
        return parent::scheduleAuditMetadata($saved, $before, $source, $amendment);
    }

    public function audit(): void
    {
        $metadata = self::scheduleAuditMetadata(['appointment_time'=>'11:00'], null, ['id'=>40, 'status'=>'cancelled'], null);
        $this->writeActivityLog(7, 42, 'create', 51, 'appointment.create', date('Y-m-d H:i:s'), $metadata);
    }
}
