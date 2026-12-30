<?php
// Standalone native tenant layout. No framework, session or database.
if (PHP_SAPI !== 'cli') exit;
define('APPPATH', dirname(__DIR__, 3) . '/app/');
require_once APPPATH.'Helpers/navigation_helper.php';
require_once APPPATH.'Libraries/StudioContext.php';
require_once APPPATH.'Libraries/PlatformNavigation.php';
function helper() {}
function view($name, $data = []) {
    if ($name === 'components/studio_action_dialog') {
        $studioIcon = $data['studioIcon'];
        include APPPATH.'Views/components/studio_action_dialog.php';
    }
    if ($name === 'components/studio_settlement_assets') include APPPATH.'Views/components/studio_settlement_assets.php';
    if ($name === 'components/studio_password_controls') include APPPATH.'Views/components/studio_password_controls.php';
}
function session($key = null) {
    if ($key === 'platformSwitchChanged') return ($GLOBALS['argv'][3] ?? '') === 'changed';
    if ($key === null) return new class { function getFlashdata() {} };
}
function form_open() { return '<form class="access-form">'; }
function form_input($field) { return sprintf('<input id="%1$s" name="%1$s" type="%2$s" dir="ltr">', $field['id'], $field['type']); }
function form_close() { return '</form>'; }
function has_permission($module, $action) {
    return ($GLOBALS['argv'][3] ?? '') !== 'intake-only' || $module !== 'patients' || $action !== 'view';
}
function asset_version() { return 'test'; }
function config() { return (object)['enabled'=>false]; }
function csrf_field() {}
function csrf_header() { return 'test'; }
function csrf_hash() { return 'test'; }
function csrf_token() { return ($GLOBALS['argv'][2] ?? '') === 'clinic' ? 'csrf' : 'test'; }
function base_url($path = '') { return 'http://127.0.0.1:57526/' . $path; }
function uri_string() { return match ($GLOBALS['argv'][2] ?? '') {
    'clinic' => 'controlplane/clinics/23', 'platform' => 'controlplane/plan-requests', 'secondary' => 'settings', default => 'patients',
}; }
function current_url() { return new class {
    function __toString() { return base_url(uri_string()); }
    function addQuery($key,$value) { return $this.'?'.$key.'='.$value; }
}; }
function service() { return new class { function getSegments() { return explode('/', uri_string()); } }; }
function esc($text) { return htmlspecialchars((string)$text, ENT_QUOTES); }
function lang($key) {
    global $labels;
    [$group, $name] = explode('.', $key, 2);
    return $labels[$group][$name] ?? $key;
}
$locale = ($argv[1] ?? '') === 'ar' ? 'ar' : 'en';
foreach (['UI','Studio','Auth'] as $group) $labels[$group] = require APPPATH."Language/$locale/$group.php";
(new class(($argv[2] ?? '') === 'login') {
    public function __construct(private bool $login) {}
    function extend() {}
    function section() {}
    function endSection() {}
    function renderSection($name) {
        if ($name === 'content' && $this->login) {
            $identity = ['id'=>'identity','type'=>'email'];
            $password = ['id'=>'password','type'=>'password'];
            include APPPATH.'Views/auth/login.php';
        }
        return '';
    }
    function render($locale) {
        if ($this->login) {
            include APPPATH.'Views/layouts/studio_access.php';
            return;
        }
        $user = ['first_name'=>'Test', 'last_name'=>'Operator'];
        if (str_starts_with(uri_string(), 'controlplane/')) {
            include APPPATH.'Views/layouts/studio_control_plane.php';
        } else {
            include APPPATH.'Views/layouts/studio.php';
        }
    }
})->render($locale);
