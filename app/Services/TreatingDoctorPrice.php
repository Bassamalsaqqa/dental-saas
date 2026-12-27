<?php

namespace App\Services;

use App\Models\ClinicalChargeLineModel;
use CodeIgniter\Database\BaseConnection;

/** A single display value for the treating doctor. No ledger or charge history leaves this reader. */
final class TreatingDoctorPrice
{
    public function __construct(private BaseConnection $db) {}

    public function forTreatment(int $clinic, array $treatment): ?string
    {
        $actor = (int)session('user_id');
        if ($actor <= 0 || $actor !== (int)($treatment['treating_user_id'] ?? 0)
            || $clinic !== (int)$treatment['clinic_id'] || $treatment['status'] !== 'completed'
            || session('is_impersonating') || session('global_mode')) return null;

        try {
            $permissions = new PermissionService($this->db);
            $auth = new \App\Libraries\IonAuth();
            if (!$auth->loggedIn() || (int)$auth->getUserId() !== $actor
                || $permissions->resolveCurrentClinicId() !== $clinic) return null;
            $access = $permissions->tenantAccess($actor, $clinic);
            if (empty($access['doctor']) || !$permissions->granted($access['grants'], 'treatments', 'view')) return null;

            $id = (int)$treatment['id'];
            $lines = $this->db->table('clinical_charge_lines ccl')
                ->select('ccl.*')->select(ClinicalChargeLineModel::conflictProjection($this->db).' AS charge_conflict', false)
                ->select(ExaminationError::chargePredicate($this->db, 'ccl').' AS entered_in_error', false)
                ->join('treatments t', 't.clinic_id=ccl.clinic_id AND t.patient_id=ccl.patient_id AND t.id=ccl.treatment_id')
                ->where(['ccl.clinic_id'=>$clinic, 'ccl.patient_id'=>$treatment['patient_id'], 'ccl.treatment_id'=>$id,
                    'ccl.source_entity_type'=>'treatment', 'ccl.source_entity_id'=>$id, 't.treating_user_id'=>$actor,
                    't.status'=>'completed', 't.deleted_at'=>null, 't.examination_id'=>$treatment['examination_id']])
                ->whereIn('ccl.status', ['completed','invoiced'])->limit(2)->get()->getResultArray();
            if (count($lines) !== 1) return null;
            $line = $lines[0];
            $unit = ClinicalChargeLineService::invoiceCurrency($lines);
            if (!$unit || $line['charge_conflict'] || !empty($line['voided_at'])
                || ($line['examination_id'] !== null && (int)$line['examination_id'] !== (int)$treatment['examination_id'])) return null;
            if ($line['status'] === 'completed' && $line['finance_id'] === null) {
                // The stored net already includes quantity, discounts, adjustments and tax.
                $amount = InvoiceCorrectionMoney::decimal(InvoiceCorrectionMoney::nonNegative($line['net_production_amount']));
            } elseif ($line['status'] === 'invoiced' && (int)$line['finance_id'] > 0) {
                $amount = $this->billedPrice($clinic, $line, $unit);
            } else {
                return null;
            }
            return $amount === null ? null : ProviderCurrencySummary::native($amount, $unit);
        } catch (\Throwable) {
            log_message('warning', 'TREATMENT_PRICE_UNAVAILABLE');
            return null;
        }
    }

    private function billedPrice(int $clinic, array $line, string $unit): ?string
    {
        $invoice = (int)$line['finance_id'];
        $reader = new InvoiceCorrectionService($this->db);
        if (!$reader->supportsSchema() && !$reader->schemaAbsent()) return null;
        $position = $reader->position($clinic, $invoice);
        $document = $position['original'];
        if ((int)$document['patient_id'] !== (int)$line['patient_id'] || !empty($document['deleted_at'])
            || $document['payment_status'] === 'cancelled'
            || (new FinanceBookedCurrency($this->db))->documentUnit($clinic, $invoice) !== $unit
            || (new MoneyTrailService($this->db))->documentNeedsReview($document)) return null;
        foreach ($reader->priceLines($position, $unit) as $key=>$price) {
            if ((int)$key === (int)$line['id']) return $price['price'];
        }
        return null;
    }
}
