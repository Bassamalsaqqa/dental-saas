<?php

namespace App\Services;

final class InvoicePickerState
{
    /** Resolve the whole selection against the currently authorized patient rows. */
    public static function resolve(string $form, int $patient, string $type, array $lines, array $requested, array $post): array
    {
        $source = $post['source_modal'] ?? '';
        $retry = $source === $form . '_reselect';
        $postedType = $post['transaction_type'] ?? null;
        $restore = ($source === $form || $retry)
            && ($patient === 0 || (string) $patient === ($post['patient_id'] ?? null))
            && in_array($postedType, ['invoice', 'payment', 'adjustment', 'refund'], true)
            && (in_array($form, ['finance_create', 'studio_finance_transaction'], true) || $postedType === $type);
        if ($restore) {
            $type = $postedType;
            // An unchecked group is intentionally absent from POST. Never fall back to GET.
            $requested = $type === 'invoice' ? ($post['clinical_charge_line_ids'] ?? []) : [];
        }
        $ids = ClinicalChargeLineService::selectionIds($requested) ?? [];
        $rows = array_intersect_key(array_column($lines, null, 'id'), array_flip($ids));
        $prices = $restore && $type === 'invoice' ? ($post['line_prices'] ?? []) : [];
        $quote = count($rows) === count($ids) ? ClinicalChargeLineService::invoiceQuote($rows, $prices) : null;
        $draftPrices = !$quote && count($rows) === count($ids)
            ? ClinicalChargeLineService::recoverPrices($rows, $prices) : [];
        $blocked = !$quote && !$draftPrices && ($requested !== [] || ($restore && $retry && $type === 'invoice'));
        if ($blocked) {
            $ids = [];
            $type = $type ?: 'invoice';
        }
        // A populated quote still needs its lines after validation or native Enter submission.
        $requiresSelection = $blocked || ($restore && $retry) || ($type === 'invoice' && ($quote !== null || $draftPrices));
        $source = $form . ($requiresSelection ? '_reselect' : '');
        // A redirected quote may have changed units since the form was submitted.
        $restoreRate = $restore && (!$quote || ($post['currency'] ?? null) === $quote['currency']);
        return compact('draftPrices', 'requiresSelection', 'restoreRate', 'ids', 'quote', 'blocked', 'source', 'restore', 'type');
    }
}
