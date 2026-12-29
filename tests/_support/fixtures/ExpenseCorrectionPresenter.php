<?php
// Synthetic presenter only. No write endpoint or session is opened.
if (PHP_SAPI !== 'cli') exit(2);
$receiptSession = ['active_clinic_id'=>1, 'user_id'=>18, 'active_clinic_membership_id'=>7];
$variant = $argv[2];
define('CORRECTION_FIXTURE', true);
require __DIR__ . '/FinanceReceiptPresenter.php';
require_once APPPATH . 'Services/ExpenseCorrection.php';
require_once APPPATH . 'Services/InvoiceCorrectionMoney.php';
require_once APPPATH . 'Libraries/StudioContext.php';
$labels['ExpenseCorrection'] = require APPPATH . "Language/$locale/ExpenseCorrection.php";
$finance = ['id'=>17];
$liquidity_account_options = ['safe_cash'=>lang('Finance.liquidityAccount.safe_cash'),
    'bank'=>lang('Finance.liquidityAccount.bank')];
$receipt = ['created_by'=>12, 'creator_first_name'=>'Demo', 'payment_date'=>'2026-12-17',
    'amount'=>'2100.00', 'payment_method'=>'bank_transfer', 'liquidity_account'=>'bank', 'booked_unit'=>'ILS'];
$payments = [31=>$receipt];
if ($variant === 'multiple') {
    $payments[32] = ['created_by'=>13, 'payment_date'=>'2026-12-18'] + $receipt;
}
$preview = in_array($variant,['replace','reverse'],true);
$expenseReview = [
    'notice'=>null, 'history'=>[], 'items'=>$payments, 'token'=>'synthetic-preview',
    'plan'=>$preview ? [
        'input'=>['receipt'=>31,'reason'=>'Review <reference>'], 'collector'=>12, 'before'=>$receipt,
        'after'=>$variant === 'reverse' ? null : ['payment_method'=>'cash','liquidity_account'=>'safe_cash'] + $receipt,
        'due'=>0, 'remaining'=>$variant === 'reverse' ? '2100.00' : '0.00',
        'unit'=>'ILS', 'revision'=>'synthetic-revision',
    ] : null,
];
require APPPATH . 'Views/finance/partials/expense_correction.php';
