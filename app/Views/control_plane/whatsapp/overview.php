<?php
// Only group the localized period when every metric has the same suffix.
$factLabels = [];
$periods = [];
foreach (array_keys($stats) as $key) {
    $parts = explode(' · ', lang('Studio.wo' . $key), 2);
    $factLabels[$key] = $parts[0];
    $periods[] = $parts[1] ?? '';
}
$period = count(array_unique($periods)) === 1 ? $periods[0] : '';
?>
<section id="pane-overview" class="messaging-pane">
    <section class="messaging-summary" aria-labelledby="messaging-period">
        <h2 id="messaging-period">
            <?= $wm('AllClinics') ?>
            <?php if ($period !== ''): ?>
                <span><?= $studioIcon('clock') ?> <bdi><?= esc($period) ?></bdi></span>
            <?php endif ?>
        </h2>
        <dl class="messaging-facts">
            <?php foreach ($stats as $key=>$number): ?>
                <div>
                    <dt><?= $period === '' ? $wm($key) : esc($factLabels[$key]) ?></dt>
                    <dd dir="ltr"><?= is_int($number) ? number_format($number) : esc($number) ?></dd>
                </div>
            <?php endforeach ?>
        </dl>
    </section>
    <section class="form-section">
        <header>
            <h2><?= $wm('DeliveryMix') ?></h2>
            <a class="button secondary" href="<?= esc($console('activity'), 'attr') ?>"><?= $wm('ReviewAttempts') ?></a>
        </header>
        <?php if (!$counts): ?>
            <p><?= $wm('NoActivity') ?></p>
        <?php else: ?>
            <p><?= $wm('Latest') ?> <?= $wm('AttemptsHelp') ?></p>
            <dl class="messaging-mix">
                <?php foreach ($counts as $status=>$count): ?>
                    <div><dt><?= $wm('Outcome_' . $status) ?></dt><dd><?= $count ?></dd></div>
                <?php endforeach ?>
            </dl>
        <?php endif ?>
    </section>
    <?php if ($rows): ?>
        <div class="messaging-overview-grid">
            <?php foreach (['Attention'=>$issues, 'RecentStream'=>$rows] as $label=>$items): ?>
                <section class="form-section">
                    <h2><?= $wm($label) ?></h2>
                    <?php if (!$items): ?><p><?= $wm('NoAttention') ?></p><?php endif ?>
                    <?php foreach ($items as $item): ?>
                        <a class="messaging-stream-item" href="<?= esc($console('activity', $item['clinic_id']) . '#attempt-' . $item['id'], 'attr') ?>">
                            <strong><bdi><?= esc($item['clinic']) ?></bdi> · <bdi dir="ltr">#<?= $item['id'] ?></bdi></strong>
                            <span><?= $wm('Outcome_' . $item['status']) ?></span>
                            <p><bdi><?= esc($item['recipient']['label']) ?></bdi> · <bdi><?= esc($item['content']['title']) ?></bdi></p>
                            <?php if ($item['failure'] !== ''): ?><p><?= $wm($item['failure']) ?></p><?php endif ?>
                            <p><?= $wm('Now') ?> · <?= $wm('Outcome_' . $item['current']) ?></p>
                            <time dir="ltr"><?= esc($item['time']) ?></time>
                        </a>
                    <?php endforeach ?>
                </section>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</section>
