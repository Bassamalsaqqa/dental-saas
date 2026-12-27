<label class="rl-field"><?= esc(lang('Finance.amount')) ?>
    <input required name="new_amount" inputmode="decimal" dir="ltr" value="<?= esc($values['new_amount'], 'attr') ?>"></label>
<label class="rl-field"><?= esc(lang('Finance.paymentDate')) ?>
    <input required type="date" name="new_date" <?= empty($panel['manager']) ? 'readonly' : '' ?> max="<?= esc($panel['clinic_today'], 'attr') ?>" value="<?= esc($values['new_date'], 'attr') ?>"></label>
<label class="rl-field"><?= esc(lang('Finance.paymentMethod')) ?>
    <select required name="new_method">
    <?php foreach (['cash','card','bank_transfer'] as $method): ?>
        <option value="<?= $method ?>" <?= $values['new_method'] === $method ? 'selected' : '' ?>><?= esc(lang('Finance.'.($method === 'bank_transfer' ? 'bankTransferShort' : $method))) ?></option>
    <?php endforeach ?>
    </select></label>
