<?= $this->extend('layouts/studio_access') ?>
<?= $this->section('accessIntroduction') ?>
<?php include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<div class="access-emblem">
<?= $studioIcon('shield') ?>
</div>
<h1>
<?= esc(lang('UI.cpControlPlane')) ?>
</h1>
<p>
<?= esc(lang('UI.cpGlobalAdmin')) ?>
</p>
<div class="access-capabilities">
<?php foreach([['clinic','UI.cpClinics'],['people','UI.cpUsers'],['chart','UI.cpPlans']] as [$icon,$label]): ?>
<div>
<?= $studioIcon($icon) ?>
<span>
<?= esc(lang($label)) ?>
</span>
</div>
<?php endforeach; ?>
</div>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $visiting = !empty($returnFromClinic); $inClinic = isset($switchClinic['id']); ?>
<header>
<h2>
<?= esc(lang($visiting ? 'Studio.returnControlPlane' : 'Studio.platformEnterTitle')) ?>
</h2>
<?php if ($inClinic): ?>
<p style="overflow-wrap:anywhere">
    <?= esc(lang($visiting ? 'Studio.platformViewingClinic' : 'Studio.platformCurrentClinic')) ?>
    <strong><bdi dir="ltr">#<?= (int) $switchClinic['id'] ?></bdi> <bdi><?= esc($switchClinic['name']) ?></bdi></strong>
</p>
<?php endif ?>
<p>
<?= esc(lang($visiting ? 'Studio.platformEndVisitHelp' : 'Studio.platformStartHelp')) ?>
</p>
<?php if (!$visiting): ?>
<p><?= esc(lang($inClinic ? 'Studio.platformEnterHelp' : ($switchClinic['message'] ?? 'Studio.platformSelectHelp'))) ?></p>
<?php endif ?>
</header>
<?php
// Auth may have used the clinic language. Show only its known denial in the platform language.
$entryError = session()->get('error') ? session()->getFlashdata('error') : null;
if ($entryError && in_array($entryError, [
    lang('Auth.platform_admin_required', [], 'en'),
    lang('Auth.platform_admin_required', [], 'ar'),
], true)): ?>
<div class="access-message" role="alert" tabindex="-1" autofocus><?= esc(lang('Auth.platform_admin_required')) ?></div>
<?php elseif (!$visiting && session('platformSwitchChanged') === true): ?>
<div class="access-message" role="alert" tabindex="-1" autofocus><?= esc(lang('Studio.submissionChanged')) ?></div>
<?php endif ?>
<form action="<?= base_url($visiting ? 'controlplane/impersonation/exit' : 'controlplane/enter') ?>" method="post" class="access-form">
<?= csrf_field() ?>
<?php if ($visiting): ?>
<input type="hidden" name="impersonation_visit" value="<?= esc(\App\Libraries\ImpersonationVisit::forForm(), 'attr') ?>">
<?php else: ?>
<?php include APPPATH . 'Views/components/studio_context.php'; ?>
<?php endif ?>
<button type="submit" class="access-button">
<?= esc(lang($visiting ? 'Studio.returnControlPlane' : 'Studio.platformEnter')) ?>
</button>
</form>
<?php if ($inClinic): ?>
<a class="access-back" href="<?= base_url('dashboard') ?>"><?= esc(lang('Studio.deskStay')) ?></a>
<?php elseif (!$visiting): ?>
<a class="access-back" href="<?= base_url('clinic/select') ?>"><?= esc(lang('Studio.chooseClinic')) ?></a>
<?php endif ?>
<div class="access-actions">
<form method="post" action="<?= base_url('auth/logout') ?>"><?= csrf_field() ?><button type="submit" class="access-button secondary">
<?= esc(lang('Studio.signOut')) ?>
</button></form>
</div>
<?= $this->endSection() ?>
