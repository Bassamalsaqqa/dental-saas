<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php
$url = static fn(array $change = [], string $suffix = ''): string =>
    site_url('finance/statements' . $suffix) . '?' . http_build_query(array_replace($filters, $change));
?>
<div class="money-workspace analysis-workspace">
    <header class="money-heading">
        <div><h1><?= esc($title) ?></h1></div>
        <?php if ($receive): ?>
            <a class="button secondary" href="<?= esc($url(['task' => null, 'page' => $page]), 'attr') ?>"><?= esc(lang('Finance.receiveFullHistory')) ?></a>
        <?php elseif ($account): ?>
            <div class="money-export-actions" data-statement-context>
                <a class="button secondary" href="<?= esc($url([], '/print'), 'attr') ?>"><?= esc(lang('Studio.printPage')) ?></a>
                <?php if ($can_export_statement): ?>
                    <a class="button secondary" href="<?= esc($url([], '/export'), 'attr') ?>"><?= esc(lang('Finance.exportCsv')) ?></a>
                <?php endif ?>
            </div>
        <?php endif ?>
    </header>
    <?php if (!$receive): ?><?= view('components/studio_workflow_navigation', ['teamEarnings'=>!empty($teamEarnings),'workflowArea' => 'money']) ?><?php endif ?>
    <?php if ($notice = session()->getFlashdata('salary_reselect')): ?>
        <p class="form-notice form-notice--error" role="alert"><?= esc($notice) ?></p>
    <?php endif ?>
    <?php if ($receive): ?>
        <?= view('finance/partials/receive_payment', $this->getData() + ['url' => $url]) ?>
    <?php else: ?>
    <form class="analysis-period statement-filters" method="get" action="<?= site_url('finance/statements') ?>">
        <div class="form-field">
            <label for="statement-kind"><?= esc(lang('Finance.statementAccountType')) ?></label>
            <select id="statement-kind" name="kind">
                <?php foreach (['patient' => 'Patient', 'supplier' => 'Supplier'] + (!empty($teamEarnings) ? ['provider' => 'Provider', 'salary' => 'Salary'] : []) + ($has_employee_statements ? ['employee' => 'Employee'] : []) as $value => $label): ?>
                    <option value="<?= $value ?>" <?= $value === $kind ? 'selected' : '' ?>><?= esc(lang('Finance.statement' . $label)) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="form-field statement-account-field">
            <label for="statement-account"><?= esc(lang('Finance.statementChooseAccount')) ?></label>
            <select id="statement-account" name="account" data-studio-remote-picker
                data-url="<?= esc(site_url('finance/statements?lookup=accounts'), 'attr') ?>"
                data-picker-fields="kind start_date end_date" data-picker-salary-keys data-clear-on-search
                data-placeholder="<?= esc(lang($kind === 'patient' ? 'Finance.statementSearch' : 'Finance.statementSearchName'), 'attr') ?>"
                data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>"
                data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
                data-search-empty="<?= esc(lang('Finance.statementNoAccounts'), 'attr') ?>"
                data-search-failed="<?= esc(lang('Studio.listFailed'), 'attr') ?>">
                <option value=""><?= esc(lang('Finance.statementChooseAccount')) ?></option>
                <?php if ($account): ?>
                    <option selected value="<?= esc($filters['account'], 'attr') ?>"><?= esc($account['name'] . ' · ' . ($account['code'] ?? '#' . $account['id'])) ?></option>
                <?php endif ?>
            </select>
            <noscript><label for="statement-q"><?= esc(lang('Finance.statementSearchName')) ?></label>
                <input id="statement-q" name="q" type="search" maxlength="100" value="<?= esc($q, 'attr') ?>"></noscript>
        </div>
        <?php foreach (['start_date' => [$start, 'startDate'], 'end_date' => [$end, 'endDate']] as $name => [$value, $label]): ?>
            <div class="form-field">
                <label for="<?= $name ?>"><?= esc(lang('Finance.' . $label)) ?></label>
                <input type="date" name="<?= $name ?>" id="<?= $name ?>" value="<?= esc($value, 'attr') ?>" dir="ltr">
            </div>
        <?php endforeach ?>
        <?php if ($account && $kind === 'provider' && ($statement_currencies || $statement_currency !== '')): ?>
            <div class="form-field">
                <label for="statement-currency"><?= esc(lang('Finance.currency')) ?></label>
                <select id="statement-currency" name="currency">
                    <option value=""><?= esc(lang('Finance.statementAllCurrencies')) ?></option>
                    <?php foreach (array_unique(array_filter([...$statement_currencies, $statement_currency])) as $currency): ?>
                        <option value="<?= esc($currency, 'attr') ?>" <?= $currency === $statement_currency ? 'selected' : '' ?>>
                            <?= esc($currency === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $currency) ?>
                        </option>
                    <?php endforeach ?>
                </select>
            </div>
        <?php endif ?>
        <button class="button primary" type="submit"><?= esc(lang('Finance.filter')) ?></button>
        <?php if ($start !== '' || $end !== ''): ?>
            <a data-statement-context class="button secondary" href="<?= esc($url(['start_date' => '', 'end_date' => '']), 'attr') ?>"><?= esc(lang('Finance.allHistory')) ?></a>
        <?php endif ?>
        <?php if ($account): ?>
            <a data-statement-context class="button secondary" href="<?= esc($url(['account' => '', 'currency' => '']), 'attr') ?>"><?= esc(lang('Finance.statementChooseAccount')) ?></a>
        <?php endif ?>
    </form>
    <?php if ($kind === 'patient' && !$account): ?><p class="money-context-note"><?= esc(lang('Finance.receiveInvoicePaymentHelp')) ?></p><?php endif ?>
    <?php if ($kind === 'provider'): ?><p class="money-context-note"><?= esc(lang('Finance.providerStatementScope')) ?> <a href="<?= base_url('finance/payouts') ?>"><?= esc(lang('Studio.providerBalances')) ?></a></p><?php endif ?>
    <?php endif ?>
    <?php if ($account): ?>
        <?php if (!$receive): ?>
        <?= view('finance/partials/statement_results', array_merge($this->getData(), [
            'rows' => $statement['rows'],
            'interactive' => true,
            'events' => $statement['events'],
            'statement_return' => 'finance/statements?' . http_build_query(array_replace($filters, ['q' => '', 'page' => $page, 'event_page' => $event_page])),
        ])) ?>
        <?php endif ?>
        <?php if ($page > 1 || $statement['rows_count'] > $page * $page_size): ?>
            <nav class="money-export-actions" aria-label="<?= esc(lang('Studio.pageSize'), 'attr') ?>">
                <?php if ($page > 1): ?><a class="button secondary" href="<?= esc($url(['event_page' => $event_page, 'page' => $page - 1]), 'attr') ?>"><?= esc(lang('Finance.previous')) ?></a><?php endif ?>
                <?php if ($statement['rows_count'] > $page * $page_size): ?><a class="button secondary" href="<?= esc($url(['event_page' => $event_page, 'page' => $page + 1]), 'attr') ?>"><?= esc(lang('Finance.next')) ?></a><?php endif ?>
            </nav>
        <?php endif ?>
        <?php if (!$receive && ($event_page > 1 || $statement['events_count'] > $event_page * $page_size)): ?>
            <nav class="money-export-actions" aria-label="<?= esc(lang('Finance.statementEvents'), 'attr') ?>">
                <?php if ($event_page > 1): ?><a class="button secondary" href="<?= esc($url(['event_page' => $event_page - 1, 'page' => $page]) . '#statement-events', 'attr') ?>"><?= esc(lang('Finance.previous')) ?></a><?php endif ?>
                <?php if ($statement['events_count'] > $event_page * $page_size): ?><a class="button secondary" href="<?= esc($url(['event_page' => $event_page + 1, 'page' => $page]) . '#statement-events', 'attr') ?>"><?= esc(lang('Finance.next')) ?></a><?php endif ?>
            </nav>
        <?php endif ?>
    <?php else: ?>
        <section class="record-panel" data-account-directory>
            <?php if ($kind === 'employee' && $can_manage_employees): ?>
                <a class="button secondary" href="<?= site_url('finance/employees') ?>"><?= esc(lang('Finance.employees')) ?></a>
            <?php endif; ?>
            <section>
            <h3 class="section-heading"><?= esc(lang('Finance.browseAccounts')) ?></h3>
            <?php if (!$accounts): ?><p><?= esc(lang('Finance.statementNoAccounts')) ?></p><?php endif ?>
            <?php if ($accounts): ?>
                <ul class="statement-directory">
                    <?php foreach ($accounts as $entry): ?>
                        <li>
                            <a href="<?= esc($url(['account' => $entry['key'] ?? (int) $entry['id']]), 'attr') ?>">
                                <bdi><?= esc($entry['name']) ?></bdi>
                                <?php if (isset($entry['code'])): ?><bdi dir="ltr"><?= esc($entry['code']) ?></bdi><?php endif ?>
                            </a>
                        </li>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>
            <?php if ($account_page > 1 || $has_more_accounts): ?>
                <nav class="money-export-actions" aria-label="<?= esc(lang('Finance.statementChooseAccount'), 'attr') ?>">
                    <?php if ($account_page > 1): ?><a class="button secondary" href="<?= esc($url(['account_page' => $account_page - 1]), 'attr') ?>"><?= esc(lang('Finance.previous')) ?></a><?php endif ?>
                    <?php if ($has_more_accounts): ?><a class="button secondary" href="<?= esc($url(['account_page' => $account_page + 1]), 'attr') ?>"><?= esc(lang('Finance.next')) ?></a><?php endif ?>
                </nav>
            <?php endif ?>
            </section>
            <?php if ($kind === 'salary'): ?><p><?= esc(lang('Finance.statementSalaryHistory')) ?></p><?php endif ?>
        </section>
    <?php endif ?>
</div>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-patient-picker.js') ?>?v=<?= esc(asset_version('assets/js/studio-patient-picker.js')) ?>" defer></script>
<script>
const statementAccount = document.getElementById('statement-account');
document.getElementById('statement-kind')?.addEventListener('change', () => {
    statementAccount.options.length = 1;
    statementAccount.dispatchEvent(new Event('change'));
    const search = document.getElementById('statement-account-search');
    if (search) {
        search.placeholder = document.getElementById('statement-kind').value === 'patient'
            ? <?= json_encode(lang('Finance.statementSearch'), JSON_HEX_TAG) ?>
            : <?= json_encode(lang('Finance.statementSearchName'), JSON_HEX_TAG) ?>;
        search.focus();
    }
});
if (statementAccount?.closest('[data-receive-payment]')) {
    document.addEventListener('DOMContentLoaded', () => {
        const search = document.getElementById('statement-account-search');
        const directory = document.querySelector('[data-account-directory]');
        if (!search || !directory) return;
        if (document.activeElement === document.body) {
            statementAccount.form.dataset.studioAutofocus = '1';
            search.focus();
            delete statementAccount.form.dataset.studioAutofocus;
        }
        const syncDirectory = () => { directory.hidden = search.getAttribute('aria-expanded') === 'true' || !!search.value.trim(); };
        new MutationObserver(syncDirectory).observe(search, {attributes: true, attributeFilter: ['aria-expanded']});
        search.addEventListener('input', syncDirectory);
        statementAccount.addEventListener('change', () => queueMicrotask(syncDirectory));
    });
}
statementAccount?.addEventListener('change', () => {
    if (!statementAccount.closest('[data-receive-payment]')) {
        document.querySelectorAll('[data-statement-context], .analysis-workspace .analysis-period ~ *').forEach(node => node.remove());
        document.getElementById('statement-currency')?.closest('.form-field')?.remove();
    }
    // A patient choice clears pending search validity in the picker's change handler.
    const selected = statementAccount.value;
    if (selected) queueMicrotask(() => {
        if (statementAccount.value === selected) statementAccount.form.requestSubmit();
    });
});
</script>
<?= $this->endSection() ?>
