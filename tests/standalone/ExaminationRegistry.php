<?php

declare(strict_types=1);

// Exercise the registry read without application startup. --json feeds the same page to the JS test.
namespace CodeIgniter\Events {
    final class Events
    {
        public static int $queries = 0;
        public static int $discoveries = 0;
        public static function trigger($event, $query): void
        {
            if ($event !== 'DBQuery') throw new \LogicException($event);
            // ExaminationError checks the schema once per connection, even for a cold first page.
            if (str_starts_with($query->getQuery(), 'SELECT "NAME" FROM "SQLITE_MASTER" WHERE "TYPE" = ')) {
                self::$discoveries++;
                return;
            }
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
        if ($level === 'error' && empty($GLOBALS['http']->failRead)) throw new RuntimeException($message);
    }
    function lang($key) { return $key; }
    function formatDate($value) { return $value; }
    function session($key = null) { return $key === null ? $GLOBALS['http'] : $GLOBALS['http']->get($key); }
    $http = new class {
        public int $clinic = 7;
        public bool $failRead = false;
        public string $search = '';
        public string $filter = '';
        public function get($key) { return $key === 'active_clinic_id' ? $this->clinic : null; }
        public function getPost($key) {
            if ($this->failRead) throw new RuntimeException('Synthetic read failure');
            return $key === 'documentation_filter' ? $this->filter : ($key === 'search' ? ['value' => $this->search] : null); }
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
    $db->query("ALTER TABLE patients ADD COLUMN status TEXT DEFAULT 'active'");
    $db->query('ALTER TABLE patients ADD COLUMN deleted_at TEXT');
    $db->query("INSERT INTO patients VALUES
        (3,7,'C','Inactive','File',NULL,'inactive',NULL),
        (4,7,'D','Deleted','File',NULL,'inactive','2026-01-02')");
    $db->query("UPDATE examinations SET patient_id=3 WHERE id=12");
    $db->query("INSERT INTO examinations VALUES
        (16,7,4,'EX16','completed','2026-01-01',NULL),
        (17,7,1,'EX17','completed','2026-01-01',NULL),
        (18,7,2,'EX18','completed','2026-01-01',NULL)");
    $db->query('ALTER TABLE examinations ADD COLUMN deleted_at TEXT');
    $db->query("UPDATE examinations SET deleted_at='2026-01-02' WHERE id=17");
    $db->query('ALTER TABLE examinations ADD COLUMN examination_type TEXT');
    $db->query('ALTER TABLE examinations ADD COLUMN chief_complaint TEXT');
    $db->query("UPDATE examinations SET chief_complaint=CASE WHEN id=11 THEN '50%' ELSE 'a_b' END WHERE id IN (11,12)");
    $db->query('ALTER TABLE examinations ADD COLUMN created_by INTEGER');
    $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name, last_name)');
    $db->query('CREATE TABLE examination_note_addenda (clinic_id, examination_id, signature_id, reason, body)');
    $db->table('examination_note_addenda')->insert([
        'clinic_id' => 7, 'examination_id' => 11, 'signature_id' => 101,
        'reason' => App\Services\ExaminationError::REASON, 'body' => App\Services\ExaminationError::BODY,
    ]);
    $db->query('CREATE TABLE examination_note_signatures (id INTEGER PRIMARY KEY, clinic_id, examination_id, snapshot_json, content_hash)');
    // A signature in another clinic referencing EX12 must not lock this clinic's EX12.
    $db->query("INSERT INTO examination_note_signatures VALUES (101,7,11,'private snapshot','private hash'), (102,8,12,NULL,NULL)");
    $controller = new class($http, $db) extends Examination {
        protected function hasPermission($module, $action)
        {
            return $module === 'examinations' && $action === 'view';
        }
        public function __construct($http, $db)
        {
            $this->request = $this->response = $http;
            $this->examinationModel = new ExaminationModel($db);
        }
    };

    $read = static function (string $filter, string $search = '') use ($http, $controller): array {
        $http->filter = $filter;
        $http->search = $search;
        Events::$queries = 0;
        $page = $controller->getExaminationsData();
        $expected = $filter === '' && $search === '' ? 2 : 3;
        check(Events::$discoveries <= 1, 'Repeated schema discovery on the same connection');
        check(Events::$queries === $expected, "Expected $expected registry queries for [$filter][$search]");
        check($page['recordsTotal'] === '4' && $page['recordsFiltered'] === (string) count($page['data']), 'Clinic counts');
        return $page;
    };
    $page = $read('');
    check(array_column($page['data'], 'documentation_state', 'id') === [
        14 => 'draft', 13 => 'overdue_draft', 12 => 'ready_to_sign', 11 => 'signed',
    ], 'Only a matching examination and clinic signature locks the note');
    check(array_column($page['data'], 'status', 'id')[11] === 'entered_in_error', 'Keep the correction marker');
    $json = json_encode($page, JSON_THROW_ON_ERROR);
    check(!preg_match('/note_signature_id|snapshot_json|content_hash|examination_notes|private/', $json), 'Keep evidence out of the list');
    check(array_column($read('signed')['data'], 'id') === [11], 'Signed filter');
    check(array_column($read('ready_to_sign')['data'], 'id') === [12], 'Ready to sign filter');
    check(array_column($read('overdue_draft')['data'], 'id') === [13], 'Overdue drafts');
    check(array_column($read('', '%')['data'], 'id') === [11], 'Literal percent on marked history');
    check(array_column($read('', '_')['data'], 'id') === [14, 12], 'Literal underscore in in_progress and a_b');
    check(array_column($read('ready_to_sign', 'Inactive File')['data'], 'id') === [12], 'Inactive file');
    check($read('signed', 'Inactive File')['data'] === [], 'Search intersects documentation state');
    $stats = $controller->getExaminationStats();
    check((int) $stats['total_examinations'] === 4 && (int) $stats['completed_examinations'] === 2
        && (int) $stats['pending_examinations'] === 1, 'Dashboard clinic counts');
    foreach ([15, 16, 17, 18] as $id) {
        check($read('', "EX$id")['data'] === [], "Hidden search result $id");
        check($controller->getExaminationData($id) === ['error' => 'Examination not found'], "Data exposed $id");
        foreach (['show', 'edit', 'duplicate'] as $action) {
            try {
                $controller->$action($id);
                throw new RuntimeException("$action exposed $id");
            } catch (CodeIgniter\Exceptions\PageNotFoundException $expected) {
                // Same concealment as a missing examination.
            }
        }
    }
    $http->clinic = 9;
    $empty = ['draw' => 1, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => []];
    check($controller->getExaminationsData() === $empty, 'Empty clinic uses integer zeros');
    $http->failRead = true;
    check($controller->getExaminationsData() === $empty + ['error' => 'Examination.error_loading_data'], 'Error uses integer zeros');
    echo ($argv[1] ?? '') === '--json' ? $json : "Examination registry reads passed.\n";
}
