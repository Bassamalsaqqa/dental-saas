<?php
// Offline controller-to-HTML proof. Synthetic session, appointments and write failures only.
namespace CodeIgniter\Validation {
    class Validation {
        public function __construct(private array $errors = []) {}
        public function getErrors() { return $this->errors; }
        public function hasError($field) { return isset($this->errors[$field]); }
        public function setError($field, $message) { $this->errors[$field] = $message; return $this; }
    }
}
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}
namespace CodeIgniter\Database {
    class BaseConnection { public int $transDepth = 1; }
}
namespace CodeIgniter\I18n {
    class Time { public static function now($zone) { return new \DateTimeImmutable('2026-12-17', $zone); } }
}
namespace App\Services {
    require_once __DIR__.'/../../app/Services/ClinicalAppointmentContextService.php';
    class AcceptedTreatmentQueueService {
        public function summary(...$args) { return ['page'=>1]; }
    }
    class ProviderDirectoryService {
        public function listForClinic($id) {
            if (!isset($GLOBALS['doctors'])) throw new \RuntimeException('Roster unavailable');
            return $GLOBALS['doctors'];
        }
    }
    class TreatingDoctorPrice { public function forTreatment(int $clinic, array $treatment): ?string { return null; } }
    class ClinicalVersions {
        public function page(string $kind, array $row, mixed $requested): ?array {
            if ($kind !== 'treatment' || $row['clinic_id'] !== 1 || $requested !== null) throw new \Exception('Unexpected version request');
            return null;
        }
    }
    class ExaminationError {
        public const REASON = "DENTA:entered-in-error:v1";
        public static function blocked($db, int $clinic, int $exam, bool $lock = true): bool {
            if (!$exam) return false;
            if ($clinic !== 1 || !isset($GLOBALS['exams'][$exam])) throw new \Exception('Unscoped examination');
            return !empty($GLOBALS['exams'][$exam]['entered_in_error']);
        }
    }
    class InventoryUsageService {
        public function record($clinic, $input, $actor, $options) {
            if ($clinic !== 1 || $input['treatment_id'] !== 301) throw new \Exception('Unexpected usage context');
            return ['success'=>false, 'message'=>$GLOBALS['usageFailure']];
        }
    }
    class RecoveryContext extends ClinicalAppointmentContextService {
        public function __construct() { parent::__construct(new \CodeIgniter\Database\BaseConnection()); }
        public function billed(...$args): bool { return $GLOBALS['locked']; }
        public function correction(int $clinic, string $kind, int $id, array $locked, array $input, bool $completedAmendment = false): array {
            if (isset($GLOBALS['corrections'])) {
                ++$GLOBALS['corrections'];
                // Stop the synthetic writer before any mutation.
                throw new \App\Libraries\RecordChanged();
            }
            return parent::correction($clinic, $kind, $id, $locked, $input, $completedAmendment);
        }
        public function resolve($clinic, $patient, $id): ?array {
            if ($id === '' || $id === null) return null;
            $visit = $GLOBALS['visits'][ClinicSchedulingSettings::positiveInt($id)] ?? null;
            if ($clinic !== 1 || !$visit || $visit['patient_id'] !== $patient) throw new \DomainException('Invalid visit');
            return $visit;
        }
        public function attribution($clinic, $patient, $visit, $post): array {
            ++$GLOBALS['attributions'];
            if ($visit && ((string) $visit['schedule_revision'] !== $post['source_schedule_revision']
                || (string) $visit['provider_user_id'] !== $post['source_provider_user_id'])) {
                throw new \DomainException(lang('DoctorScheduleSettings.changedVisit'));
            }
            if ($post['treating_user_id'] === '99') throw new \DomainException(lang('DoctorScheduleSettings.invalidDoctor'));
            return [];
        }
    }
    class ClinicalWriteTransaction {
        public static function run($db, $write, $requireOwner) {
            if ($requireOwner !== true) throw new \Exception('Transaction ownership');
            return $write();
        }
        public static function lockTreatmentForReview($db, $clinic, $id) {
            if ($clinic !== 1 || $id !== 301) throw new \Exception('Unexpected treatment lock');
            return ($db->changes['row'] ?? []) + $db->find($id);
        }
        public static function lockParents($db, $clinic, $patient, $exam) {
            $GLOBALS['locks'][] = [$clinic, (int) $patient, $exam];
            return $exam ? $GLOBALS['exams'][$exam] + ['status'=>'pending'] : null;
        }
    }
}
namespace App\Models {
    class ClinicalChargeLineModel {
        public static function isOpen($line) { return in_array($line['status'], ['planned','accepted','completed'], true); }
        public static function isInvoiceable($line) { return $line['status'] === 'completed' && !$line['finance_id']; }
    }
    class ClinicUserModel {
        public function getActiveUserDirectoryByClinic($id) { return []; }
    }
    class ExaminationModel {
        public const VISIT_STATUSES = ['pending','in_progress','completed'];
        public function where($key, $id) {
            if ($key !== 'clinic_id' || $id !== 1) throw new \Exception('Clinic scope');
            return $this;
        }
        public function find($id) { return $GLOBALS['exams'][$id] ?? null; }
    }
    class InventoryBatchModel {
        public function expiryByItem($clinic, $ids) {
            if ($clinic !== 1 || $ids !== [4]) throw new \Error('Unexpected lot scope');
            return [];
        }
        public static function expiryAlerts($item, $day) { return []; }
    }
    class InventoryUsageModel {
        public function where(...$args) { return $this; }
        public function orderBy(...$args) { return $this; }
        public function findAll() { return []; }
    }
    class PatientModel extends ExaminationModel {
        public function find($id) {
            return $GLOBALS['patients'][$id] ?? null;
        }
    }
}
namespace App\Controllers {
    function session($key = null) {
        return $key === null ? $GLOBALS['session'] : $GLOBALS['session']->get($key);
    }
    function single_service($name) {
        if ($name !== 'validation') throw new \Exception('Unexpected service');
        return new \CodeIgniter\Validation\Validation();
    }
    function log_message($level, $message) {
        if (!in_array($message, ['TREATMENT_CREATE_FAILED','TREATMENT_UPDATE_FAILED','TREATMENT_DOCTOR_LIST_FAILED'], true)) throw new \Exception('Unexpected log');
    }
    function redirect() {
        return new class {
            public string $url;
            public function to($url) { $this->url = $url; return $this; }
            public function back() { return $this->to(base_url('patient/102')); }
            public function withInput() { $GLOBALS['redirectDraft'] = $GLOBALS['posted']; return $this; }
            public function with($key, $value) { $GLOBALS['syntheticSession'][$key] = $value; return $this; }
        };
    }
    trait ClinicalPrint {}
    class BaseController {
        protected $request, $validator;
        protected function validate($rules) {
            $GLOBALS['posted'] = $this->request->getPost();
            $errors = $this->valid ? [] : ['description' => 'Check <description>'];
            $this->validator = new \CodeIgniter\Validation\Validation($errors);
            return $this->valid;
        }
        protected function getCurrentUser() { return (object) ['id'=>session('user_id')]; }
        protected function sanitizeInternalReturnTo($value, $allowed) {
            if (!is_string($value) || !preg_match('#^[a-z0-9/_?=&-]+$#iD', $value)) return null;
            return in_array(strtok($value, '/?'), $allowed, true) ? $value : null;
        }
        protected function view($path, $data) { return view($path, $data); }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    $argv[2] = 'recovery';
    ob_start();
    require __DIR__.'/../_support/fixtures/PatientWorkflowPresenter.php';
    ob_end_clean();
    require APPPATH.'Libraries/TreatmentCatalog.php';
    require APPPATH.'Libraries/RecordRevision.php';
    require APPPATH.'Libraries/RecordChanged.php';
    require APPPATH.'Services/ClinicalRecordChanged.php';
    require APPPATH.'Services/ClinicalChargeLineService.php';
    require APPPATH.'Services/ClinicSchedulingSettings.php';
    require APPPATH.'Services/DoctorWorkspace.php';
    require APPPATH.'Services/TreatmentStock.php';
    require APPPATH.'Services/InventoryUsageOptions.php';
    require APPPATH.'Services/ClinicTemporalPolicyService.php';
    require_once APPPATH.'Libraries/StudioContext.php';
    require_once APPPATH.'Libraries/FormRetry.php';
    require APPPATH.'Libraries/ClinicalFormRetry.php';
    require APPPATH.'Libraries/PatientHistoryReturn.php';
    require APPPATH.'Controllers/Treatment.php';
    require APPPATH.'Services/ClinicalActionRevision.php';
    require_once APPPATH.'Libraries/TreatmentTimeline.php';
    foreach (['DoctorScheduleSettings', 'DoctorScheduling', 'Inventory', 'ClinicalReview'] as $group) {
        $translations[$group] = require APPPATH."Language/$locale/$group.php";
    }
    foreach (['usagePriceInvalid', 'usageCostLimit', 'stockItemMissing', 'usageQuantityHint'] as $key) {
        $message = lang("Inventory.$key");
        $clinical = in_array($key, ['usagePriceInvalid', 'usageCostLimit'], true) ? lang('Treatment.checkMaterials') : $message;
        if (\App\Services\TreatmentStock::usageError($message, false) !== $clinical
            || \App\Services\TreatmentStock::usageError($message, true) !== $message) {
            throw new Exception("Material disclosure: $key");
        }
    }
    $doctors = [['user_id'=>7,'name'=>'Doctor A'],['user_id'=>8,'name'=>'Doctor B']];
    $patients = [
        101=>['id'=>101,'first_name'=>'Demo','last_name'=>'One','phone'=>'000','patient_id'=>'PAT101'],
        102=>['id'=>102,'first_name'=>'Demo','last_name'=>'Two','phone'=>'001','patient_id'=>'PAT102'],
    ];
    $exams = [
        17=>['patient_id'=>101, 'appointment_id'=>23], 18=>['patient_id'=>102, 'appointment_id'=>24],
        19=>['patient_id'=>101, 'appointment_id'=>null],
    ];
    $visits = [
        23=>['id'=>23, 'patient_id'=>101, 'provider_user_id'=>7, 'schedule_revision'=>3],
        24=>['id'=>24, 'patient_id'=>102, 'provider_user_id'=>8, 'schedule_revision'=>0],
    ];
    $attributions = $inserts = 0;
    $locks = [];
    class RecoverySession {
        public array $data = ['active_clinic_id'=>1, 'user_id'=>5];
        private array $drafts = [];
        public function get($key) {
            if ($key === '_ci_old_input' && isset($GLOBALS['redirectDraft'])) return ['post'=>$GLOBALS['redirectDraft']];
            return $this->data[$key] ?? null;
        }
        public function set($key, $value) {
            if (in_array($key, ['error', 'errors'], true)) { $this->data[$key] = $value; return; }
            if ($key !== '_ci_old_input') throw new Exception('Unexpected session write');
            $GLOBALS['redirectDraft'] = $value['post'] ?? [];
        }
        public function remove($key) {
            if ($key === '_ci_old_input') unset($GLOBALS['redirectDraft']);
            else unset($this->data[$key]);
        }
        public function setTempdata($key, $draft, $ttl) {
            if ($ttl <= 0) throw new Exception('Missing expiry');
            $this->drafts[$key] = $draft;
        }
        public function getTempKeys() { return array_keys($this->drafts); }
        public function getTempdata($key) { return $this->drafts[$key] ?? null; }
        public function removeTempdata($key) { unset($this->drafts[$key]); }
    }
    $session = new RecoverySession();

    class RecoveryController extends App\Controllers\Treatment {
        public ?int $doctor = 7;
        public ?string $languageRetry = null;
        protected function view($path, $data) {
            $this->languageRetry = $data['languageRetry'] ?? null;
            if ($path === 'treatment/index') return $GLOBALS['session']->get('error');
            return parent::view($path, $data);
        }
        public function __construct(public array $post, public bool $valid = false, public array $query = []) {
            $this->request = $this;
            $this->appointmentContextService = new App\Services\RecoveryContext();
            $this->patientModel = new App\Models\PatientModel();
            $this->db = $this->treatmentProcedureService = $this->chargeLineService = $this->inventoryModel = $this->treatmentModel = $this;
        }
        public function insert($row) { ++$GLOBALS['inserts']; return isset($GLOBALS['usageFailure']); }
        public function getTreatmentStatsByClinic($clinic) { return ['total'=>0,'active'=>0,'completed'=>0]; }
        public function getInsertID() { return 301; }
        public function getGet($key = null) { return $key === null ? $this->query : ($this->query[$key] ?? null); }
        public function getPost($key = null) {
            if (is_array($key)) return array_replace(array_fill_keys($key, null), array_intersect_key($this->post, array_flip($key)));
            return $key === null ? $this->post : ($this->post[$key] ?? null);
        }
        private array $filters = [];
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public function __get($field) {
            if ($field !== 'db') throw new Error('Unexpected property');
            return new class extends CodeIgniter\Database\BaseConnection {
                public function table($table) {
                    if ($table !== 'settings') throw new Error('Unexpected settings table');
                    return $this;
                }
                public function where($scope) {
                    if ($scope !== ['clinic_id'=>1,'setting_key'=>'timezone']) throw new Error('Unexpected clock scope');
                    return $this;
                }
                public function get() { return $this; }
                public function getRowArray() { return ['setting_type'=>'string','setting_value'=>'UTC']; }
            };
        }
        public array $missing = [];
        public function tableExists($table) { return !in_array($table, $this->missing, true); }
        public function select($fields) {
            $this->filters = [];
            if ($fields !== 'id, item_name, quantity, unit, unit_price, status, expiry_date') throw new Error('Stock projection');
            return $this;
        }
        public function whereIn($key, $ids) {
            if ($this->filters !== ['clinic_id'=>1,'status'=>'active']
                || $key !== 'id' || $ids !== [4, 9]) throw new Error('Selected items');
            return $this;
        }
        public function orderBy(...$args) { return $this; }
        public string $status = 'active';
        public int $owner = 101;
        public function getTreatmentWithPatientInfoByClinic($clinic, $id) {
            return ['patient_id'=>$this->owner,'patient_number'=>'PAT101','first_name'=>'Demo','last_name'=>'One'] + $this->find($id);
        }
        public function find($id) {
            return ['id'=>301,'clinic_id'=>1,'status'=>$this->status,'examination_id'=>null,'patient_id'=>101,'treating_user_id'=>$this->doctor,'treating_name_snapshot'=>'Historical',
                'treatment_type'=>'','treatment_description'=>'Saved','treatment_notes'=>'Saved notes'];
        }
        public function findAll($limit) { if ($limit !== 2) throw new Error('Stock limit'); return [['id'=>4,'item_name'=>'Demo','quantity'=>9,'unit'=>'box','unit_price'=>'3.50']]; }
        public array $changes = [];
        public ?array $charge = null;
        public function treatmentChargeState(...$args) { return ['charge_protected'=>$GLOBALS['locked'], 'charge_line'=>$this->charge]; }
        public function lockedTreatmentChargeState(...$args) { return $this->changes + $this->treatmentChargeState(); }
        public function reviewedUsage($clinic, $id, $lock) { return $lock ? ($this->changes['usage'] ?? []) : []; }
        public function getForTreatment(...$args) { return null; }
        public function lockedForTreatment(...$args) { return $this->changes['procedure'] ?? null; }
        protected function clinicalCommandFailure($path) { return $path; }
        protected function reviewedRecordRevision() { return $this->post['record_revision'] ?? ''; }
        public function review() {
            $doc = new DOMDocument();
            $doc->loadHTML($this->edit(301), LIBXML_NONET | LIBXML_NOERROR);
            $value = (new DOMXPath($doc))->evaluate('string(//form[@id="treatment-form"]//input[@name="record_revision"]/@value)');
            if (!preg_match('/^[a-f0-9]{64}$/D', $value)) throw new Exception('Missing treatment revision');
            $this->post['record_revision'] = $value;
        }
    }

    $short = $locale === 'ar' ? 'حشو' : 'Fill';
    foreach (['create','unavailable','exam','examMismatch','edit','changed','locked'] as $case) {
        $locked = $case === 'locked';
        $edit = $locked || in_array($case, ['edit','changed'], true);
        $controller = new RecoveryController([
            'original_patient_id'=>$edit ? '101' : '',
            'patient_id'=>in_array($case, ['create','exam','edit','locked'], true) ? '101' : '999', 'return_to'=>'patient/101',
            'appointment_id'=>'23','examination_id'=>in_array($case, ['exam','examMismatch'], true) ? '17' : '',
            'source_provider_user_id'=>'7','source_schedule_revision'=>'3','treating_user_id'=>'8',
            'treatment_type'=>$edit ? App\Libraries\TreatmentCatalog::KEEP_UNKNOWN : 'adult_prophylaxis',
            'tooth_number'=>'16','description'=>$short,'start_date'=>'2026-12-18','estimated_duration'=>'',
            'treatment_notes'=>'','charge_enabled'=>'1','charge_notes'=>'A & B','charge_unit_price'=>'1.20',
            'usage_date'=>'2026-12-17','usage_notes'=>'<draft>','usage_items'=>[3=>['item_id'=>'4','quantity'=>'2'], ['item_id'=>'9','quantity'=>'7']],
        ]);
        if ($edit) $controller->post['original_treating_user_id'] = '7';
        if ($case === 'edit') {
            $controller->post['return_to'] = 'users/7?tab=treatments&page=2';
            $controller->post['charge_enabled'] = '0';
        }
        if ($case === 'unavailable') {
            unset($controller->post['appointment_id'], $controller->post['source_provider_user_id'], $controller->post['source_schedule_revision']);
            $controller->post['return_to'] = 'treatments';
        }
        if ($case !== 'edit') $controller->post['usage_enabled'] = '1';
        if (!$edit) $controller->post['procedure_intent'] = $case === 'exam' ? 'planned' : 'start_now';
        $GLOBALS['reviewScripts'] = '';
        if ($edit) $controller->review();
        $html = $edit ? $controller->update(301) : $controller->store();
        $doc = new DOMDocument();
        $doc->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR);
        $xpath = new DOMXPath($doc);
        $check = function ($query) use (&$xpath, &$case) {
            if (!$xpath->evaluate('boolean('.$query.')')) throw new Exception("$case failed $query");
        };
        $heading = lang($edit ? 'Treatment.edit_treatment' : 'Treatment.create_new_treatment');
        if ($xpath->evaluate('string(//h1)') !== $heading || ($locale === 'ar' && !preg_match('/\p{Arabic}/u', $heading))) {
            throw new Exception('Locale mismatch');
        }
        $check('//section[@role="alert"]//a[@href="#description" and text()="Check <description>"]');
        $check('//textarea[@name="description" and text()="'.$short.'"]');
        $check($edit ? 'not(//*[@name="procedure_intent"])'
            : '//input[@name="procedure_intent" and @checked and @value="'.$controller->post['procedure_intent'].'"]');
        $check('//input[@name="estimated_duration" and @value=""]');
        $check('//input[@name="tooth_number" and @value="16"]');
        $check('//input[@name="start_date" and @value="2026-12-18"]');
        $check('//input[@name="return_to" and @value="'.$controller->post['return_to'].'"]');
        $check('not(//option[@value="999"])');
        if (in_array($case, ['changed','examMismatch'], true)) {
            $check('//select[@name="patient_id" and @required and not(option[@selected])]');
            $check('//section[@role="alert"]//a[@href="#treatment-patient" and text()="'.lang('Treatment.reselect_patient').'"]');
        }
        if ($case === 'create' || $case === 'exam') {
            $check('not(//select[@name="patient_id"]) and //input[@type="hidden" and @name="patient_id" and @value="101"] and //strong[contains(.,"Demo One")]');
        } else {
            $check(in_array($case, ['unavailable','changed','examMismatch'], true) ? 'not(//select[@name="patient_id"]/option[@selected])'
                : '//select[@name="patient_id"]/option[@selected and @value="101" and contains(.,"Demo One")]');
        }
        $check('//select[@name="treatment_type"]/option[@selected and @value="'.$controller->post['treatment_type'].'"]');
        $check('//textarea[@name="usage_notes" and text()="<draft>"]');
        $check('//select[@class="item-select"]/option[@selected and @value="4"]');
        $check('//input[@class="quantity-input" and @value="2"]');
        $check('//input[@class="quantity-input" and @value="7"]');
        $check('count(//select[@class="item-select"]/option[@value!=""]) = 1');
        $check('count(//*[@data-stock-unavailable]) = 1');
        $check('//*[@id="usage-unavailable-1" and normalize-space(.)!=""]');
        $check('//input[@name="usage_enabled" and '.($case === 'edit' ? 'not(@checked)' : '@checked').']');
        if ($locked) {
            $check('not(//*[@name="treating_user_id" or @name="charge_notes"])');
        } else {
            $check('//select[@name="treating_user_id"]/option[@selected and @value="8"]');
            $check('//input[@data-charge-toggle and '.($case === 'edit' ? 'not(@checked)' : '@checked').']');
            $check('//textarea[@name="charge_notes" and text()="A & B"]');
            $check('//input[@name="charge_unit_price" and @value="1.20"]');
        }
        if ($edit) $check('//textarea[@name="treatment_notes" and not(text())]');
        if (in_array($case, ['exam','examMismatch'], true)) {
            $check('//input[@name="examination_id" and @value="17"]');
            $check('//input[@name="appointment_id" and @value="23"]');
            $check('//input[@name="source_schedule_revision" and @value="3"]');
        }
        if ($case === 'edit') {
            $redirectDraft = $controller->post;
            $redirectDraft['patient_id'] = '999';
            unset($redirectDraft['usage_enabled']);
            $restored = view('treatment/edit', [
                'treatment'=>$controller->find(301),
                'inventory_items'=>[],
                'patients'=>[(new App\Models\PatientModel())->find(101)],
                'charge_line'=>['status'=>'planned','currency'=>'ILS','finance_id'=>null],
                'treatment_types'=>[], 'clinic_providers'=>[], 'treatingDoctors'=>[],
            ]);
            unset($redirectDraft);
            $doc->loadHTML('<meta charset="utf-8">'.$restored, LIBXML_NOERROR);
            $xpath = new DOMXPath($doc);
            $check('//input[@id="usageEnabled" and not(@checked)]');
            $check('//input[@data-charge-toggle and not(@checked)]');
            $check('//select[@name="patient_id" and not(option[@selected])]');
            $check('//a[@href="#treatment-patient"]');
        }
        if (($argv[3] ?? '') === 'render') {
            if ($case === 'changed') echo $html . $GLOBALS['reviewScripts'];
            continue;
        }
        echo "$locale $case passed\n";
    }

    $case = 'attribution';
    $linked = [
        'patient_id'=>'101', 'examination_id'=>'17', 'appointment_id'=>'23', 'return_to'=>'appointment/23',
        'source_provider_user_id'=>'7', 'source_schedule_revision'=>'3', 'treating_user_id'=>'99',
        'treatment_type'=>'adult_prophylaxis', 'description'=>'Draft for visit 23', 'tooth_number'=>'16', 'procedure_intent'=>'start_now',
        'start_date'=>'2026-12-18', 'estimated_duration'=>'2',
    ];
    $retry = static function (array $post): array {
        $response = (new RecoveryController($post, true))->store();
        if (!is_object($response) || parse_url($response->url, PHP_URL_PATH) !== '/treatment/create') {
            throw new Exception('Expected the treatment create redirect');
        }
        parse_str((string) parse_url($response->url, PHP_URL_QUERY), $query);
        return $query;
    };
    $readForm = static function ($html) use (&$xpath) {
        if (!is_string($html)) throw new Exception('Expected the create page');
        $doc = new DOMDocument();
        $doc->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR | LIBXML_NONET);
        $xpath = new DOMXPath($doc);
    };
    $render = static fn(array $query) => $readForm((new RecoveryController([], false, $query))->create());
    $case = 'optional inventory';
    foreach (['inventory_usage', 'inventory_stock_movements', 'inventory', 'inventory_batches'] as $table) {
        $controller = new RecoveryController([], false, []);
        $controller->missing = [$table];
        $readForm($controller->create());
        $check('not(//*[@name="usage_enabled" or @data-treatment-stock])');
        $check('//*[@data-charge-toggle]');
    }
    $noHistory = new class extends CodeIgniter\Database\BaseConnection {
        public function tableExists($table) { return $table !== 'inventory_usage'; }
    };
    try {
        (new App\Services\ClinicalAppointmentContextService($noHistory))->assertTreatmentPatientChange(1, 301);
        throw new Exception('Reassignment allowed without usage history');
    } catch (DomainException $e) {
        if ($e->getMessage() !== lang('Treatment.historyUnknown') || $e->getMessage() === 'Treatment.historyUnknown') throw $e;
    }
    $unknown = App\Services\ClinicalActionRevision::forRecord('treatment', ['id'=>301], null, null);
    try {
        App\Services\ClinicalActionRevision::check($unknown, 'treatment', ['id'=>301], null, []);
        throw new Exception('Unknown usage accepted as empty');
    } catch (App\Services\ClinicalRecordChanged) {}
    $permissionMode = 'clinical';
    $readForm(view('treatment/edit', [
        'treatment'=>$controller->find(301), 'patients'=>[$patients[101]],
        'inventory_items'=>[4=>['id'=>4,'item_name'=>'Demo','quantity'=>9,'unit'=>'box','unit_price'=>'3.50']],
        'treatmentDraft'=>['usage_enabled'=>'1','usage_items'=>[['item_id'=>4,'quantity'=>2]]],
        'treatment_types'=>[], 'clinic_providers'=>[], 'treatingDoctors'=>[],
    ]));
    $check('//select[@data-treatment-stock]/option[@selected and @value="4" and text()="Demo · box" and not(@data-price or @data-quantity)]');
    $check('//input[@class="quantity-input" and @value="2"]');
    $check('not(//*[@id="usageGrandTotal" or @class="unit-cost" or @class="total-cost"])');
    $permissionMode = 'all';
    echo "$locale optional inventory and clinical disclosure passed\n";
    $case = 'stale doctor on a failed edit';
    $edit = ['patient_id'=>'101', 'description'=>$short, 'treatment_type'=>'adult_prophylaxis'];
    $expectDoctor = static function (string $current, string $selected, bool $changed) use ($check, $short) {
        $check('//textarea[@name="description" and text()="'.$short.'"]');
        $check('//a[@href="#description" and text()="Check <description>"]');
        $check('//input[@name="original_treating_user_id" and @value="'.$current.'"]');
        $check('string(//select[@name="treating_user_id"]/option[@selected]/@value) = "'.$selected.'"');
        $warning = '//section[@role="alert" and contains(.,"'.lang('DoctorScheduleSettings.changedDoctor').'")]';
        $check($changed ? $warning : 'not('.$warning.')');
    };
    $locked = false;
    foreach ([
        ['original_treating_user_id'=>'7', 'treating_user_id'=>'7'],
        ['original_treating_user_id'=>['8'], 'treating_user_id'=>'7'],
        ['treating_user_id'=>'7'],
    ] as $stale) {
        $controller = new RecoveryController($stale + $edit);
        $controller->doctor = 8;
        $controller->review();
        $readForm($controller->update(301));
        $expectDoctor('8', '8', true);
        $draft = App\Libraries\ClinicalFormRetry::take($session, 'treatment/301/edit', $controller->languageRetry, false);
        $submitted = $stale['original_treating_user_id'] ?? null;
        if (!$draft || isset($draft['draft']['treating_user_id'])
            || ($draft['original_treating_user_id'] ?? null) !== (is_string($submitted) ? $submitted : null)) {
            throw new Exception('Stale doctor was rebound before issuing the retry');
        }
    }
    $case = 'changed after validation, before language switch';
    $controller = new RecoveryController(['treating_user_id'=>'7', 'original_treating_user_id'=>'7'] + $edit);
    $controller->review();
    $readForm($controller->update(301));
    $expectDoctor('7', '7', false);
    if (!$controller->languageRetry) throw new Exception('Missing edit retry');
    $switch = new RecoveryController([], false, ['retry'=>$controller->languageRetry]);
    $switch->doctor = 8;
    $readForm($switch->edit(301));
    $check('//section[@role="alert" and @autofocus and @tabindex="-1" and contains(.,"'.lang('Studio.recordNeedsReview').'")]');
    $check('//textarea[@name="description" and text()="Saved"]');
    $check('//select[@name="treating_user_id"]/option[@selected and @value="8"]');
    $check('not(//a[@href="#description"])');

    $case = 'unchanged legacy or unassigned doctor';
    $context = new App\Services\RecoveryContext();
    foreach ([7, 12, null] as $current) {
        $controller = new RecoveryController(['treating_user_id'=>(string)$current] + $edit);
        $controller->doctor = $current;
        $controller->review();
        $readForm($controller->update(301));
        $expectDoctor((string)(int)$current, (string)$current, false);
        foreach ([$edit, $controller->post, ['original_treating_user_id'=>(string)(int)$current] + $controller->post] as $input) {
            if ($context->correction(1, 'treatment', 301, $controller->find(301), $input) !== []) {
                throw new Exception('Unchanged historical attribution was rewritten');
            }
        }
    }
    // A newer correction can also land between the initial read and the writer lock.
    $current = $switch->find(301);
    $locked = true;
    foreach ([
        ['original_treating_user_id'=>'7', 'treating_user_id'=>'7'],
        ['original_treating_user_id'=>'7', 'treating_user_id'=>'8'],
        ['original_treating_user_id'=>'7'],
        ['original_treating_user_id'=>['8'], 'treating_user_id'=>'7'],
        ['treating_user_id'=>'7'],
        ['original_treating_user_id'=>'8', 'treating_user_id'=>'7'],
    ] as $input) {
        try {
            $context->correction(1, 'treatment', 301, $current, $input + $edit);
            throw new Exception('Stale or billed correction accepted');
        } catch (DomainException $e) {
            $expected = ($input['original_treating_user_id'] ?? null) === '8' ? 'billedDoctor' : 'changedDoctor';
            if ($e->getMessage() !== lang("DoctorScheduleSettings.$expected")) throw $e;
        }
    }
    $locked = false;
    if (($argv[3] ?? '') !== 'render') echo "$locale treatment edit doctor recovery and lock passed\n";
    $case = 'stale treatment before the first write';
    $line = ['id'=>8, 'status'=>'planned', 'currency'=>'ILS', 'unit_price'=>'10.00', 'finance_id'=>null];
    $controller = new RecoveryController(['charge_enabled'=>'0'] + $edit);
    $controller->review();
    $controller->update(301);
    $controller->query = ['retry'=>$controller->languageRetry];
    $controller->charge = $line;
    $readForm($controller->edit(301));
    $check('//section[@role="alert" and @autofocus and contains(.,"'.lang('Studio.recordNeedsReview').'")]');
    $check('//input[@data-charge-toggle and @checked]');
    $check('//textarea[@name="description" and text()="Saved"]');
    $corrections = 0;
    foreach ([
        'missing'=>[],
        'same-second notes'=>['row'=>['treatment_notes'=>'Another edit']],
        'later charge'=>['charge_line'=>$line],
        'changed price'=>['charge_line'=>['unit_price'=>'12.00'] + $line],
        'invoice history'=>['charge_protected'=>true],
        'procedure'=>['procedure'=>['id'=>6,'status'=>'scheduled']],
        'usage'=>['usage'=>[['id'=>7,'quantity'=>2]]],
    ] as $reason=>$changes) {
        $controller = new RecoveryController(['description'=>'New treatment details', 'charge_enabled'=>'0'] + $edit, true);
        if ($reason === 'changed price') $controller->charge = $line;
        if ($reason !== 'missing') $controller->review();
        $controller->changes = $changes;
        if ($controller->update(301) !== 'treatment/301/edit' || $corrections !== 0) throw new Exception("Accepted stale $reason");
    }
    $controller->changes = [];
    $controller->update(301);
    if ($corrections !== 1) throw new Exception('Fresh review did not reach the writer');
    unset($corrections);
    $locks = [];
    if (($argv[3] ?? '') !== 'render') echo "$locale stale treatment before the first write passed\n";
    $case = 'attribution';
    $denied = static function (callable $request) {
        $before = count($GLOBALS['locks']);
        try {
            $response = $request();
            if (!is_object($response) || parse_url($response->url, PHP_URL_PATH) !== '/treatment') {
                throw new Exception("Unverified or expired context reached a form");
            }
        } catch (CodeIgniter\Exceptions\PageNotFoundException $e) {
            // A GET with a foreign or no longer resolvable context is concealed.
        }
        if (isset($GLOBALS['redirectDraft']) || count($GLOBALS['locks']) !== $before) throw new Exception('Invalid context used');
        unset($GLOBALS['syntheticSession']);
    };
    $query = $retry($linked);
    if ($locks !== [[1, 101, 17]] || $attributions !== 1 || $inserts !== 0) throw new Exception('Attribution path not reached');
    $render($query);
    $check('//input[@name="appointment_id" and @value="23"]');
    $check('//input[@name="examination_id" and @value="17"]');
    $check('//input[@name="return_to" and @value="appointment/23"]');
    $check('not(//select[@name="patient_id"]) and //input[@type="hidden" and @name="patient_id" and @value="101"] and //strong[contains(.,"Demo One")]');
    $check('//textarea[@name="description" and text()="Draft for visit 23"]');
    $check('//input[@name="procedure_intent" and @value="start_now" and @checked]');
    $check('//section[@role="alert" and contains(.,"'.lang('DoctorScheduleSettings.invalidDoctor').'")]');
    $check('not(//select[@name="treating_user_id"]/option[@selected])');
    if (array_keys($query) !== ['retry'] || isset($redirectDraft)) throw new Exception('Draft must remain private to the retry');
    $denied(fn() => (new RecoveryController([], false, $query))->create());

    $case = 'concurrent drafts';
    $first = $retry($linked);
    $second = $retry(['description'=>'Second draft', 'return_to'=>'examination/17'] + $linked);
    $third = $retry(['patient_id'=>'102', 'examination_id'=>'18', 'appointment_id'=>'24', 'return_to'=>'patient/102?tab=treatments&history_ref='.str_repeat('d', 32),
        'description'=>'Other patient draft', 'source_provider_user_id'=>'8', 'source_schedule_revision'=>'0'] + $linked);
    $original = $session;
    $session = new RecoverySession();
    $denied(fn() => (new RecoveryController([], false, $first))->create());
    $session = $original;
    foreach (['active_clinic_id'=>2, 'user_id'=>6] as $key=>$value) {
        $previous = $session->data[$key];
        $session->data[$key] = $value;
        $denied(fn() => (new RecoveryController([], false, $first))->create());
        $session->data[$key] = $previous;
    }
    $redirectDraft = ['patient_id'=>'102', 'description'=>'Unrelated flash', 'treating_user_id'=>'8',
        'source_provider_user_id'=>'8', 'source_schedule_revision'=>'0'];
    $render(['examination_id'=>'17', 'tooth_number'=>'16', 'return_to'=>'appointment/23']);
    $check('//input[@name="appointment_id" and @value="23"]');
    $check('//input[@name="return_to" and @value="appointment/23"]');
    $check('not(//select[@name="patient_id"]) and //input[@type="hidden" and @name="patient_id" and @value="101"]');
    $check('//textarea[@name="description" and not(text())]');
    $check('//select[@name="treating_user_id"]/option[@selected and @value="7"]');
    $render($third);
    $check('not(//select[@name="patient_id"]) and //input[@type="hidden" and @name="patient_id" and @value="102"]');
    $check('//input[@name="appointment_id" and @value="24"]');
    $check('//input[@name="examination_id" and @value="18"]');
    $check('//input[@name="return_to" and @value="patient/102?tab=treatments&history_ref='.str_repeat('d', 32).'"]');
    $check('//textarea[@name="description" and text()="Other patient draft"]');
    $render($second);
    $check('//textarea[@name="description" and text()="Second draft"]');
    $check('//input[@name="return_to" and @value="examination/17"]');
    $render($first + ['patient_id'=>'102', 'examination_id'=>'18', 'appointment_id'=>'24', 'return_to'=>'patient/102']);
    $check('not(//select[@name="patient_id"]) and //input[@type="hidden" and @name="patient_id" and @value="101"]');
    $check('//input[@name="appointment_id" and @value="23"]');
    $check('//input[@name="examination_id" and @value="17"]');
    $check('//input[@name="return_to" and @value="appointment/23"]');
    $check('//textarea[@name="description" and text()="Draft for visit 23"]');
    if ($redirectDraft['description'] !== 'Unrelated flash') throw new Exception('Unrelated data overwritten');
    unset($redirectDraft);

    $case = 'current visit';
    $stale = ['source_schedule_revision'=>'2', 'treating_user_id'=>'8'] + $linked;
    $before = $inserts;
    $expired = $retry($stale);
    if ($inserts !== $before) throw new Exception('Stale submission reached insert');
    foreach (['validation', 'attribution'] as $path) {
        if ($path === 'validation') $readForm((new RecoveryController($stale))->store());
        else $render($expired);
        $check('//section[@role="alert" and contains(.,"'.lang('DoctorScheduleSettings.changedVisit').'")]');
        $check('//input[@name="appointment_id" and @value="23"]');
        $check('//input[@name="source_schedule_revision" and @value="3"]');
        $check('//input[@name="source_provider_user_id" and @value="7"]');
        $check('//select[@name="treating_user_id"]/option[@selected and @value="7"]');
    }
    $changed = $retry($linked);
    $visits[23]['provider_user_id'] = 8;
    $visits[23]['schedule_revision'] = 4;
    $render($changed);
    $check('//input[@name="source_schedule_revision" and @value="4"]');
    $check('//input[@name="source_provider_user_id" and @value="8"]');
    $check('//select[@name="treating_user_id"]/option[@selected and @value="8"]');
    $check('//section[@role="alert" and contains(.,"'.lang('DoctorScheduleSettings.changedVisit').'")]');
    $visits[23]['provider_user_id'] = 7;
    $visits[23]['schedule_revision'] = 3;

    $case = 'post-attribution rollback';
    $render($retry(['treating_user_id'=>'8', 'charge_enabled'=>'1', 'charge_notes'=>'Preserved charge',
        'usage_enabled'=>'1', 'usage_items'=>[['item_id'=>'4','quantity'=>'2'],['item_id'=>'9','quantity'=>'1']]] + $linked));
    if ($inserts !== $before + 1) throw new Exception('Synthetic insert failure was not reached');
    $check('//input[@name="appointment_id" and @value="23"]');
    $check('//input[@name="examination_id" and @value="17"]');
    $check('//select[@name="treating_user_id"]/option[@selected and @value="8"]');
    $check('//textarea[@name="charge_notes" and text()="Preserved charge"]');
    $check('//select[@class="item-select"]/option[@selected and @value="4"]');
    $check('//*[@data-stock-unavailable]');

    $case = 'rejected material usage';
    foreach (['clinical', 'finance-view', 'all'] as $permissionMode) {
        foreach (['usagePriceInvalid', 'usageCostLimit', 'usageQuantityHint', 'private'] as $key) {
            $usageFailure = $key === 'private' ? 'PRIVATE query details' : lang("Inventory.$key");
            $expected = $key === 'private' || ($permissionMode === 'clinical' && $key !== 'usageQuantityHint')
                ? lang('Treatment.checkMaterials') : $usageFailure;
            $query = $retry(['treating_user_id'=>'8', 'usage_enabled'=>'1', 'usage_date'=>'2026-12-18',
                'usage_items'=>[['item_id'=>'4','quantity'=>'2']]] + $linked);
            $draft = App\Libraries\ClinicalFormRetry::take($session, 'treatment/create', $query['retry']);
            if (lang($draft['errorKey'] ?? '') !== $expected) throw new Exception("Unexpected retry disclosure for $permissionMode and $key");

            $supplement = new RecoveryController(['record_patient_id'=>'101', 'patient_id'=>'101', 'supplement_only'=>'1',
                'usage_enabled'=>'1', 'usage_date'=>'2026-12-18', 'usage_items'=>[['item_id'=>'4','quantity'=>'2']]], true);
            $supplement->status = 'completed';
            $supplement->review();
            $response = $supplement->update(301);
            parse_str(parse_url($response->url, PHP_URL_QUERY), $query);
            $draft = App\Libraries\ClinicalFormRetry::take($session, 'treatment/301/edit', $query['retry']);
            if (lang($draft['errorKey'] ?? '') !== $expected) throw new Exception("Unexpected edit disclosure for $permissionMode and $key");
        }
    }
    $materials = ['usage_enabled'=>'1', 'usage_date'=>'2026-12-18',
        'usage_items'=>[['item_id'=>'4','quantity'=>'2'], ['item_id'=>'9','quantity'=>'1']]];
    $originalLocale = $locale;
    $otherLocale = $locale === 'en' ? 'ar' : 'en';
    foreach (['create', 'quick', 'edit'] as $route) {
        $permissionMode = 'all';
        $usageFailure = lang('Inventory.usageCostLimit');
        $post = $materials + ['treating_user_id'=>'8'] + $linked;
        if ($route === 'quick') {
            unset($post['examination_id'], $post['appointment_id'], $post['source_provider_user_id'], $post['source_schedule_revision']);
            $post['source_modal'] = 'treatment_quick_create';
            $post['return_to'] = 'treatments';
        }
        if ($route === 'edit') {
            $writer = new RecoveryController($materials + ['patient_id'=>'101','record_patient_id'=>'101','supplement_only'=>'1'], true);
            $writer->status = 'completed';
            $writer->review();
            $response = $writer->update(301);
        } else {
            $response = (new RecoveryController($post, true))->store();
        }
        parse_str(parse_url($response->url, PHP_URL_QUERY), $query);
        $restricted = [];
        foreach ([['all', $otherLocale], ['clinical', $originalLocale]] as [$permissionMode, $locale]) {
            foreach (['Inventory', 'Treatment'] as $group) {
                $translations[$group] = require APPPATH."Language/$locale/$group.php";
            }
            $reader = new RecoveryController([], false, $query);
            $reader->status = 'completed';
            $html = match ($route) {
                'quick' => $reader->index(),
                'edit' => $reader->edit(301),
                default => $reader->create(),
            };
            $restricted[$locale] = lang('Inventory.usageCostLimit');
            $expected = $permissionMode === 'all' ? $restricted[$locale] : lang('Treatment.checkMaterials');
            if ($permissionMode === 'clinical') {
                foreach ($restricted as $language => $warning) {
                    if (str_contains($html, $warning)) {
                        throw new Exception("Restricted $language guidance survived revocation on $route in $locale");
                    }
                }
            }
            if (!str_contains($html, $expected)) {
                throw new Exception("Wrong material guidance on $route for $permissionMode");
            }
            $query = ['retry'=>$reader->languageRetry];
        }
    }
    // A still-live token from the previous version may carry only translated text.
    $legacy = App\Libraries\ClinicalFormRetry::issue($session, 'treatments', [
        'patient'=>101, 'draft'=>['source_modal'=>'treatment_quick_create'], 'error'=>lang('Inventory.usagePriceInvalid'),
    ]);
    if ((new RecoveryController([], false, ['retry'=>$legacy]))->index() !== lang('Treatment.checkMaterials')) {
        throw new Exception('Stale cost guidance survived permission loss');
    }
    echo "$locale material retry permissions and language rotation passed\n";
    $permissionMode = 'all';
    unset($usageFailure);

    $case = 'roster';
    $roster = $doctors;
    foreach ([[], null] as $doctors) {
        $render($retry($linked));
        $check('not(//form[contains(@action,"treatment/store")])');
        $check('//fieldset[@disabled]//textarea[@name="description" and text()="Draft for visit 23"]');
        $check('//input[@name="appointment_id" and @value="23"]');
        $check('//input[@name="examination_id" and @value="17"]');
        if ($doctors === null) $check('not(//a[contains(@href,"users/create")])');
    }
    $doctors = $roster;

    $case = 'unverified context';
    $visits[25] = ['id'=>25] + $visits[23];
    foreach ([
        ['examination_id'=>'999'], ['examination_id'=>'17e0'], ['appointment_id'=>'999'], ['patient_id'=>'102'],
        ['appointment_id'=>'25'], ['appointment_id'=>'24'], ['appointment_id'=>''], ['appointment_id'=>'', 'examination_id'=>''],
    ] as $bad) {
        $denied(fn() => (new RecoveryController($bad + $linked, true))->store());
    }
    $denied(fn() => (new RecoveryController(['patient_id'=>'999','examination_id'=>''] + $linked))->store());
    $denied(fn() => (new RecoveryController([], false, ['patient_id'=>'102','examination_id'=>'17']))->create());
    $denied(fn() => (new RecoveryController([], false, ['appointment_id'=>'25','examination_id'=>'17']))->create());
    foreach ([['patient_id',102], ['appointment_id',25], ['appointment_id',null]] as [$field, $changedId]) {
        $query = $retry($linked);
        $previous = $exams[17][$field];
        $exams[17][$field] = $changedId;
        $denied(fn() => (new RecoveryController([], false, $query))->create());
        $exams[17][$field] = $previous;
    }
    $query = $retry($linked);
    $originalVisit = $visits[23];
    unset($visits[23]);
    $denied(fn() => (new RecoveryController([], false, $query))->create());
    $visits[23] = $originalVisit;
    foreach (['patient/102', 'examination/18', 'appointment/25', 'https://example.invalid', ['patient/101']] as $badReturn) {
        $render($retry(['return_to'=>$badReturn] + $linked));
        $check('not(//input[@name="return_to"])');
    }
    $permissionMode = 'treatment-only';
    $render($retry($linked));
    $check('not(//input[@name="return_to"])');
    $permissionMode = 'all';

    $case = 'appointment only';
    $response = (new RecoveryController(['examination_id'=>''] + $linked, true))->store();
    if ($response->url !== '/appointment/23') throw new Exception('Missing visit examination was accepted');
    unset($GLOBALS['syntheticSession']);
    $case = 'standalone';
    $unlinked = ['appointment_id'=>'', 'examination_id'=>'', 'return_to'=>'treatments'] + $linked;
    unset($unlinked['source_provider_user_id'], $unlinked['source_schedule_revision']);
    $render($retry($unlinked));
    $check('//input[@name="appointment_id" and @value=""]');
    $check('not(//input[@name="source_schedule_revision"])');
    $check('//input[@name="return_to" and @value="treatments"]');
    $examOnly = ['examination_id'=>'19', 'return_to'=>'examination/19'] + $unlinked;
    $render($retry($examOnly));
    $check('//input[@name="appointment_id" and @value=""]');
    $check('//input[@name="examination_id" and @value="19"]');
    $query = $retry($examOnly);
    $exams[19]['appointment_id'] = 23;
    $denied(fn() => (new RecoveryController([], false, $query))->create());
    foreach ([true, false] as $valid) {
        $registry = $valid ? 'treatments' : 'treatment?status=active';
        $response = (new RecoveryController(['source_modal'=>'treatment_quick_create','return_to'=>$registry] + $unlinked, $valid))->store();
        $query = parse_url($response->url, PHP_URL_QUERY);
        parse_str($query, $parameters);
        $token = $parameters['retry'] ?? '';
        $retry = App\Libraries\ClinicalFormRetry::take($session, 'treatments', $token);
        $prefix = base_url($registry) . (str_contains($registry, '?') ? '&' : '?');
        if ($response->url !== $prefix.'retry='.$token || isset($redirectDraft)
            || $retry['draft']['source_modal'] !== 'treatment_quick_create'
            || $retry['patient'] !== (int)$unlinked['patient_id']
            || $retry['draft']['description'] !== $unlinked['description'] || empty($retry['errorKey'])) {
            throw new Exception('Unlinked registry modal recovery');
        }
        unset($redirectDraft, $syntheticSession);
    }
    $permissionMode = 'history-view';
    $controller = new RecoveryController([]);
    $controller->status = 'cancelled';
    $compare = static function ($patient) use ($controller, $session) {
        $controller->query = ['retry'=>App\Libraries\ClinicalFormRetry::issue($session, 'treatment/301/edit', [
            'record_patient_id'=>101, 'patient_id'=>$patient, 'return_to'=>null,
            'draft'=>['description'=>'Unsaved <draft>', 'treatment_notes'=>'My note', 'tooth_number'=>'16',
                'charge_notes'=>'Private charge', 'treating_user_id'=>'999', 'usage_notes'=>'Private stock'],
        ])];
        return $controller->edit(301)->url;
    };
    if ($compare(102) !== base_url('treatment/301')) throw new Exception('Foreign draft transferred');
    $permissionMode = 'none';
    if ($compare(101) !== base_url('dashboard')) throw new Exception('Comparison without permission');
    $permissionMode = 'history-view';
    parse_str(parse_url($compare(101), PHP_URL_QUERY), $controller->query);
    $html = $controller->show(301);
    foreach (['Unsaved &lt;draft&gt;', 'My note', 'PAT101', 'Saved notes'] as $expected) {
        if (!str_contains($html, $expected)) throw new Exception("Missing comparison $expected");
    }
    if (preg_match('/Private charge|Private stock|name="description"|<draft>/', $html)) throw new Exception('Replayed draft');
    $denied(fn() => $controller->show(301));
    $controller->query = ['retry'=>$controller->languageRetry];
    $controller->owner = 102;
    $denied(fn() => $controller->show(301));
    if (($argv[3] ?? '') !== 'render') echo "$locale linked treatment recovery passed\n";
}
