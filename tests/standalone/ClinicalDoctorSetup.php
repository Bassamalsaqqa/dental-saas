<?php
// Render only the real clinical views with synthetic data. No framework, database or HTTP.
if (PHP_SAPI !== 'cli') exit(2);
$argv[2] = 'clinical-setup';
ob_start();
require __DIR__.'/../_support/fixtures/PatientWorkflowPresenter.php';
ob_end_clean();
require APPPATH.'Services/ClinicalChargeLineService.php';
require APPPATH.'Services/PrescriptionMedicines.php';
require APPPATH.'Libraries/TreatmentCatalog.php';
foreach (['DoctorScheduling', 'DoctorScheduleSettings', 'Prescription'] as $group) {
    $translations[$group] = require APPPATH."Language/$locale/$group.php";
}

$count = 0;
function renderClinical(string $view, array $data, array $checks): void {
    global $count, $permissionMode, $locale;
    $html = view($view, $data);
    $doc = new DOMDocument();
    $doc->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR | LIBXML_NONET);
    $xpath = new DOMXPath($doc);
    foreach ($checks as $check) {
        if (!$xpath->evaluate('boolean('.$check.')')) throw new RuntimeException("$locale $view $permissionMode failed $check");
        ++$count;
    }
}

$context = 'count(//form/input[@name="rendered_context" and @value="'.App\Libraries\StudioContext::marker().'"])=1';
$setup = '//a[@href="'.base_url('users/create?from=doctors').'" and @target="_blank" and contains(@rel,"noopener")]';
$manager = '//p[text()="'.lang('DoctorScheduling.askForDoctor').'"]';
$noForm = 'not(//form[contains(@action,"/store")] | //*[@name="treating_user_id"] | //*[@data-native-create-dialog])';
$noEntry = 'not(//textarea | //*[@name="examination_type"] | //*[@name="treatment_type"] | //*[@data-medicine-row])';
$roster = [['user_id'=>7,'name'=>'One'], ['user_id'=>8,'name'=>'Two']];
$requiredMarker = '//label[@for=//select[@name="treating_user_id"]/@id]/span[@aria-hidden="true" and .="*"]';
$linked = ['patients'=>[$patient], 'selected_patient'=>$patient, 'selected_appointment_id'=>42,
    'visit'=>['id'=>42, 'provider_user_id'=>8, 'schedule_revision'=>3], 'return_to'=>'appointment/42'];
foreach ([
    'examination' => ['examination_quick_create','chief_complaint'],
    'prescription' => ['studio_prescription_create','instructions'],
    'treatment' => ['treatment_quick_create','description'],
] as $kind => [$source, $field]) {
    $permissionMode = 'clinical-manager';
    $empty = ['treatingDoctors'=>[]];
    renderClinical("$kind/create", $empty + $linked, [
        $noForm, $noEntry, $setup, "not($manager)", 'not(//button[@type="submit"])',
        '//bdi[text()="Sara Ahmad"]', '//input[@name="appointment_id" and @value="42"]',
        '//input[@name="source_schedule_revision" and @value="3"]', '//input[@name="source_provider_user_id" and @value="8"]',
        '//input[@name="return_to" and @value="appointment/42"]',
    ]);
    renderClinical("$kind/index", $empty, [$setup, $noForm, $noEntry]);
    renderClinical("$kind/index", ['error'=>'Unavailable'], ["not($setup | $manager)", $noForm, '//a[contains(@href,"/'.$kind.'/create")]']);
    $permissionMode = 'none';
    renderClinical("$kind/index", $empty, ["not($setup | $manager)", $noForm]);
    $permissionMode = 'clinical';
    foreach (['create','index'] as $page) {
        renderClinical("$kind/$page", $empty, [$manager, "not($setup)", $noForm, $noEntry]);
    }

    $redirectDraft = ['patient_id'=>'101', $field=>'Draft <value>', 'treating_user_id'=>'7', 'source_modal'=>$source];
    $review = '//fieldset[@disabled]//textarea[@name="'.$field.'" and text()="Draft <value>"]';
    $syntheticSession = ['errors'=>[$field=>'Review <entry>']];
    renderClinical("$kind/index", $empty, [$review, $manager, $noForm,
        '//section[@role="alert"]//li[text()="Review <entry>"]',
        '//fieldset[@disabled]//select[@name="patient_id"]/option[@selected and @value="101"]']);
    $syntheticSession = ['error'=>'Doctor unavailable <again>'];
    if ($kind === 'prescription') {
        renderClinical('prescription/index', $empty, ['//*[@role="alert" and contains(.,"Doctor unavailable <again>")]']);
    }
    unset($syntheticSession);
    renderClinical("$kind/index", ['error'=>'Lookup failed'], [
        $review, $noForm, "not($setup | $manager)", '//*[@role="alert" and contains(.,"Lookup failed")]',
    ]);
    renderClinical("$kind/create", $empty + $linked, [$review, $manager, $noForm]);
    renderClinical("$kind/index", ['treatingDoctors'=>$roster, 'retryPatient'=>$patient], [
        $context,
        '//dialog[@data-open-on-load="true"]//select[@name="patient_id"]/option[@selected and @value="101"]',
        '//dialog[@data-open-on-load="true"]//select[@name="treating_user_id" and @required]/option[@selected and @value="7"]',
        '//form//textarea[text()="Draft <value>"]', "not($setup | $manager)",
    ]);
    $redirectDraft['source_schedule_revision'] = '2';
    renderClinical("$kind/create", ['treatingDoctors'=>$roster] + $linked, [
        $context,
        '//form//select[@name="treating_user_id" and @required]/option[@selected and @value="8"]',
        '//form//input[@name="source_schedule_revision" and @value="3"]',
    ]);
    unset($redirectDraft);
    renderClinical("$kind/create", ['treatingDoctors'=>[$roster[0]]], [
        $requiredMarker,
        '//form//select[@name="treating_user_id" and @required]/option[@selected and @value="7"]',
    ]);
    renderClinical("$kind/create", ['treatingDoctors'=>[$roster[0]]] + $linked, [
        '//form//select[@name="treating_user_id"]/option[@selected and @value="7"]',
        '//input[@name="source_provider_user_id" and @value="8"]',
    ]);
    $saved = ['id'=>21, 'treating_user_id'=>12, 'treating_name_snapshot'=>'Retired <doctor>', 'treatment_type'=>'filling'];
    renderClinical("$kind/edit", [$kind=>$saved] + $empty, [
        $context, $requiredMarker,
        '//input[@name="original_treating_user_id" and @value="12"]',
        '//option[@value="12" and @selected and normalize-space(.)="Retired <doctor>"]', "not($setup | $manager)",
    ]);
    renderClinical("$kind/edit", [$kind=>$saved, 'doctorLocked'=>true] + $empty, [
        '//p[contains(.,"Retired <doctor>")]', 'not(//*[@name="treating_user_id"])', '//form//button[@type="submit"]',
    ]);
    renderClinical("$kind/edit", [$kind=>['id'=>21, 'treatment_type'=>'filling']] + $empty, [
        "not($requiredMarker)",
        '//select[@name="treating_user_id" and not(@required)]', '//form//button[@type="submit"]',
    ]);
}

$hint = $locale === 'ar' ? 'الاسم أو الهاتف أو رقم الملف' : 'Name, phone or ID';
foreach (['examination', 'prescription'] as $kind) {
    renderClinical("$kind/create", ['treatingDoctors'=>$roster], [
        '//select[@data-studio-patient-picker and @data-placeholder="'.$hint.'"]',
    ]);
}
renderClinical('prescription/index', [], [
    '//button[@data-records-csv and normalize-space(.)="'.lang('Studio.exportCurrentRecords').' · CSV"]',
]);
foreach (['ready_to_sign', 'overdue_draft', 'signed', ''] as $filter) {
    $queueSelected = in_array($filter, ['ready_to_sign', 'overdue_draft'], true);
    renderClinical('examination/index', [
        'documentation_filter'=>$filter,
        'documentation_queue'=>['ready_to_sign_count'=>3, 'overdue_draft_count'=>1],
    ], [
        '//*[@id="clinical-records" and @tabindex="-1"]',
        '//a[@href="'.base_url('examinations?documentation=ready_to_sign#clinical-records').'"]/strong[.="3"]',
        '//a[@href="'.base_url('examinations?documentation=overdue_draft#clinical-records').'" and contains(@class,"registry-task--warning")]/strong[.="1"]',
        '//select[@id="clinical-filter"]/option[@value=""]',
        $filter === '' ? 'not(//select[@id="clinical-filter"]/option[@selected])'
            : '//select[@id="clinical-filter"]/option[@selected and @value="'.$filter.'"]',
        'count(//a[@data-documentation and @aria-current="true"])='.(int) $queueSelected,
        $queueSelected ? '//a[@data-documentation="'.$filter.'" and @aria-current="true"]' : 'not(//a[@data-documentation and @aria-current])',
    ]);
}
$review = '//a[@href="#clinical-review" and normalize-space(.)="'.($locale === 'ar' ? 'مراجعة الملاحظة' : 'Review note').'"]';
$sign = '//form[contains(@action,"/clinical-note/sign")]';
$note = ['examination'=>$examination, 'clinical_note_state'=>['signed'=>false], 'record_revision'=>'synthetic'];
renderClinical('examination/show', $note, [
    $review, 'count(//a[@href="#clinical-review"])=1', '//*[@id="clinical-review" and @tabindex="-1"]',
    '//header//span[.="'.lang('Examination.note_unsigned').'"]', $sign.'//input[@name="attest" and @required]',
]);
renderClinical('examination/show', ['examination'=>['status'=>'pending'] + $examination] + $note, ["not($review | $sign)"]);
renderClinical('examination/show', ['clinical_note_state'=>['signed'=>true, 'signature'=>['signed_by_name'=>'Signer']]] + $note, [
    "not($review | $sign)", '//bdi[.="Signer"]',
]);
$permissionMode = 'history-view';
renderClinical('examination/show', $note, ["not($review | $sign)"]);

$drawer = 'patient/partials/context_quick_drawers';
$permissionMode = 'clinical-manager';
renderClinical('treatment/create', $linked + $empty + ['treatmentDraft'=>['description'=>'Returned draft']], [
    $noForm, $setup, '//fieldset[@disabled]//textarea[text()="Returned draft"]',
]);
$redirectDraft = ['patient_id'=>'101', 'chief_complaint'=>'Exam draft'];
renderClinical('examination/create', $empty + ['freshCopy'=>true, 'copyToken'=>'test', 'copySource'=>43], [$noForm, $noEntry, $setup]);
renderClinical($drawer, ['patient'=>$patient] + $empty, [
    $noForm, '//fieldset[@disabled]//textarea[text()="Exam draft"]', 'not(//*[@data-contextual-exam])',
]);
$redirectDraft['patient_id'] = '102';
renderClinical($drawer, ['patient'=>$patient] + $empty, [$noEntry, $noForm]);
unset($redirectDraft);
renderClinical($drawer, ['patient'=>$patient] + $empty, ["count($setup)=2", $noForm, $noEntry, 'not(//button[@type="submit"])']);
foreach (['global_mode'=>true,'is_impersonating'=>true,'impersonated_clinic_id'=>1,'active_clinic_id'=>0] as $flag=>$value) {
    $syntheticSession = [$flag=>$value];
    renderClinical($drawer, ['patient'=>$patient] + $empty, ["count($manager)=2", "not($setup)", $noForm]);
}
unset($syntheticSession);
$permissionMode = 'treatment-only';
$drawerDraft = ['patient_treatment_draft'=>['description'=>'Drawer draft','treating_user_id'=>'8'], 'patient'=>$patient];
renderClinical($drawer, $drawerDraft + $empty, [
    $noForm, $manager, 'not(//*[@id="patientExamDrawer"] | //*[@data-contextual-treatment-form])',
    '//fieldset[@disabled]//textarea[text()="Drawer draft"]',
]);
renderClinical($drawer, $drawerDraft + ['treatingDoctors'=>$roster], [
    $context,
    '//form[@id="patientTreatmentDrawerForm"]//option[@selected and @value="8"]',
    '//button[@type="submit" and @form="patientTreatmentDrawerForm"]',
]);
$permissionMode = 'clinical';
foreach (['treatment/create', 'treatment/index'] as $entry) {
    renderClinical($entry, ['treatingDoctors'=>$roster], [
        'count(//input[@name="procedure_intent"])=2',
        '//input[@name="procedure_intent" and @value="planned" and @checked]',
        '//input[@name="procedure_intent" and @value="start_now" and not(@checked)]',
    ]);
}

$rx = ['id'=>77, 'patient_id'=>101, 'patient_number'=>'PT-101', 'prescription_id'=>'RX-77',
    'first_name'=>'Sara', 'last_name'=>'Ahmad', 'prescribed_date'=>'2026-01-05', 'status'=>'active',
    'medication_name'=>json_encode([
        2=>['name'=>'One', 'dosage'=>'', 'frequency'=>'First', 'duration'=>'0'],
        5=>['name'=>'Two', 'dosage'=>'Second', 'duration'=>'Last'],
    ])];
renderClinical('prescription/show', ['prescription'=>$rx], [
    '//header//bdi[.="PT-101"]', '//header//bdi[.="RX-77"]', 'not(//a[contains(@href,"/patient/")])',
    '//article[1][h3="One" and .//dd[.="—"] and .//dd[.="First"] and .//dd[.="0"]]',
    '//article[2][h3="Two" and .//dd[.="Second"] and .//dd[.="Last"]]',
    '//*[@id="rx-delete-details" and contains(.,"PT-101") and contains(.,"RX-77")]',
]);
require_once APPPATH.'Services/ClinicSchedulingSettings.php';
require_once APPPATH.'Libraries/TreatmentTimeline.php';
renderClinical('treatment/show', ['treatment'=>['id'=>9, 'patient_id'=>101, 'patient_number'=>'PT-101',
    'treatment_id'=>'T-9','treatment_type'=>'cleaning','treatment_name'=>'Custom treatment','status'=>'active',
    'start_date'=>'2026-01-01', 'first_name'=>'Sara', 'last_name'=>'Ahmad']], [
    '//header//bdi[.="PT-101"]', 'not(//a[contains(@href,"/patient/")])',
]);

$panel = ['prescriptions'=>[$rx], 'patient'=>$patient, 'patientContextReturnTo'=>'patient/101', 'isRtl'=>$locale === 'ar'];
renderClinical('patient/partials/workspace_prescriptions', $panel, [
    'count(//tbody/tr)=2',
    '//tbody/tr[1][normalize-space(td[2])="One" and td[3]="—" and td[4]="First" and td[5]="0"]',
    '//tbody/tr[2][normalize-space(td[2])="Two" and td[3]="Second" and td[4]="—" and td[5]="Last"]',
    'count(//tbody/tr[@data-href and .//a[contains(@href,"/prescription/77")]])=2',
]);
$permissionMode = 'history-view';
renderClinical('patient/partials/workspace_prescriptions', $panel, [
    'not(//a | //tr[@data-href])', 'count(//tbody/tr)=2',
]);
echo "$locale clinical doctor setup passed $count checks\n";
