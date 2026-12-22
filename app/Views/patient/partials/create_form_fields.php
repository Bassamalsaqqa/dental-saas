<?php
$validation = $validation ?? null;
$fieldErrors = is_array($errors ?? null) ? $errors : (function_exists('session') && is_array(session('errors')) ? session('errors') : []);
if ($validation instanceof \CodeIgniter\Validation\ValidationInterface) {
    $fieldErrors = array_merge($fieldErrors, $validation->getErrors());
}
$fieldError = static fn(string $field): string => (isset($fieldErrors[$field]) && is_string($fieldErrors[$field])) ? $fieldErrors[$field] : '';
$optionalFieldKeys = [
    'email',
    'city',
    'insurance_provider',
    'insurance_number',
    'notes',
    'alert_has_allergies',
    'alert_allergies_details',
    'alert_taking_medications',
    'alert_medications_details',
    'alert_blood_thinners',
    'alert_blood_thinners_details',
    'alert_diabetes',
    'alert_diabetes_details',
    'alert_high_blood_pressure',
    'alert_blood_pressure_details',
    'alert_heart_condition',
    'alert_heart_condition_details',
    'alert_pregnant',
    'alert_pregnancy_details',
    'alert_anesthesia_problem',
    'alert_anesthesia_problem_details',
];
$optionalEnabledByOld = false;
foreach ($optionalFieldKeys as $fieldKey) {
    if (old($fieldKey) !== null && old($fieldKey) !== '') {
        $optionalEnabledByOld = true;
        break;
    }
}
$alertBoolChecked = static function (string $key): bool {
    $value = old($key);
    return in_array($value, ['1', 1, true, 'true', 'on', 'yes'], true);
};
$sectionClass = $sectionClass ?? 'rounded-xl border border-slate-200 bg-slate-50/60 p-6 md:p-7';
$inputClass = $inputClass ?? 'w-full px-4 py-3 bg-white border rounded-xl focus:outline-none focus:ring-4 focus:ring-blue-500/20 focus:border-blue-500 transition-all duration-200';
$plainInputClass = $plainInputClass ?? 'w-full px-4 py-3 bg-white border border-gray-300 rounded-xl';
?>

<section class="<?= esc($sectionClass) ?>">
    <h4 class="text-lg font-bold text-gray-900 mb-5 flex items-center gap-2">
        <i class="fas fa-asterisk text-xs text-blue-600"></i>
        <span><?= esc(lang('UI.patientRequiredInformation')) ?></span>
    </h4>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div>
            <label for="phone" class="block text-sm font-bold text-gray-700 mb-2"><?= esc(lang('UI.patientPhoneNumber')) ?> *</label>
            <input
                id="phone"
                name="phone"
                type="tel"
                required
                minlength="9"
                maxlength="15"
                inputmode="numeric"
                pattern="[0-9٠-٩۰-۹]{9,15}" dir="ltr" autocomplete="off"
                value="<?= old('phone') ?>"
                aria-invalid="<?= $fieldError('phone') !== '' ? 'true' : 'false' ?>"
                class="<?= esc($inputClass) ?> <?= $fieldError('phone') !== '' ? 'border-red-500' : 'border-gray-300' ?>"
            >
            <?php if ($fieldError('phone') !== ''): ?>
                <p class="text-red-500 text-sm mt-2"><?= esc($fieldError('phone')) ?></p>
            <?php endif; ?>
        </div>

        <div>
            <label for="first_name" class="block text-sm font-bold text-gray-700 mb-2"><?= esc(lang('UI.patientFirstName')) ?> *</label>
            <input id="first_name" name="first_name" type="text" required value="<?= old('first_name') ?>" aria-invalid="<?= $fieldError('first_name') !== '' ? 'true' : 'false' ?>" class="<?= esc($inputClass) ?> <?= $fieldError('first_name') !== '' ? 'border-red-500' : 'border-gray-300' ?>">
            <?php if ($fieldError('first_name') !== ''): ?>
                <p class="text-red-500 text-sm mt-2"><?= esc($fieldError('first_name')) ?></p>
            <?php endif; ?>
        </div>

        <div>
            <label for="last_name" class="block text-sm font-bold text-gray-700 mb-2"><?= esc(lang('UI.patientLastName')) ?> *</label>
            <input id="last_name" name="last_name" type="text" required value="<?= old('last_name') ?>" aria-invalid="<?= $fieldError('last_name') !== '' ? 'true' : 'false' ?>" class="<?= esc($inputClass) ?> <?= $fieldError('last_name') !== '' ? 'border-red-500' : 'border-gray-300' ?>">
            <?php if ($fieldError('last_name') !== ''): ?>
                <p class="text-red-500 text-sm mt-2"><?= esc($fieldError('last_name')) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mt-6">
        <div>
            <label for="date_of_birth" class="block text-sm font-bold text-gray-700 mb-2"><?= esc(lang('UI.patientDateOfBirth')) ?> *</label>
            <input id="date_of_birth" name="date_of_birth" type="text" data-clinic-date="1" required value="<?= old('date_of_birth') ?>" aria-invalid="<?= $fieldError('date_of_birth') !== '' ? 'true' : 'false' ?>" class="<?= esc($inputClass) ?> <?= $fieldError('date_of_birth') !== '' ? 'border-red-500' : 'border-gray-300' ?>">
            <?php if ($fieldError('date_of_birth') !== ''): ?>
                <p class="text-red-500 text-sm mt-2"><?= esc($fieldError('date_of_birth')) ?></p>
            <?php endif; ?>
        </div>

        <div data-select2-dropdown-parent>
            <label for="gender" class="block text-sm font-bold text-gray-700 mb-2"><?= esc(lang('UI.patientGender')) ?> *</label>
            <select id="gender" name="gender" data-force-select2 required aria-invalid="<?= $fieldError('gender') !== '' ? 'true' : 'false' ?>" class="<?= esc($inputClass) ?> <?= $fieldError('gender') !== '' ? 'border-red-500' : 'border-gray-300' ?>">
                <option value=""><?= esc(lang('UI.patientSelect')) ?></option>
                <?php foreach(['male'=>'patientMale','female'=>'patientFemale','other'=>'patientOther'] as $value=>$label): ?><option value="<?= $value ?>" <?= old('gender') === $value ? 'selected' : '' ?>><?= esc(lang('UI.'.$label)) ?></option><?php endforeach; ?>
            </select>
            <?php if ($fieldError('gender') !== ''): ?>
                <p class="text-red-500 text-sm mt-2"><?= esc($fieldError('gender')) ?></p>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="<?= esc($sectionClass) ?>">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between mb-4">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 bg-gradient-to-br from-indigo-500 to-blue-600 rounded-xl flex items-center justify-center text-white">
                <i class="fas fa-sliders-h"></i>
            </div>
            <div>
                <h4 class="text-lg font-bold text-gray-900"><?= esc(lang('UI.patientOptionalInformation')) ?></h4>
                <p class="text-sm text-gray-500"><?= esc(lang('UI.patientEnableOnlyWhenNeeded')) ?></p>
            </div>
        </div>
        <label class="inline-flex items-center gap-3 cursor-pointer">
            <input type="checkbox" id="optionalEnabled" class="sr-only" <?= $optionalEnabledByOld ? 'checked' : '' ?>>
            <div id="optionalTrack" class="toggle-track w-11 h-6 bg-gray-200 rounded-full relative">
                <div id="optionalDot" class="toggle-dot absolute left-1 top-1 bg-white w-4 h-4 rounded-full"></div>
            </div>
            <span class="text-sm font-semibold text-gray-700"><?= esc(lang('UI.patientEnable')) ?></span>
        </label>
    </div>

    <div id="optionalSection" class="hidden space-y-6">
        <div>
            <h5 class="text-sm font-semibold text-gray-700 mb-3"><?= esc(lang('UI.patientContactDetails')) ?></h5>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label for="email" class="block text-sm font-medium text-gray-700 mb-2"><?= esc(lang('UI.patientEmail')) ?></label>
                    <input id="email" name="email" type="email" value="<?= old('email') ?>" aria-invalid="<?= $fieldError('email') !== '' ? 'true' : 'false' ?>" class="<?= esc($plainInputClass) ?> <?= $fieldError('email') !== '' ? 'border-red-500' : '' ?>">
                    <?php if ($fieldError('email') !== ''): ?>
                        <p class="text-red-500 text-sm mt-2"><?= esc($fieldError('email')) ?></p>
                    <?php endif; ?>
                </div>
                <div>
                    <label for="city" class="block text-sm font-medium text-gray-700 mb-2"><?= esc(lang('UI.patientCity')) ?></label>
                    <input id="city" name="city" type="text" value="<?= old('city') ?>" class="<?= esc($plainInputClass) ?>">
                </div>
            </div>
        </div>

        <div>
            <h5 class="text-sm font-semibold text-gray-700 mb-3"><?= esc(lang('UI.patientMedicalAlertsQuickCheck')) ?></h5>
            <div class="rounded-xl border border-slate-200 bg-white p-4 md:p-5">
                <div class="grid grid-cols-1 xl:grid-cols-2 gap-3 items-start" data-medical-alert-grid>
                    <?php
                    $medicalAlertItems = [
                        [
                            'key' => 'alert_has_allergies',
                            'icon' => 'fas fa-allergies',
                            'icon_class' => 'text-red-500',
                            'label' => lang('UI.patientAnyAllergies'),
                            'detail_name' => 'alert_allergies_details',
                            'detail_label' => lang('UI.patientAllergyDetails'),
                            'detail_type' => 'textarea',
                        ],
                        [
                            'key' => 'alert_taking_medications',
                            'icon' => 'fas fa-pills',
                            'icon_class' => 'text-blue-500',
                            'label' => lang('UI.patientTakingMedications'),
                            'detail_name' => 'alert_medications_details',
                            'detail_label' => lang('UI.patientMedicationDetails'),
                            'detail_type' => 'textarea',
                        ],
                        [
                            'key' => 'alert_blood_thinners',
                            'icon' => 'fas fa-tint',
                            'icon_class' => 'text-rose-500',
                            'label' => lang('UI.patientTakingBloodThinners'),
                            'detail_name' => 'alert_blood_thinners_details',
                            'detail_label' => lang('UI.patientBloodThinnerDetails'),
                            'detail_type' => 'input',
                        ],
                        [
                            'key' => 'alert_diabetes',
                            'icon' => 'fas fa-syringe',
                            'icon_class' => 'text-amber-500',
                            'label' => lang('UI.patientDiabetes'),
                            'detail_name' => 'alert_diabetes_details',
                            'detail_label' => lang('UI.patientDiabetesDetails'),
                            'detail_type' => 'input',
                        ],
                        [
                            'key' => 'alert_high_blood_pressure',
                            'icon' => 'fas fa-heartbeat',
                            'icon_class' => 'text-pink-500',
                            'label' => lang('UI.patientHighBloodPressure'),
                            'detail_name' => 'alert_blood_pressure_details',
                            'detail_label' => lang('UI.patientBloodPressureDetails'),
                            'detail_type' => 'input',
                        ],
                        [
                            'key' => 'alert_heart_condition',
                            'icon' => 'fas fa-heart',
                            'icon_class' => 'text-red-600',
                            'label' => lang('UI.patientHeartCondition'),
                            'detail_name' => 'alert_heart_condition_details',
                            'detail_label' => lang('UI.patientHeartConditionDetails'),
                            'detail_type' => 'textarea',
                        ],
                        [
                            'key' => 'alert_pregnant',
                            'icon' => 'fas fa-baby',
                            'icon_class' => 'text-fuchsia-500',
                            'label' => lang('UI.patientPregnant'),
                            'detail_name' => 'alert_pregnancy_details',
                            'detail_label' => lang('UI.patientPregnancyDetails'),
                            'detail_type' => 'input',
                            'pregnancy_only' => true,
                        ],
                        [
                            'key' => 'alert_anesthesia_problem',
                            'icon' => 'fas fa-mask-face',
                            'icon_class' => 'text-indigo-500',
                            'label' => lang('UI.patientAnesthesiaProblem'),
                            'detail_name' => 'alert_anesthesia_problem_details',
                            'detail_label' => lang('UI.patientAnesthesiaReactionDetails'),
                            'detail_type' => 'textarea',
                        ],
                    ];
                    ?>
                    <?php foreach ($medicalAlertItems as $item): ?>
                        <?php
                        $isChecked = $alertBoolChecked($item['key']);
                        $detailVisible = $isChecked;
                        $isPregnancyOnly = !empty($item['pregnancy_only']);
                        ?>
                        <div
                            class="rounded-lg border border-slate-200 bg-slate-50/70 p-3"
                            data-medical-alert-item
                            <?= $isPregnancyOnly ? 'data-pregnancy-only="1"' : '' ?>
                        >
                            <div class="flex items-center justify-between gap-3">
                                <label for="<?= esc($item['key']) ?>" class="text-sm font-medium text-gray-700 leading-snug flex items-start gap-2">
                                    <i class="<?= esc($item['icon']) ?> <?= esc($item['icon_class'] ?? 'text-slate-500') ?> mt-0.5 w-4 text-center"></i>
                                    <span><?= esc($item['label']) ?></span>
                                </label>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="text-xs font-semibold text-gray-500"><?= esc(lang('UI.patientNo')) ?></span>
                                    <label class="inline-flex items-center cursor-pointer">
                                        <input type="hidden" name="<?= esc($item['key']) ?>" value="0">
                                        <input
                                            type="checkbox"
                                            id="<?= esc($item['key']) ?>"
                                            name="<?= esc($item['key']) ?>"
                                            value="1"
                                            class="sr-only medical-alert-toggle"
                                            data-track-id="<?= esc($item['key']) ?>_track"
                                            data-dot-id="<?= esc($item['key']) ?>_dot"
                                            data-detail-target="<?= esc($item['detail_name']) ?>_wrap"
                                            <?= $isChecked ? 'checked' : '' ?>
                                        >
                                        <div id="<?= esc($item['key']) ?>_track" class="toggle-track w-11 h-6 <?= $isChecked ? 'bg-blue-500' : 'bg-gray-200' ?> rounded-full relative">
                                            <div id="<?= esc($item['key']) ?>_dot" class="toggle-dot absolute left-1 top-1 bg-white w-4 h-4 rounded-full" style="transform: <?= $isChecked ? (!empty($is_rtl) ? 'translateX(-20px)' : 'translateX(20px)') : 'translateX(0)' ?>;"></div>
                                        </div>
                                    </label>
                                    <span class="text-xs font-semibold text-blue-700"><?= esc(lang('UI.patientYes')) ?></span>
                                </div>
                            </div>

                            <div
                                id="<?= esc($item['detail_name']) ?>_wrap"
                                class="mt-3 <?= $detailVisible ? '' : 'hidden' ?>"
                                data-medical-alert-detail-wrap
                            >
                                <label for="<?= esc($item['detail_name']) ?>" class="block text-xs font-semibold text-gray-600 mb-2">
                                    <?= esc($item['detail_label']) ?>
                                </label>
                                <?php if ($item['detail_type'] === 'textarea'): ?>
                                    <textarea
                                        id="<?= esc($item['detail_name']) ?>"
                                        name="<?= esc($item['detail_name']) ?>"
                                        rows="2"
                                        class="w-full px-3 py-2.5 text-sm bg-white border border-gray-300 rounded-xl"
                                        <?= $detailVisible ? '' : 'disabled' ?>
                                    ><?= esc(old($item['detail_name'])) ?></textarea>
                                <?php else: ?>
                                    <input
                                        id="<?= esc($item['detail_name']) ?>"
                                        name="<?= esc($item['detail_name']) ?>"
                                        type="text"
                                        value="<?= esc(old($item['detail_name'])) ?>"
                                        class="w-full px-3 py-2.5 text-sm bg-white border border-gray-300 rounded-xl"
                                        <?= $detailVisible ? '' : 'disabled' ?>
                                    >
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div>
            <h5 class="text-sm font-semibold text-gray-700 mb-3"><?= esc(lang('UI.patientInsuranceNotes')) ?></h5>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label for="insurance_provider" class="block text-sm font-medium text-gray-700 mb-2"><?= esc(lang('UI.patientInsuranceProvider')) ?></label>
                    <input id="insurance_provider" name="insurance_provider" type="text" value="<?= old('insurance_provider') ?>" class="<?= esc($plainInputClass) ?>">
                </div>
                <div>
                    <label for="insurance_number" class="block text-sm font-medium text-gray-700 mb-2"><?= esc(lang('UI.patientInsuranceNumber')) ?></label>
                    <input id="insurance_number" name="insurance_number" type="text" value="<?= old('insurance_number') ?>" class="<?= esc($plainInputClass) ?>">
                </div>
                <div class="md:col-span-2">
                    <label for="notes" class="block text-sm font-medium text-gray-700 mb-2"><?= esc(lang('UI.patientNotes')) ?></label>
                    <textarea id="notes" name="notes" rows="3" class="<?= esc($plainInputClass) ?>"><?= old('notes') ?></textarea>
                </div>
            </div>
        </div>
    </div>
</section>
