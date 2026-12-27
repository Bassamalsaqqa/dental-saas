<?php
namespace App\Services;

use App\Models\FinanceModel;
use App\Services\InvoiceCorrectionMoney as Money;
use CodeIgniter\Database\BaseConnection;

/** Replacement is one leg of a reviewed reversal. Never call it as a separate checkout. */
final class ReceiptReplacement
{
    public static function terms(array $input): array
    {
        $kind = $input['operation'];
        if ($kind === 'transfer') {
            $id = ClinicSchedulingSettings::positiveInt($input['destination_patient'] ?? null, PHP_INT_MAX);
            if (!$id) throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
            return ['kind'=>$kind, 'patient_id'=>$id];
        }
        try {
            $amount = Money::nonNegative($input['new_amount'] ?? null);
        } catch (\DomainException) {
            $amount = 0;
        }
        if (!$amount || $amount > 9999999999) {
            throw new FinanceSettlementConflict('RECEIPT_INVALID_AMOUNT', 409);
        }
        $method = $input['new_method'] ?? '';
        $day = $input['new_date'] ?? '';
        if (!in_array($method, ['cash','bank_transfer','card'], true)
            || !ClinicSchedulingSettings::validDate($day)) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        }
        return ['kind'=>$kind, 'amount'=>Money::decimal($amount), 'method'=>$method, 'date'=>$day];
    }

    public const MANAGER_ROLES = ['clinic_admin','practice_manager'];

    public static function manager(PermissionService $access, int $actor): bool
    {
        return $access->hasAnyRole($actor, self::MANAGER_ROLES)
            || (session('is_impersonating') === true && $access->allowsClinicWork($actor, (int)session('active_clinic_id'))
                && $access->isSuperAdmin($actor));
    }

    public static function mayCorrectOthers(PermissionService $access, int $actor): bool
    {
        return self::manager($access, $actor) || $access->hasExplicitGrant($actor, 'finance', 'correct_receipts');
    }

    public static function permitted(array $row, int $actor, string $today, bool $manager): bool
    {
        return $manager || ($actor > 0 && (int) ($row['created_by'] ?? 0) === $actor
            && ($row['paid_date'] ?? '') === $today && ($row['transaction_date'] ?? '') === $today);
    }

    /** A linked payment belongs to its collector, independently of the invoice creator and date. */
    public static function ownsPaymentToday(array $payment, int $actor, string $today): bool
    {
        return $actor > 0 && (int) ($payment['created_by'] ?? 0) === $actor && ($payment['payment_date'] ?? null) === $today;
    }

    public static function voidablePayments(BaseConnection $db, int $clinic, int $actor, array $payments, array $reversible): array
    {
        if (!$reversible || self::mayCorrectOthers(new PermissionService($db), $actor)) return $reversible;
        $today = ClinicWorkflowFormatter::forClinic($db, $clinic)->currentDate();
        $allowed = [];
        foreach ($payments as $payment) {
            if (self::ownsPaymentToday($payment, $actor, $today)) {
                $allowed[(int) $payment['id']] = true;
            }
        }
        return array_intersect_key($reversible, $allowed);
    }

    /** Drawer custody survives repeated corrections. The recorded author remains the correcting operator.
     * Key zero denotes a standalone receipt, positive keys are payment IDs on an invoice.
     */
    public static function collectors(BaseConnection $db, int $clinic, array $documents, bool $lock = false): array
    {
        if (!$documents) return [];
        $query = $db->table('activity_logs')->select('entity_id,action,metadata')
            ->where(['clinic_id'=>$clinic,'entity_type'=>'finance'])->whereIn('entity_id',array_unique($documents))
            ->whereIn('action',['create','payment'])->like('metadata','"collection_operator"');
        $rows = $db->query($query->getCompiledSelect().($lock ? ' FOR UPDATE' : ''))->getResultArray();
        $map = [];
        foreach ($rows as $row) {
            $data = json_decode($row['metadata'] ?? '', true);
            $id = (int)$row['entity_id'];
            if (!is_array($data) || !array_key_exists('collection_operator',$data)) continue;
            if ($row['action'] === 'create') {
                if (($data['advance_id'] ?? $data['replacement_id'] ?? null) !== $id) continue;
                $key = 0;
            } else {
                $key = (int)($data['receipt_id'] ?? 0);
                if (!$key || empty($data['void_id']) || empty($data['original_id'])) continue;
            }
            $operator = ClinicSchedulingSettings::positiveInt($data['collection_operator'], PHP_INT_MAX) ?? 0;
            $map[$id][$key] = isset($map[$id][$key]) && $map[$id][$key] !== $operator ? 0 : $operator;
        }
        return $map;
    }

    public static function lockPatients(BaseConnection $db, int $clinic, int $patient, int $destination): array
    {
        $sql = $db->table('patients')->where('clinic_id', $clinic)->whereIn('id', array_unique([$patient, $destination]))
            ->orderBy('id')->getCompiledSelect();
        return array_column($db->query($sql.' FOR UPDATE')->getResultArray(), null, 'id');
    }

    public static function review(BaseConnection $db, array $row, array $terms, array $person, int $actor, string $today): array
    {
        $access = new PermissionService($db);
        $manager = self::mayCorrectOthers($access, $actor);
        $new = $terms + ['patient_id'=>(int) $row['patient_id'], 'amount'=>Money::decimal(Money::cents($row['total_amount'])),
            'method'=>$row['payment_method'], 'date'=>$row['paid_date']];
        if (!$access->hasPermission($actor, 'patients', 'view') || !self::permitted($row, $actor, $today, $manager)
            || !$person || ($person['status'] ?? '') !== 'active' || !empty($person['deleted_at'])
            || $new['date'] > $today || (!$manager && $new['date'] !== $today)
            || ($new['patient_id'] === (int) $row['patient_id'] && $new['method'] === $row['payment_method']
                && $new['date'] === $row['paid_date'] && Money::cents($new['amount']) === Money::cents($row['total_amount']))) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED', 409);
        }
        $new['identity'] = [$person['patient_id'], $person['first_name'], $person['last_name']];
        $new['account'] = $new['method'] === $row['payment_method'] ? $row['liquidity_account']
            : (new FinanceTreasuryService())->defaultLiquidityAccount($new['method'], 'in', 'payment');
        return $new;
    }

    /** Positive net invoice links, in cents. Never choose which of several bills loses funding. */
    public static function allocation(array $new, array $linked): array
    {
        $total = Money::nonNegative($new['amount']);
        if (!$total || !in_array($new['kind'] ?? null, ['replace','transfer'], true) || count($linked) > ReceiptAllocation::MAX_LEG_COUNT) {
            throw new FinanceSettlementConflict('RECEIPT_RESTRICTED');
        }
        $retained = [];
        $free = $total;
        if ($new['kind'] === 'replace') {
            foreach ($linked as $invoice => $amount) {
                if (!is_int($invoice) || $invoice < 1 || !is_int($amount) || $amount < 1) {
                    throw new FinanceSettlementConflict('RECEIPT_RESTRICTED');
                }
                if ($amount > $free && count($linked) > 1) {
                    throw new FinanceSettlementConflict('RECEIPT_REVIEW_SPLIT');
                }
                $retained[$invoice] = min($amount, $free);
                $free -= $retained[$invoice];
            }
        }
        return ['retained_cents'=>$retained, 'available'=>Money::decimal($free)];
    }

    public static function replayId(BaseConnection $db, int $clinic, int $source, int $leg): int
    {
        $events = $db->table('activity_logs')->select('metadata')->where([
            'clinic_id'=>$clinic, 'entity_type'=>'finance', 'entity_id'=>$source, 'action'=>'void',
        ])->get()->getResultArray();
        foreach ($events as $event) {
            $data = json_decode($event['metadata'], true);
            if (($data['link_id'] ?? null) === $leg && ($data['source_finance_id'] ?? null) === $source
                && ($data['replacement_id'] ?? 0) > 0) return (int) $data['replacement_id'];
        }
        throw new FinanceSettlementConflict('SETTLEMENT_IDENTITY_CONFLICT', 409);
    }

    public static function post(BaseConnection $db, array $row, array $new, int $actor, string $today): int
    {
        $fields = [
            'clinic_id'=>$row['clinic_id'], 'patient_id'=>$new['patient_id'], 'created_by'=>$actor,
            'transaction_type'=>'payment', 'payment_status'=>'paid', 'currency'=>$row['currency'],
            'amount'=>$new['amount'], 'amount_original'=>$new['amount'], 'amount_paid'=>$new['amount'],
            'exchange_rate'=>$row['exchange_rate'], 'balance_due'=>'0.00', 'payment_method'=>$new['method'],
            'liquidity_account'=>$new['account'], 'paid_date'=>$new['date'], 'transaction_date'=>$row['transaction_date'],
        ];
        // Patient-specific text must not follow a transfer into someone else's account.
        $fields += $new['kind'] === 'transfer' ? ['service_type'=>'other']
            : array_intersect_key($row, array_flip(ReceiptAllocation::EDITABLE_DETAILS));
        $model = new FinanceModel($db);
        if ($db->transDepth !== 1 || !$model->insert($fields)) throw new \RuntimeException('Replacement failed.');
        $id = (int) $model->getInsertID();
        $saved = $db->table('finances')->where(['clinic_id'=>$row['clinic_id'], 'id'=>$id])->get()->getRowArray();
        if (!$saved || !(new ReceiptAllocation($db))->recordAdvance($saved, $actor, $row['currency'], $today)) {
            throw new \RuntimeException('Replacement evidence failed.');
        }
        return $id;
    }
}
