<?php
$patientId = (int) $patients[0];
$patientFields = static function () use ($patientId, $sessionId): void { ?>
    <?= csrf_field() ?>
    <input type="hidden" name="activity_key" value="<?= esc($sessionId, 'attr') ?>">
    <input type="hidden" name="patient_id" value="<?= $patientId ?>">
<?php };
?>
<header class="kiosk-identity">
    <strong><bdi><?= esc($display_name ?? '') ?></bdi></strong>
    <bdi dir="ltr" id="kiosk-masked-phone"><?= esc($lookup_phone ?? '') ?></bdi>
</header>
<section class="kiosk-panel">
    <h2><?= esc(lang('Kiosk.actionConfirmVisit')) ?></h2>
    <?php if (empty($appointments)): ?>
        <p><?= esc(lang('Kiosk.todayOnly')) ?></p>
    <?php endif ?>
    <?php foreach ($appointments as $appointment): ?>
        <article class="kiosk-record">
            <div>
                <strong><bdi dir="ltr"><?= esc($appointment['appointment_time']) ?></bdi> · <bdi dir="ltr"><?= esc($appointment['appointment_date']) ?></bdi></strong>
                <p><bdi><?= esc($appointment['appointment_type']) ?></bdi> · <?= esc($appointment['status_label']) ?></p>
            </div>
            <?php if (!empty($appointment['can_confirm'])): ?>
                <form action="<?= base_url($base . 'confirm') ?>" method="post">
                    <?php $patientFields(); ?>
                    <input type="hidden" name="appointment_id" value="<?= (int) $appointment['id'] ?>">
                    <button class="kiosk-button" type="submit"><?= esc(lang('Kiosk.confirmToday')) ?></button>
                </form>
            <?php else: ?>
                <span><?= esc(lang('Kiosk.confirmAvailableOnDay')) ?></span>
            <?php endif ?>
        </article>
    <?php endforeach ?>
</section>
<?php if (!empty($has_draft)): ?>
    <section class="kiosk-panel" id="kioskContracts">
        <h2><?= esc(lang('Kiosk.treatmentPlan')) ?></h2>
        <div id="kioskContractList" tabindex="-1">
            <p id="kioskPlanChanged" tabindex="-1" role="alert" hidden></p>
            <form method="post" action="<?= base_url($base . 'lookup') ?>">
                <?php $patientFields(); ?>
                <input type="hidden" name="step" value="review">
                <?php if (empty($contracts)): ?>
                    <button class="kiosk-button secondary" type="submit"><?= esc(lang('Kiosk.reviewOnly')) ?></button>
                <?php else: ?>
                    <button class="kiosk-button secondary" type="button" aria-haspopup="dialog" id="kiosk-open-review">
                        <?= esc(lang('Kiosk.reviewOnly')) ?> <bdi dir="ltr">#<?= (int) $contracts[0]['id'] ?></bdi>
                    </button>
                <?php endif ?>
            </form>
        </div>
    </section>
<?php endif ?>
<details class="kiosk-panel">
    <summary><?= esc(lang('Kiosk.updateYourDetails')) ?></summary>
    <p><?= esc(lang('Kiosk.detailsHint')) ?></p>
    <form class="kiosk-form" autocomplete="off" id="kioskDetailsForm" action="<?= base_url($base . 'update-details') ?>" method="post">
        <?php $patientFields(); ?>
        <div class="kiosk-detail-fields">
            <div>
                <label for="kioskPhoneUpdate"><?= esc(lang('Kiosk.mobileNumber')) ?></label>
                <input type="tel" name="phone" id="kioskPhoneUpdate" inputmode="tel" dir="ltr" maxlength="20">
            </div>
            <div>
                <label for="kioskEmailUpdate"><?= esc(lang('Kiosk.email')) ?></label>
                <input type="email" name="email" id="kioskEmailUpdate" dir="ltr">
            </div>
        </div>
        <button class="kiosk-button" type="submit"><?= esc(lang('Kiosk.updateDetailsButton')) ?></button>
        <p role="status" tabindex="-1" id="detailsMessage"></p>
    </form>
</details>
