<?php
use App\Services\ChartEvidence;

$title = lang($examination_id ? 'Examination.visit_chart' : 'Examination.patient_chart');
$chartPositions = ChartEvidence::positions();
$dob = (string) ($patient['date_of_birth'] ?? '');
$validDob = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $dob, $parts)
    && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) && $dob <= date('Y-m-d');
?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $is_rtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= esc($title) ?></title>
<style>
body{font:1rem/1.55 system-ui;color:#102e27;max-width:60rem;margin:2rem auto;padding:0 1rem;overflow-wrap:anywhere}
h1,h2,h3,p{margin:.4rem 0}h1{font-size:1.6rem}h2{font-size:1.2rem}h3{font-size:1rem}
header,article{border-bottom:1px solid #aecdbb;padding:.75rem 0}article,figure{break-inside:avoid}
figure{margin:1rem 0}svg{width:100%;height:auto}ul{list-style:none;display:flex;gap:.5rem 1rem;flex-wrap:wrap;padding:0}
i{display:inline-block;width:.8rem;height:.8rem;border:1px solid #445f54;border-radius:50%;margin-inline-end:.3rem}
.note{white-space:pre-wrap}small{color:#445f54}
@media print{body{margin:0;padding:0;font-size:10pt}*{print-color-adjust:exact}aside{display:none}h2{break-after:avoid}}
</style>
</head>
<body>
<header>
<strong><?= esc($clinic['name']) ?></strong>
<?php include APPPATH . 'Views/components/clinic_print_contact.php'; ?>
<h1><?= esc($title) ?><?php if ($examination_id): ?> · <bdi><?= esc($examination['examination_id']) ?></bdi><?php endif ?></h1>
<p><?= esc(trim($patient['first_name'].' '.$patient['last_name'])) ?> · <bdi><?= esc($patient['patient_id']) ?></bdi>
 · <?= esc(lang('UI.patientDateOfBirth')) ?> <bdi><?= esc($validDob ? $dob : '—') ?></bdi></p>
<p><?= esc(lang('UI.patientAge')) ?> <?= esc($validDob ? (string) (new DateTimeImmutable($dob))->diff(new DateTimeImmutable('today'))->y : '—') ?>
 · <?= esc(lang('UI.patientGender')) ?> <?= esc(match ($patient['gender'] ?? '') {
    'male' => lang('UI.patientMale'), 'female' => lang('UI.patientFemale'), 'other' => lang('UI.patientOther'), default => '—',
}) ?> · <?= esc(lang('UI.patientPhone')) ?> <bdi><?= esc($patient['phone'] ?? '—') ?></bdi></p>
<p><?= esc(lang('Studio.chartCurrent')) ?></p>
<small><?= esc(lang('Examination.odontogram_record_boundary')) ?></small>
</header>
<aside><?= esc(lang('Studio.chartSavePdf')) ?></aside>
<main>
<p><?= esc(lang('Studio.chartRecordedEntries')) ?> <b><?= (int) $stats['total_conditions'] ?></b> ·
<?= esc(lang('Studio.chartHealthy')) ?> <b><?= (int) $stats['healthy_count'] ?></b> ·
<?= esc(lang('Studio.chartUnknown')) ?> <b><?= (int) $stats['unrecorded_count'] ?></b></p>
<?php if ($svg !== ''): ?><figure dir="ltr" aria-hidden="true"><?= $svg ?></figure>
<?php elseif ($odontogram): ?><p><?= esc(lang('UI.patientNoOdontogramPreview')) ?></p><?php endif ?>
<ul>
<?php foreach ($condition_types as $key => $label): ?>
<li data-condition="<?= esc($key, 'attr') ?>"><i style="background:<?= esc(ChartEvidence::COLORS[$key]) ?>"></i><?= esc($label) ?></li>
<?php endforeach ?>
</ul>
<h2><?= esc(lang('Studio.chartConditionRecords')) ?></h2>
<?php if (!$odontogram): ?><p><?= esc(lang('Studio.chartNoRecordedConditions')) ?></p><?php endif ?>
<?php foreach ($odontogram as $row): $key = (int) $row['tooth_number']; ?>
<article data-tooth="<?= $key ?>">
<h3><?= esc(lang('Studio.chartTooth')) ?> <bdi dir="ltr"><?= $key ?> (FDI <?= ChartEvidence::secondary($key) ?>)</bdi>
 · <span data-chart-position><?= esc($chartPositions[intdiv($key - 1, 8)]) ?></span>
 · <?= esc($condition_types[$row['condition_type']]) ?> · <?= esc(lang(!empty($row['examination_id']) ? 'Examination.visit_chart' : 'Examination.patient_chart')) ?></h3>
<?php foreach (['condition_description' => 'chartDescription', 'treatment_notes' => 'chartTreatmentNotes'] as $field => $label): ?>
<?php if (($row[$field] ?? '') !== ''): ?><p><strong><?= esc(lang('Studio.'.$label)) ?></strong> <span class="note" dir="auto"><?= esc($row[$field]) ?></span></p><?php endif ?>
<?php endforeach ?>
<p><?= esc(lang('Studio.chartTreatmentStatus')) ?> · <?= esc(ChartEvidence::attention($row['treatment_status'])) ?></p>
<?php if (!empty($row['treatment_date']) && $row['treatment_date'] !== '0000-00-00'): ?>
<p><?= esc(lang('Studio.chartRecordedDate')) ?> · <bdi><?= esc($row['treatment_date']) ?></bdi></p>
<?php endif ?>
</article>
<?php endforeach ?>
</main></body></html>
