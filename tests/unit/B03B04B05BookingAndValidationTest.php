<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Appointment;
use App\Controllers\BaseController;
use App\Controllers\Patient;
use App\Libraries\ApiRuntimeContext;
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
        $mockSettings->method('getBookingChairNames')->willReturn(['Chair 1', 'Chair 2']);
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
        $mockSettings->method('getBookingChairNames')->willReturn(['Chair 1', 'Chair 2']);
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

    public function testLegacyForgedChairAndAggregateCapacityWithConservativeUnknownBlocking(): void
    {
        $db = $this->buildInMemorySchedulingDb(
            $this->legacySettingsRows(['Chair 1', 'Chair 2', 'Chair 3', 'Chair 4'], 5),
            [
                // Two sequential bookings on Chair 1: 10:00-10:30 and 10:30-11:00
                ['clinic_id' => 7, 'appointment_date' => '2026-12-07', 'appointment_time' => '10:00:00', 'duration' => 30, 'chair_name' => 'Chair 1', 'status' => 'scheduled'],
                ['clinic_id' => 7, 'appointment_date' => '2026-12-07', 'appointment_time' => '10:30:00', 'duration' => 30, 'chair_name' => 'Chair 1', 'status' => 'confirmed'],
                // Unknown/retired legacy appointment overlapping 10:00-10:30
                ['clinic_id' => 7, 'appointment_date' => '2026-12-07', 'appointment_time' => '10:00:00', 'duration' => 30, 'chair_name' => 'Retired Legacy Chair', 'status' => 'scheduled'],
            ]
        );

        // Legacy cap 3 must NOT be lifted even when setting is 5
        $chairs = (new ClinicSchedulingSettings($db))->chairs(7);
        $this->assertSame(['Chair 1', 'Chair 2', 'Chair 3'], $chairs);

        $directory = $this->createMock(ProviderDirectoryService::class);
        $directory->method('isEnabled')->willReturn(false);
        $directory->method('isSchemaReady')->willReturn(false);

        $service = new AppointmentSchedulingService($db, directoryService: $directory);

        // Forged chair returns zero slots
        $this->assertSame([], $service->availableSlots(7, '2026-12-07', 30, null, null, 'Forged Chair'));

        // Empty chair aggregate for 60m at 10:00:
        // 3 configured chairs - 1 busy configured ('Chair 1', despite 2 sequential overlaps!) - 1 unknown ('Retired Legacy Chair') = 1 free!
        $aggregate = $service->availableSlots(7, '2026-12-07', 60);
        $byTime = array_column($aggregate, null, 'value');
        $this->assertArrayHasKey('10:00', $byTime);
        $this->assertSame(1, $byTime['10:00']['remaining_capacity']);
        $this->assertSame(3, $byTime['10:00']['chair_capacity']);

        // At 12:00 (no overlaps), all 3 configured chairs are free
        $this->assertSame(3, $byTime['12:00']['remaining_capacity']);
    }

    public function testControllerGetAvailableTimeSlotsRejectsForgedAndArrayChairWith422(): void
    {
        $db = $this->buildInMemorySchedulingDb($this->legacySettingsRows(['Chair 1', 'Chair 2'], 2), []);
        $directory = $this->createMock(ProviderDirectoryService::class);
        $directory->method('isEnabled')->willReturn(false);
        $scheduling = $this->createMock(AppointmentSchedulingService::class);
        $scheduling->expects($this->never())->method('availableSlots');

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
        $directory->method('isEnabled')->willReturn(true);

        $appointmentModel = $this->createMock(AppointmentModel::class);
        $appointmentModel->method('findByClinic')->with(7, 15)->willReturn([
            'id' => 15,
            'clinic_id' => 7,
            'patient_id' => 5,
            'status' => 'scheduled',
        ]);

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
        $this->assertIsArray(session('errors'));
        $this->assertArrayHasKey('appointment_time', session('errors'));
        $this->assertNull(session('validation'));
        $serialized = serialize(session()->get());
        $this->assertIsString($serialized);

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
        $this->assertIsArray(session('errors'));
        $this->assertArrayHasKey('appointment_type', session('errors'));
        $this->assertSame('Please review the highlighted fields and try again.', session('error'));
        $this->assertNull(session('validation'));
        $this->assertIsString(serialize(session()->get()));

        // Verify form_fields & studio_booking_fields consume serializable errors & old input cleanly
        $formHtml = view('appointment/partials/form_fields', [
            'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => [['user_id' => 11, 'name' => 'Dr. One']], 'chair_options' => []],
            'errors' => session('errors'),
        ]);
        $formDom = new \DOMDocument();
        @$formDom->loadHTML('<?xml encoding="UTF-8">' . $formHtml);
        $formXp = new \DOMXPath($formDom);
        $wrapEl = $formXp->query('//*[@data-contextual-appointment-form]')->item(0);
        $this->assertNotNull($wrapEl);
        $this->assertSame('10:00', $wrapEl->getAttribute('data-prefill-appointment-time'));
        $this->assertStringContainsString('aria-invalid="true"', $formHtml);
        $this->assertStringContainsString('Modal note', $formHtml);

        $studioEditHtml = view('appointment/partials/studio_booking_fields', [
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
            'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => [['user_id' => 11, 'name' => 'Dr. One']], 'chair_options' => []],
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
            'editing' => false,
            'slot_edit_context' => str_repeat('a', 64),
            'booking_context' => ['enabled' => true, 'schema_ready' => true, 'providers' => [['user_id' => 11, 'name' => 'Dr. One']], 'chair_options' => []],
        ]);
        $this->assertSame(1, preg_match('/<script id="booking-config" type="application\/json">([\s\S]*?)<\/script>/', $studioCreateHtml, $createMatch));
        $createCfg = json_decode($createMatch[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($createCfg['slotEditContext']);
        $this->assertFalse($createCfg['reschedulable']);

        // 3. Non-AJAX update validation failure
        Services::resetSingle('validation');
        $this->attachRequest($controller, 'appointment/15/update', [
            'patient_id' => '5',
            'appointment_date' => '2026-12-07',
            'duration' => '0',
            'appointment_type' => 'consultation',
            'notes' => 'Edit note',
        ]);
        $updateResp = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $updateResp);
        $this->assertIsArray(session('errors'));
        $this->assertArrayHasKey('appointment_time', session('errors'));
        $this->assertNull(session('validation'));
        $this->assertIsString(serialize(session()->get()));
    }

    public function testLockedLegacyEmptyAndNullChairUpdateAllowsNotesOnlyAndRejectsUnlockedOrForeign(): void
    {
        $db = $this->buildInMemorySchedulingDb($this->legacySettingsRows(['Chair 1', 'Chair 2'], 2), []);
        $directory = $this->createMock(ProviderDirectoryService::class);
        $directory->method('isEnabled')->willReturn(false);

        $lockedHtml = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOTPATH . 'tests/_support/fixtures/BookingPresenter.php') . ' en edit-locked-legacy-empty');
        $this->assertMatchesRegularExpression('/<input type="hidden" name="chair_name" value="">/', $lockedHtml);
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
                'status' => 'scheduled',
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

        // Negative 1: Unlocked (reschedulable) legacy appointment with empty chair_name MUST still fail validation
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
            'patient_id' => '5',
            'appointment_date' => '2026-12-07',
            'appointment_time' => '10:00',
            'duration' => '30',
            'appointment_type' => 'consultation',
            'chair_name' => '',
            'notes' => 'Should fail without chair',
        ]);
        $failResp = $controller2->update(16);
        $this->assertInstanceOf(RedirectResponse::class, $failResp);
        $this->assertArrayHasKey('chair_name', session('errors') ?? []);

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

        $activityLogger = $this->createMock(ActivityLogger::class);
        $controller = (new \ReflectionClass(Patient::class))->newInstanceWithoutConstructor();
        $this->setProtected($controller, Patient::class, 'patientModel', $patientModel);
        $this->setProtected($controller, Patient::class, 'activityLogger', $activityLogger);

        // 1. Patient::update() validation failure flashes serializable errors array only (no validation object)
        Services::resetSingle('validation');
        $this->attachRequest($controller, 'patient/15/update', [
            'first_name' => 'D',
            'last_name' => 'Ali',
            'phone' => 'bad',
            'email' => 'not-an-email',
            'date_of_birth' => '1992-05-01',
            'gender' => 'female',
        ]);
        $resp = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $resp);
        $this->assertNull(session('validation'));
        $errors = session('errors');
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('first_name', $errors);
        $this->assertArrayHasKey('phone', $errors);
        $this->assertArrayHasKey('email', $errors);
        $this->assertIsString(serialize(session()->get()));

        // Verify patient/partials/studio_create_fields consumes serializable $studioFormErrors in edit mode
        $studioEditFields = view('patient/partials/studio_create_fields', [
            'studioEditing' => true,
            'studioPatient' => $existingPatient,
            'studioFormErrors' => $errors,
            'is_rtl' => false,
        ]);
        $this->assertStringContainsString('id="phone-error"', $studioEditFields);
        $this->assertStringContainsString('id="email-error"', $studioEditFields);
        $this->assertStringContainsString('aria-invalid="true"', $studioEditFields);

        // 2. Patient::update() duplicate email flashes serializable errors['email']
        Services::resetSingle('validation');
        $this->attachRequest($controller, 'patient/15/update', [
            'first_name' => 'Dana',
            'last_name' => 'Ali',
            'phone' => '0599123456',
            'email' => 'taken@clinic.test',
            'date_of_birth' => '1992-05-01',
            'gender' => 'female',
        ]);
        $dupResp = $controller->update(15);
        $this->assertInstanceOf(RedirectResponse::class, $dupResp);
        $this->assertNull(session('validation'));
        $this->assertArrayHasKey('email', session('errors') ?? []);
        $this->assertIsString(serialize(session()->get()));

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

        $activityLogger = $this->createMock(ActivityLogger::class);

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
                $controller = (new \ReflectionClass(Patient::class))->newInstanceWithoutConstructor();
                $this->setProtected($controller, Patient::class, 'patientModel', $patientModel);
                $this->setProtected($controller, Patient::class, 'activityLogger', $activityLogger);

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
                $this->attachRequest($controller, 'patient/15/update', $invalidPayload, [], false, $locale);
                $updateResp = $controller->update(15);
                $this->assertInstanceOf(RedirectResponse::class, $updateResp);
                $this->assertNull(session('validation'));
                $this->assertSame(lang('UI.validationReviewHighlightedFields', [], $locale), session('error'));
                $errors = session('errors');
                $this->assertIsArray($errors);
                foreach (['first_name', 'last_name', 'email', 'phone', 'date_of_birth', 'gender'] as $field) {
                    $this->assertArrayHasKey($field, $errors);
                    $this->assertNotSame('', trim((string) $errors[$field]));
                }

                if ($locale === 'ar') {
                    $this->assertNotSame('Please review the highlighted fields and try again.', session('error'));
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
                    $this->assertSame('Please review the highlighted fields and try again.', session('error'));
                    $this->assertStringContainsString('First Name', $errors['first_name']);
                    $this->assertSame('Please enter a valid email address.', $errors['email']);
                    $this->assertSame('Enter a valid date of birth.', $errors['date_of_birth']);
                }

                // Render edit fields with serializable errors and preserved old input
                $editHtml = view('patient/partials/studio_create_fields', [
                    'studioEditing' => true,
                    'studioPatient' => $existingPatient,
                    'studioFormErrors' => $errors,
                    'is_rtl' => $locale === 'ar',
                ]);
                $this->assertStringContainsString('id="first_name-error"', $editHtml);
                $this->assertStringContainsString('id="email-error"', $editHtml);
                $this->assertStringContainsString('aria-describedby="first_name-error"', $editHtml);
                $this->assertStringContainsString('aria-describedby="email-error"', $editHtml);
                $this->assertStringContainsString('aria-invalid="true"', $editHtml);
                $this->assertStringContainsString(esc($errors['first_name']), $editHtml);
                $this->assertStringContainsString(esc($errors['email']), $editHtml);

                // 2. Patient::store() non-AJAX invalid submission in EN & AR
                $rollbacksBefore = $quotaOkDb->rollbackCalls;
                Services::resetSingle('validation');
                $this->attachRequest($controller, 'patient/store', $invalidPayload, [], false, $locale);
                $storeResp = $controller->store();
                $this->assertInstanceOf(RedirectResponse::class, $storeResp);
                $this->assertSame($rollbacksBefore + 1, $quotaOkDb->rollbackCalls);
                $this->assertSame(lang('UI.validationReviewHighlightedFields', [], $locale), session('error'));
                $storeErrors = session('errors');
                $this->assertIsArray($storeErrors);
                $this->assertSame($errors, $storeErrors);

                // 3. Patient::store() AJAX invalid preserves contract message='Validation failed' + localized errors
                Services::resetSingle('validation');
                $this->attachRequest($controller, 'patient/store', $invalidPayload, [], true, $locale);
                $ajaxResp = $controller->store();
                $ajaxJson = json_decode((string) $ajaxResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertFalse($ajaxJson['success']);
                $this->assertSame('Validation failed', $ajaxJson['message']);
                $this->assertSame($errors, $ajaxJson['errors']);

                // 4. Duplicate email in EN & AR on update()
                Services::resetSingle('validation');
                $this->attachRequest($controller, 'patient/15/update', [
                    'first_name' => 'Dana',
                    'last_name' => 'Ali',
                    'phone' => '0599123456',
                    'email' => 'taken@clinic.test',
                    'date_of_birth' => '1992-05-01',
                    'gender' => 'female',
                ], [], false, $locale);
                $dupResp = $controller->update(15);
                $this->assertInstanceOf(RedirectResponse::class, $dupResp);
                $this->assertSame(lang('UI.patientEmailInClinic', [], $locale), session('error'));
                $this->assertSame(['email' => lang('UI.patientEmailInClinic', [], $locale)], session('errors'));
            }
        } finally {
            Services::language()->setLocale('en');
            $instancesRef->setValue(null, $savedInstances);
        }
    }
}
