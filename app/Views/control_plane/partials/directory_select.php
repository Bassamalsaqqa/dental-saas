<?php
/** Native platform selector. The search enhancement filters only these supplied records. */
$selectedId = (int) ($selectedId ?? 0);
$placeholder = lang($pickerLabel);
?>
<select id="<?= esc($fieldId, 'attr') ?>" name="<?= esc($fieldName, 'attr') ?>" <?= !empty($required) ? 'required' : '' ?>
        <?= count($choices) > 8 ? 'data-studio-local-picker data-page-size="20"' : '' ?>
        data-placeholder="<?= esc($placeholder, 'attr') ?>" data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>"
        data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>">
    <option value=""><?= esc($emptyLabel ?? $placeholder) ?></option>
    <?php foreach ($choices as $choice): $key = (int) $choice['id']; ?>
        <option value="<?= $key ?>" <?= $selectedId === $key ? 'selected' : '' ?>><?= esc($choice['name']) ?> · &#x2066;#<?= $key ?>&#x2069;</option>
    <?php endforeach ?>
</select>
