<?php

declare(strict_types=1);

use App\Models\RoleModel;
use App\Services\PermissionService;
use App\Services\PlanGuard;
use App\Services\WhatsAppStaffAssistant;
use App\Services\WhatsAppStaffDirectory;
use App\Services\WhatsAppStaffStore;
use CodeIgniter\Database\BaseConnection;

require_once __DIR__ . '/WhatsAppStaffConnection.php';
require_once __DIR__ . '/../../../app/Services/WhatsAppStaffStore.php';
require_once __DIR__ . '/../../../app/Services/WhatsAppStaffDirectory.php';
require_once __DIR__ . '/../../../app/Services/WhatsAppStaffAssistant.php';

/** CLI scenarios use the same binding, suppression, command and handoff transactions as the SQL fixture. */
final class OfflineStaffLink
{
    public array $session = [];
    public array $directory = [];
    public int $seconds = 0;
    private BaseConnection $db;
    private WhatsAppStaffAssistant $assistant;
    private PermissionService $permissions;
    private PlanGuard $plan;
    private RoleModel $roles;

    public function __construct()
    {
        $this->db = new BaseConnection();
        $this->assistant = new WhatsAppStaffAssistant(new WhatsAppStaffStore($this->db),
            $this->permissions = new PermissionService(), $this->roles = new RoleModel(),
            $this->plan = new PlanGuard(), random_bytes(32), fn () => $this->session, $this->lookup(...),
            fn () => new DateTimeImmutable('@' . $this->seconds), 60, 300, 10, 5, 3);
    }

    public function reviseMembership(int $index, int $actor, bool $active): void
    {
        $row = $this->directory[$index];
        $this->assistant->revoke($row['clinic'], $row['sender'], $row['actor']);
        $this->directory[$index] = [
            'actor' => $actor, 'activeMember' => $active, 'revision' => $row['revision'] + 1,
        ] + $row;
    }

    private function lookup(int $clinic, string $digest): array
    {
        $matches = [];
        foreach ($this->directory as $row) {
            if ($this->assistant->senderDigest($row['sender']) !== $digest) {
                continue;
            }
            $matches[] = ['number' => $row['sender'], 'sender_digest' => $digest] + $row;
        }
        $row = WhatsAppStaffDirectory::selectApproval($clinic, $digest, $matches);
        if (!$row) {
            return [];
        }
        $this->permissions->members = [$clinic => [$row['actor']]];
        $this->plan->clinic = $clinic;
        $this->plan->reports = $row['reportsEntitled'] ?? false;
        $this->permissions->grants = array_intersect_key($row, array_flip(['appointments.view','appointments.create','finance.reports']));
        return [['sender_digest' => $digest, 'patientMatches' => 0] + $row];
    }

    public function begin(string $sender): ?string { return $this->assistant->begin($sender); }
    public function disconnect(string $sender): bool { return $this->assistant->disconnect($sender); }

    /** Direct synthetic events for the text scenarios only. */
    public function inbound(string $event, string $lane, string $sender, int $clinic, string $body): array
    {
        $payload = ['message' => ['id' => $event, 'type' => 'text', 'from' => $sender, 'text' => ['body' => $body]]];
        $row = ['id' => (int) $event, 'provider_event_id' => $event, 'event_type' => 'message:text',
            'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR)];
        return $this->receive($row, $clinic, $sender, $lane !== 'staff', $payload);
    }

    /** The signed journal scenarios supply the insert that is still being processed. */
    public function receive(array $row, int $clinic, string $sender, bool $patientMatched, array $payload): array
    {
        $event = $row['id'];
        $this->db->journal[$event] ??= $row;
        $status = $this->assistant->inbound($event, $clinic, $sender, $patientMatched, $payload);
        if ($status !== 'queued') {
            return ['status' => $status];
        }
        // Simulate an immediate worker and a successful local queue receipt.
        $token = $this->assistant->claim($event);
        $status = $this->assistant->process($event, $token, static function ($job, $reply) use (&$result) {
            $result = $reply;
            return ['status' => 'queued', 'quotaConfirmed' => true, 'message_digest' => $job['message_digest'],
                'clinic_id' => $job['clinic_id'], 'recipient_type' => 'user', 'recipient_id' => $job['user_id'],
                'notification_id' => $job['event_id']];
        });
        check($status === 'completed', 'confirmed local handoff');
        if (isset($result['path'])) {
            unset($result['path']);
            $result['open'] = fn () => $this->assistant->open($event);
        }
        return $result;
    }
}
