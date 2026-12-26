<?php
// One dialog per permitted command. Display data comes from the record already under review.
$id = $command['id'];
$deleting = $command['method'] === 'DELETE';
$details = array_filter($command['identity'], static fn($value) => trim((string) $value) !== '');
?>
<dialog data-session="<?= esc(lang('Studio.commandSession'), 'attr') ?>"
        data-forbidden="<?= esc(lang('Studio.commandForbidden'), 'attr') ?>"
        data-disabled="<?= esc(lang('Studio.commandAccountDisabled'), 'attr') ?>"
        data-context="<?= esc(lang('Studio.contextChanged'), 'attr') ?>"
        class="help-dialog" id="<?= esc($id) ?>-dialog" aria-labelledby="<?= esc($id) ?>-title"
        aria-describedby="<?= esc($id) ?>-details">
    <header>
        <h2 id="<?= esc($id) ?>-title"><?= esc($command['prompt']) ?></h2>
        <button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>">
            <?= $studioIcon('close') ?>
        </button>
    </header>
    <form class="record-command" id="<?= esc($id) ?>-form" method="dialog"
          <?= !empty($command['headerOnly']) ? 'data-header-only' : '' ?>
          action="<?= esc($command['url'], 'attr') ?>" data-record-command="<?= esc($command['method'], 'attr') ?>"
          data-revision="<?= esc($command['revision'] ?? '', 'attr') ?>"
          data-return="<?= esc($command['return'] ?? '', 'attr') ?>"
          data-back-label="<?= esc(lang('Studio.back'), 'attr') ?>"
          data-unknown="<?= esc(lang('Studio.commandUnknown'), 'attr') ?>"
          data-failed="<?= esc($command['failed'], 'attr') ?>">
        <?= csrf_field() ?>
        <p id="<?= esc($id) ?>-details">
            <?php foreach (array_values($details) as $index => $value): ?>
                <?= $index ? ' · ' : '' ?><bdi><?= esc($value) ?></bdi>
            <?php endforeach ?>
        </p>
        <?php if (!empty($command['materials'])): ?>
            <?= view('treatment/partials/usage_fields', ['atCompletion'=>true] + $command['materials']) ?>
        <?php endif ?>
        <p data-command-pending role="status" tabindex="-1" hidden><?= esc(lang('Studio.commandPending')) ?></p>
        <p class="form-notice form-notice--error" data-command-error role="alert" tabindex="-1" hidden></p>
        <footer>
            <button class="button secondary" data-close type="button" autofocus><?= esc(lang('Studio.cancel')) ?></button>
            <button class="button primary" type="button" data-command-review hidden><?= esc(lang('Studio.recordReviewNow')) ?></button>
            <button class="button <?= $deleting ? 'destructive' : 'primary' ?>" type="submit" disabled>
                <?= esc($command['label']) ?>
            </button>
        </footer>
    </form>
</dialog>
