<?php

namespace App\Models;

use App\Libraries\RecordChanged;
use App\Services\ChartEvidence;
use App\Services\ExaminationNoteGovernanceService;
use App\Services\OdontogramReview;
use App\Services\PatientWriteLock;

class OdontogramModel extends TenantAwareModel
{
    protected $table = 'odontograms';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'patient_id',
        'examination_id',
        'tooth_number',
        'tooth_position',
        'condition_type',
        'condition_description',
        'treatment_notes',
        'treatment_date',
        'treatment_status',
        'created_by',
        'created_at',
        'updated_at'
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $validationRules = [
        'patient_id' => 'required|integer',
        'tooth_number' => 'required|integer|greater_than[0]|less_than[33]',
        'tooth_position' => 'required|in_list[upper_right,upper_left,lower_left,lower_right]',
        'condition_type' => 'required|in_list[healthy,cavity,filling,crown,root_canal,extracted,implant,bridge,partial_denture,full_denture,other]',
        'treatment_status' => 'permit_empty|in_list[pending,in_progress,completed,needs_attention]'
    ];

    protected $validationMessages = [
        'patient_id' => [
            'required' => 'Patient is required',
            'integer' => 'Invalid patient selection'
        ],
        'tooth_number' => [
            'required' => 'Tooth number is required',
            'integer' => 'Tooth number must be a valid number',
            'greater_than' => 'Tooth number must be greater than 0',
            'less_than' => 'Tooth number must be less than 33'
        ],
        'tooth_position' => [
            'required' => 'Tooth position is required',
            'in_list' => 'Please select a valid tooth position'
        ],
        'condition_type' => [
            'required' => 'Condition type is required',
            'in_list' => 'Please select a valid condition type'
        ],
        'treatment_status' => [
            'required' => 'Treatment status is required',
            'in_list' => 'Please select a valid treatment status'
        ]
    ];

    protected $skipValidation = false;
    protected $cleanValidationRules = true;
    
    // Callbacks
    protected $allowCallbacks = true;
    protected $beforeInsert = ['setClinicId'];
    protected $afterInsert = [];

    public function getOdontogramByPatient($patientId)
    {
        return $this->where('patient_id', $patientId)
            ->where('examination_id', null)
            ->orderBy('tooth_number', 'ASC')
            ->findAll();
    }

    public function getOdontogramByExamination($examinationId)
    {
        return $this->where('examination_id', $examinationId)
            ->orderBy('tooth_number', 'ASC')
            ->findAll();
    }

    /**
     * Show the patient baseline during a visit while allowing visit-specific
     * rows to override individual teeth without mutating the baseline.
     */
    public function getEffectiveOdontogramForExamination(int $patientId, int $examinationId): array
    {
        $effective = [];

        $baseline = $this->getOdontogramByPatient($patientId);
        if (!ChartEvidence::valid($baseline)) {
            throw new \DomainException('Invalid chart baseline.');
        }
        foreach ($baseline as $row) {
            $row['inherited_from_baseline'] = true;
            $effective[(int) $row['tooth_number']] = $row;
        }

        // Scope before overlay so an inconsistent visit row cannot mask a valid baseline.
        $visit = $this->where('patient_id', $patientId)
            ->where('EXISTS (SELECT 1 FROM examinations e WHERE e.id = odontograms.examination_id
                AND e.clinic_id = odontograms.clinic_id AND e.patient_id = odontograms.patient_id)', null, false)
            ->getOdontogramByExamination($examinationId);
        if (!ChartEvidence::valid($visit)) {
            throw new \DomainException('Invalid visit chart.');
        }
        foreach ($visit as $row) {
            $row['inherited_from_baseline'] = false;
            $effective[(int) $row['tooth_number']] = $row;
        }

        ksort($effective, SORT_NUMERIC);

        return array_values($effective);
    }

    public function getEffectiveToothCondition(int $patientId, int $toothNumber, int $examinationId): ?array
    {
        $rows = $this->getEffectiveOdontogramForExamination($patientId, $examinationId);
        return array_column($rows, null, 'tooth_number')[$toothNumber] ?? null;
    }

    public function updateToothCondition($patientId, $toothNumber, $conditionData)
    {
        return $this->changeTeeth((int) $patientId, isset($conditionData['examination_id'])
            ? (int) $conditionData['examination_id'] : null,
            [$toothNumber => $conditionData['tooth_revision'] ?? null], $conditionData);
    }

    /** A null change removes only the reviewed layer. Check the full selection before writing. */
    public function changeTeeth(int $patient, ?int $visit, array $selection, ?array $changes): bool
    {
        $clinic = (int) session('active_clinic_id');
        try {
            return PatientWriteLock::run($this->db, $clinic, $patient,
                function () use ($clinic, $patient, $visit, $selection, $changes) {
                    if ($visit !== null) {
                        if (!$this->db->query('SELECT id FROM examinations
                            WHERE clinic_id = ? AND patient_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE',
                            [$clinic, $patient, $visit])->getRowArray()) {
                            return false;
                        }
                        (new ExaminationNoteGovernanceService($this->db))->assertUnsignedInTransaction($clinic, $visit);
                    }

                    // First snapshot read in the owned transaction, after all writer locks.
                    $rows = $visit === null ? $this->getOdontogramByPatient($patient)
                        : $this->getEffectiveOdontogramForExamination($patient, $visit);
                    OdontogramReview::check($selection, OdontogramReview::revisions($clinic, $patient, $visit, $rows));
                    $byTooth = array_column($rows, null, 'tooth_number');
                    foreach ($selection as $tooth => $_) {
                        $existing = $byTooth[$tooth] ?? null;
                        if (!empty($existing['inherited_from_baseline'])) {
                            $existing = null;
                        }
                        if ($changes === null) {
                            if ($existing && !$this->delete($existing['id'])) {
                                return false;
                            }
                        } elseif (!$this->writeTooth($patient, $tooth, $visit, $changes, $existing)) {
                            return false;
                        }
                    }
                    return true;
                }
            );
        } catch (RecordChanged $error) {
            throw $error;
        } catch (\DomainException $error) {
            return false;
        }
    }

    private function writeTooth(int $patientId, int $toothNumber, ?int $visit, array $conditionData, ?array $existing)
    {
        // Map the incoming data to match database fields
        $mappedData = [
            'patient_id' => $patientId,
            'examination_id' => $visit,
            'tooth_number' => $toothNumber,
            'tooth_position' => $this->getToothPosition($toothNumber),
            'condition_type' => $conditionData['condition_type'] ?? null,
            'condition_description' => $conditionData['condition_description'] ?? null,
            'treatment_notes' => $conditionData['treatment_notes'] ?? null,
            'treatment_date' => $conditionData['treatment_date'] ?? $existing['treatment_date'] ?? null,
            'treatment_status' => array_key_exists('treatment_status', $conditionData) ? $conditionData['treatment_status'] : ($existing['treatment_status'] ?? null),
            'created_by' => $existing ? $existing['created_by'] : ($conditionData['created_by'] ?? null)
        ];

        if ($existing) {
            return $this->update($existing['id'], $mappedData);
        } else {
            return $this->insert($mappedData);
        }
    }

    public function getToothCondition($patientId, $toothNumber, $examinationId = null)
    {
        $query = $this->where('patient_id', $patientId)
            ->where('tooth_number', $toothNumber);
        if (!empty($examinationId)) {
            $query->where('examination_id', $examinationId);
        } else {
            $query->where('examination_id', null);
        }
        return $query->first();
    }

    public function getOdontogramStats($patientId, $examinationId = null)
    {
        $rows = !empty($examinationId)
            ? $this->getEffectiveOdontogramForExamination((int) $patientId, (int) $examinationId)
            : $this->select('condition_type, treatment_status')->where('patient_id', $patientId)->where('examination_id', null)->findAll();

        return $this->buildStatsFromRows($rows);
    }

    public function buildStatsFromRows(array $rows): array
    {
        $counts = array_count_values(array_map(
            static fn(array $row): string => (string) ($row['condition_type'] ?? ''),
            $rows
        ));
        $attention = array_count_values(array_filter(array_column($rows, 'treatment_status')));

        return [
            'total_conditions' => count($rows),
            'total_teeth' => 32,
            'healthy_count' => $counts['healthy'] ?? 0,
            'unrecorded_count' => 32 - count($rows),
            'needs_attention' => $attention['needs_attention'] ?? 0,
            'cavities' => (int) ($counts['cavity'] ?? 0),
            'fillings' => (int) ($counts['filling'] ?? 0),
            'crowns' => (int) ($counts['crown'] ?? 0),
            'extracted' => (int) ($counts['extracted'] ?? 0),
            'root_canals' => (int) ($counts['root_canal'] ?? 0),
        ];
    }

    public function getToothPositions()
    {
        return [
            'upper_right' => 'Upper Right (1-8)',
            'upper_left' => 'Upper Left (9-16)',
            'lower_left' => 'Lower Left (17-24)',
            'lower_right' => 'Lower Right (25-32)'
        ];
    }

    private function getToothPosition($toothNumber)
    {
        if ($toothNumber >= 1 && $toothNumber <= 8) {
            return 'upper_right';
        } elseif ($toothNumber >= 9 && $toothNumber <= 16) {
            return 'upper_left';
        } elseif ($toothNumber >= 17 && $toothNumber <= 24) {
            return 'lower_left';
        } elseif ($toothNumber >= 25 && $toothNumber <= 32) {
            return 'lower_right';
        }
        return 'upper_right'; // Default fallback
    }
}
