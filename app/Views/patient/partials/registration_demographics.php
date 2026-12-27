        <div class="form-field form-field--date">
            <label for="date_of_birth"><?= esc(lang('UI.patientDateOfBirth')) ?> <?php if (!in_array('date_of_birth', $deferred, true)): ?><span aria-hidden="true">*</span><?php endif ?></label>
            <input id="date_of_birth" name="date_of_birth" type="date" data-clinic-date="1" autocomplete="off" <?= in_array('date_of_birth', $deferred, true) ? '' : 'required' ?> value="<?= esc($dobValue,'attr') ?>" aria-invalid="<?= isset($studioFormErrors['date_of_birth'])?'true':'false' ?>" <?= isset($studioFormErrors['date_of_birth'])?'aria-describedby="date_of_birth-error"':'' ?>>
            <?php if(isset($studioFormErrors['date_of_birth'])): ?><p class="field-error" id="date_of_birth-error"><?= esc($studioFormErrors['date_of_birth']) ?></p><?php endif; ?>
            <?php if($dob!==''&&$dobValue===''): ?><p class="field-error"><?= esc(lang('Studio.previousEntry',['value'=>$dob])) ?></p><?php endif; ?>
        </div>
        <div class="form-field form-field--choice">
            <label for="gender"><?= esc(lang('UI.patientGender')) ?> <?php if (!in_array('gender', $deferred, true)): ?><span aria-hidden="true">*</span><?php endif ?></label>
            <select id="gender" name="gender" data-force-select2 <?= in_array('gender', $deferred, true) ? '' : 'required' ?> aria-invalid="<?= isset($studioFormErrors['gender'])?'true':'false' ?>" <?= isset($studioFormErrors['gender'])?'aria-describedby="gender-error"':'' ?>>
                <option value=""><?= esc(lang('Studio.chooseOption')) ?></option>
                <?php foreach(['male'=>'patientMale','female'=>'patientFemale','other'=>'patientOther'] as $value=>$label): ?><option value="<?= $value ?>" <?= $studioValue('gender')===$value?'selected':'' ?>><?= esc(lang('UI.'.$label)) ?></option><?php endforeach; ?>
            </select>
            <?php if(isset($studioFormErrors['gender'])): ?><p class="field-error" id="gender-error"><?= esc($studioFormErrors['gender']) ?></p><?php endif; ?>
        </div>
