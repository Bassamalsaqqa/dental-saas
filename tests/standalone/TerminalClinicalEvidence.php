<?php
use App\Services\ExaminationError;

if (PHP_SAPI !== 'cli') exit(2);
$argv[2] = 'terminal-evidence';
$argv[3] = 'all';
ob_start();
require __DIR__.'/../_support/fixtures/PatientWorkflowPresenter.php';
ob_end_clean();
foreach (['Libraries/TreatmentCatalog','Libraries/TreatmentTimeline','Services/ClinicalChargeLineService','Services/ClinicSchedulingSettings','Services/MoneyTrailService','Services/ExaminationError'] as $class) {
    require_once APPPATH.$class.'.php';
}
foreach (['ClinicalReview','DoctorScheduleSettings'] as $group) {
    $translations[$group] = require APPPATH."Language/$locale/$group.php";
}
$failures = [];
foreach ([false,true] as $marked) {
    $state = $marked ? 'marked' : 'ordinary';
    $entries = $marked ? [['reason'=>ExaminationError::REASON,'body'=>ExaminationError::BODY]] : [];
    $context = ['money_trail'=>$examination['money_trail'],'enteredInError'=>ExaminationError::marked($entries),'is_rtl'=>$locale === 'ar'];
    $exam = view('examination/show', $context + [
        'examination'=>['chief_complaint'=>'Historical finding'] + $examination,
        'clinical_note_state'=>['signed'=>true,'signature'=>['signed_by_name'=>'Original signer'],'addenda'=>$entries],
    ]);
    foreach (['Historical finding','Original signer'] as $original) {
        if (!str_contains($exam,$original)) $failures[] = "Lost $original";
    }
    if (str_contains($exam,'odontogram/101?examination_id=201') === $marked) $failures[] = "$state visit chart action";
    if (str_contains($exam,'data-clinical-print') === $marked) $failures[] = "$state exam print action";
    if (str_contains($exam,'examination/create') !== $marked) $failures[] = "$state fresh exam";
    foreach (['active'=>'edit','completed'=>'supplement'] as $status=>$careMode) {
        $html = view('treatment/show', $context + [
            'treatment'=>['status'=>$status,'treatment_notes'=>'Original notes'] + $treatment,
            'careMode'=>$careMode, 'usage_records'=>[],
        ]);
        if (str_contains($html,lang('ClinicalReview.wrongVisitTreatment')) !== $marked) $failures[] = "$status warning";
        if (!str_contains($html,'Original notes')) $failures[] = "$status lost history";
        foreach (['data-clinical-print','treatment/301/edit','treatment/301/complete'] as $action) {
            if (str_contains($html,$action) !== (!$marked && ($status === 'active' || !str_ends_with($action,'/complete')))) {
                $failures[] = "$state $status $action";
            }
        }
    }
}
if ($failures) throw new RuntimeException("$locale ".implode(', ', $failures));
echo "$locale terminal evidence and ordinary controls passed\n";
