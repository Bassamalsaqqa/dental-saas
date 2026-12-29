<?php

namespace App\Controllers;

use App\Controllers\BaseController;
use App\Models\NotificationModel;
use App\Models\NotificationAttemptModel;
use App\Services\NotificationService;

class NotificationLedger extends BaseController
{
    protected $notificationModel;
    protected $notificationService;

    public function __construct()
    {
        $this->notificationModel = new NotificationModel();
        $this->notificationService = new NotificationService();
    }

    public function index()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/dashboard');
        }

        $status = $this->request->getGet('status');
        $channel = $this->request->getGet('channel');
        
        $query = $this->notificationModel->where('clinic_id', $clinicId);
        
        if ($status) {
            $query->where('status', $status);
        }
        if ($channel) {
            $query->where('channel_type', $channel);
        }

        $data = [
            'title' => lang('Studio.nlTitle'),
            'notifications' => $query->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->paginate(100),
            'pager' => $this->notificationModel->pager,
            'filters' => ['status' => $status, 'channel' => $channel]
        ];

        // An earlier failed row stays visible once its own retry exists.
        $ids = array_column($data['notifications'], 'id');
        $data['retried'] = $ids ? array_flip($this->notificationModel
            ->where('clinic_id', $clinicId)->whereIn('parent_notification_id', $ids)
            ->distinct()->findColumn('parent_notification_id') ?? []) : [];

        $attempts = (new NotificationAttemptModel())->deliveryHistory((int) $clinicId, $ids);
        // Historical mail failures may contain provider headers or exception details.
        foreach ($data['notifications'] as $index => $note) {
            $history = $attempts[(int) $note['id']][$note['channel_type']] ?? [];
            $data['notifications'][$index]['check_delivery'] = NotificationService::requiresDeliveryCheck($note, $history);
            if ($note['channel_type'] === 'email'
                && preg_match('/^(SMTP_SEND_FAILED|SMTP_EXCEPTION):/', (string) $note['failure_reason'], $match)) {
                $data['notifications'][$index]['failure_reason'] = $match[1];
            }
        }

        return $this->view('notifications/ledger', $data);
    }

    public function retry($id)
    {
        $clinicId = session()->get('active_clinic_id');
        $isGlobal = session()->get('global_mode');
        if (!$clinicId && !$isGlobal) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'No context']);
        }

        try {
            $userId = session()->get('user_id');
            $original = $this->notificationModel->find($id);
            if (!$original) {
                return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Notification not found']);
            }

            // Superadmin in global_mode can retry any clinic. Tenant admins only their clinic.
            if ($isGlobal) {
                $clinicId = $original['clinic_id'];
            }

            $this->notificationService->retryNotification($id, $userId, $clinicId);

            return $this->response->setJSON(['success' => true, 'message' => 'Retry queued in ledger.']);
        } catch (\Exception $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
