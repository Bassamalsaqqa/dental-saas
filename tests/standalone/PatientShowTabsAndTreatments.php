<?php
// Bilingual synthetic rendering checks for patient/show.php error placement across tabs and workspace_treatments.php labels.
if (PHP_SAPI !== 'cli') exit(2);

define('PATIENT_HISTORY_FIXTURE', true);
$localeArg = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
$argv[1] = $localeArg;
$argv[2] = 'directory';

function site_url($path) { return base_url($path); }
function ui_initials() { return 'NS'; }

require __DIR__ . '/PatientDocuments.php';
require_once APPPATH . 'Libraries/FormRetry.php';
require_once APPPATH . 'Libraries/TreatmentCatalog.php';
require_once APPPATH . 'Services/ClinicalChargeLineService.php';
require_once APPPATH . 'Services/InvoicePickerState.php';
require_once APPPATH . 'Services/ProviderAllocationInput.php';
require_once APPPATH . 'Libraries/PatientProfileReview.php';
require_once APPPATH . 'Services/PatientWhatsAppContact.php';
require_once APPPATH . 'Services/InvoiceCorrectionMoney.php';
require_once APPPATH . 'Services/StandaloneReceiptProjection.php';
require_once APPPATH . 'Services/PatientLedgerActions.php';

foreach (['PatientRecovery', 'PatientHistory'] as $group) {
    $translations[$group] = require APPPATH . "Language/$locale/$group.php";
}

$check = static function (bool $ok, string $why) use ($locale): void {
    if (!$ok) throw new RuntimeException("$locale: $why");
};

// 1. workspace_treatments.php renders authoritative Treatment.status_values for on_hold and cancelled.
$permissionMode = 'all';
$canViewFinance = false;
$patient = ['id' => 101, 'clinic_id' => 1, 'patient_id' => 'P-101', 'first_name' => 'Nadia', 'last_name' => 'Saleh', 'status' => 'active'];
$patientContextReturnTo = 'patient/101';
$treatmentBillingMeta = static fn(array $row): array => [
    'amount_text' => '', 'status_text' => '', 'charge_line_id' => 0, 'is_open' => false,
    'finance_id' => 0, 'invoice_number' => '', 'invoice_status_text' => '', 'paid_text' => '', 'balance_text' => '',
];
$treatmentsHtml = view('patient/partials/workspace_treatments', [
    'patient' => $patient,
    'canViewFinance' => false,
    'patientContextReturnTo' => $patientContextReturnTo,
    'treatmentBillingMeta' => $treatmentBillingMeta,
    'treatments' => [
        ['id' => 1, 'start_date' => '2026-12-10', 'treatment_type' => 'crown', 'treatment_name' => 'Crown', 'tooth_number' => '16', 'status' => 'on_hold'],
        ['id' => 2, 'start_date' => '2026-12-11', 'treatment_type' => 'filling', 'treatment_name' => 'Filling', 'tooth_number' => '24', 'status' => 'cancelled'],
    ],
]);
$doc = new DOMDocument();
$doc->loadHTML('<meta charset="utf-8">' . $treatmentsHtml, LIBXML_NONET | LIBXML_NOERROR);
$xp = new DOMXPath($doc);
$statuses = [];
foreach ($xp->query('//span[contains(@class,"patient-record-status")]') as $node) {
    $statuses[] = trim($node->textContent);
}
$expectedOnHold = lang('Treatment.status_values')['on_hold'];
$expectedCancelled = lang('Treatment.status_values')['cancelled'];
$check($statuses === [$expectedOnHold, $expectedCancelled], 'Unexpected treatment status labels: ' . json_encode($statuses));
$check($expectedOnHold !== lang('UI.patientStatusPending') && $expectedCancelled !== lang('UI.patientStatusInactive'), 'Expected distinct Treatment labels');

// 2. patient/show.php renders session('error') once outside #details-content when landing on another tab, preserving finance edits and focus.
$permissionMode = 'history-view';
$GLOBALS['syntheticSession'] = ['error' => lang('PatientRecovery.blocked')];
$history = new App\Services\PatientWorkspaceHistoryService();
$controller = new DocumentController(new DocumentRows([]), new DocumentRows([]), false);
$data = $controller->read(101);
$permissionMode = 'all';
$data['booking_context'] = ['providers' => [], 'rooms' => [], 'schema_ready' => true];
$data['treatingDoctors'] = [];
$data['patient'] += ['medical_history' => '', 'allergies' => '', 'notes' => '', 'status' => 'active'];
$data['workspace_history']['query']['tab'] = 'treatments';
$data['workspace_history']['summary'] = ['counts' => ['examinations' => 0, 'appointments' => 0, 'treatments' => 2], 'next_appointment' => null, 'clinical_billing' => ['open_count' => 0, 'open_display' => '—', 'paid_count' => 0, 'unpaid_count' => 0]];
$sampleTreatments = [
    ['id' => 1, 'start_date' => '2026-12-10', 'treatment_type' => 'crown', 'treatment_name' => 'Crown', 'tooth_number' => '16', 'status' => 'on_hold'],
    ['id' => 2, 'start_date' => '2026-12-11', 'treatment_type' => 'filling', 'treatment_name' => 'Filling', 'tooth_number' => '24', 'status' => 'cancelled'],
];
$data['workspace_history']['pages']['treatments'] = [
    'items' => [
        ['id' => 1, 'event_type' => 'treatment', 'source_rank' => 2, 'source_order' => 0, 'event_at' => '2026-12-10 10:00:00'],
        ['id' => 2, 'event_type' => 'treatment', 'source_rank' => 2, 'source_order' => 0, 'event_at' => '2026-12-11 10:00:00'],
    ],
    'next' => null,
];
$data['workspace_history']['rows']['treatments'] = ['treatments' => $sampleTreatments, 'examinations' => [], 'appointments' => []];
$data['treatments'] = $sampleTreatments;
$data['finances'] = [[
    'id' => 55, 'clinic_id' => 1, 'patient_id' => 101, 'transaction_type' => 'payment', 'payment_status' => 'paid',
    'total_amount' => '100.00', 'booked_currency' => 'ILS', 'transaction_date' => '2026-12-22',
    'standalone_receipt' => ['original_base' => '100.00', 'void_base' => '0.00'],
]];
$data['finance_settlements'] = [];
$data['patient_account'] = ['open' => 0, 'eligible' => [], 'invoices' => [], 'amounts' => []];
$data['money_trail'] = ['summary' => ['provider_currency_summary' => App\Services\ProviderCurrencySummary::summarize([])]];
$data['is_rtl'] = $locale === 'ar';

$showHtml = view('patient/show', $data);
$showDoc = new DOMDocument();
$showDoc->loadHTML('<meta charset="utf-8">' . $showHtml, LIBXML_NONET | LIBXML_NOERROR);
$showXp = new DOMXPath($showDoc);

$check((int) $showXp->evaluate('count(//p[@role="alert" and not(@hidden)])') === 1, 'Expected exactly one visible alert notice without duplicates');
$check((int) $showXp->evaluate('count(//p[@role="alert" and contains(., "' . lang('PatientRecovery.blocked') . '")])') === 1, 'Expected archive/restore error text once without duplicates');
$check($showXp->evaluate('boolean(//p[@role="alert" and not(@hidden) and not(ancestor::*[@id="details-content"]) and not(@autofocus)])'), 'Alert must be outside #details-content and must not steal focus');
$check($showXp->evaluate('boolean(//*[@id="details-content"]//details[@open])'), 'Recovery details should still expand on error');
$check($showXp->evaluate('boolean(//*[@id="treatments-content" and not(contains(@class,"hidden"))])'), 'Treatments tab should remain active');
$check(str_contains($showXp->evaluate('string(//*[@id="treatments-content"])'), $expectedCancelled), 'Treatments tab missing cancelled label');
$check(str_contains($showXp->evaluate('string(//*[@id="treatments-content"])'), $expectedOnHold), 'Treatments tab missing on-hold label');

echo "$locale patient/show tabs and workspace_treatments checks passed.\n";
