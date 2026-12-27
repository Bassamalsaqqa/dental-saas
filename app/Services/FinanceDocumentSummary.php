<?php

namespace App\Services;

/** Read-only presentation of recorded amounts. Never infer a unit from the current clinic. */
final class FinanceDocumentSummary
{
    public static function clinicalDetails(array $finance, array $lines): array
    {
        $work = [];
        $items = '';
        foreach ($lines as $line) {
            $label = !empty($line['entered_in_error']) ? lang('Finance.sourceReviewRequired')
                : ($line['procedure_name'] ?? lang('Finance.clinicalChargeLine'));
            $work[] = $label . ' - '
                . \App\Services\ProviderCurrencySummary::native($line['invoice_price'] ?? $line['net_production_amount'] ?? null, $line['currency'] ?? null);
        }
        $notes = str_replace("\r\n", "\n", trim((string)($finance['service_details'] ?? '')));
        if ($work) {
            // Older forms appended both the selected labels and the itemized list. Keep any other text.
            $items = implode("\n", $work);
            $labels = implode("\n", array_column($lines, 'procedure_name'));
            foreach ([$labels . "\n" . $items, $items] as $suffix) {
                if ($notes === $suffix || str_ends_with($notes, "\n" . $suffix)) {
                    $notes = rtrim(substr($notes, 0, -strlen($suffix)));
                    break;
                }
            }
        }
        return [$notes, $items];
    }

    /** Only link live records joined on both patient and clinic. */
    public static function sources(array $lines, bool $treatments, bool $exams, ?string $returnTo = null): array
    {
        $result = [];
        foreach ($lines as $line) {
            $id = (int)($line['finance_id'] ?? 0);
            if (!$id) continue;
            if (!empty($line['entered_in_error'])) {
                $line = array_intersect_key($line, array_flip(['entered_in_error','currency','net_production_amount','invoice_price']));
            }
            $treatment = $treatments ? (int)($line['linked_treatment'] ?? 0) : 0;
            $exam = $exams ? (int)($line['linked_examination'] ?? 0) : 0;
            $path = $treatment ? 'treatment/'.$treatment : ($exam ? 'examination/'.$exam : null);
            $label = $treatment ? (trim((string)($line['treatment_name'] ?? '')) ?: lang('UI.patientTreatment'))
                : ($exam ? lang('UI.patientClinicalExamination') : lang('UI.patientClinicalWork'));
            $result[$id][] = [
                'label'=>!empty($line['entered_in_error']) ? lang('Finance.affectedCharge') : $label,
                'entered_in_error'=>!empty($line['entered_in_error']), 'url'=>$path ? workflow_context_url($path, $returnTo) : null,
                'reference'=>$treatment ? ($line['treatment_number'] ?? '') : ($exam ? ($line['examination_number'] ?? '') : ''),
                'icon'=>$treatment ? 'fas fa-tooth' : 'fas fa-stethoscope',
                'amount'=>isset($line['net_production_amount']) ? (float)($line['invoice_price'] ?? $line['net_production_amount']) : null,
                'currency'=>(string)($line['currency'] ?? ''),
            ];
        }
        return $result;
    }

    public static function monthLabel(string $period, string $locale): string
    {
        $month = new \DateTimeImmutable(substr($period, 0, 7) . '-01');
        if ($locale !== 'ar') return $month->format('M Y');
        if (!class_exists(\IntlDateFormatter::class)) return $month->format('Y-m');
        return \IntlDateFormatter::formatObject($month, 'MMMM y', 'ar_PS@numbers=latn') ?: $month->format('Y-m');
    }

    public static function totals(array $rows, string $amount, string $currency): string
    {
        return self::nativeTotals($rows, $amount, $currency)['display'];
    }

    /** Only a single known unit can have a scalar total. */
    public static function nativeTotals(array $rows, string $amount = 'net_production_amount', string $currency = 'currency'): array
    {
        $cents = [];
        $unknown = [];
        foreach ($rows as $row) {
            $unit = ProviderCurrencySummary::currency($row[$currency] ?? null);
            $value = $row[$amount] ?? ($amount === 'invoice_price' ? ($row['net_production_amount'] ?? null) : null);
            if ($unit === 'UNKNOWN' || !is_numeric($value)) {
                // Two missing units are not evidence that the amounts can be added.
                $unknown[] = ProviderCurrencySummary::native(is_numeric($value) ? $value : null, $unit);
                continue;
            }
            $cents[$unit] = ($cents[$unit] ?? 0) + (int) round($value * 100);
        }
        $parts = [];
        foreach ($cents as $unit => $sum) {
            $parts[] = ProviderCurrencySummary::native($sum / 100, $unit);
        }
        return [
            'display' => $rows ? implode(' · ', array_merge($parts, $unknown)) : '—',
            'amount' => !$rows ? 0.0 : (!$unknown && count($cents) === 1 ? reset($cents) / 100.0 : null),
        ];
    }

    private static function verifiedPosition(int $id, ?array $position, int $count, ?string $unit): bool
    {
        return $id > 0 && (int) ($position['id'] ?? 0) === $id && !($position['history_unknown'] ?? true)
            && is_numeric($position['remaining'] ?? null) && (float) $position['remaining'] >= 0
            && (int) ($position['payment_count'] ?? -1) === $count
            && ProviderCurrencySummary::currency($unit) !== 'UNKNOWN' && ($position['currency'] ?? null) === $unit;
    }

    /** The patient header needs only the open count and verified payment destinations. */
    public static function invoiceShortcuts(array $positions, string $baseCurrency, string $today, array $documents): array
    {
        $current = [];
        $open = 0;
        $unknown = false;
        foreach ($positions as $id => $row) {
            if (($row['payment_status'] ?? '') === 'cancelled') continue;
            if (!self::verifiedPosition((int) $id, $row, (int) $row['all_payment_count'], $row['currency'])) {
                $unknown = true;
                continue;
            }
            if ((float) $row['remaining'] > 0) $open++;
            $current[] = $row;
        }
        $invoices = [];
        foreach ($documents as $document) {
            if ($document['transaction_type'] !== 'invoice') continue;
            $id = (int) $document['id'];
            $position = $positions[$id] ?? null;
            $invoices[$id] = self::invoicePosition($document, $position, (int) ($position['all_payment_count'] ?? -1),
                (string) $document['booked_currency'], $baseCurrency, $today);
        }
        return ['invoices'=>$invoices, 'open' => $unknown ? null : $open,
            'eligible' => FinanceStatementReadService::settlementAmounts($current, 'patient', $baseCurrency)];
    }

    /** Same position as the patient file, separate from the original document used for receipt evidence. */
    public static function invoicePosition(array $row, ?array $position, int $count, string $unit, string $baseCurrency, string $today): array
    {
        if (FinanceWebMoney::conflictingInvoiceTotal($row) || !self::verifiedPosition((int) $row['id'], $position, $count, $unit)) {
            $unknown = ['due' => null, 'eligible' => false, 'status' => 'unknown'];
            // A legacy paid flag cannot authorize collection or prove a cash receipt.
            if (!$count && $position && (int)($position['id'] ?? 0) === (int)$row['id']
                && (int)($position['all_payment_count'] ?? -1) === 0 && empty($row['correction_position'])
                && ($row['payment_status'] ?? '') === 'paid' && is_numeric($row['balance_due'] ?? null)
                && (float)$row['balance_due'] === 0.0 && (float)($row['total_amount'] ?? 0) > 0
                && (float)($row['amount_paid'] ?? 0) === (float)$row['total_amount']
                && ($position['currency'] ?? null) === $unit && ProviderCurrencySummary::currency($unit) !== 'UNKNOWN') {
                $unknown['recordedDue'] = ProviderCurrencySummary::native($row['balance_due'], $unit);
            }
            return $unknown;
        }
        $due = (float) $position['remaining'];
        $status = $row['payment_status'] ?? 'pending';
        if ($status !== 'cancelled' && (empty($row['correction_position']) || ($due > 0 && $status === 'paid'))) {
            $status = match (true) {
                $due <= 0 => 'paid',
                !empty($row['due_date']) && $row['due_date'] < $today => 'overdue',
                $due < (float) ($position['corrected_charge'] ?? $row['total_amount']) => 'partial',
                default => 'pending',
            };
        }
        $eligible = $status !== 'cancelled'
            && (bool) FinanceStatementReadService::settlementAmounts([$position], 'patient', $baseCurrency);
        return compact('due', 'eligible', 'status');
    }

    /** Use statement positions even when older documents have a cached balance. */
    public static function patientAccount(array $documents, array $settlements, array $positions, string $baseCurrency, string $today, array $receiptCredits = []): array
    {
        $invoices = $received = $returned = $current = $details = [];
        $direct = $voids = $directRefunds = [];
        $cashUnknown = false;
        $counts = array_count_values(array_column($settlements, 'finance_id'));
        $incomplete = false;
        $open = 0;
        foreach ($documents as $row) {
            if (($row['payment_status'] ?? '') === 'cancelled') continue;
            $entry = ['value' => $row['total_amount'] ?? null, 'unit' => $row['booked_currency'] ?? null];
            switch ($row['transaction_type'] ?? '') {
                case 'invoice':
                    $id = (int) ($row['id'] ?? 0);
                    $position = $positions[$id] ?? null;
                    // The ledger, timeline, activity trail and destination all describe the same current position.
                    $detail = self::invoicePosition($row, $position, $counts[$id] ?? 0, (string) $entry['unit'], $baseCurrency, $today);
                    $detail['settled'] = $detail['due'] !== null && is_numeric($position['ledger_settled'] ?? null)
                        ? (float) $position['ledger_settled'] : null;
                    if ($detail['due'] !== null && (($position['credits'] ?? 0) > 0 || ($position['increases'] ?? 0) > 0)) {
                        $detail['charge'] = $entry['value'] = $position['corrected_charge'];
                    }
                    $details[$id] = $detail;
                    if ($detail['due'] === null) {
                        $incomplete = true;
                    } else {
                        $current[] = $position;
                        if ((float) $position['remaining'] > 0) $open++;
                    }
                    $invoices[] = $entry + ['due' => $position['remaining'] ?? null];
                    break;
                case 'payment':
                    $received[] = $entry;
                    $direct[$row['id']] = $row;
                    break;
                case 'refund': $returned[] = $entry; break;
            }
        }
        foreach ($settlements as $row) {
            if (($row['transaction_type'] ?? '') === 'payment' && in_array($row['type'] ?? '', ['void', 'refund'], true)) {
                $id = $row['finance_id'];
                if (!isset($direct[$id])) continue;
                $source = $direct[$id];
                try {
                    $amount = InvoiceCorrectionMoney::nonNegative($row['amount'] ?? null);
                    $sourceTotal = InvoiceCorrectionMoney::nonNegative($source['total_amount'] ?? null);
                    if (!$amount || ($source['booked_currency'] ?? null) !== ($row['booked_unit'] ?? null)) {
                        $cashUnknown = true;
                    } elseif ($row['type'] === 'void') {
                        if (isset($voids[$id]) || isset($directRefunds[$id]) || $amount !== $sourceTotal) {
                            $cashUnknown = true;
                        }
                        $voids[$id] = $amount;
                    } else {
                        $directRefunds[$id] = InvoiceCorrectionMoney::sum($directRefunds[$id] ?? 0, $amount);
                        if (isset($voids[$id]) || $directRefunds[$id] > $sourceTotal) {
                            $cashUnknown = true;
                        }
                    }
                } catch (\DomainException) {
                    $cashUnknown = true;
                }
                $returned[] = ['value' => $row['amount'] ?? null, 'unit' => $row['booked_unit'] ?? null];
                continue;
            }
            if (($row['transaction_type'] ?? '') !== 'invoice') continue;
            $entry = ['value' => $row['amount'] ?? null, 'unit' => $row['booked_unit'] ?? null];
            if ($row['type'] === 'payment') $received[] = $entry;
            if (in_array($row['type'], ['refund','void'], true)) $returned[] = $entry;
        }
        // A direct void or refund has two records but only one monetary effect.
        foreach ($direct as $id => $source) {
            // The patient ledger omits unlinked reversals, so the returned amount is unverified.
            if (!empty($source['standalone_receipt_ambiguous'])) {
                $cashUnknown = true;
                continue;
            }
            if (!isset($source['standalone_receipt'])) continue;
            $void = $source['standalone_receipt']['void_base'] ?? null;
            $hasRefundBase = array_key_exists('refund_base', $source['standalone_receipt']);
            $refundBase = $source['standalone_receipt']['refund_base'] ?? null;
            try {
                if (InvoiceCorrectionMoney::nonNegative($void) !== ($voids[$id] ?? 0)) {
                    $cashUnknown = true;
                } elseif ($hasRefundBase) {
                    if ($refundBase === null || InvoiceCorrectionMoney::nonNegative($refundBase) !== ($directRefunds[$id] ?? 0)) {
                        $cashUnknown = true;
                    }
                } elseif (!empty($directRefunds[$id])) {
                    $cashUnknown = true;
                }
            } catch (\DomainException) {
                $cashUnknown = true;
            }
        }
        $net = $received;
        foreach ($returned as $refund) {
            $net[] = ['value' => is_numeric($refund['value']) ? -$refund['value'] : null, 'unit' => $refund['unit']];
        }
        // Do not turn two unknown units into a combined balance or present an incomplete subtotal.
        $total = static function (array $entries, string $column = 'value'): string {
            foreach ($entries as $entry) {
                if (ProviderCurrencySummary::currency($entry['unit']) === 'UNKNOWN' || !is_numeric($entry[$column])) {
                    return lang('Finance.historicalBalanceUnavailable');
                }
            }
            return self::totals($entries, $column, 'unit');
        };
        $unknown = lang('Finance.historicalBalanceUnavailable');
        $balance = $incomplete || $cashUnknown ? [] : self::patientBalance($current, $direct, $receiptCredits, $returned);
        return [
            'net_cents' => $balance['net'] ?? null,
            'available_cents' => $balance['available'] ?? null,
            'unit' => $balance['unit'] ?? null,
            'receipt_credits' => $receiptCredits,
            'invoices' => $details,
            'open' => $incomplete ? null : $open,
            // Each verified invoice remains actionable even if a different one prevents a reliable account total.
            'eligible' => $current ? FinanceStatementReadService::settlementAmounts($current, 'patient', $baseCurrency) : [],
            'amounts' => [
                'Finance.balanceDue' => $incomplete ? $unknown : $total($invoices, 'due'),
                'UI.patientTotalBilled' => $total($invoices),
                'Finance.moneyReceived' => $total($received),
                'Finance.refundsAndVoids' => $cashUnknown ? $unknown : $total($returned),
                'Finance.netCashReceived' => $cashUnknown ? $unknown : $total($net),
            ],
        ];
    }

    /** Fold complete receipt batches into the statement's full-scope invoice position. */
    public static function statementAccount(array $statement, string $base, iterable $batches): array
    {
        $unit = array_key_first($statement['totals']);
        $valid = $statement['invoice_complete'] && $statement['currencies'] === [$unit] && ProviderCurrencySummary::currency($unit) !== 'UNKNOWN';
        $invoice = $statement['invoice_credit'];
        $hasEvidence = (bool)$invoice;
        $empty = ($statement['empty_projection'] ?? false) && !$invoice && $unit === $base
            && $statement['totals'] === [$base=>['opening'=>0.0, 'movement'=>0.0, 'closing'=>0.0]];
        if (($invoice && !isset($invoice[$unit])) || !isset($statement['totals'][$unit]['closing'])) $valid = false;
        $free = $verified = 0;
        try {
            foreach ($batches as [$batch, $units, $hasPayments]) {
                $empty = false; // Even a refund-only batch rules out an empty history.
                foreach ($units as $booked) {
                    if ($booked !== $unit) $valid = false;
                }
                if (!$hasPayments) continue;
                $hasEvidence = true;
                $amount = $batch['available_cents'];
                if ($amount === null || $batch['unit'] !== $unit) $valid = false;
                $free = InvoiceCorrectionMoney::sum($free, $amount ?? 0);
                $verified = InvoiceCorrectionMoney::sum($verified, $batch['unit'] === $base ? ($amount ?? 0)
                    : InvoiceCorrectionMoney::nonNegative($batch['verified_receipts'][$base] ?? 0));
            }
            if (!$valid || (!$hasEvidence && !$empty)) {
                return $verified ? ['verified_receipts'=>[$base=>InvoiceCorrectionMoney::decimal($verified)]] : [];
            }
            $available = InvoiceCorrectionMoney::sum($free, $invoice ? InvoiceCorrectionMoney::nonNegative($invoice[$unit]) : 0);
            $gross = InvoiceCorrectionMoney::nonNegative($statement['totals'][$unit]['closing']);
            return ['unit'=>$unit, 'net_cents'=>$gross - $available, 'available_cents'=>$available]
                + ($empty ? ['verified_empty'=>true] : []);
        } catch (\DomainException) {
            return [];
        }
    }

    /** Only show a current net when it reconciles to the complete statement, across all pages. */
    public static function statementBalance(array $statement, ?array $account): array
    {
        if ($account === null) return ['notice'=>lang('Finance.statementDatedCredit')];
        $unavailable = ['notice'=>lang('Finance.reviewAccount'), 'verified_receipts'=>$account['verified_receipts'] ?? []];
        $unit = $account['unit'] ?? null;
        $net = $account['net_cents'] ?? null;
        $credit = $account['available_cents'] ?? null;
        if (!is_int($net) || !is_int($credit) || $credit < 0 || ProviderCurrencySummary::currency($unit) === 'UNKNOWN'
            || $statement['currencies'] !== [$unit]) return $unavailable;
        try {
            $gross = InvoiceCorrectionMoney::nonNegative($statement['totals'][$unit]['closing'] ?? null);
            if (InvoiceCorrectionMoney::sum($net, $credit) !== $gross) return $unavailable;
            return [
                'unit'=>$unit, 'label'=>PatientLedgerActions::balanceLabel($net),
                'net'=>InvoiceCorrectionMoney::decimal(abs($net)),
                'gross'=>InvoiceCorrectionMoney::decimal($gross),
                'credit'=>InvoiceCorrectionMoney::decimal($credit),
            ] + (!empty($account['verified_empty']) ? ['verified_empty'=>true] : []);
        } catch (\DomainException) {
            return $unavailable;
        }
    }

    /** Invoice positions already include applied money. Only free funds offset the remainder. */
    private static function patientBalance(array $positions, array $direct, array $credits, array $returned): array
    {
        $units = [];
        foreach ($returned as $event) {
            $units[ProviderCurrencySummary::currency($event['unit'])] = true;
        }
        if (!$positions && !$direct) return [];
        $outstanding = $available = 0;
        try {
            foreach ($positions as $position) {
                $units[$position['currency']] = true;
                $outstanding = InvoiceCorrectionMoney::sum($outstanding, InvoiceCorrectionMoney::nonNegative($position['remaining']));
                $available = InvoiceCorrectionMoney::sum($available, InvoiceCorrectionMoney::nonNegative($position['patient_credit'] ?? 0));
            }
            foreach ($direct as $id => $row) {
                $units[ProviderCurrencySummary::currency($row['booked_currency'] ?? null)] = true;
                $free = $credits[$id] ?? null;
                if (!is_int($free) || $free < 0 || $free > InvoiceCorrectionMoney::nonNegative($row['total_amount'] ?? null)) {
                    return [];
                }
                $available = InvoiceCorrectionMoney::sum($available, $free);
            }
        } catch (\DomainException) {
            return [];
        }
        if (count($units) !== 1 || isset($units['UNKNOWN'])) return [];
        return ['unit'=>array_key_first($units), 'net'=>$outstanding - $available, 'available'=>$available];
    }

    public static function method(?string $method): string
    {
        $key = strtolower(trim((string) $method));
        if ($key === '') return '—';
        $label = preg_match('/^[a-z_]+$/D', $key) ? lang('Finance.' . $key) : '';
        return $label !== '' && $label !== 'Finance.' . $key ? $label : lang('Finance.unknown');
    }

    public static function receipt(string $type, bool $expense): array
    {
        return match ($type) {
            'adjustment' => ['', 'noncashWriteOff'],
            'payment' => $expense ? ['-', 'expenseSettlement'] : ['+', 'payment'],
            'refund' => $expense ? ['+', 'vendorRefund'] : ['-', 'refund'],
            'void' => [$expense ? '+' : '-', 'void'],
            default => ['', 'unknown'],
        };
    }

    /** Settlement is distinct from dated cash. Never repair the source document here. */
    /** Document rows are already scoped and loaded for display. Keep write-offs out of cash. */
    private static function paymentTotals(array $payments, string $unit): ?array
    {
        $cash = $adjustments = 0;
        if (ProviderCurrencySummary::currency($unit) === 'UNKNOWN') return null;
        foreach ($payments as $payment) {
            if (($payment['booked_unit'] ?? null) !== $unit || !is_numeric($payment['amount'] ?? null)
                || $payment['amount'] < 0) return null;
            $cents = (int)round($payment['amount'] * 100);
            switch ($payment['type'] ?? null) {
                case 'adjustment': $adjustments += $cents; break;
                case 'payment': $cash += $cents; break;
                case 'refund':
                case 'void': $cash -= $cents; break;
                default: return null;
            }
        }
        return ['cash'=>max(0, $cash), 'settled'=>$cash + $adjustments];
    }

    public static function expense(array $row, array $payments, float $total, string $unit): array
    {
        if (($row['source_entity_type'] ?? '') === 'inventory_usage') {
            return [];
        }
        $gross = (int) round($total * 100);
        $unknown = ['paid'=>null, 'due'=>null, 'rows'=>['paidToDate'=>lang('Finance.unknown'), 'balanceDueLabel'=>lang('Finance.unknown')]];
        $paid = self::paymentTotals($payments, $unit)['settled'] ?? null;
        if ($payments && $paid === null) return $unknown;
        if (!$payments) {
            $paid = (int) round(($row['amount_paid'] ?? 0) * 100);
            $due = (int) round(($row['balance_due'] ?? 0) * 100);
            $unpaid = FinanceSettlementService::openWithoutReceipts($row);
            if (($gross > 0 && !$paid && !$unpaid) || ($paid + $due !== $gross && !(!$paid && !$due && $unpaid))) {
                return $unknown;
            }
        }
        if ($paid < 0 || $paid > $gross) {
            return $unknown;
        }
        $rows = [
            'paidToDate'=>ProviderCurrencySummary::native($paid / 100, $unit),
            'balanceDueLabel'=>ProviderCurrencySummary::native(($gross - $paid) / 100, $unit),
        ];
        if (!$payments && $paid > 0) {
            $rows['paidDate'] = !empty($row['paid_date']) ? formatDate($row['paid_date']) : lang('Finance.unknown');
        }
        return ['paid'=>$paid / 100, 'due'=>($gross - $paid) / 100, 'rows'=>$rows];
    }

    public static function settlement(array $finance, array $payments, string $unit): array
    {
        $recorded = (float) ($finance['amount_paid'] ?? 0);
        $position = $finance['correction_position'] ?? null;
        // A projected paid status can come entirely from credits.
        $legacy = !$payments && ($recorded > 0 || (!$position && ($finance['payment_status'] ?? '') === 'paid'));
        $totals = self::paymentTotals($payments, $unit);
        $adjustments = array_filter($payments, static fn($row)=>($row['type'] ?? '') === 'adjustment');
        $rows = ['netCashReceived' => $totals && !$legacy
            ? ProviderCurrencySummary::native($totals['cash'] / 100, $unit) : lang('Finance.unknown')];
        if ($adjustments) {
            $rows['noncashWriteOff'] = self::totals($adjustments, 'amount', 'booked_unit');
        }
        // The document cache is evidence only when there are no receipt rows to reconcile.
        $totalSettled = $position['ledger_settled'] ?? ($payments && $totals ? $totals['settled'] / 100 : $recorded);
        // A correction ledger may preserve the recorded total even when its unit cannot be recovered.
        $ledgerOnly = $position && isset($position['ledger_settled']) && ProviderCurrencySummary::currency($unit) === 'UNKNOWN';
        $rows['totalSettled'] = ($totals || $ledgerOnly) && $totalSettled !== null
            ? ProviderCurrencySummary::native($totalSettled, $unit) : lang('Finance.unknown');
        if ($position) {
            if (($position['increases'] ?? 0) > 0) $rows['invoiceIncreases'] = ProviderCurrencySummary::native($position['increases'], $unit);
            foreach ([
                'invoiceCredits' => 'credited_base',
                'correctedCharge' => 'corrected_charge',
                'creditAppliedHere' => 'incoming_base',
                'creditAppliedElsewhere' => 'outgoing_base',
                'settledAfterTransfers' => 'effective_settlement',
                'remainingPatientCredit' => 'patient_credit_base',
            ] as $label => $key) {
                $rows[$label] = ProviderCurrencySummary::native($position[$key], $unit);
            }
        }
        return $rows;
    }
}
