<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Controllers\Settings;
use App\Libraries\ApiRuntimeContext;
use App\Libraries\ClinicSettingsReview;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;

final class PhaseBSettingsTest extends CIUnitTestCase
{
    use FeatureTestTrait;
    protected $db;
    private string $prefix;
    private int $actor;
    private int $clinic;
    private int $foreignClinic;
    private int $role;
    private int $patient;
    private int $plan;

    protected function setUp(): void
    {
        parent::setUp();
        ApiRuntimeContext::clear();
        $this->db = Database::connect();
        $this->assertSame(0, $this->db->transDepth);
        $this->assertTrue($this->db->tableExists('clinic_provider_profiles'));
        $this->prefix = 'phaseb-settings-' . bin2hex(random_bytes(6));
        $this->db->table('users')->insert(['ip_address'=>'127.0.0.1','username'=>$this->prefix,
            'email'=>$this->prefix.'@example.test','password'=>password_hash('Synthetic-only-42',PASSWORD_BCRYPT),
            'first_name'=>'Synthetic','last_name'=>'Settings','active'=>1,'created_on'=>time()]);
        $this->actor = (int) $this->db->insertID();
        foreach (['clinic','foreignClinic'] as $name) {
            $this->db->table('clinics')->insert(['name'=>$this->prefix.'-'.$name,'slug'=>$this->prefix.'-'.$name,
                'uuid'=>bin2hex(random_bytes(16)),'status'=>'active']);
            $this->$name = (int) $this->db->insertID();
        }
        $this->db->table('roles')->insert(['name'=>$this->prefix,'slug'=>$this->prefix,'clinic_id'=>$this->clinic,
            'created_by'=>$this->actor,'is_active'=>1,'is_system'=>0]);
        $this->role = (int) $this->db->insertID();
        $permission = $this->db->table('permissions')->where('module','settings')->where('action','edit')->get()->getRowArray();
        $this->assertNotEmpty($permission);
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission['id'],'granted'=>1]);
        $this->db->table('clinic_users')->insert(['clinic_id'=>$this->clinic,'user_id'=>$this->actor,'role_id'=>$this->role,'status'=>'active']);
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->prefix,'first_name'=>'Synthetic','last_name'=>'Patient','phone'=>'0599999999','status'=>'active']);
        $this->patient = (int) $this->db->insertID();
        $this->db->table('plans')->insert(['name'=>$this->prefix,'status'=>'active','limits_json'=>'{}','features_json'=>'{}']);
        $this->plan = (int) $this->db->insertID();
        $this->db->table('clinic_subscriptions')->insert(['clinic_id'=>$this->clinic,'plan_id'=>$this->plan,'status'=>'active','start_at'=>gmdate('Y-m-d H:i:s',time()-3600),'end_at'=>null]);
        $this->login();
    }

    protected function tearDown(): void
    {
        ApiRuntimeContext::clear();
        while ($this->db && $this->db->transDepth > 0) $this->db->transRollback();
        $this->db->resetTransStatus();
        if (isset($this->clinic, $this->foreignClinic)) {
            foreach (['appointments','clinic_provider_profiles','settings','plan_audits','clinic_subscriptions','patients','clinic_users'] as $table) {
                $this->db->table($table)->whereIn('clinic_id',[$this->clinic,$this->foreignClinic])->delete();
            }
        }
        if (isset($this->actor)) {
            $this->db->table('control_plane_audits')->where('actor_user_id',$this->actor)->delete();
            $this->db->table('role_permissions')->where('role_id',$this->role)->delete();
            $this->db->table('roles')->where('id',$this->role)->delete();
            $this->db->table('users')->where('id',$this->actor)->delete();
        }
        if (isset($this->clinic, $this->foreignClinic)) $this->db->table('clinics')->whereIn('id',[$this->clinic,$this->foreignClinic])->delete();
        if (isset($this->plan)) $this->db->table('plans')->where('id',$this->plan)->delete();
        session()->remove(['identity','email','user_id','last_check','global_mode','active_clinic_id','active_clinic_role_id','is_impersonating','impersonated_clinic_id','ui_locale']);
        parent::tearDown();
    }

    public function testSchedulingFlagsAreNotWrittenAndHoursAreTenantScoped(): void
    {
        $this->setting($this->foreignClinic,'working_hours_start','07:00');
        $result = $this->save($this->hours());
        $this->assertTrue($result['success']);
        $this->assertNull($this->value('dynamic_doctor_scheduling_enabled'));
        $this->assertSame('09:00',$this->value('working_hours_start'));
        $this->assertSame('07:00',$this->db->table('settings')->where('clinic_id',$this->foreignClinic)->where('setting_key','working_hours_start')->get()->getRowArray()['setting_value']);
        $this->assertSame(0,$this->db->transDepth);
        $this->assertSame(1,$this->db->table('control_plane_audits')->where(['actor_user_id'=>$this->actor,'event_type'=>'doctor_scheduling_settings_update'])->countAllResults());
        $this->assertNotNull((new \App\Services\ScheduleImpactService($this->db))->getLatestAuditRecord($this->clinic));
    }

    public function testHistoricalLabelsArePreservedAndModeChangesAreRejected(): void
    {
        $this->setting($this->clinic,'booking_chair_count','2');
        $this->setting($this->clinic,'booking_chair_names','["Historical A","Historical B"]','json');
        $input = $this->hours();
        $this->assertTrue($this->save($input)['success']);
        $this->assertSame('2',$this->value('booking_chair_count'));
        $this->assertSame('["Historical A","Historical B"]',$this->value('booking_chair_names'));
        $this->db->table('appointments')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'provider_user_id'=>$this->actor,
            'appointment_id'=>$this->prefix,'appointment_date'=>'2030-01-07','appointment_time'=>'10:00:00','duration'=>30,
            'appointment_type'=>'consultation','chair_name'=>'Historical label','status'=>'scheduled','created_by'=>$this->actor]);
        $before=$this->db->table('appointments')->where('clinic_id',$this->clinic)->get()->getResultArray();
        $this->assertFalse($this->save(array_replace($this->hours(),['dynamic_doctor_scheduling_enabled'=>'0']))['success']);
        $this->assertNull($this->value('dynamic_doctor_scheduling_enabled'));
        $this->assertSame($before,$this->db->table('appointments')->where('clinic_id',$this->clinic)->get()->getResultArray());
    }

    public function testInvalidHoursAndForgedContextNeverPersist(): void
    {
        foreach ([['working_hours_start'=>'18:00'],['working_days'=>['not-a-day']],['booking_chair_names'=>['Duplicate','Duplicate'],'booking_chair_count'=>'2']] as $change) {
            $this->assertFalse($this->save(array_replace($this->hours(),$change))['success']);
        }
        $this->assertSame(0,$this->db->table('settings')->where('clinic_id',$this->clinic)->countAllResults());
        session()->set('active_clinic_id',$this->foreignClinic);
        $this->assertFalse($this->save($this->hours())['success']);
        $this->login();session()->set('global_mode',true);
        $this->assertFalse($this->save($this->hours())['success']);
        $this->login();ApiRuntimeContext::setUserId($this->actor);ApiRuntimeContext::setClinicId($this->clinic);
        $this->assertFalse($this->save($this->hours())['success']);
    }

    public function testNestedHoursTransactionDoesNotOwnOrCommitCaller(): void
    {
        $this->assertTrue($this->db->transBegin());
        $this->assertFalse($this->save($this->hours())['success']);
        $this->assertSame(1,$this->db->transDepth);
        $this->db->transRollback();
        $this->assertNull($this->value('working_hours_start'));
    }

    public function testRealHoursRouteKeepsArabicSuccessAndEnforcesPermission(): void
    {
        $this->grantSettingsView();
        session()->set('ui_locale','ar');
        foreach (['save-schedule','preview-schedule-impact','updateWorkingHours','apply-schedule-impact'] as $endpoint) {
            $path = $this->settingsRedirect($this->post('/settings/' . $endpoint,
                ['rendered_clinic_id'=>'0', 'target_type'=>'clinic_hours'] + $this->hours()), 'hours');
            self::assertStringContainsString(lang('UI.settingsClinicChanged', [], 'ar'), $this->settingsPage($path)->response()->getBody());
            $this->assertNull($this->value('working_hours_start'));
        }
        $review = ['rendered_clinic_id' => (string) $this->clinic, 'settings_revision' => ClinicSettingsReview::revision('hours', $this->clinic, [])];
        $path = $this->settingsRedirect($this->post('/settings/updateWorkingHours', $review + $this->hours()), 'hours');
        self::assertStringNotContainsString(lang('DoctorScheduleSettings.saved', [], 'ar'),
            $this->settingsPage('/settings?tab=hours')->response()->getBody());
        self::assertStringContainsString(lang('DoctorScheduleSettings.saved', [], 'ar'), $this->settingsPage($path)->response()->getBody());
        $this->db->table('role_permissions')->where('role_id',$this->role)->delete();
        $before=$this->db->table('settings')->where('clinic_id',$this->clinic)->get()->getResultArray();
        $result=$this->post('/settings/updateWorkingHours', $review + array_replace($this->hours(),['working_hours_start'=>'08:00']));
        $result->assertStatus(302);
        $this->assertSame($before,$this->db->table('settings')->where('clinic_id',$this->clinic)->get()->getResultArray());
    }

    public function testSystemEditRejectsOldReviewAndLeavesUnrenderedPreferencesAlone(): void
    {
        $post = ['rendered_clinic_id' => (string) $this->clinic, 'settings_revision' => ClinicSettingsReview::revision('system', $this->clinic, []),
            'ui_language' => 'ar', 'currency' => 'ILS', 'currency_position' => 'before', 'finance_auto_post_inventory_cogs' => '0']
            + ClinicSettingsReview::SYSTEM;
        $untouched = ['currency' => 'USD', 'currency_position' => 'after', 'finance_auto_post_inventory_cogs' => '1'];
        foreach ($untouched as $key => $value) $this->setting($this->clinic, $key, $value);
        $this->post('/settings/updateSystem', $post)->assertRedirect();
        self::assertSame('ar', $this->value('ui_language'));
        foreach ($untouched as $key => $value) self::assertSame($value, $this->value($key));
        $post['ui_language'] = 'en';
        $this->post('/settings/updateSystem', $post)->assertRedirect();
        self::assertSame('ar', $this->value('ui_language'));
        self::assertSame(0, $this->db->transDepth);
    }

    public function testStaleProfileCannotReplaceNameOrRemoveNewerLogo(): void
    {
        $this->grantSettingsView();
        $profile = ['clinic_name' => 'Initial name', 'clinic_logo_path' => 'file/download/123'];
        $revision = ClinicSettingsReview::revision('clinic', $this->clinic, $profile);
        $this->setting($this->clinic, 'clinic_name', 'Initial name');
        $this->setting($this->clinic, 'clinic_logo_path', 'file/download/456');
        $post = ['rendered_clinic_id' => (string) $this->clinic, 'clinic_logo_remove' => '1',
            'clinic_name' => 'Draft name', 'clinic_address' => 'Synthetic clinic address', 'clinic_phone' => '1234567890',
            'clinic_email' => 'clinic@example.test', 'clinic_tagline' => '', 'clinic_website' => ''];
        foreach ([$revision, null, []] as $submitted) {
            $path = $this->settingsRedirect($this->post('/settings/updateClinic', ['settings_revision' => $submitted] + $post), 'clinic');
            self::assertStringContainsString(lang('Settings.changed'), $this->settingsPage($path)->response()->getBody());
            self::assertSame('Initial name', $this->value('clinic_name'));
            self::assertSame('file/download/456', $this->value('clinic_logo_path'));
            self::assertSame(0, $this->db->transDepth);
        }
    }

    public function testTimezoneCannotReinterpretExistingVisitsButOtherSystemPreferencesStillSave(): void
    {
        $service=new \App\Services\ClinicSchedulingConfigurationService($this->db);
        $dto=['timezone'=>'Asia/Jerusalem','date_format'=>'Y-m-d','time_format'=>'24','ui_language'=>'en','currency'=>'ILS','currency_position'=>'before','finance_auto_post_inventory_cogs'=>0];
        $this->assertTrue($service->configureSystem($this->clinic,$dto,$this->actor)['success']);
        $this->db->table('appointments')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'appointment_id'=>$this->prefix,
            'appointment_date'=>'2030-01-07','appointment_time'=>'10:00:00','duration'=>30,'appointment_type'=>'consultation','chair_name'=>'Legacy','status'=>'scheduled','created_by'=>$this->actor]);
        $this->assertFalse($service->configureSystem($this->clinic,array_replace($dto,['timezone'=>'UTC','ui_language'=>'ar']),$this->actor)['success']);
        $this->assertSame('Asia/Jerusalem',$this->value('timezone'));
        $this->assertSame('en',$this->value('ui_language'));
        $this->assertTrue($service->configureSystem($this->clinic,array_replace($dto,['ui_language'=>'ar']),$this->actor)['success']);
        $this->assertSame('ar',$this->value('ui_language'));
    }

    private function settingsRedirect($response, string $query): string
    {
        $response->assertRedirect();
        $url = $response->getRedirectUrl();
        self::assertSame('/settings', parse_url($url, PHP_URL_PATH));
        $actual = parse_url($url, PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^tab=' . preg_quote($query, '/') . '&retry=[a-f0-9]{32}$/D', $actual);
        return '/settings?' . $actual;
    }

    private function settingsPage(string $path)
    {
        service('superglobals')->setGlobalArray('post', []);
        $page = $this->withSession()->withHeaders([])->get($path);
        $page->assertOK();
        return $page;
    }

    public function testProfileRetriesKeepSeparateTabsAndRecheckAfterLanguageSwitch(): void
    {
        $this->grantSettingsView();
        session()->set('ui_locale', 'en');
        $profile = $this->settingsPage('/settings?tab=clinic');
        self::assertSame(1, preg_match('/name="settings_revision" value="([a-f0-9]{64})"/', $profile->getBody(), $match));
        $invalid = ['rendered_clinic_id'=>(string) $this->clinic, 'settings_revision'=>$match[1],
            'clinic_email'=>'', 'clinic_phone'=>'1234567890', 'clinic_address'=>'Synthetic street',
            'clinic_logo_remove'=>'1', 'proof_token'=>'private-proof', 'kiosk_pin'=>'private-pin'];
        $first = $this->settingsRedirect($this->post('/settings/updateClinic', ['clinic_name'=>'FirstDraft'] + $invalid), 'clinic');
        $other = $this->settingsRedirect($this->post('/settings/updateClinic', ['clinic_name'=>'OtherDraft'] + $invalid), 'clinic');
        self::assertNotSame($first, $other);
        self::assertStringNotContainsString('private-', serialize(session()->getTempdata()));
        self::assertStringNotContainsString('clinic_logo_remove', serialize(session()->getTempdata()));
        $this->settingsPage('/settings?tab=clinic')->assertDontSee('FirstDraft');
        $links = [];
        foreach ([$other=>'OtherDraft', $first=>'FirstDraft'] as $path=>$name) {
            $doc = new \DOMDocument();
            $doc->loadHTML($this->settingsPage($path)->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            $dom = new \DOMXPath($doc);
            self::assertSame($name, $dom->evaluate('string(//form[@data-recovered]//input[@name="clinic_name"]/@value)'));
            self::assertSame(1, $dom->query('//*[@data-settings-errors]//a[@href="#setting-clinic_email"]')->length);
            $links[$name] = $dom->evaluate('string(//a[@data-retry-language]/@href)');
            self::assertStringNotContainsString(substr($path, -32), implode(' ', session()->getTempKeys()));
        }
        $arabic = $this->settingsPage($this->switchSettingsToArabic($links['FirstDraft']));
        $arabic->assertSee('FirstDraft');
        $arabic->assertDontSee('OtherDraft');
        self::assertStringContainsString(lang('Studio.checkFields', [], 'ar'), $arabic->response()->getBody());
        $this->setting($this->clinic, 'clinic_name', 'CurrentName');
        $changed = $this->settingsPage($this->switchSettingsToArabic($links['OtherDraft']));
        self::assertStringContainsString(lang('Settings.changed', [], 'ar'), $changed->response()->getBody());
        $changed->assertDontSee('OtherDraft');
        self::assertStringNotContainsString('OtherDraft', serialize(session()->getTempdata()));
    }

    public function testRoomRetryKeepsBookingThroughLanguageSwitchAndRejectsExpiredResume(): void
    {
        $this->grantSettingsView();
        $create = $this->db->table('permissions')->where(['module'=>'appointments', 'action'=>'create'])->get()->getRowArray();
        self::assertNotEmpty($create);
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>$create['id'], 'granted'=>1]);
        session()->set('ui_locale', 'en');
        $this->settingsPage('/settings?tab=hours');
        $resume = \App\Libraries\BookingDraft::issue(['step'=>'return', 'notes'=>'booking-only'], $this->actor);
        self::assertNotNull($resume);
        $input = ['rendered_clinic_id'=>(string) $this->clinic, 'room_action'=>'create',
            'room_name'=>str_repeat('R', 101), 'resume_booking'=>$resume];
        $response = $this->post('/settings/rooms', $input);
        $path = $this->settingsRedirect($response, 'hours&resume_booking=' . $resume);
        self::assertSame('setting-room-name-new', parse_url($response->getRedirectUrl(), PHP_URL_FRAGMENT));
        $doc = new \DOMDocument();
        $doc->loadHTML($this->settingsPage($path)->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $dom = new \DOMXPath($doc);
        $switch = $dom->evaluate('string(//a[@data-retry-language]/@href)');
        $arabic = $this->settingsPage($this->switchSettingsToArabic($switch));
        self::assertStringContainsString('name="resume_booking" value="' . $resume . '"', $arabic->getBody());
        self::assertStringContainsString($input['room_name'], $arabic->getBody());
        self::assertStringNotContainsString('booking-only', $arabic->getBody());
        self::assertStringNotContainsString('settings/save-schedule', $arabic->getBody());
        $pending = $this->settingsRedirect($this->post('/settings/rooms', $input), 'hours&resume_booking=' . $resume);
        session()->removeTempdata(\App\Libraries\BookingDraft::pendingKey($resume, $this->actor));
        $expired = $this->settingsRedirect($this->withSession()->withHeaders([])->get($pending), 'hours');
        $page = $this->settingsPage($expired);
        self::assertStringContainsString(lang('DoctorScheduleSettings.bookingExpired', [], 'ar'), $page->response()->getBody());
        self::assertStringNotContainsString($input['room_name'], $page->getBody());
        self::assertStringNotContainsString($resume, $page->getBody());
        $invalid = $this->settingsRedirect($this->post('/settings/rooms', ['resume_booking'=>['bad']] + $input), 'hours');
        self::assertStringContainsString(lang('DoctorScheduleSettings.bookingExpired', [], 'ar'), $this->settingsPage($invalid)->response()->getBody());
    }

    public function testHoursAndRoomRetriesStaySeparateAndRejectAnotherSection(): void
    {
        $this->grantSettingsView();
        $review = ['rendered_clinic_id'=>(string) $this->clinic];
        $name = str_repeat('R', 101);
        $room = $this->settingsRedirect($this->post('/settings/rooms', $review + [
            'room_action'=>'create', 'room_name'=>$name,
        ]), 'hours');
        $hours = $this->settingsRedirect($this->post('/settings/save-schedule', $review + [
            'settings_revision'=>ClinicSettingsReview::revision('hours', $this->clinic, []),
            'target_type'=>'clinic_hours', 'working_hours_start'=>'22:15', 'working_hours_end'=>'08:00',
            'proof_token'=>'private-proof', 'dispositions'=>[['reason'=>'private-reason']],
        ] + $this->hours()), 'hours');
        self::assertStringNotContainsString('private-', serialize(session()->getTempdata()));
        $page = $this->settingsPage($hours);
        $page->assertDontSee($name);
        self::assertMatchesRegularExpression('/name="working_hours_start"[^>]+value="22(?:&#x3A;|:)15"/i', $page->getBody());
        $page = $this->settingsPage($room);
        $page->assertSee($name);
        self::assertSame(1, substr_count($page->getBody(), ' data-recovered'));
        $another = $this->settingsRedirect($this->post('/settings/rooms', $review + [
            'room_action'=>'create', 'room_name'=>$name,
        ]), 'hours');
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->withSession()->withHeaders([])->get(str_replace('tab=hours', 'tab=system', $another));
    }

    public function testPersonalAlertsRejectStaleTabAndRecheckEarlierSuccess(): void
    {
        $original = $this->openPersonalAlerts();
        $first = ['email_notifications'=>0, 'sms_notifications'=>0, 'appointment_created'=>1, 'low_stock_alerts'=>0];
        $latest = array_replace($first, ['appointment_created'=>0]);
        $olderSuccess = $this->postAlerts($original, $first);
        [$current] = $this->alertPage($first);
        self::assertNotSame($original['settings_revision'], $current['settings_revision']);
        $success = $this->postAlerts($current, $latest);
        $stale = $this->postAlerts($original, $first);

        $this->alertPage($latest, $stale, 'Settings.changed');
        $this->alertPage($latest, $olderSuccess, 'Settings.changed');
        [$review] = $this->alertPage($latest, $success, 'Studio.noticePreferencesSaved');
        $review['rendered_membership_id'] = (string) ((int) $review['rendered_membership_id'] + 1);
        $this->alertPage($latest, $this->postAlerts($review, $first), 'Studio.alertUnavailable');
        $this->assertStoredAlerts($latest);
    }

    public function testPersonalAlertRetriesKeepSeparateChoicesAcrossLanguageSwitch(): void
    {
        $review = $this->openPersonalAlerts();
        $one = ['email_notifications'=>0, 'sms_notifications'=>0, 'appointment_created'=>0, 'low_stock_alerts'=>1];
        $two = ['email_notifications'=>1, 'sms_notifications'=>0, 'appointment_created'=>0, 'low_stock_alerts'=>0];
        // The saver refuses to take ownership of a caller's transaction.
        self::assertTrue($this->db->transBegin());
        try {
            $first = $this->postAlerts($review, $one);
            $second = $this->postAlerts($review, $two);
            self::assertSame(1, $this->db->transDepth);
        } finally {
            $this->db->transRollback();
        }
        self::assertNotSame($first, $second);
        $this->assertStoredAlerts([]);
        $this->alertPage(\App\Models\ClinicUserModel::ALERT_DEFAULTS);
        [, $otherSwitch] = $this->alertPage($two, $second, 'Studio.alertRetry');
        [, $switch] = $this->alertPage($one, $first, 'Studio.alertRetry');
        self::assertNotSame($otherSwitch, $switch);
        [$retry] = $this->alertPage($one, $this->switchSettingsToArabic($switch), 'Studio.alertRetry', 'ar');
        $this->alertPage($one, $this->postAlerts($retry, $one), 'Studio.noticePreferencesSaved', 'ar');
        $this->alertPage($one, $this->switchSettingsToArabic($otherSwitch), 'Settings.changed', 'ar');
        $this->assertStoredAlerts($one);
    }

    private function switchSettingsToArabic(string $switch): string
    {
        self::assertSame('/language/switch/ar', parse_url($switch, PHP_URL_PATH));
        $redirect = $this->withSession()->withHeaders([])->get('/language/switch/ar?' . parse_url($switch, PHP_URL_QUERY));
        $redirect->assertRedirect();
        self::assertSame('/settings', parse_url($redirect->getRedirectUrl(), PHP_URL_PATH));
        return '/settings?' . parse_url($redirect->getRedirectUrl(), PHP_URL_QUERY);
    }

    private const ALERTS_PAGE = '/settings?tab=communications&subtab=alerts';
    private const SIBLING = ['unrelated'=>['nested'=>[false, 'keep', 7]]];

    private function grantSettingsView(): void
    {
        $view = $this->db->table('permissions')->where(['module'=>'settings', 'action'=>'view'])->get()->getRowArray();
        self::assertNotEmpty($view);
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>$view['id'], 'granted'=>1]);
    }

    private function openPersonalAlerts(): array
    {
        session()->set('ui_locale', 'en');
        $this->grantSettingsView();
        $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic, 'user_id'=>$this->actor])
            ->update(['preferences'=>json_encode(self::SIBLING, JSON_THROW_ON_ERROR)]);
        return $this->alertPage(\App\Models\ClinicUserModel::ALERT_DEFAULTS)[0];
    }

    private function assertStoredAlerts(array $values): void
    {
        $json = $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic, 'user_id'=>$this->actor])
            ->get()->getRowArray()['preferences'];
        $stored = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $expected = self::SIBLING + $values;
        ksort($expected);
        ksort($stored);
        self::assertSame($expected, $stored);
    }

    private function postAlerts(array $review, array $values): string
    {
        // Keep tempdata from other tabs. session()->get() omits it.
        $config = config('Security');
        $hash = service('security')->getHash();
        $response = $this->withSession()->withHeaders(['Cookie'=>$config->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash])
            ->call('POST', '/settings/notifications/update', $review + [
                'preferences'=>array_map('strval', $values), $config->tokenName=>$hash,
            ]);
        $response->assertRedirect();
        self::assertSame('/settings', parse_url($response->getRedirectUrl(), PHP_URL_PATH));
        $query = parse_url($response->getRedirectUrl(), PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^tab=alerts&retry=[a-f0-9]{32}$/D', $query);
        return '/settings?' . $query;
    }

    private function alertPage(array $values, string $path = self::ALERTS_PAGE, ?string $message = null, string $locale = 'en'): array
    {
        service('superglobals')->setGlobalArray('post', []);
        $page = $this->withSession()->withHeaders([])->get($path);
        $page->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $dom = new \DOMXPath($doc);
        self::assertSame($locale, $dom->evaluate('string(/html/@lang)'));
        self::assertSame($locale === 'ar' ? 'rtl' : 'ltr', $dom->evaluate('string(/html/@dir)'));
        $form = '//form[@data-settings-form and @method="post" and @action="' . base_url('settings/notifications/update') . '"]';
        self::assertSame(1, $dom->query($form)->length);
        $review = [];
        foreach (['rendered_clinic_id', 'rendered_membership_id', 'settings_revision'] as $name) {
            $review[$name] = $dom->evaluate("string($form//input[@name='$name']/@value)");
            self::assertNotEmpty($review[$name]);
        }
        foreach ($values as $name => $value) {
            $input = $form . "//input[@type='checkbox' and @name='preferences[$name]' and not(@disabled)]";
            self::assertSame(1, $dom->query($input)->length, $name);
            self::assertSame($value, $dom->query($input . '[@checked]')->length, $name);
        }
        self::assertSame($message === 'Studio.alertRetry' ? 1 : 0, $dom->query($form . '[@data-settings-form and @data-recovered]')->length);
        $notice = $form . '/preceding-sibling::p[@autofocus]';
        self::assertSame($message === null ? 0 : 1, $dom->query($notice)->length);
        $switch = $dom->evaluate('string(//a[@data-retry-language]/@href)');
        if ($message !== null) {
            self::assertSame(lang($message, [], $locale), $dom->evaluate("string($notice)"));
            self::assertSame($message === 'Studio.noticePreferencesSaved' ? 'status' : 'alert', $dom->evaluate("string($notice/@role)"));
            parse_str(parse_url($path, PHP_URL_QUERY), $query);
            self::assertSame('alerts', $query['tab']);
            self::assertStringNotContainsString($query['retry'], implode(' ', session()->getTempKeys()));
            self::assertNotEmpty($switch);
            self::assertStringNotContainsString($query['retry'], $switch);
        }
        return [$review, $switch];
    }

    private function post(string $path,array $data)
    {
        $security=service('security');$config=config('Security');$hash=$security->getHash();
        return $this->withSession()->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash])
            ->call('post',$path,array_merge($data,[$config->tokenName=>$hash]));
    }
    private function save(array $input):array {return (new \ReflectionMethod(Settings::class,'persistSchedulingSettings'))->invoke(new Settings(),$input);}
    private function value(string $key):?string {return $this->db->table('settings')->where('clinic_id',$this->clinic)->where('setting_key',$key)->get()->getRowArray()['setting_value']??null;}
    private function setting(int $clinic,string $key,string $value,string $type='string'):void {$this->db->table('settings')->insert(['clinic_id'=>$clinic,'setting_key'=>$key,'setting_value'=>$value,'setting_type'=>$type]);}
    private function hours():array {return ['working_hours_start'=>'09:00','working_hours_end'=>'17:00','working_days'=>['monday','tuesday','wednesday','thursday','friday'],'appointment_duration'=>'30'];}
    private function login():void {session()->remove(['is_impersonating','impersonated_clinic_id','active_clinic_role_id']);session()->set(['identity'=>$this->prefix.'@example.test','user_id'=>$this->actor,'last_check'=>time(),'global_mode'=>false,'active_clinic_id'=>$this->clinic]);}
}
