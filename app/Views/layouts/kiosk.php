<?php helper('asset'); ?>
<!doctype html>
<html lang="<?= esc($locale??'ar') ?>" dir="<?= !empty($is_rtl)?'rtl':'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="referrer" content="no-referrer">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>
<?= esc($title??lang('Kiosk.title')) ?>
</title>
<meta name="theme-color" content="#103e36">
<link rel="icon" href="<?= base_url('assets/images/favicon.png') ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-fonts.css') ?>?v=<?= esc(asset_version('assets/css/studio-fonts.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-theme.css') ?>?v=<?= esc(asset_version('assets/css/studio-theme.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-kiosk.css') ?>?v=<?= esc(asset_version('assets/css/studio-kiosk.css')) ?>">
<meta name="csrf-name" content="<?= csrf_token() ?>">
<meta name="csrf-token" content="<?= csrf_hash() ?>">
<meta name="csrf-header" content="<?= csrf_header() ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-scale.css') ?>?v=<?= esc(asset_version('assets/css/studio-scale.css')) ?>">
</head>
<body>
<?= $this->renderSection('content') ?>
</body>
</html>