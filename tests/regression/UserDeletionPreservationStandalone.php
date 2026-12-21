<?php
declare(strict_types=1);
namespace App\Controllers { class BaseController { protected $request; protected $response; } }
namespace App\Models {
    // Controller fixture only. The actual IonAuth deletion implementation is loaded below.
    class UserModel { public function find($id): ?array { return $id === 999 ? null : ['id'=>$id,'email'=>'synthetic@example.invalid']; } }
}
namespace {
require __DIR__.'/../../app/Libraries/FormRetry.php';
require __DIR__.'/../../app/Libraries/PlatformFormResult.php';
require __DIR__.'/../../app/Services/PlatformAccountResult.php';
require __DIR__.'/../../app/Models/IonAuthModel.php';
require __DIR__.'/../../app/Controllers/ControlPlane/Users.php';
$locale='en';$messages=[];
foreach(['en','ar'] as $code)$messages[$code]=require __DIR__.'/../../app/Language/'.$code.'/IonAuth.php';
function lang(string $key): string { global $locale,$messages;return $messages[$locale][substr($key,8)]??$key; }
function session(): object {
    static $session;
    return $session ??= new class {
        private array $temporary = [];
        public function get($key) { return ['user_id'=>5, 'global_mode'=>true][$key] ?? null; }
        public function getTempKeys() { return array_keys($this->temporary); }
        public function setTempdata($key, $value, $ttl) { $this->temporary[$key] = $value; }
        public function getTempdata($key) { return $this->temporary[$key] ?? null; }
        public function removeTempdata($key) { unset($this->temporary[$key]); }
    };
}
function base_url(string $path): string { return '/'.$path; }
function redirect(): object { return new class { public function to(string $url): string { return $url; } }; }
function denial(string $url, int $id): string {
    $path = 'controlplane/users'.($id === 999 ? '' : '/'.$id);
    ck(parse_url($url, PHP_URL_PATH) === '/'.$path, 'Denial returns to the intended account or missing-user directory');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    return App\Services\PlatformAccountResult::take($path, $query['result'])['error'];
}
final class DeletionTrap extends \App\Models\IonAuthModel {
    public function __construct() { $this->db=new class {public function __call($name,$args){throw new \RuntimeException('Unexpected database operation '.$name);}}; }
    public function triggerEvents($events):void {throw new \RuntimeException('Deletion hooks must not run');}
    public function removeFromGroup($groupIds=0,int$userId=0):bool {throw new \RuntimeException('Group removal must not run');}
}
final class ResponseFixture { public int$status=200;public array$data=[];public function setStatusCode(int$value):self{$this->status=$value;return$this;}public function setJSON(array$value):self{$this->data=$value;return$this;} }
final class AuthFixture { public function __construct(private DeletionTrap$model){}public function deleteUser(int$id):bool{throw new \RuntimeException('Controller must deny before invoking identity deletion');}public function __call($name,$args){throw new \RuntimeException('Unexpected identity mutation '.$name);} }
$n=0;function ck(bool$value,string$why):void{global$n;if(!$value)throw new \RuntimeException($why);$n++;}
foreach(['en','ar'] as $locale){
    $model=new DeletionTrap();
    foreach([0,1,5,42,-1,PHP_INT_MAX] as$id)ck($model->deleteUser($id)===false,'Every direct physical deletion denied before side effects');
    ck(array_unique($model->errorsArray(false))===['IonAuth.delete_history_protected'],'Specific preservation error');
    $message=lang('IonAuth.delete_history_protected');ck($message!==''&&!str_contains($message,'<')&&!str_contains($message,'??')&&preg_match('//u',$message)===1,'Plain UTF-8 preservation message');
    if($locale==='ar')ck(preg_match('/\p{Arabic}/u',$message)===1,'Real Arabic text');
    foreach([true,false]as$ajax){
        $controller=(new \ReflectionClass(\App\Controllers\ControlPlane\Users::class))->newInstanceWithoutConstructor();$response=new ResponseFixture();
        foreach(['request'=>new class($ajax){public function __construct(private bool$ajax){}public function isAJAX():bool{return$this->ajax;}},'response'=>$response,'ionAuth'=>new AuthFixture($model),'auditService'=>new class {public function __call($name,$args){throw new \RuntimeException('Successful deletion audit must not run');}}]as$name=>$value)(new \ReflectionProperty($controller,$name))->setValue($controller,$value);
        $result=$controller->delete(42);
        if($ajax){ck($result===$response&&$response->status===409&&$response->data===['success'=>false,'message'=>$message],'Actual controller denies forged direct AJAX request with plain localized 409');}
        else ck(denial($result,42)===$message,'Actual controller browser path returns a scoped localized reason');
        foreach([1,5,999] as$id){$result=$controller->delete($id);ck($ajax ? $result->data['success']===false : denial($result,$id)!=='','Primary-admin, self and missing account safeguards preserved');}
    }
}
$root = dirname(__DIR__, 2);
$index = file_get_contents($root.'/app/Views/control_plane/users/index.php');
$detail = file_get_contents($root.'/app/Views/control_plane/users/show.php');
$directory = file_get_contents($root.'/app/Views/components/studio_platform_directory.php');
$script = file_get_contents($root.'/public/assets/js/studio-platform-directory.js');
ck(str_contains($index, "view('components/studio_platform_directory'") && str_contains($index, "'directory_mode'=>'users'")
    && str_contains($index, "base_url('assets/js/studio-platform-directory.js')"), 'Shared directory and handler connected');
foreach ([$index, $detail, $directory, $script] as $source) {
    ck(!str_contains($source, '/delete') && !str_contains($source, 'deleteModal'), 'No permanent deletion action');
}
ck(str_contains($directory, 'IonAuth.delete_disabled_label'), 'Directory explains deletion is unavailable');
ck(str_contains($script, 'Number(row.id) !== config.actorId') && str_contains($script, '/toggle-status')
    && str_contains($script, 'expected_active') && str_contains($script, "body.set('account_review', row.account_review)")
    && str_contains($directory, 'Studio.platformDisableHelp')
    && str_contains($directory, 'Studio.platformEnableHelp'), 'Separate account status guidance, stale guard and self-protection');
ck(str_contains($detail, '/toggle-status') && str_contains($detail, 'IonAuth.delete_disabled_label')
    && str_contains($detail, 'IonAuth.delete_history_protected'), 'Account status and history guidance');
echo json_encode(['status'=>'PASS','checks'=>$n,'scope'=>'Actual IonAuthModel and ControlPlane controller with database/hooks/group/audit/identity traps; EN/AR messages; no database writes'],JSON_PRETTY_PRINT),PHP_EOL;
}
