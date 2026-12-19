<?php

declare(strict_types=1);

use App\Services\WhatsAppStaffAssistant;
use App\Services\WhatsAppStaffStore;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Model;

if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/WhatsAppWebhookJournal.php';
require __DIR__ . '/../_support/fixtures/WhatsAppStaffConnection.php';
require __DIR__ . '/../../app/Services/WhatsAppStaffStore.php';
require __DIR__ . '/../../app/Services/WhatsAppStaffAssistant.php';

$db = new BaseConnection();
$now = new DateTimeImmutable('2026-12-18T19:00:00Z');
$app = ['verified' => true, 'actor' => 42, 'clinic' => 7];
$routes = $owners = [];
$permissions = new App\Services\PermissionService();
$roles = new App\Models\RoleModel();
$plan = new App\Services\PlanGuard();
$restart = function () use ($permissions, $roles, $plan, &$db, &$app, &$routes, &$owners, &$now) {
    return new WhatsAppStaffAssistant(new WhatsAppStaffStore($db), $permissions, $roles, $plan, str_repeat('k', 32),
        function () use (&$app) { return $app; },
        function ($row) use (&$routes) { return $routes[$row['id']] ?? null; },
        function () use (&$owners) { return $owners; },
        function () use (&$now) { return $now; }, 60, 300, 10, 5, 3);
};
$assistant = $restart();
$number = '009876';
$owners[] = ['sender_digest' => $assistant->senderDigest($number), 'patientMatches' => 0,
    'appointments.create' => true, 'finance.reports' => true, 'reportsEntitled' => true,
    'clinicNow' => new DateTimeImmutable('2026-12-18T23:59:00+02:00')] + $staffRow;

// Feed only fresh rows accepted by the canonical signed webhook in its synthetic environment.
$send = function (int $event, string $body, bool $tamper = false, string $from = '009876')
    use (&$assistant, &$db, &$routes, $controller, $direct) {
    $id = "candidate-$event";
    $message = ['id' => $id, 'type' => 'text', 'from' => $from, 'text' => ['body' => $body]];
    signedStaffRequest($controller, new OfflineStaffLink(), $message, $direct, $tamper);
    $key = "$id/message:text";
    if (!isset(Model::$observations[$key])) return 'silent';
    [$clinic, $criteria, $matches] = Model::$observations[$key]['queries'][0];
    $routes[$event] = ['signed' => true, 'clinic' => $clinic, 'sender' => $criteria['wa_number'][0],
        'staffOnly' => $matches === 0];
    $db->journal[$event] = ['id' => $event] + Model::$rows[$key];
    return $assistant->inbound($event);
};
$app['verified'] = false;
check(!$assistant->begin($number), 'unverified app');
$app['verified'] = true;
$owners[] = $owners[0];
check(!$assistant->begin($number), 'ambiguous sender');
array_pop($owners);
$first = $assistant->begin($number);
$now = $now->modify('+60 seconds');
check($send(1, $first) === 'silent', 'expired proof');
$proof = $assistant->begin($number);
check($send(2, $first) === 'silent' && $send(3, $proof, true) === 'silent', 'rotated and unsigned proofs');
$permissions->active = false;
check($send(4, $proof) === 'silent', 'membership lost before verification');
$permissions->active = true;
check($send(50, $proof) === 'silent', 'restored access must not revive an invalidated challenge');
$proof = $assistant->begin($number);
check($send(5, $proof) === 'linked' && $send(6, $proof) === 'silent', 'single use');
check($send(7, 'شو في فاضي بكرا') === 'queued' && $db->jobs[7]['target_date'] === '2026-12-19', 'clinic day');
check(!str_contains(serialize([$db->jobs, $db->links]), $number)
    && !str_contains(serialize([$db->jobs, $db->links]), $proof)
    && !str_contains(serialize($db->jobs), 'شو في فاضي بكرا'), 'no source data copies');
$assistant = $restart();
$db->journal[8] = ['id' => 8] + $db->journal[7];
$routes[8] = $routes[7];
check($assistant->inbound(7) === 'silent' && $assistant->inbound(8) === 'silent', 'event and provider replay');
$db->journal[8]['provider_event_id'] = 'different';
check($assistant->inbound(8) === 'silent', 'mismatched provider id');
$token = $assistant->claim(7);
check($token && !$assistant->claim(7), 'exclusive lease');
$now = $now->modify('+10 seconds');
$new = $assistant->claim(7);
$never = fn () => throw new LogicException('unexpected enqueue');
check($new && $assistant->process(7, $token, $never) === 'stale', 'expired worker fenced');
check($assistant->process(7, $new, fn () => null) === 'queued' && !$assistant->claim(7), 'retry delay');
$now = $now->modify('+5 seconds');
$receipt = fn ($job) => ['status' => 'queued', 'recipient_type' => 'user', 'recipient_id' => 42,
    'clinic_id' => 7, 'message_digest' => $job['message_digest'], 'notification_id' => 91, 'quotaConfirmed' => true];
$token = $assistant->claim(7);
check($assistant->process(7, $token, function ($job, $reply) use ($receipt) {
    check($reply['path'] === '/appointment/create?appointment_date=2026-12-19'
        && str_contains($reply['text'], 'الطبيب'), 'Arabic handoff');
    return $receipt($job);
}) === 'completed' && !$assistant->claim(7), 'confirmed queue only');
check($assistant->open(7) === '/appointment/create?appointment_date=2026-12-19', 'authenticated handoff');
$app['clinic'] = 8;
check(!$assistant->open(7), 'explicit selection required');
$app['clinic'] = 7;
$roles->grants['appointments.create'] = false;
check(!$assistant->open(7) && $send(9, 'slots tomorrow') === 'silent', 'no stale directory grant');
$roles->grants['appointments.create'] = true;
$gates = [&$owners[0]['enabled'], &$plan->whatsApp, &$owners[0]['canReceive'], &$plan->reports,
    &$roles->grants['finance.reports'], &$permissions->active];
foreach ($gates as $i => &$gate) {
    $event = 10 + $i;
    check($send($event, 'cash today') === 'queued', 'cash intake');
    $token = $assistant->claim($event);
    $gate = false;
    check($assistant->process($event, $token, $never) === 'cancelled', "lost gate $i");
    $gate = true;
}
unset($gate);
check($send(16, 'help') === 'queued', 'interrupted claim');
$token = $assistant->claim(16);
try {
    $assistant->process(16, $token, $never);
    throw new RuntimeException('exception lost');
} catch (LogicException $error) {
    check($error->getMessage() === 'unexpected enqueue' && $db->jobs[16]['status'] === 'processing', 'rollback');
}
$now = $now->modify('+10 seconds');
foreach (['queued', 'failed'] as $expected) {
    check($assistant->process(16, $assistant->claim(16), fn () => null) === $expected, 'bounded retries');
    $now = $now->modify('+5 seconds');
}
check($send(17, 'help') === 'queued', 'expiry intake');
$now = $now->modify('+300 seconds');
check(!$assistant->claim(17) && $db->jobs[17]['status'] === 'failed', 'expired job');
$owners[0]['patientMatches'] = 1;
check($send(18, 'help') === 'silent', 'patient overlap');
$owners[0]['patientMatches'] = 0;
$owners[0]['entitled'] = false;
check($send(19, 'help') === 'silent', 'assistant entitlement required independently of WhatsApp setup');
$owners[0]['entitled'] = true;
check($send(20, 'help') === 'queued' && $assistant->process(20, $assistant->claim(20),
    fn ($job) => ['status' => 'blocked'] + $receipt($job)) === 'failed', 'blocked ID');
$roles->grants['appointments.view'] = false;
$roles->grants['appointments.read'] = true;
check($send(63, 'schedule today') === 'queued', 'read alias intake');
check($assistant->process(63, $assistant->claim(63), $receipt) === 'completed' && $assistant->open(63), 'read alias permitted');
$roles->grants['appointments.read'] = false;
check(!$assistant->open(63), 'read alias revoked');
$roles->grants['appointments.view'] = true;
foreach ([60 => 'lease', 61 => 'midnight', 62 => 'both'] as $event => $case) {
    check($send($event, 'schedule today') === 'queued', 'slow handoff intake');
    $before = $owners[0]['clinicNow'];
    $outcome = $assistant->process($event, $assistant->claim($event), function ($job) use (&$now, &$owners, $case, $receipt) {
        if ($case !== 'midnight') $now = $now->modify('+10 seconds');
        if ($case !== 'lease') $owners[0]['clinicNow'] = $owners[0]['clinicNow']->modify('+1 minute');
        return $receipt($job);
    });
    check($outcome === ($case === 'midnight' ? 'cancelled' : 'stale') && empty($db->jobs[$event]['notification_id']), $case);
    $owners[0]['clinicNow'] = $before;
}
check($send(21, 'schedule today') === 'queued', 'schedule');
$owners[0]['clinicNow'] = $owners[0]['clinicNow']->modify('+1 minute');
check(!$assistant->claim(21) && $db->jobs[21]['status'] === 'cancelled', 'midnight');
check($send(22, 'help') === 'queued' && $assistant->disconnect($number), 'disconnect');
check($send(23, $assistant->begin($number)) === 'linked' && !$assistant->claim(22), 'revision fence');
check($send(24, 'help') === 'queued', 'before stop');
$token = $assistant->claim(24);
$db->journal[51] = ['id' => 51, 'provider_event_id' => 'unexpected'] + $db->journal[24];
$routes[51] = $routes[24];
$db->journal[51]['payload_json'] = json_encode(['message' => [
    'type' => 'text', 'id' => 'wrong', 'from' => '000111', 'text' => ['body' => 'STOP']]]);
check($assistant->inbound(51) === 'silent', 'inconsistent withdrawal routing');
check($send(25, 'توقف') === 'opt_out' && $assistant->process(24, $token, $never) === 'cancelled', 'withdrawal');
$owners[0]['actor'] = $app['actor'] = 43;
check(!$restart()->begin($number), 'suppression survives reassignment and service recreation');
check($send(26, 'STOP', false, '001234') === 'opt_out', 'patient-only withdrawal');
check($db->links[7][bin2hex($assistant->senderDigest('001234'))]['state'] === 'suppressed', 'no owner needed');
echo "Staff candidate lifecycle passed with synthetic storage.\n";
