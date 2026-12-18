<?php

declare(strict_types=1);

// Independent application connection for the subscription lock barrier.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require $root . '/scripts/TestDatabasePreflight.php';
\Scripts\TestDatabasePreflight::enforceEnvironment();
require $root . '/vendor/autoload.php';
require $root . '/system/Test/bootstrap.php';
$config = new \Config\Database();
$errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default);
if ($errors || (int) $config->tests['port'] !== 3307) { fwrite(STDERR, 'Unsafe test target'); exit(2); }
$db = \Config\Database::connect("tests");
$db->initialize();
$ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
$liveErrors = \Scripts\TestDatabasePreflight::validateLiveConnection($db);
if ($liveErrors || !$ownership['allowed']) { fwrite(STDERR, 'Disposable database identity/ownership validation failed.'); exit(2); }
$db->query('SET SESSION innodb_lock_wait_timeout = 8');
[$operation, $actor, $clinic, $plan, $id] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
session()->set(['user_id' => $actor, 'global_mode' => $operation !== 'tenant']);
if ($operation === 'tenant') {
    session()->set('active_clinic_id', $clinic);
}
$service = new \App\Services\ControlPlaneSubscriptionService($db);
echo $db->connID->thread_id, "\n";
flush();
$result = match ($operation) {
    'tenant' => $service->requestTenantPlan($plan, 'monthly', null),
    'create' => $service->createPlanRequest($clinic, $plan, 'monthly'),
    'approve' => $service->approvePlanRequest($id, $actor, $plan, 'monthly'),
    'reject' => $service->rejectPlanRequest($id, 'review'),
    'delete' => $service->deletePlanRequest($id),
    'start' => $service->startSubscription($clinic, $plan, 'monthly', $actor),
};
echo json_encode($result, JSON_THROW_ON_ERROR);
