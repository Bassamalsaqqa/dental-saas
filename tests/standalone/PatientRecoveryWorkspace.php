<?php
// Offline synthetic rendering checks for patient archive, duplicate review and recovery guidance.
if (PHP_SAPI !== 'cli') exit(2);

define('APPPATH', dirname(__DIR__, 2) . '/app/');
require_once APPPATH . 'Libraries/StudioContext.php';
require_once APPPATH . 'Libraries/PatientAttachmentCatalog.php';

function esc($value, $context = null): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function base_url($path = ''): string { return 'http://127.0.0.1/' . ltrim($path, '/'); }
function workflow_context_url($path, $returnTo = null): string { return base_url($path); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="1">'; }
function lang($key, $args = []): string {
    [$group, $name] = explode('.', $key, 2);
    $value = $GLOBALS['translations'][$group][$name] ?? $key;
    foreach ($args as $k => $v) $value = str_replace('{' . $k . '}', (string) $v, $value);
    return $value;
}
function session($key = null) {
    if ($key === 'active_clinic_id') return 1;
    if ($key !== null) return $GLOBALS['flash'][$key] ?? null;
    return new class {
        public function get($k = null) { return $k === 'active_clinic_id' ? 1 : ($GLOBALS['flash'][$k] ?? null); }
    };
}
function has_permission($module, $action): bool {
    return match ($GLOBALS['permissionMode']) {
        'all' => true,
        'edit-only' => $module === 'patients' && in_array($action, ['view', 'edit'], true),
        'view-only' => $module === 'patients' && $action === 'view',
        default => false,
    };
}

$check = static function (bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($GLOBALS['locale'] . ': ' . $why);
};
$rev = str_repeat('a', 64);

foreach (['en', 'ar'] as $locale) {
    $GLOBALS['locale'] = $locale;
    $GLOBALS['translations'] = [];
    foreach (['UI', 'Studio', 'PatientRecovery'] as $group) {
        $GLOBALS['translations'][$group] = require APPPATH . "Language/$locale/$group.php";
    }
    $base = [
        'id' => 17, 'clinic_id' => 1, 'patient_id' => 'PAT-17', 'first_name' => 'Nadia', 'last_name' => 'Saleh',
        'status' => 'active', 'medical_history' => '', 'allergies' => '', 'notes' => '',
    ];
    $render = static function (array $patient, string $mode, ?string $removalRev, ?string $restoreRev, ?string $flashError = null) use ($check): DOMXPath {
        $GLOBALS['permissionMode'] = $mode;
        $GLOBALS['flash'] = $flashError !== null ? ['error' => $flashError] : [];
        $fullName = 'Nadia Saleh';
        $hasStructuredMedicalAlerts = false;
        $activeMedicalAlerts = [];
        $odontogram = [];
        $miniOdontogramInlineSvg = '';
        $patientContextReturnTo = 'patient/17';
        $attachments_enabled = false;
        $patientFileFacts = [];
        $snapshotPreviewRows = [];
        $removal_revision = $removalRev;
        $restore_revision = $restoreRev;
        ob_start();
        require APPPATH . 'Views/patient/partials/workspace_details.php';
        $html = (string) ob_get_clean();
        $check(!str_contains($html, 'PatientRecovery.'), 'Untranslated PatientRecovery key in workspace_details');
        $dom = new DOMDocument();
        $dom->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET | LIBXML_NOERROR);
        return new DOMXPath($dom);
    };

    // 1. Active unused file with edit+delete: archive form available.
    $xp = $render($base, 'all', $rev, null);
    $check($xp->evaluate('boolean(//details//form//input[@name="file_action" and @value="archive"])'), 'Missing archive form');
    $check($xp->evaluate('boolean(//details//select[@name="archive_reason"])'), 'Missing archive reason');

    // 2. Active linked file with edit+delete: clear blocked guidance, no archive form.
    $xp = $render($base, 'all', null, null);
    $check(!$xp->evaluate('boolean(//details//form)'), 'Unexpected archive form on linked file');
    $check(str_contains($xp->evaluate('string(//details)'), lang('PatientRecovery.cannotArchiveLinked')), 'Missing linked archive guidance');

    // 3. Active file without delete permission: permission guidance, no archive form.
    $xp = $render($base, 'edit-only', null, null);
    $check(!$xp->evaluate('boolean(//details//form)'), 'Unexpected archive form without delete permission');
    $check(str_contains($xp->evaluate('string(//details)'), lang('PatientRecovery.needArchivePermission')), 'Missing delete permission guidance');

    // 4. Inactive file archived here with edit+delete: restore form available.
    $inactive = ['status' => 'inactive'] + $base;
    $xp = $render($inactive, 'all', null, $rev);
    $check($xp->evaluate('boolean(//details//form//input[@name="file_action" and @value="restore"])'), 'Missing restore form');
    $check(str_contains($xp->evaluate('string(//details/summary)'), lang('PatientRecovery.restore')), 'Wrong restore summary');

    // 5. Inactive file without recorded archive here: localized unavailable guidance.
    $xp = $render($inactive, 'all', null, null);
    $check(!$xp->evaluate('boolean(//details//form)'), 'Unexpected restore form without archive proof');
    $check(str_contains($xp->evaluate('string(//details/summary)'), lang('PatientRecovery.inactiveTitle')), 'Wrong inactive summary');
    $check(str_contains($xp->evaluate('string(//details)'), lang('PatientRecovery.restoreUnavailable')), 'Missing restore unavailable guidance');

    // 6. Inactive file without delete permission: permission guidance.
    $xp = $render($inactive, 'edit-only', null, null);
    $check(!$xp->evaluate('boolean(//details//form)'), 'Unexpected restore form without delete permission');
    $check(str_contains($xp->evaluate('string(//details)'), lang('PatientRecovery.needRestorePermission')), 'Missing restore permission guidance');

    // 7. Redirected error notice surfaces in details tab and opens recovery card.
    $xp = $render($base, 'all', null, null, lang('PatientRecovery.blocked'));
    $check($xp->evaluate('boolean(//p[@role="alert"])') && str_contains($xp->evaluate('string(//p[@role="alert"])'), lang('PatientRecovery.blocked')), 'Missing error alert');
    $check($xp->evaluate('boolean(//details[@open])'), 'Recovery details should open on error');

    // 8. View-only user sees no archive/recovery card.
    $xp = $render($base, 'view-only', null, null);
    $check(!$xp->evaluate('boolean(//details)'), 'View-only user should not see archive card');
}
echo "Patient recovery workspace checks passed (en/ar).\n";
