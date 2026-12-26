<?php
// CLI only. Count calls at the controller boundary, excluding view helpers.
namespace App\Controllers {
    trait ClinicalPrint {}
    class BaseController {
        protected $request;
        public array $data;
        protected function view($path, $data) {
            $this->data = $data;
            return view($path, $data);
        }
    }
    function formatDate($value) { ++$GLOBALS['calls']['date']; return \formatDate($value); }
    function formatTime($value) { ++$GLOBALS['calls']['time']; return \formatTime($value); }
    function formatDateTime($value) { ++$GLOBALS['calls']['created']; return \formatDateTime($value); }
}
namespace App\Services {
    class ProviderDirectoryService {
        public int $reads = 0;
        public function getBookingContext($id) {
            if ($id !== 1 || ++$this->reads !== 1) throw new \Error('Booking context');
            return ['chair_options'=>['Room 1'], 'providers'=>[['user_id'=>7,'name'=>'Demo Doctor']],
                'rooms'=>[['id'=>3,'name'=>'Room 3']]];
        }
    }
    class ClinicSchedulingSettings { public function timezone($id) { return 'UTC'; } }
    class ClinicTemporalPolicyService {
        public static function now($zone) { return new \DateTimeImmutable('2026-12-17'); }
    }
}
namespace Config {
    class Services { public static function validation() { return null; } }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    $argv[2] = 'registry';
    ob_start();
    require __DIR__.'/../_support/fixtures/PatientWorkflowPresenter.php';
    ob_end_clean();
    require_once APPPATH.'Libraries/PatientHistoryReturn.php';
    require_once APPPATH.'Libraries/PersonNameSearch.php';
    require APPPATH.'Libraries/DirectoryReturn.php';
    require APPPATH.'Services/NavigationService.php';
    require APPPATH.'Controllers/Appointment.php';
    foreach (['Inventory','UserRole','ClinicRooms','DoctorScheduling','DoctorSchedulingOutcome'] as $group) {
        $translations[$group] = require APPPATH."Language/$locale/$group.php";
    }
    function uri_string() { return 'appointments'; }
    function current_url($object) { return new class { public function __toString() { return base_url('appointments'); } }; }
    function stableHtml($html) {
        return preg_replace('/name="(print_request|registration_key)" value="[a-f0-9]{32}"/', 'name="$1" value="nonce"', $html);
    }
    class AppointmentFixture extends App\Controllers\Appointment {
        public function __construct(private array $query, private array $rows) {
            $this->request = $this->appointmentModel = $this;
            $this->providerDirectoryService = new App\Services\ProviderDirectoryService();
        }
        public function getGet($key) { return $this->query[$key] ?? null; }
        public function getAppointmentsByDateByClinic($clinic, $date) {
            if ([$clinic,$date] !== [1,'2026-12-18']) throw new Error('Date scope');
            return [...$this->rows, ['status'=>'confirmed','first_name'=>'Other'], ['status'=>'ready','first_name'=>$this->query['search']]];
        }
        public function getAppointmentsByClinic(...$args) {
            if ($args !== [1,100,100,$this->query['search'],'confirmed']) throw new Error('List filters');
            return $this->rows;
        }
        public function countAppointmentsByClinic(...$args) {
            if ($args !== [1,$this->query['search'],'confirmed']) throw new Error('Count filters');
            return 201;
        }
    }
    $search = $locale === 'ar' ? 'تجريبي' : 'Demo';
    $rows = [];
    foreach (range(1,100) as $id) {
        $rows[] = ['id'=>$id,'appointment_id'=>"APT-$id",'first_name'=>$search,'last_name'=>"Example $id",
            'appointment_type'=>'consultation','status'=>'confirmed','appointment_date'=>'2026-12-18',
            'appointment_time'=>'09:00','created_at'=>'2026-12-01 13:00:00','chair_name'=>'Room 1'];
    }
    foreach (['','all'] as $mode) {
        $pageType = $mode ? 'visit-all' : 'visit-day';
        $controller = new AppointmentFixture(['view'=>$mode,'date'=>'2026-12-18','status'=>'confirmed','search'=>$search,'page'=>2], $rows);
        $calls = ['date'=>0,'time'=>0,'created'=>0];
        $reviewScripts = '';
        $visitCardRenders = 0;
        $html = stableHtml($controller->index().$reviewScripts);
        echo "$locale $pageType ".json_encode($calls).' '.hash('sha256',$html)."\n";
        if ($visitCardRenders !== ($mode ? 0 : 100)) throw new Error("Card renders: $visitCardRenders");
        $data = $controller->data;
        if (array_values($calls) !== [1,0,0] || $data['appointments'] !== $rows || count($data['dayboard_appointments']) !== ($mode ? 0 : 102)
            || isset($data['stats']) || $data['selected_date_formatted'] !== '2026-12-18'
            || $data['chair_options'] !== ['Room 1'] || !str_contains($html,'Demo Doctor')
            || substr_count($html, $mode ? 'data-record-link' : 'class="visit-card"') !== ($mode ? 100 : 200)) {
            throw new Error('Index contract');
        }
        foreach ($data['appointments'] as $i=>$row) {
            $data['appointments'][$i] = $row + ['appointment_date_formatted'=>'unused date',
                'appointment_time_formatted'=>'unused time','created_at_formatted'=>'unused creation'];
        }
        $reviewScripts = '';
        if ($html !== stableHtml(view('appointment/index',$data).$reviewScripts)) throw new Error('Formatted field consumed');
        if ($mode) continue;

        // Interleaved stages and non-contiguous keys must keep the agenda's ordering within each lane.
        $data['appointments'] = [];
        foreach (['confirmed','ready','scheduled','completed','arrived','in_chair','cancelled','checkout','no_show','unknown'] as $i=>$stage) {
            $data['appointments'][2*$i] = ['status'=>$stage] + $rows[$i];
        }
        $dom = new DOMDocument();
        $dom->loadHTML(view('appointment/index', $data), LIBXML_NOERROR | LIBXML_NONET);
        $xpath = new DOMXPath($dom);
        foreach (['visit-agenda'=>range(1,10), 'visit-lane--booked'=>[1,3], 'visit-lane--waiting'=>[2,5],
            'visit-lane--care'=>[6], 'visit-lane--finished'=>[4,8], 'visit-lane--followup'=>[7,9]] as $group=>$ids) {
            $links = $xpath->query("//section[contains(@class,'$group')]//a[@class='visit-card']");
            $actual = [];
            foreach ($links as $link) {
                $actual[] = (int) basename(parse_url($link->getAttribute('href'), PHP_URL_PATH));
            }
            if ($actual !== $ids) throw new Error("Unexpected order in $group");
        }
    }
}
