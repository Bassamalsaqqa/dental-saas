<?php
if (PHP_SAPI !== 'cli') exit(2);
function site_url($path) { return base_url($path); }
function ui_initials() { return "QA"; }
$query = $argv[2] ?? '';
define('PATIENT_HISTORY_FIXTURE', true);
require __DIR__.'/../../standalone/PatientDocuments.php';
$permissionMode = 'none';
$controller = new DocumentController(new DocumentRows([]), new DocumentRows([]), false);
$history = new App\Services\PatientWorkspaceHistoryService();
parse_str($query, $controller->query);
$history::$events = [];
$count = ($controller->query['fixture'] ?? '') === 'short' ? 100 : 450;
for ($i=$count; $i>0; --$i) {
    $history::$events[] = ['id'=>$i, 'event_type'=>'examination', 'source_rank'=>0,
        'source_order'=>0, 'event_at'=>gmdate('Y-m-d H:i:s', 1700000000 + $i)];
}
$history::$calls = [];
$data = $controller->show(101);
$data["patient"] += ["medical_history"=>"","allergies"=>"","notes"=>""];
$data['workspace_history']['summary'] += ['counts'=>['examinations'=>$count], 'next_appointment'=>null,
    'active_treatments'=>0, 'clinical_billing'=>['open_count'=>0,'paid_count'=>0,'unpaid_count'=>0]];
$data['is_rtl'] = $locale === 'ar';
// Supply synthetic ledger rows at the view boundary only.
if (($argv[3] ?? '') === 'ledger') {
    $permissionMode = 'finance-view';
    $data['money_trail']['summary']['provider_currency_summary'] = App\Services\ProviderCurrencySummary::summarize([]);
    foreach (range(1, 101) as $id) {
        $data['finances'][] = ['id'=>$id, 'invoice_number'=>'DEMO-'.$id, 'transaction_type'=>'invoice',
            'transaction_date'=>'2023-11-14', 'description'=>'Sample '.$id, 'total_amount'=>$id, 'payment_status'=>'paid'];
    }
}
$reviewScripts = '';
$html = view('patient/show', $data);
?>
<!doctype html><html lang="<?= $locale ?>" dir="<?= $data['is_rtl'] ? 'rtl' : 'ltr' ?>">
<link rel="stylesheet" href="/assets/css/tailwind.css">
<body data-reads="<?= count($history::$calls) ?>"><?= $html, $reviewScripts ?></body></html>
