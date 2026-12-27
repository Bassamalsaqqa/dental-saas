<?php
// A fragment alone can leave the old availability on screen. Re-read only the visit and its validated return context.
[$visitPath, $visitQuery] = array_pad(explode('?', $visitDestination, 2), 2, '');
$refreshVisit = $visitPath . '?availability=' . bin2hex(random_bytes(8))
    . ($visitQuery === 'return_to=dashboard' ? '&return_to=dashboard' : '');
$state = $walk_in_resources['state'] ?? 'failed';
$missingDoctor = !empty($walk_in_resources['doctor_missing']);
$missingRoom = !empty($walk_in_resources['room_missing']);
$message = match ($state) {
    'available' => null,
    'busy' => 'Occupied',
    'closed' => 'Closed',
    'short' => 'Short',
    'setup' => $missingDoctor ? ($missingRoom ? 'MissingBoth' : 'MissingDoctor') : 'MissingRoom',
    default => 'Failed',
};
?>
<fieldset id="assign-chair" tabindex="-1" class="form-section">
    <legend><?= esc(lang('Studio.chooseChair')) ?></legend>
    <?php if ($message): ?>
        <p role="status"><?= esc(lang('Studio.walkIn'.$message)) ?> <?= esc(lang('Studio.walkInWaiting')) ?></p>
    <?php elseif (($transition_retry['message'] ?? '') === 'Studio.walkInBusy'): ?>
        <p class="form-notice form-notice--error" role="alert" tabindex="-1" autofocus><?= esc(lang('Studio.walkInBusy')) ?></p>
    <?php endif ?>
    <?php if ($state === 'setup'):
        $canSetup = !empty($walk_in_setup) && $v4Can('settings', 'view');
        $addDoctor = $missingDoctor && $canSetup && $v4Can('users', 'create');
        $addRoom = $missingRoom && $canSetup && $v4Can('settings', 'edit');
    ?>
        <?php if ($addDoctor): ?><a class="button secondary" href="<?= esc(base_url('users/create?from=hours'), 'attr') ?>"><?= esc(lang('DoctorScheduleSettings.addDoctor')) ?></a><?php endif ?>
        <?php if ($addRoom): ?><a class="button secondary" href="<?= esc(base_url('settings?tab=hours#setting-room-name-new'), 'attr') ?>"><?= esc(lang('ClinicRooms.create')) ?></a><?php endif ?>
        <?php if (($missingDoctor && !$addDoctor) || ($missingRoom && !$addRoom)): ?><p><?= esc(lang('DoctorScheduling.askManager')) ?></p><?php endif ?>
    <?php elseif (in_array($state, ['available', 'busy'], true)): ?>
        <input type="hidden" name="assign_walk_in" value="1">
        <?php foreach ([
            ['provider_user_id', 'providers', 'user_id', 'DoctorScheduling.doctorRequired', 'DoctorScheduling.selectDoctor'],
            ['room_id', 'rooms', 'id', 'ClinicRooms.required', 'ClinicRooms.select'],
        ] as [$field, $group, $key, $label, $prompt]):
            $free = $walk_in_resources['free'][$group];
        ?>
            <div class="form-field">
                <label for="<?= esc($field) ?>"><?= esc(lang($label)) ?> · <?= esc(lang('Studio.availableNow')) ?> (<?= (int)$free ?>)</label>
                <select id="<?= esc($field) ?>" name="<?= esc($field) ?>" required<?= !$free ? ' disabled' : '' ?>>
                    <option value=""><?= esc(lang($prompt)) ?></option>
                    <?php foreach ($walk_in_resources[$group] as $item):
                        $busy = ($item['busy'] ?? true) !== false;
                        $selected = !$busy && ($transition_retry['chair'][$field] ?? null) === (int)$item[$key];
                    ?>
                        <option value="<?= (int)$item[$key] ?>"<?= $busy ? ' disabled' : ($selected ? ' selected' : '') ?>>
                            <?= esc($item['name']) ?> · <?= esc(lang($busy ? 'Studio.busyNow' : 'Studio.availableNow')) ?>
                        </option>
                    <?php endforeach ?>
                </select>
            </div>
        <?php endforeach ?>
    <?php endif ?>
    <div class="booking-setup-actions">
        <a class="button secondary" href="<?= esc(base_url($refreshVisit).'#assign-chair', 'attr') ?>"><?= esc(lang('Studio.refreshAvailability')) ?></a>
        <?php if ($message): ?><a class="button secondary" href="<?= esc(base_url('dashboard'), 'attr') ?>"><?= esc(lang('Studio.walkInQueue')) ?></a><?php endif ?>
    </div>
</fieldset>
