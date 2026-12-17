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

    public function testRoutineFailureLogsUseFixedEvents(): void
    {
        foreach ([
            'ActivityLog' => ['ACTIVITY_FETCH_FAILED', 'ACTIVITY_COUNT_FAILED', 'ACTIVITY_FILTERS_FAILED'],
            'ControlPlane/ActivityLog' => ['CP_ACTIVITY_FETCH_FAILED'],
            'BaseController' => ['NAVIGATION_TRACK_FAILED', 'NAVIGATION_COMPLETION_FAILED', 'TIMEZONE_INIT_FAILED'],
        ] as $controller => $events) {
            $source = file_get_contents(APPPATH . 'Controllers/' . $controller . '.php');
            self::assertDoesNotMatchRegularExpression('/log_message\([^;]*getMessage\(/', $source);
            foreach ($events as $event) {
                self::assertStringContainsString("event={$event}');", $source);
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
