<?php
$distribution = $visits === 24 ? [6,8,6,4] : [101,103,101,20];
$clinical = ['examinations','appointments','treatments','prescriptions'];
$tables += [
    'examinations'=>'clinic_id patient_id examination_id examination_date examination_type chief_complaint status created_by',
    'treatments'=>'clinic_id patient_id treatment_id treatment_name treatment_type treatment_description start_date estimated_duration status cost created_by',
    'prescriptions'=>'clinic_id patient_id prescription_id medication_name dosage frequency duration instructions prescribed_date expiry_date status created_by',
    'clinical_charge_lines'=>'clinic_id',
];

function seedHistory($db, $insert, $clinic, $foreign, $focus, $other, $actor, $distribution, $clinical, $dir): void
{
    $neighbor = (int)$db->table('patients')->where(['clinic_id'=>$clinic,'patient_id'=>'PERFP1'])->get()->getRow('id');
    need($neighbor > 0 && $neighbor !== $focus);
    $keys = [];
    // Insert controls first so their source IDs do not depend on profile size.
    foreach ([[$clinic,$neighbor,'NeighborSentinel'],[$foreign,$other,'ForeignSentinel'],[$clinic,$focus,'Record']] as [$cid,$patient,$prefix]) {
        foreach ($clinical as $rank=>$table) {
            $count = $patient === $focus ? $distribution[$rank] : 1;
            for ($i=0; $i<$count; $i++) {
                $date = (new DateTimeImmutable('2026-01-01'))->modify('-'.intdiv($i,4).' days')->format('Y-m-d');
                $code = $prefix[0].$rank.'X'.$i;
                $label = $prefix.$code.($rank === 1 && $i === 62 ? ' SparseNeedle' : '');
                $fields = match ($table) {
                    'examinations'=>['examination_id'=>$code,'examination_date'=>$date,'examination_type'=>'initial',
                        'chief_complaint'=>$label,'status'=>'completed','created_by'=>$actor],
                    'appointments'=>['appointment_id'=>$code,'appointment_date'=>$date,
                        'appointment_time'=>['14:00:00','09:00:00','09:00:00','12:00:00'][$i%4],
                        'duration'=>30,'appointment_type'=>'consultation','status'=>'completed','notes'=>$label],
                    'treatments'=>['treatment_id'=>$code,'treatment_name'=>'Synthetic','treatment_type'=>'cleaning',
                        'treatment_description'=>$label,'start_date'=>$date,'estimated_duration'=>30,
                        'status'=>'active','cost'=>0,'created_by'=>$actor],
                    'prescriptions'=>['prescription_id'=>$code,'medication_name'=>'Synthetic','dosage'=>'Test',
                        'frequency'=>'Test','duration'=>'Test','instructions'=>$label,'prescribed_date'=>$date,
                        'expiry_date'=>'2026-02-01','status'=>'active','created_by'=>$actor],
                };
                $id = $insert($table, ['clinic_id'=>$cid,'patient_id'=>$patient]+$fields);
                need($id > 0);
                if ($patient === $focus) {
                    $keys[$table][] = $id;
                }
            }
        }
    }
    need(file_put_contents($dir.'/history',json_encode($keys, JSON_THROW_ON_ERROR)) > 0);
}
