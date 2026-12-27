<select required name="destination_patient" id="replacementPatient" data-studio-patient-picker data-show-patient-code
    data-url="<?= base_url('api/search/patients') ?>" data-no-phone="<?= esc(lang('UI.patientNoPhone'), 'attr') ?>"
    data-placeholder="<?= esc(lang('Finance.searchPatientsPlaceholder'), 'attr') ?>"
    data-search-empty="<?= esc(lang('Studio.searchEmpty'), 'attr') ?>" data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
    data-search-failed="<?= esc(lang('Studio.searchFail'), 'attr') ?>">
    <option value=""><?= esc(lang('Finance.selectPatient')) ?></option>
    <?php if (!empty($isDraftOp) && ($dest = $panel['destination'] ?? null)): ?>
        <option selected value="<?= (int)$dest['id'] ?>"><?= esc($dest['first_name'].' '.$dest['last_name'].' · '.$dest['patient_id']) ?></option>
    <?php endif ?>
</select>
