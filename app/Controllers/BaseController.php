<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Class BaseController
 *
 * BaseController provides a convenient place for loading components
 * and performing functions that are needed by all your controllers.
 * Extend this class in any new controllers:
 *     class Home extends BaseController
 *
 * For security be sure to declare any new methods as protected or private.
 */
abstract class BaseController extends Controller
{
    /**
     * Instance of the main Request object.
     *
     * @var CLIRequest|IncomingRequest
     */
    protected $request;

    /**
     * IonAuth library instance
     *
     * @var \App\Libraries\IonAuth
     */
    protected $ionAuth;

    /**
     * Session instance
     *
     * @var \CodeIgniter\Session\Session
     */
    protected $session;

    /**
     * Locale resolver instance
     *
     * @var \App\Services\LocaleResolverService
     */
    protected $localeResolver;

    /**
     * Resolved locale for current request
     */
    protected string $currentLocale = 'en';

    /**
     * Whether current locale should render RTL
     */
    protected bool $isRtl = false;

    /** Read-only presentation for this GET only. Never used for permission decisions. */
    private ?array $presentation = null;

    /**
     * An array of helpers to be loaded automatically upon
     * class instantiation. These helpers will be available
     * to all other controllers that extend BaseController.
     *
     * @var list<string>
     */
    protected $helpers = ['form', 'url', 'auth'];

    /**
     * @return void
     */
    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        // Do Not Edit This Line
        parent::initController($request, $response, $logger);
        $this->presentation = null;

        // Load IonAuth library
        $this->ionAuth = new \App\Libraries\IonAuth();
        $this->session = \Config\Services::session();
        $this->localeResolver = service('localeResolver');
        
        // Load settings helper
        helper('settings');
        helper('navigation');
        $this->applyRuntimeTimezone();
        $this->applyLocaleContext($request);

        // Inject clinic info globally for all view() helper calls, unless already set
        $renderer = \Config\Services::renderer();
        $renderer->setVar('locale', $this->currentLocale);
        $renderer->setVar('is_rtl', $this->isRtl);
        if (!isset($renderer->getData()['clinic'])) {
            $renderer->setVar('clinic', settings()->getClinicInfo());
        }

        // Global data injection for authenticated users (Switcher, Profile, etc)
        if ($this->isLoggedIn()) {
            $identity = $this->getUserDataForView();
            foreach ($identity as $key => $value) {
                $renderer->setVar($key, $value);
            }
            $user = $identity['user'] ?? null;
            if ($user) {
                // P5-11-UX: Control Plane Visibility
                $this->initPermissionService();
                $isSuperAdmin = $this->permissionService ? $this->permissionService->isSuperAdmin($user->id) : false;
                $renderer->setVar('is_super_admin', $isSuperAdmin);
                $renderer->setVar('global_mode', session()->get('global_mode'));
            }

            // Auto-track navigation breadcrumb
            $this->trackNavigation();
        }
    }

    private function trackNavigation(): void
    {
        try {
            $nav = service('navigation');
            if ($nav->shouldSkip()) {
                return;
            }

            $uri = service('uri');
            $segments = $uri->getSegments();
            $segment1 = $segments[0] ?? '';
            $segment2 = $segments[1] ?? '';
            $currentUrl = (string) $this->request->getUri();

            $icon = 'fa-circle';
            $label = ucfirst($segment1);

            $labelMap = [
                'dashboard' => ['label' => lang('UI.menuDashboard'), 'icon' => 'fa-tachometer-alt'],
                'patients' => ['label' => lang('UI.menuPatients'), 'icon' => 'fa-users'],
                'patient' => ['label' => lang('UI.menuPatients'), 'icon' => 'fa-user'],
                'examinations' => ['label' => lang('UI.menuExaminations'), 'icon' => 'fa-stethoscope'],
                'examination' => ['label' => lang('UI.menuExaminations'), 'icon' => 'fa-stethoscope'],
                'appointments' => ['label' => lang('UI.menuAppointments'), 'icon' => 'fa-calendar-alt'],
                'appointment' => ['label' => lang('UI.menuAppointments'), 'icon' => 'fa-calendar-alt'],
                'treatments' => ['label' => lang('UI.menuTreatments'), 'icon' => 'fa-tooth'],
                'treatment' => ['label' => lang('UI.menuTreatments'), 'icon' => 'fa-tooth'],
                'prescriptions' => ['label' => lang('UI.menuPrescriptions'), 'icon' => 'fa-prescription-bottle-alt'],
                'prescription' => ['label' => lang('UI.menuPrescriptions'), 'icon' => 'fa-prescription-bottle-alt'],
                'finance' => ['label' => lang('UI.menuFinance'), 'icon' => 'fa-dollar-sign'],
                'reports' => ['label' => lang('UI.menuReports'), 'icon' => 'fa-chart-bar'],
                'inventory' => ['label' => lang('UI.menuInventory'), 'icon' => 'fa-boxes'],
                'providers' => ['label' => lang('UI.menuProviders'), 'icon' => 'fa-handshake'],
                'users' => ['label' => lang('UI.menuUserManagement'), 'icon' => 'fa-users-cog'],
                'roles' => ['label' => lang('UI.menuRoleManagement'), 'icon' => 'fa-user-tag'],
                'settings' => ['label' => lang('UI.menuSettings'), 'icon' => 'fa-cog'],
                'notifications' => ['label' => lang('UI.notifications'), 'icon' => 'fa-bell'],
                'contracts' => ['label' => 'Contracts', 'icon' => 'fa-file-signature'],
                'odontogram' => ['label' => 'Odontogram', 'icon' => 'fa-tooth'],
            ];

            if (isset($labelMap[$segment1])) {
                $label = $labelMap[$segment1]['label'];
                $icon = $labelMap[$segment1]['icon'];
            }

            if (is_numeric($segment2) && $segment2 > 0) {
                $label = '#' . $segment2 . ' — ' . $label;
            }

            $nav->push($label, $currentUrl);
        } catch (\Throwable $e) {
            log_message('error', 'Navigation track error: event=NAVIGATION_TRACK_FAILED');
        }
    }

    /**
     * Supplement the global CSRF filter on confirmation forms.
     */
    protected function isSameOriginPost(): bool
    {
        $origin = $this->request->getHeaderLine('Origin');
        $site = $this->request->getHeaderLine('Sec-Fetch-Site');
        $uri = $this->request->getUri();
        return $this->request->is('post')
            && ($site === '' || $site === 'same-origin')
            && ($origin === '' || $origin === $uri->getScheme() . '://' . $uri->getAuthority());
    }

    protected function isLoggedIn()
    {
        return $this->ionAuth->loggedIn();
    }


    /**
     * Get current user
     *
     * @return object|null
     */
    protected function getCurrentUser()
    {
        return $this->ionAuth->user()->row();
    }

    /**
     * Get user groups
     *
     * @param int|null $userId
     * @return array
     */
    protected function getUserGroups($userId = null)
    {
        return $this->ionAuth->getUsersGroups($userId)->getResult();
    }

    /**
     * Get user data for views
     *
     * @return array
     */
    protected function getUserDataForView(): array
    {
        $context = null;
        if ($this->request?->getMethod() === 'GET') {
            $context = array_map(fn($key) => $this->session->get($key), [
                'user_id', 'active_clinic_id', 'global_mode', 'is_impersonating', 'impersonated_clinic_id',
            ]);
            if ($this->presentation && $this->presentation['context'] === $context) {
                return $this->presentation['data'];
            }
        }

        $user = $this->getCurrentUser();
        $data = [
            'user' => $user,
            'user_groups' => $user ? $this->getUserGroups() : [],
            'user_memberships' => $user ? (new \App\Services\ClinicService())->getMemberships($user->id) : [],
        ];
        if ($context !== null && $user && (int) $user->id === (int) $context[0]) {
            $this->presentation = compact('context', 'data');
        }
        return $data;
    }

    /**
     * Override the view method to automatically include user and clinic data
     *
     * @param string $name
     * @param array $data
     * @param array $options
     * @return string
     */
    protected function view(string $name, array $data = [], array $options = []): string
    {
        // Automatically merge user data if user is logged in
        if ($this->isLoggedIn()) {
            $data = array_merge($data, $this->getUserDataForView());
        }

        // Add clinic info if not already present
        if (!isset($data['clinic'])) {
            $data['clinic'] = settings()->getClinicInfo();
        }
        
        $renderer = \Config\Services::renderer();
        $previousData = method_exists($renderer, 'getData') ? $renderer->getData() : [];
        $previousScope = $previousData['v4PermissionScope'] ?? null;
        $previousCan = $previousData['v4Can'] ?? null;
        $restoreScope = ($previousScope instanceof \App\Libraries\ViewPermissionScope && $previousScope->active)
            ? $previousScope
            : null;
        $restoreCan = $restoreScope !== null ? $previousCan : null;

        $scope = new \App\Libraries\ViewPermissionScope();
        $scope->rendererId = spl_object_id($renderer);
        $data['v4PermissionScope'] = $scope;
        $data['v4Can'] = null;

        try {
            return view($name, $data, $options);
        } finally {
            $scope->active = false;
            $scope->checker = null;
            $scope->contextKey = null;
            $renderer->setVar('v4PermissionScope', $restoreScope);
            $renderer->setVar('v4Can', $restoreCan);
        }
    }

    /**
     * Require login - redirect to login if not logged in
     *
     * @return \CodeIgniter\HTTP\RedirectResponse|null
     */
    protected function requireLogin()
    {
        if (!$this->isLoggedIn()) {
            return redirect()->to('/auth/login');
        }
        return null;
    }

    /**
     * Permission service instance
     *
     * @var \App\Services\PermissionService
     */
    protected $permissionService;

    /**
     * Initialize permission service
     */
    protected function initPermissionService()
    {
        if (!$this->permissionService) {
            $this->permissionService = new \App\Services\PermissionService();
        }
    }

    /**
     * Check if user has permission for specific action
     *
     * @param string $module
     * @param string $action
     * @return bool
     */
    protected function hasPermission($module, $action)
    {
        $user = $this->getCurrentUser();
        if (!$user) {
            return false;
        }

        $this->initPermissionService();
        return $this->permissionService->hasPermission($user->id, $module, $action);
    }

    protected function strictDateOnly(mixed $value): ?string
    {
        // Date controls submit ISO. Also accept the configured slash format on older links.
        if (!is_string($value) || !preg_match('~^(?:\d{4}-\d{2}-\d{2}|\d{1,2}/\d{1,2}/\d{4})$~', trim($value))) {
            return null;
        }
        if (str_contains($value, '/') && !in_array(settings()->get('date_format', 'd/m/Y'), ['d/m/Y', 'm/d/Y'], true)) {
            return null;
        }
        $date = $this->normalizeDateOnly($value);
        if (!$date) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        return checkdate($month, $day, $year) ? $date : null;
    }

    /**
     * Normalize a date-only value to ISO (Y-m-d) using clinic/global date format settings.
     * Returns null when the input is empty or invalid.
     */
    protected function normalizeDateOnly(?string $value): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return $raw;
        }

        $format = (string) settings()->get('date_format', 'd/m/Y');
        if (in_array($format, ['d/m/Y', 'm/d/Y'], true)) {
            $pattern = '/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/';
            if (preg_match($pattern, $raw, $m)) {
                if ($format === 'd/m/Y') {
                    [$day, $month, $year] = [$m[1], $m[2], $m[3]];
                } else {
                    [$month, $day, $year] = [$m[1], $m[2], $m[3]];
                }
                $month = str_pad($month, 2, '0', STR_PAD_LEFT);
                $day = str_pad($day, 2, '0', STR_PAD_LEFT);
                if (checkdate((int) $month, (int) $day, (int) $year)) {
                    return "{$year}-{$month}-{$day}";
                }
                return null;
            }
        }

        $ts = strtotime($raw);
        return $ts === false ? null : date('Y-m-d', $ts);
    }

    /**
     * Normalize one POST field containing a date-only value to ISO Y-m-d.
     * Returns null for empty values, and null for invalid values.
     */
    protected function normalizePostedDateOnly(string $field): ?string
    {
        return $this->normalizeDateOnly((string) $this->request->getPost($field));
    }

    /**
     * Return the clinic's configured date format.
     */
    protected function getClinicDateFormat(): string
    {
        $format = (string) settings()->get('date_format', 'd/m/Y');
        return $format === '' ? 'd/m/Y' : $format;
    }

    /**
     * Build a validation rule string for clinic date inputs.
     *
     * Important:
     * UI date fields may be submitted as ISO `Y-m-d` because the shared layout
     * normalizes `data-clinic-date="1"` values on form submit.
     * Using generic `valid_date` keeps server validation compatible with both:
     * - displayed clinic format (e.g. d/m/Y, m/d/Y)
     * - normalized ISO format (Y-m-d)
     */
    protected function getClinicDateValidationRule(): string
    {
        return 'required|valid_date';
    }

    /**
     * Get user permissions
     *
     * @param int|null $userId
     * @return array
     */
    protected function getUserPermissions($userId = null)
    {
        if (!$userId) {
            $user = $this->getCurrentUser();
            if (!$user) {
                return [];
            }
            $userId = $user->id;
        }

        $this->initPermissionService();
        return $this->permissionService->getUserPermissions($userId);
    }

    /**
     * Check if user has role
     *
     * @param string $roleSlug
     * @param int|null $userId
     * @return bool
     */
    protected function hasRole($roleSlug, $userId = null)
    {
        if (!$userId) {
            $user = $this->getCurrentUser();
            if (!$user) {
                return false;
            }
            $userId = $user->id;
        }

        $this->initPermissionService();
        return $this->permissionService->hasRole($userId, $roleSlug);
    }

    /**
     * Check if user has any of the given roles
     *
     * @param array $roleSlugs
     * @param int|null $userId
     * @return bool
     */
    protected function hasAnyRole($roleSlugs, $userId = null)
    {
        if (!$userId) {
            $user = $this->getCurrentUser();
            if (!$user) {
                return false;
            }
            $userId = $user->id;
        }

        $this->initPermissionService();
        return $this->permissionService->hasAnyRole($userId, $roleSlugs);
    }

    /**
     * Require specific permission
     *
     * @param string $module
     * @param string $action
     * @return \CodeIgniter\HTTP\RedirectResponse|null
     */
    protected function requirePermission($module, $action)
    {
        if (!$this->hasPermission($module, $action)) {
            $this->session->setFlashdata('error', 'You do not have permission to perform this action.');
            return redirect()->to('/dashboard');
        }
        return null;
    }

    /**
     * Require specific role
     *
     * @param string|array $roleSlug
     * @return \CodeIgniter\HTTP\RedirectResponse|null
     */
    protected function requireRole($roleSlug)
    {
        $user = $this->getCurrentUser();
        if (!$user) {
            return redirect()->to('/auth/login');
        }

        $this->initPermissionService();
        
        if (is_array($roleSlug)) {
            if (!$this->permissionService->hasAnyRole($user->id, $roleSlug)) {
                $this->session->setFlashdata('error', 'You do not have the required role to access this page.');
                return redirect()->to('/dashboard');
            }
        } else {
            if (!$this->permissionService->hasRole($user->id, $roleSlug)) {
                $this->session->setFlashdata('error', 'You do not have the required role to access this page.');
                return redirect()->to('/dashboard');
            }
        }
        
        return null;
    }

    /**
     * Preserve only the scalar POST fields named by the form so old() can restore them.
     */
    protected function flashFormInput(array $fields): void
    {
        $input = [];
        foreach ($fields as $field) {
            $value = $this->request->getPost($field);
            if (is_string($value) || is_int($value)) {
                $input[$field] = $value;
            }
        }

        session()->setFlashdata('_ci_old_input', ['get' => [], 'post' => $input]);
    }

    protected function validateCredentialForm(array $rules): bool
    {
        $messages = [
            'required' => 'CredentialForm.required',
            'string' => 'CredentialForm.invalid',
            'integer' => 'CredentialForm.invalid',
            'valid_email' => 'CredentialForm.validEmail',
            'min_length' => 'CredentialForm.minLength',
            'max_length' => 'CredentialForm.maxLength',
            'matches' => 'CredentialForm.passwordMismatch',
        ];

        $fieldMessages = array_fill_keys(array_keys($rules), $messages);
        if (isset($fieldMessages['email'])) {
            $fieldMessages['email']['is_unique'] = 'CredentialForm.emailTaken';
        }
        return $this->validateData($this->request->getPost(), $rules, $fieldMessages);
    }

    /**
     * Sanitize internal return target to avoid open redirects.
     *
     * @param string|null $returnTo
     * @param array<int, string> $allowedPrefixes
     * @return string|null
     */
    protected function sanitizeInternalReturnTo(?string $returnTo, array $allowedPrefixes = ['patient', 'examination', 'appointment', 'treatment', 'prescription', 'finance']): ?string
    {
        $target = trim((string) $returnTo);
        if ($target === '') {
            return null;
        }

        $target = ltrim($target, '/');

        if (strpos($target, '://') !== false || strpos($target, '//') === 0) {
            return null;
        }

        if (!preg_match('#^[a-zA-Z0-9/_\\-?=&]+$#', $target)) {
            return \App\Libraries\DirectoryReturn::normalize($target, $allowedPrefixes);
        }

        foreach ($allowedPrefixes as $prefix) {
            if (preg_match('#^' . preg_quote($prefix, '#') . '(/|\\?|$)#', $target)) {
                return $target;
            }
        }

        return null;
    }

    protected function workflowReturnTo(array $allowedPrefixes = []): ?string
    {
        $allowedPrefixes = $allowedPrefixes ?: ['patient', 'patients', 'examination', 'examinations', 'appointment', 'appointments', 'treatment', 'treatments', 'prescription', 'prescriptions', 'finance'];

        return $this->sanitizeInternalReturnTo(
            (string) $this->request->getPost('return_to'),
            $allowedPrefixes
        );
    }

    /** A missing comparison must fail under the same lock as an out-of-date comparison. */
    protected function reviewedRecordRevision(): string
    {
        $header = $this->request->getHeaderLine('X-Record-Revision');
        $value = $header !== '' ? $header : $this->request->getPost('record_revision');
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) ? $value : '';
    }

    protected function clinicalCommandFailure(string $reviewPath, int $status = 409, string $messageKey = 'recordNeedsReview')
    {
        $message = lang('Studio.'.$messageKey);
        if (!$this->request->isAJAX()) {
            return redirect()->to(base_url($reviewPath))->with('error', $message);
        }
        return $this->response->setStatusCode($status)->setJSON([
            'success' => false,
            'requires_review' => true,
            'unavailable' => $messageKey === 'recordUnavailable',
            'unconfirmed' => $status === 503,
            'message' => $message,
        ]);
    }

    /** The caller has already validated the destination against the saved workflow. */
    protected function redirectAfterClinicalSave(int $patientId, string $fallback, ?string $returnTo)
    {
        if ($returnTo !== null && preg_match('#^patients?/#', $returnTo)
            && !\App\Libraries\PatientHistoryReturn::isDestination($patientId, $returnTo)) {
            $returnTo = null;
        }
        // A rejected destination must stay rejected even if another patient was selected in the form.
        return $this->redirectAfterWorkflow($fallback, returnToOverride: $returnTo, readPostedReturnTo: false);
    }

    protected function redirectAfterWorkflow(string $fallback, array $allowedPrefixes = [], ?string $returnToOverride = null, bool $readPostedReturnTo = true)
    {
        try {
            service('navigation')->completeWorkflow();
        } catch (\Throwable $e) {
            log_message('error', 'Navigation workflow completion failed: event=NAVIGATION_COMPLETION_FAILED');
        }

        $returnTo = $returnToOverride;
        if ($returnTo === null && $readPostedReturnTo) {
            $returnTo = $this->workflowReturnTo($allowedPrefixes);
        }

        return redirect()->to(base_url($returnTo ?: $fallback));
    }

    /**
     * Apply timezone at runtime using clinic settings when available.
     * Falls back to app default timezone to avoid relying on server defaults.
     */
    protected function applyRuntimeTimezone(): void
    {
        try {
            $fallbackTimezone = (string) (config('App')->appTimezone ?? 'UTC');
            $timezone = $fallbackTimezone;

            if (function_exists('settings')) {
                $settingsTimezone = settings()->getTimezone();
                if (is_string($settingsTimezone) && $settingsTimezone !== '') {
                    $timezone = $settingsTimezone;
                }
            }

            if (!in_array($timezone, timezone_identifiers_list(), true)) {
                $timezone = $fallbackTimezone;
            }

            date_default_timezone_set($timezone);
        } catch (\Throwable $e) {
            log_message('error', 'Timezone initialization failed: event=TIMEZONE_INIT_FAILED');
            date_default_timezone_set('UTC');
        }
    }

    /**
     * Resolve and apply UI locale for non-kiosk pages.
     */
    protected function applyLocaleContext(RequestInterface $request): void
    {
        if (!$request instanceof IncomingRequest) {
            return;
        }

        // Kiosk already resolves locale explicitly per clinic context.
        $uri = $request->getUri();
        $uriPath = trim((string) ($uri instanceof \CodeIgniter\HTTP\SiteURI ? $uri->getRoutePath() : $uri->getPath()), '/');
        if (str_starts_with($uriPath, 'kiosk')) {
            $this->currentLocale = strtolower((string) $request->getLocale() ?: 'en');
            $this->isRtl = $this->localeResolver->isRtl($this->currentLocale);
            return;
        }

        $appConfig = config('App');
        $supported = $appConfig->supportedLocales ?? ['en', 'ar'];
        $defaultLocale = strtolower((string) ($appConfig->defaultLocale ?? 'en'));
        $isControlPlane = str_starts_with($uriPath, 'controlplane') || str_starts_with($uriPath, 'rbac/');

        // Administrators visiting a clinic keep their platform language without
        // changing the language of the clinic they will return to.
        $platformLocale = $isControlPlane || session()->get('is_impersonating') === true;
        $settingsLocale = '';
        if (!$platformLocale) {
            $activeClinicId = (int) (session()->get('active_clinic_id') ?? 0);
            if ($activeClinicId > 0) {
                $settingsLocale = strtolower((string) settings()->get('ui_language', 'en'));
            }
        }

        $resolved = $this->localeResolver->resolve($request, [
            'supported' => $supported,
            'default' => $defaultLocale,
            'session_key' => $platformLocale ? 'cp_ui_locale' : 'ui_locale',
            'settings_locale' => $settingsLocale,
        ]);

        $this->localeResolver->apply($request, $resolved);
        $this->currentLocale = $resolved;
        $this->isRtl = $this->localeResolver->isRtl($resolved);
    }

    /**
     * Strip database connection/raw error entries from Model::errors() before returning to clients.
     *
     * @param array<int|string, mixed> $errors
     * @return array<string, string>
     */
    protected function filterSafeModelValidationErrors(array $errors): array
    {
        $safe = [];
        foreach ($errors as $field => $message) {
            if (!is_string($field) || $field === '') {
                continue;
            }
            if (str_contains($field, '\\')
                || (class_exists($field, false) && is_a($field, \CodeIgniter\Database\ConnectionInterface::class, true))
                || preg_match('/^[a-zA-Z_][a-zA-Z0-9_.*]*$/', $field) !== 1) {
                continue;
            }
            if (!is_string($message) || $message === '') {
                continue;
            }
            $safe[$field] = $message;
        }

        return $safe;
    }
}
