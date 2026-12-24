<?php
use App\Libraries\PatientAttachmentCatalog;
$prefix = $inline_upload ? 'record-attachment' : 'patient-attachment';
$selectedCategory = $inline_upload ? ($upload_draft['category'] ?? '') : '';
$attachmentNotes = $inline_upload ? ($upload_draft['notes'] ?? '') : '';
?>
<input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
<div class="contextual-fields context-upload-fields">
    <div class="context-field context-file-field">
        <label for="<?= $prefix ?>-files"><?= esc(lang('UI.patientAttachmentFile')) ?></label>
        <input id="<?= $prefix ?>-files" type="file" name="attachment[]" required multiple
               accept=".pdf,.jpg,.jpeg,.png,.docx,.xlsx,.zip" aria-describedby="<?= $prefix ?>-size">
        <p id="<?= $prefix ?>-size">
            <?= esc($max_file_mb === null ? lang('UI.attachmentNoPlanLimit') : lang('UI.attachmentSizeHint', [(int) $max_file_mb])) ?>
            <bdi>PDF · JPG · PNG · DOCX · XLSX · ZIP</bdi>
        </p>
    </div>
    <div class="context-field">
        <label for="<?= $prefix ?>-category"><?= esc(lang('UI.patientAttachmentCategory')) ?></label>
        <select id="<?= $prefix ?>-category" name="category">
            <option value=""><?= esc(lang('UI.patientAttachmentChooseCategory')) ?></option>
            <?php foreach ($attachment_category_options ?? [] as $group => $options): ?>
                <optgroup label="<?= esc(PatientAttachmentCatalog::groupLabel($group), 'attr') ?>">
                    <?php foreach ($options as $category): ?>
                        <option value="<?= esc($category, 'attr') ?>" <?= $selectedCategory === $category ? 'selected' : '' ?>>
                            <?= esc(PatientAttachmentCatalog::label($category)) ?>
                        </option>
                    <?php endforeach ?>
                </optgroup>
            <?php endforeach ?>
        </select>
    </div>
    <div class="context-field">
        <label for="<?= $prefix ?>-notes"><?= esc(lang('UI.patientAttachmentNotes')) ?></label>
        <textarea id="<?= $prefix ?>-notes" name="notes" rows="2" dir="auto"
                  placeholder="<?= esc(lang('UI.patientAttachmentNotesPlaceholder'), 'attr') ?>"><?= esc(is_string($attachmentNotes) ? $attachmentNotes : '') ?></textarea>
    </div>
</div>
