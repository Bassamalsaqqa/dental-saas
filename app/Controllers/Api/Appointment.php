<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use CodeIgniter\RESTful\ResourceController;
use Config\Database;
use App\Models\AppointmentModel;
use App\Services\AppointmentSchedulingService;
use App\Libraries\ApiEntityTag;
use App\Libraries\ApiRuntimeContext;
use App\Services\AppointmentEffectiveSchedule;
use App\Services\AppointmentStageReview;

class Appointment extends ResourceController
{
    protected $modelName = AppointmentModel::class;
    protected $format    = 'json';
    protected AppointmentSchedulingService $schedulingService;

    public function initController(
        \CodeIgniter\HTTP\RequestInterface $request,
        \CodeIgniter\HTTP\ResponseInterface $response,
        \Psr\Log\LoggerInterface $logger
    ) {
        parent::initController($request, $response, $logger);
        $this->schedulingService = new AppointmentSchedulingService();
    }

    public function index()
    {
        $clinicId = ApiRuntimeContext::getClinicId();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        $fields = [
            'id',
            'patient_id',
            'appointment_id',
            'appointment_date',
            'appointment_time',
            'duration',
            'appointment_type',
            'chair_name',
            'status',
            'notes',
        ];

        $db = Database::connect();
        if ($db->fieldExists('provider_user_id', 'appointments')) {
            $fields[] = 'provider_user_id';
        }
        foreach (['room_id', 'room_name_snapshot'] as $field) {
            if ($db->fieldExists($field, 'appointments')) $fields[] = $field;
        }

        $date = $this->request->getGet('date');
        $from = $this->request->getGet('from');
        $to = $this->request->getGet('to');

        foreach (['date' => $date, 'from' => $from, 'to' => $to] as $param => $val) {
            if ($val !== null && $val !== '' && !\App\Services\ClinicSchedulingSettings::validDate($val)) {
                return $this->failValidationErrors(['INVALID_DATE' => 'Valid ISO date (YYYY-MM-DD) required.']);
            }
        }
        if ($from !== null && $from !== '' && $to !== null && $to !== '' && $from > $to) {
            return $this->failValidationErrors(['INVALID_DATE' => 'Start date must not exceed end date.']);
        }

        if ((new AppointmentEffectiveSchedule($db))->ready()) {
            $fields[] = 'schedule_revision';
        }
        $rangeStart = $date ?: ($from ?: null);
        $rangeEnd = $date ?: ($to ?: null);
        $query = $this->model->scheduleBuilder($clinicId, $rangeStart, $rangeEnd)->select(implode(', ', $fields))
            ->where('clinic_id', $clinicId);

        if ($date !== null && $date !== '') {
            $query->where('appointment_date', $date);
        } elseif (($from !== null && $from !== '') || ($to !== null && $to !== '')) {
            if ($from !== null && $from !== '') {
                $query->where('appointment_date >=', $from);
            }
            if ($to !== null && $to !== '') {
                $query->where('appointment_date <=', $to);
            }
        } else {
            try {
                $clinicToday = \App\Services\ClinicTemporalPolicyService::now(
                    (new \App\Services\ClinicSchedulingSettings($db))->timezone((int) $clinicId)
                )->format('Y-m-d');
            } catch (\Throwable) {
                $clinicToday = date('Y-m-d');
            }
            $query->where('appointment_date >=', $clinicToday);
        }

        $data = $query
            ->orderBy('appointment_date', 'ASC')
            ->orderBy('appointment_time', 'ASC')
            ->limit(100)->get()->getResultArray();

        return $this->respond($data);
    }

    public function show($id = null)
    {
        $clinicId = ApiRuntimeContext::getClinicId();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        if (\App\Services\ClinicSchedulingSettings::positiveInt($id) === null) {
            return $this->failNotFound('Appointment not found');
        }

        $fields = [
            'id',
            'patient_id',
            'appointment_id',
            'appointment_date',
            'appointment_time',
            'duration',
            'appointment_type',
            'chair_name',
            'status',
            'notes',
            'created_at',
            'updated_at',
        ];

        $db = Database::connect();
        if ($db->fieldExists('provider_user_id', 'appointments')) {
            $fields[] = 'provider_user_id';
        }
        foreach (['room_id', 'room_name_snapshot'] as $field) {
            if ($db->fieldExists($field, 'appointments')) $fields[] = $field;
        }

        if ((new AppointmentEffectiveSchedule($db))->ready()) {
            $fields[] = 'schedule_revision';
        }
        $visit = $this->model->scheduleBuilder()
            ->where('clinic_id', $clinicId)
            ->where('id', (int) $id)->get()->getRowArray();

        if (!$visit) {
            return $this->failNotFound('Appointment not found');
        }

        $data = [];
        foreach ($fields as $field) {
            $data[$field] = $visit[$field];
        }
        if (!empty($data['schedule_revision'])) {
            $original = $this->model->findByClinic($clinicId, (int) $id);
            $data['original_schedule'] = array_intersect_key($original ?? [], array_flip(AppointmentEffectiveSchedule::FIELDS));
        }
        $this->response->setHeader('ETag', $this->appointmentTag($visit, $data['original_schedule'] ?? []));
        return $this->respond($data);
    }

    private function appointmentTag(array $visit, array $original): string
    {
        $schedule = new AppointmentEffectiveSchedule($this->model->db);
        return ApiEntityTag::of('appointment', [
            'effective' => AppointmentStageReview::revision($visit),
            'updated_at' => $visit['updated_at'] ?? null,
            'encounter' => $schedule->hasEncounter((int) $visit['clinic_id'], (int) $visit['id']),
        ], $original);
    }

    private function lockedTag(array $row): string
    {
        $schedule = new AppointmentEffectiveSchedule($this->model->db);
        $head = $schedule->ready() ? $schedule->head((int) $row['clinic_id'], (int) $row['id']) : null;
        $original = $head ? array_intersect_key($row, array_flip(AppointmentEffectiveSchedule::FIELDS)) : [];
        return $this->appointmentTag(AppointmentStageReview::effective($row, $head), $original);
    }

    public function create()
    {
        $clinicId = ApiRuntimeContext::getClinicId();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        $userId = ApiRuntimeContext::getUserId();
        if (!$userId) {
            return $this->failUnauthorized('USER_CONTEXT_REQUIRED');
        }

        $contentType = $this->request->getHeaderLine('Content-Type');
        if (str_contains($contentType, 'application/json')) {
            $rawBody = (string) $this->request->getBody();
            if (trim($rawBody) !== '') {
                $input = json_decode($rawBody, true);
                if (json_last_error() !== JSON_ERROR_NONE || !(json_decode($rawBody) instanceof \stdClass)) {
                    return $this->fail('Invalid JSON payload.', 422, 'INVALID_JSON');
                }
            } else {
                $input = [];
            }
        } else {
            $input = $this->request->getPost();
            if (!is_array($input)) {
                $input = [];
            }
        }

        $result = $this->schedulingService->createForClinic($clinicId, $input, $userId, 'bearer');

        if (!$result['success']) {
            return $this->mapServiceFailure($result);
        }

        return $this->respondCreated($result['appointment'] ?? ['id' => $result['id']]);
    }

    public function update($id = null)
    {
        $clinicId = ApiRuntimeContext::getClinicId();
        if (!$clinicId) {
            return $this->failForbidden('TENANT_CONTEXT_REQUIRED');
        }

        $userId = ApiRuntimeContext::getUserId();
        if (!$userId) {
            return $this->failUnauthorized('USER_CONTEXT_REQUIRED');
        }

        if (\App\Services\ClinicSchedulingSettings::positiveInt($id) === null) {
            return $this->failNotFound('Appointment not found');
        }

        $contentType = $this->request->getHeaderLine('Content-Type');
        if (str_contains($contentType, 'application/json')) {
            $rawBody = (string) $this->request->getBody();
            if (trim($rawBody) !== '') {
                $input = json_decode($rawBody, true);
                if (json_last_error() !== JSON_ERROR_NONE || !(json_decode($rawBody) instanceof \stdClass)) {
                    return $this->fail('Invalid JSON payload.', 422, 'INVALID_JSON');
                }
            } else {
                $input = [];
            }
        } else {
            $input = $this->request->getRawInput();
            if (!is_array($input)) {
                $input = [];
            }
        }

        $result = $this->schedulingService->updateForClinic(
            $clinicId, (int) $id, $input, $userId, 'bearer',
            precondition: ApiEntityTag::condition($this->request, $this->lockedTag(...))
        );

        if (!$result['success']) {
            return $this->mapServiceFailure($result);
        }

        return $this->respond($result['appointment'] ?? ['id' => $result['id']]);
    }

    public function delete($id = null)
    {
        // Explicitly deny unsupported delete with JSON 405
        return $this->fail('Delete operation is not supported via this API endpoint.', 405);
    }

    protected function mapServiceFailure(array $result)
    {
        $code = $result['code'] ?? 'ERROR';
        $message = $result['message'] ?? 'Appointment scheduling error.';

        switch ($code) {
            case 'RECORD_CHANGED':
                return $this->fail('Reload the appointment before editing.', 412, 'PRECONDITION_FAILED');
            case 'FORBIDDEN':
            case 'SUBSCRIPTION_INACTIVE':
                return $this->failForbidden($message);
            case 'PATIENT_NOT_FOUND':
            case 'APPOINTMENT_NOT_FOUND':
                return $this->failNotFound($message);
            case 'SLOT_UNAVAILABLE':
            case 'ROOM_NOT_AVAILABLE':
            case 'PROVIDER_NOT_WORKING':
            case 'OUTSIDE_WORKING_HOURS':
            case 'NON_WORKING_DAY':
            case 'PAST_APPOINTMENT_LOCKED':
            case 'AMENDMENT_CONFLICT':
                return $this->fail($message, 409, $code);
            case 'SCHEMA_NOT_READY':
                return $this->fail($message, 503, $code);
            case 'EXECUTION_ERROR':
                return $this->fail($message, 500, $code);
            case 'AMENDMENT_SCHEDULE_ONLY':
            case 'AMENDMENT_REASON_REQUIRED':
            case 'INVALID_DST_INTERVAL':
            case 'AMBIGUOUS_DST_INTERVAL':
            case 'CROSS_MIDNIGHT':
            case 'INVALID_DATE':
            case 'INVALID_TIME':
            case 'INVALID_DURATION':
            case 'INVALID_PATIENT':
            case 'INVALID_ROOM':
            case 'ROOM_REQUIRED':
            case 'INVALID_PROVIDER':
            case 'INVALID_PROCEDURE':
            case 'PROCEDURE_REQUIRES_UPCOMING':
            case 'INVALID_APPOINTMENT_TYPE':
            case 'INVALID_NOTES':
            case 'PROVIDER_REQUIRED':
            case 'CHAIR_REQUIRED':
            case 'INVALID_CHAIR':
            case 'PATIENT_IMMUTABLE':
            case 'STATUS_TRANSITION_FORBIDDEN':
                return $this->failValidationErrors([$code => $message]);
            default:
                return $this->fail($message, 400, $code);
        }
    }
}
