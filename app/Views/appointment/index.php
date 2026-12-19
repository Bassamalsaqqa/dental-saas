<?php helper('asset');include APPPATH.'Views/layouts/partials/view_permissions.php';include APPPATH.'Views/layouts/partials/studio_icons.php';$tr=static fn(string $key,array $params=[])=>lang('Inventory.'.$key,$params); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-create-dialog.css') ?>?v=<?= esc(asset_version('assets/css/studio-create-dialog.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-directory.css') ?>?v=<?= esc(asset_version('assets/css/studio-directory.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-records.css') ?>?v=<?= esc(asset_version('assets/css/studio-records.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-care.css') ?>?v=<?= esc(asset_version('assets/css/studio-care.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $all=($view_mode??'')==='all';$stageLabels=[];foreach(['scheduled','confirmed','arrived','ready','in_chair','checkout','completed','cancelled','no_show'] as $status)$stageLabels[$status]=lang('UI.appointmentStage'.str_replace(' ','',ucwords(str_replace('_',' ',$status))));$page=(int)($pagination['current_page']??1);
if ($all) $stageLabels['recent_missed'] = lang('Studio.recentMissed');
$filters = ['view'=>$all ? 'all' : '', 'date'=>$selected_date ?? date('Y-m-d'), 'search'=>$search_term ?? '', 'status'=>$selected_status ?? ''];
$listPath = static fn(array $changes) => 'appointments?' . http_build_query(array_merge($filters, $changes), '', '&', PHP_QUERY_RFC3986);
$filterUrl = static fn(array $changes) => base_url($listPath($changes));
$listReturn = $listPath($all ? ['page'=>$page] : []);
?>
<header class="page-title-row registration-heading"><h1><?= esc(lang('Studio.day')) ?></h1><nav class="care-actions"><?php if ($v4Can('appointments', 'calendar')): ?><a class="button secondary" href="<?= base_url('appointment/calendar') ?>"><?= esc(lang('Studio.calendar')) ?></a><?php endif ?><?php if($v4Can('appointments','create')): ?><a class="button primary" data-booking-create-open href="<?= esc(workflow_context_url('appointment/create', $listReturn), 'attr') ?>"><?= $studioIcon('plus') ?><?= esc(lang('Studio.book')) ?></a><?php endif; ?></nav></header>
<?php if(session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>
<section class="care-panel"><header class="care-actions"><a class="button <?= !$all?'primary':'secondary' ?>" <?= !$all?'aria-current="page"':'' ?> href="<?= esc($filterUrl(['view'=>'','page'=>1,'status'=>$filters['status']==='recent_missed'?'':$filters['status']]),'attr') ?>"><?= esc(lang('Studio.dayboard')) ?></a><a class="button <?= $all?'primary':'secondary' ?>" <?= $all?'aria-current="page"':'' ?> href="<?= esc($filterUrl(['view'=>'all','page'=>1]),'attr') ?>"><?= esc(lang('Studio.allVisits')) ?></a></header><form method="get" action="<?= base_url('appointments') ?>" class="visit-filters <?= $all?'visit-filters--all':'' ?>"><input type="hidden" name="view" value="<?= $all?'all':'' ?>"><?php if(!$all): ?><div class="form-field"><label for="visit-date"><?= esc(lang('UI.appointmentDateRequired')) ?></label><input type="date" id="visit-date" name="date" value="<?= esc($selected_date??date('Y-m-d'),'attr') ?>"></div><?php else: ?><input type="hidden" name="date" value="<?= esc($selected_date??date('Y-m-d'),'attr') ?>"><?php endif; ?><div class="form-field"><label for="visit-search"><?= esc(lang('Studio.searchDirectory')) ?></label><input type="search" name="search" id="visit-search" value="<?= esc($search_term??'','attr') ?>"></div><div class="form-field"><label for="visit-status"><?= esc(lang('Studio.status')) ?></label><select id="visit-status" name="status"><option value=""><?= esc(lang('Studio.all')) ?></option><?php foreach($stageLabels as $value=>$label): ?><option value="<?= $value ?>" <?= ($selected_status??'')===$value?'selected':'' ?>><?= esc($label) ?></option><?php endforeach; ?></select></div><button class="button primary" type="submit"><?= esc(lang('Inventory.filter')) ?></button></form>
<?php if ($filters['search'] !== '' || $filters['status'] !== ''): ?>
<a class="button secondary" href="<?= esc($filterUrl(['search'=>'','status'=>'']), 'attr') ?>"><?= esc(lang('Studio.reset')) ?></a>
<?php endif ?>
</section>
<?php if (!$all):
$laneByStatus = [
    'scheduled'=>'booked', 'confirmed'=>'booked', 'arrived'=>'waiting', 'ready'=>'waiting',
    'in_chair'=>'care', 'checkout'=>'finished', 'completed'=>'finished',
    'cancelled'=>'followup', 'no_show'=>'followup',
];
$lanes = array_fill_keys(array_values($laneByStatus), []);
?>
<section class="visit-agenda" aria-label="<?= esc(lang('Studio.calendarAgenda'),'attr') ?>"><header><h2><?= esc(lang('Studio.calendarAgenda')) ?></h2><span><?= esc(formatDate($selected_date??date('Y-m-d'))) ?></span></header><?php if(empty($appointments)): ?><p class="records-note"><?= esc(lang('Studio.emptyList')) ?></p><?php endif; ?><?php
// Both responsive layouts use the same escaped card, in appointment order.
foreach ($appointments ?? [] as $visit) {
    $card = view('components/workflows/appointment_record', [
        'visit'=>$visit, 'stageLabels'=>$stageLabels, 'returnContext'=>$listReturn,
    ]);
    echo $card;
    $lane = $laneByStatus[$visit['status']] ?? null;
    if ($lane !== null) $lanes[$lane][] = $card;
}
?></section>
<section class="visit-board" aria-label="<?= esc(lang('Studio.dayboard'),'attr') ?>"><?php foreach($lanes as $lane=>$visits): ?><section class="visit-lane visit-lane--<?= $lane ?>"><header><h2><?= esc(lang('Studio.lane_'.$lane)) ?></h2><span><?= count($visits) ?></span></header><div class="visit-lane-items"><?php if(!$visits): ?><p class="visit-empty"><?= esc(lang('Studio.emptyLane')) ?></p><?php endif; ?><?= implode('', $visits) ?></div></section><?php endforeach; ?></section>
<?php else: ?>
<section class="form-section"><header class="care-actions"><h2><?= esc(lang('Studio.allVisits')) ?></h2><span class="visit-total"><?= (int)($pagination['total_count']??0) ?></span></header>
<div class="grid-scroll" tabindex="0" role="region" aria-label="<?= esc(lang('Studio.allVisits'), 'attr') ?>">
<table class="studio-grid directory-table records-nav-table"><thead><tr><?php foreach(['time','name','type','resource','status','actions'] as $label): ?><th scope="col"><?= esc(lang('Studio.visit_'.$label)) ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($appointments??[] as $row): ?><tr><td><?= esc(formatDate($row['appointment_date'])) ?><small><?= esc(formatTime($row['appointment_time'])) ?></small></td><td><a class="directory-record-link" data-record-link href="<?= esc(workflow_context_url('appointment/'.(int)$row['id'], $listReturn), 'attr') ?>"><strong><?= esc(trim(($row['first_name']??'').' '.($row['last_name']??''))) ?></strong><small><?= esc($row['appointment_id']) ?> · <?= esc(lang('Examination.view')) ?></small></a></td><td><?= esc(lang('Studio.type_'.$row['appointment_type'])) ?></td><td><?= esc(!empty($row['provider_user_id'])?\App\Libraries\ProviderDisplayLabel::forOption($row['provider_user_id'],$row['chair_name']??''):($row['chair_name']??'—')) ?><?php if($roomLabel=\App\Libraries\AppointmentRoomLabel::forAppointment($row)): ?><small><?= esc(lang('ClinicRooms.required')) ?>: <?= esc($roomLabel) ?></small><?php endif; ?></td><td><span class="directory-status"><?= esc($stageLabels[$row['status']]??$row['status']) ?></span></td><td>
<div class="care-actions">
<?php $visitPath = 'appointment/'.(int)$row['id']; ?>
<?php if ($v4Can('appointments','edit')): ?>
<a class="button secondary" href="<?= esc(workflow_context_url($visitPath.'/edit', $listReturn), 'attr') ?>"><?= esc(lang('UserRole.edit')) ?></a>
<?php endif ?>
<?php if ($v4Can('appointments','view')): ?>
<?= view('components/clinical_print', ['printPath' => $visitPath]) ?>
<?php endif ?>
</div>
</td></tr><?php endforeach; ?></tbody></table></div>
<?php if(empty($appointments)): ?><p class="records-note"><?= esc(lang('Studio.emptyList')) ?></p><?php endif; ?><footer class="records-actions visit-pagination"><?php if($page>1): ?><a class="button secondary" href="<?= esc($filterUrl(['page'=>$page-1]),'attr') ?>"><?= esc(lang('Studio.previous')) ?></a><?php endif; ?><span><?= esc(lang('Studio.pageNumber',['page'=>$page])) ?></span><?php if(!empty($pagination['has_more'])): ?><a class="button secondary" href="<?= esc($filterUrl(['page'=>$page+1]),'attr') ?>"><?= esc(lang('Studio.next')) ?></a><?php endif; ?></footer></section><?php endif; ?>
<script id="records-config" type="application/json"><?= json_encode(['empty'=>lang('Studio.emptyList'),'summary'=>lang('Studio.listSummary'),'summaryEmpty'=>lang('Studio.listSummaryEmpty'),'filtered'=>lang('Studio.listFiltered'),'next'=>lang('Studio.next'),'previous'=>lang('Studio.previous'),'failed'=>lang('Studio.listFailed')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
<?= view('appointment/partials/studio_create_dialog',array_merge($this->getData(),['studioIcon'=>$studioIcon,'bookingReturnTo'=>$listReturn])) ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-records.js') ?>?v=<?= esc(asset_version('assets/js/studio-records.js')) ?>" defer></script><?= $this->endSection() ?>
