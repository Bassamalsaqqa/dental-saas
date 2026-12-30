<?php
$registerLabels = [
    'examinations' => 'UI.menuExaminations',
    'treatments' => 'UI.menuTreatments',
    'prescriptions' => 'UI.menuPrescriptions',
];
$registerLinks = array_filter($registerLabels, static fn($key) => $v4Can($key, 'view'), ARRAY_FILTER_USE_KEY);
?>
<?php if (count($registerLinks) > 1): ?>
    <nav class="clinical-register-links" aria-label="<?= esc(lang('Studio.deskCare'), 'attr') ?>">
        <?php foreach ($registerLinks as $route => $label): ?>
            <?php if ($route === $currentRegister): ?>
                <span aria-current="page"><?= esc(lang($label)) ?></span>
            <?php else: ?>
                <a href="<?= esc(base_url($route), 'attr') ?>"><?= esc(lang($label)) ?></a>
            <?php endif ?>
        <?php endforeach ?>
    </nav>
<?php endif ?>
