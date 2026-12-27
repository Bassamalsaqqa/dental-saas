<?php
declare(strict_types=1);

// Run in its own PHP process. No framework bootstrap, database, cookies or HTTP.
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {
        public static function forPageNotFound(string $message): self { return new self($message); }
    }
}
namespace App\Controllers {
    class BaseController {
        public function __construct(protected object $ionAuth) {}
    }
}
namespace App\Models {
    class ClinicSubscriptionModel {
        public function withoutTenantScope(): self { return $this; }
        public function getCurrentSubscription(int $id): ?array { return $id === 42 ? ['clinic_id' => $id] : null; }
        public function markExpiredIfNeeded(array $sub): array { return $sub; }
        public static function canReadExpired(?array $sub, array $standing): bool { return false; }
        public static function evaluateStanding(?array $sub): array { return ['is_valid' => $sub !== null]; }
    }
}
namespace App\Services {
    class PlatformClinicPreview {
        public static function forSession(): ?array { return null; }
    }
    class PermissionService {
        public function hasPermission(int $actor, string $module, string $action): bool {
            return $actor === 7 && has_permission($module, $action);
        }
    }
    class PlanGuard {
        public function canAccessFinanceReports(int $clinic): bool {
            $GLOBALS['planReads'][] = $clinic;
            return $clinic === 42 && $GLOBALS['entitled'];
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    set_error_handler(static function (int $level, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $level, $file, $line);
    });
    const APPPATH = __DIR__ . '/../../app/';
    require APPPATH . 'Controllers/Home.php';
    require APPPATH . 'Libraries/StudioContext.php';
    require APPPATH . 'Libraries/ImpersonationVisit.php';
    require APPPATH . 'Libraries/PlatformNavigation.php';

    function check(bool $ok, string $why): void {
        if (!$ok) throw new RuntimeException($why);
    }
    function session(?string $key = null): mixed {
        return $key === null ? $GLOBALS['fixture'] : $GLOBALS['fixture']->get($key);
    }
    function has_permission(string $module, string $action): bool {
        return in_array("$module.$action", $GLOBALS['grants'], true);
    }
    function redirect(): object { return new class { public function to(string $url): string { return $url; } }; }

    $fixture = new class {
        public array $data = ['user_id' => 7, 'active_clinic_id' => 42, 'global_mode' => false];
        public function get(string $key): mixed { return $this->data[$key] ?? null; }
        public function loggedIn(): bool { return true; }
        public function getUserId(): int { return $this->get('user_id'); }
    };
    $home = new App\Controllers\Home($fixture);
    foreach ([
        [['finance.reports'], true, '/finance/reports', [42]],
        [['finance.reports'], false, null, [42]],
        [['activity_log.view'], false, '/activity-log', []],
        [['finance.reports', 'activity_log.view'], false, '/activity-log', []],
        [['reports.view', 'finance.reports'], false, '/reports', []],
        [['patients.view', 'activity_log.view'], true, '/patients', []],
        [['dashboard.view', 'finance.reports'], true, '/dashboard', []],
        [[], true, null, []],
    ] as [$grants, $entitled, $expected, $reads]) {
        $planReads = [];
        try {
            $actual = $home->index();
        } catch (CodeIgniter\Exceptions\PageNotFoundException $e) {
            $actual = null;
        }
        check($actual === $expected && $planReads === $reads, 'Landing failed for ' . implode(',', $grants));
    }
    $fixture->data['active_clinic_id'] = 43;
    $grants = ['activity_log.view'];
    try {
        $home->index();
        throw new RuntimeException('Missing subscription was accepted');
    } catch (CodeIgniter\Exceptions\PageNotFoundException $e) {}
    $fixture->data['active_clinic_id'] = 42;

    // Render the actual chooser, toolbar, menus and impersonation form with inert view helpers.
    function helper($name) {}
    function config($name) { return (object) ['enabled' => false]; }
    function service($name) { return new class { public function getSegments() { return ['activity-log']; } }; }
    function uri_string() { return session('global_mode') ? 'controlplane/dashboard' : 'activity-log'; }
    function current_url() { return new class {
        private array $query = [];
        public function addQuery($key, $value): self { $this->query[$key] = $value; return $this; }
        public function __toString() { return '/' . uri_string() . ($this->query ? '?' . http_build_query($this->query) : ''); }
    }; }
    function base_url($path = '') { return '/' . $path; }
    function asset_version($path) { return 'test'; }
    function provider_directory_label($can) { return 'UI.menuProviders'; }
    function csrf_field() { return '<input name="csrf">'; }
    function csrf_header() { return 'X-Test'; }
    function csrf_hash() { return 'test'; }
    function csrf_token() { return 'csrf'; }
    function form_open($path) { return '<form>'; }
    function form_close() { return '</form>'; }
    function lang($key) {
        if (str_starts_with($key, 'UI.')) return $GLOBALS['ui'][substr($key, 3)] ?? $key;
        return $GLOBALS['messages'][substr($key, 7)] ?? $key;
    }
    function esc($value, $context = 'html') { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function view($path, $data = []) {
        return $path === 'components/studio_impersonation_banner' ? (new Renderer())->render($path, $data) : '';
    }
    class Renderer {
        public function extend($name) {}
        public function section($name) {}
        public function endSection() {}
        public function renderSection($name) {}
        public function render(string $path, array $vars): string {
            extract($vars);
            ob_start();
            require APPPATH . "Views/$path.php";
            return ob_get_clean();
        }
    }
    function markup(string $html): DOMXPath {
        $doc = new DOMDocument();
        $doc->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($doc);
    }
    function checkMenu(DOMXPath $page, string $id, string $locale): void {
        $panel = "//*[@id='$id' and @popover]";
        $target = "button[@popovertarget='$id' and @type='button']";
        $opener = "//{$target}[not(ancestor::*[@id='$id'])]"
            . "[not(@popovertargetaction) or @popovertargetaction='toggle' or @popovertargetaction='show']";
        check($page->query($panel)->length === 1 && $page->query($opener)->length === 1,
            "Missing or duplicate $id panel or opener in $locale");
        $close = "$panel//{$target}[@popovertargetaction='hide']";
        check($page->query($close)->length === 1
            && !$page->query("$close/ancestor-or-self::*[@hidden or @inert or @disabled or @aria-hidden='true' or @aria-disabled='true']")->length
            && $page->query("$close//svg[not(@hidden)]/path")->length > 0
            && $page->evaluate("string($close/@aria-label)") === lang('Studio.close'),
            "Expected a visible localized non-submit close button inside $id in $locale");
    }
    function checkSignOut(string $html, string $view, string $locale): void {
        $page = markup($html);
        $form = "//form[@method='post' and @action='/auth/logout'][.//input[@name='csrf']]";
        $button = "$form//button[@type='submit'][contains(concat(' ', normalize-space(@class), ' '), ' access-button ')]"
            . "[contains(concat(' ', normalize-space(@class), ' '), ' secondary ')]";
        check($page->query($button)->length === 1 && trim($page->evaluate("string($button)")) === lang('Studio.signOut'),
            "Missing secondary POST sign-out with CSRF on $view in $locale");
    }
    $renderer = new Renderer();
    foreach (['en', 'ar'] as $locale) {
        $messages = require APPPATH . "Language/$locale/Studio.php";
        $ui = require APPPATH . "Language/$locale/UI.php";
        check(preg_match($locale === 'ar' ? '/\p{Arabic}/u' : '/\bclose\b/i', $messages['close']) === 1,
            "Missing localized close label in $locale");
        $fixture->data = ['user_id' => 7, 'global_mode' => true];
        $platform = markup($renderer->render('layouts/studio_control_plane', ['locale' => $locale, 'is_super_admin' => true]));
        checkMenu($platform, 'more-clinic-links', $locale);
        checkMenu($platform, 'platform-account-menu', $locale);
        check($platform->query("//form[@method='post' and @action='/controlplane/exit']//input[@name='csrf']")->length === 1,
            "Missing protected platform exit in $locale");
        $fixture->data = ['user_id' => 7, 'active_clinic_id' => 42, 'global_mode' => false];
        $name = $locale === 'ar' ? 'عيادة <A>' : 'Clinic <A>';
        $clinics = [
            ['clinic_id' => 23, 'clinic_name' => $name],
            ['clinic_id' => 42, 'clinic_name' => " $name "],
            ['clinic_id' => 68, 'clinic_name' => 'Other'],
        ];
        $vars = ['locale' => $locale, 'user_memberships' => $clinics, 'clinic' => ['name' => 'Brand']];
        $grants = ['finance.reports', 'activity_log.view'];
        $entitled = false;
        $chooser = $renderer->render('clinic/select', compact('clinics'));
        checkSignOut($chooser, 'clinic/select', $locale);
        checkSignOut($renderer->render('control_plane/entry', []), 'control_plane/entry', $locale);
        $shell = $renderer->render('layouts/studio', $vars);
        $page = markup($shell);
        foreach (['clinic-menu', 'account-menu', 'notification-menu'] as $id) checkMenu($page, $id, $locale);
        foreach (['clinic-menu' => '/clinic/switch', 'account-menu' => '/auth/logout'] as $id => $action) {
            $form = "//form[@id='$id' and @method='post' and @action='$action']";
            check($page->query("$form//input[@name='csrf']")->length === 1 && $page->query("$form//button[@type='submit' and not(@disabled)]")->length > 0,
                "Missing protected submit in $id in $locale");
        }
        $notifications = "//*[@id='notification-menu' and @data-url='/api/notifications']";
        check($page->query("$notifications//*[@aria-live='polite' and @data-empty and @data-error]")->length === 1
            && $page->query("$notifications//button[@hidden and contains(@class,'notification-retry')]")->length === 1,
            "Missing notification feedback or retry in $locale");
        foreach ([$chooser, $shell] as $html) {
            check(str_contains($html, '<bdi dir="ltr">#23</bdi>') && str_contains($html, '<bdi dir="ltr">#42</bdi>')
                && !str_contains($html, '#68') && str_contains($html, esc($name)), "Ambiguous clinic in $locale");
        }
        $account = strstr($shell, 'id="account-menu"');
        check($account && str_contains($account, "\u{2066}#42\u{2069} Brand") && str_contains($shell, 'disabled aria-current="true"'),
            'Current membership must use its ID even when branding differs');
        check(str_contains($shell, 'href="/activity-log"') && !str_contains($shell, 'href="/finance/reports"'), 'Plan denial');
        $entitled = true;
        check(str_contains($renderer->render('layouts/studio', $vars), 'href="/finance/reports"'), 'Missing finance link');
        $grants = ['activity_log.view'];
        $limited = markup($renderer->render('layouts/studio', $vars));
        $direct = "//nav[@id='studio-nav']/ul/li/a[@href='/activity-log' and @aria-current='page']";
        check($limited->query("//nav[@id='studio-nav']//a")->length === 1
            && $limited->query($direct)->length === 1 && trim($limited->evaluate("string($direct)")) === $ui['menuActivityLog']
            && !$limited->query("//*[@id='more-clinic-links' or @popovertarget='more-clinic-links' or @data-studio-platform-entry]")->length
            && !$limited->query("//a[@href='/dashboard' or starts-with(@href,'/users') or starts-with(@href,'/finance')]")->length,
            "Activity-only member needs a direct activity link without More or unrelated destinations in $locale");
        $grants = ['finance.reports', 'activity_log.view'];
        $fixture->data['is_impersonating'] = true;
        $fixture->data['impersonated_clinic_id'] = 42;
        $fixture->data['impersonation_visit'] = App\Libraries\ImpersonationVisit::create(7, 42);
        $vars['user'] = ['id'=>7, 'first_name'=>'Demo', 'last_name'=>'Operator'];
        $vars['clinic']['name'] = str_repeat($name, 20);
        $shell = $renderer->render('layouts/studio', $vars + ['is_super_admin' => true]);
        $visit = markup($shell);
        check($visit->evaluate('string(//*[@data-studio-impersonation]//strong/bdi)') === 'Demo Operator',
            "Missing persistent operator in $locale");
        checkMenu($visit, 'account-menu', $locale);
        checkMenu($visit, 'notification-menu', $locale);
        check(!$visit->query("//*[@popovertarget='clinic-menu' or @data-studio-platform-entry]")->length,
            "Unexpected switch or entry during impersonation in $locale");
        check(!str_contains($shell, 'id="clinic-menu"') && str_contains($shell, '<bdi dir="ltr">#42</bdi>')
            && str_contains($shell, esc($vars['clinic']['name'])) && str_contains($shell, $messages['returnControlPlane'])
            && str_contains($shell, App\Libraries\ImpersonationVisit::forForm()), "Missing visit identity or exit in $locale");
        $fixture->data['is_impersonating'] = false;
    }
    echo "Clinic return, plan visibility, EN/AR membership identity, navigation, menu controls and sign-out passed.\n";
}
