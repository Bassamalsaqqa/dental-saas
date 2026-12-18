<?php
declare(strict_types=1);

// One synthetic status callback, with no queue or transport entry point.
pcntl_alarm(20);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/OfflineDispatchSql.php';
OfflineDispatchSql::installDoubles();
[$provider, $status] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (!preg_match('/^offline-confirmation-[0-9]+$/D', $provider)
    || !in_array($status, ['failed', 'read'], true)) {
    throw new LogicException('Expected synthetic receipt');
}
$db = Config\Database::connect('tests');
$db->query('SET SESSION innodb_lock_wait_timeout = 12');
$id = static fn() => (int) $db->query('SELECT CONNECTION_ID() id')->getRow('id');
session()->set(['active_clinic_id' => 1, 'is_background_job' => true]);
$hook = new App\Controllers\Webhooks\WhatsAppWebhook();
echo $id(), PHP_EOL;
fflush(STDOUT);
$result = (new ReflectionMethod($hook, 'processStatusEvent'))->invoke($hook, ['payload' => [
    'metadata' => ['phone_number_id' => 'offline-channel'],
    'status' => ['id' => $provider, 'status' => $status],
]]);
echo json_encode([$id(), $result, $db->transDepth, $db->transStatus(), count(RecordingTransport::$calls)]), PHP_EOL;
