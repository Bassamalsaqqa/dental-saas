<?php
$laneByStatus = [
    'scheduled'=>'booked', 'confirmed'=>'booked', 'arrived'=>'waiting', 'ready'=>'waiting',
    'in_chair'=>'care', 'checkout'=>'finished', 'completed'=>'finished',
    'cancelled'=>'followup', 'no_show'=>'followup',
];
$lanes = array_fill_keys(array_values($laneByStatus), []);
?>
<section class="visit-agenda" aria-label="<?= esc(lang('Studio.calendarAgenda'), 'attr') ?>">
    <h2 class="sr-only"><?= esc(lang('Studio.calendarAgenda')) ?></h2>
    <?php if (!$appointments): ?><p class="records-note"><?= esc(lang('Studio.emptyList')) ?></p><?php endif ?>
    <?php
    // Render each card once, keeping appointment order in both responsive layouts.
    foreach ($appointments as $visit) {
        $card = view('components/workflows/appointment_record', [
            'visit'=>$visit, 'stageLabels'=>$stageLabels, 'returnContext'=>$listReturn,
        ]);
        echo $card;
        $lane = $laneByStatus[$visit['status']] ?? null;
        if ($lane !== null) $lanes[$lane][] = $card;
    }
    ?>
</section>
<section class="visit-board" aria-label="<?= esc(lang('Studio.dayboard'), 'attr') ?>">
    <?php foreach ($lanes as $lane => $visits): ?>
        <section class="visit-lane visit-lane--<?= $lane ?>">
            <header><h2><?= esc(lang('Studio.lane_'.$lane)) ?></h2><span><?= count($visits) ?></span></header>
            <div class="visit-lane-items">
                <?php if (!$visits): ?><p class="visit-empty"><?= esc(lang('Studio.emptyLane')) ?></p><?php endif ?>
                <?= implode('', $visits) ?>
            </div>
        </section>
    <?php endforeach ?>
</section>
