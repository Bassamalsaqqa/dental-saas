<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\RecordRevision;
use App\Models\ClinicSubscriptionModel;

final class SubscriptionReplacementReview
{
    /** Keep stored status distinct from the elapsed-period projection shown to the operator. */
    public static function fromRows(ClinicSubscriptionModel $model, int $clinic, ?array $current, array $rows): array
    {
        $describe = static function (array $row) use ($model, $clinic): array {
            if ((int) $row['clinic_id'] !== $clinic) {
                throw new \LogicException('Subscription clinic mismatch');
            }
            return [
                'id' => (int) $row['id'],
                'plan_id' => (int) $row['plan_id'],
                'stored_status' => $row['status'],
                'grace_days' => $row['grace_days'] ?? 0,
                'status' => $model->markExpiredIfNeeded($row)['status'],
                'start_at' => $row['start_at'],
                'end_at' => $row['end_at'],
                'updated_at' => $row['updated_at'],
            ];
        };
        $winner = $current ? $describe($current) : null;
        $replacements = array_map($describe, $rows); // Ordered by subscription ID on both reads.
        return [
            'current' => $current ? ['status' => $winner['status'], 'stored_status'=>$winner['stored_status']] + $current : null,
            'replacements' => $replacements,
            'revision' => RecordRevision::of('subscription_replacement', [$clinic, $winner, $replacements]),
        ];
    }
}
