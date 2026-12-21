<?php
helper('asset');
$directoryUrl = site_url('finance/employees');
$searchRef = $employeePage['search_ref'] ?? null;
$page = $employeePage['page'] ?? 1;
$pageUrl = static fn(int $number) => $directoryUrl . '?' . http_build_query(['search_ref' => $searchRef, 'page' => $number]);
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="money-workspace">
    <header class="money-heading">
        <h1><?= esc($title) ?></h1>
        <a class="button secondary" href="<?= site_url('finance/statements?kind=employee') ?>"><?= esc(lang('Finance.accountStatements')) ?></a>
    </header>
    <?php if (session('error')): ?><p class="money-warning" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
    <?php if (session('success')): ?><p role="status"><?= esc(session('success')) ?></p><?php endif; ?>
    <form method="post" action="<?= esc($directoryUrl, 'attr') ?>" class="record-panel analysis-period">
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <input type="hidden" name="page" value="<?= $page ?>">
        <?php if ($searchRef): ?><input type="hidden" name="search_ref" value="<?= esc($searchRef, 'attr') ?>"><?php endif ?>
        <div class="form-field">
            <label for="employee-name"><?= esc(lang('Finance.employeeName')) ?></label>
            <input id="employee-name" name="display_name" required maxlength="150" value="<?= esc($financeRetry['draft']['display_name'] ?? '', 'attr') ?>"
                <?= isset($financeRetry['errors']['display_name']) ? 'aria-invalid="true" aria-describedby="employee-name-error" autofocus' : '' ?>>
            <?php if (isset($financeRetry['errors']['display_name'])): ?>
                <p id="employee-name-error" class="money-warning" role="alert"><?= esc(lang('Finance.employeeNameRequired')) ?></p>
            <?php endif ?>
        </div>
        <button type="submit" class="button primary"><?= esc(lang('Finance.addEmployee')) ?></button>
    </form>
    <?php if (isset($employeePage)): ?>
    <form method="post" action="<?= esc($directoryUrl, 'attr') ?>" class="record-panel analysis-period" role="search" aria-label="<?= esc($title, 'attr') ?>">
        <?= csrf_field() ?>
        <?= view('components/studio_context') ?>
        <input type="hidden" name="intent" value="search">
        <div class="form-field">
            <label for="employee-search"><?= esc(lang('Finance.employeeSearch')) ?></label>
            <input id="employee-search" type="search" dir="auto" name="search" maxlength="150" autocomplete="off" value="<?= esc($employeePage['term'] ?? '', 'attr') ?>">
        </div>
        <button type="submit" class="button secondary"><?= esc(lang('Finance.search')) ?></button>
        <?php if ($searchRef || !empty($employeePage['expired'])): ?>
            <a href="<?= esc($directoryUrl, 'attr') ?>" class="button secondary"><?= esc(lang('Studio.clear')) ?></a>
        <?php endif ?>
    </form>
    <section class="record-panel" aria-label="<?= esc($title, 'attr') ?>">
        <?php if (!empty($employeePage['expired'])): ?>
            <p class="money-warning" role="alert"><?= esc(lang('Finance.employeeSearchExpired')) ?></p>
        <?php elseif (!$employeePage['employees']): ?>
            <p role="status"><?= esc(lang($searchRef ? 'Finance.employeeNoMatch' : 'Finance.noEmployees')) ?></p>
        <?php endif ?>
        <?php foreach ($employeePage['employees'] ?? [] as $employee): ?>
            <?php $id = (int) $employee['employee_id']; ?>
            <div class="analysis-section-heading">
                <div class="min-w-0 break-words" id="employee-<?= $id ?>">
                    <strong><bdi><?= esc($employee['display_name']) ?></bdi></strong>
                    <bdi dir="ltr"><?= esc($employee['reference_code']) ?></bdi>
                </div>
                <form class="money-export-actions" method="post" action="<?= site_url('finance/employees/' . $id . '/status') ?>">
                    <?= csrf_field() ?>
                    <?= view('components/studio_context') ?>
                    <input type="hidden" name="record_revision" value="<?= esc($employee['record_revision'], 'attr') ?>">
                    <input type="hidden" name="page" value="<?= $page ?>">
                    <?php if ($searchRef): ?><input type="hidden" name="search_ref" value="<?= esc($searchRef, 'attr') ?>"><?php endif ?>
                    <input type="hidden" name="is_active" value="<?= $employee['is_active'] ? '0' : '1' ?>">
                    <span><?= esc(lang($employee['is_active'] ? 'Finance.active' : 'Finance.employeeInactive')) ?></span>
                    <button type="submit" class="button secondary" aria-labelledby="employee-action-<?= $id ?> employee-<?= $id ?>">
                        <span id="employee-action-<?= $id ?>"><?= esc(lang($employee['is_active'] ? 'Finance.deactivateEmployee' : 'Finance.reactivateEmployee')) ?></span>
                    </button>
                </form>
            </div>
        <?php endforeach ?>
        <?php if ($page > 1 || !empty($employeePage['more'])): ?>
            <nav class="money-export-actions" aria-label="<?= esc(lang('Finance.employeePages'), 'attr') ?>">
                <?php if ($page > 1): ?><a class="button secondary" href="<?= esc($pageUrl($page - 1), 'attr') ?>"><?= esc(lang('Finance.previous')) ?></a><?php endif ?>
                <span aria-current="page"><?= esc(lang('Studio.pageNumber', ['page' => $page])) ?></span>
                <?php if ($employeePage['more']): ?><a class="button secondary" href="<?= esc($pageUrl($page + 1), 'attr') ?>"><?= esc(lang('Finance.next')) ?></a><?php endif ?>
            </nav>
        <?php endif ?>
    </section>
    <?php endif ?>
</div>
<?= $this->endSection() ?>
