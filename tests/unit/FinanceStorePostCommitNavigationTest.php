<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Finance;
use App\Models\AppointmentModel;
use App\Models\ClinicUserModel;
use App\Models\ExaminationModel;
use App\Models\FinanceModel;
use App\Models\FinancePaymentModel;
use App\Models\PatientModel;
use App\Models\ProviderPayoutModel;
use App\Models\TreatmentModel;
use App\Services\ActivityLogger;
use App\Services\ClinicalChargeLineService;
use App\Services\FinanceMutationService;
use App\Services\FinanceSettlementService;
use App\Services\FinanceTreasuryService;
use App\Services\PermissionService;
use App\Services\WhatsAppWorkflowService;
use CodeIgniter\Database\SQLite3\Connection as SQLite3Connection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;

final class MemoryFinanceStoreResult extends \CodeIgniter\Database\SQLite3\Result
{
}

final class MemoryFinanceStorePreparedQuery extends \CodeIgniter\Database\SQLite3\PreparedQuery
{
}

final class MemoryFinanceStoreBuilder extends \CodeIgniter\Database\SQLite3\Builder
{
}

/**
 * In-memory SQLite3 connection with transaction counters and MySQL lock-clause
 * stripping so real FinanceModel / FinanceCheckoutRequestService / FinanceCreationGuard
 * execute in an isolated in-memory SQLite3 database without connecting to MySQL.
 * FOR UPDATE / NOWAIT clauses are stripped, so this harness cannot prove MariaDB row-level locking.
 */
final class MemoryFinanceStoreConnection extends SQLite3Connection
{
    public int $beginCount = 0;
    public int $commitCount = 0;
    public int $rollbackCount = 0;

    public function transBegin(bool $testMode = false): bool
    {
        $ok = parent::transBegin($testMode);
        if ($ok) {
            $this->beginCount++;
        }
        return $ok;
    }

    public function transCommit(): bool
    {
        $ok = parent::transCommit();
        if ($ok) {
            $this->commitCount++;
        }
        return $ok;
    }

    public function transRollback(): bool
    {
        $ok = parent::transRollback();
        if ($ok) {
            $this->rollbackCount++;
        }
        return $ok;
    }

    public function query(string $sql, $binds = null, bool $setEscapeFlags = true, string $queryClass = '')
    {
        $normalized = preg_replace('/\s+FOR\s+UPDATE(?:\s+NOWAIT)?\b/i', '', $sql) ?? $sql;
        return parent::query($normalized, $binds, $setEscapeFlags, $queryClass);
    }
}

final class TestableFinanceStoreController extends Finance
{
    public array $capturedView = [];

    public function __construct(
        MemoryFinanceStoreConnection $db,
        FinanceModel $financeModel,
        FinancePaymentModel $financePaymentModel,
        PatientModel $patientModel,
        AppointmentModel $appointmentModel,
        ExaminationModel $examinationModel,
        TreatmentModel $treatmentModel,
        ClinicUserModel $clinicUserModel,
        ProviderPayoutModel $providerPayoutModel,
        ClinicalChargeLineService $chargeLineService,
        PermissionService $permissionService,
        ActivityLogger $activityLogger,
        WhatsAppWorkflowService $whatsAppWorkflowService
    ) {
        $this->db = $db;
        $this->storageService = new \App\Services\StorageService($db);
        $this->financeModel = $financeModel;
        $this->financePaymentModel = $financePaymentModel;
        $this->patientModel = $patientModel;
        $this->appointmentModel = $appointmentModel;
        $this->examinationModel = $examinationModel;
        $this->treatmentModel = $treatmentModel;
        $this->clinicUserModel = $clinicUserModel;
        $this->providerPayoutModel = $providerPayoutModel;
        $this->chargeLineService = $chargeLineService;
        $this->permissionService = $permissionService;
        $this->activityLogger = $activityLogger;
        $this->whatsAppWorkflowService = $whatsAppWorkflowService;
        $this->financeTreasuryService = new FinanceTreasuryService();
        $this->financeMutationService = new FinanceMutationService($db, $this->financeTreasuryService);
        $this->financeSettlementService = new FinanceSettlementService($db, $this->financeTreasuryService);
    }

    public function setTestRequest(IncomingRequest $request): void
    {
        $this->request = $request;
        Services::injectMock('request', $request);
        $this->response = Services::response();
        $this->validator = Services::validation();
    }

    protected function view(string $view, array $data = [], array $options = []): string
    {
        $this->capturedView = ['view' => $view, 'data' => $data];
        return $view;
    }

    public function callResolveTransactionReturnTo($rawReturnTo, int $clinicId, ?int $patientId): ?string
    {
        $ref = new \ReflectionMethod(Finance::class, 'resolveTransactionReturnTo');
        return $ref->invoke($this, $rawReturnTo, $clinicId, $patientId);
    }
}

/**
 * Isolated in-memory SQLite3 regression tests (MySQL FOR UPDATE / NOWAIT clauses stripped;
 * cannot prove MariaDB row-level locking) for:
 *  - P1: Post-commit return_to lookup failure isolation in Finance::store()
 *  - P2: Plural/singular GET detail/list aliases, arbitrary descendant rejection,
 *        clinic/patient verification, and custom-role RBAC checks
 *  - P3: Idempotent checkout replay post-commit return_to parity, RBAC fallback,
 *        and lookup/permission failure isolation
 */
final class FinanceStorePostCommitNavigationTest extends CIUnitTestCase
{
    private ?MemoryFinanceStoreConnection $memoryDb = null;

    protected function tearDown(): void
    {
        if ($this->memoryDb !== null) {
            $this->memoryDb->close();
            $this->memoryDb = null;
        }
        config('FinanceCheckout')->enabled = false;
        Services::reset(true);
        session()->remove(['active_clinic_id', 'user_id', '_ci_old_input', 'error', 'errors', 'success']);
        parent::tearDown();
    }

    private function createMemoryDb(): MemoryFinanceStoreConnection
    {
        $db = new MemoryFinanceStoreConnection([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug' => true,
        ]);
        $db->initialize();

        $ddl = [
            'clinics (id INTEGER PRIMARY KEY, status TEXT, timezone TEXT)',
            'settings (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER NULL, setting_key TEXT, setting_value TEXT, setting_type TEXT)',
            'patients (id INTEGER PRIMARY KEY, clinic_id INTEGER, first_name TEXT, last_name TEXT, phone TEXT)',
            'examinations (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER)',
            'appointments (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER)',
            'treatments (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER)',
            'activity_logs (id INTEGER PRIMARY KEY, clinic_id INTEGER, user_id INTEGER, action TEXT,
                entity_type TEXT, entity_id INTEGER, description TEXT, metadata TEXT, ip_address TEXT,
                created_at TEXT, updated_at TEXT)',
            'finances (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER,
                patient_id INTEGER,
                examination_id INTEGER NULL,
                transaction_id TEXT,
                transaction_type TEXT,
                amount REAL,
                currency TEXT,
                amount_original REAL,
                exchange_rate REAL,
                payment_method TEXT,
                liquidity_account TEXT NULL,
                payment_status TEXT,
                description TEXT NULL,
                service_type TEXT,
                service_details TEXT NULL,
                discount_amount REAL,
                tax_percentage REAL,
                tax_amount REAL,
                total_amount REAL,
                amount_paid REAL,
                balance_due REAL,
                due_date TEXT NULL,
                paid_date TEXT NULL,
                transaction_date TEXT NULL,
                notes TEXT NULL,
                created_by INTEGER,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )',
            'finance_payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER,
                finance_id INTEGER,
                amount REAL,
                currency TEXT NULL,
                amount_original REAL NULL,
                exchange_rate REAL NULL,
                type TEXT,
                payment_method TEXT,
                liquidity_account TEXT NULL,
                payment_date TEXT NULL,
                notes TEXT NULL,
                related_payment_id INTEGER NULL,
                created_by INTEGER,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )',
            'finance_checkout_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER,
                patient_id INTEGER,
                examination_id INTEGER NULL,
                request_key TEXT,
                request_hash TEXT,
                finance_id INTEGER NULL,
                payment_id INTEGER NULL,
                completed_at TEXT NULL,
                created_by INTEGER,
                created_at TEXT NULL
            )',
            'provider_payouts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER,
                finance_id INTEGER,
                patient_id INTEGER,
                provider_user_id INTEGER NULL,
                provider_name TEXT NULL,
                provider_share_amount REAL,
                provider_paid_amount REAL,
                provider_balance_due REAL,
                status TEXT
            )',
        ];
        foreach ($ddl as $table) {
            $db->query('CREATE TABLE ' . $table);
        }

        $db->query("INSERT INTO settings (clinic_id, setting_key, setting_value) VALUES (18, 'currency', 'ILS')");
        $db->query("INSERT INTO clinics VALUES (18, 'active', 'Asia/Hebron'), (99, 'active', 'Asia/Hebron')");
        $db->query("INSERT INTO patients VALUES (263, 18, 'Amal', 'QA', '0599000001'), (999, 99, 'Foreign', 'Patient', '0599000999')");
        $db->query("INSERT INTO examinations VALUES (55, 18, 263), (56, 18, 264), (57, 99, 999)");
        $db->query("INSERT INTO appointments VALUES (209, 18, 263), (210, 18, 999), (211, 99, 263)");
        $db->query("INSERT INTO treatments VALUES (77, 18, 263), (78, 18, 999), (79, 99, 263)");

        $this->memoryDb = $db;
        return $db;
    }

    /**
     * Explicit role-permission double backed by a strict grant map (never an all-allow mock).
     *
     * @param array<int, array<string, array<int, string>>> $grantsByUserId
     */
    private function makeSelectivePermissionService(array $grantsByUserId): PermissionService
    {
        return new class ($grantsByUserId) extends PermissionService {
            private array $grants;

            public function __construct(array $grants)
            {
                $this->grants = $grants;
            }

            public function hasPermission($userId, $module, $action)
            {
                $allowed = $this->grants[(int) $userId][(string) $module] ?? [];
                return in_array((string) $action, $allowed, true);
            }

            // These custom roles have no primary staff-compensation authority.
            public function maySeeTeamEarnings(int $actor, string $action = 'view'): bool
            {
                return false;
            }
        };
    }

    private function makeScopedModelStub(string $modelClass, array $rowsById, ?callable $onFind = null): object
    {
        return match ($modelClass) {
            PatientModel::class => new class ($rowsById, $onFind) extends PatientModel {
                private array $rows;
                private ?int $filteredClinicId = null;
                private $onFind;
                public function __construct(array $rows, ?callable $onFind) { $this->rows = $rows; $this->onFind = $onFind; }
                public function where($key, $value = null, ?bool $escape = null)
                {
                    if ($key === 'clinic_id') {
                        $clone = clone $this;
                        $clone->filteredClinicId = (int) $value;
                        return $clone;
                    }
                    return $this;
                }
                public function find($id = null)
                {
                    if ($this->onFind !== null) {
                        ($this->onFind)((int) $id, $this->filteredClinicId);
                    }
                    $row = $this->rows[(int) $id] ?? null;
                    if ($row !== null && $this->filteredClinicId !== null && (int) ($row['clinic_id'] ?? 0) !== $this->filteredClinicId) {
                        return null;
                    }
                    return $row;
                }
            },
            AppointmentModel::class => new class ($rowsById, $onFind) extends AppointmentModel {
                private array $rows;
                private ?int $filteredClinicId = null;
                private $onFind;
                public function __construct(array $rows, ?callable $onFind) { $this->rows = $rows; $this->onFind = $onFind; }
                public function where($key, $value = null, ?bool $escape = null)
                {
                    if ($key === 'clinic_id') {
                        $clone = clone $this;
                        $clone->filteredClinicId = (int) $value;
                        return $clone;
                    }
                    return $this;
                }
                public function find($id = null)
                {
                    if ($this->onFind !== null) {
                        ($this->onFind)((int) $id, $this->filteredClinicId);
                    }
                    $row = $this->rows[(int) $id] ?? null;
                    if ($row !== null && $this->filteredClinicId !== null && (int) ($row['clinic_id'] ?? 0) !== $this->filteredClinicId) {
                        return null;
                    }
                    return $row;
                }
            },
            ExaminationModel::class => new class ($rowsById, $onFind) extends ExaminationModel {
                private array $rows;
                private ?int $filteredClinicId = null;
                private $onFind;
                public function __construct(array $rows, ?callable $onFind) { $this->rows = $rows; $this->onFind = $onFind; }
                public function where($key, $value = null, ?bool $escape = null)
                {
                    if ($key === 'clinic_id') {
                        $clone = clone $this;
                        $clone->filteredClinicId = (int) $value;
                        return $clone;
                    }
                    return $this;
                }
                public function find($id = null)
                {
                    if ($this->onFind !== null) {
                        ($this->onFind)((int) $id, $this->filteredClinicId);
                    }
                    $row = $this->rows[(int) $id] ?? null;
                    if ($row !== null && $this->filteredClinicId !== null && (int) ($row['clinic_id'] ?? 0) !== $this->filteredClinicId) {
                        return null;
                    }
                    return $row;
                }
            },
            TreatmentModel::class => new class ($rowsById, $onFind) extends TreatmentModel {
                private array $rows;
                private ?int $filteredClinicId = null;
                private $onFind;
                public function __construct(array $rows, ?callable $onFind) { $this->rows = $rows; $this->onFind = $onFind; }
                public function where($key, $value = null, ?bool $escape = null)
                {
                    if ($key === 'clinic_id') {
                        $clone = clone $this;
                        $clone->filteredClinicId = (int) $value;
                        return $clone;
                    }
                    return $this;
                }
                public function find($id = null)
                {
                    if ($this->onFind !== null) {
                        ($this->onFind)((int) $id, $this->filteredClinicId);
                    }
                    $row = $this->rows[(int) $id] ?? null;
                    if ($row !== null && $this->filteredClinicId !== null && (int) ($row['clinic_id'] ?? 0) !== $this->filteredClinicId) {
                        return null;
                    }
                    return $row;
                }
            },
        };
    }

    private function buildHarness(array $options = []): array
    {
        $db = $this->createMemoryDb();
        $clinicId = (int) ($options['clinic_id'] ?? 18);
        $userId = (int) ($options['user_id'] ?? 77);
        $grants = $options['grants'] ?? [
            77 => [
                'finance' => ['create', 'view', 'edit'],
                'patients' => ['view'],
                'appointments' => ['view'],
                'examinations' => ['view'],
                'treatments' => ['view'],
            ],
        ];

        $settingsStub = new class {
            public function get(string $key, $default = null)
            {
                return $key === 'currency' ? 'ILS' : $default;
            }
            public function getCurrencySymbol(): string
            {
                return '₪';
            }
            public function getTimezone(): string
            {
                return 'Asia/Hebron';
            }
        };
        Services::injectMock('settings', $settingsStub);

        $financeModel = new FinanceModel($db);
        $financePaymentModel = new FinancePaymentModel($db);

        $patientModel = $this->makeScopedModelStub(PatientModel::class, [
            263 => ['id' => 263, 'clinic_id' => 18, 'first_name' => 'Amal', 'last_name' => 'QA', 'phone' => '0599000001'],
            999 => ['id' => 999, 'clinic_id' => 99, 'first_name' => 'Foreign', 'last_name' => 'Patient', 'phone' => '0599000999'],
        ]);

        $appointmentModel = $this->makeScopedModelStub(AppointmentModel::class, [
            209 => ['id' => 209, 'clinic_id' => 18, 'patient_id' => 263],
            210 => ['id' => 210, 'clinic_id' => 18, 'patient_id' => 999],
            211 => ['id' => 211, 'clinic_id' => 99, 'patient_id' => 263],
        ], $options['on_appointment_find'] ?? null);

        $examinationModel = $this->makeScopedModelStub(ExaminationModel::class, [
            55 => ['id' => 55, 'clinic_id' => 18, 'patient_id' => 263],
            56 => ['id' => 56, 'clinic_id' => 18, 'patient_id' => 264],
            57 => ['id' => 57, 'clinic_id' => 99, 'patient_id' => 263],
        ]);

        $treatmentModel = $this->makeScopedModelStub(TreatmentModel::class, [
            77 => ['id' => 77, 'clinic_id' => 18, 'patient_id' => 263],
            78 => ['id' => 78, 'clinic_id' => 18, 'patient_id' => 999],
            79 => ['id' => 79, 'clinic_id' => 99, 'patient_id' => 263],
        ]);

        $clinicUserModel = $this->getMockBuilder(ClinicUserModel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getActiveUserDirectoryByClinic'])
            ->getMock();
        $clinicUserModel->method('getActiveUserDirectoryByClinic')->willReturn([]);

        $providerPayoutModel = $this->getMockBuilder(ProviderPayoutModel::class)
            ->disableOriginalConstructor()
            ->getMock();

        $chargeLineService = new class extends ClinicalChargeLineService {
            public array $markInvoicedCalls = [];
            public function __construct() {}
            public function getInvoiceableForPatient(int $clinicId, int $patientId): array
            {
                return [
                    ['id' => 1, 'clinic_id' => $clinicId, 'patient_id' => $patientId, 'net_production_amount' => '120.00', 'currency' => 'ILS', 'procedure_name' => 'Filling'],
                ];
            }
            public function prepareInvoiceSelection(int $clinicId, int $patientId, array $selectedIds, mixed $prices = []): array
            {
                return [
                    'success' => true,
                    'rows' => [['id' => 1, 'clinic_id' => $clinicId, 'patient_id' => $patientId, 'net_production_amount' => '120.00', 'currency' => 'ILS']],
                    'total' => 120.0,
                    'currency' => 'ILS',
                    'service_details' => 'Filling',
                    'examination_id' => 55,
                ];
            }
            public function markInvoiced(int $clinicId, array $ids, int $financeId, ?array $expectedRows = null, array $changes = []): bool
            {
                $this->markInvoicedCalls[] = ['clinic_id' => $clinicId, 'ids' => $ids, 'finance_id' => $financeId];
                return true;
            }
        };

        $activityLogger = new class extends ActivityLogger {
            public array $calls = [];
            public function __construct() {}
            public function logFinanceActivity($action, $financeId, $description = '', ?array $metadata = null)
            {
                $this->calls[] = ['action' => $action, 'finance_id' => (int) $financeId, 'description' => (string) $description];
                return true;
            }
        };

        $whatsAppService = new class extends WhatsAppWorkflowService {
            public array $calls = [];
            public function __construct() {}
            public function queueInvoicePaymentReminder(int $clinicId, int $financeId, ?int $actorUserId = null, ?string $workflowSuffix = null): array
            {
                $this->calls[] = ['clinic_id' => $clinicId, 'finance_id' => $financeId, 'actor_user_id' => $actorUserId, 'reason' => $workflowSuffix];
                return ['queued' => true];
            }
        };

        $permissionService = $this->makeSelectivePermissionService($grants);

        session()->set('active_clinic_id', $clinicId);
        session()->set('user_id', $userId);

        $controller = new TestableFinanceStoreController(
            $db,
            $financeModel,
            $financePaymentModel,
            $patientModel,
            $appointmentModel,
            $examinationModel,
            $treatmentModel,
            $clinicUserModel,
            $providerPayoutModel,
            $chargeLineService,
            $permissionService,
            $activityLogger,
            $whatsAppService
        );

        return compact('controller', 'db', 'financeModel', 'activityLogger', 'whatsAppService', 'chargeLineService');
    }

    private function makePostRequest(array $post): IncomingRequest
    {
        $appConfig = config(App::class);
        $uri = new SiteURI($appConfig, 'http://localhost/finance/store');
        $request = new class ($appConfig, $uri, null, new UserAgent(), $post) extends IncomingRequest {
            private array $postData;
            public function __construct($config, $uri, $body, $userAgent, array $postData)
            {
                parent::__construct($config, $uri, $body, $userAgent);
                $this->postData = $postData;
                $this->setMethod('post');
                $this->setGlobal('post', $postData);
            }
            public function getPost($index = null, $filter = null, $flags = null)
            {
                if ($index === null) {
                    return $this->postData;
                }
                return $this->postData[$index] ?? null;
            }
            public function getVar($index = null, $filter = null, $flags = null)
            {
                if ($index === null) {
                    return $this->postData;
                }
                return $this->postData[$index] ?? null;
            }
        };
        return $request;
    }

    private function makeGetRequest(array $query): IncomingRequest
    {
        $appConfig = config(App::class);
        $uri = new SiteURI($appConfig, 'http://localhost/finance/create');
        $uri->setQueryArray($query);
        $request = new IncomingRequest($appConfig, $uri, null, new UserAgent());
        $request->setMethod('get');
        $request->setGlobal('get', $query);
        return $request;
    }

    public function testPostCommitAppointmentLookupExceptionPreservesCommittedInvoiceAndRedirectsTruthfully(): void
    {
        $lookupCallsAfterCommit = 0;
        $harness = null;
        $harness = $this->buildHarness([
            'on_appointment_find' => static function () use (&$harness, &$lookupCallsAfterCommit): void {
                if ($harness !== null && $harness['db']->commitCount > 0) {
                    $lookupCallsAfterCommit++;
                    throw new \RuntimeException('DB_SENTINEL_RAW_ERROR: appointment table unreachable after commit');
                }
            },
        ]);

        /** @var TestableFinanceStoreController $controller */
        $controller = $harness['controller'];
        /** @var MemoryFinanceStoreConnection $db */
        $db = $harness['db'];

        $controller->setTestRequest($this->makePostRequest([
            'patient_id' => '263',
            'transaction_type' => 'invoice',
            'clinical_charge_line_ids' => ['1'],
            'amount_original' => '120.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointment/209',
        ]));

        $response = $controller->store();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertNull(session()->getFlashdata('error'), 'Unexpected error flash: ' . (string) session()->getFlashdata('error') . ' | errors=' . json_encode(session()->getFlashdata('errors')));
        self::assertSame(1, $lookupCallsAfterCommit, 'Post-commit fault injection must fire after commit.');
        self::assertSame(1, $db->beginCount);
        self::assertSame(1, $db->commitCount);
        self::assertSame(0, $db->rollbackCount, 'Committed monetary write must never be rolled back.');

        $rows = $db->query('SELECT * FROM finances')->getResultArray();
        self::assertCount(1, $rows, 'Exactly one financial row must be persisted.');
        $persistedId = (int) $rows[0]['id'];
        self::assertSame(18, (int) $rows[0]['clinic_id']);
        self::assertSame(263, (int) $rows[0]['patient_id']);
        self::assertSame('invoice', $rows[0]['transaction_type']);

        self::assertCount(1, $harness['activityLogger']->calls);
        self::assertSame($persistedId, $harness['activityLogger']->calls[0]['finance_id']);
        self::assertCount(1, $harness['whatsAppService']->calls);
        self::assertCount(1, $harness['chargeLineService']->markInvoicedCalls);

        $target = (string) $response->getHeaderLine('Location');
        self::assertStringEndsWith('/finance/' . $persistedId, $target);
        self::assertSame('Financial transaction has been created successfully!', session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'), 'Committed write must never attach old input for accidental retry.');
        self::assertStringNotContainsString('DB_SENTINEL_RAW_ERROR', $target . ' ' . (string) session()->getFlashdata('success'));
    }

    public function testPostCommitLookupFailurePreservesCombinedCheckoutAndReplayIntegrity(): void
    {
        config('FinanceCheckout')->enabled = true;
        $checkoutKey = 'chk_post_commit_fault_0123456789abcdef';
        $harness = null;
        $harness = $this->buildHarness([
            'on_appointment_find' => static function () use (&$harness): void {
                if ($harness !== null && $harness['db']->commitCount > 0) {
                    throw new \RuntimeException('DB_SENTINEL_CHECKOUT_LOOKUP_ERR');
                }
            },
        ]);

        /** @var TestableFinanceStoreController $controller */
        $controller = $harness['controller'];
        /** @var MemoryFinanceStoreConnection $db */
        $db = $harness['db'];

        $payload = [
            'patient_id' => '263',
            'transaction_type' => 'invoice',
            'initial_receipt' => '1',
            'initial_payment_amount' => '50.00',
            'checkout_request_key' => $checkoutKey,
            'amount_original' => '120.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointments/209',
        ];

        $controller->setTestRequest($this->makePostRequest($payload));
        $response = $controller->store();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertNull(session()->getFlashdata('error'), 'Unexpected checkout error: ' . (string) session()->getFlashdata('error'));
        self::assertSame(1, $db->commitCount);
        self::assertSame(0, $db->rollbackCount);

        $finances = $db->query('SELECT * FROM finances')->getResultArray();
        $payments = $db->query('SELECT * FROM finance_payments')->getResultArray();
        $checkouts = $db->query('SELECT * FROM finance_checkout_requests')->getResultArray();
        self::assertCount(1, $finances);
        self::assertCount(1, $payments);
        self::assertCount(1, $checkouts);

        $persistedFinanceId = (int) $finances[0]['id'];
        $persistedPaymentId = (int) $payments[0]['id'];
        self::assertSame($persistedFinanceId, (int) $checkouts[0]['finance_id']);
        self::assertSame($persistedPaymentId, (int) $checkouts[0]['payment_id']);
        self::assertNotEmpty($checkouts[0]['completed_at']);

        $target = (string) $response->getHeaderLine('Location');
        self::assertStringEndsWith('/finance/' . $persistedFinanceId, $target);
        self::assertSame(lang('Finance.collectedAtIssue', ['120.00 ILS','50.00 ILS','70.00 ILS']), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        self::assertStringNotContainsString('DB_SENTINEL_CHECKOUT_LOOKUP_ERR', $target . ' ' . (string) session()->getFlashdata('success'));

        // Checkout replay with same checkout_request_key preserves original invoice/receipt with no duplicate write.
        session()->remove(['success', 'error', '_ci_old_input']);
        $controller->setTestRequest($this->makePostRequest($payload));
        $replay = $controller->store();

        self::assertInstanceOf(RedirectResponse::class, $replay);
        self::assertStringEndsWith('/finance/' . $persistedFinanceId, (string) $replay->getHeaderLine('Location'));
        self::assertSame(lang('Finance.checkoutAlreadyRecorded'), session()->getFlashdata('success'));
        self::assertCount(1, $db->query('SELECT * FROM finances')->getResultArray());
        self::assertCount(1, $db->query('SELECT * FROM finance_payments')->getResultArray());
    }

    public function testPostCommitFallbackRespectsCustomRoleRbacWithoutAuthWidening(): void
    {
        // Role A: finance.create + patients.view ONLY (no finance.view, no appointments.view)
        $harnessA = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create'],
                    'patients' => ['view'],
                ],
            ],
        ]);
        $harnessA['controller']->setTestRequest($this->makePostRequest([
            'patient_id' => '263',
            'transaction_type' => 'payment',
            'amount_original' => '50.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointments/209',
        ]));
        $respA = $harnessA['controller']->store();
        self::assertStringEndsWith('/patient/263', (string) $respA->getHeaderLine('Location'));
        self::assertSame('Financial transaction has been created successfully!', session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        self::assertSame(1, $harnessA['db']->table('activity_logs')->where('action','receipt_classify')->countAllResults());
        $harnessA['db']->close();
        $this->memoryDb = null;

        // Role B: finance.create + appointments.view ONLY (no finance.view, no patients.view)
        // When appointment lookup throws after commit, unverified appointments/209 must NOT be trusted,
        // and fallback must land on permitted appointments list rather than unauthorized finance/{id} or patient/{id}.
        $harnessB = null;
        $harnessB = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create'],
                    'appointments' => ['view'],
                ],
            ],
            'on_appointment_find' => static function () use (&$harnessB): void {
                if ($harnessB !== null && $harnessB['db']->commitCount > 0) {
                    throw new \RuntimeException('DB_ERR_ROLE_B');
                }
            },
        ]);
        $harnessB['controller']->setTestRequest($this->makePostRequest([
            'patient_id' => '263',
            'transaction_type' => 'payment',
            'amount_original' => '50.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointments/209',
        ]));
        $respB = $harnessB['controller']->store();
        self::assertStringEndsWith('/appointments', (string) $respB->getHeaderLine('Location'));
        self::assertSame('Financial transaction has been created successfully!', session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        $harnessB['db']->close();
        $this->memoryDb = null;

        // Role C: finance.create ONLY (no finance.view, no patients.view, no appointments.view, no dashboard.view)
        $harnessC = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create'],
                ],
            ],
        ]);
        // create() must not emit unpermitted patient/{id} fallback return_to
        $harnessC['controller']->setTestRequest($this->makeGetRequest([
            'patient_id' => '263',
            'return_to' => 'appointments/209',
        ]));
        $harnessC['controller']->create();
        self::assertNull($harnessC['controller']->capturedView['data']['return_to']);
        self::assertFalse($harnessC['controller']->capturedView['data']['teamEarnings']);
        self::assertFalse($harnessC['controller']->capturedView['data']['canAllocateProvider']);

        // store() commits and falls back to finance/create (permitted by finance.create)
        $harnessC['controller']->setTestRequest($this->makePostRequest([
            'patient_id' => '263',
            'transaction_type' => 'payment',
            'amount_original' => '50.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'patient/263',
        ]));
        $respC = $harnessC['controller']->store();
        self::assertStringEndsWith('/finance/create', (string) $respC->getHeaderLine('Location'));
        self::assertSame('Financial transaction has been created successfully!', session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        $harnessC['db']->close();
        $this->memoryDb = null;

        // Role D: permissionService throws during post-commit navigation check -> fail-closed fallback to finance/create with truthful success
        $harnessD = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create'],
                ],
            ],
        ]);
        $throwingPermissions = new class extends PermissionService {
            public function __construct() {}
            public function hasPermission($userId, $module, $action)
            {
                throw new \RuntimeException('RBAC_SENTINEL_ERROR');
            }
        };
        (new \ReflectionProperty(Finance::class, 'permissionService'))->setValue($harnessD['controller'], $throwingPermissions);
        $harnessD['controller']->setTestRequest($this->makePostRequest([
            'patient_id' => '263',
            'transaction_type' => 'payment',
            'amount_original' => '50.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointments/209',
        ]));
        $respD = $harnessD['controller']->store();
        self::assertSame(1, $harnessD['db']->commitCount);
        self::assertSame(0, $harnessD['db']->rollbackCount);
        self::assertStringEndsWith('/finance/create', (string) $respD->getHeaderLine('Location'));
        self::assertSame('Financial transaction has been created successfully!', session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        self::assertStringNotContainsString('RBAC_SENTINEL_ERROR', (string) $respD->getHeaderLine('Location') . ' ' . (string) session()->getFlashdata('success'));
    }

    public function testResolveReturnToCoversPluralAliasesClinicPatientScopeAndRejectsDescendantsAndDeniedRoles(): void
    {
        $harness = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create', 'view'],
                    'patients' => ['view'],
                    'appointments' => ['view'],
                    'examinations' => ['view'],
                    'treatments' => ['view'],
                ],
            ],
        ]);
        /** @var TestableFinanceStoreController $controller */
        $controller = $harness['controller'];
        $harness['db']->query("INSERT INTO finances (clinic_id, patient_id, transaction_id, transaction_type, amount, currency, amount_original, exchange_rate, payment_method, payment_status, service_type, discount_amount, tax_percentage, tax_amount, total_amount, amount_paid, balance_due, created_by) VALUES (18, 263, 'INV-18', 'invoice', 100, 'ILS', 100, 1, 'cash', 'pending', 'treatment', 0, 0, 0, 100, 0, 100, 77), (99, 999, 'INV-99', 'invoice', 100, 'ILS', 100, 1, 'cash', 'pending', 'treatment', 0, 0, 0, 100, 0, 100, 77)");
        $finRows = $harness['db']->query('SELECT id, clinic_id, patient_id FROM finances ORDER BY id ASC')->getResultArray();
        $ownedFinId = (int) $finRows[0]['id'];
        $foreignFinId = (int) $finRows[1]['id'];

        // Intended GET detail & list aliases (singular + plural)
        self::assertSame('appointment/209', $controller->callResolveTransactionReturnTo('appointment/209', 18, 263));
        self::assertSame('appointments/209', $controller->callResolveTransactionReturnTo('appointments/209', 18, 263));
        self::assertSame('appointments/209?tab=billing', $controller->callResolveTransactionReturnTo('appointments/209?tab=billing', 18, 263));
        self::assertSame('appointment?date=2026-12-03', $controller->callResolveTransactionReturnTo('appointment?date=2026-12-03', 18, 263));
        self::assertSame('appointments?view=all', $controller->callResolveTransactionReturnTo('appointments?view=all', 18, 263));
        self::assertSame('patient/263?tab=finances', $controller->callResolveTransactionReturnTo('patient/263?tab=finances', 18, 263));
        self::assertSame('patients/263?tab=finances', $controller->callResolveTransactionReturnTo('patients/263?tab=finances', 18, 263));
        self::assertSame('patient', $controller->callResolveTransactionReturnTo('patient', 18, 263));
        self::assertSame('patients', $controller->callResolveTransactionReturnTo('patients', 18, 263));
        self::assertSame('examination/55', $controller->callResolveTransactionReturnTo('examination/55', 18, 263));
        self::assertSame('examinations/55', $controller->callResolveTransactionReturnTo('examinations/55', 18, 263));
        self::assertSame('examinations', $controller->callResolveTransactionReturnTo('examinations', 18, 263));
        self::assertSame('treatment/77', $controller->callResolveTransactionReturnTo('treatment/77', 18, 263));
        self::assertSame('treatments/77', $controller->callResolveTransactionReturnTo('treatments/77', 18, 263));
        self::assertSame('treatments', $controller->callResolveTransactionReturnTo('treatments', 18, 263));
        self::assertSame('finance', $controller->callResolveTransactionReturnTo('finance', 18, 263));
        self::assertSame('finance/' . $ownedFinId, $controller->callResolveTransactionReturnTo('finance/' . $ownedFinId, 18, 263));

        // Plural and singular clinic/patient mismatches must be rejected
        self::assertNull($controller->callResolveTransactionReturnTo('appointments/209', 99, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('appointments/210', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('appointments/211', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('patients/999?tab=finances', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('patients/263', 99, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('patient/999', 18, null));
        self::assertNull($controller->callResolveTransactionReturnTo('examinations/56', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('examinations/57', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('treatments/78', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('treatments/79', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('finance/' . $foreignFinId, 18, 263));

        // Arbitrary descendants, workflow endpoints, trailing slashes, and protocol-relative strings must be rejected
        foreach ([
            'appointment/209/edit',
            'appointments/209/edit',
            'appointments/209/cancel',
            'appointments/209/print',
            'appointment/create',
            'appointments/store',
            'patient/263/edit',
            'patients/263/edit',
            'patients/263/imaging',
            'patients/263/odontogram-versions',
            'patients/263/arbitrary',
            'examination/55/edit',
            'examinations/55/print',
            'treatment/77/edit',
            'treatments/77/arbitrary',
            'finance/create',
            'finance/store',
            'finance/' . $ownedFinId . '/edit',
            'finance/' . $ownedFinId . '/mark-paid',
            'appointment/209/',
            'patients/263/',
            '//appointments/209',
            'appointment/0',
            'patients/0',
        ] as $rejectedTarget) {
            self::assertNull(
                $controller->callResolveTransactionReturnTo($rejectedTarget, 18, 263),
                "Descendant or non-GET target '{$rejectedTarget}' must be rejected."
            );
        }

        // Negative RBAC coverage: finance.create alone cannot navigate to appointments/patients/examinations/treatments/finance view routes
        $restricted = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create'],
                ],
            ],
        ])['controller'];

        foreach ([
            'appointment/209',
            'appointments/209',
            'appointments',
            'patient/263',
            'patients/263',
            'patients',
            'examination/55',
            'examinations/55',
            'examinations',
            'treatment/77',
            'treatments/77',
            'treatments',
            'finance',
            'finance/' . $ownedFinId,
        ] as $unpermittedTarget) {
            self::assertNull(
                $restricted->callResolveTransactionReturnTo($unpermittedTarget, 18, 263),
                "Actor with finance.create only must be denied return target '{$unpermittedTarget}'."
            );
        }

        // Cross-module negative coverage: appointments.view does not grant patients.view, and vice versa
        $apptOnly = $this->buildHarness([
            'grants' => [77 => ['finance' => ['create'], 'appointments' => ['view']]],
        ])['controller'];
        self::assertSame('appointments/209', $apptOnly->callResolveTransactionReturnTo('appointments/209', 18, 263));
        self::assertNull($apptOnly->callResolveTransactionReturnTo('patients/263', 18, 263));
        self::assertNull($apptOnly->callResolveTransactionReturnTo('finance', 18, 263));

        $patientOnly = $this->buildHarness([
            'grants' => [77 => ['finance' => ['create'], 'patients' => ['view']]],
        ])['controller'];
        self::assertSame('patients/263', $patientOnly->callResolveTransactionReturnTo('patients/263', 18, 263));
        self::assertNull($patientOnly->callResolveTransactionReturnTo('appointments/209', 18, 263));
        self::assertNull($patientOnly->callResolveTransactionReturnTo('appointments', 18, 263));
        self::assertNull($patientOnly->callResolveTransactionReturnTo('finance', 18, 263));
    }

    public function testIdempotentCheckoutReplayForCreateEditWithoutViewUsesFallbackAndDifferentAllowedReturnAlias(): void
    {
        config('FinanceCheckout')->enabled = true;

        // Case 1: finance.create + finance.edit ONLY (no finance.view, no patients.view, no appointments.view, no dashboard.view)
        $harnessNoView = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create', 'edit'],
                ],
            ],
        ]);
        $keyNoView = 'chk_replay_noview_0123456789abcdef';
        $payloadNoView = [
            'patient_id' => '263',
            'transaction_type' => 'invoice',
            'initial_receipt' => '1',
            'initial_payment_amount' => '50.00',
            'checkout_request_key' => $keyNoView,
            'amount_original' => '120.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointments/209',
        ];

        $harnessNoView['controller']->setTestRequest($this->makePostRequest($payloadNoView));
        $initialNoView = $harnessNoView['controller']->store();
        self::assertStringEndsWith('/finance/create', (string) $initialNoView->getHeaderLine('Location'));
        self::assertSame(lang('Finance.collectedAtIssue', ['120.00 ILS','50.00 ILS','70.00 ILS']), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));

        $persistedFinanceId = (int) $harnessNoView['db']->query('SELECT id FROM finances')->getRowArray()['id'];
        self::assertCount(2, $harnessNoView['activityLogger']->calls);
        self::assertCount(1, $harnessNoView['whatsAppService']->calls);

        // Replay requesting unauthorized finance/{id} must still fall back to /finance/create with checkoutAlreadyRecorded
        session()->remove(['success', 'error', '_ci_old_input']);
        $replayPayloadNoView = $payloadNoView;
        $replayPayloadNoView['return_to'] = 'finance/' . $persistedFinanceId;
        $harnessNoView['controller']->setTestRequest($this->makePostRequest($replayPayloadNoView));
        $replayNoView = $harnessNoView['controller']->store();

        self::assertInstanceOf(RedirectResponse::class, $replayNoView);
        self::assertStringEndsWith('/finance/create', (string) $replayNoView->getHeaderLine('Location'));
        self::assertSame(lang('Finance.checkoutAlreadyRecorded'), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        self::assertSame(2, $harnessNoView['db']->commitCount);
        self::assertSame(0, $harnessNoView['db']->rollbackCount);
        self::assertCount(1, $harnessNoView['db']->query('SELECT * FROM finances')->getResultArray());
        self::assertCount(1, $harnessNoView['db']->query('SELECT * FROM finance_payments')->getResultArray());
        self::assertCount(2, $harnessNoView['activityLogger']->calls);
        self::assertCount(1, $harnessNoView['whatsAppService']->calls);
        $harnessNoView['db']->close();
        $this->memoryDb = null;

        // Case 2: finance.create + finance.edit + appointments.view (no finance.view, no patients.view)
        // Initial checkout returns to appointment/209; replay returns to different allowed alias appointments/209?tab=billing,
        // and cross-patient / cross-clinic return_to on replay falls back to /appointments (never /finance/{id}).
        $harnessApptView = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create', 'edit'],
                    'appointments' => ['view'],
                ],
            ],
        ]);
        $keyApptView = 'chk_replay_alias_0123456789abcdef';
        $payloadApptView = [
            'patient_id' => '263',
            'transaction_type' => 'invoice',
            'initial_receipt' => '1',
            'initial_payment_amount' => '50.00',
            'checkout_request_key' => $keyApptView,
            'amount_original' => '120.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointment/209',
        ];

        $harnessApptView['controller']->setTestRequest($this->makePostRequest($payloadApptView));
        $initialApptView = $harnessApptView['controller']->store();
        self::assertStringEndsWith('/appointment/209', (string) $initialApptView->getHeaderLine('Location'));

        session()->remove(['success', 'error', '_ci_old_input']);
        $replayAliasPayload = $payloadApptView;
        $replayAliasPayload['return_to'] = 'appointments/209?tab=billing';
        $harnessApptView['controller']->setTestRequest($this->makePostRequest($replayAliasPayload));
        $replayAlias = $harnessApptView['controller']->store();

        self::assertStringEndsWith('/appointments/209?tab=billing', (string) $replayAlias->getHeaderLine('Location'));
        self::assertSame(lang('Finance.checkoutAlreadyRecorded'), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));

        // Cross-patient return_to on replay must be rejected and fall back to permitted /appointments
        session()->remove(['success', 'error', '_ci_old_input']);
        $replayMismatchPayload = $payloadApptView;
        $replayMismatchPayload['return_to'] = 'appointments/210';
        $harnessApptView['controller']->setTestRequest($this->makePostRequest($replayMismatchPayload));
        $replayMismatch = $harnessApptView['controller']->store();

        self::assertStringEndsWith('/appointments', (string) $replayMismatch->getHeaderLine('Location'));
        self::assertSame(lang('Finance.checkoutAlreadyRecorded'), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));

        // Cross-clinic return_to on replay must be rejected and fall back to permitted /appointments
        session()->remove(['success', 'error', '_ci_old_input']);
        $replayForeignPayload = $payloadApptView;
        $replayForeignPayload['return_to'] = 'appointments/211';
        $harnessApptView['controller']->setTestRequest($this->makePostRequest($replayForeignPayload));
        $replayForeign = $harnessApptView['controller']->store();

        self::assertStringEndsWith('/appointments', (string) $replayForeign->getHeaderLine('Location'));
        self::assertSame(lang('Finance.checkoutAlreadyRecorded'), session()->getFlashdata('success'));
        self::assertCount(1, $harnessApptView['db']->query('SELECT * FROM finances')->getResultArray());
        self::assertCount(1, $harnessApptView['db']->query('SELECT * FROM finance_payments')->getResultArray());
        self::assertCount(2, $harnessApptView['activityLogger']->calls);
        self::assertCount(1, $harnessApptView['whatsAppService']->calls);
        $harnessApptView['db']->close();
        $this->memoryDb = null;

        // Case 3: finance.create + finance.edit + patients.view (no finance.view) -> fallback to /patient/263 on replay
        $harnessPatientView = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create', 'edit'],
                    'patients' => ['view'],
                ],
            ],
        ]);
        $keyPatientView = 'chk_replay_patient_0123456789abcd';
        $payloadPatientView = [
            'patient_id' => '263',
            'transaction_type' => 'invoice',
            'initial_receipt' => '1',
            'initial_payment_amount' => '50.00',
            'checkout_request_key' => $keyPatientView,
            'amount_original' => '120.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointments/209',
        ];
        $harnessPatientView['controller']->setTestRequest($this->makePostRequest($payloadPatientView));
        $initialPatientView = $harnessPatientView['controller']->store();
        self::assertStringEndsWith('/patient/263', (string) $initialPatientView->getHeaderLine('Location'));

        session()->remove(['success', 'error', '_ci_old_input']);
        $replayPatientPayload = $payloadPatientView;
        unset($replayPatientPayload['return_to']);
        $harnessPatientView['controller']->setTestRequest($this->makePostRequest($replayPatientPayload));
        $replayPatient = $harnessPatientView['controller']->store();

        self::assertStringEndsWith('/patient/263', (string) $replayPatient->getHeaderLine('Location'));
        self::assertSame(lang('Finance.checkoutAlreadyRecorded'), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        self::assertCount(1, $harnessPatientView['db']->query('SELECT * FROM finances')->getResultArray());
        self::assertCount(1, $harnessPatientView['db']->query('SELECT * FROM finance_payments')->getResultArray());
    }

    public function testIdempotentCheckoutReplayIsolatesPostCommitLookupAndPermissionThrows(): void
    {
        config('FinanceCheckout')->enabled = true;

        // Sub-case 1: return_to lookup throws after replay commit -> isolated fallback to permitted /appointments
        $lookupCallsOnReplay = 0;
        $harnessLookup = null;
        $harnessLookup = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create', 'edit'],
                    'appointments' => ['view'],
                ],
            ],
            'on_appointment_find' => static function () use (&$harnessLookup, &$lookupCallsOnReplay): void {
                if ($harnessLookup !== null && $harnessLookup['db']->commitCount >= 2) {
                    $lookupCallsOnReplay++;
                    throw new \RuntimeException('DB_SENTINEL_REPLAY_LOOKUP_ERR');
                }
            },
        ]);

        $payloadLookup = [
            'patient_id' => '263',
            'transaction_type' => 'invoice',
            'initial_receipt' => '1',
            'initial_payment_amount' => '50.00',
            'checkout_request_key' => 'chk_replay_lookup_err_0123456789ab',
            'amount_original' => '120.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointment/209',
        ];

        $harnessLookup['controller']->setTestRequest($this->makePostRequest($payloadLookup));
        $initialLookup = $harnessLookup['controller']->store();
        self::assertStringEndsWith('/appointment/209', (string) $initialLookup->getHeaderLine('Location'));
        self::assertSame(1, $harnessLookup['db']->commitCount);

        session()->remove(['success', 'error', '_ci_old_input']);
        $replayLookupPayload = $payloadLookup;
        $replayLookupPayload['return_to'] = 'appointments/209';
        $harnessLookup['controller']->setTestRequest($this->makePostRequest($replayLookupPayload));
        $replayLookup = $harnessLookup['controller']->store();

        self::assertSame(1, $lookupCallsOnReplay);
        self::assertSame(2, $harnessLookup['db']->commitCount);
        self::assertSame(0, $harnessLookup['db']->rollbackCount);
        self::assertStringEndsWith('/appointments', (string) $replayLookup->getHeaderLine('Location'));
        self::assertSame(lang('Finance.checkoutAlreadyRecorded'), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        self::assertStringNotContainsString(
            'DB_SENTINEL_REPLAY_LOOKUP_ERR',
            (string) $replayLookup->getHeaderLine('Location') . ' ' . (string) session()->getFlashdata('success')
        );
        self::assertCount(1, $harnessLookup['db']->query('SELECT * FROM finances')->getResultArray());
        self::assertCount(1, $harnessLookup['db']->query('SELECT * FROM finance_payments')->getResultArray());
        $harnessLookup['db']->close();
        $this->memoryDb = null;

        // Sub-case 2: permission lookup throws after replay commit -> fail-closed fallback to /finance/create
        $harnessPerm = $this->buildHarness([
            'grants' => [
                77 => [
                    'finance' => ['create', 'edit'],
                    'appointments' => ['view'],
                ],
            ],
        ]);
        $dbPerm = $harnessPerm['db'];
        $postReplayThrowPermissions = new class ($dbPerm) extends PermissionService {
            private MemoryFinanceStoreConnection $conn;
            public int $postReplayThrowCount = 0;

            public function __construct(MemoryFinanceStoreConnection $conn)
            {
                $this->conn = $conn;
            }

            public function hasPermission($userId, $module, $action)
            {
                if ($this->conn->commitCount >= 2) {
                    $this->postReplayThrowCount++;
                    throw new \RuntimeException('RBAC_SENTINEL_REPLAY_ERR');
                }
                if ((int) $userId !== 77) {
                    return false;
                }
                if ($module === 'finance' && in_array($action, ['create', 'edit'], true)) {
                    return true;
                }
                if ($module === 'appointments' && $action === 'view') {
                    return true;
                }
                return false;
            }
        };
        (new \ReflectionProperty(Finance::class, 'permissionService'))->setValue($harnessPerm['controller'], $postReplayThrowPermissions);

        $payloadPerm = [
            'patient_id' => '263',
            'transaction_type' => 'invoice',
            'initial_receipt' => '1',
            'initial_payment_amount' => '50.00',
            'checkout_request_key' => 'chk_replay_perm_err_0123456789abcd',
            'amount_original' => '120.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'payment_method' => 'cash',
            'service_type' => 'treatment',
            'return_to' => 'appointment/209',
        ];

        $harnessPerm['controller']->setTestRequest($this->makePostRequest($payloadPerm));
        $initialPerm = $harnessPerm['controller']->store();
        self::assertStringEndsWith('/appointment/209', (string) $initialPerm->getHeaderLine('Location'));
        self::assertSame(1, $dbPerm->commitCount);

        session()->remove(['success', 'error', '_ci_old_input']);
        $replayPermPayload = $payloadPerm;
        $replayPermPayload['return_to'] = 'appointments/209';
        $harnessPerm['controller']->setTestRequest($this->makePostRequest($replayPermPayload));
        $replayPerm = $harnessPerm['controller']->store();

        self::assertGreaterThan(0, $postReplayThrowPermissions->postReplayThrowCount);
        self::assertSame(2, $dbPerm->commitCount);
        self::assertSame(0, $dbPerm->rollbackCount);
        self::assertStringEndsWith('/finance/create', (string) $replayPerm->getHeaderLine('Location'));
        self::assertSame(lang('Finance.checkoutAlreadyRecorded'), session()->getFlashdata('success'));
        self::assertNull(session()->getFlashdata('error'));
        self::assertNull(session()->getFlashdata('_ci_old_input'));
        self::assertStringNotContainsString(
            'RBAC_SENTINEL_REPLAY_ERR',
            (string) $replayPerm->getHeaderLine('Location') . ' ' . (string) session()->getFlashdata('success')
        );
        self::assertCount(1, $dbPerm->query('SELECT * FROM finances')->getResultArray());
        self::assertCount(1, $dbPerm->query('SELECT * FROM finance_payments')->getResultArray());
    }
}
