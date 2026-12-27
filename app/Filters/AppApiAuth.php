<?php

namespace App\Filters;

use App\Libraries\IonAuth;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;

class AppApiAuth implements FilterInterface
{
    use AppApiFilterResponse;

    public function before(RequestInterface $request, $arguments = null)
    {
        if ((new IonAuth())->loggedIn()) {
            return null;
        }

        return $this->error('unauthenticated', 'Authentication required.', 401);
    }
}
