<?php
// Run directly with PHP. Use CI's real option parser, no application boot or transport.
namespace CodeIgniter\CLI {
    class BaseCommand {}
}

namespace App\Libraries {
    class TenantJob {
        public function __construct(public int $clinicId) {}
    }
}

namespace App\Models {
    class SettingsModel {}
    class FileAttachmentModel {}
    class JobAuditModel {
        public static array $audit = [];
        public function startAudit($name, $clinic) { self::$audit = [$name, $clinic]; return 1; }
        public function finishAudit($id, $status, ...$rest) { self::$audit[] = $status; }
    }
}

namespace App\Jobs {
    class DispatchNotificationsJob extends \App\Libraries\TenantJob {
        public static array $calls = [];
        public function run($args) { self::$calls[] = [$this->clinicId, $args]; return []; }
    }
}

namespace App\Services {
    class WhatsAppWorkflowService {
        public static array $calls = [];
        public function queueDueAppointmentReminders($clinic) { self::$calls[] = ['visit', $clinic]; }
        public function queueDueInvoicePaymentReminders($clinic) { self::$calls[] = ['invoice', $clinic]; }
    }

    class DispatchService {
        public static array $calls = [];
        public function dispatchPendingForClinic($clinic, $channel, $limit, $worker) {
            self::$calls[] = [$clinic, $channel, $limit, $worker];
            return ['clinic_id' => $clinic, 'dispatcher_id' => 'fixture', 'processed' => 0, 'claimed' => 0,
                'skipped_claim' => 0, 'attempts_created' => 0, 'sent' => 0, 'failed' => 0, 'blocked' => 0];
        }
    }
}

namespace {
    use App\Commands\RunTenantJob;
    use App\Jobs\DispatchNotificationsJob as Job;
    use App\Models\JobAuditModel as Audit;
    use App\Commands\{DispatchNotifications, PruneExports, WhatsAppOpsCheck, WhatsAppQueueProductFlows, WhatsAppSeedLocalTest};
    use App\Services\{WhatsAppWorkflowService as Queue, DispatchService as Delivery};
    use CodeIgniter\CLI\CLI;

    const ENVIRONMENT = 'production', EXIT_ERROR = 1, EXIT_SUCCESS = 0;
    function is_cli() { return true; }
    function is_windows() { return PHP_OS_FAMILY === 'Windows'; }
    function log_message(...$args) {}
    $root = dirname(__DIR__, 2);
    require $root . '/system/CLI/InputOutput.php';
    require $root . '/system/CLI/CLI.php';
    require $root . '/app/Services/RetentionService.php';
    spl_autoload_register(static function ($class) use ($root) {
        if (str_starts_with($class, 'App\\Commands\\') || $class === 'App\\Libraries\\ClinicCommandOptions') {
            require $root . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        }
    });

    function invokeCommand(string $class, array $args, bool $reject = false): void
    {
        $_SERVER['argv'] = ['spark', 'fixture', ...$args];
        CLI::init();
        $params = array_merge(CLI::getSegments(), CLI::getOptions());
        array_shift($params);
        Job::$calls = Queue::$calls = Delivery::$calls = [];
        $result = (new $class())->run($params);
        if ($reject ? ($result !== EXIT_ERROR || Job::$calls || Queue::$calls || Delivery::$calls) : ($result ?? 0) !== 0) {
            throw new RuntimeException($class . ' wrong outcome for ' . json_encode($args));
        }
    }

    invokeCommand(RunTenantJob::class, ['DispatchNotificationsJob', '--clinic-id'], true);
    if (Audit::$audit !== ['DispatchNotificationsJob', null, 'fail']) throw new RuntimeException('Wrong refusal audit');
    invokeCommand(RunTenantJob::class, ['DispatchNotificationsJob', '--clinic-id', '7', '--user-id', '4'], true);
    if (Audit::$audit !== ['DispatchNotificationsJob', 7, 'fail']) throw new RuntimeException('Missing override refusal');
    invokeCommand(RunTenantJob::class, ['DispatchNotificationsJob', '--clinic-id=7', '--start-date', '2026-12-01']);
    if (Audit::$audit !== ['DispatchNotificationsJob', 7, 'success']
        || Job::$calls !== [[7, ['start_date' => '2026-12-01', 'end_date' => null]]]) throw new RuntimeException('Job scope lost');

    foreach ([['--clinic-id=19'], ['--clinic-id', '19']] as $scope) {
        invokeCommand(WhatsAppQueueProductFlows::class, [...$scope, '--no-header']);
        if (Queue::$calls !== [['visit', 19], ['invoice', 19]]) throw new RuntimeException('Clinic scope lost');
        invokeCommand(DispatchNotifications::class, [...$scope, '--channel=whatsapp', '--limit', '5']);
        if (Delivery::$calls !== [[19, 'whatsapp', 5, null]]) throw new RuntimeException('Dispatch scope lost');
    }
    foreach ([[], ['--appointments'], ['--payments']] as $args) {
        invokeCommand(WhatsAppQueueProductFlows::class, $args, true);
    }
    invokeCommand(WhatsAppQueueProductFlows::class, ['--appointments', '--clinic-id=19']);
    if (Queue::$calls !== [['visit', 19]]) throw new RuntimeException('Appointment scope lost');
    invokeCommand(WhatsAppQueueProductFlows::class, ['--payments', '--clinic-id', '7']);
    if (Queue::$calls !== [['invoice', 7]]) throw new RuntimeException('Invoice mode changed');
    foreach ([['--clinic-id'], ['--clinic-id='], ['--clinic-id', '0'], ['--clinic-id', '-1'], ['--clinic-id', '7x'],
              ['--clinic-id', '4294967296'], ['--clinic-id', '7', '--clinic-id', '8'], ['--clinic-id=7', '--clinic-id', '8'],
              ['--clinic', '7'], ['--clinic-id', '7', '9']] as $args) {
        foreach ([WhatsAppQueueProductFlows::class, DispatchNotifications::class, WhatsAppOpsCheck::class] as $command) {
            invokeCommand($command, $args, true);
        }
    }
    foreach ([[], ['--clinic-id', '7', '--channel'], ['--clinic-id', '7', '--channel', 'unknown']] as $args) {
        invokeCommand(DispatchNotifications::class, $args, true);
    }
    invokeCommand(WhatsAppSeedLocalTest::class, ['--clinic-id', '7', '--wa-access-token', 'test', '--wa-app-secret', 'test',
        '--wa-verify-token', 'test', '--wa-phone-number-id', 'test'], true);
    invokeCommand(PruneExports::class, [], true);
    echo "PASS notification command scope and refusal status\n";
}
