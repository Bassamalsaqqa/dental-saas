<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ClinicRoomSchema;
use App\Services\ClinicScheduleAvailabilityService as Availability;
use App\Services\ClinicSchedulingSettings as Settings;
use App\Services\ProviderDirectoryService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseResult;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure metadata and mocked connections only. Never opens SQL, HTTP or a real target. */
final class ClinicSchedulingFoundationTest extends TestCase
{
    public function testClinicHoursNeverReadRetiredPolicies(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->expects(self::never())->method('table');
        $settings = new Settings($db);
        self::assertSame('clinic_only', $settings->mode(7));
        $this->expectException(DomainException::class);
        $settings->mode(0);
    }

    public function testOnlyClinicHoursAreAccepted(): void
    {
        $service = (new \ReflectionClass(\App\Services\ScheduleImpactService::class))->newInstanceWithoutConstructor();
        $hours = ['working_hours_start'=>'09:00','working_hours_end'=>'17:00','appointment_duration'=>'30','working_days'=>['monday']];
        self::assertSame($hours, $service->validateProposedHoursDto($hours));
        foreach (['booking_chair_count', 'scheduling_mode', 'dynamic_doctor_scheduling_enabled', 'weekly_hours'] as $key) {
            try { $service->validateProposedHoursDto($hours + [$key=>'1']); self::fail('Accepted '.$key); }
            catch (DomainException $e) { self::assertSame('invalidInput', $e->getMessage()); }
        }
    }

    private function column(string $name, array $definition): array
    {
        return ['COLUMN_NAME' => $name, 'COLUMN_TYPE' => $definition[0], 'IS_NULLABLE' => $definition[1] ? 'YES' : 'NO',
            'COLUMN_DEFAULT' => $definition[2], 'EXTRA' => $name === 'id' ? 'auto_increment' : ''];
    }

    private function index(string $name, array $columns, bool $unique): array
    {
        $rows = [];
        foreach ($columns as $i => $column) $rows[] = ['Key_name' => $name, 'Seq_in_index' => $i + 1, 'Column_name' => $column,
            'Non_unique' => $unique ? 0 : 1, 'Sub_part' => null, 'Index_type' => 'BTREE', 'Collation' => 'A'];
        return $rows;
    }

    private function catalog(): array
    {
        $catalog = [];
        foreach (['clinics','appointments','clinic_rooms'] as $name) {
            $columns = ['id' => $this->column('id', ['int unsigned', false, null])];
            $catalog[$name] = ['engine' => 'InnoDB', 'columns' => $columns, 'indexes' => $this->index('PRIMARY', ['id'], true), 'constraints' => [['CONSTRAINT_TYPE' => 'PRIMARY KEY']]];
        }
        foreach (['clinic_id' => ['int unsigned', false, null], 'appointment_date' => ['date', false, null], 'status' => ['varchar(20)', false, null]] + ClinicRoomSchema::APPOINTMENT_COLUMNS as $name => $definition) {
            $catalog['appointments']['columns'][$name] = $this->column($name, $definition);
        }
        $catalog['appointments']['indexes'] = array_merge($catalog['appointments']['indexes'], $this->index(ClinicRoomSchema::INDEX, ['clinic_id','room_id','appointment_date','status'], false));
        foreach (ClinicRoomSchema::ROOM_COLUMNS as $name => $definition) $catalog['clinic_rooms']['columns'][$name] = $this->column($name, $definition);
        $catalog['clinic_rooms']['indexes'] = array_merge($catalog['clinic_rooms']['indexes'], $this->index(ClinicRoomSchema::ROOM_INDEX, ['clinic_id','is_active','id'], false));
        return $catalog;
    }

    public function testRoomPreflightAcceptsCompatibleReentryAndMissingExpansion(): void
    {
        $catalog = $this->catalog();
        self::assertNotContains(false, ClinicRoomSchema::validateCatalog($catalog));
        unset($catalog['appointments']['columns']['room_name_snapshot']);
        self::assertFalse(ClinicRoomSchema::validateCatalog($catalog)['room_name_snapshot'], 'Snapshot is mandatory for readiness even if other expansion exists.');
        unset($catalog['clinic_rooms'], $catalog['appointments']['columns']['room_id'], $catalog['appointments']['columns']['room_name_snapshot']);
        $catalog['appointments']['indexes'] = $this->index('PRIMARY', ['id'], true);
        self::assertSame(['room_id' => false, 'room_name_snapshot' => false, 'indexed' => false, 'rooms' => false], ClinicRoomSchema::validateCatalog($catalog));
    }

    public function testRoomPreflightRejectsIncompatibleObjectsBeforeDdl(): void
    {
        $mutations = [
            static function (&$c) { $c['appointments']['columns']['room_name_snapshot']['COLUMN_TYPE'] = 'varchar(50)'; },
            static function (&$c) { $c['appointments']['columns']['room_id']['IS_NULLABLE'] = 'NO'; },
            static function (&$c) { $c['appointments']['indexes'][1]['Column_name'] = 'room_id'; },
            static function (&$c) { $c['clinic_rooms']['engine'] = 'MyISAM'; },
            static function (&$c) { $c['clinic_rooms']['columns']['id']['EXTRA'] = ''; },
            static function (&$c) { $c['clinic_rooms']['columns']['name']['COLUMN_TYPE'] = 'text'; },
            static function (&$c) { $c['clinic_rooms']['columns']['is_active']['COLUMN_DEFAULT'] = '0'; },
            static function (&$c) { $c['clinic_rooms']['constraints'][] = ['CONSTRAINT_TYPE' => 'FOREIGN KEY']; },
            static function (&$c) { $c['clinic_rooms']['indexes'][1]['Ignored'] = 'YES'; },
            static function (&$c) { $c['clinics']['columns']['id']['COLUMN_TYPE'] = 'bigint unsigned'; },
        ];
        foreach ($mutations as $mutate) {
            $catalog = $this->catalog(); $mutate($catalog);
            try { ClinicRoomSchema::validateCatalog($catalog); self::fail('Accepted incompatible schema'); }
            catch (\RuntimeException $e) { self::assertNotSame('', $e->getMessage()); }
        }
    }

    public function testClinicOnlyHoursPreserveAdvancedWindowsButDoNotApplyThem(): void
    {
        $hours = ['start' => '09:00', 'end' => '17:00', 'days' => ['monday']];
        $profile = ['is_bookable' => true, 'weekly_hours' => ['monday' => [['start' => '10:00', 'end' => '11:00']]], 'exceptions' => ['2026-12-07' => []]];
        $snapshot = $profile;
        self::assertSame([[['start' => '09:00', 'end' => '17:00']], null], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, $profile, true));
        self::assertSame($snapshot, $profile);
        self::assertSame([[], 'OUTSIDE_CLINIC_HOURS'], Availability::resolveClinicOnlyWindows('2026-12-08', $hours, $profile, true));
        self::assertSame([null, 'PROVIDER_NOT_ELIGIBLE'], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, $profile, false));
        foreach ([false, 0, '0'] as $flag) {
            $profile['is_bookable'] = $flag;
            self::assertSame([[['start' => '09:00', 'end' => '17:00']], null], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, $profile, true));
        }
        $profile['is_bookable'] = 'false';
        self::assertSame([[['start' => '09:00', 'end' => '17:00']], null], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, $profile, true));
        self::assertSame([null, 'INVALID_CLINIC_HOURS'], Availability::resolveClinicOnlyWindows('invalid', $hours, null, true));
        $hours['days'] = [['monday']];
        self::assertSame([null, 'INVALID_CLINIC_HOURS'], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, null, true));
    }
}
