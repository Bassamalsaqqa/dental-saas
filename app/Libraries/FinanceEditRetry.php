<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\FinanceMutationService;
use App\Services\FinanceSettlementRequestService;

/** Only rejected browser edits. The locked writers still compare the submitted versions. */
final class FinanceEditRetry
{
    public static function rejected(object $request, array $finance, ?string $message, array $errors = []): array
    {
        if (in_array($message, ['Finance.saveUnconfirmed', 'Finance.settlementConflictHelp'], true)) {
            return compact('message');
        }

        $version = FinanceSettlementRequestService::parentVersion($finance);
        $document = $finance['transaction_id'];
        if ($finance['transaction_type'] === 'invoice') {
            $draft = FormRetry::fields($request, ['internal_note']);
            return compact('document', 'version', 'draft', 'message');
        }

        $draft = FormRetry::fields($request, [
            'patient_id', 'examination_id', 'amount_original', 'currency', 'exchange_rate', 'payment_method',
            'discount_amount', 'tax_percentage', 'transaction_date', 'paid_date', 'due_date',
            'description', 'service_type', 'service_details', 'notes',
        ]);
        // update() already verified the shape, row IDs and version. Preserve sparse column indexes.
        $draft += array_intersect_key($request->getPost(), array_flip([
            'provider_split_version', 'provider_split_enabled', 'provider_payout_id', 'provider_type',
            'provider_user_id', 'provider_name_snapshot', 'provider_split_mode', 'provider_split_value',
            'provider_split_notes', 'provider_mark_paid_now', 'provider_paid_amount', 'provider_paid_method',
            'provider_paid_date',
        ]));
        $file = $request->getFile('check_scan');
        $reattach = $file && $file->getError() !== UPLOAD_ERR_NO_FILE;
        return compact('document', 'version', 'draft', 'message', 'errors', 'reattach');
    }

    /** Review before rotating the language token. A stale draft must never acquire fresh versions. */
    public static function review(array $retry, array $finance, array $allocations): array
    {
        if (!isset($retry['draft'])) {
            return $retry;
        }
        $split = $retry['draft']['provider_split_version'] ?? null;
        if (($retry['document'] ?? null) !== $finance['transaction_id']
            || ($retry['version'] ?? null) !== FinanceSettlementRequestService::parentVersion($finance)
            || ($finance['transaction_type'] !== 'invoice' && ($split !== null || $allocations)
                && $split !== FinanceMutationService::allocationVersion($allocations))) {
            return array_intersect_key($retry, array_flip(['path', 'until', 'return_to']))
                + ['message' => 'Studio.recordNeedsReview'];
        }
        return $retry;
    }
}
