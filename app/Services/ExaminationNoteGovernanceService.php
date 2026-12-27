<?php

namespace App\Services;

use App\Libraries\RecordRevision;
use CodeIgniter\Database\BaseConnection;
use DomainException;

class ExaminationNoteGovernanceService
{
    private const SNAPSHOT_FIELDS = [
        'examination_id', 'patient_id', 'appointment_id', 'examination_date', 'examination_type',
        'chief_complaint', 'history_of_present_illness', 'medical_history', 'dental_history',
        'health_update_medical_changes', 'health_update_medication_changes',
        'health_update_allergies_reactions', 'health_update_pregnancy',
        'health_update_current_symptoms', 'health_update_details',
        'clinical_findings', 'diagnosis', 'prognosis', 'recommendations', 'examination_notes', 'status',
        'treating_user_id', 'treating_name_snapshot', 'source_schedule_revision',
        'created_by', 'created_at', 'updated_at',
    ];

    public function __construct(private ?BaseConnection $db = null)
    {
        $this->db ??= \Config\Database::connect();
    }

    /** Details joins display names. Compare only the examination and its signed fields. */
    public static function revision(array $exam): string
    {
        $fields = ['clinic_id', 'id', 'deleted_at', ...self::SNAPSHOT_FIELDS];
        return RecordRevision::of('examination', array_intersect_key($exam, array_flip($fields)));
    }

    public function state(int $clinicId, int $examinationId): array
    {
        $signature = $this->db->table('examination_note_signatures')
            ->where('clinic_id', $clinicId)
            ->where('examination_id', $examinationId)
            ->get()->getRowArray();

        $addenda = [];
        if ($signature) {
            $addenda = $this->db->table('examination_note_addenda')
                ->where('clinic_id', $clinicId)
                ->where('examination_id', $examinationId)
                ->where('signature_id', $signature['id'])
                ->orderBy('created_at', 'ASC')
                ->orderBy('id', 'ASC')
                ->get()->getResultArray();
        }

        return ['signed' => $signature !== null, 'signature' => $signature, 'addenda' => $addenda];
    }

    /** The v1 digest covers the original JSON bytes, including nulls and field order. */
    public function printableNote(int $clinic, array $exam): array
    {
        $id = (int) $exam['id'];
        $scope = ['clinic_id' => $clinic, 'examination_id' => $id];
        $signature = $this->db->table('examination_note_signatures')->where($scope)->get()->getRowArray();
        // A moved final correction cannot be detected from the remaining hash chain alone.
        $entries = $this->db->table('examination_note_addenda')->where('clinic_id', $clinic)
            ->groupStart()->where('examination_id', $id)->orWhere('signature_id', $signature['id'] ?? null)->groupEnd()
            ->orderBy('created_at')->orderBy('id')->get()->getResultArray();
        if (!$signature && !$entries) {
            return [$exam, null, []];
        }
        $invalid = new DomainException('Inconsistent examination evidence.');
        if (!$signature || $signature['attestation_version'] !== 'v1'
            || (int) $signature['patient_id'] !== (int) $exam['patient_id']) {
            throw $invalid;
        }
        $raw = $signature['snapshot_json'];
        $hash = hash('sha256', implode('|', [$clinic, $id, $signature['signed_by_user_id'], $signature['signed_at'], $raw]));
        if (!hash_equals($hash, $signature['content_hash'])) {
            throw $invalid;
        }
        $note = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        $legacy = array_values(array_diff(self::SNAPSHOT_FIELDS, [
            'treating_user_id', 'treating_name_snapshot', 'source_schedule_revision',
        ]));
        if (!is_array($note) || !in_array(array_keys($note), [self::SNAPSHOT_FIELDS, $legacy], true)
            || $note['status'] !== 'completed' || !in_array($note['patient_id'], [(int) $exam['patient_id'], (string) $exam['patient_id']], true)
            || !is_string($note['examination_id']) || trim($note['examination_id']) === '') {
            throw $invalid;
        }
        $numeric = ['patient_id', 'appointment_id', 'created_by', 'treating_user_id', 'source_schedule_revision'];
        foreach ($note as $field => $value) {
            if ($value === null) {
                continue;
            }
            if (in_array($field, $numeric, true)) {
                $valid = (is_int($value) || is_string($value)) && ctype_digit((string) $value);
            } elseif (str_starts_with($field, 'health_update_') && $field !== 'health_update_details') {
                $valid = in_array($value, ['0', '1', 0, 1], true);
            } else {
                $valid = is_string($value);
            }
            if (!$valid) {
                throw $invalid;
            }
        }
        foreach ($entries as $entry) {
            if ((int) $entry['examination_id'] !== $id || $entry['created_at'] < $signature['signed_at'] || (int) $entry['signature_id'] !== (int) $signature['id']
                || !hash_equals($hash, $entry['previous_hash'])) {
                throw $invalid;
            }
            $hash = hash('sha256', implode('|', [$hash, $clinic, $id, $entry['added_by_user_id'],
                $entry['created_at'], $entry['reason'], $entry['body']]));
            if (!hash_equals($hash, $entry['content_hash'])) {
                throw $invalid;
            }
        }
        ExaminationError::marked($entries);
        return [$note, $signature, $entries];
    }

    public function isSigned(int $clinicId, int $examinationId): bool
    {
        return $this->db->table('examination_note_signatures')
            ->where('clinic_id', $clinicId)
            ->where('examination_id', $examinationId)
            ->countAllResults() > 0;
    }

    /** Patient-specific narratives can exist without any structured answers. */
    public static function hasHealthHistory(array $exam): bool
    {
        foreach (['medical_history', 'health_update_details', 'history_of_present_illness', 'dental_history',
            'clinical_findings', 'diagnosis', 'prognosis', 'recommendations', 'examination_notes'] as $field) {
            if (trim((string) ($exam[$field] ?? '')) !== '') return true;
        }
        return !empty($exam['health_update_medical_changes'])
            || !empty($exam['health_update_medication_changes'])
            || !empty($exam['health_update_allergies_reactions'])
            || !empty($exam['health_update_pregnancy'])
            || !empty($exam['health_update_current_symptoms']);
    }

    /** Shared edit/sign serialization: clinic -> patient(s) -> examination -> signature.
     * The callback must keep all mandatory narrative/audit/snapshot writes on this DB.
     * Notifications and filesystem operations belong outside this transaction.
     */
    public function updateUnsignedWithLock(
        int $clinicId, int $examinationId, int $patientId, mixed $reviewedRevision, callable $write
    ): bool
    {
        $this->beginOwnedTransaction();
        try {
            $locked = $this->lockUnsignedExamination($clinicId, $examinationId, $patientId);
            RecordRevision::check($reviewedRevision, self::revision($locked));
            if (!empty($locked['appointment_id']) && (int) $locked['patient_id'] !== $patientId) {
                throw new DomainException(lang('DoctorScheduleSettings.linkedPatient'));
            }
            if ((int) $locked['patient_id'] !== $patientId && self::hasHealthHistory($locked)) {
                throw new DomainException(lang('Examination.history_patient_locked'));
            }
            $completed = $write($locked);
            if (!is_bool($completed) || (int) $this->db->transDepth !== 1 || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new DomainException('Unable to confirm examination update commit.');
            }
            return $completed;
        } catch (\Throwable $e) {
            while ((int) $this->db->transDepth > 0) {
                if (!$this->db->transRollback()) {
                    throw new DomainException('Examination update requires reconciliation; rollback could not be confirmed.', 0, $e);
                }
            }
            throw $e;
        }
    }

    private function beginOwnedTransaction(): void
    {
        if ((int) $this->db->transDepth !== 0 || !$this->db->transStatus() || !$this->db->transBegin()) {
            throw new DomainException('A healthy exclusively owned examination transaction is required.');
        }
    }

    public function assertCopySource(int $clinicId, int $id, int $patientId): void
    {
        $source = $this->lockUnsignedExamination($clinicId, $id);
        if ((int) $source['patient_id'] !== $patientId || !empty($source['deleted_at'])) {
            throw new DomainException(lang('Studio.copyUnavailable'));
        }
    }

    private function lockUnsignedExamination(int $clinicId, int $examinationId, ?int $targetPatientId = null): array
    {
        $row = fn(string $sql, array $args) => $this->db->query($sql, $args)->getRowArray();
        if (!$row('SELECT id FROM clinics WHERE id=? FOR UPDATE', [$clinicId])) {
            throw new DomainException('Clinic not found.');
        }
        $hint = $row('SELECT patient_id FROM examinations WHERE clinic_id=? AND id=?', [$clinicId, $examinationId]);
        if (!$hint) { throw new DomainException('Examination not found.'); }
        $patientIds = array_unique([(int) $hint['patient_id'], $targetPatientId ?? (int) $hint['patient_id']]);
        sort($patientIds, SORT_NUMERIC);
        foreach ($patientIds as $patientId) {
            if (!$row('SELECT id FROM patients WHERE clinic_id=? AND id=? FOR UPDATE', [$clinicId, $patientId])) {
                throw new DomainException('Patient not found in this clinic.');
            }
        }
        $examination = $row('SELECT * FROM examinations WHERE clinic_id=? AND id=? FOR UPDATE', [$clinicId, $examinationId]);
        if (!$examination || (int) $examination['patient_id'] !== (int) $hint['patient_id']) {
            throw new DomainException('Examination ownership changed; reload before continuing.');
        }
        $this->assertUnsignedInTransaction($clinicId, $examinationId);
        return $examination;
    }

    /** Caller owns clinic/examination locks; use a current read, never an old MVCC snapshot. */
    public function assertUnsignedInTransaction(int $clinicId, int $examinationId): void
    {
        if ((int) $this->db->transDepth !== 1 || !$this->db->transStatus()) {
            throw new DomainException('Unsigned-state validation requires an owned healthy transaction.');
        }
        if ($this->db->query('SELECT id FROM examination_note_signatures WHERE clinic_id=? AND examination_id=? FOR UPDATE',
            [$clinicId, $examinationId])->getRowArray()) {
            throw new DomainException('This clinical note is already signed.');
        }
    }

    public function sign(
        int $clinicId, int $examinationId, int $actorUserId, string $actorName, mixed $reviewedRevision
    ): array
    {
        $this->beginOwnedTransaction();
        try {
            $examination = $this->lockUnsignedExamination($clinicId, $examinationId);
            RecordRevision::check($reviewedRevision, self::revision($examination));
            if (($examination['status'] ?? '') !== 'completed') {
                throw new DomainException('Complete the examination before signing the clinical note.');
            }
            if ($this->isSigned($clinicId, $examinationId)) {
                throw new DomainException('This clinical note is already signed.');
            }

            $snapshot = [];
            foreach (self::SNAPSHOT_FIELDS as $field) {
                $snapshot[$field] = $examination[$field] ?? null;
            }
            $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $signedAt = date('Y-m-d H:i:s');
            $contentHash = hash('sha256', $clinicId . '|' . $examinationId . '|' . $actorUserId . '|' . $signedAt . '|' . $snapshotJson);

            $written = $this->db->table('examination_note_signatures')->insert([
                'clinic_id' => $clinicId,
                'examination_id' => $examinationId,
                'patient_id' => (int) $examination['patient_id'],
                'signed_by_user_id' => $actorUserId,
                'signed_by_name' => trim($actorName),
                'signed_at' => $signedAt,
                'attestation_version' => 'v1',
                'snapshot_json' => $snapshotJson,
                'content_hash' => $contentHash,
                'created_at' => $signedAt,
            ]);

            if (!$written || (int) $this->db->transDepth !== 1 || $this->db->transStatus() === false) {
                throw new DomainException('Unable to sign the clinical note.');
            }
            $state = $this->state($clinicId, $examinationId);
            if (!$this->db->transCommit()) { throw new DomainException('Unable to confirm clinical note signature commit.'); }
            return $state;
        } catch (\Throwable $e) {
            while ((int) $this->db->transDepth > 0) {
                if (!$this->db->transRollback()) { throw new DomainException('Signature rollback could not be confirmed.', 0, $e); }
            }
            if ($e instanceof DomainException) {
                throw $e;
            }
            throw new DomainException('Unable to sign the clinical note.', 0, $e);
        }
    }

    protected function appendTimestamp(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** Count the minimum on a copy. Preserve internal spacing, joiners and Arabic marks in the evidence. */
    public static function visibleLength(string $text): int
    {
        $visible = preg_replace('/(?!\s)[\p{Cf}\p{Cc}\x{2800}]/u', '', $text);
        if ($visible === null) return 0;
        $visible = preg_replace_callback('/[^\x00-\x7f]/u', static fn(array $match): string =>
            \IntlChar::hasBinaryProperty($match[0], \IntlChar::PROPERTY_DEFAULT_IGNORABLE_CODE_POINT) ? '' : $match[0], $visible);
        return mb_strlen(trim(preg_replace('/\s+/u', ' ', $visible ?? '') ?? ''), 'UTF-8');
    }

    public function addAddendum(
        int $clinicId,
        int $examinationId,
        int $actorUserId,
        string $actorName,
        string $reason,
        string $body
    ): array {
        if (trim($reason) === ExaminationError::REASON) {
            throw new DomainException('Reserved correction.');
        }
        return $this->append($clinicId, $examinationId, $actorUserId, $actorName, $reason, $body);
    }

    public function markEnteredInError(int $clinic, int $exam, int $actor, string $name, string $revision): array
    {
        return $this->append($clinic, $exam, $actor, $name, ExaminationError::REASON, ExaminationError::BODY, $revision);
    }

    private function append(int $clinicId, int $examinationId, int $actorUserId, string $actorName,
        string $reason, string $body, ?string $revision = null): array
    {
        $reason = trim($reason);
        $body = trim($body);
        if (mb_strlen($reason) > 255 || self::visibleLength($reason) === 0) {
            throw new DomainException('Addendum reason is required and must not exceed 255 characters.');
        }
        if (mb_strlen($body) > 10000 || self::visibleLength($body) < 3) {
            throw new DomainException('Addendum text must be between 3 and 10000 characters.');
        }

        $this->beginOwnedTransaction();
        try {
            if ($revision !== null) {
                // Take the billing lock before establishing a consistent read snapshot.
                (new FinanceCreationGuard($this->db))->lockParents($clinicId);
            }
            // Serialize even the first append, when there is no tip row to lock.
            $signature = $this->db->query(
                'SELECT id, content_hash, signed_at FROM examination_note_signatures WHERE clinic_id=? AND examination_id=? FOR UPDATE',
                [$clinicId, $examinationId]
            )->getRowArray();
            if (!$signature) {
                throw new DomainException('Sign the clinical note before adding an addendum.');
            }
            $tip = $this->db->query(
                'SELECT content_hash, created_at FROM examination_note_addenda
                 WHERE clinic_id=? AND examination_id=? AND signature_id=?
                 ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE',
                [$clinicId, $examinationId, $signature['id']]
            )->getRowArray();
            $exam = $this->db->table('examinations')->select('id, patient_id')
                ->where(['clinic_id' => $clinicId, 'id' => $examinationId])->get()->getRowArray();
            if (!$exam) {
                throw new DomainException('Missing examination.');
            }
            [, , $entries] = $this->printableNote($clinicId, $exam);
            if (ExaminationError::marked($entries)) {
                throw new DomainException('Already corrected.');
            }
            $previousHash = (string) ($tip ?? $signature)['content_hash'];
            if ($revision !== null) {
                ClinicalWriteTransaction::lockParents($this->db, $clinicId, $exam['patient_id'], $examinationId);
                $review = ExaminationError::review($this->db, $clinicId, $examinationId, $previousHash, true);
                RecordRevision::check($revision, $review['revision']);
            }
            $createdAt = $this->appendTimestamp();
            if ($createdAt < $signature['signed_at'] || ($tip && $createdAt < $tip['created_at'])) {
                throw new DomainException('Addendum time precedes the latest entry.');
            }
            $contentHash = hash('sha256', $previousHash . '|' . $clinicId . '|' . $examinationId . '|' . $actorUserId . '|' . $createdAt . '|' . $reason . '|' . $body);

            $written = $this->db->table('examination_note_addenda')->insert([
                'clinic_id' => $clinicId,
                'examination_id' => $examinationId,
                'signature_id' => (int) $signature['id'],
                'added_by_user_id' => $actorUserId,
                'added_by_name' => trim($actorName),
                'reason' => $reason,
                'body' => $body,
                'previous_hash' => $previousHash,
                'content_hash' => $contentHash,
                'created_at' => $createdAt,
            ]);

            $state = $this->state($clinicId, $examinationId);
            if ($revision !== null) {
                [, , $stored] = $this->printableNote($clinicId, $exam);
                if (!ExaminationError::marked($stored) || !hash_equals($contentHash, end($stored)['content_hash'])) {
                    throw new DomainException('Unable to verify correction.');
                }
            }
            if (!$written || (int) $this->db->transDepth !== 1 || !$this->db->transStatus()) {
                throw new DomainException('Unable to add the clinical note addendum.');
            }
            if (!$this->db->transCommit()) {
                throw new DomainException('Unable to confirm addendum commit.');
            }
            return $state;
        } catch (\Throwable $e) {
            while ((int) $this->db->transDepth > 0) {
                if (!$this->db->transRollback()) {
                    throw new DomainException('Unable to confirm addendum rollback.', 0, $e);
                }
            }
            if ($e instanceof DomainException) {
                throw $e;
            }
            throw new DomainException('Unable to add the clinical note addendum.', 0, $e);
        }
    }
}
