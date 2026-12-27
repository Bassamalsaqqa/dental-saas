<?php
namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Earlier clinical text belongs to the patient file, never to the general activity feed. */
final class ClinicalVersions
{
    private const FIELDS = [
        'examination' => ['examination_type','examination_date','chief_complaint','history_of_present_illness',
            'medical_history','dental_history','health_update_medical_changes','health_update_medication_changes',
            'health_update_allergies_reactions','health_update_pregnancy','health_update_current_symptoms',
            'health_update_details','clinical_findings','diagnosis','prognosis','recommendations','examination_notes'],
        'treatment' => ['treatment_name','treatment_type','tooth_number','tooth_numbers','treatment_description',
            'treatment_notes','materials_used','start_date','estimated_duration','end_date','completion_date'],
        'prescription' => ['medication_name','dosage','frequency','duration','instructions','prescribed_date','expiry_date'],
    ];

    public function __construct(private BaseConnection $db) {}

    /** Caller holds the row lock through commit. Read back the actual saved fields. */
    public function retain(string $kind, array $prior, int $actor, ?array $saved = null, ?array $procedure = null): void
    {
        if (!$this->db->tableExists('clinical_versions')) return;
        if ($actor < 1 || $this->db->transDepth !== 1 || !isset(self::FIELDS[$kind])) {
            throw new \RuntimeException('A locked clinical edit is required.');
        }
        $scope = ['clinic_id'=>$prior['clinic_id'], 'id'=>$prior['id']];
        $saved ??= $this->db->table($kind.'s')->where($scope)->get()->getRowArray();
        if (!$saved || array_diff_assoc($scope, $saved)) throw new \RuntimeException('Clinical update unavailable.');
        $fields = array_flip([...self::FIELDS[$kind], 'status', 'treating_name_snapshot', 'treating_user_id', 'patient_id']);
        $before = array_intersect_key($prior, $fields);
        if ($before === array_intersect_key($saved, $fields)) return;
        if ($procedure !== null) {
            $before['procedure'] = array_intersect_key($procedure, array_flip([
                'id','procedure_name','procedure_code','tooth_numbers','provider_type','provider_user_id','provider_name_snapshot',
            ]));
        }
        if (!$this->db->table('clinical_versions')->insert([
            'clinic_id'=>$prior['clinic_id'], 'record_kind'=>$kind, 'record_id'=>$prior['id'],
            'patient_id'=>$prior['patient_id'], 'changed_by'=>$actor, 'changed_at'=>gmdate('Y-m-d H:i:s'),
            'previous_json'=>json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ])) throw new \RuntimeException('Cannot retain the previous clinical version.');
    }

    public function page(string $kind, array $row, mixed $requested): ?array
    {
        $clinic = (int)session('active_clinic_id');
        if (!$clinic || (int)$row['clinic_id'] !== $clinic || !isset(self::FIELDS[$kind])
            || !has_permission($kind.'s', 'edit') || !$this->db->tableExists('clinical_versions')) return null;
        $page = ClinicSchedulingSettings::positiveInt($requested, 100000) ?? 0;
        $path = site_url($kind.'/'.(int)$row['id']);
        if (!$page) return compact('path','page','kind');
        $rows = $this->db->table('clinical_versions v')
            ->select('v.changed_at, v.previous_json, u.first_name, u.last_name')
            ->join('users u','u.id=v.changed_by','left')
            ->where(['v.clinic_id'=>$clinic,'v.patient_id'=>$row['patient_id'],'v.record_kind'=>$kind,'v.record_id'=>$row['id']])
            ->orderBy('v.id','DESC')->get(11, ($page-1)*10)->getResultArray();
        $more = count($rows)>10;
        if ($more) array_pop($rows);
        $zone = (new ClinicSchedulingSettings($this->db))->timezone($clinic);
        $entries = [];
        foreach ($rows as $version) {
            $record = json_decode($version['previous_json'], true, 512, JSON_THROW_ON_ERROR);
            $values = array_intersect_key($record, array_flip([...self::FIELDS[$kind],'status','treating_name_snapshot']));
            if ($kind === 'prescription' && ($medicines = PrescriptionMedicines::rows($record))) {
                unset($values['dosage'],$values['frequency'],$values['duration']);
                $values['medication_name'] = implode("\n",array_map(static fn($medicine) => implode(' · ',
                    array_map(static fn($key)=>PrescriptionMedicines::display($medicine,$key), ['name','dosage','frequency','duration'])
                ), $medicines));
            }
            $entries[] = [
                'author'=>trim($version['first_name'].' '.$version['last_name']) ?: lang('Finance.unknown'),
                'at'=>(new \DateTimeImmutable($version['changed_at'], new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i'),
                'fields'=>array_filter($values, static fn($value)=>is_scalar($value) && (string)$value !== ''),
            ];
        }
        return compact('path','page','entries','more','kind');
    }
}
