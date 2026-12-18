<?php helper('asset'); ?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $is_rtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= esc(lang('Studio.chart')) ?></title>
<style>
body{margin:3rem auto;padding:0 1rem;max-width:36rem;font:1.125rem/1.6 system-ui;color:#153f36;overflow-wrap:anywhere}
button{font:inherit;background:#23684e;color:white;padding:.6rem 1.6rem;border:0;border-radius:.5rem;cursor:pointer}
button:focus-visible{outline:3px solid #153f36;outline-offset:4px}
</style>
<script defer src="<?= esc(base_url('assets/js/studio-access.js').'?v='.asset_version('assets/js/studio-access.js'), 'attr') ?>"></script>
</head>
<body><main>
<h1><?= esc(lang($examination_id ? 'Examination.visit_chart' : 'Examination.patient_chart')) ?></h1>
<p><?= esc(trim($patient['first_name'].' '.$patient['last_name'])) ?> · <bdi><?= esc($patient['patient_id']) ?></bdi>
<?php if ($examination_id): ?> · <bdi><?= esc($examination['examination_id']) ?></bdi><?php endif ?></p>
<p><?= esc(lang('Studio.chartCurrent')) ?></p>
<p><?= esc(lang($action === 'print' ? 'Studio.chartPrintHelp' : 'Studio.chartHtmlHelp')) ?></p>
<?= view('odontogram/action', compact('action', 'patient', 'examination_id')) ?>
</main></body></html>
