<?php helper('asset'); ?>
<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $is_rtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= esc(lang('Examination.examination_report')) ?></title>
<link rel="stylesheet" href="<?= esc(base_url('assets/css/studio.css').'?v='.asset_version('assets/css/studio.css'), 'attr') ?>">
<link rel="stylesheet" href="<?= esc(base_url('assets/css/studio-theme.css').'?v='.asset_version('assets/css/studio-theme.css'), 'attr') ?>">
<style>
body.studio { margin: 3rem auto; padding: 0 1rem; max-width: 36rem; overflow-wrap: anywhere; }
main { display: grid; gap: 1rem; justify-items: start; }
main h1, main p, main dl, main dd { margin: 0; }
main dl { display: grid; gap: .75rem; }
main dd { font-weight: 700; }
</style>
<?php if (empty($archiveUnavailable)): ?>
<script defer src="<?= esc(base_url('assets/js/studio-access.js').'?v='.asset_version('assets/js/studio-access.js'), 'attr') ?>"></script>
<?php endif ?>
</head>
<body class="studio">
<main>
    <h1><?= esc(lang('Examination.examination_report')) ?></h1>
    <?php if (!empty($archiveUnavailable)): ?>
        <p role="alert"><?= esc(lang('Examination.print_unavailable')) ?></p>
        <a class="button primary" href="<?= esc(base_url($printPath), 'attr') ?>"><?= esc(lang('Examination.documentation_open_record')) ?></a>
        <a class="button secondary" href="<?= esc(base_url('examination'), 'attr') ?>"><?= esc(lang('Examination.back_to_examinations')) ?></a>
    <?php else: ?>
        <dl>
            <div><dt><?= esc(lang('Examination.patient_name')) ?></dt><dd><bdi><?= esc($patientName !== '' ? $patientName : '—') ?></bdi></dd></div>
            <div><dt><?= esc(lang('Examination.patient_number')) ?></dt><dd><bdi><?= esc($patientNumber ?? '—') ?></bdi></dd></div>
            <div><dt><?= esc(lang('Examination.examination_id_label')) ?></dt><dd><bdi><?= esc($examinationReference ?? '—') ?></bdi></dd></div>
        </dl>
        <p><?= esc(lang('Examination.print_confirm')) ?></p>
        <?= view('components/clinical_print', ['printPath' => $printPath]) ?>
    <?php endif ?>
</main>
</body>
</html>
