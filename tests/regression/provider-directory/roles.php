<?php
// Synthetic role controls only, after parity.py's unchanged snapshot check.
declare(strict_types=1);

$dir = getenv('DENTA_LIVE');
if (PHP_SAPI !== 'cli' || !$dir || getenv('PERF_WORKLOAD') !== 'mixed-v1' || getenv('PERF_SIZE') !== '100') {
    exit(1);
}
require 'scripts/TestDatabasePreflight.php';
require __DIR__.'/../provider-live/check.php';
\Scripts\TestDatabasePreflight::enforceEnvironment();
define('WRITEPATH', $dir.'/runtime/');
require 'system/Test/bootstrap.php';
verifyProviderCopy();
$db = \Config\Database::connect('tests');
[$clinic,$foreign] = json_decode(file_get_contents($dir.'/ids'), true, flags: JSON_THROW_ON_ERROR)['ids'];
$actor = $db->table('users')->where('email','perf_operator@example.test')->get()->getRow('id');
function ensureRoleFixture($ok): void
{
    if (!$ok) {
        throw new RuntimeException('Role fixture failed');
    }
}
ensureRoleFixture($clinic > 0 && $actor > 0 && $db->transBegin());
$insert = static function ($table, $row) use ($db) {
    ensureRoleFixture($db->table($table)->insert($row));
    return (int)$db->insertID();
};
foreach (['inventory'=>['inventory'], 'finance'=>['finance'], 'profile'=>['finance','users']] as $name=>$modules) {
    $email = "perf_{$name}@example.test";
    $user = $insert('users', ['ip_address'=>'127.0.0.1','username'=>$email,'email'=>$email,
        'password'=>password_hash(getenv('PERF_PASSWORD'),PASSWORD_BCRYPT),'first_name'=>'Synthetic',
        'last_name'=>$name,'active'=>1,'created_on'=>time()]);
    $role = $insert('roles', ['name'=>"perf_$name",'slug'=>"perf_$name",'clinic_id'=>$clinic,
        'is_active'=>1,'is_system'=>0,'created_by'=>$actor]);
    foreach ($modules as $module) {
        $permissions = $db->table('permissions')->where(['module'=>$module,'action'=>'view'])->get()->getResultArray();
        ensureRoleFixture(count($permissions) === 1);
        $insert('role_permissions', ['role_id'=>$role,'permission_id'=>$permissions[0]['id'],'granted'=>1]);
    }
    $insert('clinic_users', ['user_id'=>$user,'clinic_id'=>$clinic,'role_id'=>$role,'status'=>'active']);
}
// Reuse four existing synthetic allocations without changing their amounts or dates.
$staff = json_decode(file_get_contents($dir.'/oracle'), true, flags: JSON_THROW_ON_ERROR)['staff'];
$doctor = $db->table('clinic_users')->where(['clinic_id'=>$clinic,'user_id'=>$staff])->get()->getRow('role_id');
ensureRoleFixture($doctor > 0);
foreach (['Alpha','Bravo','Charlie','Delta'] as $i=>$token) {
    $email = "contact$token@example.test";
    $current = ['first_name'=>sprintf('Partner%05d',$i),'last_name'=>"Current$token",
        'email'=>$email,'phone'=>"5558810$i"];
    if (!$i) {
        ensureRoleFixture($db->table('users')->where('id',$staff)->update($current) && $db->affectedRows() === 1);
        $id = $staff;
    } else {
        $id = $insert('users',$current+['ip_address'=>'127.0.0.1','username'=>$email,
            'password'=>password_hash(bin2hex(random_bytes(24)),PASSWORD_BCRYPT),'active'=>1,'created_on'=>time()]);
        if ($i !== 3) {
            $insert('clinic_users',['user_id'=>$id,'clinic_id'=>$i === 1 ? $clinic : $foreign,
                'role_id'=>$doctor,'status'=>$i === 1 ? 'inactive' : 'active']);
        }
    }
    ensureRoleFixture($db->table('provider_payouts')->where(['clinic_id'=>$clinic,
        'provider_name_snapshot'=>sprintf('Partner%05d Clinical',$i)])->update([
            'provider_type'=>'user','provider_user_id'=>$id,
            'provider_name_snapshot'=>sprintf('Partner%05d Snapshot%s',$i,$token)]) && $db->affectedRows() === 1);
}
foreach (['PERF0E0'=>'partial','PERF0E1'=>'cancelled'] as $id=>$status) {
    ensureRoleFixture($db->table('finances')->where(['clinic_id'=>$clinic,'transaction_id'=>$id,
        'transaction_type'=>'expense'])->update(['payment_status'=>$status]) && $db->affectedRows() === 1);
}
// Separate HTTP control after the measured workload snapshot has been checked.
ensureRoleFixture($db->table('provider_payouts')->where(['clinic_id'=>$clinic,'provider_type'=>'guest',
    'provider_name_snapshot'=>'Partner00099 Clinical'])->update([
        'provider_name_snapshot'=>'Partner00098 Clinical','currency'=>'USD']) && $db->affectedRows() === 1);
ensureRoleFixture($db->transStatus() && $db->transCommit());
echo "OK\n";
