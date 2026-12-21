<?php
helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$mt = static fn(string $key) => esc(lang('Studio.maintenance' . $key));
?>
<?= $this->extend('layouts/studio_control_plane') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-platform-maintenance.css') ?>?v=<?= esc(asset_version('assets/css/studio-platform-maintenance.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="maintenance-page">
    <header class="page-title-row">
        <h1><?= $mt('Title') ?></h1>
        <nav class="maintenance-links">
            <a class="button secondary" href="<?= base_url('controlplane/roles') ?>"><?= esc(lang('UI.menuRoleManagement')) ?></a>
            <a class="button secondary" href="<?= base_url('controlplane/users') ?>"><?= esc(lang('UI.cpUsers')) ?></a>
        </nav>
    </header>
    <?php if ($notice = session()->getFlashdata('error')): ?>
        <p class="maintenance-warning" role="alert" tabindex="-1" autofocus><?= esc($notice) ?></p>
    <?php endif ?>
    <section id="maintenance-status" class="maintenance-status" aria-labelledby="comparison-heading" tabindex="-1">
        <header>
            <div>
                <h2 id="comparison-heading"><?= $mt('StatusTitle') ?></h2>
                <p><?= $mt('StatusHelp') ?></p>
            </div>
            <form action="<?= base_url('rbac/setup') ?>#maintenance-status" method="get">
                <button type="submit" class="button secondary" id="maintenance-status-refresh"><?= $mt('Refresh') ?></button>
            </form>
        </header>
        <?php if ($comparison === null): ?>
            <p class="maintenance-warning" role="alert"><?= $mt('Failed') ?></p>
        <?php else: ?>
            <table class="studio-grid maintenance-table" data-stack-records data-grid-widths="24,19,19,38" aria-labelledby="comparison-heading">
                <thead><tr>
                    <?php foreach (['Object','Configuration','Stored','Comparison'] as $label): ?>
                        <th scope="col"><?= $mt($label) ?></th>
                    <?php endforeach ?>
                </tr></thead>
                <tbody id="maintenance-status-rows">
                    <?php foreach (['permissions','roles'] as $type): ?>
                        <tr>
                            <th scope="row"><?= $mt(ucfirst($type)) ?></th>
                            <td><?= (int) $comparison['config_' . $type] ?></td>
                            <td><?= (int) $comparison['db_' . $type] ?></td>
                            <td>
                                <?php if ($comparison[$type . '_synced']): ?>
                                    <strong class="maintenance-match"><?= $mt('Match') ?></strong>
                                <?php else: ?>
                                    <strong><?= $mt('Different') ?></strong>
                                    <?php foreach (['missing','extra'] as $kind):
                                        $items = $comparison[$kind . '_' . $type];
                                        if (!$items) continue;
                                    ?>
                                        <details class="maintenance-differences">
                                            <summary><?= $mt(ucfirst($kind)) ?> (<?= count($items) ?>)</summary>
                                            <ul dir="ltr">
                                                <?php foreach ($items as $item): ?><li><code><?= esc($item) ?></code></li><?php endforeach ?>
                                            </ul>
                                        </details>
                                    <?php endforeach ?>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
            <p class="maintenance-result"><?= $mt('Loaded') ?></p>
        <?php endif ?>
    </section>
    <details class="maintenance-actions">
        <summary id="maintenance-actions"><?= $mt('Actions') ?></summary>
        <p><?= $mt('ActionsHelp') ?></p>
        <aside class="maintenance-limits">
            <h3><?= $mt('LimitTitle') ?></h3>
            <p><?= $mt('LimitHelp') ?></p>
            <a href="<?= base_url('rbac/status') ?>"><?= $mt('Raw') ?></a>
        </aside>
        <div>
            <?php foreach (['sync'=>'Sync','init'=>'Initialize'] as $action=>$label): ?>
                <article>
                    <h3><?= $mt($label) ?></h3>
                    <p id="maintenance-<?= $action ?>-help"><?= $mt($label . 'Help') ?></p>
                    <button type="button" class="button secondary" data-maintenance-action="<?= $action ?>"
                            data-url="<?= base_url('rbac/' . $action) ?>" aria-haspopup="dialog"
                            aria-describedby="maintenance-<?= $action ?>-help" disabled><?= $mt($label) ?></button>
                </article>
            <?php endforeach ?>
        </div>
    </details>

    <dialog id="maintenance-confirm" class="maintenance-dialog" aria-labelledby="maintenance-confirm-title"
            aria-describedby="maintenance-action-detail maintenance-warning">
        <header>
            <h2 id="maintenance-confirm-title" tabindex="-1" autofocus><?= $mt('Confirm') ?></h2>
            <button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
        </header>
        <form method="post">
            <?= csrf_field() ?>
            <p id="maintenance-action-detail"></p>
            <p id="maintenance-warning" class="maintenance-warning"><?= $mt('Warning') ?></p>
            <label for="maintenance-acknowledgment"><?= $mt('Acknowledge') ?></label>
            <input id="maintenance-acknowledgment" type="text" autocomplete="off" spellcheck="false" required pattern="CONFIRM" dir="ltr">
            <footer>
                <button type="button" class="button secondary" data-close><?= esc(lang('Studio.cancel')) ?></button>
                <button class="button destructive" type="submit"><?= $mt('Proceed') ?></button>
            </footer>
        </form>
    </dialog>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-platform-maintenance.js') ?>?v=<?= esc(asset_version('assets/js/studio-platform-maintenance.js')) ?>" defer></script>
<?= $this->endSection() ?>
