<?= $this->extend('layouts/studio') ?>
<?php
use App\Services\ChartEvidence;
$isRtl = !empty($is_rtl);
$fullName = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
$patientHeroThemeClass = 'patient-hero-card-neutral';
$patientAvatarIconClass = 'fas fa-user';
$patientGenderValue = strtolower((string) ($patient['gender'] ?? ''));
if ($patientGenderValue === 'female') {
    $patientHeroThemeClass = 'patient-hero-card-female';
    $patientAvatarIconClass = 'fas fa-person-dress';
} elseif ($patientGenderValue === 'male') {
    $patientHeroThemeClass = 'patient-hero-card-male';
    $patientAvatarIconClass = 'fas fa-person';
}
// A malformed saved document must not become an apparently healthy empty preview.
$historyPreviewRows = ChartEvidence::history((string) ($selected_snapshot['snapshot_json'] ?? ''));
$explicitHealthyTeeth = [];
$selectedAffectedRows = [];
foreach ($historyPreviewRows ?? [] as $fact) {
    if ($fact['condition_type'] === 'healthy') {
        $explicitHealthyTeeth[] = $fact;
    } else {
        $selectedAffectedRows[] = $fact;
    }
}
$historySvg = $historyPreviewRows ? ChartEvidence::template() : '';
$sourceLabelMap = [
    'examination' => lang('UI.patientSnapshotSourceExamination'),
    'contract' => lang('UI.patientSnapshotSourceContract'),
    'manual' => lang('UI.patientSnapshotSourceManual'),
];
$conditionLabelMap = ChartEvidence::labels();
$attentionLabel = static function (?string $stored): string {
    $label = ChartEvidence::attention($stored);
    // The helper uses a dash for both missing and unrecognized historical states.
    return $label === '—' && trim((string) $stored) !== '' ? $stored : $label;
};
helper('asset'); ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-chart-history.css') ?>?v=<?= esc(asset_version('assets/css/studio-chart-history.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="chart-history"><header class="chart-history-heading"><div><h1><?= esc(lang('UI.patientChartHistoryPageTitle')) ?></h1><p><?= esc($fullName) ?> · <?= esc($patient['patient_id']??'') ?></p></div><nav><a class="button secondary" href="<?= workflow_back('patient/'.$patient['id']) ?>"><?= esc(lang('UI.backToPatient')) ?></a><a class="button primary" href="<?= base_url('odontogram/'.$patient['id']) ?>"><?= esc(lang('UI.patientOpenFullChart')) ?></a></nav></header><p class="chart-history-help"><?= esc(lang('UI.patientChartHistoryPageHelp')) ?></p>
<div class="chart-history-layout"><aside class="chart-history-list"><header><h2><?= esc(lang('UI.patientChartHistoryListTitle')) ?></h2><p><?= esc(lang('UI.patientChartHistoryListHelp')) ?></p></header><nav aria-label="<?= esc(lang('UI.patientChartHistoryListTitle'),'attr') ?>">
<?php if(!empty($odontogram_snapshots)): ?><?php foreach($odontogram_snapshots as $snapshot):$isSelected=!empty($selected_snapshot)&&(int)($selected_snapshot['id']??0)===(int)($snapshot['id']??0);$sourceLabel=$sourceLabelMap[$snapshot['source_type']??'']??lang('UI.patientSnapshotSourceUnknown'); ?>
<a href="<?= base_url('patient/'.$patient['id'].'/odontogram-versions/'.$snapshot['id']) ?>" <?= $isSelected?'aria-current="page"':'' ?>><div><strong><?= esc($sourceLabel) ?></strong><time><?= esc(!empty($snapshot['created_at'])?formatDateTime($snapshot['created_at']):'--') ?></time></div><?php if(!empty($snapshot['label'])): ?><h3><?= esc($snapshot['label']) ?></h3><?php endif; ?><p><?= esc(!empty($snapshot['chart_invalid']) ? lang('Studio.historyPreviewWarning') : lang('UI.patientSnapshotTeethAffected',['count'=>(int)($snapshot['affected_count']??0)])) ?></p><?php if(!empty($snapshot['creator_name'])): ?><small><?= esc(lang('UI.patientSnapshotCapturedBy',['name'=>$snapshot['creator_name']])) ?></small><?php endif; ?></a>
<?php endforeach; ?><?php else: ?><p class="chart-history-empty"><?= esc(lang('UI.patientNoChartSnapshots')) ?></p><?php endif; ?></nav></aside>
<section class="chart-history-detail"><header><div><h2><?= esc(lang('UI.patientChartHistoryDetailTitle')) ?></h2><p><?= esc(lang('UI.patientChartHistoryDetailHelp')) ?></p></div><?php if(!empty($selected_snapshot['source_url'])): ?><a class="button secondary" href="<?= esc($selected_snapshot['source_url']) ?>"><?= esc(lang('UI.patientChartHistoryOpenSource')) ?></a><?php endif; ?></header>
<?php if(!empty($selected_snapshot)):$selectedSourceLabel=$sourceLabelMap[$selected_snapshot['source_type']??'']??lang('UI.patientSnapshotSourceUnknown'); ?>
<dl class="chart-history-context"><div><dt><?= esc(lang('UI.patientSnapshotReferenceLabel')) ?></dt><dd><?= esc($selected_snapshot['label']??('#'.(int)$selected_snapshot['id'])) ?></dd></div><div><dt><?= esc(lang('UI.patientStatus')) ?></dt><dd><?= esc($selectedSourceLabel) ?></dd></div><div><dt><?= esc(lang('UI.patientChartHistoryTitle')) ?></dt><dd><?= esc($historyPreviewRows === null ? lang('Studio.historyPreviewWarning') : lang('UI.patientSnapshotTeethAffected', ['count'=>count($selectedAffectedRows)])) ?></dd></div><div><dt><?= esc(lang('UI.patientCreatedBy')) ?></dt><dd><?= esc($selected_snapshot['creator_name']??lang('UI.patientUnknownDoctor')) ?></dd></div></dl>
<section class="chart-history-preview"><header><div><h3><?= esc(lang('Studio.historyChartTitle')) ?></h3><p><?= esc(lang('UI.patientSnapshotCapturedOn',['date'=>!empty($selected_snapshot['created_at'])?formatDateTime($selected_snapshot['created_at']):'--'])) ?></p></div><a class="button secondary" href="<?= base_url('patient/'.$patient['id'].'/odontogram-versions/'.$selected_snapshot['id']) ?>"><?= esc(lang('UI.patientChartHistoryOpenSelected')) ?></a></header><p id="patientHistoryPreviewUnavailable" class="chart-history-warning" role="status"><?= esc(lang($historyPreviewRows === [] ? 'Studio.historyNoRecordedTeeth' : 'Studio.historyPreviewWarning')) ?></p><p id="patientHistoryRecordedScope" class="chart-history-help" hidden><?= esc(lang('Studio.historyRecordedScope')) ?></p><div class="patient-history-preview-shell"><?php if(!empty($historySvg)): ?><div id="patientHistoryOdontogramPreview" hidden dir="ltr" class="patient-history-odontogram-svg"><?= $historySvg ?></div><?php else: ?><p class="chart-history-empty"><?= esc(lang('UI.patientNoOdontogramPreview')) ?></p><?php endif; ?></div></section>
<?php if ($explicitHealthyTeeth !== []): ?>
<section id="patientHistoryHealthyFindings" class="chart-history-help">
    <h3><?= esc(lang('Studio.historyRecordedHealthyTeeth')) ?></h3>
    <p><?php foreach ($explicitHealthyTeeth as $index => $healthy): ?>
        <?= $index ? ' · ' : '' ?><bdi><?= esc((string) $healthy['tooth_number']) ?> (FDI <?= ChartEvidence::secondary((int) $healthy['tooth_number']) ?>)</bdi>
        <?php if (trim($healthy['treatment_status'] ?? '') !== ''): ?>
            <?= esc(lang('Studio.chartTreatmentStatus')) ?>: <bdi><?= esc($attentionLabel($healthy['treatment_status'])) ?></bdi>
        <?php endif ?>
        <?php foreach (['condition_description' => 'UI.patientConditionDescription', 'treatment_notes' => 'Studio.chartTreatmentNotes'] as $field => $label): ?>
            <?php if (trim($healthy[$field] ?? '') !== ''): ?>
                <?= esc(lang($label)) ?>: <bdi><?= nl2br(esc($healthy[$field])) ?></bdi>
            <?php endif ?>
        <?php endforeach ?>
    <?php endforeach ?></p>
</section>
<?php endif ?>
<section class="chart-history-affected"><h3><?= esc(lang('UI.patientSnapshotAffectedTeethTitle')) ?></h3><p><?= esc(lang('UI.patientSnapshotAffectedTeethHelp')) ?></p>
<?php if ($selectedAffectedRows): ?>
<table class="studio-grid chart-history-table" data-grid-widths="8,9,22,23,38" aria-label="<?= esc(lang('UI.patientSnapshotAffectedTeethTitle'), 'attr') ?>">
    <thead><tr>
        <th scope="col">#</th>
        <th scope="col">FDI</th>
        <th scope="col"><?= esc(lang('UI.patientSnapshotConditionLabel')) ?></th>
        <th scope="col"><?= esc(lang('Studio.chartTreatmentStatus')) ?></th>
        <th scope="col"><?= esc(lang('UI.patientNotesTitle')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($selectedAffectedRows as $affectedRow): ?>
        <tr>
            <td><?= esc((string) $affectedRow['tooth_number']) ?></td>
            <td><?= ChartEvidence::secondary((int) $affectedRow['tooth_number']) ?></td>
            <td><?= esc($conditionLabelMap[$affectedRow['condition_type']]) ?></td>
            <td><span dir="auto"><?= esc($attentionLabel($affectedRow['treatment_status'] ?? null)) ?></span></td>
            <td>
                <span dir="auto"><?= nl2br(esc($affectedRow['condition_description'] ?? '')) ?></span>
                <span dir="auto"><?= nl2br(esc($affectedRow['treatment_notes'] ?? '')) ?></span>
            </td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>
<?php else: ?>
    <p class="chart-history-empty"><?= esc(lang($historyPreviewRows === null ? 'Studio.historyPreviewWarning' : 'UI.patientSnapshotNoAffectedTeeth')) ?></p>
<?php endif ?>
</section>
<?php else: ?><p class="chart-history-empty"><?= esc(lang('UI.patientChartHistoryNoSelection')) ?></p><?php endif; ?></section></div></div>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script>
    const patientHistorySnapshotData = <?= json_encode($historyPreviewRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    document.addEventListener('DOMContentLoaded', () => {
        const container = document.getElementById('patientHistoryOdontogramPreview');
        const unavailable = document.getElementById('patientHistoryPreviewUnavailable');
        if (!container || !Array.isArray(patientHistorySnapshotData) || patientHistorySnapshotData.length === 0) {
            return;
        }

        const conditionColors = <?= json_encode(ChartEvidence::COLORS) ?>;
        const nativeShapes = <?= json_encode(ChartEvidence::SHAPES) ?>;

        // Validate the complete overlay before painting anything. Never guess a tooth.
        const reject = () => { container.hidden = true; };
        const overlays = [];
        const seen = new Set();
        for (const record of patientHistorySnapshotData) {
            const raw = record?.tooth_number;
            if (!['string', 'number'].includes(typeof raw) || !/^[1-9][0-9]?$/.test(String(raw)) || String(Number(raw)) !== String(raw)) return reject();
            const number = Number(raw);
            if (!Number.isSafeInteger(number) || number > 32 || seen.has(number)) return reject();
            seen.add(number);
            const condition = record.condition_type;
            if (typeof condition !== 'string' || (condition !== 'healthy' && !Object.hasOwn(conditionColors, condition))) return reject();
            // The canonical native ID contains a hyphen. A legacy exact ID is safe only
            // when it is the single matching element; both formats together are ambiguous.
            const matches = container.querySelectorAll(`[id="tooth-${number}"], [id="tooth${number}"]`);
            if (matches.length !== 1) return reject();
            const group = matches[0];
            const base = group.querySelectorAll('path, polygon, rect, circle, ellipse')[nativeShapes[(number - 1) % 8]];
            if (!base) return reject();
            overlays.push({group, base, condition});
        }
        for (const {group, base, condition} of overlays) {
            group.querySelectorAll('.tooth-overlay, .tooth-outline, .tooth-hit').forEach(el => el.remove());
            if (condition !== 'healthy') {
                const overlay = base.cloneNode(true);
                overlay.removeAttribute('id');
                overlay.setAttribute('class', 'tooth-overlay');
                overlay.setAttribute('fill', conditionColors[condition]);
                overlay.setAttribute('fill-opacity', '0.38');
                // Native SVG hit/base shapes can be intentionally transparent. The
                // new read-only condition overlay must not inherit that invisibility.
                overlay.setAttribute('opacity', '1');
                overlay.setAttribute('stroke', 'none');
                group.appendChild(overlay);
            }
        }
        container.hidden = false;
        if (unavailable) unavailable.hidden = true;
        const recordedScope = document.getElementById('patientHistoryRecordedScope');
        if (recordedScope) recordedScope.hidden = false;
    });
</script>
<?= $this->endSection() ?>
