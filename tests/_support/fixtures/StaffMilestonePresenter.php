<?php
// CLI-only synthetic renderer/controller seam: no framework, session storage or database.
namespace App\Controllers {
    class BaseController {
        public $request;
        public $validator;
        protected function validate($rules) { return false; }
        protected function reviewedRecordRevision(): string { return str_repeat('a', 64); }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 3).'/app/');
require_once APPPATH.'Libraries/StudioContext.php';
$locale = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
$scenario = $argv[2] ?? 'edit';
$translations = [];
foreach (['UserRole','Studio','UI'] as $group) $translations[$group] = require APPPATH.'Language/'.$locale.'/'.$group.'.php';
$errors = ['role' => $locale === 'ar' ? 'يرجى اختيار دور صالح.' : 'Choose a valid role.', 'first_name' => '<invalid name>'];
function lang($key) { [$group,$name]=explode('.',$key,2); return $GLOBALS['translations'][$group][$name]??$key; }
function esc($value,$context=null) { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function session($key=null) {
    if ($key === 'errors') return $GLOBALS['errors'];
    static $store;
    $store ??= new class {
        private array $temp = [];
        function get($key) { return ['active_clinic_id'=>10, 'user_id'=>1][$key] ?? null; }
        function getTempKeys() { return array_keys($this->temp); }
        function getTempdata($key) { return $this->temp[$key] ?? null; }
        function setTempdata($key, $data, $ttl) { $this->temp[$key] = $data; }
        function removeTempdata($key) { unset($this->temp[$key]); }
    };
    return $key === null ? $store : $store->get($key);
}
function old($key, $default=null, $escape='html') {
    $value = [
    'role'=>'3', 'first_name'=>'Retained <name>', 'last_name'=>'Second "name"', 'department'=>'dental',
    'phone'=>'0123456789', 'email'=>'staff@synthetic.invalid', 'hire_date'=>'2026-01-02',
    'password'=>'never-redisplay', 'password_confirm'=>'never-redisplay',
][$key] ?? null;
    if ($value === null) return $default;
    return $escape === false ? $value : esc($value, $escape);
}
function view($name,$data=[]) { extract($data); ob_start(); require APPPATH.'Views/'.$name.'.php'; return ob_get_clean(); }
function base_url($path) { return 'http://synthetic.invalid/'.$path; }
function redirect() { return $GLOBALS['redirect']; }
function formatDate($date) { return $date; }
function helper($name) {}
function asset_version($file) { return 'synthetic'; }
function workflow_back($path,$return=null) { return base_url($path); }
function csrf_field() { return '<input type="hidden" name="csrf_test" value="synthetic">'; }
function csrf_header() { return 'X-CSRF-TOKEN'; }
function csrf_hash() { return 'synthetic'; }
function has_permission($module,$action) { return true; }
if($scenario==='invalid-update') {
    require APPPATH.'Libraries/FormRetry.php';
    require APPPATH.'Controllers/Users.php';
    $GLOBALS['redirect']=new class {
        function to($url) { return $url; }
    };
    $controller=new class extends \App\Controllers\Users { function __construct() {} };
    $controller->request=new class { function getPost($field) { return $field==='role'?'invalid':null; } };
    $controller->validator=new class { function getErrors() { return $GLOBALS['errors']; } };
    $result=$controller->update(25);
    parse_str(parse_url($result, PHP_URL_QUERY), $query);
    echo json_encode(\App\Libraries\FormRetry::take(session(), 'users/25/edit', $query['retry'], false));exit;
}
$userEditing=in_array($scenario,['edit','edit-page'],true);
$editedUser=(object)['id'=>25,'first_name'=>'Target <name>','last_name'=>'Member','email'=>'target@synthetic.invalid','phone'=>'1234567890','department'=>'dental','current_role_id'=>2];
require APPPATH.'Libraries/PersonNameSearch.php';
require APPPATH.'Libraries/RoleLabels.php';
$rows = [
    ['id'=>2, 'clinic_id'=>null, 'slug'=>'desk', 'name'=>'Desk <A>'],
    ['id'=>3, 'clinic_id'=>10, 'slug'=>'desk', 'name'=>'Desk <A>'],
];
$labels = new \App\Libraries\RoleLabels($rows);
$roles = [2=>$labels->name($rows[0]), 3=>$labels->name($rows[1])];
$editedUser->roles = [['role_id'=>2, 'role_name'=>$roles[2]]];
$departments=['dental'=>'Synthetic department'];
echo '<!doctype html><html lang="'.$locale.'" dir="'.($locale==='ar'?'rtl':'ltr').'"><meta charset="utf-8"><body>';
if($scenario==='edit-page') {
    $renderer = function() use ($editedUser,$roles,$departments) {
        $user=(object)['id'=>1,'first_name'=>'Layout actor'];
        $edited_user=$editedUser;
        $membership_status='inactive';$is_globally_disabled=true;
        require APPPATH.'Views/users/edit.php';
        echo '<span data-layout-actor="'.(int)$user->id.'"></span>';
    };
    $renderer->call(new class {
        function extend($name) { return ''; }
        function section($name) { return ''; }
        function endSection() { return ''; }
    });
} else echo view($scenario==='legacy-create'?'users/partials/create_form_fields':'users/partials/studio_form', compact('userEditing','editedUser','roles','departments'));
echo '</body></html>';
}
