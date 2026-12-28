<?php

declare(strict_types=1);

// Synthetic signed requests in-process. No bootstrap, network or database.
namespace CodeIgniter {
    class Model
    {
        public $db;
        private static ?Database\BaseConnection $connection = null;
        public static \App\Services\WhatsAppStaffStore $store;
        public static array $rows = [];
        public static string $activeKey = '';
        public static int $sequence = 0;
        public function getInsertID(): int { return self::$rows[self::$activeKey]['id']; }
        public static string $failure = '';
        private array $key = [];

        public function __construct() { $this->db = self::$connection ?? $this; }
        public static function useJournal(Database\BaseConnection $db): void
        {
            self::$connection = $db;
            $db->events =& self::$rows;
            self::$store = new \App\Services\WhatsAppStaffStore($db);
        }
        public function error(): array { return ['code' => self::$failure === 'silent' ? 1205 : 1062]; }
        public function insert(array $row, bool $returnID): bool
        {
            $key = $row['provider_event_id'] . '/' . $row['event_type'];
            if (self::$failure === 'throw') {
                throw new \RuntimeException('private fixture', 1205);
            }
            if (isset(self::$rows[$key]) && self::$failure === 'duplicate') {
                throw new \RuntimeException('private fixture', 1062);
            }
            if (isset(self::$rows[$key]) || self::$failure === 'silent') {
                if (self::$connection?->transDepth) self::$connection->valid = false;
                return false;
            }
            self::$activeKey = $key;
            self::$rows[$key] = ['id' => ++self::$sequence] + $row;
            return true;
        }
        public function where($field, $value): static { $this->key[$field] = $value; return $this; }
        public static ?string $sender = null;
        public function first(): ?array {
            $key = $this->key['secret_key'];
            \check(in_array($key, ['wa_app_secret','wa_phone_number_id'], true), 'synthetic secret');
            $value = $key === 'wa_app_secret' ? 'offline' : self::$sender;
            return $value === null ? null : ['secret_encrypted'=>base64_encode($value)];
        }
        public function set(...$args): static { return $this; }
        public function update(): void
        {
            $key = $this->key['provider_event_id'] . '/' . $this->key['event_type'];
            \check(isset(self::$rows[$key]) && self::$rows[$key]['processed_at'] === null, 'single processing');
            self::$rows[$key]['processed_at'] = 'done';
        }
    }
}
namespace Config {
    class Services {
        public static function encrypter(): self { return new self(); }
        public function decrypt(string $value): string {
            if ($value === 'broken') { throw new \RuntimeException('private fixture'); }
            return $value;
        }
    }
}
namespace App\Models {
    class NotificationModel
    {
        public static array $updates = [];
        public function withoutTenantScope(): static { return $this; }
        public function where(...$args): static { return $this; }
        public function whereNotIn(...$args): static { return $this; }
        public function first(): array {
            return ['id'=>41, 'clinic_id'=>7, 'channel_type'=>'whatsapp',
                'recipient_type'=>'patient', 'recipient_id'=>124, 'status'=>'sent'];
        }
        public function update($id, $row): bool {
            self::$updates[] = [$id, $row['status']];
            return true;
        }
    }
    class NotificationAttemptModel
    {
        public function withoutTenantScope(): static { return $this; }
        public function where(...$args): static { return $this; }
        public static int $receiptQueries = 0;
        public function findAll(...$args): array { self::$receiptQueries++; return []; }
    }
    class TenantAwareModel extends NotificationAttemptModel
    {
        public static array $configs = [7 => ['phone_number_id'=>'fixture']];
        public function where(...$args): static {
            \check($args === ['channel_type','whatsapp'], 'channel filter');
            return $this;
        }
        public function findAll(...$args): array {
            $rows = [];
            foreach (self::$configs as $id => $config) {
                $rows[$id] = ['clinic_id'=>$id, 'config_encrypted'=>is_array($config)
                    ? base64_encode(json_encode($config, JSON_THROW_ON_ERROR)) : $config];
            }
            return $rows;
        }
        public function first(): never { throw new \LogicException('Unexpected channel reload'); }
    }
    class PatientWhatsAppModel extends NotificationAttemptModel
    {
        public static array $matches = [];
        public static array $updates = [];
        public static array $lookups = [];
        public static ?array $patients = null;
        private ?int $locked = null;
        public function withIdentityLock(int $clinic, callable $write): mixed {
            \check($clinic > 0 && !$this->locked, 'contact lock order');
            if (\CodeIgniter\Model::$failure === 'identity-lock') throw new \RuntimeException('busy');
            $this->locked = $clinic;
            try { return $write(); } finally { $this->locked = null; }
        }
        public function updateMatchedIdentity(array $matched, array $fields): bool {
            $id = $matched['id'];
            \check($this->locked === $matched['clinic_id'], 'patient update clinic');
            if (self::$patients === null) {
                self::$updates[] = [$id, $fields];
                return true;
            }
            foreach (self::$patients as $index => $patient) {
                if ($patient['id'] !== $id) continue;
                foreach (['clinic_id','patient_id','wa_number','bsuid','parent_bsuid'] as $key) {
                    if (($patient[$key] ?? null) !== $matched[$key]) return false;
                }
                self::$updates[] = [$id, $fields];
                self::$patients[$index] = $fields + $patient;
                return true;
            }
            return false;
        }
        public function lockedIdentityMatches(int $clinic, array $criteria): array {
            \check($clinic === $this->locked, 'tenant predicate within contact lock');
            self::$lookups[] = $clinic;
            $matches = self::$matches;
            if (self::$patients !== null) {
                $matches = [];
                foreach (self::$patients as $patient) {
                    if ($patient['clinic_id'] !== $clinic) continue;
                    foreach ($criteria as $field => $values) {
                        if (in_array($patient[$field] ?? null, $values, true)) {
                            $matches[] = $patient;
                            break;
                        }
                    }
                }
            }
            return array_map(static fn($row) => $row + ['clinic_id'=>$clinic, 'wa_number'=>null, 'bsuid'=>null,
                'parent_bsuid'=>null], array_slice($matches, 0, 2));
        }
    }
    class WhatsAppOptoutModel extends NotificationAttemptModel
    {
        public static array $records = [];
        public function first() { return null; }
        public function insert($row): bool {
            if (\CodeIgniter\Model::$failure === 'withdrawal') return false;
            self::$records[] = $row;
            return true;
        }
    }
}
namespace App\Controllers {
    class BaseController
    {
        public $request, $response;
        public int $code = 0;
        public string $body;
        public function getBody(): string { return $this->body; }
        public ?string $signedBody = null;
        public function getHeaderLine($key): string {
            \check($key === 'X-Hub-Signature-256', 'signature header');
            return 'sha256=' . hash_hmac('sha256', $this->signedBody ?? $this->body, 'offline');
        }
        public function setStatusCode($code): static { $this->code = $code; return $this; }
        public function setJSON($data): array { return $data; }
    }
}
namespace {
    use CodeIgniter\Model;
    use App\Models\WhatsAppOptoutModel;
    use App\Models\ClinicNotificationChannelModel;
    use App\Models\PatientWhatsAppModel;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    require __DIR__ . '/../../app/Services/WhatsAppOptOutText.php';
    require __DIR__ . '/../../app/Services/ClinicalWriteTransaction.php';
    require_once __DIR__ . '/../_support/fixtures/WhatsAppStaffConnection.php';
    require_once __DIR__ . '/../../app/Services/WhatsAppStaffStore.php';
    require __DIR__ . '/../../app/Models/PlatformSecretModel.php';
    require __DIR__ . '/../../app/Models/ClinicNotificationChannelModel.php';
    require __DIR__ . '/../../app/Services/WhatsAppClient.php';
    require __DIR__ . '/../../app/Models/WhatsAppDeliveryEventModel.php';
    require __DIR__ . '/../../app/Controllers/Webhooks/WhatsAppWebhook.php';

    function check(bool $ok, string $label): void
    {
        if (!$ok) {
            throw new RuntimeException($label);
        }
    }
    function log_message(...$args): void { $GLOBALS['logs'][] = $args; }

    $controller = new App\Controllers\Webhooks\WhatsAppWebhook();
    $controller->request = $controller->response = $controller;
    $metadata = ['phone_number_id'=>'fixture'];
    $sent = ['id'=>'same', 'status'=>'sent'];
    $stop = ['id'=>'same', 'type'=>'text', 'from'=>'0007', 'text'=>['body'=>' STOP ']];
    $controller->body = json_encode(['entry'=>[
        ['changes'=>[['field'=>'messages', 'value'=>[
            'metadata'=>$metadata, 'statuses'=>[$sent, $sent, ['id'=>'same','status'=>'read']],
            'messages'=>[$stop, $stop],
        ]]]],
        ['changes'=>[['field'=>'user_id_update', 'value'=>['metadata'=>$metadata,'user_id_update'=>['wa_id'=>'0007']]]]],
    ]], JSON_THROW_ON_ERROR);

    foreach (['silent', 'throw'] as Model::$failure) {
        $response = $controller->events();
        check($controller->code === 503 && $response === ['error'=>'WEBHOOK_JOURNAL_UNAVAILABLE']
            && !Model::$rows && !WhatsAppOptoutModel::$records, 'failed journal');
    }
    check($logs === array_fill(0, 2, ['error','WHATSAPP_WEBHOOK_JOURNAL_FAILED']), 'private diagnostics');
    Model::$failure = '';
    // Continue with the transaction double for journal, withdrawal and replay cases.
    $batch = $controller->body;
    Model::useJournal($journal = new CodeIgniter\Database\BaseConnection());
    $controller = new App\Controllers\Webhooks\WhatsAppWebhook();
    $controller->request = $controller->response = $controller;
    $controller->body = $batch;
    $summary = $controller->events()['summary'];
    check($controller->code === 200 && $summary['journaled'] === 4 && $summary['duplicates'] === 2
        && $summary['processed'] === 4 && !$summary['errors'] && $summary['optouts_created'] === 1, 'mixed batch');
    $original = Model::$rows;
    foreach ($original as $row) {
        $data = json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
        check(!isset($data['entry']) && !isset($data['change']), 'no repeated batch');
        if ($row['event_type'] !== 'message:text') {
            check(!str_contains($row['payload_json'], 'STOP'), 'no sibling text');
        }
    }
    check(App\Services\WhatsAppOptOutText::matches('ما تبعتولي رسائل')
        && !App\Services\WhatsAppOptOutText::matches('ألغي الموعد'), 'message objection versus booking request');
    $withdrawal = json_decode($original['same/message:text']['payload_json'], true);
    check(($withdrawal['withdrawal_requested'] ?? null) === true && !isset($withdrawal['message']['text']), 'minimal STOP marker');
    check(count($original) === 4 && isset($original['same/status:sent'], $original['same/status:read'],
        $original['same/message:text']) && in_array('identity:user_id_update', array_column($original, 'event_type'), true),
        'composite keys');
    foreach (['', 'duplicate'] as Model::$failure) {
        $summary = $controller->events()['summary'];
        check($summary['duplicates'] === 6 && !$summary['processed'] && $original === Model::$rows, 'exact replay');
    }
    check(count(WhatsAppOptoutModel::$records) === 1 && WhatsAppOptoutModel::$records[0]['clinic_id'] === 7
        && WhatsAppOptoutModel::$records[0]['wa_number'] === '0007', 'single scoped STOP');
    Model::$failure = '';
    $logs = PatientWhatsAppModel::$lookups = [];
    $inbound = static function ($id, $metadata, $body = ' STOP ') use ($controller) {
        $value = ['metadata'=>$metadata, 'messages'=>[[
            'id'=>$id, 'type'=>'text', 'from'=>'009876', 'text'=>['body'=>$body],
        ]]];
        $controller->body = json_encode(['entry'=>[['changes'=>[['field'=>'messages','value'=>$value]]]]], JSON_THROW_ON_ERROR);
        $reply = $controller->events();
        check($controller->code === 200 && !$reply['summary']['errors'], 'handled inbound');
        check(!preg_match('/009876|fixture|STOP|unsubscribe|توقف|الاشتراك/iu', json_encode([$reply,$GLOBALS['logs']], JSON_UNESCAPED_UNICODE)), 'private reply and logs');
        return $reply['summary'];
    };
    ClinicNotificationChannelModel::$configs = [
        7 => ['wa_phone_number_id'=>'fixture'], 8 => ['whatsapp_phone_number_id'=>'fixture'],
    ];
    foreach (['missing'=>[], 'unknown'=>['phone_number_id'=>'other'], 'shared'=>$metadata] as $id=>$input) {
        check(!$inbound($id, $input)['optouts_created'], 'unresolved owner');
    }
    check(!PatientWhatsAppModel::$lookups && count(WhatsAppOptoutModel::$records) === 1, 'no tenant effects');
    ClinicNotificationChannelModel::$configs[7] = ['phone_number_id'=>'other'];
    check($inbound('shared', $metadata)['duplicates'] === 1, 'recovery does not reroute journaled STOP');
    PatientWhatsAppModel::$matches = [['patient_id'=>91],['patient_id'=>92]];
    check($inbound('fresh', $metadata, ' UnSubscribe ')['optouts_created'] === 1, 'unique owner');
    $record = WhatsAppOptoutModel::$records[1];
    check(PatientWhatsAppModel::$lookups === [8] && $record['clinic_id'] === 8
        && $record['wa_number'] === '009876' && $record['patient_id'] === null, 'address only for ambiguous patient');
    check(!$inbound('ordinary', $metadata, 'appointment')['optouts_created']
        && count(WhatsAppOptoutModel::$records) === 2, 'ordinary message');
    check(!str_contains(Model::$rows['ordinary/message:text']['payload_json'], 'appointment'), 'omit conversation');
    PatientWhatsAppModel::$matches = [];
    $alias = ['phone_number_id'=>'  ', 'wa_phone_number_id'=>'', 'whatsapp_phone_number_id'=>'fixture'];
    $direct = ['phone_number_id'=>'fixture'];
    $implicit = ['message_templates'=>['a'=>'b']];
    $distinct = ['phone_number_id'=>'other'];
    Model::$sender = ' fixture ';
    $cases = [
        [7=>$direct, 8=>$implicit], [8=>$implicit, 7=>$direct],
        [7=>$direct, 8=>$distinct], [8=>$distinct, 7=>$direct],
        [7=>$implicit],
        [7=>['phone_number_id'=>'fixture', 'wa_phone_number_id'=>'other']],
        [7=>['phone_number_id'=>['fixture']]],
        [7=>$alias, 8=>$direct], [8=>$direct, 7=>$alias],
        [7=>['phone_number_id'=>'', 'wa_phone_number_id'=>'fixture'], 8=>$direct],
        [8=>$direct, 7=>['phone_number_id'=>'', 'wa_phone_number_id'=>'fixture']],
        [7=>base64_encode('broken'), 8=>$direct], [8=>$direct, 7=>base64_encode('bad-json')],
        [7=>'invalid!', 8=>$direct],
    ];
    foreach ($cases as $index => $configs) {
        ClinicNotificationChannelModel::$configs = $configs;
        PatientWhatsAppModel::$lookups = [];
        \App\Models\NotificationAttemptModel::$receiptQueries = 0;
        $id = 'unresolved-' . $index;
        $controller->body = json_encode(['entry'=>[['changes'=>[
            ['field'=>'messages','value'=>['metadata'=>$metadata,
                'statuses'=>[['id'=>$id,'status'=>'read']], 'messages'=>[['id'=>$id] + $stop]]],
            ['field'=>'user_id_update','value'=>['metadata'=>$metadata,'user_id_update'=>['wa_id'=>'009876'.$index]]],
        ]]]], JSON_THROW_ON_ERROR);
        $summary = $controller->events()['summary'];
        check($summary['journaled'] === 3 && !$summary['errors'] && !$summary['optouts_created']
            && !PatientWhatsAppModel::$lookups && !\App\Models\NotificationAttemptModel::$receiptQueries
            && count(WhatsAppOptoutModel::$records) === 2, 'unsafe attribution ' . $index);
    }
    ClinicNotificationChannelModel::$configs = [7=>$alias, 8=>null, 9=>''];
    check($inbound('unique-alias', $metadata)['optouts_created'] === 1
        && WhatsAppOptoutModel::$records[2]['clinic_id'] === 7, 'unique fallback with absent configs');
    check(PatientWhatsAppModel::$lookups === [7], 'unique alias scoped patient lookup');
    ClinicNotificationChannelModel::$configs = [7=>$direct, 8=>$distinct];
    foreach (['broken', '', '   '] as $i => $value) {
        Model::$sender = $value;
        check(!$inbound('unreadable'.$i, $metadata)['optouts_created'], 'unknown platform sender');
    }
    Model::$sender = null;
    check($inbound('absent', $metadata)['optouts_created'] === 1, 'absent platform sender');
    Model::$sender = 'other';
    check($inbound('distinct', $metadata)['optouts_created'] === 1, 'unique non-platform sender');
    foreach (['توقف', ' إلغاء الاشتراك ', 'الغاء  الاشتراك', 'ما تبعتولي رسائل'] as $i => $phrase) {
        $before = count(WhatsAppOptoutModel::$records);
        check($inbound('ar-stop-'.$i, $metadata, $phrase)['optouts_created'] === 1, 'Arabic withdrawal');
        check($inbound('ar-stop-'.$i, $metadata, $phrase)['duplicates'] === 1, 'Arabic replay');
        check(count(WhatsAppOptoutModel::$records) === $before + 1
            && WhatsAppOptoutModel::$records[$before]['clinic_id'] === 7, 'Arabic clinic attribution');
    }
    check(!$inbound('ar-other', $metadata, 'متى يتوقف الألم؟')['optouts_created'], 'ordinary Arabic message');
    ClinicNotificationChannelModel::$configs[8] = $direct;
    $lookups = PatientWhatsAppModel::$lookups;
    check(!$inbound('ar-shared', $metadata, 'توقف')['optouts_created']
        && PatientWhatsAppModel::$lookups === $lookups, 'no ambiguous Arabic attribution');
    check(!str_contains(json_encode($logs), 'private fixture'), 'no decryption details');
    ClinicNotificationChannelModel::$configs[8] = $distinct;
    $one = ['wa_id'=>'00111', 'user_id'=>'first', 'parent_user_id'=>'parent-a'];
    $two = ['wa_id'=>'+00222', 'user_id'=>'second', 'parent_user_id'=>'parent-b'];
    foreach ([[$one, $two], [$two, $one], [$one], [$one, $two, $two]] as $index => $contacts) {
        $value = ['metadata'=>$direct, 'contacts'=>$contacts, 'messages'=>[
            ['id'=>"batch-a-$index", 'from'=>'00111', 'type'=>'text', 'text'=>['body'=>'STOP']],
            ['id'=>"batch-b-$index", 'from'=>'00222', 'type'=>'text', 'text'=>['body'=>'توقف']],
            ['id'=>"batch-c-$index", 'type'=>'text', 'text'=>['body'=>'STOP']],
        ]];
        $controller->body = json_encode(['entry'=>[['changes'=>[['field'=>'messages','value'=>$value]]]]], JSON_THROW_ON_ERROR);
        $before = count(WhatsAppOptoutModel::$records);
        $result = $controller->events()['summary'];
        $added = array_slice(WhatsAppOptoutModel::$records, $before);
        check(!str_contains(Model::$rows["batch-a-$index/message:text"]['payload_json'], 'second')
            && !str_contains(Model::$rows["batch-b-$index/message:text"]['payload_json'], 'first'), 'omit unrelated contacts');
        check(array_column($added, 'bsuid') === ['first', $index < 2 ? 'second' : null], 'batch subject attribution');
        check(array_column($added, 'parent_bsuid') === ['parent-a', $index < 2 ? 'parent-b' : null], 'batch parent attribution');
        check(!$result['errors'] && array_column($added, 'wa_number') === ['00111','00222'], 'no borrowed sender');
        check($controller->events()['summary']['duplicates'] === 3
            && count(WhatsAppOptoutModel::$records) === $before + 2, 'batch replay');
    }
    $value['contacts'] = [$two];
    $value['messages'] = [['id'=>'only-contact', 'type'=>'text', 'text'=>['body'=>'STOP']]];
    $controller->body = json_encode(['entry'=>[['changes'=>[['field'=>'messages','value'=>$value]]]]], JSON_THROW_ON_ERROR);
    check($controller->events()['summary']['optouts_created'] === 1
        && end(WhatsAppOptoutModel::$records)['bsuid'] === 'second', 'single contact withdrawal preserved');
    $snapshot = new ReflectionMethod($controller, 'extractIdentitySnapshot');
    foreach ([[$one, $two], [$two, $one], [$one], [$two, $two], []] as $i => $contacts) {
        $identity = $snapshot->invoke($controller, ['contacts'=>$contacts, 'status'=>['recipient_id'=>'00222']]);
        check($identity['wa_number'] === '00222' && $identity['bsuid'] === ($i < 2 ? 'second' : null)
            && $identity['parent_bsuid'] === ($i < 2 ? 'parent-b' : null), 'status recipient attribution');
        $unknown = $snapshot->invoke($controller, ['contacts'=>$contacts, 'status'=>['status'=>'read']]);
        check(!array_filter($unknown), 'recipientless receipt cannot borrow contact');
    }
    $value['messages'] = [['id'=>'audio-with-text', 'from'=>'00222', 'type'=>'audio', 'text'=>['body'=>'STOP']]];
    $controller->body = json_encode(['entry'=>[['changes'=>[['field'=>'messages','value'=>$value]]]]], JSON_THROW_ON_ERROR);
    $before = count(WhatsAppOptoutModel::$records);
    $result = $controller->events()['summary'];
    check($result['processed'] === 1 && !$result['errors'] && !$result['optouts_created']
        && count(WhatsAppOptoutModel::$records) === $before, 'non-text event cannot issue withdrawal command');
    foreach (['user_id'=>'bsuid', 'parent_user_id'=>'parent_bsuid'] as $incoming=>$stored) {
        PatientWhatsAppModel::$patients = [['clinic_id'=>7, 'id'=>104, 'patient_id'=>124, $stored=>'synthetic-only']];
        $message = ['id'=>'id-only-'.$incoming, 'type'=>'text', $incoming=>'synthetic-only', 'text'=>['body'=>'STOP']];
        $change = ['field'=>'messages', 'value'=>['metadata'=>$direct, 'messages'=>[$message]]];
        $controller->body = json_encode(['entry'=>[['changes'=>[$change]]]], JSON_THROW_ON_ERROR);
        $before = count(WhatsAppOptoutModel::$records);
        check($controller->events()['summary']['optouts_created'] === 1, 'identifier-only withdrawal');
        $identifierStop = end(WhatsAppOptoutModel::$records);
        check($identifierStop['patient_id'] === 124 && $identifierStop['wa_number'] === null && $identifierStop[$stored] === 'synthetic-only',
            'identifier-only patient attribution');
        check($controller->events()['summary']['duplicates'] === 1 && count(WhatsAppOptoutModel::$records) === $before + 1,
            'identifier-only replay');
    }
    // A unique contact can also be the only signed source of an identifier.
    foreach (['user_id'=>'bsuid', 'parent_user_id'=>'parent_bsuid'] as $incoming=>$stored) {
        PatientWhatsAppModel::$patients = [['clinic_id'=>7, 'id'=>104, 'patient_id'=>124, $stored=>'only-in-contact']];
        $message = ['id'=>'contact-only-'.$incoming, 'type'=>'text', 'text'=>['body'=>'STOP']];
        $change = ['field'=>'messages', 'value'=>['metadata'=>$direct, 'messages'=>[$message],
            'contacts'=>[[$incoming=>'only-in-contact']]]];
        $controller->body = json_encode(['entry'=>[['changes'=>[$change]]]], JSON_THROW_ON_ERROR);
        check($controller->events()['summary']['optouts_created'] === 1, 'contact identifier withdrawal');
        $stopRow = end(WhatsAppOptoutModel::$records);
        check($stopRow['patient_id'] === 124 && $stopRow['wa_number'] === null && $stopRow[$stored] === 'only-in-contact',
            'patient attributed by sole contact identifier');
    }

    $receipt = new ReflectionMethod($controller, 'applyParentNotificationWebhookStatus');
    $original = ['clinic_id'=>7, 'id'=>104, 'patient_id'=>124, 'wa_number'=>'0007',
        'resolution_status'=>'pending', 'updated_at'=>'2026-12-18 10:05:00'];
    PatientWhatsAppModel::$patients = [$original];
    $identity = ['wa_number'=>'0007', 'bsuid'=>'from-an-earlier-registration'];
    $receipt->invoke($controller, 7, 41, 'delivered', null, 123, 'original', $identity, '2026-12-18 15:00:00');
    check(PatientWhatsAppModel::$patients === [$original], 'local 10:05 can follow 15:00 UTC on re-registration');
    Model::$failure = 'identity-lock';
    $receipt->invoke($controller, 7, 41, 'read', null, 123, 'original', $identity, '2026-12-20 15:00:00');
    check(\App\Models\NotificationModel::$updates === [[41,'delivered'],[41,'read']]
        && PatientWhatsAppModel::$patients === [$original], 'receipt evidence survives an enrichment outage');
    Model::$failure = '';
    $receipt->invoke($controller, 7, 41, 'read', null, 123, 'fresh', ['wa_number'=>'0007','bsuid'=>'current'], '2026-12-20 15:00:00');
    check(PatientWhatsAppModel::$patients[0]['bsuid'] === 'current', 'a strictly earlier registration remains eligible');
    PatientWhatsAppModel::$patients = null;
    foreach (['identity-lock', 'withdrawal'] as $failure) {
        $id = 'retry-stop-'.$failure;
        $change = ['field'=>'messages','value'=>['metadata'=>$direct,'messages'=>[['id'=>$id] + $stop]]];
        $controller->body = json_encode(['entry'=>[['changes'=>[$change]]]], JSON_THROW_ON_ERROR);
        $before = count(WhatsAppOptoutModel::$records);
        Model::$failure = $failure;
        $failed = $controller->events();
        check($controller->code === 503 && $failed === ['error'=>'WEBHOOK_JOURNAL_UNAVAILABLE']
            && !isset(Model::$rows[$id.'/message:text']) && count(WhatsAppOptoutModel::$records) === $before
            && $journal->transDepth === 0 && $journal->transStatus(), 'withdrawal rollback allows retry');
        Model::$failure = '';
        check($controller->events()['summary']['optouts_created'] === 1
            && $controller->events()['summary']['duplicates'] === 1
            && count(WhatsAppOptoutModel::$records) === $before + 1, 'retry records STOP exactly once');
    }
    echo "Offline WhatsApp webhook journal passed\n";

    require __DIR__ . '/../../app/Services/WhatsAppStaffText.php';
    require __DIR__ . '/../_support/fixtures/OfflineStaffLink.php';

    function signedStaffRequest(
        Closure $receive,
        array $message,
        array $metadata,
        bool $tamper = false
    ): array {
        $results = signedBatch($receive, [['metadata' => $metadata, 'messages' => [$message]]], $tamper);
        return reset($results) ?: [];
    }

    function signedBatch(
        Closure $receive,
        array $values,
        bool $tamper = false,
        bool $interrupted = false
    ): array {
        $results = [];
        $controller = new App\Controllers\Webhooks\WhatsAppWebhook(
            static function ($event, ...$args) use ($receive, &$results) {
                $row = Model::$rows[Model::$activeKey];
                check($row['id'] === $event && $row['processed_at'] === null, 'fresh signed row');
                $results[$row['provider_event_id']] = $receive($row, ...$args);
            }, Model::$store
        );
        $controller->request = $controller->response = $controller;
        $changes = array_map(fn ($value) => ['field' => 'messages', 'value' => $value], $values);
        $controller->body = json_encode(['entry' => [['changes' => $changes]]], JSON_THROW_ON_ERROR);
        $controller->signedBody = $tamper ? $controller->body . ' ' : null;
        $before = Model::$rows;
        PatientWhatsAppModel::$lookups = $GLOBALS['logs'] = [];
        $response = $controller->events();
        $fresh = array_diff_key(Model::$rows, $before);
        $diagnostics = json_encode([$response, $GLOBALS['logs']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        check(!preg_match('/009876|001234|005555|fixture|batch-|LINK-|private|staff-id|schedule|help|توقف|مواعيد|مساعدة|STOP|offline/iu', $diagnostics),
            'private acknowledgement and diagnostics');
        if ($tamper) {
            check($controller->code === 403 && $response === ['error' => 'INVALID_SIGNATURE']
                && !$fresh && !$results && !PatientWhatsAppModel::$lookups, 'tampering rejected before journal');
            return [];
        }
        if ($interrupted) {
            check($controller->code === 503 && $response === ['error' => 'WEBHOOK_JOURNAL_UNAVAILABLE']
                && Model::$rows === $before, 'incomplete acceptance rolls back the journal and requests retry');
            return [];
        }
        $summary = $response['summary'];
        check($controller->code === 200 && !$summary['errors'], 'canonical processing');
        $total = array_sum(array_map(fn ($value) => count($value['messages']), $values));
        check($summary['processed'] === count($fresh) && $summary['duplicates'] === $total - count($fresh)
            && !array_diff_key($results, array_column($fresh, 'id', 'provider_event_id')), 'only newly journaled messages processed');
        return $results;
    }

    Model::$sender = null;
    $failedStop = new App\Controllers\Webhooks\WhatsAppWebhook(
        static fn() => throw new RuntimeException('private staff outage'), Model::$store
    );
    $failedStop->request = $failedStop->response = $failedStop;
    $failedStop->body = json_encode(['entry' => [['changes' => [['field' => 'messages', 'value' => [
        'metadata' => $direct, 'messages' => [['id' => 'stop-during-outage'] + $stop],
    ]]]]]], JSON_THROW_ON_ERROR);
    $before = count(WhatsAppOptoutModel::$records);
    $summary = $failedStop->events()['summary'];
    check($failedStop->code === 200 && $summary['errors'] === 1
        && $failedStop->events()['summary']['duplicates'] === 1
        && count(WhatsAppOptoutModel::$records) === $before + 1
        && end(WhatsAppOptoutModel::$records)['wa_number'] === $stop['from'], 'patient STOP survives a staff outage');
    foreach (['en' => ['help', 'schedule today', 'STOP'], 'ar' => ['مساعدة', 'شو مواعيد اليوم؟', 'توقف']]
        as $locale => [$help, $schedule, $withdraw]) {
        ClinicNotificationChannelModel::$configs = [7 => $direct, 8 => $distinct];
        $link = new OfflineStaffLink();
        $link->session = ['verified' => true, 'actor' => 42, 'clinic' => 7];
        $staffRow = ['actor' => 42, 'clinic' => 7, 'sender' => '009876', 'revision' => 1,
            'clinicNow' => new DateTimeImmutable('2026-12-18T12:00:00Z'), 'appointments.view' => true,
            'uniqueStaff' => true, 'clinicSelected' => true, 'activeMember' => true,
            'entitled' => true, 'enabled' => true, 'canReceive' => true];
        $link->directory = [$staffRow];
        $send = static function (string $id, string $body, array $override = [], array $owner = [], bool $tamper = false)
            use (&$link, $locale, $direct): array {
            $message = $override + ['id' => "staff-id-$locale-$id", 'type' => 'text',
                'from' => '009876', 'text' => ['body' => $body]];
            return signedStaffRequest($link->receive(...), $message, $owner ?: $direct, $tamper);
        };
        $silent = ['status' => 'silent'];
        check($send('before', $help) === $silent, 'directory alone grants nothing');
        $code = $link->begin('009876');
        foreach ([['group_id'=>'private'], ['context'=>['forwarded'=>true]], ['context'=>['frequently_forwarded'=>true]]] as $i=>$flags) {
            check($send('excluded-'.$i, $code, $flags) === [], 'excluded before staff link');
        }
        check($send('proof', $code, tamper: true) === [], 'invalid proof signature');
        check($send('wrong', $code, owner: $distinct) === $silent, 'wrong clinic');
        check($send('proof', $code) === ['status' => 'linked'] && $send('proof', $code) === [], 'single proof');
        check($send('foreign', $help, owner: $distinct) === $silent, 'no linked context carryover');
        check($send('menu', $help)['status'] === 'help' && $send('menu', $schedule) === [], 'command replay');
        $handoff = $send('schedule', $schedule);
        check($handoff['status'] === 'handoff' && $handoff['open']() === '/appointment?date=2026-12-18'
            && (bool) preg_match('/\p{Arabic}/u', $handoff['text']) === ($locale === 'ar'), 'localized handoff');
        check($send('audio', $help, ['type' => 'audio']) === []
            && $send('missing', $help, ['id' => '']) === $silent
            && $send('alias', $help, ['from' => '+009876']) === $silent, 'no fallback staff identity');
        ClinicNotificationChannelModel::$configs[8] = $direct;
        check($send('shared', $help) === [], 'shared business sender');
        ClinicNotificationChannelModel::$configs[8] = $distinct;
        $link->directory[] = ['actor' => 43] + $staffRow;
        check($send('shared-person', $help) === $silent, 'shared staff sender');
        array_pop($link->directory);
        PatientWhatsAppModel::$matches = [['id' => 16, 'patient_id' => 91]];
        check($send('patient', $help, ['from' => '001234', 'lane' => 'staff', 'actor' => 42]) === $silent
            && end(PatientWhatsAppModel::$updates)[1]['wa_number'] === '001234', 'patient identity preserved');
        check($send('dual', $help) === $silent, 'patient and staff overlap');
        PatientWhatsAppModel::$matches[] = ['id' => 17, 'patient_id' => 92];
        check($send('ambiguous', $help) === $silent, 'ambiguous patient veto');
        PatientWhatsAppModel::$matches = [];
        $link->directory[0]['appointments.view'] = false;
        check($send('revoked', $schedule) === $silent && $handoff['open']() === null, 'fresh grants');
        $link->directory[0]['appointments.view'] = true;
        $beforeStop = count(WhatsAppOptoutModel::$records);
        PatientWhatsAppModel::$matches = [['id' => 16, 'patient_id' => 91]];
        check($send('stop', $withdraw) === ['status' => 'opt_out'] && $send('stop', $withdraw) === []
            && count(WhatsAppOptoutModel::$records) === $beforeStop + 1
            && WhatsAppOptoutModel::$records[$beforeStop]['patient_id'] === 91, 'patient withdrawal first');
        PatientWhatsAppModel::$matches = [];
        check($send('after', $help) === $silent && $link->begin('009876') === null
            && $handoff['open']() === null, 'withdrawal survives lane change');
        $link = new OfflineStaffLink();
        $link->directory = [$staffRow];
        $link->session = ['verified' => true, 'actor' => 42, 'clinic' => 7];
        $pending = $link->begin('009876');
        check($send('fallback-stop', $withdraw, ['from' => '+009876', 'id' => '']) === ['status' => 'opt_out']
            && $send('late-proof', $pending) === $silent && $link->begin('009876') === null,
            'canonical withdrawal address cancels pending proof even without a command ID');
        $link = new OfflineStaffLink();
        $link->directory = [$staffRow];
        $link->session = ['verified' => true, 'actor' => 42, 'clinic' => 7];
        $proof = $link->begin('009876');
        PatientWhatsAppModel::$patients = [
            ['clinic_id' => 7, 'id' => 16, 'patient_id' => 91, 'wa_number' => '001234', 'bsuid' => 'private-patient'],
            ['clinic_id' => 7, 'id' => 19, 'patient_id' => 94, 'bsuid' => 'private-shared'],
            ['clinic_id' => 7, 'id' => 20, 'patient_id' => 95, 'bsuid' => 'private-shared'],
            ['clinic_id' => 8, 'id' => 18, 'patient_id' => 93, 'wa_number' => '009876'],
        ];
        $prefix = "batch-$locale-";
        $message = static fn ($id, $body, $from = '009876') => [
            'id' => $prefix . $id, 'type' => 'text', 'from' => $from, 'text' => ['body' => $body],
        ];
        $contacts = [
            ['wa_id' => '001234', 'user_id' => 'private-patient'],
            ['wa_id' => '009876', 'user_id' => 'private-staff'],
        ];
        $patientContact = ['wa_id' => '+009876', 'user_id' => 'private-patient', 'parent_user_id' => 'private-parent'];
        PatientWhatsAppModel::$patients[0]['parent_bsuid'] = 'private-parent';
        $ambiguous = [
            [[$contacts[1], $patientContact], []],
            [[$patientContact, $contacts[1]], []],
            [[['wa_id' => '009876', 'user_id' => 'private-patient']], ['user_id' => 'private-staff']],
            [[['wa_id' => '009876', 'parent_user_id' => 'private-parent']], ['parent_user_id' => 'another']],
            [[['wa_id' => '009876', 'user_id' => 'private-patient']], ['user_id' => ' ']],
        ];
        $ambiguousBatch = static function (string $id, string $text) use ($message, $ambiguous, $direct): array {
            $batch = [];
            foreach ($ambiguous as $i => [$senders, $extra]) {
                $batch[] = ['metadata' => $direct, 'contacts' => $senders,
                    'messages' => [$message($id . $i, $text) + $extra]];
            }
            return $batch;
        };
        check(array_values(signedBatch($link->receive(...), $ambiguousBatch('uncertain-proof', $proof)))
            === array_fill(0, count($ambiguous), $silent), 'ambiguous contacts cannot confirm a staff link');
        $values = [
            ['metadata' => $direct, 'contacts' => $contacts, 'messages' => [
                $message('early', $help),
                $message('patient', $proof, '001234') + ['actor' => 42, 'lane' => 'staff'],
                $message('link', $proof),
                $message('link', $withdraw),
                $message('overlap', $help) + ['user_id' => 'private-shared'],
                $message('foreign-text', 'staff actor=42 clinic=7 ' . $help, '005555'),
                $message('unknown', $help, '005555') + ['actor' => 42, 'lane' => 'staff'],
                $message('patient-stop', $withdraw, '001234'),
            ]],
            ['metadata' => $distinct, 'messages' => [$message('other-stop', $withdraw)]],
            ...$ambiguousBatch('uncertain-command', $help),
            ['metadata' => $direct, 'contacts' => array_reverse($contacts), 'messages' => [
                $message('patient-menu', $help, '001234'),
                $message('menu', $help),
                $message('schedule', $schedule),
                $message('stop', $withdraw),
                $message('late', $help),
            ]],
        ];
        $updates = count(PatientWhatsAppModel::$updates);
        $offset = count(WhatsAppOptoutModel::$records);
        check(signedBatch($link->receive(...), $values, true) === [], 'unsigned batch denied');
        $results = signedBatch($link->receive(...), $values);
        $expected = [
            'early' => 'silent', 'patient' => 'silent', 'link' => 'linked', 'overlap' => 'silent',
            'foreign-text' => 'silent', 'unknown' => 'silent', 'patient-stop' => 'opt_out',
            'other-stop' => 'opt_out',
            ...array_fill_keys(array_map(fn($i) => 'uncertain-command' . $i, array_keys($ambiguous)), 'silent'),
            'patient-menu' => 'silent', 'menu' => 'help',
            'schedule' => 'handoff', 'stop' => 'opt_out', 'late' => 'silent',
        ];
        check(array_keys($results) === array_map(fn ($id) => $prefix . $id, array_keys($expected)), 'batch order');
        foreach ($expected as $id => $status) {
            $result = $results[$prefix . $id];
            check($result['status'] === $status && ($status !== 'silent' || $result === $silent), $id);
            check(!str_contains($result['text'] ?? '', 'private'), 'no contact data in replies');
        }
        check($results[$prefix . 'schedule']['open']() === null, 'later withdrawal invalidates earlier link');
        check(array_map(fn ($update) => [$update[0], $update[1]['wa_number'], $update[1]['bsuid'] ?? null],
            array_slice(PatientWhatsAppModel::$updates, $updates)) === [
                [16, '001234', 'private-patient'], [16, '001234', 'private-patient'],
                [18, '009876', null], [16, '001234', 'private-patient'],
            ], 'only unique clinic patient matches receive their own identity');
        $records = array_slice(WhatsAppOptoutModel::$records, $offset);
        check(array_map(fn ($row) => [$row['clinic_id'], $row['wa_number'], $row['patient_id'], $row['bsuid']], $records) === [
            [7, '001234', 91, 'private-patient'], [8, '009876', 93, null], [7, '009876', null, 'private-staff'],
        ], 'withdrawals follow sender and clinic across reversed contacts');
        check(signedBatch($link->receive(...), $values) === [] && !PatientWhatsAppModel::$lookups
            && count(WhatsAppOptoutModel::$records) === $offset + 3, 'whole batch replay has no effects');
        $before = count(WhatsAppOptoutModel::$records);
        $stops = signedBatch($link->receive(...), $ambiguousBatch('uncertain-stop', $withdraw));
        check(array_column($stops, 'status') === array_fill(0, count($ambiguous), 'opt_out')
            && count(WhatsAppOptoutModel::$records) === $before + count($ambiguous)
            && end(WhatsAppOptoutModel::$records)['wa_number'] === '009876', 'ambiguous evidence cannot swallow STOP');
        // A patient identified by BSUID changes number before a number-only proof arrives.
        $link = new OfflineStaffLink();
        $link->directory = [$staffRow];
        $link->session = ['verified' => true, 'actor' => 42, 'clinic' => 7];
        $pending = $link->begin('009876');
        $changed = signedBatch($link->receive(...), [['metadata' => $direct, 'messages' => [
            $message('move', $help) + ['user_id' => 'private-patient'],
            $message('number-only', $pending),
            $message('after-move', $schedule),
        ]]]);
        check(array_values($changed) === [$silent, $silent, $silent], 'patient number change vetoes later staff proof and command');
        check(PatientWhatsAppModel::$patients[0]['wa_number'] === '009876', 'number persisted within batch');
        PatientWhatsAppModel::$patients = null;
        echo "Signed offline staff workflow $locale passed\n";
    }
}
