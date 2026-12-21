<dialog id="platform-billing-confirm" class="help-dialog" aria-labelledby="billing-confirm-title"
        aria-describedby="billing-confirm-identity">
    <header>
        <h2 id="billing-confirm-title" tabindex="-1" autofocus></h2>
        <button class="icon-button" type="button" data-billing-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>">
            <?= $studioIcon('close') ?>
        </button>
    </header>
    <div class="platform-billing-confirm-body">
        <p id="billing-confirm-identity">
            <strong><bdi><?= esc($clinicName) ?></bdi> <bdi dir="ltr">#<?= (int) $invoice['clinic_id'] ?></bdi></strong>
            <br><bdi dir="ltr"><?= esc($invoice['invoice_number']) ?></bdi>
        </p>
        <dl data-review-for="payment" hidden>
            <?php foreach (['amount'=>'PaymentAmount','method'=>'PaymentMethod','reference'=>'PaymentReference','balance'=>'AfterPayment'] as $field=>$label): ?>
                <div>
                    <dt><?= $bill($label) ?></dt>
                    <dd><bdi dir="<?= in_array($field, ['amount','balance'], true) ? 'ltr' : 'auto' ?>" data-confirm-<?= $field ?>></bdi></dd>
                </div>
            <?php endforeach ?>
        </dl>
        <p data-review-for="email" hidden><?= $bill('EmailNotSending') ?></p>
        <?php if ($position['deletable']): ?>
            <div data-review-for="delete" hidden>
                <p><?= $bill('DeleteInvoiceHelp') ?></p>
                <div class="form-field">
                    <label for="invoiceDeleteConfirm"><?= $bill('TypeDelete') ?></label>
                    <input id="invoiceDeleteConfirm" type="text" name="delete_confirmation" form="invoice-delete"
                           dir="ltr" autocomplete="off" disabled required pattern="DELETE">
                </div>
            </div>
        <?php endif ?>
    </div>
    <footer class="platform-billing-dialog-actions">
        <button class="button secondary" type="button" data-billing-close><?= esc(lang('Studio.cancel')) ?></button>
        <button class="button primary" type="button" data-billing-proceed
                data-payment="<?= $bill('RecordPayment') ?>" data-pending="<?= esc(lang('Studio.submittingForm'), 'attr') ?>"></button>
    </footer>
    <p class="form-notice" data-billing-wait hidden tabindex="-1">
        <?= $bill('Unconfirmed') ?>
        <a class="button secondary" href="<?= esc(base_url(\App\Libraries\PlatformPage::path('invoices/' . $id, $filters)), 'attr') ?>#invoice-payments">
            <?= $bill('PaymentHistory') ?>
        </a>
    </p>
</dialog>
