<?php
$bookingReturn = !empty($roomResume);
$readyRooms = array_filter($room_settings['rooms'] ?? [], static fn($room) => (int) $room['is_active'] === 1);
$roomContext = static function () use ($renderedClinicId, $roomResume): void { ?>
    <?= csrf_field() ?>
    <input type="hidden" name="rendered_clinic_id" value="<?= (int) $renderedClinicId ?>">
    <?php if ($roomResume !== null): ?>
        <input type="hidden" name="resume_booking" value="<?= esc($roomResume, 'attr') ?>">
    <?php endif ?>
<?php };
$roomOldName = $roomRecovery['name'] ?? '';
$creatingRoom = ($roomRecovery['room_action'] ?? null) === 'create';
$roomErrors = $roomRecovery['errors'] ?? [];
?>
<section class="form-section" id="treatment-rooms" aria-labelledby="treatment-rooms-title">
    <header class="settings-panel-heading"><div><h2 id="treatment-rooms-title"><?= esc(lang('ClinicRooms.title')) ?> (<?= count(array_filter($room_settings['rooms'] ?? [], static fn($room) => (int) $room['is_active'] === 1)) ?>)</h2><p><?= esc(lang('ClinicRooms.help')) ?></p></div></header>
    <?php if ($bookingReturn): ?>
        <a class="button secondary" referrerpolicy="no-referrer" href="<?= esc(base_url('appointment/create?resume_booking=' . $roomResume), 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.backToBooking')) ?></a>
    <?php endif ?>
    <?php if (empty($room_settings['ready'])): ?>
        <p class="settings-warning" role="status"><?= esc(lang('ClinicRooms.schemaMissing')) ?></p>
    <?php elseif ($bookingReturn && $readyRooms): ?>
        <p role="status"><?= esc(lang('Studio.roomAlreadyReady')) ?></p>
    <?php else: ?>
        <?php if (empty($room_settings['rooms'])): ?><p><?= esc(lang('ClinicRooms.empty')) ?></p><?php endif ?>
        <?php foreach ($room_settings['rooms'] as $room): $roomId = (int) $room['id'];
            if ($bookingReturn && (int) $room['is_active'] === 1) continue;
            $retained = ($roomRecovery['room_id'] ?? null) === $roomId && $roomRecovery['room_action'] === 'rename'; ?>
            <form method="post" action="<?= base_url('settings/rooms') ?>" data-settings-form<?= $retained ? ' data-recovered' : '' ?>>
                <?php $roomContext(); ?><input type="hidden" name="room_id" value="<?= $roomId ?>">
                <input type="hidden" name="settings_revision" value="<?= esc(\App\Libraries\ClinicSettingsReview::room((int) $renderedClinicId, $room), 'attr') ?>">
                <div class="settings-room-fields">
                    <div class="form-field"><label for="setting-room-name-<?= $roomId ?>"><?= esc(lang('ClinicRooms.name')) ?> · <?= esc(lang((int) $room['is_active'] === 1 ? 'ClinicRooms.active' : 'ClinicRooms.retired')) ?></label>
                        <input id="setting-room-name-<?= $roomId ?>" name="room_name" value="<?= esc($retained ? $roomOldName : $room['name'], 'attr') ?>" required maxlength="100" <?= isset($roomErrors['room-name-' . $roomId]) ? 'aria-invalid="true"' : '' ?> <?= $settingsEdit && !$bookingReturn ? '' : 'disabled' ?>>
                    </div>
                    <?php if ($settingsEdit): ?><div class="settings-save settings-room-actions">
                        <?php if (!$bookingReturn): ?><button class="button secondary" type="submit" name="room_action" value="rename"><?= esc(lang('ClinicRooms.rename')) ?></button><?php endif ?>
                        <?php if ((int) $room['is_active'] === 0): ?><button class="button secondary" type="submit" name="room_action" value="reactivate" formnovalidate><?= esc(lang('ClinicRooms.reactivate')) ?></button><?php endif ?>
                    </div><?php endif ?>
                </div>
            </form>
            <?php if ($settingsEdit && (int) $room['is_active'] === 1): ?><form method="post" action="<?= base_url('settings/preview-schedule-impact') ?>" data-settings-form>
                <?= csrf_field() ?><input type="hidden" name="rendered_clinic_id" value="<?= (int) ($renderedClinicId ?? session('active_clinic_id')) ?>"><input type="hidden" name="target_type" value="room_retirement"><input type="hidden" name="room_id" value="<?= $roomId ?>">
                <button class="button secondary" type="submit"><?= esc(lang('ClinicRooms.retire')) ?> · <?= esc($room['name']) ?></button>
            </form><?php endif ?>
        <?php endforeach ?>
        <?php if ($settingsEdit): ?>
            <form method="post" action="<?= base_url('settings/rooms') ?>" data-settings-form<?= $creatingRoom ? ' data-recovered' : '' ?>>
                <?php $roomContext(); ?><input type="hidden" name="room_action" value="create">
                <div class="settings-room-fields"><div class="form-field"><label for="setting-room-name-new"><?= esc(lang('ClinicRooms.newName')) ?></label>
                    <input id="setting-room-name-new" name="room_name" <?= $bookingReturn ? 'autofocus' : '' ?> required maxlength="100" <?= isset($roomErrors['room-name-new']) ? 'aria-invalid="true"' : '' ?> value="<?= esc($creatingRoom ? $roomOldName : '', 'attr') ?>">
                </div><div class="settings-save settings-room-actions"><button class="button primary" type="submit"><?= esc(lang($bookingReturn ? 'DoctorScheduleSettings.roomAndReturn' : 'ClinicRooms.create')) ?></button></div></div>
            </form>
        <?php endif ?>
    <?php endif ?>
</section>
