<?php

declare(strict_types=1);

use App\Controllers\Dashboard;
use App\Services\AcceptedTreatmentQueueService;
use App\Services\AppointmentRecoveryQueueService;
use App\Services\ClinicalDocumentationQueueService;
use App\Services\TodayRoutingService;
use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use Config\Database;
use Config\Services;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__, 2) . '/system/Test/bootstrap.php';
restore_exception_handler();

function checkQueue(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

// Dashboard constructs its own services. Pin their shared connection before any queries.
checkQueue(ENVIRONMENT === 'testing' && Database::getConnections() === [], 'Expected a fresh test process');
$memory = ['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBDebug' => true];
config(Database::class)->tests = $memory;
$db = Database::connect();
checkQueue($db->DBDriver === 'SQLite3' && $db->database === ':memory:', 'Memory database required');
$db->query('CREATE TABLE patients (id INTEGER PRIMARY KEY, clinic_id, patient_id, first_name, last_name, deleted_at)');
$db->query("INSERT INTO patients (id, clinic_id, first_name, deleted_at) VALUES
    (1,1,'Local',NULL), (2,2,'Foreign',NULL), (3,1,'Deleted','2026-05-01')");
$db->query('CREATE TABLE examinations (id INTEGER PRIMARY KEY, clinic_id, patient_id, status, examination_date,
    examination_id, examination_type)');
$db->query('CREATE TABLE examination_note_signatures (id INTEGER PRIMARY KEY, clinic_id, examination_id)');
$db->query("INSERT INTO examinations (id, clinic_id, patient_id, status, examination_date) VALUES
    (1,1,1,'completed','2020-01-01'), (2,1,1,'completed','2020-01-02'), (3,1,1,'completed','2020-01-03'),
    (4,1,1,'in_progress','2020-01-04'), (5,2,2,'completed','2020-01-05'), (6,1,2,'completed','2020-01-06')");
$db->query('INSERT INTO examination_note_signatures VALUES (1,1,3), (2,2,1)');

$notes = new ClinicalDocumentationQueueService($db);
$summary = $notes->summary(1, 1);
checkQueue($summary['ready_to_sign_count'] === 2 && array_column($summary['ready_to_sign'], 'id') === [1]
    && $summary['overdue_draft_count'] === 1, 'Unsigned completed notes, local signatures and separate drafts');
foreach ([1 => 2, 2 => 1, 3 => 0] as $clinic => $expected) {
    checkQueue($notes->readyToSignCount($clinic) === $expected
        && $notes->summary($clinic, 1)['ready_to_sign_count'] === $expected, "Note count for clinic $clinic");
}

$db->query('CREATE TABLE clinical_procedures (id INTEGER PRIMARY KEY, clinic_id, patient_id, status, treatment_id,
    scheduled_appointment_id, accepted_at, procedure_name, tooth_numbers)');
$db->query("INSERT INTO clinical_procedures
    (id, clinic_id, patient_id, status, treatment_id, scheduled_appointment_id, accepted_at) VALUES
    (1,1,1,'accepted',10,NULL,'2026-05-02'), (2,1,1,'accepted',11,NULL,'2026-05-01'),
    (3,1,2,'accepted',12,NULL,'2026-05-03'), (4,2,2,'accepted',13,NULL,'2026-05-04'),
    (5,1,1,'accepted',14,17,NULL), (6,1,1,'accepted',NULL,NULL,NULL), (7,1,1,'proposed',15,NULL,NULL)");

$treatments = new AcceptedTreatmentQueueService($db);
$summary = $treatments->summary(1);
checkQueue($summary['count'] === 2 && array_column($summary['items'], 'procedure_id') === [2, 1],
    'Both badge and list must exclude the foreign patient');
foreach ([1 => 2, 2 => 1, 3 => 0] as $clinic => $expected) {
    checkQueue($treatments->count($clinic) === $expected
        && $treatments->summary($clinic, 1)['count'] === $expected, "Treatment count for clinic $clinic");
}

$db->query('CREATE TABLE settings (clinic_id, setting_key, setting_type, setting_value)');
$db->query("INSERT INTO settings VALUES (1,'timezone','string','Asia/Karachi'), (2,'timezone','string','UTC')");
$db->query('CREATE TABLE appointments (id INTEGER PRIMARY KEY, clinic_id, patient_id, status, appointment_date,
    appointment_time, deleted_at)');
$db->query("INSERT INTO appointments VALUES
    (1,1,1,'cancelled','2026-05-03','09:00',NULL), (2,1,1,'no_show','2026-05-10','10:00',NULL),
    (3,1,1,'no_show','2026-06-01','09:00',NULL), (4,1,1,'cancelled','2026-06-01','11:00',NULL),
    (5,1,1,'cancelled','2026-05-02','09:00',NULL), (6,1,1,'no_show','2026-06-02','10:00',NULL),
    (7,1,1,'completed','2026-05-10','09:00',NULL), (8,1,1,'cancelled','2026-05-12','09:00','2026-05-12'),
    (9,1,3,'no_show','2026-05-11','10:00',NULL), (10,1,2,'no_show','2026-05-11','10:00',NULL),
    (11,2,2,'no_show','2026-05-02','11:00',NULL)");

$recovery = new AppointmentRecoveryQueueService($db);
$now = new DateTimeImmutable('2026-05-31T20:30:00Z');
$summary = $recovery->summary(1, 1, $now);
checkQueue($summary['from'] === '2026-05-03' && $summary['through'] === '2026-06-01'
    && $summary['count'] === 4 && array_column($summary['items'], 'id') === [4],
    'Recovery uses 30 inclusive clinic days, local patients and undeleted records');
foreach ([1 => 4, 2 => 1, 3 => 0] as $clinic => $expected) {
    checkQueue($recovery->count($clinic, $now) === $expected
        && $recovery->summary($clinic, 1, $now)['count'] === $expected, "Recovery count for clinic $clinic");
}

// Older installations may have neither soft-delete column.
$legacy = Database::connect($memory, false);
$legacy->query('CREATE TABLE settings (clinic_id, setting_key, setting_type, setting_value)');
$legacy->query('CREATE TABLE patients (id, clinic_id, first_name, last_name)');
$legacy->query('CREATE TABLE appointments (id, clinic_id, patient_id, status, appointment_date, appointment_time)');
$legacy->query("INSERT INTO patients VALUES (1,1,'Local','Patient')");
$legacy->query("INSERT INTO appointments VALUES (1,1,1,'no_show','2026-05-10','09:00')");
$legacyQueue = new AppointmentRecoveryQueueService($legacy);
checkQueue($legacyQueue->count(1, $now) === 1 && $legacyQueue->summary(1, 1, $now)['count'] === 1,
    'Recovery without soft-delete columns');

Services::injectMock('session', new class {
    public function get(string $key) { return $key === 'active_clinic_id' ? 1 : null; }
});
Time::setTestNow($now, 'UTC');
$queries = [];
Events::on('DBQuery', static function ($query) use (&$queries): void { $queries[] = (string) $query; });
checkQueue($notes->readyToSignCount(0) === 0 && $treatments->count(0) === 0 && $recovery->count(0) === 0
    && $queries === [], 'Missing clinic must not issue queue queries');

foreach ([
    [['examinations', 'appointments', 'treatments'], 2, 4, 2],
    [['examinations'], 2, 0, 0],
    [['appointments'], 0, 4, 0],
    [['treatments'], 0, 0, 2],
    [[], 0, 0, 0],
] as [$grants, $unsigned, $missed, $accepted]) {
    $controller = new class($grants) extends Dashboard {
        public array $data;

        public function __construct(array $grants)
        {
            $this->permissionService = new class($grants) {
                public function __construct(private array $grants) {}
                public function hasPermission($actor, $module, $action): bool
                {
                    return $actor === 7 && $action === 'view' && in_array($module, $this->grants, true);
                }
            };
            $this->appointmentModel = new class {
                public function getAppointmentsByDateByClinic($clinic, $date): array { return []; }
                public function getFutureAppointmentsByClinic($clinic, $limit): array { return []; }
            };
            $this->todayRoutingService = new TodayRoutingService();
        }

        protected function getCurrentUser() { return (object) ['id' => 7]; }
        protected function view(string $name, array $data = [], array $options = []): string
        {
            $this->data = $data;
            return $name;
        }
    };

    $queries = [];
    $role = implode(',', $grants) ?: 'restricted';
    checkQueue($controller->index() === 'dashboard/index', "Dashboard view for $role");
    $counts = array_filter($queries, static fn ($sql) => !preg_match('/\bFROM\W+settings\b/i', $sql));
    checkQueue(count($queries) - count($counts) === (int) in_array('appointments', $grants, true),
        "Timezone lookup only with appointment access for $role");
    checkQueue(count($counts) === count($grants), "Expected one queue read per grant for $role, got " . count($counts));
    foreach ($counts as $sql) {
        checkQueue((bool) preg_match('/^SELECT COUNT\(/i', $sql), "Unexpected item read for $role");
    }
    $data = $controller->data;
    checkQueue($data['clinical_documentation_queue'] === ['ready_to_sign_count' => $unsigned]
        && $data['appointment_recovery_queue'] === ['count' => $missed]
        && $data['accepted_treatment_queue'] === ['count' => $accepted],
        "Dashboard badge counts for $role");
}

echo "Dashboard queue counts passed on isolated in-memory SQLite.\n";
