<?php

namespace App\Models;

use App\Libraries\ActivityPresentation;

class ActivityLogModel extends TenantAwareModel
{
    protected $table = 'activity_logs';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'user_id',
        'action',
        'entity_type',
        'entity_id',
        'description',
        'ip_address',
        'user_agent',
        'metadata',
        'created_at'
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $deletedField = 'deleted_at';

    protected $validationRules = [
        'user_id' => 'required|integer|greater_than[0]',
        'action' => 'required|string|max_length[50]',
        'entity_type' => 'required|string|max_length[50]',
        'description' => 'required|string|max_length[255]'
    ];

    protected $validationMessages = [];
    protected $skipValidation = false;
    protected $cleanValidationRules = true;

    protected $beforeInsert = ['setClinicId'];
    protected $afterInsert = [];
    protected $beforeUpdate = [];
    protected $afterUpdate = [];
    protected $beforeDelete = [];
    protected $afterDelete = [];
    protected $beforeFind = [];
    protected $afterFind = [];

    /** No cache: an old or incompatible schema must fail before document publication. */
    public function supportsKioskContractSigning(): bool
    {
        if ($this->db->DBDriver !== 'MySQLi') {
            return false;
        }
        $name = $this->db->prefixTable($this->table);
        $query = $this->db->query('SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?', [$name, 'user_id']);
        $column = $query ? $query->getRowArray() : null;
        if (!$column || $column['IS_NULLABLE'] !== 'YES'
            || !preg_match('/^int(?:\(\d+\))? unsigned$/D', $column['COLUMN_TYPE'])) {
            return false;
        }
        $query = $this->db->query('SELECT k.REFERENCED_TABLE_SCHEMA,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,(SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k2 WHERE k2.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND k2.TABLE_NAME=k.TABLE_NAME AND k2.CONSTRAINT_NAME=k.CONSTRAINT_NAME) AS key_columns FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? AND k.COLUMN_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL', [$name, 'user_id']);
        $keys = $query ? $query->getResultArray() : [];
        // Support both captured production (no actor FK) and the canonical FK schema.
        return $query && ($keys === [] || (count($keys) === 1 && (int) ($keys[0]['key_columns'] ?? 0) === 1
            && $keys[0]['REFERENCED_TABLE_SCHEMA'] === $this->db->getDatabase()
            && $keys[0]['REFERENCED_TABLE_NAME'] === $this->db->prefixTable('users')
            && $keys[0]['REFERENCED_COLUMN_NAME'] === 'id'));
    }

    /** The sole nullable actor path; ordinary activity inserts still require a user. */
    public function insertKioskContractSigning(array $data)
    {
        $meta = json_decode((string) ($data['metadata'] ?? ''), true);
        if (!array_key_exists('user_id', $data) || $data['user_id'] !== null
            || (int) ($data['clinic_id'] ?? 0) < 1 || (int) ($data['entity_id'] ?? 0) < 1
            || ($data['action'] ?? '') !== 'contract_sign' || ($data['entity_type'] ?? '') !== 'patient'
            || !is_array($meta) || ($meta['actor_type'] ?? '') !== 'kiosk'
            || !array_key_exists('staff_user_id', $meta) || $meta['staff_user_id'] !== null
            || !$this->supportsKioskContractSigning()) {
            throw new \RuntimeException('SIGN_ERR_AUDIT: Invalid non-staff contract audit.');
        }
        $rules = $this->validationRules;
        try {
            $this->validationRules['user_id'] = 'permit_empty|integer';
            return $this->insert($data);
        } finally {
            $this->validationRules = $rules;
        }
    }

    /**
     * Log an activity
     */
    public function logActivity($userId, $action, $entityType, $entityId = null, $description = '', $metadata = null)
    {
        $data = [
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'description' => $description,
            'ip_address' => $this->getClientIP(),
            'user_agent' => $this->getUserAgent(),
            'metadata' => $metadata ? json_encode($metadata) : null,
            'created_at' => date('Y-m-d H:i:s')
        ];

        return $this->insert($data);
    }

    /**
     * Get activities by clinic
     */
    public function getActivitiesByClinic($clinicId, $limit = 50, $offset = 0, $entityType = null, $action = null, $userId = null)
    {
        $limit = (int) $limit;
        $offset = (int) $offset;
        if ($limit <= 0) {
            $limit = 50;
        }
        if ($offset < 0) {
            $offset = 0;
        }

        $builder = $this->db->table('activity_logs al')
            ->select('al.*, u.first_name, u.last_name, u.email')
            ->join('users u', 'u.id = al.user_id', 'left')
            ->where('al.clinic_id', $clinicId)
            ->orderBy('al.created_at', 'DESC')
            ->limit($limit, $offset);

        if ($entityType) {
            $builder->where('al.entity_type', $entityType);
        }
        if ($action) {
            $builder->where('al.action', $action);
        }
        if ($userId) {
            $builder->where('al.user_id', $userId);
        }

        return $builder->get()->getResultArray();
    }

    /**
     * Count activities by clinic
     */
    public function countActivitiesByClinic($clinicId, $entityType = null, $action = null, $userId = null)
    {
        $builder = $this->db->table('activity_logs al')
            ->where('al.clinic_id', $clinicId);

        if ($entityType) {
            $builder->where('al.entity_type', $entityType);
        }
        if ($action) {
            $builder->where('al.action', $action);
        }
        if ($userId) {
            $builder->where('al.user_id', $userId);
        }

        return $builder->countAllResults();
    }

    /**
     * Get filters by clinic
     */
    public function getFiltersByClinic($clinicId)
    {
        $entityTypes = $this->db->table('activity_logs')
            ->select('entity_type')
            ->where('clinic_id', $clinicId)
            ->orderBy('entity_type')
            ->distinct()
            ->get()
            ->getResultArray();

        $actions = $this->db->table('activity_logs')
            ->select('action')
            ->where('clinic_id', $clinicId)
            ->orderBy('action')
            ->distinct()
            ->get()
            ->getResultArray();

        return [
            'entity_types' => array_column($entityTypes, 'entity_type'),
            'actions' => array_column($actions, 'action')
        ];
    }

    /** Resolve only the visible records, in one query for each kind on this page. */
    public function getRecentActivities(int $clinicId, callable $can, int $limit = 20): array
    {
        if ($clinicId <= 0) {
            return [];
        }

        $activities = $this->db->table('activity_logs al')
            ->select('al.id, al.entity_type, al.entity_id, al.action, al.created_at, al.description, u.first_name, u.last_name')
            ->join('users u', 'u.id = al.user_id', 'left')
            ->where('al.clinic_id', $clinicId)
            ->orderBy('al.created_at', 'DESC')
            ->orderBy('al.id', 'DESC')
            ->limit($limit)
            ->get()->getResultArray();

        $links = ActivityPresentation::links($can, array_column($activities, 'entity_type'));
        $canAudit = null;
        $byType = [];
        $visible = [];
        foreach ($activities as $row) {
            $type = $row['entity_type'];
            $id = (int) $row['entity_id'];
            if (!isset($links[$type]) && !($canAudit ??= $can('activity_log', 'view'))) {
                continue;
            }
            $visible[] = $row;
            if ($id > 0 && isset(self::DETAIL_MESSAGES[$type][$row['action']])) {
                $byType[$type][$id] = $id;
            }
        }

        $related = [];
        foreach ($byType as $type => $ids) {
            $related[$type] = $this->relatedNotificationRecords($clinicId, $type, array_values($ids));
        }
        $result = [];
        foreach ($visible as $row) {
            $type = $row['entity_type'];
            $id = (int) $row['entity_id'];
            $record = $related[$type][$id] ?? null;
            $url = isset($links[$type]) && $id > 0 && $row['action'] !== 'delete'
                && (!isset(self::DETAIL_MESSAGES[$type][$row['action']]) || $record)
                ? rtrim($links[$type], '/') . '/' . $id : '';
            $result[] = $this->formatActivityForNotification($row, $record, $url);
        }
        return $result;
    }

    /**
     * Format activity for notification display
     */
    private function formatActivityForNotification(array $activity, ?array $record, string $url): array
    {
        $actionConfig = ActivityPresentation::describe($activity['entity_type'], $activity['action'], true);
        $isRead = $this->isActivityRead($activity);
        $userName = trim(((string) ($activity['first_name'] ?? '')) . ' ' . ((string) ($activity['last_name'] ?? '')));

        return [
            'id' => $activity['id'],
            'title' => $actionConfig['title'],
            'message' => $this->buildMessage($activity, $record),
            'type' => $activity['entity_type'],
            'type_label' => ActivityPresentation::entity((string) $activity['entity_type']),
            'entity_type' => $activity['entity_type'],
            'entity_id' => $activity['entity_id'],
            'entity_url' => $url,
            'is_read' => $isRead,
            'created_at' => $activity['created_at'],
            'icon' => $actionConfig['icon'],
            'color' => $actionConfig['color'],
            'user_name' => $userName,
        ];
    }

    /**
     * Check if an activity has been read by the current user
     */
    private function isActivityRead(array $activity): bool
    {
        $userId = session()->get('user_id');
        if (!$userId) {
            return false;
        }

        $readNotifications = session()->get('read_notifications') ?? [];
        if (in_array((int) $activity['id'], $readNotifications, true)) {
            return true;
        }

        $lastReadTime = session()->get('last_notification_read_time');
        if (!$lastReadTime) {
            return false;
        }

        $created = strtotime((string) ($activity['created_at'] ?? ''));
        return $created !== false && $created <= (int) $lastReadTime;
    }

    private function buildMessage(array $activity, ?array $record): string
    {
        $userName = trim(((string) ($activity['first_name'] ?? '')) . ' ' . ((string) ($activity['last_name'] ?? '')));
        $displayName = $userName !== '' ? $userName : lang('UI.notificationUnknownUser');

        // Status audit descriptions can contain override reasons and checkout findings.
        if ($activity['entity_type'] === 'appointment' && $activity['action'] === 'status') {
            return lang('UI.notificationMessageAppointmentUpdate', ['name' => $displayName]);
        }

        $messageKeys = [
            'patient.create' => 'notificationMessagePatientCreate',
            'patient.update' => 'notificationMessagePatientUpdate',
            'patient.delete' => 'notificationMessagePatientDelete',
            'appointment.create' => 'notificationMessageAppointmentCreate',
            'appointment.update' => 'notificationMessageAppointmentUpdate',
            'appointment.delete' => 'notificationMessageAppointmentDelete',
            'appointment.cancel' => 'notificationMessageAppointmentCancel',
            'examination.create' => 'notificationMessageExaminationCreate',
            'examination.update' => 'notificationMessageExaminationUpdate',
            'treatment.create' => 'notificationMessageTreatmentCreate',
            'treatment.update' => 'notificationMessageTreatmentUpdate',
            'treatment.complete' => 'notificationMessageTreatmentComplete',
            'inventory.create' => 'notificationMessageInventoryCreate',
            'inventory.update' => 'notificationMessageInventoryUpdate',
            'inventory.low_stock' => 'notificationMessageInventoryLowStock',
            'finance.create' => 'notificationMessageFinanceCreate',
            'finance.update' => 'notificationMessageFinanceUpdate',
            'finance.delete' => 'notificationMessageFinanceDelete',
            'auth.password_reset_failed' => 'notificationMessageAuthPasswordResetFailed',
        ];

        $messageKey = $messageKeys[$activity['entity_type'] . '.' . $activity['action']] ?? 'notificationMessageSystemActivity';
        $fallbackMessage = lang('UI.' . $messageKey, ['name' => $displayName]);
        $description = trim((string) ($activity['description'] ?? ''));
        $structuredMessage = $this->buildStructuredMessage($activity, $displayName, $record);

        if ($structuredMessage !== null) {
            return $structuredMessage;
        }

        if ($description !== '' && $this->shouldUseActivityDescriptionForLocale($description)) {
            return $description;
        }

        return $fallbackMessage;
    }

    private const DETAIL_MESSAGES = [
        'patient' => ['create'=>'Create', 'update'=>'Update', 'delete'=>'Delete'],
        'appointment' => ['create'=>'Create', 'update'=>'Update', 'delete'=>'Delete', 'cancel'=>'Cancel', 'reschedule'=>'Update'],
        'examination' => ['create'=>'Create', 'update'=>'Update'],
        'treatment' => ['create'=>'Create', 'update'=>'Update', 'delete'=>'Delete', 'complete'=>'Complete'],
        'finance' => ['create'=>'Create', 'update'=>'Update', 'delete'=>'Delete', 'refund'=>'Update'],
    ];

    private function relatedNotificationRecords(int $clinicId, string $type, array $ids): array
    {
        if ($ids === [] || $clinicId <= 0) {
            return [];
        }
        if ($type === 'patient') {
            $query = $this->db->table('patients r')->select('r.id, r.first_name, r.last_name');
        } else {
            [$table, $fields] = match ($type) {
                'appointment' => ['appointments', 'r.appointment_type'],
                'examination' => ['examinations', 'r.examination_type'],
                'treatment' => ['treatments', 'r.treatment_name, r.treatment_type'],
                'finance' => ['finances', 'r.transaction_type, r.counterparty_name'],
            };
            $query = $this->db->table($table . ' r')
                ->select('r.id, p.first_name, p.last_name, ' . $fields)
                ->join('patients p', 'p.id = r.patient_id AND p.clinic_id = r.clinic_id', 'left');
        }
        $records = $query->where('r.clinic_id', $clinicId)->whereIn('r.id', $ids)->get()->getResultArray();
        return array_column($records, null, 'id');
    }

    private function buildStructuredMessage(array $activity, string $displayName, ?array $record): ?string
    {
        $type = $activity['entity_type'];
        $suffix = self::DETAIL_MESSAGES[$type][$activity['action']] ?? null;
        if (!$record || !$suffix) {
            return null;
        }
        $patient = trim(($record['first_name'] ?? '') . ' ' . ($record['last_name'] ?? ''));
        $args = ['name' => $displayName, 'patient' => $patient !== '' ? $patient : lang('UI.notificationUnknownPatient')];
        switch ($type) {
            case 'appointment':
                $args['type'] = $this->getAppointmentTypeLabel((string) ($record['appointment_type'] ?? ''));
                break;
            case 'examination':
                $args['type'] = $this->getExaminationTypeLabel((string) ($record['examination_type'] ?? ''));
                break;
            case 'treatment':
                $args['type'] = trim((string) ($record['treatment_name'] ?? ''));
                if ($args['type'] === '') {
                    $args['type'] = ucwords(str_replace('_', ' ', (string) ($record['treatment_type'] ?? 'treatment')));
                }
                break;
            case 'finance':
                $args['transaction'] = $this->getFinanceTransactionLabel((string) ($record['transaction_type'] ?? ''));
                $target = $patient !== '' ? $patient : trim((string) ($record['counterparty_name'] ?? ''));
                $args['target'] = $target !== '' ? $target : lang('UI.notificationUnknownRecordTarget');
                break;
        }
        return lang('UI.notificationMessage' . ucfirst($type) . $suffix . 'Detailed', $args);
    }

    private function getAppointmentTypeLabel(string $appointmentType): string
    {
        $typeKeyMap = [
            'consultation' => 'appointmentTypeConsultation',
            'treatment' => 'appointmentTypeTreatment',
            'follow_up' => 'appointmentTypeFollowUp',
            'emergency' => 'appointmentTypeEmergency',
            'cleaning' => 'appointmentTypeCleaning',
            'checkup' => 'appointmentTypeCheckup',
        ];

        $key = $typeKeyMap[$appointmentType] ?? null;
        if ($key === null) {
            return ucwords(str_replace('_', ' ', $appointmentType));
        }

        return lang('UI.' . $key);
    }

    private function getFinanceTransactionLabel(string $transactionType): string
    {
        $candidate = lang('Finance.' . $transactionType);
        if (is_string($candidate) && $candidate !== '' && $candidate !== 'Finance.' . $transactionType) {
            return $candidate;
        }

        return ucwords(str_replace('_', ' ', $transactionType));
    }

    private function getExaminationTypeLabel(string $examinationType): string
    {
        $candidate = lang('Examination.type_' . $examinationType);
        if (is_string($candidate) && $candidate !== '' && $candidate !== 'Examination.type_' . $examinationType) {
            return $candidate;
        }

        return ucwords(str_replace('_', ' ', $examinationType));
    }

    private function shouldUseActivityDescriptionForLocale(string $description): bool
    {
        $locale = service('request')->getLocale();
        $isArabic = preg_match('/[\x{0600}-\x{06FF}]/u', $description) === 1;

        if ($locale === 'ar') {
            return $isArabic;
        }

        return !$isArabic;
    }

    /**
     * Get client IP address
     */
    private function getClientIP(): string
    {
        // Reuse the same socket-peer/proxy allowlist semantics as authentication.
        // Untrusted Client-IP/X-Forwarded-For headers must not rewrite audit attribution.
        return \Config\Services::request()->getIPAddress();
    }

    /**
     * Get user agent
     */
    private function getUserAgent()
    {
        return $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
    }

    /**
     * Get activities for specific entity
     */
    public function getEntityActivities($entityType, $entityId, $limit = 20, $clinicId = null)
    {
        if (!$clinicId) {
            return [];
        }

        return $this->db->table('activity_logs al')
            ->select('al.*, u.first_name, u.last_name')
            ->join('users u', 'u.id = al.user_id', 'left')
            ->where('al.clinic_id', $clinicId)
            ->where('al.entity_type', $entityType)
            ->where('al.entity_id', $entityId)
            ->orderBy('al.created_at', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }

    /**
     * Get user activities
     */
    public function getUserActivities($userId, $limit = 50, $clinicId = null)
    {
        if (!$clinicId) {
            return [];
        }

        return $this->db->table('activity_logs al')
            ->select('al.*, u.first_name, u.last_name')
            ->join('users u', 'u.id = al.user_id', 'left')
            ->where('al.clinic_id', $clinicId)
            ->where('al.user_id', $userId)
            ->orderBy('al.created_at', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }
}
