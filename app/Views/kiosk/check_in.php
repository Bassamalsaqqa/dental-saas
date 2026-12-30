<?= $this->extend('layouts/kiosk') ?>
<?= $this->section('content') ?>
<?php
helper('asset');
$ar = str_starts_with($locale ?? 'ar', 'ar');
$verified = !empty($pin_verified);
$done = $verified && !empty($completion);
$choose = !empty($choices) || !empty($ambiguous);
$selected = !empty($patients);
$task = match (true) {
    !$verified => 'enterClinicPin',
    $done => 'completionTitle',
    $choose => 'selectPatient',
    $selected => 'visitTitle',
    default => 'checkIn',
};
$base = 'kiosk/' . $clinic['uuid'] . '/';
$logo = $settings['clinic_logo_path'] ?? '';
$clinicName = $settings['clinic_name'] ?? $clinic['name'];
$sessionId = $activity_key ?? '';
?>
<?php if ($verified): ?>
    <div id="kioskPrivacyFallback">
        <section class="kiosk-main kiosk-panel">
            <p><?= esc(lang('Kiosk.guardFallback')) ?></p>
            <a class="kiosk-button" href="<?= base_url($base . 'check-in/reset') ?>"><?= esc(lang('Kiosk.finishSession')) ?></a>
        </section>
    </div>
<?php endif ?>
<div id="kioskSessionRoot"<?= !$selected && !$choose ? ' class="kiosk-entry"' : '' ?><?= $verified ? ' hidden' : '' ?> data-remaining-ms="<?= isset($deadline) ? max(0, (int)(($deadline-microtime(true))*1000)) : '' ?>"
     data-pin-verified="<?= $verified ? '1' : '0' ?>" data-reset-url="<?= esc(base_url($base . 'check-in/reset'), 'attr') ?>"
     data-timeout-ms="<?= \App\Controllers\Kiosk::PATIENT_IDLE_SECONDS * 1000 ?>"
     data-activity-url="<?= esc(base_url($base . 'activity'), 'attr') ?>" data-activity-key="<?= esc($sessionId, 'attr') ?>">
    <header class="kiosk-header">
        <div class="kiosk-clinic-brand">
            <?php if ($logo !== ''): ?>
                <img src="<?= esc(preg_match('~^https?://~', $logo) ? $logo : base_url(ltrim($logo, '/')), 'attr') ?>"
                     referrerpolicy="no-referrer" alt="">
            <?php else: ?>
                <bdi dir="ltr" class="kiosk-brand-mark"><?php require APPPATH . 'Views/layouts/partials/studio_mark.php'; ?>denta<span>+</span></bdi>
            <?php endif ?>
            <bdi><?= esc($clinicName) ?></bdi>
        </div>
        <?php if ($verified && !$done && ($selected || $choose)): ?>
            <a class="kiosk-button" href="<?= base_url($base . 'check-in/reset') ?>"><?= esc(lang('Kiosk.finishSession')) ?></a>
        <?php endif ?>
        <a class="kiosk-language" href="<?= base_url($base . 'check-in?lang=' . ($ar ? 'en' : 'ar')) ?>"
           lang="<?= $ar ? 'en' : 'ar' ?>" dir="auto"><?php
            if ($selected || $choose || $done) echo $ar ? 'Restart in English' : 'البدء من جديد بالعربية';
            else echo $ar ? 'English' : 'العربية';
        ?></a>
    </header>
    <main class="kiosk-main <?= $selected ? 'kiosk-wide' : '' ?>" id="main">
        <h1 tabindex="-1"><?= esc(lang('Kiosk.' . $task)) ?></h1>
        <?php foreach (['success','error'] as $kind): if (session($kind)): ?>
            <p class="kiosk-note <?= $kind === 'error' ? 'is-error' : '' ?>" role="<?= $kind === 'error' ? 'alert' : 'status' ?>" tabindex="-1">
                <?= esc(session($kind)) ?>
            </p>
        <?php endif; endforeach ?>
        <?php if (!$verified): ?>
            <form class="kiosk-form kiosk-panel" action="<?= base_url($base . 'unlock') ?>" method="post">
                <?= csrf_field() ?>
                <p><?= esc(lang('Kiosk.staffUnlock')) ?></p>
                <label for="kiosk-pin"><?= esc(lang('Kiosk.clinicPin')) ?></label>
                <input id="kiosk-pin" type="password" name="kiosk_pin" dir="ltr" inputmode="numeric" required autocomplete="off">
                <button class="kiosk-button" type="submit"><?= esc(lang('Kiosk.unlockKiosk')) ?></button>
            </form>
        <?php elseif ($done): ?>
            <section class="kiosk-panel kiosk-completed">
                <p><?= esc(lang('Kiosk.completionNextStepHelp')) ?></p>
                <a class="kiosk-button" href="<?= base_url($base . 'check-in/reset') ?>"><?= esc(lang('Kiosk.finishSession')) ?></a>
            </section>
        <?php elseif ($choose): ?>
            <form class="kiosk-panel kiosk-form" method="post" action="<?= base_url($base . 'lookup') ?>" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="activity_key" value="<?= esc($sessionId, 'attr') ?>">
                <?php if (!empty($ambiguous)): ?><p class="kiosk-note" role="status"><?= esc(lang('Kiosk.sameName')) ?></p><?php endif ?>
                <?php if (!empty($choices)): ?>
                    <label for="kioskPatientSelect"><?= esc(lang('Kiosk.resultsFor')) ?> <bdi dir="ltr"><?= esc($lookup_phone) ?></bdi></label>
                    <select name="patient_id" id="kioskPatientSelect" required autofocus>
                        <option value=""><?= esc(lang('Kiosk.selectPatient')) ?></option>
                        <?php foreach ($choices as $choice): ?>
                            <option value="<?= (int) $choice['id'] ?>" dir="auto"><?= esc($choice['name']) ?></option>
                        <?php endforeach ?>
                    </select>
                    <button class="kiosk-button" name="step" value="select"><?= esc(lang('Kiosk.findRecord')) ?></button>
                <?php endif ?>
                <?php foreach (['previous'=>$previous,'next'=>$next] as $step=>$available): if ($available): ?>
                    <button class="kiosk-button secondary" formnovalidate name="step" value="<?= $step ?>"><?= esc(lang('Kiosk.' . $step)) ?></button>
                <?php endif; endforeach ?>
            </form>
        <?php elseif ($selected): ?>
            <?php require __DIR__ . '/visit.php'; ?>
        <?php else: ?>
            <form class="kiosk-panel kiosk-form" id="kioskLookupForm" action="<?= base_url($base . 'lookup') ?>" method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="start" value="<?= esc($start ?? '', 'attr') ?>">
                <label for="kioskPhoneInput"><?= esc(lang('Kiosk.mobileNumber')) ?></label>
                <input id="kioskPhoneInput" type="tel" dir="ltr" name="phone" inputmode="tel" required maxlength="20"
                       placeholder="<?= esc(lang('Kiosk.mobilePlaceholder'), 'attr') ?>" autocomplete="off">
                <div class="kiosk-keypad" dir="ltr" role="group" aria-label="<?= esc(lang('Studio.kkKeypad'), 'attr') ?>" hidden>
                    <?php foreach (['1','2','3','4','5','6','7','8','9','clear','0','back'] as $key): ?>
                        <button class="kiosk-key" type="button" data-key="<?= $key ?>">
                            <?= esc($key === 'clear' ? lang('Kiosk.clear') : ($key === 'back' ? lang('Kiosk.back') : $key)) ?>
                        </button>
                    <?php endforeach ?>
                </div>
                <button class="kiosk-button" type="submit"><?= esc(lang('Kiosk.findRecord')) ?></button>
            </form>
        <?php endif ?>
        <footer class="kiosk-footer">
            <?php if ($verified && !$done): ?><p><?= esc(lang('Studio.kkPrivacy')) ?></p><?php endif ?>
            <p><?= esc(lang('Studio.kkReceptionHelp')) ?></p>
        </footer>
    </main>
    <?php if ($verified && $selected && !empty($contracts[0])): ?>
        <?php $plan = $contracts[0]; require __DIR__ . '/review.php'; ?>
    <?php endif ?>
</div>
<script type="application/json" id="kiosk-labels"><?= json_encode([
    'required' => lang('Kiosk.msgSignatureRequired'), 'unreadable' => lang('Studio.crSignatureUnreadable'),
    'pending'=>lang('Kiosk.pending'), 'saveUncertain'=>lang('Kiosk.saveUncertain'), 'signUncertain'=>lang('Kiosk.signUncertain'),
    'openLatest'=>lang('Kiosk.openLatest'),
    'signed'=>lang('Kiosk.msgContractSigned'), 'updated'=>lang('Kiosk.msgDetailsUpdated'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script src="<?= base_url('assets/js/studio-kiosk-access.js') ?>?v=<?= esc(asset_version('assets/js/studio-kiosk-access.js'), 'attr') ?>" defer></script>
<?= $this->endSection() ?>
