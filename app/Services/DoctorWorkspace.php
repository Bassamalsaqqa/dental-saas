<?php

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use CodeIgniter\Database\BaseConnection;

/** Each tab reads its source directly. A patient is listed once across permitted sources. */
final class DoctorWorkspace
{
    private const SOURCES = [
        'appointments' => 'appointment_date',
        'examinations' => 'examination_date',
        'treatments' => 'start_date',
        'prescriptions' => 'prescribed_date',
    ];

    public function __construct(private BaseConnection $db) {}

    public static function returnTarget(mixed $target, string $tab): ?string
    {
        if (!is_string($target) || (!isset(self::SOURCES[$tab]) && !in_array($tab, ['patients','finance'], true))) return null;
        return preg_match('#^users/[1-9][0-9]*\?tab=' . $tab . '&page=[1-9][0-9]{0,5}$#D', $target)
            && has_permission('users', 'view') ? $target : null;
    }

    private function canLink(int $clinic): bool
    {
        $actor = (int) session('user_id');
        $permissions = new PermissionService($this->db);
        return ApiRuntimeContext::getUserId() === null && ApiRuntimeContext::getClinicId() === null
            && $permissions->allowsClinicWork($actor, $clinic) && $permissions->maySeeTeamEarnings($actor, 'edit')
            && $permissions->hasPermission($actor, 'users', 'view') && $permissions->hasPermission($actor, 'users', 'edit')
            && $permissions->hasPermission($actor, 'finance', 'view') && $permissions->hasPermission($actor, 'finance', 'edit')
            && (new FinanceEmployeePayees($this->db))->writable();
    }

    public function linkEmployee(int $clinic, int $doctor, ?int $employee, int $actor): bool
    {
        if (!$this->canLink($clinic) || $actor <= 0 || ($employee !== null && $employee <= 0) || $this->db->transDepth || !$this->db->transBegin()) {
            return false;
        }
        try {
            $this->db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$clinic]);
            SchedulingAuthorityLocks::acquire($this->db, $clinic, [$actor, $doctor], platform: session('is_impersonating') === true);
            if ((int) session('user_id') !== $actor || !$this->canLink($clinic)) {
                $this->db->transRollback();
                return false;
            }
            $directory = new ProviderDirectoryService($this->db);
            $person = $directory->findBookable($clinic, $doctor, true);
            if ($person && $employee === null) {
                if (!(new FinanceEmployeePayees($this->db))->create($clinic, $actor, $person['name'])) {
                    throw new \RuntimeException('Employee creation failed.');
                }
                $employee = (int) $this->db->insertID();
            }
            $payee = $this->db->query('SELECT employee_id FROM clinic_employees
                WHERE clinic_id = ? AND employee_id = ? AND is_active = 1 FOR UPDATE', [$clinic, $employee])->getRowArray();
            $taken = $this->db->table('clinic_doctor_employees')->where('clinic_id', $clinic)
                ->groupStart()->where('user_id', $doctor)->orWhere('employee_id', $employee)->groupEnd()->countAllResults();
            if (!$person || !$payee || $taken || !$this->db->table('clinic_doctor_employees')->insert([
                'clinic_id' => $clinic, 'user_id' => $doctor, 'employee_id' => $employee,
                'linked_by' => $actor, 'linked_at' => date('Y-m-d H:i:s'),
            ]) || !(new ControlPlaneAuditService(new \App\Models\ControlPlaneAuditModel($this->db)))->logEvent('doctor_payroll_link', [
                'actor_user_id'=>$actor, 'route'=>"/users/$doctor/employee", 'method'=>'POST',
                'metadata'=>['clinic_id'=>$clinic, 'target_user_id'=>$doctor, 'employee_id'=>$employee],
            ], true) || !$this->db->transStatus() || !$this->db->transCommit()) {
                $this->db->transRollback();
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    private function payroll(int $clinic, int $doctor): array
    {
        $payees = new FinanceEmployeePayees($this->db);
        $link = $this->db->table('clinic_doctor_employees')->where(['clinic_id'=>$clinic, 'user_id'=>$doctor])->get()->getRowArray();
        if ($link) {
            $employee = $payees->directory($clinic)->where('employee_id', $link['employee_id'])->get()->getRowArray();
            $statement = $this->db->table('finance_employee_payees')->where(['clinic_id'=>$clinic, 'employee_id'=>$link['employee_id']])->countAllResults() > 0;
            $summary = $statement ? $payees->salarySummary($clinic, (int) $link['employee_id']) : [];
            return compact('employee', 'statement', 'summary');
        }
        if (!$this->canLink($clinic)) return [];
        $available = $payees->directory($clinic, true)
            ->whereNotIn('employee_id', $this->db->table('clinic_doctor_employees')->select('employee_id')->where('clinic_id', $clinic))
            ->orderBy('display_name')->orderBy('employee_id')->get()->getResultArray();
        return compact('available');
    }

    public function read(int $clinic, int $doctor, string $requested, int $page): array
    {
        $sources = array_filter(self::SOURCES, static fn($key) => has_permission($key, 'view'), ARRAY_FILTER_USE_KEY);
        $patients = has_permission('patients', 'view');
        $tabs = array_keys($sources);
        if ($patients && $sources) $tabs[] = 'patients';
        if (has_permission('finance', 'view') && (new PermissionService($this->db))->maySeeTeamEarnings((int)session('user_id'))) {
            $tabs[] = 'finance';
        }
        $tabs[] = 'profile';
        $tab = in_array($requested, $tabs, true) ? $requested : $tabs[0];
        $page = max(1, min(100000, $page));
        $rows = [];
        $more = false;
        $query = null;
        foreach ($sources as $table => $date) {
            if ($tab !== $table && $tab !== 'patients') continue;
            $visit = $table === 'appointments';
            $source = $visit ? (new AppointmentEffectiveSchedule($this->db))->builder('r') : $this->db->table("$table r");
            $source->where('r.clinic_id', $clinic)->where('r.deleted_at', null)
                ->where($visit ? 'r.provider_user_id' : 'r.treating_user_id', $doctor);
            if ($patients) {
                $source->join('patients p', 'p.clinic_id = r.clinic_id AND p.id = r.patient_id')
                    ->where('p.deleted_at', null)->select('p.first_name, p.last_name, p.patient_id AS patient_number');
            }
            if ($tab === 'patients') {
                $source->distinct()->select('p.id');
                $query = $query ? $query->union($source) : $source;
            } else {
                $query = $source->select("r.id, r.$date AS record_date");
                if ($visit) $query->select('r.appointment_time, r.room_name_snapshot');
                if ($table === 'treatments') $query->select('r.treatment_name, r.treatment_type');
            }
        }
        if ($query) {
            $list = $this->db->newQuery()->fromSubquery($query, 'records');
            if ($tab === 'patients') $list->orderBy('first_name')->orderBy('last_name');
            else $list->orderBy('record_date', 'DESC');
            $rows = $list->orderBy('id', 'DESC')->limit(101, ($page - 1) * 100)->get()->getResultArray();
            if (count($rows) > 100) {
                array_pop($rows);
                $more = true;
            }
        }
        $payroll = $tab === 'finance' ? $this->payroll($clinic, $doctor) : [];
        return compact('tabs', 'tab', 'page', 'rows', 'more', 'payroll');
    }
}
