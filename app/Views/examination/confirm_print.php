<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $is_rtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= esc(lang('Examination.examination_report')) ?></title>
<style>
body{margin:3rem auto;padding:0 1rem;max-width:36rem;font:1.125rem/1.6 system-ui;color:#153f36}
button{font:inherit;background:#23684e;color:white;padding:.6rem 1.6rem;border:0;border-radius:.5rem;cursor:pointer}
button:focus-visible{outline:3px solid #153f36;outline-offset:4px}
</style>
<?php helper('asset'); ?>
<script defer src="<?= esc(base_url('assets/js/studio-access.js').'?v='.asset_version('assets/js/studio-access.js'), 'attr') ?>"></script>
</head>
<body><main>
<h1><?= esc(lang('Examination.examination_report')) ?></h1>
<p><?= esc(lang('Examination.print_confirm')) ?></p>
<?= view('components/clinical_print', ['printPath' => $printPath]) ?>
</main></body></html>
