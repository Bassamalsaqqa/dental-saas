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
        if (isset($this->actor)) {
            $this->db->table('control_plane_audits')->where('actor_user_id', $this->actor)
                ->whereIn('event_type', ['doctor_scheduling_settings_update', 'schedule_impact_bundle_part', 'clinic_room_create', 'clinic_room_retire', 'clinic_room_preference','doctor_payroll_link'])->delete();
        }
        if (isset($this->clinic)) {
            foreach (['examinations','prescriptions','clinic_doctor_employees','clinic_employees'] as $table) {
                $this->db->table($table)->where('clinic_id', $this->clinic)->delete();
            }
        }
        parent::tearDown();
    }

    public function testBookingResumesAfterDoctorSetupAndLanguageSwitch(): void
    {
        $this->bookAfterSetup(true);
    }

    public function testFirstBookingRequiresExplicitDoctorAndRoom(): void
    {
        $this->bookAfterSetup(false);
    }

    private function bookAfterSetup(bool $secondEligibleDoctor): void
    {
        $db = $this->db;
        $role = (string) $db->table('roles')->where('slug', 'doctor')->get()->getRow('id');
        $db->table('clinic_users')->where('clinic_id', $this->clinic)->whereIn('user_id', $this->providers)
            ->update(['status' => 'inactive']);
        $this->membership($this->providers[1], $this->otherClinic, (int) $role);
        $calendarPermission = $db->table('permissions')->where(['module' => 'appointments', 'action' => 'calendar'])->get()->getRow('id');
        self::assertNotEmpty($calendarPermission);
        $db->table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $calendarPermission, 'granted' => 1]);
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
        $html = static function ($response): \DOMXPath {
            $response->assertStatus(200);
            $doc = new \DOMDocument();
            $doc->loadHTML($response->response()->getBody(), LIBXML_NOERROR | LIBXML_NONET);
            return new \DOMXPath($doc);
        };
        $page = static fn(string $path) => $html($get($path));
        $fields = static function (\DOMXPath $page, string $action): array {
            $form = '//form[@action="' . base_url($action) . '"]';
            $values = [];
            foreach ($page->query("$form//*[@name and not(@disabled) and not(@type='checkbox') and not(self::button)]") as $node) {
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

        $savedSettings = function ($response, string $message, string $fragment = '') use ($page): \DOMXPath {
            $response->assertRedirect();
            $query = parse_url($response->getRedirectUrl(), PHP_URL_QUERY);
            self::assertMatchesRegularExpression('/^tab=hours&retry=[a-f0-9]{32}$/D', $query);
            $response->assertRedirectTo(base_url('settings?' . $query . $fragment));
            service('superglobals')->setGlobalArray('post', []);
            $settings = $page('settings?' . $query);
            self::assertSame((string) $this->clinic, $settings->evaluate('string(//form[@data-settings-form]//input[@name="rendered_clinic_id"]/@value)'));
            self::assertSame(lang($message), $settings->evaluate('string(//p[@role="status" and @tabindex="-1" and @autofocus])'));
            return $settings;
        };
        $settings = $page('settings?tab=hours');
        $hours = $fields($settings, 'settings/save-schedule');
        $hours['working_hours_start'] = '10:00';
        $hours['working_hours_end'] = '11:45';
        $hours['appointment_duration'] = '60';
        $settings = $savedSettings($post('settings/save-schedule', $hours + ['working_days' => ['monday']]), 'DoctorScheduleSettings.saved');
        $roomForm = $fields($settings, 'settings/rooms');
        $addRoom = static function (string $name) use ($post, $roomForm, $savedSettings): \DOMXPath {
            $result = $post('settings/rooms', ['room_name' => $name] + $roomForm);
            return $savedSettings($result, 'ClinicRooms.saved', '#treatment-rooms');
        };
        $settings = $addRoom('Room A');
        $saved = $fields($settings, 'settings/save-schedule');
        self::assertNotSame($hours['settings_revision'], $saved['settings_revision']);
        unset($hours['settings_revision'], $saved['settings_revision']);
        self::assertSame($hours, $saved);
        self::assertSame(1, $settings->query('//input[@name="working_days[]" and @checked]')->length);
        self::assertSame('monday', $settings->evaluate('string(//input[@name="working_days[]" and @checked]/@value)'));
        $room = $settings->evaluate('string(//form[.//input[@name="room_name" and @value="Room A"]]/input[@name="room_id"]/@value)');
        self::assertGreaterThan(0, (int) $room);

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
        self::assertEqualsCanonicalizing([
            'from', 'resume_booking', 'role', 'role_reviews', 'rendered_context', 'first_name', 'last_name', 'phone',
        ], array_keys($form));
        self::assertSame(\App\Libraries\StudioContext::marker(), $form['rendered_context']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',
            \App\Services\MembershipReview::selected($form['role_reviews'], (int) $role));
        self::assertSame(['hours', $match[1], $role], [$form['from'], $form['resume_booking'], $form['role']]);
        $form['first_name'] = 'New';
        $post('users/store', $form)->assertRedirectTo($setup);
        self::assertSame([], $newDoctors());
        $rejected = $post('users/store', ['first_name' => 'Unrelated', 'rendered_context' => $form['rendered_context']]);
        $rejected->assertRedirect();
        self::assertMatchesRegularExpression('~/users/create\?retry=[a-f0-9]{32}$~D', $rejected->response()->getHeaderLine('Location'));
        self::assertNotSame('Unrelated', session('_ci_old_input')['post']['first_name'] ?? null);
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

        // A fresh form has no draft or resource IDs to supply the sole selections.
        $sole = $fields($page('appointment/create'), 'appointment/store');
        self::assertSame(['', '', '60'], [$sole['provider_user_id'], $sole['room_id'], $sole['duration']]);

        // A second eligible doctor prevents sole-option selection from masking lost identity.
        if ($secondEligibleDoctor) {
            $db->table('clinic_users')->where(['clinic_id' => $this->clinic, 'user_id' => $this->providers[0]])->update(['status' => 'active']);
        }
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
        $times = static function (array $resources = []) use ($get, $booking): array {
            $slots = $get('appointment/available-time-slots?' . http_build_query($resources + ['date' => $booking['appointment_date'],
                'duration' => $booking['duration'], 'provider_user_id' => $booking['provider_user_id'], 'room_id' => $booking['room_id']]));
            $slots->assertStatus(200);
            return array_column(json_decode($slots->getJSON(), true, 512, JSON_THROW_ON_ERROR), 'value');
        };
        $available = $times();
        self::assertSame(['10:00', '10:15', '10:30', '10:45', '11:00'], $available);
        self::assertContains($config['selectedTime'], $available);
        self::assertSame([], $visits());
        $booking['appointment_time'] = $config['selectedTime'];
        $post('appointment/store', $booking)->assertRedirectTo(base_url($draft['return_to']));
        $post('appointment/store', $booking)->assertRedirectTo(base_url('appointment/create'));
        $saved = $visits();
        self::assertCount(1, $saved);
        $remaining = $times();
        self::assertNotContains($config['selectedTime'], $remaining);
        self::assertNotContains('10:45', $remaining);
        self::assertContains('11:00', $remaining);
        foreach (['clinic_id' => $this->clinic, 'created_by' => $this->actor, 'provider_user_id' => $id,
            'appointment_time' => '10:15:00', 'chair_name' => 'New Doctor', 'room_name_snapshot' => 'Room A'] + array_diff_key($draft, ['return_to' => true]) as $key => $value) {
            self::assertSame((string) $value, (string) $saved[0][$key], $key);
        }

        $date = $draft['appointment_date'];
        $visit = (string) $saved[0]['id'];
        $calendar = static function (string $date, string $visit) use ($get, $page, $id, $room): array {
            $board = $page('appointment/calendar?date=' . $date);
            $card = "//*[@data-chosen-day='$date']//*[@data-provider-user-id='$id']//article/a";
            self::assertSame('Synthetic Patient', $board->evaluate("string($card/h4)"));
            self::assertStringContainsString("#$room - Room A", $board->evaluate("string($card)"));
            self::assertSame(base_url('appointment/' . $visit), explode('?', $board->evaluate("string($card/@href)"))[0]);
            $feed = $get("appointment/calendar-events?start=$date&end=$date");
            $feed->assertStatus(200);
            $events = json_decode($feed->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            unset($events['csrf_token']);
            self::assertCount(1, $events);
            return $events[0];
        };
        $event = $calendar($date, $visit);
        foreach (['id' => $visit, 'patient_id' => $draft['patient_id'], 'provider_user_id' => $id, 'room_id' => $room,
            'start' => $date . 'T10:15:00', 'end' => $date . 'T11:00', 'duration' => '45',
            'room_name_snapshot' => 'Room A', 'doctor_name' => 'New Doctor'] as $key => $value) {
            self::assertSame($value, (string) $event[$key], $key);
        }

        if (!$secondEligibleDoctor) {
            // The next Monday starts from a selected calendar slot, without a setup draft.
            $day = (new \DateTimeImmutable($date))->modify('+7 days')->format('Y-m-d');
            $back = 'appointment/calendar?date='.$day;
            $free = $page('appointment/create?'.http_build_query([
                'date'=>$day, 'appointment_date'=>$day, 'appointment_time'=>'10:00', 'return_to'=>$back,
            ]));
            $selection = $fields($free, 'appointment/store');
            $prefill = json_decode($free->evaluate('string(//script[@id="booking-config"])'), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('10:00', $prefill['selectedTime']);
            self::assertSame(['', '', $day, '60', $back], [
                $selection['provider_user_id'], $selection['room_id'], $selection['appointment_date'],
                $selection['duration'], $selection['return_to'],
            ]);
            self::assertContains($prefill['selectedTime'], $times(['date'=>$day, 'duration'=>$selection['duration']]));
            $selection['provider_user_id'] = $id;
            $selection['room_id'] = $room;
            $selection['appointment_time'] = $prefill['selectedTime'];
            $selection['patient_id'] = (string) $this->patient;
            $selection['appointment_type'] = 'consultation';
            $post('appointment/store', $selection)->assertRedirectTo(base_url($back));
            $rows = $visits();
            self::assertCount(2, $rows);
            $second = array_column($rows, null, 'appointment_date')[$day];
            self::assertSame('10:00:00', $second['appointment_time']);
            self::assertSame($this->patient, (int) $second['patient_id']);
            self::assertSame($this->actor, (int) $second['created_by']);
            $recorded = $calendar($day, (string) $second['id']);
            self::assertSame($day.'T10:00:00', $recorded['start']);
            self::assertSame($day.'T11:00', $recorded['end']);
            self::assertSame('60', (string) $recorded['duration']);
            return;
        }

        // Retiring the booked room requires an explicit decision for this visit.
        $addRoom('Room B');
        $rooms = $addRoom('Room C');
        $preference = "//form[.//select[@id='doctor-room-$id']]";
        $revision = $rooms->evaluate("string($preference/input[@name='settings_revision']/@value)");
        self::assertNotEmpty($revision);
        $request = ['rendered_clinic_id'=>(string)$this->clinic, 'room_action'=>'preference',
            'settings_revision'=>$revision, 'doctor_id'=>$id, 'room_id'=>$room];
        $updated = $savedSettings($post('settings/rooms', $request), 'ClinicRooms.preferenceSaved', '#clinic-doctors');
        self::assertSame($room, $updated->evaluate("string($preference//option[@selected]/@value)"));
        $post('settings/rooms', ['room_id'=>''] + $request)->assertRedirect();
        $doctorChoice = "//select[@name='provider_user_id']/option[@value='$id']/@data-preferred-room";
        $roomOptions = '//select[@name="room_id"]/option[@value!=""]';
        $multi = $page('appointment/create');
        self::assertSame(3, $multi->query($roomOptions)->length);
        self::assertSame($room, $multi->evaluate("string($doctorChoice)"));
        self::assertSame('', $fields($multi, 'appointment/store')['room_id']);
        self::assertSame($saved, $visits());
        $roomB = $multi->evaluate("string({$roomOptions}[.='Room B']/@value)");
        $secondDoctor = ['provider_user_id' => $this->providers[0]];
        self::assertNotContains('10:15', $times($secondDoctor));
        self::assertNotContains('10:15', $times(['room_id' => $roomB]));
        self::assertContains('10:15', $times($secondDoctor + ['room_id' => $roomB]));
        $preview = $html($post('settings/preview-schedule-impact', ['rendered_clinic_id' => (string) $this->clinic, 'target_type' => 'room_retirement', 'room_id' => $room]));
        parse_str(http_build_query($fields($preview, 'settings/apply-schedule-impact')), $apply);
        self::assertSame('retain', $apply['dispositions'][$visit]['action']);
        self::assertSame($saved, $visits());
        $apply['acknowledged'] = '1';
        $apply['dispositions'][$visit]['reason'] = 'Reviewed existing Room A booking';
        $post('settings/apply-schedule-impact', $apply)->assertRedirectTo(base_url('settings/schedule-impact-recheck'));
        $fresh = $page('appointment/create');
        self::assertSame(2, $fresh->query($roomOptions)->length);
        self::assertSame(0, $fresh->query($doctorChoice)->length);
        self::assertSame(0, $fresh->query($roomOptions . "[@value='$room']")->length);
        self::assertSame($saved, $visits());
        self::assertSame($event, $calendar($date, $visit));
    }

    private function roleReview(int $role): string
    {
        $row = $this->db->table('roles')->where('id', $role)->get()->getRowArray();
        return \App\Services\MembershipReview::roles([$row], $this->db)[$role];
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testDoctorProfileAndLoginStayOnTheSameMembership(bool $support): void
    {
        $actor = $support ? $this->platformOperator() : $this->actor;
        try {
            if ($support) $this->openPlatformVisit($actor);
            $this->exerciseDoctorLogin($actor);
        } finally {
            if ($support) $this->db->table('control_plane_audits')->where('actor_user_id', $actor)->delete();
        }
    }

    private function exerciseDoctorLogin(int $actor): void
    {
        $member = new ClinicMembershipService($this->db);
        $role = (int) $this->db->table('roles')->where('slug','doctor')->get()->getRow('id');
        $created = $member->createMemberWithIdentity($this->clinic, ['first_name'=>'First','last_name'=>'Doctor', 'role_revision'=>$this->roleReview($role)], $role, $actor, true);
        self::assertTrue($created['success']);
        $this->users[] = $id = (int) $created['user_id'];
        $manage = fn($action, $data=[]) => $member->manageDoctor($this->clinic, $id, $actor, $action, $data)['success'];
        $details = ['first_name'=>'Corrected','last_name'=>'Doctor','phone'=>'0591111111'];
        $review = fn() => ['record_revision'=>\App\Models\UserModel::contactRevision($this->clinic,
            $this->db->table('users')->where('id', $id)->get()->getRowArray())];
        $initial = $review();
        if ($actor !== $this->actor) {
            $visit = session('impersonation_visit');
            $blocked = function () use ($actor, $id, $manage, $details, $initial) {
                self::assertFalse($manage('details', $details + $initial));
                self::assertFalse((new DoctorWorkspace($this->db))->linkEmployee($this->clinic, $id, null, $actor));
            };
            session()->remove('impersonation_visit');
            $blocked();
            session()->set('impersonation_visit', $visit);
            session()->set('global_mode', true);
            $blocked();
            session()->set('global_mode', false);
            \App\Libraries\ApiRuntimeContext::setUserId($actor);
            try { $blocked(); } finally { \App\Libraries\ApiRuntimeContext::clear(); }
            $roleRow = $this->db->table('user_roles')->where('user_id', $actor);
            $roleRow->update(['is_active'=>0]);
            $blocked();
            $this->db->table('user_roles')->where('user_id', $actor)->update(['is_active'=>1]);
            self::assertSame($initial, $review());
        }
        self::assertFalse($manage('details', $details));
        self::assertTrue($manage('details', $details + $initial));
        self::assertFalse($manage('details', $details + $initial));
        $roster = new ProviderDirectoryService($this->db);
        self::assertStringContainsString('Corrected', $roster->findBookable($this->clinic,$id)['name']);
        $secret = bin2hex(random_bytes(12));
        $credentials = ['email'=>$this->prefix.'new@example.test','password'=>$secret,'password_confirm'=>$secret];
        $beforeLogin = $review();
        $loginReview = function () use ($id, $role) {
            $row = $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic, 'user_id'=>$id])->get()->getRowArray();
            return ['record_revision'=>\App\Services\MembershipReview::activation(\App\Services\MembershipReview::of($row), $this->roleReview($role))];
        };
        self::assertFalse($manage('grant', $credentials));
        $stale = $loginReview();
        $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$id])->update(['updated_at'=>'2021-01-01 00:00:00']);
        self::assertFalse($manage('grant', $credentials + $stale));
        self::assertTrue($manage('grant', $credentials + $loginReview()));
        self::assertFalse($manage('details', $details + $beforeLogin));
        self::assertFalse($manage('grant', $credentials));
        self::assertTrue($manage('disable'));
        self::assertNotNull($roster->findBookable($this->clinic, $id));
        self::assertNull((new PermissionService($this->db))->getTenantRoleId($id,$this->clinic));
        self::assertFalse($manage('resume'));
        self::assertFalse($manage('resume', $stale));
        self::assertTrue($manage('resume', $loginReview()));
        self::assertSame(1, $this->db->table('users_groups')->where('user_id',$id)->countAllResults());
        self::assertSame(1, $this->db->table('clinic_users')->where('user_id',$id)->countAllResults());
        $workspace = new DoctorWorkspace($this->db);
        self::assertTrue($workspace->linkEmployee($this->clinic, $id, null, $actor));
        self::assertSame($actor, (int) $this->db->table('clinic_doctor_employees')->where(['clinic_id'=>$this->clinic, 'user_id'=>$id])->get()->getRow('linked_by'));
        self::assertSame(1, $this->db->table('control_plane_audits')->where(['actor_user_id'=>$actor, 'event_type'=>'doctor_grant', 'route'=>"/users/$id/doctor"])->countAllResults());
        self::assertFalse($workspace->linkEmployee($this->clinic, $id, null, $actor));
        self::assertSame(1, $this->db->table('control_plane_audits')->where(['actor_user_id'=>$actor, 'event_type'=>'doctor_payroll_link', 'route'=>"/users/$id/employee"])->countAllResults());
        self::assertSame(1,$this->db->table('clinic_employees')->where('clinic_id',$this->clinic)->countAllResults());
        self::assertSame([], $workspace->read($this->clinic, $id, 'finance', 1)['payroll']['summary']);
        $this->db->table('clinic_users')->insert(['clinic_id'=>$this->otherClinic, 'user_id'=>$id,'role_id'=>$role,'status'=>'inactive']);
        self::assertFalse($manage('disable'));
        self::assertFalse($manage('details', $details + $review()));
    }

    public function testDoctorAndPersonalContactEditsRejectEachOthersStaleFormsAndRetries(): void
    {
        $id = $this->providers[0];
        $record = fn() => $this->db->table('users')->where('id', $id)->get()->getRowArray();
        $auditCount = fn() => $this->db->table('control_plane_audits')
            ->where(['actor_user_id'=>$this->actor, 'event_type'=>'doctor_details'])->countAllResults();
        $initial = $record();
        $manager = session()->get();
        $doctor = ['user_id'=>$id, 'identity'=>$initial['email'], 'ui_locale'=>'ar'] + $manager;
        $path = '/users/'.$id.'?tab=profile';
        $save = '/users/'.$id.'/doctor';
        $read = function (array $session, string $path): \DOMXPath {
            $result = $this->withSession($session)->withHeaders([])->get($path);
            $result->assertOK();
            $doc = new \DOMDocument();
            @$doc->loadHTML('<?xml encoding="UTF-8">'.$result->response()->getBody());
            return new \DOMXPath($doc);
        };
        $post = function (array $session, string $path, array $data) {
            service('validation')->reset();
            $hash = csrf_hash();
            $response = $this->withSession($session)->withHeaders([
                'Cookie'=>config('Security')->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash,
            ])->post($path, [csrf_token()=>$hash] + $data);
            $response->assertRedirect();
            return $response->response()->getHeaderLine('Location');
        };
        $evidence = static function (\DOMXPath $page): array {
            $form = '//form[.//input[@name="first_name"]]';
            $values = [];
            foreach (['record_revision', 'rendered_context'] as $name) {
                $values[$name] = $page->evaluate("string($form//input[@name='$name']/@value)");
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $values[$name]);
            }
            return $values;
        };
        $review = static function (\DOMXPath $page, string $locale, string $name, string $phone): void {
            self::assertStringContainsString(lang('CredentialForm.contactChanged', [], $locale),
                $page->evaluate('string(//main//*[@role="alert"])'));
            self::assertSame($name, $page->evaluate('string(//input[@name="first_name"]/@value)'));
            self::assertSame($phone, $page->evaluate('string(//input[@name="phone"]/@value)'));
            self::assertSame(0, $page->query('//input[@aria-invalid="true"]')->length);
        };

        $details = $evidence($read($manager, $path)) + ['doctor_action'=>'details',
            'first_name'=>'Manager', 'last_name'=>'Doctor', 'phone'=>'0591111111'];
        $personal = $evidence($read($doctor, '/profile')) + ['first_name'=>$initial['first_name'],
            'last_name'=>$initial['last_name'], 'email'=>$initial['email'], 'phone'=>'0592222222'];
        $url = $post($manager, $save, ['phone'=>'123', 'password'=>'never-store-this'] + $details);
        self::assertStringContainsString('&retry=', $url);
        self::assertStringNotContainsString('never-store-this', serialize($_SESSION));
        $retry = $_SESSION;

        // Ion Auth changes the phone without advancing updated_at.
        self::assertSame(base_url('profile'), $post($doctor, '/profile/update', $personal));
        $winner = $record();
        self::assertSame($personal['phone'], $winner['phone']);
        self::assertSame($initial['updated_at'], $winner['updated_at']);
        $fresh = $read($retry, '/users/'.$id.'?'.parse_url($url, PHP_URL_QUERY));
        $review($fresh, 'en', $winner['first_name'], $winner['phone']);
        self::assertNotSame($details['record_revision'], $evidence($fresh)['record_revision']);
        $post($manager, $save, $details);
        $review($read($_SESSION, $path), 'en', $winner['first_name'], $winner['phone']);
        self::assertSame($winner, $record());
        self::assertSame(0, $auditCount());

        $personal = $evidence($read($doctor, '/profile')) + $personal;
        $url = $post($doctor, '/profile/update', ['phone'=>'123', 'first_name'=>'OldDraft'] + $personal);
        self::assertStringContainsString('?retry=', $url);
        $retry = $_SESSION;
        $details = $evidence($fresh) + $details;
        self::assertSame(site_url($path), $post($manager, $save, $details));
        self::assertSame(1, $auditCount());
        $winner = $record();
        self::assertSame('Manager', $winner['first_name']);
        $fresh = $read($retry, '/profile?'.parse_url($url, PHP_URL_QUERY));
        $review($fresh, 'ar', 'Manager', $details['phone']);
        self::assertNotSame($personal['record_revision'], $evidence($fresh)['record_revision']);
        foreach ([$personal, array_diff_key($personal, ['record_revision'=>true])] as $stale) {
            $post($doctor, '/profile/update', $stale);
            $review($read($_SESSION, '/profile'), 'ar', 'Manager', $details['phone']);
            self::assertSame($winner, $record());
            self::assertSame(0, $this->db->transDepth);
        }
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

    private function removeVisit(\App\Models\AppointmentModel $model, int $clinic, int $id): ?bool
    {
        $row = $this->db->table('appointments')->where('id', $id)->get()->getRowArray();
        return $model->deleteUnlinked($clinic, $id, \App\Services\ClinicalActionRevision::forRecord('appointment', $row),
            fn() => (new \App\Services\ActivityLogger())->logAppointmentActivity('delete', $id, 'Synthetic removal'));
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
        $revision = $notes::revision($db->table('examinations')->where(['clinic_id'=>$this->clinic, 'id'=>$exam])->get()->getRowArray());
        try {
            $notes->updateUnsignedWithLock($this->clinic, $exam, $other, $revision, static fn()=>self::fail('Patient change reached writer.'));
            self::fail('Another patient was accepted.');
        } catch (\DomainException $e) {
            self::assertSame(lang('DoctorScheduleSettings.linkedPatient'), $e->getMessage());
        }
        self::assertTrue($notes->updateUnsignedWithLock($this->clinic, $exam, $this->patient, $revision, static fn()=>true));
        self::assertNull($this->removeVisit($model, $this->clinic, $visit));
        self::assertFalse($this->removeVisit($model, $this->otherClinic, $unlinked));
        self::assertTrue($this->removeVisit($model, $this->clinic, $unlinked));
        self::assertSame(1, $db->table('appointments')->where('id', $visit)->countAllResults());
        self::assertSame(0, $db->transDepth);
    }

    public function testDeactivationRechecksVisitsBookedAfterReview(): void
    {
        $this->login();
        $doctor = $this->providers[0];
        $membership = fn() => $this->db->table('clinic_users')
            ->where(['clinic_id'=>$this->clinic, 'user_id'=>$doctor])->get()->getRowArray();
        $before = $membership();
        $revision = \App\Services\MembershipReview::of($before);
        $service = new ClinicMembershipService(db: $this->db);
        $deactivate = fn() => $service->updateStatus($this->clinic, $doctor, 'inactive', $this->actor, $revision);

        // A receptionist books the clinician while the team form is open.
        $this->db->table('appointments')->insert($this->payload() + [
            'clinic_id'=>$this->clinic, 'appointment_id'=>$this->prefix, 'created_by'=>$this->actor,
        ]);
        $appointment = (int)$this->db->insertID();
        $result = $deactivate();
        self::assertFalse($result['success']);
        self::assertSame('assigned_visits', $result['code']);
        self::assertSame($before, $membership());
        self::assertSame(0, $this->db->transDepth);

        // A separately resolved visit no longer blocks a reviewed departure.
        $this->db->table('appointments')->where(['clinic_id'=>$this->clinic,'id'=>$appointment])
            ->update(['status'=>'cancelled']);
        $result = $deactivate();
        self::assertTrue($result['success'], $result['code'] ?? '');
        self::assertSame('inactive', $membership()['status']);
        self::assertSame($doctor, (int)$this->db->table('appointments')
            ->where(['clinic_id'=>$this->clinic,'id'=>$appointment])->get()->getRow('provider_user_id'));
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
        $impact = new \App\Services\ClinicDutyImpact($this->db);
        $this->db->transBegin();
        try {
            $this->db->table('appointments')->where(['id'=>$appointment,'clinic_id'=>$clinic])
                ->update(['appointment_date'=>'2025-01-01','status'=>'confirmed']);
            self::assertTrue($impact->blocks($clinic,$this->providers[0]));
            self::assertContains($appointment,array_map('intval',array_column($impact->visits($clinic,$this->providers[0]),'id')));
            self::assertSame([], $impact->visits($this->otherClinic, $this->providers[0]));
        } finally {
            $this->db->transRollback();
        }
        self::assertNull($this->removeVisit(new \App\Models\AppointmentModel($this->db), $clinic, $appointment));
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
            $model->updateForPatient($clinic, $id, ['patient_id'=>$other],
                ['record_revision'=>$model::editRevision($model->find($id))]);
            self::fail('A linked prescription moved to a different patient.');
        } catch (\DomainException $e) {
            self::assertSame(lang('DoctorScheduleSettings.linkedPatient'), $e->getMessage());
        }
        self::assertSame(0, $this->db->transDepth);
        self::assertTrue($model->updateForPatient($clinic, $id, ['patient_id'=>$this->patient, 'instructions'=>'Updated instructions'],
            ['record_revision'=>$model::editRevision($model->find($id))]));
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
        self::assertFalse($member->createMemberWithIdentity($clinic, $name + ['role_revision'=>$this->roleReview($this->role)], $this->role, $this->actor, true)['success']);
        $created = $member->createMemberWithIdentity($clinic, $name + ['role_revision'=>$this->roleReview($role)], $role, $this->actor, true);
        self::assertTrue($created['success'], $created['code'] ?? '');
        $this->users[] = $doctor = (int) $created['user_id'];
        $user = $this->db->table('users')->where('id', $doctor)->get()->getRowArray();
        self::assertNull($user['email']);
        self::assertNull($user['password']);
        self::assertSame(0, (int) $user['active']);
        self::assertSame(0, $this->db->table('users_groups')->where('user_id',$doctor)->countAllResults());
        self::assertNull((new PermissionService($this->db))->getTenantRoleId($doctor, $clinic));
        $review = \App\Services\MembershipReview::of($this->db->table('clinic_users')
            ->where(['clinic_id'=>$clinic, 'user_id'=>$doctor])->get()->getRowArray());
        self::assertFalse($member->replaceRole($clinic, $doctor, $this->role, $this->actor, $review, $this->roleReview($this->role))['success']);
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
