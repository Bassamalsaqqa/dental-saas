<?php

namespace App\Services;

use App\Libraries\RecordRevision;
use CodeIgniter\Database\BaseConnection;

/** A terminal, signed-chain addendum. Never store a destination or free text here. */
final class ExaminationError
{
    public const REASON = 'DENTA:entered-in-error:v1';
    public const BODY = 'Wrong patient. Retain as evidence only.';

    public static function marked(array $entries): bool
    {
        foreach ($entries as $index => $entry) {
            if ($entry['reason'] === self::REASON) {
                if ($entry['body'] !== self::BODY || $index !== array_key_last($entries)) {
                    throw new \DomainException('Invalid correction history.');
                }
                return true;
            }
        }
        return false;
    }

    /** Internal SQL identifiers only. Lock the subquery too for a current InnoDB read. */
    public static function predicate(BaseConnection $db, string $clinic, string $exams, bool $lock = false, bool $identities = false): string
    {
        if (!$db->tableExists('examination_note_addenda') && !$db->tableExists('examination_note_signatures')) {
            return '0';
        }
        $table = $db->escapeIdentifiers($db->prefixTable('examination_note_addenda'));
        $reason = $db->getPlatform() === 'SQLite3' ? 'err.reason COLLATE BINARY' : 'BINARY err.reason';
        $select = $identities ? '(SELECT GROUP_CONCAT(DISTINCT err.examination_id)' : 'EXISTS (SELECT 1';
        return "$select FROM $table err WHERE err.clinic_id=$clinic AND err.examination_id IN ($exams)"
            . " AND $reason=" . $db->escape(self::REASON) . ($lock ? ' FOR UPDATE' : '') . ')';
    }

    public static function chargePredicate(BaseConnection $db, string $line, bool $lock = false): string
    {
        return self::predicate($db, "$line.clinic_id", "$line.examination_id,t.examination_id,"
            . "CASE WHEN $line.source_entity_type='examination' THEN $line.source_entity_id END", $lock);
    }

    public static function blocked(BaseConnection $db, int $clinic, int $exam, bool $lock = true): bool
    {
        return $exam > 0 && (bool) $db->query('SELECT ' . self::predicate($db, (string)$clinic, (string)$exam, $lock)
            . ' AS blocked')->getRow('blocked');
    }

    public static function treatmentBlocked(BaseConnection $db, int $clinic, int $id, bool $lock): bool
    {
        $query = $db->table('treatments')->select('examination_id')->where(['clinic_id'=>$clinic, 'id'=>$id]);
        $row = $db->query($query->getCompiledSelect() . ($lock ? ' FOR UPDATE' : ''))->getRowArray();
        return !$row || self::blocked($db, $clinic, (int)$row['examination_id'], $lock);
    }

    /** Visit charts are patient attachments. The generated name retains the visit scope. */
    public static function outputBlocked(BaseConnection $db, int $clinic, string $entity, int $id,
        string $purpose, string $name, bool $lock = false): bool
    {
        $purpose = strtolower(trim($purpose));
        if ($entity === 'examination' && $purpose === 'exam_print') {
            return self::blocked($db, $clinic, $id, $lock);
        }
        if ($entity === 'treatment' && $purpose === 'treatment_print') {
            return self::treatmentBlocked($db, $clinic, $id, $lock);
        }
        return $entity === 'patient' && str_starts_with($purpose, 'odontogram_')
            && preg_match('/_visit_([1-9][0-9]*)\.html$/D', $name, $match)
            && self::blocked($db, $clinic, (int)$match[1], $lock);
    }

    /** Add the historical source alternative inside an already scoped charge group (alias c). */
    public static function orExamSource(\CodeIgniter\Database\BaseBuilder $charges, array $examIds): void
    {
        $charges->orGroupStart()->where('c.source_entity_type', 'examination')
            ->whereIn('c.source_entity_id', $examIds)->groupEnd();
    }

    /** Review both direct documents and charges linked only through treatment. */
    public static function review(BaseConnection $db, int $clinic, int $exam, string $tip, bool $lock = false): array
    {
        $read = static function ($query) use ($db, $lock): array {
            return $db->query($query->getCompiledSelect() . ($lock ? ' FOR UPDATE' : ''))->getResultArray();
        };
        $patient = (int)($read($db->table('examinations')->select('patient_id')
            ->where(['clinic_id'=>$clinic, 'id'=>$exam]))[0]['patient_id'] ?? 0);
        if (!$patient) {
            throw new \DomainException('Missing examination patient.');
        }
        // Include archived treatments. Both reviews read the same parents under the requested lock.
        $treatments = array_column($read($db->table('treatments')->select('id')
            ->where(['clinic_id'=>$clinic, 'patient_id'=>$patient, 'examination_id'=>$exam])->orderBy('id')), 'id');
        $charges = $db->table('clinical_charge_lines c')->select('c.id,c.status,c.finance_id,c.currency,c.net_production_amount,c.examination_id,c.treatment_id,c.source_entity_type,c.source_entity_id')
            ->where(['c.clinic_id'=>$clinic, 'c.patient_id'=>$patient])->groupStart()->where('c.examination_id', $exam);
        if ($treatments) {
            $charges->orWhereIn('c.treatment_id', $treatments)
                ->orGroupStart()->where('c.source_entity_type', 'treatment')->whereIn('c.source_entity_id', $treatments)->groupEnd();
        }
        self::orExamSource($charges, [$exam]);
        $charges = $read($charges->groupEnd()->orderBy('c.id'));
        $ids = array_filter(array_column($charges, 'finance_id'));
        $query = $db->table('finances')->select('id,payment_status,total_amount,amount_paid,balance_due,currency')
            ->where(['clinic_id'=>$clinic, 'patient_id'=>$patient])->groupStart()->where('examination_id', $exam);
        if ($db->fieldExists('source_entity_type', 'finances') && $db->fieldExists('source_entity_id', 'finances')) {
            $query->select('examination_id,source_entity_type,source_entity_id')
                ->orGroupStart()->where('source_entity_type', 'examination')->where('source_entity_id', $exam)->groupEnd();
            if ($treatments) {
                $query->orGroupStart()->where('source_entity_type', 'treatment')->whereIn('source_entity_id', $treatments)->groupEnd();
            }
        }
        if ($ids) {
            $query->orWhereIn('id', $ids);
        }
        $documents = $read($query->groupEnd()->orderBy('id'));
        $documentIds = array_column($documents, 'id');
        // Hash the ledger rows only. No provider details or hidden receipts leave the review.
        $evidence = [];
        if ($documentIds) {
            $evidence['payments'] = $read($db->table('finance_payments')->where('clinic_id', $clinic)
                ->whereIn('finance_id', $documentIds)->orderBy('id'));
            if ($db->tableExists(ReceiptAllocation::TABLE)) {
                $evidence['links'] = $read($db->table(ReceiptAllocation::TABLE . ' l')->select('l.*')
                    ->join('finances r', 'r.id=l.receipt_id AND r.clinic_id=l.clinic_id')
                    ->where(['l.clinic_id'=>$clinic, 'r.patient_id'=>$patient])
                    ->groupStart()->whereIn('l.invoice_id', $documentIds)->orWhereIn('l.receipt_id', $documentIds)
                    ->groupEnd()->orderBy('l.id'));
            }
            foreach ([
                'invoice_corrections'=>['finance_id'],
                'invoice_credit_applications'=>['source_finance_id','target_finance_id'],
                'invoice_replacement_links'=>['source_finance_id','target_finance_id'],
                'provider_payouts'=>['finance_id'],
            ] as $table=>$columns) {
                if (!$db->tableExists($table)) continue;
                $rows = $db->table($table)->where(['clinic_id'=>$clinic,'patient_id'=>$patient])
                    ->groupStart()->whereIn($columns[0], $documentIds);
                if (isset($columns[1])) $rows->orWhereIn($columns[1], $documentIds);
                $evidence[$table] = $read($rows->groupEnd()->orderBy('id'));
            }
            foreach ([
                'invoice_credit_application_reversals'=>['invoice_credit_applications','application_id'],
                'provider_payout_payments'=>['provider_payouts','provider_payout_id'],
            ] as $table=>[$parent,$column]) {
                if (empty($evidence[$parent]) || !$db->tableExists($table)) continue;
                $evidence[$table] = $read($db->table($table)->where('clinic_id', $clinic)
                    ->whereIn($column, array_column($evidence[$parent], 'id'))->orderBy('id'));
            }
        }
        return [
            'revision' => RecordRevision::of('exam-error', [$clinic, $exam, $patient, $tip], $charges, $documents, $evidence),
            'patient_id' => $patient, 'charge_ids' => array_column($charges, 'id'), 'document_ids' => $documentIds,
            'charges' => count($charges), 'documents' => count($documents),
        ];
    }
}
