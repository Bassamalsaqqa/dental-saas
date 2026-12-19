<?php
// Keep the controller's TreatmentCatalog choices, including any edit-only historical choice.
$procedureLabels = lang('Treatment.procedures');
$arabicLabels = lang('Treatment.procedures', [], 'ar');
$procedureGroups = lang('Treatment.procedure_groups');
$englishGroups = lang('Treatment.procedure_groups', [], 'en');
$arabicGroups = lang('Treatment.procedure_groups', [], 'ar');
?>
<label for="treatment_type"><?= esc($tr('treatment_type_required')) ?></label>
<select name="treatment_type" id="treatment_type" required data-studio-local-picker
        <?php if (!empty($inputClass)): ?>class="<?= esc($inputClass, 'attr') ?>"<?php endif ?>
        data-placeholder="<?= esc($tr('select_treatment_type'), 'attr') ?>"
        data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>"
        data-search-empty="<?= esc(lang('Studio.emptyList'), 'attr') ?>">
    <option value=""><?= esc($tr('select_treatment_type')) ?></option>
    <?php foreach ($treatment_types ?? [] as $key => $label):
        $aliases = [$label, $arabicLabels[$key] ?? ''];
        $groupLabel = null;
        // Only match words within a catalog key. A standalone legacy key stays separate.
        foreach ($procedureGroups as $slug => $title) {
            if ($key !== $slug && str_contains('_' . $key . '_', '_' . $slug . '_')) {
                $groupLabel = $title;
                $aliases[] = str_replace('_', ' ', $slug);
                $aliases[] = $englishGroups[$slug];
                $aliases[] = $arabicGroups[$slug];
                break;
            }
        }
    ?>
        <option value="<?= esc($key, 'attr') ?>" data-alias="<?= esc(trim(implode(' ', $aliases)), 'attr') ?>"
                <?php if ($groupLabel !== null): ?>data-procedure-group="<?= esc($groupLabel, 'attr') ?>"<?php endif ?>
                <?= $selectedType === $key ? 'selected' : '' ?>><?= esc($procedureLabels[$key] ?? $label) ?></option>
    <?php endforeach ?>
</select>
