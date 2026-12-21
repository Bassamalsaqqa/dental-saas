<?php
declare(strict_types=1);
$bootstrap=getopt('',['bootstrap:'])['bootstrap']??'';if(PHP_SAPI!=='cli'||!is_file($bootstrap))exit(2);require $bootstrap;
$i=$db->query('SELECT DATABASE() db,@@port port,@@datadir datadir')->getRowArray();if($db->hostname!=='127.0.0.1'||$i['db']!=='m2c_finance_acceptance'||(int)$i['port']!==3307||!str_contains(str_replace('\\','/',$i['datadir']),'denta-m2c-20261021/disposable-mariadb/data'))throw new RuntimeException('Owned synthetic fixture required');
$prefix='registry_'.bin2hex(random_bytes(5)).'_';$cfg=config('Database')->default;$cfg['DBPrefix']=$prefix;$test=Config\Database::connect($cfg,false);$test->initialize();
$test->query('CREATE TABLE `'.$prefix.'inventory`(id INT AUTO_INCREMENT PRIMARY KEY,clinic_id INT,quantity INT NULL,min_quantity INT NULL,status VARCHAR(30),KEY clinic(clinic_id)) ENGINE=InnoDB');
$test->query('CREATE TABLE `'.$prefix.'treatments`(id INT AUTO_INCREMENT PRIMARY KEY,clinic_id INT,status VARCHAR(30),start_date DATE,KEY clinic(clinic_id)) ENGINE=InnoDB');
$stocks=[];$treatments=[];$monthStart=date('Y-m-01');$monthEnd=date('Y-m-t');
foreach(range(1,1200)as$id){$stocks[]=['clinic_id'=>$id%7?1:2,'quantity'=>$id%11===0?null:$id%8,'min_quantity'=>$id%9===0?null:3,'status'=>$id%4===0?'inactive':'active'];$treatments[]=['clinic_id'=>$id%7?1:2,'status'=>['active','completed','cancelled','on_hold','in_progress',null][$id%6],'start_date'=>[$monthStart,$monthEnd,'2020-01-01'][ $id%3 ]];}
foreach(array_chunk($stocks,200)as$rows)$test->table('inventory')->insertBatch($rows);foreach(array_chunk($treatments,200)as$rows)$test->table('treatments')->insertBatch($rows);
$n=0;function ck(bool$v,string$why):void{global$n;if(!$v)throw new RuntimeException($why);$n++;}
$active=false;$queries=0;CodeIgniter\Events\Events::on('DBQuery',static function()use(&$active,&$queries){if($active)$queries++;});
$expected = ['total_items'=>0, 'in_stock_items'=>0, 'low_stock_items'=>0, 'out_of_stock_items'=>0];
foreach ($stocks as $row) {
    if ($row['clinic_id'] !== 1) continue;
    $expected['total_items']++;
    if ($row['status'] !== 'active' || $row['quantity'] === null) continue;
    if ($row['quantity'] > 0) $expected['in_stock_items']++;
    if ($row['min_quantity'] !== null && $row['quantity'] <= $row['min_quantity']) $expected['low_stock_items']++;
    if ($row['quantity'] === 0) $expected['out_of_stock_items']++;
}
$queries=0;$active=true;$start=hrtime(true);try{$actual=(new App\Models\InventoryModel($test))->getListStatsByClinic(1);}finally{$active=false;}$inventory=['queries'=>$queries,'ms'=>round((hrtime(true)-$start)/1e6,3)];ck($actual===$expected,'Inventory counts all items but only active shortages in this clinic');ck($queries===1,'Four inventory counters one SQL');
$base=$test->table('treatments')->where('clinic_id',1);$queries=0;$active=true;$start=hrtime(true);try{$expected=['total'=>(clone$base)->countAllResults(),'active'=>(clone$base)->where('status','active')->countAllResults(),'completed'=>(clone$base)->where('status','completed')->countAllResults(),'cancelled'=>(clone$base)->where('status','cancelled')->countAllResults(),'on_hold'=>(clone$base)->where('status','on_hold')->countAllResults(),'monthly_treatments'=>(clone$base)->where('start_date >=',$monthStart)->where('start_date <=',$monthEnd)->countAllResults(),'active_treatments'=>(clone$base)->where('status','active')->countAllResults(),'completed_treatments'=>(clone$base)->where('status','completed')->countAllResults()];}finally{$active=false;}$before=['queries'=>$queries,'ms'=>round((hrtime(true)-$start)/1e6,3)];
$queries=0;$active=true;$start=hrtime(true);try{$actual=(new App\Models\TreatmentModel($test))->getTreatmentStatsByClinic(1);}finally{$active=false;}$after=['queries'=>$queries,'ms'=>round((hrtime(true)-$start)/1e6,3)];ck($actual===$expected,'Treatment aggregate exactly equals previous eight queries');ck($before['queries']===8&&$after['queries']===1,'Eight treatment counters one SQL');
$empty=(new App\Models\InventoryModel($test))->getListStatsByClinic(999);ck(array_sum($empty)===0&&count($empty)===4,'Empty clinic has zero counters');$empty=(new App\Models\TreatmentModel($test))->getTreatmentStatsByClinic(999);ck(array_sum($empty)===0&&count($empty)===8,'Empty clinic preserves full stats shape');
echo json_encode(['status'=>'PASS','checks'=>$n,'fixtures_retained'=>$prefix,'inventory_after'=>$inventory,'treatment_before'=>$before,'treatment_after'=>$after,'scope'=>'Actual MariaDB aggregate parity/query counts; local timings, not production capacity'],JSON_PRETTY_PRINT),PHP_EOL;
