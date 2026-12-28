<?php helper('asset'); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-assistant.css') ?>?v=<?= esc(asset_version('assets/css/studio-assistant.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<section class="clinic-assistant" data-assistant data-marker="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>"
    data-turn="<?= esc(base_url('assistant/turn'), 'attr') ?>" data-payment="<?= esc(base_url('assistant/payment'), 'attr') ?>"
    <?php foreach (['confirm','receipt','retry','pending','unavailable','open','settled','example','verify','listening','typeinstead','billerror','billready','checked'] as $key): ?>
        data-<?= $key ?>="<?= esc(lang('Assistant.'.$key), 'attr') ?>"
    <?php endforeach ?>>
    <header>
        <h1><?= esc(lang('Assistant.title')) ?></h1>
        <button class="button secondary" type="button" data-clear><?= esc(lang('Assistant.clear')) ?></button>
    </header>
    <div><bdi><?= esc($clinic['name'] ?? '') ?></bdi> · <bdi><?= esc(trim(($user->first_name ?? '').' '.($user->last_name ?? ''))) ?></bdi>
        <strong><bdi data-patient></bdi></strong></div>
    <small><?= esc(lang('Assistant.simulation')) ?></small>
    <div role="log" aria-live="polite" tabindex="0"></div>
    <div role="status"></div>
    <div data-actions></div>
    <form autocomplete="off">
        <?= csrf_field() ?>
        <label for="assistant-message"><?= esc(lang('Assistant.message')) ?></label>
        <div><input type="text" id="assistant-message" maxlength="300" dir="auto" required>
        <button type="button" class="button secondary" data-voice hidden aria-pressed="false"><?= esc(lang('Assistant.hold')) ?></button>
        <button class="button primary" type="submit"><?= esc(lang('Assistant.send')) ?></button></div>
        <p data-transcript aria-live="polite"></p>
    </form>
    <form data-document hidden autocomplete="off">
        <p><?= esc(lang('Assistant.documentHelp')) ?></p>
        <div>
            <?php foreach (['supplier','reference','item','quantity','date'] as $field): ?>
                <label><?= esc(lang('Assistant.'.$field)) ?>
                    <input name="<?= $field ?>" type="<?= $field === 'date' ? 'date' : 'text' ?>"
                        <?= $field === 'quantity' ? 'inputmode="numeric"' : '' ?> maxlength="150" required dir="auto">
                </label>
            <?php endforeach ?>
            <label><?= esc(lang('Assistant.method')) ?>
                <select name="method" required>
                    <option value=""></option>
                    <?php foreach (['cash'=>'cash','bank_transfer'=>'transfer','unpaid'=>'unpaid'] as $value=>$key): ?>
                        <option value="<?= $value ?>"><?= esc(lang('Assistant.'.$key)) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
        </div>
        <button type="submit" class="button secondary"><?= esc(lang('Assistant.reviewPurchase')) ?></button>
    </form>
    <details>
        <summary><?= esc(lang('Assistant.billText')) ?></summary>
        <label for="assistant-bill"><?= esc(lang('Assistant.billHelp')) ?></label>
        <textarea id="assistant-bill" data-bill-text dir="auto" rows="6" maxlength="2000" autocomplete="off" spellcheck="false"></textarea>
        <button type="button" class="button secondary" data-read-bill><?= esc(lang('Assistant.prepare')) ?></button>
        <p role="status" data-bill-status></p>
    </details>
    <details>
        <summary><?= esc(lang('Assistant.file')) ?></summary>
        <p><?= esc(lang('Assistant.preview')) ?></p>
        <input type="file" accept="image/jpeg,image/png" aria-label="<?= esc(lang('Assistant.file'), 'attr') ?>">
        <img hidden alt="<?= esc(lang('Assistant.preview'), 'attr') ?>">
    </details>
</section>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script defer src="<?= base_url('assets/js/studio-assistant.js') ?>?v=<?= esc(asset_version('assets/js/studio-assistant.js')) ?>"></script>
<?= $this->endSection() ?>
