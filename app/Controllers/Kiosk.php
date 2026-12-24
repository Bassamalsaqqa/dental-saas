<?php

namespace App\Controllers;

use App\Libraries\ApiRuntimeContext;
use App\Models\AppointmentModel;
use App\Models\ClinicModel;
use App\Models\PatientModel;
use App\Models\SettingsModel;
use App\Models\TreatmentContractModel;
use App\Services\PlanGuard;
use App\Services\SettingsService;
use App\Services\ContractSigningService;
use CodeIgniter\Exceptions\PageNotFoundException;

class Kiosk extends BaseController
{
    public const PATIENT_IDLE_SECONDS = 90;

    protected ClinicModel $clinicModel;
    protected SettingsModel $settingsModel;
    protected AppointmentModel $appointmentModel;
    protected PatientModel $patientModel;
    protected TreatmentContractModel $contractModel;
    protected PlanGuard $planGuard;
    protected ContractSigningService $contractSigningService;

    public function __construct()
    {
        $this->clinicModel = new ClinicModel();
        $this->settingsModel = new SettingsModel();
        $this->appointmentModel = new AppointmentModel();
        $this->patientModel = new PatientModel();
        $this->contractModel = new TreatmentContractModel();
        $this->planGuard = new PlanGuard();
        $this->contractSigningService = new ContractSigningService();
        $this->localeResolver = service('localeResolver');
    }

    public function checkIn(string $clinicUuid)
    {
        $clinic = $this->resolveClinic($clinicUuid);
        if (!$this->isKioskFeatureEnabled((int) $clinic['id'])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $settings = $this->getClinicSettings((int) $clinic['id']);
        $locale = $this->applyKioskLocale((int) $clinic['id'], $settings);

        if (!$this->isKioskEnabled($settings)) {
            throw PageNotFoundException::forPageNotFound();
        }

        $verified = $this->isPinVerified((int) $clinic['id']);
        // Consume the transition once. History and reload must never replay a phone POST.
        $pending = session()->get('kiosk_pending');
        if ($verified && $pending && $this->request->getGet('continue') === '1'
            && $this->hasPatientSession((int) $clinic['id'])) {
            session()->remove('kiosk_pending');
            return $this->lookupPage($clinic, $settings, $locale, $pending);
        }
        $completion = session()->getFlashdata('kiosk_completion');
        if (!$verified || $this->request->getGet('reset')
            || ($completion['clinic_id'] ?? null) !== (int) $clinic['id']
            || ($completion['expires'] ?? 0) <= time()) {
            $completion = null;
        }
        $this->clearKioskSession();

        $start = bin2hex(random_bytes(16));
        session()->set('kiosk_start', $start);
        $data = [
            'start' => $start,
            'deadline' => $completion['expires'] ?? null,
            'title' => $this->tr('title'),
            'clinic' => $clinic,
            'settings' => $settings,
            'locale' => $locale,
            'is_rtl' => $this->localeResolver->isRtl($locale),
            'pin_required' => true,
            'pin_verified' => $verified,
            'appointments' => [],
            'lookup_phone' => '',
            'completion' => $completion,
        ];

        return $this->view('kiosk/check_in', $data);
    }

    public function reset(string $clinicUuid)
    {
        $clinic = $this->resolveClinic($clinicUuid);
        if (!$this->isKioskFeatureEnabled((int) $clinic['id'])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $this->clearKioskSession();

        return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in'));
    }

    public function unlock(string $clinicUuid)
    {
        $clinic = $this->resolveClinic($clinicUuid);
        if (!$this->isKioskFeatureEnabled((int) $clinic['id'])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $settings = $this->getClinicSettings((int) $clinic['id']);
        $this->applyKioskLocale((int) $clinic['id'], $settings);

        if (!$this->isKioskEnabled($settings)) {
            throw PageNotFoundException::forPageNotFound();
        }

        $this->clearKioskSession();
        $key = 'kiosk_pin_' . $clinic['id'] . '_' . hash('sha256', $this->request->getIPAddress());
        if (!$this->rateLimit($key, 5, 600)) {
            return $this->respondKioskError($clinic, $this->tr('msgTooManyAttempts'));
        }

        $posted = $this->request->getPost('kiosk_pin');
        $pin = is_string($posted) ? SettingsService::normalizeToLatinDigits(trim($posted)) : '';
        if ($pin === '' || !$this->verifyPin($settings, $pin)) {
            return redirect()->back()->with('error', $this->tr('msgInvalidPin'));
        }

        cache()->delete($key);
        session()->regenerate(true);
        $this->setPinVerified((int) $clinic['id']);

        return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in'));
    }

    public function lookup(string $clinicUuid)
    {
        $clinic = $this->resolveClinic($clinicUuid);
        if (!$this->isKioskFeatureEnabled((int) $clinic['id'])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $settings = $this->getClinicSettings((int) $clinic['id']);
        $locale = $this->applyKioskLocale((int) $clinic['id'], $settings);

        if (!$this->isKioskEnabled($settings)) {
            throw PageNotFoundException::forPageNotFound();
        }

        if (!$this->isPinVerified((int) $clinic['id'])) {
            return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in'))
                ->with('error', $this->tr('msgEnterPinFirst'));
        }

        $clinicId = (int) $clinic['id'];
        $step = $this->request->getPost('step');
        $selected = null;
        $cursors = [0];
        if ($step === null) {
            if (!session()->get('kiosk_start') || session()->get('kiosk_start') !== $this->request->getPost('start')) {
                return $this->respondKioskError($clinic, $this->tr('msgReenterMobile'));
            }
            $this->clearKioskSession();
            $posted = $this->request->getPost('phone');
            $rawPhone = is_string($posted) ? SettingsService::normalizeToLatinDigits(trim($posted)) : '';
            if ($rawPhone === '' || !preg_match('/^[0-9\s\-()+]{6,20}$/', $rawPhone)) {
                return $this->respondKioskError($clinic, $this->tr('msgInvalidMobile'));
            }

            $normalizedPhone = $this->normalizePhone($rawPhone);
            if ($normalizedPhone === '') {
                return $this->respondKioskError($clinic, $this->tr('msgInvalidMobile'));
            }

            $ipAddress = hash('sha256', $this->request->getIPAddress());
            $phoneKey = sha1($normalizedPhone);

            if (!$this->rateLimit('kiosk_lookup_ip_' . $clinic['id'] . '_' . $ipAddress, 30, 600)) {
                return $this->respondKioskError($clinic, $this->tr('msgTooManyAttempts'));
            }

            if (!$this->rateLimit('kiosk_lookup_phone_' . $clinic['id'] . '_' . $phoneKey, 5, 600)) {
                return $this->respondKioskError($clinic, $this->tr('msgTooManyAttempts'));
            }
        } else {
            if (!$this->currentLookup($clinicId)) {
                return $this->respondKioskError($clinic, $this->tr('msgReenterMobile'));
            }
            $normalizedPhone = session()->get('kiosk_last_phone');
            $cursors = session()->get('kiosk_cursors');
            if ($step === 'next' && !empty($cursors['next'])) {
                $cursors[] = $cursors['next'];
                unset($cursors['next']);
            } elseif ($step === 'previous' && isset($cursors[1])) {
                unset($cursors['next']);
                array_pop($cursors);
            } elseif ($step === 'select' || $step === 'review') {
                $id = (int) $this->request->getPost('patient_id');
                $selected = $step === 'review' ? $this->selectedPatient($clinicId)
                    : (in_array($id, session()->get('kiosk_allowed_patients') ?? [], true)
                        ? $this->matchedPatient($clinicId, $id) : null);
                if (!$selected) {
                    return $this->respondKioskError($clinic, $this->tr('msgInvalidPatient'));
                }
            } else {
                return $this->respondKioskError($clinic, $this->tr('msgReenterMobile'));
            }
        }

        $pending = ['step' => $step, 'id' => (int) ($selected['id'] ?? 0), 'cursors' => $cursors];
        session()->set([
            'kiosk_last_clinic' => $clinicId,
            'kiosk_last_phone' => $normalizedPhone,
            'kiosk_patient_until' => $this->deadline(),
            'kiosk_activity_key' => null,
        ]);
        if ($this->request->isAJAX()) {
            return $this->lookupPage($clinic, $settings, $locale, $pending);
        }
        session()->set('kiosk_pending', $pending);
        return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in?continue=1'), 303);
    }

    private function lookupPage(array $clinic, array $settings, string $locale, array $pending)
    {
        $clinicId = (int) $clinic['id'];
        $normalizedPhone = session()->get('kiosk_last_phone');
        $cursors = $pending['cursors'];
        $step = $pending['step'];
        $selected = null;
        if ($pending['id']) {
            $selected = $this->matchedPatient($clinicId, $pending['id']);
            if (!$selected) {
                return $this->respondKioskError($clinic, $this->tr('msgInvalidPatient'));
            }
        }
        $choices = [];
        $ambiguous = false;
        if (!$selected) {
            $rows = $this->patientModel->where('status', 'active')->kioskPhoneMatches($clinicId, $normalizedPhone, end($cursors));
            if (count($rows) > PatientModel::KIOSK_MATCH_LIMIT) {
                array_pop($rows);
                $cursors['next'] = (int) end($rows)['id'];
            }
            $rows = array_values(array_filter($rows,
                fn(array $row): bool => $this->normalizePhone((string) $row['phone']) === $normalizedPhone));
            if (!$rows) {
                return $this->respondKioskError($clinic, $this->tr('msgNoPatientRecord'));
            }
            if (count($rows) === 1 && count($cursors) === 1) {
                $selected = $rows[0];
            } else {
                $others = count($cursors) > 1 ? $this->patientModel->where('status', 'active')->kioskOtherLabels($clinicId, $normalizedPhone, $rows) : [];
                $choices = $this->distinctChoices($rows, $others);
                $ambiguous = count($choices) !== count($rows);
                if (!$choices && count($cursors) === 1) {
                    return $this->respondKioskError($clinic, $this->tr('sameName'));
                }
            }
        }
        $allowedPatients = $selected ? [(int) $selected['id']] : [];
        $matching = [];
        $allowedIds = [];
        if (!empty($allowedPatients)) {
            $today = $this->clinicToday($settings);
            $appointments = $this->appointmentModel->scheduleBuilder()
                ->select('appointments.id, appointments.appointment_date, appointments.appointment_time, appointments.appointment_type, appointments.status, patients.id as patient_id, patients.first_name, patients.last_name')
                ->join('patients', 'patients.id = appointments.patient_id')
                ->where('appointments.clinic_id', (int) $clinic['id'])
                ->where('patients.clinic_id', (int) $clinic['id'])->where('patients.status', 'active')->where('patients.deleted_at', null)
                ->whereIn('appointments.patient_id', $allowedPatients)
                ->where('appointments.appointment_date', $today)
                ->where('appointments.status', 'scheduled')
                ->orderBy('appointments.appointment_date', 'ASC')
                ->orderBy('appointments.appointment_time', 'ASC')
                ->get()->getResultArray();

            foreach ($appointments as $appointment) {
                $formatted = $this->formatAppointmentCard($appointment, $settings);
                $matching[] = $formatted;
                if (!empty($formatted['can_confirm'])) {
                    $allowedIds[] = (int) $formatted['id'];
                }
            }
        }
        $contracts = [];
        $revision = null;
        $draft = null;
        if ($selected && $this->planGuard->isFeatureEnabled($clinicId, 'contracts.enabled', false)
            && $this->planGuard->isFeatureEnabled($clinicId, 'contracts.signature.enabled', false)) {
            $draft = $this->contractModel->select('id')->where('clinic_id', $clinicId)
                ->where('patient_id', $selected['id'])->where('status', 'draft')
                ->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->first();
        }
        if ($step === 'review') {
            if (!$draft || (int) $draft['id'] !== session()->get('kiosk_draft')) {
                return $this->respondKioskError($clinic, $this->tr('draftChanged'));
            }
            try {
                $review = $this->contractSigningService->reviewDraft($clinicId, (int) $draft['id'], (int) $selected['id']);
            } catch (\RuntimeException $e) {
                return $this->respondKioskError($clinic, $this->tr('draftChanged'));
            }
            $revision = $review['revision'];
            $contracts[] = $review;
        }

        $activityKey = bin2hex(random_bytes(16));
        $deadline = session()->get('kiosk_patient_until');
        session()->set([
            'kiosk_activity_key' => $activityKey,
            'kiosk_allowed_appointments' => $allowedIds,
            'kiosk_allowed_patients' => array_column($choices, 'id'),
            'kiosk_selected' => $allowedPatients[0] ?? null,
            'kiosk_cursors' => !$selected ? $cursors : [],
            'kiosk_draft' => (int) ($draft['id'] ?? 0),
            'kiosk_revision' => $revision,
            'kiosk_allowed_contracts' => array_column($contracts, 'id'),
        ]);

        $data = [
            'title' => $this->tr('title'),
            'clinic' => $clinic,
            'settings' => $settings,
            'locale' => $locale,
            'is_rtl' => $this->localeResolver->isRtl($locale),
            'pin_required' => true,
            'pin_verified' => true,
            'appointments' => $matching,
            'activity_key' => $activityKey,
            'lookup_phone' => $this->maskPhone($normalizedPhone),
            'patients' => $allowedPatients,
            'display_name' => $selected ? $this->patientLabel($selected) : '',
            'ambiguous' => $ambiguous,
            'choices' => $choices,
            'previous' => isset($cursors[1]),
            'next' => isset($cursors['next']),
            'deadline' => $deadline,
            'contracts' => $contracts,
            'has_draft' => (bool) $draft,
        ];

        if ($this->request->isAJAX()) {
            return $this->response->setJSON(array_intersect_key($data, array_flip([
                'appointments', 'activity_key', 'lookup_phone', 'patients', 'choices', 'previous', 'next',
                'deadline', 'contracts', 'has_draft',
            ])) + ['success' => true, 'csrf_name' => csrf_token(), 'csrf_token' => csrf_hash()]);
        }

        return $this->view('kiosk/check_in', $data);
    }

    public function activity(string $clinicUuid)
    {
        $clinic = $this->resolveClinic($clinicUuid);
        $clinicId = (int) $clinic['id'];
        $key = session()->get('kiosk_activity_key');
        if (!is_string($key) || $key === '' || $this->request->getPost('activity_key') !== $key
            || !$this->isKioskFeatureEnabled($clinicId)
            || !$this->isKioskEnabled($this->getClinicSettings($clinicId))
            || !$this->isPinVerified($clinicId) || !$this->hasPatientSession($clinicId)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false]);
        }

        $deadline = $this->deadline();
        session()->set('kiosk_patient_until', $deadline);
        return $this->response->setJSON(['success' => true, 'deadline' => $deadline, 'server_time' => microtime(true)]);
    }

    public function confirm(string $clinicUuid)
    {
        $clinic = $this->resolveClinic($clinicUuid);
        if (!$this->isKioskFeatureEnabled((int) $clinic['id'])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $settings = $this->getClinicSettings((int) $clinic['id']);
        $this->applyKioskLocale((int) $clinic['id'], $settings);

        if (!$this->isKioskEnabled($settings)) {
            throw PageNotFoundException::forPageNotFound();
        }

        if (!$this->isPinVerified((int) $clinic['id'])) {
            return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in'))
                ->with('error', $this->tr('msgEnterPinFirst'));
        }

        if (!($patient = $this->selectedPatient((int) $clinic['id']))) {
            $replay = $this->confirmedReplayResponse($clinic, $settings);
            if ($replay !== null) {
                return $replay;
            }
            return $this->respondKioskError($clinic, $this->tr('msgReenterMobile'));
        }

        $appointmentId = $this->positivePostInt('appointment_id');
        if (!$appointmentId) {
            return redirect()->back()->with('error', $this->tr('msgInvalidAppointment'));
        }

        $allowed = session()->get('kiosk_allowed_appointments') ?? [];
        if (!in_array($appointmentId, $allowed, true)) {
            return redirect()->back()->with('error', $this->tr('msgAppointmentUnavailable'));
        }

        $normalizedPhone = session()->get('kiosk_last_phone');
        $clinicMatch = session()->get('kiosk_last_clinic');
        if (!$normalizedPhone || (int) $clinicMatch !== (int) $clinic['id']) {
            return redirect()->back()->with('error', $this->tr('msgReenterMobile'));
        }

        $today = $this->clinicToday($settings);
        $appointment = $this->appointmentModel->scheduleBuilder()
            ->select('appointments.id, appointments.status, appointments.appointment_date, appointments.appointment_time, appointments.appointment_type, appointments.patient_id, patients.phone, patients.first_name, patients.last_name')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointments.clinic_id', (int) $clinic['id'])
            ->where('appointments.id', $appointmentId)
            ->where('appointments.patient_id', $patient['id'])
            ->where('appointments.appointment_date', $today)
            ->where('appointments.status', 'scheduled')
            ->where('patients.clinic_id', (int) $clinic['id'])->where('patients.status', 'active')->where('patients.deleted_at', null)
            ->get()->getRowArray();

        if (!$appointment) {
            return redirect()->back()->with('error', $this->tr('msgAppointmentNotFound'));
        }

        $storedPhone = $this->normalizePhone((string) ($appointment['phone'] ?? ''));
        if ($storedPhone === '' || $storedPhone !== $normalizedPhone) {
            return redirect()->back()->with('error', $this->tr('msgMobileMismatch'));
        }

        $updated = $this->appointmentModel->where('clinic_id', (int) $clinic['id'])
            ->where('patient_id', $patient['id'])->where('appointment_date', $today)
            ->where('status', 'scheduled')->update($appointmentId, ['status' => 'confirmed']);

        if (!$updated || db_connect()->affectedRows() !== 1) {
            return redirect()->back()->with('error', $this->tr('msgUnableConfirmAppointment'));
        }

        $now = time();
        $activityKey = (string) session()->get('kiosk_activity_key');
        $patientUntil = (int) session()->get('kiosk_patient_until');
        $expires = min($patientUntil, $this->deadline());
        $digest = $this->confirmReplayDigest((int) $clinic['id'], $activityKey, (int) $patient['id'], $appointmentId);

        $this->clearKioskSession();
        // Keep only an opaque digest (no PII or raw IDs) until check-in consumes completion,
        // reset/lookup clears it, or the original deadline expires. Never extend past patient expiry.
        if ($patientUntil > $now && $expires > $now) {
            session()->set('kiosk_confirm_replay', [
                'clinic_id' => (int) $clinic['id'],
                'digest' => $digest,
                'expires' => $expires,
            ]);
        }
        $completion = [
            'expires' => $expires,
            'clinic_id' => (int) $clinic['id'],
            'message' => $this->tr('msgAppointmentConfirmed'),
        ];

        return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in'))
            ->with('kiosk_completion', $completion);
    }

    public function updateDetails(string $clinicUuid)
    {
        $clinic = $this->resolveClinic($clinicUuid);
        if (!$this->isKioskFeatureEnabled((int) $clinic['id'])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $settings = $this->getClinicSettings((int) $clinic['id']);
        $this->applyKioskLocale((int) $clinic['id'], $settings);
        if (!$this->isKioskEnabled($settings)) {
            throw PageNotFoundException::forPageNotFound();
        }
        if (!$this->isPinVerified((int) $clinic['id'])) {
            return $this->respondKioskError($clinic, $this->tr('msgEnterPinFirst'), 'reset');
        }

        if (!($patient = $this->selectedPatient((int) $clinic['id']))) {
            return $this->respondKioskError($clinic, $this->tr('msgReenterMobile'), 'reset');
        }

        $patientId = (int) $patient['id'];
        $posted = $this->request->getPost('phone') ?? '';
        $email = $this->request->getPost('email') ?? '';
        if (!is_string($posted) || !is_string($email)) {
            return $this->respondKioskError($clinic, $this->tr('detailsHint'), 'correct');
        }
        $raw = SettingsService::normalizeToLatinDigits(trim($posted));
        $phone = $this->normalizePhone($raw);
        $email = trim($email);
        // Accept the separators shown on the keypad page, then validate the
        // stored digits against the same rule as the patient model.
        if ($raw !== '' && (!preg_match('/^[0-9\s\-()+]{6,20}$/D', $raw) || !preg_match('/^[0-9]{9,15}$/D', $phone))) {
            return $this->respondKioskError($clinic, $this->tr('msgInvalidMobile'), 'correct');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->respondKioskError($clinic, $this->tr('msgInvalidEmail'), 'correct');
        }

        $changes = array_filter(compact('phone', 'email'), static fn($value) => $value !== '');
        if (!$changes) {
            return $this->respondKioskError($clinic, $this->tr('detailsHint'), 'correct');
        }
        $updated = $this->patientModel->where('clinic_id', (int) $clinic['id'])
            ->where('status', 'active')->where('deleted_at', null)
            ->where('phone', $patient['phone'])->update($patientId, $changes);

        if (!$updated || (db_connect()->affectedRows() !== 1
            && !$this->patientModel->where('clinic_id', (int) $clinic['id'])->where('status', 'active')->where('deleted_at', null)->where($changes)->find($patientId))) {
            return $this->respondKioskError($clinic, $this->tr('msgUnableUpdateDetailsNow'));
        }

        if ($phone !== '') {
            session()->set('kiosk_last_phone', $phone);
        }
        return $this->respondKioskSuccess($clinic, $this->tr('msgDetailsUpdated'));
    }

    public function signContract(string $clinicUuid)
    {
        $clinic = $this->resolveClinic($clinicUuid);
        if (!$this->isKioskFeatureEnabled((int) $clinic['id'])) {
            throw PageNotFoundException::forPageNotFound();
        }
        $settings = $this->getClinicSettings((int) $clinic['id']);
        $this->applyKioskLocale((int) $clinic['id'], $settings);
        if (!$this->isKioskEnabled($settings)) {
            throw PageNotFoundException::forPageNotFound();
        }
        if (!$this->isPinVerified((int) $clinic['id'])) {
            return $this->respondKioskError($clinic, $this->tr('msgEnterPinFirst'), 'reset');
        }

        if (!($patient = $this->selectedPatient((int) $clinic['id']))) {
            return $this->respondKioskError($clinic, $this->tr('msgReenterMobile'), 'reset');
        }

        if (!$this->planGuard->isFeatureEnabled((int) $clinic['id'], 'contracts.enabled', false)
            || !$this->planGuard->isFeatureEnabled((int) $clinic['id'], 'contracts.signature.enabled', false)) {
            return $this->respondKioskError($clinic, $this->tr('msgInvalidContract'));
        }
        $this->planGuard->assertFeature((int) $clinic['id'], 'contracts.enabled');
        $this->planGuard->assertFeature((int) $clinic['id'], 'contracts.signature.enabled');

        $contractId = (int) $this->request->getPost('contract_id');
        $patientId = (int) $patient['id'];

        $allowedContracts = session()->get('kiosk_allowed_contracts') ?? [];

        if (!$contractId || !in_array($contractId, $allowedContracts, true)) {
            return $this->respondKioskError($clinic, $this->tr('msgInvalidContract'));
        }
        $revision = session()->get('kiosk_revision');
        if (!$revision || $revision !== $this->request->getPost('revision')) {
            return $this->respondKioskError($clinic, $this->tr('draftChanged'), 'review');
        }

        $signatureData = trim((string) $this->request->getPost('signature_data'));
        $signerName    = trim((string) $this->request->getPost('signer_name'));
        if ($signatureData === '' || $signerName === '') {
            return $this->respondKioskError($clinic, $this->tr('msgSignatureRequired'), 'correct');
        }

        try {
            // Actor = kiosk; staffUserId = null (kiosk is not a staff user)
            $this->contractSigningService->sign(
                (int) $clinic['id'],
                $contractId,
                $patientId,
                $signerName,
                $signatureData,
                ContractSigningService::ACTOR_KIOSK,
                null,  // kiosk has no staff user_id; never impersonates creator
                (string) $this->request->getIPAddress(),
                substr((string) $this->request->getUserAgent(), 0, 255),
                function (array $viewData): string {
                    return view('contracts/print', $viewData);
                },
                null,
                $revision
            );
        } catch (\RuntimeException $e) {
            $code = explode(':', $e->getMessage())[0];

            if (in_array($code, ['SIGN_ERR_STALE', 'SIGN_ERR_CHANGED'], true)) {
                return $this->respondKioskError($clinic, $this->tr('draftChanged'), 'review');
            }
            if ($code === 'SIGN_ERR_MISSING_INPUT') {
                return $this->respondKioskError($clinic, $this->tr('msgSignatureRequired'), 'correct');
            }
            if ($code === 'SIGN_ERR_NOT_FOUND' || $code === 'SIGN_ERR_PATIENT_MISMATCH') {
                return $this->respondKioskError($clinic, $this->tr('msgContractNotFound'));
            }
            if ($code === 'SIGN_ERR_PARTIAL_STATE') {
                return $this->respondKioskError($clinic, $this->tr('msgContractPartialState'));
            }
            if ($code === 'SIGN_ERR_RECONCILIATION') {
                return $this->respondKioskError($clinic, $this->tr('msgContractPublishFailed'));
            }
            // Idempotent retry: already signed returns existing result (no error thrown)
            // All other failures: fail closed
            log_message('error', 'KIOSK_CONTRACT_SIGN_FAILED');
            return $this->respondKioskError($clinic, $this->tr('signUncertain'));
        }

        // A completed review cannot authorize another signature.
        session()->remove(['kiosk_revision', 'kiosk_allowed_contracts', 'kiosk_draft']);
        return $this->respondKioskSuccess($clinic, $this->tr('msgContractSigned'), [
            'contract_id' => $contractId,
        ]);
    }
    private function resolveClinic(string $clinicUuid): array
    {
        $clinic = $this->clinicModel
            ->where('uuid', $clinicUuid)
            ->where('status', 'active')
            ->first();

        if (!$clinic) {
            throw PageNotFoundException::forPageNotFound();
        }

        ApiRuntimeContext::setClinicId((int) $clinic['id']);

        return $clinic;
    }

    private function getClinicSettings(int $clinicId): array
    {
        $settingsRows = $this->settingsModel
            ->withoutTenantScope()
            ->where('clinic_id', $clinicId)
            ->findAll();

        $settings = [];
        foreach ($settingsRows as $row) {
            $settings[$row['setting_key']] = $this->parseSettingValue($row['setting_value'], $row['setting_type']);
        }

        $defaults = [
            'clinic_logo_path' => '',
            'kiosk_enabled' => 0,
            'kiosk_pin_hash' => '',
            'kiosk_header' => 'Self Check-In',
            'kiosk_subheader' => 'Confirm your appointment in seconds.',
            'kiosk_footer_note' => 'Need help? Please ask the reception desk.',
            'kiosk_default_language' => 'ar',
            'timezone' => 'Asia/Jerusalem',
            'time_format' => '12',
        ];

        return array_merge($defaults, $settings);
    }

    private function parseSettingValue($value, $type)
    {
        switch ($type) {
            case 'number':
                return is_numeric($value) ? (float) $value : $value;
            case 'boolean':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            case 'json':
                return json_decode($value, true);
            default:
                return $value;
        }
    }

    private function isKioskEnabled(array $settings): bool
    {
        return !empty($settings['kiosk_enabled']) && !empty($settings['kiosk_pin_hash']);
    }

    private function verifyPin(array $settings, string $pin): bool
    {
        $hash = $settings['kiosk_pin_hash'] ?? '';
        if ($hash === '') {
            return false;
        }

        return password_verify($pin, $hash);
    }

    private function isPinVerified(int $clinicId): bool
    {
        $pinClinic = (int) (session()->get('kiosk_pin_clinic_id') ?? 0);
        $pinUntil = (int) (session()->get('kiosk_pin_ok_until') ?? 0);

        if ($pinClinic !== $clinicId || $pinUntil <= time()) {
            $this->clearKioskSession();
            return false;
        }

        return true;
    }

    private function setPinVerified(int $clinicId): void
    {
        session()->set([
            'kiosk_pin_ok_until' => time() + (7 * 24 * 60 * 60),
            'kiosk_pin_clinic_id' => $clinicId,
        ]);
    }

    private function hasPatientSession(int $clinicId): bool
    {
        if (session()->get('kiosk_last_clinic') !== $clinicId
            || (int) session()->get('kiosk_patient_until') <= time()) {
            $this->clearKioskSession();
            return false;
        }

        return true;
    }

    private function clearKioskSession(): void
    {
        session()->remove([
            'kiosk_activity_key',
            'kiosk_selected',
            'kiosk_cursors',
            'kiosk_revision',
            'kiosk_draft',
            'kiosk_start',
            'kiosk_pending',
            'kiosk_completion',
            'kiosk_confirm_replay',
            'kiosk_patient_until',
            'kiosk_last_phone',
            'kiosk_last_clinic',
            'kiosk_allowed_appointments',
            'kiosk_allowed_patients',
            'kiosk_allowed_contracts',
        ]);
    }

    private function currentLookup(int $clinicId): bool
    {
        $key = session()->get('kiosk_activity_key');
        return is_string($key) && $key !== '' && $key === $this->request->getPost('activity_key')
            && $this->hasPatientSession($clinicId);
    }

    private function positivePostInt(string $name): int
    {
        $value = $this->request->getPost($name);
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]*$/D', $value)) {
            return 0;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        return is_int($id) && $id > 0 ? $id : 0;
    }

    private function confirmReplayDigest(int $clinicId, string $activityKey, int $patientId, int $appointmentId): string
    {
        return hash('sha256', "kiosk-confirm\0{$clinicId}\0{$activityKey}\0{$patientId}\0{$appointmentId}");
    }

    private function confirmedReplayResponse(array $clinic, array $settings)
    {
        $clinicId = (int) $clinic['id'];
        $replay = session()->get('kiosk_confirm_replay');
        if (!is_array($replay)) {
            return null;
        }

        $expires = (int) ($replay['expires'] ?? 0);
        $digest = $replay['digest'] ?? null;
        if (($replay['clinic_id'] ?? null) !== $clinicId || $expires <= time() || !is_string($digest)) {
            session()->remove('kiosk_confirm_replay');
            return null;
        }

        $activityKey = $this->request->getPost('activity_key');
        $patientId = $this->positivePostInt('patient_id');
        $appointmentId = $this->positivePostInt('appointment_id');
        if (!is_string($activityKey) || $activityKey === '' || !$patientId || !$appointmentId) {
            return null;
        }
        if (!hash_equals($digest, $this->confirmReplayDigest($clinicId, $activityKey, $patientId, $appointmentId))) {
            return null;
        }

        $today = $this->clinicToday($settings);
        $confirmed = $this->appointmentModel->scheduleBuilder()
            ->select('appointments.id')
            ->join('patients', 'patients.id = appointments.patient_id')
            ->where('appointments.clinic_id', $clinicId)
            ->where('appointments.id', $appointmentId)
            ->where('appointments.patient_id', $patientId)
            ->where('appointments.appointment_date', $today)
            ->where('appointments.status', 'confirmed')
            ->where('patients.clinic_id', $clinicId)
            ->where('patients.status', 'active')
            ->where('patients.deleted_at', null)
            ->get()->getRowArray();

        if (!$confirmed) {
            session()->remove('kiosk_confirm_replay');
            return null;
        }

        return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in'))
            ->with('kiosk_completion', [
                'expires' => $expires,
                'clinic_id' => $clinicId,
                'message' => $this->tr('msgAppointmentConfirmed'),
            ]);
    }

    private function selectedPatient(int $clinicId): ?array
    {
        $id = $this->positivePostInt('patient_id');
        if (!$this->currentLookup($clinicId) || !$id || $id !== session()->get('kiosk_selected')) {
            return null;
        }
        return $this->matchedPatient($clinicId, $id);
    }

    private function matchedPatient(int $clinicId, int $id): ?array
    {
        $row = $this->patientModel->select('id, first_name, last_name, phone')
            ->where('clinic_id', $clinicId)->where('id', $id)->where('status', 'active')->where('deleted_at', null)->first();
        return $row && $this->normalizePhone((string) $row['phone']) === session()->get('kiosk_last_phone') ? $row : null;
    }

    /** Only IDs with distinguishable masked names enter the selection grant. */
    private function distinctChoices(array $rows, array $others): array
    {
        $seen = [];
        $choices = [];
        foreach (array_merge($others, $rows) as $row) {
            $label = $this->patientLabel($row);
            $key = mb_strtolower((string) preg_replace('/[\s\p{M}\p{Cf}]+/u', '', $label));
            if ($key === '' || isset($seen[$key])) {
                unset($choices[$key]);
            } elseif (isset($row['id'])) {
                $choices[$key] = ['id' => (int) $row['id'], 'name' => $label];
            }
            $seen[$key] = true;
        }
        return array_values($choices);
    }

    private function patientLabel(array $row): string
    {
        return trim(($row['first_name'] ?? '') . ' ' . $this->safeInitial((string) ($row['last_name'] ?? '')));
    }

    private function deadline(): int
    {
        return min(time() + self::PATIENT_IDLE_SECONDS, (int) session()->get('kiosk_pin_ok_until'));
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', SettingsService::normalizeToLatinDigits($phone));
        return $digits ?? '';
    }

    private function maskPhone(string $phone): string
    {
        $length = strlen($phone);
        if ($length <= 2) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', max(0, $length - 2)) . substr($phone, -2);
    }

    private function formatAppointmentCard(array $appointment, array $settings): array
    {
        $date = $appointment['appointment_date'] ?? '';
        $time = $appointment['appointment_time'] ?? '';
        $displayTime = $this->formatTime((string) $time, $settings['time_format'] ?? '12');
        try {
            $displayDate = (new \App\Services\ClinicWorkflowFormatter($settings))->date((string) $date);
        } catch (\DomainException) {
            $displayDate = $date;
        }
        $isToday = $date === $this->clinicToday($settings);
        $confirmAllowed = $isToday && ($appointment['status'] ?? '') === 'scheduled';

        return [
            'id' => (int) $appointment['id'],
            'patient_display' => $this->patientLabel($appointment),
            'appointment_time' => $displayTime,
            'appointment_type' => $this->formatAppointmentType((string) ($appointment['appointment_type'] ?? '')),
            'appointment_date' => $displayDate,
            'can_confirm' => $confirmAllowed,
            'status' => $appointment['status'] ?? '',
            'status_label' => $this->formatAppointmentStatus((string) ($appointment['status'] ?? '')),
        ];
    }

    private function formatAppointmentType(string $type): string
    {
        $type = strtolower(trim($type));
        $map = [
            'consultation' => 'typeConsultation',
            'treatment' => 'typeTreatment',
            'follow_up' => 'typeFollowUp',
            'follow-up' => 'typeFollowUp',
            'emergency' => 'typeEmergency',
            'cleaning' => 'typeCleaning',
            'checkup' => 'typeCheckup',
        ];
        if (isset($map[$type])) {
            return $this->tr($map[$type]);
        }

        $type = str_replace('_', ' ', $type);
        return $type !== '' ? ucwords($type) : $this->tr('typeAppointment');
    }

    private function formatAppointmentStatus(string $status): string
    {
        $status = strtolower(trim($status));
        $map = [
            'scheduled' => 'statusScheduled',
            'confirmed' => 'statusConfirmed',
            'completed' => 'statusCompleted',
            'cancelled' => 'statusCancelled',
            'no_show' => 'statusNoShow',
            'no-show' => 'statusNoShow',
        ];
        if (isset($map[$status])) {
            return $this->tr($map[$status]);
        }

        if ($status === '') {
            return '';
        }

        return ucfirst(str_replace('_', ' ', $status));
    }

    private function formatTime(string $time, string $format): string
    {
        if ($time === '') {
            return '';
        }

        $timestamp = strtotime($time);
        if ($timestamp === false) {
            return $time;
        }

        if ($format === '24') {
            return date('H:i', $timestamp);
        }

        return date('g:i', $timestamp) . ' ' . $this->tr(date('H', $timestamp) < 12 ? 'am' : 'pm');
    }

    private function safeInitial(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return preg_match('/^\p{L}/u', $value, $match) ? mb_strtoupper($match[0]) : '';
    }

    private function tr(string $key, array $params = []): string
    {
        return lang('Kiosk.' . $key, $params);
    }

    private function applyKioskLocale(int $clinicId, array $settings): string
    {
        $locale = $this->localeResolver->resolve($this->request, [
            'supported' => ['ar', 'en'],
            'default' => 'ar',
            'session_key' => 'kiosk_locale_' . $clinicId,
            'settings_locale' => $settings['kiosk_default_language'] ?? 'ar',
        ]);

        $this->localeResolver->apply($this->request, $locale);
        return $locale;
    }

    private function clinicToday(array $settings): string
    {
        $timezone = (string) ($settings['timezone'] ?? 'UTC');
        try {
            $now = new \DateTimeImmutable('now', new \DateTimeZone($timezone));
        } catch (\Throwable $e) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        return $now->format('Y-m-d');
    }

    private function rateLimit(string $key, int $maxAttempts, int $windowSeconds): bool
    {
        $cache = cache();
        $now = time();
        $entries = $cache->get($key);

        if (!is_array($entries)) {
            $entries = [];
        }

        $entries = array_values(array_filter($entries, static fn($ts) => $ts >= ($now - $windowSeconds)));

        if (count($entries) >= $maxAttempts) {
            return false;
        }

        $entries[] = $now;
        return $cache->save($key, $entries, $windowSeconds);
    }

    private function isKioskFeatureEnabled(int $clinicId): bool
    {
        return $this->planGuard->isFeatureEnabled($clinicId, 'kiosk.enabled', false);
    }

    private function respondKioskError(array $clinic, string $message, string $recovery = 'reception')
    {
        if ($this->request->isAJAX()) {
            return $this->response->setJSON([
                'success' => false,
                'recovery' => $recovery,
                'message' => $message,
                'csrf_name' => csrf_token(),
                'csrf_token' => csrf_hash(),
            ]);
        }

        return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in'))->with('error', $message);
    }

    private function respondKioskSuccess(array $clinic, string $message, array $extra = [])
    {
        if ($this->request->isAJAX()) {
            return $this->response->setJSON(array_merge([
                'success' => true,
                'message' => $message,
                'csrf_name' => csrf_token(),
                'csrf_token' => csrf_hash(),
            ], $extra));
        }

        return redirect()->to(base_url('kiosk/' . $clinic['uuid'] . '/check-in'))->with('success', $message);
    }
}
