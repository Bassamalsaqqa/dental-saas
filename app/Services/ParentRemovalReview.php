<?php

namespace App\Services;

use App\Libraries\RecordRevision;
use App\Libraries\StudioContext;
use CodeIgniter\Database\ConnectionInterface;

/** First-party removal reviews only. Route filters still own authorization. */
final class ParentRemovalReview
{
    public function __construct(private ConnectionInterface $db)
    {
    }

    public function details(string $module, array $record): ?string
    {
        try {
            $guard = new FinancialParentDeletionGuard($this->db);
            if (!$guard->canReviewRemoval($module, (int) $record['clinic_id'], (int) $record['id'])) {
                return null;
            }
            return $this->revision($module, $record, $this->context(false));
        } catch (\Throwable $error) {
            // Unavailable history must prevent removal without blocking access to care.
            log_message('error', 'Removal review unavailable for {module}: {type}', [
                'module' => $module, 'type' => get_class($error),
            ]);
            return null;
        }
    }

    /** Stamp the bounded directory snapshot. Only the deletion guard decides linked history. */
    public function patientDirectory(array $patients): array
    {
        if (!$patients) {
            return [];
        }
        try {
            $context = $this->context(false);
            if (!$context) {
                return [];
            }
            $revisions = [];
            foreach ($patients as $patient) {
                $revisions[(int) $patient['id']] = $this->revision('patients', $patient, $context);
            }
            return $revisions;
        } catch (\Throwable $error) {
            log_message('error', 'Directory removal review unavailable: {type}', ['type' => get_class($error)]);
            return [];
        }
    }

    /** Called with the guard's current FOR UPDATE row, after its linked-history checks. */
    public function check(string $module, array $locked, string $submitted): void
    {
        if ((int) $this->db->transDepth !== 1 || !$this->db->transStatus()) {
            throw new \LogicException('Removal review requires the deletion transaction.');
        }
        RecordRevision::check($submitted, $this->revision($module, $locked, $this->context(true)) ?? '');
    }

    private function context(bool $lock): ?array
    {
        $clinic = (int) session('active_clinic_id');
        $user = (int) session('user_id');
        if ($clinic <= 0 || $user <= 0 || session('global_mode') === true) {
            return null;
        }
        $context = ['studio' => StudioContext::marker()];
        if (session('is_impersonating') === true) {
            if ((int) session('impersonated_clinic_id') !== $clinic) {
                return null;
            }
        } else {
            // A removed and recreated membership may have the same user and role.
            $table = $this->db->escapeIdentifiers($this->db->prefixTable('clinic_users'));
            $membership = $this->db->query(
                "SELECT id, role_id FROM {$table} WHERE clinic_id = ? AND user_id = ? AND status = 'active'"
                    . ($lock ? ' FOR UPDATE' : ''), [$clinic, $user]
            )->getRowArray();
            if (!$membership || (session('active_clinic_membership_id') !== null
                && (int) session('active_clinic_membership_id') !== (int) $membership['id'])) {
                return null;
            }
            $context += $membership;
        }
        return $context;
    }

    private function revision(string $module, array $record, ?array $context): ?string
    {
        if (!$context || (int) session('active_clinic_id') !== (int) $record['clinic_id'] || !empty($record['deleted_at'])) {
            return null;
        }

        // Exclude only the aliases joined by Details. Keep all stored fields, including
        // patient names, clinical content and ownership, even for same-second updates.
        unset($record['creator_first_name'], $record['creator_last_name']);
        if ($module === 'examinations') {
            unset($record['first_name'], $record['last_name'], $record['gender'], $record['patient_number']);
        }
        return RecordRevision::of($module . '-removal', $context, $record);
    }
}
