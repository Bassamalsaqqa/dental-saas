<?php
// Synthetic CLI controller seams only: no framework boot, SQL, HTTP or persisted session.
namespace App\Controllers {
    class BaseController {
        public $validator, $request, $ionAuth;
        protected function validate($rules) { return false; }
        protected function validateCredentialForm($rules) { return str_ends_with($GLOBALS['scenario'], '-fail'); }
        protected function flashFormInput($fields) {
            $GLOBALS['redirect']->input = true;
            $GLOBALS['redirect']->retained = $fields;
        }
        protected function isLoggedIn() { return true; }
        protected function getCurrentUser() { return (object)['id'=>25,'password'=>'synthetic-hash']; }
    }
}
namespace {
if (PHP_SAPI !== 'cli') exit(2);
function session($key=null) { if($key!==null)return $key==='errors'?['amount'=>($GLOBALS['locale']==='ar'?'قيمة غير صالحة':'Invalid amount').' <unsafe>']:null;return new class { function get($key) { return $key==='active_clinic_id'?10:null; } }; }
function redirect() { return $GLOBALS['redirect']; }
$GLOBALS['redirect']=new class {
    public array $flash=[];
    public bool $input=false;
    public array $retained=[];
    function to($path) { return $this; }
    function back() { return $this; }
    function withInput() { $this->input=true;return $this; }
    function with($key,$value) { $this->flash[$key]=$value;return $this; }
};
$root=dirname(__DIR__,3);
require $root.'/app/Controllers/Profile.php';
require $root.'/app/Controllers/ClinicalPrint.php';
require $root.'/app/Controllers/Finance.php';
$scenario = $argv[1] ?? '';
define('APPPATH',$root.'/app/');
$locale=($argv[2]??'en')==='ar'?'ar':'en';
function lang($key,$args=[]) { [$group,$name]=explode('.',$key,2);$data=require APPPATH.'Language/'.$GLOBALS['locale'].'/'.$group.'.php';return $data[$name]??$key; }
if ($scenario==='render-transfer') {
    function helper($name) {}
    function esc($value,$context=null) { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    function base_url($path) { return '/'.$path; }
    function asset_version($path) { return 'test'; }
    function view($name,$data=[]) { return ''; }
    function old($key,$default=null) { return $default; }
    function csrf_field() { return ''; }
    function has_permission($module,$action) { return true; }
    function formatCurrency($amount) { return (string)$amount; }
    $render=function() { require APPPATH.'Views/finance/transfers.php'; };
    $render->call(new class { function extend($x) {} function section($x) {} function endSection() {} });
    exit;
}
$controller=($argv[1]??'')==='transfer'?new class extends \App\Controllers\Finance { function __construct() {} }:new \App\Controllers\Profile();
// A nonserializable dependency represents the renderer graph held by a real validator.
$controller->validator=new class {
    public $dependency;
    function __construct() { $this->dependency=static fn()=>null; }
    function getErrors() { return ['amount'=>'Synthetic <invalid>']; }
};
if ($scenario !== 'transfer') {
    $controller->request = new class {
        public function getPost($key) { return 'synthetic-'.$key; }
    };
    $controller->ionAuth = new class {
        public function errors(): string { return '<p>private-diagnostic</p>'; }
        public function verifyPassword($current, $hash): bool { return $GLOBALS['scenario'] !== 'password-wrong-fail'; }
        public function update($id, $values): bool {
            if ($GLOBALS['scenario'] === 'password-wrong-fail') throw new RuntimeException('Unexpected save');
            return false;
        }
    };
}
$method=match($argv[1]??'') { 'password','password-wrong-fail','password-save-fail'=>'changePassword','transfer'=>'storeTransfer',default=>'update' };
$result=$controller->$method();
$roundtrip=unserialize(serialize($result->flash));
echo json_encode(['flash'=>$roundtrip,'input'=>$result->input,'retained'=>$result->retained],JSON_THROW_ON_ERROR);
}
