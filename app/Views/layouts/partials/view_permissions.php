<?php
// Fresh single-render presentation checker only. Mutations, route filters, APIs,
// and server guards always revalidate canonical PermissionService authority.
$v4HasViewVars = isset($this) && method_exists($this, 'getData') && method_exists($this, 'setVar');
$v4ViewData = $v4HasViewVars ? $this->getData() : [];
$v4Scope = $v4ViewData['v4PermissionScope'] ?? null;
$v4RendererId = (isset($this) && is_object($this)) ? spl_object_id($this) : 0;

if (!($v4Scope instanceof \App\Libraries\ViewPermissionScope)
    || !$v4Scope->active
    || $v4Scope->rendererId !== $v4RendererId) {
    $v4Can = static function (string $module, string $action): bool {
        try {
            return function_exists('has_permission') ? (bool) has_permission($module, $action) : false;
        } catch (\Throwable $e) {
            if (function_exists('log_message')) {
                log_message('error', 'RBAC unwrapped view permission check failed: event=RBAC_VIEW_UNWRAPPED_CHECK_FAILED exception={exception}', [
                    'exception' => get_class($e),
                ]);
            }
            return false;
        }
    };
    if ($v4HasViewVars) {
        $this->setVar('v4Can', $v4Can);
    }
} else {
    $v4ReadContext = static function (): array {
        $session = function_exists('session') ? session() : null;
        $rawUserId = $session ? $session->get('user_id') : null;
        $userId = (is_int($rawUserId) || (is_string($rawUserId) && ctype_digit($rawUserId)))
            ? (int) $rawUserId
            : 0;
        $clinicId = (int) ($session ? ($session->get('active_clinic_id') ?? 0) : 0);
        $globalMode = ($session && $session->get('global_mode') === true) ? 1 : 0;
        $isImpersonating = ($session && $session->get('is_impersonating') === true) ? 1 : 0;
        $impersonatedClinicId = (int) ($session ? ($session->get('impersonated_clinic_id') ?? 0) : 0);
        $apiUserId = \App\Libraries\ApiRuntimeContext::getUserId();
        $apiClinicId = \App\Libraries\ApiRuntimeContext::getClinicId();

        $db = null;
        $dbFailed = false;
        try {
            $db = \Config\Database::connect();
        } catch (\Throwable $e) {
            $dbFailed = true;
            if (function_exists('log_message')) {
                log_message('error', 'RBAC view permission DB connect failed: event=RBAC_VIEW_DB_CONNECT_FAILED exception={exception}', [
                    'exception' => get_class($e),
                ]);
            }
        }
        $dbKey = $db instanceof \CodeIgniter\Database\BaseConnection
            ? (spl_object_id($db) . ':' . $db->getDatabase())
            : 'none';

        $contextKey = implode(':', [
            $userId,
            $clinicId,
            $globalMode,
            $isImpersonating,
            $impersonatedClinicId,
            $isImpersonating && \App\Libraries\ImpersonationVisit::hasCurrentVisit() ? 'visit' : 'none',
            $apiUserId === null ? 'null' : (string) $apiUserId,
            $apiClinicId === null ? 'null' : (string) $apiClinicId,
            $dbKey,
        ]);

        return [$contextKey, $userId, $db, $dbFailed];
    };

    $v4RefreshScope = static function () use ($v4Scope, $v4ReadContext): bool {
        [$contextKey, $userId, $db, $dbFailed] = $v4ReadContext();
        if ($dbFailed || !($db instanceof \CodeIgniter\Database\BaseConnection) || $userId <= 0) {
            $v4Scope->contextKey = $dbFailed ? null : $contextKey;
            $v4Scope->checker = static fn (string $module, string $action): bool => false;
            return !$dbFailed;
        }

        try {
            $service = new \App\Services\PermissionService($db);
            $v4Scope->checker = $service->createPresentationChecker($userId);
            $v4Scope->contextKey = $contextKey;
            return true;
        } catch (\Throwable $e) {
            if (function_exists('log_message')) {
                log_message('error', 'RBAC view permission initialization failed: event=RBAC_VIEW_INIT_FAILED user_id={user_id} exception={exception}', [
                    'user_id' => $userId,
                    'exception' => get_class($e),
                ]);
            }
            $v4Scope->contextKey = null;
            $v4Scope->checker = static fn (string $module, string $action): bool => false;
            return false;
        }
    };

    [$v4CurrentContextKey] = $v4ReadContext();
    if ($v4Scope->contextKey !== $v4CurrentContextKey || $v4Scope->checker === null) {
        $v4RefreshScope();
    }

    $v4Can = static function (string $module, string $action) use ($v4Scope, $v4ReadContext, $v4RefreshScope): bool {
        if (!$v4Scope->active) {
            return false;
        }
        [$currentContextKey] = $v4ReadContext();
        if ($v4Scope->contextKey !== $currentContextKey || $v4Scope->checker === null) {
            if (!$v4RefreshScope()) {
                return false;
            }
        }
        return ($v4Scope->checker)($module, $action);
    };

    $this->setVar('v4Can', $v4Can);
}

unset(
    $v4HasViewVars,
    $v4ViewData,
    $v4Scope,
    $v4RendererId,
    $v4ReadContext,
    $v4RefreshScope,
    $v4CurrentContextKey
);
