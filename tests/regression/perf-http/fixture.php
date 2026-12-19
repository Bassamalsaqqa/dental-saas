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
$f16 = getenv('PERF_WORKLOAD') === 'history-v1';
need(in_array($n, $f16 ? [24,325] : [100,10000], true));
$visits = $f16 ? $n : ($n === 100 ? 24 : 305);
if ($f16) {
    $n = 2000;
}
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
if ($f16) {
    require __DIR__.'/history.php';
}
$mixed = getenv('PERF_WORKLOAD') === 'mixed-v1';
if ($mixed) {
    require __DIR__.'/mixed.php';
}
if (!empty($interactive)) {
    $tables['patients'] .= ' created_at';
    // PR32 sorts only by created_at. Give every synthetic registration its own second.
    $epoch = gmmktime(0, 0, 0, 1, 1, 2026);
    $registered = static fn (int $index): string => gmdate('Y-m-d H:i:s', $epoch + $index);
}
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
    if ($mixed || $f16) {
        $doctor = (int)$db->table('roles')->where(['clinic_id'=>null,'slug'=>'doctor','is_active'=>1,'is_system'=>1])->get()->getRow('id');
        need($doctor > 0 && min($permissions) > 0 && count(array_unique($permissions)) === 4);
        need(!$db->table('users')->whereIn('email',['perf_staff@example.test','perf_operator@example.test'])->countAllResults());
        need(!$db->table('clinics')->whereIn('slug',['perf_main','perf_foreign'])->countAllResults());
    }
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
    if (!empty($interactive)) {
        foreach ([['dashboard','view'], ['examinations','view'], ['examinations','create']] as [$module,$action]) {
            $permission = $db->table('permissions')->where(compact('module','action'))->get()->getRow('id');
            need((int) $permission > 0);
            $permissions[] = (int) $permission;
        }
    }
    if (!empty($workspace)) {
        $foreignEmail = 'other_operator@example.test';
        $otherUser = $insert('users', ['ip_address'=>'127.0.0.1','username'=>$foreignEmail,'email'=>$foreignEmail,
            'password'=>password_hash(bin2hex(random_bytes(20)),PASSWORD_BCRYPT),'first_name'=>'ForeignSentinel',
            'last_name'=>'Operator','active'=>1,'created_on'=>time()]);
        $otherRole = $insert('roles', ['name'=>'ForeignSentinel','slug'=>'perf_other','clinic_id'=>$foreign,
            'is_active'=>1,'is_system'=>0,'created_by'=>$otherUser]);
        $insert('clinic_users', ['user_id'=>$otherUser,'clinic_id'=>$foreign,'role_id'=>$otherRole,'status'=>'active']);
        // The baseline may predate this optional permission. Grant it only to the synthetic operator.
        $activity = ['module' => 'activity_log', 'action' => 'view'];
        $activityId = $db->table('permissions')->where($activity)->get()->getRow('id');
        $permissions[] = $activityId ?: $insert('permissions', $activity + ['name' => 'View synthetic activity']);
        $extra = $db->table('permissions')
            ->whereIn('module', ['dashboard','patients','appointments','examinations','treatments','prescriptions','settings','reports','users','finance','inventory'])
            ->whereIn('action', ['view','create','calendar','roles'])->get()->getResultArray();
        $permissions = array_unique(array_merge($permissions, array_column($extra, 'id')));
        if (getenv('WORKSPACE_EDITOR') === '1') {
            $edit = $db->table('permissions')->whereIn('module', ['finance','settings','inventory'])
                ->where('action','edit')->get()->getResultArray();
            need(count($edit) === 3);
            $permissions = array_unique(array_merge($permissions, array_column($edit, 'id')));
            $doctorRole = (int)$db->table('roles')->where(['clinic_id'=>null,'slug'=>'doctor','is_active'=>1])->get()->getRow('id');
            $doctorEmail = 'synthetic_doctor@example.test';
            $doctorUser = $insert('users', ['ip_address'=>'127.0.0.1','username'=>$doctorEmail,'email'=>$doctorEmail,
                'password'=>password_hash(bin2hex(random_bytes(20)), PASSWORD_BCRYPT), 'first_name'=>'Synthetic',
                'last_name'=>'Doctor','active'=>1,'created_on'=>time()]);
            $insert('clinic_users', ['user_id'=>$doctorUser,'clinic_id'=>$clinic,'role_id'=>$doctorRole,'status'=>'active']);
        }
    }
    foreach ($permissions as $permission) {
        $insert('role_permissions', ['role_id'=>$role,'permission_id'=>$permission,'granted'=>1]);
    }
    $insert('clinic_users', ['user_id'=>$actor,'clinic_id'=>$clinic,'role_id'=>$role,'status'=>'active']);
    $common = ['gender'=>'other','status'=>'active','created_by'=>$actor];
    $other = $insert('patients', $common+['clinic_id'=>$foreign,'patient_id'=>'PERFF','first_name'=>'ForeignSentinel','last_name'=>'Other']
        + (!empty($interactive) ? ['created_at'=>$registered(-1)] : []));
    $insert('suppliers', ['clinic_id'=>$foreign,'name'=>'AAAForeignSentinel','is_active'=>1]);
    for ($start=0; $start<$n; $start+=100) {
        $patients = $suppliers = [];
        for ($i=$start; $i<$start+100; $i++) {
            $patients[] = $common+['clinic_id'=>$clinic,'patient_id'=>"PERFP$i",'first_name'=>'Synthetic','last_name'=>"Focus$i"]
                + (!empty($interactive) ? ['created_at'=>$registered($i)] : []);
            $suppliers[] = ['clinic_id'=>$clinic,'name'=>sprintf($mixed ? 'Partner%05d Supplier' : 'Partner%05d',$n-1-$i),'is_active'=>1];
        }
        need($db->table('patients')->insertBatch($patients) === 100);
        need($db->table('suppliers')->insertBatch($suppliers) === 100);
    }
    $focus = (int)$db->table('patients')->where(['clinic_id'=>$clinic,'patient_id'=>'PERFP0'])->get()->getRow('id');
    need($focus > 0);
    if ($f16) {
        seedHistory($db,$insert,$clinic,$foreign,$focus,$other,$actor,$distribution,$clinical,$dir);
    } else {
        $history = [];
        for ($i=0; $i<$visits; $i++) {
            $history[] = ['clinic_id'=>$clinic,'patient_id'=>$focus,'appointment_id'=>"PERFA$i",
                'appointment_date'=>(new DateTimeImmutable('2026-01-01'))->modify("-$i days")->format('Y-m-d'),
                'appointment_time'=>'09:00:00','duration'=>30,'appointment_type'=>'consultation','status'=>'completed','notes'=>"VisitPerf$i"];
        }
        need($db->table('appointments')->insertBatch($history) === $visits);
    }
    if ($mixed) {
        seedMixed($db,$insert,$ids,$actor,$doctor,$n,$dir);
    }
    need($db->transStatus() && $db->transCommit());
    file_put_contents($dir.'/ids', json_encode(compact('ids','focus','other')));
} else {
    ['ids'=>$ids,'focus'=>$focus,'other'=>$other] = json_decode(file_get_contents($dir.'/ids'), true);
}
$hashes = $counts = [];
$expected = ['patients'=>[$n,1],'suppliers'=>[$n,1],'appointments'=>[$visits,0],
    'finances'=>$mixed?[2*$n,2]:[0,0],'provider_payouts'=>$mixed?[$n,1]:[0,0],
    'finance_payments'=>[0,0],'provider_payout_payments'=>[0,0]];
if ($mixed) {
    $expected += ['settings'=>[1,1],'clinic_users'=>[2,0],'users'=>[1,0],'activity_logs'=>[0,0],
        'inventory'=>[0,0],'inventory_supplier_links'=>[0,0]];
}
if ($f16) {
    foreach ($clinical as $rank=>$table) {
        $expected[$table] = [$distribution[$rank]+1,1];
    }
    $expected += ['clinical_charge_lines'=>[0,0],'clinic_users'=>[1,0],'roles'=>[1,0],'role_permissions'=>[4,0]];
}
foreach ($expected as $table=>$pair) {
    foreach ($ids as $index=>$cid) {
        $query = $db->table($table);
        if ($table === 'role_permissions') {
            $query->whereIn('role_id',$db->table('roles')->select('id')->where('clinic_id',$cid));
        } elseif ($table === 'users') {
            $query->whereIn('id',$db->table('provider_payouts')->select('provider_user_id')->where('clinic_id',$cid));
        } else {
            $query->where('clinic_id',$cid);
        }
        if ($table === 'activity_logs') {
            $query->where('entity_type','finance');
        }
        $rows = $query->orderBy($table === 'role_permissions' ? 'permission_id' : 'id')->get()->getResultArray();
        $counts[$table][] = count($rows);
        need(count($rows) === $pair[$index]);
        if (!empty($interactive) && $table === 'patients' && $index === 0) {
            foreach ($rows as $i=>$row) {
                need($row['patient_id'] === "PERFP$i" && $row['created_at'] === $registered($i));
            }
            if ($path === '/fixture') {
                // Private lookup for the picker and registry. Never assume contiguous generated IDs.
                $visible = array_merge(array_slice($rows, 0, 5), array_slice($rows, -100));
                $keys = array_column($visible, 'id', 'patient_id');
                need(file_put_contents($dir.'/interaction-ids', json_encode($keys, JSON_THROW_ON_ERROR)) > 0);
            }
        }
        if ($table === 'settings') {
            need($rows[0]['setting_key'] === 'currency' && $rows[0]['setting_value'] === 'ILS'
                && $rows[0]['updated_at'] === '2026-01-01 00:00:00');
        }
        if ($mixed && $table === 'finances') {
            foreach ($rows as $row) {
                need($row['currency'] === 'ILS' && $row['created_at'] === '2026-10-25 10:00:00'
                    && $row['payment_status'] === 'pending' && (float)$row['total_amount'] === 100.0);
            }
        }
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
