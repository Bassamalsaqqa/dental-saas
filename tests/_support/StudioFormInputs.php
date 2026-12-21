<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Libraries\StudioContext;

/** Model the hidden input for synthetic clients that build forms without loading the editor.
 * Never replace a rendered value. Pass a blank value to exercise a missing marker.
 */
final class StudioFormInputs
{
    public static function fill(string $path, array $input): array
    {
        if (array_key_exists('rendered_context', $input)) return $input;

        static $forms = null;
        if ($forms === null) {
            $routes = service('routes', false);
            $routes->loadRoutes();
            $forms = [];
            foreach (array_keys($routes->getRoutes('POST')) as $route) {
                if (in_array('studioform', $routes->getFiltersForRoute($route, 'POST'), true)) {
                    $forms[] = '~^' . $route . '$~D';
                }
            }
        }
        $page = trim(explode('?', $path, 2)[0], '/');
        foreach ($forms as $pattern) {
            if (preg_match($pattern, $page)) {
                $input['rendered_context'] = StudioContext::marker();
                break;
            }
        }
        return $input;
    }
}
