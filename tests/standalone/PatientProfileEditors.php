<?php
// Render both native profile forms with the history fixture's synthetic controller and models.
if (PHP_SAPI !== 'cli') exit(2);
$render = ($argv[2] ?? '') === 'render';
$argv[2] = 'fixture=short';
ob_start();
require __DIR__ . '/../_support/fixtures/PatientHistory.php';
ob_end_clean();
require APPPATH.'Libraries/PatientProfileReview.php';
require APPPATH.'Services/PatientWhatsAppContact.php';
require_once APPPATH.'Services/InvoicePickerState.php';
require_once APPPATH.'Services/ProviderAllocationInput.php';

$permissionMode = 'all';
$data['booking_context'] = ['unavailable'=>true];
$data['patient']['notes'] = "\nسجل <older>\r\nsecond\r0\n ";
$data['record_revision'] = App\Libraries\PatientProfileReview::revision($data['patient']);
$data['alert_revision'] = str_repeat('a', 64);
$forms = [];
foreach (['patient/show'=>'profile_edit_', 'patient/edit'=>''] as $template=>$prefix) {
    $reviewScripts = '';
    $html = view($template, $data);
    if (!preg_match('~<form [^>]*action="[^"]*/patient/101/update".*?</form>~s', $html, $form)
        || !str_contains($form[0], 'id="'.$prefix.'phone"')
        || !preg_match('~<textarea id="'.$prefix.'notes"[^>]*>(.*?)</textarea>~s', $form[0], $notes)
        || $notes[1] !== "\n" . esc($data['patient']['notes'])
        || !preg_match('~<script [^>]*src="[^"]*/studio-patient-intake.js[^"]*"[^>]*></script>~', $html.$reviewScripts, $script)) {
        throw new RuntimeException("Missing profile controls, escaped leading newline or digit normalization in $template");
    }
    $forms[] = $form[0];
}
if (!$render) {
    echo "Patient profile editors passed ($locale)\n";
    exit;
}
// Isolate both forms from unrelated workspace controls for the offline input checks.
?>
<!doctype html><html lang="<?= $locale ?>" dir="<?= $locale === 'ar' ? 'rtl' : 'ltr' ?>">
<meta charset="utf-8"><body class="studio">
<?= implode("\n", $forms) ?>
<script defer src="/assets/js/studio.js"></script>
<?= $script[0] ?>
</body></html>
