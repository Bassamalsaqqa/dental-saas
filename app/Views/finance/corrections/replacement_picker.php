<label for="ic-replacement"><?= esc($tr('replacement')) ?></label>
<select id="ic-replacement" name="target_finance_id" required dir="ltr">
    <option value=""><?= esc($tr('chooseInvoice')) ?></option>
    <?php foreach ($targets as $target): ?>
        <option value="<?= (int)$target['id'] ?>" <?= (isset($draft['target_finance_id']) ? $draft['target_finance_id'] === (string)$target['id'] : count($targets) === 1 && isset($suggestedAmount)) ? 'selected' : '' ?>><?= esc($target['transaction_id'].' · '.$target['due_label']) ?><?php if (!empty($target['source_review'])): ?> · <?= esc(lang('Finance.sourceReviewRequired')) ?><?php endif ?></option>
    <?php endforeach ?>
</select>
<?php if (count($targets) === 1): $only = reset($targets); ?>
    <p class="ic-help"><bdi><?= esc($only['transaction_date']) ?></bdi> · <?= esc($tr('remaining')) ?> <bdi dir="ltr"><?= esc($only['due_label']) ?></bdi></p>
<?php endif ?>
