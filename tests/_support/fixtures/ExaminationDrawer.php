<?php
// Native examination drawer with a retained text-only draft and a fixed patient.
if (PHP_SAPI !== 'cli') exit(2);
$arabic = ($argv[1] ?? '') === 'ar';
$inPatientDrawer = $contextual = true;
$validation = false;
$selected_patient = ['id'=>1, 'gender'=>'male'];
$id_prefix = 'drawer';
function esc($value) { return htmlspecialchars((string)$value, ENT_QUOTES); }
function lang($key) { return $key; }
function old($key, $default = null) {
    global $arabic;
    return $key === 'health_update_details' ? ($arabic ? 'تفاصيل سابقة' : 'Original details') : $default;
}
?>
<html lang="<?= $arabic ? 'ar' : 'en' ?>" dir="<?= $arabic ? 'rtl' : 'ltr' ?>"><body><form id="examination-form">
<?php require dirname(__DIR__, 3) . '/app/Views/examination/partials/form_fields.php'; ?>
</form></body></html>
