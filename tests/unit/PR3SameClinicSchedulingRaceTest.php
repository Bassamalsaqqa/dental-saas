<?php

declare(strict_types=1);
namespace Tests\Unit;

use CodeIgniter\I18n\Time;
use Tests\Support\ScheduleImpactFixture;
use Tests\Support\SchedulingWorkerCleanup;
use App\Services\AppointmentSchedulingService;
use App\Services\AppointmentEffectiveSchedule;

/** A booking queued behind a schedule apply must see the committed new hours. */
final class PR3SameClinicSchedulingRaceTest extends ScheduleImpactFixture
{
    private array $unconfirmedWorkers = [];
    private bool $rollbackFailed = false;

    protected function tearDown(): void
    {
        if ($this->unconfirmedWorkers || $this->rollbackFailed) {
            // Preserve the lock and fixture on inconclusive cleanup. The queue already reported the failure.
            Time::setTestNow();
            return;
        }
        SchedulingWorkerCleanup::rollback($this->db);
        $this->db->table('control_plane_audits')->whereIn('actor_user_id', $this->users)->delete();
        $this->db->table(AppointmentEffectiveSchedule::TABLE)->where('clinic_id', $this->clinic)->delete();
        Time::setTestNow();
        parent::tearDown();
    }

    public function testQueuedBookingRevalidatesAfterClinicHoursCommit(): void
    {
        Time::setTestNow(Time::parse('2030-01-07 06:00:00', 'UTC'));
        $cases = [
            ['operation' => 'hours', 'actor' => $this->actor, 'email' => $this->email, 'clinic' => $this->clinic,
                'payload' => ['working_hours_start' => '11:00', 'working_hours_end' => '17:00', 'appointment_duration' => '30',
                    'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']]],
            ['operation' => 'booking', 'actor' => $this->actor, 'email' => $this->email, 'clinic' => $this->clinic,
                'payload' => $this->payload(['appointment_date' => '2030-01-08', 'appointment_time' => '10:00'])],
        ];
        $results = $this->queue($cases);
        $this->assertTrue($results[0]['success'] ?? false, json_encode($results));
        $this->assertFalse($results[1]['success'] ?? true, json_encode($results));
        $this->assertSame('OUTSIDE_WORKING_HOURS', $results[1]['code'] ?? null, json_encode($results));
        $this->assertSame('11:00', $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'working_hours_start'])->get()->getRow('setting_value'));
        $this->assertSame(0, $this->db->table('appointments')->where('clinic_id', $this->clinic)->countAllResults());
        $this->assertSame(1, $this->db->table('control_plane_audits')->where(['actor_user_id' => $this->actor,
                'event_type' => 'doctor_scheduling_settings_update'])->countAllResults());
        $this->assertGreaterThan(0, $this->db->table('control_plane_audits')->where(['actor_user_id' => $this->actor,
                'event_type' => 'schedule_impact_bundle_part'])->countAllResults());
    }

    public static function collisions(): array
    {
        return ['doctor' => [0, true, '10:00'], 'room' => [1, false, '10:00'], 'adjacent' => [0, false, '10:30']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('collisions')]
    public function testQueuedResourceBookings(int $doctor, bool $differentRoom, string $time): void
    {
        $this->db->table('clinic_rooms')->insert(['clinic_id'=>$this->clinic, 'name'=>'Second', 'is_active'=>1]);
        $second = (int) $this->db->insertID();
        $base = $this->payload(['appointment_date'=>'2030-01-08']);
        $next = array_replace($base, ['appointment_time'=>$time, 'provider_user_id'=>$this->providers[$doctor],
            'room_id'=>$differentRoom ? $second : $this->room]);
        $cases = array_map(fn($payload) => ['operation'=>'booking', 'actor'=>$this->actor, 'email'=>$this->email,
            'clinic'=>$this->clinic, 'payload'=>$payload], [$base, $next]);
        $results = $this->queue($cases);
        self::assertTrue($results[0]['success'], json_encode($results));
        $adjacent = $time === '10:30';
        self::assertSame($adjacent, $results[1]['success'], json_encode($results));
        if (!$adjacent) self::assertSame('SLOT_UNAVAILABLE', $results[1]['code']);
        $rows = $this->visits();
        self::assertCount($adjacent ? 2 : 1, $rows);
        foreach ($rows as $i => $row) {
            self::assertSame((int)$results[$i]['id'], (int)$row['id']);
            foreach (['patient_id','provider_user_id','room_id','duration','appointment_date'] as $field) {
                self::assertSame((string)$cases[$i]['payload'][$field], (string)$row[$field]);
            }
            self::assertSame($cases[$i]['payload']['appointment_time'], substr($row['appointment_time'], 0, 5));
            self::assertSame('First', $row['room_name_snapshot']);
        }
    }

    public function testTwoDesksRegisteringTheSamePhoneRequireReviewBeforeASecondPatient(): void
    {
        $this->db->table('plans')->where('id',$this->plan)->update(['limits_json'=>'{"patients_active_max":10}']);
        $grant = ['module'=>'patients','action'=>'create'];
        $permission = $this->db->table('permissions')->where($grant)->get()->getRow('id');
        if (!$permission) {
            $this->db->table('permissions')->insert($grant + ['name'=>'Create patients']);
            $permission = $this->db->insertID();
        }
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $cases = [];
        foreach (['10:00','10:30'] as $time) {
            $cases[] = ['operation'=>'booking','actor'=>$this->actor,'email'=>$this->email,'clinic'=>$this->clinic,
                'payload'=>$this->payload(['appointment_date'=>'2030-01-08','appointment_time'=>$time]),
                'intake'=>['first_name'=>'Demo','last_name'=>'Intake','phone'=>'0591234567','email'=>null,
                    'date_of_birth'=>'1980-01-01','gender'=>'other','status'=>'active','created_by'=>$this->actor]];
        }
        [$first,$second] = $this->queue($cases);
        self::assertTrue($first['success'], json_encode($first));
        self::assertSame('PATIENT_REVIEW',$second['code'] ?? null);
        $patients = $this->db->table('patients')->where(['clinic_id'=>$this->clinic,'phone'=>'0591234567'])->get()->getResultArray();
        self::assertCount(1,$patients);
        self::assertSame([(int)$patients[0]['id']],array_map('intval',array_column($this->visits(),'patient_id')));
    }

    private function visits(): array
    {
        return $this->db->table('appointments')->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
    }

    public function testStaleAdviceCannotOverrideMembershipOrRoomRetirement(): void
    {
        Time::setTestNow(Time::parse('2030-01-07 06:00:00', 'UTC'));
        $service = new AppointmentSchedulingService($this->db);
        $this->db->table('users')->where('id', $this->providers[0])->update(['active'=>0]);
        $saved = $service->createForClinic($this->clinic, $this->payload(['appointment_date'=>'2030-01-08']), $this->actor);
        self::assertTrue($saved['success'], json_encode($saved));
        $before = $this->visits();
        self::assertSame($this->providers[0], (int)$before[0]['provider_user_id']);
        foreach (['PROVIDER_NOT_AVAILABLE','ROOM_NOT_AVAILABLE'] as $i => $code) {
            $provider = $this->providers[$i];
            $slots = $service->availableSlots($this->clinic, '2030-01-09', 30, $provider, roomId:$this->room, requireBookableResources:true);
            self::assertContains('10:00', array_column($slots, 'value'));
            if (!$i) {
                $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$provider])->update(['status'=>'inactive']);
            } else {
                $this->db->table('clinic_rooms')->where('id',$this->room)->update(['is_active'=>0]);
            }
            $attempt = $this->payload(['appointment_date'=>'2030-01-09','provider_user_id'=>$provider]);
            self::assertSame($code, $service->createForClinic($this->clinic, $attempt, $this->actor)['code']);
            self::assertSame($before, $this->visits());
        }
    }

    private function completedRevision(): array
    {
        self::assertFalse(config('ClinicOperations')->linkedScheduleAmendments);
        $service = new AppointmentSchedulingService($this->db);
        $created = $service->createForClinic($this->clinic, $this->payload(['appointment_date'=>'2026-01-05']), $this->actor);
        self::assertTrue($created['success']);
        $id = (int)$created['id'];
        $this->db->table('appointments')->where('id', $id)->update(['status'=>'completed']);
        $original = $this->visits();
        $prior = array_intersect_key($original[0], array_flip(AppointmentEffectiveSchedule::FIELDS));
        $this->db->table(AppointmentEffectiveSchedule::TABLE)->insert([
            'clinic_id'=>$this->clinic, 'appointment_id'=>$id, 'revision'=>1, 'previous_revision'=>0,
            'actor_user_id'=>$this->actor, 'reason'=>'Synthetic earlier correction',
            'request_key'=>bin2hex(random_bytes(16)), 'request_fingerprint'=>bin2hex(random_bytes(32)),
            'recorded_at'=>'2026-01-06 07:00:00', 'prior_schedule'=>json_encode($prior + ['status'=>'completed'], JSON_THROW_ON_ERROR),
            'appointment_date'=>'2026-01-06', 'timezone'=>'Asia/Hebron',
            'start_utc'=>'2026-01-06 08:00:00', 'end_utc'=>'2026-01-06 08:30:00',
        ] + $prior);
        $history = fn() => $this->db->table(AppointmentEffectiveSchedule::TABLE)->where('clinic_id',$this->clinic)->get()->getResultArray();
        $before = $history();
        self::assertCount(1, $before);
        return [$service, $id, $original, $history, $before];
    }

    public function testDisabledAmendmentPreservesCompletedRevision(): void
    {
        [$service, $id, $original, $history, $before] = $this->completedRevision();
        $effective = new AppointmentEffectiveSchedule($this->db);
        self::assertTrue($effective->ready());
        self::assertFalse($effective->writable());
        $result = $service->updateForClinic($this->clinic, $id, [
            'amendment_key' => bin2hex(random_bytes(16)), 'amendment_revision' => '1',
            'amendment_reason' => 'Correct recorded start time',
            'appointment_date' => '2026-01-06', 'appointment_time' => '11:00',
            'duration' => 30, 'provider_user_id' => $this->providers[0], 'room_id' => $this->room,
        ], $this->actor);
        self::assertFalse($result['success']);
        self::assertSame('SCHEMA_NOT_READY', $result['code']);
        self::assertSame($original, $this->visits());
        self::assertSame($before, $history());
    }

    public function testExistingRevisionRemainsVisibleAndLockedWithWritesOff(): void
    {
        [$service, $id, $original, $history, $before] = $this->completedRevision();
        $model = new \App\Models\AppointmentModel($this->db);
        self::assertSame([], $model->getAppointmentsByDateByClinic($this->clinic,'2026-01-05'));
        $rows = $model->getAppointmentsByDateByClinic($this->clinic,'2026-01-06');
        self::assertCount(1, $rows);
        self::assertSame($id, (int)$rows[0]['id']);
        self::assertSame(1, (int)$rows[0]['schedule_revision']);
        $edit = $service->updateForClinic($this->clinic, $id, ['appointment_time'=>'12:00'], $this->actor);
        self::assertSame('PAST_APPOINTMENT_LOCKED', $edit['code']);
        self::assertSame($original, $this->visits());
        self::assertSame($before, $history());
    }

    public static function startupFailures(): array
    {
        return ['first worker' => [0], 'after first SQL barrier' => [1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('startupFailures')]
    public function testFailedWorkerStartupCleansQueue(int $failAt): void
    {
        $case = ['operation' => 'booking', 'actor' => $this->actor, 'email' => $this->email,
            'clinic' => $this->clinic, 'payload' => $this->payload(['appointment_date' => '2030-01-08'])];
        $directory = null;
        $started = [];
        $open = static function ($command, $descriptors, &$pipes, $cwd) use ($failAt, &$directory, &$started) {
            $directory = dirname($command[2]);
            if (count($started) === $failAt) {
                return false;
            }
            return $started[] = proc_open($command, $descriptors, $pipes, $cwd);
        };

        try {
            $this->queue([$case, $case], $open);
            self::fail('Expected simulated startup failure.');
        } catch (\RuntimeException $e) {
            self::assertSame("Unable to start scheduling worker {$failAt}.", $e->getMessage());
        }
        self::assertCount($failAt, $started);
        foreach ($started as $worker) {
            self::assertSame('resource (closed)', gettype($worker));
        }
        self::assertDirectoryDoesNotExist($directory);
        self::assertSame(0, $this->db->transDepth);
        self::assertSame([], $this->visits());
    }

    private function queue(array $cases, ?callable $open = null): array
    {
        $open ??= proc_open(...);
        $directory = sys_get_temp_dir() . '/pr3-same-clinic-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($directory, 0700));
        $primary = null;
        $processes = $pipes = $waiting = [];
        $expected = [
            "SELECT id FROM roles WHERE id = {$this->role} FOR UPDATE",
            "SELECT id, status FROM clinics WHERE id = {$this->clinic} FOR UPDATE",
        ];
        try {
            $this->db->transBegin();
            $this->db->query('SELECT id FROM roles WHERE id=? FOR UPDATE', [$this->role]);
            // Start the first writer. Its blocked role query proves it already owns the clinic mutex.
            foreach ($cases as $i => $case) {
                $case['report_connection'] = true;
                file_put_contents($directory . '/input' . $i . '.json', json_encode($case, JSON_THROW_ON_ERROR));
                $process = $open([PHP_BINARY, ROOTPATH . 'tests/_support/pr3_lock_order_worker.php',
                    $directory . '/input' . $i . '.json', $directory . '/probe' . $i, $directory . '/ready' . $i],
                    [0 => ['pipe', 'r'], 1 => ['file', $directory . '/stdout' . $i, 'w'],
                        2 => ['file', $directory . '/stderr' . $i, 'w']], $pipes[$i], ROOTPATH);
                if (!is_resource($process)) {
                    throw new \RuntimeException("Unable to start scheduling worker {$i}.");
                }
                $processes[$i] = $process;
                $this->assertIsResource($processes[$i]);
                fclose($pipes[$i][0]);
                $deadline = microtime(true) + 6;
                $entered = false;
                do {
                    clearstatcache();
                    $status = proc_get_status($processes[$i]);
                    if (!SchedulingWorkerCleanup::running($status)) {
                        throw new \RuntimeException('Worker exited before deterministic barrier: '
                            . file_get_contents($directory . '/stderr' . $i) . ' ' . file_get_contents($directory . '/stdout' . $i));
                    }
                    $ready = $directory . '/ready' . $i;
                    $id = is_file($ready) ? (int) file_get_contents($ready) : 0;
                    if ($id > 0) {
                        $waiting[$id] = $expected[$i];
                        $live = array_column($this->db->query('SHOW FULL PROCESSLIST')->getResultArray(), 'Info', 'Id');
                        $entered = count($waiting) === $i + 1 && !array_diff_assoc($waiting, $live);
                        if ($entered) { break; }
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                $this->assertTrue($entered, 'Actual mutator must reach its deterministic SQL barrier.');
            }
            // The same account can see both statements without PROCESS privileges.
            $probe = \Config\Database::connect('tests', false);
            try {
                foreach (['roles' => $this->role, 'clinics' => $this->clinic] as $table => $row) {
                    $probe->transBegin();
                    try {
                        $probe->connID->query("SELECT id FROM $table WHERE id = $row FOR UPDATE NOWAIT");
                        self::assertSame(1205, $probe->connID->errno, $table);
                    } catch (\mysqli_sql_exception $e) {
                        self::assertSame(1205, $e->getCode(), $table);
                    } finally {
                        $probe->transRollback();
                    }
                }
            } finally {
                $probe->close();
            }
            $live = array_column($this->db->query('SHOW FULL PROCESSLIST')->getResultArray(), 'Info', 'Id');
            self::assertSame([], array_diff_assoc($waiting, $live));
            $this->db->transCommit();
            $results = [];
            foreach ($processes as $i => $process) {
                $deadline = microtime(true) + 15;
                do {
                    $status = proc_get_status($process);
                    if (!SchedulingWorkerCleanup::running($status)) { break; }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                $this->assertFalse($status['running'], 'Scheduling worker exceeded finite deadline.');
                $out = file_get_contents($directory . '/stdout' . $i);
                $err = file_get_contents($directory . '/stderr' . $i);
                $exitCode = proc_close($process); unset($processes[$i]);
                $this->assertSame(0, $status['exitcode'] >= 0 ? $status['exitcode'] : $exitCode, $err . ' ' . $out);
                $results[$i] = json_decode($out, true);
                $this->assertIsArray($results[$i], $err . ' ' . $out);
            }
            return $results;
        } catch (\Throwable $error) {
            $primary = $error;
            throw $error;
        } finally {
            $errors = SchedulingWorkerCleanup::finish($processes, $this->db, static function () use ($directory): void {
                foreach (glob($directory . '/*') ?: [] as $path) {
                    if (is_file($path)) unlink($path);
                }
                rmdir($directory);
            });
            $this->unconfirmedWorkers = $processes;
            $this->rollbackFailed = $this->db->transDepth > 0;
            if ($errors) {
                $message = implode("\n", $errors);
                if ($primary === null) throw new \RuntimeException($message);
                fwrite(STDERR, "Scheduling cleanup failed: $message\n");
            }
        }
    }
}
