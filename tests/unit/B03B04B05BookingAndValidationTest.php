<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Appointment;
use App\Controllers\BaseController;
use App\Controllers\Patient;
use App\Libraries\ApiRuntimeContext;
use App\Libraries\AppointmentEditReview;
use App\Libraries\FormRetry;
use App\Libraries\PatientProfileReview;
use App\Models\AppointmentModel;
use App\Models\PatientModel;
use App\Services\ActivityLogger;
use App\Services\AppointmentSchedulingService;
use App\Services\AppointmentSlotEditContext;
use App\Services\ClinicSchedulingSettings;
use App\Services\NavigationService;
use App\Services\ProviderDirectoryService;
use App\Services\SettingsService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;

/**
 * DB-free tests for B03 edit-proof transport/fail-closed checks, B04 view/validation
 * serialization & normalization, and B05 legacy resource advice parity.
 */
final class B03B04B05BookingAndValidationTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ApiRuntimeContext::clear();
        Time::setTestNow('2026-12-01 08:00:00', 'UTC');
        Services::resetSingle('request');
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        Services::resetSingle('validation');
        Services::resetSingle('settings');
        Services::resetSingle('navigation');

        $mockSettings = $this->createMock(SettingsService::class);
        $mockSettings->method('getTimezone')->willReturn('UTC');
        $mockSettings->method('getClinicInfo')->willReturn(['name' => 'Clinic Test', 'logo_path' => '']);
        $mockSettings->method('get')->willReturnCallback(
            static fn (string $key, $default = null) => match ($key) {
                'ui_language' => 'en',
                'date_format' => 'Y-m-d',
                'appointment_duration' => 30,
                default => $default,
            }
        );
        Services::injectMock('settings', $mockSettings);

        $mockNav = $this->createMock(NavigationService::class);
        $mockNav->method('shouldSkip')->willReturn(true);
        Services::injectMock('navigation', $mockNav);

        session()->set([
            'user_id' => 42,
            'active_clinic_id' => 7,
            'global_mode' => false,
            'ui_locale' => 'en',
        ]);
    }

    protected function tearDown(): void
    {
        ApiRuntimeContext::clear();
        Time::setTestNow();
        $_POST = [];
        $_GET = [];
        Services::superglobals()->setPostArray([]);
        Services::superglobals()->setGetArray([]);
        session()->destroy();
        Services::resetSingle('request');
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        Services::resetSingle('validation');
        Services::resetSingle('settings');
        Services::resetSingle('navigation');
        parent::tearDown();
    }

    private function setProtected(object $target, string $className, string $property, $value): void
    {
        $ref = new \ReflectionProperty($className, $property);
        $ref->setValue($target, $value);
    }

    private function attachRequest(object $controller, string $path, array $post = [], array $get = [], bool $isAjax = false, string $locale = 'en'): IncomingRequest
    {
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
                if (is_array($index)) {
                    $values = [];
                    foreach ($index as $key) {
                        $values[$key] = $this->postData[$key] ?? null;
                    }
                    return $values;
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

        $request->ajaxFlag = $isAjax;
        $request->postData = $post;
        $request->getData = $get;
        $request->setLocale($locale);
        Services::language()->setLocale($locale);
        session()->set('ui_locale', $locale);
        $mockSettings = $this->createMock(SettingsService::class);
        $mockSettings->method('getTimezone')->willReturn('UTC');
        $mockSettings->method('getClinicInfo')->willReturn(['name' => 'Clinic Test', 'logo_path' => '']);
        $mockSettings->method('get')->willReturnCallback(
            static fn (string $key, $default = null) => match ($key) {
                'ui_language' => $locale,
                'date_format' => 'Y-m-d',
                'appointment_duration' => 30,
                default => $default,
            }
        );
        Services::injectMock('settings', $mockSettings);
        $request->setHeader('Referer', 'http://localhost/' . ltrim($path, '/'));

        Services::resetSingle('redirectresponse');
        $_POST = $post;
        $_GET = $get;
        Services::superglobals()->setPostArray($post);
        Services::superglobals()->setGetArray($get);
        Services::injectMock('request', $request);
        $response = new Response($appConfig);
        $controller->initController($request, $response, Services::logger());

        $mockIonAuth = new class {
            public function loggedIn(): bool
            {
                return true;
            }

            public function getUserId(): int
            {
                return 42;
            }

            public function user(): object
            {
                return new class {
                    public function row(): object
                    {
                        return (object) ['id' => 42, 'first_name' => 'Test', 'last_name' => 'Operator'];
                    }
                };
            }
        };
        $this->setProtected($controller, BaseController::class, 'ionAuth', $mockIonAuth);

        return $request;
    }

    private function editRetryToken(RedirectResponse $response, string $path): string
    {
        $location = $response->getHeaderLine('Location');
        $this->assertStringEndsWith('/' . $path, parse_url($location, PHP_URL_PATH));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame(['retry'], array_keys($params));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $params['retry']);
        $this->assertNull(session('validation'));
        // Session::get() without a key excludes the retry tempdata and flashdata.
        $this->assertIsString(serialize($_SESSION));
        return $params['retry'];
    }

    private function appointmentValidationRetry(RedirectResponse $response, array $appointment): array
    {
        $path = 'appointment/' . $appointment['id'] . '/edit';
        $token = $this->editRetryToken($response, $path);
        $revision = AppointmentEditReview::revision($appointment);
        $retry = FormRetry::take(session(), $path, $token,
            review: static fn(array $data) => AppointmentEditReview::recover($data, $revision, true, null));
        $this->assertSame($revision, $retry['reviewed']);
        $this->assertSame('UI.validationReviewHighlightedFields', $retry['message']);
        $this->assertArrayNotHasKey('patient_id', $retry['draft']);
        return $retry;
    }

    private function buildInMemorySchedulingDb(array $settingsRows, array $appointmentRows, array $patientRows = [['id' => 5, 'clinic_id' => 7, 'status' => 'active']]): BaseConnection
    {
        $db = $this->createMock(BaseConnection::class);
        $db->method('query')->willReturnCallback(function (string $sql, array $binds = []) use ($patientRows) {
            if (str_contains($sql, 'FROM patients')) {
                $pid = (int) ($binds[0] ?? 0);
                $cid = (int) ($binds[1] ?? 0);
                $match = null;
                foreach ($patientRows as $row) {
                    if ((int) ($row['id'] ?? 0) === $pid && (int) ($row['clinic_id'] ?? 0) === $cid) {
                        $match = $row;
                        break;
                    }
                }
                return new class($match) {
                    private ?array $row;
                    public function __construct(?array $row) { $this->row = $row; }
                    public function getRowArray(): ?array { return $this->row; }
                    public function getRow($column = 0) { return is_string($column) ? ($this->row[$column] ?? null) : $this->row; }
                };
            }
            return new class {
                public function getRowArray(): ?array { return ['c' => 0]; }
                public function getRow($column = 0) { return $column === 'c' ? 0 : ['c' => 0]; }
            };
        });
        $db->method('table')->willReturnCallback(function (string $table) use ($settingsRows, $appointmentRows) {
            return new class($table, $settingsRows, $appointmentRows) {
                private string $table;
                private array $settingsRows;
                private array $appointmentRows;
                private array $wheres = [];

                public function __construct(string $table, array $settingsRows, array $appointmentRows)
                {
                    $this->table = $table;
                    $this->settingsRows = $settingsRows;
                    $this->appointmentRows = $appointmentRows;
                }

                public function select($select = '*', ?bool $escape = null) { return $this; }
                public function where($key, $value = null, ?bool $escape = null)
                {
                    if (is_array($key)) {
                        foreach ($key as $k => $v) {
                            $this->wheres[] = [$k, $v];
                        }
                    } else {
                        $this->wheres[] = [$key, $value];
                    }
                    return $this;
                }
                public function whereNotIn(string $key, array $values)
                {
                    $this->wheres[] = [$key . '__not_in', $values];
                    return $this;
                }

                public function get()
                {
                    $rows = $this->table === 'settings' ? $this->settingsRows : $this->appointmentRows;
                    $filtered = array_values(array_filter($rows, function (array $row): bool {
                        foreach ($this->wheres as [$key, $val]) {
                            if (str_ends_with((string) $key, '__not_in')) {
                                $col = substr((string) $key, 0, -8);
                                if (in_array($row[$col] ?? null, $val, true)) {
                                    return false;
                                }
                                continue;
                            }
                            if ($key === 'id !=') {
                                if ((int) ($row['id'] ?? 0) === (int) $val) {
                                    return false;
                                }
                                continue;
                            }
                            if (($row[$key] ?? null) !== $val) {
                                return false;
                            }
                        }
                        return true;
                    }));

                    return new class($filtered) {
                        private array $rows;
                        public function __construct(array $rows) { $this->rows = $rows; }
                        public function getRowArray(): ?array { return $this->rows[0] ?? null; }
                        public function getResultArray(): array { return $this->rows; }
                    };
                }
            };
        });

        return $db;
    }

    private function legacySettingsRows(array $chairs = ['Chair 1', 'Chair 2'], int $count = 2): array
    {
        return [
            ['clinic_id' => 7, 'setting_key' => 'timezone', 'setting_value' => 'UTC', 'setting_type' => 'string'],
            ['clinic_id' => 7, 'setting_key' => 'dynamic_doctor_scheduling_enabled', 'setting_value' => '0', 'setting_type' => 'boolean'],
            ['clinic_id' => 7, 'setting_key' => 'working_hours_start', 'setting_value' => '09:00', 'setting_type' => 'string'],
            ['clinic_id' => 7, 'setting_key' => 'working_hours_end', 'setting_value' => '17:00', 'setting_type' => 'string'],
            ['clinic_id' => 7, 'setting_key' => 'working_days', 'setting_value' => json_encode(['monday', 'tuesday', 'wednesday', 'thursday', 'friday']), 'setting_type' => 'json'],
            ['clinic_id' => null, 'setting_key' => 'default_booking_chair_max', 'setting_value' => '3', 'setting_type' => 'number'],
            ['clinic_id' => 7, 'setting_key' => 'booking_chair_count', 'setting_value' => (string) $count, 'setting_type' => 'number'],
            ['clinic_id' => 7, 'setting_key' => 'booking_chair_names', 'setting_value' => json_encode($chairs), 'setting_type' => 'json'],
        ];
    }

    public function testEditContextFailsClosedOnBearerForeignClinicGlobalModeAndMalformedTokens(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $context = new AppointmentSlotEditContext($db);
        $token = str_repeat('a', 64);

        session()->set('appointment_slot_edit_contexts', [
            '7:12' => [
                'actor_id' => 42,
                'expires_at' => time() + 600,
                'digest' => hash('sha256', $token),
            ],
        ]);

        // Malformed / missing / wrong-length tokens fail closed
        $this->assertNull($context->resolve(7, 12, null));
        $this->assertNull($context->resolve(7, 12, 'short'));
        $this->assertNull($context->resolve(7, null, $token));
        $this->assertNull($context->resolve(7, 0, $token));

        // Foreign clinic fails closed
        $this->assertNull($context->resolve(8, 12, $token));

        // Global mode fails closed
        session()->set('global_mode', true);
        $this->assertNull($context->resolve(7, 12, $token));
        session()->set('global_mode', false);

        // Public Bearer request cannot borrow browser session edit proof
        ApiRuntimeContext::setUserId(42);
        ApiRuntimeContext::setClinicId(7);
        $this->assertNull($context->resolve(7, 12, $token));
        ApiRuntimeContext::clear();
    }

    public function testHistoricalBookingsConsumeOnlySimultaneousCapacityAndKeepKnownLocks(): void
    {
        $unknown = ['appointment_time' => '10:00:00', 'duration' => 30, 'provider_user_id' => null, 'room_id' => null];
        $busy = static fn(array $rows, int $capacity) => \App\Services\ClinicScheduleAvailabilityService::conflicts(
            $rows, '2026-12-07', '10:00', 60, new \DateTimeZone('UTC'), 7, 10, $capacity
        );
        self::assertTrue($busy([$unknown], 1));
        self::assertFalse($busy([$unknown], 2));
        self::assertTrue($busy([$unknown, $unknown], 2));
        self::assertFalse($busy([$unknown, array_replace($unknown, ['appointment_time' => '10:30'])], 2));
        self::assertTrue($busy([array_replace($unknown, ['provider_user_id' => 7])], 3));
        self::assertTrue($busy([array_replace($unknown, ['room_id' => 10])], 3));
        self::assertFalse($busy([array_replace($unknown, ['appointment_time' => '09:30'])], 1));
        self::assertTrue($busy([array_replace($unknown, ['duration' => 0])], 2));
    }

    public function testControllerGetAvailableTimeSlotsRejectsForgedAndArrayChairWith422(): void
    {
        $db = $this->buildInMemorySchedulingDb($this->legacySettingsRows(['Chair 1', 'Chair 2'], 2), []);
        $directory = $this->createMock(ProviderDirectoryService::class);
        $scheduling = new AppointmentSchedulingService($db, directoryService: $directory);

        $controller = (new \ReflectionClass(Appointment::class))->newInstanceWithoutConstructor();
        $this->setProtected($controller, Appointment::class, 'db', $db);
        $this->setProtected($controller, Appointment::class, 'providerDirectoryService', $directory);
        $this->setProtected($controller, Appointment::class, 'schedulingService', $scheduling);

        foreach (['Forged Chair', ['Chair 1']] as $badChair) {
            $this->attachRequest($controller, 'appointment/available-time-slots', [], [
                'date' => '2026-12-07',
                'duration' => '30',
                'chair_name' => $badChair,
            ]);
            $response = $controller->getAvailableTimeSlots();
            $this->assertSame(422, $response->getStatusCode());
            $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('INVALID_CHAIR', $body['code'] ?? null);
        }
    }

    public function testNonAjaxStoreAndUpdateFlashSerializableErrorsWithoutClosureCrash(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $directory = $this->createMock(ProviderDirectoryService::class);

        $appointmentModel = $this->createMock(AppointmentModel::class);
        $appointment = [
            'id' => 15,
            'clinic_id' => 7,
            'patient_id' => 5,
            'status' => 'scheduled',
        ];
        $appointmentModel->method('findByClinic')->with(7, 15)->willReturn($appointment);

        $scheduling = $this->createMock(AppointmentSchedulingService::class);
        $scheduling->expects($this->never())->method('createForClinic');
        $scheduling->expects($this->never())->method('updateForClinic');

        $controller = (new \ReflectionClass(Appointment::class))->newInstanceWithoutConstructor();
        $this->setProtected($controller, Appointment::class, 'db', $db);
        $this->setProtected($controller, Appointment::class, 'appointmentModel', $appointmentModel);
        $this->setProtected($controller, Appointment::class, 'providerDirectoryService', $directory);
        $this->setProtected($controller, Appointment::class, 'schedulingService', $scheduling);

        // 1. Non-AJAX full-page store validation failure
        $this->attachRequest($controller, 'appointment/store', [
            'patient_id' => '5',
            'appointment_date' => '2026-12-07',
            'duration' => '30',
            'notes' => 'Keep this note',
        ]);
        $storeResp = $controller->store();
        $this->assertInstanceOf(RedirectResponse::class, $storeResp);
        $createToken = $this->editRetryToken($storeResp, 'appointment/create');
        $this->assertNull(session('errors'));
        $this->assertNull(session('_ci_old_input'));

        // 2. Non-AJAX quick modal store validation failure
        Services::resetSingle('validation');
        $this->attachRequest($controller, 'appointment/store', [
            'source_modal' => 'appointment_quick_create',
            'return_to' => 'appointments',
            'patient_id' => '5',
            'appointment_date' => '2026-12-07',
            'duration' => '30',
            'appointment_time' => '10:00:00',
            'notes' => 'Modal note',
        ]);
        $modalResp = $controller->store();
        $this->assertInstanceOf(RedirectResponse::class, $modalResp);
        $modalToken = $this->editRetryToken($modalResp, 'appointment/create');
        $this->assertNotSame($createToken, $modalToken);
        $this->assertNull(session('errors'));
        $this->assertNull(session('_ci_old_input'));

        $create = FormRetry::take(session(), 'appointment/create', $createToken);
        $this->assertArrayHasKey('appointment_time', $create['errors']);
        $this->assertSame('Keep this note', $create['draft']['notes']);

        // A new drawer cannot inherit either submission.
        $formHtml = view('appointment/partials/form_fields', [
            'clinic_today' => '2026-12-01',
            'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => [['user_id' => 11, 'name' => 'Dr. One']], 'rooms' => [['id' => 31, 'name' => 'Room one']]],
        ]);
        $this->assertStringContainsString('data-contextual-appointment-form', $formHtml);
        $this->assertStringNotContainsString('data-prefill-appointment-time', $formHtml);
        $this->assertStringNotContainsString('aria-invalid="true"', $formHtml);
        $this->assertStringNotContainsString('Modal note', $formHtml);

        $studioEditHtml = view('appointment/partials/studio_booking_fields', [
            'clinic_today' => '2026-12-01',
            'editing' => true,
            'appointment' => [
                'id' => 15,
                'patient_id' => 5,
                'appointment_date' => '2026-12-07',
                'appointment_time' => '10:00:00',
                'duration' => 30,
                'appointment_type' => 'consultation',
                'provider_user_id' => 11,
                'chair_name' => 'Dr. One',
                'notes' => 'Edit note',
            ],
            'slot_edit_context' => str_repeat('a', 64),
            'is_reschedulable' => true,
            'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => [['user_id' => 11, 'name' => 'Dr. One']], 'rooms' => [['id' => 31, 'name' => 'Room one']]],
            'errors' => ['duration' => 'Duration invalid'],
        ]);
        $this->assertSame(1, preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/', $studioEditHtml, $cfgMatch));
        $cfg = json_decode($cfgMatch[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(str_repeat('a', 64), $cfg['slotEditContext']);
        $this->assertTrue($cfg['reschedulable']);
        $this->assertSame('10:00', $cfg['originalTime']);
        $this->assertSame('10:00', $cfg['selectedTime']);

        // Create view config omits slotEditContext even if slot_edit_context variable is accidentally passed
        $studioCreateHtml = view('appointment/partials/studio_booking_fields', [
            'clinic_today' => '2026-12-01',
            'editing' => false,
            'slot_edit_context' => str_repeat('a', 64),
            'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => [['user_id' => 11, 'name' => 'Dr. One']], 'rooms' => [['id' => 31, 'name' => 'Room one']]],
        ]);
        $this->assertSame(1, preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/', $studioCreateHtml, $createMatch));
        $createCfg = json_decode($createMatch[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($createCfg['slotEditContext']);
        $this->assertFalse($createCfg['reschedulable']);

        // 3. A rejected edit must leave the quick-create tab's errors and input alone.
        Services::resetSingle('validation');
        $this->attachRequest($controller, 'appointment/15/update', [
            'record_revision' => AppointmentEditReview::revision($appointment),
            'patient_id' => '5',
            'appointment_date' => '2026-12-07',
            'duration' => '0',
            'appointment_type' => 'consultation',
            'notes' => 'Edit note',
        ]);
        $updateResp = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $updateResp);
        $retry = $this->appointmentValidationRetry($updateResp, $appointment);
        $this->assertArrayHasKey('appointment_time', $retry['errors']);
        $this->assertArrayHasKey('duration', $retry['errors']);
        $this->assertSame('Edit note', $retry['draft']['notes']);
        $modal = FormRetry::take(session(), 'appointment/create', $modalToken);
        $this->assertArrayHasKey('appointment_type', $modal['errors']);
        $this->assertSame('UI.validationReviewHighlightedFields', $modal['message']);
        $this->assertSame('Modal note', $modal['draft']['notes']);
        $this->assertSame('10:00:00', $modal['draft']['appointment_time']);
        $this->assertSame('appointments', $modal['context']['return_to']);
        $this->assertArrayNotHasKey('source_modal', $modal['draft']);
        $this->assertNull(session('errors'));
        $this->assertNull(session('_ci_old_input'));
    }

    public function testLockedLegacyEmptyAndNullChairUpdateAllowsNotesOnlyAndRejectsUnlockedOrForeign(): void
    {
        $db = $this->buildInMemorySchedulingDb($this->legacySettingsRows(['Chair 1', 'Chair 2'], 2), []);
        $directory = $this->createMock(ProviderDirectoryService::class);

        $lockedHtml = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOTPATH . 'tests/_support/fixtures/BookingPresenter.php') . ' en edit-locked-legacy-empty');
        $this->assertDoesNotMatchRegularExpression('/<input type="hidden" name="chair_name"/', $lockedHtml);
        $this->assertDoesNotMatchRegularExpression('/<input type="hidden" name="provider_user_id"/', $lockedHtml);

        foreach ([null, ''] as $storedChair) {

            $lockedAppointment = [
                'id' => 15,
                'clinic_id' => 7,
                'patient_id' => 5,
                'appointment_date' => '2026-11-15',
                'appointment_time' => '10:00:00',
                'duration' => 30,
                'appointment_type' => 'consultation',
                'chair_name' => $storedChair,
                'provider_user_id' => null,
                'status' => 'completed',
            ];

            $appointmentModel = $this->createMock(AppointmentModel::class);
            $appointmentModel->method('findByClinic')->willReturnMap([
                [7, 15, $lockedAppointment],
                [7, 99, null],
            ]);

            $captured = null;
            $scheduling = $this->createMock(AppointmentSchedulingService::class);
            $scheduling->expects($this->once())
                ->method('updateForClinic')
                ->with(7, 15, $this->isType('array'), 42, 'session', AppointmentEditReview::revision($lockedAppointment))
                ->willReturnCallback(function (int $clinicId, int $id, array $data, int $actorId, string $ctx) use (&$captured) {
                    $captured = [$clinicId, $id, $data, $actorId, $ctx];
                    return ['success' => true, 'code' => 'UPDATED', 'message' => 'Updated', 'appointment' => ['id' => $id]];
                });

            $controller = (new \ReflectionClass(Appointment::class))->newInstanceWithoutConstructor();
            $this->setProtected($controller, Appointment::class, 'db', $db);
            $this->setProtected($controller, Appointment::class, 'appointmentModel', $appointmentModel);
            $this->setProtected($controller, Appointment::class, 'providerDirectoryService', $directory);
            $this->setProtected($controller, Appointment::class, 'schedulingService', $scheduling);

            Services::resetSingle('validation');
            $this->attachRequest($controller, 'appointment/15/update', [
                'record_revision' => AppointmentEditReview::revision($lockedAppointment),
                'patient_id' => '5',
                'appointment_date' => '2026-11-15',
                'appointment_time' => '10:00',
                'duration' => '30',
                'appointment_type' => 'consultation',
                'chair_name' => '',
                'notes' => 'Updated clinical note',
            ]);
            $resp = $controller->update(15);
            $this->assertInstanceOf(RedirectResponse::class, $resp);
            $this->assertNotNull($captured);
            $this->assertSame('', $captured[2]['chair_name']);
            $this->assertArrayNotHasKey('provider_user_id', $captured[2]);
            $this->assertSame('Updated clinical note', $captured[2]['notes']);
        }

        // Negative 1: Malformed doctor identity must fail before scheduling
        $unlockedAppointment = [
            'id' => 16,
            'clinic_id' => 7,
            'patient_id' => 5,
            'appointment_date' => '2026-12-07',
            'appointment_time' => '10:00:00',
            'duration' => 30,
            'appointment_type' => 'consultation',
            'chair_name' => '',
            'provider_user_id' => null,
            'status' => 'scheduled',
        ];
        $appointmentModel2 = $this->createMock(AppointmentModel::class);
        $appointmentModel2->method('findByClinic')->willReturnMap([
            [7, 16, $unlockedAppointment],
            [7, 99, null],
        ]);
        $schedulingNever = $this->createMock(AppointmentSchedulingService::class);
        $schedulingNever->expects($this->never())->method('updateForClinic');

        $controller2 = (new \ReflectionClass(Appointment::class))->newInstanceWithoutConstructor();
        $this->setProtected($controller2, Appointment::class, 'db', $db);
        $this->setProtected($controller2, Appointment::class, 'appointmentModel', $appointmentModel2);
        $this->setProtected($controller2, Appointment::class, 'providerDirectoryService', $directory);
        $this->setProtected($controller2, Appointment::class, 'schedulingService', $schedulingNever);

        Services::resetSingle('validation');
        $this->attachRequest($controller2, 'appointment/16/update', [
            'record_revision' => AppointmentEditReview::revision($unlockedAppointment),
            'patient_id' => '5',
            'appointment_date' => '2026-12-07',
            'appointment_time' => '10:00',
            'duration' => '30',
            'appointment_type' => 'consultation',
            'chair_name' => '',
            'provider_user_id' => 'invalid',
            'notes' => 'Should fail with malformed doctor ID',
        ]);
        $failResp = $controller2->update(16);
        $this->assertInstanceOf(RedirectResponse::class, $failResp);
        $retry = $this->appointmentValidationRetry($failResp, $unlockedAppointment);
        $this->assertArrayHasKey('provider_user_id', $retry['errors']);
        $this->assertSame('invalid', $retry['draft']['provider_user_id']);
        $this->assertNull(session('errors'));

        // Negative 2: Cross-clinic appointment fails closed with PageNotFoundException
        $this->attachRequest($controller2, 'appointment/99/update', ['notes' => 'Cross clinic']);
        try {
            $controller2->update(99);
            $this->fail('Expected PageNotFoundException for foreign-clinic appointment');
        } catch (PageNotFoundException $e) {
            $this->assertStringContainsString('Appointment not found', $e->getMessage());
        }

        // Negative 3: Missing clinic context redirects to clinic selector
        session()->remove('active_clinic_id');
        $noClinicResp = $controller2->update(16);
        $this->assertInstanceOf(RedirectResponse::class, $noClinicResp);
        $this->assertStringContainsString('clinic/select', (string) $noClinicResp->getHeaderLine('Location'));
    }

    private function patientEditor(PatientModel $model): Patient
    {
        return new class($model, $this->createMock(ActivityLogger::class)) extends Patient {
            public array $retry;

            public function __construct(PatientModel $model, ActivityLogger $logger)
            {
                $this->patientModel = $model;
                $this->activityLogger = $logger;
            }

            protected function view(string $name, array $data = [], array $options = []): string
            {
                $this->retry = $data['retry'];
                return view('patient/partials/studio_create_fields', [
                    'studioEditing' => true,
                    'ignoreOldInput' => true,
                    'studioPatient' => $this->retry['draft'] + $data['patient'],
                    'studioFormErrors' => $this->retry['errors'],
                    'is_rtl' => $this->request->getLocale() === 'ar',
                ]);
            }
        };
    }

    private function openPatientRetry(Patient $controller, RedirectResponse $response, string $revision, string $locale = 'en'): array
    {
        $path = 'patient/15/edit';
        $token = $this->editRetryToken($response, $path);
        $this->attachRequest($controller, $path, [], ['retry' => $token], false, $locale);
        $html = $controller->edit(15);
        $retry = $controller->retry;
        $this->assertSame($revision, $retry['reviewed']);
        $this->assertSame($locale, $retry['locale']);
        $this->assertNotSame($token, $retry['languageRetry']);
        $this->assertArrayNotHasKey('record_revision', $retry['draft']);
        return [$retry, $html];
    }

    public function testPatientUpdateAndStoreFlashSerializableErrorsAndViewsConsumeThem(): void
    {
        // Confirm Closure-based validation rules cannot be serialized if flashed directly
        $validatorWithClosure = Services::validation(null, false);
        $validatorWithClosure->setRules([
            'custom' => ['rules' => [static fn ($v): bool => false]],
        ]);
        $validatorWithClosure->run(['custom' => 'x']);
        $closureSerializationFailed = false;
        try {
            serialize($validatorWithClosure);
        } catch (\Throwable $e) {
            $closureSerializationFailed = true;
        }
        $this->assertTrue($closureSerializationFailed, 'Flashing Validation object with Closure rules must throw on session serialization.');

        $existingPatient = [
            'id' => 15,
            'clinic_id' => 7,
            'patient_id' => 'PAT-15',
            'first_name' => 'Dana',
            'last_name' => 'Ali',
            'phone' => '0599123456',
            'email' => 'dana@clinic.test',
            'date_of_birth' => '1992-05-01',
            'gender' => 'female',
        ];

        $patientModel = $this->createMock(PatientModel::class);
        $patientModel->method('findByClinic')->willReturnMap([
            [7, 15, $existingPatient],
            [7, 99, null],
        ]);
        $patientModel->method('emailExistsInClinic')->willReturnCallback(
            static fn (?string $email, int $clinicId, ?int $excludeId = null): bool => $email === 'taken@clinic.test'
        );
        $patientModel->expects($this->never())->method('update');

        $controller = $this->patientEditor($patientModel);
        $revision = PatientProfileReview::revision($existingPatient);

        // 1. Only the redirected editor receives the serializable field errors.
        Services::resetSingle('validation');
        $this->attachRequest($controller, 'patient/15/update', [
            'record_revision' => $revision,
            'first_name' => 'D',
            'last_name' => 'Ali',
            'phone' => 'bad',
            'email' => 'not-an-email',
            'date_of_birth' => '1992-05-01',
            'gender' => 'female',
        ]);
        $resp = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $resp);
        $this->assertNull(session('errors'));
        $this->assertNull(session('_ci_old_input'));
        [$retry, $studioEditFields] = $this->openPatientRetry($controller, $resp, $revision);
        $this->assertSame('UI.validationReviewHighlightedFields', $retry['message']);
        $errors = $retry['errors'];
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('first_name', $errors);
        $this->assertArrayHasKey('phone', $errors);
        $this->assertArrayHasKey('email', $errors);
        $this->assertIsString(serialize(session()->get()));

        // Verify patient/partials/studio_create_fields consumes serializable $studioFormErrors in edit mode
        $this->assertStringContainsString('value="bad"', $studioEditFields);
        $this->assertStringContainsString('id="phone-error"', $studioEditFields);
        $this->assertStringContainsString('id="email-error"', $studioEditFields);
        $this->assertStringContainsString('aria-invalid="true"', $studioEditFields);

        // 2. Duplicate email retains only the email error on this retry.
        Services::resetSingle('validation');
        $this->attachRequest($controller, 'patient/15/update', [
            'record_revision' => $revision,
            'first_name' => 'Dana',
            'last_name' => 'Ali',
            'phone' => '0599123456',
            'email' => 'taken@clinic.test',
            'date_of_birth' => '1992-05-01',
            'gender' => 'female',
        ]);
        $dupResp = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $dupResp);
        [$duplicate] = $this->openPatientRetry($controller, $dupResp, $revision);
        $this->assertSame('UI.patientEmailInClinic', $duplicate['message']);
        $this->assertSame(['email' => lang('UI.patientEmailInClinic')], $duplicate['errors']);
        $this->assertSame('taken@clinic.test', $duplicate['draft']['email']);
        $this->assertIsString(serialize(session()->get()));

        // Switching languages in the first tab must still recover its own draft.
        Services::resetSingle('validation');
        $this->attachRequest($controller, 'patient/15/edit', [], ['retry' => $retry['languageRetry']], false, 'ar');
        $translated = $controller->edit(15);
        $this->assertSame($retry['draft'], $controller->retry['draft']);
        $this->assertSame(lang('UI.patientValidationPhoneFormat', [], 'ar'), $controller->retry['errors']['phone']);
        $this->assertStringContainsString('value="bad"', $translated);
        $this->assertStringNotContainsString(esc('taken@clinic.test', 'attr'), $translated);

        // 3. Verify patient/partials/create_form_fields consumes serializable errors array without Validation object
        $quickCreateFields = view('patient/partials/create_form_fields', [
            'validation' => null,
            'errors' => [
                'phone' => 'Phone invalid',
                'email' => 'Email invalid',
            ],
            'is_rtl' => false,
        ]);
        $this->assertStringContainsString('Phone invalid', $quickCreateFields);
        $this->assertStringContainsString('Email invalid', $quickCreateFields);
        $this->assertStringContainsString('border-red-500', $quickCreateFields);
        $this->assertStringContainsString('aria-invalid="true"', $quickCreateFields);

        // 4. Security failure cases: foreign clinic patient -> 404; missing clinic -> redirect /clinic/select
        $this->attachRequest($controller, 'patient/99/update', ['first_name' => 'Dana']);
        try {
            $controller->update(99);
            $this->fail('Expected PageNotFoundException for foreign-clinic patient');
        } catch (PageNotFoundException $e) {
            $this->assertStringContainsString('Patient not found', $e->getMessage());
        }

        session()->remove('active_clinic_id');
        $noClinicResp = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $noClinicResp);
        $this->assertStringContainsString('clinic/select', (string) $noClinicResp->getHeaderLine('Location'));
    }

    public function testPatientRetryRefusesAnotherRecordAndDropsDraftAfterConcurrentEdit(): void
    {
        $patient = [
            'id' => 15, 'clinic_id' => 7, 'first_name' => 'Dana', 'last_name' => 'Ali',
            'phone' => '0599123456', 'date_of_birth' => '1992-05-01', 'gender' => 'female',
        ];
        $model = $this->createMock(PatientModel::class);
        $model->expects($this->never())->method('update');
        $model->method('findByClinic')->willReturnCallback(static function ($clinic, $id) use (&$patient) {
            self::assertSame(7, $clinic);
            return ['id' => $id] + $patient;
        });
        $controller = $this->patientEditor($model);
        $this->attachRequest($controller, 'patient/15/update', [
            'record_revision' => PatientProfileReview::revision($patient),
            'phone' => 'bad',
        ] + $patient);
        $token = $this->editRetryToken($controller->update(15), 'patient/15/edit');
        $this->attachRequest($controller, 'patient/16/edit', [], ['retry' => $token]);
        try {
            $controller->edit(16);
            $this->fail('Another patient must not receive this retry.');
        } catch (PageNotFoundException) {
            // The intended editor can still use its token, subject to the latest revision.
        }
        $patient['phone'] = '0599000000';
        $this->attachRequest($controller, 'patient/15/edit', [], ['retry' => $token]);
        $html = $controller->edit(15);
        $this->assertSame('PatientProfile.changed', $controller->retry['message']);
        $this->assertSame([], $controller->retry['draft']);
        $this->assertSame([], $controller->retry['errors']);
        $this->assertStringContainsString('value="0599000000"', $html);
        $this->assertStringNotContainsString('value="bad"', $html);
        $this->expectException(PageNotFoundException::class);
        $controller->edit(15);
    }

    public function testPatientStoreAndUpdateValidationLocalizationAndStudioRenderingEnAr(): void
    {
        $existingPatient = [
            'id' => 15,
            'clinic_id' => 7,
            'patient_id' => 'PAT-0015',
            'first_name' => 'Dana',
            'last_name' => 'Ali',
            'phone' => '0599123456',
            'email' => 'dana@clinic.test',
            'date_of_birth' => '1992-05-01',
            'gender' => 'female',
        ];

        $patientModel = $this->createMock(PatientModel::class);
        $patientModel->method('findByClinic')->willReturn($existingPatient);
        $patientModel->method('emailExistsInClinic')->willReturnCallback(
            static fn (?string $email, int $clinicId, ?int $excludeId = null): bool => $email === 'taken@clinic.test'
        );
        $patientModel->expects($this->never())->method('insert');
        $patientModel->expects($this->never())->method('update');

        $revision = PatientProfileReview::revision($existingPatient);

        $instancesRef = new \ReflectionProperty(\Config\Database::class, 'instances');
        $savedInstances = $instancesRef->getValue(null);

        $quotaOkDb = new class () extends \CodeIgniter\Database\MySQLi\Connection {
            public int $rollbackCalls = 0;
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

        try {
            $instancesRef->setValue(null, ['tests' => $quotaOkDb, 'default' => $quotaOkDb]);

            foreach (['en', 'ar'] as $locale) {
                $controller = $this->patientEditor($patientModel);

                $invalidPayload = [
                    'first_name' => 'A',
                    'last_name' => '',
                    'email' => 'not-valid',
                    'phone' => 'abc',
                    'date_of_birth' => 'not-a-date',
                    'gender' => 'invalid',
                ];

                // 1. Patient::update() invalid submission in EN & AR
                Services::resetSingle('validation');
                $this->attachRequest($controller, 'patient/15/update', ['record_revision' => $revision] + $invalidPayload, [], false, $locale);
                $updateResp = $controller->update(15);
                $this->assertInstanceOf(RedirectResponse::class, $updateResp);
                [$retry, $editHtml] = $this->openPatientRetry($controller, $updateResp, $revision, $locale);
                $this->assertSame('UI.validationReviewHighlightedFields', $retry['message']);
                $notice = lang($retry['message']);
                $this->assertSame(lang('UI.validationReviewHighlightedFields', [], $locale), $notice);
                $errors = $retry['errors'];
                $this->assertIsArray($errors);
                foreach (['first_name', 'last_name', 'email', 'phone', 'date_of_birth', 'gender'] as $field) {
                    $this->assertArrayHasKey($field, $errors);
                    $this->assertNotSame('', trim((string) $errors[$field]));
                }
                $this->assertSame(['first_name', 'last_name', 'phone', 'date_of_birth', 'gender', 'email'], array_keys($errors));

                $orderMethod = new \ReflectionMethod(Patient::class, 'orderPatientValidationErrors');
                $interleavedInput = [
                    'alert_medications_details' => 'Med detail',
                    'alert_allergies_details' => 'Allergy detail',
                    'alert_taking_medications' => 'Med flag',
                    'alert_has_allergies' => 'Allergy flag',
                    'phone' => 'Phone',
                    'first_name' => 'First',
                ];
                $this->assertSame(
                    ['phone', 'first_name', 'alert_has_allergies', 'alert_allergies_details', 'alert_taking_medications', 'alert_medications_details'],
                    array_keys($orderMethod->invoke($controller, $interleavedInput, false))
                );
                $this->assertSame(
                    ['first_name', 'phone', 'alert_has_allergies', 'alert_allergies_details', 'alert_taking_medications', 'alert_medications_details'],
                    array_keys($orderMethod->invoke($controller, $interleavedInput, true))
                );

                if ($locale === 'ar') {
                    $this->assertNotSame('Please review the highlighted fields and try again.', $notice);
                    $this->assertStringContainsString(lang('UI.patientFirstName', [], 'ar'), $errors['first_name']);
                    $this->assertStringContainsString(lang('UI.patientLastName', [], 'ar'), $errors['last_name']);
                    $this->assertSame(lang('UI.validationEmail', [], 'ar'), $errors['email']);
                    $this->assertSame(lang('UI.patientValidationPhoneFormat', [], 'ar'), $errors['phone']);
                    $this->assertSame(lang('UI.patientValidationDateOfBirth', [], 'ar'), $errors['date_of_birth']);
                    $this->assertSame(lang('UI.patientValidationGenderOption', [], 'ar'), $errors['gender']);
                    foreach ($errors as $msg) {
                        $this->assertStringNotContainsString('The first_name field', $msg);
                        $this->assertStringNotContainsString('The email field', $msg);
                        $this->assertStringNotContainsString('Enter a valid date of birth', $msg);
                    }
                } else {
                    $this->assertSame('Please review the highlighted fields and try again.', $notice);
                    $this->assertStringContainsString('First Name', $errors['first_name']);
                    $this->assertSame('Please enter a valid email address.', $errors['email']);
                    $this->assertSame('Enter a valid date of birth.', $errors['date_of_birth']);
                }

                $this->assertStringContainsString('value="' . esc('not-valid', 'attr') . '"', $editHtml);
                $this->assertStringContainsString('id="first_name-error"', $editHtml);
                $this->assertStringContainsString('id="email-error"', $editHtml);
                $this->assertStringContainsString('aria-describedby="first_name-error"', $editHtml);
                $this->assertStringContainsString('aria-describedby="email-error"', $editHtml);
                $this->assertStringContainsString('aria-invalid="true"', $editHtml);
                $this->assertStringContainsString(esc($errors['first_name']), $editHtml);
                $this->assertStringContainsString(esc($errors['email']), $editHtml);

                // 2. Patient::store() non-AJAX invalid submission in EN & AR
                $intake = ['rendered_context' => \App\Libraries\StudioContext::marker()] + $invalidPayload;
                $rollbacksBefore = $quotaOkDb->rollbackCalls;
                Services::resetSingle('validation');
                $this->attachRequest($controller, 'patient/store', $intake, [], false, $locale);
                $storeResp = $controller->store();
                $this->assertInstanceOf(RedirectResponse::class, $storeResp);
                $this->assertSame($rollbacksBefore + 1, $quotaOkDb->rollbackCalls);
                $token = $this->editRetryToken($storeResp, 'patient/create');
                $this->assertNull(session('error'));
                $this->assertNull(session('errors'));
                $this->assertNull(session('_ci_old_input'));
                $storeRetry = FormRetry::take(session(), 'patient/create', $token);
                $this->assertSame('UI.validationReviewHighlightedFields', $storeRetry['message']);
                $this->assertSame($locale, $storeRetry['locale']);
                $this->assertEquals($invalidPayload, $storeRetry['draft']);
                $expectedCreateOrder = [
                    'phone' => $errors['phone'],
                    'first_name' => $errors['first_name'],
                    'last_name' => $errors['last_name'],
                    'date_of_birth' => $errors['date_of_birth'],
                    'gender' => $errors['gender'],
                    'email' => $errors['email'],
                ];
                $this->assertSame($expectedCreateOrder, $storeRetry['errors']);

                $registration = new class extends Patient {
                    public array $data;
                    public function __construct() {}
                    protected function view(string $name, array $data = [], array $options = []): string
                    {
                        $this->data = $data;
                        return $name;
                    }
                };
                $other = $locale === 'en' ? 'ar' : 'en';
                Services::resetSingle('validation');
                $this->attachRequest($registration, 'patient/create', [], [
                    'retry' => $storeRetry['languageRetry'], 'return_to' => 'dashboard',
                ], false, $other);
                $this->assertSame('patient/create', $registration->create());
                $this->assertNull($registration->data['return_to']);
                $this->assertEquals($invalidPayload, $registration->data['intakeDraft']);
                $this->assertSame(lang('UI.patientValidationPhoneFormat', [], $other), $registration->data['intakeErrors']['phone']);
                $this->assertSame(['phone', 'first_name', 'last_name', 'date_of_birth', 'gender', 'email'], array_keys($registration->data['intakeErrors']));
                $this->assertNotSame($storeRetry['languageRetry'], $registration->data['languageRetry']);

                // 3. Patient::store() AJAX invalid preserves contract message='Validation failed' + localized errors in visible order
                Services::resetSingle('validation');
                $this->attachRequest($controller, 'patient/store', $intake, [], true, $locale);
                $ajaxResp = $controller->store();
                $ajaxJson = json_decode((string) $ajaxResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertFalse($ajaxJson['success']);
                $this->assertSame('Validation failed', $ajaxJson['message']);
                $this->assertSame($expectedCreateOrder, $ajaxJson['errors']);

                // 4. Duplicate email in EN & AR on update()
                Services::resetSingle('validation');
                $this->attachRequest($controller, 'patient/15/update', [
                    'record_revision' => $revision,
                    'first_name' => 'Dana',
                    'last_name' => 'Ali',
                    'phone' => '0599123456',
                    'email' => 'taken@clinic.test',
                    'date_of_birth' => '1992-05-01',
                    'gender' => 'female',
                ], [], false, $locale);
                $dupResp = $controller->update(15);
                $this->assertInstanceOf(RedirectResponse::class, $dupResp);
                [$duplicate] = $this->openPatientRetry($controller, $dupResp, $revision, $locale);
                $this->assertSame('UI.patientEmailInClinic', $duplicate['message']);
                $this->assertSame(lang('UI.patientEmailInClinic', [], $locale), lang($duplicate['message']));
                $this->assertSame(['email' => lang('UI.patientEmailInClinic', [], $locale)], $duplicate['errors']);
                $this->assertNull(session('errors'));
            }
        } finally {
            Services::language()->setLocale('en');
            $instancesRef->setValue(null, $savedInstances);
        }
    }

    private function appointmentWithPatientAccess(): Appointment
    {
        $controller = (new \ReflectionClass(Appointment::class))->newInstanceWithoutConstructor();
        $permissions = $this->createMock(\App\Services\PermissionService::class);
        $permissions->expects($this->atLeastOnce())->method('hasPermission')
            ->with(42, 'patients', 'view')->willReturn(true);
        $this->setProtected($controller, BaseController::class, 'permissionService', $permissions);
        return $controller;
    }

    public function testPastAppointmentSlotAdviceIntentStoreNavigationProcedureGuardAndCreatePrefill(): void
    {
        // Now is 2026-12-01 08:00:00 UTC; 2026-11-30 is yesterday.
        $db = $this->buildInMemorySchedulingDb($this->legacySettingsRows(['Chair 1', 'Chair 2'], 2), []);
        $directory = $this->createMock(ProviderDirectoryService::class);
        $directory->method('getBookingContext')->willReturn([
            'enabled' => true,
            'mode' => 'clinic_only',
            'unavailable' => false,
            'rooms' => [['id'=>10,'name'=>'Room A']],
            'schema_ready' => true,
            'providers' => [['user_id'=>7,'name'=>'Rana']],
            'chair_options' => [],
        ]);
        $scheduling = new AppointmentSchedulingService($db, directoryService: $directory);

        $controller = $this->appointmentWithPatientAccess();
        $this->setProtected($controller, Appointment::class, 'db', $db);
        $this->setProtected($controller, Appointment::class, 'providerDirectoryService', $directory);
        $this->setProtected($controller, Appointment::class, 'schedulingService', $scheduling);

        // 1. Create intent on yesterday returns valid slots; forged chair on yesterday still fails 422 INVALID_CHAIR
        $this->attachRequest($controller, 'appointment/available-time-slots', [], [
            'date' => '2026-11-30',
            'duration' => '30',
            'room_id' => '10', 'provider_user_id' => '7',
        ]);
        $createSlotsResp = $controller->getAvailableTimeSlots();
        $this->assertSame(200, $createSlotsResp->getStatusCode());
        $createSlots = json_decode((string) $createSlotsResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($createSlots);
        $this->assertContains('09:00', array_column($createSlots, 'value'));

        $this->attachRequest($controller, 'appointment/available-time-slots', [], [
            'date' => '2026-11-30',
            'duration' => '30',
            'chair_name' => 'Forged Chair',
        ]);
        $badChairPastResp = $controller->getAvailableTimeSlots();
        $this->assertSame(422, $badChairPastResp->getStatusCode());
        $badChairPastBody = json_decode((string) $badChairPastResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('INVALID_CHAIR', $badChairPastBody['code'] ?? null);

        // 2. Edit intent (intent=edit, exclude_id, or edit_context) on yesterday returns []
        foreach ([
            ['intent' => 'edit'],
            ['exclude_id' => '15'],
            ['edit_context' => str_repeat('a', 64)],
        ] as $editParams) {
            $this->attachRequest($controller, 'appointment/available-time-slots', [], array_merge([
                'date' => '2026-11-30',
                'duration' => '30',
                'room_id' => '10', 'provider_user_id' => '7',
            ], $editParams));
            $editSlotsResp = $controller->getAvailableTimeSlots();
            $this->assertSame(200, $editSlotsResp->getStatusCode());
            $this->assertSame([], json_decode((string) $editSlotsResp->getBody(), true, 512, JSON_THROW_ON_ERROR));
        }

        // 3. Appointment::store() redirects to created past date (unless view=all) & localizes PROCEDURE_REQUIRES_UPCOMING in EN/AR
        $storeMockScheduling = $this->createMock(AppointmentSchedulingService::class);
        $storeMockScheduling->method('createForClinic')->willReturnCallback(
            static function (int $cid, array $data): array {
                if (!empty($data['clinical_procedure_id'])) {
                    return [
                        'success' => false,
                        'code' => 'PROCEDURE_REQUIRES_UPCOMING',
                        'message' => lang('DoctorSchedulingOutcome.procedureRequiresUpcoming'),
                    ];
                }
                return [
                    'success' => true,
                    'code' => 'CREATED',
                    'id' => 91,
                    'appointment' => ['id' => 91, 'appointment_date' => $data['appointment_date']],
                ];
            }
        );
        $this->setProtected($controller, Appointment::class, 'schedulingService', $storeMockScheduling);

        foreach ([
            ['return_to' => 'appointment/calendar', 'expected' => 'appointment/calendar?date=2026-11-30'],
            ['return_to' => 'appointments?view=all', 'expected' => 'appointments?view=all'],
            ['return_to' => 'appointments?view=all&status=recent_missed&page=2',
                'expected' => 'appointments?view=all&status=recent_missed&page=2'],
            ['return_to' => '', 'expected' => 'appointment?date=2026-11-30'],
        ] as $navCase) {
            Services::resetSingle('validation');
            $this->attachRequest($controller, 'appointment/store', [
                'patient_id' => '5',
                'appointment_date' => '2026-11-30',
                'appointment_time' => '09:30',
                'duration' => '30',
                'appointment_type' => 'consultation',
                'room_id' => '10', 'provider_user_id' => '7',
                'return_to' => $navCase['return_to'],
            ]);
            $resp = $controller->store();
            $this->assertInstanceOf(RedirectResponse::class, $resp);
            $this->assertStringContainsString($navCase['expected'], (string) $resp->getHeaderLine('Location'));
        }

        foreach (['en', 'ar'] as $locale) {
            Services::resetSingle('validation');
            $this->attachRequest($controller, 'appointment/store', [
                'patient_id' => '5',
                'appointment_date' => '2026-11-30',
                'appointment_time' => '09:30',
                'duration' => '30',
                'appointment_type' => 'treatment',
                'room_id' => '10', 'provider_user_id' => '7',
                'clinical_procedure_id' => '12',
            ], [], true, $locale);
            $procErrResp = $controller->store();
            $this->assertSame(422, $procErrResp->getStatusCode());
            $procBody = json_decode((string) $procErrResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertFalse($procBody['success']);
            $this->assertSame('PROCEDURE_REQUIRES_UPCOMING', $procBody['code'] ?? null);
            $this->assertSame(lang('DoctorSchedulingOutcome.procedureRequiresUpcoming', [], $locale), $procBody['message'] ?? null);
        }

        // 4. Appointment::create() forwards requested_time and clinic-local clinic_today to view
        Services::language()->setLocale('en');
        session()->remove('_ci_old_input');
        Time::setTestNow('2026-12-01 22:30:00', 'UTC'); // 2026-12-02 00:30 in Asia/Jerusalem
        $tzDb = $this->buildInMemorySchedulingDb([
            ['clinic_id' => 7, 'setting_key' => 'timezone', 'setting_value' => 'Asia/Jerusalem', 'setting_type' => 'string'],
        ], []);
        $createController = new class extends Appointment {
            public function __construct() {}
            protected function getUserDataForView(): array
            {
                return ['user' => (object) ['id' => 42], 'user_groups' => [], 'user_memberships' => []];
            }
            protected function view(string $name, array $data = [], array $options = []): string
            {
                return view('appointment/partials/studio_booking_fields', ['editing' => false, 'appointment' => []] + $data);
            }
        };
        $this->setProtected($createController, Appointment::class, 'db', $tzDb);
        $this->setProtected($createController, Appointment::class, 'providerDirectoryService', $directory);
        $this->setProtected($createController, Appointment::class, 'schedulingService', $scheduling);
        $this->attachRequest($createController, 'appointment/create', [], [
            'date' => '2026-12-01',
            'appointment_time' => '10:15',
        ]);
        $createHtml = $createController->create();
        $this->assertIsString($createHtml);
        $this->assertSame(1, preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/', $createHtml, $m));
        $cfg = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2026-12-02', $cfg['today']);
        $this->assertSame('10:15', $cfg['selectedTime']);
    }

    public function testPastDateApiCollectionVisibilityNextAppointmentCutoffAndWhatsAppSuppression(): void
    {
        Time::setTestNow('2026-12-07 11:00:00', 'UTC');
        $sqlite = new \CodeIgniter\Database\SQLite3\Connection([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
        ]);
        $sqlite->initialize();
        $sqlite->query('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, setting_key TEXT, setting_value TEXT, setting_type TEXT)');
        $sqlite->query('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, first_name TEXT, last_name TEXT)');
        $sqlite->query('CREATE TABLE patients (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, patient_id TEXT, first_name TEXT, last_name TEXT, phone TEXT, status TEXT, deleted_at TEXT)');
        $sqlite->query('CREATE TABLE appointments (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, patient_id INTEGER, provider_user_id INTEGER, room_id INTEGER, room_name_snapshot TEXT, appointment_id TEXT, appointment_date TEXT, appointment_time TEXT, duration INTEGER, appointment_type TEXT, chair_name TEXT, status TEXT, notes TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT)');
        $sqlite->query('CREATE TABLE prescriptions (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, source_appointment_id INTEGER)');
        $sqlite->query('CREATE TABLE examinations (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, patient_id INTEGER, appointment_id INTEGER, examination_id TEXT, examination_date TEXT, examination_type TEXT, chief_complaint TEXT, status TEXT, created_by INTEGER, created_at TEXT)');
        $sqlite->query('CREATE TABLE treatments (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, patient_id INTEGER, examination_id INTEGER, treatment_name TEXT, treatment_type TEXT, tooth_number TEXT, treatment_description TEXT, start_date TEXT, status TEXT, created_by INTEGER, created_at TEXT)');
        $sqlite->query('CREATE TABLE clinical_charge_lines (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, patient_id INTEGER, appointment_id INTEGER, treatment_id INTEGER, source_entity_type TEXT, net_production_amount REAL, finance_id INTEGER, status TEXT, currency TEXT, balance_due REAL)');
        $sqlite->query('CREATE TABLE finances (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, transaction_id TEXT, payment_status TEXT, total_amount REAL, amount_paid REAL, balance_due REAL)');
        $sqlite->query('CREATE TABLE whatsapp_tenant_policies (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, trigger_toggles_json TEXT, reminder_lead_time_minutes INTEGER)');
        $sqlite->query('CREATE TABLE notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER, user_id INTEGER, recipient_type TEXT, recipient_id INTEGER, channel_type TEXT, payload_json TEXT, status TEXT, created_at TEXT)');

        $sqlite->query("INSERT INTO settings (clinic_id, setting_key, setting_value, setting_type) VALUES (7, 'timezone', 'UTC', 'string'), (7, 'date_format', 'Y-m-d', 'string'), (7, 'time_format', '24', 'string')");
        $sqlite->query("INSERT INTO patients (id, clinic_id, patient_id, first_name, last_name, phone, status) VALUES (5, 7, 'PAT-5', 'Sara', 'Noor', '0599000001', 'active')");
        // 1: yesterday, 2: earlier today (09:00), 3: ongoing today (10:45, duration 30), 4: no_show later today (12:00), 5: valid upcoming today (13:00)
        $sqlite->query("INSERT INTO appointments (id, clinic_id, patient_id, appointment_id, appointment_date, appointment_time, duration, appointment_type, chair_name, status, notes, created_at, updated_at) VALUES
            (1, 7, 5, 'APT-Y', '2026-12-06', '09:30:00', 30, 'consultation', 'Chair 1', 'scheduled', 'Yesterday visit', '2026-12-07 11:00:00', '2026-12-07 11:00:00'),
            (2, 7, 5, 'APT-E', '2026-12-07', '09:00:00', 30, 'consultation', 'Chair 1', 'scheduled', 'Earlier today', '2026-12-07 11:00:00', '2026-12-07 11:00:00'),
            (3, 7, 5, 'APT-O', '2026-12-07', '10:45:00', 30, 'treatment', 'Chair 1', 'scheduled', 'Ongoing today', '2026-12-07 11:00:00', '2026-12-07 11:00:00'),
            (4, 7, 5, 'APT-N', '2026-12-07', '12:00:00', 30, 'consultation', 'Chair 1', 'no_show', 'No show', '2026-12-07 11:00:00', '2026-12-07 11:00:00'),
            (5, 7, 5, 'APT-U', '2026-12-07', '13:00:00', 30, 'follow_up', 'Chair 1', 'scheduled', 'Upcoming today', '2026-12-07 11:00:00', '2026-12-07 11:00:00')");

        $instancesRef = new \ReflectionProperty(\Config\Database::class, 'instances');
        $savedInstances = $instancesRef->getValue(null);

        try {
            $instancesRef->setValue(null, ['tests' => $sqlite, 'default' => $sqlite]);

            // 1. AppointmentModel::getNextAppointmentForPatient and PatientWorkspaceHistoryService::summary ignore yesterday/earlier-today/ongoing/no_show
            $model = new AppointmentModel($sqlite);
            $nextModel = $model->getNextAppointmentForPatient(7, 5);
            $this->assertSame(5, (int) ($nextModel['id'] ?? 0));

            $history = new \App\Services\PatientWorkspaceHistoryService($sqlite);
            $sqlite->query("INSERT INTO treatments (id,clinic_id,patient_id,start_date,treatment_name) VALUES (91,7,5,'2026-12-07','Clinical work')");
            $sqlite->query("INSERT INTO clinical_charge_lines (clinic_id,patient_id,treatment_id,source_entity_type,status,net_production_amount) VALUES (7,5,91,'treatment','open',91.23)");
            $clinical = $history->sameDay(7, 5, ['2026-12-07'])['2026-12-07'];
            self::assertSame(1, $clinical['treatment_count']);
            self::assertSame(0.0, $clinical['captured_amount']);
            $financeHistory = new \App\Services\PatientWorkspaceHistoryService($sqlite, true);
            $unknown = $financeHistory->sameDay(7, 5, ['2026-12-07'])['2026-12-07'];
            self::assertNull($unknown['captured_amount']);
            self::assertSame('91.23 ' . lang('Finance.providerCurrencyUnknown'), $unknown['captured_display']);
            $summary = $history->summary(7, 5, '2026-12-07', '11:00:00');
            $this->assertSame(5, (int) ($summary['next_appointment']['id'] ?? 0));
            $this->assertSame(5, $summary['counts']['appointments']);

            // Without valid later-today upcoming visit, Next Appointment is null (never leaks earlier-today)
            $sqlite->query('DELETE FROM appointments WHERE id = 5');
            $this->assertNull($model->getNextAppointmentForPatient(7, 5));
            $summaryNone = $history->summary(7, 5, '2026-12-07', '11:00:00');
            $this->assertNull($summaryNone['next_appointment']);

            // 2. Bearer GET /api/v1/appointments?date=2026-12-06 returns yesterday's appointment; invalid date fails validation
            ApiRuntimeContext::setClinicId(7);
            ApiRuntimeContext::setUserId(42);
            $apiController = new \App\Controllers\Api\Appointment();
            $this->attachRequest($apiController, 'api/v1/appointments', [], ['date' => '2026-12-06']);
            $this->setProtected($apiController, \App\Controllers\Api\Appointment::class, 'model', $model);
            $pastListResp = $apiController->index();
            $this->assertSame(200, $pastListResp->getStatusCode());
            $pastRows = json_decode((string) $pastListResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertCount(1, $pastRows);
            $this->assertSame('APT-Y', $pastRows[0]['appointment_id']);

            $this->attachRequest($apiController, 'api/v1/appointments', [], ['date' => 'not-a-date']);
            $badDateResp = $apiController->index();
            $this->assertSame(400, $badDateResp->getStatusCode());
            $badDateJson = json_decode((string) $badDateResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey('INVALID_DATE', $badDateJson['messages'] ?? []);

            // 3. PROCEDURE_REQUIRES_UPCOMING maps to failValidationErrors in Api\Appointment::mapServiceFailure
            $mapRef = new \ReflectionMethod(\App\Controllers\Api\Appointment::class, 'mapServiceFailure');
            $mapped = $mapRef->invoke($apiController, [
                'success' => false,
                'code' => 'PROCEDURE_REQUIRES_UPCOMING',
                'message' => 'Accepted treatment work can only be scheduled for an upcoming appointment.',
            ]);
            $this->assertSame(400, $mapped->getStatusCode());
            $mappedJson = json_decode((string) $mapped->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey('PROCEDURE_REQUIRES_UPCOMING', $mappedJson['messages'] ?? []);

            // 4. WhatsAppWorkflowService::queueAppointmentConfirmation skips past and ongoing appointments
            $sqlite->query("INSERT INTO whatsapp_tenant_policies (clinic_id, trigger_toggles_json, reminder_lead_time_minutes) VALUES (7, '{\"appointment_confirmation\":1}', 1440)");
            $wa = new \App\Services\WhatsAppWorkflowService(new \DateTimeImmutable('2026-12-07 11:00:00', new \DateTimeZone('UTC')));
            $mockPlanGuard = $this->createMock(\App\Services\PlanGuard::class);
            $mockPlanGuard->method('isFeatureEnabled')->willReturn(true);
            $mockRegistry = $this->createMock(\App\Services\WhatsAppTemplateRegistryService::class);
            $mockRegistry->method('isGlobalTriggerEnabled')->willReturn(true);
            $this->setProtected($wa, \App\Services\WhatsAppWorkflowService::class, 'planGuard', $mockPlanGuard);
            $this->setProtected($wa, \App\Services\WhatsAppWorkflowService::class, 'templateRegistry', $mockRegistry);
            foreach ([1, 2, 3] as $pastOrOngoingId) {
                $res = $wa->queueAppointmentConfirmation(7, $pastOrOngoingId, 42);
                $this->assertFalse($res['queued'] ?? false);
                $this->assertSame('APPOINTMENT_IN_PAST', $res['reason'] ?? null);
            }
        } finally {
            ApiRuntimeContext::clear();
            $instancesRef->setValue(null, $savedInstances);
        }
    }

    public function testIssue29ControllerAdviceUncertaintyAndDialogInitialDate(): void
    {
        Time::setTestNow('2026-12-01 08:00:00', 'UTC');
        $db = $this->buildInMemorySchedulingDb($this->legacySettingsRows(['Chair 1', 'Chair 2'], 2), []);
        $directory = $this->createMock(ProviderDirectoryService::class);
        $directory->method('getBookingContext')->willReturn([
            'enabled' => false,
            'mode' => 'legacy',
            'unavailable' => false,
            'rooms' => [],
            'schema_ready' => false,
            'providers' => [],
            'chair_options' => ['Chair 1', 'Chair 2'],
        ]);

        // 1. getAvailableTimeSlots passes intent=upcoming (without edit/exclusion privileges) when clinical_procedure_id is provided,
        //    and fails 422 INVALID_PROCEDURE for malformed procedure IDs
        $spyScheduling = $this->createMock(AppointmentSchedulingService::class);
        $capturedCalls = [];
        $spyScheduling->method('availableSlots')->willReturnCallback(
            static function (
                int $clinicId,
                string $date,
                int $duration,
                ?int $providerUserId,
                ?int $excludeId,
                ?string $chairName,
                ?string $editContextToken,
                ?int $roomId,
                bool $requireBookableResources,
                string $intent
            ) use (&$capturedCalls): array {
                $capturedCalls[] = compact('clinicId', 'date', 'duration', 'providerUserId', 'excludeId', 'chairName', 'editContextToken', 'roomId', 'requireBookableResources', 'intent');
                return [];
            }
        );

        $controller = $this->appointmentWithPatientAccess();
        $this->setProtected($controller, Appointment::class, 'db', $db);
        $this->setProtected($controller, Appointment::class, 'providerDirectoryService', $directory);
        $this->setProtected($controller, Appointment::class, 'schedulingService', $spyScheduling);

        $this->attachRequest($controller, 'appointment/available-time-slots', [], [
            'date' => '2026-11-30',
            'duration' => '30',
            'chair_name' => 'Chair 1',
            'clinical_procedure_id' => '44',
        ]);
        $procSlotsResp = $controller->getAvailableTimeSlots();
        $this->assertSame(200, $procSlotsResp->getStatusCode());
        $this->assertCount(1, $capturedCalls);
        $this->assertSame('upcoming', $capturedCalls[0]['intent']);
        $this->assertNull($capturedCalls[0]['excludeId']);
        $this->assertNull($capturedCalls[0]['editContextToken']);

        foreach (['abc', '0', '-3', ['1']] as $badProc) {
            $this->attachRequest($controller, 'appointment/available-time-slots', [], [
                'date' => '2026-12-01',
                'duration' => '30',
                'chair_name' => 'Chair 1',
                'clinical_procedure_id' => $badProc,
            ]);
            $badProcResp = $controller->getAvailableTimeSlots();
            $this->assertSame(422, $badProcResp->getStatusCode());
            $badProcJson = json_decode((string) $badProcResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('INVALID_PROCEDURE', $badProcJson['code'] ?? null);
        }

        // 2. Appointment::store() and update() return 500 on EXECUTION_ERROR (preserving uncertain-write lock)
        //    while preserving 422 for domain/validation failures
        $errScheduling = $this->createMock(AppointmentSchedulingService::class);
        $errScheduling->method('createForClinic')->willReturn([
            'success' => false,
            'code' => 'EXECUTION_ERROR',
            'message' => lang('DoctorSchedulingOutcome.failed'),
        ]);
        $mockApptModel = $this->createMock(AppointmentModel::class);
        $appointment = [
            'id' => 15,
            'clinic_id' => 7,
            'patient_id' => 5,
            'appointment_date' => '2026-12-02',
            'appointment_time' => '10:00:00',
            'duration' => 30,
            'appointment_type' => 'consultation',
            'room_id' => '10', 'provider_user_id' => '7',
            'status' => 'scheduled',
        ];
        $mockApptModel->method('findByClinic')->willReturn($appointment);
        $revision = AppointmentEditReview::revision($appointment);
        $errScheduling->expects($this->once())->method('updateForClinic')
            ->with(7, 15, $this->isType('array'), 42, 'session', $revision)
            ->willReturn([
                'success' => false,
                'code' => 'EXECUTION_ERROR',
                'message' => lang('DoctorSchedulingOutcome.failed'),
            ]);
        $this->setProtected($controller, Appointment::class, 'schedulingService', $errScheduling);
        $this->setProtected($controller, Appointment::class, 'appointmentModel', $mockApptModel);

        Services::resetSingle('validation');
        $this->attachRequest($controller, 'appointment/store', [
            'patient_id' => '5',
            'appointment_date' => '2026-12-02',
            'appointment_time' => '10:00',
            'duration' => '30',
            'appointment_type' => 'consultation',
            'room_id' => '10', 'provider_user_id' => '7',
        ], [], true);
        $storeErrResp = $controller->store();
        $this->assertSame(500, $storeErrResp->getStatusCode());
        $storeErrJson = json_decode((string) $storeErrResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('EXECUTION_ERROR', $storeErrJson['code'] ?? null);

        Services::resetSingle('validation');
        $this->attachRequest($controller, 'appointment/15/update', [
            'record_revision' => $revision,
            'patient_id' => '5',
            'appointment_date' => '2026-12-02',
            'appointment_time' => '10:00',
            'duration' => '30',
            'appointment_type' => 'consultation',
            'room_id' => '10', 'provider_user_id' => '7',
            'notes' => 'Retry test',
        ], [], true);
        $updErrResp = $controller->update(15);
        $this->assertSame(500, $updErrResp->getStatusCode());

        // 3. Appointment::create() with clinical_procedure_id exposes requiresUpcoming=true in booking-config
        $createController = new class extends Appointment {
            public function __construct() {}
            protected function getUserDataForView(): array
            {
                return ['user' => (object) ['id' => 42], 'user_groups' => [], 'user_memberships' => []];
            }
            protected function view(string $name, array $data = [], array $options = []): string
            {
                return view('appointment/partials/studio_booking_fields', ['editing' => false, 'appointment' => []] + $data);
            }
        };
        $this->setProtected($createController, Appointment::class, 'db', $db);
        $this->setProtected($createController, Appointment::class, 'providerDirectoryService', $directory);
        $this->setProtected($createController, Appointment::class, 'schedulingService', $spyScheduling);
        $this->attachRequest($createController, 'appointment/create', [], ['clinical_procedure_id' => '44']);
        $procView = $createController->create();
        $this->assertSame(1, preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/', $procView, $pm));
        $procCfg = json_decode($pm[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($procCfg['requiresUpcoming'] ?? false);
        $this->assertSame(44, $procCfg['clinicalProcedureId'] ?? null);

        // 4. studio_create_dialog.php binds validated ISO initial date on [data-create-reconcile] and falls back safely on invalid date
        helper('asset');
        Services::resetSingle('renderer');
        $studioIcon = static fn (string $name): string => '<svg data-icon="' . $name . '"></svg>';
        $bookingContext = $directory->getBookingContext(7);
        // Render the two authorized presentations without depending on a donor user's grants.
        $renderDialog = static function (string $selected_date, bool $canRead) use ($studioIcon, $bookingContext): string {
            $v4Can = static fn(string $module, string $action): bool =>
                $module === 'appointments' && ($action === 'create' || ($canRead && $action === 'view'));
            $booking_context = $bookingContext;
            $clinic_today = '2026-12-01';
            $hasPatientIntake = true;
            ob_start();
            try {
                include APPPATH.'Views/appointment/partials/studio_create_dialog.php';
                return html_entity_decode(ob_get_contents(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            } finally {
                ob_end_clean();
            }
        };
        $decodedPast = $renderDialog('2026-11-30', true);
        $this->assertStringContainsString('data-create-reconcile', $decodedPast);
        $this->assertMatchesRegularExpression('/data-reconcile-base="[^"]*appointments"/', $decodedPast);
        $this->assertStringContainsString('appointments?date=2026-11-30', $decodedPast);

        Services::resetSingle('renderer');
        $restricted = $renderDialog('2026-11-30', false);
        $this->assertMatchesRegularExpression('/data-create-reconcile data-no-directory href="[^"]*dashboard"/', $restricted);
        $this->assertStringNotContainsString('data-reconcile-base', $restricted);
        $this->assertStringNotContainsString('data-intake-schedule', $restricted);
        $decodedInvalid = $renderDialog('2026-02-31', true);
        $this->assertStringContainsString('appointments?date=2026-12-01', $decodedInvalid);
        $this->assertStringNotContainsString('2026-02-31', $decodedInvalid);
    }
}
