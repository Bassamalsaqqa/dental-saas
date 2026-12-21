<?php
declare(strict_types=1);

// CLI-only exercise of the controller, results and views. No CI bootstrap, account store or transport.
// Offline HTML: php tests/standalone/AccountAccess.php --render en|ar reset_password|account_result|activate [error]
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}
namespace CodeIgniter\HTTP {
    interface ResponseInterface {}
    class RedirectResponse implements ResponseInterface {
        public string $path = '', $body = '';
        public int $status = 200;
        public function noCache(): void {}
        public function setHeader(string $key, string $value): void {}
        public function setStatusCode(int $status): self { $this->status = $status; return $this; }
        public function setBody(string $body): self { $this->body = $body; return $this; }
        public function to(string $target): self { $this->path = $target; return $this; }
        public function with(string $key, mixed $value): self { \session()->set($key, $value); return $this; }
    }
}
namespace CodeIgniter\Events {
    class Events {
        public static $after;
        public static function on(string $event, callable $callback): void { self::$after = $callback; }
    }
}
namespace App\Models {
    class ClinicUserModel {
        public static array $clinics = [];
        public function getMemberships(int $user): array { return self::$clinics; }
    }
    class ClinicNotificationChannelModel {
        public static array $channel = [];
        public function withoutTenantScope(): self { return $this; }
        public function where(string $key, mixed $value): self {
            \check(['clinic_id'=>17,'channel_type'=>'email'][$key] === $value, 'only selected clinic’s email channel');
            return $this;
        }
        public function first(): array { return self::$channel; }
        public function decodeConfigRow(array $row): array { return ['smtp_user'=>'sender@example.invalid']; }
    }
    class ActivityLogModel {
        public static array $events = [];
        public function logActivity($actor,$type,$module,$id,$description,$details): void {
            self::$events[] = [\App\Libraries\ApiRuntimeContext::getClinicId(), $details['reason']];
        }
    }
    class SettingsModel {
        public function getGlobalSetting($key,$default) { return 'support@example.invalid'; }
    }
}
namespace Config {
    class Services {
        public static function email(): \MailDouble { return $GLOBALS['mail']; }
    }
}
namespace App\Controllers {
    class BaseController {
        public $request, $response, $ionAuth, $session;
        public array $retained = [];
        public bool $admin = false, $sameOrigin = true;
        protected function flashFormInput(array $keys): void { $this->retained = $keys; }
        protected function isSameOriginPost(): bool { return $this->sameOrigin; }
    }
}
namespace {
    use App\Models\{ActivityLogModel, ClinicUserModel, ClinicNotificationChannelModel};
    use App\Services\PlatformAccountResult;
    use CodeIgniter\HTTP\RedirectResponse;

    if (PHP_SAPI !== 'cli') exit;
    define('APPPATH', dirname(__DIR__, 2).'/app/');
    require APPPATH.'Libraries/ApiRuntimeContext.php';
    require APPPATH.'Libraries/StudioContext.php';
    require APPPATH.'Libraries/FormRetry.php';
    require APPPATH.'Libraries/PlatformFormResult.php';
    require APPPATH.'Services/PlatformAccountResult.php';
    require APPPATH.'Controllers/Auth.php';
    require APPPATH.'Helpers/clinic_label_helper.php';

    function check(bool $ok, string $label): void {
        if (!$ok) throw new RuntimeException($label);
        $GLOBALS['checks']++;
    }
    function session(?string $key = null): mixed {
        return $key === null ? $GLOBALS['session'] : $GLOBALS['session']->get($key);
    }
    function service(string $name): object {
        return match ($name) {
            'request', 'permission' => $GLOBALS['auth'],
            'session' => session(),
        };
    }
    function helper(array $names): void {}
    function config(string $name): object { return match ($name) { 'StudioThemes' => (object)['enabled'=>false] }; }
    function current_url(): string { return base_url('auth/login'); }
    function asset_version(string $asset): string { return 'test'; }
    function csrf_field(): string { return '<input type="hidden" name="csrf">'; }
    function formAttributes(array $attributes): string {
        $html = '';
        foreach ($attributes as $key=>$value) $html .= ' '.esc($key).($value === true ? '' : '="'.esc((string)$value).'"');
        return $html;
    }
    function form_open(string $path, array $attributes): string {
        check($path === 'auth/reset-password/fixture', 'synthetic reset action');
        return '<form method="post" action="'.base_url($path).'"'.formAttributes($attributes).'>'.csrf_field();
    }
    function form_input(array $attributes): string { return '<input'.formAttributes($attributes).'>'; }
    function form_close(): string { return '</form>'; }
    function redirect(): RedirectResponse { return new RedirectResponse(); }
    function base_url(string $path): string { return 'https://desk.invalid/'.$path; }
    function anchor(string $url, string $label): string { return '<a href="'.esc($url).'">'.$label.'</a>'; }
    function esc(string $string): string { return htmlspecialchars($string, ENT_QUOTES, 'UTF-8'); }
    function lang(string $key, array $args = [], ?string $locale = null): string {
        [$group,$item] = explode('.', $key, 2);
        $labels = $locale === null ? $GLOBALS['labels'][$group] : require APPPATH."Language/$locale/$group.php";
        $label = $labels[$item] ?? throw new RuntimeException('Missing '.$key);
        foreach ($args as $name=>$arg) $label = str_replace('{'.$name.'}', $arg, $label);
        return $label;
    }
    final class ViewDouble {
        private bool $access = false;
        private array $sections = [];
        private string $section;
        public function extend(string $layout): void { $this->access = $layout === 'layouts/studio_access'; }
        public function section(string $section): void {
            if (!$this->access) return;
            $this->section = $section;
            ob_start();
        }
        public function endSection(): void {
            if ($this->access) $this->sections[$this->section] = ob_get_clean();
        }
        public function renderSection(string $name): string { return $this->sections[$name] ?? ''; }
        public function render(string $path, array $data): string {
            extract($data, EXTR_SKIP);
            ob_start();
            require APPPATH.'Views/'.$path;
            if ($this->access) require APPPATH.'Views/layouts/studio_access.php';
            return ob_get_clean();
        }
    }
    function view(string $path, array $data = []): string {
        if ($path === 'auth/activate') $GLOBALS['activation'] = $data;
        $file = match ($path) {
            'auth/reset_password', 'auth/account_result', 'components/studio_password_controls',
            'auth/activate', 'auth/access_feedback', 'control_plane/entry', 'control_plane/users/show' => $path.'.php',
            'auth/email/activate.tpl.php', 'auth/email/forgot_password.tpl.php' => $path,
        };
        return (new ViewDouble())->render($file, $data);
    }

    final class SessionDouble {
        public array $values = [];
        public function get($key) { return $this->values[$key] ?? null; }
        public function set($key,$value): void { $this->values[$key] = $value; }
        public function remove($key): void { unset($this->values[$key]); }
        public function getFlashdata($key) { return $this->get($key); }
        private array $temp = [];
        public function getTempKeys(): array { return array_keys($this->temp); }
        public function setTempdata($key,$value,$ttl): void { $this->temp[$key] = $value; }
        public function getTempdata($key) { return $this->temp[$key] ?? null; }
        public function removeTempdata($key): void { unset($this->temp[$key]); }
    }
    final class MailDouble {
        public string $body = '', $state = 'sent';
        public int $calls = 0;
        public function initialize(array $options): void {}
        public function setFrom(string $email, string $name): void {}
        public function setTo(string $to): void { check($to === 'user@example.invalid', 'only account email'); }
        public function setSubject(string $subject): void {}
        public function setMessage(string $html): void { $this->body = $html; }
        public function send(): bool {
            $this->calls++;
            if ($this->state === 'throw') throw new RuntimeException('private mail failure');
            return $this->state === 'sent';
        }
    }
    final class AccessDouble extends App\Controllers\Auth {
        public bool $logged = false, $valid = true, $active = true;
        public int $resets = 0;
        public string $accept = 'text/html';
        public array $post = [], $rendered = [];
        public bool $emptyPost = false;
        public function __construct() {
            $this->session = session();
            $this->ionAuth = $this->validation = $this->request = $this;
            $this->response = new RedirectResponse();
            $this->configIonAuth = (object)['identity'=>'email','minPasswordLength'=>8,'siteTitle'=>'Fixture',
                'emailTemplates'=>'auth/email/', 'emailForgotPassword'=>'forgot_password.tpl.php', 'adminEmail'=>''];
        }
        public function isSuperAdmin(int $id): bool { return $this->admin; }
        public function isAJAX(): bool { return false; }
        public function getHeaderLine(string $name): string { return $this->accept; }
        protected function renderPage(string $view, $data=null, bool $returnHtml=true): string { $this->rendered = $data; return $view; }
        public function is(string $method): bool { return $method === ($this->post || $this->emptyPost ? 'post' : 'get'); }
        public function getLocale(): string { return $GLOBALS['locale']; }
        public function getPost(?string $key = null) { return $key === null ? $this->post : ($this->post[$key] ?? null); }
        public function loggedIn(): bool { return $this->logged; }
        public function setRule(...$args): void {}
        public function withRequest($request): self { return $this; }
        public function run($input = null): bool { return $this->valid; }
        public function getErrors(): array { return $this->valid ? [] : ['new_confirm'=>lang('CredentialForm.passwordMismatch')]; }
        public function where($key,$value): self { return $this; }
        public function users(): self { return $this; }
        public function row(): object { return (object)['id'=>7,'email'=>'user@example.invalid']; }
        public function forgottenPassword($identity): array { return ['identity'=>'A&B','forgottenPasswordCode'=>'abc.456']; }
        public function forgottenPasswordCheck($code) { return in_array($code, ['abc.456','fixture'], true) ? $this->row() : false; }
        public function resetPassword($identity, $input): bool { $this->resets++; return true; }
    }
    final class AccountDouble {
        public array $activations = [], $disabled = [];
        public bool $success = true;
        public function loggedIn(): bool { return session()->get('user_id') !== null; }
        public function getUserId(): int { return session()->get('user_id'); }
        public function deactivate(int $id): bool { $this->disabled[] = $id; return $this->success; }
        public function activate(int $id, string $code): bool {
            $this->activations[] = [$id, $code];
            return $this->success;
        }
    }

    function checkStaleReview(RedirectResponse $response): array {
        $path = 'controlplane/users/7';
        $prefix = base_url($path.'?result=');
        check(str_starts_with($response->path, $prefix), 'review the route account');
        $token = substr($response->path, strlen($prefix));
        $result = PlatformAccountResult::take($path, $token);
        check($result['success'] === null && $result['error'] === lang('PlatformAccount.review'), 'localized no-change review');
        check(PlatformAccountResult::take($path, $token)['error'] === lang('PlatformAccount.resultUnavailable'), 'single-use result');
        $other = $GLOBALS['locale'] === 'ar' ? 'en' : 'ar';
        $original = $GLOBALS['labels']['PlatformAccount'];
        $GLOBALS['labels']['PlatformAccount'] = require APPPATH."Language/$other/PlatformAccount.php";
        check(PlatformAccountResult::take($path, $result['token'])['error'] === lang('PlatformAccount.review'), 'result switches language');
        $GLOBALS['labels']['PlatformAccount'] = $original;
        return $result;
    }

    function accessPage(string $page, bool $error, array $context = ['active_clinic_id'=>17]): string {
        session()->values = [];
        $controller = new AccessDouble();
        if ($page === 'activate') {
            return view('auth/activate', [
                'title'=>lang('Studio.activateAccount'), 'localLanguageSwitch'=>true, 'confirmation'=>'fixture',
                'activationError'=>$error ? lang('CredentialForm.activationUnconfirmed') : null,
            ]);
        }
        if ($page === 'reset_password') {
            $controller->valid = !$error;
            if ($error) $controller->post = ['user_id'=>'7'];
            $path = $controller->reset_password('fixture');
        } else {
            // Already signed in. Only the controller selects the workspace and sign-out policy.
            $controller->logged = true;
            session()->values = $context + ['user_id'=>52, 'account_outcome'=>true,
                ($error ? 'message' : 'success')=>lang($error ? 'CredentialForm.recoveryExpired' : 'Studio.noticePasswordSaved')];
            $path = $controller->login();
        }
        check($path === 'auth/'.$page, 'expected access view');
        return view($path, $controller->rendered);
    }

    function accessDocument(string $html): DOMXPath {
        $doc = new DOMDocument();
        $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
        return new DOMXPath($doc);
    }

    function checkAccessPage(string $locale, string $page, bool $error): void {
        $html = accessPage($page, $error);
        $doc = accessDocument($html);
        $has = static fn($query) => $doc->evaluate("boolean($query)");
        $label = static fn($query) => trim($doc->evaluate("string($query)"));
        $case = "$locale $page ".($error ? 'error' : 'normal');
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';
        $other = $locale === 'ar' ? 'en' : 'ar';
        check($has("/html[@lang='$locale' and @dir='$dir']/body[@class='access-page']//main[@id='access-main']//h2")
            && $label('//a[@href="#access-main"]') === lang('Studio.skip'), "$case shell");
        check($label("//a[@lang='$other']") === lang('Studio.otherLanguage')
            && $label('//*[@id="studio-password-labels"]/@data-show') === lang('Studio.passwordVisible')
            && $has('//script[@defer and contains(@src, "/assets/js/studio-access.js")]'), "$case shell controls");
        check($doc->query('//*[@autofocus]')->length === (int)$error
            && $has('//*[@role="alert" and @tabindex="-1" and @autofocus]') === $error, "$case error focus");
        if ($page === 'account_result') {
            check($label('//h2') === lang('CredentialForm.linkResult')
                && $label($error ? '//*[@role="alert"]' : '//*[@role="status"]') === lang($error ? 'CredentialForm.recoveryExpired' : 'Studio.noticePasswordSaved'),
                "$case result");
            check($label('//a[@class="access-language"]/@href') === base_url("auth/language/$other?return_to=".urlencode(base_url('auth/login')))
                && $label('//main//a[@href="'.base_url('dashboard').'"]') === lang('Studio.statusWorkspace')
                && $label('//main//form[@method="post" and @action="'.base_url('auth/logout').'" and input[@name="csrf"]]/button') === lang('Studio.signOut')
                && $label('//div[@class="access-actions"]/p') === lang('CredentialForm.sameSession'), "$case workspace and sign out");
            return;
        }
        check($has("//a[@lang='$other' and @href='?lang=$other']") && !str_contains($html, 'return_to=')
            && $has('//meta[@name="referrer" and @content="strict-origin"]'), "$case local language switch");
        if ($page === 'activate') {
            check($label('//h2[@id="activate-title"]') === lang('Studio.activateAccount')
                && $label('//main//a[@href="'.base_url('auth/login').'"]') === lang('Studio.backToLogin'), "$case return to login");
            check($error ? !$has('//form') && $label('//*[@role="alert"]') === lang('CredentialForm.activationUnconfirmed')
                : $label('//main//header/p') === lang('Studio.activateConfirm')
                    && $label('//form[@method="post" and not(@action) and input[@name="csrf"]]/button[@name="confirm" and @value="fixture"]') === lang('Studio.activateAccount'),
                "$case confirmation");
            return;
        }
        check($label('//h2[@id="reset-title"]') === lang('Auth.reset_password_heading')
            && $label('//main//header/p') === lang('Studio.newPasswordHelp')
            && $label('//form[@method="post" and @aria-labelledby="reset-title" and input[@name="csrf"]]/button') === lang('Auth.reset_password_submit_btn'),
            "$case instructions");
        foreach (['new'=>'new_password', 'new_confirm'=>'new_password_confirm'] as $field=>$key) {
            $min = $label("//input[@id='$field']/@minlength");
            check($has("//form//input[@id='$field' and @name='$field' and @type='password' and @required and @dir='ltr' and @autocomplete='new-password' and not(@value)]")
                && $min !== '' && $label("//label[@for='$field']") === sprintf(lang("Auth.reset_password_{$key}_label"), $min), "$case $field");
        }
        check($has('//input[@id="new_confirm" and @aria-invalid="true" and @aria-describedby="access-error-new_confirm"]') === $error
            && (!$error || $label('//*[@role="alert"]/a[@id="access-error-new_confirm" and @href="#new_confirm"]') === lang('CredentialForm.passwordMismatch')),
            "$case correction link");
    }

    $checks = 0;
    $pages = ['reset_password','account_result','activate'];
    $render = ($argv[1] ?? '') === '--render';
    if ($render && (!in_array($argv[2] ?? '', ['ar','en'], true) || !in_array($argv[3] ?? '', $pages, true)
        || ($argv[4] ?? 'error') !== 'error' || $argc > 5)) exit(2);
    foreach ($render ? [$argv[2]] : ['ar','en'] as $locale) {
        foreach (['Auth','Studio','CredentialForm','IonAuth','PlatformAccount','UI','UserRole','ActivityLog'] as $group) $labels[$group] = require APPPATH."Language/$locale/$group.php";
        $session = new SessionDouble();
        $mail = new MailDouble();
        $auth = new AccessDouble();
        if ($render) {
            echo accessPage($argv[3], isset($argv[4]));
            exit;
        }
        foreach ($pages as $page) {
            foreach ([false,true] as $error) checkAccessPage($locale, $page, $error);
        }
        foreach (['clinic/select'=>[], 'controlplane/dashboard'=>['global_mode'=>true], 'dashboard'=>['active_clinic_id'=>17,'is_impersonating'=>true]] as $path=>$context) {
            $doc = accessDocument(accessPage('account_result', false, $context));
            check($doc->evaluate('string(//main//a/@href)') === base_url($path)
                && $doc->evaluate('boolean(//main//form)') === empty($context['is_impersonating']), "$locale $path session actions");
        }
        $session->values = [];
        $auth->post = ['identity'=>'user@example.invalid'];
        $ready = ['enabled_by_superadmin'=>1,'configured_by_clinic'=>1,'validated'=>1];
        foreach ([0=>'recoveryNoClinic',2=>'recoveryMultiple',1=>'recoveryUnavailable'] as $count=>$label) {
            ClinicUserModel::$clinics = array_slice([['clinic_id'=>17],['clinic_id'=>41]], 0, $count);
            ClinicNotificationChannelModel::$channel = ['validated'=>0] + $ready;
            ActivityLogModel::$events = [];
            check($auth->forgot_password()->path === '/auth/forgot-password', 'correction route');
            check($auth->retained === ['identity'], 'only identity retained');
            check(session()->get('message') === lang('CredentialForm.'.$label,['support'=>'support@example.invalid']), 'translated recovery');
            check(count(ActivityLogModel::$events) === $count && App\Libraries\ApiRuntimeContext::getClinicId() === null, 'blocked channel audit scope');
        }
        check(!$mail->calls, 'no delivery in blocked states');
        ClinicNotificationChannelModel::$channel = $ready;
        foreach (['throw','refused','sent'] as $state) {
            $mail->state = $state;
            $session->values = [];
            $result = $auth->forgot_password();
            if ($state === 'sent') {
                check($result->path === '/auth/login' && session()->get('success') === lang('CredentialForm.recoverySent'), 'safe success');
                check(str_contains($mail->body,'/auth/reset-password/abc.456?lang='.$locale.'"'), 'same-language link');
                check(str_contains($mail->body,'<bdi>A&amp;B</bdi>'), 'escaped account in mail');
            } else {
                check(session()->get('message') === lang('CredentialForm.recoveryFailed'), 'delivery failure');
            }
            check(!str_contains(serialize(session()->values),'abc.456'), 'no recovery proof in session');
        }
        check($mail->calls === 3, 'one delivery attempt per request');
        foreach ([false,true] as $logged) {
            $session->values = ['user_id'=>$logged ? 52 : null, 'active_clinic_id'=>$logged ? 17 : null];
            $auth = new AccessDouble();
            $auth->logged = $logged;
            check($auth->reset_password('old')->path === '/auth/forgot-password' && session()->get('message') === lang('CredentialForm.recoveryExpired'), 'expired proof');
            if ($logged) check($auth->forgot_password() === 'auth/account_result', 'existing session sees expired notice');
            $session->remove('message');
            $auth->post = ['user_id'=>'7','new'=>'never-retain-this'];
            $auth->valid = false;
            check($auth->reset_password('abc.456') === 'auth/reset_password' && $auth->rendered['localLanguageSwitch'], 'reset local language switch');
            check(!str_contains(serialize($auth->rendered),'never-retain-this') && !$auth->resets, 'no password repopulated');
            session()->set('_ci_previous_url',base_url('auth/reset-password/abc.456?lang='.$locale));
            (CodeIgniter\Events\Events::$after)();
            check(!session()->get('_ci_previous_url'), 'proof path excluded from navigation');
            $auth->valid = true;
            check($auth->reset_password('abc.456')->path === '/auth/login' && $auth->resets === 1, 'one reset with valid proof');
            check(session()->get('success') === lang('Studio.noticePasswordSaved'), 'reset confirmation');
            if ($logged) check($auth->login() === 'auth/account_result' && $auth->rendered['workspace'] === 'dashboard' && session()->get('user_id') === 52, 'session unchanged');
        }
        $email = view('auth/email/activate.tpl.php', ['identity'=>'ليلى <A&B>', 'id'=>7, 'activation'=>'a3.43']);
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';
        check(str_contains($email, 'lang="'.$locale.'" dir="'.$dir.'"') && str_contains($email, '<bdi>ليلى &lt;A&amp;B&gt;</bdi>'), 'activation email language and escaping');
        check(str_contains($email, 'href="'.base_url('auth/activate/7/a3.43?lang='.$locale).'"') && substr_count($email, 'a3.43') === 1,
            'only activation link carries proof');
        check($mail->calls === 3, 'rendering activation mail does not dispatch');
        $session->values = ['error'=>'Your account has been deactivated.'];
        check(str_contains(view('auth/access_feedback'), lang('Studio.commandAccountDisabled')), 'localized disabled login flash');
        $session->values = ['error'=>lang('Auth.platform_admin_required')];
        check(str_contains(view('auth/access_feedback'), lang('Auth.platform_admin_required')), 'preserve translated access denial');
        $session->values = ['error'=>'private failure <b>details</b>'];
        $notice = view('auth/access_feedback');
        check(str_contains($notice, lang('CredentialForm.accessFailed')) && !str_contains($notice, 'private'), 'no raw failure diagnostics');
        $session->values = [];
        $auth = new AccessDouble();
        $auth->ionAuth = $account = new AccountDouble();
        $admin = ['user_id'=>52,'global_mode'=>true];
        foreach (['activate','deactivate'] as $action) {
            foreach ([[], ['id'=>'7','confirm'=>'yes']] as $post) {
                $auth->post = $post;
                $auth->admin = false;
                $session->values = [];
                check($auth->$action(7)->path === '/auth/login', 'anonymous administrator request denied');
                $session->values = $admin;
                check($auth->$action(7)->path === '/controlplane' && session('error') === lang('Auth.platform_admin_required'), 'non-admin denied');
                $auth->admin = true;
                foreach ([null, false, 1, 'true'] as $mode) {
                    $session->values = ['user_id'=>52, 'active_clinic_id'=>17, 'global_mode'=>$mode];
                    check($auth->$action(7)->path === '/controlplane' && session('error') === lang('Auth.platform_admin_required'), 'strict global mode required');
                }
                $entry = view('control_plane/entry');
                check(substr_count($entry, lang('Auth.platform_admin_required')) === 1 && substr_count($entry, 'role="alert"') === 1
                    && str_contains($entry, 'controlplane/enter" method="post"'), 'clinic-mode administrator sees one denial and explicit entry');
                $clinicMessage = lang('Auth.platform_admin_required', [], $locale === 'en' ? 'ar' : 'en');
                $session->set('error', $clinicMessage);
                $entry = view('control_plane/entry');
                check(substr_count($entry, lang('Auth.platform_admin_required')) === 1 && !str_contains($entry, $clinicMessage),
                    'entry translates the clinic denial into the platform language');
                $session->values = ['error'=>'private failure <b>details</b>', 'message'=>'private message', 'success'=>'private success'];
                $entry = view('control_plane/entry');
                check(!str_contains($entry, 'private') && !str_contains($entry, 'role="alert"'), 'unrelated flash ignored');
            }
            $session->values = $admin;
            $auth->post = [];
            check($auth->$action(7)->path === base_url('controlplane/users/7#account-access') && $session->values === $admin,
                'direct account access without a confirmation token');
            // An already open pre-upgrade form can still have a matching confirmation in the session.
            $session->set('activation_'.hash('sha256', '7:'), 'old-confirmation');
            foreach ([[], ['id'=>'7'], ['confirm'=>'old-confirmation'], ['id'=>'8','confirm'=>'yes'],
                      ['id'=>'7','confirm'=>'unknown'], ['id'=>'7','confirm'=>'no'], ['id'=>'7','confirm'=>'yes']] as $fields) {
                $auth->post = $fields;
                $auth->emptyPost = !$fields;
                $review = checkStaleReview($auth->$action(7));
            }
            check(!$account->disabled && !$account->activations, 'legacy administrator requests never change account access');
        }
        $profile = ['id'=>7, 'first_name'=>'ليلى', 'last_name'=>'A&B <Test>', 'email'=>'user+1@example.invalid'];
        foreach ([0, 1] as $active) {
            $detail = view('control_plane/users/show', [
                'userProfile'=>$profile + ['active'=>$active], 'accountReviews'=>['toggle'=>'review-token'], 'platformOutcome'=>$review,
            ]);
            check(str_contains($detail, 'ليلى A&amp;B &lt;Test&gt;') && str_contains($detail, 'user+1@example.invalid')
                && str_contains($detail, '#7'), 'reviewed account distinct from operator');
            check(substr_count($detail, 'id="account-access"') === 1 && str_contains($detail, lang('Studio.platformAccountAccess'))
                && substr_count($detail, lang('PlatformAccount.review')) === 1, 'account access destination and stale notice');
            check(str_contains($detail, 'controlplane/users/7/toggle-status" method="post"')
                && str_contains($detail, 'name="account_review" value="review-token"')
                && str_contains($detail, 'name="expected_active" type="hidden" value="'.$active.'"')
                && str_contains($detail, lang($active ? 'Studio.platformDisableAccount' : 'Studio.platformEnableAccount')),
                'explicit reviewed action matches current status');
        }
        $session->set('user_id', 7);
        check(!str_contains(view('control_plane/users/show', ['userProfile'=>$profile + ['active'=>1],
            'accountReviews'=>['toggle'=>'review-token']]), '/toggle-status'), 'no self toggle');

        $session->values = [];
        $auth = new AccessDouble();
        $auth->ionAuth = $account = new AccountDouble();
        $badLink = $auth->activate(81234, 'private-proof');
        check($badLink->status === 404 && str_contains($badLink->body, lang('CredentialForm.activationFailed'))
            && !str_contains($badLink->body,'<form') && $activation['localLanguageSwitch'], 'malformed activation recovery');
        check(!preg_match('/81234|private-proof|controlplane|return_to/', $badLink->body), 'no identity or credential in rejection');
        session()->set('_ci_previous_url', base_url('auth/activate/81234/private-proof'));
        (CodeIgniter\Events\Events::$after)();
        check(!session()->get('_ci_previous_url') && !$account->activations, 'malformed proof excluded from history');
        $auth = new AccessDouble();
        $auth->accept = 'application/json';
        check($auth->activate(81234, 'private-proof')->body === '', 'no HTML on JSON rejection');
        $auth->post = ['confirm'=>'expired'];
        $rejected = $auth->activate(81234, 'a3.43');
        check($rejected->status === 403 && $rejected->body === '', 'JSON confirmation denial stays empty');
        $session->values = $admin;
        $auth = new AccessDouble();
        $auth->ionAuth = $account = new AccountDouble();
        $auth->admin = true;
        foreach (['0', 'private-proof'] as $invalid) {
            foreach ([[], ['confirm'=>'old-confirmation']] as $post) {
                $auth->post = $post;
                $auth->response = new RedirectResponse();
                $invalidLink = $auth->activate(81234, $invalid);
                check($invalidLink->status === 404 && $invalidLink->path === '' && !$account->activations
                    && !preg_match('/81234|private-proof|controlplane|<form/', $invalidLink->body), 'invalid public proof never becomes an administrator request');
            }
        }
        $auth->post = [];
        $auth->response = new RedirectResponse();
        $page = $auth->activate(81234, 'a3.43')->body;
        check(!preg_match('/81234|a3\.43|controlplane/', $page), 'signed-in proof holder still sees no target ID');
        $auth->post = ['confirm'=>$activation['confirmation']];
        check($auth->activate(81234, 'a3.43')->path === '/auth/login' && $auth->login() === 'auth/account_result'
            && $auth->rendered['workspace'] === 'controlplane/dashboard' && session()->get('user_id') === 52, 'link result keeps the original operator');
        check($account->activations === [[81234,'a3.43']], 'signed-in confirmation uses the public proof');
        foreach ([false,true] as $allowed) {
            $session->values = [];
            $auth = new AccessDouble();
            $auth->ionAuth = $account = new AccountDouble();
            $account->success = $allowed;
            $page = $auth->activate(7, 'a3.43')->body;
            check($activation['localLanguageSwitch'] && !isset($activation['accountId']) && !$account->activations, 'private confirmation context');
            check(str_contains($page, 'name="csrf"') && str_contains($page, 'name="confirm"') && !str_contains($page, 'action='), 'same-page confirmation');
            check(!preg_match('/a3\.43|#7|controlplane|auth\/activate/', $page) && str_contains($page,'auth/login'), 'activation return and ID visibility');
            $confirmation = $activation['confirmation'];
            $auth->post = ['confirm'=>'wrong'];
            $wrong = $auth->activate(7, 'a3.43');
            check($wrong->status === 403 && $wrong->path === '' && !$account->activations, 'mismatched confirmation rejected');
            $auth->response = new RedirectResponse();
            $auth->post = ['confirm'=>$confirmation];
            $auth->sameOrigin = false;
            $rejected = $auth->activate(7, 'a3.43');
            check($rejected->status === 403 && !$account->activations && !str_contains($rejected->body, '<form'), 'same-origin check');
            check(str_contains($rejected->body, lang('CredentialForm.activationUnconfirmed'))
                && str_contains($rejected->body, 'role="alert"') && $activation['localLanguageSwitch'], 'rejected confirmation recovery');
            check(!preg_match('/a3\.43|#7|controlplane/', $rejected->body), 'safe rejection destination');
            $auth->sameOrigin = true;
            $response = $auth->activate(7, 'a3.43');
            check($response->path === '/auth/login' && !str_contains(serialize($session->values), 'a3.43'), 'private link outcome');
            check(session()->get($allowed ? 'success' : 'message') === lang($allowed ? 'CredentialForm.activationSucceeded' : 'CredentialForm.activationFailed'), 'localized activation result');
            $auth->response = new RedirectResponse();
            check($auth->activate(7, 'a3.43')->status === 403 && $account->activations === [[7,'a3.43']], 'confirmation single-use');
        }
    }
    echo "Account access passed ($checks checks)\n";
}
