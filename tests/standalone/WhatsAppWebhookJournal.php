<?php

declare(strict_types=1);

// Synthetic signed requests in-process. No bootstrap, network or database.
namespace CodeIgniter {
    class Model
    {
        protected $db;
        public static array $rows = [];
        public static string $failure = '';
        private array $key = [];

        public function __construct() { $this->db = $this; }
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
                return false;
            }
            self::$rows[$key] = $row;
            return true;
        }
        public function where($field, $value): static { $this->key[$field] = $value; return $this; }
        public function set(...$args): static { return $this; }
        public function update(): void
        {
            $key = $this->key['provider_event_id'] . '/' . $this->key['event_type'];
            \check(isset(self::$rows[$key]) && self::$rows[$key]['processed_at'] === null, 'single processing');
            self::$rows[$key]['processed_at'] = 'done';
        }
    }
}
namespace App\Models {
    class PlatformSecretModel { public function getSecret($key): string { return 'offline'; } }
    class NotificationModel {}
    class NotificationAttemptModel
    {
        public function withoutTenantScope(): static { return $this; }
        public function where(...$args): static { return $this; }
        public function findAll(...$args): array { return []; }
    }
    class ClinicNotificationChannelModel extends NotificationAttemptModel
    {
        public function findAll(...$args): array { return [['clinic_id'=>7]]; }
        public function getConfig(...$args): array { return ['phone_number_id'=>'fixture']; }
    }
    class PatientWhatsAppModel extends NotificationAttemptModel
    {
        public function groupStart(): static { return $this; }
        public function orWhereIn(...$args): static { return $this; }
        public function groupEnd(): static { return $this; }
    }
    class WhatsAppOptoutModel extends NotificationAttemptModel
    {
        public static array $records = [];
        public function first() { return null; }
        public function insert($row): bool { self::$records[] = $row; return true; }
    }
}
namespace App\Controllers {
    class BaseController
    {
        public $request, $response;
        public int $code = 0;
        public string $body;
        public function getBody(): string { return $this->body; }
        public function getHeaderLine($key): string { return 'sha256=' . hash_hmac('sha256', $this->body, 'offline'); }
        public function setStatusCode($code): static { $this->code = $code; return $this; }
        public function setJSON($data): array { return $data; }
    }
}
namespace {
    use CodeIgniter\Model;
    use App\Models\WhatsAppOptoutModel;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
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
    $summary = $controller->events()['summary'];
    check($controller->code === 200 && $summary['journaled'] === 4 && $summary['duplicates'] === 2
        && $summary['processed'] === 4 && !$summary['errors'] && $summary['optouts_created'] === 1, 'mixed batch');
    $original = Model::$rows;
    check(count($original) === 4 && isset($original['same/status:sent'], $original['same/status:read'],
        $original['same/message:text']) && in_array('identity:user_id_update', array_column($original, 'event_type'), true),
        'composite keys');
    foreach (['', 'duplicate'] as Model::$failure) {
        $summary = $controller->events()['summary'];
        check($summary['duplicates'] === 6 && !$summary['processed'] && $original === Model::$rows, 'exact replay');
    }
    check(count(WhatsAppOptoutModel::$records) === 1 && WhatsAppOptoutModel::$records[0]['clinic_id'] === 7
        && WhatsAppOptoutModel::$records[0]['wa_number'] === '0007', 'single scoped STOP');
    echo "Offline WhatsApp webhook journal passed\n";
}
