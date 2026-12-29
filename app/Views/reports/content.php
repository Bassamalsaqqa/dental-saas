
<?php
use App\Libraries\ReportOptions;

$tm = static fn(string $key, array $params = []) => lang('TenantMisc.' . $key, $params);
$tf = static fn(string $key, array $params = []) => lang('Finance.' . $key, $params);
if (!empty($reportUnavailable)): ?>
    <h1><?= esc($tm('reportsAnalyticsTitle')) ?></h1>
    <section class="form-notice form-notice--error" role="alert">
        <p><?= esc($tm('reportLoadFailed')) ?></p>
        <a class="button secondary" href="<?= esc((string) current_url(true), 'attr') ?>"><?= esc(lang('Studio.retry')) ?></a>
    </section>
    <?php return;
endif;
include APPPATH.'Views/layouts/partials/studio_icons.php';
include APPPATH.'Views/layouts/partials/view_permissions.php';
$workspaceCards = [
    'overview' => ['reportOverview', 'report'],
    'patients' => ['reportPatients', 'people'],
    'examinations' => ['reportExaminations', 'chart'],
    'appointments' => ['reportAppointments', 'calendar'],
    'treatments' => ['reportTreatments', 'tooth'],
];
$activeReportType = $filters['report_type'];
$validReport = !$filters['filter_error'];
$canSeeFinance = !empty($can_access_finance_reports);
$isLegacyFinance = !empty($legacy_finance);
$reportCount=static fn($value)=>number_format((int)$value);
$summary=$reports['summary']??[];
$reportPeriod = static function (string $from, string $to) use ($tm): void { ?>
    <span><?= esc($tm('from')) ?> <bdi dir="ltr"><?= esc(formatDate($from)) ?></bdi></span>
    <span><?= esc($tm('to')) ?> <bdi dir="ltr"><?= esc(formatDate($to)) ?></bdi></span>
<?php };
$cutoffDate = $validReport ? "\u{2066}" . formatDate($filters['end_date']) . "\u{2069}" : '';
$metrics = [];
$breakdowns = [];
$comparisonLabels = [
    'new_patients' => 'newPatients',
    'examinations_this_period' => 'examinations',
    'appointments_this_period' => 'appointments',
];
if ($activeReportType === 'overview') {
    if ($validReport && $canSeeFinance) {
        $scope = $reports['receipt_scope'];
        $revenueLabel = $scope['label'];
        $receiptUnitKnown = !empty($scope['currency']) && $scope['currency'] !== 'UNKNOWN';
        $amount = static fn($value) => !$receiptUnitKnown || $value === null
            ? $tf('providerCurrencyUnavailable') : formatCurrency($value);
        $metrics[] = [$revenueLabel . ' · ' . $tf('selectedPeriod'), $amount($summary['revenue_this_period']),
            lang('Reports.through', ['date'=>$cutoffDate]), $amount($summary['total_revenue'])];
        $breakdowns[] = [$revenueLabel, $reports['charts']['monthly_revenue'], 'month', 'total_amount', true, 'overview_finance_transactions'];
        $comparisonLabels['revenue_this_period'] = 'revenue';
    }
    $metrics[] = [$tm('newPatients'), $reportCount($summary['new_patients'] ?? 0),
        $tm('totalPatients') . ' · ' . lang('Reports.allDates'), $reportCount($summary['total_patients'] ?? 0)];
    foreach (['examinations', 'appointments'] as $activity) {
        $metrics[] = [lang('Reports.' . $activity . '_this_period'), $reportCount($summary[$activity . '_this_period'] ?? 0),
            lang('Reports.allDates'), $reportCount($summary['total_' . $activity] ?? 0)];
    }
    $breakdowns[] = [$tm('examinations'), $reports['charts']['examination_types'] ?? [], 'examination_type', 'count', false, 'overview_examinations'];
    $breakdowns[] = [$tm('appointments'), $reports['charts']['appointment_status'] ?? [], 'status', 'count', false, 'overview_appointments'];
} elseif ($activeReportType === 'patients') {
    $metrics = [
        [$tm('registeredDuringPeriod'), $reportCount($reports['new_vs_returning']['new'] ?? 0), ''],
        [$tm('registeredBeforePeriod'), $reportCount($reports['new_vs_returning']['returning'] ?? 0), ''],
    ];
    if ($validReport && $canSeeFinance) {
        $asOf = $tf('balanceAsOf', ['date'=>$cutoffDate]);
        $metrics[] = [$tm('patientsWithBalance'), $reportCount($reports['financial_snapshot']['patients_with_balance'] ?? 0), $asOf];
    }
    $breakdowns[] = [$tm('patientMixTitle'), $reports['gender_distribution'] ?? [], 'gender', 'count', false, ''];
} else {
    $plural = $activeReportType;
    $metrics = [
        [$tm($plural === 'treatments' ? 'reportTreatments' : $plural), $reportCount($detail_tables[0]['row_count'] ?? 0), lang('Reports.period')],
        [$tm('type'), $reportCount(count($reports[substr($plural, 0, -1) . '_types'] ?? [])), ''],
        [$tm('patientScope'), !empty($filters['patient_id']) ? $tm('patientScoped') : $tm('allPatients'), ''],
    ];
}
if($activeReportType==='examinations')$breakdowns=[[$tm('clinicalMixTitle'),$reports['examination_types']??[],'examination_type','count',false,''], [lang('Reports.wholeMonths'),$reports['monthly_examinations']??[],'month','count',false,'']];
elseif(in_array($activeReportType,['appointments','treatments'],true)) $breakdowns=[[$tm('statusBreakdownTitle'),$reports['status_distribution']??[],'status','count',false,''],[$tm('typeBreakdownTitle'),$reports[$activeReportType==='appointments'?'appointment_types':'treatment_types']??[],$activeReportType==='appointments'?'appointment_type':'treatment_type','count',false,'']];
// Keep translations tied to their fields. A procedure key can also be a name or a note.
$reportValues = ReportOptions::labels($activeReportType);
foreach (['male'=>'patientMale','female'=>'patientFemale','other'=>'patientOther'] as $key => $label) {
    $reportValues['gender'][$key] = lang('UI.' . $label);
}
if ($canSeeFinance && $activeReportType === 'overview') {
    foreach (['cash'=>'cash', 'card'=>'card', 'bank_transfer'=>'bankTransfer', 'check'=>'check',
        'insurance'=>'insurance', 'other'=>'other'] as $key => $label) {
        $reportValues['payment_method'][$key] = $tm($label);
    }
    foreach (['paid','pending','partial','overdue','cancelled'] as $key) {
        $reportValues['payment_status'][$key] = $key === 'cancelled' ? lang('Studio.cancelled') : $tf($key);
    }
}
$filterLabel = static function (string $field, string $value) use ($reportValues): string {
    $key = str_ends_with($field, '_status') ? 'status' : $field;
    return $reportValues[$key][$value] ?? ucfirst(str_replace('_', ' ', $value));
};
if($activeReportType==='examinations')$metrics[]=[$tm('monthsTracked'),$reportCount(count($reports['monthly_examinations']??[])),''];
elseif(in_array($activeReportType,['appointments','treatments'],true))$metrics[]=[$tm('statuses'),$reportCount(count($reports['status_distribution']??[])),''];
$money = static fn($value, $key) => is_numeric($value) && preg_match('/amount|balance|total|share|paid/i', (string) $key)
    ? formatCurrency($value) : (string) $value;
$specific = ReportOptions::fields($activeReportType);
// A selected inactive patient or a patient outside the initial list must remain identifiable.
$patients = array_column($report_patients ?? [], null, 'id');
if (isset($report_patient)) $patients[$report_patient['id']] = $report_patient;
// Replay the rendered period, even after midnight.
$periodQuery = [
    'date_mode' => 'custom',
    'date_range' => $filters['date_range'],
    'custom_from' => $filters['start_date'],
    'custom_to' => $filters['end_date'],
];
$appliedFilters = ['report_type'=>$activeReportType] + $periodQuery;
$financeQuery = $validReport ? '?' . http_build_query([
    'start_date' => $filters['start_date'], 'end_date' => $filters['end_date'],
]) : '';
$advanced = !$validReport || $filters['date_mode'] === 'custom';
if ($activeReportType === 'overview') {
    $appliedFilters['compare_mode'] = $filters['compare_mode'];
    $advanced = $advanced || $filters['compare_mode'] !== 'none';
} elseif (isset($filters['patient_id'])) {
    $appliedFilters['patient_id'] = $filters['patient_id'];
    $advanced = true;
}
$printScope = $validReport ? ReportOptions::scope($filters, $report_patient ?? null, $reportValues) : [];
foreach ($specific as $field => [$label]) {
    if (($filters[$field] ?? '') !== '') {
        $appliedFilters[$field] = $filters[$field];
        $advanced = true;
    }
}
?>
<div class="reports-workspace">
<header class="record-heading">
    <div>
        <h1><?= esc($tm('reportsAnalyticsTitle')) ?></h1>
        <p class="report-period">
            <strong><?= esc($tm($isLegacyFinance ? 'reportFinance' : $workspaceCards[$activeReportType][0])) ?></strong>
            <?php if ($validReport) $reportPeriod($filters['start_date'], $filters['end_date']); ?>
        </p>
        <?php if ($validReport && $printScope): ?>
            <dl class="report-print-scope">
                <?php foreach ($printScope as $label => $value): ?>
                    <div><dt><?= esc($label) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
                <?php endforeach ?>
            </dl>
        <?php endif ?>
    </div>
    <?php if ($validReport): ?>
    <div class="reports-actions">
        <button type="button" class="button secondary" data-report-print>
            <?= $studioIcon('print') ?><?= esc(lang('Studio.platformPrintPage')) ?>
        </button>
        <?php if (!empty($can_export_reports)): ?>
            <div class="workspace-action-menu">
                <button type="button" class="button secondary" popovertarget="report-exports">
                    <?= $studioIcon('export') ?><?= esc($tm('exportReportTitle')) ?>
                </button>
                <nav id="report-exports" popover="auto" data-studio-menu-panel aria-label="<?= esc($tm('exportReportTitle'), 'attr') ?>">
                    <p><?= esc($tm($activeReportType === 'overview' ? 'exportSummaryScope' : 'exportRowsScope')) ?></p>
                    <button type="button" data-report-export="pdf"><?= esc($tm('exportHtml')) ?></button>
                    <button type="button" data-report-export="excel"><?= esc($tm('exportCsv')) ?></button>
                </nav>
            </div>
        <?php endif ?>
    </div>
    <?php endif ?>
</header>
<nav class="reports-navigation" aria-label="<?= esc($tm('reportWorkspaceChooser'),'attr') ?>">
    <?php foreach ($workspaceCards as $type => [$label, $icon]):
        $query = ['report_type'=>$type] + ($validReport ? $periodQuery : []);
        if ($validReport && $type !== 'overview' && isset($appliedFilters['patient_id'])) $query['patient_id'] = $appliedFilters['patient_id'];
    ?>
        <?php if (!$isLegacyFinance && $activeReportType === $type): ?>
            <span aria-current="page"><?= $studioIcon($icon) ?><span><?= esc($tm($label)) ?></span></span>
        <?php else: ?>
            <a href="<?= esc(current_url() . '?' . http_build_query($query), 'attr') ?>">
                <?= $studioIcon($icon) ?><span><?= esc($tm($label)) ?></span>
            </a>
        <?php endif ?>
    <?php endforeach ?>
    <?php if ($canSeeFinance && $v4Can('finance', 'reports')): ?>
        <?php if ($v4Can('finance', 'view')): ?>
            <a href="<?= esc(base_url('finance') . '#money-receipts-title', 'attr') ?>">
                <?= $studioIcon('receipt') ?><span><?= esc(lang('Reports.todayDrawer')) ?></span>
            </a>
        <?php endif ?>
        <a href="<?= esc(base_url('finance/reports' . $financeQuery), 'attr') ?>">
            <?= $studioIcon('wallet') ?><span><?= esc(lang('Studio.financialAnalysis')) ?></span>
        </a>
    <?php endif ?>
</nav>
<form class="form-section report-filters" method="get" action="<?= esc(current_url(), 'attr') ?>" id="report-filters">
<input type="hidden" name="report_type" value="<?= esc($isLegacyFinance ? 'finance' : $activeReportType, 'attr') ?>">
<input type="hidden" name="date_mode" value="<?= esc($filters['date_mode'], 'attr') ?>">
<div class="form-field">
    <label for="dateRange"><?= esc($tm('quickRange')) ?></label>
    <select id="dateRange" name="date_range">
        <option value="" <?= $filters['date_mode'] === 'custom' ? 'selected' : '' ?>><?= esc($tm('customDates')) ?></option>
        <?php foreach ([
            '1'=>lang('ReportNavigation.today'), '7'=>$tm('last7Days'),
            'month'=>lang('ReportNavigation.month'), '30'=>$tm('last30Days'),
            '90'=>$tm('last90Days'), '365'=>$tm('lastYear'),
        ] as $value => $label): ?>
            <option value="<?= $value ?>" <?= $filters['date_mode'] === 'relative' && $filters['date_range'] === (string) $value ? 'selected' : '' ?>>
                <?= esc($label) ?>
            </option>
        <?php endforeach ?>
    </select>
</div>
<details class="report-options" <?= $advanced ? 'open' : '' ?>>
<summary><?= esc($tm('moreFilters')) ?></summary>
<div class="report-filter-grid">
<?php foreach (['custom_from'=>'from', 'custom_to'=>'to'] as $name=>$label):
    $date = $filters[$name === 'custom_from' ? 'start_date' : 'end_date'];
?>
    <div class="form-field">
        <label for="report-<?= $name ?>"><?= esc($tm($label)) ?></label>
        <input type="date" id="report-<?= $name ?>" name="<?= $name ?>" dir="ltr" value="<?= esc($date ?? '', 'attr') ?>"
               <?= $filters['date_mode'] === 'custom' ? 'required' : '' ?>
               <?= !$date ? 'aria-invalid="true" aria-describedby="report-period-error"' : '' ?>>
    </div>
<?php endforeach ?>
<?php if ($activeReportType === 'overview' && !$isLegacyFinance): ?>
<div class="form-field"><label for="compareMode"><?= esc($tm('compareMode')) ?></label><select id="compareMode" name="compare_mode"><?php foreach(['none'=>'noComparison','previous_period'=>'previousPeriodComparison'] as $value=>$label): ?><option value="<?= $value ?>" <?= ($filters['compare_mode']??'none')===$value?'selected':'' ?>><?= esc($tm($label)) ?></option><?php endforeach; ?></select></div>
<?php elseif (!$isLegacyFinance): ?>
<div class="form-field report-patient-filter">
    <label for="patientFilter"><?= esc($tm('patientOptional')) ?></label>
    <select id="patientFilter" name="patient_id"
        <?php if ($can_search_patients): ?>
            data-studio-patient-picker data-url="<?= esc(base_url('api/search/patients'), 'attr') ?>"
            data-show-patient-code data-no-phone="<?= esc(lang('UI.patientNoPhone'), 'attr') ?>"
        <?php elseif ($patients): ?>
            data-studio-local-picker data-page-size="10"
        <?php endif ?>
        data-placeholder="<?= esc($tm('searchPatientsPlaceholder'), 'attr') ?>"
        data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>"
        data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
        data-search-failed="<?= esc(lang('Studio.searchFail'), 'attr') ?>">
        <option value=""><?= esc($tm('allPatients')) ?></option>
        <?php foreach ($patients as $patient): ?>
            <option value="<?= (int) $patient['id'] ?>" <?= $filters['patient_id'] === (int) $patient['id'] ? 'selected' : '' ?>><?= esc(ReportOptions::patient($patient) . (!empty($patient['phone']) ? ' · ' . $patient['phone'] : '')) ?></option>
        <?php endforeach ?>
        <?php if (isset($filters['patient_id']) && !isset($patients[$filters['patient_id']])): ?>
            <option value="<?= (int) $filters['patient_id'] ?>" selected><?= esc($filters['patient_id'] === -1
                ? $tm('reportPatientRequired') : lang('Studio.patientNumber', ['id'=>$filters['patient_id']])) ?></option>
        <?php endif ?>
    </select>
</div>
<?php
foreach ($specific as $name => [$label, $options]):
    $selected = (string) ($filters[$name] ?? '');
    $invalidField = in_array($name, $filters['invalid_fields'], true);
?>
    <div class="form-field">
        <label for="report-<?= $name ?>"><?= esc($tm($label)) ?></label>
        <select name="<?= $name ?>" id="report-<?= $name ?>" <?= $invalidField ? 'aria-invalid="true" aria-describedby="report-filter-error"' : '' ?>>
            <?php if ($invalidField): ?>
                <option value="invalid" selected><?= esc(lang('Reports.chooseAgain')) ?></option>
            <?php endif ?>
            <option value=""><?= esc($tm(str_ends_with($name, '_status') ? 'allStatuses' : 'allTypes')) ?></option>
            <?php foreach ($options as $value):
                $value = (string) $value;
                if ($value === '') continue;
            ?>
                <option value="<?= esc($value, 'attr') ?>" <?= $selected === $value ? 'selected' : '' ?>>
                    <?= esc($filterLabel($name, $value)) ?>
                </option>
            <?php endforeach ?>
        </select>
    </div>
<?php endforeach; endif ?>
</div>
<p class="form-notice form-notice--error" id="report-period-error" role="alert" <?= $filters['valid_period'] ? 'hidden' : '' ?>><?= esc($tm('reportDatesRequired')) ?></p>
<?php if ($filters['filter_error'] === 'Reports.invalid' || $filters['invalid_fields']): ?>
    <p id="report-filter-error" class="form-notice form-notice--error" role="alert"><?= esc(lang('Reports.invalid')) ?></p>
<?php endif ?>
<?php if ($filters['patient_id'] === -1): ?>
    <p class="form-notice form-notice--error" role="alert"><?= esc($tm('reportPatientRequired')) ?></p>
<?php endif ?>
</details>
<footer class="reports-filter-actions"><button type="submit" class="button primary"><?= esc($tm('applyFilters')) ?></button></footer></form>
<?php if ($validReport): ?>
<?php if ($activeReportType === 'overview' && $canSeeFinance): ?>
    <p class="money-context-note"><?= esc(lang('FinanceDay.scope')) ?></p>
<?php endif ?>
<?php if ($activeReportType === 'overview' && $canSeeFinance && $scope['excluded'] > 0): ?>
    <p class="form-notice" role="status"><?= esc($scope['notice']) ?></p>
<?php endif ?>
<section class="reports-summary" aria-label="<?= esc($tm('summaryStatistics'),'attr') ?>">
    <?php foreach ($metrics as $metric): [$label, $value, $context] = $metric; ?>
        <div>
            <strong><?= esc($value) ?></strong><span><?= esc($label) ?></span>
            <?php if ($context !== ''): ?>
                <small><?= esc($context) ?><?php if (isset($metric[3])): ?> <bdi dir="ltr"><?= esc($metric[3]) ?></bdi><?php endif ?></small>
            <?php endif ?>
        </div>
    <?php endforeach ?>
</section>
<?php endif ?>
<?php if (!$validReport): ?></div><?php return; endif ?>
<?php if ($activeReportType === 'overview' && !empty($reports['comparison']['summary'])): ?>
<section class="record-panel">
    <header>
        <h2><?= esc($tm('previousPeriodComparison')) ?></h2>
        <p class="report-period"><?php $reportPeriod($filters['compare_start_date'], $filters['compare_end_date']); ?></p>
    </header>
    <table class="studio-grid report-comparison" data-grid-widths="34,22,22,22">
        <thead><tr>
            <th scope="col"><?= esc($tm('type')) ?></th><th scope="col"><?= esc($tm('current')) ?></th>
            <th scope="col"><?= esc($tm('previous')) ?></th><th scope="col"><?= esc(lang('Studio.reportDifference')) ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($comparisonLabels as $key => $label):
            $receipts = $key === 'revenue_this_period';
            $canCompareUnit = !$receipts || $receiptUnitKnown;
            $current = $canCompareUnit ? ($summary[$key] ?? null) : null;
            $previous = $canCompareUnit ? ($reports['comparison']['summary'][$key] ?? null) : null;
            $delta = $current === null || $previous === null || ($receipts && $scope['excluded_period'] > 0)
                ? null : $current - $previous;
            $format = static fn($value) => $value === null ? '—' : ($receipts ? formatCurrency($value) : number_format($value));
        ?>
            <tr>
                <th scope="row"><?= esc($receipts ? $revenueLabel : $tm($label)) ?></th>
                <td><?= esc($format($current)) ?></td><td><?= esc($format($previous)) ?></td>
                <td><?= esc(($delta > 0 ? '+' : '') . $format($delta)) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</section>
<?php endif ?>
<div class="report-breakdowns">
<?php $pointIndex = 0; foreach ($breakdowns as [$heading,$rows,$labelKey,$valueKey,$currency,$target]): ?>
    <section class="record-panel report-breakdown">
        <header><h2><?= esc($heading) ?></h2></header>
        <?php if ($labelKey === 'month' && !$currency): ?>
            <p><?= esc(lang('Reports.trendHelp')) ?></p>
        <?php endif ?>
        <?php if (!$rows): ?>
            <p class="report-empty"><?= esc($tm('noBreakdownAvailable')) ?></p>
        <?php else:
            // Bar length encodes magnitude only. A missing observation is never zero.
            $peak = max(1, ...array_map(static fn($row) => is_numeric($row[$valueKey] ?? null) ? abs((float) $row[$valueKey]) : 0, $rows));
            $hasNegative = $currency && $receiptUnitKnown && array_filter($rows, static fn($row) =>
                is_numeric($row[$valueKey] ?? null) && (float) $row[$valueKey] < 0);
            $unit = lang(!$currency ? 'Reports.seriesCount' : ($hasNegative ? 'Reports.seriesAmount' : 'Reports.amountOnly'));
            if ($currency && $receiptUnitKnown) $unit .= ' · ' . $scope['currency'];
        ?>
            <p class="series-legend"><?= esc($unit) ?></p>
            <div class="report-series" tabindex="0" role="region" aria-label="<?= esc($heading,'attr') ?>">
                <table class="report-points" aria-label="<?= esc($heading, 'attr') ?>">
                    <thead class="sr-only"><tr>
                        <th scope="col"><?= esc($heading) ?></th>
                        <th scope="col"><?= esc($unit) ?></th>
                    </tr></thead>
                    <tbody>
            <?php foreach ($rows as $row):
                $pointId = 'report-value-' . ++$pointIndex;
                $label = (string) ($row[$labelKey] ?? '');
                $known = (!$currency || $receiptUnitKnown) && is_numeric($row[$valueKey] ?? null);
                $value = $known ? (float) $row[$valueKey] : null;
                $display = $reportValues[$labelKey][$label] ?? ($label !== '' ? $label : $tm('unknown'));
                $query = $labelKey === 'month' ? ($row['month_key'] ?? '') : $label;
                $drill = $target && $query !== '';
            ?>
                <tr>
                    <th scope="row">
                        <?php if ($drill): ?>
                            <button type="button" class="report-series-row" aria-describedby="<?= $pointId ?>" aria-pressed="false"
                                    data-report-drill="<?= esc($target,'attr') ?>" data-query="<?= esc($query,'attr') ?>">
                                <span><?= esc($display) ?></span>
                            </button>
                        <?php else: ?>
                            <span class="report-series-row"><?= esc($display) ?></span>
                        <?php endif ?>
                        <?php if ($known): ?>
                            <span class="report-bar<?= $value < 0 ? ' negative' : '' ?>" aria-hidden="true">
                                <span style="width:<?= round(abs($value)/$peak*100,2) ?>%"></span>
                            </span>
                        <?php endif ?>
                    </th>
                    <td id="<?= $pointId ?>">
                        <?php if ($known): ?>
                            <strong dir="ltr"><?= esc($currency ? $amount($row[$valueKey]) : number_format($value)) ?></strong>
                        <?php else: ?>
                            <?= esc($currency && !$receiptUnitKnown ? $tf('providerCurrencyUnavailable') : $tm('unknown')) ?>
                        <?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        <?php endif ?>
    </section>
<?php endforeach ?>
</div>
<?php if($activeReportType==='patients' && $canSeeFinance):$snapshot=$reports['financial_snapshot']??[]; ?><section class="record-panel"><header class="report-detail-heading"><h2><?= esc($tm('patientBalanceTitle')) ?></h2><p><?= esc($asOf) ?></p></header><dl class="workspace-counts"><?php foreach(['balance_due_total'=>'balanceDue','open_invoices'=>'outstandingInvoices','patients_with_balance'=>'patientsWithBalance','overdue_balance_total'=>'overdueBalance'] as $key=>$label): ?><div><dt><?= esc($tm($label)) ?></dt><dd><?= esc(str_contains($key,'total')?(isset($snapshot[$key])?formatCurrency($snapshot[$key]):lang('Finance.historicalBalanceUnavailable')):number_format($snapshot[$key]??0)) ?></dd></div><?php endforeach; ?></dl><?php if(!empty($snapshot['unknown_count'])): ?><p class="money-warning"><?= esc(lang('Finance.historicalBalanceEvidenceGap')) ?></p><?php endif; ?><?php if(!empty($reports['top_balance_patients'])): ?><table data-stack-records class="studio-grid" data-grid-widths="40,20,20,20"><thead><tr><?php foreach(['patient','outstandingInvoices','daysPastDue','balanceDue'] as $label): ?><th scope="col"><?= esc($tm($label)) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($reports['top_balance_patients'] as $row): ?><tr data-href="<?= esc($row['row_href']??'','attr') ?>"><td><?php if(!empty($row['row_href'])): ?><a href="<?= esc($row['row_href'],'attr') ?>" target="_blank" rel="noopener" title="<?= esc(lang('ReportNavigation.open'), 'attr') ?>"><?= esc($row['full_name']??'') ?></a><?php else: ?><?= esc($row['full_name']??'') ?><?php endif; ?></td><td><?= (int)($row['open_invoices']??0) ?></td><td><?= (int)($row['max_days_past_due']??0) ?></td><td><?= esc(formatCurrency($row['balance_due']??0)) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section><?php endif; ?>
<?php if($detail_tables): ?><section class="record-panel report-records"><header>
    <h2><?= esc($tm('reportData')) ?></h2>
    <p><?= esc(lang('ReportNavigation.scope')) ?></p>
</header><div class="report-detail-navigation"><?php foreach($detail_tables as $index=>$table): ?><button type="button" class="button <?= $index===0?'primary':'secondary' ?>" data-report-table="<?= esc($table['id'],'attr') ?>" aria-pressed="<?= $index===0?'true':'false' ?>"><?= esc($table['title']) ?><span><?= (int)($table['row_count']??0) ?></span></button><?php endforeach; ?></div><div class="report-drill-notice" hidden><p data-report-drill-label></p><button type="button" class="button secondary" data-report-clear><?= esc(lang('ReportNavigation.clearGroup')) ?></button></div>
<?php foreach($detail_tables as $index=>$table): ?><section class="report-detail-panel" data-panel="<?= esc($table['id'],'attr') ?>" <?= $index===0?'':'hidden' ?>><header class="report-detail-heading"><h3 tabindex="-1"><?= esc($table['title']) ?></h3><div class="report-table-controls"><label><?= esc($tf('search')) ?><input type="search" dir="auto" autocomplete="off" data-report-search placeholder="<?= esc($tm('searchRowsPlaceholder'),'attr') ?>"></label><label><?= esc($tm('rows')) ?><select data-report-size><?php include APPPATH.'Views/components/page_sizes.php'; ?></select></label></div></header>
<p class="report-feedback" role="status" aria-live="polite" hidden></p>
<p class="report-print-context" data-report-print-context></p>
<button type="button" class="button secondary" data-report-retry hidden><?= esc(lang('Studio.retry')) ?></button>
<p class="report-sort-label"><?= esc(lang('Reports.sortFields')) ?></p>
<table data-stack-records class="studio-grid report-detail-table" data-grid-widths="<?= esc(implode(',',array_map(static fn($column)=>preg_match('/patient|notes|description/i',$column['key']??'')?'26':(preg_match('/^id$/',$column['key']??'')?'9':'18'),$table['columns']??[])),'attr') ?>"><thead><tr><?php foreach($table['columns']??[] as $column): ?><th scope="col" aria-sort="none" data-key="<?= esc($column['key'],'attr') ?>"><button type="button" class="report-sort" data-sort="<?= esc($column['key'],'attr') ?>"><?= esc($column['label']??$column['key']) ?></button></th><?php endforeach; ?></tr></thead><tbody><?php foreach(($table['rows']??[]) as $row): ?><tr data-href="<?= esc($row['row_href']??'','attr') ?>"><?php foreach($table['columns']??[] as $columnIndex=>$column):$raw=$row[$column['key']]??'';$value=$reportValues[$column['key']][(string)$raw]??$money($raw,$column['key']); ?><td><?php if($columnIndex===0&&!empty($row['row_href'])): ?><a href="<?= esc($row['row_href'],'attr') ?>" target="_blank" rel="noopener" title="<?= esc(lang('ReportNavigation.open'), 'attr') ?>"><?= esc($value !== '' ? $value : lang('ReportNavigation.open')) ?><?php if ($value !== ''): ?><span class="sr-only"> · <?= esc(lang('ReportNavigation.open')) ?></span><?php endif ?></a><?php else: ?><span dir="<?= preg_match('/^[^\p{L}]*[0-9]/u', (string)$value) ? 'ltr' : 'auto' ?>"><?= esc(trim((string)$value) === '' ? $tm('unknown') : $value) ?></span><?php endif; ?></td><?php endforeach; ?></tr><?php endforeach; ?><?php if(empty($table['rows'])): ?><tr><td colspan="<?= count($table['columns']??[]) ?>"><?= esc($tm('noRowsForPeriod')) ?></td></tr><?php endif; ?></tbody></table><footer class="report-pagination"><p data-report-page-info><?= esc($tm('showing')).' '.(empty($table['rows'])?'0':'1').'–'.count($table['rows']).' '.esc($tm('of')).' '.(int)($table['row_count']??0).' '.esc($tm('rows')) ?></p><div><button type="button" class="button secondary" data-report-prev disabled><?= esc($tm('previous')) ?></button><span data-report-page><?= esc($tm('page')) ?> 1 <?= esc($tm('of')) ?> <?= max(1,(int)ceil($table['row_count']/100)) ?></span><button type="button" class="button secondary" data-report-next <?= (int)($table['row_count']??0)>count($table['rows'])?'':'disabled' ?>><?= esc($tm('next')) ?></button></div></footer></section><?php endforeach; ?></section><?php endif; ?>
<section id="report-access" class="form-notice form-notice--error" hidden
    data-session="<?= esc(lang('Studio.commandSession'), 'attr') ?>"
    data-disabled="<?= esc(lang('Studio.commandAccountDisabled'), 'attr') ?>"
    data-context="<?= esc(lang('Reports.contextChanged'), 'attr') ?>"
    data-forbidden="<?= esc(lang('Studio.commandForbidden'), 'attr') ?>">
    <p role="alert" tabindex="-1"><?= esc(lang('Studio.requestDenied')) ?></p>
    <a class="button secondary" href="<?= esc(base_url('reports'), 'attr') ?>"><?= esc(lang('Reports.reopen')) ?></a>
</section>
<script type="application/json" id="reports-ui-config"><?= json_encode([
    'valueLabels' => $reportValues,
    'verifyUrl' => base_url('reports?verify_context=1'),
    'finance' => $canSeeFinance,
    'patients' => !empty($can_search_patients),
    'detailUrl' => base_url('reports/detail-data'),
    'exportUrl' => base_url('reports/export'),
    'filters' => $appliedFilters,
    'currency' => ['symbol' => settings()->getCurrencySymbol(), 'position' => settings()->get('currency_position', 'after')],
    'labels' => [
        'open' => lang('ReportNavigation.open'),
        'retry' => lang('Studio.retry'),
        'verifyFailed' => lang('Reports.verifyFailed'),
        'printCheck' => lang('Reports.printCheck'),
        'failed' => $tm('failedLoadRowsRetry'),
        'empty' => $tm('noRowsMatchFilters'),
        'showing' => $tm('showing'),
        'of' => $tm('of'),
        'rows' => $tm('rows'),
        'page' => $tm('page'),
        'loading' => lang('Studio.loadingList'),
        'search' => $tf('search'),
        'drill' => $tm('drillthroughPrefix'),
        'unavailable' => $tm('unknown'),
        'ascending' => lang('Studio.sortAscending'),
        'descending' => lang('Studio.sortDescending'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
</div>
