<?php
use App\Services\ProviderCurrencySummary;
use App\Services\FinanceCashReadService;

$detail ??= '';
$billing = $detail === 'billed';
$canExport = ($can_export_finance ?? false) === true && has_permission('finance','export');
$detailLabel = $billing ? 'billedThisPeriod' : (FinanceCashReadService::DETAILS[$detail] ?? 'externalCashEvents');
$exportFilters = $billing ? ['include_all_events'=>'0'] : [
    'include_all_events'=>'1', 'event_q'=>$event_query ?? '', 'event_direction'=>$event_direction ?? '',
];
if ($detail !== '') $exportFilters['detail'] = $detail;
$detailUrl = static fn(string $key, ?string $month = null) => base_url('finance/reports?' . http_build_query([
    'start_date'=>$month ? max($start_date, $month . '-01') : $start_date,
    'end_date'=>$month ? min($end_date, (new DateTimeImmutable($month . '-01'))->format('Y-m-t')) : $end_date,
    'detail'=>$key,
])) . '#analysis-events';

helper('asset');
$canViewFinance = has_permission('finance','view');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$currencyCode = $reporting_currency ?? 'UNKNOWN';
$money = static fn($amount) => $amount === null || $currencyCode === 'UNKNOWN'
    ? lang('Finance.historicalBalanceUnavailable')
    : ProviderCurrencySummary::native($amount, $currencyCode);
$owner = $owner_summary ?? [];
$movement = $treasury_movement ?? [];
$closing = $treasury_closing ?? [];
$liquidityLabels = $liquidity_account_labels ?? [];
$buckets = ['current'=>'currentBucket', 'days_1_30'=>'days1To30', 'days_31_60'=>'days31To60',
    'days_61_90'=>'days61To90', 'days_91_plus'=>'days91Plus'];
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-money.css') ?>?v=<?= esc(asset_version('assets/css/studio-money.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="money-workspace analysis-workspace">
<header class="money-heading">
    <div>
        <h1><?= esc(lang('Studio.financialAnalysis')) ?></h1>
    </div>
    <div class="money-export-actions">
        <?php if ($canExport): ?>
            <form id="analysis-export" method="post" action="<?= esc(base_url('finance/export'), 'attr') ?>">
                <?= csrf_field() ?>
                <?= view('components/studio_context') ?>
                <?php foreach (['export_request'=>bin2hex(random_bytes(16)), 'format'=>'csv', 'start_date'=>$start_date,
                    'end_date'=>$end_date] + $exportFilters as $field=>$value): ?>
                    <input type="hidden" name="<?= esc($field, 'attr') ?>" value="<?= esc($value, 'attr') ?>">
                <?php endforeach ?>
                <button class="button secondary" type="submit"><?= esc(lang('Finance.exportCsv')) ?></button>
            </form>
        <?php endif ?>
        <button class="button secondary" type="button" data-analysis-print>
            <?= $studioIcon('print') ?><?= esc(lang('Studio.printPage')) ?>
        </button>
    </div>
</header>
<?= view('components/studio_workflow_navigation', ['workflowArea'=>'insights','can_access_finance_reports'=>true]) ?>
<form class="analysis-period" method="get" action="<?= base_url('finance/reports') ?>">
    <?php foreach (['start_date'=>'startDate', 'end_date'=>'endDate'] as $name=>$label): ?>
        <div class="form-field">
            <label for="analysis-<?= $name ?>"><?= esc(lang('Finance.' . $label)) ?></label>
            <input type="date" name="<?= $name ?>" id="analysis-<?= $name ?>" value="<?= esc($$name,'attr') ?>" required dir="ltr">
        </div>
    <?php endforeach ?>
    <?php foreach (['detail'=>$detail, 'event_direction'=>$event_direction ?? '', 'event_q'=>$event_query ?? '', 'event_size'=>$event_size ?? 100] as $key=>$option): ?>
        <?php if ($option !== '' && $option !== 100): ?>
            <input type="hidden" name="<?= $key ?>" value="<?= esc($option, 'attr') ?>">
        <?php endif ?>
    <?php endforeach ?>
    <button class="button primary" type="submit"><?= esc(lang('Finance.filter')) ?></button>
    <a class="button secondary" href="<?= base_url('finance/reports') ?>"><?= esc(lang('Finance.reset')) ?></a>
</form>
<?php
$periodUrl = base_url('finance/reports?' . http_build_query(['start_date' => $start_date, 'end_date' => $end_date]));
$periodLabel = formatDate($start_date) . ' · ' . formatDate($end_date);
$clinicOwes = $owner['clinic_owes_by_currency'] ?? null;
$clinicOwesLabel = $money(null);
if ($clinicOwes !== null) {
    $amounts = [];
    foreach ($clinicOwes as $code => $balance) {
        $amounts[] = \App\Services\ProviderCurrencySummary::native($balance, $code);
    }
    $clinicOwesLabel = implode(' / ', $amounts);
}
?>
<section class="money-partner-summary">
    <?php foreach ([
        'movement' => [
            ['moneyReceived', $owner['money_in'] ?? null, $periodUrl . '&event_direction=in#analysis-events', ''],
            ['moneyPaid', $owner['money_out'] ?? null, $periodUrl . '&event_direction=out#analysis-events', ''],
        ],
        'balances' => [
            ['recordedFunds', $closing['total_liquid_funds'] ?? null, '#analysis-treasury', 'cash'],
            ['patientsOwe', $owner['customers_owe_us'] ?? null, '#analysis-ar', 'balances'],
            ['clinicOwes', $owner['we_owe_others'] ?? null, '#analysis-balances', 'balances'],
        ],
    ] as $group => $items): ?>
    <h2 id="summary-<?= $group ?>">
        <?= esc(lang($group === 'movement' ? 'Finance.treasuryMovementTitle' : 'Finance.balancesAsOf')) ?>
        <bdi dir="ltr"><?= esc($group === 'movement' ? $periodLabel : formatDate($end_date)) ?></bdi>
    </h2>
    <dl aria-labelledby="summary-<?= $group ?>">
        <?php foreach ($items as [$label, $amount, $href, $target]): ?>
            <div>
                <dt>
                    <a class="button secondary" href="<?= esc($href, 'attr') ?>" <?= $target !== '' ? 'data-analysis-target="' . esc($target, 'attr') . '"' : '' ?>><?= esc(lang('Finance.' . $label)) ?></a>
                </dt>
                <dd dir="ltr"><?= esc($label === 'clinicOwes' ? $clinicOwesLabel : $money($amount)) ?></dd>
            </div>
        <?php endforeach; ?>
    </dl>
    <?php endforeach ?>
</section>
<nav class="analysis-task-navigation" aria-label="<?= esc(lang('Studio.financialAnalysis'), 'attr') ?>">
    <?php foreach (['cash'=>'analysisCashQuestion','balances'=>'analysisBalancesQuestion','events'=>'analysisEventsQuestion'] as $key=>$label): ?>
        <a href="#analysis-<?= $key ?>" data-analysis-target="<?= $key ?>"><?= esc(lang('Studio.' . $label)) ?></a>
    <?php endforeach ?>
</nav>
<section id="analysis-cash" data-analysis-panel="cash" class="analysis-panel">
    <header class="analysis-question">
        <h2><?= esc(lang('Studio.analysisCashQuestion')) ?></h2>
        <p><a class="analysis-detail" href="<?= esc($detailUrl('billed'), 'attr') ?>"><?= esc(lang('Finance.billedThisPeriod')) ?></a> · <strong><bdi><?= esc($money($owner['billed'] ?? null)) ?></bdi></strong></p>
    </header>
    <section class="record-panel analysis-cash-breakdown">
        <h3><?= esc(lang('Finance.clinicCashSummaryTitle')) ?></h3>
        <dl>
            <?php foreach (FinanceCashReadService::DETAILS as $key=>$label): ?>
                <?php
                if ($key === 'voided_receipts' && $stats[$key] === 0.0) continue;
                $value = $key === 'provider_paid_cash_total' && !empty($stats['provider_cash_summary']['currency_buckets'])
                    ? ProviderCurrencySummary::format($stats['provider_cash_summary'] ?? [], 'total_provider_paid_cash')
                    : $money($stats[$key] ?? null);
                ?>
                <div><dt><a class="analysis-detail" href="<?= esc($detailUrl($key), 'attr') ?>"><?= esc(lang('Finance.' . $label)) ?></a></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
            <?php endforeach ?>
        </dl>
        <p class="money-context-note"><?= esc(lang('Finance.profitCostGap')) ?></p>
    </section>
    <section id="analysis-treasury" class="record-panel">
        <header class="analysis-section-heading">
            <div>
                <h2><?= esc(lang('Finance.recordedFunds')) ?></h2>
                <p><?= esc(lang('Finance.treasuryOverviewHelp', ['date'=>formatDate($end_date)])) ?></p>
            </div>
            <?php if ($canViewFinance): ?>
                <a class="button secondary" href="<?= base_url('finance/transfers') ?>"><?= esc(lang('Finance.treasuryTransfers')) ?></a>
            <?php endif ?>
        </header>
        <table data-stack-records class="studio-grid analysis-treasury-table" data-grid-widths="26,19,18,18,19">
            <thead><tr>
                <?php foreach (['liquidityAccount','asOfEndDate','inflow','outflow','net'] as $key): ?>
                    <th scope="col"><?= esc(lang('Finance.' . $key)) ?></th>
                <?php endforeach ?>
            </tr></thead>
            <tbody>
                <?php foreach (['safe_cash','bank','undeposited_checks','totals'] as $account): ?>
                    <?php
                    $part = $movement[$account] ?? [];
                    $balance = $account === 'totals' ? ($closing['total_liquid_funds'] ?? null) : ($closing[$account] ?? null);
                    $accountTitle = $account === 'totals' ? lang('Finance.totalLiquidFunds')
                        : ($liquidityLabels[$account] ?? lang('Finance.liquidityAccount.' . $account));
                    ?>
                    <tr>
                        <td><strong><?= esc($accountTitle) ?></strong></td>
                        <?php foreach ([$balance, $part['in'] ?? null, $part['out'] ?? null, $part['net'] ?? null] as $value): ?>
                            <td><bdi><?= esc($money($value)) ?></bdi></td>
                        <?php endforeach ?>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
        <p class="money-context-note"><?= esc(lang('Finance.treasuryMovementHelp')) ?></p>
    </section>
    <section class="record-panel">
        <h2 id="analysis-collections-title"><?= esc(lang('Finance.monthlyCollectionsTrend')) ?></h2>
        <div class="analysis-monthly-series" role="region" tabindex="0" aria-labelledby="analysis-collections-title">
            <?php $peak = max([1, ...array_map(static fn($v) => abs((float) $v), $monthly_revenue_values ?? [])]); ?>
            <?php foreach ($monthly_revenue_labels ?? [] as $index=>$label): ?>
                <?php $value = $currencyCode === 'UNKNOWN' ? null : ($monthly_revenue_values[$index] ?? null); ?>
                <a class="analysis-detail" href="<?= esc($detailUrl('gross_collections', $monthly_periods[$index]), 'attr') ?>">
                    <span><?= esc($label) ?></span>
                    <strong><bdi><?= esc($money($value)) ?></bdi></strong>
                    <?php if ($value !== null): ?>
                        <span class="analysis-trend-track" aria-hidden="true">
                            <span style="width:<?= round(abs($value) / $peak * 100, 2) ?>%"></span>
                        </span>
                    <?php endif ?>
                </a>
            <?php endforeach ?>
            <?php if (empty($monthly_revenue_labels)): ?><p><?= esc(lang('Finance.noDataAvailable')) ?></p><?php endif ?>
        </div>
    </section>
</section>
<section id="analysis-balances" data-analysis-panel="balances" class="analysis-panel">
    <header class="analysis-question">
        <h2><?= esc(lang('Studio.analysisBalancesQuestion')) ?></h2>
        <p><?= esc(lang('Finance.ownerSummaryHelp', ['date'=>formatDate($end_date)])) ?></p>
    </header>
    <section class="record-panel analysis-cash-breakdown">
        <?php
        $providers = $owner['provider_currency_summary'] ?? [];
        $providerLabel = !empty($providers['unknown_count']) ? $money(null)
            : (empty($providers['currency_buckets']) ? $money(0) : ProviderCurrencySummary::format($providers, 'total_provider_balance'));
        ?>
        <dl>
            <div>
                <dt><?= esc(lang('Finance.expensePayables')) ?></dt>
                <dd><bdi><?= esc($money($owner['expense_payables'] ?? null)) ?></bdi></dd>
            </div>
            <div>
                <dt><?= esc(lang('Finance.providerPayables')) ?></dt>
                <dd><bdi><?= esc($providerLabel) ?></bdi></dd>
            </div>
        </dl>
        <?php if ($canViewFinance): ?>
            <a class="button secondary" href="<?= base_url('finance/payouts') ?>"><?= esc(lang('Studio.providerBalances')) ?></a>
        <?php endif ?>
    </section>
<?php foreach ([
    ['ar', $ar_aging_summary ?? [], $ar_aging_detail ?? [], 'invoice_count'],
    ['ap', $ap_aging_summary ?? [], $ap_aging_detail ?? [], 'expense_count'],
] as [$kind, $aging, $rows, $countKey]):
    $receivable = $kind === 'ar';
    $count = (int) ($aging[$countKey] ?? 0);
    $page = $aging_pages[$kind] ?? 1;
    $pageUrl = static fn(int $target): string => base_url('finance/reports?' . http_build_query([
        'start_date' => $start_date,
        'end_date' => $end_date,
        'ar_page' => $receivable ? $target : ($aging_pages['ar'] ?? 1),
        'ap_page' => $receivable ? ($aging_pages['ap'] ?? 1) : $target,
    ])) . '#analysis-balances';
    ?>
    <section id="analysis-<?= esc($kind, 'attr') ?>" class="record-panel">
        <header class="analysis-section-heading">
            <div>
                <h2><?= esc(lang($receivable ? 'Finance.accountsReceivableAging' : 'Finance.accountsPayableAging')) ?></h2>
                <p><?= esc(lang('Finance.agingPageRange', ['shown' => count($rows), 'total' => $count])) ?></p>
            </div>
            <?php if (!$receivable): ?>
                <?php if ($canViewFinance): ?><a class="button secondary" href="<?= esc(base_url('finance/payables?as_of=' . rawurlencode($end_date)), 'attr') ?>"><?= esc(lang('Studio.supplierBills')) ?></a><?php endif ?>
            <?php endif; ?>
        </header>
        <?php if (!empty($aging['unknown_count'])): ?>
            <p class="money-warning"><?= esc(lang('Finance.historicalBalanceEvidenceGap')) ?></p>
        <?php endif; ?>
        <dl class="analysis-aging">
            <?php foreach ($buckets as $key => $label): ?>
                <div><dt><a class="analysis-detail" href="<?= esc($detailUrl($key), 'attr') ?>"><?= esc(lang('Finance.' . $label)) ?></a></dt><dd><bdi><?= esc($money($aging[$key] ?? null)) ?></bdi></dd></div>
            <?php endforeach; ?>
        </dl>
        <table data-stack-records class="studio-grid analysis-aging-table" data-grid-widths="21,23,16,12,14,14">
            <thead><tr>
                <?php foreach ([$receivable ? 'invoice' : 'expense', $receivable ? 'patient' : 'vendor', 'dueDate', 'daysPastDue', 'status', 'balanceDueLabel'] as $label): ?>
                    <th scope="col"><?= esc(lang('Finance.' . $label)) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
                <?php foreach ($rows as $row):
                    $href = $canViewFinance ? workflow_context_url('finance/' . (int) $row['id']) : null;
                    $subject = $receivable
                        ? trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))
                        : ($row['supplier_name'] ?? $row['counterparty_name'] ?? '—');
                    ?>
                    <tr<?= $href ? ' data-href="' . esc($href, 'attr') . '"' : '' ?>>
                        <td>
                            <?php if ($href): ?><a href="<?= esc($href, 'attr') ?>"><?= esc($row['transaction_id']) ?></a>
                            <?php else: ?><bdi><?= esc($row['transaction_id']) ?></bdi><?php endif ?>
                        </td>
                        <td><?= esc($subject) ?><?php if ($receivable && !empty($row['patient_number'])): ?><small><?= esc($row['patient_number']) ?></small><?php endif; ?></td>
                        <td><?= esc($row['due_date'] ?? '—') ?></td>
                        <td><?= (int) $row['days_past_due'] ?></td>
                        <td><?= esc(lang('Finance.' . $buckets[$row['aging_bucket']])) ?></td>
                        <td><bdi><?= esc($money($row['balance_due'])) ?></bdi></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                    <tr><td colspan="6"><?= esc(lang(!empty($aging['unknown_count']) ? 'Finance.historicalBalanceUnavailable' : ($receivable ? 'Finance.noOutstandingInvoicesForDate' : 'Finance.noOutstandingPayablesForDate'))) ?></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        <?php if ($page > 1): ?>
            <a class="button secondary" href="<?= esc($pageUrl($page - 1), 'attr') ?>"><?= esc(lang('Finance.previous')) ?></a>
        <?php endif; ?>
        <?php if ($page * 100 < $count): ?>
            <a class="button secondary" href="<?= esc($pageUrl($page + 1), 'attr') ?>"><?= esc(lang('Finance.next')) ?></a>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
</section>
<section id="analysis-events" data-analysis-panel="events" class="analysis-panel">
    <header class="analysis-question">
        <h2><?= esc(lang($detail === '' ? 'Studio.analysisEventsQuestion' : 'Finance.' . $detailLabel)) ?></h2>
        <?php if ($detail !== ''): ?>
            <?php if ($canExport): ?>
                <button class="button secondary" type="submit" form="analysis-export"><?= esc(lang('Finance.exportCsv')) ?></button>
            <?php endif ?>
            <p><bdi><?= esc($periodLabel) ?></bdi> · <a class="analysis-detail" href="<?= esc($periodUrl . '#analysis-events', 'attr') ?>"><?= esc(lang('Finance.externalCashEvents')) ?></a></p>
        <?php endif ?>
    </header>
    <?= view('finance/partials/studio_analysis_ledger', array_merge($this->getData(), [
        'canViewFinance'=>$canViewFinance, 'liquidityLabels'=>$liquidityLabels,
    ])) ?>
</section>
<?php if (!empty($ledger_summary['undated_expense_cash'])): ?>
    <p class="money-warning"><?= esc(lang('Finance.undatedExpenseCash')) ?></p>
<?php endif ?>
<section class="money-accounting-note">
    <h3 class="section-heading"><?= esc(lang('Studio.financialContext')) ?></h3>
    <p><?= esc(lang('Finance.providerCurrencyWarning')) ?></p>
    <p><?= esc(lang('Finance.providerVoidBalanceHelp')) ?></p>
</section>
</div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-analysis.js') ?>?v=<?= esc(asset_version('assets/js/studio-analysis.js')) ?>" defer></script>
<?= $this->endSection() ?>
