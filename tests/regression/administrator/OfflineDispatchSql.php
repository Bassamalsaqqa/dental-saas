<?php
declare(strict_types=1);

use App\Services\AppointmentEffectiveSchedule;
use App\Services\ClinicWorkflowFormatter;
use App\Services\DispatchService;
use App\Services\NotificationDrivers\WhatsAppDriver;
use App\Services\WhatsAppStaffAssistant;
use App\Services\WhatsAppStaffStore;
use App\Services\WhatsAppWorkflowService;
use CodeIgniter\Test\CIUnitTestCase;

// Dedicated process only. Replace the client class before even constructing the dispatcher.
final class RecordingTransport
{
    public const PATIENT_TRANSPORT_ENABLED = true;
    public static function clinicSenderId(array $config): string { return $config['phone_number_id']; }

    public static array $calls = [];
    public static ?string $retryAt = null;

    public function sendTemplate(int $clinic, array $config, array $recipient, string $name, string $language, array $components): array
    {
        self::$calls[] = [$clinic, $recipient, $name, $language, $components];
        if (self::$retryAt !== null) {
            return ['attempt_status' => 'rate_limited', 'error_code' => '131056',
                'retryable' => true, 'next_retry_at' => self::$retryAt];
        }
        return ['attempt_status' => 'sent', 'provider_message_id' => 'offline-confirmation-' . count(self::$calls)];
    }

    public function sendText(...$args): never
    {
        self::$calls[] = ['unexpected text'];
        throw new LogicException('Template required');
    }
}

final class OfflineRegistry
{
    public function isGlobalTriggerEnabled(string $trigger): bool { return isset($this->getGlobalTriggerTemplates()[$trigger]); }

    public function getGlobalTriggerTemplates(): array
    {
        return ['appointment_confirmation' => [
            'name' => 'offline_confirmation', 'language' => 'ar',
            'body_param_keys' => ['appointment_date', 'appointment_time'],
        ], 'payment_reminder' => [
            'name' => 'offline_payment', 'language' => 'ar',
            'body_param_keys' => ['amount', 'due_date', 'invoice_number'],
        ]];
    }
}

final class OfflinePlatformSender
{
    public function webhookSenderId(): ?string { return null; }
    public function getSecret(string $key): ?string { return $key === 'wa_app_secret' ? 'offline-test-only' : null; }
}

final class OfflineChannel
{
    public static array $owners = [1];
    public static ?int $disabledClinic = null;
    public static ?int $unconfiguredClinic = null;
    public static ?int $unvalidatedClinic = null;
    private array $filters = [];

    public function withoutTenantScope(): self { return $this; }
    public function where(string $field, mixed $value): self
    {
        $this->filters[$field] = $value;
        return $this;
    }

    public function first(): array
    {
        $filters = $this->filters;
        $this->filters = [];
        if (!isset($filters['clinic_id']) || ($filters['channel_type'] ?? null) !== 'whatsapp') {
            throw new LogicException('Expected clinic-scoped WhatsApp lookup');
        }
        $clinic = $filters['clinic_id'];
        return [
            'enabled_by_superadmin' => (int) ($clinic !== self::$disabledClinic),
            'configured_by_clinic' => (int) ($clinic !== self::$unconfiguredClinic),
            'validated' => (int) ($clinic !== self::$unvalidatedClinic),
        ];
    }
    public function findAll(): array
    {
        if ($this->filters !== ['channel_type' => 'whatsapp']) {
            throw new LogicException('Expected webhook channel lookup');
        }
        $this->filters = [];
        return array_map(static fn(int $id) => ['clinic_id' => $id, 'config_encrypted' => 'offline'], self::$owners);
    }

    public function whatsAppOwner(string $sender, bool $platform): int
    {
        return $sender === 'offline-channel' && count(self::$owners) === 1 ? self::$owners[0] : 0;
    }

    public function decodeConfigRow(array $row): array { return $this->getConfig(); }
    public function getConfig(): array { return ['offline' => true, 'phone_number_id' => 'offline-channel']; }
}

final class OfflineDispatchSql extends CIUnitTestCase
{
    public static function installDoubles(): void
    {
        self::assertSame('1', getenv('OFFLINE_DISPATCH'));
        verifyProviderCopy();
        foreach ([
            App\Services\WhatsAppClient::class => RecordingTransport::class,
            App\Services\WhatsAppTemplateRegistryService::class => OfflineRegistry::class,
            App\Models\PlatformSecretModel::class => OfflinePlatformSender::class,
            App\Models\ClinicNotificationChannelModel::class => OfflineChannel::class,
        ] as $target => $fake) {
            self::assertFalse(class_exists($target, false));
            self::assertTrue(class_alias($fake, $target));
            self::assertSame($fake, (new ReflectionClass($target))->getName());
        }
    }

    private static function contend($db, $reader, string $provider, string $status, string $table, Closure $inspect): void
    {
        $id = static fn($conn) => (int) $conn->query('SELECT CONNECTION_ID() id')->getRow('id');
        $blocker = $id($db);
        $observer = $id($reader);
        self::assertNotSame($blocker, $observer);
        self::assertSame(1, $db->transDepth);
        $process = proc_open([PHP_BINARY, __DIR__ . '/receipt-waiter.php'],
            [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes, ROOTPATH);
        self::assertIsResource($process);
        try {
            fwrite($pipes[0], json_encode([$provider, $status]) . PHP_EOL);
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 8);
            $waiter = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $waiter);
            self::assertNotContains($waiter, [$observer, $blocker]);
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                // Return only the match flag. Never include the SQL payload in diagnostics.
                $waiting = $reader->query('SELECT r.trx_query LIKE ? AS matched
                    FROM information_schema.INNODB_LOCK_WAITS w
                    JOIN information_schema.INNODB_TRX r ON r.trx_id = w.requesting_trx_id
                    JOIN information_schema.INNODB_TRX b ON b.trx_id = w.blocking_trx_id
                    WHERE r.trx_mysql_thread_id = ? AND b.trx_mysql_thread_id = ?',
                    ["UPDATE `$table`%", $waiter, $blocker])->getRow('matched');
                if ($waiting !== null) {
                    break;
                }
                usleep(150000);
            } while (hrtime(true) < $deadline);
            self::assertSame(1, (int) $waiting);
            $inspect();
            self::assertTrue($db->transCommit());
            self::assertSame([$waiter, true, 0, true, 0], json_decode((string) fgets($pipes[1]), true));
            self::assertSame($observer, $id($reader));
            self::assertSame($blocker, $id($db));
        } finally {
            if ($db->transDepth) {
                $db->transRollback();
            }
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        self::assertSame(0, $exit);
    }

    private static function checkStaffRollback($db, $service, Closure $usage, int $used): void
    {
        // A returned ID can represent a blocked row. Neither a rejected handoff
        // nor an interruption may leave a charge or a dispatchable staff reply.
        $staff = (int) $db->table('clinic_users')->where(['clinic_id' => 1, 'status' => 'active'])->get(1)->getRow('user_id');
        self::assertGreaterThan(0, $staff);
        $store = new App\Services\WhatsAppStaffStore($db);
        $snapshot = static fn() => [$usage(1), $db->table('notifications')->countAllResults(), RecordingTransport::$calls];
        $before = $snapshot();
        foreach (['blocked', 'pending', 'interrupted'] as $scenario) {
            OfflineChannel::$disabledClinic = $scenario === 'blocked' ? 1 : null;
            $stop = new RuntimeException('Simulated interruption after enqueue');
            try {
                $store->atomic(static function () use ($store, $service, $db, $staff, $scenario, $usage, $used, $stop) {
                    $store->startHandoff();
                    $result = $service->enqueue(1, 'whatsapp', [['type' => 'user', 'id' => $staff]], ['text' => 'Offline help'], $staff);
                    self::assertCount(1, $result['notification_ids']);
                    $row = $db->table('notifications')->where([
                        'id' => $result['notification_ids'][0], 'clinic_id' => 1, 'recipient_type' => 'user',
                        'recipient_id' => $staff, 'channel_type' => 'whatsapp',
                    ])->get()->getRowArray();
                    self::assertSame($scenario === 'blocked' ? 'blocked' : 'pending', $row['status']);
                    self::assertSame($used + 1, (int) $usage(1)[0]['metric_value']);
                    if ($scenario === 'interrupted') throw $stop;
                    $store->undoHandoff();
                });
                self::assertNotSame('interrupted', $scenario);
            } catch (RuntimeException $error) {
                self::assertSame($stop, $error);
            } finally {
                OfflineChannel::$disabledClinic = null;
            }
            self::assertSame($before, $snapshot());
        }
    }

    /** Signed, in-process requests only. The canonical controller owns attribution, journal and replay. */
    private static function signedStaffEvent(array $input, WhatsAppStaffStore $store, Closure $receive,
        bool $tamper = false, bool $interrupted = false): array
    {
        $value = ['metadata' => ['phone_number_id' => 'offline-channel']] + $input;
        $body = json_encode(['entry' => [['changes' => [['field' => 'messages', 'value' => $value]]]]], JSON_THROW_ON_ERROR);
        $config = config('App');
        $request = new CodeIgniter\HTTP\IncomingRequest($config, new CodeIgniter\HTTP\SiteURI($config),
            $body, new CodeIgniter\HTTP\UserAgent());
        $request->setHeader('X-Hub-Signature-256',
            'sha256=' . hash_hmac('sha256', $body . ($tamper ? ' ' : ''), 'offline-test-only'));
        $webhook = new App\Controllers\Webhooks\WhatsAppWebhook($receive, $store);
        (new ReflectionProperty($webhook, 'request'))->setValue($webhook, $request);
        (new ReflectionProperty($webhook, 'response'))->setValue($webhook, new CodeIgniter\HTTP\Response($config));
        $response = $webhook->events();
        self::assertSame($tamper ? 403 : ($interrupted ? 503 : 200), $response->getStatusCode());
        $json = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        if ($interrupted) {
            self::assertSame(['error' => 'WEBHOOK_JOURNAL_UNAVAILABLE'], $json);
            return [];
        }
        if ($tamper) {
            self::assertSame(['error' => 'INVALID_SIGNATURE'], $json);
            return [];
        }
        self::assertSame(0, $json['summary']['errors']);
        return $json['summary'];
    }

    private static function checkStaffWorker($db, Closure $usage, Closure $limit): void
    {
        // Only these two connection-local fixtures. Never install a staged migration.
        $source = escapeshellarg(__DIR__ . '/../../standalone/WhatsAppStaffSchema.php');
        $ddl = json_decode(shell_exec(escapeshellarg(PHP_BINARY) . " $source --fixture"), true, 4, JSON_THROW_ON_ERROR);
        foreach (['whatsapp_staff_links', 'whatsapp_staff_commands'] as $index => $table) {
            self::assertStringStartsWith("CREATE TABLE $table (", $ddl[$index]);
            self::assertTrue($db->query(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $ddl[$index])));
        }
        $permissions = new App\Services\PermissionService($db);
        $roles = new App\Models\RoleModel($db);
        $permission = (int) $db->table('permissions')->where(['module' => 'appointments', 'action' => 'view'])->get()->getRow('id');
        self::assertGreaterThan(0, $permission);
        $number = '0000009876';
        $password = bin2hex(random_bytes(24));
        self::assertTrue($db->table('users')->insert([
            'email' => 'staff_fixture@example.test', 'username' => 'staff_fixture', 'first_name' => 'Staff',
            'last_name' => 'Fixture', 'phone' => '+' . $number, 'password' => password_hash($password, PASSWORD_DEFAULT),
            'ip_address' => '127.0.0.1', 'active' => 1, 'created_on' => time(),
        ]));
        $staff = (int) $db->insertID();
        self::assertTrue($db->table('roles')->insert(['clinic_id' => 1, 'name' => 'Staff fixture',
            'slug' => 'staff_fixture', 'is_active' => 1, 'is_system' => 0, 'created_by' => $staff]));
        $role = (int) $db->insertID();
        self::assertTrue($db->table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission, 'granted' => 1]));
        self::assertTrue($db->table('clinic_users')->insert(['clinic_id' => 1, 'user_id' => $staff, 'role_id' => $role, 'status' => 'active']));
        $membership = (int) $db->insertID();
        self::assertSame($role, $permissions->getTenantRoleId($staff, 1));
        $auth = new App\Libraries\IonAuth();
        $session = new App\Services\WhatsAppStaffSession($auth, session(), new App\Models\ClinicUserModel($db), $permissions);
        session()->set(['active_clinic_id' => 1, 'global_mode' => false,
            'active_clinic_membership_id' => $membership, 'active_clinic_role_id' => $role]);
        self::assertNull($session->confirm(1)());
        self::assertTrue($auth->login('staff_fixture@example.test', $password));
        self::assertSame($staff, (int) $auth->getUserId());
        self::assertNull($session->confirm(2)());

        $store = new WhatsAppStaffStore($db);
        $now = ClinicWorkflowFormatter::forClinic($db, 1)->instant('2026-12-18', '00:05');
        $clock = static function () use (&$now) { return $now; };
        $roster = [];
        $directory = new App\Services\WhatsAppStaffDirectory($db,
            static function ($digest) use (&$roster) { return $roster[$digest] ?? []; }, $clock);
        $key = random_bytes(32);
        $restart = static fn() => new WhatsAppStaffAssistant($store, $permissions, $roles, new App\Services\PlanGuard($db),
            $key, $session->confirm(1), $directory->lookup(...), $clock, 60, 300, 10, 5, 3);
        $worker = $restart();
        self::assertNull($worker->begin($number), 'An account phone is not consent');
        $digest = $worker->senderDigest($number);
        $roster[$digest][] = ['actor' => $staff, 'clinic' => 1, 'sender_digest' => $digest,
            'number' => $number, 'entitled' => true, 'enabled' => true, 'canReceive' => true];
        $roster[$digest][] = ['clinic' => 2, 'actor' => $staff + 1] + $roster[$digest][0];
        self::assertNull($worker->begin($number), 'Another approved owner vetoes enrollment across clinics');
        $roster[$digest][1]['actor'] = $staff;
        session()->set('active_clinic_id', 2);
        self::assertNull($worker->begin($number));
        session()->set('active_clinic_id', 1);

        $record = static function (string $body, string $expected = 'queued', ?string $from = null,
            ?string $id = null, bool $tamper = false, array $identifiers = [], array $contacts = [])
            use (&$worker, $store, $number): int {
            $message = ['id' => $id ?? 'fixture-' . bin2hex(random_bytes(8)), 'type' => 'text',
                'from' => $from ?? $number, 'text' => ['body' => $body]] + $identifiers;
            $accepted = [];
            $summary = self::signedStaffEvent(['messages' => [$message], 'contacts' => $contacts], $store,
                static function ($event, ...$args) use ($worker, &$accepted) {
                    $accepted[$event] = $worker->inbound($event, ...$args);
                }, $tamper);
            if ($tamper || $expected === 'duplicate') {
                self::assertSame([], $accepted);
                if (!$tamper) self::assertSame(1, $summary['duplicates']);
                return 0;
            }
            self::assertSame(1, $summary['journaled']);
            self::assertSame([$expected], array_values($accepted));
            return array_key_first($accepted);
        };
        $proof = $worker->begin($number);
        self::assertIsString($proof);
        $record($proof, tamper: true);
        $record($proof, 'silent', '0000009877');
        $record($proof, 'linked', id: 'offline-staff-proof');
        $record($proof, 'duplicate', id: 'offline-staff-proof');
        $record($proof, 'silent');
        $record('cash today', 'silent');
        $record('تحصيلات اليوم', 'silent');
        $record('open slots tomorrow', 'silent');
        $record('افتح جدول بكرا', 'silent');
        $roster[$digest][1]['actor'] = $staff + 1;
        $record('help', 'silent');
        $roster[$digest][1]['actor'] = $staff;
        // A command fails before a patient identifies their new number and withdraws.
        self::assertTrue($db->table('patients')->insert([
            'clinic_id' => 1, 'patient_id' => 'OfflineBatch', 'first_name' => 'Synthetic', 'last_name' => 'Batch',
            'gender' => 'other', 'status' => 'active', 'phone' => '+0000009860', 'created_by' => $staff,
        ]));
        $patient = (int) $db->insertID();
        self::assertTrue($db->table('patient_whatsapp')->insert([
            'clinic_id' => 1, 'patient_id' => $patient, 'wa_number' => '0000009860', 'bsuid' => 'batch-patient',
        ]));
        $batch = ['messages' => [
            ['id' => 'offline-worker-help', 'type' => 'text', 'from' => $number, 'text' => ['body' => 'help']],
            ['id' => 'offline-updated-number', 'type' => 'text', 'from' => '0000009861', 'user_id' => 'batch-patient', 'text' => ['body' => 'hello']],
            ['id' => 'offline-later-stop', 'from' => '0000009861', 'type' => 'text', 'text' => ['body' => 'STOP']],
        ]];
        $accepted = [];
        $receive = static function ($event, ...$args) use (&$worker, &$accepted) {
            $accepted[$event] = $worker->inbound($event, ...$args);
            if ($accepted[$event] === 'queued' && count($accepted) === 1) {
                throw new RuntimeException('Synthetic interruption after acceptance');
            }
        };
        self::signedStaffEvent($batch, $store, $receive, interrupted: true);
        self::assertSame(['queued', 'silent', 'opt_out'], array_values($accepted));
        $lost = array_key_first($accepted);
        self::assertSame(0, $db->transDepth);
        self::assertSame(0, $db->table('whatsapp_delivery_events')->where('id', $lost)->countAllResults());
        self::assertSame(0, $db->table('whatsapp_staff_commands')->where('event_id', $lost)->countAllResults());
        self::assertSame(1, $db->table('whatsapp_optouts')->where([
            'clinic_id' => 1, 'patient_id' => $patient, 'wa_number' => '0000009861',
        ])->countAllResults(), 'A later STOP stays patient-linked despite the interruption');
        $worker = $restart();
        self::signedStaffEvent($batch, $store, $receive, tamper: true);
        $retry = self::signedStaffEvent($batch, $store, $receive);
        self::assertSame([1, 2], [$retry['journaled'], $retry['duplicates']]);
        self::assertSame(['queued', 'silent', 'opt_out', 'queued'], array_values($accepted));
        $help = array_key_last($accepted);
        $record('hello', 'silent', '0000009862', identifiers: ['user_id' => 'batch-patient']);
        self::assertSame('0000009862', $db->table('patient_whatsapp')->where('patient_id', $patient)->get()->getRow('wa_number'));
        self::assertTrue((new App\Models\WhatsAppOptoutModel($db))->blocksRecipient(1, $patient, ['wa_number' => '0000009862']));
        $worker = $restart();
        self::assertNull($worker->workNext(2));
        self::assertSame(['event_id' => $help, 'status' => 'completed'], $worker->workNext(1));
        $record('help', 'duplicate', id: 'offline-worker-help');
        self::assertNull($worker->workNext(1));
        self::assertSame(1, $db->table('whatsapp_staff_commands')->countAllResults());
        self::assertSame(1, $db->table('whatsapp_delivery_events')->where('provider_event_id', 'offline-worker-help')
            ->where('processed_at IS NOT NULL')->countAllResults());
        foreach (['bsuid' => 'user_id', 'parent_bsuid' => 'parent_user_id'] as $field => $source) {
            $value = 'offline-' . $field;
            $ids = $field === 'bsuid' ? [$source => $value] : [];
            $contacts = $ids ? [] : [['wa_id' => '+' . $number, $source => $value]];
            $pending = $record('help', identifiers: $ids, contacts: $contacts);
            $record('STOP', 'opt_out', '0000009877', identifiers: [$source => $value]);
            self::assertSame(1, $db->table('whatsapp_optouts')->where([
                'clinic_id' => 1, 'wa_number' => '0000009877', $field => $value,
            ])->countAllResults());
            $record('help', 'silent', identifiers: $ids, contacts: $contacts);
            self::assertNull($restart()->claim($pending));
            $job = $db->table('whatsapp_staff_commands')->where('event_id', $pending)->get()->getRowArray();
            self::assertSame('cancelled', $job['status']);
            self::assertStringNotContainsString($value, serialize($job));
        }
        $menu = (int) $db->table('whatsapp_staff_commands')->where('event_id', $help)->get()->getRow('notification_id');
        $queued = [];
        $snapshot = static fn() => [(int) $usage(1)[0]['metric_value'], $db->table('notifications')->countAllResults(), RecordingTransport::$calls];
        $before = $snapshot();
        // Another connection uses the last slot after authorization established a read snapshot.
        $peer = Config\Database::connect('tests', false);
        $mode = (int) $db->query('SELECT @@session.innodb_snapshot_isolation AS flag')->getRow('flag');
        try {
            self::assertNotSame($db->query('SELECT CONNECTION_ID()')->getRowArray(), $peer->query('SELECT CONNECTION_ID()')->getRowArray());
            // Test both MariaDB's conflict rejection and InnoDB's current-row locking read.
            foreach ([1, 0] as $strict) {
                self::assertTrue($db->query("SET SESSION innodb_snapshot_isolation = $strict"));
                $limit($before[0] + 1);
                $event = $record('مواعيد اليوم');
                $token = $worker->claim($event);
                self::assertNotNull($token);
                try {
                    $status = $worker->process($event, $token, static function ($job, $reply) use ($peer, $store, $snapshot, $before) {
                        self::assertSame($before, $snapshot());
                        self::assertTrue($peer->table('plan_usage')->where([
                            'clinic_id' => 1, 'metric_key' => 'notifications_whatsapp', 'period_start' => date('Y-m-01'),
                        ])->increment('metric_value'));
                        self::assertSame(1, $peer->affectedRows());
                        self::assertSame($before, $snapshot(), 'worker retained its older consistent read');
                        return $store->queueReply($job, $reply);
                    });
                    self::assertSame(0, $strict);
                    self::assertSame('failed', $status);
                } catch (RuntimeException $error) {
                    self::assertSame(1, $strict);
                    self::assertSame(1020, $error->getCode(), $error->getMessage());
                    self::assertSame(0, $db->transDepth);
                    self::assertSame('0', (string) $db->query('SELECT @@session.in_transaction AS tx')->getRow('tx'));
                    $db->resetTransStatus();
                }
                ++$before[0];
                self::assertSame($before, $snapshot());
            }
        } finally {
            $db->query("SET SESSION innodb_snapshot_isolation = $mode");
            $peer->close();
            $limit(100);
        }

        foreach (['blocked', 'interrupted', 'expired', 'pending'] as $scenario) {
            $ambient = in_array($scenario, ['blocked', 'expired'], true) ? null : 2;
            if ($ambient === null) session()->remove('active_clinic_id');
            else session()->set('active_clinic_id', $ambient);
            $event = $record($scenario === 'pending' ? 'schedule today' : 'مواعيد اليوم', id: 'offline-' . $scenario);
            $token = $worker->claim($event);
            self::assertNotNull($token);
            OfflineChannel::$disabledClinic = $scenario === 'blocked' ? 1 : null;
            $stop = new RuntimeException('Interrupted after writing notification');
            try {
                $status = $worker->process($event, $token, static function ($job, $reply) use (
                    $scenario, $store, $stop, $snapshot, $before, &$now
                ) {
                    $receipt = $store->queueReply($job, $reply);
                    self::assertSame([$before[0]+1, $before[1]+1, $before[2]], $snapshot());
                    if ($scenario === 'interrupted') throw $stop;
                    if ($scenario === 'expired') $now = $now->modify('+10 seconds');
                    return $receipt;
                });
                self::assertSame(['blocked' => 'failed', 'expired' => 'stale', 'pending' => 'completed'][$scenario], $status);
            } catch (RuntimeException $error) {
                self::assertSame($stop, $error);
                self::assertSame('interrupted', $scenario);
            } finally {
                OfflineChannel::$disabledClinic = null;
            }
            self::assertSame($ambient, session('active_clinic_id'));
            $job = $db->table('whatsapp_staff_commands')->where('event_id', $event)->get()->getRowArray();
            if ($scenario !== 'pending') {
                self::assertSame($before, $snapshot());
                self::assertNull($job['notification_id']);
                self::assertSame($scenario === 'blocked' ? 'failed' : 'processing', $job['status']);
                if ($scenario !== 'interrupted') continue;
                $now = $now->modify('+10 seconds');
                $replacement = $worker->claim($event);
                self::assertNotNull($replacement);
                self::assertSame('stale', $worker->process($event, $token, $store->queueReply(...)));
                // Reverse the race. An ordinary sender saw space before the replacement claimed it.
                $limit($before[0] + 1);
                $ordinary = Config\Database::connect('tests', false);
                try {
                    self::assertTrue($ordinary->query('SET SESSION innodb_snapshot_isolation = 0'));
                    self::assertTrue($ordinary->transBegin());
                    $read = static fn() => (int) $ordinary->table('plan_usage')->where([
                        'clinic_id' => 1, 'metric_key' => 'notifications_whatsapp', 'period_start' => date('Y-m-01'),
                    ])->get()->getRow('metric_value');
                    self::assertSame($before[0], $read());
                    self::assertSame('completed', $worker->process($event, $replacement, $store->queueReply(...)));
                    self::assertSame($ambient, session('active_clinic_id'));
                    self::assertSame($before[0], $read());
                    session()->set('active_clinic_id', 1);
                    try {
                        (new App\Services\PlanGuard($ordinary))->assertQuota(1, 'notifications_whatsapp');
                        self::fail('A stale ordinary admission must not take a second slot');
                    } catch (RuntimeException $e) {
                        self::assertSame('WhatsApp usage charge unconfirmed.', $e->getMessage());
                    }
                    self::assertSame(0, $ordinary->affectedRows());
                } finally {
                    session()->set('active_clinic_id', $ambient);
                    $ordinary->transRollback();
                    $ordinary->close();
                    $limit(100);
                }
                self::assertSame($ambient, session('active_clinic_id'));
                $job = $db->table('whatsapp_staff_commands')->where('event_id', $event)->get()->getRowArray();
            }
            self::assertSame('completed', $job['status']);
            $row = $db->table('notifications')->where(['id' => $job['notification_id'], 'clinic_id' => 1,
                'recipient_type' => 'user', 'recipient_id' => $staff, 'status' => 'pending'])->get()->getRowArray();
            self::assertSame($event, json_decode($row['payload_json'], true)['staff_command_event']);
            self::assertNull($worker->open($event), 'An unrelated ambient clinic cannot open a shortcut');
            session()->set('active_clinic_id', 1);
            self::assertSame('/appointment?date=2026-12-18', $worker->open($event));
            $record('help', 'duplicate', id: 'offline-' . $scenario);
            $queued[$event] = $row;
            self::assertSame('stale', $worker->process($event, $token, $store->queueReply(...)));
            self::assertSame([$before[0]+1, $before[1]+1, $before[2]], $snapshot());
            $before = $snapshot();
        }
        session()->set('active_clinic_id', 1);
        self::checkStaffDelivery($db, $worker, $store, $queued, $menu, $record, $number, $staff, $role, $permission, $restart);
        self::assertNull($restart()->begin($number), 'Suppression survives a new worker');
    }

    private static function checkStaffDelivery($db, WhatsAppStaffAssistant $worker, WhatsAppStaffStore $store,
        array $queued, int $menu, Closure $record, string $number, int $staff, int $role, int $permission, Closure $restart): void
    {
        self::assertCount(2, $queued);
        $patientCalls = RecordingTransport::$calls;
        $ordinary = new WhatsAppDriver();
        $driver = new class($worker) extends WhatsAppDriver {
            public array $recordings = [];
            public function __construct(private WhatsAppStaffAssistant $worker) {}
            public function send(array $notification, int $clinicId, array $context = []): array
            {
                $id = (int) $notification['id'];
                $event = json_decode($notification['payload_json'], true)['staff_command_event'] ?? null;
                if (($context['config']['offline'] ?? false) === true && is_int($event)
                    && $this->worker->recordReply($clinicId, $id, $event, 'offline-staff', function ($reply) use ($id) {
                        $this->recordings[] = [$id, $reply];
                        return true;
                    })) {
                    return ['notification_status' => 'sent', 'attempt_status' => 'sent',
                        'provider_message_id' => 'offline-reply-' . $id];
                }
                return ['notification_status' => 'blocked', 'attempt_status' => 'failed_permanent',
                    'failure_reason' => 'STAFF_REPLY_REFUSED'];
            }
        };
        $dispatcher = new class($driver) extends DispatchService {
            public function __construct(WhatsAppDriver $driver)
            {
                parent::__construct();
                $this->whatsAppDriver = $driver;
            }
        };
        $dispatch = static function (int $id, bool $allowed) use ($db, $dispatcher, $driver, $store) {
            $before = count($driver->recordings);
            $run = static fn() => $dispatcher->dispatchWhatsAppNotification(1, $id, 'offline-staff');
            $summary = $run();
            $sent = hrtime(true);
            self::assertSame(1, $summary['attempts_created']);
            self::assertSame(1, $summary[$allowed ? 'sent' : 'blocked']);
            if ($allowed) {
                $receipt = ['statuses' => [['id' => 'offline-reply-' . $id, 'status' => 'delivered']]];
                $never = static fn() => throw new LogicException('Receipt routed as a command');
                self::assertSame(1, self::signedStaffEvent($receipt, $store, $never)['status_updates']);
                $delivered = hrtime(true);
                self::assertSame(1, self::signedStaffEvent($receipt, $store, $never)['duplicates']);
            }
            self::assertSame(0, $run()['processed'], 'Repeated dispatch is inert');
            self::assertCount($before + (int) $allowed, $driver->recordings);
            $row = $db->table('notifications')->where(['id' => $id, 'clinic_id' => 1])->get()->getRowArray();
            self::assertSame($allowed ? 'delivered' : 'blocked', $row['status']);
            $attempts = $db->table('notification_attempts')->where(['notification_id' => $id, 'clinic_id' => 1])
                ->get()->getResultArray();
            self::assertCount(1, $attempts);
            self::assertSame($allowed ? 'delivered' : 'failed_permanent', $attempts[0]['status']);
            self::assertSame($allowed ? 'offline-reply-' . $id : null, $attempts[0]['provider_message_id']);
            return $allowed ? [$sent, $delivered] : null;
        };
        // These appointments arrive after enqueue. Only the effective clinic day at delivery counts.
        $patient = (int) $db->table('patients')->where(['clinic_id'=>1, 'patient_id'=>'OfflineQA'])->get()->getRow('id');
        self::assertGreaterThan(0, $patient);
        foreach (['scheduled', 'cancelled', 'no_show', 'completed', 'moved', 'removed', 'tomorrow'] as $index => $slot) {
            $schedule = ['appointment_date'=>$slot === 'tomorrow' ? '2026-12-19' : '2026-12-18',
                'appointment_time'=>(10 + $index) . ':05:00', 'duration'=>30];
            self::assertTrue($db->table('appointments')->insert([
                'clinic_id'=>1, 'patient_id'=>$patient, 'appointment_id'=>'Staff-' . $slot,
                'status'=>in_array($slot, ['cancelled', 'no_show', 'completed'], true) ? $slot : 'scheduled',
                'appointment_type'=>'consultation',
                'deleted_at'=>$slot === 'removed' ? '2026-12-18 10:00:00' : null,
            ] + $schedule));
            if ($slot === 'moved') {
                $id = (int) $db->insertID();
                $formatter = ClinicWorkflowFormatter::forClinic($db, 1);
                $start = $formatter->instant('2026-12-19', $schedule['appointment_time'])->getTimestamp();
                $key = bin2hex(random_bytes(16));
                self::assertTrue($db->table(AppointmentEffectiveSchedule::TABLE)->insert([
                    'clinic_id'=>1, 'appointment_id'=>$id, 'actor_user_id'=>$staff, 'revision'=>1, 'previous_revision'=>0,
                    'request_key'=>$key, 'request_fingerprint'=>hash('sha256', $key), 'reason'=>'Synthetic day change',
                    'recorded_at'=>'2026-12-17 12:00:00', 'prior_schedule'=>json_encode($schedule, JSON_THROW_ON_ERROR),
                    'appointment_date'=>'2026-12-19', 'timezone'=>$formatter->timezone->getName(),
                    'start_utc'=>gmdate('Y-m-d H:i:s', $start), 'end_utc'=>gmdate('Y-m-d H:i:s', $start + 1800),
                ] + $schedule));
            }
        }
        $headlines = [
            'All bookings today (2026-12-18) · 4 including completed visits, cancellations and no-shows.',
            'عدد مواعيد اليوم (2026-12-18) بكل الحالات هو 4. بنحسب كمان المواعيد اللي خلصت والملغيّة وحالات عدم الحضور.',
        ];
        foreach ($queued as $event => $row) {
            $result = $ordinary->send($row, 1, ['config' => ['offline' => true]]);
            self::assertSame('USER_WHATSAPP_NOT_CONFIGURED', $result['failure_reason']);
            $dispatch((int) $row['id'], true);
            [$id, $reply] = end($driver->recordings);
            self::assertSame((int) $row['id'], $id);
            self::assertSame([1, $staff, $event], [$reply['clinic_id'], $reply['user_id'], $reply['open_event']]);
            self::assertSame($worker->senderDigest($number), $reply['sender_digest']);
            $headline = $headlines[(int) ($event === array_key_first($queued))];
            self::assertSame($headline . "\n" . json_decode($row['payload_json'], true)['text'], $reply['text']);
            self::assertSame('/appointment?date=2026-12-18', $worker->open($reply['open_event']));
        }
        self::assertStringContainsString('مواعيد اليوم', $driver->recordings[0][1]['text']);
        self::assertStringContainsString('today’s schedule', $driver->recordings[1][1]['text']);

        $prepare = static function (string $text = 'schedule today') use ($record, $store, $worker, $db): int {
            $event = $record($text);
            self::assertSame('completed', $worker->process($event, $worker->claim($event), $store->queueReply(...)));
            return (int) $db->table('whatsapp_staff_commands')->where('event_id', $event)->get()->getRow('notification_id');
        };
        $dispatch($menu, true);
        self::assertSame("Send one of these requests\nSchedule today", $driver->recordings[2][1]['text']);
        self::assertNull($driver->recordings[2][1]['open_event']);
        $grant = static fn(int $value) => $db->table('role_permissions')
            ->where(['role_id' => $role, 'permission_id' => $permission])->update(['granted' => $value]);
        $pending = $prepare();
        self::assertTrue($grant(0));
        $record('schedule today', 'silent');
        $dispatch($pending, false);
        self::assertTrue($grant(1));

        self::checkDailyInflow($db, $driver, $worker, $record, $prepare, $dispatch, $role, $staff, $restart);
        // Claim the measured command directly. Earlier fault scenarios have their own retry queue.
        $samples = [];
        self::assertCount(15, $driver->recordings);
        for ($i = 0; $i < 30; $i++) {
            $start = hrtime(true);
            $event = $record($i % 2 ? 'جدول اليوم' : 'schedule today');
            $accepted = hrtime(true);
            self::assertSame('completed', $worker->process($event, $worker->claim($event), $store->queueReply(...)));
            $queuedAt = hrtime(true);
            $id = (int) $db->table('whatsapp_staff_commands')->where('event_id', $event)->get()->getRow('notification_id');
            [$sent, $delivered] = $dispatch($id, true);
            [, $reply] = end($driver->recordings);
            self::assertSame($event, $reply['open_event']);
            self::assertStringStartsWith($headlines[$i % 2], $reply['text']);
            $samples['ack'][] = $accepted - $start;
            $samples['worker'][] = $queuedAt - $accepted;
            $samples['dispatch'][] = $sent - $queuedAt;
            $samples['receipt'][] = $delivered - $sent;
            $samples['total'][] = $delivered - $start;
        }
        foreach ($samples as $phase => $times) {
            sort($times);
            fwrite(STDERR, sprintf("Synthetic staff %s (30) p50 %.2f ms, p95 %.2f ms\n", $phase, $times[14] / 1e6, $times[28] / 1e6));
        }
        $pending = $prepare();
        self::assertTrue($worker->disconnect($number));
        $record($worker->begin($number), 'linked');
        $dispatch($pending, false);
        self::assertNull($worker->open(array_key_first($queued)));
        $pending = $prepare();
        self::assertTrue($worker->revoke(1, $number, $staff));
        $dispatch($pending, false);
        $record('help', 'silent');
        $record($worker->begin($number), 'linked');

        $pending = $prepare();
        self::assertTrue($db->table('patients')->insert([
            'clinic_id' => 1, 'patient_id' => 'OfflineStaff', 'first_name' => 'Synthetic', 'last_name' => 'Overlap',
            'gender' => 'other', 'status' => 'active', 'phone' => '+' . $number, 'created_by' => $staff,
        ]));
        $patient = (int) $db->insertID();
        $record('help', 'silent');
        $dispatch($pending, false);
        self::assertTrue($db->table('patient_whatsapp')->insert([
            'clinic_id' => 1, 'patient_id' => $patient, 'wa_number' => '+' . $number,
        ]));
        $record('مساعدة', 'silent');
        $record('توقف', 'opt_out', id: 'offline-staff-stop');
        $record('توقف', 'duplicate', id: 'offline-staff-stop');
        self::assertSame(1, $db->table('whatsapp_optouts')->where([
            'clinic_id' => 1, 'patient_id' => $patient, 'wa_number' => $number,
        ])->countAllResults());
        $link = $store->atomic(fn() => $store->link(1, $worker->senderDigest($number)));
        self::assertSame('suppressed', $link['state']);
        self::assertNull($link['user_id']);
        self::assertCount(45, $driver->recordings);
        self::assertSame($patientCalls, RecordingTransport::$calls);
    }

    private static function checkDailyInflow($db, $driver, $worker, $record, $prepare, $dispatch, int $role, int $staff, Closure $restart): void
    {
        $plan = (new App\Models\ClinicSubscriptionModel($db))->withoutTenantScope()->getCurrentSubscription(1)['plan_id'];
        $features = json_decode($db->table('plans')->where('id', $plan)->get()->getRow('features_json'), true);
        $access = static fn($allow) => $db->table('plans')->where('id', $plan)->update([
            'features_json'=>json_encode(['finance_reports'=>['enabled'=>$allow]] + $features),
        ]);
        $permission = (int) $db->table('permissions')->where(['module'=>'finance', 'action'=>'reports'])->get()->getRow('id');
        if (!$permission) {
            self::assertTrue($db->table('permissions')->insert(['module'=>'finance', 'action'=>'reports', 'name'=>'Staff report fixture']));
            $permission = (int) $db->insertID();
        }
        self::assertTrue($access(true));
        self::assertTrue((new App\Services\PlanGuard($db))->canAccessFinanceReports(1, true), 'Explicit report entitlement');
        $record('cash today', 'silent');
        $record('received today', 'silent');
        $grant = ['role_id'=>$role, 'permission_id'=>$permission];
        self::assertTrue($db->table('role_permissions')->insert($grant + ['granted'=>1]));
        foreach (['Patient collections this week', 'Just cash', 'Compare with last week'] as $index => $phrase) {
            $dispatch($prepare($phrase), true);
            [, $reply] = end($driver->recordings);
            self::assertNull($reply['open_event']);
            $handle = $reply['continuation'];
            $query = $restart()->resume($handle);
            self::assertSame('report', $query['intent']);
            self::assertTrue($query['week']);
            self::assertSame($index > 0, $query['cash']);
            self::assertSame($index === 2, $query['compare']);
            self::assertNull($restart()->resume($handle));
        }
        $pending = $prepare('cash today');
        self::assertTrue($access('false'));
        $record('كاش اليوم', 'silent');
        $record('تحصيلات اليوم', 'silent');
        $dispatch($pending, false);
        self::assertTrue($access(true));
        $pending = $prepare('received today');
        self::assertTrue($db->table('role_permissions')->where($grant)->update(['granted'=>0]));
        $dispatch($pending, false);
        self::assertTrue($db->table('role_permissions')->where($grant)->update(['granted'=>1]));

        $unit = ['clinic_id'=>1, 'setting_key'=>'currency'];
        $setting = ['setting_type'=>'string', 'setting_value'=>'ILS', 'updated_at'=>'2026-12-01 00:00:00'];
        $settings = $db->table('settings');
        self::assertTrue($settings->where($unit)->countAllResults() ? $settings->where($unit)->update($setting) : $settings->insert($unit + $setting));
        $read = new App\Services\FinanceCashReadService($db);
        self::assertNull($read->dailyInflow(1, '', true));
        self::assertNull($read->dailyInflow(1, '2026-02-30'));
        $pending = $prepare('Received today');
        $document = static function (string $ref, string $type, int $amount, array $fields = []) use ($db): int {
            self::assertTrue($db->table('finances')->insert($fields + [
                'clinic_id'=>1, 'transaction_id'=>'Staff-' . $ref, 'transaction_type'=>$type,
                'amount'=>$amount, 'total_amount'=>$amount, 'currency'=>'ILS', 'payment_method'=>'cash',
                'payment_status'=>'paid', 'transaction_date'=>'2026-12-18', 'created_at'=>'2026-12-18 09:00:00',
            ]));
            return (int) $db->insertID();
        };
        $receipt = static function (int $parent, string $type, string $method, float $amount, array $fields = []) use ($db): void {
            self::assertTrue($db->table('finance_payments')->insert($fields + [
                'clinic_id'=>1, 'finance_id'=>$parent, 'amount'=>$amount, 'type'=>$type, 'currency'=>'ILS',
                'payment_method'=>$method, 'payment_date'=>'2026-12-18', 'created_at'=>'2026-12-18 09:00:00',
            ]));
        };
        $document('cash', 'payment', 100, ['transaction_date'=>'2026-12-17', 'paid_date'=>'2026-12-18']);
        $document('prior', 'payment', 70, ['paid_date'=>'2026-12-17']);
        $document('refund', 'refund', 10);
        $foreign = (int) $db->table('clinics')->where('slug', 'offline-foreign')->get()->getRow('id');
        self::assertGreaterThan(1, $foreign);
        $document('foreign', 'payment', 900, ['clinic_id'=>$foreign]);
        $invoice = $document('invoice', 'invoice', 250);
        $receipt($invoice, 'payment', 'card', 200, ['liquidity_account'=>'bank']);
        $receipt($invoice, 'payment', 'cash', 50, ['payment_date'=>'2026-12-19']);
        $receipt($invoice, 'refund', 'cash', 20);
        $receipt($invoice, 'void', 'card', 25);
        // The older donor's enum would silently coerce an adjustment into an empty type.
        $type = $db->query("SHOW COLUMNS FROM finance_payments LIKE 'type'")->getRow('Type');
        $supportsAdjustment = !str_starts_with($type, 'enum(') || str_contains($type, "'adjustment'");
        if ($supportsAdjustment) {
            $receipt($invoice, 'adjustment', 'cash', 5);
        }
        $receipt($invoice, 'payment', 'card', 1, ['payment_date'=>'2026-12-16', 'liquidity_account'=>'safe_cash']);
        $receipt($invoice, 'payment', 'cash', 2, ['payment_date'=>'2026-12-15', 'currency'=>null]);
        self::assertNull($read->dailyInflow(1, '2026-12-16', true), 'Conflicting custody and payment method');
        self::assertNull($read->dailyInflow(1, '2026-12-15', true), 'Unknown receipt unit');
        $expense = $document('expense', 'expense', 30);
        $receipt($expense, 'payment', 'cash', 30);
        // A missing received currency prevents a cash count. The booking setting still proves the report unit.
        self::assertSame(['amount'=>2.0, 'currency'=>'ILS'], $read->dailyInflow(1, '2026-12-15'));
        self::assertSame(0, $read->receiptOverview(1, '2026-12-15', '2026-12-18')['excluded_period']);
        // This legacy receipt predates the known setting and has no booking audit.
        $receipt($invoice, 'payment', 'card', 3, ['payment_date'=>'2026-11-30', 'created_at'=>'2026-11-30 09:00:00']);
        $overview = $read->receiptOverview(1, '2026-11-30', '2026-12-18');
        self::assertSame(1, $overview['excluded_period']);
        self::assertSame(0, $read->receiptOverview(1, '2026-12-18', '2026-12-18')['excluded_period']);
        $ledger = $read->ledger(1, '2026-12-18', '2026-12-18');
        $writeOff = array_values(array_filter($ledger['rows'], static fn ($event) =>
            $event['finance_id'] === $invoice && $event['event_type'] === 'adjustment'));
        self::assertCount($supportsAdjustment ? 1 : 0, $writeOff);
        if ($supportsAdjustment) {
            self::assertNull($writeOff[0]['payment_method']);
            self::assertNull($writeOff[0]['liquidity_account']);
        }
        $today = $read->dailyReceipts(1, '2026-12-18');
        self::assertSame(['currency'=>'ILS', 'total'=>300.0, 'cash'=>100.0, 'methods'=>['card'=>200.0], 'count'=>2], $today);
        self::assertSame($today['total'], $read->dailyInflow(1, '2026-12-18')['amount']);
        self::assertSame($today['cash'], $read->dailyInflow(1, '2026-12-18', true)['amount']);
        $verify = static function (int $id, string $headline, string $amount) use ($db, $worker, $dispatch, $driver): void {
            $job = $db->table('whatsapp_staff_commands')->where('notification_id', $id)->get()->getRowArray();
            self::assertSame(['cash', '2026-12-18'], [$job['intent'], $job['target_date']]);
            $queued = $db->table('notifications')->where('id', $id)->get()->getRow('payload_json');
            self::assertStringNotContainsString($amount, $queued);
            $dispatch($id, true);
            [, $reply] = end($driver->recordings);
            self::assertStringStartsWith("$headline (2026-12-18) · $amount ILS.", $reply['text']);
            self::assertSame('/finance/reports?start_date=2026-12-18&end_date=2026-12-18', $worker->open($reply['open_event']));
        };
        $verify($pending, 'Received today across all payment methods', '300.00');
        $verify($prepare('Cash received today'), 'Cash received today', '100.00');
        $verify($prepare('تحصيلات اليوم'), 'تحصيلات اليوم بكل طرق الدفع', '300.00');
        $verify($prepare('قديش استلمنا نقدي؟'), 'استلمنا نقدي اليوم', '100.00');

        // Expense reversals are incoming in the report. Use each receipt's actual method.
        $receipt($expense, 'refund', 'cash', 4.25, ['liquidity_account'=>'safe_cash']);
        $receipt($expense, 'void', 'card', 5, ['liquidity_account'=>'bank']);
        $verify($prepare('قديش دخلنا كاش اليوم'), 'استلمنا نقدي اليوم', '104.25');
        $verify($prepare('total received today'), 'Received today across all payment methods', '309.25');
        $unconfirmed = static function (int $id, string $label) use ($dispatch, $driver, $worker): int {
            $dispatch($id, true);
            [, $reply] = end($driver->recordings);
            self::assertStringContainsString($label, $reply['text']);
            self::assertDoesNotMatchRegularExpression('/[0-9]/', $reply['text']);
            self::assertSame('/finance/reports?start_date=2026-12-18&end_date=2026-12-18', $worker->open($reply['open_event']));
            return $reply['open_event'];
        };
        // Recheck the unit between acceptance and recording while all other evidence is still valid.
        $pending = $prepare('cash today');
        $known = ['amount'=>104.25, 'currency'=>'ILS'];
        self::assertSame($known, $read->dailyInflow(1, '2026-12-18', true));
        // The reports, day answer and exported rows share the same verified clinic setting.
        foreach (['not-a-currency', null] as $badCurrency) {
            if ($badCurrency !== null) {
                self::assertTrue($settings->where($unit)->update(['setting_value'=>$badCurrency]));
            } else {
                self::assertTrue($settings->where($unit)->update(['setting_key'=>'test_missing_unit']));
            }
            $missing = $read->receiptOverview(1, '2026-12-18', '2026-12-18');
            self::assertSame('UNKNOWN', $missing['currency']);
            self::assertNull($missing['amount']);
            self::assertNull($read->dailyReceipts(1, '2026-12-18'));
            self::assertNull($read->comparisonInflow(1, '2026-12-18', '2026-12-18'));
            self::assertSame(0, $read->receiptKeys(1, '2026-12-18', '2026-12-18')->countAllResults());
            if ($badCurrency === null) {
                self::assertTrue($settings->where(['clinic_id'=>1, 'setting_key'=>'test_missing_unit'])->update(['setting_key'=>'currency']));
            }
        }
        $missingAtReview = new App\Services\FinanceCashReadService($db, 1);
        self::assertSame('UNKNOWN', $missingAtReview->receiptOverview(1, '2026-12-18', '2026-12-18')['currency']);
        self::assertTrue($settings->where($unit)->update($setting));
        self::assertSame(0, $missingAtReview->receiptKeys(1, '2026-12-18', '2026-12-18')->countAllResults());
        self::assertNull($missingAtReview->comparisonInflow(1, '2026-12-18', '2026-12-18'));
        $report = new App\Services\FinanceCashReadService($db, 1);
        self::assertSame('ILS', $report->receiptOverview(1, '2026-12-18', '2026-12-18')['currency']);
        self::assertTrue($settings->where($unit)->update(['setting_value'=>'USD', 'updated_at'=>'2026-12-19 00:00:00']));
        self::assertSame('USD', $read->receiptOverview(1, '2026-12-18', '2026-12-18')['currency']);
        self::assertSame('ILS', $report->ledger(1, '2026-12-18', '2026-12-18')['reporting_currency']);
        self::assertSame('ILS', $report->receiptOverview(1, '2026-12-18', '2026-12-18')['currency']);
        $event = $unconfirmed($pending, 'cash receipts are unconfirmed');
        self::assertTrue($settings->where($unit)->update($setting));
        self::assertSame($known, $read->dailyInflow(1, '2026-12-18', true));
        // A base-currency conversion cannot establish a physical cash amount in that unit.
        $receipt($invoice, 'payment', 'cash', 40, ['currency'=>'USD', 'exchange_rate'=>4, 'amount_original'=>10]);
        self::assertSame(['amount'=>349.25, 'currency'=>'ILS'], $read->dailyInflow(1, '2026-12-18'));
        $unconfirmed($prepare('كاش اليوم'), 'ما قدرنا نتأكّد قديش استلمنا نقدي');
        $mixed = $document('mixed', 'payment', 50, ['currency'=>'USD']);
        self::assertTrue($db->table('activity_logs')->insert(['clinic_id'=>1, 'user_id'=>$staff, 'entity_type'=>'finance',
            'entity_id'=>$mixed, 'action'=>'create', 'created_at'=>'2026-12-18 09:00:00', 'metadata'=>'{"booked_currency":"USD"}']));
        $unconfirmed($prepare('received today'), 'amount is unconfirmed');
        self::assertTrue($access(false));
        self::assertNull($worker->open($event));
    }

    public function testRevisionAndLateOptout(): void
    {
        self::installDoubles();
        $db = Config\Database::connect();
        $server = $db->query('SELECT VERSION() AS version, @@port AS port')->getRowArray();
        fwrite(STDERR, sprintf("Verified disposable server %s on loopback port %d\n", $server['version'], $server['port']));
        session()->set(['active_clinic_id' => 1, 'is_background_job' => true]);
        self::assertTrue((new AppointmentEffectiveSchedule($db))->ready());
        self::assertSame(0, $db->table('notifications')->where('clinic_id', 1)->where('channel_type', 'whatsapp')
            ->whereIn('status', ['pending', 'processing'])->countAllResults());
        self::assertSame(1, $db->table('clinics')->where('id', 1)->countAllResults());
        $actor = (int) $db->table('users')->orderBy('id')->get(1)->getRow('id');
        self::assertGreaterThan(0, $actor);
        self::assertTrue($db->table('patients')->insert([
            'clinic_id' => 1, 'patient_id' => 'OfflineQA', 'first_name' => 'Synthetic', 'last_name' => 'Fixture',
            'gender' => 'other', 'status' => 'active', 'created_by' => $actor,
        ]));
        $patient = (int) $db->insertID();
        $appointment = [
            'clinic_id' => 1, 'patient_id' => $patient, 'appointment_id' => 'OfflineQA',
            'status' => 'scheduled', 'appointment_type' => 'consultation',
            'appointment_date' => gmdate('Y-m-d', strtotime('+30 days')),
            'appointment_time' => '13:05:00', 'duration' => 30,
        ];
        self::assertTrue($db->table('appointments')->insert($appointment));
        $id = (int) $db->insertID();
        $identity = ['clinic_id' => 1, 'patient_id' => $patient, 'bsuid' => 'offline_subject'];
        self::assertTrue($db->table('patient_whatsapp')->insert($identity));
        $formatter = ClinicWorkflowFormatter::forClinic($db, 1);
        $start = $formatter->instant($appointment['appointment_date'], $appointment['appointment_time']);
        $plans = [];
        $features = static fn(bool $enabled) => json_encode(['notifications' => ['whatsapp' => ['enabled' => $enabled]]], JSON_THROW_ON_ERROR);
        $bindPlan = static function (int $clinic) use ($db, &$plans, $features): void {
            self::assertTrue($db->table('plans')->insert([
                'name' => 'Offline ' . $clinic, 'status' => 'active', 'features_json' => $features(true),
                'limits_json' => '{"notifications_whatsapp":100}',
            ]));
            $plans[$clinic] = (int) $db->insertID();
            self::assertTrue($db->table('clinic_subscriptions')->insert([
                'clinic_id' => $clinic, 'plan_id' => $plans[$clinic], 'status' => 'active',
                'start_at' => gmdate('Y-m-d H:i:s', time() - 86400), 'end_at' => null,
            ]));
        };
        $bindPlan(1);
        $workflow = new WhatsAppWorkflowService();
        $dispatcher = new DispatchService();
        $audit = static fn() => array_map(static fn($table) => $db->table($table)->countAllResults(),
            ['activity_logs', 'job_audits', 'whatsapp_delivery_events']);
        $before = $audit();
        $calls = [];
        $queue = static function (int $revision) use ($workflow, $actor, $id, $db, $appointment, $patient): array {
            $result = $workflow->queueAppointmentConfirmation(1, $id, $actor);
            self::assertSame(1, $result['result']['pending'] ?? $result['reason'] ?? null);
            $row = $db->table('notifications')->where('id', $result['result']['notification_ids'][0])->get()->getRowArray();
            self::assertSame(1, (int) $row['clinic_id']);
            self::assertSame('patient', $row['recipient_type']);
            self::assertSame($patient, (int) $row['recipient_id']);
            $payload = json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
            $key = "appointment_confirmation:$id:{$appointment['appointment_date']}:13:05:00";
            self::assertSame($key . ($revision ? ":r$revision" : ''), $payload['workflow_key']);
            return $row;
        };
        // A duration-only change leaves the date and time in the workflow key untouched.
        $amend = static function (int $revision) use ($db, $id, $actor, &$appointment, $formatter, $start): void {
            $prior = array_intersect_key($appointment, array_flip(AppointmentEffectiveSchedule::FIELDS));
            $key = bin2hex(random_bytes(16));
            self::assertTrue($db->table(AppointmentEffectiveSchedule::TABLE)->insert([
                'clinic_id' => 1, 'appointment_id' => $id, 'actor_user_id' => $actor,
                'revision' => $revision, 'previous_revision' => $revision - 1,
                'reason' => 'Synthetic duration adjustment', 'duration' => 30 + $revision,
                'request_key' => $key, 'request_fingerprint' => hash('sha256', $key),
                'recorded_at' => gmdate('Y-m-d H:i:s'), 'prior_schedule' => json_encode($prior, JSON_THROW_ON_ERROR),
                'timezone' => $formatter->timezone->getName(), 'start_utc' => gmdate('Y-m-d H:i:s', $start->getTimestamp()),
                'end_utc' => gmdate('Y-m-d H:i:s', $start->getTimestamp() + (30 + $revision) * 60),
            ] + $prior));
            $appointment['duration'] = 30 + $revision;
        };

        $dispatch = static function (array $note, string $status, ?string $reason, ?array $destination = null, bool $expectAttempt = true, ?string $advanced = null) use (
            $dispatcher, $db, $actor, &$calls, $audit, $before
        ): void {
            $claimed = $status !== 'rejected';
            self::assertSame($calls, RecordingTransport::$calls);
            $summary = $dispatcher->dispatchPendingForClinic(1, 'whatsapp', 10, 'offline');
            $stored = $db->table('notifications')->where('id', $note['id'])->get()->getRowArray();
            $attempts = $db->table('notification_attempts')->where('notification_id', $note['id'])->get()->getResultArray();
            if (!$expectAttempt) {
                self::assertSame(['processed' => 1, 'sent' => 0, 'failed' => (int) ($status === 'failed'),
                    'blocked' => (int) ($status === 'blocked')], $summary['channels']['whatsapp']);
                self::assertSame([0, 0, 0, $status], [
                    count(RecordingTransport::$calls) - count($calls), count($attempts),
                    $summary['sent'], $stored['status'],
                ], 'Transport calls, persisted attempts, sent count and local status');
            }
            self::assertSame($advanced ?? $status, $stored['status'], $stored['failure_reason'] ?? '');
            self::assertSame($reason, $stored['failure_reason']);
            self::assertNull($stored['locked_at']);
            self::assertNull($stored['locked_by']);
            self::assertSame((int) $note['recipient_id'], (int) $stored['recipient_id']);
            self::assertSame($note['payload_json'], $stored['payload_json']);
            self::assertSame($actor, (int) $stored['initiated_by_user_id']);
            self::assertNull($stored['job_audit_id']);
            self::assertSame(1, $summary['processed']);
            self::assertSame((int) $claimed, $summary['claimed']);
            self::assertSame((int) ($status === 'failed'), $summary['failed']);
            self::assertSame(1, $summary[$claimed ? $status : 'skipped_claim']);
            self::assertSame((int) ($claimed && $expectAttempt), $summary['attempts_created']);
            self::assertCount($summary['attempts_created'], $attempts);
            if ($claimed && $expectAttempt) {
                $attempt = $attempts[0];
                self::assertSame(1, (int) $attempt['clinic_id']);
                self::assertSame('whatsapp', $attempt['channel_type']);
                self::assertSame($status === 'sent' ? ($advanced ?? 'sent') : 'failed_permanent', $attempt['status']);
                self::assertSame($reason, $attempt['error_code']);
                self::assertNull($attempt['next_retry_at']);
                self::assertSame($status === 'sent' ? 'offline-confirmation-' . count(RecordingTransport::$calls) : null, $attempt['provider_message_id']);
            }
            if ($status === 'sent') {
                $payload = json_decode($note['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                $calls[] = [1, ['ok' => true] + $destination,
                    $payload['workflow_trigger'] === 'payment_reminder' ? 'offline_payment' : 'offline_confirmation', 'ar', $payload['template_components']];
            }
            self::assertSame($calls, RecordingTransport::$calls);
            self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
            self::assertSame($calls, RecordingTransport::$calls);
            self::assertSame($stored, $db->table('notifications')->where('id', $note['id'])->get()->getRowArray());
            self::assertSame($attempts, $db->table('notification_attempts')->where('notification_id', $note['id'])->get()->getResultArray());
            self::assertSame($before, $audit());
        };

        $original = $queue(0);
        $amend(1);
        $dispatch($original, 'rejected', 'WORKFLOW_STALE_OR_INVALID');
        $dispatch($queue(1), 'sent', null, ['wa_number' => null, 'bsuid' => 'offline_subject', 'parent_bsuid' => null]);

        self::assertTrue($db->table('clinics')->insert([
            'name' => 'Offline foreign', 'slug' => 'offline-foreign', 'uuid' => bin2hex(random_bytes(16)), 'status' => 'active',
        ]));
        $foreign = (int) $db->insertID();
        self::assertGreaterThan(1, $foreign);
        $bindPlan($foreign);
        self::assertTrue($db->table('patients')->insert([
            'clinic_id' => 1, 'patient_id' => 'OfflineOther', 'first_name' => 'Other', 'last_name' => 'Fixture',
            'gender' => 'other', 'status' => 'active', 'created_by' => $actor,
        ]));
        $other = (int) $db->insertID();
        self::assertNotSame($patient, $other);
        self::assertTrue($db->table('patient_whatsapp')->insert([
            'clinic_id' => 1, 'patient_id' => $other, 'bsuid' => 'offline_other',
        ]));
        $invoiceNote = static function (int $invoice, string $generation) use ($workflow, $actor, $db, $foreign, $dispatcher): array {
            $result = $workflow->queueInvoicePaymentReminder(1, $invoice, $actor, $generation);
            self::assertSame(1, $result['result']['pending'] ?? $result['reason'] ?? null);
            $noteId = (int) $result['result']['notification_ids'][0];
            $read = static fn() => $db->table('notifications')->where('id', $noteId)->get()->getRowArray();
            $note = $read();
            self::assertFalse($dispatcher->claimNotification($noteId, $foreign, 'offline', 'whatsapp'));
            self::assertSame($note, $read());
            return $note;
        };
        $recipient = ['wa_number' => null, 'bsuid' => 'offline_subject', 'parent_bsuid' => null];
        foreach (['paid', 'partial', 'ledger-only', 'open', 'unproven'] as $scenario) {
            $gross = $scenario === 'unproven' ? 140 : 100;
            self::assertTrue($db->table('finances')->insert([
                'clinic_id' => 1, 'patient_id' => $patient, 'transaction_id' => 'QA-' . $scenario,
                'transaction_type' => 'invoice', 'amount' => $gross, 'total_amount' => $gross,
                'amount_paid' => $gross - 100, 'balance_due' => 100,
                'payment_status' => $scenario === 'unproven' ? 'partial' : 'pending',
                'due_date' => $appointment['appointment_date'], 'created_at' => date('Y-m-d H:i:s'),
            ]));
            $invoice = (int) $db->insertID();
            $queued = $invoiceNote($invoice, 'before');
            if ($scenario === 'open') {
                $dispatch($queued, 'sent', null, $recipient);
                continue;
            }
            if ($scenario === 'unproven') {
                // A matching cached balance alone cannot substantiate partial settlement.
                $dispatch($queued, 'rejected', 'INVOICE_REMINDER_STALE_OR_INVALID');
                continue;
            }
            $paid = $scenario === 'partial' ? 40 : 100;
            self::assertTrue($db->table('finance_payments')->insert([
                'clinic_id' => 1, 'finance_id' => $invoice, 'amount' => $paid, 'type' => 'payment',
                'payment_method' => 'cash', 'payment_date' => date('Y-m-d'), 'created_at' => date('Y-m-d H:i:s'),
            ]));
            if ($scenario !== 'ledger-only') {
                self::assertTrue($db->table('finances')->where(['clinic_id' => 1, 'id' => $invoice])->update([
                    'payment_status' => $scenario, 'amount_paid' => $paid, 'balance_due' => 100 - $paid,
                ]));
            }
            $history = static fn() => [
                $db->table('finances')->where('id', $invoice)->get()->getRowArray(),
                $db->table('finance_payments')->where('finance_id', $invoice)->get()->getResultArray(),
            ];
            $snapshot = $history();
            $dispatch($queued, 'rejected', 'INVOICE_REMINDER_STALE_OR_INVALID');
            if ($scenario === 'partial') {
                $wrong = $invoiceNote($invoice, 'wrong-patient');
                $wrong['recipient_id'] = $other;
                self::assertTrue($db->table('notifications')->where('id', $wrong['id'])->update(['recipient_id' => $other]));
                $dispatch($wrong, 'rejected', 'INVOICE_REMINDER_STALE_OR_INVALID');

                $mixed = $invoiceNote($invoice, 'obsolete-component');
                $body = json_decode($mixed['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                $old = json_decode($queued['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                self::assertNotSame($old['template_vars']['amount'], $body['template_vars']['amount']);
                $body['template_components'][0]['parameters'][0]['text'] = $old['template_vars']['amount'];
                $mixed['payload_json'] = json_encode($body, JSON_THROW_ON_ERROR);
                self::assertTrue($db->table('notifications')->where('id', $mixed['id'])->update(['payload_json' => $mixed['payload_json']]));
                $dispatch($mixed, 'rejected', 'INVOICE_REMINDER_STALE_OR_INVALID');

                $current = $invoiceNote($invoice, 'after');
                $payload = json_decode($current['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                self::assertSame((new App\Services\InvoiceReminderFormatter($db))->formatAmount(1, 60), $payload['template_vars']['amount']);
                self::assertSame($payload['template_vars']['amount'], $payload['template_components'][0]['parameters'][0]['text']);
                $dispatch($current, 'sent', null, $recipient);
                $format = new App\Services\InvoiceReminderFormatter($db);
                self::assertSame([['type' => 'body', 'parameters' => [
                    ['type' => 'text', 'text' => $format->formatAmount(1, 60)],
                    ['type' => 'text', 'text' => $format->formatDueDate(1, $appointment['appointment_date'])],
                    ['type' => 'text', 'text' => 'QA-partial'],
                ]]], end(RecordingTransport::$calls)[4]);
            }
            self::assertSame($snapshot, $history());
        }

        $identities = new App\Models\PatientWhatsAppModel();
        $address = static fn(int $n) => [
            'wa_number' => str_repeat('0', 8) . $n, 'bsuid' => "offline_subject_$n", 'parent_bsuid' => "offline_parent_$n",
        ];
        $optout = static function (int $clinic, array $fields) use ($db): void {
            self::assertTrue($db->table('whatsapp_optouts')->insert([
                'clinic_id' => $clinic, 'source' => 'manual',
            ] + $fields));
        };

        // Use the original identity before any STOP rows exist.
        $policy = new App\Models\WhatsAppTenantPolicyModel();
        $suspend = static function (int $clinic, bool $paused) use ($policy): void {
            self::assertNotFalse($policy->upsertForControlPlane($clinic, [
                'suspended' => (int) $paused,
                'suspended_reason' => $paused ? 'Offline policy check' : null,
            ]));
            self::assertSame((int) $paused, (int) $policy->getByClinicForControlPlane($clinic)['suspended']);
        };
        $amend(2);
        $pausedNote = $queue(2);
        $suspend(1, true);
        $dispatch($pausedNote, 'blocked', 'WHATSAPP_TENANT_SUSPENDED');
        $ledger = static fn(array $note) => [
            $db->table('notifications')->where('id', $note['id'])->get()->getRowArray(),
            $db->table('notification_attempts')->where('notification_id', $note['id'])->get()->getResultArray(),
        ];
        $blocked = $ledger($pausedNote);
        $suspend(1, false);
        self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
        self::assertSame($calls, RecordingTransport::$calls);
        self::assertSame($blocked, $ledger($pausedNote));

        $service = new App\Services\NotificationService();
        $usage = static fn(int $clinic) => $db->table('plan_usage')->where([
            'clinic_id' => $clinic, 'metric_key' => 'notifications_whatsapp', 'period_start' => date('Y-m-01'),
        ])->get()->getResultArray();
        $limit = static function (int $amount) use ($db, $plans): void {
            self::assertTrue($db->table('plans')->where('id', $plans[1])->update([
                'limits_json' => json_encode(['notifications_whatsapp' => $amount], JSON_THROW_ON_ERROR),
            ]));
        };
        $retry = static function (array $parent) use ($service, $actor, $db): array {
            $result = $service->retryNotification((int) $parent['id'], $actor, 1);
            self::assertSame(1, $result['pending']);
            $row = $db->table('notifications')->where('id', $result['notification_ids'][0])->get()->getRowArray();
            self::assertSame((int) $parent['id'], (int) $row['parent_notification_id']);
            self::assertSame($parent['payload_json'], $row['payload_json']);
            self::assertSame(1, (int) $row['clinic_id']);
            return $row;
        };
        $deny = static function (array $parent, int $clinic, string $exception, ?string $reason = null) use ($service, $actor, $db, $usage, $ledger): void {
            $state = static fn() => [$ledger($parent), $usage(1), $usage($clinic), RecordingTransport::$calls,
                $db->table('notifications')->countAllResults(), $db->table('notification_attempts')->countAllResults()];
            $initial = $state();
            $denial = null;
            try {
                $service->retryNotification((int) $parent['id'], $actor, $clinic);
            } catch (Throwable $error) {
                $denial = $error;
            }
            self::assertInstanceOf($exception, $denial);
            if ($reason !== null) {
                self::assertSame($reason, $denial->getMessage());
            }
            self::assertSame($initial, $state());
        };
        self::assertCount(1, $usage(1));
        $used = (int) $usage(1)[0]['metric_value'];
        self::assertGreaterThan(0, $used);

        self::checkStaffRollback($db, $service, $usage, $used);
        self::assertTrue($db->table('plan_usage')->insert([
            'clinic_id' => $foreign, 'metric_key' => 'notifications_whatsapp', 'period_start' => date('Y-m-01'),
            'period_end' => date('Y-m-t'), 'metric_value' => 100,
        ]));
        $foreignUsage = $usage($foreign);
        $deny($pausedNote, $foreign, RuntimeException::class);
        $quotaAudits = static fn() => $db->table('plan_audits')->where([
            'clinic_id' => 1, 'action_key' => 'quota_check', 'reason_code' => App\Services\PlanGuard::PLAN_QUOTA_EXCEEDED,
        ])->countAllResults();
        $previousDenials = $quotaAudits();
        $limit($used);
        $deny($pausedNote, 1, CodeIgniter\Exceptions\PageNotFoundException::class);
        self::assertSame($previousDenials + 1, $quotaAudits());
        $limit($used + 1);
        $reserved = $retry($pausedNote);
        self::assertSame($used + 1, (int) $usage(1)[0]['metric_value']);
        $charged = $usage(1);
        $limit($used);
        $dispatch($reserved, 'blocked', 'PLAN_QUOTA_EXCEEDED_AT_DISPATCH', expectAttempt: false);
        self::assertSame($charged, $usage(1));
        $limit(0);
        self::assertFalse((new App\Services\PlanGuard())->allowsQueuedWhatsApp(1));
        $limit(-1);
        self::assertTrue((new App\Services\PlanGuard())->allowsQueuedWhatsApp(1));
        self::assertSame($charged, $usage(1));
        $limit($used + 2);
        $limited = $retry($reserved);
        $when = RecordingTransport::$retryAt = date('Y-m-d H:i:s', time() + 120);
        $summary = $dispatcher->dispatchPendingForClinic(1, 'whatsapp');
        RecordingTransport::$retryAt = null;
        self::assertSame(1, $summary['failed']);
        self::assertSame(1, $summary['attempts_created']);
        $calls[] = [1, ['ok' => true] + $recipient, 'offline_confirmation', 'ar',
            json_decode($limited['payload_json'], true, flags: JSON_THROW_ON_ERROR)['template_components']];
        self::assertSame($calls, RecordingTransport::$calls);
        [$failed, $attempts] = $ledger($limited);
        self::assertSame('failed', $failed['status']);
        self::assertSame('WA_PAIR_RATE_LIMITED', $failed['failure_reason']);
        self::assertNull($failed['locked_at']);
        self::assertNull($failed['locked_by']);
        self::assertCount(1, $attempts);
        self::assertSame('rate_limited', $attempts[0]['status']);
        self::assertSame('131056', $attempts[0]['error_code']);
        self::assertNull($attempts[0]['provider_message_id']);
        self::assertSame($when, $attempts[0]['next_retry_at']);
        self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
        self::assertSame($used + 2, (int) $usage(1)[0]['metric_value']);
        $limit($used + 3);
        $deny($limited, 1, RuntimeException::class);
        self::assertSame([$failed, $attempts], $ledger($limited));
        // Advance the synthetic deadline only, without waiting on wall time.
        self::assertTrue($db->table('notification_attempts')->where('id', $attempts[0]['id'])->update([
            'next_retry_at' => date('Y-m-d H:i:s', time() - 1),
        ]));
        $due = $ledger($limited);
        $ready = $retry($limited);
        $deny($limited, 1, RuntimeException::class);
        $deny($ready, 1, RuntimeException::class);
        $dispatch($ready, 'sent', null, $recipient);
        $limit(100);
        $deny($limited, 1, RuntimeException::class);
        $deny($ready, 1, RuntimeException::class);
        self::assertSame($due, $ledger($limited));
        self::assertSame($blocked, $ledger($pausedNote));
        self::assertSame($used + 3, (int) $usage(1)[0]['metric_value']);
        self::assertSame($foreignUsage, $usage($foreign));

        $amend(3);
        $control = $queue(3);
        // Refuse locally if the sending ledger cannot be created. A manual
        // retry gets a new notification, never an implicit second send.
        $model = new ReflectionProperty($dispatcher, 'attemptModel');
        $realAttempts = $model->getValue($dispatcher);
        foreach (['throw', 'false'] as $fault) {
            $attempts = $this->createMock(App\Models\NotificationAttemptModel::class);
            $insert = $attempts->expects(self::once())->method('insert')->with(self::callback(
                static fn(array $row): bool => $row['status'] === 'sending' && $row['clinic_id'] === 1
                    && $row['notification_id'] === (int) $control['id'] && $row['channel_type'] === 'whatsapp'
            ));
            if ($fault === 'throw') {
                $insert->willThrowException(new RuntimeException('Synthetic attempt failure'));
            } else {
                $insert->willReturn(false);
            }
            $attempts->expects(self::never())->method('update');
            $charged = $usage(1);
            $model->setValue($dispatcher, $attempts);
            try {
                $dispatch($control, 'failed', 'NOTIFICATION_ATTEMPT_INSERT_FAILED', expectAttempt: false);
            } finally {
                $model->setValue($dispatcher, $realAttempts);
            }
            self::assertSame($charged, $usage(1));
            $parent = $ledger($control);
            $child = $retry($control);
            self::assertSame($parent, $ledger($control));
            $control = $child;
        }
        $suspend($foreign, true);
        $foreignPolicy = $policy->getByClinicForControlPlane($foreign);
        $dispatch($control, 'sent', null, ['wa_number' => null, 'bsuid' => 'offline_subject', 'parent_bsuid' => null]);
        self::assertSame($foreignPolicy, $policy->getByClinicForControlPlane($foreign));
        self::assertSame($blocked, $ledger($pausedNote));
        $suspend($foreign, false);

        // Lose only the local acknowledgement write after a successful fake send.
        $receiptFault = function (array $note, string $property, bool $throws, ?string $advanced = null) use (
            $dispatcher, $dispatch, $usage, $deny, $ledger, $db
        ): void {
            $slot = new ReflectionProperty($dispatcher, $property);
            $original = $slot->getValue($dispatcher);
            $fault = $this->getMockBuilder($original::class)->onlyMethods(['update'])->getMock();
            $write = $fault->expects(self::once())->method('update')->with(
                self::greaterThan(0), self::callback(static fn(array $row): bool => $row['status'] === 'sent')
            );
            $callbackApplied = false;
            if ($advanced !== null) {
                $write->willReturnCallback(static function ($id, $row) use ($original, $advanced, &$callbackApplied) {
                    if ($original->update($id, $row)) {
                        $webhook = new App\Controllers\Webhooks\WhatsAppWebhook();
                        $callbackApplied = (new ReflectionMethod($webhook, 'processStatusEvent'))->invoke($webhook, ['payload' => [
                            'metadata' => ['phone_number_id' => 'offline-channel'],
                            'status' => ['id' => 'offline-confirmation-' . count(RecordingTransport::$calls), 'status' => $advanced],
                        ]]);
                    }
                    throw new RuntimeException('Synthetic lost acknowledgement');
                });
            } elseif ($throws) {
                $write->willThrowException(new RuntimeException('Synthetic receipt persistence failure'));
            } else {
                $write->willReturn(false);
            }
            $charged = $usage(1);
            $slot->setValue($dispatcher, $fault);
            try {
                $dispatch($note, 'sent', null, ['wa_number' => null, 'bsuid' => 'offline_subject', 'parent_bsuid' => null], advanced: $advanced);
            } finally {
                $slot->setValue($dispatcher, $original);
            }
            self::assertSame($advanced !== null, $callbackApplied);
            $sent = $ledger($note);
            // Simulate a process exit after receipt persistence but before parent completion.
            $priorCalls = RecordingTransport::$calls;
            if ($throws) {
                $later = $property === 'attemptModel' ? 'delivered' : 'read';
                self::assertTrue($db->table('notification_attempts')->where('id', $sent[1][0]['id'])->update(['status' => $later]));
                $sent[0]['status'] = $sent[1][0]['status'] = $later;
            }
            self::assertTrue($db->table('notifications')->where('id', $note['id'])->update([
                'status' => 'processing', 'locked_at' => '2001-01-01 00:00:00', 'locked_by' => 'offline',
            ]));
            $recovery = $dispatcher->dispatchPendingForClinic(1, 'whatsapp');
            self::assertSame([1, 1, 0, 0], [
                $recovery['processed'], $recovery['skipped_claim'], $recovery['sent'], $recovery['attempts_created'],
            ]);
            self::assertSame($priorCalls, RecordingTransport::$calls);
            self::assertSame($sent, $ledger($note));
            self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
            $deny($note, 1, RuntimeException::class);
            self::assertSame($sent, $ledger($note));
            self::assertSame($charged, $usage(1));
        };

        $setGate = static function (string $property, ?int $clinic) use ($db, $plans, $features): void {
            if ($property === 'plan') {
                foreach ($plans as $tenant => $plan) {
                    self::assertTrue($db->table('plans')->where('id', $plan)->update(['features_json' => $features($tenant !== $clinic)]));
                    self::assertSame($tenant !== $clinic, (new App\Services\PlanGuard())->isFeatureEnabled($tenant, 'notifications.whatsapp.enabled'));
                }
            } else {
                OfflineChannel::${$property} = $clinic;
                self::assertSame($clinic, OfflineChannel::${$property});
            }
        };
        // Each gate changes after queueing. Restoring it must not resend the old revision.
        foreach ([
            4 => ['plan', 'blocked', 'PLAN_FEATURE_DISABLED_AT_DISPATCH'],
            6 => ['disabledClinic', 'failed', 'CHANNEL_NOT_READY_AT_DISPATCH'],
            8 => ['unconfiguredClinic', 'failed', 'CHANNEL_NOT_READY_AT_DISPATCH'],
            10 => ['unvalidatedClinic', 'failed', 'CHANNEL_NOT_READY_AT_DISPATCH'],
        ] as $revision => [$property, $status, $reason]) {
            $amend($revision);
            $denied = $queue($revision);
            $setGate($property, 1);
            $dispatch($denied, $status, $reason, expectAttempt: false);
            $terminal = $ledger($denied);
            $setGate($property, null);
            self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
            self::assertSame($calls, RecordingTransport::$calls);
            self::assertSame($terminal, $ledger($denied));
            self::assertSame($before, $audit());

            $amend($revision + 1);
            $fresh = $queue($revision + 1);
            $setGate($property, $foreign);
            $receiptFault($fresh, in_array($revision, [6, 8], true) ? 'attemptModel' : 'notificationModel', $revision >= 8);
            self::assertSame($terminal, $ledger($denied));
            $setGate($property, null);
        }

        // A manual retry must pass current schedule validation, even after restoring the channel.
        $dispatch($retry($denied), 'rejected', 'WORKFLOW_STALE_OR_INVALID');
        self::assertSame($terminal, $ledger($denied));

        $receipts = [];
        foreach ([12 => ['attemptModel', 'delivered'], 13 => ['notificationModel', 'read']] as $revision => [$model, $advance]) {
            $amend($revision);
            $receipts[$advance] = $queue($revision);
            $receiptFault($receipts[$advance], $model, false, $advance);
        }

        $webhook = new App\Controllers\Webhooks\WhatsAppWebhook();
        $callback = static fn(string $id, string $status, array $metadata = ['phone_number_id' => 'offline-channel']) =>
            (new ReflectionMethod($webhook, 'processStatusEvent'))->invoke($webhook, ['payload' => [
                'metadata' => $metadata, 'status' => ['id' => $id, 'status' => $status],
            ]]);
        $read = $ledger($receipts['read']);
        $delivered = $ledger($receipts['delivered']);
        $message = $delivered[1][0]['provider_message_id'];
        $charged = $usage(1);
        foreach (['read', 'delivered', 'sent', 'sent', 'failed', 'undelivered'] as $late) {
            self::assertTrue($callback($read[1][0]['provider_message_id'], $late));
            $deny($receipts['read'], 1, RuntimeException::class);
            self::assertSame($read, $ledger($receipts['read']));
            self::assertSame($delivered, $ledger($receipts['delivered']));
        }

        // A later foreign attempt with the same provider ID must never win by insertion order.
        self::assertTrue($db->table('notifications')->insert([
            'clinic_id' => $foreign, 'channel_type' => 'whatsapp', 'recipient_type' => 'patient',
            'recipient_id' => null, 'recipient_address' => 'offline', 'payload_json' => '{}', 'status' => 'sent',
        ]));
        $otherNote = ['id' => $db->insertID()];
        self::assertTrue($db->table('notification_attempts')->insert([
            'clinic_id' => $foreign, 'notification_id' => $otherNote['id'], 'channel_type' => 'whatsapp',
            'status' => 'sent', 'provider_message_id' => $message, 'idempotency_key' => 'offline-other',
        ]));
        $otherLedger = $ledger($otherNote);
        // A shared phone cannot establish ownership even with a unique receipt.
        foreach ([[1, $foreign], [$foreign, 1]] as $owners) {
            OfflineChannel::$owners = $owners;
            self::assertFalse($callback($message, 'read'));
            self::assertFalse($callback($read[1][0]['provider_message_id'], 'failed'));
            self::assertSame($read, $ledger($receipts['read']));
            self::assertSame($delivered, $ledger($receipts['delivered']));
            self::assertSame($otherLedger, $ledger($otherNote));
        }
        OfflineChannel::$owners = [1];
        self::assertTrue($callback($read[1][0]['provider_message_id'], 'read', []));
        self::assertFalse($callback($message, 'read', []));
        self::assertFalse($callback($message, 'read', ['phone_number_id' => 'offline-unknown']));
        self::assertTrue($callback($message, 'sent'));
        self::assertSame($delivered, $ledger($receipts['delivered']));
        self::assertSame($otherLedger, $ledger($otherNote));

        // Replace the claim between the real scoped SELECT and UPDATE.
        $model = new class extends App\Models\NotificationModel {
            public array $replacement = [];
            public bool $pause = false;

            public function update($id = null, $row = null): bool
            {
                if ($this->pause) {
                    $this->pause = false;
                    Fiber::suspend('parent');
                }
                if ($this->replacement) {
                    $this->db->table('notifications')->where('id', $id)->update($this->replacement);
                }
                return parent::update($id, $row);
            }
        };
        (new ReflectionProperty($webhook, 'notificationModel'))->setValue($webhook, $model);
        $claim = ['status' => 'processing', 'locked_by' => 'original', 'locked_at' => '2001-01-01 00:00:00'];
        // Pause real SQL writes on either side of the failure attempt UPDATE.
        $failureHook = new App\Controllers\Webhooks\WhatsAppWebhook();
        $attempts = new class extends App\Models\NotificationAttemptModel {
            public bool $pauseBefore = true;
            public int $changed = -1;

            public function update($id = null, $row = null): bool
            {
                if ($this->pauseBefore) {
                    Fiber::suspend('before');
                }
                $ok = parent::update($id, $row);
                $this->changed = $this->db->affectedRows();
                if (!$this->pauseBefore) {
                    Fiber::suspend('after');
                }
                return $ok;
            }
        };
        (new ReflectionProperty($failureHook, 'attemptModel'))->setValue($failureHook, $attempts);
        $provider = $read[1][0]['provider_message_id'];
        $released = ['status' => 'sent', 'locked_by' => null, 'locked_at' => null];
        foreach (['before' => 'failed', 'after' => 'undelivered'] as $stage => $failure) {
            self::assertTrue($db->table('notifications')->where('id', $read[0]['id'])->update($claim));
            self::assertTrue($db->table('notification_attempts')->where('id', $read[1][0]['id'])->update([
                'status' => 'sent', 'error_code' => null, 'error_message' => null,
            ]));
            $attempts->pauseBefore = $stage === 'before';
            $loser = new Fiber(static fn() => (new ReflectionMethod($failureHook, 'processStatusEvent'))
                ->invoke($failureHook, ['payload' => [
                    'metadata' => ['phone_number_id' => 'offline-channel'],
                    'status' => ['id' => $provider, 'status' => $failure],
                ]]));
            self::assertSame($stage, $loser->start());
            $model->pause = true;
            $winner = new Fiber(static fn() => $callback($provider, 'read'));
            self::assertSame('parent', $winner->start());
            self::assertTrue($db->table('notifications')->where('id', $read[0]['id'])->update($released));
            $loser->resume();
            self::assertTrue($loser->getReturn());
            self::assertSame($stage === 'before' ? 0 : 1, $attempts->changed);
            self::assertSame('sent', $ledger($receipts['read'])[0]['status']);
            $winner->resume();
            self::assertTrue($winner->getReturn());
            $result = $ledger($receipts['read']);
            self::assertSame(['read', 'read'], [$result[0]['status'], $result[1][0]['status']]);
            self::assertCount(1, $result[1]);
            $deny($receipts['read'], 1, RuntimeException::class);
        }
        $reader = Config\Database::connect('tests', false);
        $db->query('SET SESSION innodb_lock_wait_timeout = 12');
        $observe = static function () use ($reader, $read): array {
            $parent = $reader->table('notifications')->where('id', $read[0]['id'])->get()->getRowArray();
            $rows = $reader->table('notification_attempts')->where('notification_id', $read[0]['id'])->get()->getResultArray();
            self::assertCount(1, $rows);
            self::assertSame($read[1][0]['id'], $rows[0]['id']);
            return [$parent['status'], $rows[0]['status'], $parent['locked_by'], $parent['locked_at']];
        };
        // Digest complete ordered rows, including unscoped audit entries, without printing them.
        $snapshot = static fn() => array_map(static fn($table) => hash('sha256', serialize(
            $reader->table($table)->orderBy('id')->get()->getResultArray()
        )), ['activity_logs', 'job_audits', 'whatsapp_delivery_events', 'plan_usage']);
        $counts = static fn() => [$reader->table('notifications')->countAllResults(),
            $reader->table('notification_attempts')->countAllResults()];
        $initialCounts = $counts();
        $baseline = $snapshot();
        $reset = static function (array $parent) use ($db, $read): void {
            self::assertTrue($db->table('notifications')->where('id', $read[0]['id'])->update($parent));
            self::assertTrue($db->table('notification_attempts')->where('id', $read[1][0]['id'])->update([
                'status' => 'sent', 'error_code' => null, 'error_message' => null,
            ]));
        };
        $verify = static function () use ($deny, $receipts, $observe, $snapshot, $baseline, $calls, $counts, $initialCounts): void {
            self::assertSame(['read', 'read', null, null], $observe());
            $deny($receipts['read'], 1, RuntimeException::class, 'Cannot retry notification with status: read');
            self::assertSame($initialCounts, $counts());
            self::assertSame($baseline, $snapshot());
            self::assertSame($calls, RecordingTransport::$calls);
        };
        try {
            // Positive control. Holding the parent alone must allow a genuine failure to finish.
            $reset($released);
            self::assertTrue($db->transBegin());
            $db->query('SELECT id FROM notifications WHERE clinic_id = 1 AND id = ? FOR UPDATE', [$read[0]['id']]);
            self::contend($db, $reader, $provider, 'failed', 'notifications',
                static fn() => self::assertSame(['sent', 'failed_permanent', null, null], $observe()));
            self::assertSame(['failed', 'failed_permanent', null, null], $observe());
            self::assertSame($baseline, $snapshot());
            self::assertTrue($db->table('notifications')->where('id', $read[0]['id'])->update([
                'failure_reason' => $read[0]['failure_reason'],
            ]));

            // A failure sees sent, then waits on the read attempt. Keep the parent write paused
            // until the failure has finished, so a transient downgrade cannot hide behind repair.
            $reset($released);
            self::assertTrue($db->transBegin());
            $model->pause = true;
            $advance = new Fiber(static fn() => $callback($provider, 'read'));
            self::assertSame('parent', $advance->start());
            self::contend($db, $reader, $provider, 'failed', 'notification_attempts',
                static fn() => self::assertSame(['sent', 'sent', null, null], $observe()));
            self::assertSame(['sent', 'read', null, null], $observe());
            $advance->resume();
            self::assertTrue($advance->getReturn());
            $verify();

            // Failure has committed only its attempt. Read must survive an in-flight release
            // after observing the original claim, and the delayed failure must stay harmless.
            $reset($claim);
            $attempts->pauseBefore = false;
            $late = new Fiber(static fn() => (new ReflectionMethod($failureHook, 'processStatusEvent'))
                ->invoke($failureHook, ['payload' => [
                    'metadata' => ['phone_number_id' => 'offline-channel'],
                    'status' => ['id' => $provider, 'status' => 'undelivered'],
                ]]));
            self::assertSame('after', $late->start());
            self::assertSame(1, $attempts->changed);
            self::assertTrue($db->transBegin());
            self::assertTrue($db->table('notifications')->where('id', $read[0]['id'])->update($released));
            self::assertSame(1, $db->affectedRows());
            self::contend($db, $reader, $provider, 'read', 'notifications',
                static fn() => self::assertSame(['processing', 'read', $claim['locked_by'], $claim['locked_at']], $observe()));
            self::assertSame(['read', 'read', null, null], $observe());
            $late->resume();
            self::assertTrue($late->getReturn());
            $verify();
        } finally {
            if ($db->transDepth) {
                $db->transRollback();
            }
            $reader->close();
        }
        // Restore the synthetic receipt for the independent stale recovery checks.
        self::assertTrue($db->table('notification_attempts')->where('id', $read[1][0]['id'])->update([
            'error_code' => $read[1][0]['error_code'], 'error_message' => $read[1][0]['error_message'],
        ]));
        // A delayed failure must leave a stale claim recoverable from its read receipt.
        foreach (['failed', 'undelivered'] as $failure) {
            self::assertTrue($db->table('notifications')->where('id', $read[0]['id'])->update($claim));
            self::assertTrue($callback($read[1][0]['provider_message_id'], $failure));
            self::assertSame([array_replace($read[0], $claim), $read[1]], $ledger($receipts['read']));
            $recovery = $dispatcher->dispatchPendingForClinic(1, 'whatsapp');
            self::assertSame([1, 0, 0], [$recovery['skipped_claim'], $recovery['sent'], $recovery['attempts_created']]);
            self::assertSame($read, $ledger($receipts['read']));
            $deny($receipts['read'], 1, RuntimeException::class);
        }

        // Dispatch finishes between the webhook's parent read and guarded write.
        $model->replacement = ['status' => 'sent', 'locked_by' => null, 'locked_at' => null];
        self::assertTrue($db->table('notifications')->where('id', $read[0]['id'])->update($claim));
        self::assertTrue($callback($read[1][0]['provider_message_id'], 'read'));
        self::assertSame($read, $ledger($receipts['read']));
        $deny($receipts['read'], 1, RuntimeException::class);

        foreach ([
            ['locked_by' => 'replacement'],
            ['locked_at' => '2001-01-02 00:00:00'],
            [], // Unchanged owner. A delayed sent should release it using the stored read.
        ] as $index => $change) {
            $model->replacement = $change;
            self::assertTrue($db->table('notifications')->where('id', $delivered[0]['id'])->update($claim));
            self::assertTrue($callback($message, $index === 0 ? 'read' : 'sent'));
            $delivered[1][0]['status'] = 'read';
            if ($change) {
                $replacement = array_replace($delivered[0], $claim, $change);
                self::assertSame([$replacement, $delivered[1]], $ledger($receipts['delivered']));
                $recovery = $dispatcher->dispatchPendingForClinic(1, 'whatsapp');
                self::assertSame([1, 0, 0], [$recovery['skipped_claim'], $recovery['sent'], $recovery['attempts_created']]);
            }
            $delivered[0]['status'] = 'read';
            self::assertSame($delivered, $ledger($receipts['delivered']));
        }
        self::assertSame($otherLedger, $ledger($otherNote));
        self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
        self::assertSame($calls, RecordingTransport::$calls);
        self::assertSame($charged, $usage(1));
        self::assertSame($before, $audit());

        // A genuine failure and a duplicate repairing a missed parent write.
        OfflineChannel::$owners = [$foreign];
        self::assertTrue($callback($message, 'failed'));
        $failed = $ledger($otherNote);
        self::assertSame('failed', $failed[0]['status']);
        self::assertSame('failed_permanent', $failed[1][0]['status']);
        self::assertTrue($db->table('notifications')->where('id', $otherNote['id'])->update([
            'status' => 'sent', 'failure_reason' => null,
        ]));
        self::assertTrue($callback($message, 'undelivered'));
        self::assertSame($failed, $ledger($otherNote));
        self::assertSame($delivered, $ledger($receipts['delivered']));
        OfflineChannel::$owners = [1];

        // Change all identifiers after queueing. Only the foreign clinic has a matching STOP.
        $amend(14);
        $current = $queue(14);
        self::assertTrue($identities->upsertForPatient(1, $patient, $address(12)));
        $stops = new App\Models\WhatsAppOptoutModel();
        $status = static fn() => $stops->blocksRecipient(1, $patient, $identities->findByPatient(1, $patient));
        $optout($foreign, ['patient_id' => $patient] + $address(12));
        self::assertFalse($status());
        $dispatch($current, 'sent', null, $address(12));

        // Exercise each current identifier independently, without a patient link.
        foreach ([13 => 'wa_number', 14 => 'bsuid', 15 => 'parent_bsuid'] as $revision => $field) {
            $amend($revision + 2);
            $current = $queue($revision + 2);
            $next = $address($revision);
            self::assertTrue($identities->upsertForPatient(1, $patient, $next));
            $optout(1, [$field => $next[$field]]);
            self::assertTrue($status());
            $dispatch($current, 'blocked', 'WHATSAPP_RECIPIENT_OPTOUT');
        }

        $amend(18);
        self::assertTrue($identities->upsertForPatient(1, $patient, $address(16)));
        $current = $queue(18);
        // A new STOP after identity association must append evidence even with an old unlinked match.
        $number = $address(16)['wa_number'];
        $optout(1, ['wa_number' => $number]);
        $originalStop = $db->table('whatsapp_optouts')->where('id', $db->insertID())->get()->getRowArray();
        self::assertTrue($identities->upsertForPatient(1, $patient, ['wa_number' => '+' . $number]));
        self::assertTrue($status());
        $webhook = new App\Controllers\Webhooks\WhatsAppWebhook();
        $inbound = new ReflectionMethod($webhook, 'processInboundMessageEvent');
        $message = static fn(string $from, string $text, array $extra = []) => $inbound->invoke($webhook, ['payload' => [
            'metadata' => ['phone_number_id' => 'offline-channel'],
            'message' => ['from' => $from, 'text' => ['body' => $text]] + $extra,
        ]]);
        self::assertTrue($message($number, 'STOP'));
        self::assertFalse($message($number, 'STOP'));
        self::assertSame($originalStop, $db->table('whatsapp_optouts')->where('id', $originalStop['id'])->get()->getRowArray());
        self::assertTrue($status());
        $dispatch($current, 'blocked', 'WHATSAPP_RECIPIENT_OPTOUT');

        $amend(19);
        $current = $queue(19);
        self::assertTrue($identities->upsertForPatient(1, $patient, $address(17)));
        self::assertSame(1, $db->table('whatsapp_optouts')->where('clinic_id', 1)->where('patient_id', $patient)->countAllResults());
        self::assertTrue($status());
        $dispatch($current, 'blocked', 'WHATSAPP_RECIPIENT_OPTOUT');
        $dispatch($retry($current), 'blocked', 'WHATSAPP_RECIPIENT_OPTOUT');
        $current17 = $current;
        $terminal = $ledger($current);
        // Inbound activity and successful verification are not affirmative consent.
        self::assertFalse($message($address(17)['wa_number'], 'Hello'));
        self::assertSame('verified', $identities->findByPatient(1, $patient)['resolution_status']);
        self::assertTrue($status());
        $driver = new App\Services\NotificationDrivers\WhatsAppDriver();
        foreach ([
            ['recipient_type' => 'patient', 'recipient_id' => $patient],
            ['recipient_type' => 'external', 'recipient_address' => '+' . $number],
            ['recipient_type' => 'external', 'recipient_address' => $address(14)['bsuid']],
        ] as $recipient) {
            $result = $driver->send($recipient + ['payload_json' => '{"message":"Offline"}'], 1, ['config' => ['offline' => true]]);
            self::assertSame('WHATSAPP_RECIPIENT_OPTOUT', $result['failure_reason']);
            self::assertFalse($result['retryable']);
            self::assertSame($calls, RecordingTransport::$calls);
        }
        self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
        self::assertSame($terminal, $ledger($current));

        // A different, resolvable patient must never receive the appointment confirmation.
        self::assertTrue($db->table('patient_whatsapp')->where(['clinic_id' => 1, 'patient_id' => $other])->update($address(18)));
        self::assertFalse($stops->blocksRecipient(1, $other, $address(18)));
        $amend(20);
        $current = $queue(20);
        self::assertTrue($db->table('notifications')->where('clinic_id', 1)->where('id', $current['id'])
            ->update(['recipient_id' => $other]));
        $current['recipient_id'] = $other;
        $dispatch($current, 'rejected', 'WORKFLOW_STALE_OR_INVALID');

        $amend(21);
        $dispatch($queue(21), 'blocked', 'WHATSAPP_RECIPIENT_OPTOUT');
        self::assertSame($terminal, $ledger($current17));

        // A fresh STOP for a shared number remains address-only. Never choose a patient by row order.
        $shared = $address(20)['wa_number'];
        foreach ([$patient, $other] as $person) {
            self::assertTrue($identities->upsertForPatient(1, $person, ['wa_number' => $shared]));
        }
        $snapshot = static fn() => $db->table('patient_whatsapp')->where('clinic_id', 1)
            ->whereIn('patient_id', [$patient, $other])->orderBy('patient_id')->get()->getResultArray();
        $beforeShared = $snapshot();
        self::assertCount(2, $beforeShared);
        $extra = ['user_id' => $address(20)['bsuid'], 'parent_user_id' => $address(20)['parent_bsuid']];
        foreach (['Hello' => false, 'STOP' => true, 'unsubscribe' => false] as $text => $expected) {
            self::assertSame($expected, $message($shared, $text, $extra));
            self::assertSame($beforeShared, $snapshot());
        }
        $change = new ReflectionMethod($webhook, 'processIdentityUpdateEvent');
        self::assertFalse($change->invoke($webhook, ['payload' => [
            'metadata' => ['phone_number_id' => 'offline-channel'],
            'user_id_update' => ['wa_id' => $shared, 'user_id' => ['current' => $extra['user_id']]],
        ]]));
        self::assertSame($beforeShared, $snapshot());
        $sharedStops = $db->table('whatsapp_optouts')->where('clinic_id', 1)->where('wa_number', $shared)->get()->getResultArray();
        self::assertCount(1, $sharedStops);
        self::assertNull($sharedStops[0]['patient_id']);
        self::assertTrue($stops->blocksRecipient(1, $other, ['wa_number' => '+' . $shared]));
        self::assertFalse($stops->blocksRecipient(1, $other, $address(18)));
        foreach ($address(20) as $field => $value) {
            self::assertSame($value, $sharedStops[0][$field]);
            self::assertTrue($stops->blocksRecipient(1, $other, [$field => $value]));
        }
        self::assertTrue($identities->upsertForPatient(1, $other, ['wa_number' => '+' . $address(21)['wa_number']]));
        $beforeConflict = $snapshot();
        self::assertFalse($message($shared, 'Hello', ['user_id' => $address(18)['bsuid']]));
        self::assertSame($beforeConflict, $snapshot());
        // The old patient's receipt is evidence of delivery, never permission to attach an
        // account to whichever patient now owns the same destination.
        self::assertSame($patient, (int) $read[0]['recipient_id']);
        self::assertTrue((new ReflectionMethod($webhook, 'processStatusEvent'))->invoke($webhook, ['payload'=>[
            'metadata'=>['phone_number_id'=>'offline-channel'],
            'status'=>['id'=>$read[1][0]['provider_message_id'], 'status'=>'read',
                'recipient_id'=>$address(21)['wa_number'], 'user_id'=>$address(21)['bsuid']],
        ]]));
        self::assertSame($beforeConflict, $snapshot());
        self::assertSame($read, $ledger($receipts['read']));

        $unique = ['user_id' => $address(21)['bsuid'], 'parent_user_id' => $address(21)['parent_bsuid']];
        self::assertTrue($message($address(21)['wa_number'], 'STOP', $unique));
        $verified = $identities->findByPatient(1, $other);
        foreach ($address(21) as $field => $value) {
            self::assertSame($value, $verified[$field]);
        }
        self::assertSame('verified', $verified['resolution_status']);
        self::assertNotEmpty($verified['verified_at']);
        self::assertTrue($stops->blocksRecipient(1, $other, $address(18)));
        self::assertSame($sharedStops, $db->table('whatsapp_optouts')->where('clinic_id', 1)
            ->where('wa_number', $shared)->get()->getResultArray());

        // Both clinics can resolve this sender. Only unique channel ownership permits writes.
        $sender = $address(22);
        $nextIdentity = $address(23);
        $people = [];
        foreach ([1, $foreign] as $clinic) {
            self::assertTrue($db->table('patients')->insert([
                'clinic_id' => $clinic, 'patient_id' => 'OfflineSender' . $clinic, 'first_name' => 'Sender',
                'last_name' => 'Fixture', 'gender' => 'other', 'status' => 'active', 'created_by' => $actor,
            ]));
            $people[$clinic] = (int) $db->insertID();
            self::assertNotFalse($identities->upsertForPatient($clinic, $people[$clinic], $sender));
        }
        $evidence = static fn(int $clinic) => [
            $db->table('patient_whatsapp')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray(),
            $db->table('whatsapp_optouts')->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray(),
        ];
        $rotate = static fn() => $change->invoke($webhook, ['payload' => [
            'metadata' => ['phone_number_id' => 'offline-channel'],
            'user_id_update' => [
                'wa_id' => $sender['wa_number'],
                'user_id' => ['previous' => $sender['bsuid'], 'current' => $nextIdentity['bsuid']],
                'parent_user_id' => ['previous' => $sender['parent_bsuid'], 'current' => $nextIdentity['parent_bsuid']],
            ],
        ]]);
        $initial = [$evidence(1), $evidence($foreign)];
        foreach ([[1, $foreign], [$foreign, 1]] as $owners) {
            OfflineChannel::$owners = $owners;
            self::assertFalse($message($sender['wa_number'], 'STOP'));
            self::assertSame($initial, [$evidence(1), $evidence($foreign)]);
            self::assertFalse($rotate());
            self::assertSame($initial, [$evidence(1), $evidence($foreign)]);
        }
        foreach ([[1, $foreign], [$foreign, 1]] as [$owner, $peer]) {
            OfflineChannel::$owners = [$owner];
            $untouched = $evidence($peer);
            $history = $evidence($owner)[1];
            self::assertTrue($message($sender['wa_number'], 'STOP'));
            self::assertFalse($message($sender['wa_number'], 'STOP'));
            $recorded = $evidence($owner)[1];
            self::assertSame($history, array_slice($recorded, 0, -1));
            self::assertSame($people[$owner], (int) end($recorded)['patient_id']);
            self::assertSame($untouched, $evidence($peer));
            self::assertTrue($rotate());
            session()->set('active_clinic_id', $owner);
            $rotated = $identities->findByPatient($owner, $people[$owner]);
            self::assertSame($nextIdentity['bsuid'], $rotated['bsuid']);
            self::assertSame($nextIdentity['parent_bsuid'], $rotated['parent_bsuid']);
            self::assertSame($recorded, $evidence($owner)[1]);
            self::assertTrue($stops->blocksRecipient($owner, $people[$owner], $nextIdentity));
            session()->set('active_clinic_id', 1);
            self::assertSame($untouched, $evidence($peer));
        }
        OfflineChannel::$owners = [1];
        self::assertSame($calls, RecordingTransport::$calls);
        // Last: only the explicitly installed in-memory driver may record staff replies.
        self::checkStaffWorker($db, $usage, $limit);
    }
}
