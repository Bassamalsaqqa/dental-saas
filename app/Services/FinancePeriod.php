<?php
declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

final class FinancePeriod
{
    public function __construct(private BaseConnection $db) {}

    /** The clinic lock serializes posting with closing, including the first close. */
    private function periods(int $clinic, bool $lock, int $limit): array
    {
        $query = $this->db->table('finance_periods')->select('id,through_day')
            ->where('clinic_id', $clinic)->where('reopened_at', null)->orderBy('id', 'DESC')->limit($limit);
        return $this->db->query($query->getCompiledSelect().($lock ? ' FOR UPDATE' : ''))->getResultArray();
    }

    private function lastClose(int $clinic, bool $lock): int
    {
        $query = $this->db->table('finance_periods')->select('id')->where('clinic_id', $clinic)
            ->orderBy('id', 'DESC')->limit(1);
        return (int)$this->db->query($query->getCompiledSelect().($lock ? ' FOR UPDATE' : ''))->getRow('id');
    }

    private static function covered(?string $through, mixed $day): bool
    {
        return $through !== null && (!ClinicSchedulingSettings::validDate($day) || $day <= $through);
    }

    /** Advisory receipt detail only. Posting still reads the latest close under lock. */
    public function isClosed(int $clinic, mixed $day): bool
    {
        if (!$this->db->tableExists('finance_periods')) return false;
        return self::covered($this->periods($clinic, false, 1)[0]['through_day'] ?? null, $day);
    }

    public static function requireOpen(BaseConnection $db, int $clinic, ...$dates): void
    {
        if (!$db->tableExists('finance_periods')) return;
        if ($clinic < 1 || !$db->transDepth) throw new \DomainException(lang('Finance.periodUnavailable'));
        $through = (new self($db))->periods($clinic, true, 1)[0]['through_day'] ?? null;
        if ($through === null) return;
        foreach ($dates as $day) {
            if (self::covered($through, $day)) {
                throw new \DomainException(lang('Finance.periodClosed'));
            }
        }
    }

    public function controls(int $clinic, int $actor): ?array
    {
        if (!$this->db->tableExists('finance_periods')) return null;
        $access = new PermissionService($this->db);
        if (!$access->hasPermission($actor, 'finance', 'edit') || !ReceiptReplacement::manager($access, $actor)) return null;
        $rows = $this->periods($clinic, false, 2);
        return [
            'id'=>$rows[0]['id'] ?? 0, 'lastClose'=>$this->lastClose($clinic, false), 'through'=>$rows[0]['through_day'] ?? '',
            'previous'=>$rows[1]['through_day'] ?? '',
            'reopen'=>$rows && $access->hasExplicitGrant($actor, 'finance', 'reopen_period'),
            'yesterday'=>(new \DateTimeImmutable(ClinicWorkflowFormatter::forClinic($this->db, $clinic)->currentDate()))
                ->modify('-1 day')->format('Y-m-d'),
        ];
    }

    public function change(int $clinic, int $actor, array $input): void
    {
        $closing = ($input['change'] ?? '') === 'close';
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ((!$closing && (($input['change'] ?? '') !== 'reopen' || $reason === '' || mb_strlen($reason) > 250))
            || ($input['confirmed'] ?? null) !== '1') throw new \InvalidArgumentException();
        if ($this->db->transDepth || !$this->db->transBegin()) throw new \RuntimeException();
        try {
            $guard = new TreasuryWriteGuard($this->db);
            $guard->lockClinicAndAuthorize($clinic, $actor, 'edit');
            $access = new PermissionService($this->db);
            if (!ReceiptReplacement::manager($access, $actor)
                || (!$closing && !$access->hasExplicitGrant($actor, 'finance', 'reopen_period'))) {
                throw new FinanceSettlementConflict('PERIOD_UNAUTHORIZED', 403);
            }
            if (!$this->db->tableExists('finance_periods')) {
                throw new FinanceSettlementConflict('PERIOD_UNAVAILABLE', 503);
            }
            $rows = $this->periods($clinic, true, 2);
            $latest = $rows[0] ?? null;
            if ((string)$this->lastClose($clinic, true) !== ($input['last_close'] ?? null)
                || (string)($latest['id'] ?? 0) !== ($input['period_id'] ?? null) || (!$latest && !$closing)) {
                throw new \UnexpectedValueException();
            }
            $now = $guard->lockedNow($clinic);
            $stamp = $now->format('Y-m-d H:i:s');
            $before = $latest['through_day'] ?? null;
            $after = $rows[1]['through_day'] ?? null;
            $periods = $this->db->table('finance_periods');
            if ($closing) {
                $after = $input['through'] ?? null;
                if (!ClinicSchedulingSettings::validDate($after) || $after < '1000-01-01' || $after <= $before || $after >= $now->format('Y-m-d')) {
                    throw new \InvalidArgumentException();
                }
                if (!$periods->insert(['clinic_id'=>$clinic,'through_day'=>$after])) throw new \RuntimeException();
                $id = $this->db->insertID();
            } else {
                $id = $latest['id'];
                if (!$periods->where(['clinic_id'=>$clinic,'id'=>$id,'reopened_at'=>null])->update(['reopened_at'=>$stamp])
                    || $this->db->affectedRows() !== 1) throw new \RuntimeException();
            }
            $action = $closing ? 'close' : 'reopen';
            if (!$this->db->table('activity_logs')->insert([
                'clinic_id'=>$clinic, 'user_id'=>$actor, 'entity_type'=>'finance_period', 'entity_id'=>$id,
                'action'=>$action, 'description'=>'period_'.$action, 'ip_address'=>$guard->requestIp(),
                'metadata'=>json_encode(['before'=>$before,'after'=>$after,'reason'=>$closing ? null : $reason,
                    'audit_context'=>['channel'=>'web','at'=>$now->format(DATE_ATOM)]], JSON_THROW_ON_ERROR),
                'created_at'=>$stamp,'updated_at'=>$stamp,
            ]) || !$this->db->transStatus() || !$this->db->transCommit()) throw new \RuntimeException();
        } finally {
            if ($this->db->transDepth) $this->db->transRollback();
        }
    }
}
