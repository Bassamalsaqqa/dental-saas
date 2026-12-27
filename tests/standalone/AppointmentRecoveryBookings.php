<?php

declare(strict_types=1);

// CLI only. Exercise the real appointment model and effective schedule without an app boot.
namespace CodeIgniter\Events {
    final class Events
    {
        public static array $queries = [];
        public static function trigger($event, $query): void
        {
            if ($event !== 'DBQuery') throw new \LogicException($event);
            self::$queries[] = $query->getQuery();
        }
    }
}

namespace App\Services {
    // SQLite has no MariaDB information_schema. Only the schema readiness check is stubbed.
    final class StagedEvidenceSchema
    {
        public const AMENDMENTS = 'appointment_schedule_amendments';
        public function __construct(private \CodeIgniter\Database\BaseConnection $db) {}
        public function ready(string $table): bool { return $this->db->tableExists($table); }
    }
}

namespace {
    use App\Models\AppointmentModel;
    use CodeIgniter\Database\SQLite3\Connection;
    use CodeIgniter\Events\Events;
    use CodeIgniter\I18n\Time;

    if (PHP_SAPI !== 'cli') exit(2);
    $root = dirname(__DIR__, 2);
    $loader = require $root.'/vendor/autoload.php';
    $loader->addPsr4('App\\', $root.'/app');

    function check(bool $condition, string $message): void
    {
        if (!$condition) throw new RuntimeException($message);
    }
    function config($name): object
    {
        check($name === Config\Feature::class, 'Unexpected configuration');
        return (object) ['limitZeroAsAll' => true];
    }
    function log_message($level, $message): void
    {
        if ($level === 'error') throw new RuntimeException($message);
    }

    // 00:30 on the 20th in clinic 7. Patients 1 and 2 share a phone.
    foreach ([false, true] as $amended) {
        Time::setTestNow('2026-12-19 22:30:00', 'UTC');
        $db = new Connection(['database'=>':memory:', 'DBDebug'=>true]);
        check($db->DBDriver === 'SQLite3' && $db->database === ':memory:', 'Memory database required');
        $db->query('CREATE TABLE settings (clinic_id, setting_key, setting_value, setting_type)');
        $db->query("INSERT INTO settings VALUES (7,'timezone','Asia/Jerusalem','string'), (8,'timezone','UTC','string')");
        $db->query('CREATE TABLE patients (id INTEGER PRIMARY KEY, clinic_id, first_name, last_name, phone, deleted_at, gender, patient_id, email)');
        $db->query("INSERT INTO patients (id,clinic_id,first_name,last_name,phone,deleted_at) VALUES
            (1,7,'Demo','One','123',NULL), (2,7,'تجربة','ثانية','123',NULL),
            (3,7,'Deleted','Patient','123','2026-12-19'), (4,8,'Foreign','Patient','123',NULL),
            (5,7,'Separate','Booking','456',NULL)");
        $db->query('CREATE TABLE appointments (id INTEGER PRIMARY KEY, clinic_id, patient_id INTEGER,
            appointment_date TEXT, appointment_time TEXT, status, deleted_at, notes, appointment_type)');
        $db->query("INSERT INTO appointments (id,clinic_id,patient_id,appointment_date,appointment_time,status,deleted_at) VALUES
            (1,7,1,'2026-12-19','09:00:00','cancelled',NULL),
            (2,7,1,'2026-12-18','09:00:00','no_show',NULL),
            (3,7,2,'2026-12-17','09:00:00','no_show',NULL),
            (4,7,3,'2026-12-19','09:00:00','cancelled',NULL),
            (5,7,4,'2026-12-19','09:00:00','no_show',NULL),
            (6,8,1,'2026-12-19','09:00:00','no_show',NULL),
            (7,7,1,'2026-12-19','09:00:00','no_show','2026-12-19'),
            (8,7,1,'2026-12-19','23:30:00','scheduled',NULL),
            (9,7,1,'2026-12-20','00:29:00','confirmed',NULL),
            (10,7,1,'2026-12-20','00:35:00','completed',NULL),
            (11,7,1,'2026-12-20','00:36:00','arrived',NULL),
            (12,7,1,'2026-12-20','00:37:00','scheduled','2026-12-19'),
            (13,8,1,'2026-12-20','00:38:00','scheduled',NULL),
            (14,7,1,'2026-12-21','08:00:00','scheduled',NULL),
            (15,7,1,'2026-12-20','10:00:00','confirmed',NULL),
            (16,7,1,'2026-12-20','11:00:00','scheduled',NULL),
            (17,7,2,'2026-12-21','07:00:00','cancelled',NULL),
            (18,7,2,'2026-12-21','08:00:00','no_show',NULL),
            (19,7,5,'2026-12-16','09:00:00','cancelled',NULL),
            (20,7,5,'2026-12-24','12:30:00','scheduled',NULL)");
        if ($amended) {
            $db->connID->createFunction('IF', static fn($test, $yes, $no) => $test ? $yes : $no);
            $db->query('CREATE TABLE appointment_schedule_amendments (clinic_id, appointment_id, revision, appointment_date, appointment_time)');
            $db->query("INSERT INTO appointment_schedule_amendments VALUES
                (7,15,1,'2026-12-20','00:40:00'), (7,15,2,'2026-12-19','23:00:00'),
                (7,14,1,'2026-12-20','09:00:00'), (8,14,2,'2026-12-20','00:45:00')");
        }

        $model = new AppointmentModel($db);
        $booked = array_column($model->getAppointmentsByClinic(7, 100, 0, '', 'booked'), 'id');
        sort($booked);
        check($booked === [8,9,14,15,16,20] && (int)$model->countAppointmentsByClinic(7, '', 'booked') === 6,
            'Booked includes both pre-arrival stages and excludes deleted and other-clinic records');
        check((int)$model->countAppointmentsByClinic(7, '', 'confirmed') === 2, 'Exact legacy filter still works');
        check($model->getNextAppointmentForPatient(7, 2) === null, 'No upcoming visit for second patient');
        $page = static function (string $search = '', int $limit = 100, int $offset = 0) use ($model): array {
            Events::$queries = [];
            return $model->getAppointmentsByClinic(7, $limit, $offset, $search, 'recent_missed');
        };
        $rows = $page();
        check(array_column($rows, 'id') === [1,2,3,19], 'Retain missed history with clinic and deletion guards');
        $when = $amended ? '09:00:00' : '10:00:00';
        foreach ([$rows[0], $rows[1]] as $row) {
            check(($row['next_appointment']['appointment_date'] ?? null) === '2026-12-20'
                && $row['next_appointment']['appointment_time'] === $when, 'Earliest eligible effective booking for both visits');
        }
        check($rows[2]['next_appointment'] === null, 'Shared phone cannot transfer a booking');
        check($rows[3]['next_appointment'] === ['patient_id'=>5,'appointment_date'=>'2026-12-24','appointment_time'=>'12:30:00'],
            'Second booked patient has independent timing and no extra visit details');
        $reads = count(Events::$queries);
        check($reads === 4, 'Two clinic clock reads, one directory read and one booking read');
        check($page('Demo', 1, 1) === [$rows[1]] && count(Events::$queries) === $reads, 'Constant page reads and stable pagination');
        check($page('ثانية') === [$rows[2]], 'Arabic patient search');
        check($page('missing') === [] && count(Events::$queries) < $reads, 'Empty page skips booking lookup');
        check((int) $model->countAppointmentsByClinic(7, '', 'recent_missed') === 4, 'Original queue count');
        check(!array_key_exists('next_appointment', $model->getAppointmentsByClinic(7, 1)[0]), 'Unfiltered directory unchanged');

        Time::setTestNow('2026-12-20 09:00:00', 'UTC');
        check($page()[0]['next_appointment']['appointment_time'] === '11:00:00', 'Accept a booking starting now');
        Time::setTestNow('2026-12-20 09:00:01', 'UTC');
        $later = $page()[0]['next_appointment'];
        check($amended ? $later === null : $later['appointment_date'] === '2026-12-21', 'Skip started visits and superseded dates');
    }
    echo "Appointment recovery bookings passed.\n";
}
