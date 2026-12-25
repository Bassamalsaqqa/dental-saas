<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\ReceiptAllocation;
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

        $draft = FormRetry::fields($request, ReceiptAllocation::EDITABLE_DETAILS);
        return compact('document', 'version', 'draft', 'message', 'errors');
    }

    /** Review before rotating the language token. A stale draft must never acquire fresh versions. */
    public static function review(array $retry, array $finance): array
    {
        if (!isset($retry['draft'])) {
            return $retry;
        }
        if (($retry['document'] ?? null) !== $finance['transaction_id']
            || ($retry['version'] ?? null) !== FinanceSettlementRequestService::parentVersion($finance)) {
            return array_intersect_key($retry, array_flip(['path', 'until', 'return_to']))
                + ['message' => 'Studio.recordNeedsReview'];
        }
        // A retry issued before the form changed may still contain financial fields.
        $allowed = $finance['transaction_type'] === 'invoice' ? ['internal_note'] : ReceiptAllocation::EDITABLE_DETAILS;
        $retry['draft'] = array_intersect_key($retry['draft'], array_flip($allowed));
        unset($retry['reattach']);
        return $retry;
    }
}
