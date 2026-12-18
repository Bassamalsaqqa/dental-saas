<?php
declare(strict_types=1);

use App\Services\ClinicAdminLifecycleService;
use App\Services\PermissionService;

pcntl_alarm(25);
require __DIR__ . '/bootstrap.php';
[$operation, $clinic, $candidate, $operator, $expected] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$db = \Config\Database::connect('tests');
if (!(new PermissionService())->isSuperAdmin($operator)) {
    throw new RuntimeException('Expected platform operator');
}
$db->query('SET SESSION innodb_lock_wait_timeout = 15');
$id = static fn() => (int) $db->query('SELECT CONNECTION_ID() id')->getRow('id');
Config\Services::createRequest(config('App'));
session()->set(['global_mode' => true, 'user_id' => $operator]);
$locks = 0;
\CodeIgniter\Events\Events::on('DBQuery', static function ($query) use (&$locks): void {
    if (str_starts_with($query->getQuery(), 'SELECT id FROM clinics WHERE id = ')) {
        $locks++;
    }
});
$service = new ClinicAdminLifecycleService();
echo json_encode($id()), PHP_EOL;
fflush(STDOUT);
$result = match ($operation) {
    'assign' => $service->assignAdministrator($clinic, $candidate, $operator, 'waiting'),
    'replace' => $service->replaceAdministrator($clinic, $candidate, $operator, 'demote_to_staff', 'waiting', $expected),
    'restore' => $service->restoreAdministrator($clinic, $candidate, $operator, 'waiting', $expected),
};
echo json_encode([$id(), $locks, $db->transDepth, $db->transStatus(), $result['success'], $result['code']]), PHP_EOL;
