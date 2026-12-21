<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Api\Appointment as ApiAppointmentController;
use App\Controllers\Appointment as WebAppointmentController;
use App\Libraries\ApiRuntimeContext;
use App\Models\ApiTokenModel;
use App\Models\AppointmentModel;
use App\Services\AppointmentSchedulingService;
use App\Services\AppointmentSlotEditContext;
use App\Services\ClinicTemporalPolicyService;
use App\Services\ClinicWorkflowClaimService;
use App\Services\ClinicWorkflowFormatter;
use CodeIgniter\Database\MySQLi\Builder as MySQLiBuilder;
use CodeIgniter\Database\MySQLi\Connection as MySQLiConnection;
use CodeIgniter\Database\MySQLi\Result as MySQLiResult;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\I18n\Time;
use Config\App;
use Config\Services;
use Tests\Support\PhaseBFixture;

class FaultInjectedPostCommitConnection extends MySQLiConnection
{
    public bool $committed = false;
    public bool $failPostCommitRead = false;
    public int $postCommitFaultsTriggered = 0;
    public bool $failCommitReturnFalse = false;

    public function transBegin(bool $testMode = false): bool
    {
        $this->committed = false;
        return parent::transBegin($testMode);
    }

    public function transCommit(): bool
    {
        if ($this->failCommitReturnFalse) {
            return false;
        }
        $ok = parent::transCommit();
        if ($ok) {
            $this->committed = true;
        }
        return $ok;
    }

    public function table($tableName)
    {
        $appointmentRead = in_array($tableName, ['appointments', 'appointments original'], true);
        if ($this->committed && $this->failPostCommitRead && $appointmentRead) {
            $this->postCommitFaultsTriggered++;
            throw new \RuntimeException('Injected post-commit appointments read failure');
        }

        return parent::table($tableName);
    }
}

class FaultInjectedPostCommitBuilder extends MySQLiBuilder
{
}

class FaultInjectedPostCommitResult extends MySQLiResult
{
}

/**
 * Real MariaDB + HTTP fault-injection and slot-advice tests for Issue #29 follow-up findings.
 * Requires isolated disposable test database via scripts/safe_test_runner.php.
 */
final class Issue29PostCommitAndSlotAdviceTest extends PhaseBFixture
{
    private int $room;

    protected function payload(array $extra = []): array
    {
        return parent::payload($extra + ['room_id' => $this->room]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('clinic_rooms')->insert([
            'clinic_id'=>$this->clinic, 'name'=>'Room A', 'is_active'=>1,
            'created_at'=>'2026-01-01 09:00:00', 'updated_at'=>'2026-01-01 09:00:00',
        ]);
        $this->room = (int) $this->db->insertID();
        Time::setTestNow('2030-01-07 10:00:00', 'UTC'); // 12:00:00 Asia/Hebron
    }

    private function postAjax(string $path, array $fields, int $status = 200): array
    {
        $hash = service('security')->getHash();
        $config = config('Security');
        $response = $this->withSession(session()->get())->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest', 'Cookie' => $config->cookieName . '=' . $hash,
            'X-CSRF-TOKEN' => $hash,
        ])->post($path, $fields + [$config->tokenName => $hash]);
        $response->assertStatus($status);
        return json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testRoutedYesterdayAndOngoingBookingsPreserveScheduleAndAudit(): void
    {
        $formatter = ClinicWorkflowFormatter::forClinic($this->db, $this->clinic);
        $now = ClinicTemporalPolicyService::now($formatter->timezone);
        // The fixture freezes scheduling at clinic noon. The writer records actual local entry time.
        $entryTime = static fn (): string => (new \DateTimeImmutable('now', $formatter->timezone))->format('Y-m-d H:i:s');
        $cases = [
            [$now->modify('-1 day')->format('Y-m-d'), '10:00', ClinicTemporalPolicyService::STATE_ELAPSED],
            [$now->format('Y-m-d'), '11:45', ClinicTemporalPolicyService::STATE_IN_PROGRESS],
        ];
        foreach ($cases as [$date, $time, $state]) {
            $fields = $this->payload([
                'appointment_date' => $date, 'appointment_time' => $time, 'provider_user_id' => $this->providers[1],
            ]);
            unset($fields['status']); // The booking form leaves the initial status to the writer.
            $before = $entryTime();
            $saved = $this->postAjax('/appointment/store', $fields);
            $after = $entryTime();
            self::assertTrue($saved['success']);
            $id = (int) $saved['id'];
            self::assertGreaterThan(0, $id);
            $visit = $this->db->table('appointments')->where(['clinic_id' => $this->clinic, 'id' => $id])->get()->getRowArray();
            self::assertNotNull($visit);
            self::assertSame($this->patient, (int) $visit['patient_id']);
            self::assertSame($this->providers[1], (int) $visit['provider_user_id']);
            self::assertSame('Duplicate Doctor', $visit['chair_name']);
            self::assertSame($this->room, (int) $visit['room_id']);
            self::assertSame('Room A', $visit['room_name_snapshot']);
            self::assertSame($date, $visit['appointment_date']);
            self::assertSame($time . ':00', $visit['appointment_time']);
            self::assertSame($fields['duration'], (int) $visit['duration']);
            self::assertSame($fields['appointment_type'], $visit['appointment_type']);
            self::assertSame('scheduled', $visit['status']);
            self::assertSame($state, ClinicTemporalPolicyService::classifyAppointment(
                $visit['appointment_date'], $visit['appointment_time'], (int) $visit['duration'], $formatter->timezone, $now
            ));

            $audits = $this->db->table('activity_logs')->where([
                'clinic_id' => $this->clinic, 'entity_type' => 'appointment', 'entity_id' => $id,
            ])->get()->getResultArray();
            self::assertSame(['create'], array_column($audits, 'action'));
            self::assertSame($this->actor, (int) $visit['created_by']);
            self::assertSame($this->actor, (int) $audits[0]['user_id']);
            self::assertSame($visit['created_at'], $audits[0]['created_at']);
            self::assertGreaterThanOrEqual($before, $audits[0]['created_at']);
            self::assertLessThanOrEqual($after, $audits[0]['created_at']);

            // Exercise the claim policy even with outbound messaging disabled in the fixture.
            $start = $formatter->instant($visit['appointment_date'], $visit['appointment_time']);
            foreach (['appointment_confirmation', 'appointment_reminder'] as $trigger) {
                $canClaim = fn (\DateTimeImmutable $at): bool => ClinicWorkflowClaimService::sourceMatches(
                    ['clinic_id' => $this->clinic, 'recipient_type' => 'patient', 'recipient_id' => $this->patient],
                    ['workflow_trigger' => $trigger, 'workflow_key' => ClinicWorkflowClaimService::scheduleKey($trigger, $visit)],
                    $visit, ['clinic_id' => $this->clinic, 'id' => $this->patient], $this->clinic, $formatter, $at
                );
                self::assertTrue($canClaim($start->modify('-1 minute')), $trigger);
                self::assertFalse($canClaim($now), $trigger);
            }
        }

        $visits = $this->db->table('appointments')->select('status')->where('clinic_id', $this->clinic)->get()->getResultArray();
        self::assertSame(['scheduled', 'scheduled'], array_column($visits, 'status'));
        foreach (['clinical_charge_lines', 'finances', 'finance_payments', 'notifications'] as $table) {
            self::assertSame(0, $this->db->table($table)->where('clinic_id', $this->clinic)->countAllResults(), $table);
        }
    }

    public function testIntakeSurvivesSlotConflictAndBooksOnceOnRetry(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update(['limits_json' => '{"patients_active_max":10}']);
        $grant = $this->db->table('permissions')->where(['module' => 'patients', 'action' => 'create'])->get()->getRow('id');
        self::assertGreaterThan(0, (int) $grant);
        $this->db->table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $grant, 'granted' => 1]);
        $email = $this->prefix . '@example.test';
        $intake = $this->postAjax('/patient/store', [
            'rendered_context' => \App\Libraries\StudioContext::marker(),
            'first_name' => 'Synthetic', 'last_name' => 'Intake', 'email' => $email,
            'phone' => '0598123456', 'date_of_birth' => '1988-10-20', 'gender' => 'female',
        ]);
        self::assertTrue($intake['success']);
        $patient = (int) $intake['patient_id'];
        self::assertGreaterThan(0, $patient);
        $slot = $this->payload();
        $other = $this->postAjax('/appointment/store', $slot);
        self::assertTrue($other['success']);
        $original = fn() => $this->db->table('appointments')->where([
            'clinic_id' => $this->clinic, 'id' => $other['id'], 'patient_id' => $this->patient,
        ])->get()->getRowArray();
        $before = $original();
        self::assertNotNull($before);
        $slot['patient_id'] = $patient;
        $conflict = $this->postAjax('/appointment/store', $slot, 422);
        self::assertFalse($conflict['success']);
        self::assertSame('SLOT_UNAVAILABLE', $conflict['code']);
        $visits = fn() => $this->db->table('appointments')->where(['clinic_id' => $this->clinic, 'patient_id' => $patient]);
        self::assertSame(0, $visits()->countAllResults());
        $slot['appointment_time'] = '10:30';
        $saved = $this->postAjax('/appointment/store', $slot);
        self::assertTrue($saved['success']);
        self::assertSame($before, $original());
        self::assertSame(1, $visits()->countAllResults());
        self::assertSame((int) $saved['id'], (int) $visits()->where('appointment_time', '10:30:00')->get()->getRow('id'));
        $patients = $this->db->table('patients')->where(['clinic_id' => $this->clinic, 'email' => $email]);
        self::assertSame([$patient], array_map('intval', array_column($patients->get()->getResultArray(), 'id')));
    }

    private function makeFaultConnection(): FaultInjectedPostCommitConnection
    {
        $conn = new FaultInjectedPostCommitConnection(config('Database')->tests);
        $conn->initialize();
        return $conn;
    }

    private function attachWebRequest(object $controller, string $path, array $post = [], array $get = [], bool $ajax = false): void
    {
        $appConfig = config(App::class);
        $uri = new SiteURI($appConfig, 'http://localhost/' . ltrim($path, '/'));
        $request = new class($appConfig, $uri, null, new UserAgent()) extends IncomingRequest {
            public bool $ajaxFlag = false;
            public array $postData = [];
            public array $getData = [];

            public function isAJAX(): bool
            {
                return $this->ajaxFlag;
            }

            public function getPost($index = null, $filter = null, $flags = null)
            {
                if ($index === null) {
                    return $this->postData;
                }
                return $this->postData[$index] ?? null;
            }

            public function getGet($index = null, $filter = null, $flags = null)
            {
                if ($index === null) {
                    return $this->getData;
                }
                return $this->getData[$index] ?? null;
            }

            public function getVar($index = null, $filter = null, $flags = null)
            {
                $all = array_merge($this->getData, $this->postData);
                if ($index === null) {
                    return $all;
                }
                return $all[$index] ?? null;
            }
        };
        $request->ajaxFlag = $ajax;
        $request->postData = $post;
        $request->getData = $get;
        Services::injectMock('request', $request);
        $prop = new \ReflectionProperty(\CodeIgniter\Controller::class, 'request');
        $prop->setValue($controller, $request);
        $respProp = new \ReflectionProperty(\CodeIgniter\Controller::class, 'response');
        $respProp->setValue($controller, Services::response(null, false));
    }

    private function attachApiRequest(object $controller, string $path, array $jsonBody): void
    {
        $appConfig = config(App::class);
        $uri = new SiteURI($appConfig, 'http://localhost/' . ltrim($path, '/'));
        $request = new IncomingRequest($appConfig, $uri, json_encode($jsonBody, JSON_THROW_ON_ERROR), new UserAgent());
        $request->setHeader('Content-Type', 'application/json');
        Services::injectMock('request', $request);
        $prop = new \ReflectionProperty(\CodeIgniter\Controller::class, 'request');
        $prop->setValue($controller, $request);
        $respProp = new \ReflectionProperty(\CodeIgniter\Controller::class, 'response');
        $respProp->setValue($controller, Services::response(null, false));
    }

    private function setControllerProp(object $controller, string $className, string $name, $value): void
    {
        $ref = new \ReflectionProperty($className, $name);
        $ref->setValue($controller, $value);
    }

    public function testPostCommitReadFailureReturnsTruthfulSuccessForCreateNotesOnlyAndOrdinaryUpdate(): void
    {
        $faultDb = $this->makeFaultConnection();
        try {
            $service = new AppointmentSchedulingService($faultDb);

            // 1. Create with post-commit read failure: commits once, triggers fault hook, returns verified row
            $faultDb->failPostCommitRead = true;
            $createResult = $service->createForClinic($this->clinic, $this->payload([
                'appointment_date' => '2030-01-08',
                'appointment_time' => '10:00',
            ]), $this->actor);

            $this->assertSame(1, $faultDb->postCommitFaultsTriggered, 'Fault hook must trigger on post-commit read');
            $this->assertTrue($createResult['success'], json_encode($createResult));
            $this->assertSame('CREATED', $createResult['code'] ?? null);
            $createdId = (int) ($createResult['id'] ?? 0);
            $this->assertGreaterThan(0, $createdId);
            $this->assertSame(0, $faultDb->transDepth);
            $this->assertIsArray($createResult['appointment'] ?? null);
            $this->assertSame($createdId, (int) ($createResult['appointment']['id'] ?? 0));
            $this->assertSame($this->clinic, (int) ($createResult['appointment']['clinic_id'] ?? 0));
            $this->assertSame('2030-01-08', $createResult['appointment']['appointment_date'] ?? null);

            // Exactly 1 persisted appointment and 1 create audit row in MariaDB
            $this->assertSame(1, $this->db->table('appointments')->where('clinic_id', $this->clinic)->countAllResults());
            $this->assertSame(1, $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'appointment', 'entity_id' => $createdId, 'action' => 'create'])->countAllResults());

            // 2. Ordinary reschedulable update with post-commit read failure succeeds truthfully and updates slot
            $faultDb->failPostCommitRead = true;
            $ordinaryUpdate = $service->updateForClinic($this->clinic, $createdId, [
                'appointment_time' => '11:00',
            ], $this->actor);
            $this->assertSame(2, $faultDb->postCommitFaultsTriggered);
            $this->assertTrue($ordinaryUpdate['success'], json_encode($ordinaryUpdate));
            $this->assertSame('UPDATED', $ordinaryUpdate['code'] ?? null);
            $this->assertSame('11:00:00', $ordinaryUpdate['appointment']['appointment_time'] ?? null);
            $this->assertSame('11:00:00', $this->db->table('appointments')->where('id', $createdId)->get()->getRow('appointment_time'));

            // 3. Ordinary reschedulable update on normal DB remains unchanged
            $normalService = new AppointmentSchedulingService($this->db);
            $normalUpdate = $normalService->updateForClinic($this->clinic, $createdId, [
                'appointment_time' => '11:30',
            ], $this->actor);
            $this->assertTrue($normalUpdate['success'], json_encode($normalUpdate));
            $this->assertSame('11:30:00', $normalUpdate['appointment']['appointment_time'] ?? null);

            // 4. Notes-only update on locked/past visit with post-commit read failure succeeds truthfully
            $pastCreate = $normalService->createForClinic($this->clinic, $this->payload([
                'appointment_date' => '2030-01-06',
                'appointment_time' => '10:00',
                'provider_user_id' => $this->providers[1],
            ]), $this->actor);
            $this->assertTrue($pastCreate['success'], json_encode($pastCreate));
            $pastId = (int) $pastCreate['id'];

            $faultDb->failPostCommitRead = true;
            $notesResult = $service->updateForClinic($this->clinic, $pastId, [
                'notes' => 'Notes-only surviving post-commit read fault',
            ], $this->actor);
            $this->assertSame(3, $faultDb->postCommitFaultsTriggered);
            $this->assertTrue($notesResult['success'], json_encode($notesResult));
            $this->assertSame('UPDATED', $notesResult['code'] ?? null);
            $this->assertSame($pastId, (int) ($notesResult['id'] ?? 0));
            $this->assertSame('Notes-only surviving post-commit read fault', $notesResult['appointment']['notes'] ?? null);
            $this->assertSame(2, $this->db->table('appointments')->where('clinic_id', $this->clinic)->countAllResults());
            $this->assertSame(1, $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'appointment', 'entity_id' => $pastId, 'action' => 'update'])->countAllResults());
        } finally {
            while ($faultDb->transDepth > 0) {
                $faultDb->transRollback();
            }
            $faultDb->close();
        }
    }

    public function testWebAndApiCreateAndNotesOnlySurvivePostCommitReadFailureWhileCommitFailuresRemainUncertain(): void
    {
        $faultDb = $this->makeFaultConnection();
        try {
            $faultService = new AppointmentSchedulingService($faultDb);

            // 1. Web AJAX create + non-AJAX create with post-commit read fault
            $webController = new WebAppointmentController();
            $webController->initController(Services::request(), Services::response(null, false), Services::logger());
            $this->setControllerProp($webController, WebAppointmentController::class, 'schedulingService', $faultService);

            Services::resetSingle('validation');
            $faultDb->failPostCommitRead = true;
            $this->attachWebRequest($webController, 'appointment/store', [
                'patient_id' => (string) $this->patient,
                'appointment_date' => '2030-01-06',
                'appointment_time' => '09:00',
                'duration' => '30',
                'appointment_type' => 'consultation',
                'provider_user_id' => (string) $this->providers[0],
                'room_id' => (string) $this->room,
            ], [], true);
            $webAjaxResp = $webController->store();
            $this->assertSame(200, $webAjaxResp->getStatusCode());
            $webAjaxBody = json_decode((string) $webAjaxResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue($webAjaxBody['success'] ?? false);
            $webId = (int) ($webAjaxBody['id'] ?? 0);
            $this->assertGreaterThan(0, $webId);
            $this->assertSame($webId, (int) ($webAjaxBody['appointment']['id'] ?? 0));
            $this->assertSame(1, $this->db->table('appointments')->where(['clinic_id' => $this->clinic, 'id' => $webId])->countAllResults());
            $this->assertSame(1, $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'appointment', 'entity_id' => $webId, 'action' => 'create'])->countAllResults());

            Services::resetSingle('validation');
            $faultDb->failPostCommitRead = true;
            $this->attachWebRequest($webController, 'appointment/store', [
                'patient_id' => (string) $this->patient,
                'appointment_date' => '2030-01-06',
                'appointment_time' => '10:00',
                'duration' => '30',
                'appointment_type' => 'consultation',
                'provider_user_id' => (string) $this->providers[0],
                'room_id' => (string) $this->room,
            ], [], false);
            $webRedirectResp = $webController->store();
            $this->assertInstanceOf(RedirectResponse::class, $webRedirectResp);
            $this->assertStringContainsString('appointment?date=2030-01-06', (string) $webRedirectResp->getHeaderLine('Location'));
            $this->assertSame('Appointment created successfully', session()->getFlashdata('success'));
            $this->assertNull(session()->getFlashdata('error'));

            // 2. Web AJAX notes-only update with post-commit read fault
            Services::resetSingle('validation');
            $faultDb->failPostCommitRead = true;
            $this->attachWebRequest($webController, 'appointment/' . $webId . '/update', $this->reviewedForm("appointment/$webId") + [
                'patient_id' => (string) $this->patient,
                'appointment_date' => '2030-01-06',
                'appointment_time' => '09:00',
                'duration' => '30',
                'appointment_type' => 'consultation',
                'provider_user_id' => (string) $this->providers[0],
                'room_id' => (string) $this->room,
                'notes' => 'Web notes-only after fault',
            ], [], true);
            $webNotesResp = $webController->update($webId);
            $this->assertSame(200, $webNotesResp->getStatusCode());
            $webNotesBody = json_decode((string) $webNotesResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue($webNotesBody['success'] ?? false);
            $this->assertSame('Web notes-only after fault', $webNotesBody['appointment']['notes'] ?? null);

            // 3. Bearer API create + notes-only update with post-commit read fault
            ApiRuntimeContext::setClinicId($this->clinic);
            ApiRuntimeContext::setUserId($this->actor);
            $apiController = new ApiAppointmentController();
            $apiController->initController(Services::request(), Services::response(null, false), Services::logger());
            $this->setControllerProp($apiController, ApiAppointmentController::class, 'schedulingService', $faultService);

            $faultDb->failPostCommitRead = true;
            $this->attachApiRequest($apiController, 'api/v1/appointments', [
                'patient_id' => $this->patient,
                'appointment_date' => '2030-01-06',
                'appointment_time' => '11:00',
                'duration' => 30,
                'appointment_type' => 'consultation',
                'provider_user_id' => $this->providers[0],
                'room_id' => $this->room,
            ]);
            $apiCreateResp = $apiController->create();
            $this->assertSame(201, $apiCreateResp->getStatusCode());
            $apiCreateBody = json_decode((string) $apiCreateResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $apiId = (int) ($apiCreateBody['id'] ?? 0);
            $this->assertGreaterThan(0, $apiId);
            $this->assertSame($this->clinic, (int) ($apiCreateBody['clinic_id'] ?? 0));
            $this->assertSame('2030-01-06', $apiCreateBody['appointment_date'] ?? null);
            $this->assertSame(1, $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'appointment', 'entity_id' => $apiId, 'action' => 'create'])->countAllResults());

            $faultDb->failPostCommitRead = true;
            $this->attachApiRequest($apiController, 'api/v1/appointments/' . $apiId, [
                'notes' => 'API notes-only after fault',
            ]);
            $apiNotesResp = $apiController->update($apiId);
            $this->assertSame(200, $apiNotesResp->getStatusCode());
            $apiNotesBody = json_decode((string) $apiNotesResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($apiId, (int) ($apiNotesBody['id'] ?? 0));
            $this->assertSame('API notes-only after fault', $apiNotesBody['notes'] ?? null);

            ApiRuntimeContext::clear();

            // 4. Pre-commit read failure rolls back cleanly without persisting
            $beforeAppts = $this->db->table('appointments')->where('clinic_id', $this->clinic)->countAllResults();
            $beforeAudits = $this->db->table('activity_logs')->where('clinic_id', $this->clinic)->countAllResults();
            $faultDb->failPostCommitRead = false;
            $postFaults = $faultDb->postCommitFaultsTriggered;
            $probe = new class($faultDb) extends AppointmentSchedulingService {
                public array $reads = [];

                public function __construct(private FaultInjectedPostCommitConnection $writer)
                {
                    parent::__construct($writer);
                }

                protected function readTenantAppointment(int $clinicId, int $appointmentId): ?array
                {
                    $row = parent::readTenantAppointment($clinicId, $appointmentId);
                    $this->reads[] = [$this->writer->transDepth, $this->writer->committed, $appointmentId, $row];
                    throw new \RuntimeException('Injected verification failure');
                }
            };
            $preFail = $probe->createForClinic($this->clinic, $this->payload([
                'appointment_date' => '2030-01-08',
                'appointment_time' => '14:00',
            ]), $this->actor);
            $this->assertCount(1, $probe->reads);
            [$depth, $committed, $pendingId, $pending] = $probe->reads[0];
            $this->assertSame(1, $depth);
            $this->assertFalse($committed);
            $this->assertGreaterThan(0, $pendingId);
            $this->assertSame($pendingId, (int) $pending['id']);
            $this->assertSame($this->clinic, (int) $pending['clinic_id']);
            $this->assertSame($this->patient, (int) $pending['patient_id']);
            $this->assertSame($this->providers[0], (int) $pending['provider_user_id']);
            $this->assertSame($this->room, (int) $pending['room_id']);
            $this->assertSame('2030-01-08', $pending['appointment_date']);
            $this->assertSame('14:00:00', $pending['appointment_time']);
            $this->assertSame($postFaults, $faultDb->postCommitFaultsTriggered);
            $this->assertNotSame($this->db->connID, $faultDb->connID);
            $this->assertSame(0, $this->db->table('appointments')->where('id', $pendingId)->countAllResults());
            $this->assertFalse($preFail['success'] ?? true);
            $this->assertSame('EXECUTION_ERROR', $preFail['code'] ?? null);
            $this->assertSame(0, $faultDb->transDepth);
            $this->assertSame($beforeAppts, $this->db->table('appointments')->where('clinic_id', $this->clinic)->countAllResults());
            $this->assertSame($beforeAudits, $this->db->table('activity_logs')->where('clinic_id', $this->clinic)->countAllResults());

            // 5. Commit failure uncertainty preserved (returns EXECUTION_ERROR + HTTP 500 on AJAX web store)
            $faultDb->failCommitReturnFalse = true;
            Services::resetSingle('validation');
            $this->attachWebRequest($webController, 'appointment/store', [
                'patient_id' => (string) $this->patient,
                'appointment_date' => '2030-01-08',
                'appointment_time' => '15:00',
                'duration' => '30',
                'appointment_type' => 'consultation',
                'provider_user_id' => (string) $this->providers[0],
                'room_id' => (string) $this->room,
            ], [], true);
            $commitErrResp = $webController->store();
            $this->assertSame(500, $commitErrResp->getStatusCode());
            $commitErrBody = json_decode((string) $commitErrResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertFalse($commitErrBody['success'] ?? true);
            $this->assertSame('EXECUTION_ERROR', $commitErrBody['code'] ?? null);
            $this->assertSame(0, $faultDb->transDepth);
            $this->assertSame($beforeAppts, $this->db->table('appointments')->where('clinic_id', $this->clinic)->countAllResults());
        } finally {
            ApiRuntimeContext::clear();
            while ($faultDb->transDepth > 0) {
                $faultDb->transRollback();
            }
            $faultDb->close();
        }
    }

    public function testProcedureLinkedSlotAdviceIsUpcomingOnlyWithoutExclusionPrivilegeWhileOrdinaryCreateAllowsPast(): void
    {
        $service = new AppointmentSchedulingService($this->db);
        $this->db->table('clinical_procedures')->insert([
            'clinic_id' => $this->clinic,
            'patient_id' => $this->patient,
            'procedure_name' => 'Root Canal',
            'status' => 'accepted',
            'created_by' => $this->actor,
            'updated_by' => $this->actor,
            'created_at' => '2030-01-07 12:00:00',
            'updated_at' => '2030-01-07 12:00:00',
        ]);
        $procId = (int) $this->db->insertID();

        foreach ([true, false] as $dynamic) {
            $this->setting('dynamic_doctor_scheduling_enabled', $dynamic);

            // Seed an existing upcoming appointment at 13:00 on 2030-01-07 to verify no exclusion privilege is granted
            $booked = $service->createForClinic($this->clinic, $this->payload([
                'appointment_date' => '2030-01-07',
                'appointment_time' => '13:00',
                'provider_user_id' => $this->providers[0],
                'room_id' => $this->room,
                'chair_name' => 'Legacy room',
            ]), $this->actor);
            $this->assertTrue($booked['success'], json_encode($booked));
            $bookedId = (int) $booked['id'];

            Time::setTestNow('2030-01-07 10:00:00', 'UTC'); // 12:00:00 Asia/Hebron

            // Ordinary create allows yesterday and earlier-today/ongoing slots
            $ordinaryYesterday = array_column($service->availableSlots($this->clinic, '2030-01-06', 30, $this->providers[0], null, null, null, $this->room, true, 'create'), 'value');
            $this->assertContains('10:00', $ordinaryYesterday);
            $ordinaryToday = array_column($service->availableSlots($this->clinic, '2030-01-07', 30, $this->providers[0], null, null, null, $this->room, true, 'create'), 'value');
            $this->assertContains('10:00', $ordinaryToday);
            $this->assertContains('11:45', $ordinaryToday);
            $this->assertContains('12:00', $ordinaryToday);

            // Procedure-linked create (HTTP GET /appointment/available-time-slots?clinical_procedure_id=...) is upcoming-only
            $baseQuery = 'date=%s&duration=30&' . 'provider_user_id=' . $this->providers[0] . '&room_id=' . $this->room . '&clinical_procedure_id=' . $procId;

            $procYesterdayResp = $this->withSession(session()->get())->withHeaders([])->get('/appointment/available-time-slots?' . sprintf($baseQuery, '2030-01-06'));
            $procYesterdayResp->assertStatus(200);
            $procYesterdayDecoded = json_decode((string) $procYesterdayResp->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame([], array_values(array_filter($procYesterdayDecoded, 'is_array')));

            $procTodayResp = $this->withSession(session()->get())->withHeaders([])->get('/appointment/available-time-slots?' . sprintf($baseQuery, '2030-01-07'));
            $procTodayResp->assertStatus(200);
            $procTodayDecoded = json_decode((string) $procTodayResp->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $procTodayValues = array_column(array_values(array_filter($procTodayDecoded, 'is_array')), 'value');
            $this->assertNotContains('10:00', $procTodayValues);
            $this->assertNotContains('11:45', $procTodayValues);
            $this->assertContains('12:00', $procTodayValues);
            $this->assertNotContains('13:00', $procTodayValues);

            // Passing exclude_id without valid edit_context alongside clinical_procedure_id still refuses exclusion
            $forgedExclResp = $this->withSession(session()->get())->withHeaders([])->get('/appointment/available-time-slots?' . sprintf($baseQuery, '2030-01-07') . '&exclude_id=' . $bookedId);
            $forgedExclResp->assertStatus(200);
            $forgedExclDecoded = json_decode((string) $forgedExclResp->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $forgedExclValues = array_column(array_values(array_filter($forgedExclDecoded, 'is_array')), 'value');
            $this->assertNotContains('13:00', $forgedExclValues);

            // 1 second after 12:00, 12:00 is no longer upcoming in procedure-linked create advice
            Time::setTestNow('2030-01-07 10:00:01', 'UTC');
            $procAfterResp = $this->withSession(session()->get())->withHeaders([])->get('/appointment/available-time-slots?' . sprintf($baseQuery, '2030-01-07'));
            $procAfterResp->assertStatus(200);
            $procAfterDecoded = json_decode((string) $procAfterResp->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $procAfterValues = array_column(array_values(array_filter($procAfterDecoded, 'is_array')), 'value');
            $this->assertNotContains('12:00', $procAfterValues);
            $this->assertContains('12:15', $procAfterValues);

            // Write guard remains intact for yesterday / earlier-today
            $writeYesterday = $service->createForClinic($this->clinic, $this->payload([
                'appointment_date' => '2030-01-06',
                'appointment_time' => '10:00',
                'clinical_procedure_id' => $procId,
                'provider_user_id' => $this->providers[0],
                'room_id' => $this->room,
                'chair_name' => 'Legacy room',
            ]), $this->actor);
            $this->assertFalse($writeYesterday['success']);
            $this->assertSame('PROCEDURE_REQUIRES_UPCOMING', $writeYesterday['code'] ?? null);

            $this->db->table('appointments')->where('id', $bookedId)->delete();
        }
    }
}
