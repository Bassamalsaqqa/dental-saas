<?php

namespace App\Services\NotificationDrivers;

use App\Libraries\DeliveryAwareEmail;
use App\Models\ClinicUserModel;
use App\Models\PatientModel;

class EmailDriver
{
    protected ClinicUserModel $clinicUserModel;
    protected PatientModel $patientModel;

    public function __construct()
    {
        $this->clinicUserModel = new ClinicUserModel();
        $this->patientModel = new PatientModel();
    }

    /**
     * @param array $notification Row from notifications table
     * @param int $clinicId
     * @param array $config Decrypted email channel config
     * @return array
     */
    public function send(array $notification, int $clinicId, array $config): array
    {
        $payload = json_decode($notification['payload_json'] ?? '{}', true) ?? [];
        $recipientEmail = $this->resolveRecipientEmail($notification, $clinicId);

        if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'notification_status' => 'blocked',
                'failure_reason' => ($notification['recipient_type'] ?? '') === 'patient'
                    ? 'PATIENT_EMAIL_MISSING'
                    : 'USER_EMAIL_MISSING',
                'attempt_status' => 'failed_permanent',
                'error_code' => 'RECIPIENT_EMAIL_MISSING',
                'error_message' => 'Recipient email address is missing or invalid in tenant scope.',
                'retryable' => false,
            ];
        }

        $emailService = \Config\Services::email();
        $emailService->initialize([
            'protocol' => 'smtp',
            'SMTPHost' => $config['smtp_host'] ?? '',
            'SMTPUser' => $config['smtp_user'] ?? '',
            'SMTPPass' => $config['smtp_pass'] ?? '',
            'SMTPPort' => (int) ($config['smtp_port'] ?? 587),
            'SMTPCrypto' => $config['smtp_crypto'] ?? 'tls',
            'mailType' => 'html',
            'charset' => 'utf-8',
            'newline' => "\r\n",
        ]);

        $fromEmail = $config['smtp_from_email'] ?? ($config['smtp_user'] ?? '');
        $fromName = $config['smtp_from_name'] ?? 'Clinic Notification';

        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'notification_status' => 'failed',
                'failure_reason' => 'SMTP_FROM_ADDRESS_MISSING',
                'attempt_status' => 'failed_permanent',
                'error_code' => 'SMTP_FROM_ADDRESS_MISSING',
                'error_message' => 'SMTP from address is missing or invalid.',
                'retryable' => false,
            ];
        }

        $emailService->setFrom($fromEmail, $fromName);
        $emailService->setTo($recipientEmail);
        $emailService->setSubject($payload['subject'] ?? 'Notification');
        $emailService->setMessage($payload['body'] ?? ($payload['message'] ?? ''));

        $sent = false;
        $error = 'SMTP_OUTCOME_UNKNOWN';
        try {
            $sent = $emailService->send();
            if ($emailService instanceof DeliveryAwareEmail) {
                $error = $emailService->dataOutcome() ?? 'SMTP_NOT_SUBMITTED';
            }
        } catch (\Throwable) {
            $error = $emailService instanceof DeliveryAwareEmail
                ? ($emailService->dataOutcome() ?? 'SMTP_EXCEPTION') : 'SMTP_EXCEPTION';
        }
        // A successful DATA reply survives even if the connection fails during QUIT.
        if ($error === 'SMTP_ACCEPTED' || ($sent && !$emailService instanceof DeliveryAwareEmail)) {
            return [
                'notification_status' => 'sent',
                'failure_reason' => null,
                'attempt_status' => 'sent',
                'error_code' => null,
                'error_message' => null,
                'retryable' => false,
            ];
        }

        return [
            'notification_status' => 'failed',
            'failure_reason' => $error,
            'attempt_status' => 'failed',
            'error_code' => $error,
            'error_message' => in_array($error, ['SMTP_NOT_SUBMITTED', 'SMTP_REJECTED'], true)
                ? 'The mail service did not accept the message.'
                : 'The mail service could not confirm delivery.',
            'retryable' => false,
        ];
    }

    private function resolveRecipientEmail(array $notification, int $clinicId): ?string
    {
        $type = $notification['recipient_type'] ?? '';
        $recipientId = (int) ($notification['recipient_id'] ?? 0);

        if ($type === 'user') {
            return $this->clinicUserModel->notificationRecipient($clinicId, $recipientId)['email'] ?? null;
        }

        if ($type === 'patient') {
            $patient = $recipientId ? $this->patientModel->findByClinic($clinicId, $recipientId) : null;
            return $patient['email'] ?? null;
        }

        if ($type === 'external') {
            $address = trim((string) ($notification['recipient_address'] ?? ''));
            return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
        }

        return null;
    }
}
