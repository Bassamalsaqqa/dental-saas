<?php
if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
} elseif (!is_callable($v4Can ?? null)) {
    $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action);
}
$workflowArea=$workflowArea??'money';$currentPath=trim(service('request')->getUri()->getPath(),'/');
$workflowLinks=$workflowArea==='partners'?[['providers','Studio.partnerDirectory',$v4Can('inventory','view')||$v4Can('finance','view')],['finance/payouts','Studio.providerBalances',$v4Can('finance','view')],['finance/statements','Finance.accountStatements',$v4Can('finance','view')]]:($workflowArea==='insights'?[['reports','Studio.clinicalActivity',$v4Can('reports','view')],['finance/reports','Studio.financialAnalysis',$v4Can('finance','reports')&&($can_access_finance_reports??true)]]:[['finance','Studio.moneyLedger',$v4Can('finance','view')],['finance/statements','Finance.accountStatements',$v4Can('finance','view')],['finance/payables','Studio.supplierBills',$v4Can('finance','view')],['finance/transfers','Finance.treasuryTransfers',$v4Can('finance','view')],['finance/reports','Studio.financialAnalysis',$v4Can('finance','reports')&&($can_access_finance_reports??true)]]);
?>
<nav class="workflow-navigation" aria-label="<?= esc(lang('Studio.'.($workflowArea==='partners'?'partnerWorkspace':($workflowArea==='insights'?'insightsWorkspace':'moneyWorkspace'))),'attr') ?>"><?php foreach($workflowLinks as [$route,$label,$allowed]):if(!$allowed)continue; ?><a href="<?= base_url($route) ?>" <?= $currentPath===$route?'aria-current="page"':'' ?>><?= esc(lang($label)) ?></a><?php endforeach; ?></nav>
