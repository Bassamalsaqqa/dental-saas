<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Appointment;
use App\Controllers\Dashboard;
use App\Controllers\Finance;
use App\Models\AppointmentModel;
use App\Models\ClinicUserModel;
use App\Models\ExaminationModel;
use App\Models\FileAttachmentModel;
use App\Models\FinanceModel;
use App\Models\FinancePaymentModel;
use App\Models\PatientModel;
use App\Models\SupplierModel;
use App\Models\TreatmentModel;
use App\Services\ClinicalChargeLineService;
use App\Services\FinanceMutationService;
use App\Services\FinanceSettlementService;
use App\Services\FinanceTreasuryService;
use App\Services\PlanGuard;
use App\Services\ProviderDirectoryService;
use App\Services\TodayRoutingService;
use App\Services\WhatsAppWorkflowService;
use CodeIgniter\Database\SQLite3\Connection as SQLite3Connection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;

final class TestableBatch1FinanceController extends Finance
{
    public array $capturedView = [];

    public function __construct(
        SQLite3Connection $db,
        FinanceModel $financeModel,
        FinancePaymentModel $financePaymentModel,
        FileAttachmentModel $attachmentModel,
        ClinicUserModel $clinicUserModel,
        SupplierModel $supplierModel,
        PlanGuard $planGuard,
        WhatsAppWorkflowService $whatsAppWorkflowService,
        IncomingRequest $request
    ) {
        $this->db = $db;
        $this->financeModel = $financeModel;
        $this->financePaymentModel = $financePaymentModel;
        $this->attachmentModel = $attachmentModel;
        $this->clinicUserModel = $clinicUserModel;
        $this->supplierModel = $supplierModel;
        $this->planGuard = $planGuard;
        $this->whatsAppWorkflowService = $whatsAppWorkflowService;
        $this->financeTreasuryService = new FinanceTreasuryService();
        $this->chargeLineService = new ClinicalChargeLineService();
        $this->request = $request;
        Services::injectMock('request', $request);
        $this->response = Services::response();
        $this->validator = Services::validation();
    }

    protected function view(string $name, array $data = [], array $options = []): string
    {
        $this->capturedView = ['view' => $name, 'data' => $data];
        return $name;
    }
}

final class TestableBatch1AppointmentController extends Appointment
{
    public array $capturedView = [];

    public function __construct(
        SQLite3Connection $db,
        AppointmentModel $appointmentModel,
        PatientModel $patientModel,
        ProviderDirectoryService $providerDirectoryService,
        IncomingRequest $request
    ) {
        $this->db = $db;
        $this->appointmentModel = $appointmentModel;
        $this->patientModel = $patientModel;
        $this->providerDirectoryService = $providerDirectoryService;
        $this->request = $request;
        Services::injectMock('request', $request);
        $this->response = Services::response();
        $this->validator = Services::validation();
    }

    protected function view(string $name, array $data = [], array $options = []): string
    {
        $this->capturedView = ['view' => $name, 'data' => $data];
        return $name;
    }

    protected function getUserDataForView(): array
    {
        return ['user' => (object) ['id' => 1, 'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.test']];
    }
}

final class TestableBatch1DashboardController extends Dashboard
{
    public bool $financePlan = true;
    public array $allowed = ['patients:view','appointments:view','examinations:view','treatments:view','finance:reports'];
    protected function hasFinanceReportPlan(int $clinicId): bool { return $clinicId === 7 && $this->financePlan; }
    protected function getCurrentUser() { return (object)['id'=>42]; }
    public array $capturedView = [];

    public function __construct(
        PatientModel $patientModel,
        ExaminationModel $examinationModel,
        AppointmentModel $appointmentModel,
        FinanceModel $financeModel,
        TreatmentModel $treatmentModel,
        TodayRoutingService $todayRoutingService,
        IncomingRequest $request
    ) {
        $this->patientModel = $patientModel;
        $this->examinationModel = $examinationModel;
        $this->appointmentModel = $appointmentModel;
        $this->financeModel = $financeModel;
        $this->permissionService = new class($this) {
            public function __construct(private TestableBatch1DashboardController $controller) {}
            public function hasPermission($actor, $module, $action): bool
            {
                return $actor === 42 && in_array("$module:$action", $this->controller->allowed, true);
            }
        };
        $this->treatmentModel = $treatmentModel;
        $this->todayRoutingService = $todayRoutingService;
        $this->request = $request;
        Services::injectMock('request', $request);
        $this->response = Services::response();
    }

    protected function view(string $name, array $data = [], array $options = []): string
    {
        $this->capturedView = ['view' => $name, 'data' => $data];
        return $name;
    }
}

/**
 * DB-free regression tests for Batch 1 unused hydration removal and lazy mini-odontogram SVG reads.
 */
final class Batch1UnusedHydrationAndMiniSvgTest extends CIUnitTestCase
{
    private ?SQLite3Connection $memoryDb = null;

    protected function tearDown(): void
    {
        if ($this->memoryDb !== null) {
            $this->memoryDb->close();
            $this->memoryDb = null;
        }
        Services::reset(true);
        session()->remove(['active_clinic_id', 'user_id', 'global_mode', 'is_impersonating', 'validation', 'error', 'errors']);
        parent::tearDown();
    }

    private function makeGetRequest(string $path, array $query = []): IncomingRequest
    {
        $appConfig = new App();
        $uri = new SiteURI($appConfig, $path . ($query !== [] ? '?' . http_build_query($query) : ''));
        $request = new IncomingRequest($appConfig, $uri, null, new UserAgent());
        $request->setMethod('GET');
        if ($query !== []) {
            $request->setGlobal('get', $query);
        }
        return $request;
    }

    private function injectSettingsStub(): void
    {
        $stub = new class {
            public function get(string $key, mixed $default = null): mixed
            {
                return match ($key) {
                    'currency' => 'ILS',
                    'currency_position' => 'before',
                    'timezone' => 'Asia/Hebron',
                    'date_format' => 'Y-m-d',
                    'time_format' => '24',
                    default => $default,
                };
            }
            public function getCurrencySymbol(): string { return '₪'; }
            public function formatCurrency($amount, $showSymbol = true): string
            {
                return ($showSymbol ? '₪' : '') . number_format((float) $amount, 2);
            }
            public function formatDate($date, $format = null): string { return (string) $date; }
            public function formatTime($time, $format = null): string { return (string) $time; }
            public function formatDateTime($dt): string { return (string) $dt; }
            public function getClinicInfo(): array { return ['id' => 7, 'name' => 'Synthetic Clinic']; }
        };
        Services::injectMock('settings', $stub);
    }

    private function runCliScript(string $phpBody): array
    {
        $script = tempnam(sys_get_temp_dir(), 'batch1_cli_');
        if ($script === false) {
            $this->fail('Unable to allocate temporary CLI test script.');
        }

        $root = rtrim(ROOTPATH, '/\\');
        $app = rtrim(APPPATH, '/\\');
        $preamble = <<<'PHP'
<?php
if (PHP_SAPI !== 'cli') exit(2);
error_reporting(E_ALL);
ini_set('display_errors', '1');
PHP;
        $code = $preamble . "\n"
            . '$_BATCH1_ROOT = ' . var_export($root, true) . ";\n"
            . '$_BATCH1_APP = ' . var_export($app, true) . ";\n"
            . $phpBody;

        file_put_contents($script, $code);
        try {
            $descriptors = [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open([PHP_BINARY, $script], $descriptors, $pipes, $root);
            $this->assertIsResource($proc, 'Subprocess must start cleanly.');
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            $this->assertSame(0, $exit, "CLI harness failed (exit {$exit}). STDERR: {$stderr}\nSTDOUT: {$stdout}");
            $decoded = json_decode((string) $stdout, true);
            $this->assertIsArray($decoded, "CLI harness output must be JSON. Got: {$stdout}\nSTDERR: {$stderr}");
            return $decoded;
        } finally {
            @unlink($script);
        }
    }

    public function testBasicSettingsDoNotOpenOtherModulesAndCommunicationAliasesResolve(): void
    {
        session()->set('active_clinic_id', 7);
        foreach (['clinic', 'backup', 'system'] as $tab) {
            $controller = new class($this->makeGetRequest('settings', ['tab' => $tab])) extends \App\Controllers\Settings {
                public array $data;
                public function __construct(IncomingRequest $request)
                {
                    $this->request = $request;
                    $this->settingsModel = new class {
                        public function getAllSettings(): array { return ['clinic_name' => 'Sample']; }
                    };
                }
                protected function view(string $name, array $data = [], array $options = []): string
                {
                    $this->data = $data;
                    return $name;
                }
            };
            self::assertSame('settings/index', $controller->index());
            self::assertSame($tab, $controller->data['active_tab']);
            self::assertSame('Sample', $controller->data['settings']['clinic_name']);
            self::assertEmpty(array_intersect(['channels', 'plans', 'email_config', 'provider_settings'], array_keys($controller->data)));
        }
        $resolve = new \ReflectionMethod(\App\Controllers\Settings::class, 'resolveSection');
        foreach (['channels', 'email', 'sms', 'whatsapp', 'alerts', 'notifications'] as $alias) {
            $expected = ['communications', $alias === 'notifications' ? 'alerts' : $alias];
            self::assertSame($expected, $resolve->invoke(null, $alias, null));
            self::assertSame($expected, $resolve->invoke(null, 'communications', $alias));
        }
        self::assertSame(['communications', 'channels'], $resolve->invoke(null, 'communications', '../system'));
    }

    public function testClinicHoursShowDoctorsAndRoomsWithoutIndividualScheduleForms(): void
    {
        helper(['url', 'form']);
        $this->injectSettingsStub();
        foreach ([false, true] as $canEdit) {
            $html = view('settings/partials/hours', [
                'provider_settings' => ['schema_ready' => true, 'has_bookable_doctors' => true,
                    'members' => [['user_id' => 17, 'name' => 'Doctor <A>']]],
                'settings' => ['doctor_room_preferences'=>[17=>31]], 'settingsEdit' => $canEdit,
                'renderedClinicId' => 7,
                'room_settings' => ['ready' => true, 'rooms' => [
                    ['id'=>31,'name'=>'Room <West>', 'is_active'=>1],
                    ['id'=>32,'name'=>'Retired', 'is_active'=>0],
                ]],
            ], ['saveData' => false]);
            self::assertStringContainsString('Doctor &lt;A&gt;', $html);
            self::assertStringContainsString('id="treatment-rooms"', $html);
            self::assertSame($canEdit, str_contains($html, 'id="setting-room-name-new"'));
            self::assertSame($canEdit, str_contains($html, 'id="doctor-room-17"'));
            if ($canEdit) {
                self::assertStringContainsString('<option value="31" selected>Room &lt;West&gt; · #31</option>', $html);
                self::assertStringNotContainsString('<option value="32"', $html);
                self::assertStringContainsString('name="room_action" value="preference"', $html);
            }
            self::assertStringNotContainsString('weekly_hours', $html);
            self::assertStringNotContainsString('is_bookable', $html);
        }
    }

    public static function salaryFeatureStates(): array
    {
        return [[true], [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('salaryFeatureStates')]
    public function testFinanceIndexSkipsStatsQueryWhileStatsEndpointMethodRemains(bool $payeesEnabled): void
    {
        $this->injectSettingsStub();
        session()->set('active_clinic_id', 7);

        $financeModel = $this->createMock(FinanceModel::class);
        $financeModel->expects($this->never())->method('getFinanceStatsByClinic');

        $paymentModel = $this->createMock(FinancePaymentModel::class);
        $attachmentModel = $this->createMock(FileAttachmentModel::class);
        $clinicUserModel = $this->createMock(ClinicUserModel::class);
        $clinicUserModel->expects($this->once())->method('getActiveUserDirectoryByClinic')->with(7)->willReturn([]);

        $supplierModel = $this->createMock(SupplierModel::class);
        $supplierModel->expects($this->once())->method('getActiveOptionsByClinic')->with(7)->willReturn([]);

        $planGuard = $this->createMock(PlanGuard::class);
        $planGuard->method('isFeatureEnabled')->willReturn(false);

        $whatsApp = $this->createMock(WhatsAppWorkflowService::class);
        $this->memoryDb = new SQLite3Connection(['database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true]);
        $controller = new TestableBatch1FinanceController(
            $this->memoryDb,
            $financeModel,
            $paymentModel,
            $attachmentModel,
            $clinicUserModel,
            $supplierModel,
            $planGuard,
            $whatsApp,
            $this->makeGetRequest('finance')
        );

        // The dialog hands salary entry to the full page. No employee data is needed here.
        $operations = config('ClinicOperations');
        $employeePayees = $operations->employeeSalaryPayees;
        $operations->employeeSalaryPayees = $payeesEnabled;
        try {
            $result = $controller->index();
        } finally {
            $operations->employeeSalaryPayees = $employeePayees;
        }
        $this->assertSame('finance/index', $result);
        $this->assertSame('finance/index', $controller->capturedView['view']);
        $this->assertArrayNotHasKey('stats', $controller->capturedView['data']);
        $this->assertArrayHasKey('expense_category_options', $controller->capturedView['data']);
        $this->assertArrayNotHasKey('employee_options', $controller->capturedView['data']);
        $this->assertArrayNotHasKey('employee_request_key', $controller->capturedView['data']);
        $this->assertArrayHasKey('clinic_providers', $controller->capturedView['data']);

        // Confirm independent stats/monthly-revenue endpoints remain intact and fail closed without clinic context
        session()->remove('active_clinic_id');
        $statsRes = $controller->getFinanceStats();
        $this->assertSame(403, $statsRes->getStatusCode());
        $revRes = $controller->getMonthlyRevenue();
        $this->assertSame(403, $revRes->getStatusCode());
    }

    public function testAppointmentIndexSkipsStatsQueryAndPreservesSchedulingData(): void
    {
        $this->injectSettingsStub();
        session()->set('active_clinic_id', 7);

        $db = new SQLite3Connection([
            'DBDriver' => 'SQLite3',
            'database' => ':memory:',
            'DBPrefix' => '',
            'DBDebug' => true,
        ]);
        $db->initialize();
        $db->query('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id INTEGER NULL, setting_key TEXT, setting_value TEXT, setting_type TEXT)');
        $this->memoryDb = $db;

        $appointmentModel = $this->createMock(AppointmentModel::class);
        $appointmentModel->expects($this->never())->method('getAppointmentStatsByClinic');
        $appointmentModel->expects($this->once())->method('getAppointmentsByDateByClinic')->with(7, '2026-12-06')->willReturn([
            ['id' => 1, 'first_name' => 'هالة', 'last_name' => 'أحمد'],
            ['id' => 2, 'first_name' => 'Another', 'patient_number' => 'P-25'],
        ]);

        $patientModel = $this->createMock(PatientModel::class);
        $directory = $this->createMock(ProviderDirectoryService::class);
        $directory->expects($this->once())->method('getBookingContext')->with(7)->willReturn([
            'enabled' => false,
            'providers' => [],
            'chair_options' => ['Doctor 1'],
            'rooms' => [],
        ]);

        $controller = new TestableBatch1AppointmentController(
            $db,
            $appointmentModel,
            $patientModel,
            $directory,
            $this->makeGetRequest('appointments', ['date' => '2026-12-06', 'search' => 'هالة أحمد'])
        );

        $result = $controller->index();
        $this->assertSame('appointment/index', $result);
        self::assertSame([1], array_column($controller->capturedView['data']['appointments'], 'id'));
        self::assertCount(2, $controller->capturedView['data']['dayboard_appointments']);
        $this->assertArrayNotHasKey('stats', $controller->capturedView['data']);
        $this->assertSame('2026-12-06', $controller->capturedView['data']['selected_date']);
        $this->assertSame(['Doctor 1'], $controller->capturedView['data']['chair_options']);
        $this->assertIsArray($controller->capturedView['data']['booking_context']);
    }

    public function testDirectorySearchMatchesFullNamesAndCountsInBothLanguages(): void
    {
        $db = $this->memoryDb = new SQLite3Connection(['database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true]);
        $db->initialize();
        $db->query('CREATE TABLE appointments (id INTEGER, clinic_id INTEGER, patient_id INTEGER, appointment_date TEXT, appointment_time TEXT, status TEXT, notes TEXT, appointment_type TEXT, deleted_at TEXT)');
        $db->query('CREATE TABLE patients (id INTEGER, clinic_id INTEGER, first_name TEXT, last_name TEXT, gender TEXT, patient_id TEXT, phone TEXT, email TEXT, deleted_at TEXT)');
        $model = new class($db) extends AppointmentModel {
            public function scheduleBuilder(?int $clinicId = null, ?string $start = null, ?string $end = null): \CodeIgniter\Database\BaseBuilder
            {
                return $this->db->table('appointments');
            }
        };
        foreach ([[1,7,'Hala','Ahmad'], [2,7,'هالة','أحمد'], [3,8,'Hala','Ahmad'],
                  [4,7,'Hala','Ahmad'], [5,7,'Hala','Ahmad']] as [$id,$clinic,$first,$last]) {
            $db->query('INSERT INTO patients (id,clinic_id,first_name,last_name) VALUES (?,?,?,?)', [$id,$clinic,$first,$last]);
            $db->query("INSERT INTO appointments (id,clinic_id,patient_id,status) VALUES (?,?,?,'scheduled')", [$id,$clinic,$id]);
        }
        $db->query("UPDATE patients SET deleted_at = '2026-01-01' WHERE id = 4");
        $db->query("UPDATE appointments SET deleted_at = '2026-01-01' WHERE id = 5");
        foreach ([' Hala Ahmad ' => [1], 'هالة أحمد' => [2], 'Ahmad' => [1], 'absent' => []] as $search => $ids) {
            self::assertSame($ids, array_column($model->getAppointmentsByClinic(7, 10, 0, $search, 'scheduled'), 'id'));
            self::assertSame(count($ids), (int) $model->countAppointmentsByClinic(7, $search, 'scheduled'));
        }

        $db->query('CREATE TABLE settings (clinic_id INTEGER, setting_key TEXT)');
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Asia/Jerusalem'));
        $db->query("UPDATE appointments SET status = 'no_show', appointment_date = ?", [$today->format('Y-m-d')]);
        $db->query("UPDATE appointments SET status = 'cancelled', appointment_date = ? WHERE id = 2", [$today->modify('-29 days')->format('Y-m-d')]);
        foreach ([-30, 1] as $offset) {
            $db->query("INSERT INTO appointments (id,clinic_id,patient_id,status,appointment_date) VALUES (?,7,1,'cancelled',?)",
                [10 + abs($offset), $today->modify("$offset days")->format('Y-m-d')]);
        }
        foreach (['' => [1,2], 'Hala' => [1], 'أحمد' => [2]] as $search => $ids) {
            self::assertSame($ids, array_column($model->getAppointmentsByClinic(7, 10, 0, $search, 'recent_missed'), 'id'));
            self::assertSame(count($ids), (int) $model->countAppointmentsByClinic(7, $search, 'recent_missed'));
        }
    }

    public function testCalendarCountersUseOneEffectiveScheduleAndRespectClinicBoundaries(): void
    {
        $db = $this->memoryDb = new SQLite3Connection(['database' => ':memory:', 'DBPrefix' => '', 'DBDebug' => true]);
        $db->initialize();
        $db->query('CREATE TABLE appointments (clinic_id INTEGER, appointment_date TEXT, status TEXT)');
        $model = new class($db) extends AppointmentModel {
            public int $reads = 0;
            public function scheduleBuilder(?int $clinicId = null, ?string $start = null, ?string $end = null): \CodeIgniter\Database\BaseBuilder
            {
                ++$this->reads;
                return $this->db->table('appointments');
            }
        };
        $today = date('Y-m-d');
        foreach ([[7,$today,'scheduled'], [7,$today,'completed'], [7,'2000-01-01','cancelled'],
                  [7,'2000-01-01','scheduled'], [7,'2099-12-31','scheduled'], [8,$today,'scheduled']] as $row) {
            $db->query('INSERT INTO appointments VALUES (?, ?, ?)', $row);
        }
        self::assertSame([
            'total_appointments' => 5, 'today_appointments' => 2, 'upcoming_appointments' => 2,
            'completed_appointments' => 1, 'cancelled_appointments' => 1,
        ], $model->getAppointmentStatsByClinic(7));
        self::assertSame(1, $model->reads);
        self::assertSame([0, 0, 0, 0, 0], array_values($model->getAppointmentStatsByClinic(9)));
    }

    public function testDashboardGetStatsAndGetChartDataRemainOperational(): void
    {
        $this->injectSettingsStub();
        session()->set('active_clinic_id', 7);

        $patientModel = $this->createMock(PatientModel::class);
        $patientModel->expects($this->once())->method('getPatientStatsByClinic')->with(7)->willReturn(['total_patients' => 14]);
        $examModel = $this->createMock(ExaminationModel::class);
        $examModel->expects($this->once())->method('getExaminationStatsByClinic')->with(7)->willReturn(['total_examinations' => 22, 'today_examinations' => 3]);
        $aptModel = $this->createMock(AppointmentModel::class);
        $aptModel->expects($this->once())->method('getAppointmentStatsByClinic')->with(7)->willReturn(['total_appointments' => 31, 'today_appointments' => 4]);
        $aptModel->expects($this->once())->method('countFutureAppointmentsByClinic')->with(7)->willReturn(9);
        $financeModel = $this->createMock(FinanceModel::class);
        $financeModel->expects($this->once())->method('getFinanceStatsByClinic')->with(7)->willReturn(['total_revenue' => 4500, 'pending_payments' => 2, 'overdue_payments' => 1]);
        $financeModel->expects($this->once())->method('getMonthlyRevenueByClinic')->with(7, date('Y'))->willReturn([['month' => 1, 'total_amount' => 1200]]);
        $treatmentModel = $this->createMock(TreatmentModel::class);
        $treatmentModel->expects($this->once())->method('getTreatmentStatsByClinic')->with(7)->willReturn(['active_treatments' => 5, 'completed_treatments' => 18]);
        $treatmentModel->expects($this->once())->method('getTreatmentTypesStatsByClinic')->with(7)->willReturn([['treatment_type' => 'Cleaning', 'count' => 7]]);

        $controller = new TestableBatch1DashboardController(
            $patientModel,
            $examModel,
            $aptModel,
            $financeModel,
            $treatmentModel,
            new TodayRoutingService(),
            $this->makeGetRequest('dashboard')
        );

        $all = $controller->allowed;
        foreach ([[['dashboard:view'], true], [['finance:reports'], false], [['finance:view'], true]] as [$allowed, $plan]) {
            $controller->allowed = $allowed;
            $controller->financePlan = $plan;
            $hidden = json_decode((string)$controller->getStats()->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(11, $hidden);
            self::assertSame([], array_filter($hidden, static fn($v) => $v !== null));
            $charts = json_decode((string)$controller->getChartData()->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['monthly_revenue'=>[], 'treatment_types'=>[], 'success'=>true], $charts);
        }
        $controller->allowed = $all;
        $controller->financePlan = true;

        $statsJson = json_decode((string) $controller->getStats()->getBody(), true);
        $this->assertSame(14, $statsJson['total_patients']);
        $this->assertSame(4500, $statsJson['total_revenue']);
        $this->assertSame(9, $statsJson['upcoming_appointments']);

        $chartJson = json_decode((string) $controller->getChartData()->getBody(), true);
        $this->assertTrue($chartJson['success']);
        $this->assertCount(12, $chartJson['monthly_revenue']);
        $this->assertEquals(1200.0, $chartJson['monthly_revenue'][0]['total_amount']);
        $this->assertSame(7, $chartJson['treatment_types'][0]['count']);
    }

    public function testDashboardIndexSkipsUnusedHydrationWhilePreservingQueues(): void
    {
        $cli = <<<'PHP'
define('HOMEPATH', $_BATCH1_ROOT . '/');
define('CONFIGPATH', $_BATCH1_APP . '/Config/');
define('PUBLICPATH', $_BATCH1_ROOT . '/public/');
define('APPPATH', $_BATCH1_APP . '/');
define('ROOTPATH', $_BATCH1_ROOT . '/');
define('SYSTEMPATH', $_BATCH1_ROOT . '/system/');
define('WRITEPATH', $_BATCH1_ROOT . '/writable/');

require $_BATCH1_ROOT . '/system/Test/bootstrap.php';
helper(['url', 'form', 'settings', 'navigation']);

$session = new class {
    private array $store = ['active_clinic_id' => 7];
    public function get($k = null) { return $k === null ? $this->store : ($this->store[$k] ?? null); }
    public function set($k, $v = null) { $this->store[$k] = $v; }
};
\Config\Services::injectMock('session', $session);

final class SpyCounter { public int $forbiddenCalls = 0; public array $called = []; }
$spy = new SpyCounter();

$patientModel = new class($spy) extends \App\Models\PatientModel {
    public function __construct(private SpyCounter $spy) {}
    public function getPatientStatsByClinic($clinicId) { $this->spy->forbiddenCalls++; $this->spy->called[] = 'getPatientStatsByClinic'; return []; }
    public function select($select = '*', ?bool $escape = null) {
        $this->spy->called[] = ['select', $select];
        return $this;
    }
    public function where($key = null, $value = null, ?bool $escape = null) { return $this; }
    public function orderBy(string $orderBy, string $direction = '', ?bool $escape = null) { return $this; }
    public function limit(?int $value = null, int $offset = 0) { return $this; }
    public function findAll(?int $limit = null, int $offset = 0) {
        $this->spy->called[] = ['findAll', $limit, $offset];
        if (empty($GLOBALS['seePatients'])) $this->spy->forbiddenCalls++;
        return [['id' => 11, 'first_name' => 'A', 'last_name' => 'B', 'patient_id' => 'P-11']]; }
};
$examModel = new class($spy) extends \App\Models\ExaminationModel {
    public function __construct(private SpyCounter $spy) {}
    public function getExaminationStatsByClinic($clinicId) { $this->spy->forbiddenCalls++; $this->spy->called[] = 'getExaminationStatsByClinic'; return []; }
    public function getRecentExaminationsByClinic($clinicId, $limit = 10) { $this->spy->forbiddenCalls++; $this->spy->called[] = 'getRecentExaminationsByClinic'; return []; }
};
$aptModel = new class($spy) extends \App\Models\AppointmentModel {
    public function __construct(private SpyCounter $spy) {}
    public function getAppointmentStatsByClinic($clinicId, ?string $clinicToday = null) { $this->spy->forbiddenCalls++; $this->spy->called[] = 'getAppointmentStatsByClinic'; return []; }
    public function countFutureAppointmentsByClinic($clinicId): int { $this->spy->forbiddenCalls++; $this->spy->called[] = 'countFutureAppointmentsByClinic'; return 0; }
};
$financeModel = new class($spy) extends \App\Models\FinanceModel {
    public function __construct(private SpyCounter $spy) {}
    public function getFinanceStatsByClinic($clinicId, $startDate = null, $endDate = null) { $this->spy->forbiddenCalls++; $this->spy->called[] = 'getFinanceStatsByClinic'; return []; }
    public function getMonthlyRevenueByClinic($clinicId, $year = null) { $this->spy->forbiddenCalls++; $this->spy->called[] = 'getMonthlyRevenueByClinic'; return []; }
};
$treatmentModel = new class($spy) extends \App\Models\TreatmentModel {
    public function __construct(private SpyCounter $spy) {}
    public function getTreatmentStatsByClinic($clinicId) { $this->spy->forbiddenCalls++; $this->spy->called[] = 'getTreatmentStatsByClinic'; return []; }
};

$controller = new class($patientModel, $examModel, $aptModel, $financeModel, $treatmentModel) extends \App\Controllers\Dashboard {
    public array $captured = [];
    protected function getCurrentUser() { return (object) ['id' => 42]; }
    public function __construct($p, $e, $a, $f, $t) {
        $this->permissionService = new class {
            public function hasPermission($actor, $module, $action) {
                return $actor === 42 && $module === 'patients' && $action === 'view' && !empty($GLOBALS['seePatients']);
            }
        };
        $this->patientModel = $p;
        $this->examinationModel = $e;
        $this->appointmentModel = $a;
        $this->financeModel = $f;
        $this->treatmentModel = $t;
        $this->todayRoutingService = new \App\Services\TodayRoutingService();
    }
    protected function view(string $name, array $data = [], array $options = []): string {
        $this->captured = ['view' => $name, 'keys' => array_keys($data), 'data' => $data];
        return $name;
    }
};

$controller->index();
$hidden = $controller->captured['data']['recent_patients'];
$GLOBALS['seePatients'] = true;
$controller->index();
echo json_encode([
    'hidden' => $hidden,
    'view' => $controller->captured['view'] ?? null,
    'keys' => $controller->captured['keys'] ?? [],
    'forbiddenCalls' => $spy->forbiddenCalls,
    'called' => $spy->called,
    'recentPatientsCount' => count($controller->captured['data']['recent_patients'] ?? []),
]);
PHP;

        $res = $this->runCliScript($cli);
        $this->assertSame('dashboard/index', $res['view']);
        $this->assertSame(0, $res['forbiddenCalls'], 'Unused Dashboard::index hydration called: ' . json_encode($res['called']));
        $this->assertNotContains('stats', $res['keys']);
        $this->assertNotContains('recent_examinations', $res['keys']);
        $this->assertNotContains('monthly_revenue', $res['keys']);
        $this->assertContains('today_routing', $res['keys']);
        $this->assertContains('clinical_documentation_queue', $res['keys']);
        $this->assertContains('appointment_recovery_queue', $res['keys']);
        $this->assertContains('accepted_treatment_queue', $res['keys']);
        $this->assertSame([], $res['hidden']);
        $this->assertSame([['select', 'id, patient_id, first_name, last_name'], ['findAll', 4, 0]], $res['called']);
        $this->assertSame(1, $res['recentPatientsCount']);
    }

    public function testDirectoryChecksEachPermissionOnceAndSkipsDeniedSources(): void
    {
        $actual = $this->runCliScript(<<<'PHP'
final class Batch1TeamEarningsSpy {
    public function maySeeTeamEarnings(int $actor, string $action = 'view'): bool {
        $GLOBALS['checks'][] = ['teamEarnings', $actor, $action];
        return in_array('teamEarnings', $GLOBALS['allowed'], true);
    }
}
class_alias(Batch1TeamEarningsSpy::class, \App\Services\PermissionService::class);
function has_permission($module, $action) {
    $GLOBALS['checks'][] = [$module, $action];
    return in_array($module, $GLOBALS['allowed'], true);
}
require $_BATCH1_ROOT . '/system/Test/bootstrap.php';
helper('url');
\Config\Services::injectMock('session', new class {
    public function get($key) { return ['active_clinic_id' => 7, 'user_id' => 23][$key] ?? null; }
});
$directory = new class extends \App\Controllers\Providers {
    public function __construct() {
        $this->supplierModel = new class extends \App\Models\SupplierModel {
            public function __construct() {}
            public function getDirectoryDataByClinic(int $clinicId, string $search = '', bool $includeFinance = false): array {
                $GLOBALS['sources'][] = ['suppliers', $clinicId, $includeFinance];
                $money = $includeFinance ? ['bill_count'=>1, 'open_balance'=>10] : [];
                return array_map(static fn($id) => ['id'=>$id, 'name'=>'doctor', 'last_activity'=>null] + $money, range(1, 100));
            }
        };
        $this->providerPayoutModel = new class extends \App\Models\ProviderPayoutModel {
            public function __construct() {}
            public function getDirectoryAllocationGroups(int $clinicId): array {
                $GLOBALS['sources'][] = ['doctors', $clinicId];
                return ['user:2'=>[['provider_user_id'=>2, 'provider_type'=>'user', 'provider_name_snapshot'=>'Doctor',
                    'first_name'=>'Doctor', 'last_name'=>'', 'phone'=>'', 'email'=>'',
                    'currency'=>'ILS', 'provider_balance_due'=>0, 'created_at'=>'2026-01-01']]];
            }
        };
        $this->request = service('request');
    }
    public function page($type, $search, $start = 0) {
        $this->request->setGlobal('post', ['type'=>$type, 'length'=>5, 'start'=>$start, 'search'=>['value'=>$search]]);
        $this->response = new \CodeIgniter\HTTP\Response(config('App'));
        $response = $this->getData();
        $json = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        foreach ($json['data'] as $row) {
            if ($row['type'] === 'clinical_provider' && ($row['show_link'] !== false || $row['link'] !== null)) {
                throw new RuntimeException('Unexpected staff profile link');
            }
            if ($row['type'] === 'supplier' && (!in_array('finance', $GLOBALS['allowed'], true)
                || !in_array('teamEarnings', $GLOBALS['allowed'], true))) {
                if ($row['outstanding'] !== null || $row['outstanding_label'] !== '—' || $row['activity_count'] !== 0) {
                    throw new RuntimeException('Inventory-only balance disclosure');
                }
            }
        }
        if ($start) {
            return array_map(static fn($row) => [$row['type'], $row['id'], $row['outstanding']], $json['data']);
        }
        return [$response->getStatusCode(), $json['recordsTotal'], $json['recordsFiltered'], count($json['data'])];
    }
};
$out = [];
foreach ([
    [[], '', ''],
    [['inventory'], '', ''],
    [['inventory', 'teamEarnings'], '', ''],
    [['finance'], '', ''],
    [['finance', 'inventory'], '', ''],
    [['finance', 'teamEarnings'], '', 'none'],
    [['finance', 'teamEarnings'], 'supplier', ''],
    [['inventory'], 'clinical_provider', ''],
    [['finance', 'inventory', 'teamEarnings'], 'clinical_provider', 'Doc'],
    [['finance', 'inventory', 'teamEarnings'], '', ''],
] as [$allowed, $type, $search]) {
    $checks = $sources = [];
    $out[] = [$directory->page($type, $search), $checks, $sources];
}
$out[] = $directory->page('', '', 99);
$out[] = $directory->page('', '', -1);
echo json_encode($out);
PHP);
        $permissions = [['inventory', 'view'], ['finance', 'view']];
        $teamChecks = [...$permissions, ['teamEarnings', 23, 'view']];
        self::assertSame([
            [[403, 0, 0, 0], $permissions, []],
            [[200, 100, 100, 5], $permissions, [['suppliers', 7, false]]],
            [[200, 100, 100, 5], $permissions, [['suppliers', 7, false]]],
            [[403, 0, 0, 0], $teamChecks, []],
            [[200, 100, 100, 5], $teamChecks, [['suppliers', 7, false]]],
            [[200, 1, 0, 0], $teamChecks, [['doctors', 7]]],
            [[200, 0, 0, 0], $teamChecks, []],
            [[200, 0, 0, 0], $permissions, []],
            [[200, 1, 1, 1], [...$teamChecks, ['users', 'view']], [['doctors', 7]]],
            [[200, 101, 101, 5], $teamChecks, [['suppliers', 7, true], ['doctors', 7]]],
            [['supplier', 100, 10], ['clinical_provider', 2, 0]],
            [['clinical_provider', 2, 0]],
        ], $actual);
    }

    public function testChartSummaryCountsTheDisplayedTeethWithoutAnotherQuery(): void
    {
        $model = (new \ReflectionClass(\App\Models\OdontogramModel::class))->newInstanceWithoutConstructor();
        self::assertSame(0, $model->buildStatsFromRows([])['healthy_count']);
        $types = ['healthy', 'cavity', 'extracted', 'crown', 'bridge', 'filling', 'implant', 'root_canal', 'cavity'];
        $rows = array_map(static fn(string $type) => ['condition_type' => $type], $types);
        self::assertSame([
            'total_conditions' => 9, 'total_teeth' => 32, 'healthy_count' => 1,
            'unrecorded_count' => 23, 'needs_attention' => 0, 'cavities' => 2,
            'fillings' => 1, 'crowns' => 1, 'extracted' => 1, 'root_canals' => 1,
        ], $model->buildStatsFromRows($rows));
    }

    public function testViewsRenderIdenticallyWithAndWithoutDroppedKeys(): void
    {
        $cli = <<<'PHP'
define('HOMEPATH', $_BATCH1_ROOT . '/');
define('CONFIGPATH', $_BATCH1_APP . '/Config/');
define('PUBLICPATH', $_BATCH1_ROOT . '/public/');
define('APPPATH', $_BATCH1_APP . '/');
define('ROOTPATH', $_BATCH1_ROOT . '/');
define('SYSTEMPATH', $_BATCH1_ROOT . '/system/');
define('WRITEPATH', $_BATCH1_ROOT . '/writable/');

function has_permission($module, $action) { return true; }
function csrf_token() { return 'csrf_test_name'; }
function csrf_hash() { return 'fixed_csrf_hash_for_parity'; }
function csrf_header() { return 'X-CSRF-TOKEN'; }
function csrf_field() { return '<input type="hidden" name="csrf_test_name" value="fixed_csrf_hash_for_parity">'; }

require $_BATCH1_ROOT . '/system/Test/bootstrap.php';
helper(['url', 'form', 'settings', 'navigation']);

$session = new class {
    private array $store = ['user_id' => 1, 'active_clinic_id' => 7, 'global_mode' => false, 'is_impersonating' => false];
    public function get($k = null) { return $k === null ? $this->store : ($this->store[$k] ?? null); }
    public function set($k, $v = null) { $this->store[$k] = $v; }
    public function getFlashdata($k = null) { return null; }
    public function getTempKeys() { return array_keys($this->store); }
    public function setTempdata($key, $value, $ttl) { $this->store[$key] = $value; }
};
\Config\Services::injectMock('session', $session);
\Config\Services::injectMock('settings', new class {
    public function get($k, $d = null) { return ['currency' => 'ILS', 'currency_position' => 'before', 'timezone' => 'Asia/Hebron', 'date_format' => 'Y-m-d', 'time_format' => '24'][$k] ?? $d; }
    public function getCurrencySymbol() { return '₪'; }
    public function formatCurrency($a, $s = true) { return ($s ? '₪' : '') . number_format((float)$a, 2); }
    public function formatDate($d, $f = null) { return (string)$d; }
    public function formatTime($t, $f = null) { return (string)$t; }
    public function formatDateTime($dt, $df = null, $tf = null) { return (string)$dt; }
    public function getClinicInfo() { return ['id' => 7, 'name' => 'Parity Clinic']; }
    public function getBookingChairNames() { return ['Doctor 1']; }
    public function getAppointmentDuration() { return 30; }
    public function getWorkingHours() { return ['start' => '09:00', 'end' => '17:00', 'days' => ['monday']]; }
});

$appConfig = new \Config\App();
$req = new \CodeIgniter\HTTP\IncomingRequest($appConfig, new \CodeIgniter\HTTP\SiteURI($appConfig, 'dashboard'), null, new \CodeIgniter\HTTP\UserAgent());
$req->setLocale('en');
\Config\Services::injectMock('request', $req);

$render = static function (string $view, array $data): string {
    $renderer = \Config\Services::renderer(APPPATH . 'Views/', null, false);
    $renderer->setData($data);
    $html = $renderer->render($view);
    // Keep field names and markup exact. Only generated form identities vary.
    if ($view === 'finance/index') {
        $html = preg_replace('/(name="(?:checkout_request_key|request_key)" value=")[a-f0-9]{48}"/', '$1FIXED_KEY"', $html);
        $html = preg_replace('/name="print_request" value="[a-f0-9]{32}"/', 'name="print_request" value="FIXED_KEY"', $html);
    } elseif ($view === 'dashboard/index') {
        $html = preg_replace('/name="registration_key" value="[a-f0-9]{32}"/', 'name="registration_key" value="FIXED_KEY"', $html);
    }
    // The missing-resource setup link is unique to each render.
    return preg_replace('/(resume_booking(?:=|&#x3D;))[a-f0-9]{48}/i', '${1}FIXED_KEY', $html);
};

$common = [
    'locale' => 'en',
    'is_rtl' => false,
    'clinic' => ['id' => 7, 'name' => 'Parity Clinic'],
    'user' => (object)['id' => 1, 'first_name' => 'Dr', 'last_name' => 'Parity', 'email' => 'p@example.test'],
    'user_memberships' => [['clinic_id' => 7, 'clinic_name' => 'Parity Clinic']],
    'is_super_admin' => false,
    'global_mode' => false,
    'validation' => \Config\Services::validation(),
];

$dashBase = $common + [
    'title' => 'Dental Management Dashboard',
    'pageTitle' => 'Dashboard',
    'recent_patients' => [['id' => 1, 'first_name' => 'Amal', 'last_name' => 'QA', 'patient_id' => 'P-001']],
    'upcoming_appointments' => [],
    'today_routing' => (new \App\Services\TodayRoutingService())->build([]),
    'can_route_appointments' => true,
    'clinical_documentation_queue' => ['ready_to_sign_count' => 1, 'overdue_draft_count' => 0, 'ready_to_sign' => [], 'overdue_drafts' => []],
    'appointment_recovery_queue' => ['count' => 2, 'items' => []],
    'accepted_treatment_queue' => ['count' => 3, 'items' => []],
    'booking_context' => ['enabled' => false, 'providers' => [], 'chair_options' => ['Doctor 1'], 'rooms' => []],
];
$dashWithUnused = $dashBase + [
    'stats' => ['total_patients' => 999, 'total_revenue' => 12345],
    'recent_examinations' => [['id' => 55, 'examination_id' => 'EX-55']],
    'monthly_revenue' => [['month' => 1, 'total_amount' => 9999]],
];

$finBase = $common + [
    'title' => 'Finance Management',
    'finances' => [],
    'can_access_finance_reports' => true,
    'disableDataTables' => true,
    'currency_position' => 'before',
    'currency_symbol' => '₪',
    'patients' => [],
    'clinic_providers' => [],
    'loadSelect2' => true,
    'base_currency' => 'ILS',
    'currency_options' => ['ILS', 'USD'],
    'liquidity_account_options' => ['safe_cash' => 'Safe Cash'],
    'check_outgoing_liquidity_options' => ['bank' => 'Bank'],
    'expense_category_options' => ['supplies' => 'Supplies'],
    'supplier_directory' => [],
    'selected_supplier_id' => 0,
];
$finWithUnused = $finBase + ['stats' => ['total_revenue' => 8888, 'pending_payments' => 4]];

$aptBase = $common + [
    'title' => 'Appointment Management',
    'appointments' => [],
    'dayboard_appointments' => [],
    'view_mode' => '',
    'selected_date' => '2026-12-06',
    'selected_date_formatted' => '2026-12-06',
    'selected_status' => '',
    'search_term' => '',
    'loadSelect2' => true,
    'quick_create_patient' => null,
    'chair_options' => ['Doctor 1'],
    'booking_context' => ['enabled' => false, 'providers' => [], 'chair_options' => ['Doctor 1'], 'rooms' => []],
    'pagination' => ['total_count' => 0, 'has_more' => false, 'current_page' => 1, 'limit' => null],
];
$aptWithUnused = $aptBase + ['stats' => ['total_appointments' => 77, 'today_appointments' => 5]];

echo json_encode([
    'dashboard_equal' => $render('dashboard/index', $dashWithUnused) === $render('dashboard/index', $dashBase),
    'finance_equal'   => $render('finance/index', $finWithUnused) === $render('finance/index', $finBase),
    'appointment_equal' => $render('appointment/index', $aptWithUnused) === $render('appointment/index', $aptBase),
]);
PHP;

        $res = $this->runCliScript($cli);
        $this->assertTrue($res['dashboard_equal'], 'dashboard/index HTML must be byte-identical with and without dropped keys.');
        $this->assertTrue($res['finance_equal'], 'finance/index HTML must be byte-identical with and without dropped stats.');
        $this->assertTrue($res['appointment_equal'], 'appointment/index HTML must be byte-identical with and without dropped stats.');
    }

    private function renderPatientShowInSubprocess(bool $withOdontogram, bool $finance = true, bool $large = false, bool $ledgerTab = false): array
    {
        $cliHeader = '$_WITH_ODONTOGRAM = ' . ($withOdontogram ? 'true' : 'false') . ";\n";
        $cliHeader .= '$_LARGE = ' . var_export($large, true) . ";\n";
        $cliHeader .= '$_LEDGER_TAB = ' . var_export($ledgerTab, true) . ";\n";
        $cliHeader .= '$_FINANCE = ' . ($finance ? 'true' : 'false') . ";\n";
        $cli = $cliHeader . <<<'PHP'
final class Batch1SpyFileStream
{
    public $context;
    private $handle = null;
    public static int $odontogramSvgOpens = 0;

    private function toRealPath(string $uri): string
    {
        return substr($uri, strlen('spyfile://'));
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        $real = $this->toRealPath($path);
        if (str_ends_with($real, 'Views/odontogram/odontogram.svg')) {
            self::$odontogramSvgOpens++;
        }
        $this->handle = @fopen($real, $mode);
        if ($this->handle === false) {
            $this->handle = null;
            return false;
        }
        $opened_path = $real;
        return true;
    }

    public function stream_read(int $count): string|false { return fread($this->handle, $count); }
    public function stream_eof(): bool { return feof($this->handle); }
    public function stream_seek(int $offset, int $whence = SEEK_SET): bool { return fseek($this->handle, $offset, $whence) === 0; }
    public function stream_stat(): array|false { return fstat($this->handle); }
    public function stream_close(): void { if ($this->handle) fclose($this->handle); $this->handle = null; }
    public function stream_set_option(int $option, int $arg1, int $arg2): bool { return false; }
    public function url_stat(string $path, int $flags): array|false
    {
        $real = $this->toRealPath($path);
        return ($flags & STREAM_URL_STAT_QUIET) ? @stat($real) : stat($real);
    }
}

stream_wrapper_register('spyfile', Batch1SpyFileStream::class);

define('HOMEPATH', $_BATCH1_ROOT . '/');
define('CONFIGPATH', $_BATCH1_APP . '/Config/');
define('PUBLICPATH', $_BATCH1_ROOT . '/public/');
define('APPPATH', 'spyfile://' . $_BATCH1_APP . '/');
define('ROOTPATH', $_BATCH1_ROOT . '/');
define('SYSTEMPATH', $_BATCH1_ROOT . '/system/');
define('WRITEPATH', $_BATCH1_ROOT . '/writable/');

function has_permission($module, $action) { return $module !== 'finance' || $GLOBALS['_FINANCE']; }
function csrf_token() { return 'csrf_test_name'; }
function csrf_hash() { return 'fixed_csrf_hash_for_parity'; }
function csrf_header() { return 'X-CSRF-TOKEN'; }
function csrf_field() { return '<input type="hidden" name="csrf_test_name" value="fixed_csrf_hash_for_parity">'; }

require $_BATCH1_ROOT . '/system/Test/bootstrap.php';
helper(['url', 'form', 'settings', 'navigation']);

$session = new class {
    private array $store = ['user_id' => 1, 'active_clinic_id' => 7, 'global_mode' => false, 'is_impersonating' => false];
    public function get($k = null) { return $k === null ? $this->store : ($this->store[$k] ?? null); }
    public function set($k, $v = null) { $this->store[$k] = $v; }
    public function getFlashdata($k = null) { return null; }
    public function getTempKeys() { return array_keys($this->store); }
    public function setTempdata($key, $value, $ttl) { $this->store[$key] = $value; }
};
\Config\Services::injectMock('session', $session);
\Config\Services::injectMock('settings', new class {
    public function get($k, $d = null) { return ['currency' => 'ILS', 'currency_position' => 'before', 'timezone' => 'Asia/Hebron', 'date_format' => 'Y-m-d', 'time_format' => '24'][$k] ?? $d; }
    public function getCurrencySymbol() { return '₪'; }
    public function formatCurrency($a, $s = true) { return ($s ? '₪' : '') . number_format((float)$a, 2); }
    public function formatDate($d, $f = null) { return (string)$d; }
    public function formatTime($t, $f = null) { return (string)$t; }
    public function formatDateTime($dt, $df = null, $tf = null) { return (string)$dt; }
    public function getClinicInfo() { return ['id' => 7, 'name' => 'SVG Parity Clinic']; }
    public function getBookingChairNames() { return ['Doctor 1']; }
    public function getAppointmentDuration() { return 30; }
    public function getWorkingHours() { return ['start' => '09:00', 'end' => '17:00', 'days' => ['monday']]; }
});

$appConfig = new \Config\App();
$req = new \CodeIgniter\HTTP\IncomingRequest($appConfig, new \CodeIgniter\HTTP\SiteURI($appConfig, 'patient/1'), null, new \CodeIgniter\HTTP\UserAgent());
$req->setLocale('en');
\Config\Services::injectMock('request', $req);

$data = [
    'locale' => 'en',
    'is_rtl' => false,
    'clinic' => ['id' => 7, 'name' => 'SVG Parity Clinic'],
    'user' => (object)['id' => 1, 'first_name' => 'Dr', 'last_name' => 'SVG', 'email' => 's@example.test'],
    'user_memberships' => [['clinic_id' => 7, 'clinic_name' => 'SVG Parity Clinic']],
    'is_super_admin' => false,
    'global_mode' => false,
    'validation' => \Config\Services::validation(),
    'title' => 'Patient Details',
    'patient' => [
        'id' => 1, 'patient_id' => 'P-001', 'first_name' => 'Amal', 'last_name' => 'QA',
        'gender' => 'female', 'status' => 'active', 'phone' => '0599000001', 'email' => '',
        'city' => 'Ramallah', 'date_of_birth' => '1990-01-01', 'created_at' => '2026-01-01 10:00:00',
        'medical_history' => '', 'allergies' => '', 'notes' => '',
    ],
    'workspace_history' => [
        'limit' => 100,
        'query' => ['q' => '', 'start' => null, 'end' => null],
        'pages' => [
            'timeline' => ['items' => [], 'next' => null],
            'examinations' => ['items' => [], 'next' => null],
            'appointments' => ['items' => [], 'next' => null],
            'treatments' => ['items' => [], 'next' => null],
        ],
        'rows' => [
            'timeline' => ['examinations' => [], 'appointments' => [], 'treatments' => [], 'prescriptions' => [], 'finances' => [], 'finance_settlements' => [], 'attachments' => [], 'contracts' => [], 'odontogram_snapshots' => []],
            'examinations' => ['examinations' => []],
            'appointments' => ['appointments' => []],
            'treatments' => ['treatments' => []],
        ],
        'summary' => [
            'counts' => ['timeline' => 0, 'examinations' => 0, 'appointments' => 0, 'treatments' => 0, 'prescriptions' => 0, 'finances' => 0],
            'next_appointment' => null,
            'latest' => [],
            'active_treatments' => 0,
            'clinical_billing' => ['open_count' => 0, 'open_amount' => 0, 'paid_count' => 0, 'unpaid_count' => 0],
        ],
        'same_day' => [],
    ],
    'examinations' => [],
    'appointments' => [],
    'finances' => [['id' => 123, 'transaction_id' => 'PRIVATE-LEDGER-123', 'transaction_date' => '2026-01-23', 'transaction_type' => 'invoice', 'amount' => 150, 'payment_status' => 'unpaid', 'balance_due' => 150]],
    'finance_settlements' => [],
    'money_trail' => ['has_records' => false, 'summary' => ['provider_currency_summary' => \App\Services\ProviderCurrencySummary::summarize([])]],
    'odontogram' => $_WITH_ODONTOGRAM
        ? [['id' => 1, 'tooth_number' => 11, 'condition_type' => 'cavity', 'condition_description' => 'Synthetic caries', 'treatment_status' => 'pending']]
        : [],
    'odontogram_stats' => $_WITH_ODONTOGRAM
        ? ['healthy_count' => 31, 'treated_count' => 0, 'needs_treatment_count' => 1]
        : ['healthy_count' => 32, 'treated_count' => 0, 'needs_treatment_count' => 0],
    'treatments' => [],
    'prescriptions' => [],
    'attachments_enabled' => false,
    'attachments' => [],
    'attachments_storage_usage_bytes' => 0,
    'attachments_storage_limit_gb' => 1,
    'attachments_max_file_mb' => 10,
    'attachment_category_options' => [],
    'booking_context' => ['providers'=>[], 'rooms'=>[], 'schema_ready'=>true],
    'patient_command_treatment_types' => [],
    'patient_command_chair_options' => ['Doctor 1'],
    'patient_command_base_currency' => 'ILS',
    'patient_command_currency_options' => ['ILS'],
    'patient_command_inventory_items' => [],
    'patient_command_clinic_providers' => [],
    'patient_command_clinical_charge_lines' => [],
    'patient_command_liquidity_account_options' => [],
    'latest_imaging_attachment' => null,
    'latest_imaging_preview_src' => null,
    'contracts_enabled' => false,
    'contracts' => [],
    'odontogram_snapshots' => [],
    'patient_whatsapp' => null,
    'patient_whatsapp_optout' => null,
    'return_to' => null,
    'loadSelect2' => false,
];

if ($_LARGE) {
    $data['finances'] = array_fill(0, 101, $data['finances'][0]);
    $data['workspace_history']['query']['tab'] = $_LEDGER_TAB ? 'finances' : 'details';
}
$renderer = \Config\Services::renderer($_BATCH1_APP . '/Views/', null, false);
$renderer->setData($data);
$html = $renderer->render('patient/show');

$expectedSvg = preg_replace('/<\?xml.*?\?>/i', '', (string) file_get_contents($_BATCH1_APP . '/Views/odontogram/odontogram.svg'), 1);
$actualMiniSvg = '';
if (preg_match('/<div class="patient-odontogram-mini-svg">\s*(.*?)\s*<\/div>/s', $html, $m)) {
    $actualMiniSvg = $m[1];
}

echo json_encode([
    'deferred' => str_contains($html, 'id="finances-tab" data-deferred-ledger'),
    'pager' => str_contains($html, 'id="ledger-pages"'),
    'ledger' => str_contains($html, 'PRIVATE-LEDGER-123'),
    'financeTab' => str_contains($html, 'id="finances-tab"'),
    'billingSummary' => str_contains($html, 'class="patient-treatment-summary"'),
    'opens' => Batch1SpyFileStream::$odontogramSvgOpens,
    'hasMiniDiv' => str_contains($html, '<div class="patient-odontogram-mini-svg">'),
    'hasNoPreviewText' => str_contains($html, lang('UI.patientNoOdontogramPreview')),
    'exactSvgBytes' => ($actualMiniSvg === trim($expectedSvg) || str_contains($html, $expectedSvg)),
    'expectedSvgLen' => strlen($expectedSvg),
    'actualMiniSvgLen' => strlen($actualMiniSvg),
]);
PHP;

        return $this->runCliScript($cli);
    }

    public function testLargeLedgerLoadsOnlyOnExplicitFinanceTab(): void
    {
        $details = $this->renderPatientShowInSubprocess(false, true, true);
        self::assertTrue($details['deferred']);
        self::assertFalse($details['ledger']);
        $ledger = $this->renderPatientShowInSubprocess(false, true, true, true);
        self::assertFalse($ledger['deferred']);
        self::assertTrue($ledger['ledger']);
        self::assertTrue($ledger['pager']);
        $denied = $this->renderPatientShowInSubprocess(false, false, true, true);
        self::assertFalse($denied['financeTab']);
        self::assertFalse($denied['ledger']);
    }

    public function testPatientViewAloneCannotRenderInjectedFinancialHistory(): void
    {
        foreach ([false, true] as $allowed) {
            $page = $this->renderPatientShowInSubprocess(false, $allowed);
            foreach (['ledger', 'financeTab', 'billingSummary'] as $field) {
                self::assertSame($allowed, $page[$field], $field);
            }
        }
    }

    public function testPatientShowMiniOdontogramSkipsSvgReadWhenEmptyAndPreservesExactSvgBytesWhenPresent(): void
    {
        $empty = $this->renderPatientShowInSubprocess(false);
        $this->assertArrayHasKey('opens', $empty, 'Unexpected CLI payload: ' . json_encode($empty));
        $this->assertSame(0, $empty['opens'], 'patient/show must not read odontogram.svg when $odontogram is empty.');
        $this->assertFalse($empty['hasMiniDiv']);
        $this->assertTrue($empty['hasNoPreviewText']);

        $populated = $this->renderPatientShowInSubprocess(true);
        $this->assertArrayHasKey('opens', $populated, 'Unexpected CLI payload: ' . json_encode($populated));
        $this->assertSame(1, $populated['opens'], 'patient/show must read odontogram.svg once when $odontogram is non-empty.');
        $this->assertTrue($populated['hasMiniDiv']);
        $this->assertTrue($populated['exactSvgBytes'], "Rendered mini SVG bytes must match odontogram.svg exactly (expected {$populated['expectedSvgLen']}, got {$populated['actualMiniSvgLen']}).");
    }
}
