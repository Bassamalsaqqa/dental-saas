<?php
$selectedRow = $reviewRows[$selectedRequest] ?? [];
$facts = [
    'plan'=>'platformTargetPlan', 'period'=>'platformDuration', 'from'=>'platformFromPlan',
    'status'=>'status', 'created'=>'platformRequestedAt', 'reason'=>'platformDecisionReason',
];
?>
<dialog id="platform-request-review" class="platform-request-review" aria-labelledby="request-review-title"
        data-selected="<?= (int) $selectedRequest ?>" data-list="<?= esc($listUrl, 'attr') ?>">
    <header>
        <div>
            <h2 id="request-review-title" tabindex="-1" autofocus><bdi data-request-clinic></bdi></h2>
            <p><?= $caption('platformRequestNumber') ?> <bdi dir="ltr" data-request-number></bdi></p>
        </div>
        <button class="icon-button" type="button" data-close aria-label="<?= $caption('close') ?>"><?= $studioIcon('close') ?></button>
    </header>
    <div data-request-outcome>
        <?php if ($selected && session('error')): ?>
            <p class="form-notice form-notice--error" role="alert" tabindex="-1"><?= esc(session('error')) ?></p>
        <?php endif ?>
    </div>
    <dl id="request-review-facts">
        <?php foreach ($facts as $key=>$label): ?>
            <div><dt><?= $caption($label) ?></dt><dd><bdi data-fact="<?= $key ?>"></bdi></dd></div>
        <?php endforeach ?>
    </dl>
    <div class="platform-request-forms">
        <p class="form-notice" data-request-blocked hidden></p>
        <form method="post" data-request-action="approve" data-help="<?= $caption('platformApproveHelp') ?>" hidden>
            <?= csrf_field() ?>
            <input type="hidden" name="expected_requested_plan_id">
            <input type="hidden" name="expected_requested_duration">
            <button class="button primary" type="submit"><?= $caption('platformApproveRequest') ?></button>
        </form>
        <form method="post" data-request-action="reject" class="studio-form" data-help="<?= $caption('platformRejectHelp') ?>" hidden>
            <?= csrf_field() ?>
            <div class="form-field">
                <label for="request-reason"><?= $caption('platformRejectionReason') ?></label>
                <textarea id="request-reason" name="decision_reason" maxlength="255" required rows="3" dir="auto"><?= $selected ? esc(old('decision_reason', '', false)) : '' ?></textarea>
            </div>
            <button class="button destructive" type="submit"><?= $caption('platformRejectRequest') ?></button>
        </form>
        <form method="post" data-request-action="delete" data-help="<?= $caption('platformDeleteHelp') ?>" hidden>
            <?= csrf_field() ?>
            <button class="button destructive" type="submit"><?= $caption('platformDeleteRequest') ?></button>
        </form>
    </div>
</dialog>
<dialog id="platform-request-confirm" class="help-dialog" aria-labelledby="request-confirm-title" aria-describedby="request-confirm-help">
    <header>
        <h2 id="request-confirm-title" tabindex="-1" autofocus></h2>
        <button class="icon-button" type="button" data-close aria-label="<?= $caption('close') ?>"><?= $studioIcon('close') ?></button>
    </header>
    <div class="platform-request-decision">
        <strong><bdi data-request-clinic></bdi> · <?= $caption('platformRequestNumber') ?> <bdi dir="ltr" data-request-number></bdi></strong>
        <p><bdi data-fact="plan"></bdi> · <bdi data-fact="period"></bdi></p>
        <p dir="auto" data-decision-reason></p>
        <p id="request-confirm-help"></p>
    </div>
    <footer class="platform-task-actions">
        <button class="button secondary" type="button" data-close><?= $caption('cancel') ?></button>
        <button class="button primary" type="button" data-confirm-request data-progress="<?= $caption('submittingForm') ?>"></button>
    </footer>
</dialog>
<?php if ($selectedRow): ?>
    <noscript>
        <section class="form-section">
            <h2><bdi><?= esc($selectedRow['clinic']) ?></bdi> · <?= $caption('platformRequestNumber') ?> <bdi dir="ltr">#<?= (int) $selectedRequest ?></bdi></h2>
            <?php if ($selectedRow['unavailable']): ?><p><?= esc($selectedRow['unavailable']) ?></p><?php endif ?>
            <dl>
                <?php foreach ($facts as $key=>$label): ?>
                    <dt><?= $caption($label) ?></dt><dd><bdi><?= esc($selectedRow[$key]) ?></bdi></dd>
                <?php endforeach ?>
            </dl>
            <p><?= $caption('platformRequestScript') ?></p>
        </section>
    </noscript>
<?php endif ?>
<script id="platform-requests-config" type="application/json">
<?= json_encode($reviewRows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?>
</script>
