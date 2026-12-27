<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\Security\Exceptions\SecurityException;

class AppApiCsrf implements FilterInterface
{
    use AppApiFilterResponse;

    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }

        try {
            service('security')->verify($request);
        } catch (SecurityException $e) {
            return $this->error('csrf_failed', 'Security token expired. Refresh and try again.', 419, 'CSRF Token Mismatch');
        }

        return null;
    }
}
