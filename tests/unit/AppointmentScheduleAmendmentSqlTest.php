<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\AppointmentModel;
use App\Services\AppointmentEffectiveSchedule;
use App\Services\AppointmentSchedulingService;
use Config\Database;
use Scripts\TestDatabasePreflight;
use Tests\Support\ScheduleImpactFixture;

require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

/** Run on the explicitly migrated, preflight-verified synthetic schema. */
final class AppointmentScheduleAmendmentSqlTest extends ScheduleImpactFixture
{
    protected function setUp(): void
    {
        $config = new Database();
        if ($config->defaultGroup !== 'tests' || TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default)) {
            throw new \RuntimeException('Isolated target required.');
        }
        $db = Database::connect('tests');
        if (TestDatabasePreflight::validateLiveConnection($db) || !TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']
            || !$db->tableExists(AppointmentEffectiveSchedule::TABLE)) {
            throw new \RuntimeException('Verified target with the staged amendment schema required.');
        }
        parent::setUp();
        config('ClinicOperations')->linkedScheduleAmendments = true;
        $this->setting('dynamic_doctor_scheduling_enabled', false);
        $this->setting('booking_chair_names', ['Legacy room', 'Second chair']);
        $this->setting('booking_chair_count', 2);
    }

    protected function tearDown(): void
    {
        config('ClinicOperations')->linkedScheduleAmendments = false;
        if (isset($this->clinic)) {
            $this->db->table(AppointmentEffectiveSchedule::TABLE)->where('clinic_id', $this->clinic)->delete();
            $this->db->table('examinations')->where('clinic_id', $this->clinic)->delete();
            $this->db->table('appointments')->where('clinic_id', $this->clinic)->delete();
            $this->db->table('clinic_rooms')->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->delete();
        }
        parent::tearDown();
    }

    public function testMissedQueueShowsTheEarliestRemainingBookingForTheSamePatient(): void
    {
        $service = new AppointmentSchedulingService($this->db);
        $model = new AppointmentModel($this->db);
        $day = $this->futureWorkingDate();
        $ids = [];
        foreach (['10:00', '11:00', '12:00'] as $time) {
            $payload = $this->payload(['appointment_date'=>$day, 'appointment_time'=>$time]);
            $created = $service->createForClinic($this->clinic, $payload, $this->actor);
            self::assertTrue($created['success'], json_encode($created));
            $ids[] = (int) $created['id'];
        }
        $appointments = $this->db->table('appointments');
        $appointments->where(['clinic_id'=>$this->clinic, 'id'=>$ids[0]])
            ->update(['status'=>'no_show', 'appointment_date'=>date('Y-m-d', strtotime('-1 day'))]);
        $missed = fn() => $model->getAppointmentsByClinic($this->clinic, 10, 0, '', 'recent_missed');
        foreach (['11:00:00', '12:00:00', null] as $i=>$expected) {
            $rows = $missed();
            self::assertCount(1, $rows);
            self::assertSame($ids[0], (int) $rows[0]['id']);
            $next = $rows[0]['next_appointment'];
            if ($expected) {
                self::assertSame($this->patient, (int) $next['patient_id']);
                self::assertSame($day, $next['appointment_date']);
                self::assertSame($expected, $next['appointment_time']);
                $appointments->where(['clinic_id'=>$this->clinic, 'id'=>$ids[$i + 1]])->update(['status'=>'cancelled']);
            } else {
                self::assertNull($next);
            }
        }
    }

    private function amendmentForm(int $id, ?string $retry = null, ?string $notice = null): array
    {
        $page = $this->withSession()->withHeaders([])->get("/appointment/$id/edit?correct_schedule=1" . ($retry ? "&retry=$retry" : ""));
        $page->assertStatus(200);
        if ($notice) {
            self::assertTrue($page->seeXPath('//section[@role="alert" and @autofocus]'));
            self::assertStringContainsString(esc(lang($notice)), $page->getBody());
        }
        $document = new \DOMDocument();
        $document->loadHTML($page->getBody(), LIBXML_NOERROR | LIBXML_NONET);
        $xpath = new \DOMXPath($document);
        $form = '//form[@method="post" and @action="' . base_url("appointment/$id/update") . '"]';
        self::assertSame(1, $xpath->query("$form//textarea[@name='amendment_reason' and @required]")->length);
        $fields = [];
        foreach (['patient_id', 'appointment_type', 'amendment_key', 'amendment_revision', 'appointment_date', 'appointment_time'] as $name) {
            $fields[$name] = $xpath->evaluate("string($form//input[@name='$name' and not(@disabled)]/@value)");
        }
        $duration = "$form//input[@type='number' and @name='duration' and not(@disabled)]";
        self::assertSame(1, $xpath->query($duration)->length);
        $fields['duration'] = $xpath->evaluate("string($duration/@value)");
        foreach (['provider_user_id', 'room_id'] as $name) {
            $fields[$name] = $xpath->evaluate("string($form//select[@name='$name' and not(@disabled)]/option[@selected]/@value)");
        }
        return $fields;
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['scheduled'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['completed'])]
    public function testRoutedLinkedVisitCorrectionPreservesEvidenceAndReopensAfterConflict(string $status): void
    {
        $initial = $this->payload([
            'clinic_id' => $this->clinic, 'appointment_id' => $this->prefix, 'created_by' => $this->actor,
            'status' => $status, 'appointment_date' => $status === 'completed' ? '2026-01-05' : $this->futureWorkingDate(),
        ]);
        self::assertTrue($this->db->table('appointments')->insert($initial));
        $id = (int) $this->db->insertID();
        $link = ['clinic_id' => $this->clinic, 'appointment_id' => $id];
        self::assertTrue($this->db->table('examinations')->insert($link + [
            'patient_id' => $this->patient, 'examination_id' => $this->prefix, 'examination_date' => $initial['appointment_date'],
            'created_by' => $this->actor, 'status' => 'completed',
        ]));
        $evidence = fn() => [
            'visit' => $this->db->table('appointments')->where(['clinic_id' => $this->clinic, 'id' => $id])->get()->getRowArray(),
            'exams' => $this->db->table('examinations')->where($link)->get()->getResultArray(),
        ];
        $revisions = fn() => $this->db->table(AppointmentEffectiveSchedule::TABLE)->where($link)->get()->getResultArray();
        $before = $evidence();
        self::assertSame($status, $before['visit']['status']);
        self::assertCount(1, $before['exams']);

        $path = "appointment/$id";
        $edit = $this->get("/$path/edit");
        $edit->assertStatus(200);
        self::assertTrue($edit->seeXPath("//a[contains(@href, '/$path/edit?correct_schedule=1')]"));
        $change = [
            'appointment_date' => $this->futureWorkingDate(1), 'appointment_time' => '11:30',
            'amendment_reason' => 'Corrected start from the clinic diary',
        ] + $this->amendmentForm($id);
        self::assertSame('0', $change['amendment_revision']);
        $otherTab = ['appointment_time' => '12:00', 'amendment_reason' => 'Later start'] + $this->amendmentForm($id);
        self::assertSame('0', $otherTab['amendment_revision']);
        self::assertNotSame($change['amendment_key'], $otherTab['amendment_key']);
        $submit = function (array $fields) use ($path) {
            $security = config('Security');
            $hash = csrf_hash();
            return $this->withSession()->withHeaders([
                'Cookie' => $security->cookieName . '=' . $hash, $security->headerName => $hash,
            ])->post("/$path/update", $fields + [$security->tokenName => $hash]);
        };
        $submit($change)->assertRedirectTo(base_url($path));
        $saved = $revisions();
        self::assertCount(1, $saved);
        self::assertSame(1, (int) $saved[0]['revision']);
        self::assertSame($change['amendment_key'], $saved[0]['request_key']);
        self::assertSame($change['amendment_reason'], $saved[0]['reason']);
        self::assertSame($this->actor, (int) $saved[0]['actor_user_id']);
        $submit($change)->assertRedirectTo(base_url($path));

        $conflict = $submit($otherTab);
        $conflict->assertRedirect();
        parse_str(parse_url($conflict->getRedirectUrl(), PHP_URL_QUERY), $query);
        self::assertSame('1', $query['correct_schedule']);
        $current = $this->amendmentForm($id, $query['retry'], 'AppointmentEdit.correctionChanged');
        self::assertNotSame($change['amendment_key'], $current['amendment_key']);
        self::assertSame('1', $current['amendment_revision']);
        self::assertSame($change['appointment_date'], $current['appointment_date']);
        self::assertSame($change['appointment_time'], $current['appointment_time']);
        $details = $this->withSession()->withHeaders([])->get("/$path");
        $details->assertStatus(200);
        $details->assertSee($initial['appointment_id'] . ' · ' . lang($status === 'scheduled' ? 'UI.appointmentStageBooked' : 'UI.appointmentStageCompleted'), 'p');
        $details->assertSee($change['amendment_reason'], 'dd');
        foreach ([$initial, $change] as $schedule) {
            $details->assertSee(formatDate($schedule['appointment_date']) . ' · ' . formatTime($schedule['appointment_time']), 'bdi');
        }
        $missing = $submit(['amendment_reason' => ' ', 'appointment_time' => '12:30'] + $current);
        $missing->assertRedirect();
        parse_str(parse_url($missing->getRedirectUrl(), PHP_URL_QUERY), $query);
        $retry = $this->amendmentForm($id, $query['retry'], 'DoctorSchedulingOutcome.amendmentReasonRequired');
        self::assertSame($current['amendment_key'], $retry['amendment_key']);
        self::assertSame($current['amendment_revision'], $retry['amendment_revision']);
        self::assertSame('12:30', $retry['appointment_time']);
        self::assertSame($saved, $revisions());
        self::assertSame($before, $evidence());
        self::assertSame(1, $this->db->table('activity_logs')->where([
            'clinic_id' => $this->clinic, 'entity_type' => 'appointment', 'entity_id' => $id, 'action' => 'schedule_amendment',
        ])->countAllResults());
    }

    public function testCompletedCorrectionHasOneRevisionAndLeavesFutureSlotAvailable(): void
    {
        $service = new AppointmentSchedulingService($this->db);
        $base = $this->payload(['appointment_date' => '2026-01-05']);
        $created = $service->createForClinic($this->clinic, $base, $this->actor);
        self::assertTrue($created['success'], json_encode($created));
        $id = (int) $created['id'];
        $this->db->table('appointments')->where('clinic_id', $this->clinic)->where('id', $id)->update(['status' => 'completed',
            'provider_user_id'=>null, 'room_id'=>null, 'room_name_snapshot'=>null, 'chair_name'=>'Legacy room']);
        $before = $this->db->table('appointments')->where('id', $id)->get()->getRowArray();
        $terms = [
            'appointment_date' => $this->futureWorkingDate(), 'appointment_time' => '10:30',
            'provider_user_id'=>$this->providers[0], 'room_id'=>$this->room, 'amendment_key' => str_repeat('a', 32),
            'amendment_revision' => 0, 'amendment_reason' => 'Corrected clinic schedule record',
        ];
        $missing = ['amendment_reason' => ''] + $terms;
        self::assertSame('AMENDMENT_REASON_REQUIRED', $service->updateForClinic($this->clinic, $id, $missing, $this->actor)['code']);
        $saved = $service->updateForClinic($this->clinic, $id, $terms, $this->actor);
        self::assertTrue($saved['success'], json_encode($saved));
        self::assertSame('completed', $saved['appointment']['status']);
        self::assertTrue($service->updateForClinic($this->clinic, $id, $terms, $this->actor)['success']);
        self::assertSame('AMENDMENT_CONFLICT', $service->updateForClinic($this->clinic, $id, ['appointment_time' => '11:00'] + $terms, $this->actor)['code']);
        self::assertSame('AMENDMENT_CONFLICT', $service->updateForClinic($this->clinic, $id, ['amendment_key' => str_repeat('b', 32)] + $terms, $this->actor)['code']);
        self::assertSame($before, $this->db->table('appointments')->where('id', $id)->get()->getRowArray());
        $revisions = $this->db->table(AppointmentEffectiveSchedule::TABLE)->where('clinic_id', $this->clinic)->where('appointment_id', $id)->get()->getResultArray();
        self::assertCount(1, $revisions);
        self::assertSame('Legacy room', json_decode($revisions[0]['prior_schedule'], true)['legacy_chair_name']);
        self::assertNull($revisions[0]['legacy_chair_name']);
        self::assertSame($this->room, (int) $revisions[0]['room_id']);
        $schedule = new AppointmentModel($this->db);
        self::assertSame([], $schedule->getAppointmentsByDateByClinic($this->clinic, '2026-01-05'));
        self::assertSame([$id], array_map('intval', array_column($schedule->getCalendarAppointmentsByClinic($this->clinic, $terms['appointment_date'], $terms['appointment_date']), 'id')));
        $new = $service->createForClinic($this->clinic, array_replace($base, array_intersect_key($terms, $base)), $this->actor);
        self::assertTrue($new['success'], json_encode($new));
        config('ClinicOperations')->linkedScheduleAmendments = false;
        self::assertEqualsCanonicalizing([$id, (int) $new['id']], array_map('intval', array_column(
            $schedule->getAppointmentsByDateByClinic($this->clinic, $terms['appointment_date']), 'id'
        )));
        self::assertSame('SCHEMA_NOT_READY', $service->updateForClinic($this->clinic, $id, $terms, $this->actor)['code']);
        $token = (new \App\Models\ApiTokenModel())->generateToken($this->actor, 'schedule-parity');
        $headers = ['Authorization'=>'Bearer '.$token, 'X-Clinic-Id'=>(string)$this->clinic, 'Content-Type'=>'application/json'];
        $keys = array_flip([...AppointmentEffectiveSchedule::FIELDS, 'schedule_revision']);
        foreach ([$id, (int) $new['id']] as $target) {
            $path = '/api/v1/appointments/'.$target;
            $get = $this->withHeaders($headers)->get($path);
            $get->assertStatus(200);
            $current = json_decode($get->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($target === $id ? 1 : 0, (int) $current['schedule_revision']);
            if ($target === $id) {
                self::assertSame(array_intersect_key($before, array_flip(AppointmentEffectiveSchedule::FIELDS)), $current['original_schedule']);
            }
            $notes = 'Updated through Bearer '.$target;
            $put = $this->withHeaders($headers)->withBody(json_encode(['notes'=>$notes]))->put($path);
            $put->assertStatus(200);
            $updated = json_decode($put->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($notes, $updated['notes']);
            foreach ($keys as $field => $_) {
                self::assertArrayHasKey($field, $updated);
                self::assertSame($current[$field], $updated[$field], $field);
            }
        }
        $stored = $this->db->table('appointments')->where(['clinic_id'=>$this->clinic, 'id'=>$id])->get()->getRowArray();
        self::assertSame('Updated through Bearer '.$id, $stored['notes']);
        self::assertSame(array_intersect_key($before, $keys), array_intersect_key($stored, $keys));
        self::assertSame($revisions, $this->db->table(AppointmentEffectiveSchedule::TABLE)
            ->where('clinic_id', $this->clinic)->get()->getResultArray());
    }

    public function testArrivedVisitCanBeCorrectedWithoutReversingItsStage(): void
    {
        $scheduling = new AppointmentSchedulingService($this->db);
        $result = $scheduling->createForClinic($this->clinic, $this->payload([
            'room_id' => $this->room,
        ]), $this->actor);
        self::assertTrue($result['success'], json_encode($result));
        $id = (int) $result['id'];
        $this->db->table('appointments')->where(['clinic_id' => $this->clinic, 'id' => $id])->update(['status' => 'arrived']);
        $before = $this->db->table('appointments')->where('id', $id)->get()->getRowArray();
        $terms = [
            'appointment_time' => '12:30', 'amendment_key' => bin2hex(random_bytes(16)), 'amendment_revision' => 0,
            'amendment_reason' => 'Synthetic correction after check-in',
        ];
        self::assertSame('STATUS_TRANSITION_FORBIDDEN', $scheduling->updateForClinic(
            $this->clinic, $id, ['status' => 'scheduled'] + $terms, $this->actor
        )['code']);
        $saved = $scheduling->updateForClinic($this->clinic, $id, $terms, $this->actor);
        self::assertTrue($saved['success'], json_encode($saved));
        self::assertSame('arrived', $saved['appointment']['status']);
        self::assertSame($before, $this->db->table('appointments')->where('id', $id)->get()->getRowArray());
    }

    public static function providerModes(): iterable
    {
        yield 'advanced' => ['advanced'];
        yield 'clinic only' => ['clinic_only'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerModes')]
    public function testLinkedCorrectionReassignsDoctorAndKeepsOriginalResource(string $mode): void
    {
        $this->setting('dynamic_doctor_scheduling_enabled', true);
        $this->setting('scheduling_mode', $mode);
        $rooms = [];
        foreach ([[$this->clinic, 'Original room'], [$this->clinic, 'Corrected room'], [$this->otherClinic, 'Foreign room']] as [$clinic, $name]) {
            self::assertTrue($this->db->table('clinic_rooms')->insert(['clinic_id' => $clinic, 'name' => $name, 'is_active' => 1]));
            $rooms[] = (int) $this->db->insertID();
        }
        [$roomId, $nextRoomId, $foreignRoomId] = $rooms;
        $scheduling = new AppointmentSchedulingService($this->db);
        $initial = $this->payload(['room_id' => $roomId]);
        $result = $scheduling->createForClinic($this->clinic, $initial, $this->actor);
        self::assertTrue($result['success'], json_encode($result));
        $id = (int) $result['id'];
        $this->db->table('examinations')->insert([
            'clinic_id' => $this->clinic, 'patient_id' => $this->patient, 'appointment_id' => $id,
            'examination_id' => $this->prefix, 'examination_date' => $initial['appointment_date'],
            'created_by' => $this->actor, 'status' => 'completed',
        ]);
        $original = $this->db->table('appointments')->where('id', $id)->get()->getRowArray();
        $terms = [
            'provider_user_id' => $this->providers[1], 'appointment_time' => '11:00',
            'amendment_key' => bin2hex(random_bytes(16)), 'amendment_revision' => 0,
            'amendment_reason' => 'Synthetic reassignment after clinical documentation',
        ];
        $terms['room_id'] = $nextRoomId;
        self::assertSame('ROOM_NOT_AVAILABLE', $scheduling->updateForClinic(
                $this->clinic, $id, ['room_id' => $foreignRoomId] + $terms, $this->actor
        )['code']);
        $saved = $scheduling->updateForClinic($this->clinic, $id, $terms, $this->actor);
        self::assertTrue($saved['success'], json_encode($saved));
        self::assertSame($this->providers[1], (int) $saved['appointment']['provider_user_id']);
        self::assertSame($nextRoomId, isset($saved['appointment']['room_id']) ? (int) $saved['appointment']['room_id'] : null);
        self::assertSame($original, $this->db->table('appointments')->where('id', $id)->get()->getRowArray());
        $clinical = (new \App\Services\ClinicalAppointmentContextService($this->db))->resolve($this->clinic, $this->patient, $id);
        self::assertSame(1, (int) $clinical['schedule_revision']);
        self::assertSame($this->providers[1], (int) $clinical['provider_user_id']);
        $slot = $scheduling->createForClinic($this->clinic, array_replace(
            $initial, array_intersect_key($terms, $initial), ['appointment_time' => '11:00']
        ), $this->actor);
        self::assertSame('SLOT_UNAVAILABLE', $slot['code']);
    }

    public function testReminderClaimRejectsReplacedRevisionAtTheSameTime(): void
    {
        $trigger = 'appointment_reminder';
        $source = [
            'id' => 123, 'clinic_id' => $this->clinic, 'patient_id' => $this->patient,
            'appointment_date' => '2026-12-23', 'appointment_time' => '15:00:00', 'status' => 'scheduled',
        ];
        $notification = ['clinic_id' => $this->clinic, 'recipient_id' => $this->patient, 'recipient_type' => 'patient'];
        $patient = ['clinic_id' => $this->clinic, 'id' => $this->patient];
        $formatter = new \App\Services\ClinicWorkflowFormatter(['timezone' => 'Asia/Hebron']);
        $now = new \DateTimeImmutable('2026-12-23 14:00:00', $formatter->timezone);
        $key = \App\Services\ClinicWorkflowClaimService::scheduleKey($trigger, $source);
        $canClaim = fn(string $key, array $row): bool => \App\Services\ClinicWorkflowClaimService::sourceMatches(
            $notification, ['workflow_trigger' => $trigger, 'workflow_key' => $key], $row, $patient,
            $this->clinic, $formatter, $now
        );
        self::assertTrue($canClaim($key, $source), 'Legacy pending reminder is initially valid.');
        $revised = ['schedule_revision' => 1] + $source;
        self::assertFalse($canClaim($key, $revised), 'A room-only correction changes the revision even when the time is unchanged.');
        $newKey = \App\Services\ClinicWorkflowClaimService::scheduleKey($trigger, $revised);
        self::assertTrue($canClaim($newKey, $revised));
        self::assertFalse($canClaim($newKey, ['status' => 'completed'] + $revised));
    }

    public function testDoctorOnlyChangeCannotKeepAcceptedWorkInPast(): void
    {
        $service = new AppointmentSchedulingService($this->db);
        $created = $service->createForClinic($this->clinic, $this->payload([
            'appointment_date' => '2026-01-05',
        ]), $this->actor);
        self::assertTrue($created['success'], json_encode($created));
        $id = (int) $created['id'];
        $this->db->table('clinical_procedures')->insert([
            'clinic_id' => $this->clinic, 'patient_id' => $this->patient, 'scheduled_appointment_id' => $id,
            'procedure_name' => 'Synthetic accepted work', 'status' => 'accepted',
        ]);
        $attempt = $service->updateForClinic($this->clinic, $id, ['provider_user_id'=>$this->providers[1]], $this->actor);
        self::assertSame('PROCEDURE_REQUIRES_UPCOMING', $attempt['code'], json_encode($attempt));
        self::assertTrue($service->updateForClinic($this->clinic, $id, ['notes' => 'Retained note'], $this->actor)['success']);
        self::assertSame($this->providers[0], (int) $this->db->table('appointments')->where('id', $id)->get()->getRow('provider_user_id'));
    }
}
