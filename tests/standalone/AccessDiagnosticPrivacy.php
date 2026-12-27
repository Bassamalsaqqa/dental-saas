<?php

declare(strict_types=1);

// Run directly with PHP in a fresh process. No application bootstrap or autoloader.
namespace {
    if (PHP_SAPI !== 'cli') {
        exit;
    }

    const MARKER = 'SYNTHETIC_PRIVATE_EXCEPTION_927';
    function failOperation(): never { throw new RuntimeException(MARKER); }
    function check(bool $ok, string $case): void
    {
        if (!$ok) {
            throw new RuntimeException($case);
        }
    }

    function log_message(...$args): void
    {
        check(!str_contains(serialize($args), MARKER), 'Exception marker in log');
        if ($args[0] === 'error') {
            $GLOBALS['events'][] = $args;
        }
    }

    function service($name)
    {
        return match ($name) {
            'response' => new CodeIgniter\HTTP\ResponseInterface(),
            'permission' => new App\Services\PermissionService(),
        };
    }

    function redirect() { return new CodeIgniter\HTTP\ResponseInterface(); }
}

namespace CodeIgniter { class Controller {} }
namespace CodeIgniter\Filters { interface FilterInterface {} }
namespace CodeIgniter\HTTP {
    class RequestInterface
    {
        public function __construct(private string $path) {}
        public function getUri() { return $this; }
        public function getPath() { return $this->path; }
        public function hasHeader() { return false; }
    }

    class ResponseInterface
    {
        public int $status;
        public array $json;
        public string $target;
        public function setStatusCode($status) { $this->status = $status; return $this; }
        public function setJSON($json) { $this->json = $json; return $this; }
        public function to($target) { $this->target = $target; return $this; }
        public function with($key, $message) { return [$this->target, $key, $message]; }
    }
}
namespace Config {
    class Services
    {
        public static function encrypter() { return new self(); }
        public function decrypt() { failOperation(); }
    }
}
namespace App\Controllers { class BaseController {} }
namespace App\Models {
    class ActivityLogModel
    {
        public function logActivity(...$args)
        {
            check(\App\Libraries\ApiRuntimeContext::$clinic === 2, 'Audit clinic');
            $GLOBALS['audit'] = $args;
            failOperation();
        }
    }
    class TenantAwareModel
    {
        public function where() { return $this; }
        public function first() { return ['config_encrypted' => base64_encode('fixture')]; }
    }
    class ClinicSubscriptionModel
    {
        public function withoutTenantScope() { failOperation(); }
    }
}
namespace App\Libraries {
    class ApiRuntimeContext
    {
        public static ?int $clinic = null;
        public static ?int $user = 19;
        public static function setClinicId($id) { self::$clinic = $id; }
        public static function clear() { self::$clinic = self::$user = null; }
        public static function getUserId() { return self::$user; }
    }
    class IonAuth
    {
        public function loggedIn() { return true; }
        public function getUserId() { return 7; }
        public function user() { return $this; }
        public function row() { return (object) ['id'=>7]; }
    }
}
namespace App\Services {
    class PermissionService
    {
        public function getUserPermissions(...$args) { $GLOBALS['summaryArgs'] = $args; failOperation(); }
        public function hasPermission(...$args) { $GLOBALS['checks'][] = $args; failOperation(); }
    }
}

namespace {
    use App\Controllers\AppApi\V1\Foundation;
    use App\Controllers\Auth;
    use App\Filters\AppApiPermission;
    use App\Filters\PermissionFilter;
    use App\Libraries\ApiRuntimeContext;
    use App\Models\ClinicNotificationChannelModel;
    use App\Models\ClinicSubscriptionModel;
    use CodeIgniter\HTTP\RequestInterface;

    require __DIR__ . '/../../app/Filters/AppApiFilterResponse.php';
    foreach ([Foundation::class, Auth::class, AppApiPermission::class, PermissionFilter::class, ClinicNotificationChannelModel::class] as $class) {
        require __DIR__ . '/../../app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    }
    require __DIR__ . '/../../app/Helpers/auth_helper.php';

    $events = [];
    $auth = (new ReflectionClass(Auth::class))->newInstanceWithoutConstructor();
    (new ReflectionMethod($auth, 'logPasswordResetIssue'))->invoke($auth, 2, 7, 'SMTP_SEND_FAILED');
    check($audit === [7, 'password_reset_failed', 'auth', 7, 'Password reset email blocked: SMTP_SEND_FAILED',
        ['reason'=>'SMTP_SEND_FAILED']], 'Audit evidence');
    check(ApiRuntimeContext::$clinic === null && ApiRuntimeContext::$user === null, 'Runtime cleanup');
    check((new ClinicNotificationChannelModel())->getConfig(2, 'test') === null, 'Decryption fallback');

    $api = (new ReflectionClass(Foundation::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($api, 'subscriptionModel'))->setValue($api, new ClinicSubscriptionModel());
    check((new ReflectionMethod($api, 'permissionSummary'))->invoke($api, 7, false, 'tenant_ready') === [], 'Permissions');
    check((new ReflectionMethod($api, 'featureSummary'))->invoke($api, 2, 'tenant_ready') === [], 'Features');

    check($summaryArgs === [7], 'Summary actor');
    ApiRuntimeContext::$user = 19;
    foreach (['/app-api/v1/example'=>new AppApiPermission(), '/api/v1/example'=>new PermissionFilter()] as $path=>$filter) {
        $response = $filter->before(new RequestInterface($path), ['example:view']);
        check($response->status === 403 && $response->json['error']['code'] === 'forbidden', 'JSON denial');
        check(!str_contains(serialize($response), MARKER), 'Response privacy');
    }
    $web = (new PermissionFilter())->before(new RequestInterface('/example'), ['example:view']);
    check($web === ['/', 'error', 'System error during permission check.'], 'Web denial');
    check(has_permission('example', 'view') === false, 'Helper denial');
    check($checks === [
        [7, 'example', 'view'],
        [19, 'example', 'view'],
        [7, 'example', 'view'],
        [7, 'example', 'view'],
    ], 'Session, Bearer, web and helper permission arguments');
    check($events === [
        ['error', 'password_reset_audit_write_failed'],
        ['error', 'clinic_notification_config_decrypt_failed'],
        ['error', 'app_api_permission_summary_failed'],
        ['error', 'app_api_feature_summary_failed'],
        ['error', 'app_api_permission_check_failed'],
        ['error', 'permission_filter_check_failed'],
        ['error', 'permission_filter_check_failed'],
        ['error', 'auth_helper_permission_check_failed'],
    ], 'Unexpected error event or context');
    echo "Seven log producers, eight failure paths passed.\n";
}
