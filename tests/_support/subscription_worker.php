<?php

declare(strict_types=1);

// Independent application connection for the subscription lock barrier.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require $root . '/scripts/TestDatabasePreflight.php';
if (getenv('WRITEPATH') && is_dir(getenv('WRITEPATH'))) {
    define('WRITEPATH', rtrim(getenv('WRITEPATH'), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
}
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
[$operation, $actor, $clinic, $plan, $id, $sub, $timeout] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$db->query($timeout ? 'SET SESSION innodb_lock_wait_timeout = 1' : 'SET SESSION innodb_lock_wait_timeout = 8');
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
    'extend' => $service->extendSubscription($clinic, 'monthly', $actor, $sub['end_at'] ?? '__NULL__',
        $sub['updated_at'] ?? '__NULL__', expectedSubscriptionId: (int) $sub['id']),
    'dates' => $service->updateSubscriptionDates($clinic, null, '2035-01-01 00:00:00', $actor,
        $sub['start_at'], $sub['end_at'] ?? '__NULL__', $sub['updated_at'] ?? '__NULL__', expectedSubscriptionId: (int) $sub['id']),
    'suspend' => $service->suspendClinic($clinic, $actor, $sub['expected_clinic_review']),
    'reactivate' => $service->reactivateClinic($clinic, $actor, $sub['expected_clinic_review']),
    'terminate' => $service->terminateClinic($clinic, $actor, $sub['expected_clinic_review']),
    'cancel' => $service->cancelSubscription($clinic, $actor, expectedUpdatedAt: $sub['updated_at'] ?? '__NULL__', expectedSubscriptionId: (int) $sub['id']),
    'start' => $service->startSubscription($clinic, $plan, 'monthly', $actor,
        expectedReview: $sub['expected_subscription_review']),
};
echo json_encode($result, JSON_THROW_ON_ERROR);
