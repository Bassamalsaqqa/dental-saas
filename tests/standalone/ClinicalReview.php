<?php
// Reuse the synthetic session, model doubles and transaction boundary. No framework or database.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/TreatmentRecovery.php';
require_once APPPATH.'Services/InvoiceCorrectionMoney.php';
require APPPATH.'Controllers/Prescription.php';
require APPPATH.'Controllers/Examination.php';
require APPPATH.'Services/PrescriptionMedicines.php';
require APPPATH.'Services/ClinicalProcedureLifecycleService.php';
foreach (['ClinicalReview', 'Prescription'] as $group) {
    $translations[$group] = require APPPATH."Language/$locale/$group.php";
}
$count = 0;
function clinicalCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($GLOBALS['locale'].' '.$message);
    ++$GLOBALS['count'];
}
function clinicalHtml(string $html, array $checks): void
{
    $doc = new DOMDocument();
    if (!str_contains($html, '<!doctype html>')) $html = '<meta charset="utf-8">'.$html;
    $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
    $xpath = new DOMXPath($doc);
    foreach ($checks as $expression) {
        clinicalCheck($xpath->evaluate("boolean($expression)"), $expression);
    }
    clinicalCheck(!str_contains($html, 'ClinicalReview.'), 'Missing translation');
}
require_once APPPATH.'Services/NavigationService.php';
foreach (['prescription','treatment','examination'] as $kind) {
    $path = site_url("$kind/301");
    $return_to = 'appointments?date=2026-12-17&page=2';
    foreach ([0=>[1], 2=>[1,3]] as $number=>$targets) {
        $versions = compact('path','kind') + ['page'=>$number, 'entries'=>[], 'more'=>true];
        ob_start();
        require APPPATH.'Views/components/clinical_versions.php';
        $links = html_entity_decode(ob_get_clean());
        foreach ($targets as $target) {
            $url = "$path?versions=$target&return_to=".rawurlencode($return_to).'#versions';
            clinicalCheck(str_contains($links, 'href="'.$url.'"'), 'History keeps the calling list');
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            clinicalCheck((new \App\Services\NavigationService())->previousSafe($kind.'s', $query['return_to'])
                === base_url($return_to), 'Back after pagination');
        }
    }
}
unset($return_to, $versions);
$permissionMode = 'all';
$locked = false;
$session = new RecoverySession();
$doctors = [['user_id'=>7,'name'=>'Demo']];
$patients = [101=>['id'=>101, 'patient_id'=>'P-101', 'first_name'=>'Pat', 'last_name'=>'Example']];
class ReviewTreatment extends RecoveryController
{
    public string $status = 'active';
    public bool $ajax = false;
    public ?array $charged = null;
    public ?string $history = null;
    private bool $found = false;
    public function syncTreatmentChargeLine($clinic, $row, ...$args) {
        $this->charged = $row;
        $this->activityLogger = $this;
        return ['success'=>true];
    }
    public function linkChargeLine(...$args) {}
    public function logTreatmentActivity(...$args) { return true; }
    protected function redirectAfterClinicalSave(...$args) { return $this; }
    public function with(...$args) { return $this; }
    public function prefixTable($name) { return $name; }
    public function escapeIdentifiers($name) { return $name; }
    public function query($sql, $values) {
        clinicalCheck(str_contains($sql, 'FOR UPDATE') && $values === [1, 301], 'Locked history check');
        $this->found = $this->history && str_contains($sql, 'FROM '.$this->history.' ');
        return $this;
    }
    public function getRowArray() { return $this->found ? ['id'=>5] : null; }
    public function isAJAX() { return $this->ajax; }
    public function find($id) { return ['status'=>$this->status, 'treatment_name'=>'Example', 'tooth_number'=>'16'] + parent::find($id); }
}
$input = ['patient_id'=>'101', 'original_patient_id'=>'101', 'compare_conflict'=>'1',
    'treatment_type'=>'adult_prophylaxis', 'description'=>'Rejected <b>text</b>', 'tooth_number'=>'17',
    'charge_enabled'=>'1', 'charge_notes'=>'Private charge', 'usage_enabled'=>'1', 'usage_notes'=>'Private usage'];
foreach (['101','102'] as $selection) {
    $edit = new ReviewTreatment(['patient_id'=>$selection] + $input, true);
    $edit->review();
    $edit->changes = ['row'=>['treatment_notes'=>'Newer record']];
    $rejected = $edit->update(301);
    parse_str(parse_url($rejected->url, PHP_URL_QUERY), $edit->query);
    clinicalCheck(array_keys($edit->query) === ['retry'], 'Private data in URL');
    $html = $edit->edit(301);
    clinicalHtml($html, [
        '//section[@autofocus and @role="alert"]',
        '//form//textarea[@name="description" and .="Saved"]',
        'not(//form[@data-recovered] | //input[@name="usage_enabled" and @checked] | //input[@data-charge-toggle and @checked])',
        'not(//b[.="text"])',
    ]);
    clinicalCheck(str_contains($html, esc($input['description'])) === ($selection === '101'), 'Patient mismatch');
    clinicalCheck(!str_contains($html, 'Private charge') && !str_contains($html, 'Private usage'), 'Stale stock or charge');
    $denied(fn() => $edit->edit(301));
}
$completed = new ReviewTreatment($input, true);
$completed->status = 'completed';
$completed->review();
clinicalHtml($completed->edit(301), [
    '//input[@name="supplement_only" and @value="1"]',
    '//input[@type="hidden" and @name="patient_id" and @value="101"]',
    'not(//*[@name="description" or @name="treatment_type" or @name="tooth_number" or @name="treating_user_id"])',
    '//input[@data-charge-toggle]', '//input[@name="usage_enabled"]',
]);
$untracked = new class([], true) extends ReviewTreatment {
    public function reviewedUsage($clinic, $id, $lock) {
        return in_array('inventory_usage', $this->missing, true) ? null : parent::reviewedUsage($clinic, $id, $lock);
    }
    protected function clinicalCommandFailure($path, $status = 409, $key = 'recordNeedsReview') {
        return [$status, $key];
    }
};
$untracked->missing = ['inventory_usage'];
$untracked->ajax = true;
$untracked->post['record_revision'] = App\Services\ClinicalActionRevision::forRecord('treatment', $untracked->find(301), null, null);
clinicalCheck($untracked->delete(301) === [422, 'treatmentUsageUnknown'], 'Cannot delete without usage evidence');
$untracked->missing = [];
clinicalCheck($untracked->delete(301) === [409, 'recordNeedsReview'], 'Restored tracking invalidates stale review');
$untracked->missing = ['inventory_usage'];
$untracked->status = 'completed';
clinicalHtml($untracked->edit(301), [
    '//h1[.="'.lang('ClinicalReview.reviewCharge').'"]',
    '//button[@type="submit" and .="'.lang('ClinicalReview.saveCharge').'"]',
    'not(//input[@name="usage_enabled"])',
]);
$completed->ajax = true;
$corrections = 0;
foreach (['0','1'] as $supplement) {
    $completed->post['supplement_only'] = $supplement;
    clinicalCheck($completed->update(301) === 'treatment/301/edit' && !$corrections, 'Changed completed care');
}
$completed->post = ['record_revision'=>$completed->post['record_revision'], 'patient_id'=>'101', 'supplement_only'=>'1'];
clinicalCheck($completed->update(301) === $completed && $completed->charged === $completed->find(301)
    && !$corrections, 'Charge must use the original completed record');
$review = new ReflectionMethod(App\Controllers\Treatment::class, 'removable');
foreach (['file_attachments', 'clinical_charge_lines', null] as $history) {
    $completed->history = $history;
    clinicalCheck($review->invoke($completed, ['status'=>'active', 'id'=>301, 'clinic_id'=>1], null, [], true) === !$history,
        'Legacy charge protection');
}
foreach ([['status'=>'completed'], ['status'=>'cancelled'], ['examination_id'=>7], ['cost'=>'6.50'], ['materials_used'=>'Legacy']] as $change) {
    clinicalCheck(!$review->invoke($completed, $change + ['status'=>'active'], null, [], true), 'Historical removal');
}
clinicalCheck(!$review->invoke($completed, ['status'=>'active'], null, [['id'=>1]], true), 'Used materials');
clinicalCheck(!$review->invoke($completed, ['status'=>'active'], ['id'=>2], [], true), 'Procedure link');

$examController = (new ReflectionClass(App\Controllers\Examination::class))->newInstanceWithoutConstructor();
$rxController = (new ReflectionClass(App\Controllers\Prescription::class))->newInstanceWithoutConstructor();
foreach ([$examController, $rxController] as $record) {
    (new ReflectionProperty($record, 'db'))->setValue($record, $completed);
}
$probeExam = new ReflectionMethod($examController, 'assertNoLinkedEvidence');
$probeFiles = new ReflectionMethod($rxController, 'hasPrescriptionFiles');
$probeExam->invoke($examController, 1, 301);
foreach (['odontograms','patient_odontogram_snapshots','treatment_contracts','treatments','clinical_procedures',
    'clinical_charge_lines','finances','file_attachments'] as $history) {
    $completed->history = $history;
    clinicalCheck($probeFiles->invoke($rxController, 1, 301, true) === ($history === 'file_attachments'), 'Prescription file');
    try {
        $probeExam->invoke($examController, 1, 301);
        throw new RuntimeException('Missing examination protection for '.$history);
    } catch (App\Services\ClinicalRecordChanged) {
        clinicalCheck(true, 'Linked history protected');
    }
}
$mode = new ReflectionMethod(App\Controllers\Treatment::class, 'careMode');
$probe = new ReviewTreatment([]);
(new ReflectionProperty(App\Controllers\Treatment::class, 'db'))->setValue($probe, new CodeIgniter\Database\BaseConnection());
foreach (['proposed','accepted','in_progress','completed','referred','rejected','cancelled','unknown'] as $status) {
    $procedure = ['patient_id'=>101, 'treatment_id'=>301, 'status'=>$status];
    $expected = in_array($status, ['proposed','accepted','in_progress'], true) ? 'edit' : 'review';
    clinicalCheck($mode->invoke($probe, $probe->find(301), $procedure) === $expected, 'Procedure '.$status);
    clinicalCheck($mode->invoke($probe, $completed->find(301), $procedure) === ($status === 'completed' ? 'supplement' : 'review'),
        'Closed procedure '.$status);
}
$data = ['treatment'=>$completed->find(301) + ['patient_number'=>'P-101', 'first_name'=>'Pat'],
    'careMode'=>'supplement', 'charge_line'=>['id'=>2, 'status'=>'planned', 'currency'=>'ILS',
        'net_production_amount'=>'35.10', 'finance_id'=>null, 'provider_name_snapshot'=>'Charge provider']];
clinicalHtml(view('treatment/show', $data), ['not(//a[contains(@href,"finance/create")])',
    '//a[normalize-space(.)="'.lang('ClinicalReview.reviewCharge').'"]']);
clinicalHtml(view('treatment/show', ['canRecordMaterials'=>true] + $data),
    ['//a[normalize-space(.)="'.lang('ClinicalReview.supplement').'"]']);
$data['charge_line']['status'] = 'completed';
clinicalHtml(view('treatment/show', $data), [
    '//a[contains(@href,"patient_id=101") and contains(@href,"appointment_type=follow_up")]',
    'not(//*[@data-dialog="treatment-delete-dialog" or @data-dialog="treatment-complete-dialog"])',
    '//p[.="'.lang('ClinicalReview.ready').'"]',
    '//a[contains(@href,"finance/create")]',
]);
$data['charge_line']['finance_id'] = 91;
$data['charge_line']['status'] = 'invoiced';
$data['money_trail']['finance_rows'] = [
    ['id'=>81, 'transaction_type'=>'invoice', 'payment_status'=>'paid', 'patient_id'=>101],
    ['id'=>91, 'transaction_type'=>'invoice', 'payment_status'=>'partial', 'patient_id'=>101],
];
clinicalHtml(view('treatment/show', $data), [
    '//strong[.="'.lang('Finance.partial').'"]', 'not(//strong[.="'.lang('Finance.paid').'"])',
    'not(//a[contains(@href,"finance/create")])',
]);
$permissionMode = 'history-view';
clinicalHtml(view('treatment/show', $data), [
    'not(//a[contains(@href,"/edit") or contains(@href,"appointment/create") or contains(@href,"finance/")])',
    'not(//bdi[.="Charge provider"])',
]);

$signature = ['signed_by_name'=>'Signer', 'signed_by_user_id'=>2, 'signed_at'=>'2026-01-01', 'content_hash'=>'ORIGINAL'];
$entries = [];
foreach (['First', 'Last'] as $text) {
    $entries[] = ['added_by_user_id'=>7, 'added_by_name'=>'Reviewer', 'created_at'=>'2026-01-02',
        'reason'=>'Correction', 'body'=>$text, 'content_hash'=>'Hash'.$text];
}
$exam = ['id'=>12, 'patient_number'=>'P-101', 'first_name'=>'Pat', 'patient_id'=>101,
    'examination_id'=>'EX-12', 'examination_date'=>'2026-01-01', 'status'=>'completed', 'examination_type'=>'initial'];
$state = ['examination'=>$exam, 'clinical_note_state'=>['signed'=>true, 'signature'=>$signature, 'addenda'=>$entries]];
foreach (['history-view','clinical'] as $permissionMode) {
    clinicalHtml(view('examination/show', $state), [
        'not(//a[contains(@href,"/edit")] | //form[contains(@action,"/sign")])',
        '//article[@id="latest-addendum"]//p[.="Last"]', '//article//p[.="First"]',
        '//p[.="'.lang('ClinicalReview.wrongPatient').'"]',
        'count(//form[@id="note-addendum"])='.($permissionMode === 'clinical' ? 1 : 0),
    ]);
}
$reason = lang('Examination.addendumClarification').' <detail>';
clinicalHtml(view('examination/show', $state + ['addendumDraft'=>['reason'=>$reason,'body'=>'Original <body>']]), [
    '//input[@id="note_addendum_reason" and @required and @maxlength="255" and @data-reason-choices and @data-required-message and @value="'.$reason.'"]',
    '//textarea[@id="note_addendum_body" and @required and @minlength="3" and not(@data-reason-choices) and .="Original <body>"]',
]);
$fields = ['created_by','chief_complaint','history_of_present_illness','medical_history','dental_history',
    'health_update_medical_changes','health_update_medication_changes','health_update_allergies_reactions',
    'health_update_pregnancy','health_update_current_symptoms','health_update_details','clinical_findings',
    'diagnosis','prognosis','recommendations','examination_notes'];
$note = $exam + ['chief_complaint'=>'Signed narrative'] + array_fill_keys($fields, null);
clinicalHtml(view('examination/print', compact('signature','entries','note','locale') + [
    'patientName'=>'Pat', 'patientNumber'=>'P-101', 'contract'=>null, 'clinic'=>['name'=>'Demo'],
    'chart'=>[], 'treatments'=>[$data['treatment']], 'is_rtl'=>$locale === 'ar',
]), ['//html[@lang="'.$locale.'" and @dir="'.($locale === 'ar' ? 'rtl' : 'ltr').'"]', '//bdi[.="Signed narrative"]','//bdi[.="ORIGINAL"]','//bdi[.="HashFirst"]','//bdi[.="HashLast"]',
    '//bdi[.="16"]', '//h2[contains(.,"'.lang('ClinicalReview.latest').'")]']);
foreach (['examination'=>'diagnosis','prescription'=>'instructions'] as $kind=>$field) {
    $draft = [$field=>'Unsaved <note>', 'medicines'=>[['name'=>'Test medication', 'dosage'=>'Demo']]];
    clinicalHtml(view("$kind/edit", [$kind=>$exam, 'patients'=>[$patients[101]], 'record_revision'=>'new',
        'conflictDraft'=>$draft, 'reviewRequired'=>true, 'treatingDoctors'=>$doctors]), [
        '//dl[@class="clinical-summary"]//dd[@dir="auto"]/bdi[.="Unsaved <note>"]', 'not(//form[contains(.,"Unsaved")] | //note)',
        'not(//input[@value="Test medication"])', '//input[@name="compare_conflict"]',
        'count(//dd[.="Test medication"])='.($kind === 'prescription' ? 1 : 0),
    ]);
}
echo "$locale clinical review passed $count checks\n";
