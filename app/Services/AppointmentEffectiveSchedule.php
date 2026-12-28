<?php

namespace App\Services;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\RawSql;

/** Schedule reads use the newest amendment. Encounter and clinical reads use appointments. */
final class AppointmentEffectiveSchedule
{
    public const TABLE = StagedEvidenceSchema::AMENDMENTS;
    public const FIELDS = ['appointment_date', 'appointment_time', 'duration', 'provider_user_id',
        'chair_name', 'room_id', 'room_name_snapshot'];

    public function __construct(private BaseConnection $db)
    {
    }

    public function ready(): bool
    {
        return (new StagedEvidenceSchema($this->db))->ready(self::TABLE);
    }

    public function writable(): bool
    {
        return config('ClinicOperations')->linkedScheduleAmendments && $this->ready();
    }

    private function projection(): BaseBuilder
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable(self::TABLE));
        $query = $this->db->table('appointments original');
        foreach ($this->db->getFieldNames('appointments') as $field) {
            $column = $this->db->escapeIdentifiers($field);
            $new = "revision.{$column}";
            if (in_array($field, ['chair_name', 'room_name_snapshot'], true)) {
                $new = "CONVERT({$new} USING utf8mb4) COLLATE utf8mb4_general_ci";
            }
            $query->select(in_array($field, self::FIELDS, true)
                ? "IF(revision.revision IS NULL, original.{$column}, {$new}) AS {$column}"
                : "original.{$column}", false);
        }
        $query->select('COALESCE(revision.revision,0) AS schedule_revision', false)
            ->join(self::TABLE . ' revision', new RawSql('revision.clinic_id=original.clinic_id
                AND revision.appointment_id=original.id AND revision.revision=(
                    SELECT MAX(prior.revision) FROM ' . $table . ' prior
                    WHERE prior.clinic_id=original.clinic_id AND prior.appointment_id=original.id
                )'), 'left');
        return $query;
    }

    /**
     * Keep the date predicate on both stored date columns so range reads can use
     * their indexes before checking whether each candidate is still effective.
     */
    private function rangeProjection(int $clinicId, string $start, ?string $end): BaseBuilder
    {
        $table = $this->db->escapeIdentifiers($this->db->prefixTable(self::TABLE));
        $original = $this->db->table('appointments original')->select('original.*, 0 AS schedule_revision', false)
            ->where('original.clinic_id', $clinicId)->where('original.appointment_date >=', $start)
            ->where("NOT EXISTS (SELECT 1 FROM {$table} any_revision
                WHERE any_revision.clinic_id=original.clinic_id AND any_revision.appointment_id=original.id)", null, false);

        $revised = $this->db->table(self::TABLE . ' revision')
            ->join('appointments original', new RawSql('original.clinic_id=revision.clinic_id AND original.id=revision.appointment_id'))
            ->where('revision.clinic_id', $clinicId)->where('revision.appointment_date >=', $start)
            ->where("NOT EXISTS (SELECT 1 FROM {$table} later
                WHERE later.clinic_id=revision.clinic_id AND later.appointment_id=revision.appointment_id
                    AND later.revision>revision.revision)", null, false);
        foreach ($this->db->getFieldNames('appointments') as $field) {
            $column = $this->db->escapeIdentifiers($field);
            $value = in_array($field, self::FIELDS, true) ? "revision.{$column}" : "original.{$column}";
            if (in_array($field, ['chair_name', 'room_name_snapshot'], true)) {
                $value = "CONVERT({$value} USING utf8mb4) COLLATE utf8mb4_general_ci";
            }
            $revised->select("{$value} AS {$column}", false);
        }
        $revised->select('revision.revision AS schedule_revision', false);
        if ($end !== null) {
            $original->where('original.appointment_date <=', $end);
            $revised->where('revision.appointment_date <=', $end);
        }
        return $original->unionAll($revised);
    }

    /** @return BaseBuilder */
    public function builder(string $alias = 'appointments', ?int $clinicId = null, ?string $start = null, ?string $end = null)
    {
        if (!$this->ready()) {
            return $this->db->table($alias === 'appointments' ? 'appointments' : 'appointments ' . $alias);
        }
        $projection = $clinicId !== null && $start !== null
            ? $this->rangeProjection($clinicId, $start, $end)
            : $this->projection();
        return $this->db->newQuery()->fromSubquery($projection, $alias);
    }

    public function source(?int $clinicId = null, ?string $start = null, ?string $end = null): string
    {
        if (!$this->ready()) {
            return 'appointments';
        }
        $projection = $clinicId !== null && $start !== null
            ? $this->rangeProjection($clinicId, $start, $end)
            : $this->projection();
        return '(' . $projection->getCompiledSelect() . ') appointments';
    }

    public function supportsQueue(): bool
    {
        return $this->db->fieldExists('walk_in_arrived_at', 'appointments');
    }

    public static function needsChair(array $visit): bool
    {
        return isset($visit['walk_in_arrived_at']) && !isset($visit['provider_user_id']) && !isset($visit['room_id']);
    }

    public function restrictParticipation($builder, string $alias = ''): void
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        $builder->whereNotIn($prefix . 'status', ['cancelled', 'no_show']);
        foreach ($this->reservationConditions($prefix) as $condition) {
            $builder->where($condition, null, false);
        }
    }

    public function participates(string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        return implode(' AND ', ["{$prefix}status NOT IN ('cancelled', 'no_show')", ...$this->reservationConditions($prefix)]);
    }

    private function reservationConditions(string $prefix): array
    {
        $conditions = [];
        if ($this->ready()) {
            $conditions[] = "({$prefix}status<>'completed' OR {$prefix}schedule_revision=0)";
        }
        if ($this->supportsQueue()) {
            // Legacy unassigned appointments still reserve capacity.
            $conditions[] = "({$prefix}walk_in_arrived_at IS NULL OR {$prefix}provider_user_id IS NOT NULL OR {$prefix}room_id IS NOT NULL)";
        }
        return $conditions;
    }

    public function head(int $clinic, int $appointment): ?array
    {
        return $this->db->table(self::TABLE)->where('clinic_id', $clinic)
            ->where('appointment_id', $appointment)->orderBy('revision', 'DESC')->limit(1)->get()->getRowArray();
    }

    public function priorRequest(int $clinic, int $appointment, string $key): ?array
    {
        return $this->db->table(self::TABLE)->where('clinic_id', $clinic)
            ->where('appointment_id', $appointment)->where('request_key', $key)->get()->getRowArray();
    }

    public function hasPrescription(int $clinic, int $appointment): bool
    {
        return (bool) $this->db->table('prescriptions')->select('id')
            ->where(['clinic_id' => $clinic, 'source_appointment_id' => $appointment])->limit(1)->get()->getRowArray();
    }

    public function eligible(int $clinic, array $appointment): bool
    {
        if (!$this->writable()) {
            return false;
        }
        $status = $appointment['status'];
        if (in_array($status, ['arrived', 'ready', 'in_chair', 'checkout', 'completed'], true)) {
            return true;
        }
        if (!in_array($status, ['scheduled', 'confirmed'], true)) {
            return false;
        }
        return $this->hasEncounter($clinic, (int) $appointment['id']);
    }

    public function deletionProtected(int $clinic, int $appointment): bool
    {
        return ($this->ready() && $this->head($clinic, $appointment))
            || $this->hasEncounter($clinic, $appointment)
            || $this->db->table('clinical_procedures')->select('id')
                ->where(['clinic_id'=>$clinic, 'scheduled_appointment_id'=>$appointment])->limit(1)->get()->getRowArray();
    }

    private const ENCOUNTER_TABLES = ['examinations', 'clinical_procedures', 'clinical_charge_lines'];

    /** Batched counterpart to hasEncounter for bounded staff assignment pages. */
    public function encounterIds(int $clinic, array $appointments): array
    {
        if (!$appointments) return [];
        $ids = [];
        foreach (['prescriptions', ...self::ENCOUNTER_TABLES] as $table) {
            $key = $table === 'prescriptions' ? 'source_appointment_id' : 'appointment_id';
            $rows = $this->db->table($table)->select($key)->distinct()->where('clinic_id',$clinic)
                ->whereIn($key,$appointments)->get()->getResultArray();
            foreach ($rows as $row) $ids[(int)$row[$key]] = true;
        }
        return $ids;
    }

    public function hasEncounter(int $clinic, int $appointment): bool
    {
        if ($this->hasPrescription($clinic, $appointment)) return true;
        foreach (self::ENCOUNTER_TABLES as $table) {
            if ($this->db->table($table)->select('id')->where('clinic_id', $clinic)
                ->where('appointment_id', $appointment)->limit(1)->get()->getRowArray()) {
                return true;
            }
        }
        return false;
    }
}
