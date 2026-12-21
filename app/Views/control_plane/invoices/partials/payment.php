<?php
use App\Services\PlatformInvoiceInput;

$old = static fn(string $field) => esc($attempt['values'][$field] ?? '', 'attr');
?>
<section class="form-section platform-receive" id="receive-payment">
    <h2><?= $bill('RecordPayment') ?></h2>
    <p><?= $bill('PaymentBehavior') ?></p>
    <?php if ($attempt && !$problem): ?>
        <div class="form-notice form-notice--error" id="payment-errors" tabindex="-1" role="alert" autofocus>
            <?php if (!empty($attempt['fields'])): ?>
                <ul>
                <?php foreach ($attempt['fields'] as $field=>$error): ?>
                    <li><a href="#<?= esc($field, 'attr') ?>"><?= esc($error) ?></a></li>
                <?php endforeach ?>
                </ul>
            <?php else: ?>
                <?= $bill('Failed') ?>
            <?php endif ?>
        </div>
    <?php endif ?>
    <form class="studio-form" action="<?= $action('mark-paid') ?>" method="post" data-billing-payment
          data-due="<?= (int) $position['due'] ?>" data-currency="<?= esc($unit, 'attr') ?>"
          data-invalid="<?= $bill('AmountCheck') ?>" data-over="<?= $bill('Over') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="payment_request" value="<?= bin2hex(random_bytes(16)) ?>">
        <input type="hidden" name="invoice_review" value="<?= esc($review, 'attr') ?>">
        <div class="form-field">
            <label for="payment-amount"><?= $bill('PaymentAmount') ?> <bdi dir="ltr">(<?= esc($unit) ?>)</bdi></label>
            <input id="payment-amount" type="text" name="payment_amount" dir="ltr" inputmode="decimal"
                   required autocomplete="off" value="<?= $old('payment_amount') ?>">
            <button class="button secondary" type="button" data-use-due hidden>
                <?= $bill('UseDue') ?> <bdi dir="ltr"><?= $money($position['due']) ?></bdi>
            </button>
        </div>
        <div class="form-field">
            <label for="payment-method"><?= $bill('PaymentMethod') ?></label>
            <select id="payment-method" name="payment_method" required>
                <option value=""><?= esc(lang('Studio.chooseOption')) ?></option>
                <?php foreach (PlatformInvoiceInput::METHODS as $value=>$key): ?>
                    <option value="<?= $value ?>" <?= $old('payment_method') === $value ? 'selected' : '' ?>>
                        <?= esc(lang('Finance.' . $key)) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="form-field">
            <label for="payment-reference"><?= $bill('PaymentReference') ?></label>
            <input id="payment-reference" name="transaction_reference" dir="auto" maxlength="80" value="<?= $old('transaction_reference') ?>">
        </div>
        <details class="platform-compose-notes" <?= $old('payment_notes') !== '' ? 'open' : '' ?>>
            <summary><?= esc(lang('Finance.notes')) ?></summary>
            <label for="payment-notes" class="sr-only"><?= esc(lang('Finance.notes')) ?></label>
            <textarea id="payment-notes" name="payment_notes" rows="3" dir="auto"><?= esc($attempt['values']['payment_notes'] ?? '') ?></textarea>
        </details>
        <output for="payment-amount" class="platform-payment-preview" hidden>
            <?= $bill('AfterPayment') ?> <bdi dir="ltr" data-preview-balance></bdi>
        </output>
        <button class="button primary" type="submit" data-billing-review="payment" data-review-label="<?= $bill('ReviewPayment') ?>"><?= $bill('RecordPayment') ?></button>
    </form>
</section>
