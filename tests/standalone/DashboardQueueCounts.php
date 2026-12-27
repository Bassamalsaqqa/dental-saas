<?php

declare(strict_types=1);

use App\Controllers\Dashboard;
use App\Services\AcceptedTreatmentQueueService;
use App\Services\AppointmentRecoveryQueueService;
use App\Services\ClinicalDocumentationQueueService;
use App\Services\TodayRoutingService;
use CodeIgniter\Database\SQLite3\Connection;
use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use Config\Database;

if (PHP_SAPI !== 'cli') exit(2);
$root = dirname(__DIR__, 2);
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('App\\', $root . '/app');

function checkQueue(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

// Dashboard constructs its own services. Keep their reads in memory without an app boot.
final class QueueDatabase
{
    public static Connection $db;
    public static function connect(): Connection { return self::$db; }
}
final class QueueEvents
{
    public static function trigger($event, $query): void
    {
        checkQueue($event === 'DBQuery', 'Unexpected event');
        $GLOBALS['queries'][] = $query->getQuery();
    }
}
class_alias(QueueDatabase::class, Database::class);
class_alias(QueueEvents::class, Events::class);
function config($name): object
{
    checkQueue($name === Config\Feature::class, 'Unexpected configuration');
    return (object) ['limitZeroAsAll' => true];
}
function session(): object
{
    return new class {
        public function get(string $key) { return $key === 'active_clinic_id' ? 1 : null; }
    };
}
function lang(string $key): string { return $key; }
function log_message($level, $message): void { $GLOBALS['logs'][] = $message; }
function clean_path($path): string { return ''; }
function render_backtrace($trace): string { return ''; }

final class QueueDashboard extends Dashboard
{
    public array $data;

    public function __construct(array $grants, private string $failure = '')
    {
        $this->permissionService = new class($grants) {
            public function __construct(private array $grants) {}
            public function hasPermission($actor, $module, $action): bool
            {
                return $actor === 7 && $action === 'view' && in_array($module, $this->grants, true);
            }
        };
        $this->patientModel = $this->appointmentModel = $this;
        $this->todayRoutingService = new TodayRoutingService();
    }

    public function getAppointmentsByDateByClinic($clinic, $date): array
    {
        if ($this->failure === 'today') throw new Error('private marker');
        return [];
    }
    public function getFutureAppointmentsByClinic($clinic, $limit): array
    {
        if ($this->failure === 'secondary') throw new RuntimeException('private marker');
        return [];
    }
    public function select($fields): void { throw new RuntimeException('private marker'); }
    protected function getCurrentUser() { return (object) ['id' => 7]; }
    protected function view(string $name, array $data = [], array $options = []): string
    {
        $this->data = $data;
        return $name;
    }
}

$memory = ['database' => ':memory:', 'DBDebug' => true];
$db = QueueDatabase::$db = new Connection($memory);
checkQueue($db->DBDriver === 'SQLite3' && $db->database === ':memory:', 'Memory database required');
$db->query('CREATE TABLE patients (id INTEGER PRIMARY KEY, clinic_id, patient_id, first_name, last_name, deleted_at)');
$db->query("INSERT INTO patients (id, clinic_id, first_name, deleted_at) VALUES
    (1,1,'Local',NULL), (2,2,'Foreign',NULL), (3,1,'Deleted','2026-05-01')");
$db->query('CREATE TABLE examinations (id INTEGER PRIMARY KEY, clinic_id, patient_id, status, examination_date,
    examination_id, examination_type, deleted_at)');
$db->query('CREATE TABLE examination_note_signatures (id INTEGER PRIMARY KEY, clinic_id, examination_id)');
$db->query("INSERT INTO examinations (id, clinic_id, patient_id, status, examination_date) VALUES
    (1,1,1,'completed','2020-01-01'), (2,1,1,'completed','2020-01-02'), (3,1,1,'completed','2020-01-03'),
    (4,1,1,'in_progress','2020-01-04'), (5,2,2,'completed','2020-01-05'), (6,1,2,'completed','2020-01-06')");
$db->query("INSERT INTO examinations (id, clinic_id, patient_id, status, examination_date, deleted_at) VALUES
    (7,1,3,'completed','2019-01-01',NULL), (8,1,1,'completed','2019-01-01','2026-01-02'),
    (9,1,3,'pending','2019-01-01',NULL), (10,1,1,'pending','2019-01-01','2026-01-02')");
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
    (5,1,1,'accepted',14,17,NULL), (6,1,1,'accepted',NULL,NULL,NULL), (7,1,1,'proposed',15,NULL,NULL),
    (8,1,3,'accepted',16,NULL,'2026-05-03'), (9,1,99,'accepted',17,NULL,NULL)");

$treatments = new AcceptedTreatmentQueueService($db);
$summary = $treatments->summary(1);
checkQueue($summary['count'] === 2 && array_column($summary['items'], 'procedure_id') === [2, 1],
    'Both badge and list must exclude foreign, deleted and missing patients');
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
$legacy = new Connection($memory);
$legacy->query('CREATE TABLE settings (clinic_id, setting_key, setting_type, setting_value)');
$legacy->query('CREATE TABLE patients (id, clinic_id, first_name, last_name, patient_id)');
$legacy->query('CREATE TABLE appointments (id, clinic_id, patient_id, status, appointment_date, appointment_time)');
$legacy->query("INSERT INTO patients VALUES (1,1,'Local','Patient','P1')");
$legacy->query("INSERT INTO appointments VALUES (1,1,1,'no_show','2026-05-10','09:00')");
$legacyQueue = new AppointmentRecoveryQueueService($legacy);
checkQueue($legacyQueue->count(1, $now) === 1 && $legacyQueue->summary(1, 1, $now)['count'] === 1,
    'Recovery without soft-delete columns');

$legacy->query('CREATE TABLE clinical_procedures (id, clinic_id, patient_id, status, treatment_id,
    scheduled_appointment_id, accepted_at, procedure_name, tooth_numbers)');
$legacy->query("INSERT INTO clinical_procedures VALUES (1,1,1,'accepted',1,NULL,NULL,'Demo',NULL)");
$legacyTreatments = new AcceptedTreatmentQueueService($legacy);
checkQueue($legacyTreatments->count(1) === 1 && count($legacyTreatments->summary(1)['items']) === 1,
    'Accepted care without a soft-delete column');

Time::setTestNow($now, 'UTC');
$queries = [];
checkQueue($notes->readyToSignCount(0) === 0 && $treatments->count(0) === 0 && $recovery->count(0) === 0
    && $treatments->summary(-1)['items'] === [] && $queries === [], 'Missing clinic must not issue queue queries');

// Tied dates span pages. IDs 1 and 2 precede these 99 accepted procedures.
foreach (range(10, 108) as $id) {
    $db->query("INSERT INTO clinical_procedures VALUES (?,1,1,'accepted',?,NULL,'2026-05-03','Demo',NULL)", [$id, $id + 100]);
}
$queries = [];
$first = $treatments->summary(1, PHP_INT_MAX, -1);
$last = $treatments->summary(1, 100, PHP_INT_MAX);
checkQueue($first['page'] === 1 && $first['per_page'] === 100 && $last['page'] === 2
    && $first['count'] === 101 && $last['count'] === 101
    && array_column($first['items'], 'procedure_id') === [2, 1, ...range(10, 107)]
    && array_column($last['items'], 'procedure_id') === [108], 'Stable, bounded pages through item 101');
checkQueue(count($queries) === 4 && str_contains($queries[1], 'LIMIT 100')
    && str_contains($queries[3], 'LIMIT 100, 100'), 'Bound both SQL reads before hydration');
checkQueue($treatments->summary(1, 8, 2)['items'][0]['procedure_id'] === 16, 'Ninth item remains reachable');
checkQueue(count($treatments->summary(1, 0)['items']) === 1, 'Zero limit cannot disable the bound');

foreach ([
    [['examinations', 'appointments', 'treatments'], 2, 4, 101],
    [['examinations'], 2, 0, 0],
    [['appointments'], 0, 4, 0],
    [['treatments'], 0, 0, 101],
    [[], 0, 0, 0],
] as [$grants, $unsigned, $missed, $accepted]) {
    $controller = new QueueDashboard($grants);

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

$db->query("UPDATE clinical_procedures SET scheduled_appointment_id = 31 WHERE id = 108");
checkQueue($treatments->summary(1, 100, 2)['page'] === 1, 'Booking the last item recovers to the last valid page');
$db->query("UPDATE clinical_procedures SET scheduled_appointment_id = 32 WHERE clinic_id = 1");
$controller = new QueueDashboard(['treatments', 'appointments']);
$controller->index();
checkQueue($controller->data['accepted_treatment_queue'] === ['count' => 0]
    && $treatments->summary(1, 100, 2)['items'] === [], 'Genuinely empty accepted work');

// Without debug exceptions a failed COUNT can look identical to a real zero.
QueueDatabase::$db = new Connection(['database' => ':memory:', 'DBDebug' => false]);
QueueDatabase::$db->query('CREATE TABLE patients (id, clinic_id, deleted_at)');
$controller = new QueueDashboard(['examinations', 'treatments']);
$controller->index();
checkQueue($controller->data['clinical_documentation_queue'] === ['ready_to_sign_count' => null]
    && $controller->data['accepted_treatment_queue'] === ['count' => null]
    && $controller->data['appointment_recovery_queue'] === ['count' => 0],
    'Failed counts must be unknown while denied queues stay unread');
QueueDatabase::$db = $db;
$controller = new QueueDashboard(['appointments', 'patients'], 'secondary');
$controller->index();
checkQueue($controller->data['recent_patients'] === null && $controller->data['upcoming_appointments'] === null
    && $controller->data['appointment_recovery_queue'] === ['count' => 4], 'Secondary read errors retain healthy queues');
$controller = new QueueDashboard(['appointments'], 'today');
$controller->index();
checkQueue(!empty($controller->data['dashboard_unavailable']) && !isset($controller->data['today_routing'])
    && !isset($controller->data['appointment_recovery_queue'])
    && !str_contains(json_encode([$logs, $controller->data]), 'private marker'), 'Unavailable dashboard, no fabricated counts or diagnostics');

echo "Dashboard queue counts passed on isolated in-memory SQLite.\n";
