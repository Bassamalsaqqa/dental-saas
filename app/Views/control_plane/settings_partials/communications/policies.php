<?php
$index = $waUrl('policies');
$pageLink = static fn(int $number) => esc($index . '&' . http_build_query(['q'=>$search, 'page'=>$number]), 'attr');
$origin = \App\Libraries\WhatsAppNavigation::origin('policies', $search, $page);
?>
<p><?= $st('PoliciesHint') ?></p>
<form class="studio-form settings-filter" action="<?= base_url('controlplane/settings') ?>" method="get">
    <input type="hidden" name="tab" value="whatsapp-templates">
    <input type="hidden" name="wa_tab" value="policies">
    <div class="form-field">
        <label for="clinic-filter"><?= $st('PolicyFilter') ?></label>
        <input type="search" id="clinic-filter" name="q" value="<?= esc($search, 'attr') ?>" maxlength="100" dir="auto">
    </div>
    <div class="settings-filter-actions">
        <button type="submit" class="button primary"><?= esc(lang('Studio.searchDirectory')) ?></button>
        <?php if ($search !== ''): ?>
            <a class="button secondary" href="<?= esc($index, 'attr') ?>"><?= $st('Reset') ?></a>
        <?php endif ?>
    </div>
</form>
<section class="form-section">
    <?php if (!$policies): ?>
        <p><?= $st('PoliciesEmpty') ?></p>
    <?php else: ?>
        <p><?= esc(lang('Studio.psPolicyIndex', [$page, $last, $count])) ?></p>
        <?php foreach ($policies as $policy):
            $id = (int) $policy['clinic_id'];
            $target = base_url(\App\Libraries\WhatsAppNavigation::clinic($id, $origin));
        ?>
            <a id="policy-<?= $id ?>" class="settings-template-link" href="<?= esc($target, 'attr') ?>">
                <strong><bdi><?= esc($policy['clinic_name']) ?></bdi> <bdi dir="ltr">#<?= $id ?></bdi></strong>
                <?php if (empty($policy['id'])): ?>
                    <span><?= $st('PolicyMissing') ?></span>
                <?php else: ?>
                    <span>
                        <?= $st(!empty($policy['suspended']) ? 'Paused' : 'PolicyAllowed') ?>
                        · <?= $st($policy['limits_checked'] ? 'CheckedLimits' : 'QuotaUnverified') ?>
                    </span>
                    <span>
                        <?= $st('Daily') ?> <?= (int) $policy['daily_limit'] ?>
                        · <?= $st('Monthly') ?> <?= (int) $policy['monthly_limit'] ?>
                        · <?= $st('Hourly') ?> <?= (int) $policy['per_hour_limit'] ?>
                    </span>
                <?php endif ?>
            </a>
        <?php endforeach ?>
        <?php if ($last > 1): ?>
            <nav class="settings-filter-actions" aria-label="<?= $st('ClinicPolicies') ?>">
                <?php if ($page > 1): ?><a class="button secondary" href="<?= $pageLink($page - 1) ?>"><?= esc(lang('Studio.previous')) ?></a><?php endif ?>
                <?php if ($page < $last): ?><a class="button secondary" href="<?= $pageLink($page + 1) ?>"><?= esc(lang('Studio.next')) ?></a><?php endif ?>
            </nav>
        <?php endif ?>
    <?php endif ?>
</section>
