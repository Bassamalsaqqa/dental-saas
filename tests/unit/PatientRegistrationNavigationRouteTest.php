<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\FormRetry;
use App\Libraries\StudioContext;
use App\Models\IonAuthModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

/** SQL-backed registered-route tests; run only through the guarded isolated test runner. */
final class PatientRegistrationNavigationRouteTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected $db;
    private array $createdUsers = [];
    private array $createdClinics = [];
    private array $createdMemberships = [];
    private array $createdPlans = [];
    private array $createdSubscriptions = [];
    private array $createdRoles = [];
    private array $createdPermissions = [];
    private array $createdRolePermissions = [];
    private array $createdPatients = [];

    protected function setUp(): void
    {
        $config = new \Config\Database();
        $errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default);
        if ($errors || $config->defaultGroup !== 'tests') {
            throw new \RuntimeException('Isolated tests configuration required.');
        }
        $db = \Config\Database::connect('tests');
        $liveErrors = \Scripts\TestDatabasePreflight::validateLiveConnection($db);
        if ($liveErrors) throw new \RuntimeException(implode('; ', $liveErrors));
        $ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
        if (!$db->tableExists('_test_db_marker') || !$ownership['allowed']) {
            throw new \RuntimeException($ownership['reason']);
        }
        parent::setUp();
        $this->db = \Config\Database::connect('tests');
        $this->withGuestSession();
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            if ($this->createdUsers !== []) {
                $this->db->table('api_tokens')->whereIn('user_id', $this->createdUsers)->delete();
                $this->db->table('activity_logs')->whereIn('user_id', $this->createdUsers)->delete();
            }
            // A failed assertion may precede recording the newly inserted patient ID.
            if ($this->createdClinics !== []) {
                $this->db->table('patients')->whereIn('clinic_id', $this->createdClinics)->delete();
            }
            $this->deleteRows('patients', $this->createdPatients);
            $this->deleteRows('clinic_subscriptions', $this->createdSubscriptions);
            $this->deleteRows('clinic_users', $this->createdMemberships);
            $this->deleteRows('role_permissions', $this->createdRolePermissions);
            $this->deleteRows('plans', $this->createdPlans);
            $this->deleteRows('clinics', $this->createdClinics);
            $this->deleteRows('users', $this->createdUsers);
            $this->deleteRows('roles', $this->createdRoles);
            $this->deleteRows('permissions', $this->createdPermissions);
        }

        $this->withGuestSession();
        parent::tearDown();
    }

    private function retryToken($response, string $path = 'patient/create'): string
    {
        $response->assertStatus(302);
        $url = (string) $response->getRedirectUrl();
        $this->assertMatchesRegularExpression('#^' . preg_quote(base_url($path), '#') . '\?retry=([a-f0-9]{32})$#D', $url);
        $this->assertNull(session('error'));
        $this->assertNull(session('errors'));
        $this->assertNull(session('_ci_old_input'));
        $this->assertNull(session('patient_intake_retry'));
        return substr($url, -32);
    }

    private function assertRegistrationRetryUnavailable(string $token): void
    {
        try {
            $this->withSession()->withHeaders([])->get('/patient/create?retry=' . $token)->assertStatus(404);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    public function testIntakeCannotFollowTheOperatorToAnotherClinic(): void
    {
        [$user, $first, $role] = $this->createTenantFixture();
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $first, 'active_clinic_membership_id' => $this->createdMemberships[0],
        ]);
        $original = StudioContext::marker();
        $second = $this->createClinic('active');
        $membership = $this->createMembership($user['id'], $second, $role);
        $this->createSubscription($second, $this->createPlan(), 'active');
        $active = ['active_clinic_id' => $second, 'active_clinic_membership_id' => $membership];
        $this->withLoggedInSession($user, $active);
        $current = StudioContext::marker();
        $this->assertNotSame($original, $current);
        $fields = [
            'first_name' => 'ForeignIntake', 'last_name' => 'Synthetic', 'phone' => '0598123456',
            'date_of_birth' => '1991-03-22', 'gender' => 'female', 'review_phone' => '1',
            'confirm_shared_phone' => '0598123456', 'return_to' => 'appointment/create',
        ];
        $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];
        $header = ['X-Studio-Context' => $current];
        $stale = ['rendered_context' => $original];
        $before = $this->db->table('activity_logs')->where('user_id', $user['id'])->countAllResults();
        foreach ([
            ['/patient/store', $stale, [], 'save_only'],
            ['/patients/store', $stale, [], 'save_and_book'],
            ['/patient/store', [], $header, 'save_only'],
            ['/patient/store', [], $ajax, 'save_only'],
            ['/patient/store', $stale, $ajax + $header, 'save_and_book'],
            ['/patient/store', ['rendered_context' => [$current]], $ajax + $header, 'save_only'],
        ] as [$path, $context, $headers, $action]) {
            $this->withLoggedInSession($user, $active);
            $response = $this->postWithCsrf($path, $fields + $context + ['post_submit_action' => $action], $headers);
            if (isset($headers['X-Requested-With'])) {
                $response->assertStatus(403);
                $json = json_decode((string) $response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertFalse($json['success']);
                $this->assertSame('tenant_context_changed', $json['code']);
                $this->assertArrayNotHasKey('patient_id', $json);
            } else {
                $retry = FormRetry::take(session(), 'patient/create', $this->retryToken($response), false);
                $this->assertSame('Studio.patientIntakeDenied', $retry['message']);
                $this->assertArrayNotHasKey('draft', $retry);
                $this->assertArrayNotHasKey('returnTo', $retry);
            }
            $this->assertNull(session('_ci_old_input'));
            $this->assertNull(session('patient_intake_retry'));
            $this->assertNull(session('errors'));
            $this->assertNull(session('success'));
        }
        $this->assertSame(0, $this->db->table('patients')->whereIn('clinic_id', [$first, $second])->countAllResults());
        $this->assertSame($before, $this->db->table('activity_logs')->where('user_id', $user['id'])->countAllResults());
    }

    public function testInvalidNativeSubmissionReturnsRedirectAndInsertsZeroRows(): void
    {
        [$user, $clinicId] = $this->createTenantFixture();
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $clinicId,
            'logged_in' => true,
        ]);

        $beforeCount = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();

        // Submit form with missing required fields (empty first_name, last_name, phone)
        $invalidPayload = [
            'rendered_context' => StudioContext::marker(),
            'first_name' => '',
            'last_name' => '',
            'phone' => 'invalid-phone',
            'date_of_birth' => 'not-a-date',
            'gender' => '',
            'post_submit_action' => 'save_only',
        ];

        $response = $this->postWithCsrf('/patient/store', $invalidPayload);

        $retry = FormRetry::take(session(), 'patient/create', $this->retryToken($response), false);
        $this->assertSame('UI.validationReviewHighlightedFields', $retry['message']);
        $errors = $retry['errors'];
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('first_name', $errors);
        $this->assertArrayHasKey('last_name', $errors);
        $this->assertArrayHasKey('phone', $errors);

        // Must insert ZERO patient rows
        $afterCount = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
        $this->assertSame($beforeCount, $afterCount, 'Zero patient rows must be inserted on validation failure');
    }

    public function testNativeAndQuickRegistrationRetriesStayInTheirOwnTabs(): void
    {
        [$user, $clinic] = $this->createTenantFixture();
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $clinic, 'active_clinic_membership_id' => $this->createdMemberships[0],
        ]);
        $fields = [
            'rendered_context' => StudioContext::marker(), 'last_name' => 'Synthetic',
            'date_of_birth' => '1993-06-20', 'gender' => 'female', 'review_phone' => '1',
        ];
        $first = $fields + [
            'first_name' => 'FirstTab', 'phone' => 'bad', 'post_submit_action' => 'save_and_book',
            'return_to' => 'appointment/create?date=2027-01-05', 'alert_diabetes' => '1',
            'alert_diabetes_details' => 'FirstDetails', 'confirm_shared_phone' => '0598000000',
        ];
        $second = ['date_of_birth' => '1993-02-30'] + $fields + [
            'source_modal' => 'patient_quick_create', 'first_name' => 'SecondTab',
            'phone' => '0598000000', 'email' => 'invalid-email', 'insurance_number' => 'SecondPolicy',
            'return_to' => 'dashboard', 'post_submit_action' => 'save_only',
        ];
        $one = $this->retryToken($this->postWithCsrf('/patient/store', $first));
        $this->withSession();
        $two = $this->retryToken($this->postWithCsrf('/patients/store', $second, ['Referer' => base_url('finance')]));
        $this->assertNotSame($one, $two);

        // Keep the entire session, including tempdata, across each simulated tab.
        session()->set([
            'error' => 'OtherFailure', 'errors' => ['phone' => 'OtherPhoneError'],
            '_ci_old_input' => ['post' => ['first_name' => 'OtherDraft']],
        ]);
        $open = function (string $query = ''): string {
            $page = $this->withSession()->withHeaders([])->get('/patient/create' . $query);
            $page->assertOK();
            $body = html_entity_decode((string) $page->getBody(), ENT_QUOTES | ENT_HTML5);
            foreach (['OtherFailure', 'OtherPhoneError', 'OtherDraft'] as $other) {
                $this->assertStringNotContainsString($other, $body);
            }
            return $body;
        };
        $clean = $open();
        $this->assertStringNotContainsString('FirstTab', $clean);
        $this->assertStringNotContainsString('SecondTab', $clean);
        $this->assertStringNotContainsString('id="form-error-title"', $clean);

        $quick = $open('?retry=' . $two . '&return_to=patients');
        foreach (['SecondTab', 'SecondPolicy', '1993-02-30', 'invalid-email', 'id="email-error"', 'name="return_to" value="dashboard"'] as $value) {
            $this->assertStringContainsString($value, $quick);
        }
        $this->assertStringNotContainsString('FirstTab', $quick);
        $this->assertStringNotContainsString('id="phone-error"', $quick);

        $native = $open('?retry=' . $one . '&return_to=dashboard&first_name=Override');
        foreach (['FirstTab', 'FirstDetails', '1993-06-20', 'id="phone-error"', 'name="return_to" value="appointment/create?date=2027-01-05"',
            'class="button primary" type="submit" name="post_submit_action" value="save_and_book"'] as $value) {
            $this->assertStringContainsString($value, $native);
        }
        $this->assertStringContainsString('href="' . base_url($first['return_to']) . '" data-form-cancel', $native);
        foreach (['SecondTab', 'SecondPolicy', '0598000000', 'id="email-error"'] as $other) {
            $this->assertStringNotContainsString($other, $native);
        }
        $this->assertSame(0, $this->db->table('patients')->where('clinic_id', $clinic)->countAllResults());
        $this->assertRegistrationRetryUnavailable($one);
        $this->assertRegistrationRetryUnavailable($two);
    }

    public function testRegistrationRetryCannotBeOpenedInAnotherClinic(): void
    {
        [$user, $first, $role] = $this->createTenantFixture();
        $second = $this->createClinic('active');
        $membership = $this->createMembership($user['id'], $second, $role);
        $this->createSubscription($second, $this->createPlan(), 'active');
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $first, 'active_clinic_membership_id' => $this->createdMemberships[0],
        ]);
        $token = $this->retryToken($this->postWithCsrf('/patient/store', [
            'rendered_context' => StudioContext::marker(), 'first_name' => 'OriginalClinic',
            'return_to' => 'https://invalid.example', 'source_modal' => 'patient_quick_create',
        ]));
        $original = $_SESSION;
        session()->set(['active_clinic_id' => $second, 'active_clinic_membership_id' => $membership]);
        $this->assertRegistrationRetryUnavailable($token);
        $_SESSION = $original;
        $retry = FormRetry::take(session(), 'patient/create', $token, false);
        $this->assertSame('OriginalClinic', $retry['draft']['first_name']);
        $this->assertNull($retry['returnTo']);
    }

    public function testValidSaveOnlyCreatesExactlyOnePatientAndRedirects(): void
    {
        [$user, $clinicId] = $this->createTenantFixture();
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $clinicId,
            'logged_in' => true,
        ]);

        $beforeCount = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
        $suffix = bin2hex(random_bytes(3));
        $validPayload = [
            'rendered_context' => StudioContext::marker(),
            'first_name' => 'Synthetic' . $suffix,
            'last_name' => 'SaveOnly' . $suffix,
            'email' => 'saveonly-' . $suffix . '@example.test',
            'phone' => '0599' . random_int(100000, 999999),
            'date_of_birth' => '1990-05-15',
            'gender' => 'male',
            'city' => 'Ramallah',
            'post_submit_action' => 'save_only',
        ];

        $response = $this->postWithCsrf('/patient/store', $validPayload);

        $this->assertTrue($response->isRedirect(), 'Valid save_only submission must redirect');
        $response->assertStatus(302);
        $response->assertSessionHas('success');

        // Verify patient table row count increased by exactly 1
        $afterCount = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
        $this->assertSame($beforeCount + 1, $afterCount, 'Exactly 1 patient row must be created');

        // Verify created record matches submitted intent
        $created = $this->db->table('patients')
            ->where('clinic_id', $clinicId)
            ->where('email', $validPayload['email'])
            ->get()
            ->getRowArray();

        $this->assertNotNull($created, 'Created patient record must exist in database');
        $this->assertSame($validPayload['first_name'], $created['first_name']);
        $this->assertSame($validPayload['last_name'], $created['last_name']);
        $this->assertSame($validPayload['phone'], $created['phone']);
        $this->createdPatients[] = (int) $created['id'];
    }

    public function testValidSaveAndBookCreatesExactlyOnePatientAndRedirectsToAppointmentCreate(): void
    {
        [$user, $clinicId] = $this->createTenantFixture();
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $clinicId,
            'logged_in' => true,
        ]);

        $beforeCount = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
        $suffix = bin2hex(random_bytes(3));
        $validPayload = [
            'rendered_context' => StudioContext::marker(),
            'first_name' => 'Synthetic' . $suffix,
            'last_name' => 'SaveBook' . $suffix,
            'email' => 'savebook-' . $suffix . '@example.test',
            'phone' => '0598' . random_int(100000, 999999),
            'date_of_birth' => '1988-10-20',
            'gender' => 'female',
            'city' => 'Nablus',
            'post_submit_action' => 'save_and_book',
        ];

        $response = $this->postWithCsrf('/patient/store', $validPayload);

        $this->assertTrue($response->isRedirect(), 'Valid save_and_book submission must redirect');
        $response->assertStatus(302);
        $response->assertSessionHas('success');

        // Destination must route to appointment booking for this specific patient
        $created = $this->db->table('patients')
            ->where('clinic_id', $clinicId)
            ->where('email', $validPayload['email'])
            ->get()
            ->getRowArray();

        $this->assertNotNull($created, 'Created patient record must exist in database');
        $this->createdPatients[] = (int) $created['id'];

        $expectedPatientId = 'patient_id=' . (int) $created['id'];
        $expectedReturnTo = 'return_to=' . urlencode('patient/' . (int) $created['id']);
        $redirectUrl = (string) $response->getRedirectUrl();
        $this->assertStringContainsString('appointment/create', $redirectUrl, 'Must redirect to appointment creation');
        $this->assertStringContainsString($expectedPatientId, $redirectUrl, 'Must include patient_id query param');
        $this->assertStringContainsString($expectedReturnTo, $redirectUrl, 'Must include encoded return_to param');

        $afterCount = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
        $this->assertSame($beforeCount + 1, $afterCount, 'Exactly 1 patient row must be created');

        // A rejected second step must preserve the original registration and its booking draft.
        $this->withLoggedInSession($user, ['active_clinic_id' => $clinicId, 'logged_in' => true]);
        $draft = [
            'rendered_context' => StudioContext::marker(),
            'patient_id' => (string) $created['id'], 'appointment_date' => date('Y-m-d', strtotime('+1 day')),
            'appointment_time' => '10:00', 'duration' => '30', 'appointment_type' => 'consultation',
            'provider_user_id' => (string) $user['id'], 'room_id' => '',
            'source_modal' => 'appointment_quick_create', 'return_to' => 'appointment',
        ];
        $rejected = $this->postWithCsrf('/appointment/store', $draft);
        $token = $this->retryToken($rejected, 'appointment/create');
        $booking = FormRetry::take(session(), 'appointment/create', $token, false);
        $this->assertSame('UI.validationReviewHighlightedFields', $booking['message']);
        $this->assertSame(['room_id'], array_keys($booking['errors']));
        $this->assertSame('appointment', $booking['context']['return_to']);
        foreach (['patient_id', 'appointment_date', 'appointment_time', 'duration', 'appointment_type', 'provider_user_id', 'room_id'] as $field) {
            $this->assertSame($draft[$field], $booking['draft'][$field], $field);
        }
        $this->assertSame(0, $this->db->table('appointments')->where('clinic_id', $clinicId)
            ->where('patient_id', $created['id'])->countAllResults());
        $this->assertSame(1, $this->db->table('patients')->where('clinic_id', $clinicId)
            ->where('id', $created['id'])->where('email', $validPayload['email'])->countAllResults());
    }

    public function testDirectoryRetainsInactivePatientsAndBothPickersPageOnlyActiveMatches(): void
    {
        [$user, $clinic] = $this->createTenantFixture();
        foreach (['A','B','C','D'] as $name) {
            self::assertTrue($this->db->table('patients')->insert([
                'clinic_id'=>$clinic, 'patient_id'=>$name.$clinic, 'first_name'=>$name, 'last_name'=>'Family',
                'phone'=>'059-123-4567', 'date_of_birth'=>'1990-05-15', 'gender'=>'female', 'created_by'=>$user['id'],
                'status'=>$name === 'C' ? 'inactive' : 'active', 'deleted_at'=>$name === 'D' ? date('Y-m-d H:i:s') : null,
            ]));
            $ids[] = (int)$this->db->insertID();
        }
        $ajax = ['X-Requested-With'=>'XMLHttpRequest'];
        $token = (new \App\Models\ApiTokenModel())->generateToken($user['id'], 'picker');
        foreach (['0591234567','٠٥٩١٢٣٤٥٦٧'] as $q) {
            $this->withLoggedInSession($user, ['active_clinic_id'=>$clinic]);
            $response = $this->postWithCsrf('/patient/get-data', [
                'search'=>['value'=>$q], 'start'=>0, 'length'=>1,
            ], $ajax);
            $response->assertOK();
            $page = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([3,3], [$page['recordsTotal'],$page['recordsFiltered']]);
            self::assertSame([$ids[2]], array_map('intval', array_column($page['data'],'id')));
            foreach (['/api/search'=>$ajax, '/api/v1/search'=>['Authorization'=>'Bearer '.$token,'X-Clinic-Id'=>(string)$clinic]] as $path=>$headers) {
                if ($path === '/api/v1/search') $this->withGuestSession();
                foreach ([1,2,3] as $number) {
                    $response = $this->withHeaders($headers)->get($path.'/patients?q='.urlencode($q).'&limit=1&page='.$number);
                    $response->assertOK();
                    $page = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
                    self::assertSame(2, $page['total']);
                    self::assertSame($number === 1, $page['pagination']['more']);
                    self::assertSame($number === 3 ? [] : [$ids[$number-1]], array_map('intval',array_column($page['results'],'id')));
                }
            }
        }
    }

    public function testSharedPhoneNeedsReviewOnlyForAuthorizedIntake(): void
    {
        [$user, $clinicId, $role] = $this->createTenantFixture();
        $phone = '0598' . random_int(100000, 999999);
        $submit = function (string $name, string $confirmation = '', string $action = 'save_only') use ($user, $clinicId, $phone) {
            $this->withLoggedInSession($user, ['active_clinic_id' => $clinicId, 'logged_in' => true]);
            return $this->postWithCsrf('/patient/store', [
                'rendered_context' => StudioContext::marker(),
                'first_name' => $name, 'last_name' => 'Family', 'phone' => $phone,
                'date_of_birth' => '1990-05-15', 'gender' => 'female',
                'review_phone' => '1', 'confirm_shared_phone' => $confirmation,
                'post_submit_action' => $action,
            ]);
        };
        $count = fn () => $this->db->table('patients')->where('clinic_id', $clinicId)
            ->where('phone', $phone)->countAllResults();
        $submit('Hana')->assertSessionHas('success');
        $foreign = $this->createClinic('active');
        $this->assertFalse((new \App\Models\PatientModel())->activePhoneInClinic($foreign, $phone));
        foreach (['', '0590000000'] as $confirmation) {
            $token = $this->retryToken($submit('ليان', $confirmation));
            $retry = FormRetry::take(session(), 'patient/create', $token);
            $this->assertSame(['confirm_shared_phone' => lang('Studio.phoneAlreadyUsed')], $retry['errors']);
            $this->assertSame('ليان', $retry['draft']['first_name']);
            $this->assertArrayNotHasKey('confirm_shared_phone', $retry['draft']);
            $page = $this->withSession()->withHeaders([])->get('/patient/create?retry=' . $retry['languageRetry']);
            $page->assertOK();
            $html = html_entity_decode((string) $page->getBody(), ENT_QUOTES | ENT_HTML5);
            $this->assertStringContainsString('href="#confirm_shared_phone"', $html);
            $this->assertStringContainsString('name="confirm_shared_phone" value="' . $phone . '">', $html);
        }
        $this->assertSame(1, $count());
        $saved = $submit('ليان', $phone, 'save_and_book');
        $saved->assertSessionHas('success');
        $this->assertSame(2, $count());

        $local = $this->db->table('patients')->select('id, patient_id, first_name')
            ->where('clinic_id', $clinicId)->where('phone', $phone)->get()->getResultArray();
        $patients = array_column($local, null, 'first_name');
        $this->assertEqualsCanonicalizing(['Hana', 'ليان'], array_keys($patients));
        $bookedId = (int) $patients['ليان']['id'];
        $saved->assertRedirectTo(base_url("appointment/create?patient_id=$bookedId&return_to=patient/$bookedId"));
        $booking = $this->withLoggedInSession($user, ['active_clinic_id' => $clinicId])->withHeaders([])
            ->get('/appointment/create?' . parse_url($saved->getRedirectUrl(), PHP_URL_QUERY));
        $booking->assertOK();
        $this->assertStringContainsString('name="return_to" value="patient/' . $bookedId . '"',
            html_entity_decode((string) $booking->getBody(), ENT_QUOTES | ENT_HTML5));

        // All three queries also match this other clinic's record.
        $this->assertTrue($this->db->table('patients')->insert([
            'clinic_id' => $foreign, 'patient_id' => 'OTHER' . $foreign,
            'first_name' => 'ليان', 'last_name' => 'Hana', 'phone' => $phone,
            'date_of_birth' => '1990-05-15', 'gender' => 'female', 'status' => 'active', 'created_by' => $user['id'],
        ]));
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        foreach ([['ليان', ['ليان']], ['Han', ['Hana']], [$phone, ['Hana', 'ليان']]] as [$query, $names]) {
            $this->withLoggedInSession($user, ['active_clinic_id' => $clinicId]);
            $directory = $this->postWithCsrf('/patient/get-data', ['search' => ['value' => $query]], $ajax);
            $directory->assertOK();
            $page = json_decode($directory->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(count($names), $page['recordsFiltered'], $query);
            $this->assertCount(count($names), $page['data'], $query);
            $rows = array_column($page['data'], null, 'id');

            $picker = $this->withHeaders($ajax)->get('/api/search/patients?q=' . urlencode($query) . '&limit=5&page=1');
            $picker->assertOK();
            $results = json_decode($picker->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(count($names), $results['total'], $query);
            $this->assertCount(count($names), $results['results'], $query);
            $options = array_column($results['results'], null, 'id');

            foreach ($names as $name) {
                $id = (int) $patients[$name]['id'];
                $this->assertSame("$name Family", $rows[$id]['name'] ?? null, $query);
                $this->assertSame($phone, $rows[$id]['phone']);
                $this->assertSame($patients[$name]['patient_id'], $rows[$id]['patient_id']);
                $this->assertSame("$name Family ($phone)", $options[$id]['text'] ?? null, $query);
                $this->assertSame($patients[$name]['patient_id'], $options[$id]['patient_code']);
            }
        }

        $pending = $this->retryToken($submit('Third'));
        $this->db->table('role_permissions')->where('role_id', $role)
            ->where('permission_id', $this->permissionId('patients', 'view'))->delete();
        $this->assertSame(1, $this->db->affectedRows());
        $page = $this->withSession()->withHeaders([])->get('/patient/create?retry=' . $pending);
        $page->assertOK();
        $this->assertStringNotContainsString('name="confirm_shared_phone"', (string) $page->getBody());
        $this->assertStringNotContainsString('href="#confirm_shared_phone"', (string) $page->getBody());
        $submit('Third')->assertSessionHas('success');
        $this->assertSame(3, $count());
    }

    public function testAssistedCsvRegistrationReconcilesConfirmedPatientsBySourceRow(): void
    {
        [$user, $clinicId] = $this->createTenantFixture();
        $this->withLoggedInSession($user, ['active_clinic_id' => $clinicId]);
        $patients = new \App\Models\PatientModel($this->db);

        // Preview with the existing model rules. Source references stay off the registration form.
        $csv = new \SplFileObject(__DIR__ . '/../_support/fixtures/PatientRegistration.csv');
        $csv->setCsvControl(',', '"', '');
        $header = $csv->fgetcsv();
        $this->assertSame(['source_row', 'first_name', 'last_name', 'phone', 'date_of_birth', 'gender'], $header);
        $rows = $rejected = [];
        while (($fields = $csv->fgetcsv()) !== false) {
            if ($fields === [null]) {
                continue;
            }
            $row = array_combine($header, $fields);
            $source = array_shift($row);
            $this->assertArrayNotHasKey($source, $rows);
            $rows[$source] = $row;
            if (!$patients->validate($row)) {
                $rejected[$source] = array_keys($patients->errors());
            }
        }
        $ready = array_diff_key($rows, $rejected);
        $this->assertSame(['S01', 'S03', 'S05'], array_keys($ready));
        $this->assertSame(['S02' => ['phone'], 'S04' => ['last_name']], $rejected);
        $this->assertSame(0, $patients->countByClinic($clinicId));
        foreach (['first_name', 'last_name', 'phone'] as $field) {
            $this->assertSame($ready['S03'][$field], $ready['S05'][$field]);
        }
        $this->assertNotSame($ready['S03']['date_of_birth'], $ready['S05']['date_of_birth']);

        $submit = function (array $row) use ($user, $clinicId): array {
            $this->withLoggedInSession($user, ['active_clinic_id' => $clinicId]);
            $response = $this->postWithCsrf('/patient/store', $row + ['review_phone' => '1', 'rendered_context' => StudioContext::marker()], [
                'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json',
            ]);
            $response->assertStatus(200);
            return json_decode((string) $response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        };

        // Negative controls check the preview rejections against the registered route.
        foreach ($rejected as $source => $errors) {
            $result = $submit($rows[$source]);
            $this->assertFalse($result['success']);
            $this->assertArrayNotHasKey('patient_id', $result);
            $this->assertSame($errors, array_keys($result['errors']));
        }
        $this->assertSame(0, $patients->countByClinic($clinicId));

        // The operator retains the confirmed IDs for this sheet. No route replay guarantee.
        $confirmed = [];
        foreach ([3, 0] as $expectedCreates) {
            $created = 0;
            foreach ($ready as $source => $row) {
                if (!isset($confirmed[$source])) {
                    $result = $submit($row);
                    if ($source === 'S05') {
                        $this->assertFalse($result['success']);
                        $this->assertSame(['confirm_shared_phone' => lang('Studio.phoneAlreadyUsed')], $result['errors']);
                        $this->assertArrayNotHasKey('patient_id', $result);
                        $this->assertSame(2, $patients->countByClinic($clinicId));
                        // The operator has verified S05 is a separate synthetic person.
                        $result = $submit($row + ['confirm_shared_phone' => $row['phone']]);
                    }
                    $this->assertTrue($result['success'], $source);
                    $this->assertIsInt($result['patient_id']);
                    $this->assertGreaterThan(0, $result['patient_id']);
                    $confirmed[$source] = $result['patient_id'];
                    ++$created;
                }
                $saved = $patients->findByClinic($clinicId, $confirmed[$source]);
                $this->assertNotNull($saved, $source);
                foreach ($row as $field => $value) {
                    $this->assertSame($value, $saved[$field], "$source $field");
                }
            }
            $this->assertSame($expectedCreates, $created);
            $this->assertSame(count($rows), count($rejected) + count(array_unique($confirmed)));
            $this->assertSame(count($confirmed), $patients->countByClinic($clinicId));
        }
    }

    public function testBookingPermissionLossAfterIntake(): void
    {
        $this->assertIntakeHandoff(true, false, 'save_and_book');
    }

    public function testCreateOnlyIntakeAfterPermissionLoss(): void
    {
        $this->assertIntakeHandoff(false, false, 'save_and_book');
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, false, 'save_only'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true, 'save_only'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, 'save_only'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true, 'save_only'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, 'save_and_book'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true, 'save_and_book'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, 'save_and_book'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true, 'save_and_book'])]
    public function testAjaxRegistrationReturnsCurrentHandoffAccess(bool $canView, bool $canBook, string $action): void
    {
        $this->assertIntakeHandoff($canView, $canBook, $action, true);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, 'appointment/create/'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, 'appointments/create'])]
    public function testRegistrationKeepsOnlySchedulePreferences(bool $canView, string $origin): void
    {
        $this->assertIntakeHandoff($canView, true, 'save_and_book', false, $origin
            . '?date=2027-01-03&room_id=8&provider_user_id=17&patient_id=991&notes=earlier&return_to=patient/991');
    }

    public function testStagingDeniedBeforeRegistrationReturnsAnAccessDecision(): void
    {
        [$user, $clinicId, $role] = $this->createTenantFixture();
        $this->withLoggedInSession($user, ['active_clinic_id' => $clinicId, 'logged_in' => true]);
        $this->db->table('role_permissions')->where('role_id', $role)
            ->where('permission_id', $this->permissionId('appointments', 'create'))->delete();
        $this->assertSame(1, $this->db->affectedRows());
        $key = \App\Libraries\PatientRegistrationKey::issue();
        $this->withSession();
        $response = $this->postWithCsrf('/patient/store', [
            'rendered_context' => StudioContext::marker(), 'registration_contract' => 'issued',
            'registration_key' => $key, 'booking_only' => '1',
            'first_name' => 'Synthetic', 'last_name' => 'Reception', 'no_phone' => '1',
        ], ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(0, $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults());
        $response->assertStatus(403);
        $json = json_decode((string) $response->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($json['success']);
        $this->assertSame('booking_access_changed', $json['code']);
        $this->assertArrayNotHasKey('uncertain', $json);
        $this->assertArrayNotHasKey('patient_id', $json);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, false, 'appointment/create'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, 'appointments/create?date=2027-01-03'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true, 'appointments/create?room_id=8'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true, 'appointment/create?date=2027-01-03&room_id=8'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, 'appointment/create/?room_id=8'])]
    public function testSaveOnlyRechecksBookingReturn(bool $canView, bool $canBook, string $origin): void
    {
        $this->assertIntakeHandoff($canView, $canBook, 'save_only', false, $origin);
    }

    private function assertIntakeHandoff(bool $canView, bool $canBook, string $action, bool $ajax = false, string $origin = 'appointment/create'): void
    {
        [$user, $clinicId, $role] = $this->createTenantFixture();
        $this->withLoggedInSession($user, ['active_clinic_id' => $clinicId, 'logged_in' => true]);
        if (!$canBook) {
            $this->db->table('role_permissions')->where('role_id', $role)
                ->where('permission_id', $this->permissionId('appointments', 'create'))->delete();
            $this->assertSame(1, $this->db->affectedRows());
        }
        if (!$canView) {
            $this->db->table('role_permissions')->where('role_id', $role)
                ->where('permission_id', $this->permissionId('patients', 'view'))->delete();
            $this->assertSame(1, $this->db->affectedRows());
        }
        $response = $this->postWithCsrf('/patient/store', [
            'rendered_context' => StudioContext::marker(),
            'first_name' => 'Synthetic', 'last_name' => 'Reception',
            'phone' => '0598' . random_int(100000, 999999),
            'date_of_birth' => '1988-10-20', 'gender' => 'female',
            'post_submit_action' => $action, 'return_to' => $origin,
        ], $ajax ? ['X-Requested-With' => 'XMLHttpRequest'] : []);
        $patients = $this->db->table('patients')->where('clinic_id', $clinicId)->get()->getResultArray();
        $this->assertCount(1, $patients);
        $id = (int) $patients[0]['id'];
        $this->createdPatients[] = $id;
        $this->assertSame(!$canView && $canBook, \App\Libraries\BookingPatient::registeredHere($id));
        if ($ajax) {
            $response->assertOK();
            $json = json_decode((string) $response->getJSON(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($json['success']);
            $this->assertSame($id, $json['patient_id']);
            $this->assertSame($canBook, $json['can_book']);
            $this->assertSame($canView, $json['can_view_patient']);
            return;
        }
        $response->assertStatus(302);
        if (!$canBook) {
            $response->assertSessionHas('success', lang('Studio.noticePatientAddedNoBooking'));
            $destination = $canView ? 'patient/' . $id : 'patient/create';
        } elseif ($action === 'save_and_book') {
            $response->assertSessionHas('success', lang('Studio.noticePatientAddedBook'));
            $destination = 'appointment/create?patient_id=' . $id . '&return_to='
                . ($canView ? 'patient%2F' . $id : 'dashboard') . '&date=2027-01-03&provider_user_id=17&room_id=8';
        } else {
            $response->assertSessionHas('success', lang('Studio.noticePatientAdded'));
            $destination = $origin;
        }
        $this->assertSame(base_url($destination), $response->getRedirectUrl());
        $this->withSession()->withHeaders([])->get('/' . $destination)->assertOK();
    }

    public function testQuickIntakeAjaxValidationFailureReturnsJson(): void
    {
        [$user, $clinicId] = $this->createTenantFixture();
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $clinicId,
            'logged_in' => true,
        ]);

        $security = service('security');
        $securityConfig = config('Security');
        $tokenName = (string) $securityConfig->tokenName;
        $tokenHash = (string) $security->getHash();
        $cookieName = (string) $securityConfig->cookieName;

        // Existing AJAX clients can supply the current header alone.
        $response = $this
            ->withHeaders([
                'X-Studio-Context' => StudioContext::marker(),
                'X-Requested-With' => 'XMLHttpRequest',
                'Accept' => 'application/json',
                'Cookie' => $cookieName . '=' . $tokenHash,
                'X-CSRF-TOKEN' => $tokenHash,
            ])
            ->post('/patient/store', [$tokenName => $tokenHash, 'first_name' => '']);

        $response->assertStatus(200);
        $json = json_decode((string) $response->getJSON(), true);
        $this->assertIsArray($json);
        $this->assertFalse($json['success']);
        $this->assertSame('Validation failed', $json['message']);
        $this->assertArrayHasKey('first_name', $json['errors']);
    }

    public function testAppApiV1ValidationFailureReturns422Json(): void
    {
        [$user, $clinicId] = $this->createTenantFixture();

        // API POST with invalid payload returns 422 Unprocessable Entity
        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinicId])
            ->postWithCsrf('/app-api/v1/patients', [
                'first_name' => 'A',
                'email' => 'not-an-email',
            ]);

        $response->assertStatus(422);
        $json = json_decode((string) $response->getJSON(), true);
        $this->assertIsArray($json);
        $this->assertSame('validation_failed', $json['error']['code'] ?? null);
        $this->assertArrayHasKey('first_name', $json['error']['details']['fields'] ?? []);
        $this->assertArrayHasKey('last_name', $json['error']['details']['fields'] ?? []);
    }

    public function testRequiredAuditWriteFailureRollsBackPatientAndPreventsBookingRedirect(): void
    {
        [$user, $clinicId] = $this->createTenantFixture();
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $clinicId,
            'logged_in' => true,
        ]);

        $beforePatients = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
        $beforeAudits = $this->db->table('activity_logs')->where('clinic_id', $clinicId)->countAllResults();

        $triggerName = 'trg_test_fail_audit_insert_' . bin2hex(random_bytes(3));
        $suffix = bin2hex(random_bytes(3));
        $payload = [
            'rendered_context' => StudioContext::marker(),
            'first_name' => 'AuditFail' . $suffix,
            'last_name' => 'Rollback' . $suffix,
            'email' => 'auditfail-' . $suffix . '@example.test',
            'phone' => '0597' . random_int(100000, 999999),
            'date_of_birth' => '1993-04-10',
            'gender' => 'female',
            'post_submit_action' => 'save_and_book',
        ];

        try {
            $this->db->query(
                "CREATE TRIGGER `{$triggerName}` BEFORE INSERT ON `activity_logs` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SYNTHETIC_AUDIT_WRITE_FAIL'"
            );

            // 1. Native save_and_book submission: must NOT create patient or redirect to booking
            $response = $this->postWithCsrf('/patient/store', $payload);
            $response->assertRedirect();
            $redirectUrl = (string) $response->getRedirectUrl();
            $this->assertStringNotContainsString('appointment/create', $redirectUrl);
            $this->assertNull(session('success'));
            $retry = FormRetry::take(session(), 'patient/create', $this->retryToken($response), false);
            $this->assertSame('UI.patientSaveFailed', $retry['message']);
            $this->assertSame($payload['first_name'], $retry['draft']['first_name']);

            // 2. AJAX quick-intake submission: must return 500 JSON failure without patient_id
            $security = service('security');
            $securityConfig = config('Security');
            $tokenName = (string) $securityConfig->tokenName;
            $tokenHash = (string) $security->getHash();
            $cookieName = (string) $securityConfig->cookieName;

            $ajaxResponse = $this
                ->withHeaders([
                    'X-Requested-With' => 'XMLHttpRequest',
                    'Accept' => 'application/json',
                    'Cookie' => $cookieName . '=' . $tokenHash,
                    'X-CSRF-TOKEN' => $tokenHash,
                ])
                ->post('/patient/store', $payload + [$tokenName => $tokenHash]);

            $ajaxResponse->assertStatus(500);
            $json = json_decode((string) $ajaxResponse->getJSON(), true);
            $this->assertIsArray($json);
            $this->assertFalse($json['success']);
            $this->assertFalse($json['uncertain']);
            $this->assertArrayNotHasKey('patient_id', $json);

            // Real SQL check: zero patients and zero activity logs committed
            $afterPatients = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
            $afterAudits = $this->db->table('activity_logs')->where('clinic_id', $clinicId)->countAllResults();
            $this->assertSame($beforePatients, $afterPatients, 'Patient insert must roll back when required audit write fails');
            $this->assertSame($beforeAudits, $afterAudits, 'Zero audit rows may remain after rollback');
        } finally {
            $this->db->query("DROP TRIGGER IF EXISTS `{$triggerName}`");
        }
    }

    public function testFalseCommitAndRollbackFailureThroughRoutedPatientStoreEmitUncertainWithoutIdOrBooking(): void
    {
        [$user, $clinicId] = $this->createTenantFixture();
        $this->withLoggedInSession($user, [
            'active_clinic_id' => $clinicId,
            'logged_in' => true,
        ]);

        $beforePatients = $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
        $beforeAudits = $this->db->table('activity_logs')->where('clinic_id', $clinicId)->countAllResults();

        $instancesRef = new \ReflectionProperty(\Config\Database::class, 'instances');
        $savedInstances = $instancesRef->getValue(null);
        $testsCfg = (new \Config\Database())->tests;

        $makeFaultyCommitDb = static function (bool $rollbackShouldSucceed) use ($testsCfg) {
            if (!class_exists(FaultyCommitResult::class, false)) {
                class_alias(\CodeIgniter\Database\MySQLi\Result::class, FaultyCommitResult::class);
            }
            if (!class_exists(FaultyCommitBuilder::class, false)) {
                class_alias(\CodeIgniter\Database\MySQLi\Builder::class, FaultyCommitBuilder::class);
            }
            $cfg = $testsCfg;
            $cfg['rollbackOk'] = $rollbackShouldSucceed;
            return new FaultyCommitConnection($cfg);
        };

        $suffix = bin2hex(random_bytes(3));
        $payload = [
            'rendered_context' => StudioContext::marker(),
            'first_name' => 'FalseCommit' . $suffix,
            'last_name' => 'Routed' . $suffix,
            'email' => 'falsecommit-' . $suffix . '@example.test',
            'phone' => '0596' . random_int(100000, 999999),
            'date_of_birth' => '1992-07-19',
            'gender' => 'male',
            'post_submit_action' => 'save_and_book',
        ];

        try {
            // 1. False commit return with clean SQL rollback: routed native save_and_book must NOT advertise ID or booking redirect
            $faultyDb1 = $makeFaultyCommitDb(true);
            $instancesRef->setValue(null, ['tests' => $faultyDb1, 'default' => $faultyDb1]);

            $redirectRes = $this->postWithCsrf('/patient/store', $payload);
            $redirectRes->assertRedirect();
            $this->assertStringNotContainsString('appointment/create', (string) $redirectRes->getRedirectUrl());
            $this->assertNull(session('success'));
            $retry = FormRetry::take(session(), 'patient/create', $this->retryToken($redirectRes), false);
            $this->assertSame('Studio.createUnconfirmed', $retry['message']);
            $this->assertArrayNotHasKey('draft', $retry);
            $this->assertSame([], (session('_ci_old_input')['post'] ?? []));
            $this->assertSame(1, $faultyDb1->commitAttempts);
            $this->assertSame(1, $faultyDb1->rollbackAttempts);
            $faultyDb1->close();

            // Restore live connection to assert zero committed rows in MariaDB
            $instancesRef->setValue(null, $savedInstances);
            $this->assertSame($beforePatients, $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults());
            $this->assertSame($beforeAudits, $this->db->table('activity_logs')->where('clinic_id', $clinicId)->countAllResults());

            // 2. False commit AND failed rollback on routed AJAX request: uncertain=true, no patient_id, HTTP 500
            $faultyDb2 = $makeFaultyCommitDb(false);
            $instancesRef->setValue(null, ['tests' => $faultyDb2, 'default' => $faultyDb2]);

            $security = service('security');
            $securityConfig = config('Security');
            $tokenName = (string) $securityConfig->tokenName;
            $tokenHash = (string) $security->getHash();
            $cookieName = (string) $securityConfig->cookieName;

            $ajaxRes = $this
                ->withHeaders([
                    'X-Requested-With' => 'XMLHttpRequest',
                    'Accept' => 'application/json',
                    'Cookie' => $cookieName . '=' . $tokenHash,
                    'X-CSRF-TOKEN' => $tokenHash,
                ])
                ->post('/patient/store', $payload + [$tokenName => $tokenHash]);

            $ajaxRes->assertStatus(500);
            $json = json_decode((string) $ajaxRes->getJSON(), true);
            $this->assertIsArray($json);
            $this->assertFalse($json['success']);
            $this->assertTrue($json['uncertain']);
            $this->assertSame(lang('Studio.createUnconfirmed'), $json['message']);
            $this->assertArrayNotHasKey('patient_id', $json);
            $this->assertSame(1, $faultyDb2->commitAttempts);
            $this->assertSame(1, $faultyDb2->rollbackAttempts);

            // Clean up any open transaction on $faultyDb2 before closing
            if ($faultyDb2->connID) {
                @$faultyDb2->connID->rollback();
            }
            $faultyDb2->close();
        } finally {
            $instancesRef->setValue(null, $savedInstances);
        }
    }

    private function createTenantFixture(): array
    {
        $user = $this->createUser();
        $clinic = $this->createClinic('active');
        $plan = $this->createPlan();
        $role = $this->createRole();

        // Grant patients:create, patients:view, appointments:create
        $this->assignPermission($role, $this->permissionId('patients', 'create'));
        $this->assignPermission($role, $this->permissionId('patients', 'view'));
        $this->assignPermission($role, $this->permissionId('appointments', 'create'));

        $this->createMembership($user['id'], $clinic, $role);
        $this->createSubscription($clinic, $plan, 'active');

        return [$user, $clinic, $role];
    }

    private function createUser(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $email = 'nav-route-test-' . $suffix . '@example.test';
        $password = (new IonAuthModel())->hashPassword('secret123', $email);

        $this->db->table('users')->insert([
            'ip_address' => '127.0.0.1',
            'username' => $email,
            'password' => $password,
            'email' => $email,
            'active' => 1,
            'first_name' => 'Nav',
            'last_name' => 'Tester',
            'created_on' => time(),
            'last_login' => time(),
        ]);

        $id = (int) $this->db->insertID();
        $this->createdUsers[] = $id;

        return ['id' => $id, 'email' => $email];
    }

    private function createClinic(string $status): int
    {
        $suffix = bin2hex(random_bytes(5));
        $now = date('Y-m-d H:i:s');

        $this->db->table('clinics')->insert([
            'name' => 'Nav Route Clinic ' . $suffix,
            'slug' => 'nav-route-' . $suffix,
            'uuid' => $suffix . '-nav-test',
            'status' => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdClinics[] = $id;

        return $id;
    }

    private function createRole(): int
    {
        $now = date('Y-m-d H:i:s');
        $slug = 'nav-role-' . bin2hex(random_bytes(5));
        $this->db->table('roles')->insert([
            'name' => $slug,
            'slug' => $slug,
            'description' => 'Nav route test role',
            'is_active' => 1,
            'is_system' => 0,
            'is_doctor' => 0,
            'created_by' => 1,
            'created_at' => $now,
            'updated_at' => $now,
            'is_medical' => 0,
            'clinic_id' => null,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdRoles[] = $id;

        return $id;
    }

    private function createMembership(int $userId, int $clinicId, int $roleId): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinicId,
            'user_id' => $userId,
            'role_id' => $roleId,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdMemberships[] = $id;

        return $id;
    }

    private function createPlan(): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('plans')->insert([
            'name' => 'Nav Route Plan ' . bin2hex(random_bytes(4)),
            'status' => 'active',
            'features_json' => json_encode([]),
            'limits_json' => json_encode(['patients_active_max' => 1000]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdPlans[] = $id;

        return $id;
    }

    private function createSubscription(int $clinicId, int $planId, string $status): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clinic_subscriptions')->insert([
            'clinic_id' => $clinicId,
            'plan_id' => $planId,
            'status' => $status,
            'start_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'end_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdSubscriptions[] = $id;

        return $id;
    }

    private function permissionId(string $module, string $action): int
    {
        $row = $this->db->table('permissions')
            ->select('id')
            ->where('module', $module)
            ->where('action', $action)
            ->get()
            ->getRowArray();

        if ($row) {
            return (int) $row['id'];
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('permissions')->insert([
            'module' => $module,
            'action' => $action,
            'name' => $module . ':' . $action,
            'description' => 'Test permission',
            'category' => $module,
            'is_system' => 0,
            'sort_order' => 999,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdPermissions[] = $id;

        return $id;
    }

    private function assignPermission(int $roleId, int $permissionId): int
    {
        $this->db->table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'granted' => 1,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdRolePermissions[] = $id;

        return $id;
    }

    private function withLoggedInSession(array $user, array $extra = []): self
    {
        $values = array_merge([
            'identity' => $user['email'],
            'email' => $user['email'],
            'user_id' => $user['id'],
            'last_check' => time(),
            'global_mode' => false,
            'logged_in' => true,
        ], $extra);

        $_SESSION = $values;
        session()->set($values);

        return $this->withSession($values);
    }

    private function withGuestSession(): self
    {
        $_SESSION = [];
        session()->remove([
            'identity',
            'email',
            'user_id',
            'last_check',
            'global_mode',
            'active_clinic_id',
            'active_clinic_role_id',
            'active_clinic_membership_id',
            'user_permissions',
            'logged_in',
        ]);

        return $this->withSession([]);
    }

    private function postWithCsrf(string $path, array $data, array $headers = [])
    {
        $security = service('security');
        $securityConfig = config('Security');
        $tokenName = (string) $securityConfig->tokenName;
        $tokenHash = (string) $security->getHash();
        $cookieName = (string) $securityConfig->cookieName;

        return $this
            ->withHeaders([
                'Cookie' => $cookieName . '=' . $tokenHash,
                'X-CSRF-TOKEN' => $tokenHash,
            ] + $headers)
            ->post($path, array_merge($data, [$tokenName => $tokenHash]));
    }

    private function deleteRows(string $table, array $ids): void
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
        if ($ids === []) {
            return;
        }

        $this->db->table($table)->whereIn('id', $ids)->delete();
    }
}

final class FaultyCommitConnection extends \CodeIgniter\Database\MySQLi\Connection
{
    public int $commitAttempts = 0;
    public int $rollbackAttempts = 0;
    private bool $rollbackOk;

    public function __construct(array $params)
    {
        $this->rollbackOk = (bool) ($params['rollbackOk'] ?? true);
        unset($params['rollbackOk']);
        parent::__construct($params);
    }

    protected function _transCommit(): bool
    {
        $this->commitAttempts++;
        return false;
    }

    protected function _transRollback(): bool
    {
        $this->rollbackAttempts++;
        if (!$this->rollbackOk) {
            return false;
        }
        return parent::_transRollback();
    }
}
