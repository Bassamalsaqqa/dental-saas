<?php

namespace App\Services;

/** Replay signed financial changes without modifying the clinical record. */
final class InvoiceLinePrices
{
    /** Redact display copies only. Keep the original snapshot and replay inputs intact. */
    public static function forDisplay(array $prices, array $sources): array
    {
        $visible = array_column($sources, 'procedure_name', 'id');
        foreach ($prices as $key => $line) {
            $id = (int)($line['id'] ?? $key);
            if (!isset($visible[$id])) {
                $prices[$key]['name'] = lang('Finance.affectedCharge').' #'.$id;
            }
        }
        return $prices;
    }

    public static function current(array $position, array $lines, ?string $unit): array
    {
        $invoice = $position['original'];
        if (!$lines || !InvoiceCorrectionService::canPriceInBookedUnit($invoice, $unit)) return [];
        $prices = [];
        try {
            $names = array_count_values(array_column($lines, 'procedure_name'));
            foreach ($lines as $index=>$line) {
                if ($line['status'] !== 'invoiced' || $line['currency'] !== $unit
                    || (int)$line['patient_id'] !== (int)$invoice['patient_id']
                    || (int)$line['finance_id'] !== (int)$invoice['id']
                    || (int)$line['clinic_id'] !== (int)$invoice['clinic_id']) return [];
                $amount = InvoiceCorrectionMoney::nonNegative($line['invoice_price'] ?? $line['net_production_amount']);
                $name = $line['procedure_name'];
                if (($names[$name] ?? 0) > 1) {
                    $name = implode(' · ', array_filter([$name, $line['tooth_numbers'] ?? null, $line['service_date'] ?? null, (string)($index + 1)]));
                }
                $prices[(int)$line['id']] = ['name'=>$name, 'price'=>InvoiceCorrectionMoney::decimal($amount)];
            }
            foreach ($position['corrections'] as $document) {
                $change = json_decode($document['snapshot_json'], true)['line_price'] ?? null;
                $id = $change['id'] ?? 0;
                if (!is_int($id) || !isset($prices[$id]) || $prices[$id]['price'] !== ($change['before'] ?? null)) return [];
                $after = InvoiceCorrectionMoney::nonNegative($change['after'] ?? null);
                if (InvoiceCorrectionMoney::nonNegative($change['before']) - $after !== InvoiceCorrectionMoney::cents($document['amount_base'])) return [];
                $prices[$id]['price'] = InvoiceCorrectionMoney::decimal($after);
            }
            // Keep the issued invoice discount as one booked amount. Never infer a tax adjustment.
            if (InvoiceCorrectionMoney::cents($invoice['tax_amount'] ?? 0) !== 0 || (float)($invoice['tax_percentage'] ?? 0) !== 0.0) return [];
            $total = -InvoiceCorrectionMoney::nonNegative($invoice['discount_amount'] ?? 0);
            foreach ($prices as $line) $total = InvoiceCorrectionMoney::sum($total, InvoiceCorrectionMoney::cents($line['price']));
            if ($total !== $position['corrected_charge_cents']) return [];
            $choices = [];
            foreach ($prices as $id=>$line) $choices[$id.':'.$line['price']] = $line;
            return $choices;
        } catch (\DomainException) {
            return [];
        }
    }

    public static function selected(array $state, string $selection): array
    {
        $prices = self::current($state['position'], $state['clinical_lines'], $state['booked_unit']);
        if (!isset($prices[$selection])) {
            throw new \DomainException('Review the current line price.');
        }
        return ['id'=>(int)$selection, 'name'=>$prices[$selection]['name'], 'before'=>$prices[$selection]['price']];
    }
}
