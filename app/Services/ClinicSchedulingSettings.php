<?php

declare(strict_types=1);
namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use DomainException;

/** Explicit clinic reads; public Bearer requests never borrow a session settings cache. */
final class ClinicSchedulingSettings
{
    public const MODE_CLINIC_ONLY = 'clinic_only';

    private BaseConnection $db;
    public function __construct(BaseConnection $db) { $this->db=$db; }

    /** Compatibility value for existing API clients. Historical preferences are never consulted. */
    public function mode(int $clinicId): string
    {
        if ($clinicId <= 0) throw new DomainException('Clinic context required.');
        return self::MODE_CLINIC_ONLY;
    }

    public function get(int $clinicId,string $key,$default=null)
    {
        if ($clinicId<=0) throw new DomainException('Clinic context required.');
        $row=$this->db->table('settings')->where(['clinic_id'=>$clinicId,'setting_key'=>$key])->get()->getRowArray();
        if (!$row) return $default;
        $value=$row['setting_value'];
        if ($row['setting_type']==='json') {
            $decoded=json_decode($value,true);
            if (json_last_error()!==JSON_ERROR_NONE) throw new DomainException('Invalid clinic scheduling configuration.');
            return $decoded;
        }
        return $value;
    }
    public function hours(int $clinicId): array
    {
        $start=$this->get($clinicId,'working_hours_start','09:00');
        $end=$this->get($clinicId,'working_hours_end','17:00');
        $days=$this->get($clinicId,'working_days',['monday','tuesday','wednesday','thursday','friday']);
        $valid=['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
        if (!self::validTime($start)||!self::validTime($end)||$start>=$end||!is_array($days)||array_diff($days,$valid)) throw new DomainException('Invalid clinic working hours.');
        return ['start'=>$start,'end'=>$end,'days'=>$days];
    }
    public function timezone(int $clinicId): \DateTimeZone
    {
        $name=$this->get($clinicId,'timezone','Asia/Jerusalem');
        try { return new \DateTimeZone($name); }
        catch (\Throwable $e) { throw new DomainException('Invalid clinic timezone.'); }
    }
    public function today(int $clinicId): string
    {
        return ClinicTemporalPolicyService::now($this->timezone($clinicId))->format('Y-m-d');
    }

    public static function validTime($value): bool
    {
        return is_string($value)&&preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D',$value)===1;
    }
    public static function validDate($value): bool
    {
        if (!is_string($value)||!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$value,$m)) return false;
        return checkdate((int)$m[2],(int)$m[3],(int)$m[1]);
    }

    /** FullCalendar sends an exclusive timestamp end. Older date-only links use an inclusive end. */
    public static function calendarRange(mixed $from, mixed $to): ?array
    {
        $date = static function ($value): ?string {
            if (!is_string($value) || !preg_match(
                '/^(\d{4}-\d{2}-\d{2})(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?)?$/D',
                $value, $parts
            )) return null;
            return self::validDate($parts[1]) ? $parts[1] : null;
        };
        $start = $date($from);
        $end = $date($to);
        if (!$start || !$end) return null;
        $utc = new \DateTimeZone('UTC');
        $first = new \DateTimeImmutable($start, $utc);
        $last = new \DateTimeImmutable($end, $utc);
        if (strlen($to) > 10) {
            $last = $last->modify('-1 day');
        }
        // Both native FullCalendar views request at most a six-week month grid.
        if ($first > $last || $first->diff($last)->days >= 42) {
            return null;
        }
        return [$start, $last->format('Y-m-d')];
    }

    public static function positiveInt($value,int $max=2147483647): ?int
    {
        if (!is_int($value)&&!is_string($value)) return null;
        $raw=(string)$value;
        if (!preg_match('/^[1-9][0-9]*$/D',$raw)||strlen($raw)>strlen((string)$max)||($raw>(string)$max&&strlen($raw)===strlen((string)$max))) return null;
        $id=(int)$raw; return $id<=$max?$id:null;
    }
}
