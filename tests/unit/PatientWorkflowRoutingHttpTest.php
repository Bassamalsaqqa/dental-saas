<?php

declare(strict_types=1);

namespace Tests\Unit;

require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

use Tests\Support\PhaseBFixture;

/**
 * Real registered web routes; executed only against the isolated synthetic target on port 3307.
 */
final class PatientWorkflowRoutingHttpTest extends PhaseBFixture
{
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

    private function postWithCsrf(string $url, array $data = [])
    {
        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();
        return $this->withSession(session()->get())
            ->withHeaders([
                'Cookie' => $config->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash,
            ])
            ->post($url, $data + [$config->tokenName => $hash]);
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
        self::assertSame(4, $result['counts']['treatments']);
        self::assertSame(2, $result['active_treatments']);
        self::assertSame([], $result['latest']);
        self::assertNotEmpty($roster->listForClinic($this->clinic));
        $db->table('clinics')->where('id', $this->clinic)->update(['status'=>'suspended']);
        self::assertSame([], $roster->listForClinic($this->clinic));
        self::assertNull($roster->findBookable($this->clinic, $this->providers[1]));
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
        $this->postWithCsrf("/examination/$id/update", $fields + [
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
        $this->postWithCsrf("/examination/$id/update", [
            'original_patient_id' => (string) $this->patient, 'patient_id' => $other,
            'chief_complaint' => 'Mismatched synthetic complaint',
            'health_update_pregnancy' => '0', 'health_update_details' => '',
        ] + $fields)->assertRedirect();
        self::assertSame($row, $this->db->table('examinations')
            ->where(['clinic_id' => $this->clinic, 'id' => $id])->get()->getRowArray());
        // Verify the locked row also protects against changes after the controller read.
        try {
            (new \App\Services\ExaminationNoteGovernanceService($this->db))->updateUnsignedWithLock(
                $this->clinic, $id, $other, static fn() => throw new \LogicException('Unexpected reassignment')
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
        $this->withSession(session()->get())->get("/examination/$second/edit")->assertOK();
        $invalid = $fields + ['chief_complaint' => 'Short', 'health_update_details' => 'Private draft A',
            'health_update_allergies_reactions' => '1'];
        $return = "patient/{$this->patient}?tab=examinations";
        $rejected = $this->postWithCsrf("/examination/$id/update", $invalid + ['return_to' => $return]);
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
                self::assertStringContainsString('<dt>' . $strings['creator_id'] . '</dt><dd>' . $this->actor . '</dd>', $html);
            }
            self::assertSame((bool) $on, str_contains($html, 'class="clinical-persisted-alert">' . $strings['health_medication_changes'] . '</p>'));
            self::assertFalse(str_contains($html, 'class="clinical-persisted-alert">' . $strings['health_pregnancy'] . '</p>'));
            if ($canArchive) {
                $print = $check($this->postWithCsrf("/examination/$id/print", ['print_request' => bin2hex(random_bytes(16))]));
                foreach (['pregnancy' => false, 'medication_changes' => $on] as $question => $yes) {
                    $pair = '<dt>' . $strings['health_q_' . $question] . '</dt><dd><bdi>' . $strings[$yes ? 'yes' : 'no'] . '</bdi>';
                    self::assertTrue(str_contains($print, $pair), $question);
                }
            }
        };
        foreach ([1, 0] as $on) {
            $this->postWithCsrf("/examination/$id/update", $fields + [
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
        $this->postWithCsrf("/examination/$id/update", [
            'original_patient_id' => (string) $this->patient, 'patient_id' => $other, 'chief_complaint' => $change,
        ] + $fields)->assertRedirect();
        self::assertSame($saved, $readNote());

        $this->postWithCsrf("/examination/$id/clinical-note/sign", ['attest' => '1'])->assertRedirect();
        $signature = $this->db->table('examination_note_signatures')
            ->where(['clinic_id' => $this->clinic, 'examination_id' => $id])->get()->getRowArray();
        self::assertNotEmpty($signature);
        $snapshot = json_decode($signature['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($original, $snapshot['medical_history']);
        self::assertSame(0, (int) $snapshot['health_update_pregnancy']);
        $verifyViews(0);
        self::assertSame($saved, $readNote());

        $this->postWithCsrf("/examination/$second/clinical-note/sign", ['attest' => '1'])->assertRedirect();
        $this->withSession()->get("/examination/$second")->assertOK();
        $privateReason = 'Private amendment for first examination';
        $failed = $this->postWithCsrf("/examination/$id/clinical-note/addendum", [
            'reason' => $privateReason, 'body' => 'ab',
        ]);
        $failed->assertRedirect();
        $retryUrl = $failed->getRedirectUrl();
        self::assertSame("/examination/$id", parse_url($retryUrl, PHP_URL_PATH));
        $retry = parse_url($retryUrl, PHP_URL_QUERY);
        self::assertNotEmpty($retry);
        self::assertStringNotContainsString($privateReason, urldecode($retry));
        $otherTab = $this->withSession()->get("/examination/$second?$retry");
        $otherTab->assertOK();
        self::assertStringNotContainsString($privateReason, $otherTab->getBody());
        self::assertStringContainsString($privateReason, $this->withSession()->get("/examination/$id?$retry")->getBody());
        self::assertStringNotContainsString($privateReason, $this->withSession()->get("/examination/$id?$retry")->getBody());
        $addendum = 'Separate synthetic addendum ملحق مستقل';
        $this->postWithCsrf("/examination/$id/clinical-note/addendum", [
            'reason' => 'Synthetic verification', 'body' => $addendum,
        ])->assertRedirect();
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
        $failure = $this->postWithCsrf("/examination/$unlinked/update", $changed);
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
        $this->postWithCsrf('/patient/'.$this->patient.'/update', $data)->assertRedirect();
        self::assertSame($legacy, array_intersect_key($row(), $legacy));
        $clinical = $legacy + ['alert_pregnant'=>1, 'alert_pregnancy_details'=>'retain',
            'alert_taking_medications'=>1, 'alert_medications_details'=>"  one\ntwo ",
            'alert_high_blood_pressure'=>1, 'alert_blood_pressure_details'=>"A\r\nB",
            'alert_heart_condition'=>0, 'alert_heart_condition_details'=>'inactive evidence',
            'alert_diabetes'=>1, 'alert_diabetes_details'=>"  concurrent $locale "];
        $this->db->table('patients')->where('id', $this->patient)->update($clinical);
        $data['phone'] = $locale === 'en' ? '0591234567' : '0591234568';
        $this->postWithCsrf('/patient/'.$this->patient.'/update', $data + ['alert_diabetes'=>'0'])->assertRedirect();
        self::assertSame($data['phone'], $row()['phone']);
        self::assertEquals($clinical, array_intersect_key($row(), $clinical));
        $before = $row();
        $destination = 'appointment/create?patient_id='.$this->patient;
        $conflict = $this->postWithCsrf('/patient/'.$this->patient.'/update', ['phone'=>'0592222222','edit_alerts'=>'1',
            'return_to'=>$destination,'alert_revision'=>$stale,'alert_diabetes'=>'0','alert_diabetes_details'=>'obsolete'] + $data);
        $url = '/patient/'.$this->patient.'/edit?return_to='.rawurlencode($destination);
        $conflict->assertRedirectTo($url);
        $recovered = $this->withSession()->get($url);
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
            $result = $this->postWithCsrf('/patients/'.$this->patient.'/update', $data + ['edit_alerts'=>'1',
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
        $this->postWithCsrf('/patient/'.$this->patient.'/update', $data + ['edit_alerts'=>'1',
            'return_to'=>'https://example.invalid','alert_revision'=>$otherEditor,'alert_diabetes'=>'1',
            'alert_diabetes_details'=>'stale'])->assertRedirectTo('/patient/'.$this->patient.'/edit');
        self::assertEquals($clinical, array_intersect_key($row(), $clinical));
        self::assertSame(5, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_type'=>'patient','entity_id'=>$this->patient,'action'=>'update'])->countAllResults());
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
            $delete('/patients/'.$this->patient)->assertStatus(200);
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
        self::assertNull(parse_url($refusal->getRedirectUrl(), PHP_URL_QUERY));
        self::assertNull(session()->getTempdata("exam_addendum_{$this->clinic}_$id"));
        $this->postWithCsrf("/examination/$id/update", $fields + [
            'examination_notes' => $notes, 'diagnosis' => '', 'health_update_medication_changes' => '1',
        ])->assertRedirect();
        $changed = $read();
        self::assertSame(1, (int) $changed['health_update_medication_changes']);
        self::assertSame($label, $changed['medical_history']);
        self::assertSame('', (string) $changed['diagnosis']);
        // An invalid snapshot must not send this tab's rejected values to another open examination.
        $other = 'examination/'.($id+1);
        $chart = new \App\Models\OdontogramModel();
        self::assertNotFalse($chart->updateToothCondition($this->patient, 1,
            ['condition_type'=>'healthy','created_by'=>$this->actor]));
        $scope = ['clinic_id'=>$this->clinic,'patient_id'=>$this->patient];
        self::assertTrue($this->db->table('odontograms')->where($scope)->update(['tooth_number'=>33]));
        session()->set('_ci_previous_url', base_url($other));
        try {
            $failed = $this->postWithCsrf("/examination/$id/complete", [
                'examination_notes'=>'Do not transfer notes', 'return_to'=>$other,
            ]);
            $failed->assertSessionHas('error', lang('Examination.update_not_confirmed'));
            $failed->assertRedirectTo(base_url("examination/$id"));
            self::assertNull(session()->get('_ci_old_input')['post']['examination_notes'] ?? null);
            self::assertSame($changed, $read());
        } finally {
            $this->db->table('odontograms')->where($scope)->delete();
        }
        $this->postWithCsrf("/examination/$id/complete", ['return_to'=>$other])
            ->assertRedirectTo(base_url("examination/$id"));
        $completed = $read();
        self::assertSame('completed', $completed['status']);
        self::assertSame($notes, $completed['examination_notes']);
        $this->postWithCsrf("/examination/$id/clinical-note/sign", ['attest' => '1'])->assertRedirect();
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
        $this->postWithCsrf("$path/update", $saved)->assertRedirectTo(base_url($path));
        service('superglobals')->setGlobalArray('post', []);
        $checkForm("$path/edit", $saved);
        $sign = "$path/clinical-note/sign";
        $attest = ['attest' => '1'];
        $this->postWithCsrf($sign, $attest)->assertSessionHas('error', 'Complete the examination before signing the clinical note.');
        $this->postWithCsrf("$path/complete", ['return_to'=>'patients/'.($this->patient+1).'?tab=examinations'])
            ->assertRedirectTo(base_url($path));
        $completed = $onlyRow('examinations');
        self::assertSame('completed', $completed['status']);
        self::assertSame($saved['examination_notes'], $completed['examination_notes']);
        $governance = new \App\Services\ExaminationNoteGovernanceService($this->db);
        self::assertFalse($governance->isSigned($this->clinic, $id));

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
        $this->postWithCsrf($sign)->assertSessionHas('error', lang('Examination.sign_attestation_required'));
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

        $this->postWithCsrf($sign, $attest)->assertSessionHas('error', 'This clinical note is already signed.');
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
            'items'=>[['description'=>'Synthetic','qty'=>1,'price'=>5]],'odontogram_json'=>'[]',
        ])->assertRedirect();
        try {
            $save();
            self::assertSame([1,1,1,0,0], $counts());
            $chart = new \App\Models\OdontogramModel();
            self::assertNotFalse($chart->updateToothCondition($this->patient, 1,
                ['condition_type'=>'healthy','created_by'=>$this->actor]));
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
            ['condition_type'=>'healthy','created_by'=>$this->actor]));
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
        $request->method('getPost')->willReturnCallback(fn($field) => $field === 'category' ? 'Consent or External Record' : '');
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
            $owner = fn() => (int)$this->db->table('prescriptions')->where('id',$id)->get()->getRow('patient_id');
            foreach ([$ids[1], $ids[0]] as $patient) {
                try {
                    $model->updateForPatient($this->clinic, $id, ['patient_id'=>$patient], [],
                        fn() => $patient === $ids[1] ? self::fail('Foreign patient reached audit') : false);
                    self::fail('Unexpected reassignment');
                } catch (\DomainException $e) {
                    self::assertSame($this->patient, $owner());
                }
            }
            self::assertTrue($model->updateForPatient($this->clinic, $id, ['patient_id'=>$ids[0]], [],
                fn($id) => (new \App\Services\ActivityLogger())->logPrescriptionActivity('update', $id)));
            self::assertSame($ids[0], $owner());
        } finally {
            $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->delete();
        }
    }
}
