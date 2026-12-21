<?php

namespace App\Controllers;

use App\Models\PatientModel;
use App\Models\ExaminationModel;
use App\Models\AppointmentModel;
use App\Models\FinanceModel;
use App\Models\TreatmentModel;
use App\Services\TodayRoutingService;
use App\Services\ClinicalDocumentationQueueService;
use App\Services\AcceptedTreatmentQueueService;
use App\Services\AppointmentRecoveryQueueService;

class Dashboard extends BaseController
{
    protected $patientModel;
    protected $examinationModel;
    protected $appointmentModel;
    protected $financeModel;
    protected $treatmentModel;
    protected TodayRoutingService $todayRoutingService;

    public function __construct()
    {
        $this->patientModel = new PatientModel();
        $this->examinationModel = new ExaminationModel();
        $this->appointmentModel = new AppointmentModel();
        $this->financeModel = new FinanceModel();
        $this->treatmentModel = new TreatmentModel();
        $this->todayRoutingService = new TodayRoutingService();
    }

    public function index()
    {
        $clinicId = (int) session()->get('active_clinic_id');
        if ($clinicId <= 0) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to view the dashboard.');
        }
        
        try {
            $actorId = (int) ($this->getCurrentUser()->id ?? 0);
            $this->initPermissionService();
            $can = fn (string $module, string $action): bool => $actorId > 0
                && $this->permissionService->hasPermission($actorId, $module, $action);
            $canViewPatients = $can('patients', 'view');
            $canViewExams = $can('examinations', 'view');
            $canViewAppointments = $can('appointments', 'view');
            // BaseController has applied the clinic timezone. Keep the header, schedule
            // and new booking on the same day, even across a midnight render.
            $clinicToday = date('Y-m-d');
            $todayAppointments = $canViewAppointments
                ? $this->appointmentModel->getAppointmentsByDateByClinic($clinicId, $clinicToday)
                : [];

            if ($todayAppointments !== []) {
                $todayAppointmentIds = array_values(array_filter(array_map(
                    static fn(array $apt): int => (int) ($apt['id'] ?? 0),
                    $todayAppointments
                )));

                $canCreateExams = $can('examinations', 'create');
                $canAccessExams = $canViewExams || $canCreateExams;

                $associatedExaminations = null;
                if ($canAccessExams && $todayAppointmentIds !== []) {
                    try {
                        $associatedExaminations = $this->examinationModel->getAssociatedByAppointmentIdsForClinic((int) $clinicId, $todayAppointmentIds);
                    } catch (\Throwable $e) {
                        log_message('warning', 'DASHBOARD_ASSOCIATED_EXAMS_FAILED');
                        $associatedExaminations = null;
                    }
                }

                $encounterResolver = new \App\Services\ClinicalEncounterActionResolver();

                foreach ($todayAppointments as &$appointment) {
                    $aptId = (int) ($appointment['id'] ?? 0);
                    $appointmentExams = null;
                    if ($associatedExaminations !== null && array_key_exists($aptId, $associatedExaminations)) {
                        $appointmentExams = $associatedExaminations[$aptId];
                    }

                    $appointment['encounter_action'] = $encounterResolver->resolve(
                        (int) $clinicId,
                        $appointment,
                        $appointmentExams,
                        $canViewExams,
                        $canCreateExams,
                        'dashboard',
                        $canViewPatients
                    );
                }
                unset($appointment);
            }

            $data = [
                'title' => lang('Studio.clinicWork'),
                'pageTitle' => lang('Studio.today'),
                'clinic_today' => $clinicToday,
                'recent_patients' => $canViewPatients ? $this->getRecentPatientsByClinic($clinicId) : [],
                'upcoming_appointments' => $canViewAppointments ? $this->getUpcomingAppointmentsByClinic($clinicId) : [],
                'today_routing' => $this->todayRoutingService->build($todayAppointments),
                'can_route_appointments' => $canViewAppointments,
                'clinical_documentation_queue' => [
                    'ready_to_sign_count' => $canViewExams
                        ? $this->queueCount(fn($db) => (new ClinicalDocumentationQueueService($db))->readyToSignCount($clinicId)) : 0,
                ],
                'appointment_recovery_queue' => [
                    'count' => $canViewAppointments
                        ? $this->queueCount(fn($db) => (new AppointmentRecoveryQueueService($db))->count($clinicId)) : 0,
                ],
                'accepted_treatment_queue' => [
                    'count' => $can('treatments', 'view')
                        ? $this->queueCount(fn($db) => (new AcceptedTreatmentQueueService($db))->count($clinicId)) : 0,
                ],
                // Share the existing booking-dialog read with the visible setup step.
                'booking_context' => $can('appointments', 'create')
                    ? \App\Services\ProviderDirectoryService::bookingContextForView($clinicId)
                    : null,
            ];
        } catch (\Throwable) {
            log_message('error', 'DASHBOARD_LOAD_FAILED');
            $data = [
                'title' => lang('Studio.clinicWork'),
                'pageTitle' => lang('Studio.today'),
                'dashboard_unavailable' => true,
            ];
        }
        return $this->view('dashboard/index', $data);
    }

    private function queueCount(callable $read): ?int
    {
        try {
            $db = \Config\Database::connect();
            $count = $read($db);
            // With DBDebug off countAllResults() returns 0 on failure and leaves resultID false.
            if ($db->resultID !== false) {
                return $count;
            }
        } catch (\Throwable) {
            // A failed badge must not hide the day's visits or the other queues.
        }
        log_message('error', 'DASHBOARD_QUEUE_FAILED');
        return null;
    }

    private function getDashboardStatsByClinic($clinicId)
    {
        $patientStats = $this->patientModel->getPatientStatsByClinic($clinicId);
        $examinationStats = $this->examinationModel->getExaminationStatsByClinic($clinicId);
        $appointmentStats = $this->appointmentModel->getAppointmentStatsByClinic($clinicId);
        $financeStats = $this->financeModel->getFinanceStatsByClinic($clinicId);
        $treatmentStats = $this->treatmentModel->getTreatmentStatsByClinic($clinicId);

        return [
            'total_patients' => $patientStats['total_patients'] ?? 0,
            'total_examinations' => $examinationStats['total_examinations'] ?? 0,
            'today_examinations' => $examinationStats['today_examinations'] ?? 0,
            'total_appointments' => $appointmentStats['total_appointments'] ?? 0,
            'today_appointments' => $appointmentStats['today_appointments'] ?? 0,
            'upcoming_appointments' => $this->appointmentModel->countFutureAppointmentsByClinic($clinicId),
            'total_revenue' => $financeStats['total_revenue'] ?? 0,
            'pending_payments' => $financeStats['pending_payments'] ?? 0,
            'overdue_payments' => $financeStats['overdue_payments'] ?? 0,
            'active_treatments' => $treatmentStats['active_treatments'] ?? 0,
            'completed_treatments' => $treatmentStats['completed_treatments'] ?? 0
        ];
    }

    public function getStats()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }
        $stats = $this->getDashboardStatsByClinic($clinicId);
        return $this->response->setJSON($stats);
    }

    public function testChartData()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        return $this->response->setJSON(['test' => 'success', 'message' => 'Chart data endpoint is working']);
    }

    public function getChartData()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $monthlyRevenue = $this->getMonthlyRevenueForChartByClinic($clinicId);
            $treatmentTypes = $this->getTreatmentTypesForChartByClinic($clinicId);
            
            $data = [
                'monthly_revenue' => $monthlyRevenue,
                'treatment_types' => $treatmentTypes,
                'success' => true
            ];
            
            return $this->response->setJSON($data);
        } catch (\Exception) {
            log_message('error', 'event=DASHBOARD_CHART_FAILED');
            return $this->response->setJSON([
                'error' => lang('Studio.dashboardChartUnavailable'),
                'message' => lang('Studio.dashboardChartRetry'),
                'success' => false
            ]);
        }
    }

    private function getMonthlyRevenueForChartByClinic($clinicId)
    {
        try {
            $currentYear = date('Y');
            $monthlyRevenue = $this->financeModel->getMonthlyRevenueByClinic($clinicId, $currentYear);
            
            $revenueData = [];
            $existingData = [];
            
            foreach ($monthlyRevenue as $data) {
                $existingData[(int)$data['month']] = (float)$data['total_amount'];
            }
            
            for ($i = 1; $i <= 12; $i++) {
                $revenueData[] = [
                    'month' => $i,
                    'year' => $currentYear,
                    'total_amount' => $existingData[$i] ?? 0
                ];
            }
            
            return $revenueData;
        } catch (\Exception) {
            log_message('error', 'event=DASHBOARD_REVENUE_CHART_FAILED');
            return [];
        }
    }

    private function getTreatmentTypesForChartByClinic($clinicId)
    {
        try {
            $treatmentTypes = $this->treatmentModel->getTreatmentTypesStatsByClinic($clinicId);
            
            $chartData = [];
            $defaultTypes = ['Cleaning', 'Extraction', 'Filling', 'Crown', 'Root Canal', 'Orthodontic', 'Implant', 'Other'];
            
            foreach ($defaultTypes as $type) {
                $found = false;
                foreach ($treatmentTypes as $treatment) {
                    if (strtolower($treatment['treatment_type'] ?? '') === strtolower($type)) {
                        $chartData[] = [
                            'treatment_type' => $type,
                            'count' => (int)$treatment['count']
                        ];
                        $found = true;
                        break;
                    }
                }
                
                if (!$found) {
                    $chartData[] = [
                        'treatment_type' => $type,
                        'count' => 0
                    ];
                }
            }
            
            return $chartData;
        } catch (\Exception) {
            log_message('error', 'event=DASHBOARD_TREATMENT_CHART_FAILED');
            return [];
        }
    }

    private function getRecentPatientsByClinic($clinicId): ?array
    {
        try {
            return $this->patientModel->select('id, patient_id, first_name, last_name')
                ->where('clinic_id', $clinicId)->orderBy('created_at', 'DESC')->findAll(4);
        } catch (\Throwable) {
            log_message('error', 'DASHBOARD_RECENT_PATIENTS_FAILED');
            return null;
        }
    }

    private function getUpcomingAppointmentsByClinic($clinicId): ?array
    {
        try {
            return $this->appointmentModel->getFutureAppointmentsByClinic($clinicId, 5);
        } catch (\Throwable) {
            log_message('error', 'DASHBOARD_UPCOMING_APPOINTMENTS_FAILED');
            return null;
        }
    }
}
