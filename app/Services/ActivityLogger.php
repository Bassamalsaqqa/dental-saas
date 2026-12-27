<?php

namespace App\Services;

use App\Models\ActivityLogModel;

class ActivityLogger
{
    protected $activityLogModel;

    public function __construct(?ActivityLogModel $activityLogModel = null)
    {
        $this->activityLogModel = $activityLogModel ?? new ActivityLogModel();
    }

    private const DEFAULT_MESSAGES = [
        'patient' => [
            'create'=>'PatientCreate', 'update'=>'PatientUpdate', 'delete'=>'PatientDelete',
        ],
        'appointment' => [
            'create'=>'AppointmentCreate', 'update'=>'AppointmentUpdate',
            'cancel'=>'AppointmentCancel', 'reschedule'=>'AppointmentUpdate',
        ],
        'examination' => [
            'create'=>'ExaminationCreate', 'update'=>'ExaminationUpdate', 'complete'=>'ExaminationUpdate',
        ],
        'treatment' => [
            'create'=>'TreatmentCreate', 'update'=>'TreatmentUpdate',
            'complete'=>'TreatmentComplete', 'cancel'=>'TreatmentUpdate',
        ],
        'inventory' => [
            'create'=>'InventoryCreate', 'update'=>'InventoryUpdate', 'delete'=>'InventoryUpdate',
            'low_stock'=>'InventoryLowStock', 'usage'=>'InventoryUpdate',
        ],
        'finance' => [
            'create'=>'FinanceCreate', 'update'=>'FinanceUpdate', 'refund'=>'FinanceUpdate',
        ],
    ];

    private function logEntity($action, string $type, $id, $description, ...$metadata)
    {
        $userId = session()->get('user_id');
        if (!$userId) return false;

        if (!$description) {
            $message = self::DEFAULT_MESSAGES[$type][$action] ?? 'SystemActivity';
            $args = $message === 'InventoryLowStock' ? [] : ['name'=>lang('UI.notificationUnknownUser')];
            $description = lang('UI.notificationMessage'.$message, $args);
        }

        return $this->activityLogModel->logActivity($userId, $action, $type, $id, $description, ...$metadata);
    }

    public function logPatientActivity($action, $patientId, $description = '')
    {
        return $this->logEntity($action, 'patient', $patientId, $description);
    }

    public function logAppointmentActivity($action, $appointmentId, $description = '', $metadata = null)
    {
        return $this->logEntity($action, 'appointment', $appointmentId, $description, $metadata);
    }

    public function logExaminationActivity($action, $examinationId, $description = '')
    {
        return $this->logEntity($action, 'examination', $examinationId, $description);
    }

    public function logTreatmentActivity($action, $treatmentId, $description = '')
    {
        return $this->logEntity($action, 'treatment', $treatmentId, $description);
    }

    public function logInventoryActivity($action, $inventoryId = null, $description = '')
    {
        return $this->logEntity($action, 'inventory', $inventoryId, $description);
    }

    public function logFinanceActivity($action, $financeId, $description = '', ?array $metadata = null)
    {
        return $this->logEntity($action, 'finance', $financeId, $description, $metadata);
    }

    public function logPrescriptionActivity($action, $prescriptionId, $description = '')
    {
        return $this->logEntity($action, 'prescription', $prescriptionId, $description);
    }

    public function logUserActivity($action, $targetUserId, $description = '')
    {
        return $this->logEntity($action, 'user', $targetUserId, $description);
    }

    /**
     * Log custom activity
     */
    public function logCustomActivity($action, $entityType, $entityId = null, $description = '')
    {
        $userId = session()->get('user_id');
        if (!$userId) return false;

        return $this->activityLogModel->logActivity(
            $userId,
            $action,
            $entityType,
            $entityId,
            $description
        );
    }

    /**
     * Get recent activities for a specific entity
     */
    public function getEntityActivities($entityType, $entityId, $limit = 20)
    {
        $clinicId = session()->get('active_clinic_id');
        return $this->activityLogModel->getEntityActivities($entityType, $entityId, $limit, $clinicId);
    }

    /**
     * Get user activities
     */
    public function getUserActivities($userId, $limit = 50)
    {
        $clinicId = session()->get('active_clinic_id');
        return $this->activityLogModel->getUserActivities($userId, $limit, $clinicId);
    }
}
