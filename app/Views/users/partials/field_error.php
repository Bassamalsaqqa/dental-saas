<?php if(isset($fieldErrors[$field])): ?>
<p class="field-error" id="<?= esc($field,'attr') ?>-error"><?= esc($fieldErrors[$field]) ?></p>
<?php endif; ?>
