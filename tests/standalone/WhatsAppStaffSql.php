<?php

declare(strict_types=1);

use App\Services\WhatsAppCallQuota;
use App\Services\WhatsAppStaffAssistant;
use App\Services\WhatsAppStaffStore;
use CodeIgniter\Database\MySQLi\Connection;
use Scripts\TestDatabasePreflight as Preflight;

if (PHP_SAPI !== 'cli') exit;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../scripts/TestDatabasePreflight.php';
require __DIR__ . '/../_support/fixtures/WhatsAppStaffAccess.php';

// Keep application listeners and environment out of this driver-only process.
(new ReflectionProperty(CodeIgniter\Events\Events::class, 'initialized'))->setValue(null, true);
function check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}
function log_message($level, $message): void
{
    throw new RuntimeException($message);
}

$root = $argv[1] ?? '';
$socket = "$root/mysql.sock";
check(preg_match('#^/dev/shm/wa-staff\.[a-zA-Z0-9]{8}$#D', $root) === 1
    && realpath($root) === $root && fileowner($root) === posix_geteuid()
    && (fileperms($root) & 0777) === 0700 && filetype($socket) === 'socket'
    && ini_get('mysqli.default_socket') === $socket
    && trim(file_get_contents("$root/server.pid")) === ($argv[2] ?? ''), 'private server required');

$config = ['hostname' => 'localhost', 'username' => posix_getpwuid(posix_geteuid())['name'],
    'database' => Preflight::APPROVED_DISPOSABLE_TEST_DB, 'DBDriver' => 'MySQLi',
    'charset' => 'utf8mb4', 'DBCollat' => 'utf8mb4_unicode_ci', 'port' => 3306];
$connect = static function () use ($config, $root, $socket): Connection {
    check(!Preflight::validateConfigBeforeConnection($config, ['database' => Preflight::DISALLOWED_BUSINESS_DB]), 'config');
    $db = new Connection($config);
    $identity = $db->query('SELECT @@socket AS sock, @@datadir AS dir, @@skip_networking AS offline')->getRowArray();
    check($identity['sock'] === $socket && $identity['dir'] === "$root/data/" && (int) $identity['offline'] === 1
        && !Preflight::validateLiveConnection($db), 'isolated SQL identity');
    return $db;
};
$db = $connect();
foreach (['WhatsAppCallQuota', 'WhatsAppOptOutText', 'WhatsAppStaffText', 'WhatsAppStaffStore', 'WhatsAppStaffAssistant'] as $service) {
    require __DIR__ . "/../../app/Services/$service.php";
}

$number = '009876';
$now = new DateTimeImmutable('2026-12-18T19:00:00Z');
$make = static function (Connection $connection, int $elapsed = 0, ?Closure $clock = null) use ($now): WhatsAppStaffAssistant {
    $now = $now->modify("+$elapsed seconds");
    $permissions = new App\Services\PermissionService();
    $permissions->grants['patients.view'] = true;
    return new WhatsAppStaffAssistant(new WhatsAppStaffStore($connection), $permissions,
        new App\Models\RoleModel(), new App\Services\PlanGuard(), str_repeat('k', 32),
        fn () => ['verified' => true, 'actor' => 42, 'clinic' => 7],
        fn ($clinic, $digest) => [['actor' => 42, 'clinic' => 7, 'sender_digest' => $digest,
            'clinicNow' => $now, 'patientMatches' => 0, 'uniqueStaff' => true, 'clinicSelected' => true,
            'activeMember' => true, 'entitled' => true, 'enabled' => true, 'canReceive' => true]],
        $clock ?? fn () => $now, 60, 300, 10, 5, 3);
};

// Only the worker reports its dedicated admission connection to the lock observer.
function db_connect($group = null, bool $shared = true): Connection
{
    global $db, $connect, $argv;
    if ($shared) return $db;
    $connection = $connect();
    if (($argv[3] ?? '') === '--quota') echo $connection->connID->thread_id, PHP_EOL;
    return $connection;
}

if (($argv[3] ?? '') === '--quota') {
    echo (new WhatsAppCallQuota())->admit(7, 42) ?? 'admitted';
    exit;
}
if (($argv[3] ?? '') === '--claim') {
    echo $db->connID->thread_id, PHP_EOL;
    echo $make($db)->claim(8) === null ? 'busy' : 'claimed';
    exit;
}
if (($argv[3] ?? '') === 'restarted') {
    $after = $make($db, 30);
    check($db->query("SELECT state FROM whatsapp_staff_links WHERE clinic_id = 7")->getRow('state') === 'suppressed'
        && $after->begin($number) === null, 'suppression survives server restart');
    $command = $db->query('SELECT status, notification_id FROM whatsapp_staff_commands WHERE event_id = 8')->getRowArray();
    check($command['status'] === 'completed' && (int) $command['notification_id'] === 88
        && $after->claim(8) === null, 'completed delivery cannot be reclaimed');
    check($db->query('SELECT status FROM whatsapp_staff_commands WHERE event_id = 5')->getRow('status') === 'cancelled'
        && $after->claim(5) === null, 'withdrawn job stays cancelled');
    check($db->query('SELECT id FROM whatsapp_provider_calls WHERE clinic_id = 7 AND patient_id = 42')->getNumRows() === 3,
        'admission records survive server restart');
    echo "Suppression, completed and cancelled jobs and admission records survived server restart.\n";
    exit;
}
check(Preflight::verifyOwnershipForReset($db)['allowed'] && !$db->listTables(), 'fresh synthetic database');

// The journal is a minimal fixture. Use the validated staged definitions for both staff tables.
$db->query('CREATE TABLE whatsapp_delivery_events (
    id INT PRIMARY KEY, provider_event_id VARCHAR(64), event_type VARCHAR(32), payload_json TEXT
) ENGINE=InnoDB');
$fixture = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/WhatsAppStaffSchema.php') . ' --fixture');
$definitions = json_decode($fixture, true, 4, JSON_THROW_ON_ERROR);
$db->query('CREATE TABLE whatsapp_tenant_policies (
    clinic_id INT PRIMARY KEY, suspended TINYINT, per_hour_limit INT,
    daily_limit INT, monthly_limit INT, per_patient_daily_limit INT
) ENGINE=InnoDB');
check(count($definitions) === 4, 'staff and quota definitions required');
foreach ($definitions as $definition) {
    check($db->query($definition) === true, 'isolated staff fixture');
}

$peer = $connect();
check($peer->connID->thread_id !== $db->connID->thread_id, 'independent sessions');
$store = new WhatsAppStaffStore($db);
$refuse = static function () use ($store) {
    try {
        $store->atomic(static fn () => throw new LogicException('entered caller transaction'));
        throw new LogicException('outer transaction accepted');
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'Staff transaction unavailable', 'ownership refusal');
    }
};
foreach ([false, true] as $raw) {
    check($raw ? $db->connID->begin_transaction() : $db->transBegin(), 'outer begin');
    $db->query('INSERT INTO whatsapp_delivery_events (id) VALUES (99)');
    $refuse();
    check($db->transDepth === ($raw ? 0 : 1)
        && $db->query('SELECT id FROM whatsapp_delivery_events')->getNumRows() === 1
        && !$peer->query('SELECT id FROM whatsapp_delivery_events')->getNumRows(), 'outer work intact');
    check($raw ? $db->connID->rollback() : $db->transRollback(), 'caller rollback');
}
$db->connID->autocommit(false);
$refuse();
$db->connID->autocommit(true);
try {
    $store->atomic(fn () => $db->transBegin());
    throw new LogicException('unbalanced callback accepted');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'Staff transaction failed' && $db->transDepth === 0, 'nested rollback: ' . $error->getMessage());
}
try {
    $store->atomic(function () use ($db) {
        $db->query('INSERT INTO whatsapp_delivery_events (id) VALUES (98)');
        throw new LogicException('abort');
    });
} catch (LogicException $error) {
    check($error->getMessage() === 'abort', 'rollback exception');
}
check($db->transDepth === 0 && !$db->query('SELECT id FROM whatsapp_delivery_events')->getNumRows(), 'rollback');

$payloads = [];
$inbound = static function (WhatsAppStaffAssistant $worker, int $event) use (&$payloads, $number) {
    return $worker->inbound($event, 7, $number, false, $payloads[$event]);
};
$record = static function (int $event, string $body, string $id) use ($peer, $number, &$payloads) {
    $payload = json_encode($payloads[$event] = ['message' => ['from' => $number, 'id' => $id, 'type' => 'text',
        'text' => ['body' => $body]]], JSON_THROW_ON_ERROR);
    $peer->query('INSERT INTO whatsapp_delivery_events VALUES (?, ?, ?, ?)', [$event, $id, 'message:text', $payload]);
};
$worker = $make($peer);
$record(1, $make($db)->begin($number), 'proof');
$db->close();
check($inbound($worker, 1) === 'linked', 'persistent proof');
$record(2, 'help', 'first');
$record(3, 'help', 'first');
check($inbound($worker, 2) === 'queued', 'enqueue');
$fresh = $make($connect());
check($inbound($fresh, 2) === 'silent' && $inbound($fresh, 3) === 'silent', 'event and message replay');
$token = $fresh->claim(2);
check($token !== null && !$worker->claim(2), 'exclusive claim');
check($worker->disconnect($number) && !$fresh->disconnect($number), 'revocation');
$record(4, $fresh->begin($number), 'relink');
check($inbound($worker, 4) === 'linked', 'new binding');
foreach ([20=>['كم موعد ضايل اليوم؟', '2026-12-18'],21=>['And tomorrow after four?', '2026-12-19']] as $event=>[$text,$date]) {
    $record($event, $text, "assistant-$event");
    check($inbound($worker, $event) === 'queued' && $inbound($fresh, $event) === 'silent', 'assistant event replay');
    $job = $peer->query('SELECT intent,target_date FROM whatsapp_staff_commands WHERE event_id=?',[$event])->getRowArray();
    check($job === ['intent'=>'schedule','target_date'=>$date], 'assistant date and staged enum');
    check($fresh->process($event,$fresh->claim($event),static fn($job)=>[
        'notification_id'=>200+$event,'status'=>'queued','quotaConfirmed'=>true,'message_digest'=>$job['message_digest'],
        'clinic_id'=>7,'recipient_type'=>'user','recipient_id'=>42,
    ]) === 'completed' && $worker->open($event) === '/appointment?date='.$date, 'resolved signed schedule action');
}
$never = fn () => throw new LogicException('unexpected handoff');
check($fresh->process(2, $token, $never) === 'cancelled', 'old revision fenced');
// Delivery/resume owns the previous command while a different connection admits a follow-up.
// Reading the completed predecessor must not wait for the handle update under the binding lock.
$peer->query('UPDATE whatsapp_staff_commands SET delivered=1 WHERE event_id=21');
$held = $connect();
check($held->transBegin(), 'hold prior command');
try {
    $held->query('SELECT event_id FROM whatsapp_staff_commands WHERE event_id=21 FOR UPDATE');
    $peer->query('SET SESSION innodb_lock_wait_timeout=1');
    $record(22, 'طيب احجز أول موعد لنور', 'after-restart');
    check($inbound($worker, 22) === 'queued', 'concurrent admission while predecessor locked');
    check((int)$peer->query('SELECT prior_event FROM whatsapp_staff_commands WHERE event_id=22')->getRow('prior_event') === 21,
        'follow-up uses only the delivered predecessor');
} finally {
    $held->transRollback();
    $held->close();
    $peer->query('SET SESSION innodb_lock_wait_timeout=DEFAULT');
}

foreach ([10 => null, 11 => ['status' => 'blocked'], 12 => ['status' => 'queued'],
    13 => ['notification_id' => 4294967296], 14 => ['notification_id' => 4294967295]] as $event => $evidence) {
    $record($event, 'help', "handoff-$event");
    check($inbound($worker, $event) === 'queued', 'handoff input');
    $result = $worker->process($event, $worker->claim($event), function ($job) use ($peer, $event, $evidence) {
        $peer->query('INSERT INTO whatsapp_delivery_events (id) VALUES (?)', [100 + $event]);
        if ($event < 13) return $evidence;
        return $evidence + ['status' => 'queued', 'quotaConfirmed' => true, 'message_digest' => $job['message_digest'],
            'clinic_id' => 7, 'recipient_type' => 'user', 'recipient_id' => 42];
    });
    $expected = match ($event) { 10 => 'queued', 14 => 'completed', default => 'failed' };
    check($result === $expected, 'handoff result');
    $committed = $peer->query('SELECT id FROM whatsapp_delivery_events WHERE id = ?', [100 + $event])->getNumRows();
    check($committed === (int) ($expected === 'completed'), 'only confirmed queue writes commit');
}
$tick = $now;
$slow = $make($peer, 0, static function () use (&$tick) { return $tick; });
$record(15, 'help', 'lease-expiry');
check($inbound($slow, 15) === 'queued', 'lease fixture');
$result = $slow->process(15, $slow->claim(15), function ($job) use ($peer, &$tick) {
    $peer->query('INSERT INTO whatsapp_delivery_events (id) VALUES (115)');
    $tick = $tick->modify('+10 seconds');
    return ['notification_id' => 115, 'status' => 'queued', 'quotaConfirmed' => true,
        'message_digest' => $job['message_digest'], 'clinic_id' => 7, 'recipient_type' => 'user', 'recipient_id' => 42];
});
check($result === 'stale' && !$peer->query('SELECT id FROM whatsapp_delivery_events WHERE id = 115')->getNumRows(),
    'expired claim discards staged queue write');
check($slow->claim(15) !== null, 'expired work can be reclaimed');
// Hold the row until both independent PHP workers are waiting in InnoDB.
$record(8, 'help', 'contended');
check($inbound($worker, 8) === 'queued', 'contended command');
$compete = static function (string $mode, string $lock) use ($peer, $socket, $root, $argv): array {
    check($peer->transBegin(), 'block workers');
    check($peer->query($lock)->getNumRows() === 1, 'locked one row');
    $children = $ids = $outcomes = [];
    try {
        foreach ([0, 1] as $index) {
            $process = proc_open([PHP_BINARY, '-d', "mysqli.default_socket=$socket", __FILE__, $root, $argv[2], $mode],
                [1 => ['pipe', 'w']], $pipes);
            check(is_resource($process), 'start worker');
            $children[] = [$process, $pipes[1]];
            stream_set_timeout($pipes[1], 10);
            $ids[] = (int) fgets($pipes[1]);
        }
        check(min($ids) > 0 && $ids[0] !== $ids[1], 'distinct workers');
        $deadline = microtime(true) + 5;
        do {
            $waiting = $peer->query('SELECT COUNT(DISTINCT t.trx_mysql_thread_id) AS n
                FROM information_schema.innodb_lock_waits w
                JOIN information_schema.innodb_trx t ON t.trx_id = w.requesting_trx_id
                WHERE t.trx_mysql_thread_id IN (?, ?)', $ids)->getRowArray();
            if ((int) $waiting['n'] === 2) break;
            // Leave time for MariaDB to refresh the InnoDB monitoring snapshot.
            usleep(200000);
        } while (microtime(true) < $deadline);
        check((int) $waiting['n'] === 2, 'both workers waiting');
    } finally {
        $peer->transRollback();
        foreach ($children as [$process, $pipe]) {
            $outcomes[] = stream_get_contents($pipe);
            fclose($pipe);
            check(proc_close($process) === 0, 'worker exit');
        }
    }
    sort($outcomes);
    return $outcomes;
};
$outcomes = $compete('--claim', 'SELECT event_id FROM whatsapp_staff_commands WHERE event_id = 8 FOR UPDATE');
check($outcomes === ['busy', 'claimed'], 'single winner');
$claimed = $peer->query('SELECT status, attempts, claim_token FROM whatsapp_staff_commands WHERE event_id = 8')->getRowArray();
check($claimed['status'] === 'processing' && (int) $claimed['attempts'] === 1, 'one persisted claim');
// The winning process has exited. Reclaim at lease expiry and fence its old token.
check($make($connect(), 9)->claim(8) === null, 'lease held before expiry');
$recovery = $make($connect(), 10);
$replacement = $recovery->claim(8);
check($replacement !== null && $replacement !== $claimed['claim_token'], 'expired lease replaced');
check($recovery->process(8, $claimed['claim_token'], $never) === 'stale', 'former worker fenced');
check($recovery->process(8, $replacement, static fn ($job) => [
    'notification_id' => 88, 'status' => 'queued', 'quotaConfirmed' => true,
    'message_digest' => $job['message_digest'], 'clinic_id' => 7, 'recipient_type' => 'user', 'recipient_id' => 42,
]) === 'completed', 'replacement handoff');
check($make($connect(), 21)->claim(8) === null, 'completed job stays terminal');
$record(5, 'help', 'second');
check($inbound($worker, 5) === 'queued', 'post-relink command');
$token = $fresh->claim(5);
$record(6, 'توقف', 'stop');
check($inbound($worker, 6) === 'opt_out' && $fresh->process(5, $token, $never) === 'cancelled', 'suppression');
$record(7, 'help', 'third');
$restart = $make($connect());
check(!$restart->begin($number) && $inbound($restart, 7) === 'silent', 'durable suppression');
$db = $connect();
$quota = new WhatsAppCallQuota();
$db->query('INSERT INTO whatsapp_tenant_policies VALUES (7, 0, 20, 50, 1000, 3, NULL),
    (8, 0, 20, 50, 1000, 3, UTC_TIMESTAMP(6))');
check($quota->admit(7, 42) === WhatsAppCallQuota::UNAVAILABLE, 'unverified history');
$db->query('UPDATE whatsapp_tenant_policies SET quota_history_verified_at = UTC_TIMESTAMP(6) WHERE clinic_id = 7');
check($quota->admit(7, 42) === null && $quota->admit(7, 42) === null, 'two prior admissions');
$outcomes = $compete('--quota', 'SELECT clinic_id FROM whatsapp_tenant_policies WHERE clinic_id = 7 FOR UPDATE');
check($outcomes === [WhatsAppCallQuota::EXCEEDED, 'admitted'], 'one patient slot remaining');
check($peer->query('SELECT id FROM whatsapp_provider_calls WHERE clinic_id = 7 AND patient_id = 42')->getNumRows() === 3,
    'exactly three durable admissions');
check($quota->admit(7, 42) === WhatsAppCallQuota::EXCEEDED, 'retry denied');
check($quota->admit(7, 43) === null && $quota->admit(8, 42) === null, 'patient and clinic isolation');
echo "Staff SQL lifecycle and rolling admission passed on private MariaDB.\n";
