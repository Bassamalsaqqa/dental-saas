<?php

declare(strict_types=1);
namespace App\Services;
use App\Libraries\ClinicSettingsReview;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use CodeIgniter\Database\BaseConnection;

/** Checked clinic-first settings writes serialize with bookings and provider profiles. */
class ClinicSchedulingConfigurationService
{
    protected BaseConnection $db;
    protected ?ScheduleImpactService $impactService;
    public function __construct(?BaseConnection $db = null, ?ScheduleImpactService $impactService = null) { $this->db = $db ?? \Config\Database::connect(); $this->impactService=$impactService; }

    // Direct service callers can configure hours without a browser form. Settings
    // always supplies the original review, including on proof refresh and apply.
    public function configureHours(int $clinicId, array $input, int $actorId, ?array $impactProof = null, ?string $revision = null): array
    {
        $db = $this->db;
        $fail = static fn(string $key): array => ['success' => false, 'message' => lang('DoctorScheduleSettings.' . $key)];
        if ($db->transDepth !== 0) {
            return $fail('saveFailed');
        }
        try {
            if (!$db->transBegin()) return $fail('saveFailed');
            $impactService = $this->impactService ?? new ScheduleImpactService($db);
            // 1. Lock clinic FIRST and establish shared consistent lock ordering immediately
            $impactService->lockState($clinicId, null, $actorId);
            $clinic = $db->query('SELECT id, status FROM clinics WHERE id = ?', [$clinicId])->getRowArray();
            if (!$clinic || $clinic['status'] !== 'active' || !$this->canEditScheduling($db, $clinicId, $actorId)) {
                throw new \DomainException('forbidden');
            }
            $settings = $db->table('settings')->where('clinic_id', $clinicId)->get()->getResultArray();
            $values = [];
            foreach ($settings as $row) $values[$row['setting_key']] = $row;
            $beforeConfig = self::hoursFromRows($values);
            if ($revision !== null) {
                RecordRevision::check($revision, ClinicSettingsReview::revision('hours', $clinicId, $beforeConfig));
            }
            unset($input[config('Security')->tokenName]);
            $data = $impactService->validateProposedHoursDto($input, $clinicId);
            // Schedule Impact Verification Hook under the clinic lock (forUpdate=false to avoid redundant lockState call)
            $report = $impactService->generateReport($db, $clinicId, 'clinic_hours', $data, null, false);

            $token = $impactProof['token'] ?? ($input['impact_proof_token'] ?? null);
            $acknowledged = $impactProof['acknowledged'] ?? ($input['acknowledged'] ?? null);
            $dispositions = (array) ($impactProof['dispositions'] ?? ($input['dispositions'] ?? []));
            $hasProofInput = ($token !== null) || ($acknowledged !== null) || !empty($dispositions);

            if ($report['after_conflicts_count'] > 0 || $hasProofInput) {
                $validationError = $impactService->validateProofAndDispositions(
                    $db,
                    $clinicId,
                    $actorId,
                    'clinic_hours',
                    $data,
                    null,
                    $token,
                    $acknowledged,
                    $dispositions,
                    $report
                );
                if ($validationError !== null) {
                    throw new \DomainException($validationError);
                }
            }

            foreach ($data as $key => $value) {
                $payload = ['clinic_id' => $clinicId, 'setting_key' => $key, 'setting_value' => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value,
                    'setting_type' => is_array($value) ? 'json' : 'string', 'updated_at' => date('Y-m-d H:i:s')];
                if (isset($values[$key])) {
                    $saved = $db->table('settings')->where('id', $values[$key]['id'])->where('clinic_id', $clinicId)->update($payload);
                } else {
                    $payload['created_at'] = $payload['updated_at'];
                    $saved = $db->table('settings')->insert($payload);
                }
                if (!$saved) throw new \RuntimeException('Settings write failed');
            }

            $impactService->recordAuditEvidence(
                $db,
                $clinicId,
                $actorId,
                'clinic_hours',
                null,
                $beforeConfig,
                $data,
                $report,
                $dispositions
            );

            $this->auditHours($clinicId, $actorId, true);
            if ($db->transDepth !== 1 || !$db->transStatus() || !$db->transCommit()) throw new \RuntimeException('Commit failed');

            // Consume proof ONLY AFTER checked transCommit succeeds
            $impactService->consumeProof($clinicId, 'clinic_hours', null);

            return ['success' => true, 'message' => lang('DoctorScheduleSettings.saved')];
        } catch (\Throwable $e) {
            if ($db->transDepth > 0) $db->transRollback();
            if ($e instanceof RecordChanged) return ['success' => false, 'message' => lang('Settings.changed'), 'changed' => true];
            if ($e instanceof \DomainException) return $fail($e->getMessage());
            log_message('error', 'Scheduling settings transaction failed.');
            return $fail('saveFailed');
        }
    }

    private static function hoursFromRows(array $rows): array
    {
        $hours = ClinicSettingsReview::HOURS;
        foreach (array_keys($hours) as $key) {
            $value = $rows[$key]['setting_value'] ?? null;
            if ($value !== null) {
                $hours[$key] = $key === 'working_days' ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : $value;
            }
        }
        return $hours;
    }

    protected function auditHours(int $clinicId, int $actorId, bool $enabled): void
    {
        $audit = new ControlPlaneAuditService(new \App\Models\ControlPlaneAuditModel($this->db));
        if (!$audit->logEvent('doctor_scheduling_settings_update', ['actor_user_id' => $actorId, 'route' => '/settings/updateWorkingHours', 'method' => 'POST',
            'metadata' => ['clinic_id' => $clinicId, 'dynamic_enabled' => $enabled]], true)) throw new \RuntimeException('Audit failed');
    }

    protected function canEditScheduling(\CodeIgniter\Database\BaseConnection $db, int $clinicId, int $actorId): bool
    {
        $auth = new \App\Libraries\IonAuth();
        if ($clinicId <= 0 || $clinicId !== (int) session()->get('active_clinic_id') || $actorId <= 0 || !$auth->loggedIn() || (int) $auth->getUserId() !== $actorId
            || session()->get('global_mode') === true || session()->get('is_impersonating') === true || (int) session()->get('impersonated_clinic_id') > 0 || \App\Libraries\ApiRuntimeContext::getUserId() !== null
            || \App\Libraries\ApiRuntimeContext::getClinicId() !== null) return false;
        $actor = $db->query('SELECT id, active FROM users WHERE id = ? FOR UPDATE', [$actorId])->getRowArray();
        if (!$actor || (int) $actor['active'] !== 1) return false;
        $membership=$db->query('SELECT cu.role_id, cu.status, r.is_active, r.slug, r.clinic_id AS role_clinic_id FROM clinic_users cu JOIN roles r ON r.id=cu.role_id WHERE cu.clinic_id=? AND cu.user_id=? FOR UPDATE',[$clinicId,$actorId])->getRowArray();
        if(!$membership || $membership['status']!=='active' || (int)$membership['is_active']!==1 || $membership['slug']==='super_admin'
            || ($membership['role_clinic_id']!==null && (int)$membership['role_clinic_id']!==$clinicId))return false;
        return $db->query("SELECT rp.permission_id FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? AND rp.granted=1 AND p.module='settings' AND p.action IN ('edit','update') FOR UPDATE",[(int)$membership['role_id']])->getRowArray() !== null;
    }

    public function configureSystem(int $clinicId, array $data, int $actorId, ?string $revision = null): array
    {
        $db = $this->db;
        $fail = static fn(string $key): array => ['success' => false, 'message' => lang('DoctorScheduleSettings.' . $key)];
        if ($db->transDepth !== 0) return $fail('saveFailed');
        try {
            if (!$db->transBegin()) return $fail('saveFailed');
            $clinic = $db->query('SELECT id, status FROM clinics WHERE id = ? FOR UPDATE', [$clinicId])->getRowArray();
            SchedulingAuthorityLocks::acquire($db, $clinicId, [$actorId]);
            if (!$clinic || $clinic['status'] !== 'active' || !$this->canEditScheduling($db, $clinicId, $actorId)) throw new \DomainException('forbidden');
            $timezone=$data['timezone']??null;
            if (!is_string($timezone) || !in_array($timezone,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true)) throw new \DomainException('invalidInput');
            $rows = $db->query('SELECT id, setting_key, setting_value FROM settings WHERE clinic_id = ? ORDER BY id FOR UPDATE', [$clinicId])->getResultArray();
            $existingByKey = array_column($rows, null, 'setting_key');
            $current = array_column($rows, 'setting_value', 'setting_key');
            if ($revision !== null) {
                RecordRevision::check($revision, ClinicSettingsReview::revision('system', $clinicId, $current));
                if (array_diff_key($data, ClinicSettingsReview::SYSTEM)) throw new \DomainException('invalidInput');
            }
            $oldTimezone = $current['timezone'] ?? ClinicSettingsReview::SYSTEM['timezone'];
            if ($timezone!==$oldTimezone && $db->table('appointments')->where('clinic_id',$clinicId)->countAllResults()>0) throw new \DomainException('timezoneHasVisits');
            $allowed=['timezone','date_format','time_format','ui_language','currency','currency_position','finance_auto_post_inventory_cogs'];
            if (array_diff(array_keys($data),$allowed)) throw new \DomainException('invalidInput');
            foreach(['date_format'=>['Y-m-d','m/d/Y','d/m/Y'],'time_format'=>['24','12'],'ui_language'=>['en','ar'],
                'currency'=>['ILS','USD','JOD','EUR','GBP'],'currency_position'=>['before','after'],'finance_auto_post_inventory_cogs'=>['0','1',0,1]] as $key=>$options) {
                if(array_key_exists($key,$data) && !in_array($data[$key],$options,true)) throw new \DomainException('invalidInput');
            }
            foreach ($data as $key=>$value) {
                if (!is_scalar($value)) throw new \DomainException('invalidInput');
                $existing = $existingByKey[$key] ?? null;
                if ($key === 'currency' && $existing && $existing['setting_value'] === $value) {
                    continue;
                }
                $payload=['clinic_id'=>$clinicId,'setting_key'=>$key,'setting_value'=>(string)$value,'setting_type'=>'string','updated_at'=>date('Y-m-d H:i:s')];
                if($existing) $saved=$db->table('settings')->where('id',$existing['id'])->where('clinic_id',$clinicId)->update($payload);
                else { $payload['created_at']=$payload['updated_at']; $saved=$db->table('settings')->insert($payload); }
                if(!$saved)throw new \RuntimeException('Settings write failed');
            }
            $audit=new ControlPlaneAuditService(new \App\Models\ControlPlaneAuditModel($db));
            if(!$audit->logEvent('clinic_system_settings_update',['actor_user_id'=>$actorId,'route'=>'/settings/updateSystem','method'=>'POST','metadata'=>['clinic_id'=>$clinicId,'timezone'=>$timezone]],true))throw new \RuntimeException('Audit failed');
            if($db->transDepth!==1||!$db->transStatus()||!$db->transCommit())throw new \RuntimeException('Commit failed');
            return ['success'=>true,'message'=>lang('DoctorScheduleSettings.saved')];
        } catch(\Throwable $e) {
            if($db->transDepth>0)$db->transRollback();
            if ($e instanceof RecordChanged) return ['success' => false, 'message' => lang('Settings.changed'), 'changed' => true];
            if($e instanceof \DomainException)return $fail($e->getMessage());
            log_message('error','Clinic system settings transaction failed.');
            return $fail('saveFailed');
        }
    }
}
