<?php
declare(strict_types=1);

use CodeIgniter\Commands\Utilities\Routes\FilterCollector;
use CodeIgniter\HTTP\Request;
use CodeIgniter\Router\DefinedRouteCollector;
use CodeIgniter\Router\Router;

require __DIR__ . '/bootstrap.php';
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});

// Match registered paths without invoking their handlers or executing middleware.
$routes = service('routes');
$filters = new FilterCollector();
$counts = $errors = [];
$manifest = hash_init('sha256');
foreach ((new DefinedRouteCollector($routes))->collect() as $route) {
    $verb = $route['method'];
    $pattern = $route['route'];
    $uri = str_replace(['([0-9]+)', '([^/]+)', '(.*)', '(thumbnail|preview)'], ['317', 'example', 'example', 'thumbnail'], $pattern);
    $router = new Router($routes, (new Request())->withMethod($verb));
    $router->handle($uri);
    $controller = $router->controllerName();
    $action = $router->methodName();
    if ($router->getMatchedRoute()[0] !== $pattern) {
        $errors[] = "$verb $pattern resolved to " . $router->getMatchedRoute()[0];
    } elseif (is_string($controller)) {
        if (!method_exists($controller, $action)) {
            $errors[] = "$verb $pattern missing $controller::$action";
        } else {
            $method = new ReflectionMethod($controller, $action);
            if (!$method->isPublic() || $method->getNumberOfRequiredParameters() > count($router->params())) {
                $errors[] = "$verb $pattern inaccessible $controller::$action";
            }
        }
    }
    $chain = $filters->get($verb, $uri);
    $entry = json_encode($route + $chain, JSON_THROW_ON_ERROR);
    hash_update($manifest, $entry . "\n");
    if (in_array('--details', $argv, true)) echo $entry, PHP_EOL;
    $counts[$verb] = ($counts[$verb] ?? 0) + 1;
}
fwrite(STDERR, json_encode($counts) . ' ' . hash_final($manifest) . PHP_EOL);
if (!$counts || $errors) throw new RuntimeException(implode("\n", $errors));
fwrite(STDERR, "Route targets verified\n");
