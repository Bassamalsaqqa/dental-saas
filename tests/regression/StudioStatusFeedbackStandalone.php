<?php
declare(strict_types=1);

// Direct view checks use only synthetic state. The CI renderer mode below still
// requires the existing explicit, owned bootstrap.
if (PHP_SAPI === 'cli' && $argc === 2 && $argv[1] === '--render') {
    $root = dirname(__DIR__, 2);
    require $root.'/app/Libraries/ImpersonationVisit.php';
    foreach (['en', 'ar'] as $locale) {
        $copy[$locale] = require $root.'/app/Language/'.$locale.'/Studio.php';
    }
    $request = new class {
        public mixed $query = null;
        public string $locale = 'en';
        public function getGet(string $key): mixed { return $key === 'lang' ? $this->query : null; }
        public function getLocale(): string { return $this->locale; }
    };
    $session = new class {
        public ?array $values = [];
        public function get(string $key): mixed
        {
            if ($this->values === null) {
                throw new RuntimeException('private-session-error');
            }
            return $this->values[$key] ?? null;
        }
    };
    function service(string $key): object
    {
        global $request, $session;
        return match ($key) { 'request' => $request, 'session' => $session };
    }
    function session(?string $key = null): mixed
    {
        return $key === null ? service('session') : service('session')->get($key);
    }
    function csrf_field(): string
    {
        if (session('csrf_failure')) {
            throw new RuntimeException('private-csrf-error');
        }
        return '<input type="hidden" name="csrf" value="synthetic">';
    }
    function esc(mixed $text, string $context = 'html'): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    function base_url(string $path): string { return '/'.$path; }
    function lang(string $key, array $args, string $locale): string
    {
        global $copy;
        return $copy[$locale][substr($key, strlen('Studio.'))] ?? throw new RuntimeException($key);
    }
    $checks = 0;
    $assert = static function (bool $ok, string $description) use (&$checks): void {
        if (!$ok) {
            throw new RuntimeException($description);
        }
        ++$checks;
    };
    $render = static function (?array $state, mixed $code, mixed $query = null, string $view = 'production')
        use ($session, $request, $root, $assert): string {
        $session->values = $state;
        $request->query = $query;
        $message = $title = $file = '<script>private-exception</script>';
        ob_start();
        require $root.'/app/Views/errors/html/'.$view.'.php';
        $html = ob_get_clean();
        $assert(!str_contains($html, 'private-'), 'Private information in status page');
        $assert($state === $session->values, 'Status render changed session');
        return $html;
    };
    foreach (['en' => 'ltr', 'ar' => 'rtl'] as $locale => $direction) {
        $other = $locale === 'en' ? 'ar' : 'en';
        $request->locale = $other;
        $guest = ['ui_locale' => $locale];
        $tenant = $guest + ['user_id' => 7, 'identity' => 'private-user', 'global_mode' => false];
        $platform = ['cp_ui_locale' => $locale, 'ui_locale' => $other, 'global_mode' => true] + $tenant;
        $visit = App\Libraries\ImpersonationVisit::create(7, 3);
        $support = ['global_mode' => false, 'is_impersonating' => true, 'impersonated_clinic_id' => 3,
            'active_clinic_id' => 3, 'impersonation_visit' => $visit] + $platform;

        foreach ([400, 401, 403, 404, 409, 429, 500, 503] as $status) {
            $html = $render($guest, $status);
            $assert(str_contains($html, ' '.$status.'</div>'), "Wrong status $status");
            $assert(str_contains($html, "lang=\"$locale\" dir=\"$direction\""), "Guest locale $locale");
            $key = in_array($status, [400, 404, 500], true) ? $status : 'Other';
            $assert(str_contains($html, '<h1 id="status-title">'.esc($copy[$locale]['status'.$key.'Title']).'</h1>'), "Title $status");
            $assert(str_contains($html, 'href="/auth/login?lang='.$locale.'"') && !str_contains($html, '<form'), 'Guest sign-in');
            $assert(str_contains($html, 'href="?lang='.$other.'"') && str_contains($html, esc($copy[$locale]['statusSignIn'])), 'Language switch and sign-in label');
            $assert(str_contains($html, 'status-guidance') === ($status >= 500), 'Check before resubmitting');
        }
        foreach ([400, 404] as $status) {
            $html = $render($tenant, 500, $locale, 'error_'.$status);
            $assert(str_contains($html, ' '.$status.'</div>') && str_contains($html, '/clinic/select?lang='.$locale), 'Tenant recovery');
            $assert(str_contains($html, '/auth/logout?lang='.$locale.'" method="post"') && str_contains($html, 'name="csrf"'), 'Tenant logout');
        }
        $html = $render($platform, 403, ['private-query']);
        $assert(str_contains($html, '/controlplane/dashboard') && str_contains($html, 'lang="'.$locale.'" dir="'.$direction.'"')
            && str_contains($html, '/auth/logout') && !str_contains($html, '/clinic/select'), 'Platform recovery');
        foreach ([3, null] as $active) {
            $html = $render(['active_clinic_id' => $active] + $support, 404);
            $assert(str_contains($html, 'action="/controlplane/impersonation/exit" method="post"')
                && str_contains($html, 'name="impersonation_visit" value="'.$visit['id'].'"')
                && str_contains($html, 'name="csrf"') && str_contains($html, esc($copy[$locale]['returnControlPlane'])), 'Bound support exit');
            $assert(str_contains($html, '<bdi dir="ltr">#7</bdi>') && str_contains($html, '<bdi dir="ltr">#3</bdi>'), 'Bound operator and clinic');
            $assert(!preg_match('~/auth/|/clinic/select|/controlplane/dashboard~', $html), 'Wrong support recovery');
        }
        $html = $render($support, 403, $other);
        $assert(str_contains($html, 'action="/controlplane/impersonation/exit?lang='.$other.'" method="post"')
            && str_contains($html, esc($copy[$other]['returnControlPlane'])), 'Language switch preserves support exit');
        foreach ([['active_clinic_id' => 4], ['impersonation_visit' => null], ['is_impersonating' => false],
            ['impersonation_visit' => ['operator' => 9] + $visit], ['impersonation_visit' => ['clinic' => 8] + $visit],
            ['is_impersonating' => false, 'impersonated_clinic_id' => null],
            ['global_mode' => true], ['csrf_failure' => true]] as $broken) {
            $html = $render($broken + $support, 403);
            $assert(!preg_match('~<form|/auth/|/clinic/select|'.$visit['id'].'~', $html), 'Invalid visit or CSRF failure');
        }
        $html = $render($guest, '403', $other);
        $assert(str_contains($html, '/auth/login?lang='.$other) && str_contains($html, ' 403</div>'), 'Explicit language wins');
        $html = $render($guest, 'private-code', 'invalid');
        $assert(str_contains($html, ' 500</div>') && str_contains($html, 'lang="'.$locale.'" dir="'.$direction.'"'), 'Invalid input fallback');
        $html = $render(null, 503, $locale);
        $assert(str_contains($html, 'lang="'.$locale.'" dir="'.$direction.'"') && str_contains($html, ' 503</div>')
            && str_contains($html, '<nav class="status-actions"') && !preg_match('~<form|/clinic/select|/controlplane/~', $html), 'Session outage');
        $html = $render(null, 403);
        $assert(str_contains($html, 'lang="'.$other.'" dir=') && str_contains($html, 'href="/dashboard"'), 'Request locale during outage');
        $html = $render(['csrf_failure' => true] + $tenant, 500);
        $assert(str_contains($html, '/dashboard') && !preg_match('~<form|/auth/~', $html), 'Tenant CSRF failure');
    }
    echo json_encode(['passed' => $checks, 'scope' => 'Direct synthetic PHP status renders'], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

if(PHP_SAPI!=='cli'||$argc!==2||!is_file($argv[1]))throw new RuntimeException('Explicit synthetic bootstrap required');require $argv[1];
if(!defined('STUDIO_THEME_SYNTHETIC_OWNED')||STUDIO_THEME_SYNTHETIC_OWNED!==true)throw new RuntimeException('Owned target required');
$checks=[];$assert=static function(bool$ok,string$name)use(&$checks){if(!$ok)throw new RuntimeException($name);$checks[]=$name;};
$request=new CodeIgniter\HTTP\IncomingRequest(config('App'),new CodeIgniter\HTTP\SiteURI(config('App')),null,new CodeIgniter\HTTP\UserAgent());Config\Services::injectMock('request',$request);
$payload='<script>synthetic-invalid-message</script>';foreach(['Messages/list'=>['messages'=>[$payload]],'list'=>['errors'=>[$payload]]]as$view=>$data){$html=view($view,$data);$assert(!str_contains($html,$payload)&&str_contains($html,'&lt;script&gt;'),'Feedback escaping:'.$view);$assert(str_contains($html,'role="status"')||str_contains($html,'role="alert"'),'Live feedback semantics:'.$view);$assert(trim(view($view,[$view==='list'?'errors':'messages'=>[]]))==='','Empty feedback:'.$view);}
foreach(['en','ar']as$locale){$request->setLocale($locale);$request->setGlobal('get',['lang'=>$locale]);foreach(['error_400','error_404','production']as$view){$html=view('errors/html/'.$view,['message'=>$payload]);$assert(str_contains($html,'dir="'.($locale==='ar'?'rtl':'ltr').'"'),'Status direction '.$view.' '.$locale);$assert(!str_contains($html,$payload),'Status diagnostic escaped '.$view.' '.$locale);$assert(str_contains($html,'<h1 id="status-title">')&&str_contains($html,'<nav class="status-actions"'),'Recoverable status navigation '.$view.' '.$locale);}}
echo json_encode(['passed'=>count($checks),'checks'=>$checks,'scope'=>'Actual CI4 renderer security/empty/locale/status presentation only; no HTTP error injection, email delivery or business persistence claim'],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),PHP_EOL;
