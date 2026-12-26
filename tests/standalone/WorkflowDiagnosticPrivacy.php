<?php

declare(strict_types=1);

// Run directly without framework bootstrap, connections, logger or drivers.
namespace CodeIgniter {
    class Model
    {
        public function where(...$args) { return $this; }
        public function first() { return ['secret_encrypted' => base64_encode(MARKER)]; }
    }
}

namespace CodeIgniter\Database {
    class BaseConnection {}
}

namespace Config {
    class Services
    {
        public static function encrypter() { throw new \RuntimeException(MARKER); }
    }
}

namespace App\Controllers {
    class BaseController {}
}

namespace App\Models {
    class ClinicSubscriptionModel
    {
        public function withoutTenantScope() { throw new \RuntimeException(MARKER); }
    }

    class ControlPlaneAuditModel {}
    class NotificationAttemptModel
    {
        public function insert(array $data) { return false; }
        public function errors() { return ['field' => MARKER]; }
    }
}

namespace {
    const MARKER = "synthetic-private-marker\nsecond line";
    $logs = [];
    function log_message(...$args): void { $GLOBALS['logs'][] = $args; }
    function service($name) { throw new RuntimeException(MARKER); }

    function checkFailure(string $event, mixed $actual, mixed $expected): void
    {
        global $logs;
        if ($actual !== $expected || $logs !== [['error', $event]]) {
            throw new RuntimeException("Unexpected fallback or diagnostic for $event");
        }
        $logs = [];
    }

    $app = dirname(__DIR__, 2) . '/app/';
    require $app . 'Controllers/Dashboard.php';
    require $app . 'Models/PlatformSecretModel.php';
    require $app . 'Services/PlanGuard.php';
    require $app . 'Services/ControlPlaneAuditService.php';
    require $app . 'Services/DispatchService.php';

    $dashboard = (new ReflectionClass(App\Controllers\Dashboard::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($dashboard, 'financeModel'))->setValue($dashboard, new class {
        public function getMonthlyRevenueByClinic($id, $year) { throw new RuntimeException(MARKER); }
    });
    checkFailure('event=DASHBOARD_REVENUE_CHART_FAILED',
        (new ReflectionMethod($dashboard, 'getMonthlyRevenueForChartByClinic'))->invoke($dashboard, 2), null);

    checkFailure('PLATFORM_SECRET_DECRYPT_FAILED', (new App\Models\PlatformSecretModel())->getSecret(MARKER), null);

    $guard = (new ReflectionClass(App\Services\PlanGuard::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($guard, 'db'))->setValue($guard, new CodeIgniter\Database\BaseConnection());
    checkFailure('PLAN_FEATURE_LOOKUP_FAILED', $guard->isFeatureEnabled(2, MARKER, true), false);

    $audit = new App\Services\ControlPlaneAuditService();
    checkFailure('CONTROL_PLANE_AUDIT_WRITE_FAILED', $audit->logEvent(MARKER), false);
    try {
        $audit->logEvent(MARKER, [], true);
        throw new LogicException('Missing audit exception');
    } catch (RuntimeException $error) {
        checkFailure('CONTROL_PLANE_AUDIT_WRITE_FAILED', $error->getMessage(), MARKER);
    }

    $dispatch = (new ReflectionClass(App\Services\DispatchService::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($dispatch, 'attemptModel'))->setValue($dispatch, new App\Models\NotificationAttemptModel());
    checkFailure('NOTIFICATION_ATTEMPT_INSERT_FAILED',
        (new ReflectionMethod($dispatch, 'createAttemptRecord'))->invoke($dispatch, ['id'=>3, 'channel_type'=>MARKER], 2), null);
    echo "Six workflow diagnostic checks passed\n";
}
