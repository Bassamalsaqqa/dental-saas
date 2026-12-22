<?php

namespace App\Controllers;

use App\Libraries\ReportOptions;
use App\Services\FinanceDocumentSummary;
use App\Models\PatientModel;
use App\Models\ExaminationModel;
use App\Models\AppointmentModel;
use App\Models\TreatmentModel;
use App\Services\PlanGuard;
use App\Services\FinanceCashReadService;
use CodeIgniter\Exceptions\PageNotFoundException;

class Reports extends BaseController
{
    private const ALLOWED_REPORT_TYPES = ['overview', 'patients', 'examinations', 'appointments', 'treatments'];
    private const ALLOWED_DATE_RANGES = ['1', '7', 'month', '30', '90', '365'];
    private const ALLOWED_EXPORT_FORMATS = ['pdf', 'excel', 'csv'];
    private const ALLOWED_DATE_MODES = ['relative', 'custom'];
    private const ALLOWED_COMPARE_MODES = ['none', 'previous_period'];
    private const PATIENT_FIELDS = 'id, patient_id AS patient_number, first_name, last_name';
    private ?array $selectedPatient = null;

    protected $patientModel;
    protected $examinationModel;
    protected $appointmentModel;
    protected $treatmentModel;
    protected $storageService;
    protected $db;
    protected PlanGuard $planGuard;
    private ?FinanceCashReadService $reportCash = null;

    private function reportCash(int $clinic): FinanceCashReadService
    {
        return $this->reportCash ??= new FinanceCashReadService($this->db, $clinic);
    }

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
        return $this->hasPermission('finance', 'reports')
            && $this->planGuard->canAccessFinanceReports($clinicId, true);
    }

    private function requireTenantClinicId()
    {
        $clinicId = session()->get('active_clinic_id');
        return !empty($clinicId) ? (int) $clinicId : null;
    }

    private function getReportWindow(string $dateRange): array
    {
        $end = new \DateTimeImmutable('today');
        if ($dateRange === 'month') {
            return [$end->format('Y-m-01'), $end->format('Y-m-d')];
        }
        $offset = (int) $dateRange - 1;
        return [$end->modify("-{$offset} days")->format('Y-m-d'), $end->format('Y-m-d')];
    }

    private function getPreviousPeriodWindow(string $startDate, string $endDate): array
    {
        // Compare calendar dates, independent of the length of a local day at a DST transition.
        $zone = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable($startDate, $zone);
        $end = new \DateTimeImmutable($endDate, $zone);
        $days = $start->diff($end)->days + 1;
        return [$start->modify("-{$days} days")->format('Y-m-d'), $start->modify('-1 day')->format('Y-m-d')];
    }

    private function parseReportFilters(string $source = 'get', bool $legacyFinance = false): array
    {
        $input = $source === 'post' ? 'getPost' : 'getGet';
        $read = fn(string $name) => $this->request->{$input}($name);
        $invalid = false;
        $choice = static function ($raw, array $choices, string $default) use (&$invalid): string {
            if ($raw === null) return $default;
            if (is_string($raw)) {
                $value = strtolower(trim($raw));
                if (in_array($value, $choices, true)) return $value;
            }
            $invalid = true;
            return $default;
        };
        $type = $read('report_type') ?? $read('type');
        if ($read('type') !== null && $read('type') !== $type) $invalid = true;
        $reportType = $legacyFinance ? 'overview' : $choice($type, self::ALLOWED_REPORT_TYPES, 'overview');
        $requestedRange = $read('date_range');
        $requestedMode = $read('date_mode');
        $dateMode = $choice($requestedMode, self::ALLOWED_DATE_MODES, 'relative');
        $compareMode = $choice($read('compare_mode'), self::ALLOWED_COMPARE_MODES, 'none');
        if (($reportType !== 'overview' || $legacyFinance) && $compareMode !== 'none') $invalid = true;

        $customFrom = $read('custom_from');
        $customTo = $read('custom_to');
        if ($read('start_date') !== null || $read('end_date') !== null) {
            if (!$legacyFinance || $customFrom !== null || $customTo !== null) $invalid = true;
            $customFrom = $read('start_date');
            $customTo = $read('end_date');
            $dateMode = 'custom';
        }
        // Blank preset is the custom option. Direct date links may omit the mode.
        if ($requestedRange === '' || ($requestedRange === null && $requestedMode === null
            && ($customFrom !== null || $customTo !== null))) {
            $dateMode = 'custom';
        }
        $dateRange = $choice($requestedRange === '' ? null : $requestedRange, self::ALLOWED_DATE_RANGES, '30');
        $customFrom = $this->strictDateOnly($customFrom);
        $customTo = $this->strictDateOnly($customTo);

        $fields = ReportOptions::fields($reportType);
        $specific = [];
        $invalidFields = [];
        foreach (['transaction_type', 'payment_method', 'payment_status', 'examination_type',
            'appointment_status', 'appointment_type', 'treatment_status', 'treatment_type'] as $field) {
            $raw = $read($field);
            $specific[$field] = $raw === '' ? '' : $choice($raw, $fields[$field][1] ?? [], '');
            if ($raw !== null && $raw !== '' && $specific[$field] === '' && isset($fields[$field])) {
                $invalidFields[] = $field;
            }
        }
        $patientId = null;
        $this->selectedPatient = null;
        $patientIdRaw = $read('patient_id');
        if ($patientIdRaw !== null && $patientIdRaw !== '') {
            $id = (is_string($patientIdRaw) || is_int($patientIdRaw)) && preg_match('/^[1-9][0-9]*$/D', (string) $patientIdRaw)
                ? filter_var($patientIdRaw, FILTER_VALIDATE_INT) : false;
            $patientId = $id ?: -1;
            if ($reportType === 'overview') $invalid = true;
        }

        if ($dateMode === 'custom') {
            if ($customFrom && $customTo && $customFrom > $customTo) {
                [$customFrom, $customTo] = [$customTo, $customFrom];
            }
            [$startDate, $endDate] = [$customFrom, $customTo];
        } else {
            [$startDate, $endDate] = $this->getReportWindow($dateRange);
            foreach (['custom_from'=>$startDate, 'custom_to'=>$endDate] as $key=>$expected) {
                if (($read($key) ?? '') !== '' && $this->strictDateOnly($read($key)) !== $expected) $invalid = true;
            }
        }

        $validPeriod = $startDate && $endDate;
        if ($validPeriod && !$invalid && $patientId > 0) {
            $this->selectedPatient = $this->patientModel->select(self::PATIENT_FIELDS)
                ->where('clinic_id', $this->requireTenantClinicId())->where('id', $patientId)->first();
            if (!$this->selectedPatient) $patientId = -1;
        }
        [$compareStartDate, $compareEndDate] = [null, null];
        if ($validPeriod && $compareMode === 'previous_period') {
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
            ...$specific,
            'valid_period' => $validPeriod,
            'invalid_fields' => $invalidFields,
            'filter_error' => !$validPeriod ? 'TenantMisc.reportDatesRequired'
                : ($invalid ? 'Reports.invalid' : ($patientId === -1 ? 'TenantMisc.reportPatientRequired' : null)),
            'period_label' => !$validPeriod ? '' : (in_array($dateRange, ['1', 'month'], true) || $dateMode === 'custom'
                ? lang('TenantMisc.customPeriodLabel', ['from' => $startDate, 'to' => $endDate])
                : lang('TenantMisc.relativePeriodLabel', ['days' => $dateRange, 'from' => $startDate, 'to' => $endDate])),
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

    private function accessibleDetailTables(string $reportType, bool $canAccessFinance): array
    {
        $tables = $this->buildDetailTables($reportType);
        if ($canAccessFinance || $reportType !== 'overview') {
            return $tables;
        }
        // The same list controls first pages, chart counts and direct table requests.
        return array_values(array_filter($tables, static fn(array $table): bool =>
            in_array($table['id'], ['overview_examinations', 'overview_appointments'], true)));
    }

    private function buildReportDataByType(array $filters, bool $canAccessFinance): array
    {
        $reportType = $filters['report_type'];
        $startDate = $filters['start_date'];
        $endDate = $filters['end_date'];
        $compareWindow = $filters['compare_mode'] === 'previous_period'
            ? ['start_date' => $filters['compare_start_date'], 'end_date' => $filters['compare_end_date']]
            : null;

        switch ($reportType) {
            case 'patients':
                return $this->getPatientReports($startDate, $endDate, $filters, $canAccessFinance);
            case 'examinations':
                return $this->getExaminationReports($startDate, $endDate, $filters);
            case 'appointments':
                return $this->getAppointmentReports($startDate, $endDate, $filters);
            case 'treatments':
                return $this->getTreatmentReports($startDate, $endDate, $filters);
            case 'overview':
            default:
                return $canAccessFinance
                    ? $this->getOverviewReports($startDate, $endDate, $compareWindow)
                    : $this->getActivityOverview($startDate, $endDate, $compareWindow);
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
            return $this->reportCash($clinic)->receiptKeys($clinic, $start, $end)
                ->select("receipts.*, DATE_FORMAT(report_date,'%Y-%m') AS month_key", false);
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
        if ($cash) $fields['month_label'] = 'r.month_key';
        if ($type !== 'patients') {
            $query->join('patients p', 'p.id=r.patient_id AND p.clinic_id=' . $clinic, 'left');
            $fields['patient_id'] = "COALESCE(NULLIF(TRIM(CONCAT_WS(' ',p.first_name,p.last_name)),''),r.patient_id)";
        }
        $drillColumn = match ($table['id']) {
            'overview_finance_transactions' => 'r.month_key',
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
            $labels = ReportOptions::labels($type);
            foreach ($fields as $key => $field) {
                // Search the visible localized statuses and procedure names as well as stored keys.
                foreach ($labels[$key] ?? [] as $code => $label) {
                    if (stripos($label, $term) !== false) {
                        $query->orWhere($field, $code);
                    }
                }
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
            $service = $this->reportCash($clinic);
            $ledger = $service->ledger($clinic, $filters['start_date'], $filters['end_date'], null, $rows);
            $events = [];
            $monthLabels = [];
            foreach ($service::filterEvents($ledger['rows'], '', 'in') as $event) {
                $rank = $event['event_source'] === 'direct_transaction' ? 0 : 1;
                $events[$rank][$event['id']] = $event;
            }
            foreach ($rows as &$row) {
                $event = $events[$row['source_rank']][$row['id']] ?? throw new \RuntimeException('Receipt changed');
                $row['month_key'] = $row['month_label'];
                $row['month_label'] = $monthLabels[$row['month_key']] ??=
                    FinanceDocumentSummary::monthLabel($row['month_key'], $this->request->getLocale());
                $row['total_amount'] = $event['signed_amount_base'];
                foreach (['currency', 'base_currency', 'amount_original', 'exchange_rate', 'event_source'] as $key) {
                    $row[$key] = $event[$key];
                }
            }
            unset($row);
        } elseif (!$cash && $rows && $this->hasPermission($type, 'view')) {
            $route = match ($type) {
                'patients' => 'patient', 'appointments' => 'appointment',
                'examinations' => 'examination', 'treatments' => 'treatment',
            };
            foreach ($rows as &$row) {
                if ((int) ($row['id'] ?? 0) > 0) {
                    $row['row_href'] = base_url($route . '/' . (int) $row['id']);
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

    private function firstPages(array $filters, bool $canAccessFinance): array
    {
        $tables = $this->accessibleDetailTables($filters['report_type'], $canAccessFinance);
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
        $fp = fopen('php://memory', 'w+');
        if (!$fp) {
            throw new \RuntimeException('CSV buffer unavailable.');
        }
        try {
            $length = fputcsv($fp, array_map($this->csvCell(...), $cells), ',', '"', '');
            if (!$length || !rewind($fp) || strlen($line = stream_get_contents($fp)) !== $length) {
                throw new \RuntimeException('CSV encoding failed.');
            }
            return $line;
        } finally {
            fclose($fp);
        }
    }

    public function index()
    {
        try {
            // Check if user is logged in
            if (!$this->isLoggedIn()) {
                return redirect()->to('/auth/login');
            }

            $clinicId = $this->requireTenantClinicId();
            if (!$clinicId) {
                return redirect()->to('/clinic/select')->with('error', lang('TenantMisc.selectClinicToViewReports'));
            }

            $requestedReportType = $this->request->getGet('report_type') ?? $this->request->getGet('type');
            $grants = $this->planGuard->reportGrants($clinicId);
            $canAccessFinance = $grants['finance'] && $this->hasPermission('finance', 'reports');
            if ($this->request->getGet('verify_context') === '1' && $this->request->isAJAX()) {
                return $this->response->setHeader('Cache-Control', 'no-store')->setJSON([
                    'context' => \App\Libraries\StudioContext::marker(),
                    'finance' => $canAccessFinance,
                    'patients' => $this->hasPermission('patients', 'view'),
                ]);
            }
            $legacyFinance = is_string($requestedReportType) && strtolower(trim($requestedReportType)) === 'finance';
            if ($legacyFinance && !$canAccessFinance) {
                throw PageNotFoundException::forPageNotFound();
            }

            $filters = $this->parseReportFilters('get', $legacyFinance);
            if ($legacyFinance && !$filters['filter_error']) {
                return redirect()->to(base_url('finance/reports?' . http_build_query([
                    'start_date' => $filters['start_date'],
                    'end_date' => $filters['end_date'],
                ])));
            }

            $reportType = $filters['report_type'];
            $data = [
                'title' => lang('TenantMisc.reportsAnalyticsTitle'),
                'filters' => $filters,
                'report_patient' => $this->selectedPatient,
                'can_search_patients' => $reportType !== 'overview' && $this->hasPermission('patients', 'view'),
                'can_access_finance_reports' => $canAccessFinance,
                'can_export_reports' => !$filters['filter_error'] && $grants['export'] && $this->hasPermission('reports', 'export'),
                'legacy_finance' => $legacyFinance,
                'report_patients' => [],
            ];

            if ($filters['filter_error']) {
                $this->response->setStatusCode(422);
                $data['reports'] = $data['detail_tables'] = [];
            } else {
                if ($reportType !== 'overview') {
                    // Preserve the local report choices for roles without directory search.
                    $data['report_patients'] = $this->patientModel->select(self::PATIENT_FIELDS . ', phone')
                        ->where('clinic_id', $clinicId)->orderBy('first_name')->orderBy('last_name')
                        ->orderBy('id')->findAll(300);
                }
                $data['reports'] = $this->buildReportDataByType($filters, $canAccessFinance);
                $data['detail_tables'] = $this->firstPages($filters, $canAccessFinance);
            }

            return $this->view('reports/index', $data);
        } catch (PageNotFoundException $e) {
            throw $e;
        } catch (\Throwable $e) {
            log_message('error', 'REPORT_LOAD_FAILED');
            $this->response->setStatusCode(503);
            $data = ['title' => lang('TenantMisc.reportsAnalyticsTitle'), 'reportUnavailable' => true];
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
            if ($filters['filter_error']) {
                return $this->response->setStatusCode(422)->setJSON(['error' => lang($filters['filter_error'])]);
            }
            $canAccessFinance = $this->canAccessFinanceReports($clinicId);
            $data = $this->buildReportDataByType($filters, $canAccessFinance);
            $data['_detail_tables'] = $this->accessibleDetailTables($filters['report_type'], $canAccessFinance);
            foreach ($data['_detail_tables'] as $index => $table) {
                $type = preg_replace('/^overview_/', '', $table['id']);
                $data['_detail_tables'][$index]['row_count'] = $this->detailQuery($type, $filters)->countAllResults();
            }
            $data['_filters'] = $filters;
            return $this->response->setJSON($data);
        } catch (\Exception $e) {
            log_message('error', 'REPORT_CHART_FAILED');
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
            if ($filters['filter_error']) {
                return $this->response->setStatusCode(422)->setJSON(['error' => lang($filters['filter_error'])]);
            }
            foreach (['table_id','q','sort_by','sort_dir','drill_table','drill_query','page','per_page'] as $field) {
                if (!is_string($this->request->getGet($field) ?? '')) {
                    return $this->response->setStatusCode(422)->setJSON(['error'=>lang('Reports.invalid')]);
                }
            }
            $tableId = trim((string) $this->request->getGet('table_id'));
            $page = filter_var($this->request->getGet('page') ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $perPage = filter_var($this->request->getGet('per_page') ?? 100, FILTER_VALIDATE_INT, ['options'=>['min_range'=>10, 'max_range'=>200]]);
            if (!$page || !$perPage) {
                return $this->response->setStatusCode(422)->setJSON(['error'=>lang('Reports.invalid')]);
            }
            $search = (string) ($this->request->getGet('q') ?? '');
            $sortBy = trim((string) ($this->request->getGet('sort_by') ?? ''));
            $sortDir = strtolower((string) ($this->request->getGet('sort_dir') ?? 'asc'));
            $drillTable = trim((string) ($this->request->getGet('drill_table') ?? ''));
            $drillQuery = (string) ($this->request->getGet('drill_query') ?? '');

            $detailTables = $this->accessibleDetailTables($filters['report_type'], $this->canAccessFinanceReports($clinicId));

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

            $validDrill = ($drillQuery === '' && $drillTable === '') || ($drillTable === $tableId && match ($tableId) {
                'overview_finance_transactions' => preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $drillQuery) === 1,
                'overview_examinations' => in_array($drillQuery, ReportOptions::EXAM_TYPES, true),
                'overview_appointments' => in_array($drillQuery, \App\Services\AppointmentVisitStageService::STAGES, true),
                default => false,
            });
            if (!$validDrill || ($sortBy !== '' && !in_array($sortBy, array_column($table['columns'], 'key'), true))
                || !in_array($sortDir, ['asc','desc'], true)) {
                return $this->response->setStatusCode(422)->setJSON(['error'=>lang('Reports.invalid')]);
            }
            $paged = $this->detailPage($table, $filters, $page, $perPage, $search, $drillQuery, $sortBy, $sortDir);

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
                    'query' => $drillQuery,
                ],
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'REPORT_DETAIL_FAILED');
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

            $format = $this->request->getPost('format') ?? 'csv';
            if (!is_string($format) || !in_array(strtolower($format), self::ALLOWED_EXPORT_FORMATS, true)) {
                return $this->response->setStatusCode(422)->setJSON(['error' => lang('Reports.invalid')]);
            }
            $format = strtolower($format);
            $filters = $this->parseReportFilters('post');
            if ($filters['filter_error']) {
                return $this->response->setStatusCode(422)->setJSON(['error' => lang($filters['filter_error'])]);
            }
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

            $extension = $format === 'pdf' ? 'html' : 'csv';
            // One decision controls both the streamed columns and permission to reopen the file.
            $includesFinance = $reportType === 'overview' && $this->canAccessFinanceReports($clinicId);
            $attachment = $this->storageService->storeReport(
                $this->reportChunks($data, $filters, $includesFinance, $extension),
                'report_' . $reportType . '_' . date('Y-m-d') . '.' . $extension,
                (int) $clinicId,
                $format === 'pdf' ? 'html' : $format,
                $includesFinance
            );

            return redirect()->to(base_url('file/download/' . $attachment['id']));
        } catch (PageNotFoundException $e) {
            throw $e;
        } catch (\Throwable $e) {
            log_message('error', 'REPORT_EXPORT_FAILED');
            
            // Return a simple error response
            $this->response->setStatusCode(500);
            return $this->response->setJSON([
                'error' => lang('Studio.exportFailed')
            ]);
        }
    }

    public function test()
    {
        \App\Libraries\DiagnosticAccess::requireTestProcess();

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
            throw new \RuntimeException('Report clinic context unavailable.');
        }

        $result = $this->getActivityOverview($startDate, $endDate, $compareWindow);
        $cash = $this->reportCash((int) $clinicId);
        $scope = $cash->receiptOverview((int) $clinicId, $startDate, $endDate);
        $monthlyRevenueData = $cash->receiptKeys((int) $clinicId, null, $endDate)->where('report_date >=', $startDate)
            ->select("DATE_FORMAT(report_date,'%Y-%m-01') AS period, SUM(total_amount) AS total_amount", false)
            ->groupBy('period')->orderBy('period')->get()->getResultArray();
        foreach ($monthlyRevenueData as &$month) {
            $month['month_key'] = substr($month['period'], 0, 7);
            $month['month'] = FinanceDocumentSummary::monthLabel($month['period'], $this->request->getLocale());
            $month['total_amount'] = (float) $month['total_amount'];
            unset($month['period']);
        }
        unset($month);
        $unit = $scope['currency'] === 'UNKNOWN' ? lang('Finance.providerCurrencyUnknown') : $scope['currency'];
        $result['receipt_scope'] = $scope + [
            'label' => $scope['excluded'] > 0
                ? lang('Finance.receiptSubtotal', ['currency' => $unit])
                : lang('Finance.moneyReceived') . ' · ' . $unit,
            'notice' => $scope['excluded'] > 0 ? lang('Finance.receiptExclusions', [
                'count' => $scope['excluded_period'], 'total' => $scope['excluded'],
            ]) : '',
        ];
        $result['summary']['total_revenue'] = $scope['amount'];
        $result['summary']['revenue_this_period'] = $scope['currency'] === 'UNKNOWN'
            ? null : round(array_sum(array_column($monthlyRevenueData, 'total_amount')), 2);
        $result['charts']['monthly_revenue'] = $monthlyRevenueData;
        if (isset($result['comparison'])) {
            $result['comparison']['summary']['revenue_this_period'] = $scope['currency'] === 'UNKNOWN' ? null : $cash->comparisonInflow(
                (int) $clinicId, $compareWindow['start_date'], $compareWindow['end_date']
            );
        }
        return $result;
    }

    private function getActivityOverview(string $startDate, string $endDate, ?array $compareWindow): array
    {
        $clinicId = $this->requireTenantClinicId();
        if (!$clinicId) {
            throw new \RuntimeException('Report clinic context unavailable.');
        }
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
            ],
            'charts' => [
                'monthly_patients' => $this->getMonthlyPatientsData($startDate, $endDate),
                'examination_types' => $examinationTypesData,
                'appointment_status' => $appointmentStatusData,
            ],
        ];

        if ($compareWindow && !empty($compareWindow['start_date']) && !empty($compareWindow['end_date'])) {
            $compareStart = (string) $compareWindow['start_date'];
            $compareEnd = (string) $compareWindow['end_date'];
            $result['comparison'] = [
                'label' => lang('TenantMisc.customPeriodLabel', ['from' => $compareStart, 'to' => $compareEnd]),
                'summary' => [
                    'new_patients' => $this->patientModel->where('clinic_id', $clinicId)->where('created_at >=', $compareStart . ' 00:00:00')->where('created_at <=', $compareEnd . ' 23:59:59')->countAllResults(),
                    'examinations_this_period' => $this->examinationModel->where('clinic_id', $clinicId)->where('examination_date >=', $compareStart)->where('examination_date <=', $compareEnd)->countAllResults(),
                    'appointments_this_period' => $this->appointmentModel->scheduleBuilder((int) $clinicId, $compareStart, $compareEnd)->where('clinic_id', $clinicId)->where('appointment_date >=', $compareStart)->where('appointment_date <=', $compareEnd)->countAllResults(),
                ],
            ];
        }

        return $result;
    }

    private function getPatientReports($startDate, $endDate, array $filters, bool $canAccessFinance)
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

        $result = [
            'age_groups' => $this->getAgeGroupData($filters),
            'gender_distribution' => $this->getGenderDistributionData($startDate, $endDate, $filters),
            'new_vs_returning' => $this->getNewVsReturningData($startDate, $endDate, $filters),
        ];
        if (!$canAccessFinance) {
            return $result;
        }

        $snapshot = (new \App\Services\FinanceObligationReadService($this->db))->patientSnapshot(
            (int) $clinicId,
            $endDate,
            isset($filters['patient_id']) ? (int) $filters['patient_id'] : null
        );
        if ($this->hasPermission('patients', 'view')) {
            foreach ($snapshot['top'] as &$row) {
                $row['row_href'] = base_url('patient/' . (int) $row['patient_id']);
            }
            unset($row);
        }

        return $result + [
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
        $ledger = $this->reportCash((int) $clinicId)->ledger($clinicId, $startDate, $endDate);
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

        $cursor = new \DateTimeImmutable(substr($startDate, 0, 7) . '-01');
        $endCursor = new \DateTimeImmutable(substr($endDate, 0, 7) . '-01');
        $months = [];
        while ($cursor <= $endCursor) {
            $months[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 month');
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
        $locale = $this->request->getLocale();
        return array_map(static fn(string $month): array => [
            'month_key' => substr($month, 0, 7),
            'month' => FinanceDocumentSummary::monthLabel($month, $locale),
            'count' => $counts[substr($month, 0, 7)] ?? 0,
        ], $months);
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
            log_message('error', 'REPORT_AGE_GROUP_FAILED');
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

    private function reportChunks(array $data, array $filters, bool $includesFinance, string $extension): \Generator
    {
        $type = $filters['report_type'];
        $data['labels'] = ReportOptions::labels($type);
        $data['scope'] = ReportOptions::scope($filters, $this->selectedPatient, $data['labels']);
        $data['reports'] = $type === 'overview'
            ? $this->buildReportDataByType($filters, $includesFinance)
            : [$type => $this->exportRows($filters)];
        yield from $extension === 'html' ? $this->generateReportHTML($data) : $this->generateReportCSV($data);
    }

    private function exportRows(array $filters): \Generator
    {
        $before = null;
        $size = 200;
        do {
            $query = $this->detailQuery($filters['report_type'], $filters);
            $id = 'id';
            if ($filters['report_type'] !== 'patients') {
                $clinic = (int) $this->requireTenantClinicId();
                $query = $this->db->newQuery()->fromSubquery($query, 'r')
                    ->join('patients p', 'p.id=r.patient_id AND p.clinic_id=' . $clinic, 'left')
                    ->select("r.*, TRIM(CONCAT_WS(' ',p.first_name,p.last_name)) AS patient_name, p.patient_id AS patient_number", false);
                $id = 'r.id';
            }
            if ($before !== null) {
                $query->where($id . ' <', $before);
            }
            $rows = $query->orderBy($id, 'DESC')->get($size)->getResultArray();
            foreach ($rows as $row) {
                $before = $row['id'];
                yield $row;
            }
        } while (count($rows) === $size);
    }

    /** Both downloads describe the same verified subset and date boundaries as the screen. */
    private function exportSummary(array $data): \Generator
    {
        $scope = $data['reports']['receipt_scope'] ?? null;
        foreach ($data['reports']['summary'] as $key => $value) {
            if (in_array($key, ['total_revenue', 'revenue_this_period'], true)) {
                if (!$scope) continue;
                $period = $key === 'total_revenue'
                    ? lang('Finance.balanceAsOf', ['date' => (string) $data['end_date']])
                    : lang('Finance.selectedPeriod');
                yield [$scope['label'] . ' · ' . $period, $scope['currency'] === 'UNKNOWN' ? null : $value];
            } else {
                yield [match ($key) {
                    'total_patients' => lang('TenantMisc.totalPatients'),
                    'new_patients' => lang('TenantMisc.newPatients'),
                    default => lang('Reports.' . $key),
                }, $value];
            }
        }
        if (!empty($scope['notice'])) yield [lang('Finance.currency'), $scope['notice']];
    }

    /** Stream the same fields and translated values into both formats. */
    private function exportTable(string $type, iterable $rows, array $labels, bool $html): \Generator
    {
        $columns = ['id'=>'TenantMisc.id'];
        if ($type === 'patients') {
            $columns += $html ? ['full_name'=>'TenantMisc.name']
                : ['first_name'=>'TenantMisc.firstName', 'last_name'=>'TenantMisc.lastName'];
            $columns += ['phone'=>'TenantMisc.phone', 'email'=>'TenantMisc.email',
                'created_at'=>'TenantMisc.created', 'patient_id'=>'Reports.patientCode'];
        } else {
            $columns += ['patient_id'=>'Reports.recordId'];
            $identity = ['patient_name'=>'TenantMisc.patient', 'patient_number'=>'Reports.patientCode'];
            if ($html) $columns += $identity;
            $columns += match ($type) {
                'appointments' => ['appointment_date'=>'TenantMisc.date', 'appointment_time'=>'Studio.time',
                    'schedule_revision'=>'Reports.revision', 'appointment_type'=>'TenantMisc.appointmentType',
                    'status'=>'TenantMisc.status', 'notes'=>'TenantMisc.notes'],
                'examinations' => ['examination_type'=>'TenantMisc.examinationType',
                    'examination_date'=>'TenantMisc.date', 'notes'=>'TenantMisc.notes'],
                'treatments' => ['treatment_type'=>'TenantMisc.treatmentType', 'start_date'=>'TenantMisc.start',
                    'status'=>'TenantMisc.status'],
            };
            // Keep existing CSV positions when adding readable patient identity.
            if (!$html) $columns += $identity;
        }
        yield array_map(static fn($key) => lang($key), array_values($columns));
        foreach ($rows as $row) {
            $values = [];
            foreach ($columns as $field => $_) {
                $raw = $row[$field] ?? ($field === 'schedule_revision' ? 0 : '');
                if ($field === 'full_name') $raw = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
                $values[] = $labels[$field][$raw] ?? $raw;
            }
            yield $values;
        }
    }

    private function exportHeader(array $data): array
    {
        $lines = [
            [lang('Reports.generated'), date('Y-m-d H:i:s')],
            [lang('TenantMisc.reportType'), lang('TenantMisc.report' . ucfirst($data['report_type']))],
            [lang('Reports.period'), $data['start_date'], $data['end_date']],
        ];
        foreach ($data['scope'] as $label => $value) $lines[] = [$label, $value];
        return $lines;
    }

    private function generateReportHTML(array $data): \Generator
    {
        $arabic = $this->request->getLocale() === 'ar';
        yield '<!DOCTYPE html>
<html lang="' . ($arabic ? 'ar' : 'en') . '" dir="' . ($arabic ? 'rtl' : 'ltr') . '">
<head>
    <meta charset="UTF-8">
    <title>' . $this->html(lang('TenantMisc.reportsAnalyticsTitle')) . ' · ' . $this->html(date('Y-m-d')) . '</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        .header { text-align: center; margin-bottom: 30px; border-bottom: 2px solid #333; padding-bottom: 20px; }
        .section { margin-bottom: 30px; }
        .section h2 { color: #333; border-bottom: 1px solid #ccc; padding-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: start; overflow-wrap: anywhere; }
        th { background-color: #f2f2f2; font-weight: bold; }
        .summary { display: flex; flex-wrap: wrap; gap: 20px; margin-bottom: 20px; }
        .summary-item { background: #f9f9f9; padding: 15px; border-radius: 5px; min-width: 200px; }
        .summary-item h3 { margin: 0 0 10px 0; color: #333; }
        .summary-item p { margin: 0; font-size: 18px; font-weight: bold; color: #666; }
    </style>
</head>
<body>
    <div class="header">
        <h1>' . $this->html(lang('TenantMisc.reportsAnalyticsTitle')) . '</h1>';
        foreach ($this->exportHeader($data) as $line) {
            yield '<p>' . implode(' · ', array_map(fn($cell) => '<bdi>' . $this->html($cell) . '</bdi>', $line)) . '</p>';
        }
        yield '</div>';

        if (isset($data['reports']['summary'])) {
            yield '<div class="section">
                <h2>' . $this->html(lang('TenantMisc.summaryStatistics')) . '</h2>
                <div class="summary">';
            
            foreach ($this->exportSummary($data) as [$label, $value]) {
                $displayValue = $value === null ? lang('Finance.providerCurrencyUnavailable') : (is_iterable($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (is_numeric($value) ? number_format((float) $value, 2) : (string) $value));
                yield '<div class="summary-item">
                    <h3>' . $this->html($label) . '</h3>
                    <p>' . $this->html($displayValue) . '</p>
                </div>';
            }
            
            yield '</div></div>';
        }

        foreach (['patients','examinations','appointments','treatments'] as $type) {
            if (!isset($data['reports'][$type])) continue;
            yield '<table>';
            foreach ($this->exportTable($type, $data['reports'][$type], $data['labels'], true) as $index => $line) {
                $tag = $index === 0 ? 'th' : 'td';
                yield $index === 0 ? '<thead><tr>' : '<tr>';
                foreach ($line as $cell) {
                    yield '<' . $tag . '><bdi>' . $this->html((string) $cell) . '</bdi></' . $tag . '>';
                }
                yield $index === 0 ? '</tr></thead><tbody>' : '</tr>';
            }
            yield '</tbody></table>';
        }

        if (isset($data['reports']['transactions']) && is_iterable($data['reports']['transactions'])) {
            yield '<div class="section">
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
                yield '<tr>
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
            
            yield '</tbody></table></div>';
        }

        yield '</body></html>';
        
    }

    private function generateReportCSV(array $data): \Generator
    {
        yield $this->csvLine([lang('TenantMisc.reportsAnalyticsTitle')]);
        foreach ($this->exportHeader($data) as $line) yield $this->csvLine($line);
        yield "\n";

        if (isset($data['reports']['summary'])) {
            yield $this->csvLine([lang('TenantMisc.summaryStatistics')]);
            yield $this->csvLine([lang('Reports.metric'), lang('Reports.value')]);
            
            foreach ($this->exportSummary($data) as [$label, $value]) {
                $value ??= lang('Finance.providerCurrencyUnavailable');
                yield $this->csvLine([$label, is_numeric($value) ? number_format((float) $value, 2, '.', '') : (string) $value]);
            }
            yield "\n";
        }

        foreach (['patients','examinations','appointments','treatments'] as $type) {
            if (!isset($data['reports'][$type])) continue;
            yield $this->csvLine([lang('TenantMisc.report' . ucfirst($type))]);
            foreach ($this->exportTable($type, $data['reports'][$type], $data['labels'], false) as $line) {
                yield $this->csvLine($line);
            }
        }

        if (isset($data['reports']['transactions']) && is_iterable($data['reports']['transactions'])) {
            yield "\n" . $this->csvLine([lang('TenantMisc.financialTransactions')]);
            yield $this->csvLine([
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
                yield $this->csvLine([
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

        if (isset($data['reports']['ar_aging_summary']) && is_iterable($data['reports']['ar_aging_summary'])) {
            $s = $data['reports']['ar_aging_summary'];
            yield "\n" . $this->csvLine([lang('TenantMisc.arAgingDistribution')]);
            yield $this->csvLine([lang('TenantMisc.bucket'), lang('TenantMisc.totalAmount')]);
            foreach ([
                'current' => lang('TenantMisc.current'),
                'days_1_30' => lang('TenantMisc.days1to30'),
                'days_31_60' => lang('TenantMisc.days31to60'),
                'days_61_90' => lang('TenantMisc.days61to90'),
                'days_91_plus' => lang('TenantMisc.days91Plus'),
                'total_balance_due' => lang('TenantMisc.totalAmount'),
            ] as $key => $label) {
                yield $this->csvLine([$label, $s[$key] ?? lang('Finance.historicalBalanceUnavailable')]);
            }
        }

        if (isset($data['reports']['ar_aging_detail']) && is_iterable($data['reports']['ar_aging_detail'])) {
            yield "\n" . $this->csvLine([lang('TenantMisc.arAgingDetail')]);
            yield $this->csvLine([
                lang('TenantMisc.invoice'),
                lang('TenantMisc.patient'),
                lang('TenantMisc.dueDate'),
                lang('TenantMisc.daysPastDue'),
                lang('TenantMisc.bucket'),
                lang('TenantMisc.balanceDue'),
            ]);
            foreach ($data['reports']['ar_aging_detail'] as $row) {
                yield $this->csvLine([
                    $row['transaction_id'] ?? ('#' . ($row['id'] ?? '')),
                    trim((string) (($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))),
                    $row['due_date'] ?? '',
                    $row['days_past_due'] ?? 0,
                    $this->localizeAgingBucket((string) ($row['aging_bucket'] ?? 'current')),
                    $row['balance_due'] ?? 0,
                ]);
            }
        }

        if (isset($data['reports']['provider_payout_breakdown']) && is_iterable($data['reports']['provider_payout_breakdown'])) {
            yield "\n" . $this->csvLine(['PROVIDER PAYOUT BREAKDOWN']);
            yield $this->csvLine(['Provider', 'Payout Count', 'Gross', 'Provider Share', 'Provider Paid', 'Provider Balance', 'Currency']);
            foreach ($data['reports']['provider_payout_breakdown'] as $row) {
                yield $this->csvLine([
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

        if (isset($data['reports']['provider_payout_rows']) && is_iterable($data['reports']['provider_payout_rows'])) {
            yield "\n" . $this->csvLine(['PROVIDER PAYOUT ROWS']);
            yield $this->csvLine(['Transaction', 'Patient #', 'Patient', 'Provider', 'Status', 'Gross', 'Provider Share', 'Paid', 'Balance', 'Currency']);
            foreach ($data['reports']['provider_payout_rows'] as $row) {
                yield $this->csvLine([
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
    }
}
