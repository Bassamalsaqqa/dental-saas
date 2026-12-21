<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\BaseController;
use App\Controllers\Prescription;
use App\Libraries\ApiRuntimeContext;
use App\Models\PatientModel;
use App\Models\PrescriptionModel;
use App\Services\ActivityLogger;
use App\Services\NavigationService;
use App\Services\SettingsService;
use App\Services\StorageService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\Services;
use DomainException;

/**
 * Database-free unit and in-memory SQLite3 tests for prescription tenant isolation:
 * - Both singular (/prescription/*) and plural (/prescriptions/*) route aliases
 * - Model callbacks (beforeInsert/beforeUpdate/beforeDelete/beforeFind) and direct model boundaries
 * - Active-clinic patient validation on create/update
 * - Clinic-constrained patient joins and seeded malformed-row list/search/detail concealment
 *
 * Uses an ephemeral SQLite3 :memory: connection only; never touches MySQL ports 3306 or 3307.
 */
final class PrescriptionIsolationTest extends CIUnitTestCase
{
    private ?BaseConnection $sqlite = null;
    private int $clinicA = 1;
    private int $clinicB = 2;
    private int $patientAId = 0;
    private int $patientBId = 0;

    private static function resetRoutingServices(): void
    {
        // The shared router retains its original collection and that collection's last HTTP verb.
        Services::resetSingle('router');
        Services::resetSingle('routes');
    }

    protected function setUp(): void
    {
        parent::setUp();
        ApiRuntimeContext::clear();
        Services::resetSingle('request');
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        Services::resetSingle('validation');
        Services::resetSingle('settings');
        Services::resetSingle('navigation');
        self::resetRoutingServices();

        $mockSettings = $this->createMock(SettingsService::class);
        $mockSettings->method('getTimezone')->willReturn('UTC');
        $mockSettings->method('getClinicInfo')->willReturn(['name' => 'Clinic Alpha', 'logo_path' => '']);
        $mockSettings->method('get')->willReturnCallback(
            static fn (string $key, $default = null) => match ($key) {
                'ui_language' => 'en',
                'date_format' => 'Y-m-d',
                default => $default,
            }
        );
        Services::injectMock('settings', $mockSettings);

        $mockNav = $this->createMock(NavigationService::class);
        $mockNav->method('shouldSkip')->willReturn(true);
        Services::injectMock('navigation', $mockNav);

        session()->set([
            'user_id' => 42,
            'active_clinic_id' => $this->clinicA,
            'global_mode' => false,
            'ui_locale' => 'en',
        ]);

        $this->sqlite = $this->createInMemoryDatabase();
    }

    protected function tearDown(): void
    {
        ApiRuntimeContext::clear();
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
        self::resetRoutingServices();
        if ($this->sqlite !== null) {
            $this->sqlite->close();
            $this->sqlite = null;
        }
        parent::tearDown();
    }

    private function createInMemoryDatabase(): BaseConnection
    {
        $db = Database::connect([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);
        $db->initialize();

        $db->query(
            'CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                first_name TEXT,
                last_name TEXT
            )'
        );
        $db->query(
            'CREATE TABLE patients (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                patient_id TEXT NOT NULL,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                email TEXT,
                phone TEXT NOT NULL,
                date_of_birth TEXT NOT NULL,
                gender TEXT NOT NULL,
                status TEXT DEFAULT "active",
                created_at TEXT,
                deleted_at TEXT,
                updated_at TEXT
            )'
        );
        $db->query(
            'CREATE TABLE prescriptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                prescription_id TEXT,
                source_appointment_id INTEGER,
                patient_id INTEGER NOT NULL,
                medication_name TEXT NOT NULL,
                dosage TEXT,
                frequency TEXT,
                duration TEXT,
                instructions TEXT,
                prescribed_date TEXT NOT NULL,
                expiry_date TEXT,
                status TEXT DEFAULT "active",
                notes TEXT,
                created_by INTEGER,
                created_at TEXT,
                deleted_at TEXT,
                updated_at TEXT
            )'
        );

        $db->table('users')->insert([
            'id' => 42,
            'first_name' => 'Clinician',
            'last_name' => 'Alpha',
        ]);

        $db->table('patients')->insert([
            'clinic_id' => $this->clinicA,
            'patient_id' => 'PAT-A-1',
            'first_name' => 'OwnPatient',
            'last_name' => 'Alpha',
            'email' => 'own@alpha.test',
            'phone' => '0599111111',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'status' => 'active',
        ]);
        $this->patientAId = (int) $db->insertID();

        $db->table('patients')->insert([
            'clinic_id' => $this->clinicB,
            'patient_id' => 'PAT-B-1',
            'first_name' => 'ForeignSecretName',
            'last_name' => 'Beta',
            'email' => 'foreign@beta.test',
            'phone' => '0599888777',
            'date_of_birth' => '1992-02-02',
            'gender' => 'male',
            'status' => 'active',
        ]);
        $this->patientBId = (int) $db->insertID();

        return $db;
    }

    private function seedPrescription(int $clinicId, int $patientId, string $medName = 'Amoxicillin', string $instructions = 'Take after meals for seven days'): int
    {
        $this->sqlite->table('prescriptions')->insert([
            'clinic_id' => $clinicId,
            'prescription_id' => 'RX-' . bin2hex(random_bytes(4)),
            'patient_id' => $patientId,
            'medication_name' => json_encode([[
                'name' => $medName,
                'dosage' => '500mg',
                'frequency' => 'Twice daily',
                'duration' => '7 days',
            ]], JSON_THROW_ON_ERROR),
            'dosage' => '',
            'frequency' => '',
            'duration' => '',
            'instructions' => $instructions,
            'prescribed_date' => '2026-12-01',
            'expiry_date' => '2026-12-31',
            'status' => 'active',
            'created_by' => 42,
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ]);

        return (int) $this->sqlite->insertID();
    }

    private function setProtected(object $target, string $className, string $property, mixed $value): void
    {
        $ref = new \ReflectionProperty($className, $property);
        $ref->setValue($target, $value);
    }

    private function getProtected(object $target, string $className, string $property): mixed
    {
        $ref = new \ReflectionProperty($className, $property);
        return $ref->getValue($target);
    }

    private function buildController(bool $withActiveClinic = true): Prescription
    {
        session()->set([
            'user_id' => 42,
            'active_clinic_id' => $withActiveClinic ? $this->clinicA : null,
            'global_mode' => false,
            'ui_locale' => 'en',
        ]);

        $controller = new Prescription();
        $rxModel = new PrescriptionModel($this->sqlite);
        $patientModel = new PatientModel($this->sqlite);
        $logger = $this->createMock(ActivityLogger::class);
        $logger->method('logPrescriptionActivity')->willReturn(true);
        $storage = $this->createMock(StorageService::class);

        $this->setProtected($controller, Prescription::class, 'prescriptionModel', $rxModel);
        $this->setProtected($controller, Prescription::class, 'patientModel', $patientModel);
        $this->setProtected($controller, Prescription::class, 'activityLogger', $logger);
        $this->setProtected($controller, Prescription::class, 'storageService', $storage);
        $this->setProtected($controller, Prescription::class, 'db', $this->sqlite);

        return $controller;
    }

    private function attachRequest(
        Prescription $controller,
        string $path,
        array $post = [],
        array $get = [],
        bool $isAjax = false
    ): IncomingRequest {
        $appConfig = config(App::class);
        $uri = new SiteURI($appConfig, 'http://localhost/' . ltrim($path, '/'));
        $userAgent = new UserAgent();

        $request = new class ($appConfig, $uri, null, $userAgent) extends IncomingRequest {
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
        $request->setLocale('en');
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
                        return (object) ['id' => 42, 'first_name' => 'Clinician', 'last_name' => 'Alpha'];
                    }
                };
            }
        };
        $this->setProtected($controller, BaseController::class, 'ionAuth', $mockIonAuth);

        return $request;
    }

    private function findRouteOptions($routes, string $path, string $method): ?array
    {
        foreach ($routes->getRoutes($method) as $pattern => $handler) {
            if ($pattern === $path || $pattern === '/' . $path) {
                $opts = $routes->getRoutesOptions($pattern, $method);
                return ['handler' => $handler, 'filter' => (array) ($opts['filter'] ?? [])];
            }
        }
        return null;
    }

    public function testPrintPreviewRetryAndDeliberateReprint(): void
    {
        $id = $this->seedPrescription($this->clinicA, $this->patientAId);
        $this->sqlite->table('prescriptions')->where('id', $id)->update([
            'medication_name' => json_encode(['name' => '<script>أمل</script>', 'dosage' => '3/4']),
        ]);
        $controller = $this->buildController();
        $saved = [];
        $storage = $this->getProtected($controller, Prescription::class, 'storageService');
        $storage->expects(self::exactly(2))->method('storeExport')->willReturnCallback(
            static function ($bytes) use (&$saved) {
                $saved[] = $bytes;
                throw new \RuntimeException('Storage unavailable');
            }
        );
        $path = "prescription/{$id}/print";
        foreach (['GET', 'HEAD', 'POST', 'POST', 'POST'] as $i => $method) {
            $request = $this->attachRequest($controller, $path, ['print_request' => str_repeat($i === 4 ? 'b' : 'a', 32)]);
            $request->setMethod($method);
            $html = $controller->print($id)->getBody();
            self::assertStringContainsString('&lt;script&gt;أمل&lt;/script&gt;', $html);
            self::assertStringContainsString('3/4', $html);
            self::assertSame($method === 'POST', str_contains($html, 'window.print()'));
            self::assertCount([0, 0, 1, 1, 2][$i], $saved);
        }
        self::assertStringNotContainsString('<script', $saved[0]);
        self::assertStringNotContainsString('csrf', $saved[0]);
    }

    public function testBothSingularAndPluralRouteAliasesEnforceTenantAndPermissions(): void
    {
        $routes = service('routes')->loadRoutes();

        $shared = [
            ['GET', '', '\App\Controllers\Prescription::index', 'permission:prescriptions,view'],
            ['GET', 'create', '\App\Controllers\Prescription::create', 'permission:prescriptions,create'],
            ['POST', 'store', '\App\Controllers\Prescription::store', 'permission:prescriptions,create'],
            ['GET', 'stats', '\App\Controllers\Prescription::getPrescriptionStats', 'permission:prescriptions,view'],
            ['GET', 'get-prescriptions', '\App\Controllers\Prescription::getPrescriptionsData', 'permission:prescriptions,view'],
            ['POST', 'get-prescriptions', '\App\Controllers\Prescription::getPrescriptionsData', 'permission:prescriptions,view'],
            ['GET', '([0-9]+)/print', '\App\Controllers\Prescription::print/$1', 'permission:prescriptions,print'],
            ['HEAD', '([0-9]+)/print', '\App\Controllers\Prescription::print/$1', 'permission:prescriptions,print'],
            ['POST', '([0-9]+)/print', '\App\Controllers\Prescription::print/$1', 'permission:prescriptions,print'],
            ['GET', '([0-9]+)/edit', '\App\Controllers\Prescription::edit/$1', 'permission:prescriptions,edit'],
            ['POST', '([0-9]+)/update', '\App\Controllers\Prescription::update/$1', 'permission:prescriptions,edit'],
            ['DELETE', '([0-9]+)', '\App\Controllers\Prescription::delete/$1', 'permission:prescriptions,delete'],
            ['GET', '([0-9]+)', '\App\Controllers\Prescription::show/$1', 'permission:prescriptions,view'],
        ];

        foreach (['prescription', 'prescriptions'] as $prefix) {
            foreach ($shared as [$method, $suffix, $expectedHandler, $expectedPerm]) {
                $path = $suffix === '' ? $prefix : $prefix . '/' . $suffix;
                $route = $this->findRouteOptions($routes, $path, $method);
                self::assertNotNull($route, "Route {$method} {$path} must be registered");
                self::assertSame($expectedHandler, $route['handler']);
                foreach (['auth', 'tenant', 'subscription', $expectedPerm] as $expectedFilter) {
                    self::assertContains($expectedFilter, $route['filter'], "Route {$method} {$path} missing filter {$expectedFilter}");
                }
            }
        }

        $removeRoute = $this->findRouteOptions($routes, 'prescription/remove/([0-9]+)', 'POST');
        self::assertNotNull($removeRoute);
        self::assertSame('\App\Controllers\Prescription::delete/$1', $removeRoute['handler']);
        self::assertContains('permission:prescriptions,delete', $removeRoute['filter']);
    }

    public function testModelRestoresTenantCallbacksAndFailsClosedWithoutClinicContext(): void
    {
        $model = new PrescriptionModel($this->sqlite);

        self::assertContains('enforceTenantScope', $this->getProtected($model, PrescriptionModel::class, 'beforeFind'));
        self::assertContains('enforceTenantScope', $this->getProtected($model, PrescriptionModel::class, 'beforeUpdate'));
        self::assertContains('validateActiveClinicPatientForUpdate', $this->getProtected($model, PrescriptionModel::class, 'beforeUpdate'));
        self::assertContains('enforceTenantScope', $this->getProtected($model, PrescriptionModel::class, 'beforeDelete'));
        self::assertContains('setClinicId', $this->getProtected($model, PrescriptionModel::class, 'beforeInsert'));
        self::assertContains('validateActiveClinicPatientForInsert', $this->getProtected($model, PrescriptionModel::class, 'beforeInsert'));

        $ownRxId = $this->seedPrescription($this->clinicA, $this->patientAId);

        session()->remove('active_clinic_id');
        ApiRuntimeContext::clear();

        $patientAId = $this->patientAId;
        foreach ([
            static fn () => $model->find($ownRxId),
            static fn () => $model->update($ownRxId, ['instructions' => 'Updated instructions without context']),
            static fn () => $model->delete($ownRxId),
            static fn () => $model->insert([
                'patient_id' => $patientAId,
                'medication_name' => '[{"name":"Ibuprofen","dosage":"200mg","frequency":"1x","duration":"3d"}]',
                'prescribed_date' => '2026-12-01',
                'expiry_date' => '2026-12-31',
                'status' => 'active',
            ]),
        ] as $call) {
            try {
                $call();
                self::fail('Expected PageNotFoundException when active clinic context is missing.');
            } catch (PageNotFoundException $e) {
                self::assertStringContainsString('Tenant context required', $e->getMessage());
            }
        }
    }

    public function testDirectModelWriteBoundariesRejectForeignPatientsAndBlockCrossClinicUpdateDelete(): void
    {
        $model = new PrescriptionModel($this->sqlite);
        $ownRxId = $this->seedPrescription($this->clinicA, $this->patientAId, 'OwnMed', 'Initial own clinic instructions');
        $foreignRxId = $this->seedPrescription($this->clinicB, $this->patientBId, 'ForeignMed', 'Foreign clinic instructions');

        // 1. Direct insert with foreign patient fails closed
        try {
            $model->insert([
                'patient_id' => $this->patientBId,
                'medication_name' => '[{"name":"Ibuprofen","dosage":"400mg","frequency":"2x","duration":"5d"}]',
                'prescribed_date' => '2026-12-01',
                'expiry_date' => '2026-12-31',
                'status' => 'active',
            ]);
            self::fail('Expected DomainException on direct model insert with foreign patient.');
        } catch (DomainException $e) {
            self::assertSame('Selected patient does not belong to the active clinic.', $e->getMessage());
        }
        self::assertSame(2, $this->sqlite->table('prescriptions')->countAllResults());

        // 2. Direct insert with mismatched clinic_id fails closed
        try {
            $model->insert([
                'clinic_id' => $this->clinicB,
                'patient_id' => $this->patientAId,
                'medication_name' => '[{"name":"Ibuprofen","dosage":"400mg","frequency":"2x","duration":"5d"}]',
                'prescribed_date' => '2026-12-01',
                'expiry_date' => '2026-12-31',
                'status' => 'active',
            ]);
            self::fail('Expected DomainException on direct model insert with mismatched clinic_id.');
        } catch (DomainException $e) {
            self::assertSame('Prescription clinic does not match the active clinic.', $e->getMessage());
        }
        self::assertSame(2, $this->sqlite->table('prescriptions')->countAllResults());

        // 3. Direct update attempting to switch own prescription to foreign patient fails closed
        try {
            $model->update($ownRxId, ['patient_id' => $this->patientBId]);
            self::fail('Expected DomainException on direct model update with foreign patient.');
        } catch (DomainException $e) {
            self::assertSame('Selected patient does not belong to the active clinic.', $e->getMessage());
        }
        $ownRow = $this->sqlite->table('prescriptions')->where('id', $ownRxId)->get()->getRowArray();
        self::assertSame($this->patientAId, (int) $ownRow['patient_id']);

        // 4. Direct update targeting foreign prescription ID cannot mutate Clinic B row (beforeUpdate enforceTenantScope)
        $model->update($foreignRxId, ['instructions' => 'Attempted cross-clinic overwrite']);
        $foreignRow = $this->sqlite->table('prescriptions')->where('id', $foreignRxId)->get()->getRowArray();
        self::assertSame('Foreign clinic instructions', $foreignRow['instructions']);

        // 5. Direct update without patient_id succeeds on own clinic row
        self::assertTrue($model->update($ownRxId, ['instructions' => 'Updated own clinic instructions']));
        $ownAfterUpdate = $this->sqlite->table('prescriptions')->where('id', $ownRxId)->get()->getRowArray();
        self::assertSame('Updated own clinic instructions', $ownAfterUpdate['instructions']);

        // 6. Direct delete targeting foreign prescription ID cannot remove Clinic B row (beforeDelete enforceTenantScope)
        $model->delete($foreignRxId);
        self::assertNotNull($this->sqlite->table('prescriptions')->where('id', $foreignRxId)->get()->getRowArray());

        // 7. Direct delete on own prescription removes own row only
        $model->delete($ownRxId);
        self::assertNull($this->sqlite->table('prescriptions')->where('id', $ownRxId)->get()->getRowArray());
        self::assertNotNull($this->sqlite->table('prescriptions')->where('id', $foreignRxId)->get()->getRowArray());
    }

    public function testSeededMalformedForeignLinkConcealmentAcrossModelAndController(): void
    {
        $ownRxId = $this->seedPrescription($this->clinicA, $this->patientAId, 'OwnCleanMed', 'Own clean instructions');
        $malformedRxId = $this->seedPrescription($this->clinicA, $this->patientBId, 'AmoxicillinMal', 'Malformed link clinical evidence');
        $foreignRxId = $this->seedPrescription($this->clinicB, $this->patientBId, 'ClinicBMed', 'Clinic B clinical evidence');

        $model = new PrescriptionModel($this->sqlite);

        // Model list & count preserve own and malformed clinical row without foreign PII
        self::assertSame(2, $model->countPrescriptionsByClinic($this->clinicA));
        self::assertSame(0, $model->countPrescriptionsByClinic($this->clinicA, 'ForeignSecretName'));
        self::assertSame(0, $model->countPrescriptionsByClinic($this->clinicA, '0599888777'));

        $rows = $model->getPrescriptionsByClinic($this->clinicA, 20, 0);
        $byId = array_column($rows, null, 'id');
        self::assertCount(2, $byId);
        self::assertSame('OwnPatient', $byId[$ownRxId]['first_name'] ?? null);
        self::assertNull($byId[$malformedRxId]['matched_patient_id'] ?? null);
        self::assertNull($byId[$malformedRxId]['first_name'] ?? null);
        self::assertNull($byId[$malformedRxId]['last_name'] ?? null);
        self::assertNull($byId[$malformedRxId]['phone'] ?? null);
        self::assertNull($byId[$malformedRxId]['patient_number'] ?? null);

        // Search by foreign patient name/phone yields zero rows
        self::assertSame([], $model->getPrescriptionsByClinic($this->clinicA, 20, 0, 'ForeignSecretName'));
        self::assertSame([], $model->getPrescriptionsByClinic($this->clinicA, 20, 0, '0599888777'));

        // INNER-joined model lookups fail closed on malformed and foreign links
        self::assertNotNull($model->getPrescriptionWithPatientInfo($ownRxId));
        self::assertNull($model->getPrescriptionWithPatientInfo($malformedRxId));
        self::assertNull($model->getPrescriptionWithPatientInfo($foreignRxId));
        self::assertSame([], $model->searchPrescriptions('ForeignSecretName'));
        self::assertSame([], $model->searchPrescriptions('AmoxicillinMal'));
        self::assertCount(1, $model->getPrescriptionsByPatient($this->patientAId));
        self::assertSame([], $model->getPrescriptionsByPatient($this->patientBId));
        self::assertCount(1, $model->getPrescriptionHistory($this->patientAId));
        self::assertSame([], $model->getPrescriptionHistory($this->patientBId));

        // Controller list/search endpoint conceals foreign PII and foreign patient_id
        $controller = $this->buildController();
        $this->attachRequest($controller, 'prescriptions/get-prescriptions', ['draw' => 1, 'start' => 0, 'length' => 10], [], true);
        $listResp = $controller->getPrescriptionsData();
        self::assertSame(200, $listResp->getStatusCode());
        $listJson = json_decode((string) $listResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('ForeignSecretName', (string) $listResp->getBody());
        self::assertStringNotContainsString('0599888777', (string) $listResp->getBody());
        self::assertStringNotContainsString('PAT-B-1', (string) $listResp->getBody());

        $listById = array_column($listJson['data'], null, 'id');
        self::assertSame('OwnPatient Alpha', $listById[$ownRxId]['patient_name']);
        self::assertSame($this->patientAId, $listById[$ownRxId]['patient_id']);
        self::assertSame('', $listById[$malformedRxId]['patient_name']);
        self::assertSame('', $listById[$malformedRxId]['patient_number']);
        self::assertSame('', $listById[$malformedRxId]['phone']);
        self::assertSame(0, $listById[$malformedRxId]['patient_id']);

        // Controller search for foreign patient returns empty results
        $this->attachRequest($controller, 'prescription/get-prescriptions', [
            'draw' => 2,
            'start' => 0,
            'length' => 10,
            'search' => ['value' => 'ForeignSecretName'],
        ], [], true);
        $searchJson = json_decode((string) $controller->getPrescriptionsData()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $searchJson['recordsFiltered']);
        self::assertSame([], $searchJson['data']);

        // Controller show/edit/print fail closed (404) on malformed/foreign rows as appropriate
        foreach ([$malformedRxId, $foreignRxId] as $blockedId) {
            try {
                $this->attachRequest($controller, "prescription/{$blockedId}");
                $controller->show($blockedId);
                self::fail("Expected 404 on show({$blockedId})");
            } catch (PageNotFoundException) {
                self::assertTrue(true);
            }

            try {
                $this->attachRequest($controller, "prescriptions/{$blockedId}/print");
                $controller->print($blockedId);
                self::fail("Expected 404 on print({$blockedId})");
            } catch (PageNotFoundException) {
                self::assertTrue(true);
            }
        }

        // Cross-clinic edit() and create?patient_id=foreign fail closed (404)
        try {
            $this->attachRequest($controller, "prescription/{$foreignRxId}/edit");
            $controller->edit($foreignRxId);
            self::fail('Expected 404 on cross-clinic edit()');
        } catch (PageNotFoundException) {
            self::assertTrue(true);
        }

        try {
            $this->attachRequest($controller, 'prescriptions/create', [], ['patient_id' => (string) $this->patientBId]);
            $controller->create();
            self::fail('Expected 404 on create() with foreign patient_id');
        } catch (PageNotFoundException) {
            self::assertTrue(true);
        }

        // ApiRuntimeContext without session active_clinic_id still enforces model boundaries
        session()->remove('active_clinic_id');
        ApiRuntimeContext::setClinicId($this->clinicA);
        try {
            $model->insert([
                'patient_id' => $this->patientBId,
                'medication_name' => '[{"name":"Ibuprofen","dosage":"200mg","frequency":"1x","duration":"3d"}]',
                'prescribed_date' => '2026-12-01',
                'expiry_date' => '2026-12-31',
                'status' => 'active',
            ]);
            self::fail('Expected DomainException under ApiRuntimeContext for foreign patient.');
        } catch (DomainException $e) {
            self::assertSame('Selected patient does not belong to the active clinic.', $e->getMessage());
        } finally {
            ApiRuntimeContext::clear();
            session()->set('active_clinic_id', $this->clinicA);
        }
    }

    private function assertRejectedPatient(RedirectResponse $response, string $path): void
    {
        $location = $response->getHeaderLine('Location');
        self::assertMatchesRegularExpression('#^'.preg_quote(base_url($path), '#').'\?retry=([a-f0-9]{32})$#D', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $retry = \App\Libraries\ClinicalFormRetry::take(session(), $path, $query['retry'], false);
        self::assertSame($path, $retry['path']);
        self::assertSame('Selected patient does not belong to the active clinic.', $retry['error']);
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
    }

    public function testControllerCreateUpdateAndDeleteEnforceActiveClinicOwnershipAcrossAliases(): void
    {
        $ownRxId = $this->seedPrescription($this->clinicA, $this->patientAId, 'InitialMed', 'Initial valid instructions');
        $foreignRxId = $this->seedPrescription($this->clinicB, $this->patientBId, 'ClinicBMed', 'Clinic B valid instructions');

        $controller = $this->buildController();

        $validMedicines = [[
            'name' => 'Amoxicillin',
            'dosage' => '500mg',
            'frequency' => 'Twice daily',
            'duration' => '7 days',
        ]];

        // 1. store() rejects foreign patient_id and nonexistent patient_id on both route aliases
        foreach (['prescription/store', 'prescriptions/store'] as $idx => $path) {
            $badPatientId = $idx === 0 ? $this->patientBId : 999999;
            $this->attachRequest($controller, $path, [
                'patient_id' => (string) $badPatientId,
                'medicines' => $validMedicines,
                'instructions' => 'Take after meals for seven days',
                'prescribed_date' => '2026-12-01',
                'expiry_date' => '2026-12-31',
            ]);
            $res = $controller->store();
            self::assertInstanceOf(RedirectResponse::class, $res);
            $this->assertRejectedPatient($res, 'prescription/create');
        }
        self::assertSame(2, $this->sqlite->table('prescriptions')->countAllResults());

        // Locked success case covered by PrescriptionWorkflowTest on MariaDB.
        // 3. update() rejects foreign patient_id on own prescription and leaves row unchanged
        foreach (["prescription/{$ownRxId}/update", "prescriptions/{$ownRxId}/update"] as $idx => $path) {
            $badPatientId = $idx === 0 ? $this->patientBId : 999999;
            $this->attachRequest($controller, $path, [
                'record_revision' => PrescriptionModel::editRevision(
                    $this->sqlite->table('prescriptions')->where('id', $ownRxId)->get()->getRowArray()
                ),
                'original_patient_id' => (string) $this->patientAId,
                'patient_id' => (string) $badPatientId,
                'medicines' => $validMedicines,
                'instructions' => 'Tampered instructions should not persist',
                'prescribed_date' => '2026-12-02',
                'expiry_date' => '2026-12-31',
                'status' => 'active',
            ]);
            $updRes = $controller->update($ownRxId);
            self::assertInstanceOf(RedirectResponse::class, $updRes);
            $this->assertRejectedPatient($updRes, "prescription/{$ownRxId}/edit");
        }
        $afterRejectedUpd = $this->sqlite->table('prescriptions')->where('id', $ownRxId)->get()->getRowArray();
        self::assertSame($this->patientAId, (int) $afterRejectedUpd['patient_id']);
        self::assertSame('Initial valid instructions', $afterRejectedUpd['instructions']);

        // 4. update() on foreign prescription throws 404
        try {
            $this->attachRequest($controller, "prescription/{$foreignRxId}/update", [
                'patient_id' => (string) $this->patientAId,
                'medicines' => $validMedicines,
                'instructions' => 'Attempted foreign overwrite',
                'prescribed_date' => '2026-12-02',
                'status' => 'active',
            ]);
            $controller->update($foreignRxId);
            self::fail('Expected 404 on cross-clinic update.');
        } catch (PageNotFoundException) {
            self::assertTrue(true);
        }

        // Locked success case covered by PrescriptionWorkflowTest on MariaDB.
        // Neither cross-clinic requests nor same-clinic requests missing confirmation can delete.
        $this->attachRequest($controller, "prescriptions/{$foreignRxId}", [], [], true);
        $foreignDelJson = json_decode((string) $controller->delete($foreignRxId)->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($foreignDelJson['success']);
        self::assertNotNull($this->sqlite->table('prescriptions')->where('id', $foreignRxId)->get()->getRowArray());

        $this->attachRequest($controller, "prescription/remove/{$ownRxId}", [], [], true);
        $own = $controller->remove($ownRxId);
        self::assertSame(409, $own->getStatusCode());
        $ownDelJson = json_decode((string) $own->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($ownDelJson['success']);
        self::assertTrue($ownDelJson['requires_review']);
        self::assertSame($afterRejectedUpd, $this->sqlite->table('prescriptions')->where('id', $ownRxId)->get()->getRowArray());
    }

    public function testControllerMissingTenantContextPreservesDenialSemantics(): void
    {
        $controller = $this->buildController(false);

        $this->attachRequest($controller, 'prescriptions');
        self::assertInstanceOf(RedirectResponse::class, $controller->index());

        $this->attachRequest($controller, 'prescription/create');
        self::assertInstanceOf(RedirectResponse::class, $controller->create());

        $this->attachRequest($controller, 'prescription/store');
        self::assertInstanceOf(RedirectResponse::class, $controller->store());

        $this->attachRequest($controller, 'prescription/get-prescriptions', ['draw' => 1], [], true);
        $listRes = $controller->getPrescriptionsData();
        self::assertSame(403, $listRes->getStatusCode());

        $this->attachRequest($controller, 'prescriptions/stats', [], [], true);
        $statsRes = $controller->getPrescriptionStats();
        self::assertSame(403, $statsRes->getStatusCode());

        $this->attachRequest($controller, 'prescription/1', [], [], true);
        $delRes = $controller->delete(1);
        self::assertSame(403, $delRes->getStatusCode());
    }
}
