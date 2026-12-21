<section id="pane-reference" class="messaging-pane form-section">
    <h2><?= $wm('Reference') ?></h2>
    <?php foreach (['WorkflowOwnership','SessionHelp','TestHelp','IdentityHelp','DeliveryRules'] as $key): ?>
        <p class="messaging-guidance"><?= $wm($key) ?></p>
    <?php endforeach ?>
    <a class="button secondary" href="<?= base_url('controlplane/settings?tab=whatsapp-templates&wa_tab=policies') ?>"><?= esc(lang('Studio.psAllPolicies')) ?></a>
</section>
