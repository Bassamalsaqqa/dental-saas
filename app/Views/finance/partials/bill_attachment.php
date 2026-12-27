<?php if (!empty($expense_attachment)): ?>
    <a href="<?= base_url('file/download/'.(int)$expense_attachment['id']) ?>" target="_blank" rel="noopener"><?= esc($expense_attachment['original_name'] ?? lang('Finance.download')) ?></a>
<?php endif ?>
<?php if (!empty($canAttachBill)): ?>
    <div class="form-field finance-entry-section--attachment">
        <label for="expenseAttachmentInput"><?= esc(lang('Finance.attachmentOptional')) ?></label>
        <input type="file" name="attachment" id="expenseAttachmentInput" accept=".pdf,.jpg,.jpeg,.png">
    </div>
<?php endif ?>
