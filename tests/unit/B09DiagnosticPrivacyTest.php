<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Appointment;
use App\Controllers\BaseController;
use App\Controllers\Examination;
use App\Controllers\Inventory;
use App\Controllers\Patient;
use App\Controllers\Prescription;
use App\Controllers\Settings;
use App\Libraries\ClinicalFormRetry;
use App\Libraries\FormRetry;
use App\Libraries\PatientProfileReview;
use App\Libraries\StudioContext;
use App\Models\AppointmentModel;
use App\Models\ExaminationModel;
use App\Models\FinanceModel;
use App\Models\InventoryModel;
use App\Models\InventoryStockMovementModel;
use App\Models\InventoryUsageModel;
use App\Models\PatientModel;
use App\Models\PrescriptionModel;
use App\Models\SettingsModel;
use App\Services\ActivityLogger;
use App\Services\ExaminationNoteGovernanceService;
use App\Services\FinanceLedgerService;
use App\Services\InventoryMovementService;
use App\Services\InventoryStockService;
use App\Services\InventoryUsageService;
use App\Services\NavigationService;
use App\Services\SettingsService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\TestLogger;
use Config\App;
use Config\Database;
use Config\Services;

/**
 * DB-free behavioral tests for B09 diagnostic/error privacy hardening.
 *
 * Captures real log_message() output via CodeIgniter's TestLogger and exercises
 * actual controller/model code paths using mocked model/service boundaries.
 */
final class B09DiagnosticPrivacyTest extends CIUnitTestCase
{
    private $mockSettingsService;
    private $mockNavigationService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearCapturedLogs();
        Services::resetSingle('request');
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        Services::resetSingle('validation');
        Services::resetSingle('settings');
        Services::resetSingle('navigation');

        $this->mockSettingsService = $this->createMock(SettingsService::class);
        $this->mockSettingsService->method('getTimezone')->willReturn('UTC');
        $this->mockSettingsService->method('getClinicInfo')->willReturn([
            'name' => 'Clinic Test',
            'logo_path' => '',
        ]);
        $this->mockSettingsService->method('get')->willReturnCallback(
            static fn (string $key, $default = null) => match ($key) {
                'ui_language' => 'en',
                'date_format' => 'Y-m-d',
                default => $default,
            }
        );
        Services::injectMock('settings', $this->mockSettingsService);

        $this->mockNavigationService = $this->createMock(NavigationService::class);
        $this->mockNavigationService->method('shouldSkip')->willReturn(true);
        Services::injectMock('navigation', $this->mockNavigationService);

        session()->set([
            'user_id' => 42,
            'active_clinic_id' => 7,
        ]);
    }

    protected function tearDown(): void
    {
        session()->destroy();
        $this->clearCapturedLogs();
        Services::resetSingle('request');
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        Services::resetSingle('validation');
        Services::resetSingle('settings');
        Services::resetSingle('navigation');
        parent::tearDown();
    }

    private function clearCapturedLogs(): void
    {
        $ref = new \ReflectionProperty(TestLogger::class, 'op_logs');
        $ref->setValue(null, []);
    }

    /**
     * @return list<array{level: mixed, message: string, file: string|null}>
     */
    private function capturedLogs(): array
    {
        $ref = new \ReflectionProperty(TestLogger::class, 'op_logs');
        return $ref->getValue(null);
    }

    private function assertNoSentinelInCapturedLogs(array $sentinels): void
    {
        foreach ($this->capturedLogs() as $entry) {
            foreach ($sentinels as $sentinel) {
                $this->assertStringNotContainsString(
                    $sentinel,
                    (string) $entry['message'],
                    sprintf('Captured [%s] log leaked sentinel "%s"', (string) $entry['level'], $sentinel)
                );
            }
        }
    }

    private function assertCapturedLogMatches(string $level, string $substring): void
    {
        foreach ($this->capturedLogs() as $entry) {
            if (strtolower((string) $entry['level']) === strtolower($level)
                && str_contains((string) $entry['message'], $substring)) {
                return;
            }
        }
        $this->fail(sprintf('Expected [%s] log containing "%s", captured: %s', $level, $substring, json_encode($this->capturedLogs())));
    }

    private function setProtected(object $target, string $className, string $property, $value): void
    {
        $ref = new \ReflectionProperty($className, $property);
        $ref->setValue($target, $value);
    }

    private function attachRequest(
        object $controller,
        string $path,
        array $post = [],
        array $get = [],
        bool $isAjax = false,
        string $locale = 'en'
    ): IncomingRequest {
        $appConfig = config(App::class);
        $uri = new SiteURI($appConfig, 'http://localhost/' . ltrim($path, '/'));
        $userAgent = new UserAgent();

        $request = new class($appConfig, $uri, null, $userAgent) extends IncomingRequest {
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

        if ($post !== []) {
            $request = $request->withMethod('POST');
        }
        $request->ajaxFlag = $isAjax;
        $request->postData = $post;
        $request->getData = $get;
        // BaseController resolves the session locale before the clinic default.
        session()->set('ui_locale', $locale);
        $request->setLocale($locale);
        $request->setHeader('Referer', 'http://localhost/' . ltrim($path, '/'));

        Services::injectMock('request', $request);
        $response = new Response($appConfig);
        $controller->initController($request, $response, Services::logger());

        if ($controller instanceof Examination && $path === 'examination/store') {
            // Exercise the controller's diagnostic branches without opening a clinical transaction.
            $context = $this->createMock(\App\Services\ClinicalAppointmentContextService::class);
            $context->method('resolve')->willReturn(null);
            $context->method('insert')->willReturnCallback(static function ($model, $clinic, $row, $visit, $input, $copy, $audit) {
                $id = $model->insert($row);
                return $id && $audit($id) ? $id : false;
            });
            $this->setProtected($controller, Examination::class, 'appointmentContextService', $context);
        }

        $mockIonAuth = new class {
            public function loggedIn(): bool
            {
                return false;
            }
            public function user(): object
            {
                return new class {
                    public function row(): object
                    {
                        return (object) ['id' => 42, 'first_name' => 'Test', 'last_name' => 'Doctor'];
                    }
                };
            }
        };
        $this->setProtected($controller, BaseController::class, 'ionAuth', $mockIonAuth);

        return $request;
    }

    public function testExaminationStoreSuccessPreservesAuditAndDoesNotLogClinicalPayload(): void
    {
        $sentinels = [
            'SENTINEL_DIAG_PERIODONTITIS_991',
            'SENTINEL_COMPLAINT_SEVERE_PAIN_992',
            'SENTINEL_ALLERGY_PENICILLIN_993',
            'SENTINEL_NOTES_CONFIDENTIAL_994',
        ];

        $controller = new Examination();
        $mockExamModel = $this->createMock(ExaminationModel::class);
        $mockPatientModel = $this->createMock(PatientModel::class);
        $mockActivityLogger = $this->createMock(ActivityLogger::class);

        $mockExamModel->expects($this->once())->method('insert')->willReturn(77);
        $mockPatientModel->expects($this->once())->method('find')->with('12')->willReturn([
            'id' => 12,
            'first_name' => 'Test',
            'last_name' => 'Patient',
        ]);
        $mockActivityLogger->expects($this->once())->method('logExaminationActivity')->with(
            'create',
            77,
            $this->stringContains('New initial examination created')
        )->willReturn(true);

        $this->setProtected($controller, Examination::class, 'examinationModel', $mockExamModel);
        $this->setProtected($controller, Examination::class, 'patientModel', $mockPatientModel);
        $this->setProtected($controller, Examination::class, 'activityLogger', $mockActivityLogger);

        $this->attachRequest($controller, 'examination/store', [
            'patient_id' => '12',
            'examination_date' => '2026-12-01',
            'examination_type' => 'initial',
            'chief_complaint' => 'SENTINEL_COMPLAINT_SEVERE_PAIN_992 molar pain',
            'health_update_allergies_reactions' => '1',
            'health_update_details' => 'SENTINEL_ALLERGY_PENICILLIN_993',
            'diagnosis' => 'SENTINEL_DIAG_PERIODONTITIS_991',
            'examination_notes' => 'SENTINEL_NOTES_CONFIDENTIAL_994',
        ]);

        $response = $controller->store();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(base_url('examination/77'), $response->getHeaderLine('Location'));
        $this->assertSame(lang('Studio.noticeExamCreated'), session()->getFlashdata('success'));
        $this->assertCapturedLogMatches('info', 'event=EXAM_CREATE_SUBMITTED type=initial');
        $this->assertNoSentinelInCapturedLogs($sentinels);
    }

    private function rejectedExamReason(RedirectResponse $response): string
    {
        $url = $response->getHeaderLine('Location');
        self::assertMatchesRegularExpression('#/examination/create\?retry=([0-9a-f]{32})$#D', $url);
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $retry = ClinicalFormRetry::take(session(), 'examination/create', $params['retry']);
        return $retry['error'];
    }

    public function testExaminationStoreFailureLogsOnlySafeEventAndFieldKeysWithoutPayloadOrInputErrors(): void
    {
        $sentinels = [
            'SENTINEL_DIAG_PERIODONTITIS_991',
            'SENTINEL_COMPLAINT_SEVERE_PAIN_992',
            'SENTINEL_ALLERGY_PENICILLIN_993',
            'SENTINEL_NOTES_CONFIDENTIAL_994',
            'SENTINEL_VAL_INPUT_995',
        ];

        $controller = new Examination();
        $mockExamModel = $this->createMock(ExaminationModel::class);
        $mockExamModel->expects($this->once())->method('insert')->willReturn(false);
        $mockExamModel->expects($this->once())->method('errors')->willReturn([
            'diagnosis' => 'Invalid value: SENTINEL_VAL_INPUT_995',
        ]);

        $this->setProtected($controller, Examination::class, 'examinationModel', $mockExamModel);

        $this->attachRequest($controller, 'examination/store', [
            'patient_id' => '12',
            'examination_date' => '2026-12-01',
            'examination_type' => 'initial',
            'chief_complaint' => 'SENTINEL_COMPLAINT_SEVERE_PAIN_992 molar pain',
            'health_update_allergies_reactions' => '1',
            'health_update_details' => 'SENTINEL_ALLERGY_PENICILLIN_993',
            'diagnosis' => 'SENTINEL_DIAG_PERIODONTITIS_991',
            'examination_notes' => 'SENTINEL_NOTES_CONFIDENTIAL_994',
        ]);

        $response = $controller->store();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $flashError = $this->rejectedExamReason($response);
        $this->assertStringStartsWith('Failed to create examination', $flashError);
        $this->assertCapturedLogMatches('error', 'event=EXAM_CREATE_FAILED fields=diagnosis');
        $this->assertNoSentinelInCapturedLogs($sentinels);
    }

    public function testExaminationAjaxEndpointsRedactRawExceptionsAndPreserveLocalizedJsonContract(): void
    {
        $controller = new Examination();
        $mockExamModel = new class extends ExaminationModel {
            public function __construct() {}
            public function countExaminationsByClinic($clinicId, $search = null, string $documentationFilter = '')
            {
                throw new \RuntimeException('SQL_SENTINEL_EXAM_SECRET /var/www/secret.php');
            }
            public function getCalendarExaminationsByClinic(int $clinicId, string $startDate, string $endDate): array
            {
                throw new \RuntimeException('SQL_SENTINEL_EXAM_CAL_SECRET');
            }
            public function where($key, $value = null, ?bool $escape = null)
            {
                return $this;
            }
            public function find($id = null)
            {
                return ['id' => 5, 'clinic_id' => 7];
            }
        };

        $mockNoteGov = $this->createMock(ExaminationNoteGovernanceService::class);
        $mockNoteGov->method('isSigned')
            ->willThrowException(new \RuntimeException('SQL_SENTINEL_EXAM_DEL_SECRET'));

        $this->setProtected($controller, Examination::class, 'examinationModel', $mockExamModel);
        $this->setProtected($controller, Examination::class, 'noteGovernanceService', $mockNoteGov);

        // 1. getExaminationsData
        $this->attachRequest($controller, 'examination/getExaminationsData', ['draw' => 3], [], true, 'en');
        $listRes = $controller->getExaminationsData();
        $listJson = json_decode((string) $listRes->getBody(), true);
        $this->assertSame([], $listJson['data']);
        $this->assertSame(lang('Examination.error_loading_data'), $listJson['error']);
        $this->assertStringNotContainsString('SQL_SENTINEL_EXAM_SECRET', (string) $listRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=EXAM_LIST_LOAD_FAILED exception=RuntimeException');

        // 2. getCalendarEvents
        $this->attachRequest($controller, 'examination/calendar-events', [], ['start' => '2026-12-01', 'end' => '2026-12-31'], true, 'ar');
        $calRes = $controller->getCalendarEvents();
        $calJson = json_decode((string) $calRes->getBody(), true);
        $this->assertSame([], $calJson['events']);
        $this->assertSame(lang('Studio.examCalendarFailed'), $calJson['error']);
        $this->assertStringNotContainsString('SQL_SENTINEL_EXAM_CAL_SECRET', (string) $calRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=EXAM_CALENDAR_LOAD_FAILED exception=RuntimeException');

        // 3. delete
        $this->attachRequest($controller, 'examination/5/delete', [], [], true, 'en');
        $delRes = $controller->delete(5);
        $delJson = json_decode((string) $delRes->getBody(), true);
        $this->assertFalse($delJson['success']);
        $this->assertSame(lang('Studio.deleteFailed'), $delJson['message']);
        $this->assertStringNotContainsString('SQL_SENTINEL_EXAM_DEL_SECRET', (string) $delRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=EXAM_DELETE_FAILED id=5 exception=RuntimeException');

        $this->assertNoSentinelInCapturedLogs([
            'SQL_SENTINEL_EXAM_SECRET',
            '/var/www/secret.php',
            'SQL_SENTINEL_EXAM_CAL_SECRET',
            'SQL_SENTINEL_EXAM_DEL_SECRET',
        ]);
    }

    public function testPatientUpdateFailureDoesNotLogPatientPhiOrValidationValuesAndSuccessPreservesAudit(): void
    {
        $sentinels = [
            'SENTINEL_PATIENT_FIRST_996',
            'SENTINEL_PATIENT_PHONE_0599123456',
            'SENTINEL_PATIENT_EMAIL_secret@clinic.test',
            'SENTINEL_PATIENT_ALLERGY_LATEX',
            'SENTINEL_VAL_PHONE_INPUT',
        ];

        $controller = (new \ReflectionClass(Patient::class))->newInstanceWithoutConstructor();
        $mockPatientModel = $this->createMock(PatientModel::class);
        $mockActivityLogger = $this->createMock(ActivityLogger::class);

        $patient = [
            'id' => 15,
            'clinic_id' => 7,
            'first_name' => 'Old',
            'last_name' => 'Name',
        ];
        $mockPatientModel->expects($this->exactly(4))->method('findByClinic')->with(7, 15)->willReturn($patient);
        $mockPatientModel->method('emailExistsInClinic')->willReturn(false);
        // Both attempts must reach the scoped write inside the real PatientWriteLock.
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $depth = 0;
        $db->method('__get')->with('transDepth')->willReturnCallback(static function () use (&$depth) { return $depth; });
        $db->method('transStatus')->willReturn(true);
        $db->expects($this->exactly(2))->method('transBegin')->willReturnCallback(static function () use (&$depth) {
            return ++$depth === 1;
        });
        foreach (['transRollback', 'transCommit'] as $finish) {
            $db->expects($this->once())->method($finish)->willReturnCallback(static function () use (&$depth) {
                return --$depth === 0;
            });
        }
        $db->expects($this->exactly(4))->method('query')->willReturnCallback(static function ($sql, $binds) {
            self::assertStringContainsString('FOR UPDATE', $sql);
            self::assertSame(str_contains($sql, 'FROM clinics') ? [7] : [7, 15], $binds);
            return new class {
                public function getRowArray(): array { return ['id'=>15]; }
            };
        });
        $mockPatientModel->method('__get')->with('db')->willReturn($db);
        $mockPatientModel->expects($this->exactly(2))->method('__call')->with('where', ['clinic_id', 7])->willReturnSelf();
        $mockPatientModel->expects($this->exactly(2))
            ->method('update')
            ->willReturnOnConsecutiveCalls(false, true);
        $mockPatientModel->expects($this->once())
            ->method('errors')
            ->willReturn(['phone' => 'Rejected SENTINEL_VAL_PHONE_INPUT']);

        $mockActivityLogger->expects($this->once())
            ->method('logPatientActivity')
            ->with('update', 15, $this->stringContains('information updated'))
            ->willReturn(true);

        $this->setProtected($controller, Patient::class, 'patientModel', $mockPatientModel);
        $this->setProtected($controller, Patient::class, 'activityLogger', $mockActivityLogger);

        $post = [
            'record_revision' => PatientProfileReview::revision($patient),
            'first_name' => 'SENTINEL_PATIENT_FIRST_996',
            'last_name' => 'Doe',
            'phone' => '0599123456',
            'email' => 'SENTINEL_PATIENT_EMAIL_secret@clinic.test',
            'date_of_birth' => '1990-05-01',
            'gender' => 'male',
            'city' => 'Gaza',
            'alert_has_allergies' => '1',
            'alert_allergies_details' => 'SENTINEL_PATIENT_ALLERGY_LATEX',
            'notes' => 'SENTINEL_PATIENT_PHONE_0599123456',
        ];

        // Failure path
        $this->attachRequest($controller, 'patient/15/update', $post);
        $failResponse = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $failResponse);
        $location = $failResponse->getHeaderLine('Location');
        $this->assertStringEndsWith('/patient/15/edit', parse_url($location, PHP_URL_PATH));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame(['retry'], array_keys($params));
        $retry = FormRetry::take(session(), 'patient/15/edit', $params['retry'], false);
        $this->assertSame('UI.patientSaveFailed', $retry['message']);
        $this->assertSame($post['record_revision'], $retry['reviewed']);
        $this->assertSame([], $retry['errors']);
        $expectedDraft = $post;
        unset($expectedDraft['record_revision'], $expectedDraft['alert_has_allergies'], $expectedDraft['alert_allergies_details']);
        $this->assertSame($expectedDraft, $retry['draft']);
        $this->assertNull(session()->getFlashdata('error'));
        $this->assertNull(session('_ci_old_input'));
        $this->assertCapturedLogMatches('error', 'event=PATIENT_UPDATE_FAILED fields=phone');
        $this->assertNoSentinelInCapturedLogs($sentinels);

        // Success must commit the audit with the update.
        $this->clearCapturedLogs();
        $this->attachRequest($controller, 'patient/15/update', $post);
        $okResponse = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $okResponse);
        $this->assertSame(lang('Studio.noticePatientUpdated'), session()->getFlashdata('success'));
        $this->assertSame(0, $depth);
        $this->assertNoSentinelInCapturedLogs($sentinels);
    }

    public function testPatientListDebugAndStatsPathsNeverLogRecordsOrLeakExceptions(): void
    {
        $sentinels = [
            'SENTINEL_LIST_PATIENT_NAME',
            '0599777888',
            'patient_secret@example.test',
            'SQL_SENTINEL_PATIENT_LIST',
            'SQL_SENTINEL_STATS_ERR',
            'total_patients',
        ];

        $controller = new Patient();
        $mockPatientModel = $this->createMock(PatientModel::class);
        $mockExamModel = $this->createMock(ExaminationModel::class);

        $mockBuilder = new class {
            public array $projections = [];
            private array $predicates = [];
            public array $countScope = [];
            public function where(string $field, $value): self
            {
                $this->predicates[] = [$field, $value];
                return $this;
            }
            public function select(string $fields): self
            {
                $this->projections[] = $fields;
                return $this;
            }
            public function countAllResults(bool $reset = true): int
            {
                $this->countScope = [$this->predicates, $reset];
                return 1;
            }
            public function orderBy($orderBy, string $direction = ''): self
            {
                return $this;
            }
            public function limit(?int $value = null, int $offset = 0): self
            {
                return $this;
            }
            public function get(): object
            {
                return new class {
                    public function getResultArray(): array
                    {
                        return [[
                            'id' => 9,
                            'patient_id' => 'PAT-009',
                            'first_name' => 'SENTINEL_LIST_PATIENT_NAME',
                            'last_name' => 'Secret',
                            'email' => 'patient_secret@example.test',
                            'phone' => '0599777888',
                            'status' => 'active',
                            'date_of_birth' => '1991-01-01',
                            'created_at' => '2026-12-01 10:00:00',
                        ]];
                    }
                };
            }
        };

        $mockPatientModel->expects($this->exactly(2))
            ->method('forClinic')
            ->with(7)
            ->willReturnOnConsecutiveCalls(
                $mockBuilder,
                $this->throwException(new \RuntimeException('SQL_SENTINEL_PATIENT_LIST'))
            );
        $mockExamModel->expects($this->once())->method('countByPatientIdsForClinic')->with(7, [9])->willReturn([9 => 1]);

        $stats = ['total_patients' => 4, 'active_patients' => 3, 'new_patients' => 1, 'monthly_patients' => 1];
        $mockPatientModel->expects($this->exactly(2))
            ->method('getPatientStatsByClinic')
            ->with(7)
            ->willReturnOnConsecutiveCalls(
                $stats,
                $this->throwException(new \RuntimeException('SQL_SENTINEL_STATS_ERR'))
            );

        $this->setProtected($controller, Patient::class, 'patientModel', $mockPatientModel);
        $this->setProtected($controller, Patient::class, 'examinationModel', $mockExamModel);

        // 1. getData normal path returns rows in JSON but logs NO PHI
        $this->attachRequest($controller, 'patient/get-data', ['draw' => 2, 'start' => 0, 'length' => 10], [], true);
        $listOk = json_decode((string) $controller->getData()->getBody(), true);
        self::assertSame([[['deleted_at', null]], false], $mockBuilder->countScope);
        self::assertSame(['id, patient_id, first_name, last_name, gender, email, phone, status, date_of_birth, created_at'], $mockBuilder->projections);
        $this->assertSame(2, $listOk['draw']);
        $this->assertCount(1, $listOk['data']);
        $this->assertArrayNotHasKey('removal_revision', $listOk['data'][0]);
        $this->assertSame('0599777888', $listOk['data'][0]['phone']);
        $this->assertCapturedLogMatches('debug', 'Returning 1 patient rows');
        $this->assertNoSentinelInCapturedLogs($sentinels);

        // 2. getData exception path
        $this->clearCapturedLogs();
        $this->attachRequest($controller, 'patient/get-data', ['draw' => 3], [], true, 'ar');
        $listErrRes = $controller->getData();
        $listErr = json_decode((string) $listErrRes->getBody(), true);
        $this->assertSame([], $listErr['data']);
        $this->assertSame(lang('UI.patientListLoadFailed', [], 'ar'), $listErr['error']);
        $this->assertStringNotContainsString('SQL_SENTINEL_PATIENT_LIST', (string) $listErrRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=PATIENT_LIST_LOAD_FAILED exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs($sentinels);

        // 3. getStatistics normal and exception paths
        $this->clearCapturedLogs();
        $this->attachRequest($controller, 'patient/get-statistics', [], [], true);
        $statsOk = json_decode((string) $controller->getStatistics()->getBody(), true);
        $this->assertSame($stats, $statsOk);
        $this->assertNoSentinelInCapturedLogs($sentinels);

        $this->clearCapturedLogs();
        $statsRes = $controller->getStatistics();
        $statsErr = json_decode((string) $statsRes->getBody(), true);
        $this->assertSame(lang('UI.patientStatsLoadFailed'), $statsErr['error']);
        $this->assertStringNotContainsString('SQL_SENTINEL_STATS_ERR', (string) $statsRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=PATIENT_STATS_FAILED exception=RuntimeException');

        $this->assertNoSentinelInCapturedLogs($sentinels);
    }

    public function testSettingsModelAndControllerNeverLogRawSecretsOrSettingValues(): void
    {
        $secretSentinel = 'sk_live_SENTINEL_SECRET_KEY_8842';
        $clinicEmailSentinel = 'clinic_secret@sentinel.test';
        $clinicNameSentinel = 'SENTINEL_CLINIC_NAME';

        $settingsModel = new class($secretSentinel) extends SettingsModel {
            public int $insertCalls = 0;
            private string $secret;
            public function __construct(string $secret) { $this->secret = $secret; }
            public function where($key, $value = null, ?bool $escape = null) { return $this; }
            public function first() { return null; }
            public function skipValidation(bool $skip = true) { return $this; }
            public function insert($row = null, bool $returnID = true)
            {
                $this->insertCalls++;
                return $this->insertCalls === 1 ? 1 : false;
            }
            public function errors(bool $forceDB = false)
            {
                return ['setting_value' => 'Bad secret: ' . $this->secret];
            }
        };

        $this->assertTrue((bool) $settingsModel->setSetting('smtp_pass', $secretSentinel, 'string'));
        $this->assertCapturedLogMatches('info', 'event=SETTING_SAVE_ATTEMPT key=smtp_pass type=string clinic_id=7');
        $this->assertNoSentinelInCapturedLogs([$secretSentinel]);

        $this->clearCapturedLogs();
        $this->assertFalse($settingsModel->setMultipleSettings(['wa_access_token' => $secretSentinel]));
        $this->assertCapturedLogMatches('error', 'event=SETTING_SAVE_FAILED key=wa_access_token fields=setting_value');
        $this->assertNoSentinelInCapturedLogs([$secretSentinel]);

        // Settings::updateClinic()
        $this->clearCapturedLogs();
        $controller = new Settings();
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->connID = new \stdClass();
        $db->method('__get')->willReturnCallback(function ($name) use (&$depth) {
            return $depth ?? 0;
        });
        $db->method('transStatus')->willReturn(true);
        $db->expects(self::once())->method('transBegin')->willReturnCallback(function () use (&$depth) {
            $depth = 1;
            return true;
        });
        $db->expects(self::once())->method('transCommit')->willReturnCallback(function () use (&$depth) {
            $depth = 0;
            return true;
        });
        $db->expects(self::exactly(2))->method('query')->with(self::stringContains('FOR UPDATE'), self::callback(
            static fn (array $bindings) => $bindings === [7] || $bindings === [7, array_keys(\App\Libraries\ClinicSettingsReview::PROFILE)]
        ))->willReturn(new class {
            public function getRow() { return (object) ['id' => 7]; }
            public function getResultArray(): array { return []; }
        });
        $this->setProtected($controller, Settings::class, 'profileDb', $db);
        $controllerModel = $this->getMockBuilder(SettingsModel::class)->setConstructorArgs([$db])
            ->onlyMethods(['setSetting', 'getAllSettings'])->getMock();
        $current = ['clinic_name'=>'Previous Name'];
        $controllerModel->expects(self::once())->method('getAllSettings')->willReturn($current);
        $controllerModel->expects($this->exactly(6))->method('setSetting')->willReturn(true);
        $this->setProtected($controller, Settings::class, 'settingsModel', $controllerModel);
        $this->setProtected($controller, Settings::class, 'settingsService', $this->mockSettingsService);

        $this->attachRequest($controller, 'settings/updateClinic', [
            'rendered_clinic_id' => '7',
            'settings_revision' => \App\Libraries\ClinicSettingsReview::revision('clinic', 7, $current),
            'clinic_name' => $clinicNameSentinel,
            'clinic_address' => '123 Sentinel Dental Street, Floor 2',
            'clinic_phone' => '0599111222',
            'clinic_email' => $clinicEmailSentinel,
            'clinic_website' => 'https://sentinel.example.test',
            'clinic_tagline' => 'Confidential tagline',
        ]);

        $response = $controller->updateClinic();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $path = 'settings?tab=clinic';
        $location = $response->getHeaderLine('Location');
        self::assertSame(1, preg_match('~^' . preg_quote(base_url($path), '~') . '&retry=([a-f0-9]{32})$~D', $location, $match));
        $result = FormRetry::take(session(), $path, $match[1], false);
        unset($result['until']);
        self::assertSame(['path' => $path, 'success' => 'Studio.noticeClinicSaved'], $result);
        self::assertNull(session()->getFlashdata('success'));
        $this->assertCapturedLogMatches('info', 'event=SETTINGS_CLINIC_SAVE clinic_id=7 keys=');
        $this->assertNoSentinelInCapturedLogs([$secretSentinel, $clinicEmailSentinel, $clinicNameSentinel]);
    }

    public function testAppointmentCalendarEventsRedactsTraceAndRawExceptionWhilePreservingLocalizedContract(): void
    {
        $sqlSentinel = "SQLSTATE[42000]: SENTINEL_APPT_SQL in /var/www/app/Models/AppointmentModel.php:123";

        $controller = new Appointment();
        $mockAppointmentModel = $this->createMock(AppointmentModel::class);
        $mockAppointmentModel->expects($this->once())
            ->method('getCalendarAppointmentsByClinic')
            ->with(7, '2026-12-01', '2026-12-31')
            ->willThrowException(new \RuntimeException($sqlSentinel));
        $mockAppointmentModel->expects($this->once())
            ->method('getAppointmentsByClinic')
            ->willThrowException(new \RuntimeException('SENTINEL_LOAD_MORE_SQL'));

        $this->setProtected($controller, Appointment::class, 'appointmentModel', $mockAppointmentModel);

        $this->attachRequest($controller, 'appointment/calendar-events', [], [
            'start' => '2026-12-01',
            'end' => '2026-12-31',
        ], true, 'en');

        $calRes = $controller->getCalendarEvents();
        $calBody = (string) $calRes->getBody();
        $calJson = json_decode($calBody, true);

        $this->assertSame([], $calJson['events']);
        $this->assertSame(lang('UI.appointmentCalendarLoadFailed'), $calJson['error']);
        $this->assertStringNotContainsString('SENTINEL_APPT_SQL', $calBody);
        $this->assertStringNotContainsString('/var/www/', $calBody);
        $this->assertCapturedLogMatches('error', 'event=APPOINTMENT_CALENDAR_LOAD_FAILED exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs([$sqlSentinel, 'Stack trace:', '#0 ']);

        // loadMoreAppointments
        $this->clearCapturedLogs();
        $this->attachRequest($controller, 'appointment/load-more', [], ['page' => 2], true, 'en');
        $moreRes = $controller->loadMoreAppointments();
        $moreJson = json_decode((string) $moreRes->getBody(), true);
        $this->assertFalse($moreJson['success']);
        $this->assertSame('Failed to load appointments', $moreJson['error']);
        $this->assertCapturedLogMatches('error', 'event=APPOINTMENT_LIST_LOAD_FAILED exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_LOAD_MORE_SQL']);
    }

    public function testInventoryAndPrescriptionEndpointsRedactTracesDebugInfoAndRawSqlErrors(): void
    {
        // Inventory controller
        $invController = new Inventory();
        $mockInvModel = new class extends InventoryModel {
            public function __construct() {}
            public function countInventoryByClinic($clinicId, $searchValue = null)
            {
                throw new \RuntimeException('SENTINEL_INV_SQL /secret/InventoryModel.php');
            }
            public function where($key, $value = null, ?bool $escape = null)
            {
                throw new \RuntimeException('SENTINEL_LOW_STOCK_SQL');
            }
        };

        $mockUsageModel = $this->createMock(InventoryUsageModel::class);
        $mockUsageModel->expects($this->once())->method('historyQuery')
            ->willThrowException(new \RuntimeException('SENTINEL_USAGE_LIST_SQL'));

        $mockUsageService = $this->createMock(InventoryUsageService::class);
        $mockUsageService->expects($this->once())->method('record')
            ->with(7, $this->isArray(), 42)
            ->willThrowException(new \RuntimeException('SENTINEL_USAGE_RECORD_SQL'));

        $this->setProtected($invController, Inventory::class, 'inventoryModel', $mockInvModel);
        $this->setProtected($invController, Inventory::class, 'usageModel', $mockUsageModel);
        $this->setProtected($invController, Inventory::class, 'usageService', $mockUsageService);

        // 1. getInventoryData
        $this->attachRequest($invController, 'inventory/getInventoryData', ['draw' => 1], [], true, 'en');
        $invRes = $invController->getInventoryData();
        $invJson = json_decode((string) $invRes->getBody(), true);
        $this->assertArrayNotHasKey('debug_info', $invJson);
        $this->assertSame(lang('Inventory.errorLoadingData'), $invJson['error']);
        $this->assertSame([], $invJson['data']);
        $this->assertStringNotContainsString('SENTINEL_INV_SQL', (string) $invRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_LIST_LOAD_FAILED exception=RuntimeException');

        // 2. getUsageHistoryData
        $this->attachRequest($invController, 'inventory/getUsageHistoryData', ['draw' => 1], [], true, 'ar');
        $usageHistRes = $invController->getUsageHistoryData();
        $usageHistJson = json_decode((string) $usageHistRes->getBody(), true);
        $this->assertSame(lang('Inventory.errorLoadingData'), $usageHistJson['error']);
        $this->assertStringNotContainsString('SENTINEL_USAGE_LIST_SQL', (string) $usageHistRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_USAGE_LIST_LOAD_FAILED exception=RuntimeException');

        // 3. getLowStockData
        $this->attachRequest($invController, 'inventory/getLowStockData', ['draw' => 1], [], true, 'en');
        $lowRes = $invController->getLowStockData();
        $lowJson = json_decode((string) $lowRes->getBody(), true);
        $this->assertSame(lang('Inventory.errorLoadingData'), $lowJson['error']);
        $this->assertStringNotContainsString('SENTINEL_LOW_STOCK_SQL', (string) $lowRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_LOW_STOCK_LOAD_FAILED exception=RuntimeException');

        // 4. recordUsage exception branch
        $usageDraft = [
            'usage_date' => '2026-12-01',
            'items' => [['item_id' => 1, 'quantity' => 1]],
        ];
        $this->attachRequest($invController, 'inventory/record-usage', $usageDraft);
        $usageRecRes = $invController->recordUsage();
        $this->assertInstanceOf(RedirectResponse::class, $usageRecRes);
        $location = $usageRecRes->getHeaderLine('Location');
        $this->assertMatchesRegularExpression('#/inventory/usage\?retry=[a-f0-9]{32}$#D', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $retry = FormRetry::take(session(), 'inventory/usage', $params['retry'], false);
        $this->assertSame(lang('Inventory.stockOperationFailed'), $retry['error']);
        $this->assertSame($usageDraft, $retry['draft']);
        $this->assertNull(session()->getFlashdata('error'));
        $this->assertNull(session('_ci_old_input'));
        $retryJson = json_encode($retry, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Database error:', $retryJson);
        $this->assertStringNotContainsString('SENTINEL_USAGE_RECORD_SQL', $retryJson);
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_USAGE_RECORD_FAILED exception=RuntimeException');

        // Prescription controller
        $rxController = new Prescription();
        $mockRxModel = $this->createMock(PrescriptionModel::class);
        $mockRxModel->expects($this->once())->method('countPrescriptionsByClinic')->with(7)
            ->willThrowException(new \RuntimeException('SENTINEL_RX_SQL /app/PrescriptionModel.php'));
        $this->setProtected($rxController, Prescription::class, 'prescriptionModel', $mockRxModel);

        $this->attachRequest($rxController, 'prescription/getPrescriptionsData', ['draw' => 4], [], true, 'ar');
        $rxRes = $rxController->getPrescriptionsData();
        $rxJson = json_decode((string) $rxRes->getBody(), true);
        $this->assertSame(4, $rxJson['draw']);
        $this->assertSame([], $rxJson['data']);
        $this->assertArrayNotHasKey('debug_info', $rxJson);
        $this->assertSame(lang('Prescription.error_loading_data', [], 'ar'), $rxJson['error']);
        $this->assertStringNotContainsString('SENTINEL_RX_SQL', (string) $rxRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=PRESCRIPTION_LIST_LOAD_FAILED exception=RuntimeException');

        $this->assertNoSentinelInCapturedLogs([
            'SENTINEL_INV_SQL',
            '/secret/InventoryModel.php',
            'SENTINEL_LOW_STOCK_SQL',
            'SENTINEL_USAGE_LIST_SQL',
            'SENTINEL_USAGE_RECORD_SQL',
            'SENTINEL_RX_SQL',
            '/app/PrescriptionModel.php',
            'Stack trace:',
            '#0 ',
        ]);
    }

    public function testExaminationUpdateAndCompleteRedactSqlErrorsAndPreserveUserNotice(): void
    {
        $controller = new Examination();
        $exam = ['id' => 11, 'clinic_id' => 7, 'patient_id' => 12, 'status' => 'pending'];
        $revision = ExaminationNoteGovernanceService::revision($exam);
        $mockExamModel = $this->createMock(ExaminationModel::class);
        $mockExamModel->expects($this->exactly(2))->method('__call')->with('where', ['clinic_id', 7])->willReturnSelf();
        $mockExamModel->expects($this->exactly(2))->method('find')->with(11)->willReturn($exam);
        $mockNoteGov = $this->createMock(ExaminationNoteGovernanceService::class);
        $mockNoteGov->method('isSigned')->willReturn(false);
        $mockNoteGov->expects($this->exactly(2))
            ->method('updateUnsignedWithLock')
            ->with(7, 11, 12, $revision, $this->isCallable())
            ->willThrowException(new \RuntimeException('SQLSTATE[HY000]: SENTINEL_CLINICAL_UPDATE_SQL'));

        $this->setProtected($controller, Examination::class, 'examinationModel', $mockExamModel);
        $this->setProtected($controller, Examination::class, 'noteGovernanceService', $mockNoteGov);

        $this->attachRequest($controller, 'examination/11/update', [
            'record_revision' => $revision,
            'original_patient_id' => '12',
            'patient_id' => '12',
            'examination_date' => '2026-12-01',
            'examination_type' => 'initial',
            'chief_complaint' => 'Persistent molar sensitivity on cold',
            'status' => 'in_progress',
        ], [], false, 'en');
        $updRes = $controller->update(11);
        $this->assertInstanceOf(RedirectResponse::class, $updRes);
        $this->assertSame(lang('Examination.update_not_confirmed'), session()->getFlashdata('error'));
        $location = $updRes->getHeaderLine('Location');
        $this->assertMatchesRegularExpression('#/examination/11/edit\?retry=[a-f0-9]{32}$#D', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $retry = ClinicalFormRetry::take(session(), 'examination/11/edit', $params['retry'], false);
        $this->assertSame($revision, $retry['record_revision']);
        $this->assertSame(lang('Examination.update_not_confirmed'), $retry['error']);
        $this->assertStringNotContainsString('SENTINEL_CLINICAL_UPDATE_SQL', json_encode($retry, JSON_THROW_ON_ERROR));
        $this->assertCapturedLogMatches('error', 'event=EXAM_UPDATE_UNCONFIRMED id=11 exception=RuntimeException');

        $this->attachRequest($controller, 'examination/11/complete', [
            'record_revision' => $revision,
            'examination_notes' => 'SENTINEL_COMPLETE_NOTES',
        ], [], true, 'ar');
        $cmpRes = $controller->complete(11);
        $this->assertSame(409, $cmpRes->getStatusCode());
        $cmpJson = json_decode((string) $cmpRes->getBody(), true);
        $this->assertFalse($cmpJson['success']);
        $this->assertSame(lang('Examination.update_not_confirmed', [], 'ar'), $cmpJson['message']);
        $this->assertStringNotContainsString('SENTINEL_CLINICAL_UPDATE_SQL', (string) $cmpRes->getBody());
        $this->assertCapturedLogMatches('error', 'event=EXAM_COMPLETE_UNCONFIRMED id=11 exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_CLINICAL_UPDATE_SQL', 'SENTINEL_COMPLETE_NOTES']);
    }

    public function testAppointmentCalendarEventsRedactsInArabicLocale(): void
    {
        $controller = new Appointment();
        $mockAppointmentModel = $this->createMock(AppointmentModel::class);
        $mockAppointmentModel->expects($this->once())
            ->method('getCalendarAppointmentsByClinic')
            ->willThrowException(new \RuntimeException('SENTINEL_AR_CAL_SQL'));
        $this->setProtected($controller, Appointment::class, 'appointmentModel', $mockAppointmentModel);

        $this->attachRequest($controller, 'appointment/calendar-events', [], [
            'start' => '2026-12-01',
            'end' => '2026-12-31',
        ], true, 'ar');

        $res = $controller->getCalendarEvents();
        $json = json_decode((string) $res->getBody(), true);
        $this->assertSame([], $json['events']);
        $this->assertSame(lang('UI.appointmentCalendarLoadFailed', [], 'ar'), $json['error']);
        $this->assertStringNotContainsString('SENTINEL_AR_CAL_SQL', (string) $res->getBody());
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_AR_CAL_SQL']);
    }

    public function testExaminationStoreRedactsConnectionErrorsFromFlashWhilePreservingFieldValidation(): void
    {
        $controller = new Examination();
        $mockExamModel = $this->createMock(ExaminationModel::class);
        $mockExamModel->expects($this->exactly(2))->method('insert')->willReturn(false);
        $mockExamModel->expects($this->exactly(2))
            ->method('errors')
            ->willReturnOnConsecutiveCalls(
                [\CodeIgniter\Database\MySQLi\Connection::class => 'SENTINEL_EXAM_RAW_DB_ERROR'],
                ['chief_complaint' => 'Chief complaint must be at least 10 characters']
            );
        $this->setProtected($controller, Examination::class, 'examinationModel', $mockExamModel);

        // 1. DB error under DBDebug=false -> generic localized flash, never SQL error or Connection class
        session()->set('ui_locale', 'ar');
        $this->attachRequest($controller, 'examination/store', [
            'patient_id' => '12',
            'examination_date' => '2026-12-01',
            'examination_type' => 'initial',
            'chief_complaint' => 'Persistent molar sensitivity',
        ], [], false, 'ar');
        $dbFailRes = $controller->store();
        $this->assertInstanceOf(RedirectResponse::class, $dbFailRes);
        $dbFlash = $this->rejectedExamReason($dbFailRes);
        $this->assertSame(lang('Examination.create_failed', [], 'ar'), $dbFlash);
        $this->assertStringNotContainsString('SENTINEL_EXAM_RAW_DB_ERROR', $dbFlash);
        $this->assertStringNotContainsString('MySQLi', $dbFlash);
        $this->assertCapturedLogMatches('error', 'event=EXAM_CREATE_FAILED fields=CodeIgniter\Database\MySQLi\Connection');
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_EXAM_RAW_DB_ERROR']);

        // 2. Genuine field-validation feedback preserved
        $this->clearCapturedLogs();
        session()->set('ui_locale', 'en');
        $this->attachRequest($controller, 'examination/store', [
            'patient_id' => '12',
            'examination_date' => '2026-12-01',
            'examination_type' => 'initial',
            'chief_complaint' => 'Persistent molar sensitivity on cold',
        ], [], false, 'en');
        $valFailRes = $controller->store();
        $this->assertInstanceOf(RedirectResponse::class, $valFailRes);
        $valFlash = $this->rejectedExamReason($valFailRes);
        $this->assertSame('Failed to create examination: Chief complaint must be at least 10 characters', $valFlash);
        $this->assertCapturedLogMatches('error', 'event=EXAM_CREATE_FAILED fields=chief_complaint');
    }

    public function testPatientStoreGuardedDbBoundarySafeRollbackAndDbErrorsRedaction(): void
    {
        $instancesRef = new \ReflectionProperty(Database::class, 'instances');
        $savedInstances = $instancesRef->getValue(null);
        $intakeContext = ['rendered_context' => StudioContext::marker()];

        try {
            // 1. transStart() throws \Error (simulating connect/init Error)
            $connectErrorDb = new class () extends \CodeIgniter\Database\MySQLi\Connection {
                public function __construct() {}
                public function transStart(bool $testMode = false): bool
                {
                    throw new \Error('SENTINEL_DB_CONNECT_FATAL_ERROR');
                }
            };
            $controller = new Patient();
            $this->attachRequest($controller, 'patient/store', $intakeContext, [], true, 'en');
            $instancesRef->setValue(null, ['tests' => $connectErrorDb, 'default' => $connectErrorDb]);
            $res1 = $controller->store();
            $json1 = json_decode((string) $res1->getBody(), true);
            $this->assertFalse($json1['success']);
            $this->assertSame(lang('UI.patientSaveFailed', [], 'en'), $json1['message']);
            $this->assertCapturedLogMatches('error', 'event=PATIENT_CREATE_EXCEPTION exception=Error');
            $this->assertNoSentinelInCapturedLogs(['SENTINEL_DB_CONNECT_FATAL_ERROR']);

            // 2. PlanGuard query fails with \Error (getFirstRow on false) + transRollback succeeds
            $this->clearCapturedLogs();
            $planErrorDb = new class () extends \CodeIgniter\Database\MySQLi\Connection {
                public int $rollbackCalls = 0;
                public int $readCalls = 0;
                public function __construct() {}
                public function transStart(bool $testMode = false): bool { return true; }
                public function transRollback(): bool
                {
                    $this->rollbackCalls++;
                    return true;
                }
                public function prefixTable(string $table = ''): string { return $table; }
                public function escapeIdentifiers($item) { return $item; }
                public function table($tableName)
                {
                    // CI keeps the model's first() chain only for a real BaseBuilder.
                    return new class ($tableName, $this) extends \CodeIgniter\Database\MySQLi\Builder {
                        public function get(?int $limit = null, int $offset = 0, bool $reset = true)
                        {
                            $this->db->readCalls++;
                            throw new \Error('Call to a member function getFirstRow() on false SENTINEL_PLANGUARD_SQL');
                        }
                    };
                }
            };
            $controller2 = new Patient();
            session()->set('ui_locale', 'ar');
            $this->attachRequest($controller2, 'patient/store', $intakeContext, [], true, 'ar');
            $instancesRef->setValue(null, ['tests' => $planErrorDb, 'default' => $planErrorDb]);
            $res2 = $controller2->store();
            $json2 = json_decode((string) $res2->getBody(), true);
            $this->assertFalse($json2['success']);
            $this->assertSame(lang('UI.patientSaveFailed', [], 'ar'), $json2['message']);
            $this->assertSame(1, $planErrorDb->readCalls);
            $this->assertSame(1, $planErrorDb->rollbackCalls);
            $this->assertStringNotContainsString('SENTINEL_PLANGUARD_SQL', (string) $res2->getBody());
            $this->assertCapturedLogMatches('error', 'event=PATIENT_CREATE_EXCEPTION exception=Error');
            $this->assertNoSentinelInCapturedLogs(['SENTINEL_PLANGUARD_SQL']);

            // 3. Quota PageNotFoundException preserved EVEN when transRollback() itself throws
            $this->clearCapturedLogs();
            session()->set('ui_locale', 'en');
            $quotaRollbackFailDb = new class () extends \CodeIgniter\Database\MySQLi\Connection {
                public function __construct() {}
                public function transStart(bool $testMode = false): bool { return true; }
                public function transRollback(): bool
                {
                    throw new \RuntimeException('SENTINEL_ROLLBACK_SECONDARY_ERR');
                }
                public function insertID(): int { return 1; }
                public function prefixTable(string $table = ''): string { return $table; }
                public function escapeIdentifiers($item) { return $item; }
                public function table($tableName)
                {
                    return new class ($tableName, $this) extends \CodeIgniter\Database\MySQLi\Builder {
                        public function insert($set = null, ?bool $escape = null) { return true; }
                        public function get(?int $limit = null, int $offset = 0, bool $reset = true)
                        {
                            return new class () {
                                public function getRowArray($n = 0) { return null; }
                                public function getFirstRow($type = 'object') { return null; }
                            };
                        }
                    };
                }
            };
            $controller3 = new Patient();
            $this->attachRequest($controller3, 'patient/store', $intakeContext, [], true, 'en');
            $instancesRef->setValue(null, ['tests' => $quotaRollbackFailDb, 'default' => $quotaRollbackFailDb]);
            $threw404 = false;
            try {
                $controller3->store();
            } catch (PageNotFoundException $e) {
                $threw404 = true;
            }
            $this->assertTrue($threw404, 'PageNotFoundException must not be replaced by rollback failure.');
            $this->assertCapturedLogMatches('error', 'event=PATIENT_CREATE_ROLLBACK_FAILED exception=RuntimeException');
            $this->assertNoSentinelInCapturedLogs(['SENTINEL_ROLLBACK_SECONDARY_ERR']);

            // 4. insert() returns false with Connection=>SQL in errors() vs safe validation error
            $this->clearCapturedLogs();
            $healthyDb = new class () extends \CodeIgniter\Database\MySQLi\Connection {
                public function __construct() {}
                public function transStart(bool $testMode = false): bool { return true; }
                public function transRollback(): bool { return true; }
                public function prefixTable(string $table = ''): string { return $table; }
                public function escapeIdentifiers($item) { return $item; }
                public function table($tableName)
                {
                    return new class ($tableName, $this) extends \CodeIgniter\Database\MySQLi\Builder {
                        public function get(?int $limit = null, int $offset = 0, bool $reset = true)
                        {
                            return new class () {
                                public function getRowArray($n = 0)
                                {
                                    return [
                                        'id' => 1,
                                        'plan_id' => 1,
                                        'status' => 'active',
                                        'start_at' => '2026-01-01 00:00:00',
                                        'end_at' => '2099-01-01 00:00:00',
                                    ];
                                }
                                public function getFirstRow($type = 'object')
                                {
                                    return [
                                        'id' => 1,
                                        'plan_id' => 1,
                                        'status' => 'active',
                                        'start_at' => '2026-01-01 00:00:00',
                                        'end_at' => '2099-01-01 00:00:00',
                                        'limits_json' => json_encode(['patients_active_max' => -1]),
                                    ];
                                }
                            };
                        }
                    };
                }
            };
            $controller4 = new Patient();
            $mockPatientModel = $this->createMock(PatientModel::class);
            $mockPatientModel->method('emailExistsInClinic')->willReturn(false);
            $mockPatientModel->expects($this->exactly(2))->method('insert')->willReturn(false);
            $mockPatientModel->expects($this->exactly(2))
                ->method('errors')
                ->willReturnOnConsecutiveCalls(
                    [\CodeIgniter\Database\MySQLi\Connection::class => 'SENTINEL_PAT_INSERT_SQL_ERR'],
                    ['phone' => 'Phone number is invalid']
                );
            $this->setProtected($controller4, Patient::class, 'patientModel', $mockPatientModel);

            $validPost = $intakeContext + [
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'email' => '',
                'phone' => '0599123456',
                'date_of_birth' => '1990-01-01',
                'gender' => 'female',
            ];
            $instancesRef->setValue(null, ['tests' => $healthyDb, 'default' => $healthyDb]);

            $this->attachRequest($controller4, 'patient/store', $validPost, [], true, 'en');
            $dbInsertFailRes = $controller4->store();
            $dbInsertFailJson = json_decode((string) $dbInsertFailRes->getBody(), true);
            $this->assertFalse($dbInsertFailJson['success']);
            $this->assertSame(lang('UI.patientSaveFailed', [], 'en'), $dbInsertFailJson['message']);
            $this->assertSame([], $dbInsertFailJson['db_errors']);
            $this->assertStringNotContainsString('SENTINEL_PAT_INSERT_SQL_ERR', (string) $dbInsertFailRes->getBody());
            $this->assertNoSentinelInCapturedLogs(['SENTINEL_PAT_INSERT_SQL_ERR']);

            $this->attachRequest($controller4, 'patient/store', $validPost, [], true, 'en');
            $valInsertFailRes = $controller4->store();
            $valInsertFailJson = json_decode((string) $valInsertFailRes->getBody(), true);
            $this->assertFalse($valInsertFailJson['success']);
            $this->assertSame(['phone' => 'Phone number is invalid'], $valInsertFailJson['db_errors']);
        } finally {
            $instancesRef->setValue(null, $savedInstances);
        }
    }

    public function testCalendarAndDataTablesEndpointsCatchThrowableErrorUnderDbDebugFalse(): void
    {
        $fatalError = new \Error('Call to a member function getResult() on false SENTINEL_THROWABLE_ERR');

        // 1. Appointment::getCalendarEvents + loadMoreAppointments
        $apptController = new Appointment();
        $mockApptModel = $this->createMock(AppointmentModel::class);
        $mockApptModel->method('getCalendarAppointmentsByClinic')->willThrowException($fatalError);
        $mockApptModel->method('getAppointmentsByClinic')->willThrowException($fatalError);
        $this->setProtected($apptController, Appointment::class, 'appointmentModel', $mockApptModel);

        $this->attachRequest($apptController, 'appointment/calendar-events', [], ['start' => '2026-12-01', 'end' => '2026-12-31'], true, 'en');
        $r1 = json_decode((string) $apptController->getCalendarEvents()->getBody(), true);
        $this->assertSame([], $r1['events']);
        $this->assertSame(lang('UI.appointmentCalendarLoadFailed'), $r1['error']);
        $this->assertCapturedLogMatches('error', 'event=APPOINTMENT_CALENDAR_LOAD_FAILED exception=Error');

        $this->attachRequest($apptController, 'appointment/load-more', [], ['page' => 1], true, 'en');
        $r1b = json_decode((string) $apptController->loadMoreAppointments()->getBody(), true);
        $this->assertFalse($r1b['success']);
        $this->assertCapturedLogMatches('error', 'event=APPOINTMENT_LIST_LOAD_FAILED exception=Error');

        // 2 & 3. Examination::getExaminationsData + Examination::getCalendarEvents
        $examController = new Examination();
        $mockExamModel = new class ($fatalError) extends ExaminationModel {
            private \Throwable $err;
            public function __construct(\Throwable $err) { $this->err = $err; }
            public function countExaminationsByClinic($clinicId, $search = null, string $documentationFilter = '') { throw $this->err; }
            public function getCalendarExaminationsByClinic(int $clinicId, string $startDate, string $endDate): array { throw $this->err; }
        };
        $this->setProtected($examController, Examination::class, 'examinationModel', $mockExamModel);

        $this->attachRequest($examController, 'examination/getExaminationsData', ['draw' => 1], [], true, 'en');
        $r2 = json_decode((string) $examController->getExaminationsData()->getBody(), true);
        $this->assertSame([], $r2['data']);
        $this->assertSame(lang('Examination.error_loading_data'), $r2['error']);
        $this->assertCapturedLogMatches('error', 'event=EXAM_LIST_LOAD_FAILED exception=Error');

        $this->attachRequest($examController, 'examination/calendar-events', [], ['start' => '2026-12-01', 'end' => '2026-12-31'], true, 'ar');
        $r3 = json_decode((string) $examController->getCalendarEvents()->getBody(), true);
        $this->assertSame([], $r3['events']);
        $this->assertSame(lang('Studio.examCalendarFailed'), $r3['error']);
        $this->assertCapturedLogMatches('error', 'event=EXAM_CALENDAR_LOAD_FAILED exception=Error');

        // 4. Patient::getData + getStatistics
        $patController = new Patient();
        $mockPatModel = $this->createMock(PatientModel::class);
        $mockPatModel->method('forClinic')->willThrowException($fatalError);
        $mockPatModel->method('getPatientStatsByClinic')->willThrowException($fatalError);
        $this->setProtected($patController, Patient::class, 'patientModel', $mockPatModel);

        $this->attachRequest($patController, 'patient/get-data', ['draw' => 1], [], true, 'en');
        $r4 = json_decode((string) $patController->getData()->getBody(), true);
        $this->assertSame([], $r4['data']);
        $this->assertSame(lang('UI.patientListLoadFailed'), $r4['error']);
        $this->assertCapturedLogMatches('error', 'event=PATIENT_LIST_LOAD_FAILED exception=Error');

        $r4b = json_decode((string) $patController->getStatistics()->getBody(), true);
        $this->assertSame(lang('UI.patientStatsLoadFailed'), $r4b['error']);
        $this->assertCapturedLogMatches('error', 'event=PATIENT_STATS_FAILED exception=Error');

        // 5, 6, 7. Inventory::getInventoryData + getUsageHistoryData + getLowStockData
        $invController = new Inventory();
        $mockInvModel = new class ($fatalError) extends InventoryModel {
            private \Throwable $err;
            public function __construct(\Throwable $err) { $this->err = $err; }
            public function countInventoryByClinic($clinicId, $searchValue = null) { throw $this->err; }
            public function where($key, $value = null, ?bool $escape = null) { throw $this->err; }
        };
        $mockUsageModel = $this->createMock(InventoryUsageModel::class);
        $mockUsageModel->expects($this->once())->method('historyQuery')->willThrowException($fatalError);
        $this->setProtected($invController, Inventory::class, 'inventoryModel', $mockInvModel);
        $this->setProtected($invController, Inventory::class, 'usageModel', $mockUsageModel);

        $this->attachRequest($invController, 'inventory/getInventoryData', ['draw' => 1], [], true, 'en');
        $r5 = json_decode((string) $invController->getInventoryData()->getBody(), true);
        $this->assertSame([], $r5['data']);
        $this->assertSame(lang('Inventory.errorLoadingData'), $r5['error']);
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_LIST_LOAD_FAILED exception=Error');

        $this->attachRequest($invController, 'inventory/getUsageHistoryData', ['draw' => 1], [], true, 'en');
        $r6 = json_decode((string) $invController->getUsageHistoryData()->getBody(), true);
        $this->assertSame([], $r6['data']);
        $this->assertSame(lang('Inventory.errorLoadingData'), $r6['error']);
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_USAGE_LIST_LOAD_FAILED exception=Error');

        $this->attachRequest($invController, 'inventory/getLowStockData', ['draw' => 1], [], true, 'en');
        $r7 = json_decode((string) $invController->getLowStockData()->getBody(), true);
        $this->assertSame([], $r7['data']);
        $this->assertSame(lang('Inventory.errorLoadingData'), $r7['error']);
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_LOW_STOCK_LOAD_FAILED exception=Error');

        // 8. Prescription::getPrescriptionsData
        $rxController = new Prescription();
        $mockRxModel = $this->createMock(PrescriptionModel::class);
        $mockRxModel->method('countPrescriptionsByClinic')->willThrowException($fatalError);
        $this->setProtected($rxController, Prescription::class, 'prescriptionModel', $mockRxModel);

        $this->attachRequest($rxController, 'prescription/getPrescriptionsData', ['draw' => 2], [], true, 'en');
        $r8 = json_decode((string) $rxController->getPrescriptionsData()->getBody(), true);
        $this->assertSame([], $r8['data']);
        $this->assertSame(lang('Prescription.error_loading_data'), $r8['error']);
        $this->assertCapturedLogMatches('error', 'event=PRESCRIPTION_LIST_LOAD_FAILED exception=Error');

        $this->assertNoSentinelInCapturedLogs(['SENTINEL_THROWABLE_ERR']);
    }

    public function testInventoryServicesSanitizeExceptionAndModelErrorDiagnostics(): void
    {
        // 1. InventoryMovementService::record() strips Connection=>SQL message
        $connection = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $connection->method('__get')->willReturn(1);
        $connection->method('transStatus')->willReturn(true);
        $connection->method('prefixTable')->willReturn('inventory');
        $connection->method('escapeIdentifiers')->willReturn('inventory');
        $connection->method('query')->willReturn(new class {
            public function getRowArray(): array { return ['quantity'=>3]; }
        });
        $movementService = new InventoryMovementService($connection);
        $mockMovementModel = $this->createMock(InventoryStockMovementModel::class);
        $mockMovementModel->method('__get')->willReturn($connection);
        $mockMovementModel->expects($this->once())->method('insert')->willReturn(false);
        $mockMovementModel->expects($this->once())->method('errors')->willReturn([
            \CodeIgniter\Database\MySQLi\Connection::class => 'SENTINEL_MOVEMENT_SQL_ERR',
        ]);
        $this->setProtected($movementService, InventoryMovementService::class, 'movementModel', $mockMovementModel);

        $caughtMsg = '';
        try {
            $movementService->record(7, 10, 'manual_adjust_out', -2, 5, 3, 10.0, 'inventory_item', 10, 'note', 42);
        } catch (\RuntimeException $e) {
            $caughtMsg = $e->getMessage();
        }
        $this->assertSame('Failed to record inventory movement.', $caughtMsg);
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_MOVEMENT_INSERT_FAILED fields=CodeIgniter\Database\MySQLi\Connection');
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_MOVEMENT_SQL_ERR']);

        // 2. InventoryStockService::failureMessage() logs safely & guards DomainException
        $this->clearCapturedLogs();
        $safeDomainMsg = InventoryStockService::failureMessage(new \DomainException('Insufficient stock for Composite Syringe.'));
        $this->assertSame('Insufficient stock for Composite Syringe.', $safeDomainMsg);
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_OPERATION_FAILED exception=DomainException');
        $this->assertNoSentinelInCapturedLogs(['Insufficient stock for Composite Syringe.']);

        $this->clearCapturedLogs();
        $sqlDomainMsg = InventoryStockService::failureMessage(new \DomainException('SQLSTATE[45000]: SENTINEL_DOMAIN_SQL_LEAK'));
        $this->assertSame(lang('Inventory.stockOperationFailed'), $sqlDomainMsg);
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_DOMAIN_SQL_LEAK']);

        $this->clearCapturedLogs();
        $runtimeMsg = InventoryStockService::failureMessage(new \RuntimeException('SENTINEL_INV_RUNTIME_SECRET'));
        $this->assertSame(lang('Inventory.stockOperationFailed'), $runtimeMsg);
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_OPERATION_FAILED exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_INV_RUNTIME_SECRET']);

        // 3. InventoryUsageService::record() catches failure and never logs raw getMessage()
        $this->clearCapturedLogs();
        $fakeDb = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $depth = 0;
        $fakeDb->method('__get')->with('transDepth')->willReturnCallback(static function () use (&$depth) {
            return $depth;
        });
        $fakeDb->method('transStatus')->willReturn(true);
        $fakeDb->expects($this->once())->method('transBegin')->willReturnCallback(static function () use (&$depth) {
            return ++$depth === 1;
        });
        $fakeDb->expects($this->once())->method('transRollback')->willReturnCallback(static function () use (&$depth) {
            return --$depth === 0;
        });
        $fakeDb->expects($this->never())->method('transCommit');
        $fakeDb->method('prefixTable')->willReturnArgument(0);
        $fakeDb->method('escapeIdentifiers')->willReturnArgument(0);
        $fakeDb->expects($this->once())->method('query')->with($this->stringContains('FOR UPDATE'), [7])
            ->willThrowException(new \RuntimeException('SENTINEL_USAGE_SERVICE_SECRET'));
        $usageService = new InventoryUsageService($fakeDb);
        $res = $usageService->record(7, [
            'usage_date' => '2026-12-01',
            'items' => [['item_id' => 1, 'quantity' => 1]],
        ], 42);
        $this->assertSame(0, $depth);
        $this->assertFalse($res['success']);
        $this->assertFalse($res['unconfirmed']);
        $this->assertSame(lang('Inventory.stockOperationFailed'), $res['message']);
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_USAGE_FAILED exception=RuntimeException');
        $this->assertCapturedLogMatches('error', 'event=INVENTORY_OPERATION_FAILED exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_USAGE_SERVICE_SECRET']);

        // 4. FinanceLedgerService COGS insert error does not embed SQL message
        $this->clearCapturedLogs();
        $fakeFinanceDb = new class () extends \CodeIgniter\Database\MySQLi\Connection {
            public $transDepth = 1;
            public function __construct() {}
            public function transStatus(): bool { return true; }
            public function fieldExists(string $fieldName, string $tableName): bool { return false; }
            public function prefixTable(string $table = ''): string { return $table; }
            public function escapeIdentifiers($item) { return $item; }
            public function query(string $sql, $binds = null, ?bool $setEscapeFlags = null, string $queryClass = '')
            {
                return new class ($sql) {
                    private string $sql;
                    public function __construct(string $sql) { $this->sql = $sql; }
                    public function getResultArray() { return []; }
                    public function getRowArray($n = 0)
                    {
                        return str_contains($this->sql, 'clinics') ? ['id' => 7] : null;
                    }
                };
            }
        };
        $mockFinanceModel = new class ($fakeFinanceDb) extends FinanceModel {
            public function __construct($db)
            {
                $this->db = $db;
            }
            public function hasTotalAmountField(): bool
            {
                return true;
            }
            public function computeGuardedTotals($amount, $discount = 0, $taxPercentage = 0): array
            {
                return [10.0, 0.0, 0.0, 0.0, 10.0];
            }
            public function insert($row = null, bool $returnID = true)
            {
                return false;
            }
            public function errors(bool $forceDB = false)
            {
                return [\CodeIgniter\Database\MySQLi\Connection::class => 'SENTINEL_COGS_SQL_ERR'];
            }
        };
        $ledgerService = new FinanceLedgerService($fakeFinanceDb);
        $this->setProtected($ledgerService, FinanceLedgerService::class, 'financeModel', $mockFinanceModel);
        $cogsMsg = '';
        try {
            $ledgerService->upsertInventoryUsageCogsExpense(
                7,
                55,
                ['usage_date' => '2026-12-01', 'total_cost' => 10.0],
                null,
                42
            );
        } catch (\RuntimeException $e) {
            $cogsMsg = $e->getMessage();
        }
        $this->assertSame('Failed to post inventory COGS expense.', $cogsMsg);
        $this->assertCapturedLogMatches('error', 'event=FINANCE_COGS_INSERT_FAILED fields=CodeIgniter\Database\MySQLi\Connection');
        $this->assertNoSentinelInCapturedLogs(['SENTINEL_COGS_SQL_ERR']);
    }

    public function testPatientStoreChecksTransactionOwnershipAuditWriteAndCommitConfirmation(): void
    {
        $instancesRef = new \ReflectionProperty(Database::class, 'instances');
        $savedInstances = $instancesRef->getValue(null);

        $makeQuotaOkDb = static function (array $config = []) {
            return new class ($config) extends \CodeIgniter\Database\MySQLi\Connection {
                public $transDepth;
                public $transStatus;
                public int $startCalls = 0;
                public int $commitCalls = 0;
                public int $rollbackCalls = 0;
                private bool $commitReturn;
                private bool $commitThrows;
                private bool $rollbackReturn;
                private bool $rollbackThrows;

                public function __construct(array $config)
                {
                    $this->transDepth = $config['initialDepth'] ?? 0;
                    $this->transStatus = $config['initialStatus'] ?? true;
                    $this->commitReturn = $config['commitReturn'] ?? true;
                    $this->commitThrows = $config['commitThrows'] ?? false;
                    $this->rollbackReturn = $config['rollbackReturn'] ?? true;
                    $this->rollbackThrows = $config['rollbackThrows'] ?? false;
                }

                public function transStart(bool $testMode = false): bool
                {
                    $this->startCalls++;
                    if ($this->transDepth > 0) {
                        $this->transDepth++;
                        return true;
                    }
                    $this->transDepth = 1;
                    return true;
                }

                public function transStatus(): bool
                {
                    return (bool) $this->transStatus;
                }

                public function transCommit(): bool
                {
                    $this->commitCalls++;
                    if ($this->commitThrows) {
                        throw new \RuntimeException('SENTINEL_COMMIT_FAIL');
                    }
                    if (!$this->commitReturn) {
                        return false;
                    }
                    $this->transDepth = max(0, $this->transDepth - 1);
                    return true;
                }

                public function transRollback(): bool
                {
                    $this->rollbackCalls++;
                    if ($this->rollbackThrows) {
                        throw new \RuntimeException('SENTINEL_ROLLBACK_FAIL');
                    }
                    if (!$this->rollbackReturn) {
                        return false;
                    }
                    $this->transDepth = max(0, $this->transDepth - 1);
                    return true;
                }

                public function prefixTable(string $table = ''): string { return $table; }
                public function escapeIdentifiers($item) { return $item; }
                public function table($tableName)
                {
                    return new class ($tableName, $this) extends \CodeIgniter\Database\MySQLi\Builder {
                        public function get(?int $limit = null, int $offset = 0, bool $reset = true)
                        {
                            return new class () {
                                public function getRowArray($n = 0)
                                {
                                    return [
                                        'id' => 1,
                                        'plan_id' => 1,
                                        'status' => 'active',
                                        'start_at' => '2026-01-01 00:00:00',
                                        'end_at' => '2099-01-01 00:00:00',
                                    ];
                                }
                                public function getFirstRow($type = 'object')
                                {
                                    return [
                                        'id' => 1,
                                        'plan_id' => 1,
                                        'status' => 'active',
                                        'start_at' => '2026-01-01 00:00:00',
                                        'end_at' => '2099-01-01 00:00:00',
                                        'limits_json' => json_encode(['patients_active_max' => -1]),
                                    ];
                                }
                            };
                        }
                    };
                }
            };
        };

        $takeRegistration = function (RedirectResponse $response, string $message): array {
            $location = $response->getHeaderLine('Location');
            $this->assertStringEndsWith('/patient/create', parse_url($location, PHP_URL_PATH));
            parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
            $this->assertSame(['retry'], array_keys($params));
            $retry = FormRetry::take(session(), 'patient/create', $params['retry'], false);
            $this->assertSame($message, $retry['message']);
            $this->assertNull(session('error'));
            $this->assertNull(session('errors'));
            if ($message === 'Studio.createUnconfirmed') {
                $this->assertArrayNotHasKey('draft', $retry);
                $this->assertArrayNotHasKey('returnTo', $retry);
            }
            return $retry;
        };

        $validPost = [
            'rendered_context' => StudioContext::marker(),
            'first_name' => 'Dana',
            'last_name' => 'Saleh',
            'email' => '',
            'phone' => '0599123456',
            'date_of_birth' => '1991-03-14',
            'gender' => 'female',
            'post_submit_action' => 'save_and_book',
        ];

        try {
            // 1. Pre-existing outer transaction (transDepth = 1): refuse ownership, do not insert or roll back caller tx
            $nestedDb = $makeQuotaOkDb(['initialDepth' => 1]);
            $instancesRef->setValue(null, ['tests' => $nestedDb, 'default' => $nestedDb]);
            $controllerNested = new Patient();
            $mockPatNested = $this->createMock(PatientModel::class);
            $mockPatNested->expects($this->never())->method('insert');
            $this->setProtected($controllerNested, Patient::class, 'patientModel', $mockPatNested);
            $this->attachRequest($controllerNested, 'patient/store', $validPost, [], true, 'en');
            $nestedRes = $controllerNested->store();
            $nestedJson = json_decode((string) $nestedRes->getBody(), true);
            $this->assertSame(500, $nestedRes->getStatusCode());
            $this->assertFalse($nestedJson['success']);
            $this->assertFalse($nestedJson['uncertain']);
            $this->assertArrayNotHasKey('patient_id', $nestedJson);
            $this->assertSame(0, $nestedDb->startCalls);
            $this->assertSame(0, $nestedDb->rollbackCalls);
            $this->assertSame(1, $nestedDb->transDepth);

            // Every early rollback failure must enter uncertainty handling, including false model inserts.
            foreach (['validation', 'duplicate', 'insert'] as $failureStage) {
                foreach ([true, false] as $ajax) {
                    service('validation')->reset();
                    $this->clearCapturedLogs();
                    $rollbackDb = $makeQuotaOkDb(['rollbackReturn' => false]);
                    $instancesRef->setValue(null, ['tests' => $rollbackDb, 'default' => $rollbackDb]);
                    $controllerRollback = new Patient();
                    $patientMock = $this->createMock(PatientModel::class);
                    $patientMock->method('emailExistsInClinic')->willReturn($failureStage === 'duplicate');
                    $patientMock->expects($failureStage === 'insert' ? $this->once() : $this->never())
                        ->method('insert')->willReturn(false);
                    $auditMock = $this->createMock(ActivityLogger::class);
                    $auditMock->expects($this->never())->method('logPatientActivity');
                    $this->setProtected($controllerRollback, Patient::class, 'patientModel', $patientMock);
                    $this->setProtected($controllerRollback, Patient::class, 'activityLogger', $auditMock);
                    $post = $validPost;
                    if ($failureStage === 'validation') {
                        $post['first_name'] = '';
                    }
                    $locale = $ajax ? 'ar' : 'en';
                    session()->set('ui_locale', $locale);
                    $this->attachRequest($controllerRollback, 'patient/store', $post, [], $ajax, $locale);
                    $response = $controllerRollback->store();
                    if ($ajax) {
                        $json = json_decode((string) $response->getBody(), true);
                        $this->assertSame(500, $response->getStatusCode(), $failureStage . ': ' . $response->getBody());
                        $this->assertFalse($json['success']);
                        $this->assertTrue($json['uncertain']);
                        $this->assertArrayNotHasKey('patient_id', $json);
                        $this->assertSame(lang('Studio.createUnconfirmed', [], $locale), $json['message']);
                    } else {
                        $this->assertInstanceOf(RedirectResponse::class, $response);
                        $this->assertStringNotContainsString('appointment/create', (string) $response->getHeaderLine('Location'));
                        $takeRegistration($response, 'Studio.createUnconfirmed');
                    }
                    $this->assertSame(0, $rollbackDb->commitCalls);
                    $this->assertSame(2, $rollbackDb->rollbackCalls);
                    $this->assertSame(1, $rollbackDb->transDepth);
                    $this->assertCapturedLogMatches('error', 'event=PATIENT_CREATE_ROLLBACK_FAILED');
                }
            }
            service('validation')->reset();
            session()->set('ui_locale', 'en');

            // 2. Required audit write failure (logPatientActivity returns false) -> rollback, no commit, no booking redirect
            $this->clearCapturedLogs();
            $auditFailDb = $makeQuotaOkDb();
            $instancesRef->setValue(null, ['tests' => $auditFailDb, 'default' => $auditFailDb]);
            $controllerAuditFail = new Patient();
            $mockPatAudit = $this->createMock(PatientModel::class);
            $mockPatAudit->method('emailExistsInClinic')->willReturn(false);
            $mockPatAudit->expects($this->exactly(2))->method('insert')->willReturn(707);
            $mockPatAudit->method('getInsertID')->willReturn(707);
            $mockLoggerFail = $this->createMock(ActivityLogger::class);
            $mockLoggerFail->expects($this->exactly(2))->method('logPatientActivity')->willReturn(false);
            $this->setProtected($controllerAuditFail, Patient::class, 'patientModel', $mockPatAudit);
            $this->setProtected($controllerAuditFail, Patient::class, 'activityLogger', $mockLoggerFail);

            $this->attachRequest($controllerAuditFail, 'patient/store', $validPost, [], true, 'en');
            $auditAjaxRes = $controllerAuditFail->store();
            $auditAjaxJson = json_decode((string) $auditAjaxRes->getBody(), true);
            $this->assertSame(500, $auditAjaxRes->getStatusCode());
            $this->assertFalse($auditAjaxJson['success']);
            $this->assertFalse($auditAjaxJson['uncertain']);
            $this->assertSame(lang('UI.patientSaveFailed', [], 'en'), $auditAjaxJson['message']);
            $this->assertArrayNotHasKey('patient_id', $auditAjaxJson);

            $this->attachRequest($controllerAuditFail, 'patient/store', $validPost, [], false, 'en');
            $auditRedirectRes = $controllerAuditFail->store();
            $this->assertInstanceOf(RedirectResponse::class, $auditRedirectRes);
            $this->assertStringNotContainsString('appointment/create', (string) $auditRedirectRes->getHeaderLine('Location'));
            $this->assertNull(session()->getFlashdata('success'));
            $retry = $takeRegistration($auditRedirectRes, 'UI.patientSaveFailed');
            $this->assertEquals(array_diff_key($validPost, ['rendered_context' => true]), $retry['draft']);
            $this->assertSame([], $retry['errors']);
            $this->assertNull(session('_ci_old_input'));
            $this->assertSame(0, $auditFailDb->commitCalls);
            $this->assertSame(2, $auditFailDb->rollbackCalls);
            $this->assertSame(0, $auditFailDb->transDepth);

            // 3. False transCommit() return with successful rollback -> uncertain outcome, no patient_id, no booking redirect, no old input
            $this->clearCapturedLogs();
            $falseCommitDb = $makeQuotaOkDb(['commitReturn' => false]);
            $instancesRef->setValue(null, ['tests' => $falseCommitDb, 'default' => $falseCommitDb]);
            $controllerFalseCommit = new Patient();
            $mockPatCommitFail = $this->createMock(PatientModel::class);
            $mockPatCommitFail->method('emailExistsInClinic')->willReturn(false);
            $mockPatCommitFail->expects($this->exactly(2))->method('insert')->willReturn(707);
            $mockPatCommitFail->method('getInsertID')->willReturn(707);
            $mockLoggerOk = $this->createMock(ActivityLogger::class);
            $mockLoggerOk->expects($this->exactly(2))->method('logPatientActivity')->willReturn(901);
            $this->setProtected($controllerFalseCommit, Patient::class, 'patientModel', $mockPatCommitFail);
            $this->setProtected($controllerFalseCommit, Patient::class, 'activityLogger', $mockLoggerOk);

            $this->attachRequest($controllerFalseCommit, 'patient/store', $validPost, [], true, 'en');
            $falseCommitAjax = $controllerFalseCommit->store();
            $falseCommitJson = json_decode((string) $falseCommitAjax->getBody(), true);
            $this->assertSame(500, $falseCommitAjax->getStatusCode());
            $this->assertFalse($falseCommitJson['success']);
            $this->assertTrue($falseCommitJson['uncertain']);
            $this->assertSame(lang('Studio.createUnconfirmed', [], 'en'), $falseCommitJson['message']);
            $this->assertArrayNotHasKey('patient_id', $falseCommitJson);

            $this->attachRequest($controllerFalseCommit, 'patient/store', $validPost, [], false, 'en');
            $falseCommitRedirect = $controllerFalseCommit->store();
            $this->assertInstanceOf(RedirectResponse::class, $falseCommitRedirect);
            $this->assertStringNotContainsString('appointment/create', (string) $falseCommitRedirect->getHeaderLine('Location'));
            $this->assertNull(session()->getFlashdata('success'));
            $takeRegistration($falseCommitRedirect, 'Studio.createUnconfirmed');
            $oldInput = session()->getFlashdata('_ci_old_input');
            $this->assertSame([], $oldInput['post'] ?? []);
            $this->assertSame(2, $falseCommitDb->commitCalls);
            $this->assertSame(2, $falseCommitDb->rollbackCalls);

            // 4. Commit throws AND rollback returns false -> uncertain outcome + logs both without raw leak
            $this->clearCapturedLogs();
            $doubleFailDb = $makeQuotaOkDb(['commitThrows' => true, 'rollbackReturn' => false]);
            $instancesRef->setValue(null, ['tests' => $doubleFailDb, 'default' => $doubleFailDb]);
            $controllerDoubleFail = new Patient();
            $mockPatDouble = $this->createMock(PatientModel::class);
            $mockPatDouble->method('emailExistsInClinic')->willReturn(false);
            $mockPatDouble->expects($this->once())->method('insert')->willReturn(707);
            $mockPatDouble->method('getInsertID')->willReturn(707);
            $mockLoggerDouble = $this->createMock(ActivityLogger::class);
            $mockLoggerDouble->expects($this->once())->method('logPatientActivity')->willReturn(901);
            $this->setProtected($controllerDoubleFail, Patient::class, 'patientModel', $mockPatDouble);
            $this->setProtected($controllerDoubleFail, Patient::class, 'activityLogger', $mockLoggerDouble);

            session()->set('ui_locale', 'ar');
            $this->attachRequest($controllerDoubleFail, 'patient/store', $validPost, [], true, 'ar');
            $doubleRes = $controllerDoubleFail->store();
            $doubleJson = json_decode((string) $doubleRes->getBody(), true);
            $this->assertSame(500, $doubleRes->getStatusCode());
            $this->assertFalse($doubleJson['success']);
            $this->assertTrue($doubleJson['uncertain']);
            $this->assertSame(lang('Studio.createUnconfirmed', [], 'ar'), $doubleJson['message']);
            $this->assertArrayNotHasKey('patient_id', $doubleJson);
            $this->assertCapturedLogMatches('error', 'event=PATIENT_CREATE_ROLLBACK_FAILED');
            $this->assertCapturedLogMatches('error', 'event=PATIENT_CREATE_EXCEPTION exception=RuntimeException');
            $this->assertNoSentinelInCapturedLogs(['SENTINEL_COMMIT_FAIL']);

            // 5. A confirmed write must stay confirmed if the optional booking handoff fails.
            foreach ([null, 'patients', 'appointments'] as $failureAt) {
                $this->clearCapturedLogs();
                session()->set('ui_locale', 'en');
                $okDb = $makeQuotaOkDb();
                $instancesRef->setValue(null, ['tests' => $okDb, 'default' => $okDb]);
                $controllerOk = new Patient();
                $mockPatOk = $this->createMock(PatientModel::class);
                $mockPatOk->method('emailExistsInClinic')->willReturn(false);
                $mockPatOk->expects($this->once())->method('insert')->willReturn(707);
                $mockPatOk->method('getInsertID')->willReturn(707);
                $mockLoggerHealthy = $this->createMock(ActivityLogger::class);
                $mockLoggerHealthy->expects($this->once())->method('logPatientActivity')->willReturn(901);
                $this->setProtected($controllerOk, Patient::class, 'patientModel', $mockPatOk);
                $this->setProtected($controllerOk, Patient::class, 'activityLogger', $mockLoggerHealthy);

                $this->attachRequest($controllerOk, 'patient/store', $validPost, [], true, 'en');
                $permissions = $this->createMock(\App\Services\PermissionService::class);
                $checks = [];
                $permissions->expects($this->exactly($failureAt === 'patients' ? 1 : 2))->method('hasPermission')
                    ->willReturnCallback(static function ($actor, $module, $action) use (&$checks, $failureAt) {
                        $checks[] = [$actor, $module, $action];
                        if ($failureAt === $module) {
                            throw new \RuntimeException('SENTINEL_HANDOFF_FAILURE');
                        }
                        return true;
                    });
                $this->setProtected($controllerOk, BaseController::class, 'permissionService', $permissions);
                $okAjax = $controllerOk->store();
                $okJson = json_decode((string) $okAjax->getBody(), true);
                $this->assertTrue($okJson['success']);
                $this->assertSame(707, $okJson['patient_id']);
                $this->assertSame($failureAt === 'patients' ? [[42, 'patients', 'view']]
                    : [[42, 'patients', 'view'], [42, 'appointments', 'create']], $checks);
                $this->assertSame($failureAt === null, $okJson['can_book']);
                $this->assertSame($failureAt === null, $okJson['can_view_patient']);
                $this->assertSame(1, $okDb->commitCalls);
                $this->assertSame(0, $okDb->rollbackCalls);
                $this->assertSame(0, $okDb->transDepth);
                $this->assertFalse(\App\Libraries\BookingPatient::registeredHere(707));
                if ($failureAt !== null) {
                    $this->assertCapturedLogMatches('error', 'event=PATIENT_REGISTRATION_HANDOFF_FAILED');
                }
                $this->assertNoSentinelInCapturedLogs(['SENTINEL_HANDOFF_FAILURE']);
                $this->assertStringNotContainsString('SENTINEL_HANDOFF_FAILURE', $okAjax->getBody());
            }
        } finally {
            $instancesRef->setValue(null, $savedInstances);
        }
    }

    public function testFinancePostCommitAndRbacPresentationCatchesRedactRawExceptionsAndPreserveBehavior(): void
    {
        $sentinels = [
            'SQL_SENTINEL_FIN_RETURN_TO_SECRET',
            'SQL_SENTINEL_FIN_FALLBACK_SECRET',
            'SQL_SENTINEL_FIN_PERM_SECRET',
            'SQL_SENTINEL_RBAC_CHECKER_SECRET',
            'SQL_SENTINEL_VIEW_DB_SECRET',
            'SQL_SENTINEL_VIEW_UNWRAPPED_SECRET',
            'SQL_SENTINEL_VIEW_INIT_SECRET',
            'SECRET_HOST_CRED_9981',
        ];

        // 1. Finance::resolveTransactionReturnTo() and Finance::redirectAfterFinanceStoreCommit()
        $financeController = new class extends \App\Controllers\Finance {
            public function __construct() {}
            public function callRedirectAfterCommit(int $clinicId, int $financeId, ?int $patientId, string $msg)
            {
                return $this->redirectAfterFinanceStoreCommit($clinicId, $financeId, $patientId, $msg);
            }
        };

        $failingPatientModel = new class extends PatientModel {
            public function __construct() {}
            public function where($key = null, $value = null, ?bool $escape = null)
            {
                throw new \RuntimeException('SQL_SENTINEL_FIN_RETURN_TO_SECRET host=SECRET_HOST_CRED_9981');
            }
        };
        $failingPermService = $this->createMock(\App\Services\PermissionService::class);
        $failingPermService->method('hasPermission')->willThrowException(new \RuntimeException('SQL_SENTINEL_FIN_PERM_SECRET'));

        $this->setProtected($financeController, \App\Controllers\Finance::class, 'patientModel', $failingPatientModel);
        $this->setProtected($financeController, \App\Controllers\Finance::class, 'permissionService', $failingPermService);
        $this->attachRequest($financeController, 'finance/store', [
            'return_to' => 'patient/12',
        ]);

        $redirect = $financeController->callRedirectAfterCommit(7, 88, 12, 'Financial transaction has been created successfully!');
        $this->assertInstanceOf(RedirectResponse::class, $redirect);
        $this->assertSame('Financial transaction has been created successfully!', session()->getFlashdata('success'));
        $this->assertStringContainsString('finance/create', (string) $redirect->getHeaderLine('Location'));
        $this->assertNull(session()->getFlashdata('_ci_old_input'));
        $this->assertCapturedLogMatches('warning', 'event=FINANCE_NAV_PERMISSION_CHECK_FAILED module=patients action=view exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs($sentinels);

        // Also exercise resolveTransactionReturnTo DB lookup catch directly
        $this->clearCapturedLogs();
        $permissiveService = $this->createMock(\App\Services\PermissionService::class);
        $permissiveService->method('hasPermission')->willReturn(true);
        $this->setProtected($financeController, \App\Controllers\Finance::class, 'permissionService', $permissiveService);
        $this->attachRequest($financeController, 'finance/store', [
            'return_to' => 'patient/12',
        ]);
        $redirectLookupFail = $financeController->callRedirectAfterCommit(7, 89, 12, 'Financial transaction has been created successfully!');
        $this->assertInstanceOf(RedirectResponse::class, $redirectLookupFail);
        $this->assertSame('Financial transaction has been created successfully!', session()->getFlashdata('success'));
        $this->assertStringContainsString('finance/89', (string) $redirectLookupFail->getHeaderLine('Location'));
        $this->assertCapturedLogMatches('warning', 'event=FINANCE_RETURN_TARGET_LOOKUP_FAILED path=patient/12 exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs($sentinels);

        // 2. PermissionService::createPresentationChecker() catch fails closed and redacts exception message
        $this->clearCapturedLogs();
        $dbFailPerm = $this->createMock(Database::connect()::class);
        $permService = new class($dbFailPerm) extends \App\Services\PermissionService {
            public function __construct($db) { $this->db = $db; }
            public function getUserPermissions($userId)
            {
                throw new \RuntimeException('SQL_SENTINEL_RBAC_CHECKER_SECRET SELECT * FROM users');
            }
        };
        $checker = $permService->createPresentationChecker(42);
        $this->assertFalse($checker('finance', 'view'));
        $this->assertCapturedLogMatches('error', 'event=RBAC_PRESENTATION_CHECKER_FAILED user_id=42 exception=RuntimeException');
        $this->assertNoSentinelInCapturedLogs($sentinels);

        // 3. view_permissions.php catches fail closed and redact exception messages (both unwrapped and DB connect failure)
        $this->clearCapturedLogs();
        $script = tempnam(sys_get_temp_dir(), 'b09_vp_');
        $root = rtrim(ROOTPATH, '/\\');
        $app = rtrim(APPPATH, '/\\');
        $code = <<<'PHP'
<?php
define('HOMEPATH', __ROOT__ . '/');
define('CONFIGPATH', __APP__ . '/Config/');
define('PUBLICPATH', __ROOT__ . '/public/');
define('APPPATH', __APP__ . '/');
define('ROOTPATH', __ROOT__ . '/');
define('SYSTEMPATH', __ROOT__ . '/system/');
define('WRITEPATH', __ROOT__ . '/writable/');
function has_permission($m, $a) { throw new \RuntimeException('SQL_SENTINEL_VIEW_UNWRAPPED_SECRET'); }
require __ROOT__ . '/system/Test/bootstrap.php';
$testLogger = new \CodeIgniter\Test\TestLogger(new \Config\Logger());
\Config\Services::injectMock('logger', $testLogger);
$session = new class {
    public array $store = ['user_id' => 42, 'active_clinic_id' => 7, 'global_mode' => false, 'is_impersonating' => false];
    public function get($k = null) { return $k === null ? $this->store : ($this->store[$k] ?? null); }
};
\Config\Services::injectMock('session', $session);
$viewObj = new class {
    public array $data = [];
    public function getData(): array { return $this->data; }
    public function setVar(string $k, $v): void { $this->data[$k] = $v; }
};
// Unwrapped check failure
$fn1 = \Closure::bind(function() { include APPPATH . 'Views/layouts/partials/view_permissions.php'; }, $viewObj);
$fn1();
$unwrappedRes = ($viewObj->data['v4Can'])('patients', 'view');

// Wrapped scope with failing DB connection
$instancesProp = new \ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances');
$instancesProp->setValue(null, []);
$dbConfig = config('Database');
$dbConfig->defaultGroup = 'SQL_SENTINEL_VIEW_DB_SECRET_GROUP';
$dbConfig->tests = ['DBDriver' => 'Invalid_SQL_SENTINEL_VIEW_DB_SECRET'];
$scope = new \App\Libraries\ViewPermissionScope();
$scope->active = true;
$scope->rendererId = spl_object_id($viewObj);
$viewObj->data = ['v4PermissionScope' => $scope];
$fn2 = \Closure::bind(function() { include APPPATH . 'Views/layouts/partials/view_permissions.php'; }, $viewObj);
$fn2();
$wrappedDbFailRes = ($viewObj->data['v4Can'])('patients', 'view');

$opLogs = (new \ReflectionProperty(\CodeIgniter\Test\TestLogger::class, 'op_logs'))->getValue(null);
$messages = array_map(static fn ($e) => (string) ($e['message'] ?? ''), is_array($opLogs) ? $opLogs : []);
echo "\n__B09_JSON__:" . json_encode(['unwrappedRes' => $unwrappedRes, 'wrappedDbFailRes' => $wrappedDbFailRes, 'logs' => $messages]) . "\n";
PHP;
        file_put_contents($script, str_replace(['__ROOT__', '__APP__'], [var_export($root, true), var_export($app, true)], $code));
        try {
            $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            $this->assertSame(0, $exit, "Subprocess failed: {$stderr}\n{$stdout}");
            $pos = strpos((string) $stdout, '__B09_JSON__:');
            $this->assertNotFalse($pos, "Missing JSON marker in stdout: {$stdout} stderr: {$stderr}");
            $decoded = json_decode(trim(substr((string) $stdout, $pos + strlen('__B09_JSON__:'))), true);
            $this->assertIsArray($decoded, "Failed decoding JSON: {$stdout}");
            $this->assertFalse($decoded['unwrappedRes']);
            $this->assertFalse($decoded['wrappedDbFailRes']);
            $joined = implode("\n", $decoded['logs']);
            $this->assertStringContainsString('event=RBAC_VIEW_UNWRAPPED_CHECK_FAILED', $joined);
            $this->assertStringContainsString('event=RBAC_VIEW_DB_CONNECT_FAILED', $joined);
            foreach ($sentinels as $s) {
                $this->assertStringNotContainsString($s, $joined);
            }
        } finally {
            @unlink($script);
        }
    }
}
