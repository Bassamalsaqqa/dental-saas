<?php

namespace App\Services;

use App\Models\NotificationAttemptModel;
use App\Models\NotificationModel;

final class WhatsAppDeliveryEvidence
{
    public function latestTest(int $clinicId): string
    {
        if ($clinicId <= 0) {
            return 'unknown';
        }

        try {
            // Query the ledger itself so an unclaimed test supersedes older receipts.
            $marker = "JSON_EXTRACT(IF(JSON_VALID(payload_json), payload_json, '{}'), '$.control_plane_test')";
            $row = (new NotificationModel())
                ->select('status, failure_reason')
                ->forClinic($clinicId)
                ->where('channel_type', 'whatsapp')
                ->where('recipient_type', 'external')
                ->where("JSON_TYPE($marker) = 'BOOLEAN' AND JSON_UNQUOTE($marker) = 'true'", null, false)
                ->orderBy('id', 'DESC')
                ->first();
        } catch (\Throwable) {
            log_message('warning', 'WHATSAPP_TEST_LOOKUP_FAILED');
            return 'unknown';
        }

        return match ($row['status'] ?? null) {
            'pending', 'processing' => 'pending',
            'blocked' => 'blocked',
            default => $this->outcome($row),
        };
    }

    public function latestAttempt(int $clinicId): string
    {
        if ($clinicId <= 0) {
            return 'unknown';
        }

        try {
            $row = (new NotificationAttemptModel())
                ->select('status, error_code')
                ->forClinic($clinicId)
                ->where('channel_type', 'whatsapp')
                ->orderBy('id', 'DESC')
                ->first();
        } catch (\Throwable) {
            log_message('warning', 'WHATSAPP_ATTEMPT_LOOKUP_FAILED');
            return 'unknown';
        }

        return $this->outcome($row);
    }

    private function outcome(?array $row): string
    {
        if ($row === null) {
            return 'none';
        }

        if (!in_array($row['status'] ?? '', ['delivered', 'read'], true)
            && in_array($row['error_code'] ?? $row['failure_reason'] ?? '', [
                'WA_OUTCOME_UNKNOWN', 'WA_NETWORK_EXCEPTION',
                'WA_SEND_FAILED:WA_OUTCOME_UNKNOWN', 'WA_SEND_FAILED:WA_NETWORK_EXCEPTION',
            ], true)) {
            return 'uncertain';
        }

        return match ($row['status'] ?? null) {
            'sent' => 'recorded',
            'delivered', 'read' => 'delivered',
            'failed', 'failed_permanent', 'rate_limited' => 'failed',
            default => 'unknown',
        };
    }
}
