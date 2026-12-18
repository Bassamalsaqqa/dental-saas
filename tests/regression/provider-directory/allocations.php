<?php
// Only run by parity.py against a preflighted private mixed-v1 copy.
declare(strict_types=1);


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
check($db->transBegin());
$insert = static function (string $table, array $data) use ($db): int {
    check($db->table($table)->insert($data));
    return (int)$db->insertID();
};
$payouts = [];
foreach (range(0, 3) as $i) {
    $row = $db->table('provider_payouts')->where(['clinic_id'=>$clinic,
        'provider_name_snapshot'=>sprintf('Partner%05d Snapshot%s', $i, ['Alpha','Bravo','Charlie','Delta'][$i])])
        ->get()->getRowArray();
    check($row && $row['provider_user_id'] > 0);
    $payouts[] = $row;
}
$invoice = $payouts[0]['finance_id'];
// Second allocation on the first invoice, plus an unaffiliated user with no snapshot.
foreach ([1,3,0] as $index) {
    $copy = $payouts[$index];
    unset($copy['id']);
    if ($index === 1) {
        $copy['finance_id'] = $invoice;
        $copy['patient_id'] = $payouts[0]['patient_id'];
    } elseif ($index === 3) {
        $copy['provider_name_snapshot'] = null;
    } else {
        $copy['status'] = 'void';
        $copy['finance_id'] = $payouts[1]['finance_id'];
        $copy['patient_id'] = $payouts[1]['patient_id'];
    }
    $copy['id'] = $insert('provider_payouts', $copy);
    $payouts[] = $copy;
}
$names = ['Partner00000 CurrentAlpha','Partner00001 CurrentBravo','Partner00002 SnapshotCharlie',
    'Partner00003 SnapshotDelta','Partner00001 CurrentBravo','Provider #'.$payouts[5]['provider_user_id']];
foreach (range(0,3) as $i) {
    $insert('clinical_charge_lines', ['clinic_id'=>$clinic,'finance_id'=>$invoice,
        'patient_id'=>$payouts[0]['patient_id'],'provider_type'=>'user',
        'provider_user_id'=>$payouts[$i]['provider_user_id'],'provider_name_snapshot'=>"LineSnapshot$i",
        'procedure_name'=>"ParityLine$i",'charge_date'=>'2026-10-25','service_date'=>'2026-10-25',
        'quantity'=>1,'unit_price'=>25,'gross_amount'=>25,'net_production_amount'=>25,
        'currency'=>'ILS','status'=>'invoiced']);
}
$lines = (new \App\Services\ClinicalChargeLineService())->getRowsForFinance($clinic, (int)$invoice);
check(count($lines) === 4);
foreach ($lines as $i=>$line) {
    check($line['procedure_name'] === "ParityLine$i" && $line['provider_name_snapshot'] === "LineSnapshot$i"
        && (float)$line['net_production_amount'] === 25.0 && $line['currency'] === 'ILS');
    check($i < 2 ? $line['provider_first_name'].' '.$line['provider_last_name'] === $names[$i]
        : $line['provider_first_name'] === null && $line['provider_last_name'] === null);
}
$payments = $expected = [];
foreach ([0,4,0,4,0,4,2,3,5,0] as $j=>$i) {
    $day = in_array($j,[2,3],true) ? '2026-10-26' : '2026-10-27';
    $id = $insert('provider_payout_payments', ['clinic_id'=>$j === 9 ? $foreign : $clinic,
        'provider_payout_id'=>$payouts[$i]['id'],'paid_date'=>$day,'amount'=>1,'payment_method'=>'cash',
        'liquidity_account'=>'safe_cash','created_at'=>$day.' 10:00:00']);
    if ($j !== 9) {
        $payments[] = $id;
        $expected[$id] = $i;
    }
}
foreach (array_count_values($expected) as $i=>$paid) {
    check($db->table('provider_payouts')->where(['clinic_id'=>$clinic,'id'=>$payouts[$i]['id']])
        ->update(['provider_paid_amount'=>$paid,'provider_balance_due'=>20-$paid,'status'=>'partial']));
}
$events = (new \App\Services\FinanceCashReadService($db))->ledger($clinic,'2026-10-26','2026-10-27')['rows'];
foreach ($events as $event) {
    check($event['event_source'] === 'provider_payout_payment' && isset($expected[$event['id']]));
    $i = $expected[$event['id']];
    check($event['counterparty'] === $names[$i] && $event['provider_payout_id'] === (int)$payouts[$i]['id']
        && $event['currency'] === 'ILS' && $event['amount_original'] === 1.0);
    unset($expected[$event['id']]);
}
check(!$expected);
$model = new \App\Models\ProviderPayoutModel($db);
$reports = array_column($model->getReportRowsByClinic($clinic), null, 'id');
$void = $reports[$payouts[6]['id']];
check($void['status'] === 'void' && (float)$void['provider_balance_due'] === 20.0);
check($reports[$payouts[5]['id']]['provider_label'] === 'User #'.$payouts[5]['provider_user_id']);
$groups = array_column($model->getProviderBreakdownByClinic($clinic,null,null,100),null,'provider_label');
$active = $groups[$names[0]];
check((int)$active['payout_count'] === 2 && (float)$active['provider_balance_total'] === 17.0
    && (float)$active['provider_share_total'] === 40.0 && (float)$active['provider_paid_total'] === 3.0);
check($db->transStatus() && $db->transCommit());
echo json_encode([$invoice, [$payouts[0]['id']=>[$payments[4],$payments[0],$payments[2]],
    $payouts[4]['id']=>[$payments[5],$payments[1],$payments[3]]]], JSON_THROW_ON_ERROR);
