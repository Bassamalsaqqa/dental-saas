<?php

namespace App\Controllers;

use App\Libraries\FormRetry;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Models\RoleModel;
use App\Models\UserModel;

class Profile extends BaseController
{
    public function index()
    {
        if (!$this->isLoggedIn()) {
            return redirect()->to('auth/login');
        }

        $clinic = (int) session('active_clinic_id');
        $role = null;
        $names = $access = [];
        if (!session('is_impersonating')) {
            $this->initPermissionService();
            $access = $this->permissionService->tenantAccess((int)session('user_id'), $clinic);
            if ($access) {
                $model = new RoleModel();
                $role = $model->findReadableRole($access['id'], $clinic);
                $labels = $model->staffRoleDirectory($clinic)['names'];
                foreach ($access['slugs'] as $id=>$slug) {
                    if (isset($labels[$id])) $names[] = $labels[$id];
                }
            }
        }

        $earnings = null;
        if (!empty($role['is_active']) && \App\Services\ProviderDirectoryService::isDoctorRole(
            $role['slug'], (int)($role['is_doctor'] ?? 0)
        )) {
            $this->response->noCache();
            $earnings = (new \App\Models\ProviderPayoutModel())->personalEarnings($clinic, (int) session('user_id'));
        }
        if (\App\Filters\SubscriptionFilter::readOnly()) {
            if ($earnings === null || !\App\Filters\SubscriptionFilter::readOnly($clinic)) {
                throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
            }
            return $this->view('profile/index', [
                'title' => lang('Finance.myEarnings'),
                'earnings' => $earnings,
                'archiveEarningsOnly' => true,
            ]);
        }
        $revision = UserModel::contactRevision($clinic, $this->getUserDataForView()['user']);
        $retry = FormRetry::take(session(), 'profile', $this->request->getGet('retry'),
            review: static function (array $result) use ($revision): array {
                if ((isset($result['reviewed']) || !empty($result['draft']))
                    && !RecordRevision::matches($result['reviewed'] ?? null, $revision)) {
                    $result['draft'] = [];
                    $result['errors'] = [];
                    $result['error'] = lang('CredentialForm.contactChanged');
                }
                return $result;
            });
        $data = [
            'title' => lang('Studio.profile'),
            'contactRevision' => $revision,
            'earnings' => $earnings,
            'clinicRole' => implode(' · ', $names),
            'effectiveAccess'=>\App\Services\MembershipReview::labels($access['grants'] ?? [], $access['teamFinance'] ?? []),
            'languageRetry' => $retry['languageRetry'] ?? null,
        ];
        return FormRetry::render(session(), $retry, fn() => $this->view('profile/index', $data));
    }

    private function retryProfile(array $errors = [], ?string $error = null, bool $contact = false)
    {
        $draft = $contact ? FormRetry::fields($this->request, ['first_name','last_name','phone','email']) : [];
        $reviewed = $contact ? $this->reviewedRecordRevision() : null;
        $token = FormRetry::issue(session(), 'profile', compact('draft','errors','error','reviewed'));
        return redirect()->to(base_url('profile?retry='.$token));
    }

    public function update()
    {
        if (!$this->isLoggedIn()) {
            return redirect()->to('auth/login');
        }

        $user = $this->getCurrentUser();
        $rules = [
            'first_name' => ['label'=>'TenantMisc.firstName', 'rules'=>'required|string|min_length[2]|max_length[50]'],
            'last_name' => ['label'=>'TenantMisc.lastName', 'rules'=>'required|string|min_length[2]|max_length[50]'],
            'email' => ['label'=>'TenantMisc.emailAddress', 'rules'=>'required|string|valid_email|is_unique[users.email,id,'.(int) $user->id.']'],
            'phone' => ['label'=>'TenantMisc.phoneNumber', 'rules'=>'permit_empty|string|min_length[10]|max_length[15]'],
        ];
        if (!$this->validateCredentialForm($rules)) {
            return $this->retryProfile($this->validator->getErrors(), contact: true);
        }

        $data = [];
        foreach (array_keys($rules) as $field) {
            $data[$field] = $this->request->getPost($field);
        }
        $clinic = (int) session('active_clinic_id');
        $reviewed = $this->reviewedRecordRevision();
        try {
            $saved = $this->ionAuth->updateReviewedProfile($user->id, $data, static function (object $locked) use ($clinic, $reviewed): void {
                RecordRevision::check($reviewed, UserModel::contactRevision($clinic, $locked));
            });
        } catch (RecordChanged) {
            return redirect()->to('profile')->with('error', lang('CredentialForm.contactChanged'));
        }
        if (!$saved) {
            return $this->retryProfile(error: lang('CredentialForm.profileNotSaved'), contact: true);
        }
        return redirect()->to('profile')->with('success', lang('CredentialForm.profileSaved'));
    }

    public function changePassword()
    {
        if (!$this->isLoggedIn()) {
            return redirect()->to('auth/login');
        }

        $rules = [
            'current_password' => ['label'=>'TenantMisc.currentPassword', 'rules'=>'required|string'],
            'new_password' => ['label'=>'TenantMisc.newPassword', 'rules'=>'required|string|min_length[8]'],
            'confirm_password' => ['label'=>'TenantMisc.confirmPassword', 'rules'=>'required|string|matches[new_password]'],
        ];
        if (!$this->validateCredentialForm($rules)) {
            return $this->retryProfile($this->validator->getErrors());
        }

        $user = $this->getCurrentUser();
        if (!$this->ionAuth->verifyPassword($this->request->getPost('current_password'), $user->password)) {
            return $this->retryProfile(['current_password'=>lang('CredentialForm.passwordIncorrect')]);
        }
        // A password reset between verification and the write invalidates the proof.
        try {
            $saved = $this->ionAuth->updateReviewedProfile($user->id, ['password'=>$this->request->getPost('new_password')],
                static function (object $locked) use ($user): void {
                    if (!hash_equals($user->password, (string) $locked->password)) {
                        throw new RecordChanged();
                    }
                });
        } catch (RecordChanged) {
            return $this->retryProfile(['current_password'=>lang('CredentialForm.passwordIncorrect')]);
        }
        if (!$saved) {
            return $this->retryProfile(error: lang('CredentialForm.passwordNotSaved'));
        }
        return redirect()->to('profile')->with('success', lang('Studio.noticePasswordSaved'));
    }
}
