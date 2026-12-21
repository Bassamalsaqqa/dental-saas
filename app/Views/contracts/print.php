<?php
use App\Services\ContractPresentation;

$language = ($locale ?? service('language')->getLocale()) === 'ar' ? 'ar' : 'en';
$ct = static fn(string $key) => esc(lang('Studio.cr' . $key));
$patientName = trim($patient['first_name'] . ' ' . $patient['last_name']);
$agreementTotal = ContractPresentation::total($contract);
$created = formatDateTime(date('Y-m-d H:i:s'));
?>
<!DOCTYPE html>
<html lang="<?= $language ?>" dir="<?= $language === 'ar' ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= $ct('Title') ?> · <?= esc($patientName) ?></title>
    <?php if (!empty($interactivePrint)): helper('asset'); ?>
    <link rel="stylesheet" href="<?= esc(base_url('assets/css/tailwind.css')) ?>?v=<?= esc(asset_version('assets/css/tailwind.css')) ?>">
    <?php endif ?>
    <style>
        @page { size:A4; margin:13mm; }
        * { box-sizing:border-box; }
        body { margin:0 auto; max-width:940px; padding:24px; color:#102d28; font:16px/1.55 "Noto Sans Arabic",Arial,sans-serif; overflow-wrap:anywhere; }
        h1,h2,h3,p,dl,dd { margin:0; }
        h1 { font-size:1.5em; font-weight:800; }
        h2 { font-size:1.19em; font-weight:700; }
        h3,dt { font-size:1em; font-weight:700; }
        h1,h2,h3,header { break-after:avoid; }
        .document-head,.contract-origin,.contract-total,.contract-patient { display:flex; gap:.35em 1em; flex-wrap:wrap; align-items:center; }
        .document-head,.contract-total { justify-content:space-between; }
        .document-head { border-block-end:2px solid; padding-block-end:.85em; }
        .document-head img { max-width:76px; max-height:65px; object-fit:contain; }
        .contract-patient,.contract-total,.contract-origin,.contract-terms { margin-block-start:.65em; }
        .contract-patient,.contract-total { font-size:1.09em; font-weight:700; }
        .contract-total,.signature,tr { break-inside:avoid; }
        section { margin-block-start:1em; }
        section header,.signature h2 { border-block-end:1px solid #839991; margin-block-end:.45em; }
        .contract-native-snapshot img,.signature img { max-width:100%; max-height:15em; margin-block:.75em; }
        .signature img { max-width:min(15em,100%); max-height:7em; }
        table { width:100%; border-collapse:collapse; table-layout:fixed; margin-block:.45em; }
        th,td { padding:.4em; text-align:start; vertical-align:top; border-block-end:1px solid #cdD9D6; }
        table[data-grid-widths="16,30,54"] th:nth-child(1) { width:16%; }
        table[data-grid-widths="16,30,54"] th:nth-child(2) { width:30%; }
        table[data-grid-widths="18,11,42,11,18"] th:nth-child(3) { width:42%; }
        table[data-grid-widths="18,11,42,11,18"] th:nth-child(1),table[data-grid-widths="18,11,42,11,18"] th:last-child { width:18%; }
        @media screen {
            body { font-size:1.0625rem; }
            h1 { font-size:1.875rem; }
        }
        @media screen and (max-width:520px) {
            body { padding:12px; }
            th,td { padding:.18em; font-size:.91em; }
        }
        @media print { body { max-width:none; padding:0; font-size:11pt; color:#111; } }
    </style>
</head>
<body>
    <?php if (!empty($regenerated)): ?><p><strong><?= esc(lang('Kiosk.copy')) ?></strong></p><?php endif ?>
    <header class="document-head">
        <div>
            <?php if (!empty($clinic['logo_path'])):
                $logoSrc = preg_match('#^https?://#', $clinic['logo_path']) ? $clinic['logo_path'] : base_url(ltrim($clinic['logo_path'], '/')); ?>
                <img src="<?= esc($logoSrc, 'attr') ?>" alt="<?= esc($clinic['name'] ?? '') ?>">
            <?php endif ?>
            <strong dir="auto"><?= esc($clinic['name'] ?? '') ?></strong>
            <?php include APPPATH . 'Views/components/clinic_print_contact.php'; ?>
        </div>
        <div>
            <h1><?= $ct('Title') ?> <?php if (isset($contract['id'])): ?><bdi dir="ltr">#<?= (int) $contract['id'] ?></bdi><?php endif ?></h1>
            <p><?= $ct('Status') ?>: <?= esc(ContractPresentation::status($contract)) ?></p>
            <p><?= $ct('PrintedOn') ?> <bdi dir="ltr"><?= esc($created) ?></bdi></p>
        </div>
    </header>
    <?php if (!empty($reviewRequired)): ?>
        <p role="alert"><strong><?= esc(lang('Studio.cbIncompleteRecord')) ?></strong></p>
    <?php endif ?>
    <div class="contract-patient">
        <bdi><?= esc($patientName) ?></bdi>
        <span><?= $ct('PatientId') ?> <bdi dir="ltr"><?= esc($patient['patient_id'] ?? $patient['id']) ?></bdi></span>
    </div>
    <?php include APPPATH . 'Views/contracts/document_sections.php'; ?>
    <section class="signature">
        <h2><?= $ct('Signature') ?></h2>
        <?php if (!empty($signature)): ?>
            <dl class="contract-origin">
                <dt><?= $ct('SignedBy') ?></dt><dd><bdi><?= esc($signature['signer_name'] ?? lang('Studio.crUnknown')) ?></bdi></dd>
                <dt><?= $ct('SignedAt') ?></dt><dd><bdi dir="ltr"><?= esc($signature['signed_at'] ?? '') ?></bdi></dd>
            </dl>
            <?php if (!empty($signature['signature_data'])): ?>
                <img src="<?= esc($signature['signature_data'], 'attr') ?>" alt="<?= $ct('Signature') ?>">
            <?php endif ?>
        <?php else: ?><p><?= $ct('Unsigned') ?></p><?php endif ?>
    </section>
</body>
</html>
