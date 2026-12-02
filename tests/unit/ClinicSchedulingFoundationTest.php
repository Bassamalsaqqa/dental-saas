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
    public function testDefaultAndCompatibilityModes(): void
    {
        self::assertSame('legacy', Settings::resolveMode());
        foreach ([false, 0, '0', 'false'] as $flag) self::assertSame('legacy', Settings::resolveMode(null, $flag));
        foreach ([true, 1, '1', 'true'] as $flag) self::assertSame('advanced', Settings::resolveMode(null, $flag));
        foreach (['legacy', 'advanced', 'clinic_only'] as $mode) self::assertSame($mode, Settings::resolveMode($mode));
        self::assertSame('clinic_only', Settings::resolveMode('clinic_only', '1'));
    }

    public function testConflictingOrMalformedModesFailClosed(): void
    {
        foreach ([['', null], ['simple', null], [[], null], [false, null], ['legacy', '1'], ['advanced', '0'], ['clinic_only', '0'], [null, 'yes'], [null, []], [null, '']] as [$mode, $flag]) {
            try { Settings::resolveMode($mode, $flag); self::fail('Accepted invalid mode'); }
            catch (DomainException $e) { self::assertNotSame('', $e->getMessage()); }
        }
    }

    private function settingsDb(?array $modeRow, ?array $flagRow): BaseConnection
    {
        $db = $this->createMock(BaseConnection::class);
        $builder = $this->getMockBuilder(BaseBuilder::class)->disableOriginalConstructor()->onlyMethods(['where','get'])->getMock();
        $result = $this->createMock(BaseResult::class);
        $db->method('table')->with('settings')->willReturn($builder);
        $builder->method('where')->willReturnSelf();
        $builder->method('get')->willReturn($result);
        $result->method('getRowArray')->willReturnOnConsecutiveCalls($modeRow, $flagRow, $modeRow);
        return $db;
    }

    public function testExplicitModeRuntimeResolverDoesNotWriteOrActivateSettings(): void
    {
        $row = ['setting_type' => 'string', 'setting_value' => 'clinic_only'];
        self::assertSame('clinic_only', (new Settings($this->settingsDb($row, null)))->mode(10));
        self::assertTrue((new ProviderDirectoryService($this->settingsDb($row, null)))->isEnabled(10));
    }

    public function testStoredNullIsInvalidRatherThanUnset(): void
    {
        $this->expectException(DomainException::class);
        (new Settings($this->settingsDb(['setting_type' => 'json', 'setting_value' => 'null'], null)))->mode(10);
    }

    public function testMissingModeUsesLegacyFlagAndExplicitConflictsAreRejectedOnRead(): void
    {
        self::assertSame('advanced', (new Settings($this->settingsDb(null, ['setting_type' => 'string', 'setting_value' => '1'])))->mode(10));
        $this->expectException(DomainException::class);
        (new Settings($this->settingsDb(['setting_type' => 'string', 'setting_value' => 'legacy'], ['setting_type' => 'string', 'setting_value' => '1'])))->mode(10);
    }

    public function testMissingClinicFailsBeforeAnySettingsQuery(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->expects(self::never())->method('table');
        $this->expectException(DomainException::class);
        (new Settings($db))->mode(0);
    }

    public function testHoursDtoPreservesExplicitAdvancedModeAndRejectsOldFlagOverride(): void
    {
        $input = ['working_hours_start' => '09:00', 'working_hours_end' => '17:00', 'working_days' => ['monday'], 'appointment_duration' => '30'];
        foreach ([null, '0'] as $proposedFlag) {
            $db = $this->settingsDb(['setting_type' => 'string', 'setting_value' => 'advanced'], null);
            $reflection = new \ReflectionClass(\App\Services\ScheduleImpactService::class);
            $service = $reflection->newInstanceWithoutConstructor();
            $reflection->getProperty('clinicSettings')->setValue($service, new Settings($db));
            if ($proposedFlag !== null) {
                $input['dynamic_doctor_scheduling_enabled'] = $proposedFlag;
                try { $service->validateProposedHoursDto($input, 10); self::fail('Old flag overrode explicit mode'); }
                catch (DomainException $e) { self::assertSame('invalidInput', $e->getMessage()); }
            } else {
                self::assertSame('1', $service->validateProposedHoursDto($input, 10)['dynamic_doctor_scheduling_enabled']);
            }
        }
    }

    public function testExplicitProposedModeIsNormalizedAndConflictingFlagRejected(): void
    {
        $input=['scheduling_mode'=>'clinic_only','working_hours_start'=>'09:00','working_hours_end'=>'17:00','working_days'=>['monday'],'appointment_duration'=>'30'];
        $service=new \App\Services\ScheduleImpactService($this->createMock(BaseConnection::class));
        $dto=$service->validateProposedHoursDto($input);
        self::assertSame('clinic_only',$dto['scheduling_mode']);self::assertSame('1',$dto['dynamic_doctor_scheduling_enabled']);
        foreach (['',[],false,'simple'] as $mode) {
            try { $service->validateProposedHoursDto(array_replace($input,['scheduling_mode'=>$mode]));self::fail(); }
            catch (DomainException $e) { self::assertSame('invalidInput',$e->getMessage()); }
        }
        try { $service->validateProposedHoursDto($input+['dynamic_doctor_scheduling_enabled'=>'0']);self::fail(); }
        catch (DomainException $e) { self::assertSame('invalidInput',$e->getMessage()); }
    }

    public function testAdvancedReadinessDoesNotRequireRooms(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('tableExists')->willReturnCallback(static fn($table) => $table === 'clinic_provider_profiles');
        $db->method('fieldExists')->with('provider_user_id', 'appointments')->willReturn(true);
        $directory = new ProviderDirectoryService($db);
        self::assertTrue($directory->isSchemaReadyForMode('advanced'));
        self::assertTrue($directory->isSchemaReadyForMode('legacy'));
        self::assertFalse($directory->isSchemaReadyForMode('clinic_only'));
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
        self::assertSame([[], 'PROVIDER_ON_LEAVE'], Availability::resolveEffectiveWindows('2026-12-07', $hours, $profile));
        self::assertSame([[], 'OUTSIDE_CLINIC_HOURS'], Availability::resolveClinicOnlyWindows('2026-12-08', $hours, $profile, true));
        self::assertSame([null, 'PROVIDER_NOT_ELIGIBLE'], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, $profile, false));
        foreach ([false, 0, '0'] as $flag) {
            $profile['is_bookable'] = $flag;
            self::assertSame([null, 'PROVIDER_NOT_BOOKABLE'], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, $profile, true));
        }
        $profile['is_bookable'] = 'false';
        self::assertSame([null, 'PROVIDER_PROFILE_CORRUPT'], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, $profile, true));
        self::assertSame([null, 'INVALID_CLINIC_HOURS'], Availability::resolveClinicOnlyWindows('invalid', $hours, null, true));
        $hours['days'] = [['monday']];
        self::assertSame([null, 'INVALID_CLINIC_HOURS'], Availability::resolveClinicOnlyWindows('2026-12-07', $hours, null, true));
    }
}
