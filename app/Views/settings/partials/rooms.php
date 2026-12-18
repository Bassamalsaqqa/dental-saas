<?php $roomOldName = old('room_name', ''); $roomOldName = is_string($roomOldName) ? $roomOldName : ''; $roomOldId = old('room_id', ''); $roomOldId = is_scalar($roomOldId) ? (string) $roomOldId : ''; $roomErrors = is_array(session('errors')) ? session('errors') : []; ?>
<section class="form-section" id="treatment-rooms" aria-labelledby="treatment-rooms-title">
    <header class="settings-panel-heading"><div><h2 id="treatment-rooms-title"><?= esc(lang('ClinicRooms.title')) ?> (<?= count(array_filter($room_settings['rooms'] ?? [], static fn($room) => (int) $room['is_active'] === 1)) ?>)</h2><p><?= esc(lang('ClinicRooms.help')) ?></p></div></header>
    <?php if (empty($room_settings['ready'])): ?>
        <p class="settings-warning" role="status"><?= esc(lang('ClinicRooms.schemaMissing')) ?></p>
    <?php else: ?>
        <?php if (empty($room_settings['rooms'])): ?><p><?= esc(lang('ClinicRooms.empty')) ?></p><?php endif ?>
        <?php foreach ($room_settings['rooms'] as $room): $roomId = (int) $room['id'];
            $retained = $roomOldId === (string) $roomId && old('room_action') === 'rename'; ?>
            <form method="post" action="<?= base_url('settings/rooms') ?>" data-settings-form>
                <?= csrf_field() ?><input type="hidden" name="room_id" value="<?= $roomId ?>">
                <div class="settings-room-fields">
                    <div class="form-field"><label for="setting-room-name-<?= $roomId ?>"><?= esc(lang('ClinicRooms.name')) ?> · <?= esc(lang((int) $room['is_active'] === 1 ? 'ClinicRooms.active' : 'ClinicRooms.retired')) ?></label>
                        <input id="setting-room-name-<?= $roomId ?>" name="room_name" value="<?= esc($retained ? $roomOldName : $room['name'], 'attr') ?>" required maxlength="100" <?= isset($roomErrors['room-name-' . $roomId]) ? 'aria-invalid="true"' : '' ?> <?= $settingsEdit ? '' : 'disabled' ?>>
                    </div>
                    <?php if ($settingsEdit): ?><div class="settings-save settings-room-actions">
                        <button class="button secondary" type="submit" name="room_action" value="rename"><?= esc(lang('ClinicRooms.rename')) ?></button>
                        <?php if ((int) $room['is_active'] === 0): ?><button class="button secondary" type="submit" name="room_action" value="reactivate" formnovalidate><?= esc(lang('ClinicRooms.reactivate')) ?></button><?php endif ?>
                    </div><?php endif ?>
                </div>
            </form>
            <?php if ($settingsEdit && (int) $room['is_active'] === 1): ?><form method="post" action="<?= base_url('settings/preview-schedule-impact') ?>" data-settings-form>
                <?= csrf_field() ?><input type="hidden" name="target_type" value="room_retirement"><input type="hidden" name="room_id" value="<?= $roomId ?>">
                <button class="button secondary" type="submit"><?= esc(lang('ClinicRooms.retire')) ?> · <?= esc($room['name']) ?></button>
            </form><?php endif ?>
        <?php endforeach ?>
        <?php if ($settingsEdit): ?>
            <form method="post" action="<?= base_url('settings/rooms') ?>" data-settings-form>
                <?= csrf_field() ?><input type="hidden" name="room_action" value="create">
                <div class="settings-room-fields"><div class="form-field"><label for="setting-room-name-new"><?= esc(lang('ClinicRooms.newName')) ?></label>
                    <input id="setting-room-name-new" name="room_name" required maxlength="100" <?= isset($roomErrors['room-name-new']) ? 'aria-invalid="true"' : '' ?> value="<?= esc(old('room_action') === 'create' ? $roomOldName : '', 'attr') ?>">
                </div><div class="settings-save settings-room-actions"><button class="button primary" type="submit"><?= esc(lang('ClinicRooms.create')) ?></button></div></div>
            </form>
        <?php endif ?>
    <?php endif ?>
</section>
