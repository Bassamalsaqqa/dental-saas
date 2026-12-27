<?php
$historyUrl = static function (int $page) use ($versions, $return_to) {
    $path = $versions['path'].'?versions='.$page;
    return esc(($return_to ? workflow_context_url($path, $return_to) : $path).'#versions', 'attr');
};
$page = $versions['page'];
$title = lang($versions['kind'] === 'examination' ? 'ClinicalReview.drafts' : 'ClinicalReview.versions');
?>
<?php if (!$page): ?>
<a class="button secondary" href="<?= $historyUrl(1) ?>"><?= esc($title) ?></a>
<?php else: ?>
<section id="versions" class="record-panel" tabindex="-1">
    <h2><?= esc($title) ?></h2>
    <?php if (!$versions['entries']): ?><p><?= esc(lang('ClinicalReview.noVersions')) ?></p><?php endif ?>
    <?php foreach ($versions['entries'] as $i=>$entry): ?>
        <details class="clinical-history-entry"<?= $i ? '' : ' open' ?>>
            <summary><?= esc(lang('ClinicalReview.beforeEdit')) ?> <bdi><?= esc($entry['author']) ?></bdi> · <bdi dir="ltr"><?= esc($entry['at']) ?></bdi></summary>
            <dl>
                <?php foreach ($entry['fields'] as $field=>$value):
                    $flag = str_starts_with($field, 'health_update_') && $field !== 'health_update_details';
                    $label = match ($field) {
                        'examination_type'=>'Examination.detail_examination_type',
                        'treating_name_snapshot'=>'ClinicalReview.doctor',
                        'medication_name'=>'Prescription.medicines',
                        'materials_used'=>'ClinicalReview.materials',
                        'tooth_numbers'=>'Treatment.tooth_number',
                        default=>ucfirst($versions['kind']).'.'.($flag ? str_replace('health_update_', 'health_', $field) : $field),
                    };
                    if ($field === 'status') {
                        $value = match ($versions['kind']) {
                            'treatment'=>\App\Libraries\TreatmentTimeline::status($value),
                            'prescription'=>\App\Services\PrescriptionMedicines::status(['status'=>$value]),
                            default=>in_array($value, ['scheduled','pending','in_progress','completed','cancelled'], true)
                                ? lang('Examination.status_'.$value) : $value,
                        };
                    } elseif ($field === 'examination_type' && in_array($value, ['initial','periodic','emergency','follow_up'], true)) {
                        $value = lang('Examination.type_'.$value);
                    } elseif ($field === 'treatment_type') {
                        $value = \App\Libraries\TreatmentCatalog::displayName($value);
                    }
                    if ($flag && in_array((string)$value, ['0','1'], true)) $value = lang($value ? 'ClinicalReview.checked' : 'Examination.health_unchecked');
                ?>
                <div><dt><?= esc(lang($label)) ?></dt><dd><bdi><?= nl2br(esc($value)) ?></bdi></dd></div>
                <?php endforeach ?>
            </dl>
        </details>
    <?php endforeach ?>
    <?php if ($page > 1): ?><a class="button secondary" href="<?= $historyUrl($page-1) ?>"><?= esc(lang('ClinicalReview.newer')) ?></a><?php endif ?>
    <?php if ($versions['more']): ?><a class="button secondary" href="<?= $historyUrl($page+1) ?>"><?= esc(lang('ClinicalReview.older')) ?></a><?php endif ?>
</section>
<?php endif ?>
