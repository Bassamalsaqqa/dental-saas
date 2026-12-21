<?php

declare(strict_types=1);

use CodeIgniter\Boot;
use CodeIgniter\Commands\Utilities\Routes\FilterCollector;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Request;
use CodeIgniter\Router\DefinedRouteCollector;
use CodeIgniter\Router\Router;
use Config\Paths;

// Run in a private source archive with vendor, empty writable and a clean CLI environment.
// Resolve synthetic paths only. Never run filters or invoke a controller.
$root = dirname(__DIR__, 2);
if (PHP_SAPI !== 'cli' || file_exists($root . '/.env') || getenv('CI_ENVIRONMENT') !== 'production') {
    exit(1);
}
define('ENVIRONMENT', 'production');
define('FCPATH', $root . '/public/');
chdir(FCPATH);
require $root . '/app/Config/Paths.php';
$paths = new Paths();
require $paths->systemDirectory . '/Boot.php';
Boot::bootConsole($paths);

$all = ['GET', 'HEAD', 'POST'];
$cases = [];
foreach (['appointment', 'examination', 'prescription', 'treatment'] as $entity) {
    $permission = $entity . 's,' . ($entity === 'prescription' ? 'print' : 'view');
    foreach ([$entity, $entity . 's'] as $prefix) {
        $cases["$prefix/:id/print"] = [$all, ucfirst($entity) . '::print', $permission];
    }
}
foreach (['print', 'export', 'pdf', 'download-pdf'] as $alias) {
    $action = $alias === 'download-pdf' ? 'downloadPdf' : $alias;
    $cases["odontogram/:id/$alias"] = [$all, "Odontogram::$action", 'patients,view'];
}
$cases += [
    'inventory/usage-print/:id' => [$all, 'Inventory::usagePrint', 'inventory,view'],
    'contracts/:id/print' => [['GET'], 'TreatmentContracts::print', 'patients,view'],
    'finance/:id/invoice' => [['GET', 'HEAD'], 'Finance::generateInvoice', 'finance,view'],
    'finance/:id/invoice/print' => [['POST'], 'Finance::generateInvoice', 'finance,view'],
    'finance/export' => [['POST'], 'Finance::export', 'finance,export'],
    'finance/statements/print' => [['GET'], 'Finance::printStatement', 'finance,view'],
    'finance/statements/export' => [['GET'], 'Finance::exportStatement', 'finance,export'],
    'reports/export' => [['GET', 'POST'], 'Reports::export', 'reports,export'],
    'activity-log/export' => [['GET'], 'ActivityLog::export', null],
    'controlplane/activity-log/export' => [['GET'], 'ControlPlane\ActivityLog::export', null],
];

$routes = service('routes');
// Use Spark's collector so a new output alias cannot silently escape the matrix.
$listed = [];
foreach ((new DefinedRouteCollector($routes))->collect() as $row) {
    if (preg_match('~(?:^|/)(?:print|usage-print|export|invoice|pdf|download-pdf)(?:/|$)~', $row['route'])) {
        $listed[] = $row['method'] . ' ' . $row['route'];
    }
}
$resolvedPairs = [];
$filters = new FilterCollector();
$matched = $absent = 0;
foreach ($cases as $template => [$verbs, $handler, $permission]) {
    $uri = str_replace(':id', '317', $template);
    $pattern = str_replace(':id', '([0-9]+)', $template);
    $params = str_contains($template, ':id') ? ['317'] : [];
    $chain = str_starts_with($template, 'controlplane/') ? ['controlplane'] : ['auth', 'tenant', 'subscription'];
    if ($permission !== null) {
        $chain[] = 'permission:' . $permission;
    }
    $authorization = $chain;
    foreach ($all as $verb) {
        $chain = $authorization;
        if ($verb === 'POST' && in_array($template, ['reports/export','finance/export'], true)) {
            $chain[] = 'studioform';
        }
        $expected = in_array($verb, $verbs, true);
        $router = new Router($routes, (new Request())->withMethod($verb));
        try {
            $router->handle($uri);
        } catch (PageNotFoundException $error) {
            if ($expected) {
                throw $error;
            }
            ++$absent;
            continue;
        }
        if (!$expected || $router->getMatchedRoute()[0] !== $pattern
            || $router->controllerName() . '::' . $router->methodName() !== '\\App\\Controllers\\' . $handler
            || $router->params() !== $params || $router->getFilters() !== $chain) {
            throw new RuntimeException("Unexpected route for $verb $template");
        }
        $resolved = $filters->get($verb, $uri);
        if ($resolved['before'] !== ['csrf', 'forcehttps', ...$chain]
            || $resolved['after'] !== [...array_reverse($chain), 'secureheaders', 'csrfjson', 'toolbar']) {
            throw new RuntimeException("Unexpected filters for $verb $template");
        }
        $resolvedPairs[] = "$verb $pattern";
        ++$matched;
    }
}
sort($listed);
sort($resolvedPairs);
if ($listed !== $resolvedPairs) {
    throw new RuntimeException('Print/export listing differs from the compatibility matrix');
}
echo count($cases), " patterns, $matched resolved, $absent unmatched\n";
