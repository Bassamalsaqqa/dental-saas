<?php
// Synthetic role controls only, after parity.py's unchanged snapshot check.
declare(strict_types=1);

$dir = getenv('DENTA_LIVE');
if (PHP_SAPI !== 'cli' || !$dir || getenv('PERF_WORKLOAD') !== 'mixed-v1' || getenv('PERF_SIZE') !== '100') {
    exit(1);
}
require 'scripts/TestDatabasePreflight.php';
require __DIR__.'/../provider-live/check.php';
\Scripts\TestDatabasePreflight::enforceEnvironment();
define('WRITEPATH', $dir.'/runtime/');
require 'system/Test/bootstrap.php';
verifyProviderCopy();
$db = \Config\Database::connect('tests');
[$clinic,$foreign] = json_decode(file_get_contents($dir.'/ids'), true, flags: JSON_THROW_ON_ERROR)['ids'];
$actor = $db->table('users')->where('email','perf_operator@example.test')->get()->getRow('id');
function ensureRoleFixture($ok): void
{
    if (!$ok) {
        throw new RuntimeException('Role fixture failed');
    }
}
ensureRoleFixture($clinic > 0 && $actor > 0);
// Run after all directory checks so the fallback case cannot alter their oracle.
ensureRoleFixture($db->table('provider_payouts')->where(['clinic_id'=>$clinic,
    'provider_name_snapshot'=>'Partner00005 Clinical'])->update(['provider_name_snapshot'=>null])
    && $db->affectedRows() === 1);
$model = new \App\Models\ProviderPayoutModel($db);
$day = '2026-10-25';
foreach (['getReportRowsByClinic','getProviderBreakdownByClinic'] as $method) {
    ensureRoleFixture($model->$method($clinic, '2026-10-26', null, 100) === []);
    ensureRoleFixture($model->$method($clinic, null, '2026-10-24', 100) === []);
}
$rows = $model->getReportRowsByClinic($clinic, $day, $day);
$groups = $model->getProviderBreakdownByClinic($clinic, $day, $day, 100);
ensureRoleFixture(count($rows) === 100 && count($groups) === 100);
$expected = ['Partner00000 CurrentAlpha','Partner00001 CurrentBravo','Partner00002 SnapshotCharlie',
    'Partner00003 SnapshotDelta','Partner00004 Clinical','User #0'];
$ids = [];
$last = PHP_INT_MAX;
foreach ($rows as $row) {
    ensureRoleFixture($row['id'] < $last && $row['created_at'] === '2026-10-25 11:00:00'
        && (float)$row['provider_share_amount'] === 20.0 && (float)$row['provider_balance_due'] === 20.0);
    $last = $row['id'];
    ensureRoleFixture(preg_match('/^PERF0I(\d+)$/D', $row['transaction_id'], $m));
    $i = (int)$m[1];
    ensureRoleFixture($row['currency'] === ($i === 99 ? 'USD' : 'ILS'));
    if (isset($expected[$i])) {
        ensureRoleFixture($row['provider_label'] === $expected[$i]);
        $ids[$i] = $db->table('finances')->select('id,patient_id')->where(['clinic_id'=>$clinic,
            'transaction_id'=>$row['transaction_id']])->get()->getRowArray();
    }
}
$totals = ['ILS'=>0.0,'USD'=>0.0];
foreach ($groups as $group) {
    ensureRoleFixture((int)$group['payout_count'] === 1 && (float)$group['provider_balance_total'] === 20.0);
    $totals[$group['currency']] += (float)$group['provider_share_total'];
}
ensureRoleFixture($totals === ['ILS'=>1980.0,'USD'=>20.0]
    && !array_diff($expected, array_column($groups, 'provider_label')) && count($ids) === 6);
ksort($ids);
echo json_encode($ids, JSON_THROW_ON_ERROR);
