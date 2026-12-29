<?php
// Render the real finance record with synthetic rows, without CI bootstrap or storage.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 3) . '/app/');
require APPPATH . 'Helpers/settings_helper.php';
$locale = ($argv[1] ?? '') === 'ar' ? 'ar' : 'en';
$expense = in_array($argv[2] ?? '', ['expense','expense-review','expense-linked-blank','expense-linked-edit','expense-blank'], true);
$canEdit = ($argv[2] ?? '') !== 'viewer';
foreach (['Finance', 'Studio', 'UI', 'ReceiptHandoff', 'ReceiptLink', 'PatientHistory', 'InvoiceCorrections'] as $group) {
    $labels[$group] = require APPPATH . "Language/$locale/$group.php";
}
foreach (['ExpenseCorrection', 'ExpenseHistoryGuard', 'FinanceDocumentSummary', 'FinanceTreasuryService', 'ProviderCurrencySummary', 'FinanceSettlementRequestService', 'FinanceWebMoney'] as $class) {
    require APPPATH . "Services/$class.php";
}
function helper($name) {}
function esc($text, $context = null) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function lang($key, $params = []) {
    [$group, $name] = explode('.', $key, 2);
    $message = $GLOBALS['labels'][$group][$name] ?? $key;
    foreach ($params as $field => $value) $message = str_replace('{' . $field . '}', $value, $message);
    return $message;
}
function view($name, $data = []) {
    if ($name === 'layouts/clinical_print') return json_encode($data, JSON_UNESCAPED_UNICODE);
    if (in_array($name, ['finance/partials/replacement_terms','finance/partials/destination_patient'], true)) {
        extract($data);
        ob_start();
        include APPPATH.'Views/'.$name.'.php';
        return ob_get_clean();
    }
    if ($name !== 'finance/partials/credit_offer') return '';
    $offer = $data['offer'];
    ob_start();
    include APPPATH.'Views/finance/partials/credit_offer.php';
    return ob_get_clean();
}
function config($name) { return (object) ['enabled' => false]; }
function asset_version($path) { return 'fixture'; }
function csrf_field() { return '<input type="hidden" name="csrf" value="synthetic">'; }
function formatDate($date) { return $date; }
function ui_initials($first, $last, $fallback) { return $fallback; }
function workflow_back($path) { return base_url($path); }
function workflow_cancel($path) { return base_url($path); }
function session($key) { return $GLOBALS['receiptSession'][$key] ?? null; }
function workflow_context_url($path) { return base_url($path); }
function site_url($path) { return base_url($path); }
function base_url($path) { return '/' . $path; }
function has_permission($module, $action) { return $action === 'view' || $GLOBALS['canEdit']; }
function settings() {
    return new class {
        public function get($key, $default = null) { return $default; }
    };
}
function service($name) {
    return new class {
        public function getLocale() { return $GLOBALS['locale']; }
        public function getGet($key) { return null; }
    };
}

class ReceiptView
{
    public function extend($layout) {}
    public function section($name) {}
    public function endSection() {}

    public function render(bool $expense): void
    {
        $mode = $GLOBALS['argv'][2] ?? '';
        if (in_array($mode, ['credit-error','credit-review'], true)) {
            foreach (['InvoiceCorrectionMoney', 'FinanceSettlementConflict', 'ReceiptAllocation'] as $class) require APPPATH."Services/$class.php";
            $patient = ['id'=>42,'patient_id'=>'P42','first_name'=>'Sara','last_name'=>'Test'];
            $clinic = ['name'=>'Orchard Clinic'];
            $renderedClinicId = 42;
            $page = $pages = 1;
            $key = $return = 'synthetic';
            $unit = 'ILS';
            $invoices = [1=>['number'=>'INV','date'=>'2026-12-26','due'=>'700.00']];
            $sources = [9=>['number'=>'OLD','date'=>'2026-12-20','free'=>39000], 2=>['number'=>'NEW','date'=>'2026-12-22','free'=>50000]];
            $message = $mode === 'credit-error' ? 'amountExceedsFree' : null;
            $draft = ['invoice'=>'1','amounts'=>[9=>$message ? '99999' : '390', 2=>'300'], 'reason'=>'Credit', 'note'=>''];
            $review = $message ? null : ['total'=>69000, 'change'=>['after'=>'10.00'],
                'sources'=>[2=>['available_after'=>'200.00'],9=>['available_after'=>'0.00']]];
            require APPPATH.'Views/patient/credit.php';
            return;
        }
        if (in_array($mode, ['account','covered','settled'], true)) {
            require APPPATH . 'Services/PatientLedgerActions.php';
            require APPPATH . 'Services/InvoiceCorrectionMoney.php';
            require APPPATH . 'Services/FinanceStatementReadService.php';
            $patientContextReturnTo = 'patient/42';
            $isRtl = $GLOBALS['locale'] === 'ar';
            $finances = $financialLedgerRows = $credits = [];
            foreach ([4=>390, 3=>500, 2=>800, 1=>8600] as $id=>$value) {
                $payment = $id !== 1;
                $type = $payment ? 'payment' : 'invoice';
                $date = '2026-12-26';
                if ($payment) $credits[$id] = $value * 100;
                $finances[] = ['id'=>$id,'transaction_type'=>$type,'total_amount'=>$value,'booked_currency'=>'ILS'];
                $financialLedgerRows[] = [
                    'row_kind'=>'finance', 'row_id'=>'finance-'.$id, 'finance_id'=>$id, 'timestamp'=>0,
                    'document_date'=>$date, 'document_date_iso'=>$date, 'record_label'=>lang('Finance.'.$type),
                    'record_note'=>'', 'reference'=>'SYN-'.$id, 'clinical_sources'=>[], 'provider_payouts'=>[],
                    'amount'=>$value, 'booked_unit'=>'ILS', 'method_label'=>$payment ? lang('Finance.cash') : '—',
                    'status_label'=>lang($payment ? 'Finance.paid' : 'Finance.pending'),
                    'can_correct'=>$payment, 'can_void'=>$payment, 'can_pay'=>!$payment,
                ];
            }
            $position = ['id'=>1,'currency'=>'ILS','payment_count'=>0,'history_unknown'=>0,'remaining'=>'8600.00'];
            $patient_account = \App\Services\FinanceDocumentSummary::patientAccount($finances, [], [1=>$position], 'ILS', $date, $credits);
            $eligibleInvoices = $patient_account['eligible'];
            if ($mode === 'settled') {
                $credit_message = 'creditSaved';
                $patient_account['net_cents'] = $patient_account['available_cents'] = 0;
                $financialLedgerRows[3]['can_pay'] = false;
            }
            if ($mode === 'covered') {
                $ledgerActions = new \App\Services\PatientLedgerActions(true, true, false, false);
                $patient_account['net_cents'] = 0;
                $patient_account['available_cents'] = 860000;
                $patient_account['credit_offer'] = ['patient'=>42, 'targets'=>[1], 'unit'=>'ILS', 'available'=>'8600.00', 'canApply'=>true];
                $singleInvoice = $coveredCredit = true;
                $openInvoiceId = 1;
            }
            require APPPATH . 'Views/patient/partials/workspace_finances.php';
            return;
        }
        if (in_array($mode, ['ledger-unknown', 'ledger-removed', 'ledger', 'ledger-source', 'ledger-25', 'ledger-search', 'ledger-refunds', 'ledger-amount'], true)) {
            $patientContextReturnTo = 'patient/42';
            $isRtl = $GLOBALS['locale'] === 'ar';
            $patient = ['id'=>42];
            if ($mode === 'ledger-amount') {
                $ledger_sort = 4;
                $ledger_dir = 'asc';
            }
            $workspace_history['query']['q'] = $mode === 'ledger-search' ? '#31' : '';
            foreach (range(31, in_array($mode, ['ledger-search','ledger-amount'], true) ? 131 : ($mode === 'ledger-25' ? 55 : 32)) as $id) {
                $financialLedgerRows[] = [
                    'row_kind'=>'settlement', 'row_id'=>'settlement-' . $id,
                    'parent_type'=>$mode === 'ledger-refunds' ? 'payment' : 'invoice',
                    'payment_id'=>$id, 'finance_id'=>17, 'timestamp'=>0,
                    'document_date'=>'2026-02-15', 'document_date_iso'=>'2026-02-15',
                    'record_label'=>lang($mode === 'ledger-refunds' ? 'Finance.refund' : 'Finance.payment'), 'record_note'=>'', 'reference'=>'SYN-17',
                    'clinical_sources'=>$mode === 'ledger-source' ? [['label'=>'Source']] : [],
                    'provider_payouts'=>[], 'amount'=>$mode === 'ledger-amount' ? 132 - $id : 10, 'booked_unit'=>'ILS',
                    'method_label'=>lang('Finance.cash'), 'status_label'=>lang('Finance.payment'),
                    'can_correct_settlement'=>$mode !== 'ledger-refunds', 'can_void_settlement'=>$id === 31,
                ];
            }
            if ($mode === 'ledger-unknown') {
                $financialLedgerRows[0]['parent_type'] = 'payment';
                $financialLedgerRows[0]['booked_unit'] = null;
                $financialLedgerRows[0]['can_correct_settlement'] = false;
            }
            if ($mode === 'ledger-removed') {
                $removedReceipts = [$financialLedgerRows[0]];
                $financialLedgerRows = [];
            }
            require APPPATH . 'Views/patient/partials/workspace_finances.php';
            return;
        }
        if (in_array($mode, ['receive-credit','receive-restricted','visit-credit'], true)) {
            $creditOffer = ['patient'=>42, 'targets'=>[17, 29], 'canApply'=>$mode !== 'receive-restricted',
                'unit'=>'ILS', 'available'=>null];
            if ($mode === 'visit-credit') {
                echo view('finance/partials/credit_offer', ['offer'=>$creditOffer]);
                return;
            }
            $mode = 'receive';
        }
        if (in_array($mode, ['receive', 'patient', 'provider', 'print'], true)) {
            $kind = $mode === 'provider' ? 'provider' : 'patient';
            $account = ['name'=>'Synthetic', 'code'=>'F-42'];
            $filters = ['account'=>'42'];
            $page = 1;
            $url = static fn() => '/finance/statements';
            $start = $end = $statement_currency = '';
            $statement_return = 'finance/statements';
            $interactive = $mode !== 'print';
            $current_settlements = [17=>'174.50 ILS'];
            $rows = [['id'=>17, 'finance_id'=>17, 'document_date'=>'2026-12-10', 'reference'=>'SYN-17',
                'currency'=>'ILS', 'opening'=>0, 'movement'=>250, 'closing'=>250]];
            $statement = ['rows'=>$rows, 'rows_count'=>count($rows), 'events_count'=>0, 'totals'=>[], 'undated_expense_cash'=>false];
            if ($mode === 'receive') {
                $statement = ['open_invoices' => ['count'=>1, 'total'=>'174.50', 'currency'=>'ILS',
                    'uncertain'=>false, 'incompatible'=>false, 'page'=>1, 'pages'=>1,
                    'rows'=>[['id'=>17, 'number'=>'SYN-17', 'date'=>'2026-12-10', 'due'=>'174.50']]]];
                $current_settlements = [];
            }
            $events = [];
            require APPPATH . 'Views/finance/partials/' . ($mode === 'receive' ? 'receive_payment' : 'statement_results') . '.php';
            return;
        }
        $patient = $examination = null;
        if ($mode === 'receipt-draft') {
            $receiptDraft = ['base'=>'ILS', 'back'=>'/finance/create?retry=synthetic',
                'draft'=>['payment_method'=>'card', 'currency'=>'USD', 'amount_original'=>'25.35',
                    'exchange_rate'=>'3.77', 'paid_date'=>'2026-12-11', 'notes'=>'<safe> & نور']];
        }
        $sourceReviewRequired = $mode === 'expense-review';
        $base_currency = $booked_unit = 'ILS';
        $currency_options = ['ILS', 'USD', 'EUR'];
        $supports_payment_exchange_fields = $expense_payable = true;
        $refundable_cash = $net_cash = 15;
        $paid_total = 20;
        $can_reverse = $canEditTeamFinance = $GLOBALS['canEdit'];
        $voidable = [31=>true];
        $reversible = [31 => true];
        if ($mode === 'invoice') {
            $patient = ['first_name'=>'Noor','last_name'=>'Test','patient_id'=>'P42'];
            $currentInvoice = ['due'=>80.00,'eligible'=>true];
        }
        if (in_array($mode, ['selected', 'selected-review', 'selected-blocked'], true)) {
            $selected_receipt_id = 31;
            $reversible = [31 => ['amount' => '8.00'], 32 => ['amount' => '5.00']];
            if ($mode === 'selected-review') $settlementReview['refund'] = ['receipt'=>34, 'token'=>'synthetic'];
            if ($mode === 'selected-blocked') $settlementReview['refund'] = ['message'=>'reviewBeforeNext'];
        }
        if (($GLOBALS['argv'][2] ?? '') === 'unverified') {
            $currentInvoice = ['due'=>null, 'eligible'=>false];
            $booked_unit = 'UNKNOWN';
        }
        $provider_payouts = $expense ? [] : [[
            'id' => 9, 'finance_id' => 17, 'currency' => 'ILS', 'gross_amount' => 100,
            'clinic_id'=>2, 'provider_type'=>'guest', 'provider_name_snapshot'=>'نور Example', 'status'=>'unpaid',
            'provider_share_amount' => 10, 'provider_paid_amount' => 0, 'provider_balance_due' => 10,
        ]];
        if ($mode === 'corrected-share') {
            $provider_payouts[0] = ['gross_amount'=>1000, 'earning_basis'=>'collected', 'provider_share_amount'=>240,
                'provider_paid_amount'=>300, 'provider_balance_due'=>0, 'clinic_share_amount'=>560] + $provider_payouts[0];
        }
        $provider_payout_summary = \App\Services\ProviderCurrencySummary::summarize($provider_payouts, invoiceDetail:true);
        $finance = [
            'id' => 17, 'transaction_id' => 'SYN-17', 'transaction_date' => '2026-02-14',
            'transaction_type' => $expense ? 'expense' : 'invoice', 'currency' => 'ILS',
            'amount' => 100, 'discount_amount' => 0, 'tax_amount' => 0, 'amount_paid' => 20,
            'payment_method' => 'cash', 'payment_status' => 'partial',
        ];
        if (in_array($mode, ['expense-linked-blank','expense-linked-edit'], true)) $finance['examination_id'] = 11;
        if (in_array($mode, ['expense-linked-blank','expense-linked-edit','expense-blank'], true)) $finance['payment_method'] = null;
        if (in_array($mode, ['review-source', 'ordinary-source'], true)) {
            $finance['service_type'] = 'PrivateProcedure';
            $sourceReviewRequired = $mode === 'review-source';
        }
        foreach (\App\Services\FinanceTreasuryService::ACCOUNTS as $account) {
            $liquidity_account_options[$account] = lang('Finance.liquidityAccount.' . $account);
        }
        // The first row deliberately differs from today's card default. Never infer historical custody.
        $payments = [
            ['id' => 31, 'type' => 'payment', 'payment_method' => 'card', 'liquidity_account' => 'safe_cash', 'amount' => 10],
            ['id' => 32, 'type' => 'payment', 'payment_method' => 'check', 'liquidity_account' => null, 'amount' => 5],
            ['id' => 33, 'type' => 'adjustment', 'payment_method' => 'cash', 'liquidity_account' => null, 'amount' => 5],
        ];
        if (in_array($mode, ['copy31','copy32'], true)) {
            $clinic = [];
            $patient = ['first_name'=>'Sara','last_name'=>'Test','patient_id'=>'P42'];
            $receipt = $payments[0] + ['booked_unit'=>'ILS','payment_date'=>'2026-02-15'];
            $receipt['id'] = (int)substr($mode, 4);
            require APPPATH.'Views/finance/receipt.php';
            return;
        }
        if ($mode === 'selected-review') {
            $payments[] = ['id'=>34, 'type'=>'refund', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'amount'=>2];
        }
        foreach ($payments as $index => $payment) {
            $payments[$index] += ['booked_unit' => 'ILS', 'payment_date' => '2026-02-15'];
        }
        if ($mode === 'correctable') {
            $patient = ['id'=>42,'first_name'=>'نور','last_name'=>'Test & Co','patient_id'=>'F-42'];
            $selected_receipt_id = 31;
            $clinic_today = '2026-02-15';
            $can_backdate_correction = false;
            $payments[0]['liquidity_account'] = 'bank';
            $payments[0]['amount'] = '10.00';
            $correctable = [31=>$payments[0]];
            $reversible = [31=>['amount'=>'10.00']];
        }
        if (in_array($mode, ['converted', 'same-unit', 'legacy', 'unknown-unit', 'expense', 'replay'], true)) {
            $patient = ['id'=>42, 'first_name'=>'نور', 'last_name'=>'Test & Co', 'patient_id'=>'F-42'];
            $finance['counterparty_name'] = 'Supplier';
            $settlementNotice = ['key'=>$mode === 'replay' ? 'replayNotice' : 'paymentRecordedNotice', 'receipt'=>31];
            $settlementReview = ['payment'=>['receipt'=>31, 'token'=>'synthetic']];
            if ($mode === 'converted') {
                $payments[0] += ['amount_original'=>'2.75', 'currency'=>'USD'];
                $receipt_balances = [31=>'90.00'];
            } elseif ($mode === 'same-unit' || $mode === 'replay') {
                $payments[0] += ['amount_original'=>'10.00', 'currency'=>'ILS'];
            } elseif ($mode === 'unknown-unit') {
                $payments[0]['amount_original'] = '2.75';
                $payments[0]['booked_unit'] = null;
            }
        }
        if (in_array($mode, ['selected-fx', 'selected-unknown', 'selected-same'], true)) {
            $selected_receipt_id = 31;
            $payments[0]['amount'] = '36.00';
            $payments[0]['amount_original'] = $mode === 'selected-same' ? '36.00' : '10.00';
            $payments[0]['currency'] = $mode === 'selected-same' ? 'ILS' : 'USD';
            $payments[0]['exchange_rate'] = $mode === 'selected-same' ? '1.00' : '3.60';
            $reversible = [31 => ['amount'=>'30.00']];
            if ($mode === 'selected-unknown') {
                $needsEvidence = true;
                $payments[0]['booked_unit'] = null;
                $reversible = [];
            }
        }
        if (in_array($mode, ['edit-invoice', 'edit-payment'], true)) {
            require APPPATH . 'Services/ReceiptAllocation.php';
            $studioEditing = true;
            $directDraft = [];
            $finance['transaction_type'] = $mode === 'edit-invoice' ? 'invoice' : 'payment';
            $finance['total_amount'] = $finance['amount'];
            include APPPATH . 'Views/finance/partials/studio_transaction_form.php';
            return;
        }
        if (in_array($mode, ['charge-full', 'charge-mixed', 'charge-preview'], true)) {
            $sourceReviewRequired = true;
            $billed_clinical_charge_lines = [['id'=>73, 'entered_in_error'=>1, 'invoice_price'=>15, 'currency'=>'ILS']];
            if ($mode !== 'charge-full') $billed_clinical_charge_lines[] = ['id'=>74, 'procedure_name'=>'Unaffected service', 'invoice_price'=>85, 'currency'=>'ILS'];
            if ($mode === 'charge-preview') $chargeReview['targets'] = [73=>'73:15.00'];
        }
        if ($mode === 'charge-mixed') $chargeReview['history'] = true;
        if ($mode === 'unknown-refund') {
            require APPPATH . 'Services/StandaloneReceiptProjection.php';
            $finance['transaction_type'] = 'payment';
            $payments = [['id'=>31,'type'=>'refund','booked_unit'=>null,'amount'=>40,'amount_original'=>10,'currency'=>'USD','exchange_rate'=>4]];
        }
        if (in_array($mode, ['currency-missing', 'currency-fx'], true)) {
            $booked_unit = lang('Finance.providerCurrencyUnknown');
            $finance['currency'] = 'USD';
            $finance['amount_original'] = $mode === 'currency-fx' ? 25 : 0;
            $finance['exchange_rate'] = $mode === 'currency-fx' ? 4 : 1;
        }
        if ($mode === 'expense-linked-edit') {
            include APPPATH . 'Views/finance/expense_edit.php';
            return;
        }
        include APPPATH . 'Views/finance/show.php';
        if ($mode === 'selected') {
            $studioIcon = static fn(string $name): string => '';
            include APPPATH . 'Views/components/studio_action_dialog.php';
        }
    }
}
if (defined('CORRECTION_FIXTURE')) return;
(new ReceiptView())->render($expense);
