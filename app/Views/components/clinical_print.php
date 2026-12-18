<form method="post" action="<?= esc(base_url($printAction ?? ($printPath . '/print')), 'attr') ?>" target="_blank" rel="noopener" data-clinical-print>
    <?= csrf_field() ?>
    <input type="hidden" name="print_request" value="<?= bin2hex(random_bytes(16)) ?>">
    <button type="submit" class="button secondary"><?= esc(lang('Examination.print')) ?></button>
</form>
