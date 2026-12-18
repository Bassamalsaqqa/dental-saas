<?php
// Offline controller-to-HTML proof. Force validation failure before any writer can run.
namespace CodeIgniter\Validation {
    class Validation {
        public function getErrors() { return ['description' => 'Check <description>']; }
        public function hasError($field) { return $field === 'description'; }
    }
}
namespace App\Services {
    class ProviderDirectoryService {
        public function listForClinic($id) { return [['user_id'=>7,'name'=>'Doctor A'],['user_id'=>8,'name'=>'Doctor B']]; }
    }
    class ClinicalAppointmentContextService {
        public function billed(...$args) { return $GLOBALS['locked']; }
    }
}
namespace App\Models {
    class ClinicalChargeLineModel {
        public static function isOpen($line) { return $line['status'] === 'planned'; }
    }
    class ClinicUserModel {
        public function getActiveUserDirectoryByClinic($id) { return []; }
    }
    class ExaminationModel {
        public function where($key, $id) {
            if ($key !== 'clinic_id' || $id !== 1) throw new \Exception('Clinic scope');
            return $this;
        }
        public function find($id) { return ['patient_id'=>101]; }
    }
    class PatientModel extends ExaminationModel {
        public function find($id) {
            return (int)$id === 101 ? ['id'=>101,'first_name'=>'Demo','last_name'=>'One','phone'=>'000','patient_id'=>'PAT101'] : null;
        }
    }
}
namespace App\Controllers {
    trait ClinicalPrint {}
    class BaseController {
        protected $request, $validator;
        protected function validate($rules) {
            $this->validator = new \CodeIgniter\Validation\Validation();
            return false;
        }
        protected function sanitizeInternalReturnTo($value, $allowed) { return $value === 'patient/101' ? $value : null; }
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
    require APPPATH.'Services/ClinicalChargeLineService.php';
    require APPPATH.'Services/ClinicSchedulingSettings.php';
    require APPPATH.'Services/DoctorWorkspace.php';
    require APPPATH.'Services/TreatmentStock.php';
    require APPPATH.'Controllers/Treatment.php';

    class RecoveryController extends App\Controllers\Treatment {
        public function __construct(public array $post) {
            $this->request = $this;
            $this->appointmentContextService = new App\Services\ClinicalAppointmentContextService();
            $this->patientModel = new App\Models\PatientModel();
            $this->chargeLineService = $this->inventoryModel = $this->treatmentModel = $this;
        }
        public function getPost($key = null) {
            if (is_array($key)) return array_intersect_key($this->post, array_flip($key));
            return $key === null ? $this->post : ($this->post[$key] ?? null);
        }
        private array $filters = [];
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public function select($fields) {
            $this->filters = [];
            if ($fields !== 'id, item_name, quantity, unit, unit_price') throw new Error('Stock projection');
            return $this;
        }
        public function whereIn($key, $ids) {
            if ($this->filters !== ['clinic_id'=>1,'status'=>'active','quantity >'=>0]
                || $key !== 'id' || $ids !== [4, 9]) throw new Error('Selected items');
            return $this;
        }
        public function orderBy(...$args) { return $this; }
        public function find($id) {
            return ['id'=>301,'patient_id'=>101,'treating_user_id'=>7,'treating_name_snapshot'=>'Historical',
                'treatment_type'=>'','treatment_description'=>'Saved','treatment_notes'=>'Saved notes'];
        }
        public function findAll($limit) { if ($limit !== 2) throw new Error('Stock limit'); return [['id'=>4,'item_name'=>'Demo','quantity'=>9,'unit'=>'box','unit_price'=>'3.50']]; }
        public function treatmentChargeState(...$args) { return ['charge_protected'=>$GLOBALS['locked']]; }
    }

    $short = $locale === 'ar' ? 'حشو' : 'Fill';
    foreach (['create','unavailable','exam','examMismatch','edit','changed','locked'] as $case) {
        $locked = $case === 'locked';
        $edit = $locked || in_array($case, ['edit','changed'], true);
        $controller = new RecoveryController([
            'patient_id'=>in_array($case, ['create','exam','edit','locked'], true) ? '101' : '999', 'return_to'=>'patient/101',
            'appointment_id'=>'23','examination_id'=>in_array($case, ['exam','examMismatch'], true) ? '17' : '',
            'source_provider_user_id'=>'7','source_schedule_revision'=>'3','treating_user_id'=>'8',
            'treatment_type'=>$edit ? App\Libraries\TreatmentCatalog::KEEP_UNKNOWN : 'adult_prophylaxis',
            'tooth_number'=>'16','description'=>$short,'start_date'=>'2026-12-18','estimated_duration'=>'',
            'treatment_notes'=>'','charge_enabled'=>'1','charge_notes'=>'A & B','charge_unit_price'=>'1.20',
            'usage_date'=>'2026-12-17','usage_notes'=>'<draft>','usage_items'=>[3=>['item_id'=>'4','quantity'=>'2'], ['item_id'=>'9','quantity'=>'7']],
        ]);
        if ($case === 'edit') {
            $controller->post['return_to'] = 'users/7?tab=treatments&page=2';
            $controller->post['charge_enabled'] = '0';
        }
        if ($case !== 'edit') $controller->post['usage_enabled'] = '1';
        $GLOBALS['reviewScripts'] = '';
        $html = $edit ? $controller->update(301) : $controller->store();
        $doc = new DOMDocument();
        $doc->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NOERROR);
        $xpath = new DOMXPath($doc);
        $check = function ($query) use (&$xpath, $case) {
            if (!$xpath->evaluate('boolean('.$query.')')) throw new Exception("$case failed $query");
        };
        $heading = lang($edit ? 'Treatment.edit_treatment' : 'Treatment.create_new_treatment');
        if ($xpath->evaluate('string(//h1)') !== $heading || ($locale === 'ar' && !preg_match('/\p{Arabic}/u', $heading))) {
            throw new Exception('Locale mismatch');
        }
        $check('//section[@role="alert"]//a[@href="#description" and text()="Check <description>"]');
        $check('//textarea[@name="description" and text()="'.$short.'"]');
        $check('//input[@name="estimated_duration" and @value=""]');
        $check('//input[@name="tooth_number" and @value="16"]');
        $check('//input[@name="start_date" and @value="2026-12-18"]');
        $check('//input[@name="return_to" and @value="'.$controller->post['return_to'].'"]');
        $check('not(//option[@value="999"])');
        if (in_array($case, ['changed','examMismatch'], true)) {
            $check('//select[@name="patient_id" and @required and not(option[@selected])]');
            $check('//section[@role="alert"]//a[@href="#treatment-patient" and text()="'.lang('Treatment.reselect_patient').'"]');
        }
        $check(in_array($case, ['unavailable','changed','examMismatch'], true) ? 'not(//select[@name="patient_id"]/option[@selected])'
            : '//select[@name="patient_id"]/option[@selected and @value="101" and contains(.,"Demo One")]');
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
}
