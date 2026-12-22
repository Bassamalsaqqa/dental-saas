<?php
declare(strict_types=1);

// No framework bootstrap or persistence. Render routed inventory content with process-local doubles.
namespace App\Controllers {
    class BaseController {
        protected $request, $response;
        protected function reviewedRecordRevision() { return $this->request->getPost('record_revision'); }
    }
}
namespace CodeIgniter\I18n {
    class Time { public static function now() { return new \DateTimeImmutable('2026-12-20'); } }
}
namespace CodeIgniter\Exceptions {
    class PageNotFoundException extends \RuntimeException {}
}
namespace App\Models {
    class InventoryStockMovementModel {
        public function findReceipt($clinic, $id, $item) {
            check([$clinic, $id, $item] === [7, 41, 5], 'receipt scope');
            return $GLOBALS['movement'];
        }
        public function getRecentByInventory() { return []; }
    }
    class InventoryBatchModel { public static function expiryAlerts() { return []; } }
    class TenantAwareModel {}
    class InventoryItemTemplateModel {
        private array $ids;
        public function whereIn($key, $ids) { $this->ids = $ids; return $this; }
        public function where() { return $this; }
        public function findAll() { return array_intersect_key($GLOBALS['templates'], array_flip($this->ids)); }
        public function getCatalog() { return $GLOBALS['templates']; }
    }
}
namespace App\Services {
    class InventoryStockService {
        public static bool $locked = false;
        public function transaction($clinic, $work) {
            check($clinic === 7, 'clinic');
            try { self::$locked = true; return $work(); } finally { self::$locked = false; }
        }
        public function lockRow($clinic, $item) { check(self::$locked && $clinic === 7 && $item === 5, 'item lock'); return session()->item; }
        public static function integer($value) { return (int) $value; }
        public static function failureMessage($e) { return $e->getMessage(); }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    const APPPATH = __DIR__.'/../../app/';
    require_once APPPATH.'Libraries/StudioContext.php';
    require APPPATH.'Services/InventoryItemReview.php';
    require APPPATH.'Services/InventoryCorrection.php';
    require APPPATH.'Libraries/RecordRevision.php';
    require APPPATH.'Libraries/FormRetry.php';
    require APPPATH.'Models/InventoryModel.php';
    require APPPATH.'Services/ClinicSchedulingSettings.php';
    require APPPATH.'Controllers/ClinicalPrint.php';
    require APPPATH.'Controllers/Inventory.php';

    function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
    function helper($name) {}
    function log_message(...$args) {}
    function asset_version($name) { return 'test'; }
    function base_url($path) { return '/'.$path; }
    function site_url($path) { return '/'.$path; }
    function workflow_back($path) { return '/'.$path; }
    function workflow_context_url($path, $returnTo) { return '/'.$path; }
    function csrf_field() { return ''; }
    function view($name) {
        check($name === 'components/studio_context', 'expected import context');
        ob_start();
        require APPPATH.'Views/'.$name.'.php';
        return ob_get_clean();
    }
    function formatCurrency($amount) { return number_format((float) $amount, 2); }
    function formatDateTime($date) { return $date; }
    function has_permission($module, $action) { return $module === 'inventory'; }
    function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function redirect() { return $GLOBALS['fixture']; }
    function session($key = null) { return $key === null ? redirect() : (redirect()->flash[$key] ?? null); }
    function lang($key, $args = [], $locale = null) {
        [$file, $entry] = explode('.', $key);
        $locale ??= $GLOBALS['locale'];
        $text = $GLOBALS['labels'][$locale][$file][$entry] ?? throw new LogicException("Missing $locale $key");
        return $args ? MessageFormatter::formatMessage($locale, $text, $args) : $text;
    }

    final class Workflow extends App\Controllers\Inventory {
        protected $validator;
        public array $flash = [], $input = [], $saved = ['Existing'], $line = [];
        public string $url = '', $name = '';
        public bool $fail = true;
        public array $item = ['id'=>5, 'item_name'=>'A', 'quantity'=>1, 'min_quantity'=>2, 'unit_price'=>2,
            'unit'=>'pieces', 'category'=>'supplies', 'status'=>'active'];
        public int $supplier = 1, $statusCode = 200;
        public function __construct() {
            $this->db = $this->validator = $this;
            $this->response = $this->supplierLinkModel = $this->supplierModel = $this->batchModel = $this;
            $this->request = $this->inventoryModel = $this->activityLogger = $this->reorderItemModel = $this;
        }
        public array $temp = [], $query = [];
        public function get($key) { return $this->flash[$key] ?? ['active_clinic_id'=>7, 'user_id'=>1][$key] ?? null; }
        public function set($key, $value) { $this->flash[$key] = $value; }
        public function remove($key) { unset($this->flash[$key]); }
        public function isLoggedIn() { return true; }
        public function listTables() { return []; }
        public function validate($rules) { return false; }
        public function getErrors() { return ['quantity'=>'Invalid quantity']; }
        public function getTempKeys() { return array_keys($this->temp); }
        public function setTempdata($key, $value) { $this->temp[$key] = $value; }
        public function getTempdata($key) { return $this->temp[$key] ?? null; }
        public function removeTempdata($key) { unset($this->temp[$key]); }
        public function getCurrentUser() { return (object) ['id'=>1]; }
        public function getPost($key) { return $this->input[$key] ?? null; }
        public function getGet($key) { return $this->query[$key] ?? null; }
        public function to($url) { $this->url = $url; return $this; }
        public function back() { return $this; }
        public function with($key, $value) { $this->flash[$key] = $value; return $this; }
        public function setStatusCode($code) { $this->statusCode = $code; return $this; }
        public function setJSON($body) { return $body; }
        public function sanitizeInternalReturnTo($path) { return null; }
        public function getActiveOptionsByClinic() { return []; }
        public function getByInventory() { return []; }
        public function forReview($clinic, $id) {
            check($clinic === 7 && $id === 5, 'review scope');
            return $this->item + ['clinic_id'=>$clinic, 'latest_movement_id'=>41];
        }
        public function select() { $this->name = ''; return $this; }
        public function join() { return $this; }
        public function getPreferredForInventory() {
            return ['matched_supplier_id'=>$this->supplier, 'supplier_name'=>'Same name'];
        }
        public function findExistingDraft() { return $this->line; }
        public function where($key, $value) {
            if (str_starts_with($key, 'inventory.')) return $this;
            check(App\Services\InventoryStockService::$locked, 'duplicate check inside transaction');
            if ($key === 'item_name') $this->name = $value;
            return $this;
        }
        public function first() { return $this->name === '' ? $this->item : in_array($this->name, $this->saved, true); }
        public function insert($payload) {
            if ($this->fail && $payload['item_name'] === 'Retry') return false;
            check($payload['quantity'] === 0 && $payload['clinic_id'] === 7, 'zero opening balance');
            $this->saved[] = $payload['item_name'];
            return count($this->saved);
        }
        public function logInventoryActivity() { return true; }
        public function getOpenByClinic($clinic, $id) {
            check(App\Services\InventoryStockService::$locked && $id === 8 && $clinic === 7, 'locked line');
            return [$this->line];
        }
        public function update($id, $data = []) { $this->line = $data + $this->line; return true; }
        public function section() {}
        public function endSection() {}
        public function extend() {}
        public function view($name, $data) {
            if (in_array($name, ['inventory/create', 'inventory/index'], true)) {
                return $data + ['draft'=>session('_ci_old_input')['post'] ?? [], 'errors'=>session('errors'), 'notice'=>session('error')];
            }
            extract($data);
            ob_start();
            require APPPATH.'Views/'.$name.'.php';
            $doc = new DOMDocument();
            $doc->loadHTML('<meta charset="utf-8"><body>'.ob_get_clean().'</body>', LIBXML_NONET | LIBXML_NOERROR);
            return new DOMXPath($doc);
        }
    }

    foreach (['en', 'ar'] as $locale) {
        foreach (['Inventory', 'Studio', 'UI', 'Finance', 'StockCorrection'] as $file) $labels[$locale][$file] = require APPPATH."Language/$locale/$file.php";
    }
    foreach (['en', 'ar'] as $locale) {
        $fixture = new Workflow();
        $other = ['_ci_old_input'=>['post'=>['item_name'=>'Other tab', 'source_modal'=>'inventory_quick_create']],
            'errors'=>['notes'=>'Unrelated'], 'error'=>'Other form'];
        $fixture->flash = $other;
        check(!$fixture->create()['notice'] && !$fixture->index()['draft'], "$locale fresh forms ignore other input");
        $fixture->input = ['item_name'=>'Full page', 'quantity'=>'-1', 'supplier_sku'=>'Keep', 'supplier_id'=>'83',
            'rendered_context'=>'old', 'record_revision'=>'old', 'notes'=>['invalid'], 'csrf'=>'secret'];
        $full = $fixture->store()->url;
        $fixture->input = ['source_modal'=>'inventory_quick_create', 'item_name'=>'Dialog', 'quantity'=>'-3'];
        $dialog = $fixture->store()->url;
        check(preg_match('~^/inventory/create\?retry=[a-f0-9]{32}$~D', $full) === 1
            && preg_match('~^/inventory\?retry=[a-f0-9]{32}$~D', $dialog) === 1, "$locale fixed create destinations");
        parse_str(parse_url($full, PHP_URL_QUERY), $fixture->query);
        try {
            $fixture->index();
            check(false, "$locale wrong form accepted retry");
        } catch (CodeIgniter\Exceptions\PageNotFoundException) {}
        foreach (['user_id'=>2, 'active_clinic_id'=>8, 'active_clinic_membership_id'=>6, 'is_impersonating'=>true] as $key=>$value) {
            $fixture->set($key, $value);
            try {
                $fixture->create();
                check(false, "$locale stale $key accepted retry");
            } catch (CodeIgniter\Exceptions\PageNotFoundException) {}
            $fixture->remove($key);
        }
        $page = $fixture->create();
        check($page['draft'] == ['item_name'=>'Full page','quantity'=>'-1','supplier_sku'=>'Keep']
            && $page['errors']['supplier_id'] === lang('Inventory.chooseLocalSupplier')
            && $page['errors']['quantity'] === lang('Inventory.createInvalid_quantity')
            && $page['languageRetry'] !== $fixture->query['retry'], "$locale scoped fields and errors");
        try {
            $fixture->create();
            check(false, "$locale consumed retry was reusable");
        } catch (CodeIgniter\Exceptions\PageNotFoundException) {}
        $fixture->query = ['retry'=>$page['languageRetry']];
        $initialLocale = $locale;
        $locale = $locale === 'en' ? 'ar' : 'en';
        $switched = $fixture->create();
        check($switched['draft'] === $page['draft'] && $switched['errors']['quantity'] === lang('Inventory.createInvalid_quantity'),
            "$locale language retry");
        $locale = $initialLocale;
        parse_str(parse_url($dialog, PHP_URL_QUERY), $fixture->query);
        check($fixture->index()['draft'] == $fixture->input && $fixture->flash === $other, "$locale independent dialog and session");
        $fixture = new Workflow();
        foreach (['Supplies', 'مستلزمات'] as $term) {
            check(App\Models\InventoryModel::matchingCategories($term) === ['supplies'], "$locale category $term");
        }
        $templates = [];
        foreach ([1=>'Existing', 2=>'Invalid', 3=>'New', 4=>'Retry'] as $id=>$name) {
            $templates[$id] = compact('id', 'name') + ['category'=>'supplies', 'default_min_quantity'=>1,
                'default_unit_price'=>$id === 2 ? -1 : 2, 'unit'=>'pieces'];
        }
        $fixture->input = ['template_ids'=>[1, 2, 3, 4, 4, 99], 'category'=>'supplies', 'q'=>'A B'];
        $fixture->importTemplates();
        check($fixture->saved === ['Existing', 'New'] && !isset($fixture->flash['success']), "$locale partial import");
        check(str_starts_with($fixture->url, '/inventory/templates?q=A+B&category=supplies&retry='), "$locale filters retained");
        parse_str(parse_url($fixture->url, PHP_URL_QUERY), $fixture->query);
        $view = $fixture->templates();
        check($view->evaluate('count(//input[@name="rendered_context"])') === 1.0
            && $view->evaluate('string(//form[@id="catalogue-import"]/input[@name="rendered_context"]/@value)')
                === App\Libraries\StudioContext::marker(), "$locale only the import form carries context");
        check($view->evaluate('string(//*[@role="alert"])') === lang('Inventory.templateSummary', [
            'imported'=>1, 'duplicates'=>1, 'invalid'=>1, 'failed'=>1, 'unavailable'=>1,
        ]), "$locale separate outcomes");
        check($view->evaluate('count(//input[@checked])') === 1.0
            && $view->evaluate('string(//input[@checked]/@value)') === '4', "$locale retry only failed insert");
        $fixture->input['template_ids'] = [4];
        $fixture->fail = false;
        $fixture->importTemplates();
        check($fixture->saved === ['Existing', 'New', 'Retry'] && isset($fixture->flash['success']), "$locale retry");

        $fixture->flash = [];
        $line = $fixture->line = ['id'=>8, 'inventory_id'=>5, 'clinic_id'=>7, 'supplier_name'=>'Same name',
            'supplier_id'=>1, 'item_name'=>'A', 'status'=>'draft', 'requested_qty'=>3, 'category'=>'supplies', 'unit'=>'pieces'];
        $list = $fixture->view('inventory/reorder_list', ['reorder_items'=>[$line, ['id'=>9,'supplier_id'=>2]+$line, ['id'=>10]+$line]]);
        check($list->evaluate('string(//section[@class="reorder-summary"]/div[3]/strong)') === '2', "$locale supplier IDs");
        $revision = $list->evaluate('string(//*[@id="line-8"]//input[@name="record_revision"]/@value)');
        $fixture->input = ['inventory_id'=>5, 'record_revision'=>$revision, 'status'=>'received'];
        $fixture->line['requested_qty']++;
        $fixture->updateReorderItemStatus(8);
        check($fixture->line['status'] === 'draft' && $fixture->flash['error'] === lang('Inventory.reorderLineChanged'), "$locale stale line");
        $fixture->line = $line;
        $fixture->updateReorderItemStatus(8);
        check($fixture->line['status'] === 'received' && $fixture->flash['success'] === lang('Inventory.lineClosed'), "$locale close only");

        $movement = ['id'=>41, 'inventory_id'=>5, 'item_name'=>'A', 'movement_type'=>'receive_stock',
            'reference_type'=>'inventory_receive', 'reference_id'=>5, 'quantity_change'=>1,
            'quantity_before'=>0, 'quantity_after'=>1, 'created_at'=>'2026-01-01'];
        $fixture->query = ['received'=>'41'];
        $fixture->line = $line;
        $show = $fixture->show(5);
        check($show->evaluate('boolean(//*[@id="stock-received"])')
            && !$show->evaluate('boolean(//a[contains(@href,"stock_receipt")])'), "$locale receipt without finance");
        $review = $fixture->forReview(7, 5);
        $version = App\Services\InventoryItemReview::revision($review, []);
        foreach (['receive','adjust','mapping','delete'] as $action) {
            $expected = $action === 'delete' ? App\Services\InventoryItemReview::deletion($review) : $version;
            check($show->evaluate("string(//*[@id='stock-$action']//input[@name='record_revision']/@value)") === $expected,
                "$locale $action review");
        }
        check($show->evaluate('count(//a[@data-stock-review and @href="/inventory/movements?inventory_id=5"])') === 2.0,
            "$locale recovery movement links");
        $retry = ['draft'=>['quantity'=>'7'], 'reviewed'=>$version, 'errors'=>['item_name'=>'Required']];
        check(App\Services\InventoryItemReview::recover($retry, $version) === $retry, "$locale same version draft");
        foreach (['item_name'=>'B', 'unit_price'=>3, 'clinic_id'=>8, 'latest_movement_id'=>42] as $key=>$value) {
            $current = App\Services\InventoryItemReview::revision([$key=>$value] + $review, []);
            $recovered = App\Services\InventoryItemReview::recover($retry, $current);
            check(!$recovered['draft'] && !$recovered['errors'] && $recovered['reviewMessage'] === 'Inventory.itemChanged',
                "$locale stale $key");
        }
        $terms = [['id'=>2, 'is_preferred'=>1], ['id'=>3, 'is_preferred'=>0]];
        $original = App\Services\InventoryItemReview::revision($review, $terms);
        check(App\Services\InventoryItemReview::revision($review, array_reverse($terms)) === $original, 'stable link order');
        $terms[1]['notes'] = 'Changed';
        check(App\Services\InventoryItemReview::revision($review, $terms) !== $original, 'all links reviewed');
        $uncertain = App\Services\InventoryItemReview::recover(['reviewMessage'=>'Inventory.stockUnconfirmed'] + $retry, $version);
        check(!$uncertain['draft'] && $uncertain['reviewMessage'] === 'Inventory.stockUnconfirmed', 'no uncertain replay');
        $draft = ['link_supplier_id'=>'12', 'supplier_sku'=>'SKU <keep>', 'link_currency'=>'USD', 'link_notes'=>'Review'];
        $retry = App\Libraries\FormRetry::issue($fixture, 'inventory/5', ['draft'=>$draft, 'reviewed'=>$version]);
        $fixture->query = ['retry'=>$retry];
        $reopen = $fixture->show(5);
        check($reopen->evaluate('string(//*[@id="stock-mapping"]//input[@name="supplier_sku"]/@value)') === 'SKU <keep>'
            && $reopen->evaluate('boolean(//*[@data-mapping-error])')
            && !$reopen->evaluate('boolean(//input[@name="is_preferred" and @checked])'), "$locale scoped supplier draft");
        $fixture->query = ['retry'=>App\Libraries\FormRetry::issue($fixture, 'inventory/5',
            ['draft'=>$draft, 'reviewed'=>str_repeat('a', 64)])];
        $reopen = $fixture->show(5);
        check($reopen->evaluate('string(//*[@id="suppliers"]//*[@role="alert"])') === lang('Inventory.itemChanged')
            && !$reopen->evaluate('boolean(//input[@name="supplier_sku" and @value!=""])'), "$locale stale supplier draft");
        $fixture->query = [];
        $fixture->input = ['inventory_id'=>5, 'requested_qty'=>'2',
            'record_revision'=>$show->evaluate('string(//*[@id="stock-reorder"]//input[@name="record_revision"]/@value)')];
        $fixture->supplier = 2;
        check(!$fixture->addToReorder()['success'] && $fixture->statusCode === 409 && $fixture->line === $line,
            "$locale same name, changed supplier");
        $fixture->supplier = 1;
        $result = $fixture->addToReorder();
        check($result['requested_qty'] === 5 && $fixture->line['requested_qty'] === 5, "$locale first increment");
        check(!$fixture->addToReorder()['success'] && $fixture->line['requested_qty'] === 5, "$locale stale increment");
        $fixture->input['record_revision'] = $result['record_revision'];
        check($fixture->addToReorder()['requested_qty'] === 7, "$locale next reviewed increment");
        $ledger = $fixture->view('inventory/movements', ['movements'=>[$movement],
            'ledger'=>['page'=>2, 'pages'=>2, 'total'=>101, 'limit'=>100], 'filters'=>['inventory_id'=>5]]);
        check($ledger->evaluate('string(//tbody/tr/td[7]/a/@href)') === '/inventory/5?received=41#stock-received',
            "$locale movement receipt link");
        check($ledger->evaluate('string(//tbody/tr/td[7]/a[2]/@href)') === '/inventory/5?movement=41#stock-correction',
            "$locale actual movement link");
        $source = $movement + ['clinic_id'=>7, 'batch_id'=>null, 'unit_cost'=>'4.25'];
        $data = ['id'=>5, 'item'=>$review, 'batchPage'=>1, 'batches'=>[], 'record_revision'=>$version,
            'correction'=>['source'=>$source, 'limit'=>1, 'corrected'=>0],
            'tr'=>static fn($key)=>lang('Inventory.'.$key),
            'movementLabel'=>static fn($key)=>lang('Studio.movement_'.$key),
            'movementReference'=>static fn($row)=>'#'.$row['id']];
        $form = $fixture->view('inventory/partials/correction', ['canEdit'=>true] + $data);
        check($form->evaluate('boolean(//form[@data-correction="-1"]//input[@name="source_movement_id" and @value="41"])')
            && $form->evaluate('boolean(//select[@required and @name="correction_reason"]/option[@value="waste"])')
            && $form->evaluate('boolean(//input[@name="adjustment" and @max="1" and @required])'), "$locale bounded correction");
        foreach (['unknownCost', 'unassigned'] as $blocked) {
            $review = ['correction'=>['source'=>$source, 'limit'=>0, 'corrected'=>0, 'blocked'=>$blocked]] + $data;
            $warning = $fixture->view('inventory/partials/correction', ['canEdit'=>true] + $review);
            check(!$warning->evaluate('boolean(//form)') && $warning->evaluate('string(//p[@class="detail-warning"])')
                === lang('StockCorrection.'.$blocked), "$locale blocked correction guidance");
        }
        $restricted = $fixture->view('inventory/partials/correction', ['canEdit'=>false] + $data);
        check(!$restricted->evaluate('boolean(//form)'), "$locale no correction control without edit");
        check(count(explode(',', $ledger->evaluate('string(//table/@data-grid-widths)'))) === 8, "$locale tracks");
    }
    echo "InventoryWorkflow EN/AR checks passed\n";
}
