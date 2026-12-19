<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\{AppointmentSchedulingService, ClinicMembershipService, ClinicalAppointmentContextService, DoctorWorkspace, PermissionService, ProviderDirectoryService};
use Scripts\TestDatabasePreflight;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2).'/scripts/TestDatabasePreflight.php';

/** Requires the owned synthetic schema and scripts/safe_test_runner.php. */
final class DoctorIdentityWorkflowTest extends \Tests\Support\PhaseBFixture
{
    private bool $payroll;

    protected function setUp(): void
    {
        $config = config('Database');
        if ($config->defaultGroup !== 'tests' || TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default)) {
            throw new \RuntimeException('Isolated test configuration required.');
        }
        $db = \Config\Database::connect('tests');
        if (TestDatabasePreflight::validateLiveConnection($db) || !$db->tableExists('_test_db_marker')
            || !TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']) {
            throw new \RuntimeException('Isolated test ownership required.');
        }
        parent::setUp();
        $this->payroll = config('ClinicOperations')->employeeSalaryPayees;
        config('ClinicOperations')->employeeSalaryPayees = true;
        $this->db->table('plans')->where('id', $this->plan)->update(['limits_json'=>json_encode(['users_max'=>6])]);
        foreach (['users'=>['view','create','edit'], 'finance'=>['view','edit']] as $module=>$actions) {
            foreach ($actions as $action) {
                $id = $this->db->table('permissions')->where(compact('module','action'))->get()->getRow('id');
                self::assertNotEmpty($id);
                $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$id,'granted'=>1]);
            }
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->payroll)) config('ClinicOperations')->employeeSalaryPayees = $this->payroll;
        if (isset($this->clinic)) {
            foreach (['examinations','prescriptions','clinic_doctor_employees','clinic_employees'] as $table) {
                $this->db->table($table)->where('clinic_id', $this->clinic)->delete();
            }
        }
        parent::tearDown();
    }

    public function testBookingResumesAfterDoctorSetupAndLanguageSwitch(): void
    {
        $db = $this->db;
        $role = (string) $db->table('roles')->where('slug', 'doctor')->get()->getRow('id');
        $db->table('clinic_users')->where('clinic_id', $this->clinic)->whereIn('user_id', $this->providers)
            ->update(['status' => 'inactive']);
        $this->membership($this->providers[1], $this->otherClinic, (int) $role);
        $db->table('clinic_rooms')->insert(['clinic_id' => $this->clinic, 'name' => 'Room A', 'is_active' => 1,
            'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00']);
        $room = (string) $db->insertID();
        $newDoctors = function () use ($db) {
            $members = $db->table('clinic_users')->where('clinic_id', $this->clinic)
                ->whereNotIn('user_id', [$this->actor, ...$this->providers])->get()->getResultArray();
            // Register even unexpected duplicates for fixture teardown.
            $this->users = array_unique([...$this->users, ...array_map('intval', array_column($members, 'user_id'))]);
            return $members;
        };
        $visits = fn() => $db->table('appointments')->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->get()->getResultArray();

        // Keep CI's temporary data and flash input across routed requests, including another tab.
        $get = fn(string $path) => $this->withSession()->withHeaders([])->get($path);
        $post = function (string $path, array $fields) {
            $hash = csrf_hash();
            return $this->withSession()->withHeaders(['Cookie' => config('Security')->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash])->post($path, [csrf_token() => $hash] + $fields);
        };
        $page = static function (string $path) use ($get): \DOMXPath {
            $response = $get($path);
            $response->assertStatus(200);
            $doc = new \DOMDocument();
            $doc->loadHTML($response->response()->getBody(), LIBXML_NOERROR | LIBXML_NONET);
            return new \DOMXPath($doc);
        };
        $fields = static function (\DOMXPath $page, string $action): array {
            $form = '//form[@action="' . base_url($action) . '"]';
            $values = [];
            foreach ($page->query("$form//*[@name and not(@disabled) and not(@type='checkbox')]") as $node) {
                $values[$node->getAttribute('name')] = match ($node->tagName) {
                    'select' => $page->evaluate('string(option[@selected]/@value)', $node),
                    'textarea' => $node->textContent,
                    default => $node->getAttribute('value'),
                };
            }
            self::assertNotEmpty($values[csrf_token()]);
            unset($values[csrf_token()]);
            return $values;
        };

        $draft = ['patient_id' => (string) $this->patient, 'appointment_date' => $this->futureWorkingDate(),
            'appointment_type' => 'cleaning', 'duration' => '45', 'room_id' => $room,
            'return_to' => 'appointments?view=all&status=cancelled&page=2'];
        $start = $page('appointment/create?' . http_build_query($draft + ['appointment_time' => '10:15']));
        $setup = $start->evaluate('string(//form//a[contains(@href,"users/create?")]/@href)');
        self::assertStringStartsWith(base_url('users/create') . '?', $setup);
        self::assertSame(1, preg_match('~^from=hours&resume_booking=([a-f0-9]{48})$~D', parse_url($setup, PHP_URL_QUERY), $match));
        $path = 'users/create?' . parse_url($setup, PHP_URL_QUERY);
        $doctor = $page($path);
        self::assertStringNotContainsString('Synthetic Patient', $doctor->document->saveHTML());
        $form = $fields($doctor, 'users/store');
        self::assertEqualsCanonicalizing(['from', 'resume_booking', 'role', 'first_name', 'last_name', 'phone'], array_keys($form));
        self::assertSame(['hours', $match[1], $role], [$form['from'], $form['resume_booking'], $form['role']]);
        $form['first_name'] = 'New';
        $post('users/store', $form)->assertRedirectTo($setup);
        self::assertSame([], $newDoctors());
        $post('users/store', ['first_name' => 'Unrelated'])->assertRedirect();
        self::assertSame('Unrelated', session('_ci_old_input')['post']['first_name']);
        $retry = $page($path);
        self::assertSame('true', $retry->evaluate('string(//input[@name="last_name"]/@aria-invalid)'));
        self::assertSame($form, $fields($retry, 'users/store'));
        $form['last_name'] = 'Doctor';
        $created = $post('users/store', $form);
        $members = $newDoctors();
        self::assertCount(1, $members);
        $id = (string) $members[0]['user_id'];
        self::assertSame([$role, 'active'], [(string) $members[0]['role_id'], $members[0]['status']]);
        $user = $db->table('users')->where('id', $id)->get()->getRowArray();
        self::assertSame(['New', 'Doctor', 0, null, null],
            [$user['first_name'], $user['last_name'], (int) $user['active'], $user['email'], $user['password']]);
        self::assertNull((new ProviderDirectoryService($db))->findBookable($this->otherClinic, (int) $id));
        $resume = $created->getRedirectUrl();
        self::assertStringStartsWith(base_url('appointment/create') . '?', $resume);
        self::assertSame(1, preg_match('~^resume_booking=([a-f0-9]{48})$~D', parse_url($resume, PHP_URL_QUERY), $match));
        self::assertNotSame($form['resume_booking'], $match[1]);
        $replay = $post('users/store', $form);
        self::assertSame($members, $newDoctors());
        $replay->assertRedirectTo(base_url('appointment/create'));

        // A second eligible doctor prevents sole-option selection from masking lost identity.
        $db->table('clinic_users')->where(['clinic_id' => $this->clinic, 'user_id' => $this->providers[0]])->update(['status' => 'active']);
        $path = 'appointment/create?' . parse_url($resume, PHP_URL_QUERY);
        $english = $page($path);
        $switch = $english->evaluate('string(//a[@class="language-switch"]/@href)');
        self::assertStringStartsWith(base_url('language/switch/ar') . '?', $switch);
        $get('language/switch/ar?' . parse_url($switch, PHP_URL_QUERY))->assertRedirectTo($resume);
        $arabic = $page($path);
        self::assertSame('rtl', $arabic->evaluate('string(/html[@lang="ar"]/@dir)'));
        $booking = $fields($arabic, 'appointment/store');
        self::assertSame($fields($english, 'appointment/store'), $booking);
        foreach ($draft + ['provider_user_id' => $id, 'resume_booking' => $match[1], 'notes' => ''] as $key => $value) {
            self::assertSame($value, $booking[$key], $key);
        }
        self::assertSame(base_url($draft['return_to']), $arabic->evaluate('string(//a[@data-form-cancel]/@href)'));
        $config = json_decode($arabic->evaluate('string(//script[@id="booking-config"])'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('10:15', $config['selectedTime']);
        self::assertSame(base_url('appointment/available-time-slots'), $config['url']);
        $times = static function () use ($get, $booking): array {
            $slots = $get('appointment/available-time-slots?' . http_build_query(['date' => $booking['appointment_date'],
                'duration' => $booking['duration'], 'provider_user_id' => $booking['provider_user_id'], 'room_id' => $booking['room_id']]));
            $slots->assertStatus(200);
            return array_column(json_decode($slots->getJSON(), true, 512, JSON_THROW_ON_ERROR), 'value');
        };
        self::assertContains($config['selectedTime'], $times());
        self::assertSame([], $visits());
        $booking['appointment_time'] = $config['selectedTime'];
        $post('appointment/store', $booking)->assertRedirectTo(base_url($draft['return_to']));
        $post('appointment/store', $booking)->assertRedirectTo(base_url('appointment/create'));
        $saved = $visits();
        self::assertCount(1, $saved);
        $remaining = $times();
        self::assertNotContains('10:45', $remaining);
        self::assertContains('11:00', $remaining);
        foreach (['clinic_id' => $this->clinic, 'created_by' => $this->actor, 'provider_user_id' => $id,
            'appointment_time' => '10:15:00', 'chair_name' => 'New Doctor'] + array_diff_key($draft, ['return_to' => true]) as $key => $value) {
            self::assertSame((string) $value, (string) $saved[0][$key], $key);
        }
    }

    public function testDoctorProfileAndLoginStayOnTheSameMembership(): void
    {
        $member = new ClinicMembershipService($this->db);
        $role = (int) $this->db->table('roles')->where('slug','doctor')->get()->getRow('id');
        $created = $member->createMemberWithIdentity($this->clinic, ['first_name'=>'First','last_name'=>'Doctor'], $role, $this->actor, true);
        self::assertTrue($created['success']);
        $this->users[] = $id = (int) $created['user_id'];
        $manage = fn($action, $data=[]) => $member->manageDoctor($this->clinic, $id, $this->actor, $action, $data)['success'];
        $details = ['first_name'=>'Corrected','last_name'=>'Doctor','phone'=>'0591111111'];
        self::assertTrue($manage('details', $details));
        $roster = new ProviderDirectoryService($this->db);
        self::assertStringContainsString('Corrected', $roster->findBookable($this->clinic,$id)['name']);
        $secret = bin2hex(random_bytes(12));
        $credentials = ['email'=>$this->prefix.'new@example.test','password'=>$secret,'password_confirm'=>$secret];
        self::assertTrue($manage('grant', $credentials));
        self::assertFalse($manage('grant', $credentials));
        self::assertTrue($manage('disable'));
        self::assertNotNull($roster->findBookable($this->clinic, $id));
        self::assertNull((new PermissionService($this->db))->getTenantRoleId($id,$this->clinic));
        self::assertTrue($manage('resume'));
        self::assertSame(1, $this->db->table('users_groups')->where('user_id',$id)->countAllResults());
        self::assertSame(1, $this->db->table('clinic_users')->where('user_id',$id)->countAllResults());
        $workspace = new DoctorWorkspace($this->db);
        self::assertTrue($workspace->linkEmployee($this->clinic, $id, null, $this->actor));
        self::assertFalse($workspace->linkEmployee($this->clinic, $id, null, $this->actor));
        self::assertSame(1,$this->db->table('clinic_employees')->where('clinic_id',$this->clinic)->countAllResults());
        self::assertSame([], $workspace->read($this->clinic, $id, 'finance', 1)['payroll']['summary']);
        $this->db->table('clinic_users')->insert(['clinic_id'=>$this->otherClinic, 'user_id'=>$id,'role_id'=>$role,'status'=>'inactive']);
        self::assertFalse($manage('disable'));
        self::assertFalse($manage('details', $details));
    }

    public function testStandaloneDoctorRequiredAndCorrectionsPreserveEvidence(): void
    {
        $context = new ClinicalAppointmentContextService($this->db);
        $this->db->transBegin();
        try {
            foreach ([[],['treating_user_id'=>''],['treating_user_id'=>$this->actor]] as $input) {
                try {
                    $context->attribution($this->clinic, $this->patient, null, $input);
                    self::fail('Missing or unqualified clinician accepted');
                } catch (\DomainException $e) {
                    self::assertSame(lang('DoctorScheduleSettings.invalidDoctor'), $e->getMessage());
                }
            }
            $row = $context->attribution($this->clinic,$this->patient,null,['treating_user_id'=>$this->providers[0]]);
            self::assertSame($this->providers[0], $row['treating_user_id']);
            $input=['treating_user_id'=>(string) $this->providers[1], 'original_treating_user_id'=>(string) $this->providers[0]];
            $locked = $row + ['patient_id'=>$this->patient];
            $change=$context->correction($this->clinic,'prescription',1,$locked,$input);
            self::assertSame($this->providers[1],$change['treating_user_id']);
            self::assertArrayNotHasKey('source_schedule_revision',$change);
            $this->expectException(\DomainException::class);
            $context->correction($this->clinic,'prescription',1,$change+$locked,$input);
        } finally {
            $this->db->transRollback();
        }
    }

    public function testLinkedExaminationCannotMoveOrLoseItsBooking(): void
    {
        $db = $this->db;
        $model = new \App\Models\AppointmentModel($db);
        foreach ([1, 2] as $number) {
            $db->table('appointments')->insert($this->payload() + [
                'clinic_id'=>$this->clinic, 'appointment_id'=>$this->prefix.$number, 'created_by'=>$this->actor,
            ]);
            $appointments[] = (int) $db->insertID();
        }
        [$visit, $unlinked] = $appointments;
        $db->table('examinations')->insert(['clinic_id'=>$this->clinic, 'patient_id'=>$this->patient,
            'appointment_id'=>$visit, 'examination_id'=>$this->prefix, 'examination_date'=>date('Y-m-d'),
            'created_by'=>$this->actor, 'status'=>'pending']);
        $exam = (int) $db->insertID();
        $db->table('patients')->insert(['clinic_id'=>$this->clinic, 'patient_id'=>$this->prefix.'c',
            'first_name'=>'Other', 'last_name'=>'Patient','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $other = (int) $db->insertID();
        $notes = new \App\Services\ExaminationNoteGovernanceService($db);
        try {
            $notes->updateUnsignedWithLock($this->clinic, $exam, $other, static fn()=>self::fail('Patient change reached writer.'));
            self::fail('Another patient was accepted.');
        } catch (\DomainException $e) {
            self::assertSame(lang('DoctorScheduleSettings.linkedPatient'), $e->getMessage());
        }
        self::assertTrue($notes->updateUnsignedWithLock($this->clinic, $exam, $this->patient, static fn()=>true));
        self::assertNull($model->deleteUnlinked($this->clinic, $visit));
        self::assertFalse($model->deleteUnlinked($this->otherClinic, $unlinked));
        self::assertTrue($model->deleteUnlinked($this->clinic, $unlinked));
        self::assertSame(1, $db->table('appointments')->where('id', $visit)->countAllResults());
        self::assertSame(0, $db->transDepth);
    }

    public function testPrescriptionOnlyEncounterPreservesTheVisitAndPatient(): void
    {
        $clinic = $this->clinic;
        $this->db->table('appointments')->insert($this->payload() + [
            'clinic_id'=>$clinic, 'appointment_id'=>$this->prefix, 'created_by'=>$this->actor,
        ]);
        $appointment = (int) $this->db->insertID();
        $service = new ClinicalAppointmentContextService($this->db);
        $visit = $service->resolve($clinic, $this->patient, $appointment);
        $model = new \App\Models\PrescriptionModel($this->db);
        $id = $service->insert($model, $clinic, [
            'patient_id'=>$this->patient, 'clinic_id'=>$clinic, 'source_appointment_id'=>$appointment,
            'created_by'=>$this->actor, 'prescribed_date'=>date('Y-m-d'), 'expiry_date'=>date('Y-m-d', strtotime('+7 days')),
            'medication_name'=>'Synthetic', 'dosage'=>'Test', 'frequency'=>'Test', 'duration'=>'Test',
            'instructions'=>'Synthetic instructions', 'status'=>'active',
        ], $visit, ['source_schedule_revision'=>0, 'source_provider_user_id'=>$this->providers[0]]);
        self::assertGreaterThan(0, $id, json_encode($model->errors()));
        $policy = \App\Services\AppointmentReschedulabilityService::class;
        self::assertFalse($policy::isReschedulable($this->db, $clinic, $visit));
        self::assertFalse($policy::batchEvaluate($this->db, $clinic, [$visit])[$appointment]);
        $schedule = new \App\Services\AppointmentEffectiveSchedule($this->db);
        self::assertTrue($schedule->hasPrescription($clinic, $appointment));
        self::assertNull((new \App\Models\AppointmentModel($this->db))->deleteUnlinked($clinic, $appointment));
        self::assertFalse($schedule->hasPrescription($this->otherClinic, $appointment));
        $operations = config('ClinicOperations');
        $previous = $operations->linkedScheduleAmendments;
        try {
            $operations->linkedScheduleAmendments = true;
            self::assertTrue($schedule->eligible($clinic, $visit));
        } finally {
            $operations->linkedScheduleAmendments = $previous;
        }
        $this->db->table('patients')->insert(['clinic_id'=>$clinic, 'patient_id'=>$this->prefix.'b',
            'first_name'=>'Another', 'last_name'=>'Patient','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $other = (int) $this->db->insertID();
        try {
            $model->updateForPatient($clinic, $id, ['patient_id'=>$other]);
            self::fail('A linked prescription moved to a different patient.');
        } catch (\DomainException $e) {
            self::assertSame(lang('DoctorScheduleSettings.linkedPatient'), $e->getMessage());
        }
        self::assertSame(0, $this->db->transDepth);
        self::assertTrue($model->updateForPatient($clinic, $id, ['patient_id'=>$this->patient, 'instructions'=>'Updated instructions']));
        $saved = $model->find($id);
        self::assertSame($this->patient, (int) $saved['patient_id']);
        self::assertSame($appointment, (int) $saved['source_appointment_id']);
        self::assertSame($this->providers[0], (int) $saved['treating_user_id']);
    }

    public function testIdentityBookingClinicalOverrideAndScopedPayroll(): void
    {
        $clinic = $this->clinic;
        $member = new ClinicMembershipService();
        $role = (int) $this->db->table('roles')->where('slug','doctor')->get()->getRow('id');
        $name = ['first_name'=>'Same','last_name'=>'Doctor'];
        self::assertFalse($member->createMemberWithIdentity($clinic, $name, $this->role, $this->actor, true)['success']);
        $created = $member->createMemberWithIdentity($clinic, $name, $role, $this->actor, true);
        self::assertTrue($created['success'], $created['code'] ?? '');
        $this->users[] = $doctor = (int) $created['user_id'];
        $user = $this->db->table('users')->where('id', $doctor)->get()->getRowArray();
        self::assertNull($user['email']);
        self::assertNull($user['password']);
        self::assertSame(0, (int) $user['active']);
        self::assertSame(0, $this->db->table('users_groups')->where('user_id',$doctor)->countAllResults());
        self::assertNull((new PermissionService($this->db))->getTenantRoleId($doctor, $clinic));
        self::assertFalse($member->replaceRole($clinic, $doctor, $this->role, $this->actor)['success']);
        $roster = new ProviderDirectoryService($this->db);
        self::assertNotNull($roster->findBookable($clinic, $doctor));
        self::assertNull($roster->findBookable($this->otherClinic, $doctor));
        $override = $this->providers[1];
        $this->db->table('users')->where('id',$override)->update(['active'=>0]);
        self::assertNotNull($roster->findBookable($clinic, $override));
        foreach (['First','Second'] as $room) {
            $this->db->table('clinic_rooms')->insert(['clinic_id'=>$clinic,'name'=>$room,'is_active'=>1,
                'created_at'=>'2026-01-01 09:00:00','updated_at'=>'2026-01-01 09:00:00']);
            $rooms[] = (int) $this->db->insertID();
        }
        $booking = new AppointmentSchedulingService($this->db);
        $payload = $this->payload(['provider_user_id'=>$doctor,'room_id'=>$rooms[0]]);
        $result = $booking->createForClinic($clinic, $payload, $this->actor);
        self::assertTrue($result['success'], $result['code'] ?? '');
        foreach ([['room_id'=>$rooms[1]], ['provider_user_id'=>$override]] as $changed) {
            self::assertSame('SLOT_UNAVAILABLE', $booking->createForClinic($clinic, $changed + $payload, $this->actor)['code']);
        }
        $service = new ClinicalAppointmentContextService($this->db);
        $visit = $service->resolve($clinic, $this->patient, $result['id']);
        $this->db->transBegin();
        try {
            $actual = $service->attribution($clinic, $this->patient, $visit, ['source_schedule_revision'=>'0','source_provider_user_id'=>$doctor,'treating_user_id'=>$override]);
            self::assertSame($override, $actual['treating_user_id']);
            foreach ([[], ['source_schedule_revision'=>'1','source_provider_user_id'=>$doctor],
                ['source_schedule_revision'=>'0','source_provider_user_id'=>$override,'treating_user_id'=>$override],
                ['source_schedule_revision'=>'0','source_provider_user_id'=>$doctor,'treating_user_id'=>'']] as $bad) {
                try {
                    $service->attribution($clinic, $this->patient, $visit, $bad);
                    self::fail('Missing or stale visit evidence accepted.');
                } catch (\DomainException $e) { self::assertNotSame('', $e->getMessage()); }
            }
        } finally {
            $this->db->transRollback();
        }
        $this->db->table('clinic_employees')->insert(['clinic_id'=>$clinic,'display_name'=>'Same Doctor',
            'reference_code'=>bin2hex(random_bytes(5)),'created_by'=>$this->actor,'created_at'=>'2026-01-01 09:00:00']);
        $employee = (int) $this->db->insertID();
        $profile = new DoctorWorkspace($this->db);
        self::assertTrue((new \App\Services\FinanceEmployeePayees($this->db))->writable(), "payroll");
        foreach (["users","finance"] as $module) foreach (["view","edit"] as $action) self::assertTrue(has_permission($module,$action), $module." ".$action);
        self::assertSame($this->actor, (int) session("user_id"));
        self::assertFalse($profile->linkEmployee($clinic, $doctor, $employee, $override));
        self::assertTrue($profile->linkEmployee($clinic, $doctor, $employee, $this->actor));
        self::assertFalse($profile->linkEmployee($clinic, $override, $employee, $this->actor));
        self::assertCount(1, $profile->read($clinic, $doctor, 'patients', 1)['rows']);
    }
}
