<?php foreach ([10, 25, 50, 100] as $pageLength): ?>
    <option value="<?= $pageLength ?>" <?= $pageLength === 100 ? 'selected' : '' ?>><?= $pageLength ?></option>
<?php endforeach ?>
