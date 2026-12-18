<?php
// Included only by the guarded mixed-v1 fixture.
$tables['users'] .= ' phone';
$tables['suppliers'] .= ' contact_person email phone whatsapp created_at';
$tables['finances'] .= ' due_date paid_date expense_category counterparty_name source_entity_type transaction_id transaction_type patient_id supplier_id amount amount_original total_amount discount_amount tax_amount balance_due currency exchange_rate payment_method payment_status amount_paid service_type transaction_date created_at updated_at created_by';
$tables['provider_payouts'] .= ' patient_id finance_id provider_type provider_user_id provider_name_snapshot split_mode split_value gross_amount provider_share_amount clinic_share_amount provider_paid_amount provider_balance_due status currency created_at';
$tables['finance_payments'] .= ' type amount payment_date finance_id created_at';
$tables['provider_payout_payments'] .= ' provider_payout_id';
$tables += [
    'settings'=>'clinic_id setting_key setting_value setting_type created_at updated_at',
    'activity_logs'=>'clinic_id entity_type entity_id action metadata created_at',
    'inventory'=>'clinic_id supplier_id',
    'inventory_supplier_links'=>'clinic_id inventory_id supplier_id',
];
foreach ($tables as $table=>&$fields) {
    if ($table !== 'role_permissions') {
        $fields .= ' id';
    }
}
unset($fields);

function seedMixed($db, $insert, $ids, $actor, $doctor, $n, $dir): void
{
    $email = 'perf_staff@example.test';
    $staff = $insert('users', ['ip_address'=>'127.0.0.1','username'=>$email,'email'=>$email,
        'password'=>password_hash(bin2hex(random_bytes(24)),PASSWORD_BCRYPT),'first_name'=>'Partner00000',
        'last_name'=>'Clinical','active'=>1,'created_on'=>time()]);
    need($staff > 0 && $staff !== $actor);
    $insert('clinic_users', ['user_id'=>$staff,'clinic_id'=>$ids[0],'role_id'=>$doctor,'status'=>'active']);
    foreach ($ids as $foreign=>$cid) {
        $date = '2026-01-01 00:00:00';
        $insert('settings', ['clinic_id'=>$cid,'setting_key'=>'currency','setting_value'=>'ILS',
            'setting_type'=>'string','created_at'=>$date,'updated_at'=>$date]);
        $count = $foreign ? 1 : $n;
        $keys = static function ($table, $key) use ($db,$cid,$count) {
            $rows = $db->table($table)->select("id,$key")->where('clinic_id',$cid)->get()->getResultArray();
            $map = array_map('intval',array_column($rows,'id',$key));
            need(count($map) === $count && count($rows) === $count && min($map) > 0);
            return $map;
        };
        $patients = $keys('patients','patient_id');
        $suppliers = $keys('suppliers','name');
        if (!$foreign) {
            need(file_put_contents($dir.'/oracle',json_encode(compact('staff','suppliers'), JSON_THROW_ON_ERROR)) > 0);
        }
        $base = ['clinic_id'=>$cid,'amount'=>100,'amount_original'=>100,'total_amount'=>100,
            'discount_amount'=>0,'tax_amount'=>0,'balance_due'=>100,'currency'=>'ILS','exchange_rate'=>1,
            'payment_method'=>'cash','payment_status'=>'pending','amount_paid'=>0,'service_type'=>'other',
            'transaction_date'=>'2026-10-25','created_at'=>'2026-10-25 10:00:00',
            'updated_at'=>'2026-10-25 10:00:00','created_by'=>$actor];
        for ($start=0; $start<$count; $start+=100) {
            $docs = $payouts = [];
            for ($i=$start; $i<min($start+100,$count); $i++) {
                $supplier = $suppliers[$foreign ? 'AAAForeignSentinel' : sprintf('Partner%05d Supplier',$i)] ?? 0;
                $patient = $patients[$foreign ? 'PERFF' : "PERFP$i"] ?? 0;
                need($supplier && $patient);
                $invoice = "PERF{$foreign}I$i";
                $docs[] = $base+['transaction_id'=>"PERF{$foreign}E$i",'transaction_type'=>'expense','supplier_id'=>$supplier,'patient_id'=>null];
                $docs[] = $base+['transaction_id'=>$invoice,'transaction_type'=>'invoice','supplier_id'=>null,'patient_id'=>$patient];
                $user = !$foreign && !$i;
                $payouts[$invoice] = ['clinic_id'=>$cid,'patient_id'=>$patient,'provider_type'=>$user?'user':'guest',
                    'provider_user_id'=>$user?$staff:null,'provider_name_snapshot'=>$foreign?'AAAForeignSentinel Guest':sprintf('Partner%05d Clinical',$i),
                    'split_mode'=>'fixed','split_value'=>20,'gross_amount'=>100,'provider_share_amount'=>20,
                    'clinic_share_amount'=>80,'provider_paid_amount'=>0,'provider_balance_due'=>20,'status'=>'unpaid',
                    'currency'=>'ILS','created_at'=>'2026-10-25 11:00:00'];
            }
            need($db->table('finances')->insertBatch($docs) === count($docs));
            $rows = $db->table('finances')->select('id,transaction_id,patient_id')->where(['clinic_id'=>$cid,'transaction_type'=>'invoice'])
                ->whereIn('transaction_id',array_keys($payouts))->get()->getResultArray();
            need(count($rows) === count($payouts));
            foreach ($rows as $row) {
                $key = $row['transaction_id'];
                need($payouts[$key]['patient_id'] === (int)$row['patient_id'] && (int)$row['id'] > 0);
                $payouts[$key]['finance_id'] = (int)$row['id'];
            }
            need(count(array_unique(array_column($payouts,'finance_id'))) === count($rows));
            need($db->table('provider_payouts')->insertBatch(array_values($payouts)) === count($rows));
        }
    }
}
