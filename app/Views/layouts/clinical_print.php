<!doctype html>
<html lang="<?= esc($locale, 'attr') ?>" dir="<?= $is_rtl ? 'rtl' : 'ltr' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= esc($heading) ?></title>
<style>
@page{margin:16mm}
body{margin:1rem auto;padding:0 1rem;max-width:46rem;font:16px/1.55 system-ui,sans-serif;color:#153f36;overflow-wrap:anywhere}
header{border-bottom:2px solid;padding-bottom:1rem}h1,h2,p{margin:.3rem 0}h1{font-size:1.5rem}h2{font-size:1.15rem;break-after:avoid}
section{padding:.8rem 0;border-bottom:1px solid #aecdbb;break-inside:avoid}
dl{margin:0}dl div{display:grid;grid-template-columns:32% 1fr;gap:1rem;margin:.35rem 0;break-inside:avoid}
dd{margin:0;color:#111;white-space:pre-wrap}dt{font-weight:600}
.print-download{display:inline-block;padding:.7rem;color:#23684e;font-weight:600}
.print-download:focus-visible{outline:3px solid currentColor}
@media print{.print-download{display:none}body{margin:0;padding:0;font-size:11pt;color:black}}
</style>
</head>
<body>
<header>
<strong><?= esc($clinic['name']) ?></strong>
<?php
$contacts = array_filter(array_map('trim', [
    (string) ($clinic['address'] ?? ''), (string) ($clinic['phone'] ?? ''),
    (string) ($clinic['email'] ?? ''), (string) ($clinic['website'] ?? ''),
]), 'strlen');
?>
<?php if ($contacts): ?><p><?= esc(implode(' · ', $contacts)) ?></p><?php endif ?>
<h1><?= esc($heading) ?> <bdi><?= esc($reference) ?></bdi></h1>
</header>
<?php foreach ($sections as [$title, $fields]): ?>
<section>
<h2><?= esc($title) ?></h2>
<dl>
<?php foreach ($fields as $label => $value): ?>
<div><dt><?= esc(lang($label)) ?></dt><dd><bdi><?= esc(is_scalar($value) && $value !== '' ? (string) $value : '—') ?></bdi></dd></div>
<?php endforeach ?>
</dl>
</section>
<?php endforeach ?>
</body>
</html>
