<?php
// Each shell supplies its own permitted routes and identity. Only their presentation is shared.
$linkBrand = $platformShell === true
    || ($platformShell === false && in_array('dashboard', array_column($primaryLinks, 0), true));
$moreLinks = array_filter($moreLinks);
$moreActive = null;
foreach ($moreLinks as $links) {
    foreach ($links as [, $label, , $active]) {
        if ($active) {
            $moreActive = lang($label);
            break 2;
        }
    }
}
$renderLinks = static function (array $links) use ($studioIcon): void {
    foreach ($links as [$url, $label, $icon, $active]): ?>
        <li><a class="nav-link" title="<?= esc(lang($label), 'attr') ?>" href="<?= esc(base_url($url), 'attr') ?>" <?= $active ? 'aria-current="page"' : '' ?>>
            <?= $studioIcon($icon) ?><span><?= esc(lang($label)) ?></span>
        </a></li>
    <?php endforeach;
};
// Also used by the account, clinic and notification panels after the toolbar.
$renderMenuClose = static function (string $panel) use ($studioIcon): void { ?>
    <button type="button" class="icon-button popover-close" popovertarget="<?= esc($panel, 'attr') ?>"
            popovertargetaction="hide" aria-label="<?= esc(lang('Studio.close'), 'attr') ?>">
        <?= $studioIcon('close') ?>
    </button>
<?php };
?>
<header class="toolbar">
    <div class="brand-row">
        <?php if ($linkBrand): ?>
            <a href="<?= esc(base_url($platformShell ? 'controlplane/dashboard' : 'dashboard'), 'attr') ?>" class="brand" dir="ltr"
               aria-label="<?= esc('DENTA+ · ' . lang($platformShell ? 'Studio.deskOverview' : 'Studio.today'), 'attr') ?>">
        <?php else: ?>
            <span class="brand" dir="ltr" role="img" aria-label="DENTA+">
        <?php endif ?>
            <?php include __DIR__ . '/studio_mark.php'; ?>
            <span>denta<span class="brand-plus">+</span></span>
        <?php if ($linkBrand): ?></a><?php else: ?></span><?php endif ?>
        <?php if ($primaryLinks || $moreLinks): ?>
            <button type="button" class="icon-button" hidden data-sidebar-toggle aria-controls="studio-nav" aria-expanded="false"
                    data-show="<?= esc(lang('Studio.showSidebar'), 'attr') ?>" data-hide="<?= esc(lang('Studio.hideSidebar'), 'attr') ?>">
                <?= $studioIcon('panel') ?>
            </button>
            <span class="panel-tip" aria-hidden="true"></span>
        <?php endif ?>
        <?php if ($hasSearch): ?>
            <button type="button" class="search-trigger" data-dialog="<?= $platformShell ? 'platform-search-dialog' : 'search-dialog' ?>"
                aria-label="<?= esc(lang($platformShell ? 'UI.cpSearchPlaceholder' : 'Studio.searchShort'), 'attr') ?>" aria-keyshortcuts="Control+k Meta+k /">
                <?= $studioIcon('search') ?>
                <span><?= esc(lang($platformShell ? 'Studio.platformFind' : 'Studio.patientSearchHint')) ?></span><kbd dir="ltr">/</kbd>
            </button>
        <?php endif ?>
    </div>
    <?php if ($primaryLinks || $moreLinks): ?>
    <nav class="navigation" id="studio-nav" aria-label="<?= esc(lang('UI.mainMenu'), 'attr') ?>">
        <ul class="studio-nav-list" data-section="<?= esc(lang($platformShell ? 'Studio.deskPlatform' : 'Studio.navClinic'), 'attr') ?>">
            <?php $renderLinks($primaryLinks); ?>
            <?php if ($moreLinks): ?>
                <li><button type="button" class="nav-link<?= $moreActive ? ' section-active' : '' ?>" data-nav-open
                    data-menu="<?= esc(lang('Studio.navMenu'), 'attr') ?>"
                    data-current="<?= esc($moreActive ?? '', 'attr') ?>"
                    popovertarget="more-clinic-links" aria-controls="more-clinic-links"
                    <?php if ($moreActive): ?>aria-label="<?= esc(lang('Studio.deskMore') . ' · ' . $moreActive, 'attr') ?>"<?php endif ?>>
                    <?= $studioIcon('more') ?><span><?= esc(lang('Studio.deskMore')) ?></span>
                </button></li>
            <?php endif ?>
        </ul>
        <?php if ($moreLinks): ?>
        <div popover tabindex="-1" id="more-clinic-links" class="more-menu popover" data-studio-menu-panel>
            <header class="popover-heading">
                <strong><?= esc(lang('UI.mainMenu')) ?></strong>
                <?php $renderMenuClose('more-clinic-links'); ?>
            </header>
            <?php foreach ($moreLinks as $group => $links): ?>
                <section>
                    <h2><?= esc(lang($group)) ?></h2>
                    <ul><?php $renderLinks($links); ?></ul>
                </section>
            <?php endforeach ?>
        </div>
        <?php endif ?>
    </nav>
    <?php endif ?>
    <div class="toolbar-actions">
        <?php if (!$platformShell && $platformEntry): ?>
            <a class="toolbar-platform-entry" data-studio-platform-entry href="<?= esc($platformHref, 'attr') ?>" aria-label="<?= esc(lang('Studio.openControlPlane'), 'attr') ?>">
                <?= $studioIcon('shield') ?><span><?= esc(lang('Studio.deskPlatform')) ?></span>
            </a>
        <?php endif ?>
        <?php if ($platformShell): ?>
            <strong class="platform-identity"><?= $studioIcon('shield') ?><?= esc(lang('Studio.deskPlatform')) ?></strong>
        <?php elseif ($allowSwitch): ?>
            <button type="button" class="clinic-picker" popovertarget="clinic-menu" aria-label="<?= esc(lang('Studio.clinic') . ' · ' . $clinicName, 'attr') ?>">
                <?= $studioIcon('clinic') ?><bdi><?= esc($clinicName) ?></bdi>
            </button>
        <?php elseif ($clinicName !== '' && !$studioImpersonating): ?>
            <bdi class="clinic-name" title="<?= esc($clinicName, 'attr') ?>"><?= esc($clinicName) ?></bdi>
        <?php endif ?>
        <?php if ($platformShell && !empty($language_form)): ?>
            <button class="language-switch" type="submit" form="<?= esc($language_form, 'attr') ?>" formmethod="post"
                    formaction="<?= esc($languageHref, 'attr') ?>" lang="<?= esc($otherLocale, 'attr') ?>"
                    aria-label="<?= esc(lang('Studio.switchLanguage'), 'attr') ?>"><?= $studioIcon('globe') ?><span><?= esc(lang('Studio.deskLang')) ?></span></button>
        <?php else: ?>
        <a class="language-switch" <?= isset($languageRetry) || !empty($platformOutcome['token']) ? 'data-retry-language' : '' ?> href="<?= esc($languageHref, 'attr') ?>" lang="<?= esc($otherLocale, 'attr') ?>" aria-label="<?= esc(lang('Studio.switchLanguage'), 'attr') ?>">
            <?= $studioIcon('globe') ?><span><?= esc(lang('Studio.deskLang')) ?></span>
        </a>
        <?php endif ?>
        <?php if (!$platformShell): ?>
            <button type="button" class="icon-button notification-trigger" popovertarget="notification-menu" aria-label="<?= esc(lang('Studio.notifications')) ?>">
                <?= $studioIcon('bell') ?>
            </button>
        <?php endif ?>
        <button type="button" class="avatar avatar--light" popovertarget="<?= $platformShell ? 'platform-account-menu' : 'account-menu' ?>"
                aria-label="<?= esc(lang('Studio.account') . ' · ' . $studioName, 'attr') ?>">
            <?= esc($studioInitials($studioName)) ?>
        </button>
        <?php if ($platformShell): ?>
            <form action="<?= base_url('controlplane/exit') ?>" method="post" class="platform-exit">
                <?= csrf_field() ?>
                <?php include APPPATH . 'Views/components/studio_context.php'; ?>
                <button type="submit" class="button secondary" aria-label="<?= esc(lang('UI.cpExitControlPlane'), 'attr') ?>" aria-describedby="platform-exit-target">
                    <span><?= esc(lang('UI.cpExitControlPlane')) ?></span>
                    <small id="platform-exit-target"<?= !isset($exitClinic['id']) && ($exitClinic['message'] ?? 'Studio.platformClinicSelection') === 'Studio.platformClinicSelection' ? ' class="sr-only"' : '' ?>>
                        <?php if (isset($exitClinic['id'])): ?>
                            <bdi dir="ltr">#<?= (int) $exitClinic['id'] ?></bdi>
                            <bdi class="platform-exit-name" title="<?= esc($exitClinic['name'], 'attr') ?>"><?= esc($exitClinic['name']) ?></bdi>
                        <?php else: ?>
                            <?= esc(lang($exitClinic['message'] ?? 'Studio.platformClinicSelection')) ?>
                        <?php endif ?>
                    </small>
                </button>
            </form>
        <?php endif ?>
    </div>
</header>
<?php if ($platformShell && session('platformSwitchChanged') === true): ?>
    <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(lang('Studio.submissionChanged')) ?></p>
<?php endif ?>
