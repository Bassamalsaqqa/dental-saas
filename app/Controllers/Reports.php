<?php

namespace App\Controllers;

use App\Models\PatientModel;
use App\Models\ExaminationModel;
use App\Models\AppointmentModel;
use App\Models\TreatmentModel;
use App\Services\PlanGuard;
use App\Services\FinanceCashReadService;

class Reports extends BaseController
{
    private const ALLOWED_REPORT_TYPES = ['overview', 'patients', 'examinations', 'appointments', 'treatments'];
    private const ALLOWED_DATE_RANGES = ['7', '30', '90', '365'];
    private const ALLOWED_EXPORT_FORMATS = ['pdf', 'excel', 'csv'];
    private const ALLOWED_DATE_MODES = ['relative', 'custom'];
    private const ALLOWED_COMPARE_MODES = ['none', 'previous_period'];
    private const ALLOWED_FINANCE_TRANSACTION_TYPES = ['payment', 'refund', 'expense', 'void', 'provider_payout'];
    private const ALLOWED_FINANCE_PAYMENT_METHODS = ['cash', 'card', 'bank_transfer', 'check', 'insurance', 'other'];
    private const ALLOWED_FINANCE_PAYMENT_STATUSES = ['paid', 'pending', 'partial', 'overdue', 'cancelled'];
    private const ALLOWED_APPOINTMENT_STATUSES = [
        'scheduled',
        'confirmed',
        'arrived',
        'ready',
        'in_chair',
        'checkout',
        'completed',
        'cancelled',
        'no_show',
        'pending',
    ];
    private const ALLOWED_TREATMENT_STATUSES = ['active', 'planned', 'in_progress', 'completed', 'cancelled', 'on_hold'];

    protected $patientModel;
    protected $examinationModel;
    protected $appointmentModel;
    protected $treatmentModel;
    protected $storageService;
    protected $db;
    protected PlanGuard $planGuard;

    public function __construct()
    {
        $this->db = db_connect();
        $this->patientModel = new PatientModel();
        $this->examinationModel = new ExaminationModel();
        $this->appointmentModel = new AppointmentModel();
        $this->treatmentModel = new TreatmentModel();
        $this->storageService = new \App\Services\StorageService();
        $this->planGuard = new PlanGuard();
    }

    private function canAccessFinanceReports(int $clinicId): bool
    {
        return $this->planGuard->isFeatureEnabled($clinicId, 'finance_reports.enabled', false)
            || $this->planGuard->isFeatureEnabled($clinicId, 'reports', false);
    }

    private function requireTenantClinicId()
    {
        $clinicId = session()->get('active_clinic_id');
        return !empty($clinicId) ? (int) $clinicId : null;
    }

    private function sanitizeReportType(?string $value): string
    {
        $value = (string) ($value ?? 'overview');
        return in_array($value, self::ALLOWED_REPORT_TYPES, true) ? $value : 'overview';
    }

    private function redirectLegacyFinanceReport()
    {
        $clinicId = $this->requireTenantClinicId();
        if ($clinicId !== null && !$this->canAccessFinanceReports($clinicId)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Access Denied: Finance reports are not available in the current plan.');
        }

        $customFrom = $this->sanitizeDateInput($this->request->getGet('custom_from'));
        $customTo = $this->sanitizeDateInput($this->request->getGet('custom_to'));
        $startDate = $this->sanitizeDateInput($this->request->getGet('start_date'));
        $endDate = $this->sanitizeDateInput($this->request->getGet('end_date'));
        $dateMode = $this->sanitizeDateMode($this->request->getGet('date_mode'));
        $dateRange = $this->sanitizeDateRange($this->request->getGet('date_range'));

        if ($dateMode === 'custom' && $customFrom && $customTo) {
            if ($customFrom > $customTo) {
                [$customFrom, $customTo] = [$customTo, $customFrom];
            }
            $startDate = $customFrom;
            $endDate = $customTo;
        }

        if (!$startDate || !$endDate) {
            [$startDate, $endDate] = $this->getReportWindow($dateRange);
        }

        return redirect()->to(base_url('finance/reports?' . http_build_query([
            'start_date' => $startDate,
            'end_date' => $endDate,
        ])));
    }

    private function sanitizeDateRange(?string $value): string
    {
        $value = (string) ($value ?? '30');
        return in_array($value, self::ALLOWED_DATE_RANGES, true) ? $value : '30';
    }

    private function sanitizeExportFormat(?string $value): string
    {
        $value = strtolower((string) ($value ?? 'csv'));
        return in_array($value, self::ALLOWED_EXPORT_FORMATS, true) ? $value : 'csv';
    }

    private function sanitizeDateMode(?string $value): string
    {
        $value = strtolower((string) ($value ?? 'relative'));
        return in_array($value, self::ALLOWED_DATE_MODES, true) ? $value : 'relative';
    }

    private function sanitizeDateInput(?string $value): ?string
    {
        return $this->normalizeDateOnly($value);
    }

    private function sanitizeCompareMode(?string $value): string
    {
        $value = strtolower((string) ($value ?? 'none'));
        return in_array($value, self::ALLOWED_COMPARE_MODES, true) ? $value : 'none';
    }

    private function sanitizeTokenFilter(?string $value, array $allowed = []): string
    {
        $value = strtolower(trim((string) ($value ?? '')));
        if ($value === '') {
            return '';
        }
        if (preg_match('/^[a-z0-9_\- ]+$/', $value) !== 1) {
            return '';
        }
        if (!empty($allowed) && !in_array($value, $allowed, true)) {
            return '';
        }
        return $value;
    }

    private function getReportWindow(string $dateRange): array
    {
        $days = (int) $dateRange;
        $end = date('Y-m-d');
        $start = date('Y-m-d', strtotime("-{$days} days"));
        return [$start, $end];
    }

    private function getPreviousPeriodWindow(string $startDate, string $endDate): array
    {
        $startTs = strtotime($startDate . ' 00:00:00');
        $endTs = strtotime($endDate . ' 00:00:00');
        $days = (int) floor(($endTs - $startTs) / 86400) + 1;
        $prevEnd = date('Y-m-d', strtotime($startDate . ' -1 day'));
        $prevStart = date('Y-m-d', strtotime($prevEnd . ' -' . max(0, $days - 1) . ' days'));
        return [$prevStart, $prevEnd];
    }

    private function parseReportFilters(string $source = 'get'): array
    {
        $input = strtolower($source) === 'post' ? 'getPost' : 'getGet';
        $clinicId = $this->requireTenantClinicId();
        $reportType = $this->sanitizeReportType($this->request->{$input}('report_type') ?? $this->request->{$input}('type'));
        $dateRange = $this->sanitizeDateRange($this->request->{$input}('date_range'));
        $dateMode = $this->sanitizeDateMode($this->request->{$input}('date_mode'));
        $compareMode = $this->sanitizeCompareMode($this->request->{$input}('compare_mode'));
        $customFrom = $this->sanitizeDateInput($this->request->{$input}('custom_from'));
        $customTo = $this->sanitizeDateInput($this->request->{$input}('custom_to'));
        $patientIdRaw = (int) ($this->request->{$input}('patient_id') ?? 0);
        $transactionType = $this->sanitizeTokenFilter($this->request->{$input}('transaction_type'), self::ALLOWED_FINANCE_TRANSACTION_TYPES);
        $paymentMethod = $this->sanitizeTokenFilter($this->request->{$input}('payment_method'), self::ALLOWED_FINANCE_PAYMENT_METHODS);
        $paymentStatus = $this->sanitizeTokenFilter($this->request->{$input}('payment_status'), self::ALLOWED_FINANCE_PAYMENT_STATUSES);
        $examinationType = $this->sanitizeTokenFilter($this->request->{$input}('examination_type'));
        $appointmentStatus = $this->sanitizeTokenFilter($this->request->{$input}('appointment_status'), self::ALLOWED_APPOINTMENT_STATUSES);
        $appointmentType = $this->sanitizeTokenFilter($this->request->{$input}('appointment_type'));
        $treatmentStatus = $this->sanitizeTokenFilter($this->request->{$input}('treatment_status'), self::ALLOWED_TREATMENT_STATUSES);
        $treatmentType = $this->sanitizeTokenFilter($this->request->{$input}('treatment_type'));
        $patientId = null;

        if ($clinicId && $patientIdRaw !== 0) {
            $patientExists = $this->patientModel
                ->where('clinic_id', (int) $clinicId)
                ->where('id', $patientIdRaw)
                ->first();
            $patientId = $patientExists ? $patientIdRaw : -1;
        }

        if ($dateMode === 'custom') {
            if (!$customFrom || !$customTo) {
                $dateMode = 'relative';
            } elseif ($customFrom > $customTo) {
                [$customFrom, $customTo] = [$customTo, $customFrom];
            }
        }

        if ($dateMode === 'custom' && $customFrom && $customTo) {
            [$startDate, $endDate] = [$customFrom, $customTo];
        } else {
            [$startDate, $endDate] = $this->getReportWindow($dateRange);
            $dateMode = 'relative';
        }

        [$compareStartDate, $compareEndDate] = [null, null];
        if ($compareMode === 'previous_period') {
            [$compareStartDate, $compareEndDate] = $this->getPreviousPeriodWindow($startDate, $endDate);
        }

        return [
            'report_type' => $reportType,
            'date_mode' => $dateMode,
            'compare_mode' => $compareMode,
            'date_range' => $dateRange,
            'custom_from' => $customFrom,
            'custom_to' => $customTo,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'compare_start_date' => $compareStartDate,
            'compare_end_date' => $compareEndDate,
            'patient_id' => $patientId,
            'transaction_type' => $transactionType,
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus,
            'examination_type' => $examinationType,
            'appointment_status' => $appointmentStatus,
            'appointment_type' => $appointmentType,
            'treatment_status' => $treatmentStatus,
            'treatment_type' => $treatmentType,
            'period_label' => $dateMode === 'custom'
                ? lang('TenantMisc.customPeriodLabel', ['from' => $startDate, 'to' => $endDate])
                : lang('TenantMisc.relativePeriodLabel', ['days' => $dateRange, 'from' => $startDate, 'to' => $endDate]),
        ];
    }

    private function makeDetailTable(string $id, string $title, array $columns): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'columns' => $columns,
            'rows' => [],
        ];
    }

    private function localizeFinanceTransactionType(string $type): string
    {
        return match ($type) {
            'payment' => lang('TenantMisc.payment'),
            'expense' => lang('TenantMisc.expense'),
            'refund' => lang('TenantMisc.refund'),
            'void' => lang('TenantMisc.void'),
            'provider_payout' => lang('TenantMisc.providerPayoutCash'),
            default => $type !== '' ? ucfirst(str_replace('_', ' ', $type)) : lang('TenantMisc.unknown'),
        };
    }

    private function localizeFinancePaymentMethod(string $method): string
    {
        return match ($method) {
            'cash' => lang('TenantMisc.cash'),
            'card' => lang('TenantMisc.card'),
            'bank_transfer' => lang('TenantMisc.bankTransfer'),
            'check' => lang('TenantMisc.check'),
            'insurance' => lang('TenantMisc.insurance'),
            'other' => lang('TenantMisc.other'),
            '', null => '',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    private function localizeFinanceSourceLabel(string $sourceLabel, string $eventSource): string
    {
        return match ($eventSource) {
            'direct_transaction' => lang('TenantMisc.directTransaction'),
            'invoice_settlement' => lang('TenantMisc.invoiceSettlement'),
            'provider_payout' => lang('TenantMisc.providerPayoutCash'),
            default => $sourceLabel !== '' ? $sourceLabel : ucfirst(str_replace('_', ' ', $eventSource)),
        };
    }

    private function localizeAgingBucket(string $bucket): string
    {
        return match ($bucket) {
            'current' => lang('TenantMisc.current'),
            'days_1_30' => lang('TenantMisc.days1to30'),
            'days_31_60' => lang('TenantMisc.days31to60'),
            'days_61_90' => lang('TenantMisc.days61to90'),
            'days_91_plus' => lang('TenantMisc.days91Plus'),
            default => $bucket !== '' ? strtoupper(str_replace('_', ' ', $bucket)) : lang('TenantMisc.unknown'),
        };
    }

    private function buildDetailTables(string $reportType): array
    {
        switch ($reportType) {
            case 'overview':
                return [
                    $this->makeDetailTable('overview_finance_transactions', lang('Finance.moneyReceived'), [
                        ['key' => 'month_label', 'label' => lang('TenantMisc.month')],
                        ['key' => 'transaction_id', 'label' => lang('TenantMisc.transaction')],
                        ['key' => 'patient_id', 'label' => lang('TenantMisc.patient')],
                        ['key' => 'payment_method', 'label' => lang('TenantMisc.paymentMethodFinance')],
                        ['key' => 'payment_status', 'label' => lang('TenantMisc.status')],
                        ['key' => 'total_amount', 'label' => lang('TenantMisc.totalAmount')],
                        ['key' => 'report_date', 'label' => lang('TenantMisc.reportDate')],
                        ['key' => 'created_at', 'label' => lang('TenantMisc.created')],
                    ]),
                    $this->makeDetailTable('overview_examinations', lang('TenantMisc.overviewExaminations'), [
                        ['key' => 'examination_type', 'label' => lang('TenantMisc.type')],
                        ['key' => 'patient_id', 'label' => lang('TenantMisc.patient')],
                        ['key' => 'examination_date', 'label' => lang('TenantMisc.date')],
                        ['key' => 'notes', 'label' => lang('TenantMisc.notes')],
                    ]),
                    $this->makeDetailTable('overview_appointments', lang('TenantMisc.overviewAppointments'), [
                        ['key' => 'status', 'label' => lang('TenantMisc.status')],
                        ['key' => 'appointment_type', 'label' => lang('TenantMisc.type')],
                        ['key' => 'patient_id', 'label' => lang('TenantMisc.patient')],
                        ['key' => 'appointment_date', 'label' => lang('TenantMisc.date')],
                        ['key' => 'notes', 'label' => lang('TenantMisc.notes')],
                    ]),
                ];
            case 'patients':
                return [
                    $this->makeDetailTable('patients', lang('TenantMisc.patientsIncluded'), [
                        ['key' => 'patient_id', 'label' => lang('TenantMisc.patientId')],
                        ['key' => 'full_name', 'label' => lang('TenantMisc.name')],
                        ['key' => 'phone', 'label' => lang('TenantMisc.phone')],
                        ['key' => 'email', 'label' => lang('TenantMisc.email')],
                        ['key' => 'created_at', 'label' => lang('TenantMisc.created')],
                    ]),
                ];
            case 'examinations':
                return [
                    $this->makeDetailTable('examinations', lang('TenantMisc.examinationsIncluded'), [
                        ['key' => 'id', 'label' => lang('TenantMisc.id')],
                        ['key' => 'patient_id', 'label' => lang('TenantMisc.patient')],
                        ['key' => 'examination_type', 'label' => lang('TenantMisc.type')],
                        ['key' => 'examination_date', 'label' => lang('TenantMisc.date')],
                        ['key' => 'notes', 'label' => lang('TenantMisc.notes')],
                    ]),
                ];
            case 'appointments':
                return [
                    $this->makeDetailTable('appointments', lang('TenantMisc.appointmentsIncluded'), [
                        ['key' => 'id', 'label' => lang('TenantMisc.id')],
                        ['key' => 'patient_id', 'label' => lang('TenantMisc.patient')],
                        ['key' => 'appointment_date', 'label' => lang('TenantMisc.date')],
                        ['key' => 'appointment_type', 'label' => lang('TenantMisc.type')],
                        ['key' => 'status', 'label' => lang('TenantMisc.status')],
                    ]),
                ];
            case 'treatments':
                return [
                    $this->makeDetailTable('treatments', lang('TenantMisc.treatmentsIncluded'), [
                        ['key' => 'id', 'label' => lang('TenantMisc.id')],
                        ['key' => 'patient_id', 'label' => lang('TenantMisc.patient')],
                        ['key' => 'treatment_type', 'label' => lang('TenantMisc.type')],
                        ['key' => 'start_date', 'label' => lang('TenantMisc.start')],
                        ['key' => 'status', 'label' => lang('TenantMisc.status')],
                    ]),
                ];
            default:
                return [];
        }
    }

    private function buildReportDataByType(string $reportType, string $startDate, string $endDate, ?array $compareWindow = null, array $filters = []): array
    {
        switch ($reportType) {
            case 'patients':
                return $this->getPatientReports($startDate, $endDate, $filters);
            case 'examinations':
                return $this->getExaminationReports($startDate, $endDate, $filters);
            case 'appointments':
                return $this->getAppointmentReports($startDate, $endDate, $filters);
            case 'treatments':
                return $this->getTreatmentReports($startDate, $endDate, $filters);
            case 'overview':
            default:
                return $this->getOverviewReports($startDate, $endDate, $compareWindow);
        }
    }

    private function detailQuery(string $type, array $filters): \CodeIgniter\Database\BaseBuilder
    {
        $clinic = (int) $this->requireTenantClinicId();
        $start = $filters['start_date'];
        $end = $filters['end_date'];
        // Overview aggregates and details use the same clinic-wide period.
        if ($filters['report_type'] === 'overview') {
            $filters = [];
        }
        if ($type === 'finance_transactions') {
            return (new FinanceCashReadService($this->db))->receiptKeys($clinic, $start, $end)
                ->select("receipts.*, DATE_FORMAT(report_date,'%b %Y') AS month_label", false);
        }
        if ($type === 'appointments') {
            return $this->appointmentReportQuery($start, $end, $filters);
        }
        [$model, $date] = match ($type) {
            'patients' => [$this->patientModel, 'created_at'],
            'examinations' => [$this->examinationModel, 'examination_date'],
            'treatments' => [$this->treatmentModel, 'start_date'],
        };
        $query = (clone $model->builder())->where('clinic_id', $clinic)
            ->where($date . ' >=', $start)
            ->where($date . ' <=', $type === 'patients' ? $end . ' 23:59:59' : $end);
        if (!empty($filters['patient_id'])) {
            $query->where($type === 'patients' ? 'id' : 'patient_id', $filters['patient_id']);
        }
        if ($type === 'patients') {
            $query->select("patients.*, TRIM(CONCAT_WS(' ',first_name,last_name)) AS full_name", false);
        } elseif ($type === 'examinations') {
            $query->select('examinations.*, examination_notes AS notes');
            if (!empty($filters['examination_type'])) {
                $query->where('examination_type', $filters['examination_type']);
            }
        } else {
            foreach (['treatment_type'=>'treatment_type', 'treatment_status'=>'status'] as $filter => $column) {
                if (!empty($filters[$filter])) {
                    $query->where($column, $filters[$filter]);
                }
            }
        }
        return $query;
    }

    private function detailPage(array $table, array $filters, int $page = 1, int $perPage = 100,
        string $search = '', string $drill = '', string $sortBy = '', string $sortDir = 'asc'): array
    {
        $type = preg_replace('/^overview_/', '', $table['id']);
        $cash = $type === 'finance_transactions';
        $clinic = (int) $this->requireTenantClinicId();
        $columns = array_column($table['columns'], 'key');
        $sortBy = in_array($sortBy, $columns, true) ? $sortBy : '';
        $sortDir = $sortDir === 'desc' ? 'desc' : 'asc';
        $perPage = max(10, min(200, $perPage));
        $query = $this->db->newQuery()->fromSubquery($this->detailQuery($type, $filters), 'r');
        $fields = [];
        foreach ($columns as $column) {
            $fields[$column] = 'r.' . $column;
        }
        if ($type !== 'patients') {
            $query->join('patients p', 'p.id=r.patient_id AND p.clinic_id=' . $clinic, 'left');
            $fields['patient_id'] = "COALESCE(NULLIF(TRIM(CONCAT_WS(' ',p.first_name,p.last_name)),''),r.patient_id)";
        }
        $drillColumn = match ($table['id']) {
            'overview_finance_transactions' => 'r.month_label',
            'overview_examinations' => 'r.examination_type',
            'overview_appointments' => 'r.status',
            default => null,
        };
        if ($drillColumn && trim($drill) !== '') {
            $query->where($drillColumn, trim($drill));
            $drill = '';
        }
        foreach ([trim($search), trim($drill)] as $term) {
            if ($term === '') {
                continue;
            }
            $query->groupStart();
            foreach ($fields as $field) {
                $query->orLike(new \CodeIgniter\Database\RawSql($field), $term);
            }
            $query->groupEnd();
        }
        $total = (clone $query)->countAllResults();
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        if ($sortBy !== '') {
            $query->orderBy($fields[$sortBy], $sortDir, false);
        } else {
            $query->orderBy('r.' . match ($type) {
                'patients'=>'created_at', 'examinations'=>'examination_date', 'appointments'=>'appointment_date',
                'treatments'=>'start_date', 'finance_transactions'=>'report_date',
            }, 'DESC');
        }
        if ($cash) {
            $query->orderBy('r.source_rank');
        }
        $query->orderBy('r.id', 'DESC');
        foreach ($fields as $key => $field) {
            $query->select($field . ' AS ' . $key, false);
        }
        if (!isset($fields['id'])) {
            $query->select('r.id');
        }
        if ($cash) {
            $query->select('r.source_rank');
        }
        $rows = $query->limit($perPage, $offset)->get()->getResultArray();
        if ($cash && $rows) {
            $service = new FinanceCashReadService($this->db);
            $ledger = $service->ledger($clinic, $filters['start_date'], $filters['end_date'], null, $rows);
            $events = [];
            foreach ($service::filterEvents($ledger['rows'], '', 'in') as $event) {
                $rank = $event['event_source'] === 'direct_transaction' ? 0 : 1;
                $events[$rank][$event['id']] = $event;
            }
            foreach ($rows as &$row) {
                $event = $events[$row['source_rank']][$row['id']] ?? throw new \RuntimeException('Receipt changed');
                $row['total_amount'] = $event['signed_amount_base'];
                foreach (['currency', 'base_currency', 'amount_original', 'exchange_rate', 'event_source'] as $key) {
                    $row[$key] = $event[$key];
                }
            }
            unset($row);
        }
        return [
            'rows' => $rows,
            'pagination' => ['page'=>$page, 'per_page'=>$perPage, 'total_rows'=>$total, 'last_page'=>$last,
                'from'=>$total ? $offset + 1 : 0, 'to'=>min($offset + $perPage, $total)],
            'sorting' => ['sort_by'=>$sortBy, 'sort_dir'=>$sortDir],
        ];
    }

    private function firstPages(array $filters): array
    {
        $tables = $this->buildDetailTables($filters['report_type']);
        foreach ($tables as &$table) {
            $page = $this->detailPage($table, $filters);
            $table['rows'] = $page['rows'];
            $table['row_count'] = $page['pagination']['total_rows'];
        }
        return $tables;
    }

    private function html(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function csvCell($value): string
    {
        $text = (string) ($value ?? '');
        // Prevent spreadsheet formula injection when exported CSV is opened in Excel/Sheets.
        if ($text !== '' && preg_match('/^[=\-+@]/', $text) === 1) {
            $text = "'" . $text;
        }
        return $text;
    }

    private function csvLine(array $cells): string
    {
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, array_map(fn($cell) => $this->csvCell($cell), $cells));
        rewind($fp);
        $line = stream_get_contents($fp) ?: '';
        fclose($fp);
        return $line;
    }

    public function index()
    {
        try {
            // Check if user is logged in
            if (!$this->isLoggedIn()) {
                return redirect()->to('/auth/login');
            }

            $requestedReportType = strtolower((string) ($this->request->getGet('report_type') ?? $this->request->getGet('type') ?? 'overview'));
            if ($requestedReportType === 'finance') {
                return $this->redirectLegacyFinanceReport();
            }

            $clinicId = $this->requireTenantClinicId();
            if (!$clinicId) {
                return redirect()->to('/clinic/select')->with('error', lang('TenantMisc.selectClinicToViewReports'));
            }

            $filters = $this->parseReportFilters('get');
            $dateRange = $filters['date_range'];
            $reportType = $filters['report_type'];
            $data = [
                'title' => lang('TenantMisc.reportsAnalyticsTitle'),
                'loadSelect2' => true,
                'date_range' => $dateRange,
                'report_type' => $reportType,
                'filters' => $filters,
                'report_patients' => $this->patientModel
                    ->select('id, patient_id AS patient_number, first_name, last_name, phone')
                    ->where('clinic_id', $clinicId)
                    ->orderBy('first_name', 'ASC')
                    ->orderBy('last_name', 'ASC')
                    ->findAll(300),
            ];

            $startDate = $filters['start_date'];
            $endDate = $filters['end_date'];
            $compareWindow = ($filters['compare_mode'] ?? 'none') === 'previous_period'
                ? ['start_date' => $filters['compare_start_date'], 'end_date' => $filters['compare_end_date']]
                : null;

            $data['reports'] = $this->buildReportDataByType($reportType, $startDate, $endDate, $compareWindow, $filters);

            $data['detail_tables'] = $this->firstPages($filters);


            return $this->view('reports/index', $data);
        } catch (\Exception $e) {
            // Log the error and show a simplified reports page
            log_message('error', 'Reports error: ' . $e->getMessage());
            
            $data = [
                'title' => lang('TenantMisc.reportsAnalyticsTitle'),
                'loadSelect2' => true,
                'date_range' => '30',
                'report_type' => $requestedReportType === 'finance' ? 'overview' : $this->sanitizeReportType($requestedReportType),
                'reports' => $this->getBasicReports(),
                'filters' => [
                    'report_type' => $requestedReportType === 'finance' ? 'overview' : $this->sanitizeReportType($requestedReportType),
                    'date_mode' => 'relative',
                    'compare_mode' => 'none',
                    'date_range' => '30',
                    'custom_from' => null,
                    'custom_to' => null,
                    'start_date' => date('Y-m-d', strtotime('-30 days')),
                    'end_date' => date('Y-m-d'),
                    'compare_start_date' => null,
                    'compare_end_date' => null,
                    'period_label' => lang('TenantMisc.relativePeriodLabel', [
                        'days' => 30,
                        'from' => date('Y-m-d', strtotime('-30 days')),
                        'to' => date('Y-m-d'),
                    ]),
                ],
                'detail_tables' => [],
                'report_patients' => [],
            ];

            return $this->view('reports/index', $data);
        }
    }

    public function getChartData()
    {
        try {
            $clinicId = $this->requireTenantClinicId();
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $filters = $this->parseReportFilters('get');
            $reportType = $filters['report_type'];
            $startDate = $filters['start_date'];
            $endDate = $filters['end_date'];
            $compareWindow = ($filters['compare_mode'] ?? 'none') === 'previous_period'
                ? ['start_date' => $filters['compare_start_date'], 'end_date' => $filters['compare_end_date']]
                : null;
            $data = $this->buildReportDataByType($reportType, $startDate, $endDate, $compareWindow, $filters);
            
            $data['_detail_tables'] = $this->buildDetailTables($reportType);
            foreach ($data['_detail_tables'] as $index => $table) {
                $type = preg_replace('/^overview_/', '', $table['id']);
                $data['_detail_tables'][$index]['row_count'] = $this->detailQuery($type, $filters)->countAllResults();
            }
            $data['_filters'] = $filters;
            return $this->response->setJSON($data);
        } catch (\Exception $e) {
            log_message('error', 'Chart data error: ' . $e->getMessage());
            return $this->response->setJSON(['error' => lang('TenantMisc.failedFetchChartData')]);
        }
    }

    public function getDetailData()
    {
        try {
            $clinicId = $this->requireTenantClinicId();
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $filters = $this->parseReportFilters('get');
            $reportType = $filters['report_type'];
            $startDate = $filters['start_date'];
            $endDate = $filters['end_date'];
            $tableId = trim((string) $this->request->getGet('table_id'));
            $page = max(1, (int) ($this->request->getGet('page') ?? 1));
            $perPage = (int) ($this->request->getGet('per_page') ?? 100);
            $search = (string) ($this->request->getGet('q') ?? '');
            $sortBy = trim((string) ($this->request->getGet('sort_by') ?? ''));
            $sortDir = strtolower((string) ($this->request->getGet('sort_dir') ?? 'asc'));
            $drillTable = trim((string) ($this->request->getGet('drill_table') ?? ''));
            $drillQuery = (string) ($this->request->getGet('drill_query') ?? '');

            $detailTables = $this->buildDetailTables($reportType);

            $table = null;
            foreach ($detailTables as $candidate) {
                if (($candidate['id'] ?? '') === $tableId) {
                    $table = $candidate;
                    break;
                }
            }

            if ($table === null) {
                return $this->response->setStatusCode(404)->setJSON(['error' => 'DETAIL_TABLE_NOT_FOUND']);
            }

            $appliedDrillQuery = ($drillTable !== '' && $drillTable === $tableId) ? $drillQuery : '';
            $paged = $this->detailPage($table, $filters, $page, $perPage, $search, $appliedDrillQuery, $sortBy, $sortDir);

            return $this->response->setJSON([
                'table' => [
                    'id' => $table['id'],
                    'title' => $table['title'],
                    'columns' => $table['columns'] ?? [],
                ],
                'rows' => $paged['rows'],
                'pagination' => $paged['pagination'],
                'filters' => $filters,
                'search' => $search,
                'sorting' => $paged['sorting'],
                'drill' => [
                    'table' => $drillTable,
                    'query' => $appliedDrillQuery,
                ],
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Reports detail-data error: ' . $e->getMessage());
            return $this->response->setStatusCode(500)->setJSON(['error' => 'REPORT_DETAIL_FETCH_FAILED']);
        }
    }

    public function export()
    {
        try {
            if (strtoupper($this->request->getMethod()) !== 'POST') {
                return $this->response->setStatusCode(405)->setJSON([
                    'error' => 'EXPORT_REQUIRES_POST',
                ]);
            }

            $clinicId = $this->requireTenantClinicId();
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            $filters = $this->parseReportFilters('post');
            $format = $this->sanitizeExportFormat($this->request->getPost('format'));
            $reportType = $filters['report_type'];
            $dateRange = $filters['date_range'];
            $startDate = $filters['start_date'];
            $endDate = $filters['end_date'];
            $data = [
                'title' => lang('TenantMisc.exportReportTitle'),
                'report_type' => $reportType,
                'date_range' => $dateRange,
                'date_mode' => $filters['date_mode'],
                'start_date' => $startDate,
                'end_date' => $endDate,
            ];

            $compareWindow = ($filters['compare_mode'] ?? 'none') === 'previous_period'
                ? ['start_date' => $filters['compare_start_date'], 'end_date' => $filters['compare_end_date']]
                : null;
            $data['reports'] = $reportType === 'overview'
                ? $this->getOverviewReports($startDate, $endDate, $compareWindow) : [];

            // Exports use the entire filtered period, independent of browser pagination.
            if ($reportType !== 'overview') {
                $data['reports'][$reportType] = $this->detailQuery($reportType, $filters)
                    ->orderBy('id', 'DESC')->get()->getResultArray();
            }

            if ($format === 'pdf') {
                $attachment = $this->generatePDF($data);
            } elseif ($format === 'excel') {
                $attachment = $this->generateExcel($data);
            } else {
                $attachment = $this->generateCSV($data);
            }

            return redirect()->to(base_url('file/download/' . $attachment['id']));
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            throw $e;
        } catch (\Exception $e) {
            log_message('error', 'Export error: ' . $e->getMessage());
            
            // Return a simple error response
            $this->response->setStatusCode(500);
            return $this->response->setJSON([
                'error' => lang('Studio.exportFailed')
            ]);
        }
    }

    public function test()
    {
        return $this->response->setJSON([
            'status' => 'success',
            'message' => 'Reports controller is working',
            'timestamp' => date('Y-m-d H:i:s')
        ]);
    }

    private function getOverviewReports($startDate, $endDate, ?array $compareWindow = null)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->getBasicReports();
        }

        $cash = new \App\Services\FinanceCashReadService($this->db);
        $receipts = $cash->receiptKeys((int) $clinicId, null, $endDate);
        $closing = (clone $receipts)->selectSum('total_amount')->get()->getRow('total_amount');
        $monthlyRevenueData = $receipts->where('report_date >=', $startDate)
            ->select("DATE_FORMAT(report_date,'%Y-%m-01') AS period, SUM(total_amount) AS total_amount", false)
            ->groupBy('period')->orderBy('period')->get()->getResultArray();
        foreach ($monthlyRevenueData as &$month) {
            $month['month'] = date('M Y', strtotime($month['period']));
            $month['total_amount'] = (float) $month['total_amount'];
            unset($month['period']);
        }
        unset($month);
        $examinationTypesData = $this->getExaminationTypesData($startDate, $endDate);
        $appointmentStatusData = $this->appointmentReportQuery($startDate, $endDate)
            ->select('status, COUNT(*) as count')->groupBy('status')->get()->getResultArray();
        $result = [
            'summary' => [
                'total_patients' => $this->patientModel->where('clinic_id', $clinicId)->countAllResults(),
                'new_patients' => $this->patientModel->where('clinic_id', $clinicId)->where('created_at >=', $startDate . ' 00:00:00')->where('created_at <=', $endDate . ' 23:59:59')->countAllResults(),
                'total_examinations' => $this->examinationModel->where('clinic_id', $clinicId)->countAllResults(),
                'examinations_this_period' => $this->examinationModel->where('clinic_id', $clinicId)->where('examination_date >=', $startDate)->where('examination_date <=', $endDate)->countAllResults(),
                'total_appointments' => $this->appointmentModel->where('clinic_id', $clinicId)->countAllResults(),
                'appointments_this_period' => array_sum(array_column($appointmentStatusData, 'count')),
                'total_revenue' => round((float) $closing, 2),
                'revenue_this_period' => round(array_sum(array_column($monthlyRevenueData, 'total_amount')), 2),
            ],
            'charts' => [
                'monthly_patients' => $this->getMonthlyPatientsData($startDate, $endDate),
                'monthly_revenue' => $monthlyRevenueData,
                'examination_types' => $examinationTypesData,
                'appointment_status' => $appointmentStatusData,
            ],
        ];

        if ($compareWindow && !empty($compareWindow['start_date']) && !empty($compareWindow['end_date'])) {
            $compareStart = (string) $compareWindow['start_date'];
            $compareEnd = (string) $compareWindow['end_date'];
            $compareCash = $cash->comparisonInflow((int) $clinicId, $compareStart, $compareEnd);
            $result['comparison'] = [
                'label' => $compareStart . ' to ' . $compareEnd,
                'summary' => [
                    'new_patients' => $this->patientModel->where('clinic_id', $clinicId)->where('created_at >=', $compareStart . ' 00:00:00')->where('created_at <=', $compareEnd . ' 23:59:59')->countAllResults(),
                    'examinations_this_period' => $this->examinationModel->where('clinic_id', $clinicId)->where('examination_date >=', $compareStart)->where('examination_date <=', $compareEnd)->countAllResults(),
                    'appointments_this_period' => $this->appointmentModel->scheduleBuilder((int) $clinicId, $compareStart, $compareEnd)->where('clinic_id', $clinicId)->where('appointment_date >=', $compareStart)->where('appointment_date <=', $compareEnd)->countAllResults(),
                    'revenue_this_period' => $compareCash,
                ],
            ];
        }

        return $result;
    }

    private function getPatientReports($startDate, $endDate, array $filters = [])
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return [
                'patients' => [],
                'age_groups' => [],
                'gender_distribution' => [],
                'new_vs_returning' => ['new' => 0, 'returning' => 0],
            ];
        }

        $snapshot = (new \App\Services\FinanceObligationReadService($this->db))->patientSnapshot(
            (int) $clinicId,
            $endDate,
            isset($filters['patient_id']) ? (int) $filters['patient_id'] : null
        );
        foreach ($snapshot['top'] as &$row) {
            $row['row_href'] = base_url('patient/' . (int) $row['patient_id']);
        }
        unset($row);

        return [
            'age_groups' => $this->getAgeGroupData($filters),
            'gender_distribution' => $this->getGenderDistributionData($startDate, $endDate, $filters),
            'new_vs_returning' => $this->getNewVsReturningData($startDate, $endDate, $filters),
            'financial_snapshot' => $snapshot['summary'],
            'top_balance_patients' => $snapshot['top'],
        ];
    }

    private function getExaminationReports($startDate, $endDate, array $filters = [])
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return [
                'examinations' => [],
                'examination_types' => [],
                'monthly_examinations' => [],
                'tooth_conditions' => [],
            ];
        }

        return [
            'examination_types' => $this->getExaminationTypesData($startDate, $endDate, $filters),
            'monthly_examinations' => $this->getMonthlyExaminationsData($startDate, $endDate, $filters),
            'tooth_conditions' => $this->getToothConditionsData(),
        ];
    }

    private function getAppointmentReports($startDate, $endDate, array $filters = [])
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return [
                'appointments' => [],
                'appointment_types' => [],
                'monthly_appointments' => [],
                'status_distribution' => [],
            ];
        }

        $appointments = $this->appointmentReportQuery($startDate, $endDate, $filters);
        return [
            'appointment_types' => (clone $appointments)->select('appointment_type, COUNT(*) as count')
                ->groupBy('appointment_type')->get()->getResultArray(),
            'monthly_appointments' => $this->getMonthlyAppointmentsData($startDate, $endDate, $filters),
            'status_distribution' => $appointments->select('status, COUNT(*) as count')
                ->groupBy('status')->get()->getResultArray(),
        ];
    }

    private function buildFinanceCashLedger(int $clinicId, string $startDate, string $endDate, array $filters = []): array
    {
        $ledger = (new \App\Services\FinanceCashReadService($this->db))->ledger($clinicId, $startDate, $endDate);
        $patient = (int) ($filters['patient_id'] ?? 0);
        $type = (string) ($filters['transaction_type'] ?? '');
        $method = (string) ($filters['payment_method'] ?? '');
        $rows = [];
        foreach ($ledger['rows'] as $row) {
            if ($row['event_source'] === 'liquidity_transfer') {
                continue;
            }
            $payout = $row['event_source'] === 'provider_payout_payment';
            $event = $payout ? 'provider_payout' : $row['event_type'];
            $expenseRefund = $event === 'vendor_refund' && $type === 'expense';
            if (($patient > 0 && $row['patient_id'] !== $patient)
                || ($type !== '' && $type !== $event && !$expenseRefund)
                || ($method !== '' && $method !== $row['payment_method'])) {
                continue;
            }
            if ($payout) {
                $row['event_source'] = 'provider_payout';
            }
            $rows[] = $row + [
                'transaction_id' => $row['reference'],
                'patient_name' => $row['patient_label'],
                'counterparty_name' => $row['counterparty'],
                'transaction_type' => $event,
            ];

        }
        return $rows;
    }

    private function summarizeFinanceCashLedger(array $rows): array
    {
        $grossCollections = 0.0;
        $expenseTotal = 0.0;
        $providerPaidCash = 0.0;
        $refundCount = 0;
        $refundTotal = 0.0;
        $safeCashIn = 0.0;
        $safeCashOut = 0.0;
        $externalInflow = 0.0;
        $externalOutflow = 0.0;
        $unknownIn = $unknownOut = false;

        foreach ($rows as $row) {
            $type = (string) ($row['transaction_type'] ?? '');
            if ($row['signed_amount_base'] === null && $type !== 'adjustment') {
                if (in_array($type, ['payment', 'vendor_refund'], true)) {
                    $unknownIn = true;
                } else {
                    $unknownOut = true;
                }
            }
            $signed = floatval($row['signed_amount_base'] ?? 0);
            if ($type !== 'adjustment') {
                $externalInflow += max(0, $signed);
                $externalOutflow += max(0, -$signed);
            }
            $method = strtolower((string) ($row['payment_method'] ?? ''));

            if (in_array($type, ['payment', 'refund', 'void'], true)) {
                $grossCollections += $signed;
            }
            if (in_array($type, ['expense', 'vendor_refund'], true)) {
                $expenseTotal -= $signed;
            }
            if ($type === 'provider_payout') {
                $providerPaidCash += abs($signed);
            }
            if (in_array($type, ['refund', 'void'], true)) {
                $refundCount++;
                $refundTotal += abs($signed);
            }

            if ($method === 'cash') {
                if ($type === 'payment' && $signed > 0) {
                    $safeCashIn += $signed;
                }

                if (in_array($type, ['refund', 'void', 'expense', 'provider_payout'], true)) {
                    $safeCashOut += abs($signed);
                }
            }
        }

        $unconverted = array_filter($rows, static fn(array $r): bool => ($r['transaction_type'] ?? '') === 'provider_payout' && $r['amount_base'] === null);
        $nativeCash = \App\Services\ProviderCurrencySummary::summarize([], array_map(static fn(array $r): array => ['currency' => $r['currency'], 'amount' => $r['amount_original']], array_values(array_filter($rows, static fn(array $r): bool => ($r['transaction_type'] ?? '') === 'provider_payout'))));
        return [
            'provider_currency_unavailable' => (bool) $unconverted,
            'provider_cash_summary' => $nativeCash,
            'external_inflow' => $unknownIn ? null : round($externalInflow, 2),
            'external_outflow' => $unknownOut ? null : round($externalOutflow, 2),
            'count' => count($rows),
            'gross_collections' => round($grossCollections, 2),
            'expense_total' => round($expenseTotal, 2),
            'provider_paid_cash' => $unconverted ? null : round($providerPaidCash, 2),
            'refund_count' => $refundCount,
            'refund_total' => round($refundTotal, 2),
            'safe_cash_in' => round($safeCashIn, 2),
            'safe_cash_out' => $unconverted ? null : round($safeCashOut, 2),
            'safe_cash_net' => $unconverted ? null : round($safeCashIn - $safeCashOut, 2),
        ];
    }

    private function getTreatmentReports($startDate, $endDate, array $filters = [])
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return [
                'treatments' => [],
                'treatment_types' => [],
                'monthly_treatments' => [],
                'status_distribution' => [],
            ];
        }

        return [
            'treatment_types' => $this->getTreatmentTypesData($startDate, $endDate, $filters),
            'monthly_treatments' => $this->getMonthlyTreatmentsData($startDate, $endDate, $filters),
            'status_distribution' => $this->getTreatmentStatusData($startDate, $endDate, $filters),
        ];
    }

    // Helper methods for data generation
    private function getMonthlyBuckets(?string $startDate = null, ?string $endDate = null): array
    {
        if (!$startDate || !$endDate) {
            $startDate = date('Y-m-01', strtotime('-11 months'));
            $endDate = date('Y-m-d');
        }

        $cursor = date('Y-m-01', strtotime($startDate));
        $endCursor = date('Y-m-01', strtotime($endDate));
        $months = [];

        while (strtotime($cursor) <= strtotime($endCursor)) {
            $months[] = $cursor;
            $cursor = date('Y-m-01', strtotime($cursor . ' +1 month'));
        }

        return $months;
    }

    /** Aggregate the existing whole-month chart window once, preserving zero buckets. */
    private function monthlyCounts($model, string $dateColumn, ?string $startDate, ?string $endDate, array $predicates = [], bool $timestamp = false): array
    {
        $clinicId = (int) session()->get('active_clinic_id');
        if ($clinicId <= 0) { return []; }
        $months = $this->getMonthlyBuckets($startDate, $endDate);
        if ($months === []) { return []; }
        $monthKey = "DATE_FORMAT({$dateColumn}, '%Y-%m')";
        $query = $model->select($monthKey . ' AS month_key, COUNT(*) AS count', false)
            ->where('clinic_id', $clinicId)
            ->where($dateColumn . ' >=', $months[0] . ($timestamp ? ' 00:00:00' : ''))
            ->where($dateColumn . ' <=', date('Y-m-t', strtotime($months[count($months) - 1])) . ($timestamp ? ' 23:59:59' : ''));
        foreach ($predicates as $column => $value) { $query->where($column, $value); }
        $counts = [];
        foreach ($query->groupBy($monthKey, false)->get()->getResultArray() as $row) { $counts[$row['month_key']] = (int) $row['count']; }
        return array_map(static fn(string $month): array => ['month' => date('M Y', strtotime($month)), 'count' => $counts[substr($month, 0, 7)] ?? 0], $months);
    }

    private function getMonthlyPatientsData(?string $startDate = null, ?string $endDate = null)
    {
        return $this->monthlyCounts($this->patientModel, 'created_at', $startDate, $endDate, [], true);
    }

    private function getExaminationTypesData(?string $startDate = null, ?string $endDate = null, array $filters = [])
    {
        $query = $this->examinationModel->select('examination_type, COUNT(*) as count')
                                       ->where('clinic_id', session()->get('active_clinic_id'));
        if ($startDate) {
            $query->where('examination_date >=', $startDate);
        }
        if ($endDate) {
            $query->where('examination_date <=', $endDate);
        }
        if (!empty($filters['patient_id'])) {
            $query->where('patient_id', (int) $filters['patient_id']);
        }
        if (!empty($filters['examination_type'])) {
            $query->where('examination_type', (string) $filters['examination_type']);
        }
        $types = $query->groupBy('examination_type')->findAll();
        return $types;
    }

    private function appointmentReportQuery(string $startDate, string $endDate, array $filters = [])
    {
        $clinicId = (int) session()->get('active_clinic_id');
        $query = $this->appointmentModel->scheduleBuilder($clinicId, $startDate, $endDate)
            ->where('clinic_id', $clinicId)
            ->where('appointment_date >=', $startDate)
            ->where('appointment_date <=', $endDate);
        foreach ($this->appointmentPredicates($filters) as $column => $value) {
            $query->where($column, $value);
        }
        return $query;
    }

    private function getAgeGroupData(array $filters = [])
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return [];
            }

            $patientsQuery = $this->patientModel->select('date_of_birth, COUNT(*) AS patient_count', false)->where('clinic_id', $clinicId);
            if (!empty($filters['patient_id'])) {
                $patientsQuery->where('id', (int) $filters['patient_id']);
            }
            // Retain PHP calendar/legacy-date semantics; hydrate one row per distinct DOB, not patient.
            $patients = $patientsQuery->groupBy('date_of_birth')->findAll();
            $ageGroups = [
                '0-18' => 0,
                '19-35' => 0,
                '36-50' => 0,
                '51-65' => 0,
                '65+' => 0,
            ];
            
            foreach ($patients as $patient) {
                if ($patient['date_of_birth']) {
                    $age = date_diff(date_create($patient['date_of_birth']), date_create('today'))->y;
                    
                    if ($age <= 18) {
                        $ageGroups['0-18'] += (int) $patient['patient_count'];
                    } elseif ($age <= 35) {
                        $ageGroups['19-35'] += (int) $patient['patient_count'];
                    } elseif ($age <= 50) {
                        $ageGroups['36-50'] += (int) $patient['patient_count'];
                    } elseif ($age <= 65) {
                        $ageGroups['51-65'] += (int) $patient['patient_count'];
                    } else {
                        $ageGroups['65+'] += (int) $patient['patient_count'];
                    }
                }
            }
            
            return $ageGroups;
        } catch (\Exception $e) {
            log_message('error', 'Age group data error: ' . $e->getMessage());
            return [
                '0-18' => 0,
                '19-35' => 0,
                '36-50' => 0,
                '51-65' => 0,
                '65+' => 0,
            ];
        }
    }

    private function getGenderDistributionData(?string $startDate = null, ?string $endDate = null, array $filters = [])
    {
        $query = $this->patientModel->select('gender, COUNT(*) as count')
                                 ->where('clinic_id', session()->get('active_clinic_id'));
        if ($startDate) {
            $query->where('created_at >=', $startDate . ' 00:00:00');
        }
        if ($endDate) {
            $query->where('created_at <=', $endDate . ' 23:59:59');
        }
        if (!empty($filters['patient_id'])) {
            $query->where('id', (int) $filters['patient_id']);
        }
        return $query->groupBy('gender')->findAll();
    }

    private function getNewVsReturningData($startDate, $endDate, array $filters = [])
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return ['new' => 0, 'returning' => 0];
        }

        $newQuery = $this->patientModel->where('clinic_id', $clinicId)
            ->where('created_at >=', $startDate . ' 00:00:00')
            ->where('created_at <=', $endDate . ' 23:59:59');
        $returningQuery = (new PatientModel($this->db))->where('clinic_id', $clinicId)->where('created_at <', $startDate);
        if (!empty($filters['patient_id'])) {
            $newQuery->where('id', (int) $filters['patient_id']);
            $returningQuery->where('id', (int) $filters['patient_id']);
        }
        $new = $newQuery->countAllResults();
        $returning = $returningQuery->countAllResults();
        
        return [
            'new' => $new,
            'returning' => $returning,
        ];
    }

    private function getMonthlyExaminationsData(?string $startDate = null, ?string $endDate = null, array $filters = [])
    {
        $predicates = [];
        if (!empty($filters['patient_id'])) { $predicates['patient_id'] = (int) $filters['patient_id']; }
        if (!empty($filters['examination_type'])) { $predicates['examination_type'] = (string) $filters['examination_type']; }
        return $this->monthlyCounts($this->examinationModel, 'examination_date', $startDate, $endDate, $predicates);
    }

    private function getToothConditionsData()
    {
        // This would need to be implemented based on your odontogram data
        return [];
    }

    private function appointmentPredicates(array $filters): array
    {
        $predicates = [];
        if (!empty($filters['patient_id'])) { $predicates['patient_id'] = (int) $filters['patient_id']; }
        if (!empty($filters['appointment_status'])) { $predicates['status'] = (string) $filters['appointment_status']; }
        if (!empty($filters['appointment_type'])) { $predicates['appointment_type'] = (string) $filters['appointment_type']; }
        return $predicates;
    }

    private function getMonthlyAppointmentsData(?string $startDate = null, ?string $endDate = null, array $filters = [])
    {
        return $this->monthlyCounts($this->appointmentModel->scheduleBuilder(), 'appointment_date',
            $startDate, $endDate, $this->appointmentPredicates($filters));
    }

    private function getTreatmentTypesData(?string $startDate = null, ?string $endDate = null, array $filters = [])
    {
        $query = $this->treatmentModel->select('treatment_type, COUNT(*) as count')
                                   ->where('clinic_id', session()->get('active_clinic_id'));
        if ($startDate) {
            $query->where('start_date >=', $startDate);
        }
        if ($endDate) {
            $query->where('start_date <=', $endDate);
        }
        if (!empty($filters['patient_id'])) {
            $query->where('patient_id', (int) $filters['patient_id']);
        }
        if (!empty($filters['treatment_status'])) {
            $query->where('status', (string) $filters['treatment_status']);
        }
        if (!empty($filters['treatment_type'])) {
            $query->where('treatment_type', (string) $filters['treatment_type']);
        }
        return $query->groupBy('treatment_type')->findAll();
    }

    private function getMonthlyTreatmentsData(?string $startDate = null, ?string $endDate = null, array $filters = [])
    {
        $predicates = [];
        if (!empty($filters['patient_id'])) { $predicates['patient_id'] = (int) $filters['patient_id']; }
        if (!empty($filters['treatment_status'])) { $predicates['status'] = (string) $filters['treatment_status']; }
        if (!empty($filters['treatment_type'])) { $predicates['treatment_type'] = (string) $filters['treatment_type']; }
        return $this->monthlyCounts($this->treatmentModel, 'start_date', $startDate, $endDate, $predicates);
    }

    private function getTreatmentStatusData(?string $startDate = null, ?string $endDate = null, array $filters = [])
    {
        $query = $this->treatmentModel->select('status, COUNT(*) as count')
                                   ->where('clinic_id', session()->get('active_clinic_id'));
        if ($startDate) {
            $query->where('start_date >=', $startDate);
        }
        if ($endDate) {
            $query->where('start_date <=', $endDate);
        }
        if (!empty($filters['patient_id'])) {
            $query->where('patient_id', (int) $filters['patient_id']);
        }
        if (!empty($filters['treatment_status'])) {
            $query->where('status', (string) $filters['treatment_status']);
        }
        if (!empty($filters['treatment_type'])) {
            $query->where('treatment_type', (string) $filters['treatment_type']);
        }
        return $query->groupBy('status')->findAll();
    }

    private function generatePDF($data)
    {
        $clinicId = session()->get('active_clinic_id');
        // Placeholder: stores HTML until a real PDF renderer is integrated.
        $html = $this->generateReportHTML($data);
        
        // Persist artifact
        $fileName = 'report_' . $data['report_type'] . '_' . date('Y-m-d') . '.html';
        $attachment = $this->storageService->storeExport(
            $html, 
            $fileName, 
            'text/html', 
            $clinicId, 
            'report', 
            0, 
            'report_html'
        );
        
        return $attachment;
    }

    private function generateExcel($data)
    {
        $clinicId = session()->get('active_clinic_id');
        // CSV-compatible export (Excel-readable) until XLSX support is added.
        $csv = $this->generateReportCSV($data);
        
        // Persist artifact
        $fileName = 'report_' . $data['report_type'] . '_' . date('Y-m-d') . '.csv';
        $attachment = $this->storageService->storeExport(
            $csv, 
            $fileName, 
            'text/csv', 
            $clinicId, 
            'report', 
            0, 
            'report_excel'
        );
        
        return $attachment;
    }

    private function generateCSV($data)
    {
        $clinicId = session()->get('active_clinic_id');
        $csv = $this->generateReportCSV($data);
        
        // Persist artifact
        $fileName = 'report_' . $data['report_type'] . '_' . date('Y-m-d') . '.csv';
        $attachment = $this->storageService->storeExport(
            $csv, 
            $fileName, 
            'text/csv', 
            $clinicId, 
            'report', 
            0, 
            'report_csv'
        );
        
        return $attachment;
    }

    private function generateReportHTML($data)
    {
        $html = '<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Dental Practice Report - ' . $this->html(date('Y-m-d')) . '</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        .header { text-align: center; margin-bottom: 30px; border-bottom: 2px solid #333; padding-bottom: 20px; }
        .section { margin-bottom: 30px; }
        .section h2 { color: #333; border-bottom: 1px solid #ccc; padding-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; font-weight: bold; }
        .summary { display: flex; flex-wrap: wrap; gap: 20px; margin-bottom: 20px; }
        .summary-item { background: #f9f9f9; padding: 15px; border-radius: 5px; min-width: 200px; }
        .summary-item h3 { margin: 0 0 10px 0; color: #333; }
        .summary-item p { margin: 0; font-size: 18px; font-weight: bold; color: #666; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Dental Practice Report</h1>
        <p>Generated on: ' . $this->html(date('Y-m-d H:i:s')) . '</p>
        <p>Report Type: ' . $this->html(ucfirst((string) ($data['report_type'] ?? 'overview'))) . '</p>
        <p>Date Range: ' . $this->html((string) ($data['start_date'] ?? '')) . ' to ' . $this->html((string) ($data['end_date'] ?? '')) . '</p>
    </div>';

        if (isset($data['reports']['summary'])) {
            $html .= '<div class="section">
                <h2>Summary</h2>
                <div class="summary">';
            
            foreach ($data['reports']['summary'] as $key => $value) {
                $label = ucwords(str_replace('_', ' ', (string) $key));
                $displayValue = $value === null ? lang('Finance.providerCurrencyUnavailable') : (is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (is_numeric($value) ? number_format((float) $value, 2) : (string) $value));
                $html .= '<div class="summary-item">
                    <h3>' . $this->html($label) . '</h3>
                    <p>' . $this->html($displayValue) . '</p>
                </div>';
            }
            
            $html .= '</div></div>';
        }

        // Add detailed data tables
        if (isset($data['reports']['patients']) && is_array($data['reports']['patients'])) {
            $html .= '<div class="section">
                <h2>Patients</h2>
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Phone</th>
                            <th>Email</th>
                            <th>Created Date</th>
                        </tr>
                    </thead>
                    <tbody>';
            
            foreach ($data['reports']['patients'] as $patient) {
                $html .= '<tr>
                    <td>' . $this->html((string) ($patient['id'] ?? '')) . '</td>
                    <td>' . $this->html(trim((string) (($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')))) . '</td>
                    <td>' . $this->html((string) ($patient['phone'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($patient['email'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($patient['created_at'] ?? '')) . '</td>
                </tr>';
            }
            
            $html .= '</tbody></table></div>'; 
        }

        if (isset($data['reports']['examinations']) && is_array($data['reports']['examinations'])) {
            $html .= '<div class="section">
                <h2>Examinations</h2>
                <table>
                    <thead> 
                        <tr>
                            <th>ID</th>
                            <th>Patient ID</th>
                            <th>Examination Type</th>
                            <th>Examination Date</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>';
            
            foreach ($data['reports']['examinations'] as $exam) {
                $html .= '<tr>
                    <td>' . $this->html((string) ($exam['id'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($exam['patient_id'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($exam['examination_type'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($exam['examination_date'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($exam['notes'] ?? '')) . '</td>
                </tr>';
            }
            
            $html .= '</tbody></table></div>';
        }

        if (isset($data['reports']['appointments']) && is_array($data['reports']['appointments'])) {
            $html .= '<div class="section">
                <h2>Appointments</h2>
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Patient ID</th>
                            <th>Appointment Date</th>
                            <th>Time</th>
                            <th>Schedule Revision</th>
                            <th>Appointment Type</th>
                            <th>Status</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>';
            
            foreach ($data['reports']['appointments'] as $appointment) {
                $html .= '<tr>
                    <td>' . $this->html((string) ($appointment['id'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($appointment['patient_id'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($appointment['appointment_date'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($appointment['appointment_time'] ?? '')) . '</td>
                    <td>' . (int) ($appointment['schedule_revision'] ?? 0) . '</td>
                    <td>' . $this->html((string) ($appointment['appointment_type'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($appointment['status'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($appointment['notes'] ?? '')) . '</td>
                </tr>';
            }
            
            $html .= '</tbody></table></div>';
        }

        if (isset($data['reports']['transactions']) && is_array($data['reports']['transactions'])) {
            $html .= '<div class="section">
                <h2>' . $this->html(lang('TenantMisc.financialTransactions')) . '</h2>
                <table>
                    <thead>
                        <tr>
                            <th>' . $this->html(lang('TenantMisc.reportDate')) . '</th>
                            <th>' . $this->html(lang('TenantMisc.recordedAt')) . '</th>
                            <th>' . $this->html(lang('TenantMisc.transaction')) . '</th>
                            <th>' . $this->html(lang('TenantMisc.patientPayee')) . '</th>
                            <th>' . $this->html(lang('TenantMisc.type')) . '</th>
                            <th>' . $this->html(lang('TenantMisc.source')) . '</th>
                            <th>' . $this->html(lang('TenantMisc.paymentMethodFinance')) . '</th>
                            <th>' . $this->html(lang('TenantMisc.totalAmount')) . '</th>
                        </tr>
                    </thead>
                    <tbody>';
            
            foreach ($data['reports']['transactions'] as $transaction) {
                $subject = trim((string) ($transaction['patient_name'] ?? ''));
                if ($subject === '') {
                    $subject = (string) ($transaction['counterparty_name'] ?? '');
                }
                $html .= '<tr>
                    <td>' . $this->html((string) ($transaction['report_date'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($transaction['created_at'] ?? '')) . '</td>
                    <td>' . $this->html((string) ($transaction['transaction_id'] ?? '')) . '</td>
                    <td>' . $this->html($subject) . '</td>
                    <td>' . $this->html($this->localizeFinanceTransactionType((string) ($transaction['transaction_type'] ?? ''))) . '</td>
                    <td>' . $this->html($this->localizeFinanceSourceLabel((string) ($transaction['source_label'] ?? ''), (string) ($transaction['event_source'] ?? 'finance'))) . '</td>
                    <td>' . $this->html($this->localizeFinancePaymentMethod((string) ($transaction['payment_method'] ?? ''))) . '</td>
                    <td>' . $this->html(($transaction['event_source'] ?? '') === 'provider_payout' ? \App\Services\ProviderCurrencySummary::native(-($transaction['amount_original'] ?? 0), $transaction['currency'] ?? null) : number_format((float) ($transaction['signed_amount_base'] ?? $transaction['total_amount'] ?? 0), 2)) . '</td>
                </tr>';
            }
            
            $html .= '</tbody></table></div>';
        }

        if (isset($data['reports']['treatments'])) {
            $html .= '<h2>Treatments</h2><table><thead><tr><th>ID</th><th>Patient ID</th><th>Type</th><th>Start</th><th>Status</th></tr></thead><tbody>';
            foreach ($data['reports']['treatments'] as $row) {
                $html .= '<tr>';
                foreach (['id', 'patient_id', 'treatment_type', 'start_date', 'status'] as $key) {
                    $html .= '<td>' . $this->html((string) ($row[$key] ?? '')) . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
        }
        $html .= '</body></html>';
        
        return $html;
    }

    private function generateReportCSV($data)
    {
        $csv = '';
        $csv .= $this->csvLine(['Dental Practice Report']);
        $csv .= $this->csvLine(['Generated on', date('Y-m-d H:i:s')]);
        $csv .= $this->csvLine(['Report Type', ucfirst((string) ($data['report_type'] ?? 'overview'))]);
        $csv .= $this->csvLine(['Date Range', (string) ($data['start_date'] ?? ''), (string) ($data['end_date'] ?? '')]);
        $csv .= "\n";

        if (isset($data['reports']['summary'])) {
            $csv .= $this->csvLine(['SUMMARY']);
            $csv .= $this->csvLine(['Metric', 'Value']);
            
            foreach ($data['reports']['summary'] as $key => $value) {
                $label = ucwords(str_replace('_', ' ', $key));
                $csv .= $this->csvLine([$label, is_numeric($value) ? number_format((float) $value, 2, '.', '') : (string) $value]);
            }
            $csv .= "\n";
        }

        // Add detailed data based on report type
        if (isset($data['reports']['patients']) && is_array($data['reports']['patients'])) {
            $csv .= $this->csvLine(['PATIENTS']);
            $csv .= $this->csvLine(['ID', 'First Name', 'Last Name', 'Phone', 'Email', 'Created Date']);
            
            foreach ($data['reports']['patients'] as $patient) {
                $csv .= $this->csvLine([
                    $patient['id'] ?? '',
                    $patient['first_name'] ?? '',
                    $patient['last_name'] ?? '',
                    $patient['phone'] ?? '',
                    $patient['email'] ?? '',
                    $patient['created_at'] ?? '',
                ]);
            }
        }

        if (isset($data['reports']['examinations']) && is_array($data['reports']['examinations'])) {
            $csv .= "\n" . $this->csvLine(['EXAMINATIONS']);
            $csv .= $this->csvLine(['ID', 'Patient ID', 'Examination Type', 'Examination Date', 'Notes']);
            
            foreach ($data['reports']['examinations'] as $exam) {
                $csv .= $this->csvLine([
                    $exam['id'] ?? '',
                    $exam['patient_id'] ?? '',
                    $exam['examination_type'] ?? '',
                    $exam['examination_date'] ?? '',
                    $exam['notes'] ?? '',
                ]);
            }
        }

        if (isset($data['reports']['appointments']) && is_array($data['reports']['appointments'])) {
            $csv .= "\n" . $this->csvLine(['APPOINTMENTS']);
            $csv .= $this->csvLine(['ID', 'Patient ID', 'Appointment Date', 'Time', 'Schedule Revision', 'Appointment Type', 'Status', 'Notes']);
            
            foreach ($data['reports']['appointments'] as $appointment) {
                $csv .= $this->csvLine([
                    $appointment['id'] ?? '',
                    $appointment['patient_id'] ?? '',
                    $appointment['appointment_date'] ?? '',
                    $appointment['appointment_time'] ?? '',
                    (int) ($appointment['schedule_revision'] ?? 0),
                    $appointment['appointment_type'] ?? '',
                    $appointment['status'] ?? '',
                    $appointment['notes'] ?? '',
                ]);
            }
        }

        if (isset($data['reports']['transactions']) && is_array($data['reports']['transactions'])) {
            $csv .= "\n" . $this->csvLine([lang('TenantMisc.financialTransactions')]);
            $csv .= $this->csvLine([
                lang('TenantMisc.reportDate'),
                lang('TenantMisc.recordedAt'),
                lang('TenantMisc.transaction'),
                lang('TenantMisc.patientPayee'),
                lang('TenantMisc.type'),
                lang('TenantMisc.source'),
                lang('TenantMisc.paymentMethodFinance'),
                lang('TenantMisc.totalAmount'),
            ]);
            
            foreach ($data['reports']['transactions'] as $transaction) {
                $subject = trim((string) ($transaction['patient_name'] ?? ''));
                if ($subject === '') {
                    $subject = (string) ($transaction['counterparty_name'] ?? '');
                }
                $csv .= $this->csvLine([
                    $transaction['report_date'] ?? '',
                    $transaction['created_at'] ?? '',
                    $transaction['transaction_id'] ?? '',
                    $subject,
                    $this->localizeFinanceTransactionType((string) ($transaction['transaction_type'] ?? '')),
                    $this->localizeFinanceSourceLabel((string) ($transaction['source_label'] ?? ''), (string) ($transaction['event_source'] ?? 'finance')),
                    $this->localizeFinancePaymentMethod((string) ($transaction['payment_method'] ?? '')),
                    ($transaction['event_source'] ?? '') === 'provider_payout' ? \App\Services\ProviderCurrencySummary::native(-($transaction['amount_original'] ?? 0), $transaction['currency'] ?? null) : ($transaction['signed_amount_base'] ?? ($transaction['total_amount'] ?? '')),
                ]);
            }
        }

        if (isset($data['reports']['ar_aging_summary']) && is_array($data['reports']['ar_aging_summary'])) {
            $s = $data['reports']['ar_aging_summary'];
            $csv .= "\n" . $this->csvLine([lang('TenantMisc.arAgingDistribution')]);
            $csv .= $this->csvLine([lang('TenantMisc.bucket'), lang('TenantMisc.totalAmount')]);
            foreach ([
                'current' => lang('TenantMisc.current'),
                'days_1_30' => lang('TenantMisc.days1to30'),
                'days_31_60' => lang('TenantMisc.days31to60'),
                'days_61_90' => lang('TenantMisc.days61to90'),
                'days_91_plus' => lang('TenantMisc.days91Plus'),
                'total_balance_due' => lang('TenantMisc.totalAmount'),
            ] as $key => $label) {
                $csv .= $this->csvLine([$label, $s[$key] ?? lang('Finance.historicalBalanceUnavailable')]);
            }
        }

        if (isset($data['reports']['ar_aging_detail']) && is_array($data['reports']['ar_aging_detail'])) {
            $csv .= "\n" . $this->csvLine([lang('TenantMisc.arAgingDetail')]);
            $csv .= $this->csvLine([
                lang('TenantMisc.invoice'),
                lang('TenantMisc.patient'),
                lang('TenantMisc.dueDate'),
                lang('TenantMisc.daysPastDue'),
                lang('TenantMisc.bucket'),
                lang('TenantMisc.balanceDue'),
            ]);
            foreach ($data['reports']['ar_aging_detail'] as $row) {
                $csv .= $this->csvLine([
                    $row['transaction_id'] ?? ('#' . ($row['id'] ?? '')),
                    trim((string) (($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))),
                    $row['due_date'] ?? '',
                    $row['days_past_due'] ?? 0,
                    $this->localizeAgingBucket((string) ($row['aging_bucket'] ?? 'current')),
                    $row['balance_due'] ?? 0,
                ]);
            }
        }

        if (isset($data['reports']['provider_payout_breakdown']) && is_array($data['reports']['provider_payout_breakdown'])) {
            $csv .= "\n" . $this->csvLine(['PROVIDER PAYOUT BREAKDOWN']);
            $csv .= $this->csvLine(['Provider', 'Payout Count', 'Gross', 'Provider Share', 'Provider Paid', 'Provider Balance', 'Currency']);
            foreach ($data['reports']['provider_payout_breakdown'] as $row) {
                $csv .= $this->csvLine([
                    $row['provider_label'] ?? 'Unknown',
                    $row['payout_count'] ?? 0,
                    $row['gross_amount_total'] ?? 0,
                    $row['provider_share_total'] ?? 0,
                    $row['provider_paid_total'] ?? 0,
                    $row['provider_balance_total'] ?? null,
                    $row['currency'] ?? 'UNKNOWN',
                ]);
            }
        }

        if (isset($data['reports']['provider_payout_rows']) && is_array($data['reports']['provider_payout_rows'])) {
            $csv .= "\n" . $this->csvLine(['PROVIDER PAYOUT ROWS']);
            $csv .= $this->csvLine(['Transaction', 'Patient #', 'Patient', 'Provider', 'Status', 'Gross', 'Provider Share', 'Paid', 'Balance', 'Currency']);
            foreach ($data['reports']['provider_payout_rows'] as $row) {
                $csv .= $this->csvLine([
                    $row['transaction_id'] ?? '',
                    $row['patient_number'] ?? '',
                    $row['patient_name'] ?? '',
                    $row['provider_label'] ?? '',
                    $row['status'] ?? '',
                    $row['gross_amount'] ?? 0,
                    $row['provider_share_amount'] ?? 0,
                    $row['provider_paid_amount'] ?? 0,
                    $row['provider_balance_due'] ?? null,
                    $row['currency'] ?? 'UNKNOWN',
                ]);
            }
        }

        if (isset($data['reports']['treatments'])) {
            $csv .= "\n" . $this->csvLine(['TREATMENTS']);
            $csv .= $this->csvLine(['ID', 'Patient ID', 'Type', 'Start', 'Status']);
            foreach ($data['reports']['treatments'] as $row) {
                $csv .= $this->csvLine([$row['id'], $row['patient_id'], $row['treatment_type'], $row['start_date'], $row['status']]);
            }
        }
        return $csv;
    }

    private function getBasicReports()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return [
                    'summary' => [
                        'total_patients' => 0,
                        'new_patients' => 0,
                        'total_examinations' => 0,
                        'examinations_this_period' => 0,
                        'total_appointments' => 0,
                        'appointments_this_period' => 0,
                        'total_revenue' => 0,
                        'revenue_this_period' => 0,
                    ],
                    'charts' => [
                        'monthly_patients' => [],
                        'monthly_revenue' => [],
                        'examination_types' => [],
                        'appointment_status' => [],
                    ]
                ];
            }

            return [
                'summary' => [
                    'total_patients' => $this->patientModel->where('clinic_id', $clinicId)->countAllResults(),
                    'new_patients' => 0,
                    'total_examinations' => 0,
                    'examinations_this_period' => 0,
                    'total_appointments' => 0,
                    'appointments_this_period' => 0,
                    'total_revenue' => 0,
                    'revenue_this_period' => 0,
                ],
                'charts' => [
                    'monthly_patients' => [],
                    'monthly_revenue' => [],
                    'examination_types' => [],
                    'appointment_status' => [],
                ]
            ];
        } catch (\Exception $e) {
            log_message('error', 'Basic reports error: ' . $e->getMessage());
            return [
                'summary' => [
                    'total_patients' => 0,
                    'new_patients' => 0,
                    'total_examinations' => 0,
                    'examinations_this_period' => 0,
                    'total_appointments' => 0,
                    'appointments_this_period' => 0,
                    'total_revenue' => 0,
                    'revenue_this_period' => 0,
                ],
                'charts' => [
                    'monthly_patients' => [],
                    'monthly_revenue' => [],
                    'examination_types' => [],
                    'appointment_status' => [],
                ]
            ];
        }
    }
}
