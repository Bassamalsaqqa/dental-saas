<?php

namespace App\Models;

use App\Services\PlatformPlanEditor;
use CodeIgniter\Model;

class PlanModel extends Model
{
    protected $table = 'plans';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $allowedFields = [
        'name',
        'status',
        'features_json',
        'limits_json',
        'created_at',
        'updated_at'
    ];
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    /** Recheck the displayed plan under the lock used by subscription changes. */
    public function changeIfCurrent(int $id, mixed $revision, ?array $changes): string
    {
        if (!is_string($revision) || $revision === '') return 'planChanged';
        if (!$this->db->transStatus() || !$this->db->transBegin()) return 'planSaveUnknown';
        try {
            $current = $this->db->query('SELECT * FROM plans WHERE id = ? FOR UPDATE', [$id])->getRowArray();
            if (!$current || !hash_equals(PlatformPlanEditor::revision($current), $revision)) {
                $this->db->transRollback();
                return 'planChanged';
            }
            if ($changes === null) {
                if ((new ClinicSubscriptionModel($this->db))->withoutTenantScope()->where('plan_id', $id)->countAllResults()) {
                    $this->db->transRollback();
                    return 'planLinked';
                }
                $saved = $this->delete($id);
            } else {
                $saved = $this->update($id, $changes);
            }
            if ($saved && $this->db->transStatus() && $this->db->transCommit()) return '';
        } catch (\Throwable $error) {
            log_message('error', 'PLAN_CHANGE_FAILED {type}', ['type'=>get_class($error)]);
        }
        $this->db->transRollback();
        return 'planSaveUnknown';
    }

    /** Existing platform projection. This does not represent an invoice or payment. */
    public static function monthlyProjection(array $plan): float
    {
        $limits = json_decode($plan['limits_json'] ?? '{}', true) ?? [];
        $price = (float) ($limits['price'] ?? 0);
        return match ($limits['duration'] ?? 'monthly') {
            'monthly' => $price,
            'yearly' => $price > 0 ? $price / 12 : 0.0,
            default => 0.0,
        };
    }
}
