<dialog id="form-discard-dialog" class="help-dialog" aria-labelledby="discard-title">
    <header>
        <div>
            <h2 id="discard-title"><?= esc(lang('Studio.discardTitle')) ?></h2>
            <p><?= esc(lang('Studio.discardHelp')) ?></p>
        </div>
        <button type="button" class="icon-button" data-close aria-label="<?= esc(lang('Studio.close'), 'attr') ?>"><?= $studioIcon('close') ?></button>
    </header>
    <div class="discard-actions">
        <button type="button" class="button secondary" data-discard-stay><?= esc(lang('Studio.keepEditing')) ?></button>
        <button type="button" class="button primary" data-discard-confirm><?= esc(lang('Studio.discardChanges')) ?></button>
    </div>
</dialog>
