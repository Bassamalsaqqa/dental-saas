
<?php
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
$metrics = [];
$breakdowns = [];
$comparisonLabels = [
    'new_patients' => 'newPatients',
    'examinations_this_period' => 'examinations',
    'appointments_this_period' => 'appointments',
];
if ($activeReportType === 'overview') {
    if ($validReport && $canSeeFinance) {
        $metrics[] = [$tf('moneyReceived'), formatCurrency($summary['revenue_this_period']),
            $tf('balanceAsOf', ['date'=>formatDate($filters['end_date'])]) . ' · ' . formatCurrency($summary['total_revenue'])];
        $breakdowns[] = [$tf('moneyReceived'), $reports['charts']['monthly_revenue'], 'month', 'total_amount', true, 'overview_finance_transactions'];
        $comparisonLabels['revenue_this_period'] = 'revenue';
    }
    $metrics[] = [$tm('totalPatients'), $reportCount($summary['total_patients'] ?? 0), $tm('new') . ' ' . $reportCount($summary['new_patients'] ?? 0)];
    $metrics[] = [$tm('examinations'), $reportCount($summary['examinations_this_period'] ?? 0), $tm('totalLower') . ' ' . $reportCount($summary['total_examinations'] ?? 0)];
    $metrics[] = [$tm('appointments'), $reportCount($summary['appointments_this_period'] ?? 0), $tm('totalLower') . ' ' . $reportCount($summary['total_appointments'] ?? 0)];
    $breakdowns[] = [$tm('examinations'), $reports['charts']['examination_types'] ?? [], 'examination_type', 'count', false, 'overview_examinations'];
    $breakdowns[] = [$tm('appointments'), $reports['charts']['appointment_status'] ?? [], 'status', 'count', false, 'overview_appointments'];
} elseif ($activeReportType === 'patients') {
    $metrics = [
        [$tm('registeredDuringPeriod'), $reportCount($reports['new_vs_returning']['new'] ?? 0), ''],
        [$tm('registeredBeforePeriod'), $reportCount($reports['new_vs_returning']['returning'] ?? 0), ''],
    ];
    if ($canSeeFinance) {
        $metrics[] = [$tm('patientsWithBalance'), $reportCount($reports['financial_snapshot']['patients_with_balance'] ?? 0), ''];
    }
    $breakdowns[] = [$tm('patientMixTitle'), $reports['gender_distribution'] ?? [], 'gender', 'count', false, ''];
} else {
    $plural = $activeReportType;
    $metrics = [
        [$tm($plural === 'treatments' ? 'reportTreatments' : $plural), $reportCount($detail_tables[0]['row_count'] ?? 0), $filters['period_label']],
        [$tm('type'), $reportCount(count($reports[substr($plural, 0, -1) . '_types'] ?? [])), ''],
        [$tm('patientScope'), !empty($filters['patient_id']) ? $tm('patientScoped') : $tm('allPatients'), ''],
    ];
}
if($activeReportType==='examinations')$breakdowns=[[$tm('clinicalMixTitle'),$reports['examination_types']??[],'examination_type','count',false,''],[$tm('monthsTracked'),$reports['monthly_examinations']??[],'month','count',false,'']];
elseif(in_array($activeReportType,['appointments','treatments'],true)) $breakdowns=[[$tm('statusBreakdownTitle'),$reports['status_distribution']??[],'status','count',false,''],[$tm('typeBreakdownTitle'),$reports[$activeReportType==='appointments'?'appointment_types':'treatment_types']??[],$activeReportType==='appointments'?'appointment_type':'treatment_type','count',false,'']];
// Keep translations tied to their fields. A procedure key can also be a name or a note.
$reportValues = [];
foreach (['scheduled','confirmed','arrived','ready','in_chair','checkout','cancelled','no_show'] as $key) {
    $reportValues['status'][$key] = lang('Studio.' . $key);
}
$reportValues['status'] += [
    'completed'=>$tm('completed'), 'pending'=>$tm('pending'), 'planned'=>$tm('planned'),
    'in_progress'=>$tm('inProgress'), 'on_hold'=>$tm('onHold'),
];
foreach (['male'=>'patientMale','female'=>'patientFemale','other'=>'patientOther'] as $key => $label) {
    $reportValues['gender'][$key] = lang('UI.' . $label);
}
foreach (['initial','periodic','emergency','follow_up'] as $key) {
    $reportValues['examination_type'][$key] = lang('Examination.type_' . $key);
}
foreach (['consultation','treatment','follow_up','emergency','cleaning','checkup'] as $key) {
    $reportValues['appointment_type'][$key] = lang('Studio.type_' . $key);
}
if ($activeReportType === 'treatments') {
    $reportValues['status'] = lang('Treatment.status_values') + $reportValues['status'];
    $reportValues['treatment_type'] = lang('Treatment.procedures') + [
        'cleaning' => lang('UI.treatCleaning'), 'extraction' => lang('UI.treatExtraction'),
        'filling' => lang('UI.treatFilling'), 'root_canal' => lang('UI.treatRootCanal'),
        'orthodontic' => lang('UI.treatOrthodontic'), 'implant' => lang('UI.treatImplant'),
    ] + \App\Libraries\TreatmentCatalog::all();
}
if ($canSeeFinance && $activeReportType === 'overview') {
    $reportValues['payment_method'] = ['cash'=>$tm('cash'), 'card'=>$tm('card'), 'other'=>$tm('other')];
    $reportValues['payment_status'] = ['paid'=>$tm('paid'), 'partial'=>$tm('partial')] + $reportValues['status'];
}
$filterLabel = static function (string $field, string $value) use ($reportValues): string {
    $key = str_ends_with($field, '_status') ? 'status' : $field;
    return $reportValues[$key][$value] ?? ucfirst(str_replace('_', ' ', $value));
};
if($activeReportType==='examinations')$metrics[]=[$tm('monthsTracked'),$reportCount(count($reports['monthly_examinations']??[])),''];
elseif(in_array($activeReportType,['appointments','treatments'],true))$metrics[]=[$tm('statuses'),$reportCount(count($reports['status_distribution']??[])),''];
$money = static fn($value, $key) => is_numeric($value) && preg_match('/amount|balance|total|share|paid/i', (string) $key)
    ? formatCurrency($value) : (string) $value;
$specific = match ($activeReportType) {
    'examinations' => [['examination_type', 'examinationType', array_column($reports['examination_types'] ?? [], 'examination_type')]],
    'appointments' => [
        ['appointment_status', 'appointmentStatus', $report_statuses],
        ['appointment_type', 'appointmentType', array_column($reports['appointment_types'] ?? [], 'appointment_type')],
    ],
    'treatments' => [
        ['treatment_status', 'treatmentStatus', $report_statuses],
        ['treatment_type', 'treatmentType', array_column($reports['treatment_types'] ?? [], 'treatment_type')],
    ],
    default => [],
};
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
$advanced = $filters['date_mode'] === 'custom';
if ($activeReportType === 'overview') {
    $appliedFilters['compare_mode'] = $filters['compare_mode'];
    $advanced = $advanced || $filters['compare_mode'] !== 'none';
} elseif (isset($filters['patient_id'])) {
    $appliedFilters['patient_id'] = $filters['patient_id'];
    $advanced = true;
}
$printScope = [];
if (($appliedFilters['compare_mode'] ?? 'none') === 'previous_period') {
    $printScope[$tm('compareMode')] = $tm('previousPeriodLabel');
}
if ($validReport && $activeReportType !== 'overview') {
    $patientLabel = $tm('allPatients');
    if (isset($appliedFilters['patient_id'])) {
        $patientId = $appliedFilters['patient_id'];
        $patientLabel = lang('Studio.patientNumber', ['id'=>$patientId]);
        foreach ($report_patients ?? [] as $patient) {
            if ((int) $patient['id'] !== $patientId) continue;
            $name = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
            $patientLabel = ($name !== '' ? $name . ' · ' : '') . ($patient['patient_number'] ?? $patientLabel);
            break;
        }
    }
    $printScope[$tm('patientScope')] = $patientLabel;
}
foreach ($specific as [$field, $label]) {
    if (($filters[$field] ?? '') !== '') {
        $appliedFilters[$field] = $filters[$field];
        $printScope[$tm($label)] = $filterLabel($field, $filters[$field]);
        $advanced = true;
    }
}
?>
<div class="reports-workspace">
<header class="record-heading">
    <div>
        <h1><?= esc($tm('reportsAnalyticsTitle')) ?></h1>
        <p><strong><?= esc($tm($isLegacyFinance ? 'reportFinance' : $workspaceCards[$activeReportType][0])) ?></strong><?php if ($validReport): ?> · <?= esc($filters['period_label']) ?><?php endif ?></p>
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
        if ($type !== 'overview' && isset($appliedFilters['patient_id'])) $query['patient_id'] = $appliedFilters['patient_id'];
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
        <a href="<?= esc(base_url('finance/reports' . $financeQuery), 'attr') ?>">
            <?= $studioIcon('wallet') ?><span><?= esc(lang('Studio.financialAnalysis')) ?></span>
        </a>
    <?php endif ?>
</nav>
<?php if ($validReport): ?>
<section class="reports-summary" aria-label="<?= esc($tm('summaryStatistics'),'attr') ?>"><?php foreach($metrics as [$label,$value,$context]): ?><div><strong><?= esc($value) ?></strong><span><?= esc($label) ?></span><?php if($context!==''): ?><small><?= esc($context) ?></small><?php endif; ?></div><?php endforeach; ?></section>
<?php endif ?>
<form class="form-section report-filters" method="get" action="<?= esc(current_url(), 'attr') ?>" id="report-filters">
<input type="hidden" name="report_type" value="<?= esc($isLegacyFinance ? 'finance' : $activeReportType, 'attr') ?>">
<input type="hidden" name="date_mode" value="<?= esc($filters['date_mode'], 'attr') ?>">
<div class="form-field">
    <label for="dateRange"><?= esc($tm('quickRange')) ?></label>
    <select id="dateRange" name="date_range">
        <option value="" <?= $filters['date_mode'] === 'custom' ? 'selected' : '' ?>><?= esc($tm('customDates')) ?></option>
        <?php foreach (['7'=>'last7Days', '30'=>'last30Days', '90'=>'last90Days', '365'=>'lastYear'] as $value => $label): ?>
            <option value="<?= $value ?>" <?= $filters['date_mode'] === 'relative' && $filters['date_range'] === (string) $value ? 'selected' : '' ?>>
                <?= esc($tm($label)) ?>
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
<div class="form-field report-patient-filter"><label for="patientFilter"><?= esc($tm('patientOptional')) ?></label><select id="patientFilter" name="patient_id" data-studio-patient-picker data-url="<?= base_url('api/search/patients') ?>" data-placeholder="<?= esc($tm('searchPatientsPlaceholder'),'attr') ?>" data-search-empty="<?= esc(lang('Studio.searchEmpty'),'attr') ?>" data-search-loading="<?= esc(lang('Studio.loadingList'),'attr') ?>" data-search-failed="<?= esc(lang('Studio.searchFail'),'attr') ?>"><option value=""><?= esc($tm('allPatients')) ?></option><?php foreach($report_patients??[] as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= (int)($filters['patient_id']??0)===(int)$patient['id']?'selected':'' ?>><?= esc(trim(($patient['first_name']??'').' '.($patient['last_name']??'')).' · '.($patient['patient_number']??$patient['id']).' · '.($patient['phone']??'')) ?></option><?php endforeach; ?><?php if(!empty($filters['patient_id'])&&!in_array((int)$filters['patient_id'],array_map(static fn($p)=>(int)$p['id'],$report_patients??[]),true)): ?><option value="<?= (int)$filters['patient_id'] ?>" selected><?= esc($filters['patient_id'] === -1 ? $tm('reportPatientRequired') : lang('Studio.patientNumber',['id'=>$filters['patient_id']])) ?></option><?php endif; ?></select></div>
<?php
foreach ($specific as [$name, $label, $options]):
    // Grouped rows omit the selected option when a filter has no matches.
    $selected = (string) ($filters[$name] ?? '');
    if ($selected !== '' && !in_array($selected, $options, true)) $options[] = $selected;
?>
    <div class="form-field">
        <label for="report-<?= $name ?>"><?= esc($tm($label)) ?></label>
        <select name="<?= $name ?>" id="report-<?= $name ?>">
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
<?php if ($filters['patient_id'] === -1): ?>
    <p class="form-notice form-notice--error" role="alert"><?= esc($tm('reportPatientRequired')) ?></p>
<?php endif ?>
</details>
<footer class="reports-filter-actions"><button type="submit" class="button primary"><?= esc($tm('applyFilters')) ?></button></footer></form>
<?php if (!$validReport): ?></div><?php return; endif ?>
<?php if($activeReportType==='overview'&&!empty($reports['comparison']['summary'])):$cmp=$reports['comparison']['summary']; ?><section class="record-panel"><header><h2><?= esc($reports['comparison']['label']??$tm('previousPeriodComparison')) ?></h2></header><table class="studio-grid report-comparison" data-grid-widths="34,22,22,22"><thead><tr><th scope="col"><?= esc($tm('type')) ?></th><th scope="col"><?= esc($tm('current')) ?></th><th scope="col"><?= esc($tm('previous')) ?></th><th scope="col"><?= esc(lang('Studio.reportDifference')) ?></th></tr></thead><tbody><?php foreach($comparisonLabels as $key=>$label):$current=(float)($summary[$key]??0);$previous=$cmp[$key]??null;$delta=$previous===null?null:$current-$previous;$format=static fn($v)=>$v===null?'—':($key==='revenue_this_period'?formatCurrency($v):number_format($v)); ?><tr><th scope="row"><?= esc($key==='revenue_this_period'?lang('Finance.moneyReceived'):$tm($label)) ?></th><td><?= esc($format($current)) ?></td><td><?= esc($format($previous)) ?></td><td><?= esc(($delta>0?'+':'').$format($delta)) ?></td></tr><?php endforeach; ?></tbody></table></section><?php endif; ?>
<div class="report-breakdowns"><?php foreach($breakdowns as [$heading,$rows,$labelKey,$valueKey,$currency,$target]): ?><section class="record-panel report-breakdown"><header><h2><?= esc($heading) ?></h2></header><?php if(!$rows): ?><p class="report-empty"><?= esc($tm('noBreakdownAvailable')) ?></p><?php else:$peak=max(1,...array_map(static fn($row)=>abs((float)($row[$valueKey]??$row['amount']??0)),$rows)); ?><div class="report-series" tabindex="0" role="region" aria-label="<?= esc($heading,'attr') ?>"><?php foreach($rows as $row):$label=(string)($row[$labelKey]??$tm('unknown'));$value=(float)($row[$valueKey]??$row['amount']??0);$display=$reportValues[$labelKey][$label]??$label; ?><<?= $target?'button type="button" data-report-drill="'.esc($target,'attr').'" data-query="'.esc(strtolower($label),'attr').'"':'div' ?> class="report-series-row"><span><?= esc($display) ?></span><strong dir="ltr"><?= esc($currency?formatCurrency($value):number_format($value)) ?></strong><span class="report-bar" aria-hidden="true"><span style="width:<?= round(abs($value)/$peak*100,2) ?>%"></span></span></<?= $target?'button':'div' ?>><?php endforeach; ?></div><?php endif; ?></section><?php endforeach; ?></div>
<?php if($activeReportType==='patients' && $canSeeFinance):$snapshot=$reports['financial_snapshot']??[]; ?><section class="record-panel"><header class="report-detail-heading"><h2><?= esc($tm('patientBalanceTitle')) ?></h2></header><dl class="workspace-counts"><?php foreach(['balance_due_total'=>'balanceDue','open_invoices'=>'outstandingInvoices','patients_with_balance'=>'patientsWithBalance','overdue_balance_total'=>'overdueBalance'] as $key=>$label): ?><div><dt><?= esc($tm($label)) ?></dt><dd><?= esc(str_contains($key,'total')?(isset($snapshot[$key])?formatCurrency($snapshot[$key]):lang('Finance.historicalBalanceUnavailable')):number_format($snapshot[$key]??0)) ?></dd></div><?php endforeach; ?></dl><?php if(!empty($snapshot['unknown_count'])): ?><p class="money-warning"><?= esc(lang('Finance.historicalBalanceEvidenceGap')) ?></p><?php endif; ?><?php if(!empty($reports['top_balance_patients'])): ?><table class="studio-grid" data-grid-widths="40,20,20,20"><thead><tr><?php foreach(['patient','outstandingInvoices','daysPastDue','balanceDue'] as $label): ?><th scope="col"><?= esc($tm($label)) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($reports['top_balance_patients'] as $row): ?><tr data-href="<?= esc($row['row_href']??'','attr') ?>"><td><?php if(!empty($row['row_href'])): ?><a href="<?= esc($row['row_href'],'attr') ?>"><?= esc($row['full_name']??'') ?></a><?php else: ?><?= esc($row['full_name']??'') ?><?php endif; ?></td><td><?= (int)($row['open_invoices']??0) ?></td><td><?= (int)($row['max_days_past_due']??0) ?></td><td><?= esc(formatCurrency($row['balance_due']??0)) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section><?php endif; ?>
<?php if($detail_tables): ?><section class="record-panel report-records"><header><h2><?= esc($tm('reportData')) ?></h2></header><div class="report-detail-navigation"><?php foreach($detail_tables as $index=>$table): ?><button type="button" class="button <?= $index===0?'primary':'secondary' ?>" data-report-table="<?= esc($table['id'],'attr') ?>" aria-pressed="<?= $index===0?'true':'false' ?>"><?= esc($table['title']) ?><span><?= (int)($table['row_count']??0) ?></span></button><?php endforeach; ?></div><div class="report-drill-notice" hidden><p data-report-drill-label></p><button type="button" class="button secondary" data-report-clear><?= esc($tm('clear')) ?></button></div>
<?php foreach($detail_tables as $index=>$table): ?><section class="report-detail-panel" data-panel="<?= esc($table['id'],'attr') ?>" <?= $index===0?'':'hidden' ?>><header class="report-detail-heading"><h3><?= esc($table['title']) ?></h3><div class="report-table-controls"><label><?= esc($tf('search')) ?><input type="search" data-report-search placeholder="<?= esc($tm('searchRowsPlaceholder'),'attr') ?>"></label><label><?= esc($tm('rows')) ?><select data-report-size><?php include APPPATH.'Views/components/page_sizes.php'; ?></select></label></div></header>
<p class="report-print-context" data-report-print-context></p>
<p class="report-feedback" role="status" aria-live="polite" hidden></p><table class="studio-grid report-detail-table" data-grid-widths="<?= esc(implode(',',array_map(static fn($column)=>preg_match('/patient|notes|description/i',$column['key']??'')?'26':(preg_match('/^id$/',$column['key']??'')?'9':'18'),$table['columns']??[])),'attr') ?>"><thead><tr><?php foreach($table['columns']??[] as $column): ?><th scope="col" aria-sort="none" data-key="<?= esc($column['key'],'attr') ?>"><button type="button" class="report-sort" data-sort="<?= esc($column['key'],'attr') ?>"><?= esc($column['label']??$column['key']) ?></button></th><?php endforeach; ?></tr></thead><tbody><?php foreach(($table['rows']??[]) as $row): ?><tr data-href="<?= esc($row['row_href']??'','attr') ?>"><?php foreach($table['columns']??[] as $columnIndex=>$column):$raw=$row[$column['key']]??'';$value=$reportValues[$column['key']][(string)$raw]??$money($raw,$column['key']); ?><td><?php if($columnIndex===0&&!empty($row['row_href'])): ?><a href="<?= esc($row['row_href'],'attr') ?>"><?= esc($value) ?></a><?php else: ?><span><?= esc($value) ?></span><?php endif; ?></td><?php endforeach; ?></tr><?php endforeach; ?><?php if(empty($table['rows'])): ?><tr><td colspan="<?= count($table['columns']??[]) ?>"><?= esc($tm('noRowsForPeriod')) ?></td></tr><?php endif; ?></tbody></table><footer class="report-pagination"><p data-report-page-info><?= esc($tm('showing')).' '.(empty($table['rows'])?'0':'1').'–'.count($table['rows']).' '.esc($tm('of')).' '.(int)($table['row_count']??0).' '.esc($tm('rows')) ?></p><div><button type="button" class="button secondary" data-report-prev disabled><?= esc($tm('previous')) ?></button><span data-report-page><?= esc($tm('page')) ?> 1 <?= esc($tm('of')) ?> <?= max(1,(int)ceil($table['row_count']/100)) ?></span><button type="button" class="button secondary" data-report-next <?= (int)($table['row_count']??0)>count($table['rows'])?'':'disabled' ?>><?= esc($tm('next')) ?></button></div></footer></section><?php endforeach; ?></section><?php endif; ?>
<script type="application/json" id="reports-ui-config"><?= json_encode([
    'valueLabels' => $reportValues,
    'detailUrl' => base_url('reports/detail-data'),
    'exportUrl' => base_url('reports/export'),
    'filters' => $appliedFilters,
    'currency' => ['symbol' => settings()->getCurrencySymbol(), 'position' => settings()->get('currency_position', 'after')],
    'labels' => [
        'failed' => $tm('failedLoadRowsRetry'),
        'empty' => $tm('noRowsMatchFilters'),
        'showing' => $tm('showing'),
        'of' => $tm('of'),
        'rows' => $tm('rows'),
        'page' => $tm('page'),
        'loading' => lang('Studio.loadingList'),
        'search' => $tf('search'),
        'drill' => $tm('drillthroughPrefix'),
        'ascending' => lang('Studio.sortAscending'),
        'descending' => lang('Studio.sortDescending'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
</div>
