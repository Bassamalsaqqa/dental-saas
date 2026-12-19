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

$setup = '//a[@href="'.base_url('users/create?from=doctors').'" and @target="_blank" and contains(@rel,"noopener")]';
$manager = '//p[text()="'.lang('DoctorScheduling.askForDoctor').'"]';
$noForm = 'not(//form[contains(@action,"/store")] | //*[@name="treating_user_id"] | //*[@data-native-create-dialog])';
$noEntry = 'not(//textarea | //*[@name="examination_type"] | //*[@name="treatment_type"] | //*[@data-medicine-row])';
$roster = [['user_id'=>7,'name'=>'One'], ['user_id'=>8,'name'=>'Two']];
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
        '//dialog[@data-open-on-load="true"]//select[@name="patient_id"]/option[@selected and @value="101"]',
        '//dialog[@data-open-on-load="true"]//select[@name="treating_user_id" and @required]/option[@selected and @value="7"]',
        '//form//textarea[text()="Draft <value>"]', "not($setup | $manager)",
    ]);
    $redirectDraft['source_schedule_revision'] = '2';
    renderClinical("$kind/create", ['treatingDoctors'=>$roster] + $linked, [
        '//form//select[@name="treating_user_id" and @required]/option[@selected and @value="8"]',
        '//form//input[@name="source_schedule_revision" and @value="3"]',
    ]);
    unset($redirectDraft);
    renderClinical("$kind/create", ['treatingDoctors'=>[$roster[0]]], [
        '//form//select[@name="treating_user_id" and @required]/option[@selected and @value="7"]',
    ]);
    renderClinical("$kind/create", ['treatingDoctors'=>[$roster[0]]] + $linked, [
        '//form//select[@name="treating_user_id"]/option[@selected and @value="7"]',
        '//input[@name="source_provider_user_id" and @value="8"]',
    ]);
    $saved = ['id'=>21, 'treating_user_id'=>12, 'treating_name_snapshot'=>'Retired <doctor>', 'treatment_type'=>'filling'];
    renderClinical("$kind/edit", [$kind=>$saved] + $empty, [
        '//input[@name="original_treating_user_id" and @value="12"]',
        '//option[@value="12" and @selected and normalize-space(.)="Retired <doctor>"]', "not($setup | $manager)",
    ]);
    renderClinical("$kind/edit", [$kind=>$saved, 'doctorLocked'=>true] + $empty, [
        '//p[contains(.,"Retired <doctor>")]', 'not(//*[@name="treating_user_id"])', '//form//button[@type="submit"]',
    ]);
    renderClinical("$kind/edit", [$kind=>['id'=>21, 'treatment_type'=>'filling']] + $empty, [
        '//select[@name="treating_user_id" and not(@required)]', '//form//button[@type="submit"]',
    ]);
}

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
    '//form[@id="patientTreatmentDrawerForm"]//option[@selected and @value="8"]',
    '//button[@type="submit" and @form="patientTreatmentDrawerForm"]',
]);
echo "$locale clinical doctor setup passed $count checks\n";
