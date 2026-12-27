<?php

declare(strict_types=1);

// CLI only. Run the real CI query builder and models without booting application services.
namespace CodeIgniter\Events {
    class Events
    {
        public static array $queries = [];
        public static function trigger($event, $query): void
        {
            if ($event !== 'DBQuery') throw new \LogicException($event);
            self::$queries[] = $query->getQuery();
        }
    }
}

namespace {
    use App\Controllers\Api\Search;
    use App\Controllers\Api\V1\Search as PublicSearch;
    use App\Controllers\Patient;
    use App\Libraries\ApiRuntimeContext;
    use App\Models\ExaminationModel;
    use App\Models\PatientModel;
    use CodeIgniter\Database\SQLite3\Connection;
    use CodeIgniter\Events\Events;

    if (PHP_SAPI !== 'cli') exit(2);
    $root = dirname(__DIR__, 2);
    $loader = require $root . '/vendor/autoload.php';
    $loader->addPsr4('App\\', $root . '/app');
    require $root . '/app/Helpers/api_helper.php';

    function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }
    function config($name)
    {
        check($name === Config\Feature::class, 'Unexpected config');
        return (object) ['limitZeroAsAll' => true];
    }
    function log_message($level, $message)
    {
        if ($level === 'error') throw new RuntimeException($message);
    }
    function formatDateTime($date) { return $date; }
    function formatDate($date) { return $date; }
    function session() { return $GLOBALS['http']; }
    function service($key)
    {
        check(in_array($key, ['session', 'response'], true), 'Unexpected service');
        return $GLOBALS['http'];
    }

    $http = new class {
        public int $clinic = 1;
        public int $status = 200;
        public string $method = 'GET';
        public array $params = [];
        public function get($key) { return $key === 'active_clinic_id' ? $this->clinic : null; }
        public function getMethod() { return $this->method; }
        public function getHeaderLine($key) { return ""; }
        public function getGet($key = null) {
            if ($this->method !== 'GET') throw new LogicException('GET on POST');
            return $key === null ? $this->params : ($this->params[$key] ?? null);
        }
        public function getPost() {
            if ($this->method !== 'POST') throw new LogicException('POST on GET');
            return $this->params;
        }
        public function setStatusCode($code) { $this->status = $code; return $this; }
        public function setHeader(...$args) { return $this; }
        public function setJSON($data) { return $data; }
    };

    $db = new Connection(['database' => ':memory:', 'DBDebug' => true]);
    check($db->DBDriver === 'SQLite3' && $db->database === ':memory:', 'Expected SQLite memory database');
    $db->query('CREATE TABLE patients (id INTEGER PRIMARY KEY, clinic_id INTEGER, status, patient_id, first_name,
        last_name, phone, email, city, gender, date_of_birth, created_at, notes)');
    $db->query("INSERT INTO patients VALUES
        (1,1,'active','A','Test','Same','555','one@local','City','Female','2001-01-01','2026-01-02','private'),
        (2,1,'active','B','Test','Same','555','two@local','City','Male',NULL,'2026-01-03','private'),
        (3,1,'active','C','سهى','عمر','090','three@local','Town',NULL,NULL,'2026-01-01','private'),
        (4,1,'inactive','D','Test','Same','555','inactive@local','City',NULL,NULL,'2026-01-04','private'),
        (5,2,'active','E','Test','Same','555','foreign@local','City',NULL,NULL,'2026-01-05','private')");
    $db->query('CREATE TABLE examinations (clinic_id INTEGER, patient_id INTEGER)');
    $db->query('INSERT INTO examinations VALUES (1,1),(1,1),(2,1),(1,2)');
    $db->query('ALTER TABLE examinations ADD COLUMN deleted_at TEXT');
    $db->query("INSERT INTO examinations VALUES (1,1,'2026-01-01'),(1,5,NULL),(1,4,NULL)");
    $db->connID->createFunction('CONCAT', static fn(...$args) => implode('', $args));

    $db->connID->createFunction('REGEXP_REPLACE', static fn($value,$pattern,$replace) =>
        preg_replace('/'.$pattern.'/', $replace, (string) $value));
    $db->query('ALTER TABLE patients ADD COLUMN deleted_at TEXT');
    $model = new PatientModel($db);
    $registry = new class($model, $http, $db) extends Patient {
        protected function isLoggedIn() { return false; }
        public function __construct($model, $http, $db) {
            $this->patientModel = $model;
            $this->examinationModel = new ExaminationModel($db);
            $this->request = $this->response = $http;
        }
    };
    trait PickerFixture {
        public function __construct($model, $http) {
            $this->patientModel = $model;
            $this->request = $this->response = $http;
        }
    }
    $session = new class($model, $http) extends Search { use PickerFixture; };
    $public = new class($model, $http) extends PublicSearch { use PickerFixture; };

    foreach (['GET', 'POST'] as $http->method) {
        // Reuse the same model after an empty result to catch retained search predicates.
        foreach ([
            ['foreign', 1, 0, [], 2], ['City', 1, 3, [2, 1], 4], ['City', 3, 3, [], 2],
            ['', 1, 4, [2, 1], 3], ['  ', 1, 4, [2, 1], 3], ['0', 0, 1, [3], 4], ['', 4, 4, [], 1],
        ] as [$term, $start, $filtered, $ids, $reads]) {
            $http->params = ['draw' => '7', 'length' => '2', 'start' => $start, 'search' => ['value' => $term]];
            Events::$queries = [];
            $page = $registry->getData();
            $label = "$http->method '$term' at $start";
            check([$page['draw'], $page['recordsTotal'], $page['recordsFiltered']] === [7, 4, $filtered], "$label totals");
            check(array_column($page['data'], 'id') === $ids && count(Events::$queries) === $reads, "$label page/reads");
            if ($ids) {
                check(!str_contains(Events::$queries[count(Events::$queries) - 2], '*')
                    && !str_contains(Events::$queries[count(Events::$queries) - 2], 'notes'), 'Registry avoids clinical fields');
                check(array_column($page['data'], 'gender') === ($term === '0' ? [''] : ['male', 'female'])
                    && array_column($page['data'], 'examinations') === ($term === '0' ? [0] : [1, 2]), "$label fields and scoped examinations");
            }
        }
    }
    $http->params = ['start' => -1, 'length' => 0, 'order' => [['dir' => 'asc']]];
    check(array_column($registry->getData()['data'], 'id') === [3], 'Minimum bounds and ascending order');
    foreach ([[[], 100], [['length' => 999], 200]] as [$http->params, $limit]) {
        Events::$queries = [];
        $page = $registry->getData();
        check(array_column($page['data'], 'id') === [4, 2, 1, 3]
            && str_ends_with(trim(Events::$queries[1]), "LIMIT $limit"), "Registry limit $limit and default order");
    }
    $http->clinic = 3;
    Events::$queries = [];
    check($registry->getData() === ['draw' => 1, 'recordsTotal' => 0, 'recordsFiltered' => 0, 'data' => []]
        && count(Events::$queries) === 1, 'Empty clinic reads only its total');

    $http->clinic = 1;
    $http->method = 'GET';
    foreach ([$session, $public] as $picker) {
        if ($picker === $public) {
            $http->clinic = 2; // A session cannot select the public clinic.
            ApiRuntimeContext::setClinicId(1);
        }
        foreach ([
            // Query, page IDs, total, more, SQL reads.
            [[], [1, 2, 3], 3, false, 1],
            [['q' => '0'], [3], 1, false, 1],
            [['q' => 'Test Same'], [1, 2], 2, false, 1],
            [['q' => 'سهى'], [3], 1, false, 1],
            [['q' => 'one@local'], [1], 1, false, 1],
            [['q' => 'B'], [2], 1, false, 1],
            [['q' => 'foreign'], [], 0, false, 1],
            [['q' => 'inactive'], [], 0, false, 1],
            [['q' => '555', 'limit' => '2'], [1, 2], 2, false, 2],
            [['limit' => '2'], [1, 2], 3, true, 2],
            [['limit' => '2', 'page' => '2'], [3], 3, false, 2],
            [['limit' => '2', 'page' => '3'], [], 3, false, 2],
            [['limit' => '0'], [1, 2, 3], 3, false, 1],
        ] as [$http->params, $ids, $total, $more, $reads]) {
            Events::$queries = [];
            $page = $picker->patients();
            $label = json_encode($http->params, JSON_THROW_ON_ERROR);
            check([$page['total'], $page['pagination']['more'], array_column($page['results'], 'id')]
                === [$total, $more, $ids], "$label picker page");
            check(count(Events::$queries) === $reads, "$label picker reads");
            check(strtok(str_replace('`', '', Events::$queries[0]), "\n")
                === 'SELECT id, patient_id, first_name, last_name, phone', "$label picker projection");
            check(array_column($page['results'], 'patient_code') === ($picker === $session
                ? array_map(fn($id) => [1 => 'A', 2 => 'B', 3 => 'C'][$id], $ids) : []), "$label disambiguation");
        }
        foreach (['0'=>20, '-1'=>20, '999'=>100] as $raw => $bounded) {
            $http->params = ['page'=>'0', 'limit'=>(string) $raw];
            Events::$queries = [];
            $page = $picker->patients();
            check(count(Events::$queries) === 1 && $page['total'] === 3 && !$page['pagination']['more']
                && str_ends_with(trim(Events::$queries[0]), "LIMIT $bounded"), 'Bounded first page');
        }
    }
    ApiRuntimeContext::clear();
    $http->clinic = 1;
    check($model->searchPatientsByClinic(1, 'one@local')[0]['notes'] === 'private', 'Full web search fields');

    $db->query("UPDATE patients SET phone = '059-123 4567' WHERE id IN (1,4,5)");
    check($model->activePhoneInClinic(1, '0591234567'), 'Shared formatted phone not detected');
    check(array_column($model->searchPatientsByClinic(1, '0591234567'), 'id') === [1], 'Scoped formatted phone search');
    check($model->countSearchPatientsByClinic(1, '0591234567') === 1, 'Formatted phone count');
    $db->query("UPDATE patients SET deleted_at = '2026-12-26' WHERE id=1");
    check((new ExaminationModel($db))->countByPatientIdsForClinic(1, [1, 2, 4, 5]) === [1=>0, 2=>1, 4=>1, 5=>0],
        'Only undeleted examinations and local undeleted files count, including inactive patients');
    check($model->searchPatientsByClinic(1, '0591234567') === [], 'Deleted file appeared in the picker');
    check(!$model->activePhoneInClinic(1, '0591234567'), 'Deleted, inactive or other clinic match disclosed');
    Events::$queries = [];
    check($public->patients()['error']['code'] === 'tenant_context_forbidden' && $http->status === 403, 'Missing API clinic');
    $http->clinic = 0;
    $http->status = 200;
    check($session->patients()['error']['code'] === 'tenant_context_forbidden' && $http->status === 403, 'Missing session clinic');
    $http->status = 200;
    check($registry->getData() === ['error' => 'TENANT_CONTEXT_REQUIRED'] && $http->status === 403, 'Missing registry clinic');
    check(Events::$queries === [], 'No reads without clinic context');
    echo "Patient registry, session and public search reads passed.\n";
}
