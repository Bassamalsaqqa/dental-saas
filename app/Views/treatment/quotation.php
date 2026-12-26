<?php
use App\Libraries\TreatmentCatalog;
use App\Services\ClinicalChargeLineService;
use App\Services\ProviderCurrencySummary;

$sections = [[trim($patient['first_name'] . ' ' . $patient['last_name']), [
    'Prescription.patient_id' => $patient['patient_id'],
    'Treatment.quotation' => lang($lines ? 'Treatment.quotationScope' : 'Treatment.noQuotation'),
]]];
$groups = [];
foreach ($lines as $line) {
    $groups[$line['currency']][] = $line;
    $sections[] = [TreatmentCatalog::recordName($line), [
        'Treatment.tooth_number' => $line['tooth_number'],
        'Treatment.charge_quantity' => $line['quantity'],
        'Treatment.total' => ProviderCurrencySummary::native($line['net_production_amount'], $line['currency']),
    ]];
}
foreach ($groups as $rows) {
    if ($quote = ClinicalChargeLineService::invoiceQuote($rows)) {
        $sections[] = [lang('Treatment.total'), [
            'Treatment.quotation' => ProviderCurrencySummary::native($quote['total'], $quote['currency']),
        ]];
    }
}
echo view('layouts/clinical_print', [
    'heading'=>lang('Treatment.quotation'), 'reference'=>date('Y-m-d'), 'printCopy'=>!empty($lines),
    'clinic'=>$clinic, 'sections'=>$sections,
]);
