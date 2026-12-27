<?php

namespace App\Filters;

use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

trait AppApiFilterResponse
{
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    private function error(string $code, string $message, int $status, ?string $reason = null): ResponseInterface
    {
        $response = service('response');
        $response = $reason === null
            ? $response->setStatusCode($status)
            : $response->setStatusCode($status, $reason);

        return $response->setJSON([
            'error' => [
                'code' => $code,
                'message' => $message,
                'details' => [],
            ],
            'meta' => [
                'request_id' => 'req_' . bin2hex(random_bytes(8)),
            ],
        ]);
    }
}
