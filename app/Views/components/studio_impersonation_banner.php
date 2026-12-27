<?php if (!empty($studioImpersonating)): ?>
<section class="studio-security-banner" aria-label="<?= esc(lang('Studio.platformViewingClinic'), 'attr') ?>" data-studio-impersonation>
    <div class="studio-security-identity">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 3 4 6v5c0 5 8 10 8 10s8-5 8-10V6z"/><path d="M12 8v5m0 3v.1"/></svg>
        <div class="studio-security-details">
            <strong>
                <span class="studio-security-label"><?= esc(lang('Studio.platformViewingClinic')) ?></span>
                <span class="studio-security-compact"><?= esc(lang('Studio.deskPlatform')) ?></span>
                <bdi><?= esc($operatorName ?? '') ?></bdi>
            </strong>
            <div class="studio-security-clinic">
                <bdi dir="ltr">#<?= (int) session('active_clinic_id') ?></bdi>
                <?php if (trim((string) ($clinic['name'] ?? '')) !== ''): ?>
                    <bdi class="studio-security-name" title="<?= esc($clinic['name'], 'attr') ?>"><?= esc($clinic['name']) ?></bdi>
                <?php endif ?>
            </div>
        </div>
    </div>
    <form action="<?= base_url('controlplane/impersonation/exit') ?>" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="impersonation_visit" value="<?= esc(\App\Libraries\ImpersonationVisit::forForm(), 'attr') ?>">
        <button type="submit" class="studio-security-return"><?= esc(lang('Studio.returnControlPlane')) ?></button>
    </form>
</section>
<?php endif; ?>
