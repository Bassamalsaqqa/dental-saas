<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;

class AppApiHttps implements FilterInterface
{
    use AppApiFilterResponse;

    public function before(RequestInterface $request, $arguments = null)
    {
        $arguments ??= [];
        $force = in_array('force', $arguments, true);

        if (! $force && ENVIRONMENT !== 'production') {
            return null;
        }

        if ($request->isSecure()) {
            return null;
        }

        return $this->error('https_required', 'HTTPS is required for App API requests.', 426, 'Upgrade Required');
    }
}
