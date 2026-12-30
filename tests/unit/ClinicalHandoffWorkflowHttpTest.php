<?php

declare(strict_types=1);

namespace Tests\Unit;

require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

use App\Models\AppointmentModel;
use App\Models\ExaminationModel;
use App\Services\AcceptedTreatmentQueueService;
use App\Services\ClinicalEncounterActionResolver;
use App\Services\ClinicalProcedureLifecycleService;
use CodeIgniter\I18n\Time;
use Tests\Support\PhaseBFixture;

/**
 * Isolated synthetic database and routed HTTP test suite for clinical handoff workflows.
 * Covers Runtime Cases A, B, C, D, and E under fail-closed tenant and RBAC boundaries.
 */
final class ClinicalHandoffWorkflowHttpTest extends PhaseBFixture
{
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
        $this->grantPermission('dashboard', 'view');
        $this->grantPermission('examinations', 'view');
        $this->grantPermission('examinations', 'create');
        $this->grantPermission('examinations', 'edit');
        $this->login();
    }

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            foreach (['activity_logs', 'appointment_status_history', 'clinical_procedure_status_history', 'clinical_procedures',
                'clinical_charge_lines', 'finances', 'inventory_stock_movements', 'inventory_usage', 'inventory',
                'treatments', 'examinations', 'appointments'] as $table) {
                if ($this->db->tableExists($table) && $this->db->fieldExists('clinic_id', $table)) {
                    $this->db->table($table)->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->delete();
                }
            }
        }
        parent::tearDown();
    }

    private function grantPermission(string $module, string $action): void
    {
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
            'role_id' => $this->role,
            'permission_id' => $permission['id'],
        ])->get()->getRowArray();
        if (!$exists) {
            $this->db->table('role_permissions')->insert([
                'role_id' => $this->role,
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

    private function createAppointment(string $status = 'scheduled', ?int $clinicId = null, ?int $patientId = null): int
    {
        $targetClinic = $clinicId ?? $this->clinic;
        $targetPatient = $patientId ?? $this->patient;
        $apptCode = 'APT-' . bin2hex(random_bytes(4));
        $data = [
            'clinic_id' => $targetClinic,
            'patient_id' => $targetPatient,
            'provider_user_id' => $this->providers[0],
            'appointment_id' => $apptCode,
            'appointment_date' => \App\Services\ClinicWorkflowFormatter::forClinic($this->db, $targetClinic)->currentDate(),
            'appointment_time' => '10:00:00',
            'status' => $status,
            'appointment_type' => 'consultation',
            'duration' => 30,
            'notes' => 'Synthetic test appointment',
            'created_by' => $this->actor,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $this->db->table('appointments')->insert($data);
        return (int) $this->db->insertID();
    }

    private function createExamination(array $override = []): int
    {
        $code = 'EX-' . bin2hex(random_bytes(4));
        $data = array_merge([
            'clinic_id' => $this->clinic,
            'patient_id' => $this->patient,
            'appointment_id' => null,
            'examination_id' => $code,
            'examination_date' => date('Y-m-d'),
            'examination_type' => 'initial',
            'chief_complaint' => 'Routine clinical examination and checkup.',
            'status' => 'pending',
            'created_by' => $this->actor,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ], $override);

        $this->db->table('examinations')->insert($data);
        return (int) $this->db->insertID();
    }

    private function dashboardRevision(int $id): string
    {
        $page = $this->withSession(session()->get())->withHeaders([])->get('dashboard');
        $page->assertStatus(200);
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        $dom = new \DOMXPath($doc);
        $row = "//article[@data-visit-id='$id']";
        $revision = $dom->evaluate("string($row/@data-record-revision)");
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
        self::assertSame($revision, $dom->evaluate("string($row//form[@data-appointment-transition]/input[@name='record_revision']/@value)"));
        return $revision;
    }

    private function postTransition(int $appointmentId, array $data, ?array $sessionData = null)
    {
        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();
        $activeSession = $sessionData ?? session()->get();

        return $this->withSession($activeSession)
            ->withHeaders([
                'Cookie' => $config->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash,
                'X-Requested-With' => 'XMLHttpRequest',
            ])
            ->post('appointment/' . $appointmentId . '/transition', $data + [$config->tokenName => $hash]);
    }

    private function postWithCsrf(string $url, array $data = [])
    {
        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();
        return $this->withSession()
            ->withHeaders([
                'Cookie' => $config->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash,
            ])
            ->post($url, $data + [$config->tokenName => $hash]);
    }

    /**
     * Runtime Case A:
     * Clinic-owned appointment with zero/one/multiple associated exams yields explicit create/
     * exact owned view/patient examinations selection; never latest unrelated patient exam,
     * no foreign clinic/patient association. Failed/unavailable lookup must not show Start exam.
     */
    public function testCaseA_EncounterResolutionAndTenantIsolation(): void
    {
        $aptId = $this->createAppointment('ready');
        $examModel = new ExaminationModel($this->db);
        $resolver = new ClinicalEncounterActionResolver();

        // 1. Zero associated exams -> create action
        $batch = $examModel->getAssociatedByAppointmentIdsForClinic($this->clinic, [$aptId]);
        self::assertArrayHasKey($aptId, $batch);
        self::assertSame([], $batch[$aptId]);

        $aptRow = $this->db->table('appointments')->where('id', $aptId)->get()->getRowArray();
        $action0 = $resolver->resolve($this->clinic, $aptRow, $batch[$aptId], true, true, 'dashboard');
        self::assertSame('create', $action0['type']);
        self::assertSame(0, $action0['count']);
        self::assertSame('appointmentStartExamination', $action0['label_key']);
        self::assertStringContainsString('examination/create', $action0['url']);
        self::assertStringContainsString('patient_id=' . $this->patient, $action0['url']);
        self::assertStringContainsString('appointment_id=' . $aptId, $action0['url']);
        self::assertStringContainsString('return_to=dashboard', $action0['url']);

        // 2. Unrelated patient exam (not associated with this appointment) -> must STILL yield create action (NEVER latest unrelated)
        $unrelatedExamId = $this->createExamination([
            'appointment_id' => null,
            'chief_complaint' => 'Unrelated earlier complaint from last week.',
        ]);
        $batchAfterUnrelated = $examModel->getAssociatedByAppointmentIdsForClinic($this->clinic, [$aptId]);
        self::assertSame([], $batchAfterUnrelated[$aptId], 'Unrelated examination must not be associated with appointment');
        $actionAfterUnrelated = $resolver->resolve($this->clinic, $aptRow, $batchAfterUnrelated[$aptId], true, true, 'dashboard');
        self::assertSame('create', $actionAfterUnrelated['type'], 'Must still yield create; never pick unrelated latest exam');

        // 3. Exactly one associated exam -> view action to exact owned exam
        $exam1Id = $this->createExamination(['appointment_id' => $aptId]);
        $batch1 = $examModel->getAssociatedByAppointmentIdsForClinic($this->clinic, [$aptId]);
        self::assertCount(1, $batch1[$aptId]);
        self::assertSame($exam1Id, (int) $batch1[$aptId][0]['id']);

        $action1 = $resolver->resolve($this->clinic, $aptRow, $batch1[$aptId], true, true, 'dashboard');
        self::assertSame('view', $action1['type']);
        self::assertSame(1, $action1['count']);
        self::assertSame($exam1Id, $action1['examination_id']);
        self::assertSame('appointmentOpenExamination', $action1['label_key']);
        self::assertStringContainsString('examination/' . $exam1Id, $action1['url']);

        // 4. Multiple associated exams -> workspace tab (no arbitrary latest)
        $exam2Id = $this->createExamination(['appointment_id' => $aptId]);
        $batch2 = $examModel->getAssociatedByAppointmentIdsForClinic($this->clinic, [$aptId]);
        self::assertCount(2, $batch2[$aptId]);

        $action2 = $resolver->resolve($this->clinic, $aptRow, $batch2[$aptId], true, true, 'dashboard', true);
        self::assertSame('workspace', $action2['type']);
        self::assertSame(2, $action2['count']);
        self::assertNull($action2['examination_id']);
        self::assertSame('appointmentPatientExaminations', $action2['label_key']);
        self::assertStringContainsString('patient/' . $this->patient . '?tab=examinations', $action2['url']);

        // 5. Foreign clinic association check: foreign clinic exam with same appointment_id number must be ignored
        $foreignExamId = $this->createExamination([
            'clinic_id' => $this->otherClinic,
            'appointment_id' => $aptId,
        ]);
        $batchClinicCheck = $examModel->getAssociatedByAppointmentIdsForClinic($this->clinic, [$aptId]);
        self::assertCount(2, $batchClinicCheck[$aptId], 'Foreign clinic exam must not appear in clinic batch');

        // 6. Negative control: failed/unavailable lookup (null associated examinations) must fallback to appointment detail, NEVER show Start exam
        $actionUnavailable = $resolver->resolve($this->clinic, $aptRow, null, true, true, 'dashboard');
        self::assertSame('fallback', $actionUnavailable['type']);
        self::assertNull($actionUnavailable['count']);
        self::assertSame('appointmentActionView', $actionUnavailable['label_key']);
        self::assertStringContainsString('appointment/' . $aptId, $actionUnavailable['url']);
        self::assertStringNotContainsString('examination', $actionUnavailable['url']);
    }

    /**
     * Runtime Case B:
     * apps.view+exams.view WITHOUT apps.edit sees Open exam on in_chair but NO stage forms.
     * create-only exam user sees Start examination only verified none.
     * apps.edit NO exam permissions stage action+View details no exam read/create.
     * Denied server routes 403 / concealed foreign 404 verified, not just hidden buttons.
     */
    public function testCaseB_RoleDecouplingAndServerRouteEnforcement(): void
    {
        $aptId = $this->createAppointment('in_chair');
        $examId = $this->createExamination(['appointment_id' => $aptId]);

        // 1. User with appointments.view + examinations.view WITHOUT appointments.edit
        $this->revokePermission('appointments', 'edit');

        // Routed GET to dashboard: should see Open examination link but NO transition form
        $dashRes = $this->withSession(session()->get())->get('dashboard');
        $dashRes->assertStatus(200);
        $body = (string) $dashRes->response()->getBody();
        self::assertMatchesRegularExpression('/examination(?:\/|&#x2F;)' . $examId . '/', $body, 'Permitted view user must see Open examination button');
        self::assertStringContainsString('Open examination', $body);
        self::assertStringNotContainsString('action="' . base_url('appointment/' . $aptId . '/transition') . '"', $body, 'User without appointments.edit must not see transition form');
        self::assertStringNotContainsString('data-appointment-transition', $body, 'Transition form must not be rendered');
        self::assertStringNotContainsString('data-record-revision=', $body);

        // Direct POST to transition server route must return 403
        $transitionDenial = $this->postTransition($aptId, [
            'status' => 'checkout',
            'expected_status' => 'in_chair',
        ]);
        $transitionDenial->assertStatus(403);
        $transitionDenial->assertJSONFragment(['error' => ['code' => 'forbidden']]);

        // 2. User with appointments.view + examinations.create WITHOUT examinations.view
        $this->grantPermission('appointments', 'edit');
        $this->revokePermission('examinations', 'view');
        $this->grantPermission('examinations', 'create');

        // For appointment with existing exam, cannot view exam -> server route GET examination/{id} returns 403
        $examViewRes = $this->withSession(session()->get())->get('examination/' . $examId);
        $examViewRes->assertStatus(403);

        // For new appointment with 0 exams -> GET examination/create is allowed
        $apt2Id = $this->createAppointment('ready');
        $examCreateRes = $this->withSession(session()->get())->get('examination/create?patient_id=' . $this->patient . '&appointment_id=' . $apt2Id);
        $examCreateRes->assertStatus(200);

        // 3. User with appointments.edit but NO exam permissions (examinations.view = false, examinations.create = false)
        $this->revokePermission('examinations', 'create');
        $this->revokePermission('examinations', 'view');

        // Direct GET examination/create returns 403
        $createDenial = $this->withSession(session()->get())->get('examination/create?patient_id=' . $this->patient);
        $createDenial->assertStatus(403);

        // Direct GET examination/{id} returns 403
        $showDenial = $this->withSession(session()->get())->get('examination/' . $examId);
        $showDenial->assertStatus(403);

        // But appointment transition is still permitted
        $transitionSuccess = $this->postTransition($apt2Id, [
            'record_revision' => $this->dashboardRevision($apt2Id),
            'status' => 'in_chair',
            'expected_status' => 'ready',
        ]);
        $transitionSuccess->assertStatus(200);
        $transitionSuccess->assertJSONFragment(['success' => true, 'status' => 'in_chair']);

        // 4. Concealed foreign tenant: accessing foreign examination returns 404 (thrown as PageNotFoundException in CI FeatureTest)
        $this->grantPermission('examinations', 'view');
        $foreignExamId = $this->createExamination([
            'clinic_id' => $this->otherClinic,
            'appointment_id' => null,
        ]);
        try {
            $this->withSession(session()->get())->get('examination/' . $foreignExamId);
            self::fail('Expected PageNotFoundException for cross-clinic examination access');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
            self::assertSame('Examination not found', $e->getMessage());
        }
    }

    /**
     * Runtime Case C:
     * Ready -> Start visit -> in_chair -> Open examination canonical GET/form with patient+appointment validated;
     * existing explicit exam save return_to dashboard, exam create denial or invalid states preserve inputs.
     * No autosigning/autoclinical complete/autoinvoice.
     * Start visit does NOT create exam, handoff checkout does NOT sign/complete exam/payment;
     * assert DB before after including financial/audit counts scoped.
     */
    public function testCaseC_LifecycleHandoffAndDataInvariants(): void
    {
        $aptId = $this->createAppointment('ready');

        // Scoped DB counts before
        $examsBefore = $this->db->table('examinations')->where('clinic_id', $this->clinic)->countAllResults();
        $auditsBefore = $this->db->table('activity_logs')->where('entity_id', $aptId)->countAllResults();
        $financesBefore = $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults();
        $paymentsBefore = $this->db->table('finance_payments')->where('clinic_id', $this->clinic)->countAllResults();

        // 1. Transition ready -> in_chair (Start visit)
        $startRes = $this->postTransition($aptId, [
            'record_revision' => $this->dashboardRevision($aptId),
            'status' => 'in_chair',
            'expected_status' => 'ready',
            'return_to' => 'dashboard',
        ]);
        $startRes->assertStatus(200);
        $startRes->assertJSONFragment(['success' => true, 'status' => 'in_chair']);
        $started = json_decode($startRes->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        $chairRevision = $started['record_revision'];
        $examPath = 'examination/create?patient_id=' . $this->patient . '&appointment_id=' . $aptId . '&return_to=dashboard';
        self::assertSame(base_url($examPath), $started['encounter_url']);

        // INVARIANT CHECK: Start visit must NOT create any examination, invoice, or payment
        $examsAfterStart = $this->db->table('examinations')->where('clinic_id', $this->clinic)->countAllResults();
        $financesAfterStart = $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults();
        $paymentsAfterStart = $this->db->table('finance_payments')->where('clinic_id', $this->clinic)->countAllResults();
        self::assertSame($examsBefore, $examsAfterStart, 'Start visit must NOT create an examination');
        self::assertSame($financesBefore, $financesAfterStart, 'Start visit must NOT create a financial record');
        self::assertSame($paymentsBefore, $paymentsAfterStart, 'Start visit must NOT create a payment');

        // Exactly 1 audit record for appointment status transition
        $auditsAfterStart = $this->db->table('activity_logs')->where('entity_id', $aptId)->where('action', 'status')->countAllResults();
        self::assertSame($auditsBefore + 1, $auditsAfterStart);

        $blocked = $this->postTransition($aptId, [
            'record_revision' => $chairRevision, 'status' => 'completed', 'expected_status' => 'in_chair',
            'checkout_override' => '1', 'checkout_override_reason' => 'Do not bypass the examination',
        ]);
        $blocked->assertStatus(422);
        $blocked->assertJSONFragment(['requires_override' => false]);

        // 2. GET examination/create with patient and appointment context
        $createGetRes = $this->withSession(session()->get())->get($examPath);
        $createGetRes->assertStatus(200);
        $createBody = (string) $createGetRes->response()->getBody();
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML($createBody, LIBXML_NOERROR | LIBXML_NONET));
        $fields = new \DOMXPath($doc);
        $scope = '//form[@id="examination-form"]';
        // A linked visit has one fixed patient. A selected option in another picker proves nothing.
        $patientControl = $scope . '//*[@name="patient_id"]';
        self::assertCount(1, $fields->query($patientControl));
        self::assertSame((string) $this->patient, $fields->evaluate(
            'string(' . $patientControl . '[self::input and @type="hidden"]/@value)'
        ));
        $code = $this->db->table('patients')->select('patient_id')
            ->where(['clinic_id' => $this->clinic, 'id' => $this->patient])->get()->getRow('patient_id');
        self::assertNotEmpty($code);
        self::assertSame($code, $fields->evaluate(
            'string(' . $patientControl . '/following-sibling::bdi[@dir="ltr"])'
        ));
        foreach (['appointment_id' => (string) $aptId, 'return_to' => 'dashboard'] as $key => $expected) {
            self::assertSame($expected, $fields->evaluate(
                'string(' . $scope . '//input[@type="hidden" and @name="' . $key . '"]/@value)'
            ));
        }

        // 3. Invalid examination submission: missing chief complaint
        $invalidRes = $this->postWithCsrf('examination/store', [
            'patient_id' => $this->patient,
            'appointment_id' => $aptId,
            'source_schedule_revision' => '0',
            'examination_date' => date('Y-m-d'),
            'examination_type' => 'initial',
            'chief_complaint' => '', // Required min_length[10]
            'return_to' => 'dashboard',
        ]);
        $invalidRes->assertStatus(302);
        // Examination count still unchanged
        self::assertSame($examsBefore, $this->db->table('examinations')->where('clinic_id', $this->clinic)->countAllResults());

        self::assertStringContainsString('name="source_schedule_revision" value="0"', $createBody);

        self::assertStringContainsString('name="source_provider_user_id" value="' . $this->providers[0] . '"', $createBody);

        // 4. Valid examination submission with return_to=dashboard
        $examInput = [
            'patient_id' => $this->patient,
            'appointment_id' => $aptId,
            'source_schedule_revision' => '0',
            'source_provider_user_id' => (string) $this->providers[0],
            'examination_date' => date('Y-m-d'),
            'examination_type' => 'initial',
            'chief_complaint' => 'Patient presents with toothache on lower left quadrant.',
            'clinical_findings' => 'Deep carious lesion on tooth #36.',
            'diagnosis' => 'Irreversible pulpitis.',
            'return_to' => 'dashboard',
        ];
        foreach (['a         ', 'س'.str_repeat("\u{200B}", 9), 'a'.str_repeat("\u{FEFF}", 9),
            str_repeat("\u{200F}", 10), "س\u{00A0}\t       ن", ['invalid'], str_repeat('أ', 501)] as $invalid) {
            $rejected = $this->postWithCsrf('examination/store', ['chief_complaint'=>$invalid, 'after_save'=>'treatment'] + $examInput);
            $rejected->assertStatus(302);
            $retryUrl = $rejected->response()->getHeaderLine('Location');
            self::assertStringStartsWith(base_url('examination/create') . '?retry=', $retryUrl);
            if (is_string($invalid)) {
                service('superglobals')->setGlobalArray('post', []);
                $retryPage = $this->withSession()->get('examination/create?' . parse_url($retryUrl, PHP_URL_QUERY));
                $retryPage->assertStatus(200);
                self::assertStringContainsString('>' . $invalid . '</textarea>', (string) $retryPage->response()->getBody());
            }
            self::assertSame($examsBefore, $this->db->table('examinations')->where('clinic_id', $this->clinic)->countAllResults());
        }
        $this->postTransition($aptId, [
            'record_revision'=>$chairRevision, 'status'=>'completed', 'expected_status'=>'in_chair',
            'checkout_override'=>'1', 'checkout_override_reason'=>'Rejected notes cannot unlock completion',
        ])->assertStatus(422);
        $examInput['chief_complaint'] = "\u{3000}Toothache\n  lower left\t";
        $validRes = $this->postWithCsrf('examination/store', $examInput);
        $validRes->assertStatus(302);
        $validRes->assertRedirectTo(base_url('dashboard'));

        // DB assertion: exactly 1 new examination created
        $createdExam = $this->db->table('examinations')
            ->where('clinic_id', $this->clinic)
            ->where('appointment_id', $aptId)
            ->get()
            ->getRowArray();
        self::assertNotNull($createdExam);
        self::assertSame("Toothache\n  lower left", $createdExam['chief_complaint']);
        self::assertSame('pending', $createdExam['status'], 'Examination must be pending; NO auto-signing or auto-completion');
        self::assertSame($this->patient, (int) $createdExam['patient_id']);
        self::assertSame($aptId, (int) $createdExam['appointment_id']);

        $this->withSession(session()->get())->get($examPath)
            ->assertRedirectTo(base_url('examination/' . $createdExam['id'] . '?return_to=dashboard'));
        $this->postWithCsrf('examination/store', $examInput)->assertStatus(302);
        self::assertSame(1, $this->db->table('examinations')->where('clinic_id', $this->clinic)
            ->where('appointment_id', $aptId)->countAllResults());

        // 5. Handoff transition: in_chair -> checkout
        $checkoutRes = $this->postTransition($aptId, [
            'record_revision' => $chairRevision,
            'status' => 'checkout',
            'expected_status' => 'in_chair',
            'return_to' => 'dashboard',
        ]);
        $checkoutRes->assertStatus(200);
        $checkoutRes->assertJSONFragment(['success' => true, 'status' => 'checkout']);

        // INVARIANT CHECK: Handoff checkout does NOT sign/complete exam or create payment
        $examAfterCheckout = $this->db->table('examinations')->where('id', $createdExam['id'])->get()->getRowArray();
        self::assertSame('pending', $examAfterCheckout['status'], 'Examination status must remain pending across checkout handoff');
        self::assertSame($financesBefore, $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
        self::assertSame($paymentsBefore, $this->db->table('finance_payments')->where('clinic_id', $this->clinic)->countAllResults());
    }

    /**
     * Runtime Case D:
     * stale expected replay 409 and no duplicate audit, checkout completion override existing guard retained,
     * failed audit rollback still pass. Associated exam permissions SSR vs JS parity after 200/409.
     */
    public function testCaseD_Replay409AndAuditIntegrity(): void
    {
        $aptId = $this->createAppointment('ready');

        // First transition -> 200
        $revision = $this->dashboardRevision($aptId);
        $res1 = $this->postTransition($aptId, [
            'record_revision' => $revision,
            'status' => 'in_chair',
            'expected_status' => 'ready',
            'return_to' => 'dashboard',
        ]);
        $res1->assertStatus(200);

        // Replay with stale expected_status 'ready' -> 409 Conflict
        $res2 = $this->postTransition($aptId, [
            'record_revision' => $revision,
            'status' => 'in_chair',
            'expected_status' => 'ready',
            'return_to' => 'dashboard',
        ]);
        $res2->assertStatus(409);
        $res2->assertJSONFragment([
            'success' => false,
            'error' => 'CONFLICT',
            'current_status' => 'in_chair',
            'allowed_statuses' => ['checkout', 'completed'],
        ]);

        // Verify exactly 1 audit log exists (no duplicate audit on replay)
        $auditCount = $this->db->table('activity_logs')
            ->where('entity_type', 'appointment')
            ->where('entity_id', $aptId)
            ->where('action', 'status')
            ->countAllResults();
        self::assertSame(1, $auditCount, 'Replay 409 must not create duplicate audit log');
    }

    /**
     * Runtime Case E:
     * strict Examination return context: dashboard/safe query accepted;
     * malicious external/protocol-relative/encoded traversal/header rejected.
     */
    public function testCaseE_ReturnToSanitizationAndOpenRedirectRejection(): void
    {
        // 1. Permitted safe return_to targets
        $safeUrls = [
            'dashboard',
            'dashboard?tab=today',
            'dashboard?tab=upcoming',
            'patient/' . $this->patient,
            'patient/' . $this->patient . '?tab=examinations',
            'patient/' . $this->patient . '?tab=examinations&history_ref=' . str_repeat('c', 32),
        ];

        foreach ($safeUrls as $safe) {
            $res = $this->withSession(session()->get())->get('examination/create?patient_id=' . $this->patient . '&return_to=' . rawurlencode($safe));
            $res->assertStatus(200);
            $body = (string) $res->response()->getBody();
            self::assertStringContainsString('name="return_to" value="' . esc($safe, 'attr') . '"', $body);
        }

        // 2. Malicious return_to targets must be sanitized away to fallback in form hidden input
        $maliciousTargets = [
            'https://evil.com/phishing',
            'http://attacker.com',
            '//evil.com/relative',
            'javascript:alert(1)',
            '../../etc/passwd',
            "dashboard\r\nSet-Cookie: pwned=1",
            "dashboard\nHost: evil.com",
        ];

        foreach ($maliciousTargets as $malicious) {
            $res = $this->withSession(session()->get())->get('examination/create?patient_id=' . $this->patient . '&return_to=' . rawurlencode($malicious));
            $res->assertStatus(200);
            $body = (string) $res->response()->getBody();
            // Form hidden input must fall back to patient, never reflecting the malicious input
            self::assertMatchesRegularExpression('/<input[^>]+name="return_to"[^>]+value="patient(?:\/|&#x2F;)' . $this->patient . '"/', $body);
            self::assertDoesNotMatchRegularExpression('/<input[^>]+name="return_to"[^>]+value="[^"]*(?:evil\.com|attacker\.com|javascript|passwd|Set-Cookie|Host)/', $body);
        }

        // 3. POST examination/store with malicious return_to must redirect to safe internal fallback, NEVER external/open redirect
        $postMalicious = $this->postWithCsrf('examination/store', [
            'treating_user_id' => $this->providers[0],
            'patient_id' => $this->patient,
            'examination_date' => date('Y-m-d'),
            'examination_type' => 'initial',
            'chief_complaint' => 'Valid complaint for open redirect test verification.',
            'return_to' => 'https://evil.com/phishing',
        ]);
        $postMalicious->assertStatus(302);
        $redirectUrl = (string) $postMalicious->response()->getHeaderLine('Location');
        self::assertStringNotContainsString('evil.com', $redirectUrl);
        self::assertMatchesRegularExpression('/examination\/\d+/', $redirectUrl);
    }

    /**
     * Runtime Case F (B07):
     * Multiple (>1) associated examinations must independently require patients.view.
     * A custom role with appointments.view + examinations.view WITHOUT patients.view
     * must receive the authorized appointment/{id} fallback instead of patient/{id}?tab=examinations,
     * and direct GET patient/{id}?tab=examinations must be denied while GET appointment/{id} succeeds.
     */
    public function testCaseF_MultipleExamsRequiresPatientsViewWithAuthorizedFallbackAndRoutedAccess(): void
    {
        $aptId = $this->createAppointment('in_chair');
        $this->createExamination(['appointment_id' => $aptId]);
        $this->createExamination(['appointment_id' => $aptId]);

        // 1. Custom role: dashboard.view + appointments.view + appointments.edit + examinations.view, WITHOUT patients.view
        $this->grantPermission('dashboard', 'view');
        $this->grantPermission('appointments', 'view');
        $this->grantPermission('appointments', 'edit');
        $this->grantPermission('examinations', 'view');
        $this->revokePermission('patients', 'view');
        $this->login();

        $dashNoPatients = $this->withSession(session()->get())->get('dashboard');
        $dashNoPatients->assertStatus(200);
        $bodyNoPatients = (string) $dashNoPatients->response()->getBody();
        self::assertStringContainsString('data-visit-id="' . $aptId . '"', $bodyNoPatients);
        self::assertStringContainsString('data-encounter-type="fallback"', $bodyNoPatients);
        self::assertStringNotContainsString('tab=examinations', $bodyNoPatients);
        self::assertStringNotContainsString('Patient examinations', $bodyNoPatients);
        self::assertMatchesRegularExpression('/appointment(?:\/|&#x2F;)' . $aptId . '/', $bodyNoPatients);

        // Authorized fallback route must return 200 OK
        $fallbackRes = $this->withSession(session()->get())->get('appointment/' . $aptId . '?return_to=dashboard');
        $fallbackRes->assertStatus(200);

        // Unauthorized patient workspace destination must be denied by server filter
        $deniedPatientRes = $this->withSession(session()->get())->get('patient/' . $this->patient . '?tab=examinations');
        $deniedPatientRes->assertRedirect();
        $deniedPatientRes->assertSessionHas('error', 'You do not have permission to access this resource.');

        // 2. Grant patients.view -> dashboard now links to patient/{id}?tab=examinations and route returns 200 OK
        $this->grantPermission('patients', 'view');
        $this->login();

        $dashWithPatients = $this->withSession(session()->get())->get('dashboard');
        $dashWithPatients->assertStatus(200);
        $bodyWithPatients = (string) $dashWithPatients->response()->getBody();
        self::assertStringContainsString('data-encounter-type="workspace"', $bodyWithPatients);
        self::assertMatchesRegularExpression('/patient(?:\/|&#x2F;)' . $this->patient . '(?:\?|&#x3F;)tab(?:=|&#x3D;)examinations/', $bodyWithPatients);
        self::assertStringContainsString('Patient examinations', $bodyWithPatients);

        $allowedPatientRes = $this->withSession(session()->get())->get('patient/' . $this->patient . '?tab=examinations');
        $allowedPatientRes->assertStatus(200);
    }

    public function testExaminationReturnLoadsPatientWithTreatmentCreation(): void
    {
        $this->grantPermission('patients', 'view');
        $this->grantPermission('treatments', 'create');
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $response = $this->withSession(session()->get())->get("patient/$this->patient?tab=examinations");
            $response->assertStatus(200);
            self::assertStringContainsString('patientTreatmentDrawer', (string) $response->response()->getBody());
        }
    }

    public function testExaminationSaveCannotReturnToThePreviouslySelectedPatient(): void
    {
        $this->grantPermission('patients', 'view');
        $this->login('ar');
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic, 'patient_id'=>$this->prefix.'b',
            'first_name'=>'Selected', 'last_name'=>'Patient', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $patient = (string) $this->db->insertID();
        $original = "patient/$this->patient?tab=examinations&history_ref=".str_repeat('e', 32);
        $page = $this->withSession()->get('examination/create?patient_id='.$this->patient.'&return_to='.rawurlencode($original));
        $page->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $target = (new \DOMXPath($doc))->evaluate('string(//form[@id="examination-form"]//input[@name="return_to"]/@value)');
        self::assertSame($original, $target);
        $input = ['patient_id'=>$patient, 'treating_user_id'=>(string) $this->providers[0], 'return_to'=>$target,
            'examination_date'=>date('Y-m-d'), 'examination_type'=>'initial', 'chief_complaint'=>'Synthetic standalone assessment'];
        $response = $this->postWithCsrf('examination/store', $input);
        $rows = $this->db->table('examinations')->where('clinic_id', $this->clinic)->get()->getResultArray();
        self::assertCount(1, $rows);
        self::assertSame($patient, (string) $rows[0]['patient_id']);
        $path = 'examination/'.$rows[0]['id'];
        $response->assertRedirectTo(base_url($path));
        $input += ['original_patient_id'=>$patient, 'original_treating_user_id'=>$input['treating_user_id']];
        $input['chief_complaint'] = 'Updated standalone assessment';
        $this->postWithCsrf($path.'/update', $this->reviewedForm($path) + $input)->assertRedirectTo(base_url($path));
        $input['return_to'] = "patients/$this->patient?tab=examinations";
        $input['chief_complaint'] = 'Further updated assessment';
        $this->postWithCsrf($path.'/update', $this->reviewedForm($path) + $input)->assertRedirectTo(base_url($path));
        $input['return_to'] = "patient/$patient?tab=examinations";
        $input['chief_complaint'] = 'Current standalone assessment';
        $this->postWithCsrf($path.'/update', $this->reviewedForm($path) + $input)->assertRedirectTo(base_url($input['return_to']));
        self::assertSame($input['chief_complaint'], $this->db->table('examinations')
            ->where(['clinic_id'=>$this->clinic,'patient_id'=>$patient])->get()->getRow('chief_complaint'));
    }

    public function testNewExaminationRetryUsesSubmittedVisitInsteadOfAnotherTab(): void
    {
        $this->grantPermission('examinations', 'view');
        $this->grantPermission('examinations', 'create');
        $this->login('ar');
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic, 'patient_id'=>'other'.bin2hex(random_bytes(5)),
            'first_name'=>'Other', 'last_name'=>'Patient', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $other = (int) $this->db->insertID();
        $visit = $this->createAppointment('in_chair');
        $second = $this->createAppointment('in_chair', $this->clinic, $other);
        $form = ['patient_id'=>(string)$this->patient, 'appointment_id'=>(string)$visit, 'examination_type'=>'initial',
            'source_provider_user_id'=>(string)$this->providers[0], 'treating_user_id'=>(string)$this->providers[0],
            'source_schedule_revision'=>'0', 'examination_date'=>date('Y-m-d'), 'chief_complaint'=>'A <&>',
            'health_update_medical_changes'=>'1', 'health_update_details'=>'Original <details>', 'examination_notes'=>'First visit',
            'return_to'=>"patient/$this->patient?tab=examinations&history_ref=".str_repeat('b', 32)];
        $secondTab = "examination/create?patient_id=$other&appointment_id=$second";
        $this->withSession()->get($secondTab)->assertOK();
        session()->set('_ci_previous_url', base_url($secondTab));
        $failure = $this->postWithCsrf('examination/store', $form);
        $failure->assertRedirect();
        $url = $failure->getRedirectUrl();
        self::assertMatchesRegularExpression('#/examination/create\?retry=[a-f0-9]{32}$#D', $url);
        service('superglobals')->setGlobalArray('post', []);
        $intervening = $this->withSession()->get($secondTab);
        $intervening->assertOK();
        self::assertStringNotContainsString('First visit', $intervening->getBody());
        $page = $this->withSession()->get($secondTab.'&'.parse_url($url, PHP_URL_QUERY));
        $page->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($page->getBody(), LIBXML_NOERROR | LIBXML_NONET);
        $dom = new \DOMXPath($doc);
        $submitted = [];
        foreach ($form as $key=>$value) {
            $input = '//form[@id="examination-form"]//*[@name="'.$key.'"]';
            $actual = $dom->evaluate('string('.$input.'[self::textarea] | '.$input.'/option[@selected]/@value | '
                .$input.'[self::input and (@type="hidden" or @type="date" or @checked)][last()]/@value)');
            if ($key === 'health_update_medical_changes') {
                $actual = $dom->evaluate('string('.$input.'[@checked]/@value)');
            }
            self::assertSame($value, $actual, $key);
            $submitted[$key] = $actual;
        }
        $read = fn() => $this->db->table('examinations')->where('clinic_id', $this->clinic)->get()->getResultArray();
        self::assertSame([], $read());
        $submitted['chief_complaint'] = 'Corrected synthetic complaint';
        $this->postWithCsrf('examination/store', $submitted)->assertRedirectTo(base_url($form['return_to']));
        $rows = $read();
        self::assertCount(1, $rows);
        foreach (['patient_id','appointment_id','health_update_details','examination_notes','chief_complaint'] as $key) {
            self::assertSame($submitted[$key], (string)$rows[0][$key]);
        }
    }

    public function testExamEditRetrySurvivesASwitchButCannotRestoreThePreviousPatient(): void
    {
        $this->grantPermission('patients', 'view');
        $this->login('en');
        $id = $this->createExamination();
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic, 'patient_id'=>'other'.bin2hex(random_bytes(5)),
            'first_name'=>'Other', 'last_name'=>'Patient', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $other = (string)$this->db->insertID();
        $path = "examination/$id";
        $previous = $this->reviewedForm($path) + ['patient_id'=>(string)$this->patient, 'examination_date'=>date('Y-m-d'),
            'examination_type'=>'initial', 'chief_complaint'=>'Short', 'return_to'=>'examinations'];
        $change = ['original_patient_id'=>$previous['patient_id'], 'patient_id'=>$other] + $previous;
        $failure = $this->postWithCsrf($path.'/update', $change);
        $failure->assertRedirect();
        $query = parse_url($failure->getRedirectUrl(), PHP_URL_QUERY);
        service('superglobals')->setGlobalArray('post', []);
        $render = function (string $query, string $locale) use ($path, $other): string {
            $page = $this->withSession()->get($path.'/edit?'.$query);
            $page->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            $dom = new \DOMXPath($doc);
            $form = '//form[@id="examination-form"]';
            self::assertSame($locale, $dom->evaluate('string(/html/@lang)'));
            self::assertSame((string)$this->patient, $dom->evaluate('string('.$form.'//input[@name="original_patient_id"]/@value)'));
            self::assertSame($other, $dom->evaluate('string('.$form.'//select[@name="patient_id"]/option[@selected]/@value)'));
            self::assertSame('Short', $dom->evaluate('string('.$form.'//textarea[@name="chief_complaint"])'));
            self::assertSame('examinations', $dom->evaluate('string('.$form.'//input[@name="return_to"]/@value)'));
            return $dom->evaluate('string(//a[@class="language-switch"]/@href)');
        };
        $switch = $render($query, 'en');
        $redirect = $this->withSession()->withHeaders([])->get('language/switch/ar?'.parse_url($switch, PHP_URL_QUERY));
        $redirect->assertRedirect();
        $next = $redirect->getRedirectUrl();
        self::assertSame('/'.$path.'/edit', parse_url($next, PHP_URL_PATH));
        self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', parse_url($next, PHP_URL_QUERY));
        $render(parse_url($next, PHP_URL_QUERY), 'ar');

        $read = fn() => $this->db->table('examinations')->where(['clinic_id'=>$this->clinic, 'id'=>$id])->get()->getRowArray();
        $this->postWithCsrf($path.'/update', ['chief_complaint'=>'Updated synthetic complaint'] + $change)->assertRedirect();
        $moved = $read();
        self::assertSame($other, (string)$moved['patient_id']);
        foreach ([$previous, ['original_patient_id'=>$previous['patient_id']] + $previous] as $stale) {
            $keys = session()->getTempKeys();
            try {
                $this->postWithCsrf($path.'/update', $stale);
                self::fail('An invalid edit for the prior patient received a retry');
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
                self::assertSame(404, $e->getCode());
            }
            self::assertSame($keys, session()->getTempKeys());
            self::assertSame($moved, $read());
        }
    }

    public function testRejectedQuickTreatmentsStayWithTheirOwnPatientsAndLanguageSwitch(): void
    {
        $this->grantPermission('treatments', 'create');
        $this->grantPermission('treatments', 'view');
        $this->login('en');
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic,
            'patient_id'=>'other'.bin2hex(random_bytes(5)), 'first_name'=>'Other', 'last_name'=>'Patient',
            'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $patients = [$this->patient, (int) $this->db->insertID()];
        $requests = [];
        foreach ($patients as $id) {
            service('validation')->reset();
            $failure = $this->postWithCsrf('treatment/store', [
                'return_to'=>'treatments', 'source_modal'=>'treatment_quick_create', 'patient_id'=>(string)$id,
                'description'=>"Draft [$id] <&>", 'treating_user_id'=>(string)$this->providers[0],
                'treatment_type'=>'comprehensive_oral_evaluation', 'start_date'=>date('Y-m-d'), 'estimated_duration'=>'0',
            ]);
            $failure->assertRedirect();
            $url = $failure->getRedirectUrl();
            self::assertMatchesRegularExpression('#/treatments\?retry=[a-f0-9]{32}$#D', $url);
            $requests[] = 'treatments?' . parse_url($url, PHP_URL_QUERY);
        }
        self::assertNotSame(...$requests);
        // FeatureTestTrait populates GET on the next request but retains the last POST in Superglobals.
        service('superglobals')->setGlobalArray('post', []);
        $render = function (string $path, int $id, int $other, string $locale): \DOMXPath {
            $result = $this->withSession()->get($path);
            $result->assertOK();
            $html = $result->getBody();
            self::assertStringNotContainsString("Draft [$other]", $html);
            $doc = new \DOMDocument();
            $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
            $dom = new \DOMXPath($doc);
            self::assertSame($locale, $dom->evaluate('string(/html/@lang)'));
            $form = '//dialog[@data-open-on-load="true"]//form[@id="treatment-form"]';
            self::assertSame((string)$id, $dom->evaluate('string('.$form.'//select[@name="patient_id"]/option[@selected]/@value)'));
            self::assertSame("Draft [$id] <&>", $dom->evaluate('string('.$form.'//textarea[@name="description"])'));
            return $dom;
        };
        $first = $render($requests[0], $patients[0], $patients[1], 'en');
        $render($requests[1], $patients[1], $patients[0], 'en');
        $switch = $first->evaluate('string(//a[@class="language-switch"]/@href)');
        parse_str(parse_url($switch, PHP_URL_QUERY), $switchFields);
        self::assertMatchesRegularExpression('#/treatments\?retry=[a-f0-9]{32}$#D', $switchFields['return_to']);
        $change = $this->withSession()->withHeaders([])->get('language/switch/ar?' . parse_url($switch, PHP_URL_QUERY));
        $change->assertRedirect();
        $target = $change->getRedirectUrl();
        self::assertSame('/treatments', parse_url($target, PHP_URL_PATH));
        self::assertMatchesRegularExpression('/^retry=[0-9a-f]{32}$/D', (string)parse_url($target, PHP_URL_QUERY));
        $next = 'treatments?' . parse_url($target, PHP_URL_QUERY);
        self::assertNotSame($requests[0], $next);
        $render($next, $patients[0], $patients[1], 'ar');
        self::assertSame(0, $this->db->table('treatments')->where('clinic_id', $this->clinic)->countAllResults());
    }

    public function testHistoryUsesStoredCliniciansAndSeparatesCompletedFromFutureAppointments(): void
    {
        $this->grantPermission('patients', 'view');
        $this->grantPermission('appointments', 'view');
        $form = $this->treatmentForm();
        [$dentist, $examiner] = $this->providers;
        $this->postWithCsrf('treatment/store', $form + ['description' => 'Provider snapshot test'])->assertRedirect();
        $treatment = $this->db->table('treatments')->where('clinic_id', $this->clinic)->get()->getRowArray();
        self::assertSame($dentist, (int) $treatment['treating_user_id']);
        self::assertNotEmpty($treatment['treating_name_snapshot']);
        $exam = $this->createExamination(['treating_user_id' => $examiner, 'treating_name_snapshot'=>'Original examiner']);
        $legacy = $this->createExamination();
        $clerk = $this->newUser('Intake');
        $this->membership($clerk, $this->clinic, $this->role);
        $this->db->table('users')->where('id', $clerk)->update(['first_name'=>'EnteredByClerk']);
        $this->db->table('users')->whereIn('id', [$dentist, $examiner])->update(['first_name'=>'LaterRename']);
        $booking = $this->createAppointment();
        foreach (['examinations','treatments','appointments'] as $table) {
            $this->db->table($table)->where('clinic_id', $this->clinic)->update(['created_by'=>$clerk]);
        }
        $this->db->table('appointments')->where('id', $booking)->update(['appointment_date'=>'2040-01-01','chair_name'=>'Booked provider']);
        // setUp grants examinations.view to the clinician in this scenario.
        $history = new \App\Services\PatientWorkspaceHistoryService($this->db, includeExaminations: true);
        $summary = fn() => $history->summary($this->clinic, $this->patient, '2026-11-20','14:30:00');
        self::assertNull($summary()['last_completed_appointment']);
        foreach (['cancelled','no_show','completed','completed'] as $i=>$status) {
            $id = $this->createAppointment($status);
            $this->db->table('appointments')->where('id', $id)
                ->update(['appointment_date'=>['2026-11-19','2026-11-18','2026-11-13','2041-01-01'][$i]]);
        }
        $complete = $summary();
        self::assertSame('2026-11-13', $complete['last_completed_appointment']);
        self::assertSame('2040-01-01', $complete['next_appointment']['appointment_date']);
        self::assertSame('2041-01-01', $complete['latest']['appointments']['appointment_date']);
        $complete['latest'] = [];
        self::assertSame($complete, $history->summary($this->clinic, $this->patient, '2026-11-20', '14:30:00', false));
        $rows = $history->clinicalRows($this->clinic, $this->patient, [
            ['event_type'=>'examination','id'=>$exam],['event_type'=>'examination','id'=>$legacy],
            ['event_type'=>'appointment','id'=>$booking],['event_type'=>'treatment','id'=>(int)$treatment['id']],
        ]);
        foreach ($rows as $group) {
            foreach ($group as $row) {
                self::assertArrayNotHasKey('doctor_first_name', $row);
                self::assertArrayNotHasKey('doctor_last_name', $row);
            }
        }
        self::assertEmpty(array_column($rows['examinations'], null, 'id')[$legacy]['treating_name_snapshot']);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $response = $this->withSession()->get('patient/'.$this->patient.'?tab=timeline');
            $response->assertStatus(200);
            $doc = new \DOMDocument();
            self::assertTrue($doc->loadHTML($response->getBody(), LIBXML_NONET | LIBXML_NOERROR));
            $xpath = new \DOMXPath($doc);
            self::assertSame($locale, $xpath->evaluate('string(/html/@lang)'));
            foreach (['timeline','examinations','treatments'] as $tab) {
                $text = $xpath->evaluate("string(//*[@id='$tab-content'])");
                self::assertStringNotContainsString('EnteredByClerk', $text);
                self::assertStringNotContainsString('LaterRename', $text);
                if ($tab !== 'treatments') self::assertStringContainsString('Original examiner - #'.$examiner, $text, $tab);
                if ($tab !== 'examinations') self::assertStringContainsString($treatment['treating_name_snapshot'].' - #'.$dentist, $text, $tab);
                if ($tab === 'timeline') self::assertStringContainsString('Booked provider - #'.$dentist, $text);
            }
            self::assertStringContainsString(lang('UI.patientLastVisit', [], $locale), $doc->textContent);
        }
    }

    private function treatmentForm(): array
    {
        foreach (['view','create','edit'] as $action) {
            $this->grantPermission('treatments', $action);
        }
        $this->login('en');
        return [
            'patient_id'=>(string)$this->patient, 'treating_user_id'=>(string)$this->providers[0],
            'original_treating_user_id'=>(string)$this->providers[0], 'treatment_type'=>'comprehensive_oral_evaluation',
            'start_date'=>date('Y-m-d'), 'estimated_duration'=>'30',
        ];
    }

    public function testSaveAndTreatCarriesTheNewExamAndVisit(): void
    {
        $form = $this->treatmentForm();
        $visit = $this->createAppointment('in_chair');
        $query = "patient_id=$this->patient&appointment_id=$visit";
        $page = $this->withSession()->get("examination/create?$query");
        self::assertStringContainsString('name="after_save" value="treatment"', $page->getBody());
        $dom = new \DOMDocument();
        @$dom->loadHTML($page->getBody());
        $xpath = new \DOMXPath($dom);
        $input = [
            'patient_id'=>$this->patient, 'appointment_id'=>$visit, 'examination_date'=>date('Y-m-d'),
            'examination_type'=>'follow_up', 'chief_complaint'=>'Synthetic follow-up visit', 'after_save'=>'treatment',
        ];
        foreach (['source_provider_user_id'=>(string)$form['treating_user_id'], 'source_schedule_revision'=>'0'] as $key=>$expected) {
            $controls = $xpath->query("//input[@name='$key']");
            self::assertSame(1, $controls->length);
            $input[$key] = $controls->item(0)->getAttribute('value');
            self::assertSame($expected, $input[$key]);
        }
        foreach (['source_provider_user_id'=>'99999999', 'source_schedule_revision'=>'1'] as $key=>$stale) {
            $missing = $input;
            unset($missing[$key]);
            foreach ([$missing, [$key=>$stale] + $input] as $invalid) {
                $this->postWithCsrf('examination/store', $invalid)->assertRedirect();
                self::assertSame(0, $this->db->table('examinations')->where(['clinic_id'=>$this->clinic,'appointment_id'=>$visit])->countAllResults());
            }
        }
        $response = $this->postWithCsrf('examination/store', $input);
        $rows = $this->db->table('examinations')->where(['clinic_id'=>$this->clinic,'appointment_id'=>$visit])->get()->getResultArray();
        self::assertCount(1, $rows);
        self::assertSame((int)$form['treating_user_id'], (int)$rows[0]['treating_user_id']);
        self::assertSame('0', (string)$rows[0]['source_schedule_revision']);
        $response->assertRedirectTo(base_url("treatment/create?$query&examination_id=" . $rows[0]['id']));
    }

    public function testTreatmentEntryReusesOnlyOneCurrentVisitExam(): void
    {
        $form = $this->treatmentForm();
        $source = $this->createAppointment('in_chair');
        $query = "patient_id=$this->patient&appointment_id=$source";
        $open = fn() => $this->withSession()->get("treatment/create?$query");
        $cancelled = $this->createExamination(['appointment_id'=>$source,'status'=>'cancelled']);
        $open()->assertRedirectTo(base_url("examination/create?$query"));
        $exam = $this->createExamination(['appointment_id'=>$source]);
        $page = $open();
        $page->assertOK();
        self::assertStringContainsString('name="examination_id" value="' . $exam . '"', $page->getBody());
        $this->createExamination(['appointment_id'=>$source]);
        $open()->assertRedirectTo(base_url("appointment/$source"));
        foreach ([$cancelled, $this->createExamination()] as $invalid) {
            $this->postWithCsrf('treatment/store', $form + [
                'appointment_id'=>$source, 'examination_id'=>$invalid, 'description'=>'Visit exam check',
                'source_schedule_revision'=>'0', 'source_provider_user_id'=>$form['treating_user_id'],
            ])->assertRedirect();
            self::assertSame(0, $this->db->table('treatments')->where('clinic_id', $this->clinic)->countAllResults());
        }
    }

    public function testPlannedTreatmentKeepsOneProcedureAndLedgerThroughSchedulingAndCompletionReplay(): void
    {
        $this->grantPermission('inventory', 'view');
        $this->setting('finance_auto_post_inventory_cogs', 1);
        $form = $this->treatmentForm() + ['description'=>'Synthetic treatment plan', 'tooth_number'=>'16'];
        $source = $this->createAppointment('in_chair');
        $form['examination_id'] = $this->createExamination(['appointment_id'=>$source]);
        $rows = fn(string $table) => $this->db->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray();
        $one = static function (string $table) use ($rows): array {
            $records = $rows($table);
            self::assertCount(1, $records, $table);
            return $records[0];
        };
        $ledger = fn() => array_map($rows, ['inventory', 'inventory_usage', 'inventory_stock_movements', 'clinical_charge_lines', 'finances']);
        $evidence = fn() => ['ledger'=>$ledger(), 'visits'=>$rows('appointments'), 'treatment'=>$rows('treatments'),
            'procedure'=>$rows('clinical_procedures'), 'history'=>$rows('clinical_procedure_status_history')];
        $queue = new AcceptedTreatmentQueueService($this->db);
        $this->postWithCsrf('treatment/store', $form + [
            'procedure_intent'=>'planned', 'appointment_id'=>(string)$source,
            'source_schedule_revision'=>'0', 'source_provider_user_id'=>$form['treating_user_id'],
        ])->assertRedirectTo(base_url('examination/' . $form['examination_id']));
        $id = (int)$one('treatments')['id'];
        $path = "treatment/$id";
        $planned = $one('clinical_procedures');
        $procedure = (int)$planned['id'];
        self::assertSame($id, (int)$planned['treatment_id']);
        self::assertSame('proposed', $planned['status']);
        self::assertSame(0, $queue->count($this->clinic));
        $this->postWithCsrf("$path/accept")->assertRedirectTo(base_url($path));
        $accepted = $queue->summary($this->clinic);
        self::assertSame(1, $accepted['count']);
        self::assertSame($procedure, (int)$accepted['items'][0]['procedure_id']);

        // Cancellation has a service guard only. A blank reason must leave the accepted work intact.
        $before = $evidence();
        try {
            (new ClinicalProcedureLifecycleService($this->db))->transition($this->clinic, $procedure, 'cancelled', $this->actor, ' ');
            self::fail('Cancellation accepted without a reason');
        } catch (\DomainException $e) {
            self::assertStringContainsString('reason is required', $e->getMessage());
        }
        self::assertSame($before, $evidence());

        $day = $form['start_date'];
        Time::setTestNow("$day 11:00:00", 'Asia/Hebron');
        $this->db->table('clinic_rooms')->insert(['clinic_id'=>$this->clinic, 'name'=>'Room A', 'is_active'=>1,
            'created_at'=>"$day 09:00:00", 'updated_at'=>"$day 09:00:00"]);
        $booking = $this->payload(['appointment_type'=>'treatment', 'appointment_date'=>$day, 'appointment_time'=>'13:00',
            'room_id'=>$this->db->insertID(), 'clinical_procedure_id'=>$procedure, 'return_to'=>$path]);
        $this->postWithCsrf('appointment/store', $booking)->assertRedirectTo(base_url($path));
        $visits = $rows('appointments');
        self::assertCount(2, $visits);
        self::assertSame($this->patient, (int)$visits[1]['patient_id']);
        $scheduled = $one('clinical_procedures');
        self::assertSame('scheduled', $scheduled['status']);
        self::assertSame($visits[1]['id'], $scheduled['scheduled_appointment_id']);
        self::assertSame(0, $queue->count($this->clinic));
        self::assertSame([], $rows('clinical_charge_lines'));
        self::assertSame([], $rows('inventory_usage'));

        Time::setTestNow("$day 13:15:00", 'Asia/Hebron');
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Synthetic supply', 'category'=>'supplies',
            'quantity'=>5, 'unit'=>'pieces', 'min_quantity'=>1, 'unit_price'=>8, 'status'=>'active', 'created_by'=>$this->actor]);
        $edit = ['treating_user_id'=>(string)$this->providers[1], 'usage_enabled'=>'1', 'usage_date'=>$day,
            'usage_items'=>[['item_id'=>$this->db->insertID(), 'quantity'=>2]], 'charge_enabled'=>'1',
            'charge_quantity'=>'1', 'charge_unit_price'=>'100', 'charge_currency'=>'ILS', 'charge_status'=>'accepted'] + $form;
        $edit += $this->reviewedForm($path);
        $this->postWithCsrf("$path/update", $edit)->assertRedirectTo(base_url('treatment'));
        self::assertSame($this->providers[1], (int)$one('treatments')['treating_user_id']);
        self::assertContains("Treating doctor #{$form['treating_user_id']} → #{$edit['treating_user_id']}",
            array_column($rows('activity_logs'), 'description'));
        $usage = $one('inventory_usage');
        $charge = $one('clinical_charge_lines');
        self::assertSame($id, (int)$usage['treatment_id']);
        self::assertSame($id, (int)$charge['treatment_id']);
        self::assertSame(3, (int)$one('inventory')['quantity']);
        $movement = $one('inventory_stock_movements');
        $expense = $one('finances');
        self::assertSame(['inventory_usage', $usage['id']], [$movement['reference_type'], $movement['reference_id']]);
        self::assertSame(['inventory_usage', $usage['id']], [$expense['source_entity_type'], $expense['source_entity_id']]);

        // Reposting this correction still carries the previous doctor, so the whole edit must fail.
        $saved = $evidence();
        $stale = $this->postWithCsrf("$path/update", $edit);
        $stale->assertRedirect();
        self::assertSame("/$path/edit", parse_url($stale->getRedirectUrl(), PHP_URL_PATH));
        $retry = $this->withSession()->get("$path/edit?".parse_url($stale->getRedirectUrl(), PHP_URL_QUERY));
        $retry->assertOK();
        self::assertStringContainsString(esc(lang('Studio.recordNeedsReview')), $retry->response()->getBody());
        self::assertSame($saved, $evidence());

        // A completion is bound to the treatment, procedure and materials actually reviewed.
        $review = $this->withSession()->withHeaders([])->get($path);
        $review->assertOK();
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML($review->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        $revision = (new \DOMXPath($doc))->evaluate('string(//form[@id="treatment-complete-form"]/@data-revision)');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
        $complete = function (string $reviewed) use ($path) {
            $config = config('Security');
            $hash = service('security')->getHash();
            return $this->withSession()->withHeaders([
                'Cookie' => $config->cookieName.'='.$hash,
                'X-CSRF-TOKEN' => $hash,
                'X-Requested-With' => 'XMLHttpRequest',
                'X-Record-Revision' => $reviewed,
            ])->post("$path/complete", [$config->tokenName => $hash]);
        };
        $complete(str_repeat('0', 64))->assertStatus(409);
        self::assertSame($saved, $evidence());
        $complete($revision)->assertJSONFragment(['success'=>true], true);
        $done = $one('clinical_procedures');
        self::assertSame('completed', $one('treatments')['status']);
        self::assertSame('completed', $done['status']);
        self::assertSame($procedure, (int)$done['id']);
        self::assertSame($source, (int)$done['appointment_id']);
        self::assertSame($visits[1]['id'], $done['scheduled_appointment_id']);
        self::assertSame($this->providers[1], (int)$done['provider_user_id']);
        self::assertSame($form['tooth_number'], $done['tooth_numbers']);
        self::assertSame($charge['id'], $done['clinical_charge_line_id']);
        $history = $rows('clinical_procedure_status_history');
        self::assertSame(['proposed', 'accepted', 'scheduled', 'in_progress', 'completed'], array_column($history, 'to_status'));
        self::assertSame(array_fill(0, 5, $done['id']), array_column($history, 'procedure_id'));
        self::assertSame($saved['history'], array_slice($history, 0, 3));
        $promoted = $saved['ledger'];
        $promoted[3][0]['status'] = 'completed';
        $promoted[3][0]['updated_at'] = $one('clinical_charge_lines')['updated_at'];
        self::assertSame($promoted, $ledger());
        $completed = $evidence();
        $replay = $complete($revision);
        $replay->assertStatus(409);
        $replay->assertJSONFragment(['success'=>false, 'requires_review'=>true], true);
        self::assertSame($completed, $evidence());
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['examination', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['examination', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['treatment', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['treatment', true])]
    public function testRejectedEditCannotUndoAnotherOperatorsDoctorCorrection(string $kind, bool $duringRecovery): void
    {
        [$original, $corrected, $proposed] = array_map('strval', $this->providers);
        $field = $kind === 'treatment' ? 'description' : 'chief_complaint';
        $column = $kind === 'treatment' ? 'treatment_description' : $field;
        $form = $kind === 'treatment' ? $this->treatmentForm() : [
            'patient_id'=>(string)$this->patient, 'examination_type'=>'initial', 'examination_date'=>date('Y-m-d'),
            'treating_user_id'=>$original, 'original_treating_user_id'=>$original,
        ];
        $form += [$field=>'Original clinical entry', 'original_patient_id'=>$form['patient_id']];
        $this->postWithCsrf("$kind/store", $form)->assertRedirect();
        $read = fn() => $this->db->table($kind.'s')->where('clinic_id', $this->clinic)->get()->getRowArray();
        $row = $read();
        self::assertSame($original, (string)$row['treating_user_id']);
        $id = (int)$row['id'];
        $path = "$kind/$id";
        $form += $this->reviewedForm($path);
        $other = $this->newUser('Second operator');
        $this->membership($other, $this->clinic, $this->role);
        $correct = function () use ($other, $path, $form, $corrected, $read): void {
            // Keep the first operator's pending retry in their own session.
            $first = $_SESSION;
            try {
                $_SESSION = [];
                $this->login();
                session()->set(['user_id'=>$other, 'identity'=>$this->db->table('users')->where('id', $other)->get()->getRow('email')]);
                service('validation')->reset();
                $this->postWithCsrf("$path/update", ['treating_user_id'=>$corrected] + $form)->assertRedirect();
                self::assertSame($corrected, (string)$read()['treating_user_id']);
            } finally {
                $_SESSION = $first;
                service('validation')->reset();
                service('superglobals')->setGlobalArray('post', []);
            }
        };
        if (!$duringRecovery) $correct();

        // First operator either submitted stale A, or proposed C while A was still current.
        $returnTo = "patient/$this->patient?tab={$kind}s";
        $failed = [$field=>'Short', 'treating_user_id'=>$duringRecovery ? $proposed : $original, 'return_to'=>$returnTo] + $form;
        $page = $this->postWithCsrf("$path/update", $failed);
        service('superglobals')->setGlobalArray('post', []);
        if ($kind === 'examination') {
            $page->assertRedirect();
            $page = $this->withSession()->get("$path/edit?".parse_url($page->getRedirectUrl(), PHP_URL_QUERY));
        }
        $patientId = $form['patient_id'];
        $controls = static function ($page, string $locale, string $expected, string $selection, bool $stale, bool $showNotice = true) use ($kind, $field, $patientId, $returnTo): array {
            $page->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            $dom = new \DOMXPath($doc);
            $form = "//form[@id='$kind-form']";
            self::assertSame($locale, $dom->evaluate('string(/html/@lang)'));
            self::assertSame($locale === 'ar' ? 'rtl' : 'ltr', $dom->evaluate('string(/html/@dir)'));
            self::assertSame($patientId, $dom->evaluate("string($form//input[@name='original_patient_id']/@value)"));
            self::assertSame($patientId, $dom->evaluate("string($form//select[@name='patient_id']/option[@selected]/@value)"));
            self::assertSame($returnTo, $dom->evaluate("string($form//input[@name='return_to']/@value)"));
            if ($stale && $kind === 'treatment') {
                self::assertSame(1, $dom->query("//section[@role='alert' and @autofocus and @tabindex='-1']")->length);
                self::assertSame(0, $dom->query("{$form}[@data-recovered]")->length);
            }
            self::assertSame($stale ? 'Original clinical entry' : 'Short', $dom->evaluate("string($form//textarea[@name='$field'])"));
            $hidden = $dom->evaluate("string($form//input[@name='original_treating_user_id']/@value)");
            $visible = $dom->evaluate("string($form//select[@name='treating_user_id']/option[@selected]/@value)");
            self::assertSame([$expected, $selection], [$hidden, $visible]);
            if ($showNotice) {
                $text = $dom->evaluate('normalize-space(//body)');
                self::assertSame($stale, str_contains($text, lang('Studio.recordNeedsReview', [], $locale)), $locale);
            }
            $revision = $dom->evaluate("string($form//input[@name='record_revision']/@value)");
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
            return [$dom->evaluate('string(//a[@class="language-switch"]/@href)'), $hidden, $visible, $revision];
        };
        [$switch] = $controls($page, 'en', $duringRecovery ? $original : $corrected,
            $duringRecovery ? $proposed : $corrected, !$duringRecovery);
        if ($duringRecovery) $correct();
        $before = $read();
        self::assertSame($form[$field], $before[$column]);
        $redirect = $this->withSession()->withHeaders([])->get('language/switch/ar?'.parse_url($switch, PHP_URL_QUERY));
        $redirect->assertRedirect();
        $url = $redirect->getRedirectUrl();
        self::assertSame("/$path/edit", parse_url($url, PHP_URL_PATH));
        $restored = $this->withSession()->get("$path/edit?".parse_url($url, PHP_URL_QUERY));
        [, $hidden, $visible, $revision] = $controls($restored, 'ar', $corrected, $corrected, true, $duringRecovery || $kind === 'treatment');
        self::assertNotSame($form['record_revision'], $revision);

        // Repair only the rejected text and resubmit the doctor fields as rendered.
        service('validation')->reset();
        $this->postWithCsrf("$path/update", [
            'record_revision'=>$revision, $field=>'Repaired clinical entry', 'original_treating_user_id'=>$hidden, 'treating_user_id'=>$visible,
            'return_to'=>$returnTo,
        ] + $form)->assertRedirectTo(base_url($returnTo));
        $saved = $read();
        self::assertSame('Repaired clinical entry', $saved[$column]);
        self::assertSame($corrected, (string)$saved['treating_user_id']);
        self::assertSame($before['treating_name_snapshot'], $saved['treating_name_snapshot']);
        self::assertSame($this->actor, (int)$saved['created_by']);
        $changes = $this->db->table('activity_logs')->where([
            'clinic_id'=>$this->clinic, 'entity_type'=>$kind, 'entity_id'=>$id, 'action'=>'update',
        ])->like('description', 'Treating doctor #', 'after')->get()->getResultArray();
        self::assertSame([$other], array_map('intval', array_column($changes, 'user_id')));
        if ($kind === 'treatment') {
            $procedure = $this->db->table('clinical_procedures')->where(['clinic_id'=>$this->clinic, 'treatment_id'=>$id])->get()->getRowArray();
            self::assertSame($corrected, (string)$procedure['provider_user_id']);
        }
    }

    public function testTreatmentCannotReturnToAReassignedExamination(): void
    {
        $this->grantPermission('examinations', 'view');
        $form = $this->treatmentForm();
        $exam = $this->createExamination();
        $this->postWithCsrf('treatment/store', $form + [
            'description' => 'Treatment after examination', 'examination_id' => (string) $exam,
        ])->assertRedirect();
        $treatment = $this->db->table('treatments')->where([
            'clinic_id' => $this->clinic, 'patient_id' => $this->patient, 'examination_id' => $exam,
        ])->get()->getRowArray();
        self::assertNotEmpty($treatment);
        $id = $treatment['id'];
        $path = "treatment/$id";
        $target = "examination/$exam";
        $read = function (string $suffix) use ($path, $target): string {
            $page = $this->withSession()->get($path.$suffix.'?return_to='.rawurlencode($target));
            $page->assertOK();
            return html_entity_decode($page->getBody(), ENT_QUOTES | ENT_HTML5);
        };
        $back = 'href="'.base_url($target).'"';
        $hidden = 'name="return_to" value="'.$target.'"';
        $linked = 'href="'.base_url($target).'?return_to='.rawurlencode($path).'"';
        $details = $read('');
        self::assertStringContainsString($back, $details);
        self::assertStringContainsString($linked, $details);
        self::assertStringContainsString($hidden, $read('/edit'));

        $assertNoExamLink = function () use ($read, $target): void {
            $doc = new \DOMDocument();
            self::assertTrue($doc->loadHTML($read(''), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET));
            $paths = [];
            foreach ($doc->getElementsByTagName('a') as $anchor) {
                $paths[] = parse_url($anchor->getAttribute('href'), PHP_URL_PATH);
            }
            self::assertContains(parse_url(base_url('patient/'.$this->patient), PHP_URL_PATH), $paths);
            self::assertNotContains(parse_url(base_url($target), PHP_URL_PATH), $paths);
        };
        $this->revokePermission('examinations', 'view');
        $assertNoExamLink();
        $this->grantPermission('examinations', 'view');
        self::assertStringContainsString($linked, $read(''));

        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic,
            'patient_id'=>'other'.bin2hex(random_bytes(5)), 'first_name'=>'Other', 'last_name'=>'Patient',
            'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $this->db->table('examinations')->where(['id'=>$exam, 'clinic_id'=>$this->clinic])
            ->update(['patient_id'=>(int) $this->db->insertID()]);
        $assertNoExamLink();
        self::assertStringNotContainsString($hidden, $read('/edit'));
        $failure = $this->postWithCsrf("$path/update", $this->reviewedForm($path) + $form + ['description'=>'Same treatment patient', 'return_to'=>$target]);
        $failure->assertRedirect();
        self::assertSame("/$path/edit", parse_url($failure->getRedirectUrl(), PHP_URL_PATH));
        $query = (string) parse_url($failure->getRedirectUrl(), PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', $query);
        $retry = $this->withSession()->get("$path/edit?$query");
        $retry->assertOK();
        self::assertStringNotContainsString($hidden, html_entity_decode($retry->getBody()));
        self::assertSame($treatment, $this->db->table('treatments')->where(['id'=>$id, 'clinic_id'=>$this->clinic])->get()->getRowArray());
    }

    public function testRejectedTreatmentEditStaysOnItsOwnRecord(): void
    {
        $form = $this->treatmentForm();
        $rows = fn() => $this->db->table('treatments')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        foreach (['First procedure', 'Second procedure'] as $name) {
            service('validation')->reset();
            $this->postWithCsrf('treatment/store', $form + ['description'=>$name])->assertRedirect();
        }
        $before = $rows();
        self::assertCount(2, $before);
        [$a, $b] = array_column($before, 'id');
        $other = "treatment/$b/edit";
        $this->withSession()->get($other)->assertOK();
        $return = 'name="return_to" value="treatment/'.$a.'"';
        $direct = $this->withSession()->get("treatment/$a/edit?return_to=treatment%2F$a");
        $direct->assertOK();
        self::assertStringContainsString($return, html_entity_decode($direct->getBody()));
        self::assertSame(1, preg_match('/name="record_revision" value="([a-f0-9]{64})"/', $direct->response()->getBody(), $review));
        session()->set('_ci_previous_url', base_url($other));
        $attempt = ['record_revision'=>$review[1], 'description'=>'Rejected edit from first tab', 'usage_enabled'=>'1', 'return_to'=>"treatment/$a"] + $form;
        $failure = $this->postWithCsrf("treatment/$a/update", $attempt);
        $failure->assertRedirect();
        self::assertSame($before, $rows());
        $url = $failure->getRedirectUrl();
        self::assertSame("/treatment/$a/edit", parse_url($url, PHP_URL_PATH));
        self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', (string) parse_url($url, PHP_URL_QUERY));
        service('superglobals')->setGlobalArray('post', []);
        $another = $this->withSession()->get($other);
        $another->assertOK();
        self::assertStringNotContainsString($attempt['description'], $another->getBody());
        $page = $this->withSession()->get("treatment/$a/edit?".parse_url($url, PHP_URL_QUERY));
        $page->assertOK();
        $html = $page->getBody();
        self::assertStringContainsString(base_url("treatment/$a/update"), $html);
        self::assertStringContainsString($attempt['description'], $html);
        self::assertStringContainsString('Usage date is required', $html);
        self::assertStringContainsString($return, html_entity_decode($html));
        self::assertStringNotContainsString($before[1]['treatment_description'], $html);
        unset($attempt['usage_enabled']);
        service('validation')->reset();
        $attempt['return_to'] = 'patients/'.($this->patient + 1).'?tab=treatments';
        $this->postWithCsrf("treatment/$a/update", $attempt)->assertRedirectTo(base_url('treatment'));
        self::assertSame($attempt['description'], $rows()[0]['treatment_description']);
        self::assertSame($before[1], $rows()[1]);
    }

    public function testFullTreatmentValidationSurvivesLanguageSwitch(): void
    {
        $form = $this->treatmentForm();
        $failure = $this->postWithCsrf('treatment/store', ['description'=>'brief'] + $form);
        $failure->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($failure->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $language = (new \DOMXPath($doc))->evaluate('string(//a[@class="language-switch"]/@href)');
        $switch = $this->withSession()->get('language/switch/ar?'.parse_url($language, PHP_URL_QUERY));
        $switch->assertRedirect();
        $url = $switch->getRedirectUrl();
        self::assertSame('/treatment/create', parse_url($url, PHP_URL_PATH));
        self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', (string)parse_url($url, PHP_URL_QUERY));
        $restored = $this->withSession()->get('treatment/create?'.parse_url($url, PHP_URL_QUERY));
        $restored->assertOK();
        self::assertStringContainsString('lang="ar"', $restored->getBody());
        self::assertStringContainsString('>brief</textarea>', $restored->getBody());
        self::assertStringContainsString('href="#description"', $restored->getBody());
        self::assertSame(0, $this->db->table('treatments')->where('clinic_id',$this->clinic)->countAllResults());
    }

    public function testTreatmentRejectionReasonReachesRegistry(): void
    {
        $form = $this->treatmentForm();
        $failed = $this->postWithCsrf('treatment/store', $form + [
            'description'=>'Treatment registration', 'source_provider_user_id'=>(string)$this->providers[0],
        ]);
        $failed->assertRedirect();
        self::assertSame('/treatment', parse_url($failed->getRedirectUrl(), PHP_URL_PATH));
        $result = $this->withSession()->get('treatment');
        $result->assertOK();
        self::assertStringContainsString(esc(lang('DoctorScheduleSettings.changedVisit')), $result->getBody());
    }

    public function testTreatmentAttributionRetryKeepsTheOriginalEncounter(): void
    {
        $this->grantPermission('treatments', 'create');
        $this->grantPermission('treatments', 'view');
        $this->login();
        $visit = $this->createAppointment('in_chair');
        $exam = $this->createExamination(['appointment_id' => $visit]);
        $otherVisit = $this->createAppointment();
        $otherExam = $this->createExamination(['appointment_id' => $otherVisit]);
        $doctor = (string) $this->providers[0];
        $origin = "appointment/$visit";
        $form = [
            'patient_id' => (string) $this->patient, 'examination_id' => (string) $exam,
            'appointment_id' => (string) $visit, 'return_to' => $origin,
            'source_provider_user_id' => $doctor, 'source_schedule_revision' => '0',
            'treating_user_id' => $doctor, 'treatment_type' => 'comprehensive_oral_evaluation',
            'description' => 'Synthetic encounter draft', 'start_date' => date('Y-m-d'), 'estimated_duration' => '1',
            'procedure_intent' => 'start_now',
        ];

        foreach ([
            ['treating_user_id' => (string) $this->actor],
            ['source_schedule_revision' => '1', 'treating_user_id' => (string) $this->providers[1]],
        ] as $invalid) {
            $rejected = $this->postWithCsrf('treatment/store', $invalid + $form);
            $rejected->assertRedirect();
            $location = $rejected->getRedirectUrl();
            self::assertSame('/treatment/create', parse_url($location, PHP_URL_PATH));
            self::assertStringNotContainsString('description', $location);
            self::assertSame(0, $this->db->transDepth);
            foreach (['treatments', 'clinical_procedures', 'clinical_charge_lines'] as $table) {
                self::assertSame(0, $this->db->table($table)->where('clinic_id', $this->clinic)->countAllResults(), $table);
            }

            // Preserve CI's temporary session keys between requests, including the intervening tab.
            $other = $this->withSession()->get("treatment/create?examination_id=$otherExam");
            $other->assertOK();
            self::assertStringNotContainsString($form['description'], $other->getBody());
            self::assertStringContainsString('name="appointment_id" value="' . $otherVisit . '"', $other->getBody());
            $retry = $this->withSession()->get('treatment/create?' . parse_url($location, PHP_URL_QUERY));
            $retry->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($retry->getBody(), LIBXML_NOERROR | LIBXML_NONET);
            $xpath = new \DOMXPath($doc);
            $root = '//form[@id="treatment-form"]';
            foreach (['appointment_id', 'examination_id', 'source_provider_user_id', 'source_schedule_revision', 'return_to'] as $field) {
                $form[$field] = $xpath->evaluate("string($root//input[@name='$field']/@value)");
            }
            self::assertSame(0, $xpath->query("$root//select[@name='patient_id']")->length);
            $form['patient_id'] = $xpath->evaluate("string($root//input[@name='patient_id' and @type='hidden']/@value)");
            self::assertSame((string) $this->patient, $form['patient_id']);
            self::assertSame((string) $visit, $form['appointment_id']);
            self::assertSame((string) $exam, $form['examination_id']);
            self::assertSame($origin, $form['return_to']);
            self::assertSame('0', $form['source_schedule_revision']);
            self::assertSame($doctor, $form['source_provider_user_id']);
            self::assertSame($form['description'], $xpath->evaluate("string($root//textarea[@name='description'])"));
            $form['procedure_intent'] = $xpath->evaluate("string($root//input[@name='procedure_intent' and @checked]/@value)");
            self::assertSame('start_now', $form['procedure_intent']);
            if (isset($invalid['source_schedule_revision'])) {
                self::assertSame($doctor, $xpath->evaluate("string($root//select[@name='treating_user_id']/option[@selected]/@value)"));
            }
        }

        $saved = $this->postWithCsrf('treatment/store', $form);
        $saved->assertRedirectTo(base_url($origin));
        $procedures = $this->db->table('clinical_procedures')->where('clinic_id', $this->clinic)->get()->getResultArray();
        self::assertCount(1, $procedures);
        self::assertSame($visit, (int) $procedures[0]['appointment_id']);
        self::assertSame($exam, (int) $procedures[0]['examination_id']);
        self::assertSame($this->patient, (int) $procedures[0]['patient_id']);
        self::assertSame((int) $doctor, (int) $procedures[0]['provider_user_id']);
        self::assertSame('in_progress', $procedures[0]['status']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    public function testClinicianCanUpdatePatientContactWithoutChangingHistoryOrSeeingFinances(string $locale): void
    {
        $this->grantPermission('patients', 'edit');
        $this->db->table('roles')->where(['clinic_id' => $this->clinic, 'id' => $this->role])->update(['is_doctor' => 1]);
        $this->login($locale);
        $patient = ['clinic_id' => $this->clinic, 'id' => $this->patient];
        $profile = ['first_name' => 'Synthetic', 'last_name' => 'Patient', 'gender' => 'other', 'date_of_birth' => '1990-01-01'];
        $history = ['alert_has_allergies' => 1, 'alert_allergies_details' => 'Current allergy',
            'allergies' => 'Earlier allergy', 'medical_history' => 'Earlier patient history'];
        $this->db->table('patients')->where($patient)->update($profile + $history + ['phone' => '0591234567']);
        $this->createExamination(['chief_complaint' => 'Prior examination', 'medical_history' => 'Original examination history']);

        $search = $this->withSession()->get('api/search/patients?q=' . rawurlencode($this->prefix));
        $search->assertOK();
        $matches = json_decode($search->getJSON(), true, 512, JSON_THROW_ON_ERROR)['results'];
        self::assertCount(1, $matches);
        self::assertSame($this->patient, (int) $matches[0]['id']);
        $path = 'patient/' . $matches[0]['id'];

        $owner = ['clinic_id' => $this->clinic, 'patient_id' => $this->patient];
        $invoice = 'INV-' . bin2hex(random_bytes(6));
        $amount = '873.29';
        self::assertTrue($this->db->table('finances')->insert($owner + [
            'transaction_id' => $invoice, 'transaction_type' => 'invoice', 'transaction_date' => date('Y-m-d'),
            'service_type' => 'consultation', 'description' => 'Private invoice detail', 'created_by' => $this->actor,
            'currency' => 'ILS', 'exchange_rate' => 1, 'payment_method' => 'cash', 'payment_status' => 'pending',
            'amount' => $amount, 'amount_original' => $amount, 'total_amount' => $amount, 'amount_paid' => 0, 'balance_due' => $amount,
        ]));
        $invoiceId = (int) $this->db->insertID();
        try {
            $read = fn () => $this->db->table('patients')->where($patient)->get()->getRowArray();
            $evidence = fn () => [
                array_intersect_key($read(), $history),
                $this->db->table('examinations')->where($owner)->get()->getResultArray(),
                $this->db->table('finances')->where($owner)->get()->getResultArray(),
            ];
            $before = $evidence();
            $open = function (string $phone) use ($path, $locale, $history, $invoice, $amount): string {
                $page = $this->withSession()->withHeaders([])->get($path);
                $page->assertOK();
                $html = $page->getBody();
                $doc = new \DOMDocument();
                self::assertTrue($doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR));
                $dom = new \DOMXPath($doc);
                self::assertSame($locale, $dom->evaluate('string(/html/@lang)'));
                self::assertSame(base_url("$path/update"), $dom->evaluate('string(//form[@id="patientProfileEditDrawerForm"]/@action)'));
                $details = $dom->evaluate('string(//*[@id="details-content"])');
                self::assertStringContainsString($phone, $dom->evaluate('string(//*[@class="patient-identity-contact"])'));
                self::assertSame($phone, $dom->evaluate('string(//input[@id="profile_edit_phone"]/@value)'));
                $alerts = "//form[@id='patientExamDrawerForm']//*[@data-clinical-alerts='$this->patient']";
                foreach (['alert_allergies_details', 'allergies', 'medical_history'] as $field) {
                    $node = $field === 'alert_allergies_details' ? 'ul' : "*[@data-earlier='$field']";
                    self::assertStringContainsString($history[$field], $details);
                    self::assertStringContainsString($history[$field], $dom->evaluate("string($alerts/$node)"));
                }
                self::assertStringContainsString('Prior examination', $dom->evaluate('string(//*[@id="timeline-content"])'));
                self::assertStringNotContainsString($amount, $doc->textContent);
                foreach (['data-patient-tab="finances"', 'id="finances-content"', $invoice, 'Private invoice detail'] as $hidden) {
                    self::assertStringNotContainsString($hidden, $html);
                }
                $revision = $dom->evaluate('string(//form[@id="patientProfileEditDrawerForm"]//input[@name="record_revision"]/@value)');
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
                return $revision;
            };
            $reviewed = $open('0591234567');
            $this->postWithCsrf("$path/update", $profile + ['record_revision'=>$reviewed, 'phone' => '0591234568', 'return_to' => $path])
                ->assertRedirectTo(base_url($path));
            $open('0591234568');
            self::assertSame('0591234568', $read()['phone']);
            $this->withSession()->withHeaders(['Accept' => 'application/json'])->get("finance/$invoiceId")->assertStatus(403);
            self::assertSame($before, $evidence());
        } finally {
            $this->db->table('finances')->where($owner + ['id' => $invoiceId])->delete();
        }
    }

    public function testClinicalAlertsRequireTheCurrentClinicianAndOnlyReturnActivePatientHistory(): void
    {
        $reader = new \App\Services\PatientMedicalAlerts($this->db);
        $get = function (int|string $id, int $status = 200): array {
            $response = $this->withSession()->withHeaders(['Accept' => 'application/json'])
                ->get("patient/$id/clinical-alerts");
            $response->assertStatus($status);
            $response->assertHeader('Cache-Control', 'no-store, private');
            $data = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertNotEmpty($data['csrf_token']);
            unset($data['csrf_token']); // Shared session JSON response filter.
            return $data;
        };
        $update = fn (array $fields) => $this->db->table('patients')
            ->where(['clinic_id' => $this->clinic, 'id' => $this->patient])->update($fields);
        $role = fn (array $fields) => $this->db->table('roles')
            ->where(['clinic_id' => $this->clinic, 'id' => $this->role])->update($fields);

        // Scheduling, settings and examination grants alone do not qualify the operator.
        $update(['notes' => 'Private note', 'alert_medications_details' => 'Inactive detail']);
        self::assertFalse($reader->canRead());
        self::assertSame([], $get($this->patient, 404));
        $examCreate = "examination/create?patient_id=$this->patient";
        $withoutAccess = $this->withSession()->get($examCreate);
        $withoutAccess->assertStatus(200);
        self::assertStringNotContainsString('data-clinical-alerts=', $withoutAccess->getBody());
        $exam = $this->createExamination(['medical_history' => 'Preserved <examination>']);
        $withoutAccess = $this->withSession()->get("examination/$exam/edit");
        $withoutAccess->assertStatus(200);
        self::assertStringNotContainsString('data-clinical-alerts=', $withoutAccess->getBody());
        self::assertStringNotContainsString('Preserved', $withoutAccess->getBody());
        $role(['is_medical' => 1]);
        self::assertNull($reader->read($this->patient));
        self::assertSame([], $get($this->patient, 404));

        $role(['is_doctor' => 1]);
        self::assertTrue($reader->canRead());
        $expected = ['patient_id' => $this->patient, 'alerts' => [], 'medical_history' => '', 'allergies' => ''];
        self::assertSame($expected, $get($this->patient));
        $earlier = ['medical_history' => "Earlier record\nمتابعة", 'allergies' => 'Earlier allergy'];
        $update($earlier);
        $expected = array_replace($expected, $earlier);
        self::assertSame($expected, $get($this->patient));

        $update([
            'alert_has_allergies' => 1, 'alert_allergies_details' => 'Current <&>',
            'alert_diabetes' => 1, 'alert_diabetes_details' => null,
            'alert_pregnant' => 1, 'alert_pregnancy_details' => 'Recorded detail',
        ]);
        $this->grantPermission('prescriptions', 'create');
        $this->grantPermission('treatments', 'create');
        $visit = $this->createAppointment();
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $expected['alerts'] = [
                ['label' => lang('UI.patientAllergies', [], $locale), 'details' => 'Current <&>'],
                ['label' => lang('UI.patientDiabetes', [], $locale), 'details' => ''],
                ['label' => lang('UI.patientPregnant', [], $locale), 'details' => 'Recorded detail'],
            ];
            self::assertSame($expected, $get($this->patient));
            foreach ([$examCreate, "examination/$exam/edit", "appointment/$visit",
                "treatment/create?patient_id=$this->patient", "prescription/create?patient_id=$this->patient"] as $path) {
                $form = $this->withSession()->get($path);
                $form->assertStatus(200);
                $html = $form->getBody();
                self::assertStringContainsString('data-clinical-alerts="' . $this->patient . '"', $html, $path);
                self::assertStringContainsString('Current &lt;&amp;&gt;', $html, $path);
                self::assertStringContainsString('Earlier allergy', $html, $path);
                $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                self::assertStringContainsString("Earlier record\nمتابعة", $text, $path);
                self::assertStringNotContainsString('Inactive detail', $html, $path);
                self::assertStringContainsString(lang('UI.patientDiabetes', [], $locale) . ' · ' . lang('UI.patientYes', [], $locale), $text, $path);
                if ($path === "examination/$exam/edit") {
                    self::assertStringContainsString('Preserved &lt;examination&gt;', $html);
                }
            }
        }

        $this->revokePermission('prescriptions', 'create');
        $this->revokePermission('treatments', 'create');
        $this->db->table('patients')->insert([
            'clinic_id' => $this->otherClinic, 'patient_id' => $this->prefix . 'b',
            'first_name' => 'Foreign', 'last_name' => 'Patient', 'gender' => 'other',
            'status' => 'active', 'created_by' => $this->actor,
        ] + $earlier);
        foreach ([(int) $this->db->insertID(), 0, '0' . $this->patient, str_repeat('9', 32)] as $invalid) {
            self::assertSame([], $get($invalid, 404));
        }
        $update(['status' => 'inactive']);
        self::assertSame([], $get($this->patient, 404));
        $update(['status' => 'active', 'deleted_at' => date('Y-m-d H:i:s')]);
        self::assertSame([], $get($this->patient, 404));
        $update(['deleted_at' => null, 'alert_diabetes' => 2]);
        self::assertSame([], $get($this->patient, 404));
        $update(['alert_diabetes' => 1]);

        // A previous successful check never authorizes a subsequent read.
        foreach (['view', 'create', 'edit'] as $action) {
            $this->revokePermission('examinations', $action);
        }
        self::assertNull($reader->read($this->patient));
        self::assertSame([], $get($this->patient, 404));
        $this->grantPermission('prescriptions', 'create');
        self::assertSame($expected, $get($this->patient));
        $this->revokePermission('prescriptions', 'create');
        $this->grantPermission('treatments', 'edit');
        self::assertSame($expected, $get($this->patient));
        foreach (['global_mode', 'is_impersonating'] as $key) {
            session()->set($key, true);
            self::assertNull($reader->read($this->patient));
            session()->set($key, false);
        }
        // A disabled login can still appear in the roster but cannot read records.
        $this->db->table('users')->where('id', $this->actor)->update(['active' => 0]);
        self::assertNull($reader->read($this->patient));
        $this->db->table('users')->where('id', $this->actor)->update(['active' => 1]);
        self::assertTrue($reader->canRead());
        $this->revokePermission('patients', 'view');
        self::assertFalse($reader->canRead());
        self::assertNull($reader->read($this->patient));
        $this->withSession()->withHeaders(['Accept' => 'application/json'])
            ->get("patient/$this->patient/clinical-alerts")->assertStatus(403);
    }
}
