<script type="application/json" id="clinic-dates-config"><?= json_encode([
    'format' => settings()->get('date_format', 'd/m/Y'),
    'invalid' => lang('Studio.invalidClinicDate'),
    'picker' => lang('Finance.datePickerHint'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= base_url('assets/js/studio-clinic-dates.js') ?>?v=<?= esc(asset_version('assets/js/studio-clinic-dates.js')) ?>" defer></script>
