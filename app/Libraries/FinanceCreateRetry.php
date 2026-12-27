<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\ClinicSchedulingSettings;
use App\Services\ClinicalChargeLineService;
use App\Services\ProviderAllocationInput;

/** Editable drafts are display-only. An uncertain checkout keeps its original claim separately. */
final class FinanceCreateRetry
{
    private const DOCUMENT = [
        'amount_original', 'currency', 'exchange_rate', 'discount_amount', 'tax_percentage',
        'payment_method', 'liquidity_account', 'transaction_date', 'paid_date', 'due_date',
        'description', 'service_details', 'notes',
    ];

    public static function expense(object $request, ?array $receipt): array
    {
        $draft = FormRetry::fields($request, [
            ...self::DOCUMENT, 'purchase_item', 'purchase_quantity', 'purchase_revision', 'expense_category', 'supplier_id', 'counterparty_name', 'payment_status', 'amount_paid',
        ]);
        $key = $request->getPost('employee_request_key');
        $employee = $request->getPost('employee_id');
        $dialog = !$receipt && !$employee && $request->getPost('source_modal') === 'studio_finance_expense';
        $path = $dialog ? 'finance' : 'finance/expenses/create';
        if ($dialog) {
            $draft['source_modal'] = 'studio_finance_expense';
            if ($request->getPost('quick_expense') === '1') {
                $draft['quick_expense'] = '1';
            }
        } elseif (!$receipt && is_string($key) && preg_match('/^[0-9a-f]{32}$/D', $key)) {
            $draft['employee_request_key'] = $key;
            if (($draft['expense_category'] ?? '') === 'salaries' && ClinicSchedulingSettings::positiveInt($employee, PHP_INT_MAX)) {
                $draft['employee_id'] = (string) $employee;
            }
        }
        if (!$receipt && !$employee && \App\Services\FinanceSettlementRequestService::validCreationKey($request->getPost('request_key'))) {
            $draft['request_key'] = $request->getPost('request_key');
        }
        return compact('path', 'draft') + ['receipt' => $receipt ? (string) $receipt['id'] : null];
    }

    /** Only a scoped digest and deadline survive expiry. Never keep the claim past its TTL. */
    public static function trackCredit(object $session, string $token, ?int $until): void
    {
        $deadlines = $session->get('credit_retry_deadlines') ?? [];
        $key = hash('sha256', StudioContext::marker($session) . $token);
        if ($until === null) unset($deadlines[$key]);
        else $deadlines[$key] = $until;
        $session->set('credit_retry_deadlines', array_slice($deadlines, -16, null, true));
    }

    public static function expiredCredit(object $session, mixed $token): bool
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) return false;
        $key = hash('sha256', StudioContext::marker($session) . $token);
        return ($session->get('credit_retry_deadlines')[$key] ?? PHP_INT_MAX) <= time();
    }

    /** Null means deliberately absent. A failed upload must never match an absent scan. */
    public static function scanDigest(?object $scan): string|false|null
    {
        if (!$scan || $scan->getError() === UPLOAD_ERR_NO_FILE) return null;
        return $scan->isValid() ? hash_file('sha256', $scan->getTempName()) : false;
    }

    /** Keep the canonical checkout separate from the editable draft. Only the scoped token goes to the browser. */
    public static function creditRequest(array $payload, string $key): array
    {
        return ['path'=>'finance/create', 'creditRequest'=>['checkout_request_key'=>$key] + $payload];
    }

    public static function income(object $request, int $clinic, int $actor): array
    {
        $post = $request->getPost();
        $draft = FormRetry::fields($request, [...self::DOCUMENT, 'service_type', 'transaction_type']);
        $patient = ClinicSchedulingSettings::positiveInt($post['patient_id'] ?? null, PHP_INT_MAX);
        $draft['patient_id'] = (string) $patient;
        $exam = ClinicSchedulingSettings::positiveInt($post['examination_id'] ?? null, PHP_INT_MAX);
        if ($patient && $exam) {
            $draft['examination_id'] = (string) $exam;
        }
        $type = $draft['transaction_type'] ?? '';
        if ($type === 'invoice' && ($post['discount_mode'] ?? null) === 'percent') {
            $draft['discount_mode'] = 'percent';
        }
        $source = $post['source_modal'] ?? '';
        $reselect = in_array($source, ['finance_create_reselect', 'studio_finance_transaction_reselect', 'patientChargeDrawer_reselect'], true);
        $path = $request->getGet('origin') === 'income' ? 'finance/income/create' : 'finance/create';
        $form = 'finance_create';
        if (in_array($source, ['studio_finance_transaction', 'studio_finance_transaction_reselect', 'finance_income_quick_create'], true)) {
            $form = 'studio_finance_transaction';
            $path = 'finance';
        } elseif ($patient && (($type === 'payment' && $source === 'patientPaymentDrawer')
            || ($type === 'invoice' && in_array($source, ['patientChargeDrawer', 'patientChargeDrawer_reselect'], true)))) {
            $form = $type === 'payment' ? 'patientPaymentDrawer' : 'patientChargeDrawer';
            $path = 'patient/' . $patient . '/finance';
        }
        if ($type === 'payment' && in_array($post['after_payment'] ?? null, ['credit', 'distribute'], true)) {
            $draft['after_payment'] = $post['after_payment'];
            $rows = $post['distribution']['rows'] ?? null;
            if ($draft['after_payment'] === 'distribute' && is_array($rows)
                && count($rows) <= \App\Services\FinanceStatementReadService::PAGE_SIZE) {
                foreach ($rows as $id=>$row) {
                    if (is_int($id) && $id > 0 && is_string($row['amount'] ?? null) && strlen($row['amount']) <= 32
                        && is_string($row['due'] ?? null) && strlen($row['due']) <= 16) {
                        $draft['distribution'][$id] = ['amount'=>$row['amount'], 'due'=>$row['due']];
                    }
                }
            }
        }
        $drawer = str_starts_with($path, 'patient/');
        if (!$drawer) {
            // The full page and overview have no direct account selector.
            unset($draft['liquidity_account']);
        }
        $draft['source_modal'] = $form . ($reselect ? '_reselect' : '');
        if ($type === 'invoice' && ClinicalChargeLineService::selectionIds($post['clinical_charge_line_ids'] ?? null)) {
            $draft['clinical_charge_line_ids'] = $post['clinical_charge_line_ids'];
            foreach ($draft['clinical_charge_line_ids'] as $id) {
                $price = $post['line_prices'][$id] ?? null;
                if (is_array($price) && is_string($price['amount'] ?? null) && is_string($price['original'] ?? null)
                    && strlen($price['amount']) <= 18 && strlen($price['original']) <= 18) {
                    $draft['line_prices'][$id] = array_intersect_key($price, ['amount'=>1,'original'=>1]);
                }
            }
        }
        $key = $post['checkout_request_key'] ?? null;
        if (isset($post['request_key']) && \App\Services\FinanceSettlementRequestService::validCreationKey($post['request_key'])) {
            $draft['request_key'] = $post['request_key'];
        }
        if (!$drawer && is_string($key) && preg_match('/^[A-Za-z0-9_-]{24,128}$/D', $key)) {
            $draft['checkout_request_key'] = $key;
            $draft += FormRetry::fields($request, ['initial_payment_amount', 'initial_receipt']);
            $rows = $post['initial_credit']['rows'] ?? null;
            if ($type === 'invoice' && is_array($rows) && count($rows) <= \App\Services\ReceiptAllocation::MAX_LEG_COUNT) {
                foreach ($rows as $id=>$row) {
                    if (is_int($id) && $id > 0 && is_array($row) && count($row) === 2
                        && is_string($row['amount'] ?? null) && preg_match('/^(?:[0-9]{1,10}(?:\.[0-9]{1,2})?|\.[0-9]{1,2})?$/D', $row['amount'])
                        && is_string($row['revision'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $row['revision'])) {
                        $draft['credit_amounts'][$id] = ['revision'=>$row['revision'], 'amount'=>$row['amount']];
                    } else {
                        unset($draft['credit_amounts']);
                        break;
                    }
                }
            }
        }

        // A half-mounted provider editor must recover the original rows, never the partial POST.
        $pending = array_key_exists('provider_recovery_pending', $post);
        $providers = $pending ? ProviderAllocationInput::pendingDraft($post, $clinic, $actor)
            : ProviderAllocationInput::createDraft($post, $clinic, $actor);
        if ($providers && $source === $draft['source_modal']) {
            $draft += $providers['fields'];
        } else {
            $providers = [];
        }
        return compact('path', 'draft', 'providers');
    }
}
