<?php

namespace App\Controllers\Api;

use CodeIgniter\Controller;

class Auth extends Controller
{
    public function sessionToken()
    {
        // Legacy first-party search clients must use the session search routes.
        return $this->response->noCache()->setStatusCode(410)->setJSON([
            'error' => ['code' => 'session_token_retired', 'message' => 'Use session search.'],
        ]);
    }
}
