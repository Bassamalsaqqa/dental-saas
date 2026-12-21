<?php
use App\Libraries\PlatformPage;

/** @var PlatformPage $paging */
$link = static fn(int $number) => esc(base_url(PlatformPage::path($sectionPath, ['page'=>$number] + $pageFilters)), 'attr');
?>
<?php if ($paging->total): ?>
    <nav class="platform-page-links" aria-label="<?= esc($sectionTitle, 'attr') ?>">
        <bdi dir="ltr"><?= $paging->offset + 1 ?>–<?= min($paging->total, $paging->offset + $paging->size) ?> / <?= $paging->total ?></bdi>
        <?php if ($paging->number > 1): ?>
            <a rel="prev" class="button secondary" href="<?= $link($paging->number - 1) ?>"><?= esc(lang('Studio.previous')) ?></a>
        <?php endif ?>
        <?php if ($paging->number < $paging->last): ?>
            <a rel="next" class="button secondary" href="<?= $link($paging->number + 1) ?>"><?= esc(lang('Studio.next')) ?></a>
        <?php endif ?>
    </nav>
<?php endif ?>
