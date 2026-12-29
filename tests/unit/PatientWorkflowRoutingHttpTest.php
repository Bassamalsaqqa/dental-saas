<?php

declare(strict_types=1);

namespace Tests\Unit;

require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

use Tests\Support\PhaseBFixture;

require_once dirname(__DIR__) . '/_support/RoleFormRecovery.php';

/**
 * Real registered web routes; executed only against the isolated synthetic target on port 3307.
 */
final class PatientWorkflowRoutingHttpTest extends PhaseBFixture
{
    use \Tests\Support\RoleFormRecovery;

    private ?int $noteEditorRole = null;

    protected function setUp(): void
    {
        \Config\Services::resetSingle('settings');
        $config = new \Config\Database();
        $errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default);
        if ($errors || $config->defaultGroup !== 'tests') {
            throw new \RuntimeException('Isolated tests configuration required.');
        }
        $db = \Config\Database::connect('tests');
        $liveErrors = \Scripts\TestDatabasePreflight::validateLiveConnection($db);
        if ($liveErrors) {
            throw new \RuntimeException(implode('; ', $liveErrors) . ' [configured tests port ' . (string) $config->tests['port'] . ']');
        }
        $ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
        if (!$db->tableExists('_test_db_marker') || !$ownership['allowed']) {
            throw new \RuntimeException($ownership['reason']);
        }

        parent::setUp();
        $this->setting('currency', 'ILS');
        $this->login();
    }

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            if ($this->noteEditorRole !== null) {
                $this->db->table('clinic_users')->where(['clinic_id' => $this->clinic, 'role_id' => $this->noteEditorRole])->delete();
                $this->db->table('role_permissions')->where('role_id', $this->noteEditorRole)->delete();
                $this->db->table('roles')->where(['clinic_id' => $this->clinic, 'id' => $this->noteEditorRole])->delete();
            }
            foreach (['examinations', 'treatments'] as $table) {
                if ($this->db->tableExists($table) && $this->db->fieldExists('clinic_id', $table)) {
                    $this->db->table($table)->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->delete();
                }
            }
        }
        parent::tearDown();
    }

    private function grantPermission(string $module, string $action, ?int $role = null): void
    {
        $role ??= $this->role;
        $permission = $this->db->table('permissions')->where(['module' => $module, 'action' => $action])->get()->getRowArray();
        if (!$permission) {
            $this->db->table('permissions')->insert([
                'name' => ucfirst($action) . ' ' . $module,
                'module' => $module,
                'action' => $action,
            ]);
            $permission = ['id' => (int) $this->db->insertID()];
        }
        $exists = $this->db->table('role_permissions')->where([
            'role_id' => $role,
            'permission_id' => $permission['id'],
        ])->get()->getRowArray();
        if (!$exists) {
            $this->db->table('role_permissions')->insert([
                'role_id' => $role,
                'permission_id' => $permission['id'],
                'granted' => 1,
            ]);
        }
    }

    private function revokePermission(string $module, string $action): void
    {
        $permission = $this->db->table('permissions')->where(['module' => $module, 'action' => $action])->get()->getRowArray();
        if ($permission) {
            $this->db->table('role_permissions')->where([
                'role_id' => $this->role,
                'permission_id' => $permission['id'],
            ])->delete();
        }
    }

    private function postWithCsrf(string $url, array $data = [], array $headers = [])
    {
        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();
        return $this->withSession()
            ->withHeaders([
                'Cookie' => $config->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash,
            ] + $headers)
            ->post($url, $data + [$config->tokenName => $hash]);
    }

    public function testPatientWorkspaceHidesRestrictedSectionsEvenOnDeepLink(): void
    {
        $path = '/patient/' . $this->patient;
        $complaint = 'Private clinical narrative ZX4791';
        $this->db->table('examinations')->insert([
            'clinic_id' => $this->clinic, 'patient_id' => $this->patient,
            'examination_id' => 'EXAM_' . bin2hex(random_bytes(4)),
            'examination_date' => date('Y-m-d H:i:s'), 'examination_type' => 'routine',
            'chief_complaint' => $complaint, 'status' => 'completed',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $exam = (int) $this->db->insertID();
        $restricted = new \App\Services\PatientWorkspaceHistoryService($this->db, includeExaminations: false);
        self::assertSame(['items' => [], 'next' => null], $restricted->keys($this->clinic, $this->patient, section: 'examination'));
        self::assertSame([], $restricted->clinicalRows($this->clinic, $this->patient, [
            ['event_type' => 'examination', 'id' => $exam],
        ])['examinations']);
        self::assertSame(0, $restricted->summary($this->clinic, $this->patient, date('Y-m-d'))['counts']['examinations']);
        $day = $restricted->sameDay($this->clinic, $this->patient, [date('Y-m-d')]);
        self::assertSame([], $day[date('Y-m-d')]['examinations'] ?? []);
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            foreach (['', '?tab=timeline', '?tab=timeline&history_q=ZX4791', '?tab=examinations', '?tab=finances'] as $query) {
                $page = $this->withSession()->get($path . $query);
                $page->assertOK();
                self::assertStringNotContainsString($complaint, $page->getBody(), $locale . $query);
                self::assertFalse(has_permission('examinations', 'view'));
                self::assertFalse(has_permission('finance', 'view'));
                $document = new \DOMDocument();
                self::assertTrue($document->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR));
                $xpath = new \DOMXPath($document);
                foreach (['examinations', 'finances'] as $section) {
                    self::assertSame(0, $xpath->query("//*[@id='$section-tab' or @id='$section-content' or @data-patient-tab='$section']")->length, $section . $query);
                }
                self::assertSame(1, $xpath->query("//*[@id='appointments-tab']")->length);
                self::assertSame(1, $xpath->query("//*[@id='details-tab']")->length);
            }
        }
        $this->grantPermission('examinations', 'view');
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $timeline = $this->withSession()->get($path . '?tab=timeline&history_q=ZX4791');
            $timeline->assertOK();
            self::assertStringContainsString($complaint, $timeline->getBody(), $locale);
        }
        $this->login();
        $page = $this->withSession()->get($path . '?tab=examinations');
        $page->assertOK();
        self::assertStringContainsString('id="examinations-tab"', $page->getBody());
        self::assertStringContainsString('id="examinations-content"', $page->getBody());
    }

    public function testAccessValidationKeepsOnlyIdentityAndFocusInBothLanguages(): void
    {
        // Only malformed input is posted. No authentication, delivery or account change should run.
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $render = function (string $route, array $fields) use ($locale): string {
                service('validation')->reset();
                $response = $this->postWithCsrf($route, $fields);
                $response->assertOK();
                $body = $response->response()->getBody();
                self::assertStringContainsString('lang="'.$locale.'"', $body);
                self::assertStringContainsString('role="alert" tabindex="-1" autofocus', $body);
                self::assertStringNotContainsString('CredentialForm.', $body);
                return $body;
            };
            $change = $render('/auth/change-password', ['old'=>'','new'=>'never-echo-a-password','new_confirm'=>'mismatch-on-purpose']);
            self::assertStringContainsString('aria-describedby="access-error-old"', $change);
            self::assertStringContainsString('aria-describedby="access-error-new_confirm"', $change);
            self::assertStringNotContainsString('never-echo-a-password', $change);
            self::assertStringNotContainsString('mismatch-on-purpose', $change);

            session()->remove(['identity','user_id','active_clinic_id','_ci_old_input']);
            $invalid = "A&B'Omitted";
            $forgot = $render('/auth/forgot-password', ['identity'=>$invalid]);
            self::assertStringContainsString('aria-describedby="access-error-identity"', $forgot);
            self::assertStringContainsString('href="#identity"', $forgot);
            self::assertStringContainsString('value="'.$invalid.'"', html_entity_decode($forgot, ENT_QUOTES|ENT_HTML5, 'UTF-8'));
            $login = $render('/auth/login', ['identity'=>'synthetic@example.invalid', 'password'=>'']);
            self::assertStringContainsString('value="synthetic@example.invalid"', $login);
            self::assertStringContainsString('aria-describedby="access-error-password"', $login);
            self::assertStringContainsString(lang('Auth.forgot_password_email_identity_label', [], $locale), $login);
        }
    }

    public function testProfileExplainsAccountScopeAndKeepsOnlyTheFourReviewedFieldsOnRetry(): void
    {
        $this->login('ar');
        $profile = $this->withSession(session()->get())->get('/profile');
        $profile->assertOK();
        $body = $profile->response()->getBody();
        self::assertStringContainsString(esc(lang('CredentialForm.profileScope', [], 'ar')), $body);
        self::assertStringContainsString('<bdi>'.esc($this->prefix).'</bdi>', $body);

        $fields = ['first_name' => "نور & O'Neil", 'last_name' => 'صابر', 'phone' => '01234', 'email' => $this->email];
        self::assertSame(1, preg_match('/name="record_revision" value="([a-f0-9]{64})"/', $body, $match));
        $result = $this->postWithCsrf('/profile/update', $fields + ['record_revision'=>$match[1], 'password' => 'should-never-be-retained']);
        $result->assertRedirect();
        $retryUrl = $result->response()->getHeaderLine('Location');
        self::assertMatchesRegularExpression('~/profile\?retry=[a-f0-9]{32}$~D', $retryUrl);
        self::assertStringNotContainsString('should-never-be-retained', serialize(session()->get()));
        $plain = $this->withSession()->withHeaders([])->get('/profile');
        self::assertStringNotContainsString('value="'.esc($fields['first_name'], 'attr').'"', $plain->response()->getBody());
        $retry = $this->withSession()->withHeaders([])->get('/profile?'.parse_url($retryUrl, PHP_URL_QUERY));
        $retry->assertOK();
        self::assertStringContainsString('value="'.esc($fields['first_name'], 'attr').'"', $retry->response()->getBody());
        self::assertStringContainsString('aria-describedby="error-phone"', $retry->response()->getBody());
        self::assertStringNotContainsString('should-never-be-retained', $retry->response()->getBody());

        $result = $this->postWithCsrf('/profile/change-password', [
            'current_password' => 'incorrect-synthetic-entry', 'new_password' => 'mock-value-only',
            'confirm_password' => 'mock-value-only',
        ]);
        $result->assertRedirect();
        $retryUrl = $result->response()->getHeaderLine('Location');
        self::assertMatchesRegularExpression('~/profile\?retry=[a-f0-9]{32}$~D', $retryUrl);
        self::assertStringNotContainsString('mock-value-only', serialize(session()->get()));
        self::assertStringNotContainsString('incorrect-synthetic-entry', serialize(session()->get()));
        $retry = $this->withSession()->withHeaders([])->get('/profile?'.parse_url($retryUrl, PHP_URL_QUERY));
        self::assertStringContainsString(esc(lang('CredentialForm.passwordIncorrect', [], 'ar')), $retry->response()->getBody());
    }

    public function testProfilePasswordChangeRequiresCurrentProofAndLeavesContactReviewIndependent(): void
    {
        $read = fn() => $this->withSession()->withHeaders([])->get('/profile')->response()->getBody();
        $revision = static function (string $body): string {
            self::assertSame(1, preg_match('/name="record_revision" value="([a-f0-9]{64})"/', $body, $match));
            return $match[1];
        };
        $before = $revision($read());
        $password = bin2hex(random_bytes(16));
        $fields = ['current_password'=>'Synthetic-pass-42', 'new_password'=>$password, 'confirm_password'=>$password];
        $this->postWithCsrf('/profile/change-password', $fields)->assertRedirectTo(base_url('profile'));
        $hash = fn() => $this->db->table('users')->where('id', $this->actor)->get()->getRow('password');
        $saved = $hash();
        self::assertTrue(password_verify($password, $saved));
        self::assertSame($before, $revision($read()));
        $this->postWithCsrf('/profile/change-password', $fields)->assertRedirect();
        self::assertSame($saved, $hash());
        self::assertStringNotContainsString($password, serialize($_SESSION));
    }

    public function testStaffRetryCannotReplacePersonalDetailsOrAnotherTab(): void
    {
        $this->grantPermission('users', 'create');
        $this->login('ar');
        $read = fn(string $path) => $this->withSession()->withHeaders([])->get($path)->response()->getBody();
        $reject = function (string $name): string {
            $hash = service('security')->getHash();
            $result = $this->withSession()->withHeaders([
                'Cookie'=>config('Security')->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash,
            ])->post('/users/store', [
                config('Security')->tokenName=>$hash, 'first_name'=>$name, 'last_name'=>'Demo',
                'phone'=>'010', 'role'=>(string) $this->role, 'email'=>'staff@example.test',
                'password'=>'synthetic-staff-pass','password_confirm'=>'incorrect-repeat',
                'source_modal'=>'studio_users_create','return_to'=>'users',
            ]);
            $result->assertRedirect();
            $url = $result->response()->getHeaderLine('Location');
            self::assertMatchesRegularExpression('~/users/create\?retry=[a-f0-9]{32}$~D', $url);
            return '/users/create?'.parse_url($url, PHP_URL_QUERY);
        };
        $read('/profile');
        $one = $reject('StaffOne');
        $two = $reject('StaffTwo');
        self::assertStringNotContainsString('synthetic-staff-pass', serialize(session()->get()));
        self::assertStringNotContainsString('incorrect-repeat', serialize(session()->get()));
        self::assertStringNotContainsString('StaffTwo', $read('/profile'));
        self::assertStringNotContainsString('StaffOne', $read('/users/create'));
        foreach ([$one=>'StaffOne', $two=>'StaffTwo'] as $url=>$name) {
            $page = $read($url);
            self::assertStringContainsString('value="'.$name.'"', $page);
            self::assertStringContainsString('href="'.base_url('profile').'"', $page);
            self::assertStringNotContainsString('href="'.base_url('users').'"', $page);
            self::assertStringContainsString('href="#password_confirm"', $page);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['page', 'en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['modal', 'ar'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['doctor', 'ar'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['booking', 'en'])]
    public function testCreationRetryRequiresANewSelectionAfterRoleChanges(string $flow, string $locale): void
    {
        $this->grantPermission('users', 'create');
        $this->grantPermission('users', 'view');
        $this->login($locale);
        $directory = 'users?search=Demo&status=active';
        $booking = $flow === 'booking';
        if ($booking) {
            $token = \App\Libraries\BookingDraft::issue(['step'=>'doctor', 'patient_id'=>$this->patient], $this->actor);
            self::assertNotNull($token);
            $path = 'users/create?from=hours&resume_booking='.$token;
        } else {
            $slug = $this->prefix.'-selection';
            $this->db->table('roles')->insert(['name'=>$slug, 'slug'=>$slug, 'clinic_id'=>$this->clinic,
                'is_active'=>1, 'is_system'=>0, 'is_doctor'=>(int) ($flow === 'doctor'), 'created_by'=>$this->actor]);
            $this->noteEditorRole = (int) $this->db->insertID();
            $path = match ($flow) {
                'modal' => $directory,
                'doctor' => 'users/create?from=doctors',
                default => 'users/create?return_to='.rawurlencode($directory),
            };
        }

        $read = function (string $path): array {
            service('superglobals')->setGlobalArray('post', []);
            $page = $this->withSession()->withHeaders([])->get('/'.$path);
            $page->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($page->response()->getBody(), LIBXML_NOERROR | LIBXML_NONET);
            $xp = new \DOMXPath($doc);
            $form = '//form[@action="'.base_url('users/store').'"]';
            self::assertSame(1, $xp->query($form)->length);
            $values = [];
            foreach ($xp->query("$form//*[@name and not(@disabled) and (self::input or self::select)]") as $node) {
                if ($node->getAttribute('type') === 'checkbox' && !$node->hasAttribute('checked')) continue;
                $values[$node->getAttribute('name')] = $node->tagName === 'select'
                    ? $xp->evaluate('string(option[@selected]/@value)', $node) : $node->getAttribute('value');
            }
            self::assertNotEmpty($values[csrf_token()]);
            unset($values[csrf_token()]);
            self::assertSame(\App\Libraries\StudioContext::marker(), $values['rendered_context']);
            return [$values, $xp];
        };
        $reject = function (array $fields): string {
            service('validation')->reset();
            $response = $this->postWithCsrf('/users/store', $fields);
            $response->assertRedirect();
            self::assertStringNotContainsString('synthetic-private-pass', serialize($_SESSION));
            $url = $response->response()->getHeaderLine('Location');
            self::assertStringStartsWith(base_url('users'), $url);
            return 'users'.substr($url, strlen(base_url('users')));
        };

        [$fields] = $read($path);
        $role = $booking ? $fields['role'] : (string) $this->noteEditorRole;
        $original = \App\Services\MembershipReview::selected($fields['role_reviews'], (int) $role);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $original);
        $fields['role'] = $role;
        $fields['first_name'] = 'Retained';
        $fields['last_name'] = 'Demo';
        $fields['phone'] = '010';
        if ($booking) {
            // Simulate an outdated offer without changing the shared doctor role.
            $fields['role_reviews'] = json_encode([$role=>str_repeat('0', 64)], JSON_THROW_ON_ERROR);
        } else {
            if ($flow === 'doctor') $fields['with_login'] = '1';
            else $fields['department'] = 'dental';
            $fields['email'] = $this->prefix.'@example.test';
            $fields['password'] = $fields['password_confirm'] = 'synthetic-private-pass';
        }
        // Change a grant before validation in the modal and after validation on the full pages.
        if ($flow === 'modal') $this->grantPermission('patients', 'view', $this->noteEditorRole);
        $retry = $reject($fields);
        if (!$booking && $flow !== 'modal') {
            $this->grantPermission('patients', 'view', $this->noteEditorRole);
        }
        [$draft, $xp] = $read($retry);
        self::assertSame('', $draft['role']);
        self::assertSame(1, $xp->query('//select[@name="role" and @required and @aria-describedby="role-error"]/option[@value="'.$role.'"]')->length);
        self::assertSame(lang('UserRole.chooseRoleAgain', [], $locale), trim($xp->evaluate('string(//*[@id="role-error"])')));
        self::assertSame('true', $xp->evaluate('string(//input[@name="phone"]/@aria-invalid)'));
        foreach (['first_name','last_name','phone','email','department','hire_date','with_login','from','resume_booking','source_modal','return_to'] as $key) {
            if (isset($fields[$key])) self::assertSame($fields[$key], $draft[$key], $key);
        }
        if ($flow === 'page' || $flow === 'modal') self::assertSame($directory, $draft['return_to']);
        if ($flow === 'modal') {
            self::assertStringStartsWith($directory.'&retry=', $retry);
            self::assertSame('true', $xp->evaluate('string(//dialog[@id="users-create-dialog"]/@data-open-on-load)'));
        }
        if ($booking) {
            self::assertSame($path, $retry);
            $key = \App\Libraries\BookingDraft::pendingKey($token, $this->actor, 'doctor');
            self::assertSame($this->patient, session()->getTempdata($key)['patient_id']);
            // Fixing the unrelated error alone must not silently restore a hidden sole role.
            $draft['phone'] = '0123456789';
            [$blank] = $read($reject($draft));
            self::assertSame('', $blank['role']);
        } else {
            self::assertSame('', $draft['password']);
            self::assertSame('', $draft['password_confirm']);
            self::assertNotSame($original, \App\Services\MembershipReview::selected($draft['role_reviews'], (int) $role));
            // A renewed choice survives another unrelated validation failure.
            $draft['role'] = $role;
            [$selected] = $read($reject($draft));
            self::assertSame($role, $selected['role']);
        }
    }

    public function testClinicDutiesCombineSelectedRightsAndExplicitDoctorEligibility(): void
    {
        foreach (['roles','create','view'] as $action) $this->grantPermission('users', $action);
        foreach (['appointments','inventory','treatments','finance'] as $module) $this->grantPermission($module, 'view');
        $this->login('ar');
        $page = $this->withSession()->withHeaders([])->get('/roles/create');
        $page->assertOK();
        $html = $page->getBody();
        $selected = [];
        foreach (['doctorDuty','inventoryDuty'] as $key) {
            self::assertSame(1, preg_match('/value="'.$key.'" data-grants="([0-9,]+)"/', $html, $match));
            $selected = array_merge($selected, explode(',', $match[1]));
        }
        $this->postWithCsrf('/roles/store', [
            'name'=>$this->prefix.' combined', 'is_doctor'=>'1', 'permissions'=>array_unique($selected),
        ])->assertRedirectTo(base_url('roles'));
        $row = $this->db->table('roles')->where(['clinic_id'=>$this->clinic, 'name'=>$this->prefix.' combined'])->get()->getRowArray();
        self::assertNotEmpty($row);
        $this->noteEditorRole = (int)$row['id'];
        self::assertTrue(\App\Services\ProviderDirectoryService::isDoctorRole($row['slug'], (int)$row['is_doctor']));
        $model = new \App\Models\RoleModel();
        foreach (['inventory','appointments','treatments'] as $module) self::assertTrue($model->hasPermission($row['id'],$module,'view'));
        self::assertFalse($model->hasPermission($row['id'],'finance','view'));
        self::assertFalse($model->hasPermission($row['id'],'users','roles'));
    }

    public function testTenantRoleFormsAreTabBoundAndSelfEditsReturnToAnAccessibleScreen(): void
    {
        foreach (['roles','create','edit','view'] as $action) $this->grantPermission('users', $action);
        $slug = $this->prefix.'-other';
        $this->db->table('roles')->insert(['name'=>$slug,'slug'=>$slug,'clinic_id'=>$this->clinic,'is_active'=>1,
            'is_system'=>0,'created_by'=>$this->actor]);
        $this->noteEditorRole = (int) $this->db->insertID();
        $view = (int) $this->db->table('permissions')->where(['module'=>'users','action'=>'view'])->get()->getRow('id');
        self::assertGreaterThan(0,$view);
        $this->login('ar');
        $this->assertRoleFormRecovery('roles', $this->role, $this->noteEditorRole, $slug, $view);

        $edit = $this->withSession()->withHeaders([])->get('/roles/'.$this->role.'/edit');
        $save = $this->postWithCsrf('/roles/'.$this->role.'/update', [
            'record_revision'=>$this->renderedRoleRevision($edit->getBody()),
            'name'=>$this->prefix, 'slug'=>$this->prefix, 'is_active'=>'1','is_medical'=>'0',
            'permissions'=>[(string) $view], 'return_to'=>'roles',
        ]);
        $save->assertRedirectTo(base_url('profile'));
        $profile = $this->withSession()->withHeaders([])->get('/profile');
        $profile->assertOK();
        self::assertStringContainsString(lang('Studio.noticeRoleUpdated', [], 'ar'),$profile->response()->getBody());
    }

    public function testOldRoleEditorCannotRestoreFinanceEvenAcrossValidationOrAnotherClinic(): void
    {
        foreach (['roles','create','edit','view','delete'] as $action) $this->grantPermission('users', $action);
        $this->login('ar');
        $ids = [];
        foreach (['patients', 'finance'] as $module) {
            $ids[] = (int) $this->db->table('permissions')->where(['module'=>$module, 'action'=>'view'])->get()->getRow('id');
        }
        self::assertGreaterThan(0, min($ids));
        $data = ['name'=>'استقبال '.$this->prefix, 'slug'=>$this->prefix.'-desk', 'description'=>'Initial',
            'is_active'=>'1', 'is_medical'=>'0', 'permissions'=>array_map('strval', $ids)];
        $identity = array_intersect_key($data, array_flip(['name','slug']));
        // The unmigrated fixture supports independent codes. --role-names exercises equal names after DDL.
        $this->db->table('roles')->insert(['name'=>$this->prefix.'-other-clinic'] + $identity + ['clinic_id'=>$this->otherClinic,
            'created_by'=>$this->actor,'is_system'=>0,'is_active'=>1]);
        $otherId = (int) $this->db->insertID();
        try {
            $store = $this->postWithCsrf('/roles/store', $data);
            $role = $this->db->table('roles')->where($identity + ['clinic_id'=>$this->clinic])->get()->getRowArray();
            self::assertNotEmpty($role, 'A different clinic must be able to use the same role code.');
            $this->noteEditorRole = $id = (int) $role['id'];
            $store->assertRedirectTo(base_url('roles'));
            $read = function (string $url): string {
                $page = $this->withSession()->withHeaders([])->get($url);
                $page->assertOK();
                return $page->response()->getBody();
            };
            $recovery = static function ($response): string {
                $response->assertRedirect();
                self::assertMatchesRegularExpression('/^retry=[0-9a-f]{32}$/D', parse_url($response->getRedirectUrl(), PHP_URL_QUERY));
                return parse_url($response->getRedirectUrl(), PHP_URL_PATH).'?'.parse_url($response->getRedirectUrl(), PHP_URL_QUERY);
            };
            foreach (['name'=>'roleNameTaken', 'slug'=>'roleIdentifierTaken'] as $field=>$message) {
                $duplicated = [$field=>$data[$field]] + ['name'=>'Other desk', 'slug'=>'other-desk'] + $data;
                $url = $recovery($this->postWithCsrf('/roles/store', $duplicated));
                self::assertStringContainsString(lang('UserRole.'.$message, [], 'ar'), $read($url));
            }
            $reserved = $recovery($this->postWithCsrf('/roles/store', ['name'=>'Other desk', 'slug'=>'Super_Admin'] + $data));
            self::assertStringContainsString(lang('UserRole.roleIdentifierTaken', [], 'ar'), $read($reserved));

            $editor = "/roles/$id/edit";
            $save = "/roles/$id/update";
            $original = $this->renderedRoleRevision($read($editor));
            $stale = ['record_revision'=>$original,'description'=>'Stale note'] + $data;
            $retry = $recovery($this->postWithCsrf($save, ['slug'=>$this->prefix]+$stale));
            $winner = ['record_revision'=>$this->renderedRoleRevision($read($editor)), 'permissions'=>[(string) $ids[0]]] + $data;
            $this->postWithCsrf($save, $winner)->assertRedirectTo(base_url('roles'));
            $review = $read($retry);
            $current = $this->renderedRoleRevision($review);
            self::assertNotSame($original, $current);
            foreach ([$review, $read($recovery($this->postWithCsrf($save, $stale))),
                $read($recovery($this->postWithCsrf($save, $data)))] as $html) {
                self::assertStringNotContainsString('Stale note', $html);
                self::assertStringContainsString(lang('UserRole.roleReviewChanges', [], 'ar'), $html);
                self::assertSame($current, $this->renderedRoleRevision($html));
                self::assertDoesNotMatchRegularExpression('/name="permissions\[\]" value="'.$ids[1].'"[^>]* checked/', $html);
                self::assertSame(1, preg_match_all('/name="permissions\[\]"[^>]* checked/', $html));
            }
            $this->deleteReviewed("/roles/$id", $original)->assertStatus(409);
            $this->postWithCsrf($save, ['record_revision'=>$current,'description'=>'Reviewed','permissions'=>[]]+$data)
                ->assertRedirectTo(base_url('roles'));
            self::assertSame('Reviewed', $this->db->table('roles')->where('id', $id)->get()->getRow('description'));
            self::assertSame([$ids[0]], array_map('intval', array_column($this->db->table('role_permissions')
                ->where(['role_id'=>$id, 'granted'=>1])->get()->getResultArray(), 'permission_id')));
            self::assertSame(0, $this->db->table('role_permissions')->where('role_id', $otherId)->countAllResults());
        } finally {
            $this->db->table('roles')->where(['id'=>$otherId,'clinic_id'=>$this->otherClinic])->delete();
        }
    }

    public function testRoleReaderAndEditReturnRespectSeparateViewAndActionPermissions(): void
    {
        foreach (['roles','create','edit'] as $action) $this->grantPermission('users', $action);
        $this->revokePermission('users', 'view');
        $this->login();
        $render = function (string $path): string {
            $page = $this->withSession(session()->get())->withHeaders([])->get($path);
            $page->assertOK();
            return html_entity_decode($page->response()->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        };
        $edit = '/roles/'.$this->role.'/edit';
        self::assertStringNotContainsString('href="'.base_url('roles').'"', $render('/profile'));
        foreach (['/roles/create', $edit] as $path) {
            $content = $render($path.'?return_to=roles');
            self::assertStringContainsString('name="return_to" value="profile"', $content);
            self::assertStringContainsString('href="'.base_url('profile').'"', $content);
        }

        $this->grantPermission('users', 'view');
        $this->login('ar');
        $target = 'roles?search='.rawurlencode('طبيب أسنان').'&status=active&page=2&record='.$this->role;
        self::assertStringContainsString('name="return_to" value="'.$target.'"', $render($edit.'?return_to='.rawurlencode($target)));
        self::assertStringContainsString('name="return_to" value="roles"', $render($edit.'?return_to=controlplane%2Froles'));

        $grants = $render('/roles/'.$this->role);
        self::assertStringContainsString(lang('UserRole.roleSavedGrants', [], 'ar'), $grants);
        self::assertStringContainsString(lang('UserRole.permissionModule.patients', [], 'ar'), $grants);
        self::assertStringNotContainsString('name="permissions[]"', $grants);
        $doctor = (int) $this->db->table('roles')->where('slug', 'doctor')->where('clinic_id', null)->get()->getRow('id');
        self::assertGreaterThan(0, $doctor);
        $protected = $render('/roles/'.$doctor);
        self::assertStringContainsString(lang('UserRole.roleSavedGrants', [], 'ar'), $protected);
        self::assertStringNotContainsString('/roles/'.$doctor.'/edit', $protected);
    }

    public function testPatientWorkspaceUsesCurrentClinicPlanAndRosterAndCountsEveryTreatment(): void
    {
        $db = $this->db;
        $guard = new \App\Services\PlanGuard($db);
        $plan = $db->table('plans')->where('id', $this->plan);
        self::assertTrue($plan->update(['features_json'=>'{"attachments":{"enabled":true},"contracts":{"enabled":false}}',
            'limits_json'=>'{"storage_gb":4,"attachments_max_file_mb":-1}']));
        self::assertSame(['attachments'=>true,'contracts'=>false,'storage_gb'=>4,'attachments_max_file_mb'=>-1],
            $guard->patientDocumentOptions($this->clinic));
        self::assertTrue($db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"attachments":{"enabled":"false"},"contracts":{"enabled":true}}','limits_json'=>'{}']));
        self::assertSame(['attachments'=>false,'contracts'=>true,'storage_gb'=>0,'attachments_max_file_mb'=>5],
            $guard->patientDocumentOptions($this->clinic));

        self::assertTrue($db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"attachments":{"enabled":1},"contracts":{"enabled":1}}','limits_json'=>'{}']));
        self::assertSame(['attachments'=>true,'contracts'=>true,'storage_gb'=>0,'attachments_max_file_mb'=>5],
            $guard->patientDocumentOptions($this->clinic));
        foreach (['false','42','"invalid"'] as $scalar) {
            self::assertTrue($db->table('plans')->where('id', $this->plan)->update(['limits_json'=>$scalar]));
            self::assertFalse($guard->patientDocumentOptions($this->clinic)['attachments']);
            try {
                $guard->getLimitValue($this->clinic, 'attachments_max_file_mb', 5);
                self::fail('Malformed limits cannot grant the default file allowance');
            } catch (\UnexpectedValueException $error) {
                self::assertSame('Invalid plan limits.', $error->getMessage());
            }
        }
        self::assertTrue($db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{}']));

        $roster = new \App\Services\ProviderDirectoryService($db);
        $staff = new \App\Models\ClinicUserModel($db);
        $provider = $this->providers[0];
        $db->table('users')->where('id',$provider)->update(['active'=>0]);
        $doctors = $roster->listForClinic($this->clinic);
        self::assertContains($provider, array_column($doctors, 'user_id'));
        $ids = fn($directory) => array_map('intval',array_column($directory,'id'));
        $payees = $ids($staff->getActiveUserDirectoryByClinic($this->clinic, $doctors));
        self::assertSame($payees, $ids($staff->getActiveUserDirectoryByClinic($this->clinic)));
        self::assertContains($provider, $payees);
        self::assertContains($this->actor, $payees);
        self::assertNotContains($provider, $ids($staff->getActiveUserDirectoryByClinic($this->clinic, [])));
        $db->table('clinic_users')->where(['clinic_id'=>$this->clinic, 'user_id'=>$provider])->update(['status'=>'inactive']);
        self::assertNotContains($provider, $ids($staff->getActiveUserDirectoryByClinic($this->clinic, $doctors)));
        self::assertNull($roster->findBookable($this->clinic, $provider));

        $history = new \App\Services\PatientWorkspaceHistoryService($db, false);
        $summary = fn() => $history->summary($this->clinic, $this->patient, '2026-12-19', null, false);
        self::assertSame(0, $summary()['active_treatments']);
        foreach (['completed','active','cancelled','active'] as $i=>$status) {
            self::assertTrue($db->table('treatments')->insert([
                'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'treatment_id'=>$this->prefix.$i,
                'treatment_name'=>'Sample','treatment_type'=>'endodontic','status'=>$status,
                'cost'=>'15.00','created_by'=>$this->actor,'start_date'=>'2026-12-18',
            ]));
        }
        $result = $summary();
        $page = $history->keys($this->clinic, $this->patient, 100);
        self::assertNull($page['next']);
        $all = $history->workspaceRows($this->clinic, $this->patient, ['timeline'=>$page])['timeline'];
        self::assertSame($result, $history->summary($this->clinic, $this->patient, '2026-12-19', null, false, $all));
        self::assertSame(4, $result['counts']['treatments']);
        self::assertSame(2, $result['active_treatments']);
        self::assertSame([], $result['latest']);
        self::assertNotEmpty($roster->listForClinic($this->clinic));
        $db->table('clinics')->where('id', $this->clinic)->update(['status'=>'suspended']);
        self::assertSame([], $roster->listForClinic($this->clinic));
        self::assertNull($roster->findBookable($this->clinic, $this->providers[1]));
    }

    public function testKioskMasksCollidingNamesOnOppositePages(): void
    {
        $number = '00001234099';
        $patients = [];
        for ($i = 0; $i <= \App\Models\PatientModel::KIOSK_MATCH_LIMIT; $i++) {
            $patients[] = [
                'clinic_id'=>$this->clinic, 'patient_id'=>sprintf('K%010d%02d', $this->clinic, $i), 'phone'=>$number,
                'first_name'=>match ($i) {0=>'نور الدين', 20=>'نُورالدين', default=>'Test '.$i},
                'last_name'=>$i === 20 ? 'سليم' : 'سالم', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor,
            ];
        }
        self::assertSame(21, $this->db->table('patients')->insertBatch($patients));
        $model = new \App\Models\PatientModel($this->db);
        $kiosk = (new \ReflectionClass(\App\Controllers\Kiosk::class))->newInstanceWithoutConstructor();
        $mask = new \ReflectionMethod($kiosk, 'distinctChoices');
        $first = $model->kioskPhoneMatches($this->clinic, $number);
        self::assertCount(21, $first);
        array_pop($first);
        $last = $model->kioskPhoneMatches($this->clinic, $number, (int) end($first)['id']);
        self::assertCount(1, $last);
        $choices = $mask->invoke($kiosk, $first, $model->kioskOtherLabels($this->clinic, $number, $first));
        self::assertCount(19, $choices);
        self::assertNotContains((int) $first[0]['id'], array_column($choices, 'id'));
        self::assertSame([], $mask->invoke($kiosk, $last, $model->kioskOtherLabels($this->clinic, $number, $last)));
    }

    public function testSyntheticMessagingPermissionTracksDestinationAndWithdrawal(): void
    {
        $this->grantPermission('patients', 'edit');
        $this->login('ar');
        $db = $this->db;
        $where = ['clinic_id'=>$this->clinic, 'patient_id'=>$this->patient];
        $path = '/patient/'.$this->patient;
        $form = function () use ($path) {
            $response = $this->withSession(session()->get())->withHeaders([])->get($path);
            $response->assertOK();
            $html = (string)$response->response()->getBody();
            $fields = [];
            foreach (['record_revision','permission_revision','rendered_context'] as $name) {
                self::assertSame(1, preg_match('/whatsapp-permission"[^>]*>.*?name="'.$name.'" value="([a-f0-9]{64})"/s', $html, $matches), $name);
                $fields[$name] = $matches[1];
            }
            return $fields;
        };
        $post = function ($data) use ($path) {
            $this->postWithCsrf($path.'/whatsapp-permission', $data)->assertStatus(302);
        };
        $state = function () use ($where, $db) {
            return (new \App\Services\PatientMessagingPermission($db))->review($this->clinic, $this->patient,
                $db->table('patient_whatsapp')->where($where)->get()->getRowArray());
        };
        try {
            self::assertTrue($db->table('patient_whatsapp')->insert($where + [
                'wa_number'=>'+1110000000', 'verified_at'=>'2026-10-02 09:45:00', 'resolution_status'=>'verified',
            ]));
            $grant = ['action'=>'grant', 'purposes'=>['appointment_reminder'], 'language'=>'ar','method'=>'written','self'=>'1'];
            $first = $form();
            $post($first + ['self'=>'0'] + $grant);
            self::assertSame([], $state()['granted']);
            $post($first + $grant);
            self::assertSame($grant['purposes'], $state()['granted']);
            self::assertTrue($db->table('patients')->insert([
                'clinic_id'=>$this->clinic, 'patient_id'=>$this->prefix.'WA', 'first_name'=>'Synthetic',
                'last_name'=>'Family', 'phone'=>'1110000000', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor,
            ]));
            $relative = ['clinic_id'=>$this->clinic, 'patient_id'=>(int)$db->insertID()];
            try {
                self::assertTrue($db->table('patient_whatsapp')->insert($relative + ['wa_number'=>'+(111) 000-0000']));
                self::assertSame([], $state()['granted']);
                self::assertTrue($db->table('patient_whatsapp')->where($relative)->update(['wa_number'=>'+١١١ ٠٠٠-٠٠٠٠']));
                self::assertSame([], $state()['granted']);
            } finally {
                $db->table('patient_whatsapp')->where($relative)->delete();
            }
            $post($first + ['action'=>'withdraw']);
            self::assertFalse($state()['blocked']);
            $old = $form();
            $db->table('patient_whatsapp')->where($where)->update(['wa_number'=>'+1110000001']);
            self::assertSame([], $state()['granted']);
            $post($old + $grant);
            self::assertSame([], $state()['granted']);
            $post($form() + $grant);
            $now = new \DateTimeImmutable('2026-12-28T09:00:00Z');
            $clinic = $this->clinic;
            $actor = $this->actor;
            $sim = new \App\Services\PatientWhatsAppSimulation([$clinic=>[
                'name'=>'Demo', 'manager'=>$actor, 'sender'=>'0000001111', 'account'=>'demo',
                'reception'=>1, 'verified'=>true, 'subscribed'=>true, 'timezone'=>'UTC',
                'start'=>'08:00', 'end'=>'17:00', 'time_format'=>'24',
            ]], 1, new \App\Services\PatientMessagingPermission($db));
            $sim->platform(1, false);
            $sim->connect($clinic, $actor, $sim->begin($clinic, $actor, $now), $now);
            $sim->preferences($clinic, $actor, $grant['purposes'], 60);
            $visit = ['id'=>1,'clinic_id'=>$clinic,'patient_id'=>$this->patient,'appointment_date'=>'2026-12-28',
                'appointment_time'=>'10:00:00','schedule_revision'=>1,'status'=>'scheduled'];
            $contact = ['id'=>$this->patient,'clinic_id'=>$clinic,'number'=>'+1110000001','relationship'=>'self',
                'authority_verified'=>true,'verified'=>true,'revision'=>1,'exclusive'=>true,'disputed'=>false];
            $checks = ['entitled'=>true,'plan_capacity'=>true,'call_capacity'=>true,'staffed'=>true,
                'sender_valid'=>true,'templates'=>['demo'=>['appointment_reminder'=>['ar'=>[
                    'approved'=>true,'version'=>1,'name'=>'reminder_ar','checked'=>$now,'expires'=>$now->modify('+1 day'),
                ]]]]];
            $job = $sim->queue($clinic,$visit,$contact,'appointment_reminder',$now,$checks);
            $shared = clone $sim;
            self::assertSame('accepted', $shared->dispatch($clinic,$job,$visit,$contact,$now,$checks,
                static fn()=>['notification_status'=>'sent','provider_message_id'=>'local-1']));
            $nextVisit = ['id'=>$visit['id']+1] + $visit;
            $nextJob = $shared->queue($clinic,$nextVisit,$contact,'appointment_reminder',$now,$checks);
            try {
                self::assertTrue($db->table('patient_whatsapp')->insert($relative + ['wa_number'=>'+١١١ ٠٠٠-٠٠٠١']));
                self::assertSame('ambiguous',$shared->inbound('0000001111','reply',$contact['number'],'change',$now)['status']);
            } finally {
                $db->table('patient_whatsapp')->where($relative)->delete();
            }
            self::assertSame('REPLY_REVIEW',$shared->dispatch($clinic,$nextJob,$nextVisit,$contact,$now,$checks,
                static fn()=>self::fail('Held delivery reached transport')));
            $db->table('patient_whatsapp')->where($where)->update(['wa_number'=>'+١١١ ٠٠٠-٠٠٠١']);
            $fresh = $form();
            $post($fresh + ['action'=>'withdraw']);
            self::assertTrue($state()['blocked']);
            $attempts = 0;
            self::assertSame('WITHDRAWN', $sim->dispatch($clinic,$job,$visit,$contact,$now,$checks,
                static function () use (&$attempts) { ++$attempts; }));
            self::assertSame(0, $attempts);
            $post($fresh + $grant);
            self::assertSame([], $state()['granted']);
            $db->table('patient_whatsapp')->where($where)->update(['wa_number'=>'+1110000002']);
            $blocks = new \App\Models\WhatsAppOptoutModel($db);
            self::assertTrue($blocks->blocksRecipient($clinic, $relative['patient_id'], ['wa_number'=>'1110000001']));
            self::assertTrue($blocks->blocksRecipient($clinic, $relative['patient_id'], ['wa_number'=>'+1110000001']));
            self::assertFalse($blocks->blocksRecipient($clinic, $relative['patient_id'], ['wa_number'=>'+1110000002']));
            self::assertSame(1, $db->table('whatsapp_optouts')->where($where + ['wa_number'=>'+1110000001'])->countAllResults());
            self::assertSame(3, $db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
                'entity_id'=>$this->patient, 'action'=>'wa_permission_demo'])->countAllResults());
        } finally {
            $db->table('whatsapp_optouts')->where($where)->delete();
            $db->table('patient_whatsapp')->where($where)->delete();
        }
    }

    public function testPatientWhatsAppChangeKeepsWithdrawalsAndRejectsStaleContact(): void
    {
        $db = $this->db;
        $clinic = $this->clinic;
        $id = $this->patient;
        $where = ['clinic_id'=>$clinic, 'patient_id'=>$id];
        $path = "/patient/$id";
        $read = static fn() => $db->table('patient_whatsapp')->where($where)->get()->getRowArray();
        $withdrawals = static fn() => $db->table('whatsapp_optouts')->where('clinic_id', $clinic)
            ->orderBy('id')->get()->getResultArray();
        $workspace = function () use ($path): string {
            $page = $this->withSession(session()->get())->withHeaders([])->get($path);
            $page->assertOK();
            return (string) $page->response()->getBody();
        };
        $revision = static function () use ($workspace): string {
            $html = $workspace();
            self::assertStringNotContainsString('PROVIDER_PRIVATE', $html);
            self::assertSame(1, preg_match('/<dialog id="patient-whatsapp"[^>]*>.*?name="record_revision" value="([a-f0-9]{64})"/s', $html, $match));
            return $match[1];
        };
        $post = function (string $number, string $stamp, int $status = 200, bool $plural = false) use ($id): array {
            $result = $this->postWithCsrf(($plural ? '/patients/' : '/patient/').$id.'/whatsapp-identity',
                ['wa_number'=>$number, 'record_revision'=>$stamp],
                ['X-Requested-With'=>'XMLHttpRequest', 'Accept'=>'application/json']);
            $result->assertStatus($status);
            $body = (string) $result->response()->getBody();
            self::assertStringNotContainsString('PROVIDER_PRIVATE', $body);
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        };

        try {
            self::assertStringNotContainsString('id="patient-whatsapp"', $workspace());
            $this->grantPermission('patients', 'edit');
            $this->login('ar');
            $empty = $revision();
            self::assertFalse($post('123oops45678', $empty)['success']);
            self::assertTrue($post('1110000000', '', 409)['requires_review']);
            self::assertNull($read());
            $first = $post('١١١ (٠٠٠) ٠٠٠٠', $empty);
            self::assertTrue($first['success']);
            self::assertSame('+1110000000', $first['wa_number']);
            self::assertFalse($first['stopped']);
            self::assertSame($revision(), $first['record_revision']);
            self::assertTrue($post('1113333333', $empty, 409)['requires_review']);

            $provider = ['bsuid'=>'PROVIDER_PRIVATE_A', 'parent_bsuid'=>'PROVIDER_PRIVATE_B', 'username'=>'PROVIDER_PRIVATE_C'];
            $verified = ['resolution_status'=>'verified', 'verified_at'=>'2026-10-02 09:45:00'];
            self::assertTrue($db->table('patient_whatsapp')->where($where)->update($provider + $verified + ['wa_number'=>'1110000000']));
            self::assertTrue($db->table('whatsapp_optouts')->insert([
                'clinic_id'=>$clinic, 'patient_id'=>null, 'source'=>'webhook', 'wa_number'=>'1110000000',
            ]));
            $originalStops = $withdrawals();
            self::assertTrue($post('1113333333', $first['record_revision'], 409)['requires_review']);
            $same = $post('+۱۱۱ ۰۰۰ ۰۰۰۰', $revision(), 200, true);
            self::assertTrue($same['stopped']);
            $snapshot = $read();
            foreach ($provider as $key=>$value) {
                self::assertSame($value, $snapshot[$key]);
            }
            $changed = $post('1113333333', $same['record_revision']);
            self::assertFalse($changed['stopped']);
            self::assertSame($originalStops, $withdrawals());
            $current = $read();
            self::assertSame('+1113333333', $current['wa_number']);
            self::assertSame('pending', $current['resolution_status']);
            foreach (['bsuid','parent_bsuid','username','verified_at','last_error_code'] as $column) {
                self::assertNull($current[$column]);
            }

            $model = new \App\Models\PatientWhatsAppModel($db);
            self::assertFalse($model->updateMatchedIdentity($snapshot, $provider + $verified));
            $webhook = new \App\Controllers\Webhooks\WhatsAppWebhook();
            $event = new \ReflectionMethod($webhook, 'upsertPatientIdentityFromWebhookPayload');
            self::assertNull($event->invoke($webhook, $clinic, ['wa_number'=>'1110000000'] + $provider));
            self::assertSame($current, $read());
            self::assertSame($changed['record_revision'], $revision());
            self::assertTrue($db->table('patients')->where(['id'=>$id, 'clinic_id'=>$clinic])->update(['phone'=>'0123456789']));
            self::assertTrue($post('1117777777', $changed['record_revision'], 409)['requires_review']);
            self::assertSame($current, $read());

            self::assertTrue($db->table('patient_whatsapp')->where($where)->update($provider + $verified + ['wa_number'=>null]));
            self::assertTrue($db->table('whatsapp_optouts')->insert($where + ['source'=>'manual','wa_number'=>'1113333333']));
            $stops = $withdrawals();
            $replacement = $post('1117777777', $revision());
            self::assertTrue($replacement['stopped']);
            self::assertSame($stops, $withdrawals());
            self::assertNull($read()['bsuid']);
            self::assertSame('0123456789', $db->table('patients')->where(['id'=>$id, 'clinic_id'=>$clinic])->get()->getRow()->phone);
            // Re-register the same destination. Old and same-second receipts do not prove identity.
            $back = $post('1113333333', $replacement['record_revision']);
            $back = $post('1117777777', $back['record_revision']);
            $reused = $read();
            $receipt = function (string $sent, int $recipient) use ($event, $webhook, $clinic) {
                $matched = null;
                return $event->invokeArgs($webhook, [$clinic, ['wa_number'=>'1117777777','bsuid'=>'NEW_ACCOUNT'],
                    &$matched, $recipient, $sent]);
            };
            self::assertNull($receipt('', $id));
            self::assertNull($receipt('2001-01-01 00:00:00', $id));
            self::assertNull($receipt($reused['updated_at'], $id));
            // A receipt one second later on an unspecified local clock may still predate the edit.
            $stamp = new \DateTimeImmutable($reused['updated_at'], new \DateTimeZone('UTC'));
            foreach (['+1 second', '+26 hours'] as $offset) {
                self::assertNull($receipt($stamp->modify($offset)->format('Y-m-d H:i:s'), $id));
            }
            $later = $stamp->modify('+26 hours 1 second')->format('Y-m-d H:i:s');
            self::assertNull($receipt($later, $id + 1));
            self::assertSame($reused, $read());
            self::assertNotNull($receipt($later, $id));
            self::assertSame('NEW_ACCOUNT', $read()['bsuid']);
            self::assertTrue($post('1119999999', $back['record_revision'], 409)['requires_review']);
            self::assertSame($stops, $withdrawals());
        } finally {
            $db->table('whatsapp_optouts')->where('clinic_id', $clinic)->delete();
            $db->table('patient_whatsapp')->where($where)->delete();
        }
    }

    public function testUploadRecoveryReturnsToSubmittedPatientAndTabOnly(): void
    {
        $this->grantPermission('patients', 'edit');
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"attachments":{"enabled":true}}','limits_json'=>'{"storage_gb":1}',
        ]);
        $this->db->table('patients')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->prefix.'Second', 'first_name'=>'Second',
            'last_name'=>'Example', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor,
        ]);
        $other = (int) $this->db->insertID();
        $this->login('ar');
        $path = "/patient/$this->patient";
        $second = "/patient/$other";
        $this->withSession()->get($second)->assertOK();
        session()->set('_ci_previous_url', base_url(ltrim($second, '/')));
        $notes = 'صورة قديمة & <فحص>';
        $response = $this->postWithCsrf($path.'/attachments/upload', ['category'=>'TMJ CT', 'notes'=>$notes]);
        $response->assertRedirect();
        $destination = (string) $response->response()->getHeaderLine('Location');
        self::assertStringStartsWith(base_url("patient/$this->patient?tab=attachments&file_result="), $destination);
        parse_str(parse_url($destination, PHP_URL_QUERY), $query);
        self::assertSame(['tab','file_result'], array_keys($query));
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $query['file_result']);
        $render = function (string $target) use ($destination): string {
            $page = $this->withSession()->withHeaders([])->get($target.'?'.parse_url($destination, PHP_URL_QUERY));
            $page->assertOK();
            return (string) $page->response()->getBody();
        };
        $wrong = $render($second);
        self::assertStringNotContainsString(esc($notes), $wrong);
        self::assertStringNotContainsString(esc(lang('UI.patientUploadMissing', [], 'ar')), $wrong);
        $right = $render($path);
        self::assertStringContainsString(esc(lang('UI.patientUploadMissing', [], 'ar')), $right);
        self::assertSame(1, substr_count($right, esc($notes)));
        self::assertSame(1, preg_match('/id="record-attachment-category"[^>]*>.*?value="TMJ(?: |&#x20;)CT" selected/s', $right));
        $again = $render($path);
        self::assertStringNotContainsString(esc($notes), $again);
        self::assertStringContainsString(esc(lang('UI.attachmentCheckFiles', [], 'ar')), $again);
        self::assertSame(0, $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->countAllResults());
    }

    public function testPatientCreatePageSearchTriggerRequiresViewPermission(): void
    {
        // 1. Granted both patients.create AND patients.view
        $this->grantPermission('patients', 'create');
        $this->grantPermission('patients', 'view');
        $this->login();

        $response = $this->withSession(session()->get())->get('/patient/create');
        $response->assertOK();
        $html = $response->getBody();

        self::assertStringContainsString('<dialog id="search-dialog"', $html, 'Layout command dialog must be rendered when user has patients.view');
        self::assertStringContainsString('data-dialog="search-dialog"', $html, 'Search trigger button must be rendered when user has patients.view');
        self::assertStringContainsString('name="first_name"', $html);
        self::assertStringContainsString('name="last_name"', $html);

        // 2. Granted patients.create ONLY (patients.view revoked)
        $this->revokePermission('patients', 'view');
        \Config\Services::resetSingle('renderer');
        $this->login();

        $responseNoView = $this->withSession(session()->get())->get('/patient/create');
        $responseNoView->assertOK();
        $htmlNoView = $responseNoView->getBody();

        self::assertStringNotContainsString('<dialog id="search-dialog"', $htmlNoView, 'Layout command dialog must NOT be rendered when user lacks patients.view');
        self::assertStringNotContainsString('data-dialog="search-dialog"', $htmlNoView, 'Search trigger button must NOT be rendered when user lacks patients.view');
        self::assertStringContainsString('name="first_name"', $htmlNoView, 'Form inputs remain accessible for create-only');
        self::assertStringContainsString('name="last_name"', $htmlNoView, 'Form inputs remain accessible for create-only');
    }

    public function testPatientStatisticsUseOneQueryPerClinic(): void
    {
        $model = new \App\Models\PatientModel($this->db);
        foreach ([$this->clinic, $this->otherClinic] as $clinic) {
            $patients = $this->db->table('patients')->where('clinic_id', $clinic);
            $total = (clone $patients)->countAllResults();
            $active = (clone $patients)->where('status', 'active')->countAllResults();
            $monthly = (clone $patients)->where("DATE_FORMAT(created_at, '%Y-%m')", date('Y-m'))->countAllResults();
            $queries = 0;
            $listener = static function () use (&$queries): void { ++$queries; };
            \CodeIgniter\Events\Events::on('DBQuery', $listener);
            try {
                $stats = $model->getPatientStatsByClinic($clinic);
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
            }
            self::assertSame(1, $queries);
            self::assertSame([
                'total_patients' => $total, 'active_patients' => $active,
                'new_patients' => $monthly, 'monthly_patients' => $monthly,
            ], $stats);
        }
    }

    public function testPatientSearchRealModelClinicScopingAndConcealment(): void
    {
        $this->grantPermission('patients', 'view');
        $this->login();

        $token = bin2hex(random_bytes(5));
        $uniqueQuery = 'ScopeCheck_' . $token;

        // Patient in Clinic A (authorized)
        $this->db->table('patients')->insert([
            'clinic_id' => $this->clinic,
            'patient_id' => 'P_A_' . $token,
            'first_name' => $uniqueQuery,
            'last_name' => 'ClinicA_Patient',
            'phone' => '0599000111',
            'gender' => 'female',
            'status' => 'active',
            'created_by' => $this->actor,
        ]);
        $patientAId = (int) $this->db->insertID();

        // Patient in Clinic B (other clinic, should be concealed)
        $this->db->table('patients')->insert([
            'clinic_id' => $this->otherClinic,
            'patient_id' => 'P_B_' . $token,
            'first_name' => $uniqueQuery,
            'last_name' => 'ClinicB_Patient',
            'phone' => '0599000222',
            'gender' => 'male',
            'status' => 'active',
            'created_by' => $this->actor,
        ]);
        $patientBId = (int) $this->db->insertID();

        $response = $this->withSession(session()->get())->get('/api/search/patients?q=' . urlencode($uniqueQuery));
        $response->assertOK();

        $data = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('results', $data);
        self::assertSame(1, $data['total'], 'Search must strictly scope results to active clinic count');

        $resultIds = array_map('intval', array_column($data['results'], 'id'));
        self::assertContains($patientAId, $resultIds, 'Authorized Clinic A patient must be returned');
        self::assertNotContains($patientBId, $resultIds, 'Foreign Clinic B patient must be concealed');
    }

    public function testPatientSearchDeniedViewAndMissingTenantReturn403(): void
    {
        // 1. Denied view permission returns 403 JSON
        $this->revokePermission('patients', 'view');
        \Config\Services::resetSingle('renderer');
        $this->login();

        $responseDenied = $this->withSession(session()->get())->get('/api/search/patients?q=synthetic');
        $responseDenied->assertStatus(403);
        $deniedData = json_decode($responseDenied->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('forbidden', $deniedData['error']['code'] ?? null);

        // 2. Re-grant view permission
        $this->grantPermission('patients', 'view');
        \Config\Services::resetSingle('renderer');

        // Missing tenant context in session (active_clinic_id = 0)
        $missingTenantSession = [
            'user_id' => $this->actor,
            'identity' => $this->email,
            'active_clinic_id' => 0,
            'global_mode' => false,
            'ui_locale' => 'en',
            'is_impersonating' => false,
        ];
        $responseMissing = $this->withSession($missingTenantSession)->get('/api/search/patients?q=synthetic');
        self::assertContains($responseMissing->response()->getStatusCode(), [422, 403]);
        $missingData = json_decode($responseMissing->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertContains($missingData['error']['code'] ?? null, ['tenant_context_missing', 'tenant_context_forbidden']);

        // Invalid tenant context in session (unauthorized clinic ID)
        $invalidTenantSession = [
            'user_id' => $this->actor,
            'identity' => $this->email,
            'active_clinic_id' => 999999,
            'global_mode' => false,
            'ui_locale' => 'en',
            'is_impersonating' => false,
        ];
        $responseInvalid = $this->withSession($invalidTenantSession)->get('/api/search/patients?q=synthetic');
        $responseInvalid->assertStatus(403);
        $invalidData = json_decode($responseInvalid->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('tenant_context_forbidden', $invalidData['error']['code'] ?? null);
    }

    public function testTreatmentCreateAndStoreDeniedWithoutPermission(): void
    {
        $this->revokePermission('treatments', 'create');
        $this->revokePermission('treatments', 'view');
        $this->login();

        // 1. GET /treatment/create is denied by route filter
        $responseGet = $this->withSession(session()->get())->get('/treatment/create');
        $responseGet->assertRedirect();
        $responseGet->assertSessionHas('error', 'You do not have permission to access this resource.');

        // 2. POST /treatment/store with valid CSRF is denied by route filter
        $initialTreatmentsCount = $this->db->table('treatments')->where('clinic_id', $this->clinic)->countAllResults();
        $responsePost = $this->postWithCsrf('/treatment/store', [
            'patient_id' => $this->patient,
            'treatment_type' => 'cleaning',
            'description' => 'Denied unauthorized treatment attempt',
            'start_date' => date('Y-m-d'),
            'estimated_duration' => 30,
        ]);
        $responsePost->assertRedirect();
        $responsePost->assertSessionHas('error', 'You do not have permission to access this resource.');

        $afterCount = $this->db->table('treatments')->where('clinic_id', $this->clinic)->countAllResults();
        self::assertSame($initialTreatmentsCount, $afterCount, 'Zero treatment records must be inserted on denied permission');
    }

    public function testTreatmentCreateResolvesOwnedExaminationAndConcealsForeign(): void
    {
        $this->grantPermission('treatments', 'create');
        $this->grantPermission('treatments', 'view');
        $this->grantPermission('patients', 'view');
        $this->login();

        // Owned examination in Clinic A for synthetic patient
        $this->db->table('examinations')->insert([
            'clinic_id' => $this->clinic,
            'patient_id' => $this->patient,
            'examination_id' => 'EXAM_OWNED_' . bin2hex(random_bytes(4)),
            'examination_date' => date('Y-m-d H:i:s'),
            'examination_type' => 'routine',
            'chief_complaint' => 'Owned clinic examination',
            'status' => 'completed',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $ownedExamId = (int) $this->db->insertID();

        // Foreign examination in Clinic B for other patient
        $this->db->table('patients')->insert([
            'clinic_id' => $this->otherClinic,
            'patient_id' => 'P_OTHER_' . bin2hex(random_bytes(4)),
            'first_name' => 'ForeignClinic',
            'last_name' => 'OtherPatient',
            'gender' => 'other',
            'status' => 'active',
            'created_by' => $this->actor,
        ]);
        $otherPatientId = (int) $this->db->insertID();

        $this->db->table('examinations')->insert([
            'clinic_id' => $this->otherClinic,
            'patient_id' => $otherPatientId,
            'examination_id' => 'EXAM_FOREIGN_' . bin2hex(random_bytes(4)),
            'examination_date' => date('Y-m-d H:i:s'),
            'examination_type' => 'routine',
            'chief_complaint' => 'Foreign clinic examination',
            'status' => 'completed',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $foreignExamId = (int) $this->db->insertID();

        // Foreign examination must be concealed: redirect to /treatment with error
        $responseForeign = $this->withSession(session()->get())->get('/treatment/create?examination_id=' . $foreignExamId);
        $responseForeign->assertRedirectTo(base_url('/treatment'));
        $responseForeign->assertSessionHas('error', 'Examination not found.');

        // Owned examination must resolve canonical patient and preserve examination reference
        $responseOwned = $this->withSession(session()->get())->get('/treatment/create?examination_id=' . $ownedExamId);
        $responseOwned->assertOK();
        $ownedHtml = $responseOwned->getBody();

        // Canonical patient details present in selected patient dropdown
        self::assertStringContainsString('name="patient_id"', $ownedHtml);
        self::assertStringContainsString('Synthetic Patient', $ownedHtml);
        // Examination reference preserved in form input
        self::assertStringContainsString('name="examination_id"', $ownedHtml);
        self::assertStringContainsString('value="' . $ownedExamId . '"', $ownedHtml);
    }

    private function enableIsolatedExamPrint(): bool
    {
        if (getenv('PERF_WORKLOAD') !== 'administrator') {
            return false;
        }
        self::assertSame(getenv('DENTA_LIVE') . '/runtime/', WRITEPATH);
        self::assertTrue($this->db->table('plans')->where('id', $this->plan)->update([
            'features_json' => '{"exports":{"enabled":true}}', 'limits_json' => '{"storage_gb":1,"exports":4}',
        ]));
        return true;
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    public function testUnrelatedExamEditPreservesEarlierNarrative(string $locale): void
    {
        $this->grantPermission('examinations', 'edit');
        $this->grantPermission('examinations', 'view');
        $this->login($locale);
        $original = "  Earlier history\r\nنص سابق  ";
        $fields = [
            'patient_id' => $this->patient, 'examination_date' => date('Y-m-d'),
            'examination_type' => 'initial', 'status' => 'completed',
        ];
        $optional = array_fill_keys(['history_of_present_illness', 'dental_history', 'clinical_findings',
            'diagnosis', 'prognosis', 'recommendations', 'examination_notes'], 'Preserved synthetic text');
        self::assertTrue($this->db->table('examinations')->insert($fields + $optional + [
            'clinic_id' => $this->clinic, 'examination_id' => 'HIST_' . bin2hex(random_bytes(4)),
            'chief_complaint' => 'Earlier synthetic complaint', 'medical_history' => $original, 'created_by' => $this->actor,
            'health_update_pregnancy' => 1, 'health_update_details' => 'Earlier detail',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]));
        $id = (int) $this->db->insertID();
        $change = 'Updated synthetic complaint';
        $this->postWithCsrf("/examination/$id/update", $this->reviewedForm("examination/$id") + $fields + [
            'chief_complaint' => $change, 'medical_history' => 'Do not replace earlier text',
        ])->assertRedirect();
        $row = $this->db->table('examinations')->where(['clinic_id' => $this->clinic, 'id' => $id])->get()->getRowArray();
        self::assertSame($change, $row['chief_complaint']);
        self::assertSame($original, $row['medical_history']);
        foreach ($optional as $field => $text) {
            self::assertSame($text, $row[$field], $field);
        }
        self::assertSame(1, (int) $row['health_update_pregnancy']);
        self::assertSame('Earlier detail', $row['health_update_details']);

        // An unlinked note with health evidence must not offer a destructive
        // clear/reselect cycle, or accept reassignment from a stale form.
        $page = $this->withSession(session()->get())->get("/examination/$id/edit");
        $page->assertOK();
        $html = (string) $page->response()->getBody();
        self::assertStringNotContainsString('id="patientSelect"', $html);
        self::assertStringContainsString('name="patient_id" value="' . $this->patient . '"', $html);
        self::assertStringContainsString('Earlier detail', $html);
        self::assertTrue($this->db->table('patients')->insert([
            'clinic_id' => $this->clinic, 'patient_id' => 'P_' . bin2hex(random_bytes(5)),
            'first_name' => 'Other', 'last_name' => 'Patient', 'gender' => 'female',
            'status' => 'active', 'created_by' => $this->actor,
        ]));
        $other = (int) $this->db->insertID();
        $this->postWithCsrf("/examination/$id/update", $this->reviewedForm("examination/$id") + [
            'original_patient_id' => (string) $this->patient, 'patient_id' => $other,
            'chief_complaint' => 'Mismatched synthetic complaint',
            'health_update_pregnancy' => '0', 'health_update_details' => '',
        ] + $fields)->assertRedirect();
        self::assertSame($row, $this->db->table('examinations')
            ->where(['clinic_id' => $this->clinic, 'id' => $id])->get()->getRowArray());
        // Verify the locked row also protects against changes after the controller read.
        try {
            (new \App\Services\ExaminationNoteGovernanceService($this->db))->updateUnsignedWithLock(
                $this->clinic, $id, $other, \App\Services\ExaminationNoteGovernanceService::revision($row), static fn() => throw new \LogicException('Unexpected reassignment')
            );
            self::fail('Expected the locked examination to refuse reassignment');
        } catch (\DomainException $error) {
            self::assertSame(lang('Examination.history_patient_locked'), $error->getMessage());
            self::assertSame(0, $this->db->transDepth);
        }

        // A second tab can be the last visited URL. It never owns the first tab's draft.
        self::assertTrue($this->db->table('examinations')->insert([
            'patient_id' => $other, 'clinic_id' => $this->clinic, 'examination_id' => 'TAB_' . bin2hex(random_bytes(4)),
            'chief_complaint' => 'Second tab complaint', 'health_update_details' => 'Second tab details',
            'health_update_medication_changes' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ] + $fields));
        $second = (int) $this->db->insertID();
        $beforeSwitch = $this->reviewedForm("examination/$id");
        $this->withSession(session()->get())->get("/examination/$second/edit")->assertOK();
        $invalid = $fields + ['chief_complaint' => 'Short', 'health_update_details' => 'Private draft A',
            'health_update_allergies_reactions' => '1'];
        $return = "patient/{$this->patient}?tab=examinations";
        $rejected = $this->postWithCsrf("/examination/$id/update", $beforeSwitch + $invalid + ['return_to' => $return]);
        $rejected->assertRedirect();
        $location = $rejected->getRedirectUrl();
        self::assertSame("/examination/$id/edit", parse_url($location, PHP_URL_PATH));
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame($return, $query['return_to']);
        $retryUrl = "/examination/$id/edit?" . http_build_query($query);
        $otherTab = $this->withSession()->get("/examination/$second/edit");
        $otherTab->assertOK();
        self::assertStringNotContainsString('Private draft A', $otherTab->getBody());
        self::assertStringContainsString('Second tab details', $otherTab->getBody());
        $originalTab = $this->withSession()->get($retryUrl);
        $originalTab->assertOK();
        self::assertStringContainsString('Private draft A', $originalTab->getBody());
        self::assertStringContainsString($return, html_entity_decode($originalTab->getBody()));
        self::assertStringNotContainsString('Second tab details', $originalTab->getBody());
        try {
            $this->withSession()->get($retryUrl);
            self::fail('A consumed examination retry was accepted');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
        }
        self::assertSame($row, $this->db->table('examinations')
            ->where(['clinic_id' => $this->clinic, 'id' => $id])->get()->getRowArray());

        // The browser submits pregnancy explicitly only when the question is visible.
        $this->db->table('patients')->where(['clinic_id' => $this->clinic, 'id' => $this->patient])->update(['gender' => 'female']);
        $canArchive = $this->enableIsolatedExamPrint();
        $detail = 'New synthetic detail تفصيل جديد';
        $strings = require APPPATH . "Language/$locale/Examination.php";
        $readNote = fn() => $this->db->table('examinations')->where(['id' => $id, 'clinic_id' => $this->clinic])->get()->getRowArray();
        $verifyViews = function (int $on, ?string $addendum = null) use ($locale, $original, $detail, $strings, $id, $canArchive): void {
            $check = static function ($result) use ($locale, $original, $detail, $on, $strings, $addendum): string {
                $result->assertOK();
                $html = $result->getBody();
                self::assertStringContainsString('lang="' . $locale . '"', $html);
                self::assertStringContainsString('dir="' . ($locale === 'ar' ? 'rtl' : 'ltr') . '"', $html);
                $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                self::assertTrue(str_contains($text, $strings['earlier_medical_history']));
                self::assertTrue(str_contains($text, $original), 'Original narrative missing');
                self::assertStringNotContainsString('LIVE DRIFT', $text);
                self::assertFalse(str_contains($text, 'Earlier detail'));
                self::assertSame((bool) $on, str_contains($text, $detail));
                if ($addendum !== null) {
                    self::assertStringContainsString($addendum, $text);
                }
                return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            };
            $html = $check($this->withSession(session()->get())->get("/examination/$id"));
            if ($addendum !== null) {
                self::assertStringContainsString('<dt>' . $strings['creator_id'] . '</dt><dd><bdi>' . $this->actor . '</bdi></dd>', $html);
            }
            self::assertSame((bool) $on, str_contains($html, 'class="clinical-persisted-alert">' . $strings['health_medication_changes'] . '</p>'));
            self::assertFalse(str_contains($html, 'class="clinical-persisted-alert">' . $strings['health_pregnancy'] . '</p>'));
            if ($canArchive) {
                $print = $check($this->postWithCsrf("/examination/$id/print", ['print_request' => bin2hex(random_bytes(16))]));
                foreach (['pregnancy' => false, 'medication_changes' => $on] as $question => $yes) {
                    // A hidden fallback also posts zero when nobody answered the question.
                    $prefix = '<dt>' . $strings['health_q_' . $question] . '</dt><dd><bdi>';
                    $answer = $strings[$yes ? 'yes' : 'health_unchecked'];
                    self::assertTrue(str_contains($print, $prefix . $answer . '</bdi>'), $question);
                    self::assertFalse(str_contains($print, $prefix . $strings['no'] . '</bdi>'), $question);
                }
            }
        };
        foreach ([1, 0] as $on) {
            $this->postWithCsrf("/examination/$id/update", $this->reviewedForm("examination/$id") + $fields + [
                'chief_complaint' => $change, 'health_update_pregnancy' => '0',
                'health_update_medication_changes' => (string) $on, 'health_update_details' => $on ? $detail : '',
            ])->assertRedirect();
            $saved = $readNote();
            self::assertSame($original, $saved['medical_history']);
            self::assertSame(0, (int) $saved['health_update_pregnancy']);
            self::assertSame($on, (int) $saved['health_update_medication_changes']);
            self::assertSame($on ? $detail : null, $saved['health_update_details']);
            $verifyViews($on);
        }
        // The retained text alone must keep this examination bound to its patient.
        $this->postWithCsrf("/examination/$id/update", $this->reviewedForm("examination/$id") + [
            'original_patient_id' => (string) $this->patient, 'patient_id' => $other, 'chief_complaint' => $change,
        ] + $fields)->assertRedirect();
        self::assertSame($saved, $readNote());

        $this->postWithCsrf("/examination/$id/clinical-note/sign", $this->reviewedForm("examination/$id", "clinical-note/sign") + ['attest' => '1'])->assertRedirect();
        $signature = $this->db->table('examination_note_signatures')
            ->where(['clinic_id' => $this->clinic, 'examination_id' => $id])->get()->getRowArray();
        self::assertNotEmpty($signature);
        $snapshot = json_decode($signature['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($original, $snapshot['medical_history']);
        self::assertSame(0, (int) $snapshot['health_update_pregnancy']);
        $verifyViews(0);
        self::assertSame($saved, $readNote());

        $this->postWithCsrf("/examination/$second/clinical-note/sign", $this->reviewedForm("examination/$second", "clinical-note/sign") + ['attest' => '1'])->assertRedirect();
        $this->withSession()->get("/examination/$second")->assertOK();
        $privateReason = 'Private amendment for first examination';
        $privateBody = 'Second tab <text> نص خاص';
        $reject = function (string $reason, string $body) use ($id): string {
            $failed = $this->postWithCsrf("/examination/$id/clinical-note/addendum", compact('reason', 'body'));
            $failed->assertRedirect();
            $url = $failed->getRedirectUrl();
            self::assertSame("/examination/$id", parse_url($url, PHP_URL_PATH));
            self::assertSame($reason === '' ? 'note_addendum_reason' : 'note_addendum_body', parse_url($url, PHP_URL_FRAGMENT));
            $query = parse_url($url, PHP_URL_QUERY);
            self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', $query);
            return $query;
        };
        $retry = $reject($privateReason, 'ab');
        $secondRetry = $reject('', $privateBody);
        self::assertNotSame($retry, $secondRetry);
        service('superglobals')->setGlobalArray('post', []);
        $otherTab = $this->withSession()->get("/examination/$second?$retry");
        $otherTab->assertOK();
        self::assertStringNotContainsString($privateReason, $otherTab->getBody());
        $restore = function (string $query, string $language, string $reason, string $body) use ($id): string {
            $page = $this->withSession()->withHeaders([])->get("/examination/$id?$query");
            $page->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            $dom = new \DOMXPath($doc);
            self::assertSame($language, $dom->evaluate('string(/html/@lang)'));
            self::assertSame($reason, $dom->evaluate('string(//input[@id="note_addendum_reason"]/@value)'));
            self::assertSame($body, $dom->evaluate('string(//textarea[@id="note_addendum_body"])'));
            self::assertSame(1, $dom->query('//form[@id="note-addendum" and @data-unsaved-form and @data-recovered]')->length);
            $invalid = $dom->query('//*[@autofocus and @aria-invalid="true" and @aria-describedby="addendum-feedback"]');
            self::assertSame(1, $invalid->length);
            self::assertSame($reason === '' ? 'reason' : 'body', $invalid->item(0)->getAttribute('name'));
            self::assertSame(lang('Examination.addendum_not_confirmed', [], $language),
                $dom->evaluate('string(//form[@id="note-addendum"]//*[@role="alert"])'));
            self::assertSame(1, $dom->query('//dialog[@id="form-discard-dialog"]')->length);
            self::assertSame(1, $dom->query('//script[contains(@src,"studio-forms.js")]')->length);
            return $dom->evaluate('string(//a[@data-retry-language]/@href)');
        };
        $switch = $restore($retry, $locale, $privateReason, 'ab');
        self::assertStringNotContainsString($privateReason, $this->withSession()->get("/examination/$id?$retry")->getBody());
        $otherLocale = $locale === 'en' ? 'ar' : 'en';
        self::assertSame("/language/switch/$otherLocale", parse_url($switch, PHP_URL_PATH));
        $redirect = $this->withSession()->get("/language/switch/$otherLocale?" . parse_url($switch, PHP_URL_QUERY));
        $redirect->assertRedirect();
        self::assertSame("/examination/$id", parse_url($redirect->getRedirectUrl(), PHP_URL_PATH));
        $rotated = parse_url($redirect->getRedirectUrl(), PHP_URL_QUERY);
        self::assertNotSame($retry, $rotated);
        $restore($rotated, $otherLocale, $privateReason, 'ab');
        $addendum = 'Separate synthetic addendum ملحق مستقل';
        $this->postWithCsrf("/examination/$id/clinical-note/addendum", [
            'reason' => 'Synthetic verification', 'body' => $addendum,
        ])->assertRedirect();
        // A successful append in one tab must leave the other tab's rejected text intact.
        $restore($secondRetry, $otherLocale, '', $privateBody);
        $this->login($locale);
        $key = ['clinic_id' => $this->clinic, 'examination_id' => $id];
        $entries = $this->db->table('examination_note_addenda')->where($key)->get()->getResultArray();
        self::assertCount(1, $entries);
        self::assertSame($signature['content_hash'], $entries[0]['previous_hash']);
        self::assertSame($addendum, $entries[0]['body']);
        self::assertSame($this->actor, (int) $entries[0]['added_by_user_id']);
        self::assertSame($saved, $readNote());
        // Synthetic drift must not displace signed values on either surface.
        self::assertTrue($this->db->table('examinations')->where(['clinic_id' => $this->clinic, 'id' => $id])
            ->update(['medical_history' => 'LIVE DRIFT', 'created_by' => null]));
        $drift = $readNote();
        self::assertSame('LIVE DRIFT', $drift['medical_history']);
        $verifyViews(0, $addendum);
        self::assertSame($signature, $this->db->table('examination_note_signatures')->where($key)->get()->getRowArray());
        self::assertSame($drift, $readNote());

        // An unlinked note with no health history still permits changing the patient.
        $this->grantPermission('patients', 'view');
        self::assertTrue($this->db->table('examinations')->insert($fields + [
            'clinic_id' => $this->clinic, 'examination_id' => 'EMPTY_' . bin2hex(random_bytes(4)),
            'chief_complaint' => 'Unlinked synthetic complaint',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]));
        $unlinked = (int) $this->db->insertID();
        $changed = ['original_patient_id' => (string) $this->patient, 'patient_id' => $other, 'chief_complaint' => 'New short'] + $fields;
        $failure = $this->postWithCsrf("/examination/$unlinked/update", $this->reviewedForm("examination/$unlinked") + $changed);
        $failure->assertRedirect();
        $form = $this->withSession()->get("/examination/$unlinked/edit?" . parse_url($failure->getRedirectUrl(), PHP_URL_QUERY));
        $form->assertOK();
        self::assertStringContainsString('Other Patient', $form->getBody());
        self::assertStringContainsString('New short', $form->getBody());
        self::assertStringContainsString('href="#chief_complaint"', $form->getBody());
        self::assertStringNotContainsString('Second tab details', $form->getBody());
        self::assertSame($this->patient, (int) $this->db->table('examinations')->where('id', $unlinked)->get()->getRow('patient_id'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    public function testProfileAndFullEditProtectClinicalEvidence(string $locale): void
    {
        $this->grantPermission('patients', 'edit');
        $row = fn() => $this->db->table('patients')->where('id', $this->patient)->get()->getRowArray();
        $data = ['first_name'=>'Synthetic','last_name'=>'Patient','phone'=>'0591234567',
            'gender'=>'male','date_of_birth'=>'1990-01-01'];
        $legacy = ['medical_history'=>"  old\r\nتاريخ  ", 'allergies'=>" latex\n "];
        $this->db->table('patients')->where('id', $this->patient)->update($legacy);
        $this->login($locale);
        $profile = $this->withSession(session()->get())->get('/patient/'.$this->patient);
        $profile->assertOK();
        self::assertStringContainsString('patientProfileEditDrawerForm', $profile->getBody());
        self::assertStringNotContainsString('name="alert_', $profile->getBody());
        $edit = $this->withSession(session()->get())->get('/patient/'.$this->patient.'/edit');
        $edit->assertOK();
        self::assertStringContainsString('name="edit_alerts"', $edit->getBody());
        $revision = static function ($page) {
            self::assertSame(1,preg_match('/name="alert_revision" value="([a-f0-9]{64})"/',$page->getBody(),$matches));
            return $matches[1];
        };
        $stale = $revision($edit);
        $profileReview = fn() => $this->reviewedForm('patient/'.$this->patient);
        $initial = $profileReview();
        $this->postWithCsrf('/patient/'.$this->patient.'/update', $initial + $data)->assertRedirect();
        self::assertSame($legacy, array_intersect_key($row(), $legacy));
        $clinical = $legacy + ['alert_pregnant'=>1, 'alert_pregnancy_details'=>'retain',
            'alert_taking_medications'=>1, 'alert_medications_details'=>"  one\ntwo ",
            'alert_high_blood_pressure'=>1, 'alert_blood_pressure_details'=>"A\r\nB",
            'alert_heart_condition'=>0, 'alert_heart_condition_details'=>'inactive evidence',
            'alert_diabetes'=>1, 'alert_diabetes_details'=>"  concurrent $locale "];
        $this->db->table('patients')->where('id', $this->patient)->update($clinical);
        $data['phone'] = $locale === 'en' ? '0591234567' : '0591234568';
        $this->postWithCsrf('/patient/'.$this->patient.'/update', $profileReview() + $data + ['alert_diabetes'=>'0'])->assertRedirect();
        self::assertSame($data['phone'], $row()['phone']);
        self::assertEquals($clinical, array_intersect_key($row(), $clinical));
        $before = $row();
        $destination = 'appointment/create?patient_id='.$this->patient;
        $conflict = $this->postWithCsrf('/patient/'.$this->patient.'/update', $profileReview() + ['phone'=>'0592222222','edit_alerts'=>'1',
            'return_to'=>$destination,'alert_revision'=>$stale,'alert_diabetes'=>'0','alert_diabetes_details'=>'obsolete'] + $data);
        $conflict->assertRedirect();
        $query = parse_url($conflict->getRedirectUrl(), PHP_URL_QUERY);
        self::assertSame('/patient/'.$this->patient.'/edit', parse_url($conflict->getRedirectUrl(), PHP_URL_PATH));
        self::assertMatchesRegularExpression('/^return_to='.preg_quote(rawurlencode($destination), '/').'&retry=[0-9a-f]{32}$/D', $query);
        $recovered = $this->withSession()->get('/patient/'.$this->patient.'/edit?'.$query);
        $recovered->assertOK();
        self::assertStringContainsString(lang('UI.patientAlertsChanged'),html_entity_decode($recovered->getBody()));
        self::assertStringContainsString('0592222222',$recovered->getBody());
        self::assertStringContainsString($destination,html_entity_decode($recovered->getBody()));
        self::assertStringContainsString("concurrent $locale",html_entity_decode($recovered->getBody()));
        self::assertStringNotContainsString('obsolete',$recovered->getBody());
        self::assertNotSame($stale,$revision($recovered));
        self::assertSame($before,$row());
        $load = fn() => $revision($this->withSession(session()->get())->get('/patient/'.$this->patient.'/edit'));
        $otherEditor = $load();
        $data['phone'] = '0592222222';
        foreach (["concurrent $locale", 'changed', null] as $detail) {
            $result = $this->postWithCsrf('/patients/'.$this->patient.'/update', $profileReview() + $data + ['edit_alerts'=>'1',
                'return_to'=>$destination,'alert_revision'=>$detail === "concurrent $locale" ? $revision($recovered) : $load(),
                'alert_taking_medications'=>'1', 'alert_medications_details'=>"  one\r\ntwo ",
                'alert_high_blood_pressure'=>'1', 'alert_blood_pressure_details'=>'AB',
                'alert_heart_condition'=>'0',
                'alert_diabetes'=>$detail === null ? '0' : '1', 'alert_diabetes_details'=>$detail ?? 'ignored']);
            $result->assertRedirectTo('/'.$destination);
            self::assertSame($data['phone'],$row()['phone']);
            if ($detail === 'changed' || $detail === null) {
                $clinical['alert_diabetes_details'] = $detail;
                $clinical['alert_diabetes'] = (int) ($detail !== null);
            }
            self::assertEquals($clinical, array_intersect_key($row(), $clinical));
        }
        $external = $this->postWithCsrf('/patient/'.$this->patient.'/update', $profileReview() + $data + ['edit_alerts'=>'1',
            'return_to'=>'https://example.invalid','alert_revision'=>$otherEditor,'alert_diabetes'=>'1',
            'alert_diabetes_details'=>'stale']);
        $external->assertRedirect();
        self::assertSame('/patient/'.$this->patient.'/edit', parse_url($external->getRedirectUrl(), PHP_URL_PATH));
        self::assertMatchesRegularExpression('/^retry=[0-9a-f]{32}$/D', parse_url($external->getRedirectUrl(), PHP_URL_QUERY));
        $saved = $row();
        $obsolete = $this->postWithCsrf('/patient/'.$this->patient.'/update', ['phone'=>'0597777777'] + $initial + $data);
        $obsolete->assertRedirectTo('/patient/'.$this->patient.'/edit');
        $obsolete->assertSessionHas('error', lang('PatientProfile.changed', [], $locale));
        self::assertSame($saved, $row());
        self::assertEquals($clinical, array_intersect_key($row(), $clinical));
        self::assertSame(5, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_type'=>'patient','entity_id'=>$this->patient,'action'=>'update'])->countAllResults());
    }

    private function parentRemovalRevision(string $path, bool $eligible = true): ?string
    {
        $this->resetRenderer();
        $page = $this->withSession(session()->get())->withHeaders([])->get($path);
        $page->assertStatus(200);
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        $nodes = (new \DOMXPath($document))->query('//*[@data-removal-revision]');
        self::assertSame($eligible ? 1 : 0, $nodes->length, $path);
        if (!$eligible) return null;
        $revision = $nodes->item(0)->getAttribute('data-removal-revision');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
        return $revision;
    }

    public function testSharedFormattedNumberMatchesBothDirectoryAliasesWithoutCrossingClinics(): void
    {
        $digits = '0598123456';
        $this->db->table('patients')->where('id',$this->patient)->update(['phone'=>$digits]);
        foreach ([$this->otherClinic,$this->clinic] as $index=>$clinic) {
            self::assertTrue($this->db->table('patients')->insert([
                'clinic_id'=>$clinic, 'patient_id'=>$this->prefix.$index, 'first_name'=>'Synthetic',
                'last_name'=>'Family', 'phone'=>'(059) 812-3456', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor,
            ]));
        }
        $second = (int)$this->db->insertID();
        self::assertTrue((new \App\Models\PatientModel($this->db))->activePhoneInClinic($this->otherClinic,$digits));
        foreach ([$digits,'٠٥٩٨١٢٣٤٥٦','(059) 812-3456','3456'] as $term) {
            $found = [];
            foreach (['patient','patients'] as $offset=>$alias) {
                $params = ['search'=>['value'=>$term], 'start'=>$offset, 'length'=>1];
                $result = $this->withSession(session()->get())->get("/$alias/get-data?".http_build_query($params));
                $result->assertOK();
                $page = json_decode($result->getJSON(),true,512,JSON_THROW_ON_ERROR);
                self::assertSame(2,$page['recordsFiltered']);
                self::assertCount(1,$page['data']);
                $found[] = $page['data'][0]['id'];
            }
            self::assertEqualsCanonicalizing([$this->patient,$second],$found);
        }
    }

    public function testPatientDirectoryRemovalUsesOnlyTheReviewedRowAndDeletePermission(): void
    {
        $path = '/patient/' . $this->patient;
        $fields = ['id', 'patient_id', 'name', 'gender', 'email', 'phone', 'status', 'examinations', 'date_of_birth', 'created_at'];
        $list = function () {
            $response = $this->postWithCsrf('/patient/get-data', ['length' => 100], [
                'X-Requested-With' => 'XMLHttpRequest', 'X-Directory-Return' => '1',
            ]);
            $response->assertOK();
            $page = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(2, $page['recordsFiltered']);
            self::assertCount(2, $page['data']);
            return array_column($page['data'], null, 'id');
        };
        foreach ([$this->otherClinic, $this->clinic] as $index => $clinic) {
            self::assertTrue($this->db->table('patients')->insert([
                'clinic_id' => $clinic, 'patient_id' => $this->prefix . $index, 'first_name' => 'Synthetic',
                'last_name' => 'Patient', 'gender' => 'other', 'status' => 'active', 'created_by' => $this->actor,
            ]));
        }
        $second = (int) $this->db->insertID();
        $viewer = $list();
        self::assertEqualsCanonicalizing([$this->patient, $second], array_keys($viewer));
        foreach ($viewer as $row) {
            self::assertEqualsCanonicalizing($fields, array_keys($row));
        }

        $this->grantPermission('patients', 'delete');
        $this->login();
        $directory = $list();
        foreach ($directory as $id => $row) {
            self::assertEqualsCanonicalizing([...$fields, 'removal_revision'], array_keys($row));
            self::assertSame($this->parentRemovalRevision('/patients/' . $id), $row['removal_revision']);
        }
        $original = $directory[$this->patient]['removal_revision'];
        $other = $directory[$second]['removal_revision'];
        self::assertNotSame($original, $other);
        $key = ['clinic_id' => $this->clinic, 'id' => $this->patient];
        $read = fn() => $this->db->table('patients')->where($key)->get()->getRowArray();
        $before = $read();
        self::assertTrue($this->db->table('patients')->where($key)->update([
            'notes' => 'Private synthetic correction', 'updated_at' => $before['updated_at'],
        ]));
        $current = $read();
        foreach ([$original, $other] as $revision) {
            $denial = $this->deleteReviewed($path, $revision);
            $denial->assertStatus(409);
            $denial->assertJSONFragment(['requires_review' => true]);
            self::assertSame($current, $read());
        }
        $fresh = $list();
        self::assertArrayNotHasKey('notes', $fresh[$this->patient]);
        self::assertNotSame($original, $fresh[$this->patient]['removal_revision']);
        self::assertSame($other, $fresh[$second]['removal_revision']);
        $this->deleteReviewed($path, $fresh[$this->patient]['removal_revision'])->assertJSONFragment(['success' => true]);
        self::assertNull($read());
    }

    public function testPatientRemovalNeedsCurrentDetailsAndPreservesLinkedDenial(): void
    {
        $path = '/patient/' . $this->patient;
        $this->parentRemovalRevision($path, false);
        $this->grantPermission('patients', 'delete');
        $this->login('ar');
        $old = $this->parentRemovalRevision('/patients/' . $this->patient);
        $key = ['clinic_id' => $this->clinic, 'id' => $this->patient];
        $read = fn() => $this->db->table('patients')->where($key)->get()->getRowArray();
        $before = $read();
        self::assertTrue($this->db->table('patients')->where($key)->update([
            'first_name' => 'Corrected', 'updated_at' => $before['updated_at'],
        ]));
        $current = $read();
        foreach (['', $old, \App\Libraries\PatientProfileReview::revision($current)] as $review) {
            $response = $this->deleteReviewed($path, $review);
            $response->assertStatus(409);
            $response->assertJSONFragment(['requires_review' => true]);
            self::assertSame($current, $read());
        }
        $fresh = $this->parentRemovalRevision($path);
        self::assertNotSame($old, $fresh);
        self::assertTrue($this->db->table('appointments')->insert($this->payload() + [
            'clinic_id' => $this->clinic, 'appointment_id' => $this->prefix, 'created_by' => $this->actor,
        ]));
        $this->parentRemovalRevision($path, false);
        $denied = $this->deleteReviewed('/patients/' . $this->patient, $fresh);
        $denied->assertStatus(409);
        $denied->assertJSONFragment(['error' => lang('UI.patientLinkedRecords', [], 'ar')]);
        self::assertSame($current, $read());
        self::assertSame(0, $this->db->table('activity_logs')->where([
            'clinic_id' => $this->clinic, 'entity_type' => 'patient', 'entity_id' => $this->patient, 'action' => 'delete',
        ])->countAllResults());
    }

    public function testExaminationRemovalUsesIndependentCurrentDetailsAcrossAliases(): void
    {
        $this->grantPermission('examinations', 'view');
        $this->grantPermission('examinations', 'edit');
        $this->login();
        self::assertTrue($this->db->table('examinations')->insert([
            'clinic_id' => $this->clinic, 'patient_id' => $this->patient, 'created_by' => $this->actor,
            'examination_id' => 'NOTE_' . bin2hex(random_bytes(4)), 'examination_date' => date('Y-m-d'),
            'examination_type' => 'initial', 'status' => 'pending', 'chief_complaint' => 'Synthetic complaint',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]));
        $id = (int) $this->db->insertID();
        $key = ['clinic_id' => $this->clinic, 'id' => $id];
        $read = fn() => $this->db->table('examinations')->where($key)->get()->getRowArray();
        $this->parentRemovalRevision("/examination/$id", false);
        $this->grantPermission('examinations', 'delete');
        $this->login();
        $old = $this->parentRemovalRevision("/examinations/$id");
        self::assertTrue($this->db->table('examinations')->where($key)->update([
            'diagnosis' => 'Corrected', 'updated_at' => $read()['updated_at'],
        ]));
        $current = $read();
        foreach (['', $old, \App\Services\ExaminationNoteGovernanceService::revision($current)] as $review) {
            $response = $this->deleteReviewed("/examination/$id/delete", $review);
            $response->assertStatus(409);
            $response->assertJSONFragment(['success' => false, 'requires_review' => true]);
            self::assertSame($current, $read());
        }
        $fresh = $this->parentRemovalRevision("/examination/$id");
        self::assertNotSame($old, $fresh);
        $this->deleteReviewed("/examinations/$id/delete", $fresh)->assertJSONFragment(['success' => true]);
        self::assertNull($read());
    }

    public function testRemovalAliasesProtectRetainedHistory(): void
    {
        $delete = function ($path) {
            $hash = service('security')->getHash();
            return $this->withSession(session()->get())->withHeaders([
                'X-Requested-With'=>'XMLHttpRequest', 'X-CSRF-TOKEN'=>$hash,
                'Cookie'=>config('Security')->cookieName.'='.$hash,
            ])->delete($path);
        };
        $delete('/patient/'.$this->patient)->assertStatus(403);
        $this->grantPermission('patients', 'delete');
        $this->login('ar');
        $this->db->table('patients')->insert(['clinic_id'=>$this->otherClinic,'patient_id'=>$this->prefix.'b',
            'first_name'=>'Synthetic','last_name'=>'Other','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $foreign = $this->db->insertID();
        $key = ['clinic_id'=>$this->clinic,'patient_id'=>$this->patient];
        $this->db->table('patient_whatsapp')->insert($key);
        try {
            $list = $this->withSession(session()->get())->withHeaders([])->get('/patients/get-data');
            $list->assertOK();
            $rows = json_decode($list->getJSON(), true, 512, JSON_THROW_ON_ERROR)['data'];
            self::assertSame([$this->patient], array_column($rows, 'id'));
            $linked = $this->deleteReviewed('/patient/'.$this->patient, $rows[0]['removal_revision']);
            $linked->assertStatus(409);
            $linked->assertJSONFragment(['error' => lang('UI.patientLinkedRecords', [], 'ar')]);
            self::assertArrayNotHasKey('requires_review', json_decode($linked->getJSON(), true, 512, JSON_THROW_ON_ERROR));
            foreach (['patient','patients'] as $alias) {
                $delete("/$alias/$foreign")->assertStatus(404);
                $delete("/$alias/0")->assertStatus(404);
                $delete("/$alias/".$this->patient)->assertStatus(409);
                self::assertSame(1, $this->db->table('patient_whatsapp')->where($key)->countAllResults());
            }
        } finally {
            $this->db->table('patient_whatsapp')->where($key)->delete();
        }
        $this->db->table('appointments')->insert($this->payload(['status'=>'cancelled']) + [
            'clinic_id'=>$this->clinic, 'appointment_id'=>$this->prefix, 'created_by'=>$this->actor,
        ]);
        $visit = $this->db->insertID();
        $read = fn() => $this->db->table('appointments')->where('id',$visit)->get()->getRowArray();
        $before = $read();
        $delete('/patient/'.$this->patient)->assertStatus(409);
        self::assertSame($before, $read());
        $this->db->table('appointments')->where(['clinic_id'=>$this->clinic,'id'=>$visit])->delete();
        $log = new \App\Services\ActivityLogger();
        self::assertNotFalse($log->logPatientActivity('create', $this->patient));
        $summary = $key + ['total_examinations'=>1];
        $other = ['clinic_id'=>$this->otherClinic] + $summary;
        $this->db->table('patient_examination_summary')->insertBatch([$summary,$other]);
        try {
            $delete('/patients/'.$this->patient)->assertStatus(409);
            self::assertSame(1,$this->db->table('patient_examination_summary')->where($summary)->countAllResults());
            $this->db->table('patient_examination_summary')->where($key)->delete();
            $path = '/patients/'.$this->patient;
            $this->deleteReviewed($path, $this->parentRemovalRevision($path))->assertStatus(200);
            self::assertSame(1,$this->db->table('patient_examination_summary')->where($other)->countAllResults());
        } finally {
            $this->db->table('patient_examination_summary')->where($other)->delete();
            $this->db->table('patient_examination_summary')->where($key)->delete();
        }
        self::assertSame(0, $this->db->table('patients')->where('id',$this->patient)->countAllResults());
        self::assertSame(1, $this->db->table('patients')->where('id',$foreign)->countAllResults());
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_type'=>'patient','entity_id'=>$this->patient,'action'=>'delete'])->countAllResults());
    }

    public function testExamCompletionPreservesSavedNotes(): void
    {
        $this->grantPermission('examinations', 'edit');
        $this->grantPermission('examinations', 'view');
        $this->login();
        $notes = 'Saved examination notes ملاحظات محفوظة';
        $label = 'Started or stopped medications';
        $fields = [
            'patient_id' => $this->patient, 'examination_date' => date('Y-m-d'),
            'examination_type' => 'initial', 'status' => 'pending', 'chief_complaint' => 'Synthetic complaint',
        ];
        self::assertTrue($this->db->table('examinations')->insert($fields + [
            'clinic_id' => $this->clinic, 'examination_id' => 'NOTE_' . bin2hex(random_bytes(4)),
            'examination_notes' => $notes, 'medical_history' => $label, 'diagnosis' => 'Editable prior diagnosis',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]));
        $id = (int) $this->db->insertID();
        $read = fn() => $this->db->table('examinations')->where(['id' => $id, 'clinic_id' => $this->clinic])->get()->getRowArray();
        $refusal = $this->postWithCsrf("/examination/$id/clinical-note/addendum", [
            'reason' => 'Unsigned', 'body' => 'This draft cannot be recovered after signing',
        ]);
        $refusal->assertRedirect();
        self::assertStringNotContainsString('This draft cannot be recovered after signing', serialize(session()->getTempdata()));
        $feedback = $this->withSession()->get("/examination/$id?" . parse_url($refusal->getRedirectUrl(), PHP_URL_QUERY));
        $feedback->assertOK();
        self::assertStringContainsString(lang('Examination.addendum_requires_signature'), $feedback->getBody());
        $this->postWithCsrf("/examination/$id/update", $this->reviewedForm("examination/$id") + $fields + [
            'examination_notes' => $notes, 'diagnosis' => '', 'health_update_medication_changes' => '1',
        ])->assertRedirect();
        $changed = $read();
        self::assertSame(1, (int) $changed['health_update_medication_changes']);
        self::assertSame($label, $changed['medical_history']);
        self::assertSame('', (string) $changed['diagnosis']);
        // An invalid snapshot must not send this tab's rejected values to another open examination.
        $completion = $this->reviewedForm("examination/$id", 'complete');
        $other = 'examination/'.($id+1);
        $chart = new \App\Models\OdontogramModel();
        self::assertNotFalse($chart->updateToothCondition($this->patient, 1,
            ['condition_type'=>'healthy','created_by'=>$this->actor, 'tooth_revision'=>\App\Services\OdontogramReview::revisions($this->clinic, $this->patient, null, [])[1]]));
        $scope = ['clinic_id'=>$this->clinic,'patient_id'=>$this->patient];
        self::assertTrue($this->db->table('odontograms')->where($scope)->update(['tooth_number'=>33]));
        session()->set('_ci_previous_url', base_url($other));
        try {
            $failed = $this->postWithCsrf("/examination/$id/complete", $completion + [
                'examination_notes'=>'Do not transfer notes', 'return_to'=>$other,
            ]);
            $failed->assertSessionHas('error', lang('Examination.update_not_confirmed'));
            $failed->assertRedirectTo(base_url("examination/$id"));
            self::assertNull(session()->get('_ci_old_input')['post']['examination_notes'] ?? null);
            self::assertSame($changed, $read());
        } finally {
            $this->db->table('odontograms')->where($scope)->delete();
        }
        $this->postWithCsrf("/examination/$id/complete", $completion + ['return_to'=>$other])
            ->assertRedirectTo(base_url("examination/$id"));
        $completed = $read();
        self::assertSame('completed', $completed['status']);
        self::assertSame($notes, $completed['examination_notes']);
        $this->postWithCsrf("/examination/$id/clinical-note/sign", $this->reviewedForm("examination/$id", "clinical-note/sign") + ['attest' => '1'])->assertRedirect();
        $signature = $this->db->table('examination_note_signatures')
            ->where(['clinic_id' => $this->clinic, 'examination_id' => $id])->get()->getRowArray();
        self::assertNotEmpty($signature);
        $snapshot = json_decode($signature['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($notes, $snapshot['examination_notes']);
        self::assertSame($label, $snapshot['medical_history']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testVisitToSignedNoteAndCorrection(): void
    {
        $canArchive = $this->enableIsolatedExamPrint();
        $this->grantPermission('appointments', 'view');
        $this->grantPermission('examinations', 'create');
        $this->grantPermission('examinations', 'view');
        [$booked, $treating, $signer, $reviewer] = $this->providers;
        foreach ([$treating => 'Treating', $signer => 'Signing', $reviewer => 'Reviewing'] as $user => $name) {
            self::assertTrue($this->db->table('users')->where('id', $user)->update(['first_name' => $name]));
        }
        // Give the two editors explicit clinic grants without changing the shared doctor role.
        $slug = $this->prefix . '_editor';
        self::assertTrue($this->db->table('roles')->insert([
            'name' => $slug, 'slug' => $slug, 'clinic_id' => $this->clinic, 'is_active' => 1,
            'is_doctor' => 1, 'is_system' => 0, 'created_by' => $this->actor,
        ]));
        $this->noteEditorRole = (int) $this->db->insertID();
        foreach (['view', 'edit', 'delete'] as $action) {
            $this->grantPermission('examinations', $action, $this->noteEditorRole);
        }
        self::assertTrue($this->db->table('clinic_users')->where('clinic_id', $this->clinic)
            ->whereIn('user_id', [$signer, $reviewer])->update(['role_id' => $this->noteEditorRole]));
        $loginAs = function (int $user): void {
            $_SESSION = [];
            $this->login();
            $identity = $this->db->table('users')->where('id', $user)->get()->getRow('email');
            session()->set(['user_id' => $user, 'identity' => $identity]);
        };
        $onlyRow = function (string $table): array {
            $rows = $this->db->table($table)->where('clinic_id', $this->clinic)->get()->getResultArray();
            self::assertCount(1, $rows, $table);
            return $rows[0];
        };
        $page = static function ($response): \DOMXPath {
            $response->assertStatus(200);
            $document = new \DOMDocument();
            self::assertTrue($document->loadHTML($response->getBody(), LIBXML_NONET | LIBXML_NOERROR));
            return new \DOMXPath($document);
        };
        $checkForm = function (string $url, array $expected) use ($page): void {
            $dom = $page($this->withSession()->get($url));
            self::assertSame(0, $dom->query("//form[@id='examination-form']//select[@name='patient_id']")->length);
            foreach ($expected as $key => $value) {
                $field = "//form[@id='examination-form']//*[@name='$key']";
                $actual = $dom->evaluate("string($field/@value | $field/option[@selected]/@value | {$field}[self::textarea])");
                self::assertSame((string) $value, $actual, $key);
            }
        };

        $today = date('Y-m-d');
        self::assertTrue($this->db->table('clinic_rooms')->insert([
            'clinic_id' => $this->clinic, 'name' => 'Exam room', 'is_active' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]));
        $this->postWithCsrf('/appointment/store', $this->payload([
            'room_id' => $this->db->insertID(), 'appointment_date' => $today, 'provider_user_id' => $booked,
        ]))->assertRedirect();
        $visit = $onlyRow('appointments');
        self::assertSame($booked, (int) $visit['provider_user_id']);
        $context = ['patient_id' => $this->patient, 'appointment_id' => $visit['id'],
            'source_provider_user_id' => $booked, 'source_schedule_revision' => '0'];
        $origin = 'appointment/' . $visit['id'];
        $create = "/examination/create?patient_id=$this->patient&appointment_id={$visit['id']}&return_to=";
        $checkForm($create.rawurlencode('appointment/'.($visit['id']+1)), ['return_to'=>'patient/'.$this->patient]);
        $context['return_to'] = $origin;
        $checkForm($create.rawurlencode($origin), $context + ['treating_user_id' => $booked]);

        $fields = ['patient_id' => $this->patient, 'examination_date' => $today, 'examination_type' => 'initial',
            'treating_user_id' => $treating, 'chief_complaint' => 'Synthetic visit complaint'];
        $this->postWithCsrf('/examination/store', $context + $fields + ['examination_notes' => 'First draft'])
            ->assertRedirectTo(base_url($origin));
        $draft = $onlyRow('examinations');
        $id = (int) $draft['id'];
        $path = "/examination/$id";
        $identity = ['created_by' => $this->actor, 'patient_id' => $this->patient, 'appointment_id' => $visit['id'],
            'source_schedule_revision' => '0', 'treating_user_id' => $treating, 'treating_name_snapshot' => 'Treating Doctor'];
        foreach ($identity as $key => $value) {
            self::assertSame((string) $value, (string) $draft[$key], $key);
        }
        $edit = $fields + ['original_patient_id' => (string) $this->patient, 'original_treating_user_id' => (string) $treating];
        $saved = $edit + ['status' => 'in_progress', 'examination_notes' => 'Saved visit notes ملاحظات محفوظة'];
        $loginAs($signer);
        $checkForm("$path/edit", $edit + ['status' => 'pending', 'examination_notes' => 'First draft']);
        $this->postWithCsrf("$path/update", $this->reviewedForm($path) + $saved)->assertRedirectTo(base_url($path));
        service('superglobals')->setGlobalArray('post', []);
        $checkForm("$path/edit", $saved);
        $sign = "$path/clinical-note/sign";
        $completion = $this->reviewedForm($path, 'complete');
        $attest = ['attest' => '1'] + $completion;
        $checkFailure = function (array $input, string $key) use ($sign, $path, $page): void {
            $failed = $this->postWithCsrf($sign, $input, ['Referer'=>base_url('examinations')]);
            $failed->assertRedirect();
            $url = $failed->getRedirectUrl();
            self::assertSame($path, parse_url($url, PHP_URL_PATH));
            self::assertSame('note-feedback', parse_url($url, PHP_URL_FRAGMENT));
            service('superglobals')->setGlobalArray('post', []);
            $dom = $page($this->withSession()->withHeaders([])->get($path . '?' . parse_url($url, PHP_URL_QUERY)));
            self::assertSame(lang('Examination.' . $key), $dom->evaluate('string(//*[@id="note-feedback" and @autofocus and @role="alert"])'));
            self::assertSame(0, $dom->query('//input[@name="attest" and @checked]')->length);
        };
        $checkFailure($attest, 'complete_before_signing');
        $this->postWithCsrf("$path/complete", $completion + ['return_to'=>'patients/'.($this->patient+1).'?tab=examinations'])
            ->assertRedirectTo(base_url($path));
        $completed = $onlyRow('examinations');
        self::assertSame('completed', $completed['status']);
        self::assertSame($saved['examination_notes'], $completed['examination_notes']);
        $governance = new \App\Services\ExaminationNoteGovernanceService($this->db);
        self::assertFalse($governance->isSigned($this->clinic, $id));

        $attest = ['attest' => '1'] + $this->reviewedForm($path, 'clinical-note/sign');
        // The creator can read the completed note but cannot edit or attest to it.
        $loginAs($this->actor);
        foreach (["$path/update" => $saved, $sign => $attest] as $url => $input) {
            $denied = $this->postWithCsrf($url, $input);
            $denied->assertRedirect();
            $denied->assertSessionHas('error', 'You do not have permission to access this resource.');
        }
        self::assertSame($completed, $onlyRow('examinations'));
        self::assertFalse($governance->isSigned($this->clinic, $id));
        $loginAs($signer);
        $checkFailure([], 'sign_attestation_required');
        self::assertFalse($governance->isSigned($this->clinic, $id));
        $this->postWithCsrf($sign, $attest)->assertRedirectTo(base_url($path));
        $signature = $onlyRow('examination_note_signatures');
        self::assertSame($signer, (int) $signature['signed_by_user_id']);
        self::assertSame('Signing Doctor', $signature['signed_by_name']);
        [$snapshot] = $governance->printableNote($this->clinic, $completed);
        foreach ($identity + ['examination_id' => $draft['examination_id'], 'status' => 'completed',
            'chief_complaint' => $saved['chief_complaint'], 'examination_notes' => $saved['examination_notes']] as $key => $value) {
            self::assertSame((string) $value, (string) $snapshot[$key], $key);
        }

        $checkFailure($attest, 'sign_already_signed');
        $stale = ['examination_notes' => 'Unsafe replacement', 'treating_user_id' => $booked] + $saved;
        foreach (["$path/update" => $stale, "$path/complete" => ['examination_notes' => 'Unsafe completion']] as $url => $input) {
            $blocked = $this->postWithCsrf($url, $input);
            $blocked->assertRedirectTo(base_url($path));
            $blocked->assertSessionHas('error', lang('Examination.signed_note_edit_blocked'));
        }
        $hash = service('security')->getHash();
        $delete = $this->withSession()->withHeaders([
            'X-CSRF-TOKEN' => $hash, 'Cookie' => config('Security')->cookieName . '=' . $hash,
        ])->delete("$path/delete");
        $delete->assertStatus(409);
        $delete->assertJSONFragment(['success' => false, 'message' => lang('Examination.signed_note_delete_blocked')]);
        self::assertSame($completed, $onlyRow('examinations'));
        self::assertSame($signature, $onlyRow('examination_note_signatures'));

        $loginAs($reviewer);
        $correction = ['reason' => 'Clarify visit notes', 'body' => 'Separate clarification توضيح إضافي'];
        $this->postWithCsrf("$path/clinical-note/addendum", $correction)->assertRedirectTo(base_url($path));
        $entry = $onlyRow('examination_note_addenda');
        self::assertSame($reviewer, (int) $entry['added_by_user_id']);
        self::assertSame('Reviewing Doctor', $entry['added_by_name']);
        self::assertSame($signature['content_hash'], $entry['previous_hash']);
        self::assertSame($correction['reason'], $entry['reason']);
        self::assertSame($correction['body'], $entry['body']);
        self::assertSame([$snapshot, $signature, [$entry]], $governance->printableNote($this->clinic, $completed));

        // A roster change must not relabel the treating doctor in signed evidence.
        self::assertTrue($this->db->table('users')->where('id', $treating)->update(['first_name' => 'Renamed']));
        $loginAs($this->actor);
        foreach (['en' => 'ltr', 'ar' => 'rtl'] as $locale => $direction) {
            $labels = require APPPATH . "Language/$locale/Examination.php";
            $values = static function (\DOMXPath $view, string $key) use ($labels): array {
                $nodes = $view->query("//dt[.='{$labels[$key]}']/following-sibling::dd");
                return array_map(static fn($node) => $node->textContent, iterator_to_array($nodes));
            };
            $details = $page($this->withSession()->get("$path?lang=$locale"));
            self::assertSame(['Signing Doctor'], $values($details, 'signed_by'));
            self::assertStringStartsWith('Reviewing Doctor · ', $details->evaluate("string(//article[@class='clinical-addendum']//small)"));
            $views = [$details];
            if ($canArchive) {
                $key = $details->evaluate("string(//form[@data-clinical-print]//input[@name='print_request']/@value)");
                $print = $page($this->postWithCsrf("$path/print", ['print_request' => $key]));
                self::assertSame(['Signing Doctor'], $values($print, 'signed_name'));
                self::assertSame(['Reviewing Doctor'], $values($print, 'added_name'));
                self::assertSame(["#$signer", "#$reviewer"], $values($print, 'digest_actor'));
                self::assertSame([$signature['content_hash'], $entry['content_hash']], $values($print, 'digest'));
                self::assertSame([$signature['signed_at']], $values($print, 'signed_at'));
                self::assertSame([$entry['created_at']], $values($print, 'created'));
                $views[] = $print;
            }
            foreach ($views as $view) {
                self::assertSame($locale, $view->evaluate('string(/html/@lang)'));
                self::assertSame($direction, $view->evaluate('string(/html/@dir)'));
                $text = $view->evaluate('string(//body)');
                foreach (['Synthetic Patient', $this->prefix, $draft['examination_id'], $labels['note_signed_locked'],
                    $labels['note_addenda'], $saved['chief_complaint'], $saved['examination_notes'], 'Treating Doctor',
                    $correction['reason'], $correction['body']] as $value) {
                    self::assertStringContainsString($value, $text);
                }
                self::assertStringNotContainsString('Renamed Doctor', $text);
                self::assertSame([(string) $this->actor], $values($view, 'creator_id'));
            }
        }
        self::assertSame($completed, $onlyRow('examinations'));
        self::assertSame($signature, $onlyRow('examination_note_signatures'));
        self::assertSame($visit, $onlyRow('appointments'));

        $loginAs($reviewer);
        $details = $page($this->withSession()->get($path));
        $revision = $details->evaluate("string(//input[@name='error_revision']/@value)");
        self::assertSame(64, strlen($revision));
        $mark = ['error_revision'=>$revision, 'confirm_error'=>'1', 'body'=>'NEVER COPY THIS', 'patient_id'=>9999];
        $command = "$path/clinical-note/entered-in-error";
        $this->postWithCsrf($command, ['confirm_error'=>'0'] + $mark)->assertRedirect();
        $this->postWithCsrf($command, ['error_revision'=>str_repeat('0',64)] + $mark)->assertRedirect();
        self::assertSame($entry, $onlyRow('examination_note_addenda'));
        $balances = function (): array {
            $rows = [];
            foreach (['finances','finance_payments','clinical_charge_lines','provider_payouts','inventory_usage','inventory'] as $table) {
                $rows[$table] = $this->db->table($table)->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
            }
            return $rows;
        };
        $before = $balances();
        $this->postWithCsrf("/examinations/$id/clinical-note/entered-in-error", $mark)->assertRedirect();
        $this->postWithCsrf($command, $mark)->assertRedirect();
        [, $original, $entries] = $governance->printableNote($this->clinic, $completed);
        self::assertSame($signature, $original);
        self::assertCount(2, $entries);
        self::assertSame($entry, $entries[0]);
        self::assertSame($entry['content_hash'], $entries[1]['previous_hash']);
        self::assertSame(\App\Services\ExaminationError::BODY, $entries[1]['body']);
        self::assertSame($before, $balances());
        self::assertSame($completed, $onlyRow('examinations'));
        $loginAs($this->actor);
        foreach (['en','ar'] as $locale) {
            $view = $page($this->withSession()->get("$path?lang=$locale"));
            self::assertSame(0, $view->query("//form[@data-clinical-print or @id='note-addendum']")->length);
            self::assertSame(1, $view->query("//nav[@class='clinical-actions']/a[@href='".base_url('examination/create')."']")->length);
            self::assertStringNotContainsString('NEVER COPY THIS', $view->evaluate('string(//body)'));
        }
        $blank = $page($this->withSession()->get('/examination/create'));
        self::assertStringNotContainsString($saved['chief_complaint'], $blank->evaluate('string(//body)'));
        self::assertSame('', $blank->evaluate("string(//input[@name='patient_id']/@value)"));
        foreach (['examination','examinations'] as $alias) {
            $this->withSession()->get("/$alias/$id/print")->assertStatus(409);
            if ($canArchive) {
                $this->postWithCsrf("/$alias/$id/print", ['print_request'=>$key])->assertStatus(409);
            }
        }
        $this->grantPermission('patients','edit');
        $this->db->table('plans')->where('id',$this->plan)->update(['features_json'=>'{"contracts":{"enabled":true}}']);
        $this->login();
        $contract = '/contracts/create/'.$this->patient;
        foreach ([
            fn() => $this->withSession()->get($contract.'?examination_id='.$id),
            fn() => $this->postWithCsrf($contract, ['examination_id'=>$id,'rendered_context'=>\App\Libraries\StudioContext::marker()]),
        ] as $request) {
            try { $request()->assertStatus(404); }
            catch (\CodeIgniter\Exceptions\PageNotFoundException $e) { self::assertSame(404,$e->getCode()); }
        }
        try {
            (new \App\Services\ContractSigningService($this->db))->createDraftWithLock(
                $this->clinic, $this->patient, $id, fn() => self::fail('Corrected context reached draft writer')
            );
            self::fail('Accepted stale contract');
        } catch (\DomainException) {
            self::assertSame(0, $this->db->transDepth);
        }
    }

    public function testBearerPatientAndExaminationMutationBoundaries(): void
    {
        $token = (new \App\Models\ApiTokenModel())->generateToken($this->actor, 'patient-boundary');
        foreach (['patients','examinations'] as $resource) {
            foreach (['post','put','delete'] as $method) {
                $path = '/api/v1/'.$resource.($method === 'post' ? '' : '/0');
                foreach ([['invalid',$this->clinic,401],[$token,0,422],[$token,$this->otherClinic,403],[$token,$this->clinic,403]] as [$bearer,$clinic,$status]) {
                    $response = $this->withHeaders(['Authorization'=>'Bearer '.$bearer,'X-Clinic-Id'=>(string)$clinic,
                        'Content-Type'=>'application/json'])->withBody('{}')->call($method,$path);
                    $response->assertStatus($status);
                    $error = json_decode($response->getJSON(),true,512,JSON_THROW_ON_ERROR)['error'];
                    self::assertNotEmpty($error['code']);
                    if ($status === 403 && $clinic === $this->clinic) self::assertSame('forbidden',$error['code']);
                }
            }
        }
        foreach (['patients','examinations'] as $module) {
            foreach (['create','edit','delete'] as $action) {
                $this->grantPermission($module, $action);
            }
        }
        $check = function (string $verb, string $path, int $status, string $body = '{}') use ($token) {
            $response = $this->withHeaders(['Authorization'=>'Bearer '.$token,
                'X-Clinic-Id'=>(string)$this->clinic,'Content-Type'=>'application/json'])
                ->withBody($body)->call($verb, '/api/v1/'.$path);
            $response->assertStatus($status);
            $json = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($status, $json['status']);
            self::assertSame($status, $json['error']);
            self::assertNotEmpty($json['messages']['error']);
        };
        $check('post', 'patients', 501);
        $check('post', 'examinations', 501);
        $ids = [];
        foreach ([$this->clinic, $this->otherClinic] as $clinic) {
            $this->db->table('examinations')->insert(['clinic_id'=>$clinic,'patient_id'=>$this->patient,
                'examination_id'=>bin2hex(random_bytes(8)), 'examination_date'=>date('Y-m-d H:i:s'),
                'examination_type'=>'routine','chief_complaint'=>'Synthetic','status'=>'completed',
                'medical_history'=>'Started or stopped medications','health_update_medication_changes'=>1]);
            $ids[] = (int) $this->db->insertID();
        }
        foreach (['put','delete'] as $verb) {
            $check($verb, 'patients/'.$this->patient, 501);
            $check($verb, 'examinations/0', 404);
            $check($verb, 'examinations/'.$ids[1], 404);
            $check($verb, 'examinations/'.$ids[0], 501);
        }
        $key = ['clinic_id'=>$this->clinic,'examination_id'=>$ids[0],'patient_id'=>$this->patient];
        $read = fn() => $this->db->table('examinations')->where(['clinic_id' => $this->clinic, 'id' => $ids[0]])->get()->getRowArray();
        $original = $read();
        $checkHistory = function (int $status) use ($check, $ids, $read, $original): void {
            foreach (['{"health_update_medication_changes":0}', '{"medical_history":""}', '{"medical_history":"Replace"}'] as $body) {
                $check('put', 'examinations/'.$ids[0], $status, $body);
                self::assertSame($original, $read());
            }
        };
        // The public resource currently refuses unsigned mutations. Never turn a refusal into an edit.
        $checkHistory(501);
        $this->db->table('examination_note_signatures')->insert($key + ['signed_by_user_id'=>$this->actor,
            'signed_by_name'=>'Synthetic','signed_at'=>date('Y-m-d H:i:s'),'snapshot_json'=>'{}','content_hash'=>hash('sha256','{}')]);
        try {
            $checkHistory(409);
            foreach (['put','delete'] as $verb) {
                $check($verb, 'examinations/'.$ids[0], 409);
            }
        } finally {
            $this->db->table('examination_note_signatures')->where($key)->delete();
        }
    }

    public function testContractDraftAndBaselineFailureAreAtomic(): void
    {
        $this->grantPermission('patients','edit');
        $this->login();
        $this->db->table('plans')->where('id',$this->plan)->update(['features_json'=>'{"contracts":{"enabled":true}}']);
        $tables = ['treatment_contract_items','treatment_contract_odontogram_snapshots',
            'treatment_contracts','patient_odontogram_snapshots','odontograms'];
        $counts = function () use ($tables) {
            return array_map(fn($table) => $this->db->table($table)->where('clinic_id',$this->clinic)->countAllResults(), $tables);
        };
        $save = fn() => $this->postWithCsrf('/contracts/create/'.$this->patient, [
            'items'=>[['description'=>'Synthetic','qty'=>1,'price'=>5]],'odontogram_json'=>'[]', 'draft_complete'=>'1',
        ])->assertRedirect();
        try {
            $save();
            self::assertSame([1,1,1,0,0], $counts());
            $chart = new \App\Models\OdontogramModel();
            self::assertNotFalse($chart->updateToothCondition($this->patient, 1,
                ['condition_type'=>'healthy','created_by'=>$this->actor, 'tooth_revision'=>\App\Services\OdontogramReview::revisions($this->clinic, $this->patient, null, [])[1]]));
            $save();
            self::assertSame([2,2,2,1,1], $counts());
            $this->db->table('odontograms')->where('clinic_id',$this->clinic)->update(['tooth_number'=>33]);
            $save();
            self::assertSame([2,2,2,1,1], $counts());
            self::assertSame(2, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
                'action'=>'contract_create'])->countAllResults());
        } finally {
            foreach ($tables as $table) {
                $this->db->table($table)->where('clinic_id',$this->clinic)->delete();
            }
        }
    }

    public function testUnsignedAgreementPreservesFrozenPlanAndRejectsStaleEdits(): void
    {
        $this->grantPermission('patients','edit');
        $this->grantPermission('patients','view');
        $this->login();
        $this->db->table('plans')->where('id',$this->plan)->update(['features_json'=>'{"contracts":{"enabled":true}}']);
        $contracts = 'treatment_contracts';
        $items = 'treatment_contract_items';
        $snapshots = 'treatment_contract_odontogram_snapshots';
        $scope = ['clinic_id'=>$this->clinic];
        $headers = ['X-Requested-With'=>'XMLHttpRequest', 'X-Studio-Draft'=>'1'];
        $row = ['code'=>'TEST', 'tooth'=>'9', 'description'=>'Synthetic', 'qty'=>'2', 'price'=>'5.10'];
        $cost = "Term 0\r\nتفاصيل &";
        $create = [
            'items'=>[$row, $row], 'total_cost'=>'19.99', 'currency'=>'ILS', 'cost_details'=>$cost, 'duration_plan'=>'0',
            'notes'=>'Before', 'odontogram_json'=>'[]', 'odontogram_svg'=>'<svg xmlns="http://www.w3.org/2000/svg"><title>Frozen</title></svg>',
        ];
        try {
            $this->postWithCsrf('/contracts/create/'.$this->patient, ['items'=>array_fill(0, 166, $row)], $headers)
                ->assertStatus(422);
            self::assertSame(0, $this->db->table($contracts)->where($scope)->countAllResults());
            $this->postWithCsrf('/contracts/create/'.$this->patient, $create + ['draft_complete'=>'1'], $headers)->assertStatus(200);
            $initial = $this->db->table($contracts)->where($scope)->get()->getRowArray();
            $id = (int) $initial['id'];
            $current = $scope + ['contract_id'=>$id];
            $lines = fn() => $this->db->table($items)->where($current)->orderBy('id')->get()->getResultArray();
            $frozen = fn() => $this->db->table($snapshots)->where($current)->get()->getRowArray();
            $record = fn() => $this->db->table($contracts)->where($scope + ['id'=>$id])->get()->getRowArray();
            $proof = $frozen();
            $ids = $lines();
            self::assertSame('[]', $proof['data_snapshot_json']);
            self::assertNotEmpty($proof['svg_snapshot']);
            self::assertCount(2, $ids);
            $revision = function () use ($id) {
                $page = $this->withSession(session()->get())->get("/contracts/$id/edit");
                $page->assertStatus(200);
                self::assertSame(1, preg_match('/name="draft_revision" value="([a-f0-9]{64})"/', (string) $page->response()->getBody(), $m));
                return $m[1];
            };
            $reviewRemoval = function () use ($id): string {
                $page = $this->withSession(session()->get())->withHeaders([])->get("/contracts/$id?review=delete");
                $page->assertStatus(200);
                $html = (string) $page->response()->getBody();
                self::assertStringContainsString('name="rendered_context" value="'.\App\Libraries\StudioContext::marker().'"', $html);
                self::assertSame(1, preg_match('/name="record_revision" value="([a-f0-9]{64})"/', $html, $m));
                return $m[1];
            };
            $rejectRemoval = function (string $reviewed) use ($id, $headers, $record, $lines, $frozen) {
                $before = [$record(), $lines(), $frozen()];
                $this->postWithCsrf("/contracts/$id/delete", [
                    'record_revision'=>$reviewed, 'rendered_context'=>\App\Libraries\StudioContext::marker(),
                ], $headers)->assertStatus(409);
                self::assertSame($before, [$record(), $lines(), $frozen()]);
            };
            $prior = $reviewRemoval();
            $this->postWithCsrf("/contracts/$id/delete", ['record_revision'=>$prior], $headers)->assertStatus(403);
            $beforeSwitch = \App\Libraries\StudioContext::marker();
            session()->set('user_id', $this->providers[0]);
            $otherOperator = \App\Libraries\StudioContext::marker();
            session()->set('user_id', $this->actor);
            self::assertNotSame($beforeSwitch, $otherOperator);
            $this->postWithCsrf("/contracts/$id/delete", [
                'record_revision'=>$prior, 'rendered_context'=>$otherOperator,
            ])->assertRedirectTo(base_url("contracts/$id"));
            self::assertSame($initial, $record());
            self::assertSame($ids, $lines());
            self::assertSame($proof, $frozen());
            $rejectRemoval('');
            $edit = ['items'=>[['id'=>$ids[0]['id']] + $row, ['id'=>$ids[1]['id']] + $row],
                'draft_revision'=>$revision(), 'notes'=>'After'];
            $path = "/contracts/$id/update";
            $this->postWithCsrf($path, $edit, $headers)->assertStatus(422);
            $edit['draft_complete'] = '1';
            $legacy = json_encode([['tooth_number'=>9, 'condition_type'=>'other']]);
            $this->postWithCsrf($path, ['odontogram_json'=>$legacy] + $edit, $headers)->assertStatus(409);
            self::assertSame($initial, $record());
            self::assertSame($proof, $frozen());
            self::assertSame($ids, $lines());
            foreach (['qty'=>'1.5', 'price'=>'1.501'] as $key=>$value) {
                $invalid = $edit;
                $invalid['items'][0][$key] = $value;
                $reply = $this->postWithCsrf($path, $invalid, $headers);
                $reply->assertStatus(422);
                $reply->assertJSONFragment(['saved'=>false, 'field'=>'contract-0-' . $key]);
                self::assertSame($initial, $record());
                self::assertSame($ids, $lines());
            }
            $edit['items'][0]['qty'] = '2.0';
            $this->postWithCsrf($path, ['total_cost'=>'12.345'] + $edit, $headers)->assertStatus(422);
            self::assertSame($initial, $record());
            $this->postWithCsrf($path, $edit, $headers)->assertStatus(200);
            $updated = $record();
            self::assertSame('After', $updated['notes']);
            $rejectRemoval($prior);
            $beforeChart = $reviewRemoval();
            foreach (['cost_details','duration_plan','currency','total_cost','patient_id','status','signed_at'] as $key) {
                self::assertSame($initial[$key], $updated[$key], $key);
            }
            self::assertSame($cost, $updated['cost_details']);
            self::assertSame($proof, $frozen());
            self::assertSame($ids, $lines());
            $this->postWithCsrf($path, ['notes'=>'Stale'] + $edit, $headers)->assertStatus(409);
            $edit['draft_revision'] = $revision();
            $this->postWithCsrf($path, ['items'=>[$edit['items'][0]]] + $edit, $headers)->assertStatus(409);
            $tooth = ['tooth_number'=>9, 'condition_type'=>'other', 'treatment_status'=>'pending',
                'condition_description'=>'Synthetic', 'treatment_notes'=>'Uncertain snapshot text'];
            $change = ['changed_teeth'=>json_encode([$tooth])] + $edit;
            $this->postWithCsrf($path, $change, $headers)->assertStatus(422);
            self::assertSame($proof, $frozen());
            self::assertSame($ids, $lines());
            self::assertSame($updated, $record());
            $this->postWithCsrf($path, $change + ['replace_drawing'=>'1'], $headers)->assertStatus(200);
            $frozenTeeth = json_decode($frozen()['data_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(1, $frozenTeeth);
            ksort($tooth);
            ksort($frozenTeeth[0]);
            self::assertSame([$tooth], $frozenTeeth);
            self::assertNull($frozen()['svg_snapshot']);
            $rejectRemoval($beforeChart);
            $beforeDuplicate = $reviewRemoval();
            self::assertSame($ids, $lines());
            self::assertSame(0, $this->db->table('treatment_contract_signatures')->where($current)->countAllResults());
            // A draft must never show one of two conflicting charts as authoritative on paper.
            self::assertTrue($this->db->table($snapshots)->insert($current + [
                'data_snapshot_json'=>'[]', 'svg_snapshot'=>$proof['svg_snapshot'],
            ]));
            $duplicate = $this->db->insertID();
            $rejectRemoval($beforeDuplicate);
            $print = $this->withSession(session()->get())->withHeaders([])->get("/contracts/$id/print");
            $print->assertStatus(200);
            $copy = (string) $print->response()->getBody();
            self::assertStringContainsString(esc(lang('Studio.cbIncompleteRecord')), $copy);
            self::assertStringNotContainsString('data:image/svg+xml;base64,', $copy);
            self::assertStringNotContainsString(esc($tooth['treatment_notes']), $copy);
            self::assertTrue($this->db->table($snapshots)->where($current + ['id'=>$duplicate])->delete());
            // An item-only change is significant even when the header and chart are unchanged.
            $line = $current + ['id'=>$ids[0]['id']];
            $this->db->table($items)->where($line)->update(['description'=>'Second operator']);
            $rejectRemoval($beforeDuplicate);
            $this->db->table($items)->where($line)->update(['description'=>$ids[0]['description']]);
            // Only a fresh native confirmation can remove the reviewed draft and its children.
            $this->postWithCsrf('/contracts/create/'.$this->patient, $create + ['draft_complete'=>'1'], $headers)->assertOK();
            $freshId = (int) $this->db->table($contracts)->where($scope)->orderBy('id','DESC')->get()->getRow('id');
            self::assertNotSame($id, $freshId);
            $reviewed = $this->withSession(session()->get())->withHeaders([])->get("/contracts/$freshId?review=delete");
            $fields = [];
            foreach (['rendered_context','record_revision'] as $name) {
                self::assertSame(1, preg_match('/name="'.$name.'" value="([a-f0-9]{64})"/', (string) $reviewed->response()->getBody(), $m));
                $fields[$name] = $m[1];
            }
            $this->postWithCsrf("/contracts/$freshId/delete", $fields)->assertRedirectTo(base_url("patient/$this->patient?tab=contracts"));
            foreach ([$contracts,$items,$snapshots] as $table) {
                $key = $table === $contracts ? 'id' : 'contract_id';
                // Only contracts and lines have soft deletes. Frozen drawing snapshots are removed directly.
                $query = $this->db->table($table)->where($scope + [$key=>$freshId]);
                if ($table !== $snapshots) $query->where('deleted_at', null);
                self::assertSame(0, $query->countAllResults(), $table);
            }
            self::assertSame($ids, $lines());
            $this->revokePermission('patients','view');
            $this->revokePermission('examinations','view');
            $this->login();
            $page = $this->withSession(session()->get())->get("/contracts/$id/edit");
            $page->assertStatus(200);
            $html = (string) $page->response()->getBody();
            self::assertStringNotContainsString('href="'.base_url("patient/$this->patient").'"', $html);
            $edit['draft_revision'] = $revision();
            $this->postWithCsrf($path, ['notes'=>'Editor'] + $edit, $headers)->assertStatus(200);
            self::assertSame('Editor', $record()['notes']);
            $this->db->table($snapshots)->where($current)->delete();
            $orphan = $this->withSession(session()->get())->get("/contracts/$id/edit");
            $orphan->assertStatus(200);
            self::assertStringNotContainsString('id="contractForm"', (string) $orphan->response()->getBody());
            $this->postWithCsrf($path, $edit, $headers)->assertStatus(409);
            self::assertSame('Editor', $record()['notes']);
            self::assertSame($ids, $lines());
        } finally {
            foreach ([$items,$snapshots,$contracts,'patient_odontogram_snapshots'] as $table) {
                $this->db->table($table)->where($scope)->delete();
            }
        }
    }

    public function testWaitingChildRechecksPatientAfterDeletionCommits(): void
    {
        $clinic = $this->clinic;
        $id = $this->patient;
        $ready = tempnam(WRITEPATH, 'patient-wait');
        $worker = null;
        try {
            (new \App\Services\FinancialParentDeletionGuard($this->db))->deletePatient($clinic, $id,
                function () use ($clinic, $id, $ready, &$worker) {
                    $worker = proc_open([PHP_BINARY, ROOTPATH.'tests/_support/patient_waiting_writer.php',
                        (string) $clinic, (string) $id, $ready], [], $pipes, ROOTPATH);
                    self::assertIsResource($worker);
                    $expected = "SELECT id FROM clinics WHERE id = $clinic FOR UPDATE";
                    $deadline = microtime(true) + 5;
                    $matches = 0;
                    do {
                        usleep(20000);
                        $live = array_column($this->db->query('SHOW FULL PROCESSLIST')->getResultArray(), 'Info', 'Id');
                        $matches = ($live[(int) file_get_contents($ready)] ?? '') === $expected ? $matches + 1 : 0;
                    } while ($matches < 2 && microtime(true) < $deadline);
                    self::assertSame(2, $matches);
                    return $this->db->table('patients')->where(['clinic_id'=>$clinic,'id'=>$id])->delete()
                        && (new \App\Services\ActivityLogger())->logPatientActivity('delete', $id);
                });
            self::assertSame(0, proc_close($worker));
            self::assertSame(0, $this->db->table('odontograms')->where(['clinic_id'=>$clinic,'patient_id'=>$id])->countAllResults());
        } finally {
            if (is_resource($worker)) proc_close($worker);
            unlink($ready);
        }
    }

    public function testWriteAndDeletionSerializeInBothOrders(): void
    {
        $clinic = $this->clinic;
        $id = $this->patient;
        $guard = new \App\Services\FinancialParentDeletionGuard($this->db);
        // Hold the winner inside its transaction. A second independent connection
        // must encounter lock timeout, then revalidate on a fresh attempt.
        $blocked = function (bool $writerFirst) use ($clinic, $id) {
            $other = \Config\Database::connect('tests', false);
            $other->query('SET SESSION innodb_lock_wait_timeout = 0');
            $other->transException(true);

            try {
                $unexpected = static fn() => self::fail('Contender reached write callback');
                if ($writerFirst) {
                    (new \App\Services\FinancialParentDeletionGuard($other))->deletePatient($clinic, $id, $unexpected);
                } else {
                    \App\Services\PatientWriteLock::run($other, $clinic, $id, $unexpected);
                }
                self::fail('Contender did not wait for lock');
            } catch (\Throwable $e) {
                self::assertStringContainsString("Lock wait timeout", $e->getMessage());
                self::assertSame(0, $other->transDepth);
            } finally {
                $other->close();
            }
        };
        $key = ['clinic_id'=>$clinic,'patient_id'=>$id];
        try {
            \App\Services\PatientWriteLock::run($this->db, $clinic, $id, function () use ($blocked, $key) {
                $blocked(true);
                return $this->db->table('odontograms')->insert($key + [
                    'tooth_number'=>1, 'tooth_position'=>'upper_right', 'condition_type'=>'healthy',
                ]);
            });
            try {
                $guard->deletePatient($clinic, $id, fn() => self::fail('Delete callback reached'));
                self::fail('Expected conflict');
            } catch (\App\Services\FinancialParentHasHistoryException $e) {
                self::assertSame(1, $this->db->table('odontograms')->where($key)->countAllResults());
            }
        } finally {
            $this->db->table('odontograms')->where($key)->delete();
        }
        try {
            $guard->deletePatient($clinic, $id, function () use ($clinic, $id) {
                $this->db->table('patients')->where(['clinic_id'=>$clinic,'id'=>$id])->delete();
                return false;
            });
            self::fail('Deletion without audit committed');
        } catch (\RuntimeException $e) {
            self::assertSame(1, $this->db->table('patients')->where('id',$id)->countAllResults());
        }
        $guard->deletePatient($clinic, $id, function () use ($blocked, $clinic, $id) {
            $blocked(false);
            return $this->db->table('patients')->where(['clinic_id'=>$clinic,'id'=>$id])->delete()
                && (new \App\Services\ActivityLogger())->logPatientActivity('delete', $id);
        });
        self::assertFalse((new \App\Models\OdontogramModel())->updateToothCondition($id, 1,
            ['condition_type'=>'healthy','created_by'=>$this->actor, 'tooth_revision'=>\App\Services\OdontogramReview::revisions($clinic, $id, null, [])[1]]));
        self::assertSame(0, $this->db->table('odontograms')->where($key)->countAllResults());
    }

    private function losePatientCommitAcknowledgement($controller): array
    {
        $db = $this->db;
        $proxy = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $proxy->connID = $db->connID;
        $proxy->method('__get')->willReturnCallback(fn($name) => $db->$name);
        foreach (['transBegin','transStatus','query','table','affectedRows'] as $method) {
            $proxy->method($method)->willReturnCallback(fn(...$args) => $db->$method(...$args));
        }
        $proxy->expects(self::once())->method('transCommit')->willReturnCallback(static function () use ($db) {
            self::assertTrue($db->transCommit());
            throw new \RuntimeException('Lost acknowledgement');
        });
        $model = (new \ReflectionProperty($controller,'patientModel'))->getValue($controller);
        $connection = new \ReflectionProperty($model,'db');
        $connection->setValue($model,$proxy);
        return [$connection,$model,$db];
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    public function testUnconfirmedDemographicSaveRequiresVerification(string $locale): void
    {
        $this->login($locale);
        service('language')->setLocale($locale);
        $data = ['first_name'=>'Synthetic','last_name'=>'Patient','phone'=>'0598765432',
            'gender'=>'male','date_of_birth'=>'1990-01-01'];
        $patient = (new \App\Models\PatientModel($this->db))->findByClinic($this->clinic, $this->patient);
        $data['record_revision'] = \App\Libraries\PatientProfileReview::revision($patient);
        $data['rendered_context'] = \App\Libraries\StudioContext::marker();
        $request = $this->createMock(\CodeIgniter\HTTP\IncomingRequest::class);
        $request->method('getPost')->willReturnCallback(fn($field=null) => $field === null ? $data : ($data[$field] ?? null));
        $controller = new \App\Controllers\Patient();
        (new \ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        $this->losePatientCommitAcknowledgement($controller);
        $response = $controller->update($this->patient);
        self::assertStringEndsWith('/patient/'.$this->patient.'/edit',$response->getHeaderLine('Location'));
        self::assertSame(lang('UI.patientWriteUnconfirmed'),session('error'));
        self::assertSame($data['phone'],$this->db->table('patients')->where('id',$this->patient)->get()->getRow('phone'));
        self::assertSame(1,$this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_type'=>'patient','entity_id'=>$this->patient,'action'=>'update'])->countAllResults());
    }

    public function testFailedActivityRollsBackProfileAndOnlyNewUploadBytes(): void
    {
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"attachments":{"enabled":true}}','limits_json'=>'{"storage_gb":1}',
        ]);
        $file = new class {
            public string $name;
            public int $moves = 0;
            public function isValid() { return true; }
            public function getExtension() { return 'pdf'; }
            public function getMimeType() { return 'application/pdf'; }
            public function getSize() { return 4; }
            public function getRandomName() { return bin2hex(random_bytes(12)).'.pdf'; }
            public function getName() { return $this->name; }
            public function move($dir, $name) {
                $this->moves++;
                $this->name = $name;
                return file_put_contents($dir.'/'.$name, '%PDF') === 4;
            }
        };
        $request = $this->createMock(\CodeIgniter\HTTP\IncomingRequest::class);
        $second = clone $file;
        $request->method('getFileMultiple')->willReturn([$file], [$file,$second], [$file,$second], [$file], [$file], [$file], [$file]);
        $request->method('isAJAX')->willReturn(true);
        $request->method('getPost')->willReturnCallback(fn($field) => match ($field) {
            'category' => 'Consent or External Record',
            'rendered_context' => \App\Libraries\StudioContext::marker(),
            default => null,
        });
        $controller = new \App\Controllers\Patient();
        (new \ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        (new \ReflectionProperty($controller, 'response'))->setValue($controller, \Config\Services::response(null, false));
        $logger = new \ReflectionProperty($controller, 'activityLogger');
        $real = $logger->getValue($controller);
        $dir = WRITEPATH.'uploads/clinic_'.$this->clinic;
        $rows = fn() => $this->db->table('file_attachments')->where('clinic_id',$this->clinic);
        try {
            self::assertSame(200, $controller->uploadAttachment($this->patient)->getStatusCode());
            self::assertSame(1, $file->moves);
            $prior = $dir.'/'.$file->name;
            self::assertSame('Consent or External Record', $rows()->get()->getRow('category'));
            $failure = $this->createMock(\App\Services\ActivityLogger::class);
            $failure->expects(self::exactly(2))->method('logPatientActivity')->willReturnCallback(
                static function (...$arguments) use ($real,$second) {
                    return !$second->moves && $real->logPatientActivity(...$arguments);
                }
            );
            $logger->setValue($controller, $failure);
            self::assertSame(400, $controller->uploadAttachment($this->patient)->getStatusCode());
            self::assertSame(2, $file->moves);
            self::assertSame(1, $second->moves);
            self::assertFileDoesNotExist($dir.'/'.$second->name);
            self::assertFileDoesNotExist($dir.'/'.$file->name);
            self::assertSame('%PDF', file_get_contents($prior));
            self::assertSame(1, $rows()->countAllResults());
            self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
                'action'=>'attachment_upload'])->countAllResults());

            $storage = new \App\Services\StorageService();
            $outside = WRITEPATH.bin2hex(random_bytes(8));
            mkdir($outside,0700);
            $link = $outside.'-link';
            symlink($outside,$link);
            try {
                (new \ReflectionProperty($storage,'basePath'))->setValue($storage,$link);
                $storage->store($file,$this->clinic,'patient',$this->patient,'attachment');
                self::fail('Symlink accepted');
            } catch (\RuntimeException $e) {
                self::assertSame('Export directory unavailable.', $e->getMessage());
                self::assertSame(['.','..'],scandir($outside));
            } finally {
                unlink($link);
                rmdir($outside);
            }

            $failure = $this->createMock(\App\Services\ActivityLogger::class);
            $failure->method('logPatientActivity')->willReturnCallback(static function () use ($dir,$file,$second) {
                if ($second->moves === 1) return true;
                unlink($dir.'/'.$file->name);
                file_put_contents($dir.'/'.$file->name,'replacement');
                return false;
            });
            $logger->setValue($controller,$failure);
            self::assertSame(400,$controller->uploadAttachment($this->patient)->getStatusCode());
            self::assertSame('replacement',file_get_contents($dir.'/'.$file->name));
            self::assertFileDoesNotExist($dir.'/'.$second->name);
            unlink($dir.'/'.$file->name);

            $failure = $this->createMock(\App\Services\ActivityLogger::class);
            $failure->method('logPatientActivity')->willReturnCallback(static function () use ($dir) {
                rename($dir,$dir.'-held');
                symlink($dir.'-held',$dir);
                return false;
            });
            $logger->setValue($controller,$failure);
            try {
                self::assertSame(400,$controller->uploadAttachment($this->patient)->getStatusCode());
                self::assertFileExists($dir.'-held/'.$file->name);
            } finally {
                if (is_link($dir)) unlink($dir);
                if (is_dir($dir.'-held')) rename($dir.'-held',$dir);
            }
            unlink($dir.'/'.$file->name);

            $service = (new \ReflectionProperty($controller,'storageService'))->getValue($controller);
            $property = new \ReflectionProperty($service,'attachmentModel');
            $original = $property->getValue($service);
            $broken = $this->createMock(\App\Models\FileAttachmentModel::class);
            $broken->expects(self::once())->method('insert')->willThrowException(new \RuntimeException('metadata'));
            $property->setValue($service,$broken);
            try {
                self::assertSame(400,$controller->uploadAttachment($this->patient)->getStatusCode());
                self::assertFileDoesNotExist($dir.'/'.$file->name);
            } finally {
                $property->setValue($service,$original);
            }

            $failure = $this->createMock(\App\Services\ActivityLogger::class);
            $failure->method('logPatientActivity')->willReturnCallback(function () {
                $this->db->transBegin();
                return false;
            });
            $logger->setValue($controller,$failure);
            try {
                self::assertSame(409,$controller->uploadAttachment($this->patient)->getStatusCode());
                self::assertSame(2,$this->db->transDepth);
                self::assertFileExists($dir.'/'.$file->name);
            } finally {
                while ($this->db->transDepth && $this->db->transRollback()) {}
            }
            unlink($dir.'/'.$file->name);
            self::assertSame('%PDF',file_get_contents($prior));

            // Real database commit followed by loss of acknowledgement at the transaction boundary.
            $logger->setValue($controller,$real);
            [$connection,$model,$db] = $this->losePatientCommitAcknowledgement($controller);
            try {
                $response = $controller->uploadAttachment($this->patient);
                self::assertSame(409,$response->getStatusCode());
                $message = json_decode($response->getJSON(),true)['message'];
                self::assertMatchesRegularExpression('/[a-f0-9]{24}/',$message);
                self::assertStringNotContainsString($file->name,$message);
                self::assertSame(2,$rows()->countAllResults());
                self::assertSame('%PDF',file_get_contents($dir.'/'.$file->name));
            } finally {
                $connection->setValue($model,$db);
            }
        } finally {
            $logger->setValue($controller, $real);
            foreach ($rows()->get()->getResultArray() as $row) {
                if (preg_match('/^[0-9a-f]{24}\.pdf$/D', $row['file_name'])) {
                    @unlink($dir.'/'.$row['file_name']);
                }
            }
            $rows()->delete();
        }
        $read = fn() => $this->db->table('patients')->where('id',$this->patient)->get()->getRowArray();
        $before = $read();
        try {
            \App\Services\PatientWriteLock::run($this->db, $this->clinic, $this->patient, function () {
                $this->db->table('patients')->where('id',$this->patient)->update(['phone'=>'0591234567']);
                return false;
            });
            self::fail('Failed write committed');
        } catch (\DomainException $e) {
            self::assertSame($before, $read());
        }
    }

    public function testUnlinkedExaminationRequiresPatientAndAudit(): void
    {
        $this->grantPermission('examinations','create');
        $this->login();
        $data = ['patient_id'=>(string)$this->patient,'examination_date'=>'2026-12-01',
            'examination_type'=>'initial','chief_complaint'=>'A'.str_repeat('أ', 55),'treating_user_id'=>(string)$this->providers[0]];
        $this->postWithCsrf('/examination/store', $data)->assertRedirect();
        $rows = fn() => $this->db->table('examinations')->where('clinic_id', $this->clinic)->get()->getResultArray();
        $before = $rows();
        self::assertCount(1, $before);
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_type'=>'examination','entity_id'=>$before[0]['id'],'action'=>'create'])->countAllResults());
        $context = new \App\Services\ClinicalAppointmentContextService($this->db);
        self::assertFalse($context->insert(new \App\Models\ExaminationModel(), $this->clinic,
            $data + ['created_by'=>$this->actor,'status'=>'pending'], null, $data, null, static fn() => false));
        self::assertSame($before, $rows());
    }

    public function testPrescriptionReassignmentChecksBothPatientsAndAudit(): void
    {
        $ids = [];
        foreach ([$this->clinic, $this->otherClinic] as $clinic) {
            $this->db->table('patients')->insert(['clinic_id'=>$clinic,'patient_id'=>bin2hex(random_bytes(6)),
                'first_name'=>'Synthetic','last_name'=>'Other','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
            $ids[] = (int)$this->db->insertID();
        }
        $model = new \App\Models\PrescriptionModel($this->db);
        $service = new \App\Services\ClinicalAppointmentContextService($this->db);
        try {
            $id = $service->insert($model, $this->clinic, [
                'patient_id'=>$this->patient, 'created_by'=>$this->actor, 'prescribed_date'=>date('Y-m-d'),
                'expiry_date'=>date('Y-m-d', strtotime('+7 days')),
                'medication_name'=>'Synthetic', 'dosage'=>'Test', 'frequency'=>'Test', 'duration'=>'Test',
                'instructions'=>'Synthetic instructions', 'status'=>'active',
            ], null, ['treating_user_id'=>$this->providers[0]]);
            self::assertGreaterThan(0, $id, json_encode($model->errors()));
            $review = ['record_revision'=>$model::editRevision($model->find($id))];
            $owner = fn() => (int)$this->db->table('prescriptions')->where('id',$id)->get()->getRow('patient_id');
            foreach ([$ids[1], $ids[0]] as $patient) {
                try {
                    $model->updateForPatient($this->clinic, $id, ['patient_id'=>$patient], $review,
                        fn() => $patient === $ids[1] ? self::fail('Foreign patient reached audit') : false);
                    self::fail('Unexpected reassignment');
                } catch (\DomainException $e) {
                    self::assertSame($this->patient, $owner());
                }
            }
            self::assertTrue($model->updateForPatient($this->clinic, $id, ['patient_id'=>$ids[0]], $review,
                fn($id) => (new \App\Services\ActivityLogger())->logPrescriptionActivity('update', $id)));
            self::assertSame($ids[0], $owner());
        } finally {
            $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->delete();
        }
    }
}
