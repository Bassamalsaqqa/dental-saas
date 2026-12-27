<?php
declare(strict_types=1);
$bootstrap=getopt('',['bootstrap:'])['bootstrap']??'';if(PHP_SAPI!=='cli'||!is_file($bootstrap))exit(2);
try {
    require $bootstrap;
} catch (Throwable $error) {
    failReport($error);
}
// The framework's test exception handler may render an error and exit successfully.
set_exception_handler('failReport');
function failReport(Throwable $error): never
{
    fwrite(STDERR, sprintf("ReportsAggregationSql failed at %s:%d (%s)\n",
        basename($error->getFile()), $error->getLine(),
        get_class($error) === RuntimeException::class ? $error->getMessage() : get_class($error)));
    exit(1);
}
$i=$db->query('SELECT DATABASE() db,@@port port,@@datadir datadir,CURRENT_USER() actor')->getRowArray();
if($db->hostname!=='127.0.0.1'||$i['db']!=='m2c_report_scale_20261022'||(int)$i['port']!==3307||!str_contains(str_replace('\\','/',$i['datadir']),'denta-m2c-20261021/disposable-mariadb/data')||!str_starts_with($i['actor'],'m2c_test@'))throw new RuntimeException('Owned synthetic report schema required');
$prefix='rpt_'.bin2hex(random_bytes(4)).'_';$cfg=config('Database')->default;$cfg['DBPrefix']=$prefix;$testdb=Config\Database::connect($cfg,false);$testdb->initialize();
foreach(['patients'=>'created_at DATETIME,date_of_birth DATE,deleted_at DATETIME NULL','examinations'=>'deleted_at DATETIME NULL,examination_date DATE,examination_type VARCHAR(30),patient_id INT','appointments'=>'appointment_date DATE,appointment_type VARCHAR(30),status VARCHAR(30),patient_id INT','treatments'=>'start_date DATE,treatment_type VARCHAR(30),status VARCHAR(30),patient_id INT']as$t=>$fields){if(!$testdb->query('CREATE TABLE `'.$prefix.$t.'`(id INT AUTO_INCREMENT PRIMARY KEY,clinic_id INT NOT NULL,'.$fields.',INDEX clinic_date(clinic_id)) ENGINE=InnoDB'))throw new RuntimeException('Owned fixture table creation');}
$fixtures=[];$today=new DateTimeImmutable('today');
for($i=0;$i<1200;$i++){$day=['2025-12-31 23:59:59','2026-01-01 00:00:00','2026-01-31 23:59:59','2026-03-31 23:59:59','2026-04-01 00:00:00'][$i%5];$dob=$i%11===0?null:($i%13===0?'0000-00-00':$today->modify('-'.($i%90).' years')->modify('-'.($i%10).' days')->format('Y-m-d'));$fixtures[]=['clinic_id'=>$i%7===0?2:1,'created_at'=>$day,'date_of_birth'=>$dob];}
// Preserve legacy zero-date compatibility in this owned connection only.
$testdb->query("SET SESSION sql_mode='' ");foreach(array_chunk($fixtures,200)as$chunk)$testdb->table('patients')->insertBatch($chunk);
foreach(['examinations'=>['examination_date','examination_type'],'appointments'=>['appointment_date','appointment_type'],'treatments'=>['start_date','treatment_type']]as$t=>[$date,$type]){$rows=[];foreach(['2026-01-01','2026-01-31','2026-03-31','2026-04-01']as$d)foreach([1,2]as$c)$rows[]=['clinic_id'=>$c,$date=>$d,$type=>'routine','patient_id'=>7]+($t==='examinations'?[]:['status'=>'completed']);$testdb->table($t)->insertBatch($rows);}
$report=(new ReflectionClass(App\Controllers\Reports::class))->newInstanceWithoutConstructor();foreach(['patientModel'=>App\Models\PatientModel::class,'examinationModel'=>App\Models\ExaminationModel::class,'appointmentModel'=>App\Models\AppointmentModel::class,'treatmentModel'=>App\Models\TreatmentModel::class]as$name=>$class){$prop=new ReflectionProperty($report,$name);$prop->setValue($report,new $class($testdb));}
$request = new class {
    public string $locale = 'en';
    public function getLocale(): string { return $this->locale; }
};
(new ReflectionProperty($report, 'request'))->setValue($report, $request);
session()->set('active_clinic_id',1);$n=0;function ck(bool$v,string$m):void{global$n;if(!$v)throw new RuntimeException($m);$n++;}
$active = false;
$queries = 0;
$schemaQueries = 0;
CodeIgniter\Events\Events::on('DBQuery', static function ($query) use (&$active, &$queries, &$schemaQueries) {
    if ($active) {
        ++$queries;
        if (str_starts_with($query->getQuery(), 'SHOW TABLES')) {
            ++$schemaQueries;
        }
    }
});
function runMethod($report,string$name,array$args):array{global$active,$queries,$schemaQueries;$queries=$schemaQueries=0;$active=true;try{$value=(new ReflectionMethod($report,$name))->invokeArgs($report,$args);}finally{$active=false;}return[$value,$queries];}
[$result,$queries]=runMethod($report,'getMonthlyPatientsData',['2026-01-15','2026-03-03']);$expected=[];foreach(['2026-01','2026-02','2026-03']as$month){$count=0;foreach($fixtures as$f)if($f['clinic_id']===1&&str_starts_with($f['created_at'],$month))$count++;$expected[]=['month_key'=>$month,'month'=>date('M Y',strtotime($month.'-01')),'count'=>$count];}ck($result===$expected,'Whole-month expansion, timestamps, zero buckets and tenant parity');ck($queries===1,'Monthly patients single SQL');
// Exercise the real cold report before profiling individual charts. The report
// resolves staged schedule storage once, before the three grouped reads.
$window = ['2026-01-15', '2026-03-03', ['patient_id'=>7, 'appointment_type'=>'routine', 'appointment_status'=>'completed']];
[$appointments, $coldQueries] = runMethod($report, 'getAppointmentReports', $window);
ck($coldQueries === 4 && $schemaQueries === 1, 'Cold appointment report requires one schema lookup and three aggregates');
ck(array_column($appointments['monthly_appointments'], 'count') === [2, 0, 1]
    && (int) $appointments['appointment_types'][0]['count'] === 1
    && (int) $appointments['status_distribution'][0]['count'] === 1, 'Appointment report month and exact date ranges');
[$repeat, $repeatQueries] = runMethod($report, 'getAppointmentReports', $window);
ck($repeat === $appointments && $repeatQueries === 3, 'Repeat appointment report executes only three aggregates');
foreach(['getMonthlyExaminationsData'=>['patient_id'=>7,'examination_type'=>'routine'],'getMonthlyAppointmentsData'=>['patient_id'=>7,'appointment_type'=>'routine','appointment_status'=>'completed'],'getMonthlyTreatmentsData'=>['patient_id'=>7,'treatment_type'=>'routine','treatment_status'=>'completed']]as$method=>$filters){[$v,$q]=runMethod($report,$method,['2026-01-15','2026-03-03',$filters]);ck(array_column($v,'count')===[2,0,1],$method.' filter/tenant/window parity');ck($q===1,$method.' single query');$filters['patient_id']=99;[$v,$q]=runMethod($report,$method,['2026-01-15','2026-03-03',$filters]);ck(array_column($v,'count')===[0,0,0],$method.' patient filter');}
$request->locale = 'ar';
[$arabic, $queries] = runMethod($report, 'getMonthlyExaminationsData', ['2026-01-15', '2026-03-03']);
ck(array_column($arabic, 'month_key') === ['2026-01', '2026-02', '2026-03']
    && array_column($arabic, 'count') === [2, 0, 1]
    && $arabic[0]['month'] === App\Services\FinanceDocumentSummary::monthLabel('2026-01', 'ar')
    && $queries === 1, 'Localized month labels preserve keys and whole-month totals');
$request->locale = 'en';
$expected=array_fill_keys(['0-18','19-35','36-50','51-65','65+'],0);foreach($fixtures as$f)if($f['clinic_id']===1&&$f['date_of_birth']){$age=date_diff(date_create($f['date_of_birth']),date_create('today'))->y;$key=$age<=18?'0-18':($age<=35?'19-35':($age<=50?'36-50':($age<=65?'51-65':'65+')));$expected[$key]++;}
[$ages,$q]=runMethod($report,'getAgeGroupData',[[]]);ck($ages===$expected,'DOB grouped frequencies preserve PHP calendar and legacy-zero-date semantics');ck($q===1,'DOB single SQL');$distinct=(int)$testdb->query('SELECT COUNT(DISTINCT date_of_birth) n FROM `'.$prefix.'patients` WHERE clinic_id=1')->getRowArray()['n'];ck($distinct<count(array_filter($fixtures,fn($f)=>$f['clinic_id']===1)),'DOB hydration reduced to distinct dates');
// Actual before/after monthly query benchmark on the same synthetic fixtures.
$beforeRows=[];$queries=0;$active=true;$start=hrtime(true);
try{for($month=1;$month<=12;$month++){$day=sprintf('2026-%02d-01',$month);$count=(new App\Models\PatientModel($testdb))->where('clinic_id',1)->where('created_at >=',$day.' 00:00:00')->where('created_at <=',date('Y-m-t',strtotime($day)).' 23:59:59')->countAllResults();$beforeRows[]=['month_key'=>substr($day,0,7),'month'=>date('M Y',strtotime($day)),'count'=>$count];}}finally{$active=false;}
$before=['queries'=>$queries,'milliseconds'=>round((hrtime(true)-$start)/1e6,3)];$start=hrtime(true);[$afterRows,$q]=runMethod($report,'getMonthlyPatientsData',['2026-01-01','2026-12-31']);$after=['queries'=>$q,'milliseconds'=>round((hrtime(true)-$start)/1e6,3)];ck($beforeRows===$afterRows,'Actual twelve-query baseline matches grouped result');ck($before['queries']===12&&$after['queries']===1,'Actual monthly query reduction12to1');
// Add hidden rows after the report comparisons to isolate page visibility.
$hiddenExam = ['clinic_id'=>1, 'examination_date'=>'2026-01-01', 'examination_type'=>'routine'];
ck($testdb->table('patients')->insert(['clinic_id'=>1, 'deleted_at'=>'2026-02-01']), 'Deleted patient fixture');
$deletedId = (int) $testdb->insertID();
ck($deletedId > 0, 'Deleted patient ID');
ck($testdb->table('examinations')->insert($hiddenExam + ['patient_id'=>$deletedId]), 'Exam on deleted file');
ck($testdb->table('examinations')->insert($hiddenExam + ['patient_id'=>7, 'deleted_at'=>'2026-02-01']), 'Deleted exam on visible file');
ck($testdb->table('examinations')->insert($hiddenExam + ['patient_id'=>8]), 'Exam referencing another clinic’s patient');
$examModel=new App\Models\ExaminationModel($testdb);$queries=0;$active=true;try{$counts=$examModel->countByPatientIdsForClinic(1,[7,8,99,$deletedId]);}finally{$active=false;}ck($counts===[7=>4,8=>0,99=>0,$deletedId=>0],'Actual patient-page aggregate count and tenant isolation');ck($queries===1,'Actual patient-page count single SQL');
// Extend the synthetic tables only after checking the ordinary schema.
ck(!config('ClinicOperations')->linkedScheduleAmendments, 'Amendment writes must remain disabled');
$testdb->query("ALTER TABLE {$prefix}appointments MODIFY clinic_id INT UNSIGNED NOT NULL,
    MODIFY appointment_date DATE NOT NULL, ADD appointment_time TIME NOT NULL DEFAULT '10:00:00',
    ADD duration INT NOT NULL DEFAULT 30, ADD provider_user_id INT UNSIGNED, ADD chair_name VARCHAR(100),
    ADD room_id INT UNSIGNED, ADD room_name_snapshot VARCHAR(100), ADD INDEX appointment_range (clinic_id, appointment_date)");
require_once APPPATH . 'Database/StagedMigrations/2026-12-09-190001_CreateAppointmentScheduleAmendments.php';
(new App\Database\Migrations\CreateAppointmentScheduleAmendments(Config\Database::forge($testdb)))->up();
// Move into February, through February and out, and into March from April.
foreach ([[1,1,1,'02-01'], [1,3,1,'02-02'], [1,3,2,'04-01'], [1,7,1,'03-03'], [2,2,1,'03-01']] as [$clinic,$id,$revision,$day]) {
    $testdb->table('appointment_schedule_amendments')->insert([
        'clinic_id'=>$clinic, 'appointment_id'=>$id, 'revision'=>$revision, 'previous_revision'=>$revision-1,
        'actor_user_id'=>1, 'request_key'=>str_pad((string)$revision,32,'0'), 'request_fingerprint'=>str_repeat('a',64),
        'recorded_at'=>'2025-01-01', 'reason'=>'fixture', 'prior_schedule'=>'{}', 'appointment_date'=>"2026-$day",
        'appointment_time'=>'10:00:00', 'duration'=>30, 'timezone'=>'UTC',
        'start_utc'=>"2026-$day 10:00:00", 'end_utc'=>"2026-$day 10:30:00",
    ]);
}
[$chart] = runMethod($report, 'getMonthlyAppointmentsData', $window);
ck(array_column($chart, 'count') === [0,1,2], 'Latest effective dates, whole months and tenant scope');
$sql = str_replace('`', '', (string)$testdb->getLastQuery());
foreach (['original', 'revision'] as $source) {
    ck(str_contains($sql, "$source.appointment_date >= '2026-01-01'")
        && str_contains($sql, "$source.appointment_date <= '2026-03-31'"), "Bound both endpoints on $source");
}

$testdb->query("ALTER TABLE {$prefix}patients ADD patient_id INT, ADD first_name TEXT, ADD last_name TEXT, ADD gender TEXT");
$testdb->query("ALTER TABLE {$prefix}examinations ADD examination_id INT, ADD appointment_id INT,
    ADD status VARCHAR(30), ADD created_at DATETIME");
$testdb->query("INSERT INTO {$prefix}examinations (id,clinic_id,patient_id,examination_date,appointment_id,status) VALUES
    (101,1,7,'2026-01-15',1,'completed'), (102,2,8,'2026-01-15',1,'completed'), (103,1,7,'2026-01-15',1,'completed')");
$testdb->query("CREATE TABLE {$prefix}examination_note_signatures (id INT, clinic_id INT, examination_id INT)");
$testdb->query("CREATE TABLE {$prefix}examination_note_addenda (clinic_id INT, examination_id INT, reason TEXT)");
$testdb->query("INSERT INTO {$prefix}examination_note_addenda VALUES (1,101,?), (2,103,?)",
    [App\Services\ExaminationError::REASON, App\Services\ExaminationError::REASON]);
$testdb->resetDataCache();
$associated = $examModel->getAssociatedByAppointmentIdsForClinic(1, [1]);
ck(array_map('intval', array_column($associated[1], 'id')) === [103], 'Visit excludes only local error');
ck(array_map('intval', array_column($examModel->searchExaminationsByClinic(1), 'id')) === [103], 'Search excludes only local error');
foreach ([$examModel->getExaminationsByClinic(1), $examModel->getCalendarExaminationsByClinic(1,'2026-01-01','2026-01-31')] as $rows) {
    $flags = array_column($rows, 'entered_in_error', 'id');
    ck((int)($flags[101] ?? -1) === 1 && (int)($flags[103] ?? -1) === 0 && !isset($flags[102]), 'Local error flag and clinic scope');
}
session()->remove('active_clinic_id');[$v,$q]=runMethod($report,'getMonthlyPatientsData',['2026-01-01','2026-03-01']);ck($v===[]&&$q===0,'Missing tenant yields empty data without query');
[$missing, $q] = runMethod($report, 'getAppointmentReports', $window);
ck($missing['monthly_appointments'] === [] && $q === 0, 'Missing appointment tenant performs no query');
echo json_encode(['status'=>'PASS','checks'=>$n,'actual_mariadb'=>true,'fixture_prefix'=>$prefix,'fixtures_retained'=>true,'patients'=>count($fixtures),'distinct_clinic_dob'=>$distinct,'monthly_queries_before_per_chart'=>3,'monthly_queries_after_per_chart'=>1,'dob_bound'=>'Distinct DOBs, not constant bucket-only SQL; existing PHP age semantics retained','monthly_before'=>$before,'monthly_after'=>$after,'production_capacity_claim'=>false],JSON_PRETTY_PRINT),PHP_EOL;
