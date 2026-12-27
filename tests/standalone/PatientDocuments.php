<?php
// Run Patient::show through the document reads with synthetic model and service doubles.
namespace Config {
    class Database { static function connect() { return null; } }
}
namespace App\Services {
    class PermissionService {
        function readPermissions($actor, $checks, bool $patientFinance = false) { return array_map(fn($check) => has_permission(...$check), $checks); }
    }
    class PatientWorkspaceHistoryService {
        const TYPES = ['examination','appointment','treatment','prescription','contract','imaging','finance','finance_payment','provider_payout','inventory_usage'];
        public static array $events = [], $calls = [];
        function keys($clinic, $patient, $limit, $before, $contracts, $attachments, $categories, $type) {
            if ($clinic !== 1 || $patient !== 101 || $limit !== 100) throw new \Error('History scope');
            self::$calls[] = [$type, $before];
            if ($before && array_keys($before) !== ['event_at','source_rank','source_order','id']) throw new \Error('Invalid cursor');
            $rows = [];
            foreach (self::$events as $event) {
                if ($type !== null && $type !== $event['event_type']) continue;
                if ($before && $event['event_at'] >= $before['event_at']) continue;
                $rows[] = $event;
            }
            return ['items'=>array_slice($rows, 0, $limit), 'next'=>count($rows) > $limit ? self::cursor($rows[$limit-1]) : null];
        }
        static function cursor($event) {
            return ['event_at'=>$event['event_at'],'source_rank'=>$event['source_rank'],'source_order'=>$event['source_order'],'id'=>$event['id']];
        }
        function workspaceRows($clinic, $patient, $pages) {
            $rows = [];
            foreach ($pages as $name => $page) {
                $rows[$name] = ['appointments'=>[], 'examinations'=>[], 'treatments'=>[]];
                foreach ($page['items'] as $key) {
                    if ($key['event_type'] === 'appointment') {
                        $rows[$name]['appointments'][] = ['id'=>$key['id'], 'appointment_date'=>substr($key['event_at'],0,10),
                            'appointment_time'=>'10:00', 'status'=>'completed', 'appointment_type'=>'consultation'];
                    }
                    if ($key['event_type'] === 'treatment') {
                        $rows[$name]['treatments'][] = ['id'=>$key['id'], 'start_date'=>substr($key['event_at'],0,10),
                            'status'=>'completed', 'treatment_type'=>'filling', 'treatment_name'=>'Filling'];
                    }
                    if ($key['event_type'] !== 'examination') continue;
                    $rows[$name]['examinations'][] = ['id'=>$key['id'], 'status'=>'completed',
                        'examination_date'=>substr($key['event_at'],0,10),
                        'chief_complaint'=>$key['id'] === 4 ? 'rare موعد' : 'routine'];
                }
            }
            return $rows;
        }
        function sameDay($clinic, $patient, $dates) {
            if ($clinic !== 1 || $patient !== 101 || count($dates) > 100) throw new \Error('Same-day scope');
            return array_fill_keys($dates, []);
        }
        function summary() { return []; }
    }
    class ClinicSchedulingSettings { static function validDate($date) { return (bool) strtotime($date); } function timezone() { return 'UTC'; } }
    class ClinicTemporalPolicyService { static function now() { return new \DateTimeImmutable('2026-12-18'); } }
    class MoneyTrailService { static function patientFinanceRows() { return []; } }
    class ChartEvidence { const COLORS = [], SHAPES = []; static function valid() { return true; } }
    class TreatmentStock { static function selected() { return []; } }
}
namespace CodeIgniter { class Controller {} }
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    $argv[2] = 'directory';
    ob_start();
    require __DIR__.'/../_support/fixtures/PatientWorkflowPresenter.php';
    ob_end_clean();
    require APPPATH.'Controllers/BaseController.php';
    require APPPATH.'Controllers/Patient.php';
    require_once APPPATH.'Libraries/RecordRevision.php';
    require_once APPPATH.'Libraries/PatientAttachmentReview.php';
    require APPPATH.'Libraries/PatientHistoryReturn.php';
    require APPPATH.'Libraries/DirectoryReturn.php';
    require APPPATH.'Services/DoctorWorkspace.php';
    require APPPATH.'Services/NavigationService.php';
    require_once APPPATH.'Libraries/AppointmentLabels.php';
    require APPPATH.'Services/PatientWorkspaceTimelinePresenter.php';
    require_once APPPATH.'Services/StandaloneReceiptProjection.php';
    require_once APPPATH.'Services/InvoiceCorrectionMoney.php';
    $translations['ReceiptLink'] = require APPPATH.'Language/'.$locale.'/ReceiptLink.php';
    require APPPATH.'Services/PrescriptionMedicines.php';
    require_once APPPATH.'Services/ContractPresentation.php';

    class DocumentRows {
        public array $reads = [];
        private array $filters = [];
        private ?array $fields = null;
        private bool $joined = false;
        private bool $ordered = false;
        function __construct(private array $rows) {}
        function where($key, $value) { return $this->whereIn($key, [$value]); }
        function whereIn($key, $values) {
            $this->filters[str_replace('file_attachments.', '', $key)] = $values;
            return $this;
        }
        function select($fields) {
            if (!str_contains($fields, '*')) $this->fields = explode(', ', str_replace('file_attachments.', '', $fields));
            return $this;
        }
        function join() { $this->joined = true; return $this; }
        function orderBy($field, $direction) {
            $this->ordered = in_array($field, ['created_at','file_attachments.created_at'], true) && $direction === 'DESC';
            return $this;
        }
        function patientHistory(int $clinic, int $patient): array {
            return $this->select('id, created_at, status, examination_id, currency, total_cost, notes, intact_draft')
                ->where('clinic_id', $clinic)->where('patient_id', $patient)->orderBy('created_at', 'DESC')->findAll();
        }
        function getTotalSizeByClinic() { return 0; }
        function first() { return $this->findAll(1)[0] ?? null; }
        function findAll($limit = null) {
            if (!$this->ordered) throw new Error('Missing chronology');
            if (isset($this->filters['category']) && ($this->filters['clinic_id'] ?? null) !== [1]) throw new Error('Imaging scope');
            $rows = $this->rows;
            foreach ($this->filters as $field=>$values) {
                $rows = array_filter($rows, fn($row)=>in_array($row[$field], $values, true));
            }
            usort($rows, fn($a,$b)=>strcmp($b['created_at'], $a['created_at']));
            $rows = array_slice($rows, 0, $limit);
            if ($this->fields) $rows = array_map(fn($row)=>array_intersect_key($row, array_flip($this->fields)), $rows);
            $this->reads[] = [count($rows), count($this->fields ?? []), $limit, $this->joined];
            $this->fields = null;
            $this->filters = [];
            $this->ordered = $this->joined = false;
            return $rows;
        }
    }
    class DocumentController extends App\Controllers\Patient {
        protected function getCurrentUser() { return (object)['id'=>1]; }
        private array $data;
        protected function view(string $name, array $data = [], array $options = []): string {
            $this->data = $data;
            return '';
        }
        public function read(int $id): array {
            $this->show($id);
            return $this->data;
        }
        function __construct(public DocumentRows $files, public DocumentRows $agreements, private bool $enabled) {
            $this->attachmentModel = $files;
            $this->contractModel = $agreements;
            $this->request = $this->patientModel = $this->planGuard = $this->odontogramSnapshotModel =
                $this->odontogramModel = $this->patientWhatsAppModel = $this->prescriptionModel = $this->whatsAppOptoutModel = $this;
        }
        public array $query = [];
        function getGet($key) { return $this->query[$key] ?? null; }
        function __call($method, $args) {
            return match ($method) {
                'select','join','where','orderBy' => $this,
                'first' => $GLOBALS['patient'],
                'isFeatureEnabled' => $this->enabled,
                'getLimitValue' => $args[2],
                'patientDocumentOptions' => ['attachments'=>$this->enabled, 'contracts'=>$this->enabled,
                    'storage_gb'=>0, 'attachments_max_file_mb'=>5],
                'findByPatient' => null,
                'blocksRecipient' => false,
                'findAll','getOdontogramByPatient','buildStatsFromRows','getPrescriptionsByPatient' => [],
            };
        }
    }
    if (defined('PATIENT_HISTORY_FIXTURE')) return;

    foreach (['image','pdf','empty','disabled'] as $case) {
        $file = ['clinic_id'=>1,'entity_type'=>'patient','entity_id'=>101,'purpose'=>'attachment',
            'category'=>'TMJ CT','notes'=>'A & B','file_size'=>2048,'mime_type'=>'image/png',
            'file_path'=>'clinic_1/private-reference','file_name'=>'private-reference','file_hash'=>str_repeat('b', 64),
            'created_by'=>7,'updated_at'=>'2026-01-01'];
        $contract = ['clinic_id'=>1,'patient_id'=>101,'currency'=>'ILS','total_cost'=>'123.45','examination_id'=>72,'body'=>'unused'];
        $populated = $case !== 'empty';
        $files = new DocumentRows(!$populated ? [] : [
            ['id'=>1,'created_at'=>'2026-01-01','original_name'=>'old.png'] + $file,
            ['id'=>2,'created_at'=>'2026-01-02','original_name'=>'latest.'.$case,
                'mime_type'=>$case === 'pdf' ? 'application/pdf' : 'image/png'] + $file,
            ['id'=>3,'created_at'=>'2026-01-03','original_name'=>'other.png','category'=>'Other Dental Record'] + $file,
            ['id'=>4,'created_at'=>'2026-01-04','entity_id'=>102] + $file,
        ]);
        $agreements = new DocumentRows(!$populated ? [] : [
            ['id'=>5,'created_at'=>'2026-01-01','status'=>'signed','notes'=>'Review موعد'] + $contract,
            ['id'=>6,'created_at'=>'2026-01-02','intact_draft'=>1,'status'=>'draft'] + $contract,
            ['id'=>7,'created_at'=>'2026-01-03','patient_id'=>102] + $contract,
        ]);
        $permissionMode = 'none';
        $data = (new DocumentController($files, $agreements, $case !== 'disabled'))->read(101);
        $permissionMode = 'all';
        $visible = $populated && $case !== 'disabled';
        if (array_column($data['attachments'],'id') !== ($visible ? [3,2,1] : [])
            || array_column($data['contracts'],'id') !== ($visible ? [6,5] : [])
            || ($data['latest_imaging_attachment']['id'] ?? null) !== ($visible ? 2 : null)
            || $data['latest_imaging_preview_src'] !== ($case === 'image' ? base_url('file/inline/2') : null)) throw new Error($case);
        $data += ['isRtl'=>$locale === 'ar','patientContextReturnTo'=>'patient/101'];
        if ($visible) {
            $keys = [['event_type'=>'contract','id'=>5,'source_rank'=>4,'source_order'=>0,'event_at'=>'2026-01-01 00:00:00']];
            $page = App\Services\PatientWorkspaceTimelinePresenter::page($data, $keys, null, $locale === 'ar' ? 'موعد' : 'review');
            if (array_column($page['items'], 'description') !== ['Review موعد']) throw new Error('Missing timeline contract note');
            $keys[0]['event_type'] = 'finance';
            $keys[0]['source_rank'] = 6;
            $invoice = ['id'=>5, 'created_at'=>$keys[0]['event_at'], 'payment_status'=>'cancelled',
                'transaction_type'=>'invoice', 'description'=>'Synthetic', 'total_amount'=>10];
            $word = lang('Studio.cancelled');
            $page = App\Services\PatientWorkspaceTimelinePresenter::page(['finances'=>[$invoice]] + $data, $keys, null, $word);
            if ($word === 'Studio.cancelled' || array_column($page['items'], 'id') !== [5]
                || App\Services\PatientWorkspaceTimelinePresenter::displayStatus($page['items'][0]) !== $word) {
                throw new Error('Cancelled invoice missing from localized timeline search');
            }
            // A fresh workspace after a void has no legacy finance label callbacks.
            $trail = [
                'payment_rows'=>[['id'=>6,'finance_id'=>5,'transaction_type'=>'payment','type'=>'void',
                    'payment_date'=>'2026-01-02','payment_method'=>'cash','amount'=>10,'booked_unit'=>'ILS']],
                'provider_payouts'=>[['id'=>7,'finance_id'=>5,'status'=>'paid','created_at'=>'2026-01-01','currency'=>'ILS']],
            ];
            $page = App\Services\PatientWorkspaceTimelinePresenter::page([
                'moneyTrailForPatient'=>$trail, 'providerPayoutName'=>static fn()=> 'Synthetic',
            ] + $data, [
                ['event_type'=>'finance_payment','source_rank'=>7,'id'=>6] + $keys[0],
                ['event_type'=>'provider_payout','source_rank'=>8,'id'=>7] + $keys[0],
            ], null);
            if (array_column($page['items'],'status_label') !== [lang('Finance.void'),lang('Finance.paid')]
                || $page['items'][0]['meta'][2]['text'] !== lang('Finance.cash')
                || !str_ends_with($page['items'][0]['url'],'#receipt-links')) throw new Error('Fresh void timeline');
            $receipt = ['id'=>5,'transaction_type'=>'payment','created_at'=>'2026-01-01','payment_status'=>'paid',
                'total_amount'=>'10.00','booked_currency'=>'ILS','standalone_receipt'=>[
                    'currency'=>'ILS','void_base'=>'10.00','net_base'=>'0.00','refund_base'=>'0.00',
                ]];
            $page = App\Services\PatientWorkspaceTimelinePresenter::page(['finances'=>[$receipt]] + $data, $keys, null);
            if ($page['items'][0]['status_label'] !== lang('ReceiptLink.voided')) throw new Error('Original receipt status');
        }
        $html = $case === 'disabled' ? '' : view('patient/partials/workspace_attachments',$data).view('patient/partials/workspace_contracts',$data);
        $expectedFiles = $case === 'disabled' ? [] : [
            [$visible ? 3 : 0, 16, null, false],
        ];
        $expectedContracts = $case === 'disabled' ? [] : [[$visible ? 2 : 0, 8, null, false]];
        if ($files->reads !== $expectedFiles || $agreements->reads !== $expectedContracts) throw new Error('Read shape');
        if ($visible) {
            $original = ['id'=>1,'created_at'=>'2026-01-01','original_name'=>'old.png'] + $file;
            $revision = App\Libraries\PatientAttachmentReview::revision($original);
            if (($data['attachments'][2]['record_revision'] ?? '') !== $revision
                || str_contains(serialize($data['attachments']), 'private-reference')
                || str_contains($html, $file['file_hash']) || str_contains($html, 'private-reference')
                || substr_count($html, 'name="record_revision" value="'.$revision.'"') !== 1) {
                throw new Error('Expected one file review without storage references');
            }
            foreach ($original as $field => $value) {
                $changed = [$field => $value.'-changed'] + $original;
                if ($revision === App\Libraries\PatientAttachmentReview::revision($changed)) {
                    throw new Error('Unreviewed attachment field '.$field);
                }
            }
            foreach (['contracts/5/print','contracts/6/print','contracts/6/edit','contracts/6?review=delete',
                lang('Studio.crSigned'), lang('Studio.crDraft'), 'ILS 123.45','file/download/2','A &amp; B','2.0 KB'] as $expected) {
                if (!str_contains($html, $expected)) throw new Error($expected);
            }
            if (str_contains($html,'contracts/5/edit') || str_contains($html,'contracts/5?review=delete')
                || str_contains($html,'file/inline/2') !== ($case === 'image')) throw new Error('Document actions');
        }
        echo "$locale $case ".hash('sha256',$html).' '.json_encode([$files->reads,$agreements->reads])."\n";
    }

    // Exercise the real controller against the previous four independent page selections.
    $permissionMode = 'none';
    $controller = new DocumentController(new DocumentRows([]), new DocumentRows([]), false);
    $history = new App\Services\PatientWorkspaceHistoryService();
    $types = ['timeline'=>null,'examinations'=>'examination','appointments'=>'appointment','treatments'=>'treatment'];
    foreach ([[0,null],[99,null],[100,null],[101,null],[450,null],[99,'timeline'],[99,'appointments'],[450,'treatments']] as [$count,$tab]) {
        $history::$events = [];
        for ($i=$count; $i>0; --$i) {
            $history::$events[] = ['id'=>$i,'event_type'=>$history::TYPES[$i%4],
                'source_rank'=>$i%4,'source_order'=>0,'event_at'=>gmdate('Y-m-d H:i:s', 1700000000 + $i * 86400)];
        }
        $before = $tab ? $history::cursor($history::$events[$count - ($tab === 'appointments' ? 41 : 42)]) : null;
        $controller->query = ['tab'=>$tab ?? 'treatments','history_q'=>'rare'];
        if ($before) $controller->query['history_before'] = rtrim(strtr(base64_encode(json_encode($before)), '+/', '-_'), '=');
        $expected = [];
        foreach ($types as $name=>$type) {
            $expected[$name] = $history->keys(1,101,100,$name === $tab ? $before : null,false,false,[],$type);
        }
        if ($count > 100 || $before) {
            $expected = array_intersect_key($expected, array_flip(['timeline', $controller->query['tab']]));
        }
        $dates = [];
        foreach ($expected as $page) {
            foreach ($page['items'] as $item) {
                if ($item['event_type'] === 'appointment') $dates[substr($item['event_at'],0,10)] = [];
            }
        }
        $history::$calls = [];
        $actual = $controller->read(101)['workspace_history'];
        if ($expected !== $actual['pages'] || $actual['query']['q'] !== 'rare') throw new Error('History mismatch');
        if ($dates != $actual['same_day']) throw new Error('Lost same-day clinical context');
        $calls = count($history::$calls);
        echo "$count events ".($tab ?? 'first')." $calls key reads\n";
        if ($calls !== ($count <= 100 && !$tab ? 1 : count($expected))) throw new Error('Redundant key reads');
    }

    $controller->query = [];
    $history::$calls = [];
    $overview = $controller->read(101)['workspace_history'];
    if (array_keys($overview['pages']) !== ['timeline'] || count($history::$calls) !== 1
        || count($overview['same_day']) !== 25) throw new Error('Overview history');
    echo "450 events details 1 key read, 25 appointment dates\n";
}
