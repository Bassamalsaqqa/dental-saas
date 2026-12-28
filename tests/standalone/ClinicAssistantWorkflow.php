<?php

declare(strict_types=1);

// Controller and session contract rehearsal only. No CI bootstrap, SQL, transport or file writes.
namespace App\Controllers {
    trait ClinicalPrint {}
    class BaseController {
        public $request, $response, $permissionService;
        public function initPermissionService() { $this->permissionService = new \App\Services\PermissionService(); }
        protected function strictDateOnly($value) { return $value === "2026-12-28" ? $value : null; }
    }
}
namespace App\Models {
    class PatientModel {
        public function lockLivePatient($clinic,$patient) {
            return ['status'=>'active'] + $this->searchPatientsByClinic($clinic,db_connect()->locale==='ar'?'نور':'noor',2)[1];
        }
        public function searchPatientsByClinic($clinic, $name, $limit) {
            if ($clinic !== 7 || !in_array($name,['نور','نور سالم','noor','noor salem'],true)) return [];
            $ar = str_starts_with($name,'نور');
            return array_map(fn($id)=>['id'=>$id,'first_name'=>$ar?'نور':'Noor','last_name'=>$ar?'سالم':'Salem','patient_id'=>'F-'.$id], [11,12]);
        }
    }
    class FinanceModel { public static function convertedAmount($amount,$rate) { return $amount*$rate; } }
    class FinancePaymentModel {
        public static function supportsExchangeFields($db) { return true; }
        public function insert($row) { db_connect()->payments[] = ['id'=>51]+$row; return true; }
        public function getInsertID() { return 51; }
    }
    class AppointmentModel {
        public function countScheduledFrom($clinic,$date,$time) {
            return match ([$clinic,$date,$time]) {
                [7,'2026-12-28','14:05:00']=>3, [7,'2026-12-29','16:00:00']=>2, default=>throw new \LogicException()
            };
        }
    }
}
namespace App\Services {
    class ClinicSchedulingSettings { public function timezone($clinic) { return new \DateTimeZone('Asia/Hebron'); } }
    class ClinicTemporalPolicyService { public static function now($tz) { return new \DateTimeImmutable('2026-12-28 14:05',$tz); } }
    class ClinicWorkflowFormatter {
        public static function forClinic($db,$id) { return new self(); }
        public function currentDate() { return '2026-12-28'; }
    }
    class ProviderDirectoryService {
        public function getBookingContext($clinic) {
            return ['providers'=>[['name'=>'Layla ليلى','user_id'=>91]],'rooms'=>[['name'=>'Room 2','id'=>2]]];
        }
    }
    class AppointmentSchedulingService {
        public function availableSlots($clinic,$date,$duration,$requireBookableResources,$intent,$partialAdvice) {
            if ([$clinic,$date,$duration,$requireBookableResources,$intent,$partialAdvice] !== [7,'2026-12-29',30,true,'upcoming',true]) throw new \LogicException();
            return [['value'=>db_connect()->slot,'available_provider_ids'=>[91],'available_room_ids'=>[2]]];
        }
    }
    class PermissionService {
        public function tenantGrants(...$args) { return db_connect()->grants; }
        public function permitsExpense(...$args) { return true; }
    }
    class ReportSnapshot { public static function read($db, $work) { return $work(); } }
    class PlanGuard { public function canAccessFinanceReports(...$args) { return db_connect()->entitled; } }
    class FinanceCashReadService {
        public function patientReceiptDays($clinic,$start,$end) { return [$start=>$this->patientReceiptsBetween($clinic,$start,$end)]; }
        public function patientReceiptsBetween($clinic,$date,$end) { return ['cash'=>$date==='2026-12-28'?100:50,'total'=>175.50,'currency'=>'ILS']; }
    }
    class FinanceBookedCurrency {
        public function reportingUnit($clinic) { return 'ILS'; }
        public function requireCompatible(...$args) { return 'ILS'; }
    }
    class ReceiptAllocation {
        public function creditOffer($clinic,$patient,$ids,$positions) { return ['available'=>'10.00','unit'=>'ILS']; }
    }
    class FinanceObligationReadService {
        public function patientSnapshot(...$args) { return ['summary'=>['balance_due_total'=>'120.00']]; }
        public function patientPositions($clinic,$patient) {
            return $clinic === 7 && $patient === 12 ? [27=>['invalid'=>0,'history_unknown'=>0,'currency'=>'ILS','remaining'=>'120.00']] : [];
        }
    }
    class FinanceSettlementRequestService {
        public function issue($clinic,$actor,$operation,$ids,$prior) {
            return ['request_key'=>$prior['request_key'] ?? 'unique','settlement_revision'=>'initial','currency'=>'ILS','facts'=>['due'=>'120.00']];
        }
        public function claim($clinic,$actor,$operation,$ids,$wire,$input) {
            if ([$clinic,$actor,$operation,$ids] !== [7,42,'payment',[27]] || $wire !== $input) throw new \LogicException();
            if (db_connect()->result) return ['replayed'=>true,'result'=>db_connect()->result];
            if ($wire['settlement_revision'] !== db_connect()->revision) throw new FinanceSettlementConflict('SETTLEMENT_STALE');
            return ['replayed'=>false];
        }
        public function complete($claim,$outcome) {
            return db_connect()->result = ['operation'=>'payment','targets'=>[27],'receipts'=>['finance'=>db_connect()->payments],'outcome'=>$outcome];
        }
    }
    class FinanceCreationGuard {
        public function lockParents($clinic,$patient) { if ($clinic!==7 || !in_array($patient,[null,12],true)) throw new \LogicException(); }
    }
    class FinanceMutationService {
        public function lockFinance($clinic,$id) { return ['clinic_id'=>7,'id'=>27,'patient_id'=>12,'transaction_type'=>'invoice','total_amount'=>120]; }
    }
    class FinanceSettlementService {
        public function getLockedSettlementState(...$args) { return ['remaining_base'=>120]; }
        public function lockSettlementPayments(...$args) { return db_connect()->payments; }
    }
    class InvoiceCorrectionService {
        public function supportsSchema() { return false; }
        public function hasEffects(...$args) { return false; }
    }
    class ProviderEarnings { public function refresh(...$args) { db_connect()->refreshes++; } }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    const ENVIRONMENT = 'testing';
    foreach (['Libraries/ProviderDisplayLabel','Libraries/ApiRuntimeContext','Libraries/StudioContext','Libraries/FormRetry','Libraries/SettlementReview',
        'Services/ClinicAssistantLanguage','Services/ClinicAssistantReads','Services/ClinicAssistantSession','Services/FinanceTreasuryService',
        'Services/FinanceWebMoney','Services/FinanceSettlementConflict','Controllers/ClinicAssistant','Controllers/Finance'] as $file) {
        require __DIR__."/../../app/$file.php";
    }
    function check($ok,$label) { if (!$ok) throw new RuntimeException($label); }
    function csrf_hash() { return 'csrf'; }
    function lang($key) { global $strings; return $strings[substr($key,10)] ?? $key; }
    function base_url($path) { return $path; }
    function db_connect() { global $fake; return $fake; }
    function settings() { return db_connect(); }
    function session($key=null) { return $key === null ? db_connect() : db_connect()->get($key); }
    function service($name) { return db_connect(); }
    function log_message(...$args) { throw debug_backtrace()[1]['args'][0]; }
    class Fixture {
        public $data = ['active_clinic_id'=>7,'user_id'=>42,'currency'=>'ILS'], $temp=[], $post=[], $result=null;
        public $payments=[], $audits=0, $refreshes=0, $transDepth=0, $updated=[], $revision='initial', $slot='16:30', $entitled=true;
        public $grants = ['appointments'=>['view'=>true,'create'=>true],'finance'=>['reports'=>true,'view'=>true,'edit'=>true],'patients'=>['view'=>true]];
        public function __construct(public string $locale) {}
        public function getLocale() { return $this->locale; }
        public function getPost($key=null) { return $key === null ? $this->post : ($this->post[$key] ?? null); }
        public function getHeaderLine($key) { return ''; }
        public function getFile($key) { return null; }
        public function set($key,$value) { $this->data[$key]=$value; }
        public function get($key=null,...$rest) { return $key===null ? $this : ($this->data[$key] ?? null); }
        public function getTempKeys() { return array_keys($this->temp); }
        public function getTempdata($key) { return $this->temp[$key] ?? null; }
        public function setTempdata($key,$value,$ttl) { $this->temp[$key]=$value; }
        public function removeTempdata($key) { unset($this->temp[$key]); }
        public function encrypt($text) { return $text; } // Storage double, no confidentiality claim.
        public function decrypt($text) { return $text; }
        public function setFlashdata(...$args) {}
        public function setHeader(...$args) { return $this; }
        public function setStatusCode($code) { return $this; }
        public function setJSON($result) { return $result; }
        public function transStatus() { return true; }
        public function transBegin() { $this->transDepth++; return true; }
        public function transRollback() { $this->transDepth--; return true; }
        public function transCommit() { $this->transDepth--; return true; }
        public function table($name) { return $this; }
        public function select($name) { return $this; }
        public function where(...$args) { return $this; }
        public function update($fields) { $this->updated=$fields; return true; }
        public function logFinanceActivity(...$args) { $this->audits++; return true; }
    }
    class PaymentController extends App\Controllers\Finance {
        public function __construct() {
            $this->db=$this->response=$this->request=$this->activityLogger=db_connect();
            $this->patientModel=new App\Models\PatientModel();
            $this->financeMutationService=new App\Services\FinanceMutationService();
            $this->financeSettlementService=new App\Services\FinanceSettlementService();
            $this->financePaymentModel=new App\Models\FinancePaymentModel();
            $this->financeTreasuryService=new App\Services\FinanceTreasuryService();
        }
    }
    foreach (['en','ar'] as $locale) {
        $strings = require __DIR__."/../../app/Language/$locale/Assistant.php";
        $ar = $locale === 'ar';
        $fake = new Fixture($locale);
        $controller = new App\Controllers\ClinicAssistant();
        $controller->request = $fake;
        $context = ['clinic'=>7,'actor'=>42,'marker'=>'visit','replay'=>'membership','grants'=>$fake->grants];
        $answer = new ReflectionMethod($controller,'answer');
        $turn = static function ($input) use ($answer,$controller,$fake,&$context) {
            static $token = '';
            $fake->post = ['token'=>$token] + (is_string($input) ? ['message'=>$input] : ['choice'=>(string)$input]);
            $out = $answer->invoke($controller,$context);
            $token = $out['token'] ?? '';
            return $out;
        };
        $unrelated = $ar ? 'مواعيد' : 'schedule';
        $ambiguous = $ar ? 'قبضت من نور مية و شيكل كاش' : 'Received from Noor 1,200 ILS cash';
        $hint = $ar ? 'مبلغ' : 'amount';
        check(!str_contains($turn($unrelated)['text'], $hint), 'unrelated clarification must omit payment help');
        $otherCorrection = $ar ? 'لا، كم قبضنا اليوم كاش' : 'No, print the appointment card';
        check($turn($otherCorrection) === ['text'=>$strings['clarify']], 'unrelated correction must omit payment help');
        foreach ([$ambiguous, $ar ? 'لا، مية و كاش' : 'No, 1,200 card'] as $message) {
            $reply = $turn($message);
            check($reply === ['text'=>$strings['clarifyPayment']] && str_contains($reply['text'], $hint), 'authorized payment help only');
        }
        foreach ([['finance','edit'], ['finance','view'], ['patients','view']] as [$area,$grant]) {
            unset($context['grants'][$area][$grant]);
            check($turn($otherCorrection) === ['text'=>$strings['clarify']], 'unrelated correction must not deny');
            check($turn($ambiguous) === ['text'=>$strings['denied']], 'payment clarification requires all payment grants');
            check($turn($unrelated) === ['text'=>$strings['clarify']], 'generic help remains available');
            $context['grants'] = $fake->grants;
        }
        check(!$fake->payments, 'clarification must not settle');
        $report = $ar ? 'قديش قبضنا من المرضى اليوم، وشو ضل إلنا عليهم؟' : 'Patient collections today and what is outstanding?';
        $fake->entitled=false;
        check($turn($report)['text'] === $strings['denied'],'denied report');
        $fake->entitled=true;
        check(str_contains($turn($report)['text'], '175.50 ILS'),'collections');
        $compare=$turn($ar ? 'بس الكاش، وقارنه بمبارح' : 'Just cash and compare to yesterday');
        check(str_contains($compare['text'],'50.00 ILS') && str_contains($compare['text'],'120.00 ILS'),'independent cutoff');
        check(!isset($compare['path']) && $compare['choices'] === [$strings['dailyDetail']], 'no broad report link');
        $breakdown = $turn(0);
        check(!str_contains($breakdown['text'], '175.50 ILS') && str_contains($breakdown['text'], '50.00 ILS'), 'cash breakdown');
        check(str_contains($turn($ar?'كم موعد ضايل اليوم؟':'How many visits are left today?')['text'],'· 3 ·'),'remaining');
        check(str_contains($turn($ar?'وبكرا بعد الأربعة؟':'Tomorrow after four')['text'],'· 2 ·'),'tomorrow');
        $book=$turn($ar?'احجز لنور سالم بكرا بعد العصر عند د. ليلى، نص ساعة.':'Book Noor Salem tomorrow afternoon with Dr. Layla, 30 minutes');
        check($book['text'] === $strings['startTime'] && empty($book['choices']), 'no assumed afternoon cutoff');
        check($turn('25:90')['text'] === $strings['startTime'], 'invalid time keeps patient and doctor');
        $book = $turn($ar ? '١٦:٣٠' : '16:30');
        check(count($book['choices'])===2,'same-name selection');
        check(str_contains($turn(1)['choices'][0],'16:30'),'doctor, room and time');
        $fake->slot='16:45';
        check(str_contains($turn(0)['choices'][0],'16:45'),'lost slot refresh');
        $review=$turn(0);
        parse_str(parse_url($review['path'], PHP_URL_QUERY),$query);
        $draft=App\Libraries\FormRetry::take($fake,'appointment/create',$query['retry'],false)['draft'];
        check($draft===['patient_id'=>12,'appointment_date'=>'2026-12-29','appointment_time'=>'16:45','duration'=>30,'provider_user_id'=>91,'room_id'=>2],'exact handoff');
        $turn($ar?'قبضت من نور مية و عشرين شيكل كاش عالفاتورة':'Received from Noor 120 ILS cash');
        check(str_contains($turn(1)['choices'][0],'120.00 ILS'),'invoice choice');
        $first=$turn(0);
        $edited=$turn($ar?'لا، خمسة و سبعين و نص بالبطاقة.':'No, 75.50 card');
        check($first['confirm'] && $edited['confirm'] && $first['token']!==$edited['token'] && str_contains($edited['text'],'44.50 ILS') && str_contains($edited['text'],'10.00 ILS') && !$fake->payments,'revision only');
        $state=App\Services\ClinicAssistantSession::read($context,'2026-12-28');
        $finance=new PaymentController();
        $settle=new ReflectionMethod(App\Controllers\Finance::class,'settleInvoicePayment');
        $fake->revision='changed';
        check($settle->invoke($finance,27,$state)['error']==='SETTLEMENT_STALE' && !$fake->payments,'reject stale');
        $fake->revision='initial';
        $fake->post=['amount'=>'9999','payment_method'=>'cash'];
        $result=$settle->invoke($finance,27,$state);
        $retry=$settle->invoke($finance,27,$state);
        check($result['success'] && $retry['request_replayed'] && $result['settlement_result']===$retry['settlement_result'],'receipt recovery');
        check(count($fake->payments)===1 && $fake->payments[0]['liquidity_account']==='bank'
            && $fake->updated['balance_due']===44.5 && $fake->audits===1 && $fake->refreshes===1,'one effect');
        check(!App\Services\ClinicAssistantSession::read(['marker'=>'switched']+$context,'2026-12-28'),'discard on switch');
        $expected=[$fake->payments,$fake->updated['balance_due'],$fake->audits,$fake->refreshes];
        $fake=new Fixture($locale);
        $fake->post=$state['wire'];
        $ordinary=(new PaymentController())->addInvoicePayment(27);
        check($ordinary['success'] && $expected===[$fake->payments,$fake->updated['balance_due'],$fake->audits,$fake->refreshes],'ordinary route equivalence');
        echo "$locale controller rehearsal passed (synthetic dependencies)\n";
    }
}
