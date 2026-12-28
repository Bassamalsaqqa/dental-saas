<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\PatientWhatsAppModel;
use App\Models\WhatsAppOptoutModel;
use CodeIgniter\Database\BaseConnection;

/** Synthetic permission ledger. No production permission or dispatch authority. */
final class PatientMessagingPermission
{
    private const NOTICE = 'simulation-appointments-v1';

    public function __construct(private BaseConnection $db) {}

    private function latest(int $clinic, int $patient): ?array
    {
        return $this->db->table('activity_logs')->select('id,user_id,metadata,created_at')->where([
            'clinic_id'=>$clinic, 'entity_type'=>'patient', 'entity_id'=>$patient, 'action'=>'wa_permission_demo',
        ])->orderBy('id','DESC')->get(1)->getRowArray();
    }

    private static function binding(array $contact): string
    {
        return hash('sha256', json_encode(array_map(static fn($key) => $contact[$key] ?? null,
            ['clinic_id','id','patient_id','wa_number','verified_at','resolution_status','updated_at','bsuid','parent_bsuid']), JSON_THROW_ON_ERROR));
    }

    /** Inbound replies must still have one confirmed chart owner at the time of routing. */
    public function exclusiveRecipient(int $clinic, int $patient, string $number): bool
    {
        if (ENVIRONMENT !== 'testing' || $clinic !== (int)session('active_clinic_id')
            || session('global_mode') !== false || session('is_impersonating')) return false;
        $rows = $this->db->table('patient_whatsapp')->where(['clinic_id'=>$clinic,'patient_id'=>$patient])
            ->get(2)->getResultArray();
        return count($rows) === 1 && PatientWhatsAppContact::normalize((string)$rows[0]['wa_number']) === $number
            && $this->review($clinic,$patient,$rows[0])['verified']
            && $this->db->table('patients')->where(['clinic_id'=>$clinic,'id'=>$patient,'deleted_at'=>null])->countAllResults() === 1;
    }

    private function sharedNumber(int $clinic, int $patient, string $number): bool
    {
        // Indexed canonical matches first. Compare legacy formatting with the registration rule.
        $others = $this->db->table('patient_whatsapp')->where(['clinic_id'=>$clinic,'patient_id !='=>$patient]);
        if ((clone $others)->whereIn('wa_number', [$number, substr($number, 1)])->get(1)->getRowArray()) {
            return true;
        }
        $legacy = $others->select('wa_number')->where("wa_number REGEXP '[^+0-9]'", null, false)->get();
        while ($row = $legacy->getUnbufferedRow('array')) {
            if (PatientWhatsAppContact::normalize($row['wa_number']) === $number) {
                return true;
            }
        }
        return false;
    }

    public function review(int $clinic, int $patient, array $contact): array
    {
        if (ENVIRONMENT !== 'testing' || (int)$contact['clinic_id'] !== $clinic || (int)$contact['patient_id'] !== $patient) {
            throw new \DomainException('Invalid permission scope.');
        }
        $last = $this->latest($clinic, $patient);
        $prior = json_decode($last['metadata'] ?? '{}', true, flags:JSON_THROW_ON_ERROR);
        $binding = self::binding($contact);
        $blocked = (new WhatsAppOptoutModel($this->db))->blocksRecipient($clinic, $patient, $contact);
        $number = PatientWhatsAppContact::normalize((string)$contact['wa_number']);
        $verified = $number && in_array($contact['wa_number'], [$number, substr($number, 1)], true) && !$blocked && $contact['resolution_status'] === 'verified' && !empty($contact['verified_at'])
            && !$this->sharedNumber($clinic, $patient, $number);
        return ['method'=>$prior['method'] ?? null, 'recorded'=>$last['created_at'] ?? null,
            'actor'=>$last['user_id'] ?? null, 'notice'=>self::NOTICE, 'language'=>$prior['language'] ?? null, 'revision'=>hash('sha256', $binding.':'.($last['id'] ?? 0)), 'verified'=>$verified, 'blocked'=>$blocked,
            'granted'=>$verified && ($prior['binding'] ?? '') === $binding && ($prior['notice'] ?? '') === self::NOTICE
                && ($prior['action'] ?? '') === 'grant' && is_array($prior['purposes'] ?? null)
                && in_array($prior['method'] ?? '', ['verbal','written'], true)
                && in_array($prior['language'] ?? '', ['ar','en'], true) ? $prior['purposes'] : []];
    }

    /** Resolve the chart again both at enqueue and immediately before simulated delivery. */
    public function authorization(int $clinic, array $identity, string $purpose): array
    {
        if (ENVIRONMENT !== 'testing' || $clinic !== (int) session('active_clinic_id')
            || session('global_mode') !== false || session('is_impersonating')) {
            throw new \DomainException('CONSENT_REQUIRED');
        }
        $patient = $identity['id'];
        $rows = $this->db->table('patient_whatsapp')->where(['clinic_id'=>$clinic,'patient_id'=>$patient])
            ->get(2)->getResultArray();
        if (count($rows) !== 1 || !$this->db->table('patients')->where([
            'clinic_id'=>$clinic,'id'=>$patient,'deleted_at'=>null,
        ])->countAllResults()) {
            throw new \DomainException('VERIFY_RECIPIENT');
        }
        $review = $this->review($clinic, $patient, $rows[0]);
        if ($review['blocked']) throw new \DomainException('WITHDRAWN');
        if ($identity['relationship'] !== 'self'
            || PatientWhatsAppContact::normalize((string)$rows[0]['wa_number']) !== $identity['number']
            || !in_array($purpose, $review['granted'], true)
            || !in_array($review['language'], ['ar', 'en'], true)) {
            throw new \DomainException('CONSENT_REQUIRED');
        }
        return ['language'=>$review['language'], 'revision'=>$review['revision']];
    }

    public function record(int $clinic, int $patient, int $actor, array $input): void
    {
        if (ENVIRONMENT !== 'testing' || $clinic < 1 || $patient < 1 || $actor < 1
            || $actor !== (int)session('user_id') || $clinic !== (int)session('active_clinic_id')
            || session('global_mode') !== false || session('is_impersonating')) {
            throw new \DomainException('Outside clinic.');
        }
        (new PatientWhatsAppModel($this->db))->withIdentityLock($clinic, function () use ($clinic,$patient,$actor,$input) {
            SchedulingAuthorityLocks::acquire($this->db, $clinic, [$actor], definitions:true);
            $access = new PermissionService($this->db);
            if (!$access->allowsClinicWork($actor, $clinic) || !$access->hasPermission($actor,'patients','edit')
                || !$access->hasPermission($actor,'patients','view')) throw new \DomainException('Not permitted.');
            $scope = ['clinic_id'=>$clinic,'patient_id'=>$patient];
            $owner = $this->db->table('patients')->where(['clinic_id'=>$clinic,'id'=>$patient,'deleted_at'=>null])->get()->getRowArray();
            $contacts = $this->db->table('patient_whatsapp')->where($scope)->get(2)->getResultArray();
            if (!$owner || count($contacts) !== 1) throw new \DomainException('Review contact.');
            $contact = $contacts[0];
            $review = $this->review($clinic,$patient,$contact);
            if (($input['permission_revision'] ?? '') !== $review['revision']
                || ($input['record_revision'] ?? '') !== PatientWhatsAppContact::revision($owner,$contact)) {
                throw new \DomainException('Review changed.');
            }
            $action = $input['action'] ?? '';
            $event = ['action'=>$action,'binding'=>self::binding($contact),'notice'=>self::NOTICE];
            if ($action === 'withdraw') {
                // Suppress the address even when a formatted historical contact moves to another chart.
                $contact['wa_number'] = PatientWhatsAppContact::normalize((string)$contact['wa_number']) ?? $contact['wa_number'];
                if (!(new WhatsAppOptoutModel($this->db))->insert($scope + ['source'=>'manual']
                    + array_intersect_key($contact, array_flip(['wa_number','bsuid','parent_bsuid'])))) {
                    throw new \RuntimeException('Withdrawal not saved.');
                }
            } elseif ($action === 'grant') {
                $purposes = $input['purposes'] ?? [];
                if (!$review['verified'] || ($input['self'] ?? '') !== '1' || !$purposes || !is_array($purposes)
                    || !array_is_list($purposes) || count($purposes) > 2
                    || !in_array($input['method'] ?? '', ['verbal','written'], true)
                    || !in_array($input['language'] ?? '', ['ar','en'], true)) throw new \DomainException('Permission incomplete.');
                foreach ($purposes as $purpose) {
                    if (!in_array($purpose, PatientWhatsAppSimulation::PURPOSES, true)) throw new \DomainException('Unsupported purpose.');
                }
                $event += ['purposes'=>array_values(array_unique($purposes)), 'language'=>$input['language'],
                    'method'=>$input['method'], 'relationship'=>'self'];
            } else {
                throw new \DomainException('Unknown action.');
            }
            if (!$this->db->table('activity_logs')->insert(['clinic_id'=>$clinic,'user_id'=>$actor,
                'entity_type'=>'patient','entity_id'=>$patient,'action'=>'wa_permission_demo',
                'metadata'=>json_encode($event, JSON_THROW_ON_ERROR)])) throw new \RuntimeException('Audit failed.');
        }, true);
    }
}
