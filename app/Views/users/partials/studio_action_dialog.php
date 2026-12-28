<?php include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<dialog data-session="<?= esc(lang('Studio.commandSession'), 'attr') ?>"
        data-forbidden="<?= esc(lang('Studio.commandForbidden'), 'attr') ?>"
        data-disabled="<?= esc(lang('Studio.commandAccountDisabled'), 'attr') ?>"
        data-context="<?= esc(lang('Studio.contextChanged'), 'attr') ?>"
        id="management-confirm" class="help-dialog" aria-labelledby="management-title"
        aria-describedby="management-subject management-prompt"
        data-unconfirmed="<?= esc(lang('Studio.financeUnconfirmed'), 'attr') ?>"
        data-unknown="<?= esc(lang('Studio.commandUnknown'), 'attr') ?>"
        data-csrf-header="<?= esc(csrf_header(), 'attr') ?>" data-csrf-token="<?= esc(csrf_hash(), 'attr') ?>"
        data-error="<?= esc(lang('Studio.requestFailed'), 'attr') ?>">
    <header>
        <div>
            <h2 id="management-title"><?= esc(lang('Studio.confirm')) ?></h2>
            <p id="management-subject" hidden>
                <strong><bdi data-member-name></bdi></strong><br><bdi data-member-identifier></bdi>
            </p>
            <p id="management-prompt" data-management-prompt></p>
            <a class="button secondary" data-member-review-link hidden><?= esc(lang('UserRole.visitReview')) ?></a>
        </div>
        <button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close')) ?>">
            <?= $studioIcon('close') ?>
        </button>
    </header>
    <div class="management-typed form-field" hidden>
        <label for="management-typed">DELETE</label>
        <input type="text" id="management-typed" autocomplete="off" spellcheck="false" dir="ltr">
    </div>
    <p class="management-pending" data-management-pending role="status" tabindex="-1" hidden>
        <?= esc(lang('Studio.commandPending')) ?>
    </p>
    <p class="management-error" data-management-error role="alert" tabindex="-1" hidden></p>
    <footer class="management-dialog-actions">
        <button class="button secondary" type="button" data-close autofocus><?= esc(lang('UI.cancel')) ?></button>
        <button class="button primary" type="button" data-command-review hidden><?= esc(lang('Studio.recordReviewNow')) ?></button>
        <button class="button primary" type="button" data-management-confirm><?= esc(lang('Studio.confirm')) ?></button>
    </footer>
</dialog>
