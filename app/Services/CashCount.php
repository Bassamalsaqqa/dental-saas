<?php

namespace App\Services;

use App\Services\InvoiceCorrectionMoney as Money;
use CodeIgniter\Database\BaseConnection;

/** An observed count is evidence only. It never changes the ledger or closes a period. */
final class CashCount
{
    public function __construct(private BaseConnection $db) {}

    private static function scope(int $clinic, string $day): array
    {
        return ['clinic_id'=>$clinic, 'entity_type'=>'cash_drawer', 'action'=>'count',
            'entity_id'=>(int)str_replace('-', '', $day)];
    }

    public function latest(int $clinic, string $day): array
    {
        $row = $this->db->table('activity_logs')->select('activity_logs.id,activity_logs.user_id,metadata,u.first_name,u.last_name')
            ->join('users u','u.id=activity_logs.user_id','left')
            ->where('activity_logs.clinic_id', $clinic)->where('entity_type','cash_drawer')->where('action','count')
            ->where('entity_id',(int)str_replace('-', '', $day))->orderBy('activity_logs.id', 'DESC')->get(1)->getRowArray();
        if (!$row) return [];
        return $row + json_decode($row['metadata'], true, flags: JSON_THROW_ON_ERROR);
    }

    public static function revision(string $day, array $receipts, array $last): string
    {
        return hash('sha256', json_encode([$day, $receipts['currency'], $receipts['day']['cash'],
            $last['id'] ?? null], JSON_THROW_ON_ERROR));
    }

    public function record(int $clinic, int $actor, array $input): string
    {
        if (($input['confirmed'] ?? '') !== '1' || !FinanceTransferService::isClientKey($input['key'] ?? null)) {
            throw new \InvalidArgumentException('Confirm opening cash.');
        }
        try {
            $opening = Money::nonNegative($input['opening'] ?? null);
            $counted = Money::nonNegative($input['counted'] ?? null);
        } catch (\DomainException) {
            throw new \InvalidArgumentException('Invalid cash amount.');
        }
        if ($this->db->transDepth || !$this->db->transBegin()) throw new \RuntimeException('Cannot start count.');
        try {
            $guard = new TreasuryWriteGuard($this->db);
            $guard->lockClinicAndAuthorize($clinic, $actor, 'create');
            if (!(new PermissionService($this->db))->hasPermission($actor, 'finance', 'reports')
                || !(new PlanGuard($this->db))->financePageGrants($clinic)['finance']) {
                throw new \DomainException('Report access is required.');
            }
            $local = $guard->lockedNow($clinic);
            $day = $local->format('Y-m-d');
            $terms = ['key'=>$input['key'], 'revision'=>$input['revision'] ?? null,
                'opening'=>Money::decimal($opening), 'counted'=>Money::decimal($counted)];
            // The clinic lock serializes identities, including retries after another count or midnight.
            $previous = $this->db->table('activity_logs')->select('user_id,metadata')
                ->where(['clinic_id'=>$clinic, 'entity_type'=>'cash_drawer', 'action'=>'count'])
                ->where("JSON_VALUE(metadata, '$.key') =", $terms['key'])->get(1)->getRowArray();
            if ($previous) {
                $prior = json_decode($previous['metadata'], true, flags: JSON_THROW_ON_ERROR);
                if ((int)$previous['user_id'] !== $actor || array_replace($prior, $terms) !== $prior) {
                    throw new \UnexpectedValueException('Conflicting count.');
                }
                return 'alreadySaved';
            }
            $last = $this->latest($clinic, $day);
            $receipts = (new FinanceCashReadService($this->db))->cashForCount($clinic, $day);
            $cash = $receipts['day']['cash'] ?? null;
            if ($cash === null || self::revision($day, $receipts, $last) !== $terms['revision']) {
                throw new \UnexpectedValueException('Drawer changed.');
            }
            $expected = Money::sum($opening, ...array_values($cash));
            $stamp = new \DateTimeImmutable('now');
            $metadata = $terms + ['day'=>$day, 'time'=>$local->format('H:i'),
                'audit_context'=>['channel'=>'web', 'at'=>$stamp->format(DATE_ATOM)], 'currency'=>$receipts['currency'], 'expected'=>Money::decimal($expected),
                'difference'=>Money::decimal(Money::sum($counted, -$expected)), 'movement_cents'=>$cash];
            $now = $stamp->format('Y-m-d H:i:s');
            if (!$this->db->table('activity_logs')->insert(self::scope($clinic, $day) + [
                'user_id'=>$actor, 'description'=>'cash_count', 'ip_address'=>$guard->requestIp(),
                'metadata'=>json_encode($metadata, JSON_THROW_ON_ERROR), 'created_at'=>$now, 'updated_at'=>$now,
            ]) || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Cash count failed.');
            }
            return 'saved';
        } finally {
            if ($this->db->transDepth) $this->db->transRollback();
        }
    }
}
