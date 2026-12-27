<?php
declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** A recovery is a new event. The original payment and patient charge never change. */
final class ProviderDifference
{
    public function __construct(private BaseConnection $db) {}

    public static function cashOnly(\CodeIgniter\Database\BaseBuilder $payments, BaseConnection $db): void
    {
        if ($db->fieldExists('commission_action','provider_payout_payments')) {
            $payments->groupStart()->where('ppp.commission_action',null)->orWhere('ppp.commission_action','repayment')->groupEnd();
        }
    }

    public function available(): bool
    {
        return $this->db->fieldExists('offset_pending','provider_payouts')
            && $this->db->fieldExists('absorbed_amount','provider_payouts')
            && $this->db->fieldExists('commission_action','provider_payout_payments')
            && (new ProviderEarnings($this->db))->enabled();
    }

    public static function label(string $amount, string $currency): string
    {
        return lang('Finance.overpayment', [$amount, $currency === 'ILS' ? lang('Finance.shekel') : $currency]);
    }

    public function reviewLink(int $clinic, int $actor, array $row): ?string
    {
        if (empty($row['earning_basis']) || $row['status'] === 'void' || self::balance($row) >= 0) return null;
        $review = $this->reviews($clinic, $actor, (int)$row['id'])[$row['id']] ?? null;
        return $review ? self::label($review['amount'], $review['currency']) : null;
    }

    public function reviews(int $clinic, int $actor, ?int $only = null): array
    {
        if (!$this->available()) return [];
        $access = new PermissionService($this->db);
        if (!$access->hasPermission($actor,'finance','edit') || !$access->maySeeTeamEarnings($actor, 'edit')
            || !ReceiptReplacement::manager($access,$actor)) return [];
        $builder = $this->db->table('provider_payouts pp')
            ->select('pp.*,f.transaction_date,u.id AS member_user_id,u.first_name,u.last_name')
            ->select('(SELECT MAX(e.id) FROM provider_payout_payments e WHERE e.clinic_id=pp.clinic_id AND e.provider_payout_id=pp.id) AS latest',false)
            ->join('finances f','f.id=pp.finance_id AND f.clinic_id=pp.clinic_id')
            ->join('users u',\App\Models\ProviderPayoutModel::CLINIC_PROVIDER_JOIN,'left',false)
            ->where('pp.clinic_id',$clinic)->where('pp.status !=','void')->where('pp.earning_basis !=',null)
            ->where('pp.provider_paid_amount > pp.provider_share_amount + pp.absorbed_amount',null,false)->orderBy('pp.id');
        if ($only !== null) $builder->where('pp.id',$only);
        $sources = $builder->get()->getResultArray();
        if (!$sources) return [];
        $users = array_unique(array_filter(array_column($sources,'member_user_id')));
        $targets = $users ? $this->db->table('provider_payouts pp')
            ->select('pp.*,f.transaction_date')->join('finances f','f.id=pp.finance_id AND f.clinic_id=pp.clinic_id')
            ->where('pp.clinic_id',$clinic)->whereIn('pp.provider_user_id',$users)->where('pp.provider_type','user')
            ->where('pp.provider_balance_due >',0)->whereIn('pp.status',['partial','unpaid'])
            ->where('f.payment_status !=','cancelled')->orderBy('pp.id')->get()->getResultArray() : [];
        $byDoctor = [];
        foreach ($targets as $target) {
            $byDoctor[$target['provider_user_id']][$target['currency']][] = $target;
        }
        $result = [];
        foreach ($sources as $source) {
            $difference = -self::balance($source) - InvoiceCorrectionMoney::nonNegative($source['absorbed_amount']);
            $next = null;
            $doctor = $source['provider_type'] === 'user' ? $source['member_user_id'] : null;
            foreach ($byDoctor[$doctor][$source['currency']] ?? [] as $target) {
                if ($target['id'] > $source['id'] && $target['finance_id'] !== $source['finance_id']
                    && $target['transaction_date'] >= $source['transaction_date']) {
                    $next = $target;
                    break;
                }
            }
            $result[$source['id']] = [
                'name'=>trim($source['first_name'].' '.$source['last_name']) ?: $source['provider_name_snapshot'],
                'finance'=>$source['finance_id'], 'date'=>$source['transaction_date'], 'currency'=>$source['currency'],
                'amount'=>InvoiceCorrectionMoney::decimal($difference),'pending'=>(bool)$source['offset_pending'],
                'doctor'=>$doctor,'next'=>$next['id'] ?? null,'nextDate'=>$next['transaction_date'] ?? '',
                'deduct'=>$next ? InvoiceCorrectionMoney::decimal(min($difference,self::balance($next))) : null,
                'positions'=>[$source['id']=>$source] + ($next ? [$next['id']=>$next] : []),
                'revision'=>hash('sha256',serialize([$clinic,$actor,$source,$next])),
            ];
        }
        return $result;
    }

    private static function balance(array $row): int
    {
        return InvoiceCorrectionMoney::nonNegative($row['provider_share_amount'])
            - InvoiceCorrectionMoney::nonNegative($row['provider_paid_amount']);
    }

    public function resolve(int $clinic, int $actor, int $id, array $input): void
    {
        $choice = $input['choice'] ?? '';
        if (!in_array($choice,['deduct','defer','absorb','cash','bank_transfer'],true)
            || ($input['confirmed'] ?? '') !== '1' || $this->db->transDepth || !$this->db->transBegin()) {
            throw new \DomainException();
        }
        try {
            $guard = new TreasuryWriteGuard($this->db);
            $guard->lockClinicAndAuthorize($clinic,$actor,'edit');
            $review = $this->reviews($clinic,$actor,$id)[$id] ?? null;
            if (!$review || $review['revision'] !== ($input['revision'] ?? null)
                || ($choice === 'defer' && (!$review['doctor'] || $review['pending'] || $review['next']))
                || ($choice === 'deduct' && !$review['next'])) throw new \DomainException();
            $now = $guard->lockedNow($clinic);
            $day = $now->format('Y-m-d');
            $stamp = date('Y-m-d H:i:s');
            FinancePeriod::requireOpen($this->db,$clinic,$day);
            $amount = InvoiceCorrectionMoney::nonNegative($choice === 'deduct' ? $review['deduct'] : $review['amount']);
            if (!$amount) throw new \DomainException();
            $cash = in_array($choice,['cash','bank_transfer'],true);
            $entries = [];
            $targets = [$id=>-$amount];
            if ($choice === 'deduct') $targets[$review['next']] = $amount;
            $writer = new FinanceMutationService($this->db);
            $invoices = array_map(fn($target) => (int)$review['positions'][$target]['finance_id'], array_keys($targets));
            sort($invoices, SORT_NUMERIC);
            foreach ($invoices as $invoice) {
                $parent = $writer->lockFinance($clinic, $invoice);
                if (!$parent || ($invoice !== (int)$review['finance'] && $parent['payment_status'] === 'cancelled')) {
                    throw new \DomainException();
                }
            }
            $currency = new FinanceBookedCurrency($this->db);
            foreach ($invoices as $invoice) {
                $currency->requireCompatible($clinic, $invoice, $review['currency']);
            }
            foreach ($targets as $target=>$delta) {
                $scope = ['clinic_id'=>$clinic,'id'=>$target];
                $query = $this->db->table('provider_payouts')->where($scope)->getCompiledSelect();
                $row = $this->db->query($query.' FOR UPDATE')->getRowArray();
                if (!$row || $row !== array_intersect_key($review['positions'][$target], $row)) {
                    throw new \DomainException();
                }
                $payments = $writer->payoutPayments($clinic,(int)$target);
                $paid = InvoiceCorrectionMoney::nonNegative($row['provider_paid_amount']);
                if ($paid !== array_sum(array_map([InvoiceCorrectionMoney::class,'cents'],array_column($payments,'amount')))) {
                    throw new \DomainException();
                }
                $update = ['offset_pending'=>(int)($choice === 'defer')];
                if ($choice === 'absorb') {
                    $update['absorbed_amount'] = InvoiceCorrectionMoney::decimal(-self::balance($row));
                } elseif ($choice !== 'defer') {
                    $action = $cash ? 'repayment' : ($delta > 0 ? 'offset' : $choice);
                    if (!$this->db->table('provider_payout_payments')->insert([
                        'clinic_id'=>$clinic,'provider_payout_id'=>$target,'amount'=>InvoiceCorrectionMoney::decimal($delta),
                        'payment_method'=>$cash ? $choice : 'other','commission_action'=>$action,
                        'liquidity_account'=>$cash ? (new FinanceTreasuryService())->defaultLiquidityAccount($choice,'in') : null,
                        'paid_date'=>$day,'created_by'=>$actor,'created_at'=>$stamp,'updated_at'=>$stamp,
                    ])) throw new \RuntimeException();
                    $entries[] = $this->db->insertID();
                    $due = max(0,self::balance($row)-$delta);
                    $update += ['provider_paid_amount'=>InvoiceCorrectionMoney::decimal($paid+$delta),
                        'provider_balance_due'=>InvoiceCorrectionMoney::decimal($due),
                        'status'=>$due ? 'partial' : 'paid','updated_at'=>$stamp];
                }
                if (!$this->db->table('provider_payouts')->where($scope)->update($update)
                    || $this->db->affectedRows() !== 1) throw new \RuntimeException();
            }
            $audit = [
                'choice'=>$choice, 'amount'=>InvoiceCorrectionMoney::decimal($amount), 'currency'=>$review['currency'],
                'difference_before'=>$review['amount'],
                'difference_after'=>InvoiceCorrectionMoney::decimal(InvoiceCorrectionMoney::nonNegative($review['amount']) - ($choice === 'defer' ? 0 : $amount)),
                'source_finance_id'=>$review['finance'], 'allocation'=>$id, 'entries'=>$entries, 'review'=>$review['revision'],
                'audit_context'=>['channel'=>'web', 'at'=>$now->format(DATE_ATOM)],
            ];
            if ($choice === 'deduct') {
                $audit['target_allocation'] = $review['next'];
                $target = $review['positions'][$review['next']];
                $audit['target_finance_id'] = $target['finance_id'];
                $audit['earnings_before'] = InvoiceCorrectionMoney::decimal(self::balance($target));
                $audit['earnings_after'] = InvoiceCorrectionMoney::decimal(self::balance($target) - $amount);
            }
            foreach ($invoices as $invoice) {
                if (!$this->db->table('activity_logs')->insert([
                    'clinic_id'=>$clinic, 'user_id'=>$actor, 'entity_type'=>'finance', 'entity_id'=>$invoice,
                    'action'=>'commission_difference', 'description'=>'commission_difference', 'ip_address'=>$guard->requestIp(),
                    'metadata'=>json_encode($audit, JSON_THROW_ON_ERROR), 'created_at'=>$stamp, 'updated_at'=>$stamp,
                ])) throw new \RuntimeException();
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) throw new \RuntimeException();
        } finally {
            if ($this->db->transDepth) $this->db->transRollback();
        }
    }
}
