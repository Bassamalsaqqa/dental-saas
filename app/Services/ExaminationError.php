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
    public static function predicate(BaseConnection $db, string $clinic, string $exams, bool $lock = false): string
    {
        if (!$db->tableExists('examination_note_addenda') && !$db->tableExists('examination_note_signatures')) {
            return '0';
        }
        $table = $db->escapeIdentifiers($db->prefixTable('examination_note_addenda'));
        return "EXISTS (SELECT 1 FROM $table err WHERE err.clinic_id=$clinic AND err.examination_id IN ($exams)"
            . ' AND BINARY err.reason=' . $db->escape(self::REASON) . ($lock ? ' FOR UPDATE' : '') . ')';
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

    /** Add the historical source alternative inside an already scoped charge group (alias c). */
    public static function orExamSource(\CodeIgniter\Database\BaseBuilder $charges, array $examIds): void
    {
        $charges->orGroupStart()->where('c.source_entity_type', 'examination')
            ->whereIn('c.source_entity_id', $examIds)->groupEnd();
    }

    /** Review both direct documents and charges linked only through treatment. */
    public static function review(BaseConnection $db, int $clinic, int $exam, string $tip): array
    {
        $patient = (int)$db->table('examinations')->where(['clinic_id'=>$clinic, 'id'=>$exam])->get()->getRow('patient_id');
        if (!$patient) {
            throw new \DomainException('Missing examination patient.');
        }
        $charges = $db->table('clinical_charge_lines c')->select('c.id,c.status,c.finance_id,c.currency,c.net_production_amount')
            ->join('treatments t', 't.clinic_id=c.clinic_id AND t.id=c.treatment_id AND t.patient_id=c.patient_id', 'left')
            ->where(['c.clinic_id'=>$clinic, 'c.patient_id'=>$patient])->groupStart()->where('c.examination_id', $exam)->orWhere('t.examination_id', $exam);
        self::orExamSource($charges, [$exam]);
        $charges = $charges->groupEnd()->orderBy('c.id')->get()->getResultArray();
        $ids = array_filter(array_column($charges, 'finance_id'));
        $query = $db->table('finances')->select('id,payment_status,total_amount,amount_paid,balance_due,currency')
            ->where(['clinic_id'=>$clinic, 'patient_id'=>$patient])->groupStart()->where('examination_id', $exam);
        if ($ids) {
            $query->orWhereIn('id', $ids);
        }
        $documents = $query->groupEnd()->orderBy('id')->get()->getResultArray();
        $documentIds = array_column($documents, 'id');
        $receipts = $documentIds ? $db->table('finance_payments')->select('id,finance_id,type,amount,payment_date,payment_method')
            ->where('clinic_id', $clinic)->whereIn('finance_id', $documentIds)->orderBy('id')->get()->getResultArray() : [];
        return [
            'revision' => RecordRevision::of('exam-error', [$clinic, $exam, $patient, $tip], $charges, $documents, $receipts),
            'patient_id' => $patient, 'charge_ids' => array_column($charges, 'id'), 'document_ids' => $documentIds,
            'charges' => count($charges), 'documents' => count($documents),
        ];
    }
}
