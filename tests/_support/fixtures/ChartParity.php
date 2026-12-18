<?php
// Loaded only by the CLI presenter. Exercise the actual merge with in-memory reads.
use App\Services\ChartEvidence;

if (PHP_SAPI !== 'cli') exit(2);
require APPPATH . 'Services/ChartEvidence.php';
class OfflineChartParent {}
class_alias(OfflineChartParent::class, 'App\Models\TenantAwareModel');
require APPPATH . 'Models/OdontogramModel.php';
$model = new class extends App\Models\OdontogramModel {
    public array $baseline = [], $visit = [];
    public function where(...$args) { return $this; }
    public function getOdontogramByPatient($patientId) { return $this->baseline; }
    public function getOdontogramByExamination($examinationId) { return $this->visit; }
};
$surface = $argv[3];
$round = (int) $argv[4];
$conditions = ['cavity','filling','crown','root_canal','extracted','implant'];
foreach (range(32, 1) as $key) {
    // Two base-six digits uniquely identify each tooth across the two passes.
    $digit = $round ? intdiv($key - 1, 6) : ($key - 1) % 6;
    $row = ['tooth_number'=>$key, 'treatment_status'=>null, 'condition_description'=>"record-$key"];
    $model->baseline[] = $row + ['condition_type'=>$conditions[$digit]];
    if ($key % 2 === $round) {
        $model->visit[] = $row + ['condition_type'=>$key === 32 ? 'healthy' : $conditions[($digit + 2) % 6], 'examination_id'=>42];
    }
}
$frozen = json_encode($model->baseline, JSON_THROW_ON_ERROR);
$visit = $model->getEffectiveOdontogramForExamination(101, 42);
$rows = in_array($surface, ['visit','print','history'], true) ? $visit : $model->baseline;
$data = ['patient'=>$patient, 'locale'=>$locale, 'is_rtl'=>$locale === 'ar', 'odontogram'=>$rows,
    'condition_types'=>ChartEvidence::labels(), 'stats'=>$model->buildStatsFromRows($rows),
    'examination_id'=>$surface === 'full' ? null : 42];
if ($surface === 'print') {
    echo view('odontogram/print', $data + ['clinic'=>['name'=>'Demo'], 'examination'=>['examination_id'=>'V42'],
        'svg'=>ChartEvidence::preview($rows)]);
    return;
}
echo '<!doctype html><html lang="'.$locale.'" dir="'.($data['is_rtl'] ? 'rtl' : 'ltr').'">',
    '<meta name="csrf-name" content="synthetic"><meta name="csrf-header" content="X-CSRF-TOKEN">',
    '<meta name="csrf-token" content="synthetic"><body>';
if ($surface === 'mini') {
    echo '<div class="patient-odontogram-mini-svg">', ChartEvidence::template(), '</div>',
        '<input id="historySearch"><input id="startDate"><input id="endDate">',
        view('patient/partials/history_runtime', $data + ['timeline'=>[]]);
} elseif ($surface === 'history') {
    $snapshot = ['id'=>7, 'created_at'=>'2026-01-01', 'source_type'=>'manual', 'snapshot_json'=>$frozen];
    echo view('patient/odontogram_versions', $data + ['selected_snapshot'=>$snapshot, 'odontogram_snapshots'=>[$snapshot]]);
} else {
    echo view('odontogram/index', $data);
}
echo $GLOBALS['reviewScripts'] ?? '', '</body></html>';
