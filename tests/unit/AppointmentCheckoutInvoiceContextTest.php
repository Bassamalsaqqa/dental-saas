<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Finance;
use App\Models\AppointmentModel;
use App\Models\ClinicUserModel;
use App\Models\PatientModel;
use App\Services\ClinicalChargeLineService;
use App\Services\PermissionService;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;

final class TestableFinanceCheckoutContextController extends Finance
{
    public array $capturedView = [];

    public function __construct(
        PatientModel $patientModel,
        AppointmentModel $appointmentModel,
        ClinicUserModel $clinicUserModel,
        ClinicalChargeLineService $chargeLineService,
        PermissionService $permissionService
    ) {
        $this->patientModel = $patientModel;
        $this->appointmentModel = $appointmentModel;
        $this->clinicUserModel = $clinicUserModel;
        $this->chargeLineService = $chargeLineService;
        $this->permissionService = $permissionService;
    }

    public function setTestRequest(IncomingRequest $request): void
    {
        $this->request = $request;
        $this->response = Services::response();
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
 * Pure database-free unit tests for appointment checkout invoice context,
 * linked charge initialization, and tenant-validated visit return targets.
 */
final class AppointmentCheckoutInvoiceContextTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        Services::reset(true);
        session()->remove(['active_clinic_id', 'user_id']);
        parent::tearDown();
    }

    private function makeController(array $options = []): TestableFinanceCheckoutContextController
    {
        $clinicId = $options['clinic_id'] ?? 18;
        $patientRow = $options['patient'] ?? ['id' => 263, 'clinic_id' => $clinicId, 'first_name' => 'Test', 'last_name' => 'Patient', 'phone' => '0599000001'];
        $appointments = $options['appointments'] ?? [
            209 => ['id' => 209, 'clinic_id' => $clinicId, 'patient_id' => 263],
            210 => ['id' => 210, 'clinic_id' => $clinicId, 'patient_id' => 999],
        ];
        $invoiceableLines = $options['invoiceable_lines'] ?? [
            ['id' => 1, 'clinic_id' => $clinicId, 'patient_id' => 263, 'net_production_amount' => '120.00', 'currency' => 'ILS', 'procedure_name' => 'Filling'],
        ];

        $patientModel = new class($patientRow) extends PatientModel {
            private ?array $row;
            public function __construct(?array $row) { $this->row = $row; }
            public function where($key, $value = null, ?bool $escape = null) { return $this; }
            public function find($id = null)
            {
                return (int) $id === (int) ($this->row['id'] ?? 0) ? $this->row : null;
            }
        };

        $appointmentModel = new class($clinicId, $appointments) extends AppointmentModel {
            private int $expectedClinicId;
            private array $rows;
            private ?int $filteredClinicId = null;
            public function __construct(int $clinicId, array $rows)
            {
                $this->expectedClinicId = $clinicId;
                $this->rows = $rows;
            }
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
                if ($this->filteredClinicId !== null && $this->filteredClinicId !== $this->expectedClinicId) {
                    return null;
                }
                return $this->rows[(int) $id] ?? null;
            }
        };

        $clinicUserModel = $this->getMockBuilder(ClinicUserModel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getActiveUserDirectoryByClinic'])
            ->getMock();
        $clinicUserModel->method('getActiveUserDirectoryByClinic')->willReturn([]);

        $chargeLineService = $this->getMockBuilder(ClinicalChargeLineService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getInvoiceableForPatient'])
            ->getMock();
        $chargeLineService->method('getInvoiceableForPatient')->willReturn($invoiceableLines);

        $permissionService = $this->getMockBuilder(PermissionService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasPermission'])
            ->getMock();
        $permissionService->method('hasPermission')->willReturn(true);

        $settingsStub = new class {
            public function get(string $key, $default = null)
            {
                return $key === 'currency' ? 'ILS' : $default;
            }
        };
        Services::injectMock('settings', $settingsStub);

        session()->set('active_clinic_id', $clinicId);
        session()->set('user_id', 77);

        return new TestableFinanceCheckoutContextController(
            $patientModel,
            $appointmentModel,
            $clinicUserModel,
            $chargeLineService,
            $permissionService
        );
    }

    private function makeGetRequest(array $query): IncomingRequest
    {
        $uri = new URI('https://example.test/finance/create');
        $uri->setQueryArray($query);
        $request = new IncomingRequest(new App(), $uri, null, new UserAgent());
        $request->setGlobal('get', $query);
        return $request;
    }

    public function testPlainFinanceCreateHasNoGlobalInvoiceDefault(): void
    {
        $controller = $this->makeController();
        $controller->setTestRequest($this->makeGetRequest([]));

        $view = $controller->create();

        self::assertSame('finance/create', $view);
        self::assertSame('', $controller->capturedView['data']['transaction_type_preset']);
        self::assertSame([], $controller->capturedView['data']['selected_clinical_charge_line_ids']);
        self::assertNull($controller->capturedView['data']['return_to']);
    }

    public function testCheckoutChargeContextInitializesInvoiceAndPreservesOwnedVisitReturn(): void
    {
        $controller = $this->makeController();
        // Even if transaction_type is omitted, an owned invoiceable charge initializes invoice context.
        $controller->setTestRequest($this->makeGetRequest([
            'patient_id' => '263',
            'clinical_charge_line_ids' => ['1'],
            'return_to' => 'appointment/209',
        ]));

        $controller->create();
        $data = $controller->capturedView['data'];

        self::assertSame('invoice', $data['transaction_type_preset']);
        self::assertSame([1], $data['selected_clinical_charge_line_ids']);
        self::assertSame('appointment/209', $data['return_to']);
    }

    public function testUnownedChargeLineDoesNotInitializeInvoiceType(): void
    {
        $controller = $this->makeController();
        $controller->setTestRequest($this->makeGetRequest([
            'patient_id' => '263',
            'clinical_charge_line_ids' => ['999'],
            'return_to' => 'appointment/209',
        ]));

        $controller->create();
        $data = $controller->capturedView['data'];

        self::assertSame('', $data['transaction_type_preset']);
        self::assertSame('appointment/209', $data['return_to']);
    }

    public function testExplicitNonInvoicePresetIsPreserved(): void
    {
        $controller = $this->makeController();
        $controller->setTestRequest($this->makeGetRequest([
            'patient_id' => '263',
            'transaction_type' => 'payment',
            'clinical_charge_line_ids' => ['1'],
            'return_to' => 'appointment/209',
        ]));

        $controller->create();
        $data = $controller->capturedView['data'];

        self::assertSame('payment', $data['transaction_type_preset']);
    }

    public function testCreateFallsBackToPatientWhenAppointmentReturnIsForeignOrMismatched(): void
    {
        $controller = $this->makeController();

        // Cross-patient appointment
        $controller->setTestRequest($this->makeGetRequest([
            'patient_id' => '263',
            'return_to' => 'appointment/210',
        ]));
        $controller->create();
        self::assertSame('patient/263', $controller->capturedView['data']['return_to']);

        // Missing / foreign-clinic appointment
        $controller->setTestRequest($this->makeGetRequest([
            'patient_id' => '263',
            'return_to' => 'appointment/888',
        ]));
        $controller->create();
        self::assertSame('patient/263', $controller->capturedView['data']['return_to']);
    }

    public function testStoreReturnValidationAcceptsOwnedVisitAndRejectsCrossTenantOrExternalTargets(): void
    {
        $controller = $this->makeController();

        self::assertSame('appointment/209', $controller->callResolveTransactionReturnTo('appointment/209', 18, 263));
        self::assertSame('patient/263?tab=finances', $controller->callResolveTransactionReturnTo('patient/263?tab=finances', 18, 263));
        self::assertSame('appointments?date=2026-12-03', $controller->callResolveTransactionReturnTo('appointments?date=2026-12-03', 18, 263));

        self::assertNull($controller->callResolveTransactionReturnTo('appointment/209', 99, 263), 'Foreign clinic appointment return must be rejected');
        self::assertNull($controller->callResolveTransactionReturnTo('appointment/210', 18, 263), 'Cross-patient appointment return must be rejected');
        self::assertNull($controller->callResolveTransactionReturnTo('appointment/888', 18, 263), 'Nonexistent appointment return must be rejected');
        self::assertNull($controller->callResolveTransactionReturnTo('patient/999?tab=finances', 18, 263), 'Cross-patient return must be rejected');
        self::assertNull($controller->callResolveTransactionReturnTo('patient/999/edit', 18, 263), 'Cross-patient subpath return must be rejected');
        self::assertNull($controller->callResolveTransactionReturnTo(['appointment/209'], 18, 263), 'Non-string return_to must be rejected without crashing');
        self::assertNull($controller->callResolveTransactionReturnTo('https://evil.com', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('//evil.com', 18, 263));
        self::assertNull($controller->callResolveTransactionReturnTo('javascript:alert(1)', 18, 263));

        // Array transaction_type / return_to in GET query does not crash create()
        $controller->setTestRequest($this->makeGetRequest([
            'patient_id' => '263',
            'transaction_type' => ['invoice'],
            'clinical_charge_line_ids' => ['1'],
            'return_to' => ['appointment/209'],
        ]));
        $controller->create();
        self::assertSame('invoice', $controller->capturedView['data']['transaction_type_preset']);
        self::assertSame('patient/263', $controller->capturedView['data']['return_to']);
    }

    public function testAppointmentShowAndFinancePartialTemplatesPreserveCheckoutInvoiceContext(): void
    {
        $appointmentShowSource = file_get_contents(APPPATH . 'Views/appointment/show.php');
        self::assertIsString($appointmentShowSource);
        self::assertStringContainsString("'transaction_type'=>'invoice'", $appointmentShowSource);
        self::assertStringContainsString("'clinical_charge_line_ids'=>\$invoiceableChargeLineIds", $appointmentShowSource);
        self::assertStringContainsString("'return_to'=>\$returnToContext", $appointmentShowSource);

        // Render studio_transaction_form + studio_charge_picker DB-free in an isolated subprocess
        $script = <<<'PHP'
define('APPPATH', $argv[1]);
$locale = 'en';
$translations = [];
foreach (['Finance', 'Studio', 'Treatment', 'UI'] as $group) {
    $file = APPPATH . 'Language/en/' . $group . '.php';
    if (is_file($file)) $translations[$group] = require $file;
}
function helper($name) {}
function lang($key, $args = []) {
    [$group, $name] = explode('.', $key, 2);
    return $GLOBALS['translations'][$group][$name] ?? $key;
}
function esc($v, $ctx = null) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function base_url($p = '') { return 'https://example.test/' . ltrim((string)$p, '/'); }
function asset_version($p) { return '1'; }
function csrf_field() { return '<input type="hidden" name="csrf_test_name" value="tok">'; }
function old($k, $d = null) { return $d; }
function session($k = null) { return null; }
function formatDate($d) { return (string)$d; }
function settings() { return new class { public function get($k, $d = null) { return $k === 'currency' ? 'ILS' : $d; } }; }
function workflow_cancel($fallback, $returnTo = null) { return base_url($returnTo ?: $fallback); }
function view($name, $data = []) {
    extract($data, EXTR_SKIP);
    ob_start();
    include APPPATH . 'Views/' . $name . '.php';
    return ob_get_clean();
}
$serviceMock = new class {
    public static function request() {
        return new class { public function getGet($k) { return null; } };
    }
};
// Minimal service() stub only for request()->getGet('category') in studio_transaction_form
function has_permission($m, $a) { return true; }
function service($name) {
    return new class {
        public function getGet($k) { return null; }
        public function getUri() {
            return new class {
                public function getPath() { return 'finance/create'; }
                public function __toString() { return 'https://example.test/finance/create'; }
            };
        }
    };
}
$mode = $argv[2];
echo view('finance/partials/studio_transaction_form', [
    'studioEditing' => false,
    'studioExpense' => false,
    'studioInDialog' => false,
    'base_currency' => 'ILS',
    'currency_options' => ['ILS'],
    'patients' => [['id' => 263, 'first_name' => 'Amal', 'last_name' => 'QA', 'phone' => '0599000001']],
    'clinic_providers' => [],
    'clinical_charge_lines' => [['id' => 1, 'net_production_amount' => '120.00', 'currency' => 'ILS', 'procedure_name' => 'Composite Filling', 'service_date' => '2026-12-03']],
    'selected_clinical_charge_line_ids' => $mode === 'invoice' ? [1] : [],
    'transaction_type_preset' => $mode === 'invoice' ? 'invoice' : '',
    'return_to' => $mode === 'invoice' ? 'appointment/209' : null,
]);
PHP;
        $tmpScript = tempnam(sys_get_temp_dir(), 'fin_tpl_');
        self::assertNotFalse($tmpScript);
        file_put_contents($tmpScript, "<?php\n" . $script);
        try {
            $invoiceHtml = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpScript) . ' ' . escapeshellarg(APPPATH) . ' invoice');
            $blankHtml = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmpScript) . ' ' . escapeshellarg(APPPATH) . ' blank');
        } finally {
            @unlink($tmpScript);
        }

        self::assertIsString($invoiceHtml);
        self::assertMatchesRegularExpression('/<option value="invoice" selected>/', $invoiceHtml);
        self::assertMatchesRegularExpression('/name="clinical_charge_line_ids\[\]"[^>]*value="1"[^>]*checked/', $invoiceHtml);
        self::assertMatchesRegularExpression('/name="return_to" value="appointment\/209"/', $invoiceHtml);

        self::assertIsString($blankHtml);
        self::assertDoesNotMatchRegularExpression('/<option value="(payment|invoice|refund|adjustment)" selected>/', $blankHtml);
    }
}
