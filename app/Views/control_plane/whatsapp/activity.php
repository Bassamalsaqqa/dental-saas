<section id="pane-activity" class="messaging-pane form-section">
    <header>
        <h2><?= $wm('Activity') ?></h2>
        <span><?= count($rows) ?> <?= $wm('Loaded') ?></span>
    </header>
    <?php if (!empty($test_id)): ?>
        <section id="message-result" class="form-notice" tabindex="-1">
            <h3><?= $wm('TestStatus') ?> · <?= $wm('Notification') ?> <bdi dir="ltr">#<?= (int) $test_id ?></bdi></h3>
            <?php if ($test_status): ?>
                <p><?= $wm('Now') ?> <strong><?= $wm('Outcome_' . $test_status['status']) ?></strong></p>
                <?php if ($test_status['attempt']): ?>
                    <p><?= $wm('Attempt') ?> <bdi dir="ltr">#<?= $test_status['attempt'] ?></bdi> ·
                        <?= $wm('Outcome_' . $test_status['attemptStatus']) ?></p>
                <?php else: ?>
                    <p><?= $wm('NoAttemptYet') ?></p>
                <?php endif ?>
                <?php if ($test_status['failure']): ?><p><?= $wm($test_status['failure']) ?></p><?php endif ?>
                <?php if (in_array($test_status['status'], ['pending', 'processing', 'unknown'], true)): ?>
                    <p><?= $wm('PendingTest') ?></p>
                <?php endif ?>
                <a class="button secondary" href="<?= esc($console('activity', $selected) . '&test_id=' . (int) $test_id, 'attr') ?>">
                    <?= esc(lang('ActivityLog.refresh')) ?>
                </a>
            <?php else: ?>
                <p><?= $wm('UnavailableTest') ?></p>
            <?php endif ?>
        </section>
    <?php endif ?>
    <?php if (!$rows): ?>
        <p><?= $wm('NoActivity') ?></p>
    <?php else: ?>
        <p><?= $wm('Latest') ?> <?= $wm('OutcomeNote') ?></p>
    <?php endif ?>
    <?php foreach ($rows as $attempt):
        $id = $attempt['id'];
        $recipient = $attempt['recipient'];
        $clinic = $attempt['clinic_id'];
    ?>
        <details class="messaging-attempt" id="attempt-<?= $id ?>">
            <summary>
                <span>
                    <strong><?= $wm('Attempt') ?> <bdi dir="ltr">#<?= $id ?></bdi></strong>
                    <time dir="ltr"><?= esc($attempt['time']) ?></time>
                </span>
                <span><bdi><?= esc($attempt['clinic']) ?></bdi> <bdi><?= esc($recipient['label']) ?></bdi></span>
                <span><?= $wm('Then') ?> <strong><?= $wm('Outcome_' . $attempt['status']) ?></strong></span>
                <span><?= $wm('Now') ?> <strong><?= $wm('Outcome_' . $attempt['current']) ?></strong></span>
            </summary>
            <div class="messaging-webhook">
                <?php if ($attempt['failure'] !== ''): ?><h3><?= $wm($attempt['failure']) ?></h3><?php endif ?>
                <dl>
                    <dt><?= $wm('Clinic') ?></dt>
                    <dd>
                        <a href="<?= esc(base_url(\App\Libraries\WhatsAppNavigation::clinic($clinic, ['from'=>'activity'])), 'attr') ?>">
                            <bdi><?= esc($attempt['clinic']) ?></bdi> <bdi dir="ltr">#<?= $clinic ?></bdi>
                        </a>
                    </dd>
                    <dt><?= $wm('Recipient') ?></dt>
                    <dd><bdi><?= esc($recipient['label']) ?></bdi> <bdi dir="ltr"><?= esc($recipient['address']) ?></bdi></dd>
                    <dt><?= $wm('Content') ?></dt>
                    <dd><bdi><?= esc($attempt['content']['title']) ?></bdi><br><bdi><?= esc($attempt['content']['detail']) ?></bdi></dd>
                    <dt><?= $wm('Notification') ?></dt>
                    <dd dir="ltr">#<?= $attempt['notification_id'] ?></dd>
                    <?php foreach (['ProviderId'=>'provider_id', 'ErrorCode'=>'code', 'Failure'=>'detail'] as $label=>$key): ?>
                        <?php if ($attempt[$key] !== ''): ?>
                            <dt><?= $wm($label) ?></dt>
                            <dd dir="auto"><?= esc($attempt[$key]) ?></dd>
                        <?php endif ?>
                    <?php endforeach ?>
                </dl>
            </div>
        </details>
    <?php endforeach ?>
</section>
