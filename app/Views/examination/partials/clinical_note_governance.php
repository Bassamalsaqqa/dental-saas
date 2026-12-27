<?php
$tr = static fn(string $key) => lang('Examination.' . $key);
$signed = !empty($clinical_note_signed);
$signature = is_array($clinical_note_signature ?? null) ? $clinical_note_signature : null;
$addenda = is_array($clinical_note_addenda ?? null) ? $clinical_note_addenda : [];
$canEdit = has_permission('examinations', 'edit');
$notePath = 'examination/' . (int) $examination['id'] . '/clinical-note/';
$focus = $draft['focus'] ?? null;
?>
<section class="record-panel clinical-note-governance" id="clinical-review" tabindex="-1">
    <header class="clinical-panel-heading">
        <h2><?= esc($tr('clinical_note_governance')) ?></h2>
        <span class="clinical-record-status <?= $signed ? '' : 'clinical-record-status--warning' ?>">
            <?= esc($tr($signed ? 'note_signed_locked' : 'note_unsigned')) ?>
        </span>
    </header>
    <?php if ($signed && !$signature): ?>
        <p class="form-notice form-notice--error" role="alert"><?= esc($tr('evidence_unavailable')) ?></p>
    <?php elseif ($signed): ?>
        <p class="clinical-note-message"><?= esc($tr('signed_note_help')) ?></p>
        <?php if (!empty($errorReview) && $canEdit): ?>
            <details>
                <summary class="clinical-note-message clinical-note-message--warning"><?= esc(lang('ClinicalReview.wrongFile')) ?></summary>
                <form class="clinical-note-form" method="post" action="<?= base_url($notePath . 'entered-in-error') ?>" data-prevent-repeat>
                    <?= csrf_field() ?>
                    <input type="hidden" name="error_revision" value="<?= esc($errorReview['revision'], 'attr') ?>">
                    <strong><bdi><?= esc(trim($examination['first_name'].' '.$examination['last_name'])) ?></bdi>
                        <bdi dir="ltr"><?= esc($examination['patient_number']) ?></bdi></strong>
                    <p><?= esc(lang('ClinicalReview.errorEffects')) ?></p>
                    <?php if (has_permission('finance', 'view')): ?>
                        <a href="#billing-review"><?= esc(lang('ClinicalReview.linkedBilling', [$errorReview['charges'], $errorReview['documents']])) ?></a>
                    <?php endif ?>
                    <label class="clinical-attestation">
                        <input type="checkbox" name="confirm_error" value="1" required>
                        <span><?= esc(lang('ClinicalReview.confirmError')) ?></span>
                    </label>
                    <button class="button secondary" type="submit"><?= esc(lang('ClinicalReview.markError')) ?></button>
                </form>
            </details>
        <?php elseif (empty($enteredInError)): ?>
            <p class="clinical-note-message clinical-note-message--warning"><?= esc(lang('ClinicalReview.wrongPatient')) ?></p>
        <?php endif ?>
        <?php if (!$canEdit): ?><p><?= esc(lang('ClinicalReview.askClinician')) ?></p><?php endif ?>
        <dl class="settings-summary">
            <div><dt><?= esc($tr('signed_by')) ?></dt><dd><bdi><?= esc($signature['signed_by_name'] ?? '') ?></bdi></dd></div>
            <div><dt><?= esc($tr('signed_at')) ?></dt><dd><bdi><?= esc(formatDateTime($signature['signed_at'] ?? '')) ?></bdi></dd></div>
        </dl>
        <?php if ($addenda): ?>
            <h3><?= esc($tr('note_addenda')) ?></h3>
            <?php foreach ($addenda as $index => $addendum): ?>
                <article class="clinical-addendum"<?= $index === array_key_last($addenda) ? ' id="latest-addendum" tabindex="-1"' : '' ?>>
                    <?php if ($index === array_key_last($addenda)): ?><h4><?= esc(lang('ClinicalReview.latest')) ?></h4><?php endif ?>
                    <header>
                        <?php $marker = $addendum['reason'] === \App\Services\ExaminationError::REASON ?>
                        <strong dir="auto"><?= esc($marker ? lang('ClinicalReview.wrongFile') : $addendum['reason']) ?></strong>
                        <small><bdi><?= esc($addendum['added_by_name'] ?? '') ?></bdi> · <bdi><?= esc(formatDateTime($addendum['created_at'] ?? '')) ?></bdi></small>
                    </header>
                    <p class="clinical-narrative" dir="auto"><?= esc($marker ? lang('ClinicalReview.enteredError') : $addendum['body']) ?></p>
                </article>
            <?php endforeach ?>
        <?php endif ?>
        <?php if ($canEdit && empty($enteredInError)): ?>
            <form id="note-addendum" method="post" action="<?= base_url($notePath . 'addendum') ?>" class="clinical-note-form"
                  data-unsaved-form data-prevent-repeat data-pending-text="<?= esc(lang('Studio.submittingForm'), 'attr') ?>"
                  <?= !empty($draft) ? 'data-recovered' : '' ?>>
                <?= csrf_field() ?>
                <h3><?= esc($tr('add_note_addendum')) ?></h3>
                <p>
                    <strong><bdi><?= esc(trim(($examination['first_name'] ?? '').' '.($examination['last_name'] ?? ''))) ?></bdi>
                    <bdi dir="ltr"><?= esc($examination['patient_number'] ?? '') ?></bdi></strong>
                    <?= esc(lang('ClinicalReview.correction')) ?>
                </p>
                <?php if (!empty($draft)): ?>
                    <p id="addendum-feedback" role="alert" class="form-notice form-notice--error"
                       tabindex="-1"<?= $focus === 'addendum-feedback' ? ' autofocus' : '' ?>><?= esc($tr('addendum_not_confirmed')) ?></p>
                <?php endif ?>
                <div class="form-field">
                    <label for="note_addendum_reason"><?= esc($tr('addendum_reason')) ?></label>
                    <input id="note_addendum_reason" name="reason" maxlength="255" dir="auto" required
                           data-reason-choices="<?= esc(json_encode([$tr('addendumCorrection'), $tr('addendumClarification')]), 'attr') ?>"
                           data-required-message="<?= esc($tr('addendumReasonRequired'), 'attr') ?>"
                           <?php if ($focus === 'note_addendum_reason'): ?>autofocus aria-invalid="true" aria-describedby="addendum-feedback"<?php endif ?>
                           value="<?= esc($draft['reason'] ?? '', 'attr') ?>">
                </div>
                <div class="form-field">
                    <label for="note_addendum_body"><?= esc($tr('addendum_text')) ?></label>
                    <textarea id="note_addendum_body" name="body" rows="4" minlength="3" maxlength="10000" dir="auto" required
                        <?php if ($focus === 'note_addendum_body'): ?>autofocus aria-invalid="true" aria-describedby="addendum-feedback"<?php endif ?>
                    ><?= esc($draft['body'] ?? '') ?></textarea>
                </div>
                <button type="submit" class="button primary"><?= esc($tr('append_addendum')) ?></button>
            </form>
        <?php endif ?>
    <?php else: ?>
        <p class="clinical-note-message clinical-note-message--warning"><?= esc($tr('unsigned_note_help')) ?></p>
        <?php if (($status_key ?? '') !== 'completed'): ?>
            <p class="clinical-empty"><?= esc($tr('complete_before_signing')) ?></p>
        <?php elseif ($canEdit): ?>
            <form method="post" action="<?= base_url($notePath . 'sign') ?>" class="clinical-note-form">
                <?= csrf_field() ?>
                <input type="hidden" name="record_revision" value="<?= esc($record_revision ?? '', 'attr') ?>">
                <label class="clinical-attestation">
                    <input type="checkbox" name="attest" value="1" required>
                    <span><?= esc($tr('sign_attestation')) ?></span>
                </label>
                <button class="button primary" type="submit"><?= esc($tr('sign_and_lock_note')) ?></button>
            </form>
        <?php endif ?>
    <?php endif ?>
</section>
