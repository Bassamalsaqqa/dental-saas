<?php
// Included only after the private web preflight.
$db = \Config\Database::connect('tests');
function need($ok): void
{
    if (!$ok) {
        throw new RuntimeException('Fixture invariant failed at '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}
$n = (int)getenv('PERF_SIZE');
need(in_array($n, [100,10000], true));
$visits = $n === 100 ? 24 : 305;
$tables = [
    'clinics'=>'name slug uuid status', 'plans'=>'name status limits_json features_json',
    'clinic_subscriptions'=>'clinic_id plan_id status start_at end_at',
    'users'=>'ip_address username email password first_name last_name active created_on',
    'roles'=>'name slug clinic_id is_active is_system created_by',
    'permissions'=>'module action', 'role_permissions'=>'role_id permission_id granted',
    'clinic_users'=>'user_id clinic_id role_id status',
    'patients'=>'clinic_id patient_id first_name last_name gender status created_by',
    'appointments'=>'clinic_id patient_id appointment_id appointment_date appointment_time duration appointment_type status notes',
    'suppliers'=>'clinic_id name is_active', 'finances'=>'clinic_id', 'provider_payouts'=>'clinic_id',
    'finance_payments'=>'clinic_id', 'provider_payout_payments'=>'clinic_id',
];
foreach ($tables as $table=>$fields) {
    need(!array_diff(explode(' ', $fields), $db->getFieldNames($table)));
}
if ($path === '/fixture') {
    need(!file_exists($dir.'/ids'));
    $permissions = [];
    foreach (['patients','appointments','inventory','finance'] as $module) {
        $rows = $db->table('permissions')->where(['module'=>$module,'action'=>'view'])->get()->getResultArray();
        need(count($rows) === 1);
        $permissions[] = $rows[0]['id'];
    }
    need($db->table('roles')->where(['clinic_id'=>null,'slug'=>'doctor','is_active'=>1])->countAllResults() === 1);
    need(!$db->table('roles')->where('slug','perf_operator')->countAllResults());
    $insert = static function ($table, $values) use ($db) {
        need($db->table($table)->insert($values));
        return (int)$db->insertID();
    };
    need($db->transBegin());
    $plan = $insert('plans', ['name'=>'Perf synthetic','status'=>'active','limits_json'=>'{}','features_json'=>'{}']);
    $ids = [];
    foreach (['perf_main','perf_foreign'] as $name) {
        $cid = $insert('clinics', ['name'=>$name,'slug'=>$name,'uuid'=>md5($name),'status'=>'active']);
        $ids[] = $cid;
        $insert('clinic_subscriptions', ['clinic_id'=>$cid,'plan_id'=>$plan,'status'=>'active','start_at'=>'2020-01-01 00:00:00','end_at'=>null]);
    }
    [$clinic,$foreign] = $ids;
    $email = 'perf_operator@example.test';
    $actor = $insert('users', ['ip_address'=>'127.0.0.1','username'=>$email,'email'=>$email,
        'password'=>password_hash(getenv('PERF_PASSWORD'),PASSWORD_BCRYPT),'first_name'=>'Synthetic',
        'last_name'=>'Operator','active'=>1,'created_on'=>time()]);
    $role = $insert('roles', ['name'=>'perf_operator','slug'=>'perf_operator','clinic_id'=>$clinic,
        'is_active'=>1,'is_system'=>0,'created_by'=>$actor]);
    foreach ($permissions as $permission) {
        $insert('role_permissions', ['role_id'=>$role,'permission_id'=>$permission,'granted'=>1]);
    }
    $insert('clinic_users', ['user_id'=>$actor,'clinic_id'=>$clinic,'role_id'=>$role,'status'=>'active']);
    $common = ['gender'=>'other','status'=>'active','created_by'=>$actor];
    $other = $insert('patients', $common+['clinic_id'=>$foreign,'patient_id'=>'PERFF','first_name'=>'ForeignSentinel','last_name'=>'Other']);
    $insert('suppliers', ['clinic_id'=>$foreign,'name'=>'AAAForeignSentinel','is_active'=>1]);
    for ($start=0; $start<$n; $start+=100) {
        $patients = $suppliers = [];
        for ($i=$start; $i<$start+100; $i++) {
            $patients[] = $common+['clinic_id'=>$clinic,'patient_id'=>"PERFP$i",'first_name'=>'Synthetic','last_name'=>"Focus$i"];
            $suppliers[] = ['clinic_id'=>$clinic,'name'=>sprintf('Partner%05d',$n-1-$i),'is_active'=>1];
        }
        need($db->table('patients')->insertBatch($patients) === 100);
        need($db->table('suppliers')->insertBatch($suppliers) === 100);
    }
    $focus = (int)$db->table('patients')->where(['clinic_id'=>$clinic,'patient_id'=>'PERFP0'])->get()->getRow('id');
    need($focus > 0);
    $history = [];
    for ($i=0; $i<$visits; $i++) {
        $history[] = ['clinic_id'=>$clinic,'patient_id'=>$focus,'appointment_id'=>"PERFA$i",
            'appointment_date'=>(new DateTimeImmutable('2026-01-01'))->modify("-$i days")->format('Y-m-d'),
            'appointment_time'=>'09:00:00','duration'=>30,'appointment_type'=>'consultation','status'=>'completed','notes'=>"VisitPerf$i"];
    }
    need($db->table('appointments')->insertBatch($history) === $visits);
    need($db->transStatus() && $db->transCommit());
    file_put_contents($dir.'/ids', json_encode(compact('ids','focus','other')));
} else {
    ['ids'=>$ids,'focus'=>$focus,'other'=>$other] = json_decode(file_get_contents($dir.'/ids'), true);
}
$hashes = $counts = [];
foreach (['patients'=>$n,'suppliers'=>$n,'appointments'=>$visits,'finances'=>0,'provider_payouts'=>0,
    'finance_payments'=>0,'provider_payout_payments'=>0] as $table=>$expected) {
    foreach ($ids as $index=>$cid) {
        $rows = $db->table($table)->where('clinic_id',$cid)->orderBy('id')->get()->getResultArray();
        $counts[$table][] = count($rows);
        need(count($rows) === ($index ? (int)in_array($table,['patients','suppliers'],true) : $expected));
        $hashes[$table][] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        unset($rows);
    }
}
// Exclude mutable cardinalities and auto-increment counters.
$identity = ['php'=>PHP_VERSION, 'database'=>$db->query('SELECT VERSION() AS version')->getRow('version')];
foreach ([
    'schema'=>'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION',
    'indexes'=>'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, COLLATION, INDEX_TYPE
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
    'migrations'=>'SELECT * FROM migrations ORDER BY id',
] as $key=>$sql) {
    $rows = $db->query($sql)->getResultArray();
    need(count($rows) > 0);
    $identity[$key] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
}
echo json_encode(compact('focus','other','hashes','counts','visits','identity'), JSON_THROW_ON_ERROR);
