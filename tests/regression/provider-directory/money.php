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
              3=>['payment_status'=>'cancelled'], 4=>['source_entity_type'=>'inventory_usage'],
              6=>['supplier_id'=>null], 7=>['supplier_id'=>$documents[2]['supplier_id']],
              8=>['supplier_id'=>$documents[9]['supplier_id']]] as $i=>$change) {
        check($db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$documents[$i]['id']])->update($change));
    }
    check($db->table('activity_logs')->insert(['clinic_id'=>$clinic, 'user_id'=>$first['created_by'],
        'entity_type'=>'finance','entity_id'=>$documents[5]['id'],'action'=>'create',
        'metadata'=>json_encode(['booked_currency'=>'USD'])]));
    // A cash receipt in another unit makes even a known ILS document uncertain.
    check($db->table('finance_payments')->insert($common + ['finance_id'=>$documents[10]['id'],
        'type'=>'payment','amount'=>10,'payment_method'=>'cash','payment_date'=>'2026-11-01',
        'created_at'=>'2026-11-01 10:00:00']));
    check($db->table('activity_logs')->insert(['clinic_id'=>$clinic, 'user_id'=>$first['created_by'],
        'entity_type'=>'finance','entity_id'=>$documents[10]['id'],'action'=>'payment',
        'metadata'=>json_encode(['booked_currency'=>'USD','receipt_id'=>$db->insertID()])]));
    $supplier = (int)$first['supplier_id'];
    check($db->table('suppliers')->where(['clinic_id'=>$clinic,'id'=>$supplier])->update(['contact_person'=>'عيادة %_']));
    check($db->table('inventory')->insert($common + ['supplier_id'=>$supplier,'item_name'=>'Synthetic',
        'category'=>'supplies','quantity'=>5,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>1,'status'=>'active']));
    $item = (int)$db->insertID();
    $alternate = (int)$documents[1]['supplier_id'];
    check($alternate > 0 && $alternate !== $supplier);
    foreach ([$supplier, $alternate] as $source) {
        check($db->table('inventory_supplier_links')->insert($common + ['supplier_id'=>$source,'inventory_id'=>$item]));
    }

    $dated = $read->projection($clinic, '9999-12-31', false);
    $current = $read->currentSupplierBills($clinic);
    // Independent wrapper for the fixture's known ILS base. Keep DECIMALs exact.
    $reference = "SELECT p.*, (history_unknown OR NOT (booked_currency <=> 'ILS')) unavailable,
        CASE WHEN payment_status='cancelled' THEN 0
             WHEN history_unknown OR (remaining>0 AND NOT (booked_currency <=> 'ILS')) THEN NULL
             ELSE remaining END open_balance
        FROM ($dated) p WHERE supplier_id IS NOT NULL";
    $rows = static function (string $sql) use ($db): array {
        $fields = ['id','transaction_id','supplier_id','booked_currency','gross','settled_total',
            'remaining','open_balance','unavailable','history_unknown','last_activity','receipt_count','payment_status'];
        $result = [];
        foreach ($db->query('SELECT '.implode(',', $fields)." FROM ($sql) b ORDER BY id")->getResultArray() as $row) {
            foreach ($fields as $field) {
                check(array_key_exists($field, $row));
                if ($row[$field] === null) {
                    continue;
                }
                if (in_array($field, ['id','supplier_id','unavailable','history_unknown','receipt_count'], true)) {
                    check(ctype_digit((string)$row[$field]));
                    $row[$field] = (int)$row[$field];
                } elseif (in_array($field, ['gross','settled_total','remaining','open_balance'], true)) {
                    check(preg_match('/^(-?\d+)(?:\.(\d{1,2})0*)?$/D', (string)$row[$field], $parts) === 1);
                    $row[$field] = $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
                } else {
                    check(is_string($row[$field]));
                }
            }
            check($row['id'] > 0 && $row['supplier_id'] > 0 && !isset($result[$row['id']]));
            $result[$row['id']] = $row;
        }
        return $result;
    };
    $actual = $rows($current);
    check($rows($reference) === $actual && count($actual) === 98);
    check(!isset($actual[$documents[6]['id']]) && !isset($actual[$documents[4]['id']]));
    $conflict = $actual[$documents[10]['id']];
    check($conflict['booked_currency'] === 'ILS' && $conflict['history_unknown'] === 1
        && $conflict['unavailable'] === 1 && $conflict['open_balance'] === null);
    $paid = $actual[$first['id']];
    check($paid['receipt_count'] === 3 && $paid['gross'] === '100.00' && $paid['settled_total'] === '32.00'
        && $paid['remaining'] === '68.00' && $paid['open_balance'] === '68.00' && $paid['last_activity'] === '2026-11-01');
    check($actual[$documents[3]['id']]['open_balance'] === '0.00');
    check($actual[$documents[5]['id']]['booked_currency'] === 'USD'
        && $actual[$documents[5]['id']]['unavailable'] === 1 && $actual[$documents[5]['id']]['open_balance'] === null);
    check($actual[$documents[7]['id']]['open_balance'] === '100.00'
        && $actual[$documents[2]['id']]['open_balance'] === null);
    $model = new \App\Models\SupplierModel($db);
    // Supplier LIKE uses ! as its escape character. Clinical search is literal.
    foreach (['%', '_'] as $wildcard) {
        check(count($model->getDirectoryDataByClinic($clinic, $wildcard, true)) === 100);
    }
    foreach (['عيادة','!%','!_','!%!_'] as $term) {
        $matches = $model->getDirectoryDataByClinic($clinic, $term, true);
        check(count($matches) === 1 && (int)$matches[0]['id'] === $supplier);
        check((int)$matches[0]['item_count'] === 1 && (float)$matches[0]['open_balance'] === 68.0);
    }
    // The same item belongs to both suppliers. Only the first has overlapping sources.
    $stockOnly = array_column($model->getDirectoryDataByClinic($clinic), null, 'id');
    check((int)$stockOnly[$supplier]['item_count'] === 1 && (int)$stockOnly[$alternate]['item_count'] === 1);
    check(!array_key_exists('open_balance', $stockOnly[$supplier]) && !array_key_exists('bill_count', $stockOnly[$alternate]));
    check($db->table('inventory')->insert($common + ['supplier_id'=>$alternate,'item_name'=>'Synthetic direct',
        'category'=>'supplies','quantity'=>0,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>1,'status'=>'inactive']));
    $directory = array_column($model->getDirectoryDataByClinic($clinic, '', true), null, 'id');
    check((int)$directory[$supplier]['item_count'] === 1 && (int)$directory[$alternate]['item_count'] === 2);
    check((int)$directory[$documents[2]['supplier_id']]['item_count'] === 0);
    check(count($directory) === 100 && !$model->billsForClinic($foreign, $supplier));
    foreach ([1,2,5,10] as $i) {
        $entry = $directory[$documents[$i]['supplier_id']];
        check(array_key_exists('open_balance', $entry) && $entry['open_balance'] === null);
    }
    check((int)$directory[$documents[2]['supplier_id']]['bill_count'] === 2);
    check((float)$directory[$documents[9]['supplier_id']]['open_balance'] === 200.0);
    foreach ([3,4,6,7,8] as $i) {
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
