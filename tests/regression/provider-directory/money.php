<?php
// Only run by parity.py against a preflighted private mixed-v1 copy.
declare(strict_types=1);

use App\Services\FinanceObligationReadService;

function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Parity failure at '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
}

$dir = getenv('DENTA_LIVE');
check(PHP_SAPI === 'cli' && $dir && getenv('PERF_WORKLOAD') === 'mixed-v1' && getenv('PERF_SIZE') === '100');
require 'scripts/TestDatabasePreflight.php';
require __DIR__.'/../provider-live/check.php';
\Scripts\TestDatabasePreflight::enforceEnvironment();
define('WRITEPATH', $dir.'/runtime/');
require 'system/Test/bootstrap.php';
verifyProviderCopy();
$db = \Config\Database::connect('tests');
[$clinic, $foreign] = json_decode(file_get_contents($dir.'/ids'), true, flags: JSON_THROW_ON_ERROR)['ids'];
check($clinic > 0 && $foreign > 0 && $clinic !== $foreign);
helper('settings');
service('session')->set('active_clinic_id', $clinic);
$invoice = $db->table('finances')->where(['clinic_id'=>$clinic,'transaction_id'=>'PERF0I0',
    'transaction_type'=>'invoice'])->get()->getRow('id');
check((int)$invoice > 0 && file_put_contents($dir.'/invoice', (string)$invoice) > 0);
$read = new FinanceObligationReadService($db);
try {
    $read->currentSupplierBills(0);
    throw new RuntimeException('Invalid scope accepted');
} catch (DomainException) {
}
check($db->transBegin());
try {
    $documents = $db->table('finances')->where(['clinic_id'=>$clinic,'transaction_type'=>'expense'])
        ->orderBy('id')->get()->getResultArray();
    check(count($documents) === 100);
    $first = $documents[0];
    $common = ['clinic_id'=>$clinic,'created_by'=>$first['created_by']];
    foreach (['payment'=>40,'refund'=>5,'void'=>3] as $type=>$amount) {
        check($db->table('finance_payments')->insert($common + ['finance_id'=>$first['id'],
            'type'=>$type,'amount'=>$amount,'payment_method'=>'cash','payment_date'=>'2026-11-01',
            'created_at'=>'2026-11-01 10:00:00']));
    }
    foreach ([1=>['created_at'=>'2025-01-01 00:00:00'], 2=>['payment_status'=>'partial'],
              3=>['payment_status'=>'cancelled'], 4=>['source_entity_type'=>'inventory_usage']] as $i=>$change) {
        check($db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$documents[$i]['id']])->update($change));
    }
    check($db->table('activity_logs')->insert(['clinic_id'=>$clinic, 'user_id'=>$first['created_by'],
        'entity_type'=>'finance','entity_id'=>$documents[5]['id'],'action'=>'create',
        'metadata'=>json_encode(['booked_currency'=>'USD'])]));
    $supplier = (int)$first['supplier_id'];
    check($db->table('suppliers')->where(['clinic_id'=>$clinic,'id'=>$supplier])->update(['contact_person'=>'عيادة %_']));
    check($db->table('inventory')->insert($common + ['supplier_id'=>$supplier,'item_name'=>'Synthetic',
        'category'=>'supplies','quantity'=>5,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>1,'status'=>'active']));
    check($db->table('inventory_supplier_links')->insert($common + ['supplier_id'=>$supplier,'inventory_id'=>$db->insertID()]));

    $dated = $read->projection($clinic, '9999-12-31', false);
    $current = $read->currentSupplierBills($clinic);
    $fields = 'id,supplier_id,booked_currency,remaining,history_unknown,receipt_count,payment_status';
    $rows = static fn(string $sql) => $db->query("SELECT $fields FROM ($sql) b ORDER BY id")->getResultArray();
    check($rows($dated) == $rows($current));
    $model = new \App\Models\SupplierModel($db);
    // Supplier LIKE uses ! as its escape character. Clinical search is literal.
    foreach (['%', '_'] as $wildcard) {
        check(count($model->getDirectoryDataByClinic($clinic, $wildcard, true)) === 100);
    }
    foreach (['عيادة','!%','!_','!%!_'] as $term) {
        $matches = $model->getDirectoryDataByClinic($clinic, $term, true);
        check(count($matches) === 1 && (int)$matches[0]['id'] === $supplier);
        check((int)$matches[0]['item_count'] === 2 && (float)$matches[0]['open_balance'] === 68.0);
    }
    $directory = array_column($model->getDirectoryDataByClinic($clinic, '', true), null, 'id');
    check(count($directory) === 100 && !$model->billsForClinic($foreign, $supplier));
    foreach ([1,2,5] as $i) {
        check($directory[$documents[$i]['supplier_id']]['open_balance'] === null);
    }
    foreach ([3,4] as $i) {
        check((int)$directory[$documents[$i]['supplier_id']]['bill_count'] === 0);
    }
    check($db->table('provider_payouts')->where(['clinic_id'=>$clinic,'provider_name_snapshot'=>'Partner00002 Clinical'])
        ->update(['provider_name_snapshot'=>' partner00001 clinical ', 'currency'=>'USD']));
    $providers = new \App\Models\ProviderPayoutModel($db);
    check(!$providers->getDirectoryProvidersByClinic($clinic, '%'));
    $staff = $providers->getDirectoryProvidersByClinic($clinic, '_');
    check(count($staff) === 1 && $staff[0]['email'] === 'perf_staff@example.test');
    $guests = $providers->getDirectoryProvidersByClinic($clinic, 'Partner00001');
    check(count($guests) === 1 && $guests[0]['payout_count'] === 2 && $guests[0]['provider_balance_total'] === null);
    check(\App\Services\ProviderCurrencySummary::format($guests[0], 'provider_balance_total') === '20.00 ILS / 20.00 USD');
    check($providers->getDirectoryProviderCount($clinic) === 99);
    check($db->transStatus());
} finally {
    check($db->transRollback());
}
echo "OK\n";
