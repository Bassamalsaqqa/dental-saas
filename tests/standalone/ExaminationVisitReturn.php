<?php
// Exercise the real controller and internal destination filter without framework boot or SQL.
namespace CodeIgniter {
    class Controller {}
}

namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    require APPPATH . 'Controllers/BaseController.php';
    require APPPATH . 'Controllers/Examination.php';
    require APPPATH . 'Libraries/DirectoryReturn.php';
    require APPPATH . 'Libraries/PatientHistoryReturn.php';

    function has_permission($module, $action): bool
    {
        return $GLOBALS['canViewVisit'] && $module === 'appointments' && $action === 'view';
    }

    $type = new ReflectionClass(App\Controllers\Examination::class);
    $controller = $type->newInstanceWithoutConstructor();
    $resolve = $type->getMethod('resolveReturnTo');
    $visit = 'appointment/301';
    $desk = $visit . '?return_to=dashboard';
    foreach ([false, true] as $canViewVisit) {
        foreach ([0, 302, 301] as $appointmentId) {
            foreach ([$visit, $desk . '&extra=1', $desk . '&return_to=dashboard', $desk . '#assign-chair',
                      $visit . '?return_to=patient', '/' . $desk, 'https://example.invalid/' . $desk,
                      $desk . "\n", [$desk], $desk] as $raw) {
                $expected = $canViewVisit && $appointmentId === 301 && in_array($raw, [$visit, $desk], true)
                    ? $raw : null;
                if ($resolve->invoke($controller, 101, $raw, $appointmentId) !== $expected) {
                    throw new RuntimeException('Unexpected examination return for ' . json_encode([$canViewVisit, $appointmentId, $raw]));
                }
            }
        }
    }
    echo "PASS examination visit return\n";
}
