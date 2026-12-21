<?php
namespace App\Controllers;

use App\Libraries\ApiRuntimeContext;
use App\Models\ClinicUserModel;
use App\Models\ClinicNotificationChannelModel;
use App\Models\ActivityLogModel;
use App\Models\SettingsModel;
use App\Services\PlatformAccountResult;

/**
 * Class Auth
 *
 * @property Ion_auth|Ion_auth_model $ion_auth      The ION Auth spark
 * @package  CodeIgniter-Ion-Auth
 * @author   Ben Edmunds <ben.edmunds@gmail.com>
 * @author   Benoit VRIGNAUD <benoit.vrignaud@zaclys.net>
 * @license  https://opensource.org/licenses/MIT	MIT License
 */
class Auth extends BaseController
{

	/**
	 *
	 * @var array
	 */
	public $data = [];

	/**
	 * Configuration
	 *
	 * @var \App\Config\IonAuth
	 */
	protected $configIonAuth;

	/**
	 * Validation library
	 *
	 * @var \CodeIgniter\Validation\Validation
	 */
	protected $validation;

	/**
	 * Validation list template.
	 *
	 * @var string
	 * @see https://bcit-ci.github.io/CodeIgniter4/libraries/validation.html#configuration
	 */
	protected $validationListTemplate = 'list';

	/**
	 * Views folder
	 * Set it to 'auth' if your views files are in the standard application/Views/auth
	 *
	 * @var string
	 */
	protected $viewsFolder = 'auth';

	/**
	 * Constructor
	 *
	 * @return void
	 */
	public function __construct()
	{
		$this->ionAuth    = new \App\Libraries\IonAuth();
		$this->validation = \Config\Services::validation();
		helper(['form', 'url']);
		$this->configIonAuth = config('IonAuth');
		$this->session       = \Config\Services::session();

		if (! empty($this->configIonAuth->templates['errors']['list']))
		{
			$this->validationListTemplate = $this->configIonAuth->templates['errors']['list'];
		}
	}

	/**
	 * Require genuine platform Super Admin in global mode.
	 */
	protected function requirePlatformSuperAdmin(): ?\CodeIgniter\HTTP\RedirectResponse
	{
		if (!$this->ionAuth->loggedIn()) {
			return redirect()->to('/auth/login');
		}

		$session = service('session');
		$isGlobal = $session && $session->get('global_mode') === true;
		$userId = (int) $this->ionAuth->getUserId();
		$permService = service('permission');
		if (!$permService) {
			$permService = new \App\Services\PermissionService();
		}

		if (!$isGlobal || !$permService->isSuperAdmin($userId)) {
			return redirect()->to('/controlplane')->with('error', lang('Auth.platform_admin_required'));
		}

		return null;
	}

	/**
	 * Redirect if needed, otherwise display the user list
	 *
	 * @return string|\CodeIgniter\HTTP\RedirectResponse
	 */
	public function index()
	{
		$redirect = $this->requirePlatformSuperAdmin();
		if ($redirect) {
			return $redirect;
		}

		return redirect()->to('/controlplane/users');
	}

	/**
	 * Log the user in
	 *
	 * @return string|\CodeIgniter\HTTP\RedirectResponse
	 */
	public function login()
	{
		if ($this->ionAuth->loggedIn()) {
			return $this->signedInAccess();
		}

		$this->data['title'] = lang('Auth.login_heading');
		
		// Check if demo mode is enabled
		$appConfig = config('App');
		$this->data['demo'] = $appConfig->demo;

		$email = $this->configIonAuth->identity === 'email';
		$this->data['identity_label'] = lang($email ? 'Auth.forgot_password_email_identity_label' : 'Auth.forgot_password_identity_label');
		$this->validation->setRule('identity', $this->data['identity_label'], 'required|string', ['required' => 'CredentialForm.required', 'string' => 'CredentialForm.invalid']);
		$this->validation->setRule('password', str_replace(':', '', lang('Auth.login_password_label')), 'required|string', ['required' => 'CredentialForm.required', 'string' => 'CredentialForm.invalid']);

		if ($this->request->getPost() && $this->validation->run($this->request->getPost()))
		{
			// check to see if the user is logging in
			// check for "remember me"
			$remember = (bool)$this->request->getPost('remember');

			if ($this->ionAuth->login($this->request->getPost('identity'), $this->request->getPost('password'), $remember))
			{
				// S2-02: Tenant Context Contract
				$userId = $this->ionAuth->getUserId();
				$clinicService = new \App\Services\ClinicService();

				// 1. Clear global mode and tenant keys
				$clinicService->clearContext();

				// 2. Query memberships
				$memberships = $clinicService->getMemberships($userId);

				$count = count($memberships);

				if ($count === 1) {
					// Auto-select
					$clinicService->setContext($memberships[0]);
					session_write_close();
					return redirect()->to('/dashboard')->withCookies();
				} elseif ($count > 1) {
					// Selection Wall
					return redirect()->to('/clinic/select')->withCookies();
				} else {
					// No Clinic
					return redirect()->to('/clinic/no-clinic')->withCookies();
				}
			}
			else
			{
				// if the login was un-successful
				// redirect them back to the login page
				$this->session->setFlashdata('message', $this->ionAuth->errors($this->validationListTemplate));
				// use redirects instead of loading views for compatibility with MY_Controller libraries
				$this->flashFormInput(['identity']);
				return redirect()->to('/auth/login');
			}
		}
		else
		{
			$this->accessFeedback();
			$this->data['identity'] = $this->identityField();
			$this->data['password'] = [
				'name' => 'password',
				'id'   => 'password',
				'type' => 'password',
				'value' => $this->data['demo'] && !$this->data['message'] && !$this->data['accessErrors'] ? 'password' : '',
			];

			return $this->renderPage($this->viewsFolder . DIRECTORY_SEPARATOR . 'login', $this->data);
		}
	}

	public function switchLanguage(?string $requestedLocale = null)
	{
		$locale = strtolower(trim((string) ($requestedLocale ?? $this->request->getGet('ui_language') ?? $this->request->getPost('ui_language'))));
		if (!in_array($locale, ['en', 'ar'], true)) {
			return redirect()->to(service('navigation')->localReturnUrl(null, 'auth/login'))->with('message', lang('Auth.error_security'));
		}

		$this->session->set('ui_locale', $locale);

		$returnTo = $this->request->getGet('return_to') ?? $this->request->getPost('return_to');
		return redirect()->to(service('navigation')->languageReturnUrl($returnTo, 'auth/login'));
	}

	/**
	 * Log the user out
	 *
	 * @return \CodeIgniter\HTTP\ResponseInterface
	 */
	public function logout()
	{
		if (!$this->isSameOriginPost()) {
			return $this->response->setStatusCode(403);
		}
		return $this->finishLogout();
	}

	private function finishLogout(string $notice = 'IonAuth.logout_successful')
	{
		$locale = $this->request->getLocale();
		$this->ionAuth->logout();
		if (in_array($locale, ['ar', 'en'], true)) {
			$this->session->set('ui_locale', $locale);
		}
		$this->session->setFlashdata('success', lang($notice, [], $locale));
		return redirect()->to('/auth/login')->withCookies();
	}

	private function keepProofPrivate(string $route): void
	{
		// The framework records HTML navigation after the controller returns. Account proofs stay out of that history.
		$session = $this->session;
		$response = $this->response;
		$proofPath = parse_url(base_url($route.'/'), PHP_URL_PATH);
		\CodeIgniter\Events\Events::on('post_system', static function () use ($session, $response, $proofPath): void {
			$response->setHeader('Referrer-Policy', 'strict-origin');
			$response->setHeader('Cache-Control', 'no-store');
			$previousPath = parse_url((string) $session->get('_ci_previous_url'), PHP_URL_PATH);
			if (is_string($proofPath) && is_string($previousPath) && str_starts_with($previousPath, $proofPath)) {
				$session->remove('_ci_previous_url');
			}
		});
	}

	private function signedInAccess()
	{
		$workspace = $this->session->get('global_mode') === true
			? 'controlplane/dashboard' : ($this->session->get('active_clinic_id') ? 'dashboard' : 'clinic/select');
		if ($this->session->getFlashdata('account_outcome') !== true) {
			return redirect()->to('/'.$workspace);
		}
		// The recovery link may belong to someone other than the signed-in operator.
		return $this->renderPage('auth/account_result', [
			'title' => lang('CredentialForm.linkResult'),
			'workspace' => $workspace,
			'canSignOut' => !$this->session->get('is_impersonating') && !$this->session->get('impersonated_clinic_id'),
		]);
	}

	private function linkResult(bool $success, string $label, string $target = '/auth/login')
	{
		return redirect()->to($target)->with('account_outcome', true)->with($success ? 'success' : 'message', lang($label));
	}

	private function accessFeedback(): void
	{
		$this->data['accessErrors'] = $this->validation->getErrors();
		$this->data['message'] = $this->session->getFlashdata('message');
	}

	private function identityField(): array
	{
		$value = $this->request->getPost('identity') ?? set_value('identity', '', false);
		$email = $this->configIonAuth->identity === 'email';
		return [
			'name' => 'identity', 'id' => 'identity',
			'type' => $email ? 'email' : 'text', 'inputmode' => $email ? 'email' : 'text',
			'autocomplete' => 'username', 'autocapitalize' => 'off', 'spellcheck' => 'false',
			'value' => is_string($value) ? $value : '', 'dir' => $email ? 'ltr' : 'auto',
		];
	}

	private function passwordFormReady(bool $changing): bool
	{
		$messages = ['required' => 'CredentialForm.required', 'string' => 'CredentialForm.invalid',
			'min_length' => 'CredentialForm.minLength', 'matches' => 'CredentialForm.passwordMismatch'];
		if ($changing) {
			$this->validation->setRule('old', lang('TenantMisc.currentPassword'), 'required|string', $messages);
		}
		$min = $this->configIonAuth->minPasswordLength;
		$this->validation->setRule('new', lang('Auth.reset_password_validation_new_password_label'), 'required|string|min_length['.$min.']', $messages);
		$this->validation->setRule('new_confirm', lang('Auth.reset_password_validation_new_password_confirm_label'), 'required|string|matches[new]', $messages);
		return $this->request->getPost() && $this->validation->run($this->request->getPost());
	}

	private function passwordForm(string $view, int $userId): string
	{
		$this->accessFeedback();
		$this->data['minPasswordLength'] = $this->configIonAuth->minPasswordLength;
		$this->data['old_password'] = ['name' => 'old', 'id' => 'old', 'type' => 'password'];
		foreach (['new_password' => 'new', 'new_password_confirm' => 'new_confirm'] as $key => $name) {
			$this->data[$key] = [
				'name' => $name, 'id' => $name, 'type' => 'password',
				'minlength' => $this->configIonAuth->minPasswordLength,
			];
		}
		$this->data['user_id'] = ['name' => 'user_id', 'id' => 'user_id', 'type' => 'hidden', 'value' => $userId];
		return $this->renderPage($this->viewsFolder . DIRECTORY_SEPARATOR . $view, $this->data);
	}

	/**
	 * Change password
	 *
	 * @return string|\CodeIgniter\HTTP\RedirectResponse
	 */
	public function change_password()
	{
		if (!$this->ionAuth->loggedIn()) {
			return redirect()->to('/auth/login');
		}

		if (!$this->passwordFormReady(true)) {
			$this->data['title'] = lang('UserRole.changePassword');
			return $this->passwordForm('change_password', (int) $this->ionAuth->user()->row()->id);
		}

		if ($this->ionAuth->changePassword($this->session->get('identity'), $this->request->getPost('old'), $this->request->getPost('new'))) {
			return $this->finishLogout('Studio.noticePasswordSaved');
		}
		return redirect()->to('/auth/change-password')->with('message', $this->ionAuth->errors($this->validationListTemplate));
	}

	/**
	 * Forgot password
	 *
	 * @return string|\CodeIgniter\HTTP\RedirectResponse
	 */
	public function forgot_password()
	{
		if ($this->ionAuth->loggedIn()) {
			return $this->signedInAccess();
		}

		$this->data['title'] = lang('Auth.forgot_password_heading');

		$column = $this->configIonAuth->identity;
		$email = $column === 'email';
		$label = lang($email ? 'Auth.forgot_password_email_identity_label' : 'Auth.forgot_password_identity_label');
		$this->validation->setRule('identity', $label, 'required|string'.($email ? '|valid_email' : ''), [
			'required' => 'CredentialForm.required', 'string' => 'CredentialForm.invalid', 'valid_email' => 'CredentialForm.validEmail',
		]);
		if (!$this->request->getPost() || !$this->validation->run($this->request->getPost())) {
			$this->accessFeedback();
			$this->data['identity'] = $this->identityField();
			$this->data['identity_label'] = $label;
			return $this->renderPage($this->viewsFolder . DIRECTORY_SEPARATOR . 'forgot_password', $this->data);
		}

		$account = $this->ionAuth->where($column, $this->request->getPost('identity'))->users()->row();
		if (!$account) {
			$this->flashFormInput(['identity']);
			$this->ionAuth->setError($email ? 'Auth.forgot_password_email_not_found' : 'Auth.forgot_password_identity_not_found');
			return redirect()->to('/auth/forgot-password')->with('message', $this->ionAuth->errors($this->validationListTemplate));
		}
		$forgotten = $this->ionAuth->forgottenPassword($account->{$column});
		if (!$forgotten) {
			$this->flashFormInput(['identity']);
			return redirect()->to('/auth/forgot-password')->with('message', $this->ionAuth->errors($this->validationListTemplate));
		}
		// IonAuth returns true only if its own configured email service has already delivered the link.
		if ($forgotten === true) {
			return redirect()->to('/auth/login')->with('success', lang('CredentialForm.recoverySent'));
		}
		$result = $this->sendForgotPasswordEmail((int) $account->id, (string) $account->email, $forgotten);
		if (!$result['success']) {
			$this->flashFormInput(['identity']);
			return redirect()->to('/auth/forgot-password')->with('message', $result['message']);
		}
		return redirect()->to('/auth/login')->with('success', lang('CredentialForm.recoverySent'));
	}

	/**
	 * Reset password - final step for forgotten password
	 *
	 * @param string|null $code The reset code
	 *
	 * @return string|\CodeIgniter\HTTP\RedirectResponse
	 */
	public function reset_password($code = null)
	{
		if (! $code)
		{
			throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
		}

		$this->keepProofPrivate('auth/reset-password');
		$this->data['title'] = lang('Auth.reset_password_heading');

		$user = $this->ionAuth->forgottenPasswordCheck($code);

		if (!$user) {
			return $this->linkResult(false, 'CredentialForm.recoveryExpired', '/auth/forgot-password');
		}
		if (!$this->passwordFormReady(false)) {
			$this->data['code'] = $code;
			$this->data['localLanguageSwitch'] = true;
			return $this->passwordForm('reset_password', (int) $user->id);
		}
		$identity = $user->{$this->configIonAuth->identity};
		if ((string) $user->id !== $this->request->getPost('user_id')) {
			$this->ionAuth->clearForgottenPasswordCode($identity);
			throw new \Exception(lang('Auth.error_security'));
		}
		if ($this->ionAuth->resetPassword($identity, $this->request->getPost('new'))) {
			return $this->linkResult(true, 'Studio.noticePasswordSaved');
		}
		return redirect()->to('/auth/reset-password/' . $code)->with('message', $this->ionAuth->errors($this->validationListTemplate));
	}

	/**
	 * Activate the user
	 *
	 * @param integer $id   The user ID
	 * @param string  $code The activation code
	 *
	 * @return \CodeIgniter\HTTP\ResponseInterface
	 */
	public function activate(int $id, string $code = ''): \CodeIgniter\HTTP\ResponseInterface
	{
		$this->response->noCache();
		if ($code === '') {
			return $this->reviewAccountAccess($id);
		}

		$this->keepProofPrivate('auth/activate');
		if (!preg_match('/^[a-f0-9]+\.[a-f0-9]+$/D', $code)) {
			return $this->activationRejected(404);
		}
		$key = 'activation_' . hash('sha256', $id . ':' . $code);
		if ($this->request->is('get')) {
			$token = $this->session->get($key) ?? bin2hex(random_bytes(24));
			$this->session->set($key, $token);
			return $this->response->setBody(view('auth/activate', [
				'confirmation' => $token,
				'localLanguageSwitch' => true,
				'title' => lang('Studio.activateAccount'),
			]));
		}
		if (!$this->isSameOriginPost() || !is_string($this->session->get($key))
			|| $this->request->getPost('confirm') !== $this->session->get($key)) {
			return $this->activationRejected(403);
		}
		$this->session->remove($key);
		$activation = $this->ionAuth->activate($id, $code);

		return $this->linkResult((bool) $activation,
			$activation ? 'CredentialForm.activationSucceeded' : 'CredentialForm.activationFailed');
	}

	private function activationRejected(int $status): \CodeIgniter\HTTP\ResponseInterface
	{
		$this->response->setStatusCode($status);
		$accept = strtolower($this->request->getHeaderLine('Accept'));
		if ($this->request->isAJAX() || str_contains($accept, 'application/json')
			|| ($accept !== '' && !str_contains($accept, 'text/html') && !str_contains($accept, '*/*'))) {
			return $this->response;
		}
		return $this->response->setBody(view('auth/activate', [
			'title' => lang('Studio.activateAccount'),
			'localLanguageSwitch' => true,
			'activationError' => lang($status === 404 ? 'CredentialForm.activationFailed' : 'CredentialForm.activationUnconfirmed'),
		]));
	}

	public function deactivate(int $id = 0): \CodeIgniter\HTTP\RedirectResponse
	{
		return $this->reviewAccountAccess($id);
	}

	/** Old administrator links can open a review, but cannot submit an account change. */
	private function reviewAccountAccess(int $id): \CodeIgniter\HTTP\RedirectResponse
	{
		if ($redirect = $this->requirePlatformSuperAdmin()) {
			return $redirect;
		}

		$path = "controlplane/users/$id";
		if ($this->request->is('post')) {
			return PlatformAccountResult::redirect($path, false, 'PlatformAccount.review');
		}
		return redirect()->to(base_url($path) . '#account-access');
	}

	/**
	 * Create a new user
	 *
	 * @return string|\CodeIgniter\HTTP\RedirectResponse
	 */
	public function create_user()
	{
		$redirect = $this->requirePlatformSuperAdmin();
		if ($redirect) {
			return $redirect;
		}

		return redirect()->to('/controlplane/onboarding/clinic/create');
	}


	/**
	 * Redirect a user checking if is admin
	 *
	 * @return \CodeIgniter\HTTP\RedirectResponse
	 */
	public function redirectUser()
	{
		if ($this->ionAuth->loggedIn() && (new \App\Services\PermissionService())->isSuperAdmin((int) $this->ionAuth->getUserId()))
		{
			return redirect()->to('/auth');
		}
		return redirect()->to('/dashboard');
	}

	/**
	 * Edit a user
	 *
	 * @param integer $id User id
	 *
	 * @return string string|\CodeIgniter\HTTP\RedirectResponse
	 */
	public function edit_user(int $id)
	{
		$redirect = $this->requirePlatformSuperAdmin();
		if ($redirect) {
			return $redirect;
		}

		return redirect()->to('/controlplane/users/' . (int) $id);
	}


	/**
	 * Create a new group
	 *
	 * @return string string|\CodeIgniter\HTTP\RedirectResponse
	 */
	public function create_group()
	{
		$redirect = $this->requirePlatformSuperAdmin();
		if ($redirect) {
			return $redirect;
		}

		return redirect()->to('/controlplane/roles');
	}


	/**
	 * Edit a group
	 *
	 * @param integer $id Group id
	 *
	 * @return string|CodeIgniter\Http\Response
	 */
	public function edit_group(int $id = 0)
	{
		$redirect = $this->requirePlatformSuperAdmin();
		if ($redirect) {
			return $redirect;
		}

		return redirect()->to('/controlplane/roles');
	}


	private function sendForgotPasswordEmail(int $userId, string $email, $forgottenData): array
	{
		if (!is_array($forgottenData)) {
			$forgottenData = [
				'identity' => $email,
				'forgottenPasswordCode' => (string) $forgottenData
			];
		}
		$clinicUserModel = new ClinicUserModel();
		$memberships = $clinicUserModel->getMemberships($userId);

		if (empty($memberships)) {
			return [
				'success' => false,
				'message' => lang('CredentialForm.recoveryNoClinic')
			];
		}

		if (count($memberships) > 1) {
			foreach ($memberships as $membership) {
				$this->logPasswordResetIssue((int) $membership['clinic_id'], $userId, 'MULTIPLE_CLINICS');
			}
			return [
				'success' => false,
				'message' => lang('CredentialForm.recoveryMultiple')
			];
		}

		$clinicId = (int) $memberships[0]['clinic_id'];
		$channelModel = (new ClinicNotificationChannelModel())->withoutTenantScope();
		$channel = $channelModel->where('clinic_id', $clinicId)
			->where('channel_type', 'email')
			->first();

		$config = $channel ? $channelModel->decodeConfigRow($channel) : null;

		$isReady = $config
			&& ($channel['enabled_by_superadmin'] ?? 0)
			&& ($channel['configured_by_clinic'] ?? 0)
			&& ($channel['validated'] ?? 0);

		if (! $isReady) {
			$this->logPasswordResetIssue($clinicId, $userId, 'SMTP_NOT_CONFIGURED');
			return [
				'success' => false,
				'message' => lang('CredentialForm.recoveryUnavailable', ['support' => $this->getPlatformSupportEmail()])
			];
		}

		$forgottenData['resetLocale'] = $this->request->getLocale();
		$message = view($this->configIonAuth->emailTemplates . $this->configIonAuth->emailForgotPassword, $forgottenData);
		$emailService = \Config\Services::email();
		$emailService->initialize([
			'protocol' => 'smtp',
			'SMTPHost' => $config['smtp_host'] ?? '',
			'SMTPUser' => $config['smtp_user'] ?? '',
			'SMTPPass' => $config['smtp_pass'] ?? '',
			'SMTPPort' => (int)($config['smtp_port'] ?? 587),
			'SMTPCrypto' => $config['smtp_crypto'] ?? 'tls',
			'mailType' => 'html',
			'charset'  => 'utf-8',
			'newline'  => "\r\n"
		]);

		$fromEmail = $config['smtp_from_email'] ?? $config['smtp_user'] ?? '';
		$fromName = $config['smtp_from_name'] ?? 'Clinic Notification';

		if (empty($fromEmail)) {
			$this->logPasswordResetIssue($clinicId, $userId, 'SMTP_FROM_MISSING');
			return [
				'success' => false,
				'message' => lang('CredentialForm.recoveryUnavailable', ['support' => $this->getPlatformSupportEmail()])
			];
		}

		$emailService->setFrom($fromEmail, $fromName);
		$emailService->setTo($email);
		$emailService->setSubject($this->configIonAuth->siteTitle . ' - ' . lang('IonAuth.email_forgotten_password_subject'));
		$emailService->setMessage($message);

		try {
			$sent = $emailService->send();
		} catch (\Throwable) {
			$sent = false;
		}
		if (!$sent) {
			$this->logPasswordResetIssue($clinicId, $userId, 'SMTP_SEND_FAILED');
			return [
				'success' => false,
				'message' => lang('CredentialForm.recoveryFailed')
			];
		}

		return ['success' => true];
	}

	private function getPlatformSupportEmail(): string
	{
		$settings = new SettingsModel();
		$email = $settings->getGlobalSetting('platform_support_email', $this->configIonAuth->adminEmail);
		return $email ?: $this->configIonAuth->adminEmail;
	}

	private function logPasswordResetIssue(int $clinicId, int $userId, string $reason): void
	{
		try {
			ApiRuntimeContext::setClinicId($clinicId);
			$activityLog = new ActivityLogModel();
			$activityLog->logActivity(
				$userId,
				'password_reset_failed',
				'auth',
				$userId,
				'Password reset email blocked: ' . $reason,
				['reason' => $reason]
			);
		} catch (\Throwable $e) {
			log_message('error', 'password_reset_audit_write_failed');
		} finally {
			ApiRuntimeContext::clear();
		}
	}

	/**
	 * Render the specified view
	 *
	 * @param string     $view       The name of the file to load
	 * @param array|null $data       An array of key/value pairs to make available within the view.
	 * @param boolean    $returnHtml If true return html string
	 *
	 * @return string|void
	 */
	protected function renderPage(string $view, $data = null, bool $returnHtml = true): string
	{
		$viewdata = $data ?: $this->data;

		$viewHtml = view($view, $viewdata);

		if ($returnHtml)
		{
			return $viewHtml;
		}
		else
		{
			echo $viewHtml;
		}
	}
}
