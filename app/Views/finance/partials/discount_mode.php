<select name="discount_mode" aria-label="<?= esc(lang('Finance.discountType'), 'attr') ?>"
        data-line-discount="<?= esc(lang('Finance.alreadyDiscounted'), 'attr') ?>" <?= $invoice ? '' : 'hidden disabled' ?>>
    <option value="amount"><?= esc(lang('Finance.amount')) ?> (<?= esc($unit) ?>)</option>
    <option value="percent" <?= $mode === 'percent' ? 'selected' : '' ?>><?= esc(lang('Finance.percentage')) ?> (%)</option>
</select>
