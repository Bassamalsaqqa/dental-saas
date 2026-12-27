<?php
declare(strict_types=1);

use App\Services\BookingCurrencyReview;
use App\Services\InvoiceCorrectionMoney as Money;

// Fixed synthetic examples only. No application bootstrap, connection, input or apply mode.
if (PHP_SAPI !== 'cli' || $argc !== 1) exit(2);
foreach (['ClinicSchedulingSettings','BookingCurrencyReview','FinanceBookedCurrency','InvoiceCorrectionMoney'] as $service) {
    require dirname(__DIR__, 2)."/app/Services/$service.php";
}

$range = ['clinic_id'=>7, 'from'=>'2026-09-19', 'through'=>'2026-09-20', 'unit'=>'ILS', 'source'=>'synthetic-ledger-7'];
$base = ['clinic_id'=>7, 'created_at'=>'2026-09-19 10:00:00', 'amount'=>'800.00',
    'currency'=>'USD', 'amount_original'=>'200.00', 'exchange_rate'=>'4.000000'];
$setting = ['clinic_id'=>7, 'setting_key'=>'currency', 'setting_value'=>'ILS', 'created_at'=>'2026-09-01 00:00:00'];
echo "SYNTHETIC DRY RUN   Clinic 7   UTC to Asia/Hebron\n";
echo "Inclusive ILS history   2026-09-19 through 2026-09-20   synthetic-ledger-7\n";
foreach ([
    1 => [[$setting], []],
    2 => [[], []],
    3 => [[['setting_value'=>'USD'] + $setting], []],
    4 => [[], ['created_at'=>'2026-09-20 23:30:00']],
] as $id=>[$settings,$changes]) {
    $parent = ['id'=>$id,'transaction_type'=>'invoice'] + $base;
    $payment = $changes + ['id'=>$id,'finance_id'=>$id,'type'=>'payment','created_at'=>'2026-09-19 23:30:00'] + $base;
    $report = BookingCurrencyReview::group(7, [$range], new DateTimeZone('UTC'), new DateTimeZone('Asia/Hebron'),
        $parent, [$payment], $settings, []);
    echo "\nDocument $id   {$report['decision']}\n";
    foreach ($report['rows'] as $row) {
        printf("  %s #%d   %s   %s   %s %s at %s   booked %s   proposed %s   %s   %s\n",
            $row['kind'], $row['id'], $row['booking_day'], $row['status'], $row['currency'],
            $row['amount_original'], $row['exchange_rate'], $row['recorded_unit'] ?? 'unknown',
            $row['status'] === 'inferable' ? $row['unit'] : 'none', $row['evidence'], $row['reason']);
    }
    foreach ($report['counts'] as $status=>$count) echo "  $status rows   $count\n";
    foreach ($report['totals_cents'] as $kind=>$statuses) {
        foreach ($statuses as $status=>$units) {
            foreach ($units as $unit=>$cents) echo "  $kind   $status   ".Money::decimal($cents)." $unit\n";
        }
    }
}
echo "\nUncertain amounts excluded. Document and settlement totals are separate. No changes made.\n";
