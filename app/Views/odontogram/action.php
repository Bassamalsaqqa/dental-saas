<?php
$path = 'odontogram/' . (int) $patient['id'] . '/' . $action;
if ($examination_id) {
    $path .= '?examination_id=' . (int) $examination_id;
}
?>
<form method="post" action="<?= esc(base_url($path), 'attr') ?>" target="_blank" rel="noopener" data-clinical-print>
    <?= csrf_field() ?>
    <input type="hidden" name="print_request" value="<?= bin2hex(random_bytes(16)) ?>">
    <button type="submit" class="button secondary"><?= esc(lang(match ($action) {
        'print' => 'Studio.printPage', 'download-pdf' => 'Studio.chartDownloadHtml', default => 'Studio.chartArchiveHtml',
    })) ?></button>
</form>
