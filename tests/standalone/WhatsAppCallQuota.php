<?php

declare(strict_types=1);

// CLI only. Real driver, client and admission service, no bootstrap, SQL or network.
namespace App\Models {
    class ClinicNotificationChannelModel
    {
        public function whatsAppOwner(string $sender, bool $platform): int
        {
            return $sender === ($GLOBALS['sender'] ?? 'local') && empty($GLOBALS['ambiguous']) ? $GLOBALS['owner'] : 0;
        }
    }
    class PlatformSecretModel
    {
        public function webhookSenderId() { return 'offline'; }
        public function getSecret($key) { return $GLOBALS['configured'] ? 'offline' : null; }
    }
    class WhatsAppTenantPolicyModel
    {
        public function where(...$args): static { return $this; }
        public function first(): array { return ['suspended'=>0]; }
    }
    class PatientWhatsAppModel
    {
        public function __construct(private ?\Ledger $db = null) {}
        public function withIdentityLock(int $clinic, callable $read): mixed
        {
            check($this->db !== db_connect() && $this->db->transDepth === 1, 'identity lock in owned transaction');
            $this->db->identityClinic = $clinic;
            return $read();
        }
        public function findByPatient(int $clinic, int $patient): ?array
        {
            if ($this->db) {
                check($this->db->identityClinic === $clinic && $patient > 0, 'locked clinic and patient');
            }
            return $GLOBALS['contact'];
        }
    }
    class WhatsAppOptoutModel
    {
        public function __construct(private ?\Ledger $db = null) {}
        public function blocksRecipient(int $clinic, ?int $patient, array $identity): bool
        {
            if ($this->db) {
                check($this->db->identityClinic === $clinic, 'withdrawal checked under identity lock');
                if ($this->db->failure === 'withdrawal') {
                    throw new \RuntimeException('private lookup detail');
                }
            }
            return $GLOBALS['stop'];
        }
    }
}

namespace CodeIgniter\HTTP {
    interface ResponseInterface {}
    final class Reply implements ResponseInterface
    {
        public function __construct(private int $status) {}
        public function getStatusCode(): int { return $this->status === 100 ? 400 : $this->status; }
        public function getBody(): string
        {
            return match ($this->status) {
                200 => '{"messages":[{"id":"offline"}]}',
                100 => '{"error":{"code":100}}',
                429 => '{"error":{"code":131056}}',
                default => '{}',
            };
        }
    }
    final class CURLRequest
    {
        public array $responses = [];
        public int $posts = 0;
        public ?\Closure $duringPost = null;
        public function request($verb, $url, $options): ResponseInterface
        {
            $db = db_connect();
            $owned = end($GLOBALS['connections']);
            check($owned && !$owned->transDepth && $owned->closes === 1, 'closed before transport');
            check($verb === 'POST' && str_starts_with($url, 'https://fixture.invalid/'), 'offline endpoint');
            check($db->transDepth === 0 && count($db->calls) === ++$this->posts, 'one committed row before each POST');
            check(!str_contains($options['body'], 'control_plane_test') && !str_contains($options['body'], 'patient_id') && !$options['allow_redirects'], 'provider body');
            if ($this->duringPost) {
                $callback = $this->duringPost;
                $this->duringPost = null;
                $callback();
            }
            $code = array_shift($this->responses) ?? 200;
            if ($code === 0) {
                throw new \RuntimeException('offline failure');
            }
            return new Reply($code);
        }
    }
}

namespace {
    use App\Services\NotificationDrivers\WhatsAppDriver;
    use App\Services\WhatsAppCallQuota;
    use App\Services\WhatsAppClient;
    use CodeIgniter\HTTP\CURLRequest;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    require __DIR__ . '/../../app/Services/WhatsAppCallQuota.php';
    require __DIR__ . '/../../app/Services/WhatsAppClient.php';
    require __DIR__ . '/../../app/Services/NotificationDrivers/WhatsAppDriver.php';

    final class OfflineClient extends WhatsAppClient
    {
        public const PATIENT_TRANSPORT_ENABLED = true;
    }

    function env($key) { return $key === 'wa.graph_base_url' ? 'https://fixture.invalid' : null; }
    function db_connect($group = null, bool $shared = true): Ledger
    {
        global $ledger, $connections;
        if ($shared || $ledger->failure === 'alias') {
            return $ledger;
        }
        $owned = clone $ledger;
        $owned->calls =& $ledger->calls;
        $connections[] = $owned;
        return $owned;
    }
    function check(bool $ok, string $case): void
    {
        // Client catches transport exceptions. Keep assertions observable across that boundary.
        if (!$ok) {
            fwrite(STDERR, "Failed: $case\n");
            exit(1);
        }
    }

    final class Ledger
    {
        public ?int $identityClinic = null;
        public ?Closure $duringPolicyLock = null;
        public int $transDepth = 0;
        public bool $healthy = true;
        public int $closes = 0;
        public function close(): void
        {
            $this->closes++;
            if ($this->failure === 'close') {
                throw new RuntimeException('offline close failure');
            }
        }
        public array $calls = [];
        public ?array $policy = [
            'quota_history_verified_at'=>'2025-01-01 00:00:00.000000', 'suspended'=>0,
            'per_hour_limit'=>20, 'daily_limit'=>50, 'monthly_limit'=>1000, 'per_patient_daily_limit'=>3,
        ];
        public string $stamp = '2026-01-01 12:00:00.000001';
        public string $failure = '';
        private ?int $locked = null;
        private ?array $pending = null;
        private ?array $row = null;

        public function transBegin(): bool { return ++$this->transDepth === 1; }
        public function transStatus(): bool { return $this->healthy && $this->failure !== 'status'; }
        public function transRollback(): bool
        {
            if ($this->failure === 'rollback') {
                return false;
            }
            $this->pending = $this->locked = null;
            $this->transDepth--;
            return true;
        }
        public function transCommit(): bool
        {
            if ($this->failure === 'commit') {
                return false;
            }
            $this->calls[] = $this->pending;
            $this->transRollback();
            if ($this->failure === 'uncertain') {
                throw new RuntimeException('lost acknowledgement');
            }
            return true;
        }
        public function affectedRows(): int { return $this->failure === 'affected' ? 0 : 1; }
        public function getRowArray(): ?array { return $this->row; }
        public function query(string $sql, array $args = []): self
        {
            check($this->transDepth === 1, 'owned transaction');
            if (str_contains($sql, 'whatsapp_tenant_policies WHERE clinic_id = ? FOR UPDATE')) {
                check($this->identityClinic === $args[0], 'clinic locked before policy');
                $this->locked = $args[0];
                if ($this->duringPolicyLock) {
                    ($this->duringPolicyLock)();
                }
                $this->row = $this->policy;
            } elseif (str_contains($sql, 'UTC_TIMESTAMP(6)')) {
                check($this->locked !== null, 'clock after lock');
                $this->row = ['admitted_at'=>$this->stamp];
            } elseif (str_contains($sql, 'FROM whatsapp_provider_calls WHERE clinic_id = ? AND admitted_at > ?')) {
                if (in_array($this->failure, ['storage', 'rollback'], true)) {
                    $this->healthy = false;
                    throw new RuntimeException('offline storage unavailable');
                }
                [$hour, $day, $patientDay, $patient, $clinic, $month] = $args;
                check($clinic === $this->locked && $day === $patientDay, 'locked clinic and patient window');
                $this->row = ['per_hour_limit'=>0, 'daily_limit'=>0, 'monthly_limit'=>0, 'per_patient_daily_limit'=>0];
                foreach ($this->calls as [$owner, $id, $at]) {
                    if ($owner !== $clinic || $at <= $month) {
                        continue;
                    }
                    $this->row['monthly_limit']++;
                    $this->row['daily_limit'] += $at > $day;
                    $this->row['per_hour_limit'] += $at > $hour;
                    $this->row['per_patient_daily_limit'] += $at > $day && $patient === $id;
                }
            } else {
                check(str_starts_with($sql, 'INSERT INTO whatsapp_provider_calls') && $args[0] === $this->locked
                    && $args[2] === $this->stamp, 'insert under lock');
                $this->pending = $args;
            }
            return $this;
        }
    }

    function resetFixture(): void
    {
        global $ledger, $http, $driver, $configured, $stop;
        $GLOBALS['connections'] = [];
        $GLOBALS['contact'] = ['wa_number'=>'+0000000001', 'bsuid'=>'offline_subject', 'parent_bsuid'=>'offline_parent'];
        $ledger = new Ledger();
        $http = new CURLRequest();
        $driver = new WhatsAppDriver(new OfflineClient($http));
        $configured = true;
        $stop = false;
    }
    function send(?int $patient = 9, int $clinic = 1, string $payload = '{"message":"test"}'): array
    {
        global $driver;
        $GLOBALS['owner'] = $clinic;
        return $driver->send([
            'recipient_type'=>$patient === null ? 'external' : 'patient', 'recipient_id'=>$patient,
            'recipient_address'=>'offline_external', 'payload_json'=>$payload,
        ], $clinic, ['config'=>['phone_number_id'=>'local', 'patient_id'=>88]]);
    }
    function denied(array $result, string $reason = WhatsAppCallQuota::EXCEEDED): bool
    {
        return $result['notification_status'] === 'blocked' && $result['failure_reason'] === $reason
            && !$result['retryable'];
    }

    resetFixture();
    $unapproved = (new WhatsAppClient($http))->sendText(1, ['phone_number_id'=>'local'], $contact, 'test', 9);
    check($unapproved['local_refusal'] === 'WA_PATIENT_AUTHORITY_REQUIRED' && !$http->posts && !$ledger->calls, 'patient lane closed');
    check(denied(send(null, 1, '{"message":"test","control_plane_test":true}'), 'WA_SENDER_CHANGED')
        && !$http->posts, 'old test cannot be sent from a different number');
    check(send(null, 1, json_encode(['message'=>'test', 'control_plane_test'=>true,
        'reviewed_sender'=>hash('sha256', 'local')]))['notification_status'] === 'sent', 'marked test');
    resetFixture();
    $http->responses = [200, 200, 429];
    check(send()['notification_status'] === 'sent', 'first');
    $ledger->stamp = '2026-01-01 12:01:00.000001';
    check(send(9, 1, '{"template_name":"offline","patient_id":88}')['notification_status'] === 'sent', 'template');
    check(send()['attempt_status'] === 'rate_limited', 'provider limit');
    check(denied(send()) && count($ledger->calls) === 3 && $http->posts === 3, 'retry blocked');
    check(send(10)['notification_status'] === 'sent' && send(9, 2)['notification_status'] === 'sent', 'isolation');
    $ledger->stamp = '2026-01-02 12:00:00.000000';
    check(denied(send()), 'one microsecond early');
    $ledger->stamp = '2026-01-02 12:00:00.000001';
    check(send()['notification_status'] === 'sent', 'oldest expired');

    foreach (['per_hour_limit'=>'01 13', 'daily_limit'=>'02 12', 'monthly_limit'=>'31 12'] as $limit => $end) {
        resetFixture();
        $ledger->policy[$limit] = 1;
        check(send(null)['notification_status'] === 'sent' && $ledger->calls[0][1] === null, 'external');
        $ledger->stamp = "2026-01-$end:00:00.000000";
        check(denied(send()) && $http->posts === 1, $limit);
        $ledger->stamp = "2026-01-$end:00:00.000001";
        check(send()['notification_status'] === 'sent', "$limit boundary");
    }

    resetFixture();
    $http->responses = [100, 200, 100];
    check(send()['error_code'] === '100' && $http->posts === 1 && count($ledger->calls) === 1, 'no alternate sender');
    $ambiguous = true;
    check(send()['error_code'] === 'WA_SENDER_UNVERIFIED' && $http->posts === 1, 'ambiguous sender');
    $ambiguous = false;

    foreach ([
        'number' => static fn() => $GLOBALS['contact']['wa_number'] = '+0000000002',
        'account' => static fn() => $GLOBALS['contact']['bsuid'] = null,
        'parent' => static fn() => $GLOBALS['contact']['parent_bsuid'] = 'other_parent',
        'removed' => static fn() => $GLOBALS['contact'] = null,
        'STOP' => static fn() => $GLOBALS['stop'] = true,
    ] as $case => $change) {
        $reason = $case === 'STOP' ? 'WHATSAPP_RECIPIENT_OPTOUT' : 'WHATSAPP_RECIPIENT_CHANGED';
        resetFixture();
        $http->responses = [100, 200];
        $http->duringPost = $change;
        check(send(9, 1, '{"template_name":"offline"}')['error_code'] === '100'
            && $http->posts === 1 && count($ledger->calls) === 1, "single attempt after $case");
        resetFixture();
        $ledger->duringPolicyLock = $change;
        check(denied(send(), $reason) && !$http->posts && !$ledger->calls, "refused first POST after $case");
    }
    resetFixture();
    $http->responses = [100, 200];
    $http->duringPost = static fn() => $GLOBALS['stop'] = true;
    check(send(null)['error_code'] === '100' && denied(send(null), 'WHATSAPP_RECIPIENT_OPTOUT') && $http->posts === 1
        && count($ledger->calls) === 1, 'external withdrawal before fallback');
    resetFixture();
    $http->responses = [100, 200];
    $ledger->failure = 'withdrawal';
    $failedLookup = send();
    check(denied($failedLookup, WhatsAppCallQuota::UNAVAILABLE) && !$http->posts
        && !$ledger->calls && $failedLookup['error_message'] === 'WhatsApp call not admitted.',
        'private withdrawal lookup failure');
    resetFixture();
    $http->responses = [100, 200];
    $contact = ['bsuid'=>'offline_subject'];
    $recipient = ['bsuid'=>&$contact['bsuid']];
    $ledger->duringPolicyLock = static fn() => $GLOBALS['contact']['bsuid'] = 'changed';
    $result = (new OfflineClient($http))->sendText(1, ['phone_number_id'=>'local'], $recipient, 'offline', 9);
    check(($result['local_refusal'] ?? null) === 'WHATSAPP_RECIPIENT_CHANGED'
        && !$http->posts && !$ledger->calls, 'pin original identifier by value');
    resetFixture();
    $http->responses = [500, 0, 200];
    check(send()['retryable'], 'server rejection');
    $uncertain = send();
    check(!$uncertain['retryable'] && $uncertain['error_code'] === 'WA_OUTCOME_UNKNOWN'
        && !str_contains($uncertain['error_message'], 'offline failure'), 'hold uncertain POST');
    check(send()['notification_status'] === 'sent' && denied(send()) && $http->posts === 3, 'retries charged');

    resetFixture();
    $ledger->policy['per_hour_limit'] = 1;
    $http->duringPost = static function () { check(denied(send(10)), 'competing admission'); };
    check(send()['notification_status'] === 'sent' && $http->posts === 1, 'unlocked transport');

    resetFixture();
    $client = new OfflineClient($http);
    $recipient = ['bsuid'=>'offline_subject'];
    check($client->sendText(1, [], $recipient, 'offline', 9)['error_code'] === 'WA_PHONE_NUMBER_ID_MISSING', 'no default');
    check($client->sendText(1, ['phone_number_id'=>'local'], $recipient, 'offline')['local_refusal'] === WhatsAppCallQuota::UNAVAILABLE, 'missing scope');
    check($client->sendText(1, ['phone_number_id'=>'local'], $recipient, "\xff", 9)['error_code'] === 'WA_INVALID_PAYLOAD', 'encoding');
    check($client->sendTemplate(1, [], $recipient, '')['error_code'] === 'WA_TEMPLATE_NAME_MISSING', 'template name');
    $stop = true;
    check(denied(send(), 'WHATSAPP_RECIPIENT_OPTOUT'), 'STOP');
    $stop = false;
    check(send(9, 1, '{}')['error_code'] === 'WA_MESSAGE_BODY_MISSING', 'missing body');
    check(send(0)['notification_status'] === 'blocked', 'missing patient');
    $configured = false;
    check(send()['error_code'] === 'WA_ACCESS_TOKEN_MISSING', 'configuration');
    $configured = true;
    foreach (['status', 'storage', 'affected', 'commit'] as $failure) {
        $ledger->failure = $failure;
        check(denied(send(), WhatsAppCallQuota::UNAVAILABLE) && !$ledger->transDepth, $failure);
    }
    $ledger->failure = '';
    $ledger->transDepth = 1;
    check(denied(send(), WhatsAppCallQuota::UNAVAILABLE) && $ledger->transDepth === 1, 'outer transaction');
    $ledger->transDepth = 0;
    $ledger->policy['suspended'] = 1;
    check(denied(send(), 'WHATSAPP_TENANT_SUSPENDED'), 'late suspension');
    $ledger->policy['suspended'] = 0;
    foreach ([true, 2.5, '1e2', [], null] as $invalid) {
        $ledger->policy['daily_limit'] = $invalid;
        check(denied(send(), WhatsAppCallQuota::UNAVAILABLE), 'malformed policy limit');
    }
    $ledger->policy['daily_limit'] = 0;
    check(denied(send(), WhatsAppCallQuota::UNAVAILABLE), 'invalid limit');
    $ledger->policy['daily_limit'] = 50;
    foreach ([null, '0000-00-00 00:00:00.000000', '2027-01-01 00:00:00.000000'] as $marker) {
        $ledger->policy['quota_history_verified_at'] = $marker;
        check(denied(send(), WhatsAppCallQuota::UNAVAILABLE), 'unverified history');
    }
    $ledger->policy = null;
    check(denied(send(), WhatsAppCallQuota::UNAVAILABLE), 'missing policy');
    check(!$http->posts && !$ledger->calls, 'no local charges');
    foreach (['storage', 'rollback', 'uncertain', 'close'] as $fault) {
        resetFixture();
        $ledger->failure = $fault;
        $reserved = in_array($fault, ['uncertain', 'close'], true) ? 1 : 0;
        check(denied(send(), WhatsAppCallQuota::UNAVAILABLE) && !$http->posts
            && count($ledger->calls) === $reserved && count($connections) === 1
            && $connections[0]->closes === 1 && !$ledger->closes && $ledger->healthy, $fault);
        if ($fault === 'storage') {
            check(!$connections[0]->transDepth && !$connections[0]->transStatus(), 'sticky rollback');
            $ledger->failure = '';
            check(send(10, 2)['notification_status'] === 'sent' && $http->posts === 1
                && count($connections) === 2 && $connections[1]->closes === 1
                && $ledger->calls[0][0] === 2 && !$connections[0]->transStatus(), 'independent next admission');
        }
    }
    resetFixture();
    $ledger->failure = 'alias';
    check(denied(send(), WhatsAppCallQuota::UNAVAILABLE) && !$ledger->closes, 'caller never owned');
    $ledger->failure = '';
    $ledger->healthy = false;
    check(denied(send(), WhatsAppCallQuota::UNAVAILABLE) && !$ledger->healthy
        && !$ledger->closes && !$connections && !$http->posts, 'preserve caller failure');
    echo "Offline WhatsApp call quota passed\n";
}
