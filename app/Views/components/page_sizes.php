<?php foreach ([10, 25, 50, 100] as $pageLength): ?>
    <option value="<?= $pageLength ?>" <?= $pageLength === ($selectedPageSize ?? 100) ? 'selected' : '' ?>><?= $pageLength ?></option>
<?php endforeach ?>
