<?php

declare(strict_types=1);

// Run directly in a fresh CLI process without application or database bootstrap.
namespace CodeIgniter\Filters { interface FilterInterface {} }
namespace CodeIgniter\Security\Exceptions { class SecurityException extends \RuntimeException {} }
namespace CodeIgniter\HTTP {
    interface RequestInterface {}
    class IncomingRequest implements RequestInterface
    {
        public function isSecure(): bool { return false; }
    }

    class ResponseInterface
    {
        public array $calls = [];
        public function setStatusCode(...$args): self { $this->calls[] = $args; return $this; }
        public function setJSON(array $body): self { $this->calls[] = $body; return $this; }
    }
}
namespace App\Libraries {
    class IonAuth { public function loggedIn(): bool { return false; } }
}
namespace {
    use CodeIgniter\HTTP\IncomingRequest;
    use CodeIgniter\HTTP\ResponseInterface;
    use CodeIgniter\Security\Exceptions\SecurityException;

    if (PHP_SAPI !== 'cli') {
        exit;
    }

    function session(): object
    {
        return new class {
            public function get(string $key): ?bool { return $key === 'global_mode' ? true : null; }
        };
    }

    function service(string $name): object
    {
        return match ($name) {
            'session' => session(),
            'response' => new ResponseInterface(),
            'security' => new class {
                public function verify(IncomingRequest $request): never { throw new SecurityException(); }
            },
        };
    }

    function log_message(string $level, string $message): void
    {
        if ($level !== 'error' || $message !== 'AppApiPermission: missing route permission argument.') {
            throw new RuntimeException('Unexpected log');
        }
    }

    require __DIR__ . '/../../app/Filters/AppApiFilterResponse.php';
    $request = new IncomingRequest();
    $ids = [];
    foreach ([
        'Auth' => [[401], 'unauthenticated', 'Authentication required.'],
        'Csrf' => [[419, 'CSRF Token Mismatch'], 'csrf_failed', 'Security token expired. Refresh and try again.'],
        'Https' => [[426, 'Upgrade Required'], 'https_required', 'HTTPS is required for App API requests.'],
        'Permission' => [[403], 'forbidden', 'You do not have permission to access this resource.'],
        'Subscription' => [[422], 'tenant_context_missing', 'Select a clinic before continuing.'],
        'Tenant' => [[403], 'tenant_plane_required', 'Tenant mode is required for this resource.'],
    ] as $name => [$status, $code, $message]) {
        require __DIR__ . "/../../app/Filters/AppApi{$name}.php";
        $class = 'App\\Filters\\AppApi' . $name;
        $filter = new $class();
        for ($i = 0; $i < 2; $i++) {
            $response = $filter->before($request, $name === 'Https' ? ['force'] : []);
            $id = $response->calls[1]['meta']['request_id'] ?? '';
            $expected = [$status, [
                'error' => ['code' => $code, 'message' => $message, 'details' => []],
                'meta' => ['request_id' => $id],
            ]];
            if (!preg_match('/^req_[a-f0-9]{16}$/D', $id) || isset($ids[$id])
                || $response->calls !== $expected || $filter->after($request, $response) !== null
                || $response->calls !== $expected) {
                throw new RuntimeException("Unexpected AppApi{$name} denial or after effect");
            }
            $ids[$id] = true;
        }
    }
    echo "App API filter responses passed\n";
}
