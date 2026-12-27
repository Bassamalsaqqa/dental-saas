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
            $can = $this->dashboardAccess($clinicId);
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
                'can_access_finance_reports' => $can('finance', 'reports'),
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

    protected function hasFinanceReportPlan(int $clinicId): bool
    {
        return (new \App\Services\PlanGuard())->canAccessFinanceReports($clinicId, true);
    }

    private function dashboardAccess(int $clinicId): \Closure
    {
        $actor = (int) ($this->getCurrentUser()->id ?? 0);
        $this->initPermissionService();
        return function (string $module, string $action) use ($actor, $clinicId): bool {
            if ($actor <= 0 || !$this->permissionService->hasPermission($actor, $module, $action)) {
                return false;
            }
            return $module !== 'finance' || $this->hasFinanceReportPlan($clinicId);
        };
    }

    private function getDashboardStatsByClinic(int $clinicId): array
    {
        $can = $this->dashboardAccess($clinicId);
        $appointments = $can('appointments', 'view');
        // Keep response keys stable. A withheld figure must not look like a measured zero.
        $patients = $can('patients', 'view') ? $this->patientModel->getPatientStatsByClinic($clinicId) : null;
        $exams = $can('examinations', 'view') ? $this->examinationModel->getExaminationStatsByClinic($clinicId) : null;
        $visits = $appointments ? $this->appointmentModel->getAppointmentStatsByClinic($clinicId) : null;
        $finance = $can('finance', 'reports') ? $this->financeModel->getFinanceStatsByClinic($clinicId) : null;
        $treatments = $can('treatments', 'view') ? $this->treatmentModel->getTreatmentStatsByClinic($clinicId) : null;

        return [
            'total_patients' => $patients['total_patients'] ?? null,
            'total_examinations' => $exams['total_examinations'] ?? null,
            'today_examinations' => $exams['today_examinations'] ?? null,
            'total_appointments' => $visits['total_appointments'] ?? null,
            'today_appointments' => $visits['today_appointments'] ?? null,
            'upcoming_appointments' => $appointments ? $this->appointmentModel->countFutureAppointmentsByClinic($clinicId) : null,
            'total_revenue' => $finance['total_revenue'] ?? null,
            'pending_payments' => $finance['pending_payments'] ?? null,
            'overdue_payments' => $finance['overdue_payments'] ?? null,
            'active_treatments' => $treatments['active_treatments'] ?? null,
            'completed_treatments' => $treatments['completed_treatments'] ?? null,
        ];
    }

    public function getStats()
    {
        $clinicId = (int) session()->get('active_clinic_id');
        if ($clinicId <= 0) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }
        $stats = $this->getDashboardStatsByClinic($clinicId);
        return $this->response->noCache()->setJSON($stats);
    }

    public function testChartData()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

        return $this->response->setJSON(['test' => 'success', 'message' => 'Chart data endpoint is working']);
    }

    public function getChartData()
    {
        try {
            $clinicId = (int) session()->get('active_clinic_id');
            if ($clinicId <= 0) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $can = $this->dashboardAccess((int) $clinicId);
            $monthlyRevenue = $can('finance', 'reports') ? $this->getMonthlyRevenueForChartByClinic($clinicId) : [];
            $treatmentTypes = $can('treatments', 'view') ? $this->getTreatmentTypesForChartByClinic($clinicId) : [];
            
            if ($monthlyRevenue === null) {
                throw new \RuntimeException('Revenue unavailable.');
            }
            $data = [
                'monthly_revenue' => $monthlyRevenue,
                'treatment_types' => $treatmentTypes,
                'success' => true
            ];
            
            return $this->response->noCache()->setJSON($data);
        } catch (\Throwable) {
            log_message('error', 'event=DASHBOARD_CHART_FAILED');
            return $this->response->noCache()->setStatusCode(503)->setJSON([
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
            
            if ($monthlyRevenue === null) {
                return null;
            }
            $revenueData = [];
            $existingData = array_column($monthlyRevenue, 'total_amount', 'month');
            for ($i = 1; $i <= 12; $i++) {
                $revenueData[] = [
                    'month' => $i,
                    'year' => $currentYear,
                    'total_amount' => array_key_exists($i, $existingData) ? $existingData[$i] : 0
                ];
            }
            return $revenueData;
        } catch (\Throwable) {
            log_message('error', 'event=DASHBOARD_REVENUE_CHART_FAILED');
            return null;
        }
    }

    private function getTreatmentTypesForChartByClinic($clinicId)
    {
        try {
            $counts = [];
            foreach ($this->treatmentModel->getTreatmentTypesStatsByClinic($clinicId) as $row) {
                $counts[strtolower($row['treatment_type'] ?? '')] ??= (int) $row['count'];
            }
            $types = ['Cleaning', 'Extraction', 'Filling', 'Crown', 'Root Canal', 'Orthodontic', 'Implant', 'Other'];
            return array_map(static fn(string $type): array => [
                'treatment_type' => $type,
                'count' => $counts[strtolower($type)] ?? 0,
            ], $types);
        } catch (\Throwable) {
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
