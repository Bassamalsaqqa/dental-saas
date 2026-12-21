<?php

declare(strict_types=1);

namespace App\Services;

/** Parse form values before the platform invoice writer acquires any locks. */
final class PlatformInvoiceInput
{
    public const METHODS = [
        'bank_transfer'=>'bankTransfer', 'card'=>'card', 'cash'=>'cash', 'check'=>'check', 'other'=>'other',
    ];

    public static function payment(array $post): array
    {
        $errors = [];
        $amount = self::decimal($post['payment_amount'] ?? null);
        if ($amount === null || PlatformInvoiceOverview::cents($amount) <= 0) {
            $errors['payment-amount'] = lang('Studio.platformAmountCheck');
        }
        $method = $post['payment_method'] ?? null;
        if (!is_string($method) || !isset(self::METHODS[$method])) {
            $errors['payment-method'] = lang('Studio.platformMethodCheck');
        }
        $reference = $post['transaction_reference'] ?? '';
        $notes = $post['payment_notes'] ?? '';
        if (!is_string($reference) || mb_strlen($reference) > 80) {
            $errors['payment-reference'] = lang('Studio.platformReferenceCheck');
        }
        if (!is_string($notes) || strlen($notes) > 65535) $errors['payment-notes'] = lang('Studio.platformNotesCheck');
        return ['errors'=>$errors, 'values'=>$errors ? [] : [
            'amount'=>$amount, 'payment_method'=>$method, 'transaction_reference'=>$reference, 'notes'=>$notes,
        ]];
    }

    public static function invoice(array $post, ?string $issue, ?string $due): array
    {
        $errors = [];
        $clinic = ControlPlaneSubscriptionService::positiveId($post['clinic_id'] ?? null);
        if (!$clinic) $errors['clinic_id'] = lang('Studio.platformClinicCheck');
        if (!$issue) $errors['issue_date'] = lang('Studio.platformIssueCheck');
        if (!$due) $errors['due_date'] = lang('Studio.platformDueCheck');
        $unit = ProviderCurrencySummary::currency(is_string($post['currency'] ?? null) ? $post['currency'] : null);
        if ($unit === 'UNKNOWN') $errors['currency'] = lang('Studio.platformUnitCheck');
        $tax = self::decimal($post['tax_percentage'] ?? null);
        if ($tax === null || PlatformInvoiceOverview::cents($tax) > 99999) {
            $errors['taxPercentage'] = lang('Studio.platformTaxCheck');
        }
        foreach (['notes', 'private_notes'] as $key) {
            if (!is_string($post[$key] ?? '') || strlen($post[$key] ?? '') > 65535) {
                $errors[$key] = lang('Studio.platformNotesCheck');
            }
        }
        $rows = $post['line_items_json'] ?? null;
        $items = is_string($rows) && strlen($rows) <= 65535 ? json_decode($rows, true) : null;
        $lines = [];
        if (!$items || !is_array($items) || !array_is_list($items)) {
            $errors['invoice-lines'] = lang('Studio.platformLineCheck');
        } else {
            foreach ($items as $row) {
                $qty = $row['quantity'] ?? null;
                $price = $row['unit_price'] ?? null;
                $amount = self::decimal(is_float($price) ? (string) $price : $price);
                if (!is_array($row) || !is_string($row['description'] ?? null)
                    || (!is_int($qty) && !is_string($qty)) || !preg_match('/^[0-9]{1,15}$/D', (string) $qty)
                    || $amount === null || (($amount === '0.00' || (int) $qty === 0) && trim($row['description']) === '')) {
                    $errors['invoice-lines'] = lang('Studio.platformLineCheck');
                    break;
                }
                $lines[] = ['description'=>$row['description'], 'quantity'=>(int) $qty, 'unit_price'=>$amount];
            }
        }

        return ['errors'=>$errors, 'values'=>$errors ? [] : [
            'clinic_id'=>$clinic, 'currency'=>$unit, 'issue_date'=>$issue, 'due_date'=>$due, 'tax_percentage'=>$tax,
            'items'=>$lines, 'notes'=>$post['notes'] ?? '', 'private_notes'=>$post['private_notes'] ?? '',
        ]];
    }

    private static function decimal(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) return null;
        $value = SettingsService::normalizeToLatinDigits(str_replace('٫', '.', trim((string) $value)));
        if (str_starts_with($value, '.')) $value = '0' . $value;
        $cents = PlatformInvoiceOverview::cents($value);
        if ($cents === null || $cents < 0) return null;
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
