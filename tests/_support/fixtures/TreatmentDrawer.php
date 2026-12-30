<?php
if (PHP_SAPI !== 'cli') exit(2);
require APPPATH.'Services/ClinicalChargeLineService.php';
require APPPATH.'Services/ClinicSchedulingSettings.php';
require APPPATH.'Services/TreatmentStock.php';
if ($moneyVariant !== 'blank') {
    $redirectDraft = [
        'source_modal' => $moneyVariant === 'other' ? 'other' : 'patient_treatment_drawer',
        'patient_id' => $moneyVariant === 'wrong' ? '102' : '101',
        'treating_user_id'=>'8', 'description'=>'Test <draft>', 'treatment_type'=>'filling',
        'usage_date'=>'2026-12-01', 'usage_notes'=>'Test & notes',
        'charge_enabled'=>'1', 'charge_provider_type'=>'guest', 'charge_provider_name_snapshot'=>'Guest',
        'usage_items'=>[['item_id'=>'5','quantity'=>'3'],['item_id'=>'99','quantity'=>'4']],
    ];
    if ($moneyVariant !== 'off') $redirectDraft['usage_enabled'] = '1';
}
$draft = has_permission('treatments','create') ? \App\Services\TreatmentStock::drawerDraft(101) : [];
$model = new class {
    public function select($columns) {
        if ($columns !== 'id, item_name, quantity, unit, unit_price, status, expiry_date') throw new RuntimeException('Unexpected stock fields');
        return $this;
    }
    public function where($key,$value) { $this->filters[$key]=$value; return $this; }
    private array $filters = [];
    public function whereIn($key,$ids) {
        if ($key !== 'id' || $ids !== [5,99]) throw new RuntimeException('Unexpected selection');
        return $this;
    }
    public function findAll($limit) {
        if ($limit !== 2 || $this->filters !== ['clinic_id'=>1,'status'=>'active']) throw new RuntimeException('Scope');
        return [['id'=>5,'item_name'=>'Box','quantity'=>10,'unit'=>'pcs','unit_price'=>'2.50']];
    }
};
echo view('patient/partials/context_quick_drawers', [
    'patient'=>$patient, 'is_rtl'=>$locale==='ar', 'patient_treatment_draft'=>$draft,
    'treatingDoctors'=>$moneyVariant === 'missing' ? [] : [['user_id'=>7,'name'=>'A'],['user_id'=>8,'name'=>'B']],
    'patient_command_treatment_types'=>['filling'=>'Filling'],
    'patient_command_inventory_items'=>\App\Services\TreatmentStock::selected(1,$draft['usage_items'] ?? [],$model,true),
]);
echo view('patient/partials/workspace_treatments', ['canViewFinance'=>false,'treatments'=>[]]);
?>
<link rel="stylesheet" href="/assets/css/studio-controls.css">
<link rel="stylesheet" href="/assets/css/studio-context-forms.css">
<script src="/assets/js/search-recovery.js"></script>
<script data-manual-init src="/assets/js/studio-patient-picker.js"></script>
<script src="/assets/js/studio-treatment-form.js"></script>
<script src="/assets/js/contextual-workspace.js"></script>
