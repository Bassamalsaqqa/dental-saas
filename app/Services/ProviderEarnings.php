<?php
declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

final class ProviderEarnings
{
    public function __construct(private BaseConnection $db) {}

    public function enabled(): bool
    {
        return $this->db->fieldExists('earning_basis','clinic_users')
            && $this->db->fieldExists('earning_basis','provider_payouts');
    }

    public function lockMember(int $clinic, int $doctor): ?array
    {
        if (!$this->db->transDepth) throw new \LogicException();
        $query = $this->db->table('clinic_users')->select('id,earning_basis')
            ->where(['user_id'=>$doctor,'clinic_id'=>$clinic,'status'=>'active'])->orderBy('id')->limit(2)->getCompiledSelect();
        $result = $this->db->query($query.' FOR UPDATE');
        if (!$result) throw new \RuntimeException();
        $rows = $result->getResultArray();
        return count($rows) === 1 ? $rows[0] : null;
    }

    /** Called under the treatment and clinic locks, before the completion transaction commits. */
    public function captureCompletion(array $treatment, ?array $procedure): void
    {
        $doctor = (int)($treatment['treating_user_id'] ?? 0);
        if (!$doctor || !$this->db->tableExists('treatment_earning_terms') || !$this->enabled()) return;
        $clinic = (int)$treatment['clinic_id'];
        if ($this->db->transDepth !== 1 || $treatment['status'] !== 'completed' || empty($treatment['completion_date'])
            || substr($treatment['completion_date'], 0, 10) !== $treatment['end_date']) {
            throw new ClinicalRecordChanged();
        }
        if ($procedure && (($procedure['provider_type'] ?? '') !== 'user'
            || (int)$procedure['provider_user_id'] !== $doctor)) return;
        $directory = new ProviderDirectoryService($this->db);
        if (!$directory->isSchemaReady() || !$directory->findBookable($clinic, $doctor, true)) return;
        $member = $this->lockMember($clinic, $doctor);
        if (!$member || !in_array($member['earning_basis'], ['collected','completed'], true)) return;
        if (!$this->db->table('treatment_earning_terms')->insert([
            'clinic_id'=>$clinic, 'treatment_id'=>$treatment['id'], 'patient_id'=>$treatment['patient_id'],
            'provider_user_id'=>$doctor, 'earning_basis'=>$member['earning_basis'], 'completed_at'=>$treatment['completion_date'],
        ])) throw new \RuntimeException('Could not preserve treatment commission terms.');
    }

    /** A single percentage covers the entire selection. Do not mix payees or agreements. */
    public static function percentageBasis(int $provider, ?string $current, array $charges): string
    {
        if (!$charges && $provider > 0 && $current === 'collected') return 'collected';
        $basis = $charges[0]['completion_basis'] ?? null;
        if ($provider <= 0 || !in_array($basis, ['completed','collected'], true)) {
            throw new \DomainException(lang('Finance.reviewCommissionWork'));
        }
        foreach ($charges as $charge) {
            if ((int)($charge['completed_by_provider'] ?? 0) !== $provider
                || ($charge['completion_basis'] ?? null) !== $basis) {
                throw new \DomainException(lang('Finance.reviewCommissionWork'));
            }
        }
        return $basis;
    }

    public static function authorized(PermissionService $access, int $actor): bool
    {
        return ReceiptReplacement::manager($access, $actor) && $access->hasPermission($actor,'finance','edit')
            && $access->maySeeTeamEarnings($actor, 'edit')
            && $access->hasPermission($actor,'users','view') && $access->hasPermission($actor,'users','edit');
    }

    public function configure(int $clinic, int $doctor, int $actor, array $input): void
    {
        $basis = $input['basis'] ?? null;
        if (!in_array($basis, ['collected','completed'], true) || !$this->enabled()
            || $this->db->transDepth || !$this->db->transBegin()) throw new \DomainException();
        try {
            $guard = new TreasuryWriteGuard($this->db);
            $guard->lockClinicAndAuthorize($clinic,$actor,'edit');
            if (!self::authorized(new PermissionService($this->db), $actor)
                || !(new ProviderDirectoryService($this->db))->listForClinic($clinic,true,$doctor)) {
                throw new \DomainException();
            }
            $scope = ['user_id'=>$doctor,'clinic_id'=>$clinic,'status'=>'active'];
            $member = $this->lockMember($clinic,$doctor);
            if (!$member || ($input['membership'] ?? null) !== (string)$member['id']
                || ($input['previous'] ?? null) !== $member['earning_basis']) throw new \DomainException();
            $now = $guard->lockedNow($clinic);
            $stamp = $now->format('Y-m-d H:i:s');
            if ($member['earning_basis'] !== $basis) {
                if (!$this->db->table('clinic_users')->where($scope+['id'=>$member['id']])->update(['earning_basis'=>$basis])
                    || $this->db->affectedRows() !== 1 || !$this->db->table('activity_logs')->insert([
                        'clinic_id'=>$clinic, 'user_id'=>$actor, 'entity_type'=>'user','entity_id'=>$doctor,
                        'action'=>'commission_basis','description'=>'commission_basis', 'ip_address'=>$guard->requestIp(),
                        'metadata'=>json_encode(['before'=>$member['earning_basis'],'after'=>$basis,
                            'audit_context'=>['channel'=>'web','at'=>$now->format(DATE_ATOM)]], JSON_THROW_ON_ERROR),
                        'created_at'=>$stamp,'updated_at'=>$stamp,
                    ])) throw new \RuntimeException();
            }
            if (!$this->db->transStatus() || !$this->db->transCommit()) throw new \RuntimeException();
        } finally {
            if ($this->db->transDepth) $this->db->transRollback();
        }
    }

    /** Only cash backing this charge earns collection percentages. Adjustments and excess credit do not. */
    public static function base(array $position, string $basis): int
    {
        $charge = $position['corrected_charge_cents'];
        return match ($basis) {
            'completed' => $charge,
            'collected' => min($charge, $position['cash_net_cents'] - $position['outgoing_allocations_cents']
                + $position['incoming_allocations_cents']),
        };
    }

    public static function supportsAllocation(array $rows): bool
    {
        foreach ($rows as $row) {
            if (($row['split_mode'] ?? '') !== 'fixed' && !isset($row['earning_basis'])) return false;
        }
        return true;
    }

    public static function projection(array $row, array $position): array
    {
        if (!isset($row['earning_basis']) || $row['status'] === 'void') return [];
        $base = self::base($position, $row['earning_basis']);
        $amount = FinanceWebMoney::percentage($base / 100, $row['split_value']);
        $paid = InvoiceCorrectionMoney::nonNegative($row['provider_paid_amount']);
        $excess = max(0, $paid - InvoiceCorrectionMoney::nonNegative($amount) - InvoiceCorrectionMoney::nonNegative($row['absorbed_amount'] ?? 0));
        return ['revised_share'=>$amount, 'overpayment'=>InvoiceCorrectionMoney::decimal($excess)];
    }

    /** The invoice is already locked. Preserve the rate, original gross and every payment. */
    public function refresh(int $clinic, int $invoice, ?array $position = null): void
    {
        if (!$this->enabled()) return;
        if (!$this->db->transDepth) throw new \LogicException();
        $rows = (new FinanceMutationService($this->db))->lockPayouts($clinic, $invoice);
        $changes = [];
        $total = 0;
        foreach ($rows as $row) {
            if ($row['status'] === 'void') continue;
            if ($row['earning_basis'] === null) {
                $total += InvoiceCorrectionMoney::nonNegative($row['provider_share_amount']);
                continue;
            }
            $position ??= (new InvoiceCorrectionService($this->db))->position($clinic, $invoice, true);
            $earned = self::projection($row, $position)['revised_share'];
            $cents = InvoiceCorrectionMoney::nonNegative($earned);
            $total += $cents;
            $paid = InvoiceCorrectionMoney::nonNegative($row['provider_paid_amount']);
            // Only the still-existing excess can remain covered by an earlier decision.
            if (isset($row['absorbed_amount'])) {
                $changes[$row['id']]['absorbed_amount'] = InvoiceCorrectionMoney::decimal(
                    min(InvoiceCorrectionMoney::nonNegative($row['absorbed_amount']), max(0, $paid - $cents))
                );
            }
            $changes[$row['id']] = ($changes[$row['id']] ?? []) + [
                'provider_share_amount'=>$earned,
                'provider_balance_due'=>InvoiceCorrectionMoney::decimal(max(0, $cents-$paid)),
                'status'=>$paid >= $cents ? 'paid' : ($paid ? 'partial' : 'unpaid'),
            ];
        }
        if (!$changes) return;
        $retained = InvoiceCorrectionMoney::decimal(max(0, $position['corrected_charge_cents'] - $total));
        foreach ($rows as $row) {
            if ($row['status'] === 'void') continue;
            $update = ($changes[$row['id']] ?? []) + ['clinic_share_amount'=>$retained];
            if (!empty($row['offset_pending']) && (float)($update['provider_share_amount'] ?? 0) >= (float)$row['provider_paid_amount']) {
                $update['offset_pending'] = 0;
            }
            if (!array_diff_assoc($update, $row)) continue;
            if (!$this->db->table('provider_payouts')->where(['id'=>$row['id'],'clinic_id'=>$clinic,'finance_id'=>$invoice])
                // Derived amounts follow dated receipts. Preserve the agreement's own change timestamp.
                ->update($update+['updated_at'=>$row['updated_at']])) throw new \RuntimeException();
        }
    }
}
