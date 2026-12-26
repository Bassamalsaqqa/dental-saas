<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Routing;
use ReflectionMethod;

final class DiagnosticContainmentTest extends CIUnitTestCase
{
    public function testDiagnosticsStayUnroutedAndGuardedBeforeSideEffects(): void
    {
        self::assertFalse(config(Routing::class)->autoRoute);
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');
        foreach ([
            'DebugController' => ['__construct', 'rbac', 'rolePermissions'],
            'TestAuth' => ['index'],
            'DashboardTest' => ['index'],
            'DashboardBasic' => ['index'],
            'SessionTest' => ['index', 'check'],
            'PrescriptionTest' => ['index'],
            'UsersTest' => ['index'],
            'Patient' => ['testSimple', 'testAjax', 'testDataTables', 'testEndpoint', 'testDatabase'],
            'Finance' => ['testFinancesData'],
            'Dashboard' => ['testChartData'],
            'Examination' => ['testDataTables', 'debugDataTables', 'createSampleData'],
            'Reports' => ['test'],
        ] as $controller => $methods) {
            foreach ($methods as $method) {
                self::assertDoesNotMatchRegularExpression("/\b{$controller}::{$method}\b/i", $routes);
                $ref = new ReflectionMethod('App\\Controllers\\' . $controller, $method);
                $source = array_slice(file($ref->getFileName()), $ref->getStartLine() - 1, 3);
                self::assertSame('\App\Libraries\DiagnosticAccess::requireTestProcess();', trim($source[2]));
            }
        }
        self::assertStringContainsString('Dashboard::getChartData', $routes);
        self::assertStringContainsString('Settings::testWhatsAppChannel', $routes);
    }

    public function testDiagnosticGuardExecutesInIsolatedCliProcesses(): void
    {
        // Load the actual guard and framework exception, with only a translation stub.
        // No application boot, environment file, database extensions or inherited settings.
        $probe = <<<'CODE'
        function service($name, ...$args) {
            if ($name !== 'language') throw new LogicException('Unexpected service');
            return new class {
                public function getLine($line, $args) { return $line; }
            };
        }
        foreach (['ExceptionInterface','HTTPExceptionInterface','RuntimeException','DebugTraceableTrait','PageNotFoundException'] as $type) {
            require $argv[1] . "Exceptions/$type.php";
        }
        require $argv[2];
        if ($argv[3] !== 'undefined') define('ENVIRONMENT', $argv[3]);
        try {
            \App\Libraries\DiagnosticAccess::requireTestProcess();
            echo 'allowed';
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            echo 'denied-' . $e->getCode();
        }
        CODE;
        foreach (['testing'=>'allowed', 'development'=>'denied-404', 'undefined'=>'denied-404'] as $mode=>$expected) {
            $process = proc_open([PHP_BINARY, '-n', '-r', $probe, '--', SYSTEMPATH,
                APPPATH . 'Libraries/DiagnosticAccess.php', $mode],
                [1=>['pipe','w'], 2=>['pipe','w']], $pipes, SYSTEMPATH, []);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $errors);
            self::assertSame($expected, $output);
        }
    }

    public function testDashboardChartFailureKeepsExceptionDetailsOutOfJsonAndLogs(): void
    {
        $marker = 'synthetic-private-' . bin2hex(random_bytes(8));
        $language = service('language');
        $previousLocale = $language->getLocale();
        $previousClinic = session('active_clinic_id');
        try {
            session()->set('active_clinic_id', 17);
            foreach (['en','ar'] as $locale) {
                $language->setLocale($locale);
                $models = new class($marker) {
                    public function __construct(private string $marker) {}
                    public function getMonthlyRevenueByClinic() { throw new \RuntimeException($this->marker); }
                    public function getTreatmentTypesStatsByClinic() { throw new \RuntimeException($this->marker); }
                };
                $response = new class(config('App')) extends \CodeIgniter\HTTP\Response {
                    public string $marker;
                    public function setJSON($body, bool $unencoded = false)
                    {
                        if ($body['success'] ?? false) throw new \RuntimeException($this->marker);
                        return parent::setJSON($body, $unencoded);
                    }
                };
                $response->marker = $marker;
                $dashboard = new class($models, $response) extends \App\Controllers\Dashboard {
                    protected function getCurrentUser() { return (object)['id'=>42]; }
                    protected function hasFinanceReportPlan(int $clinicId): bool { return true; }
                    public function __construct($models, $response)
                    {
                        $this->permissionService = new class {
                            public function hasPermission($actor, $module, $action) { return true; }
                        };
                        $this->financeModel = $this->treatmentModel = $models;
                        $this->response = $response;
                    }
                };
                $result = $dashboard->getChartData();
                self::assertSame(503, $result->getStatusCode());
                self::assertStringContainsString('no-store', $result->getHeaderLine('Cache-Control'));
                self::assertStringNotContainsString($marker, $result->getBody());
                self::assertSame([
                    'error'=>lang('Studio.dashboardChartUnavailable', [], $locale),
                    'message'=>lang('Studio.dashboardChartRetry', [], $locale),
                    'success'=>false,
                ], json_decode($result->getBody(), true, flags: JSON_THROW_ON_ERROR));
                foreach (['DASHBOARD_CHART_FAILED','DASHBOARD_REVENUE_CHART_FAILED','DASHBOARD_TREATMENT_CHART_FAILED'] as $event) {
                    self::assertTrue(\CodeIgniter\Test\TestLogger::didLog('error', "event=$event"));
                }
                self::assertFalse(\CodeIgniter\Test\TestLogger::didLog('error', $marker, false));
            }
        } finally {
            $language->setLocale($previousLocale);
            if ($previousClinic === null) session()->remove('active_clinic_id');
            else session()->set('active_clinic_id', $previousClinic);
        }
    }

    public function testRoutineFailureLogsUseFixedEvents(): void
    {
        foreach ([
            'ActivityLog' => ['ACTIVITY_FETCH_FAILED', 'ACTIVITY_FILTERS_FAILED'],
            'ControlPlane/ActivityLog' => ['PLATFORM_ACTIVITY_FETCH_FAILED', 'PLATFORM_ACTIVITY_FILTERS_FAILED'],
            'BaseController' => ['NAVIGATION_TRACK_FAILED', 'NAVIGATION_COMPLETION_FAILED', 'TIMEZONE_INIT_FAILED'],
        ] as $controller => $events) {
            $source = file_get_contents(APPPATH . 'Controllers/' . $controller . '.php');
            self::assertDoesNotMatchRegularExpression('/log_message\([^;]*getMessage\(/', $source);
            foreach ($events as $event) {
                self::assertMatchesRegularExpression("~log_message\('error', '(?:[^']*event=)?{$event}'\);~", $source);
            }
        }
    }

    public function testBothEntrypointsSuppressStartupDetailsBeforeBootstrap(): void
    {
        foreach ([ROOTPATH . 'index.php', FCPATH . 'index.php'] as $file) {
            $code = file_get_contents($file);
            self::assertMatchesRegularExpression("~^<\\?php\\s*(?:/\\*.*?\\*/\\s*)?ini_set\\('display_errors', '0'\\);~s", $code);
        }
        self::assertLessThan(strpos($code, 'require '), strpos($code, 'version_compare('));
        self::assertStringContainsString("header('HTTP/1.1 503 Service Unavailable', true, 503)", $code);
        self::assertStringContainsString("echo 'Service unavailable.';", $code);
        self::assertSame(1, substr_count($code, 'PHP_VERSION'));
    }
}
