<section id="pane-webhooks" class="messaging-pane form-section">
<header>
<h2>
<?= $wm('Webhooks') ?>
</h2>
<span>
<?= count($rows) ?> <?= $wm('Loaded') ?>
</span>
</header>
<p><?= $wm('Coverage') ?></p>
<?php if (!$rows): ?>
<p><?= $wm('NoEvents') ?></p>
<?php endif; ?>
<?php foreach ($rows as $index => $event): ?>
<article class="messaging-webhook">
    <h3><?= $wm($event['kind']) ?></h3>
    <?php if ($event['kind'] === 'VerifyStop'): ?>
    <p><?= $wm('VerifyReason') ?></p>
    <p><?= $wm('VerifyAction') ?></p>
    <?php endif; ?>
    <dl>
        <dt><?= $wm('LocalEvent') ?></dt>
        <dd><bdi dir="ltr" id="event-ref-<?= $index ?>">WA-<?= (int) $event['id'] ?></bdi></dd>
        <dt><?= $wm('Processed') ?></dt>
        <dd><bdi dir="ltr"><?= esc($event['time'] ?? '—') ?></bdi></dd>
    </dl>
    <button class="button secondary" type="button" aria-label="<?= $wm('Copy') ?> WA-<?= (int) $event['id'] ?>" data-copy-reference="event-ref-<?= $index ?>"><?= $wm('Copy') ?></button>
</article>
<?php endforeach; ?>
</section>
