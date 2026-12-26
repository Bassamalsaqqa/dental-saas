<?php

declare(strict_types=1);
namespace App\Services;

use App\Libraries\ClinicSettingsReview;
use App\Libraries\RecordRevision;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use RuntimeException;

/** Stable identities with canonical impact-gated retirement. */
class ClinicRoomLifecycleService
{
    public function __construct(protected ?BaseConnection $db = null)
    {
        $this->db ??= \Config\Database::connect();
    }

    public static function name(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) throw new DomainException('invalidName');
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 100 || preg_match('/[\x00-\x1f\x7f]/u', $value)) throw new DomainException('invalidName');
        return $value;
    }

    public function context(int $clinicId): array
    {
        if ($clinicId <= 0 || !$this->schemaReady()) return ['ready' => false, 'rooms' => []];
        return ['ready' => true, 'rooms' => $this->db->table('clinic_rooms')->where('clinic_id', $clinicId)->orderBy('id')->get()->getResultArray()];
    }

    public function save(int $clinicId, int $actorId, mixed $action, mixed $roomId, mixed $name, bool $firstRoomOnly = false, mixed $revision = null): void
    {
        if ($this->db->transDepth !== 0) throw new DomainException('saveFailed');
        if (!is_string($action) || !in_array($action, ['create', 'rename', 'reactivate'], true)) throw new DomainException('retirementUnavailable');
        $id = ClinicSchedulingSettings::positiveInt($roomId);
        if ($action === 'create' && $roomId !== null && $roomId !== '') throw new DomainException('invalidInput');
        if ($action !== 'create' && $id === null) throw new DomainException('invalidInput');
        $cleanName = $action === 'reactivate' ? null : self::name($name);
        try {
            if (!$this->db->transBegin()) throw new RuntimeException('Transaction failed');
            // Exact canonical lock ordering shared with booking and impact reads.
            $this->lockState($clinicId, $actorId);
            $this->authorize($clinicId, $actorId);
            if (!$this->schemaReady()) throw new DomainException('schemaMissing');
            // A second setup tab must not manufacture capacity after the first
            // manager has finished. Normal room management still allows namesakes.
            if ($firstRoomOnly && $this->db->table('clinic_rooms')
                ->where(['clinic_id' => $clinicId, 'is_active' => 1])->get(1)->getRowArray()) {
                throw new DomainException('roomAlreadyReady');
            }
            $before = $id === null ? null : $this->db->table('clinic_rooms')->where(['clinic_id' => $clinicId, 'id' => $id])->get()->getRowArray();
            if ($action !== 'create' && !$before) throw new DomainException('invalidInput');
            if ($before) {
                RecordRevision::check($revision, ClinicSettingsReview::room($clinicId, $before));
            }
            $now = date('Y-m-d H:i:s');
            $payload = ['updated_at' => $now];
            if ($action === 'reactivate') $payload['is_active'] = 1;
            else $payload['name'] = $cleanName;
            if ($action === 'create') {
                $payload += ['clinic_id' => $clinicId, 'is_active' => 1, 'created_at' => $now];
                $saved = $this->db->table('clinic_rooms')->insert($payload);
                $id = (int) $this->db->insertID();
            } else {
                $saved = $this->db->table('clinic_rooms')->where(['clinic_id' => $clinicId, 'id' => $id])->update($payload);
            }
            if (!$saved || $id <= 0) throw new RuntimeException('Room write failed');
            $this->audit($clinicId, $actorId, $action, $id, $before, $payload);
            if ($this->db->transDepth !== 1 || !$this->db->transStatus() || !$this->db->transCommit()) throw new RuntimeException('Commit failed');
        } catch (\Throwable $e) {
            if ($this->db->transDepth > 0) $this->db->transRollback();
            throw $e;
        }
    }

    /** A suggestion only. Never alter a visit, a room's capacity or a doctor's eligibility. */
    public function prefer(int $clinic, int $actor, mixed $doctorId, mixed $roomId, string $revision): void
    {
        $doctor = ClinicSchedulingSettings::positiveInt($doctorId);
        $room = $roomId === '' ? null : ClinicSchedulingSettings::positiveInt($roomId);
        if (!$doctor || ($roomId !== '' && !$room)) throw new DomainException('invalidInput');
        if ($this->db->transDepth !== 0 || !$this->db->transStatus() || !$this->db->transBegin()) {
            throw new DomainException('saveFailed');
        }
        try {
            $this->lockState($clinic, $actor);
            $this->authorize($clinic, $actor);
            if (!$this->schemaReady()) throw new DomainException('schemaMissing');
            $directory = new ProviderDirectoryService($this->db);
            if (!$directory->findBookable($clinic, $doctor, true)) throw new DomainException('invalidInput');
            $rooms = (new ClinicRoomDirectoryService($this->db))->listActive($clinic);
            $preferences = (new ClinicSchedulingSettings($this->db))->get($clinic, 'doctor_room_preferences', []);
            if (!is_array($preferences)) throw new DomainException('invalidInput');
            RecordRevision::check($revision, ClinicSettingsReview::roomPreference($clinic, $doctor, $preferences, $rooms));
            if ($room && !in_array($room, array_map('intval', array_column($rooms, 'id')), true)) {
                throw new DomainException('invalidInput');
            }
            $old = $preferences[$doctor] ?? null;
            if ($room !== $old) {
                if ($room) $preferences[$doctor] = $room;
                else unset($preferences[$doctor]);
                if (!(new \App\Models\SettingsModel($this->db))->setSetting('doctor_room_preferences', $preferences, 'json')) {
                    throw new RuntimeException('Preference save failed');
                }
                $this->audit($clinic, $actor, 'preference', (int)($room ?? $old),
                    ['doctor_id'=>$doctor, 'room_id'=>$old], ['doctor_id'=>$doctor, 'room_id'=>$room]);
            }
            if ($this->db->transDepth !== 1 || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Preference commit failed');
            }
        } catch (\Throwable $e) {
            if ($this->db->transDepth > 0) $this->db->transRollback();
            throw $e;
        }
    }

    public function retire(int $clinicId, int $actorId, array $input, ?array $proof = null): array
    {
        if ($this->db->transDepth !== 0) throw new DomainException('saveFailed');
        $impact = $this->impactService();
        try {
            if (!$this->db->transBegin()) throw new RuntimeException('Transaction failed');
            $this->lockState($clinicId, $actorId);
            $this->authorize($clinicId, $actorId);
            $dto = $impact->validateRoomRetirementDto($input, $clinicId);
            $id = $dto['room_id'];
            // A fresh proof is mandatory even when this room has no future visits.
            if (!is_string($proof['token'] ?? null)) throw new DomainException('missingProof');
            $report = $impact->generateReport($this->db, $clinicId, 'room_retirement', $dto, $id);
            $dispositions = (array) ($proof['dispositions'] ?? []);
            $error = $impact->validateProofAndDispositions($this->db, $clinicId, $actorId, 'room_retirement', $dto, $id,
                $proof['token'], $proof['acknowledged'] ?? null, $dispositions, $report);
            if ($error !== null) throw new DomainException($error);
            $before = $this->db->table('clinic_rooms')->where(['clinic_id' => $clinicId, 'id' => $id])->get()->getRowArray();
            $payload = ['is_active' => 0, 'updated_at' => date('Y-m-d H:i:s')];
            if (!$this->db->table('clinic_rooms')->where(['clinic_id' => $clinicId, 'id' => $id])->update($payload)) throw new RuntimeException('Room write failed');
            // Record after mutation so retained exceptions bind the final configuration digest.
            $impact->recordAuditEvidence($this->db, $clinicId, $actorId, 'room_retirement', $id, $before, $dto, $report, $dispositions);
            $this->audit($clinicId, $actorId, 'retire', $id, $before, $payload);
            if ($this->db->transDepth !== 1 || !$this->db->transStatus() || !$this->db->transCommit()) throw new RuntimeException('Commit failed');
            $impact->consumeProof($clinicId, 'room_retirement', $id);
            return ['success' => true];
        } catch (\Throwable $e) {
            if ($this->db->transDepth > 0) $this->db->transRollback();
            throw $e;
        }
    }

    protected function impactService(): ScheduleImpactService { return new ScheduleImpactService($this->db); }

    protected function schemaReady(): bool
    {
        return (new ClinicRoomSchema($this->db))->isReady();
    }

    protected function lockState(int $clinicId, int $actorId): void
    {
        (new ScheduleImpactService($this->db))->lockState($clinicId, null, $actorId);
    }

    protected function audit(int $clinicId, int $actorId, string $action, int $id, ?array $before, array $payload): void
    {
        $audit = new ControlPlaneAuditService(new \App\Models\ControlPlaneAuditModel($this->db));
        if (!$audit->logEvent('clinic_room_' . $action, ['actor_user_id' => $actorId, 'route' => '/settings/rooms', 'method' => 'POST',
            'metadata' => ['clinic_id' => $clinicId, 'room_id' => $id, 'before' => $before, 'changes' => $payload]], true)) throw new RuntimeException('Audit failed');
    }

    protected function authorize(int $clinicId, int $actorId): void
    {
        $auth = new \App\Libraries\IonAuth();
        if ($clinicId <= 0 || $actorId <= 0 || !$auth->loggedIn() || (int) $auth->getUserId() !== $actorId
            || (int) session('active_clinic_id') !== $clinicId || session('global_mode') === true
            || session('is_impersonating') === true || (int) session('impersonated_clinic_id') > 0
            || \App\Libraries\ApiRuntimeContext::getUserId() !== null || \App\Libraries\ApiRuntimeContext::getClinicId() !== null) throw new DomainException('forbidden');
        $user = $this->db->query('SELECT id, active FROM users WHERE id = ? FOR UPDATE', [$actorId])->getRowArray();
        $member = $this->db->query('SELECT cu.role_id, cu.status, r.is_active, r.slug, r.clinic_id AS role_clinic_id FROM clinic_users cu JOIN roles r ON r.id=cu.role_id WHERE cu.clinic_id=? AND cu.user_id=? FOR UPDATE', [$clinicId, $actorId])->getRowArray();
        if (!$user || (int) $user['active'] !== 1 || !$member || $member['status'] !== 'active' || (int) $member['is_active'] !== 1
            || $member['slug'] === 'super_admin' || ($member['role_clinic_id'] !== null && (int) $member['role_clinic_id'] !== $clinicId)) throw new DomainException('forbidden');
        if (!$this->db->query("SELECT rp.permission_id FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? AND rp.granted=1 AND p.module='settings' AND p.action IN ('edit','update') FOR UPDATE", [(int) $member['role_id']])->getRowArray()) throw new DomainException('forbidden');
    }
}
