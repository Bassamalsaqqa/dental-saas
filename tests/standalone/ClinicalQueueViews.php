<?php

declare(strict_types=1);

// Offline controller and native views. Use the CI query builder without starting the app.
namespace CodeIgniter\Events {
    final class Events
    {
        public static int $reads = 0;
        public static bool $fail = false;
        public static function trigger($event, $query): void
        {
            if ($event !== 'DBQuery') throw new \LogicException($event);
            self::$reads++;
            if (self::$fail) throw new \RuntimeException('private queue marker');
        }
    }
}

namespace {
    use App\Controllers\Treatment;
    use App\Services\NavigationService;
    use CodeIgniter\Database\SQLite3\Connection;
    use CodeIgniter\Events\Events;

    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    $loader = require dirname(__DIR__, 2) . '/vendor/autoload.php';
    $loader->addPsr4('App\\', APPPATH);

    function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }
    function config($key) {
        check($key === Config\Feature::class, 'Unexpected configuration');
        return (object) ['limitZeroAsAll' => true];
    }
    function session($key = null) {
        return $key === null ? new class {
            public function get($key) { return $key === 'active_clinic_id' ? 1 : null; }
        } : null;
    }
    function has_permission($module, $action) { return in_array("$module:$action", $GLOBALS['grants'], true); }
    function lang($key, $args = []) {
        [$file, $name] = explode('.', $key, 2);
        $text = $GLOBALS['labels'][$file][$name] ?? $key;
        foreach ($args as $k => $v) $text = str_replace('{' . $k . '}', (string) $v, $text);
        return $text;
    }
    function esc($s, $context = null) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
    function helper($key) {}
    function asset_version($path) { return 'test'; }
    function formatDate($date) { return $date; }
    function old($key, $default = null) { return $default; }
    function csrf_field() { return ''; }
    function base_url($path = '') { return '/' . $path; }
    function workflow_context_url($path, $return) { return (new NavigationService())->withReturnTo($path, $return); }
    function log_message($level, $message) { $GLOBALS['logs'][] = $message; }
    function view($path, $data) {
        return (new class {
            private array $data;
            public function getData() { return $this->data; }
            public function extend($name) {}
            public function section($name) {}
            public function endSection() {}
            public function render($path, $data) {
                $this->data = $data;
                extract($data);
                ob_start();
                include APPPATH . 'Views/' . $path . '.php';
                return ob_get_clean();
            }
        })->render($path, $data);
    }

    $db = new Connection(['database' => ':memory:', 'DBDebug' => true]);
    check($db->database === ':memory:', 'Expected SQLite memory database');
    $db->query('CREATE TABLE patients (id, clinic_id, patient_id, first_name, last_name, deleted_at)');
    $db->query("INSERT INTO patients VALUES (7,1,'P7','<Demo>','تجربة',NULL)");
    $db->query('CREATE TABLE clinical_procedures (id INTEGER PRIMARY KEY, clinic_id, patient_id, treatment_id,
        status, accepted_at, scheduled_appointment_id, procedure_name, tooth_numbers)');
    $controller = new class($db) extends Treatment {
        public mixed $page = null;
        public function __construct($db) {
            $this->db = $db;
            $this->request = $this->treatmentModel = $this;
        }
        public function getGet($key) { return $key === 'accepted_page' ? $this->page : null; }
        public function getTreatmentStatsByClinic($id) { return ['total'=>102, 'active'=>101, 'completed'=>1]; }
        protected function view(string $name, array $data = [], array $options = []): string { return view($name, $data); }
    };

    foreach (['en', 'ar'] as $locale) {
        foreach (['Studio', 'Treatment', 'Examination', 'Finance', 'UI'] as $group) {
            $labels[$group] = require APPPATH . "Language/$locale/$group.php";
        }
        $grants = ['treatments:view', 'appointments:create'];
        $controller->page = null;
        check(!str_contains($controller->index(), 'id="accepted-treatments"'), 'No empty preview');
        $controller->page = '2';
        check(str_contains($controller->index(), lang('Treatment.no_unscheduled_treatments')), 'Explicit empty queue');
        foreach (range(1, 101) as $id) {
            $db->query("INSERT INTO clinical_procedures (clinic_id,patient_id,treatment_id,status,procedure_name)
                VALUES (1,7,?,'accepted',?)", [$id + 200, "Procedure $id"]);
        }
        $controller->page = null;
        $preview = $controller->index();
        check(substr_count($preview, 'class="registry-task ') === 8 && !str_contains($preview, 'Procedure 9')
            && str_contains($preview, '/treatments?accepted_page=1#accepted-treatments')
            && str_contains($preview, lang('Treatment.view_all_unscheduled', ['count'=>101])), 'Preview reaches the full queue');
        foreach (['1', ['2'], '-1', '2junk'] as $controller->page) {
            $first = $controller->index();
            check(substr_count($first, 'class="registry-task ') === 100 && str_contains($first, 'Procedure 9</strong>')
                && !str_contains($first, 'Procedure 101') && !str_contains($first, 'rel="prev"')
                && str_contains($first, 'rel="next" href="/treatments?accepted_page=2#accepted-treatments"'), 'First queue page');
        }
        $controller->page = '9999';
        $last = $controller->index();
        $procedureId = (int) $db->insertID();
        check(substr_count($last, 'class="registry-task ') === 1 && str_contains($last, 'Procedure 101')
            && str_contains($last, '&lt;Demo&gt;') && !str_contains($last, 'rel="next"')
            && str_contains($last, 'rel="prev" href="/treatments?accepted_page=1#accepted-treatments"')
            && str_contains($last, '/treatment/301?return_to=treatments%3Faccepted_page%3D2')
            && str_contains($last, '/appointment/create?patient_id=7&amp;clinical_procedure_id=' . $procedureId
                . '&amp;appointment_type=treatment&amp;return_to=treatments%3Faccepted_page%3D2'), 'Clamped page and return context');
        $grants = ['treatments:view'];
        check(!str_contains($controller->index(), '/appointment/create?'), 'Booking requires appointment creation');
        $controller->page = '2';
        Events::$fail = true;
        $failure = $controller->index();
        Events::$fail = false;
        check(str_contains($failure, lang('Studio.listFailed'))
            && str_contains($failure, 'href="/treatments?accepted_page=2#accepted-treatments"')
            && !str_contains($failure, lang('Treatment.no_unscheduled_treatments'))
            && !str_contains($failure . implode('', $logs), 'private queue marker')
            && str_contains($controller->index(), 'Procedure 101'), 'Safe queue retry in context');
        $grants = ['appointments:create'];
        Events::$reads = 0;
        check(!str_contains($controller->index(), 'Procedure 101') && Events::$reads === 0, 'No queue read without view access');
        $db->query('UPDATE clinical_procedures SET scheduled_appointment_id = 15');

        foreach (['patients:view' => true, 'odontogram:view' => false] as $grant => $expected) {
            $grants = ['examinations:view', 'examinations:create', $grant];
            $html = view('examination/index', ['treatingDoctors'=>[['user_id'=>3, 'name'=>'Demo Doctor']]]);
            preg_match('~id="clinical-config">(.+?)</script>~s', $html, $matches);
            $registry = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
            check($registry['can']['chart'] === $expected && $registry['can']['patient'] === $expected, 'Chart follows patient access');
            check(str_contains($html, 'name="after_save" value="odontogram"') === $expected, 'Quick creation follows chart access');
        }

        $grants = ['appointments:view', 'patients:view', 'treatments:view'];
        $data = ['today_routing'=>['groups'=>[]], 'upcoming_appointments'=>[], 'can_route_appointments'=>true,
            'recent_patients'=>[], 'appointment_recovery_queue'=>['count'=>0], 'accepted_treatment_queue'=>['count'=>0]];
        $empty = view('dashboard/index', $data);
        check(str_contains($empty, lang('Studio.todayNoBookings')) && str_contains($empty, lang('Studio.noUpcoming'))
            && str_contains($empty, lang('Studio.noPatients')) && !str_contains($empty, 'role="alert"')
            && substr_count($empty, '/treatments?accepted_page=1#accepted-treatments') === 1
            && !str_contains($empty, 'attention-queue-link--notes'), 'Real empty messages and permitted destinations');
        $failed = view('dashboard/index', ['dashboard_unavailable'=>true]);
        check(!str_contains($failed, 'attention-queue-count') && !str_contains($failed, 'empty-agenda')
            && str_contains($failed, lang('Studio.listFailed')) && str_contains($failed, 'href="/dashboard"'), 'Safe dashboard retry');
        $partial = view('dashboard/index', ['upcoming_appointments'=>null, 'recent_patients'=>null,
            'accepted_treatment_queue'=>['count'=>null]] + $data);
        check(!str_contains($partial, lang('Studio.noPatients')) && !str_contains($partial, lang('Studio.noUpcoming'))
            && !str_contains($partial, 'id="count-tab-upcoming"') && str_contains($partial, lang('Studio.todayNoBookings'))
            && substr_count($partial, 'class="attention-queue-count" dir="ltr">—') === 1
            && str_contains($partial, 'href="/dashboard"'), 'No invented empty states on partial failure');
    }
    echo "Clinical queue views passed in English and Arabic.\n";
}
