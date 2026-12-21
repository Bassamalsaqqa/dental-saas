<?php
$timeline = $workspaceHistoryPages['timeline']['items'] ?? \App\Services\PatientWorkspaceTimelinePresenter::build(get_defined_vars());
?>
<div id="timeline-content" class="tab-content<?= ($workspace_history['query']['tab'] ?? '') === 'timeline' ? '' : ' hidden' ?>">
<?= view('patient/partials/history_navigation', ['history_page' => $workspaceHistoryPages['timeline'] ?? null, 'history_navigation' => $historyNavigation['timeline'] ?? null]) ?>
<div class="patient-tab-ambient">
<header><div><h3><?= esc(lang('UI.patientTabTimeline')) ?></h3><p><?= esc(lang('UI.patientHistory')) ?></p></div></header>
<ul class="patient-timeline-list">
<?php foreach ($timeline as $item):
    $module = match ($item['type'] ?? '') {
        'appointment' => 'appointments', 'examination' => 'examinations', 'prescription' => 'prescriptions',
        'treatment','inventory_usage' => 'treatments',
        'finance','finance_payment','provider_payout' => 'finance',
        default => 'patients',
    };
    $linked = !empty($item['url']) && $v4Can($module, 'view');
    $facts = [];
    foreach ($item['meta'] ?? [] as $fact) {
        // The examination title already has its type and the description has the full complaint.
        if (($item['type'] ?? '') === 'examination'
            && in_array($fact['icon'] ?? '', ['fas fa-stethoscope', 'fas fa-comment-medical'], true)) continue;
        if (!empty($fact['text'])) $facts[] = $fact['text'];
    }
    $more = count($facts) - 3;
?>
<li class="patient-timeline-node">
<?php if ($linked): ?><a href="<?= esc($item['url']) ?>" class="patient-timeline-link"><?php else: ?><div class="patient-timeline-link"><?php endif; ?>
    <div class="patient-timeline-title"><?= esc($item['title']) ?></div>
    <span class="patient-timeline-status-label"><?= esc(\App\Services\PatientWorkspaceTimelinePresenter::displayStatus($item)) ?></span>
    <div class="patient-timeline-date"><?= esc(lang('UI.patientTimelineOn')) ?> <bdi><?= !empty($item['date']) ? esc(formatDate($item['date'])) : esc(lang('UI.patientNa')) ?></bdi><?php if (!empty($item['doctor'])): ?> · <bdi><?= esc($item['doctor']) ?></bdi><?php endif; ?></div>
    <p class="patient-timeline-description"><?= esc($item['description']) ?></p>
    <?php if ($facts): ?><div class="patient-timeline-facts"><?php foreach (array_slice($facts, 0, 3) as $i => $text): ?><?= $i ? ' · ' : '' ?><bdi><?= esc($text) ?></bdi><?php endforeach; ?><?php if ($more > 0): ?> <bdi>+<?= $more ?></bdi><?php endif; ?></div><?php endif; ?>
<?php if ($linked): ?></a><?php else: ?></div><?php endif; ?>
</li>
<?php endforeach; ?>
<?php if (!$timeline): ?>
<li class="patient-empty"><p><?= esc(lang(isset($workspace_history) ? 'PatientHistory.none' : 'UI.patientNoHistoryRecords')) ?></p></li>
<?php endif; ?>
</ul>
</div>
</div>
