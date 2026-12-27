<?php
// DB-free, complete patient ledger and independent statement totals.
use App\Services\{FinanceDocumentSummary, MoneyTrailService};
if (PHP_SAPI !== 'cli') exit(2);
function lang($key) { return $key; }
foreach (['FinanceDocumentSummary','InvoiceCorrectionMoney','ProviderCurrencySummary','PatientLedgerActions',
    'FinanceStatementReadService','FinanceWebMoney','MoneyTrailService'] as $class) {
    require __DIR__ . "/../../app/Services/$class.php";
}
function check(bool $ok): void { if (!$ok) throw new RuntimeException('Patient statement balance mismatch'); }
$invoice = ['id'=>4, 'transaction_type'=>'invoice','total_amount'=>'8600.00','booked_currency'=>'ILS'];
$receipt = ['id'=>1,'transaction_type'=>'payment','total_amount'=>'890.00','booked_currency'=>'ILS'];
$position = ['id'=>4,'currency'=>'ILS','remaining'=>'8600.00','history_unknown'=>0,'payment_count'=>0];
$statement = ['invoice_complete'=>true, 'currencies'=>['ILS'],'totals'=>['ILS'=>['closing'=>'8600.00']],'rows'=>[]];
$account = static fn($docs, $positions, $credits) => FinanceDocumentSummary::patientAccount(
    $docs, [], $positions, 'ILS', '2026-12-26', $credits
);
$summary = static fn($ledger, $scope = null) => FinanceDocumentSummary::statementBalance($scope ?? $statement, $ledger);
$advance = ['id'=>2,'total_amount'=>'800.00'] + $receipt;
$docs = [$invoice,$receipt,$advance];
foreach ([80000=>'6910.00',0=>'7710.00'] as $free=>$net) {
    $current = $account($docs, [4=>$position], [1=>89000,2=>$free]);
    $result = $summary($current);
    check($result['net'] === $net && $result['gross'] === '8600.00' && $result['label'] === 'Finance.patientOwes');
    check($result['credit'] === ($free ? '1690.00' : '890.00'));
}
$correction = ['id'=>5,'remaining'=>'0.00','patient_credit'=>'800.00'] + $position;
$combined = $account([$invoice,['id'=>5]+$invoice,$receipt], [4=>$position,5=>$correction], [1=>89000]);
check($summary($combined)['net'] === '6910.00');
foreach ([89000=>['Finance.patientHasCredit','890.00'],0=>['Finance.noNetBalance','0.00']] as $free=>[$label,$net]) {
    $credit = $summary($account([$receipt], [], [1=>$free]), ['totals'=>['ILS'=>['closing'=>0]]] + $statement);
    check($credit['label'] === $label && $credit['net'] === $net);
}
check($summary(null) === ['notice'=>'Finance.statementDatedCredit']);
foreach ([['currencies'=>['ILS','USD']], ['currencies'=>['UNKNOWN']], ['totals'=>['ILS'=>['closing'=>null]]],
    ['totals'=>['ILS'=>['closing'=>'8599.99']]]] as $invalid) {
    check(isset($summary($combined, $invalid + $statement)['notice']));
}
$partial = $summary($account($docs, [4=>$position], [1=>89000]) + ['verified_receipts'=>['ILS'=>'890.00']]);
check(isset($partial['notice']) && $partial['verified_receipts'] === ['ILS'=>'890.00'] && !isset($partial['net']) && !isset($partial['credit']));
[, $ids, $payments] = MoneyTrailService::patientLedgerRows(['finance_rows'=>[$invoice,['standalone_receipt'=>['void_base'=>0]]+$receipt],
    'payment_rows'=>[['finance_id'=>1,'type'=>'void'],['finance_id'=>1,'type'=>'refund'],['finance_id'=>4,'type'=>'payment'],['finance_id'=>9,'type'=>'payment']]]);
check($ids === [4=>true] && array_column($payments, 'type') === ['void','refund','payment']);
// Correction credit is carried once from all closing invoices, even on an empty detail page.
$positionTotals = ['invoice_credit'=>['ILS'=>'800.00']] + $statement;
$chunks = (static function () use ($account, $receipt) {
    for ($i = 1; $i <= 101; $i++) {
        yield [$account([$receipt], [], [1=>$i === 101 ? 89000 : 0]), ['ILS'], true];
    }
})();
$fold = static fn($scope, $batches) => FinanceDocumentSummary::statementAccount($scope, 'ILS', $batches);
// No detail rows alone cannot prove that the entire current account is empty.
$zero = ['opening'=>0.0, 'movement'=>0.0, 'closing'=>0.0];
$empty = ['empty_projection'=>true, 'invoice_credit'=>[], 'totals'=>['ILS'=>$zero]] + $statement;
check($summary($fold($empty, []), $empty) === ['unit'=>'ILS', 'label'=>'Finance.noNetBalance',
    'net'=>'0.00', 'gross'=>'0.00', 'credit'=>'0.00', 'verified_empty'=>true]);
check(isset($summary([], $empty)['notice']));
check($fold($empty, [[[], ['ILS'], false]]) === []);
foreach ([['empty_projection'=>false], ['invoice_complete'=>false], ['currencies'=>['UNKNOWN']],
    ['totals'=>[]], ['totals'=>['ILS'=>['opening'=>null] + $zero]],
    ['totals'=>['ILS'=>['closing'=>1.0] + $zero]]] as $invalid) {
    check($fold($invalid + $empty, []) === []);
}
$folded = $fold($positionTotals, $chunks);
check($folded === ['unit'=>'ILS','net_cents'=>691000,'available_cents'=>169000]);
$verified = [$account([$receipt], [], [1=>89000]), ['ILS'], true];
$unknown = [$account([$advance], [], []), ['ILS'], true];
foreach ([[$verified,$unknown],[$unknown,$verified],[$verified,[[],['USD'],false]]] as $groups) {
    check($fold($positionTotals, $groups) === ['verified_receipts'=>['ILS'=>'890.00']]);
}
check($fold(['invoice_credit'=>['ILS'=>null]] + $statement, [$verified]) === ['verified_receipts'=>['ILS'=>'890.00']]);
check($fold(['invoice_credit'=>[],'totals'=>['ILS'=>['closing'=>0]]] + $statement, [$verified])['net_cents'] === -89000);
check($fold($positionTotals, [])['net_cents'] === 780000);
// A second undated 8,600 invoice is absent from the dated projection. Never present 6,910 as complete.
$gap = ['invoice_complete'=>false, 'invoice_credit'=>['ILS'=>'0.00']] + $statement;
$recovered = [$account([$advance], [], [2=>80000]), ['ILS'], true];
$unknownNet = $summary($fold($gap, [$verified, $recovered]));
check(isset($unknownNet['notice']) && !isset($unknownNet['net']) && $unknownNet['verified_receipts'] === ['ILS'=>'1690.00']);
echo "Patient statement balances passed\n";
