<fieldset class="context-intent">
    <legend><?= esc(lang('Treatment.procedure_intent')) ?></legend>
    <p><?= esc(lang('Treatment.procedure_intent_help')) ?></p>
    <div class="context-intent-options">
        <?php foreach (['planned', 'start_now'] as $choice): ?>
            <label>
                <input type="radio" name="procedure_intent" value="<?= $choice ?>"
                       <?= ($procedureIntent === 'start_now' ? 'start_now' : 'planned') === $choice ? 'checked' : '' ?>>
                <span>
                    <span><?= esc(lang('Treatment.procedure_intent_' . $choice)) ?></span>
                    <span><?= esc(lang('Treatment.procedure_intent_' . $choice . '_hint')) ?></span>
                </span>
            </label>
        <?php endforeach ?>
    </div>
</fieldset>
