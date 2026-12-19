<?php

declare(strict_types=1);

// Exercise the registry read without application startup. --json feeds the same page to the JS test.
namespace CodeIgniter\Events {
    final class Events
    {
        public static int $queries = 0;
        public static function trigger($event, $query): void
        {
            if ($event !== 'DBQuery') throw new \LogicException($event);
            self::$queries++;
        }
    }
}

namespace {
    use App\Controllers\Examination;
    use App\Models\ExaminationModel;
    use CodeIgniter\Database\SQLite3\Connection;
    use CodeIgniter\Events\Events;

    if (PHP_SAPI !== 'cli') exit(2);
    $root = dirname(__DIR__, 2);
    $loader = require $root . '/vendor/autoload.php';
    $loader->addPsr4('App\\', $root . '/app');

    function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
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
    function formatDate($value) { return $value; }
    function session() { return $GLOBALS['http']; }
    $http = new class {
        public string $filter = '';
        public function get($key) { return $key === 'active_clinic_id' ? 7 : null; }
        public function getPost($key) { return $key === 'documentation_filter' ? $this->filter : null; }
        public function setJSON($data) { return $data; }
    };

    $db = new Connection(['database' => ':memory:', 'DBDebug' => true]);
    check($db->DBDriver === 'SQLite3' && $db->database === ':memory:', 'Memory database required');
    $db->query('CREATE TABLE patients (id INTEGER PRIMARY KEY, clinic_id, patient_id, first_name, last_name, gender)');
    $db->query("INSERT INTO patients VALUES (1,7,'A','Test','One',NULL), (2,8,'B','Other','Clinic',NULL)");
    $db->query('CREATE TABLE examinations (id INTEGER PRIMARY KEY, clinic_id, patient_id, examination_id, status, examination_date, examination_notes)');
    $db->query("INSERT INTO examinations VALUES
        (11,7,1,'EX11','completed','2026-01-01','private note'),
        (12,7,1,'EX12','completed','2026-01-01',NULL),
        (13,7,1,'EX13','pending','2000-01-01',NULL),
        (14,7,1,'EX14','in_progress','2999-01-01',NULL),
        (15,8,2,'EX15','completed','2026-01-01',NULL)");
    $db->query('CREATE TABLE examination_note_signatures (id INTEGER PRIMARY KEY, clinic_id, examination_id, snapshot_json, content_hash)');
    // A signature in another clinic referencing EX12 must not lock this clinic's EX12.
    $db->query("INSERT INTO examination_note_signatures VALUES (101,7,11,'private snapshot','private hash'), (102,8,12,NULL,NULL)");
    $controller = new class($http, $db) extends Examination {
        public function __construct($http, $db)
        {
            $this->request = $this->response = $http;
            $this->examinationModel = new ExaminationModel($db);
        }
    };

    $read = static function (string $filter) use ($http, $controller): array {
        $http->filter = $filter;
        Events::$queries = 0;
        $page = $controller->getExaminationsData();
        check(Events::$queries === 3, 'Two counts and one page read including signature state');
        check((int) $page['recordsTotal'] === 4 && (int) $page['recordsFiltered'] === count($page['data']), 'Clinic counts');
        return $page;
    };
    $page = $read('');
    check(array_column($page['data'], 'documentation_state', 'id') === [
        14 => 'draft', 13 => 'overdue_draft', 12 => 'ready_to_sign', 11 => 'signed',
    ], 'Only a matching examination and clinic signature locks the note');
    $json = json_encode($page, JSON_THROW_ON_ERROR);
    check(!preg_match('/note_signature_id|snapshot_json|content_hash|examination_notes|private/', $json), 'Keep evidence out of the list');
    check(array_column($read('signed')['data'], 'id') === [11], 'Signed filter');
    check(array_column($read('ready_to_sign')['data'], 'id') === [12], 'Ready to sign filter');
    echo ($argv[1] ?? '') === '--json' ? $json : "Examination registry reads passed.\n";
}
