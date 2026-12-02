<?php
// CLI-only synthetic renderer/controller seam: no framework, session storage or database.
namespace App\Controllers {
    class BaseController {
        public $request;
        public $validator;
        protected function validate($rules) { return false; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 3).'/app/');
$locale = ($argv[1] ?? 'en') === 'ar' ? 'ar' : 'en';
$scenario = $argv[2] ?? 'edit';
$translations = [];
foreach (['UserRole','Studio','UI'] as $group) $translations[$group] = require APPPATH.'Language/'.$locale.'/'.$group.'.php';
$errors = ['role' => $locale === 'ar' ? 'يرجى اختيار دور صالح.' : 'Choose a valid role.', 'first_name' => '<invalid name>'];
function lang($key) { [$group,$name]=explode('.',$key,2); return $GLOBALS['translations'][$group][$name]??$key; }
function esc($value,$context=null) { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function session($key=null) { if($key==='errors')return $GLOBALS['errors'];if($key!==null)return null;return new class { function get($key) { return $key==='active_clinic_id'?10:null; } }; }
function old($key,$default=null) { return ['role'=>'3','first_name'=>'Retained <name>'][$key]??$default; }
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
    require APPPATH.'Controllers/Users.php';
    $GLOBALS['redirect']=new class {
        public array $flash=[];
        public bool $input=false;
        function back() { return $this; }
        function withInput() { $this->input=true;return $this; }
        function with($key,$value) { $this->flash[$key]=$value;return $this; }
    };
    $controller=new class extends \App\Controllers\Users { function __construct() {} };
    $controller->request=new class { function getPost($field) { return $field==='role'?'invalid':null; } };
    $controller->validator=new class { function getErrors() { return $GLOBALS['errors']; } };
    $result=$controller->update(25);
    echo json_encode(['flash'=>$result->flash,'retained'=>$result->input]);exit;
}
$userEditing=in_array($scenario,['edit','edit-page'],true);
$editedUser=(object)['id'=>25,'first_name'=>'Target <name>','last_name'=>'Member','email'=>'target@synthetic.invalid','phone'=>'1234567890','department'=>'dental','current_role_id'=>2];
$roles=[2=>'Current role',3=>'Retained role'];$departments=['dental'=>'Synthetic department'];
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
