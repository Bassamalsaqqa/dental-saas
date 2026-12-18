<?php
declare(strict_types=1);

// Fresh CLI process. No bootstrap, autoloader, database or transport.
namespace CodeIgniter\Database {
    class BaseConnection { public function affectedRows(): int { return 1; } }
}

namespace App\Models {
    class ClinicModel { public function find($id) { return ['id' => $id]; } }
    class PlatformSecretModel { public function getSecret($key) { return 'synthetic'; } }
    class ClinicNotificationChannelModel {
        public function withoutTenantScope() { return $this; }
        public function where(...$args) { return $this; }
        public function first() { return ['configured_by_clinic'=>1, 'enabled_by_superadmin'=>1, 'validated'=>1]; }
        public function getConfig(...$args) { return []; }
    }

    // Evaluate the dispatcher's AND predicates and nested OR groups over synthetic rows.
    class Ledger {
        public array $rows = [];
        private array $stack = [];
        private array $filters = [];
        private string $direction = 'ASC';

        private static function matches(array $filters, array $row): bool {
            foreach ($filters as $test) {
                if (!$test($row)) { return false; }
            }
            return true;
        }
        public function withoutTenantScope() { return $this; }
        public function where($key, $value = null, $escape = true) {
            if (is_array($key)) {
                foreach ($key as $field => $expected) {
                    $this->where($field, $expected);
                }
            } elseif (!$escape && str_starts_with($key, 'locked_at < DATE_SUB(')) {
                $this->filters[] = fn($row) => $row['stale'] ?? false;
            } else {
                $this->filters[] = fn($row) => ($row[$key] ?? null) === $value;
            }
            return $this;
        }
        public function groupStart($or = false) {
            $this->stack[] = [$this->filters, $or];
            $this->filters = [];
            return $this;
        }
        public function orGroupStart() { return $this->groupStart(true); }
        public function groupEnd() {
            $inner = $this->filters;
            [$this->filters, $or] = array_pop($this->stack);
            $left = $or ? array_pop($this->filters) : null;
            $this->filters[] = fn($row) => ($left && $left($row)) || self::matches($inner, $row);
            return $this;
        }
        public function orderBy($field, $direction) {
            if ($field !== 'id') { throw new \LogicException('Unexpected sort'); }
            $this->direction = $direction;
            return $this;
        }
        public function findAll($limit) {
            $rows = array_filter($this->rows, fn($row) => self::matches($this->filters, $row));
            $this->direction === 'ASC' ? ksort($rows) : krsort($rows);
            $this->resetQuery();
            return array_slice($rows, 0, $limit);
        }
        public function first() { return $this->findAll(1)[0] ?? null; }
        public function builder() { return $this; }
        public function resetQuery() { $this->filters = []; $this->direction = 'ASC'; }
        public function update($id, $data) {
            if (!self::matches($this->filters, $this->rows[$id])) { return false; }
            $this->rows[$id] = $data + $this->rows[$id];
            return true;
        }
    }
    class NotificationModel extends Ledger {
        public array $override = [];
        public function createLedgerEntry($data) {
            $this->rows[9] = ['id'=>9] + $this->override + $data;
            return 9;
        }
    }
    class NotificationAttemptModel extends Ledger {
        public function insert($data) {
            $this->rows[10] = ['id'=>10] + $data;
            return 10;
        }
    }
}

namespace App\Services\NotificationDrivers {
    class WhatsAppDriver {
        public function send($note, $clinic, $context) {
            return ['notification_status'=>'sent', 'attempt_status'=>'sent'];
        }
    }
}

namespace App\Services {
    use App\Libraries\ApiRuntimeContext;
    use App\Models\NotificationModel;
    use App\Models\NotificationAttemptModel;
    use App\Models\ClinicNotificationChannelModel;

    if (PHP_SAPI !== 'cli') {
        exit;
    }
    require __DIR__ . '/../../app/Libraries/ApiRuntimeContext.php';
    require __DIR__ . '/../../app/Services/DispatchService.php';
    require __DIR__ . '/../../app/Services/ControlPlaneWhatsAppTestSendService.php';

    class PlanGuard {
        public bool $quota = true;
        public function isFeatureEnabled(...$args) { return true; }
        public function assertFeature(...$args) {}
        public function allowsQueuedWhatsApp($clinic) { return $this->quota; }
    }
    class OfflineDispatch extends DispatchService {
        public string $receipt = 'sent';
        public function dispatchWhatsAppNotification(int $clinicId, int $notificationId, string $dispatcherId): array {
            $summary = parent::dispatchWhatsAppNotification($clinicId, $notificationId, $dispatcherId);
            if ($this->receipt !== 'sent') {
                check($summary['sent'] === 1, 'successful summary fixture');
                if ($this->receipt === 'missing') {
                    unset($this->attemptModel->rows[10]);
                } elseif ($this->receipt === 'missing-parent') {
                    unset($this->notificationModel->rows[$notificationId]);
                } elseif ($this->receipt === 'failed-parent') {
                    $this->notificationModel->rows[$notificationId]['status'] = 'failed';
                } else {
                    $this->attemptModel->rows[10]['status'] = $this->receipt;
                }
            }
            return $summary;
        }
        public array $claims = [];
        public bool $contended = false;
        public function __construct(NotificationModel $notes, NotificationAttemptModel $attempts, PlanGuard $plan) {
            $this->notificationModel = $notes;
            $this->attemptModel = $attempts;
            $this->planGuard = $plan;
            $this->channelModel = new ClinicNotificationChannelModel();
            $this->whatsAppDriver = new NotificationDrivers\WhatsAppDriver();
            $this->db = new \CodeIgniter\Database\BaseConnection();
            $this->staleLockMinutes = 15;
        }
        public function claimNotification(int $notificationId, int $clinicId, string $dispatcherId, string $channelType): bool {
            $this->claims[] = $notificationId;
            if ($this->contended) { return false; }
            $this->notificationModel->update($notificationId, ['status'=>'processing', 'locked_by'=>$dispatcherId]);
            return true;
        }
    }
    class OfflineSend extends ControlPlaneWhatsAppTestSendService {
        public OfflineDispatch $worker;
        public function __construct(array $override = [], bool $quota = true) {
            $this->clinicModel = new \App\Models\ClinicModel();
            $this->platformSecretModel = new \App\Models\PlatformSecretModel();
            $this->channelModel = new ClinicNotificationChannelModel();
            $this->planGuard = new PlanGuard();
            $this->planGuard->quota = $quota;
            $notes = $this->notificationModel = new NotificationModel();
            $notes->override = $override;
            $patient = ['clinic_id'=>7, 'channel_type'=>'whatsapp', 'recipient_type'=>'patient', 'status'=>'pending'];
            $notes->rows = [
                1 => ['id'=>1, 'clinic_id'=>8] + $patient,
                2 => ['id'=>2, 'channel_type'=>'email'] + $patient,
                3 => ['id'=>3, 'status'=>'processing', 'stale'=>true] + $patient,
                4 => ['id'=>4] + $patient,
            ];
            $this->attemptModel = new NotificationAttemptModel();
            $this->attemptModel->rows = [
                11 => ['id'=>11, 'notification_id'=>9, 'clinic_id'=>8, 'channel_type'=>'whatsapp'],
                12 => ['id'=>12, 'notification_id'=>9, 'clinic_id'=>7, 'channel_type'=>'email'],
            ];
            $this->worker = $this->dispatchService = new OfflineDispatch($notes, $this->attemptModel, $this->planGuard);
        }
    }
    function check(bool $ok, string $case): void {
        if (!$ok) { throw new \RuntimeException($case); }
    }
    ApiRuntimeContext::setClinicId(42);
    $input = ['clinic_id'=>7, 'target_number'=>'offline_target', 'message'=>'Synthetic'];
    $cp = new OfflineSend();
    $result = $cp->send($input);
    check($cp->worker->claims === [9], 'Test claimed an unrelated notification');
    check($result['ok'] && $result['attempt']['id'] === 10, 'Scoped receipt');
    check(json_decode($result['notification']['payload_json'], true) === ['message'=>'Synthetic', 'control_plane_test'=>true], 'Ledger marker');
    foreach (['missing','failed_permanent','pending','missing-parent','failed-parent'] as $receipt) {
        $probe = new OfflineSend();
        $probe->worker->receipt = $receipt;
        check(!$probe->send($input)['ok'], 'Unconfirmed receipt ' . $receipt);
    }
    foreach ([['clinic_id'=>8], ['channel_type'=>'email'], ['status'=>'sent'], ['status'=>'processing']] as $override) {
        $cp = new OfflineSend($override);
        check(!$cp->send($input)['ok'] && !$cp->worker->claims, 'No match must never fall back');
    }
    $cp = new OfflineSend();
    $cp->worker->contended = true;
    check(!$cp->send($input)['ok'] && $cp->worker->claims === [9], 'Lost claim');
    check(!(new OfflineSend([], false))->send($input)['ok'], 'Quota denial');
    check(ApiRuntimeContext::getClinicId() === 42, 'Restore clinic');
    $cp = new OfflineSend();
    $cp->worker->contended = true;
    try {
        $cp->worker->dispatchWhatsAppNotification(7, 0, 'synthetic');
        throw new \RuntimeException('Invalid ID accepted');
    } catch (\InvalidArgumentException) {
        check(!$cp->worker->claims, 'Invalid ID fell back to queue');
    }
    $summary = $cp->worker->dispatchPendingForClinic(7, 'whatsapp', 2);
    check($cp->worker->claims === [3,4] && $summary['skipped_claim'] === 2, 'Ordinary stale and pending queue');
    echo "Offline WhatsApp test dispatch passed\n";
}
