<?php
declare(strict_types=1);
$bootstrap=getopt('',['bootstrap:'])['bootstrap']??'';if(PHP_SAPI!=='cli'||!is_file($bootstrap))exit(2);require$bootstrap;
if($db->hostname!=='127.0.0.1'||(int)$db->port!==3307||$db->database!=='m2c_finance_acceptance'||$db->username!=='m2c_test')throw new RuntimeException('Disposable synthetic fixture only');$i=$db->query('SELECT @@datadir datadir,@@port port')->getRowArray();if((int)$i['port']!==3307||!str_contains(str_replace('\\','/',$i['datadir']),'denta-m2c-20261021/disposable-mariadb/data'))throw new RuntimeException('Physical owner identity required');
$shared=Config\Database::connect();$shared->initialize();$j=$shared->query('SELECT DATABASE() db,@@datadir datadir,@@port port')->getRowArray();if($j['db']!==$db->database||(int)$j['port']!==3307||!str_contains(str_replace('\\','/',$j['datadir']),'denta-m2c-20261021/disposable-mariadb/data'))throw new RuntimeException('Shared default connection must be the same owned synthetic instance');$db=$shared;

require_once dirname(__DIR__).'/_support/ExportRetentionFixture.php';

class SyntheticExportPlan
{
    public function assertFeature(...$args) {}
    public function assertQuota(...$args) {}
}

function storage($db, $base, $model = null)
{
    $service = new App\Services\StorageService();
    foreach (['attachmentModel'=>$model ?? new App\Models\FileAttachmentModel($db),
        'basePath'=>$base, 'planGuard'=>new SyntheticExportPlan()] as $key=>$value) {
        (new ReflectionProperty($service,$key))->setValue($service,$value);
    }
    return $service;
}

$n = 0;
function ck($value, $reason)
{
    global $n;
    if (!$value) throw new RuntimeException($reason);
    $n++;
}

$run = bin2hex(random_bytes(8));
$base = sys_get_temp_dir().'/denta-m2c-export-test-'.$run;
if (file_exists($base) || !mkdir($base,0700)) throw new RuntimeException('Scratch collision');
$scope = 'export_test_'.$run;
$all = fn($table) => $db->table($table)->orderBy('id')->get()->getResultArray();
$rows = fn() => $db->table('file_attachments')->where(['clinic_id'=>1,'entity_type'=>$scope,'purpose'=>$scope])
    ->orderBy('id')->get()->getResultArray();
$before = $all('file_attachments');
$settingsBefore = $all('settings');
if ($rows()) throw new RuntimeException('Scope collision');

try {
    \Tests\Support\ExportRetentionFixture::keepTwo($db, function () use ($db,$rows,$base,$scope) {
        $service = storage($db,$base);
        foreach (['one','two','three'] as $name) {
            $saved[$name] = $service->storeExport('synthetic-'.$name,$name.'.txt','text/plain',1,$scope,1,$scope);
            if ($name === 'two') {
                ck(array_column($rows(),'deleted_at') === [null,null], 'First two exports active');
            }
        }
        $snapshot = $rows();
        ck(array_map(fn($row)=>!empty($row['deleted_at']),$snapshot) === [true,false,false], 'Only oldest retired');
        foreach ($saved as $name=>$row) {
            ck(file_get_contents($base.'/'.$row['file_path']) === 'synthetic-'.$name, 'Physical evidence retained');
        }

        $badBase = $base.'/not-a-directory';
        file_put_contents($badBase,'sentinel');
        $badModel = new class($db) extends App\Models\FileAttachmentModel {
            public function insert($row=null,bool $returnID=true) { return false; }
        };
        foreach ([storage($db,$badBase),storage($db,$base,$badModel)] as $index=>$bad) {
            try {
                $bad->storeExport('failed','bad.txt','text/plain',1,$scope,1,$scope);
                throw new LogicException('Failed publication accepted');
            } catch (RuntimeException $error) {
                ck($error->getMessage() === ($index ? 'Export metadata could not be persisted.' : 'Export directory unavailable.'),
                    'Unexpected publication failure');
            }
            ck($snapshot === $rows(), 'Prior metadata changed');
            ck(count(glob($base.'/clinic_1/*')) === 3, 'Unexpected artifact after rollback');
        }
        ck(file_get_contents($badBase) === 'sentinel', 'Sentinel changed');
    });
} finally {
    $db->table('file_attachments')->where(['clinic_id'=>1,'entity_type'=>$scope,'purpose'=>$scope])->delete();
}
ck($before === $all('file_attachments'), 'Prior attachment rows changed');
ck($settingsBefore === $all('settings'), 'Synthetic settings changed');
$out = ['status'=>'PASS','checks'=>$n,'scratch'=>$base,'existing_files_modified'=>false,
    'physical_artifacts_retained'=>true,'seams'=>'Plan limits stubbed. Real storage, model, settings and retention.'];
file_put_contents($base.'/evidence.json',json_encode($out,JSON_PRETTY_PRINT));
echo json_encode($out,JSON_PRETTY_PRINT),PHP_EOL;
