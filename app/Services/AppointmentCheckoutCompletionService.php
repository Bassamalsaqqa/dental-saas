<?php

namespace App\Services;

use DomainException;

final class AppointmentCheckoutCompletionService
{
    public function __construct(private ?AppointmentCheckoutService $checkout = null)
    {
        $this->checkout ??= new AppointmentCheckoutService();
    }

    /** An appointment lock alone cannot stop a concurrent exam, treatment or charge change.
     * InnoDB holds shared locks on the rows and ranges used in the review until the visit write commits.
     * SET TRANSACTION applies only to the immediately following transaction.
     */
    public static function beginReview(\CodeIgniter\Database\BaseConnection $db): void
    {
        if ($db->transDepth !== 0 || !$db->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE') || !$db->transBegin()) {
            throw new \RuntimeException('Cannot protect checkout review.');
        }
    }

    public function assess(int $clinicId, int $appointmentId): array
    {
        return $this->assessReview($this->checkout->review($clinicId, $appointmentId));
    }

    public function assessReview(array $review): array
    {
        $visit = $review['appointment'] ?? [];
        $needsExam = in_array($visit['status'] ?? '', ['in_chair', 'checkout'], true)
            && !array_filter($review['examinations'] ?? [], static fn(array $exam): bool =>
                empty($exam['entered_in_error']) && ClinicalEncounterActionResolver::belongsToVisit((int) ($visit['clinic_id'] ?? 0), $visit, $exam)
                && in_array($exam['status'] ?? '', \App\Models\ExaminationModel::VISIT_STATUSES, true)
            );
        $issues = [];
        $hasClinicalRecords = !empty($review['examinations'])
            || !empty($review['treatments'])
            || !empty($review['procedures']);

        if (($review['clinical_state'] ?? '') === 'needs_review') {
            $issues[] = ['code' => 'clinical_work_unresolved', 'category' => 'clinical'];
        }

        if (!empty($review['has_mixed_invoiceable_currencies'])) {
            $issues[] = ['code' => 'mixed_currency_charges', 'category' => 'billing'];
        } elseif (($review['billing_state'] ?? '') === 'ready_to_invoice') {
            $issues[] = ['code' => 'charges_uninvoiced', 'category' => 'billing'];
        }

        if (($review['settlement_state'] ?? '') === 'balance_due') {
            $issues[] = ['code' => 'balance_due', 'category' => 'payment'];
        }

        if (($review['link_basis'] ?? '') !== 'explicit' && $hasClinicalRecords) {
            $issues[] = ['code' => 'contextual_link_review', 'category' => 'clinical'];
        }

        return [
            'issues' => $issues,
            'issue_codes' => array_column($issues, 'code'),
            'requires_examination' => $needsExam,
            'requires_override' => !$needsExam && $issues !== [],
            'can_complete_without_override' => !$needsExam && $issues === [],
            // Preserve manual review policy. Only an unambiguous handoff may be skipped.
            'can_skip_reception' => !$needsExam && !$issues
                && empty($review['summary']['invoice_currency_mismatch'])
                && empty($review['summary']['currency_mismatch'])
                && in_array($review['billing_state'] ?? '', ['not_captured','invoiced'], true)
                && in_array($review['settlement_state'] ?? '', ['no_invoice','settled'], true),
        ];
    }

    public function authorize(array $assessment, bool $override, ?string $reason): array
    {
        if (!empty($assessment['requires_examination'])) {
            throw new DomainException(lang('DoctorScheduleSettings.examRequired'));
        }
        if (empty($assessment['requires_override'])) {
            return ['override' => false, 'reason' => null, 'issue_codes' => []];
        }

        if (!$override) {
            throw new DomainException('Checkout review requires acknowledgement before completion.');
        }

        $reason = trim((string) $reason);
        $length = mb_strlen($reason);
        if ($length < 10 || $length > 500) {
            throw new DomainException('Checkout completion reason must be between 10 and 500 characters.');
        }

        return [
            'override' => true,
            'reason' => $reason,
            'issue_codes' => array_values(array_map('strval', $assessment['issue_codes'] ?? [])),
        ];
    }
}
