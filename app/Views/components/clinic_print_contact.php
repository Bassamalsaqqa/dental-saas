<?php if (trim((string) ($clinic['address'] ?? '')) !== ''): ?>
    <p><?= esc($clinic['address']) ?></p>
<?php endif; ?>
<?php foreach (['phone', 'email', 'website'] as $contactField): ?>
    <?php if (trim((string) ($clinic[$contactField] ?? '')) !== ''): ?>
        <p><?= esc(lang('Finance.' . $contactField)) ?>: <bdi dir="ltr"><?= esc($clinic[$contactField]) ?></bdi></p>
    <?php endif; ?>
<?php endforeach; ?>
