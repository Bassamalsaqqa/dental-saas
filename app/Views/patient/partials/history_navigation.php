<?php if (is_array($history_page ?? null) && is_array($history_navigation ?? null)): ?>
<nav aria-label="<?= esc(lang('UI.patientHistory')) ?>" data-history-ref="<?= esc($history_navigation['ref'] ?? '', 'attr') ?>">
    <?php if (!empty($history_navigation['expired'])): ?>
        <p role="status"><?= esc(lang('PatientHistory.expired')) ?></p>
    <?php endif; ?>
    <?php if (!empty($history_navigation['next'])): ?>
        <p><?= esc(lang('PatientHistory.page', [$history_page['limit']])) ?> <?= esc(lang('PatientHistory.unfinished')) ?></p>
    <?php else: ?>
        <p><?= esc(lang('PatientHistory.complete')) ?></p>
    <?php endif; ?>
    <div >
        <a href="<?= esc($history_navigation['latest']) ?>"><?= esc(lang('PatientHistory.latest')) ?></a>
        <?php if (!empty($history_navigation['next'])): ?><a rel="next" href="<?= esc($history_navigation['next']) ?>"><?= esc(lang('PatientHistory.older')) ?></a><?php endif; ?>
    </div>
</nav>
<?php endif; ?>
