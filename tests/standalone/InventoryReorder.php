<?php
declare(strict_types=1);

// CLI only. Real controller, supplier/draft lookups and templates. No application bootstrap.
namespace App\Controllers {
    class BaseController {
        protected $request, $response;
        protected function reviewedRecordRevision() { return $this->request->getPost('record_revision'); }
    }
}
namespace App\Services {
    class InventoryStockService {
        public function transaction($clinic, $write) { return $write(); }
        public function lockRow($clinic, $id) { return session()->find($id); }
        public static function actor() { return 19; }
        public static function failureMessage($error) { return $error->getMessage(); }
        public static function integer($value) {
            if (!is_numeric($value) || $value < 1) throw new \DomainException();
            return (int) $value;
        }
    }
}
namespace CodeIgniter\I18n {
    class Time { public static function now() { return new \DateTimeImmutable('2026-12-19'); } }
}
namespace App\Models {
    class InventoryStockMovementModel { public function getRecentByInventory() { return []; } }
    class InventoryBatchModel { public static function expiryAlerts() { return []; } }

    // Execute only the two models' select chains against process-local synthetic rows.
    class TenantAwareModel
    {
        private string $fields = '*', $join = '';
        private array $filters = [];

        public function __construct(protected \PDO $db) {}
        public function select($fields) { $this->fields = $fields; return $this; }
        public function join($table, $on, $type) { $this->join = " $type JOIN $table ON $on"; return $this; }
        public function where($field, $value) { $this->filters[$field] = $value; return $this; }
        public function orderBy() { return $this; }
        public function first() { return $this->findAll()[0] ?? null; }
        public function findAll()
        {
            $where = implode(' AND ', array_map(fn($key) => "$key IS ?", array_keys($this->filters)));
            $query = $this->db->prepare("SELECT $this->fields FROM $this->table$this->join WHERE $where");
            $query->execute(array_values($this->filters));
            $this->filters = [];
            return $query->fetchAll(\PDO::FETCH_ASSOC);
        }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    const APPPATH = __DIR__ . '/../../app/';
    require APPPATH.'Services/InventoryItemReview.php';
    require APPPATH . 'Libraries/RecordRevision.php';
    require_once APPPATH.'Libraries/StudioContext.php';
    require APPPATH . 'Libraries/FormRetry.php';
    require APPPATH . 'Controllers/ClinicalPrint.php';
    require APPPATH . 'Controllers/Inventory.php';
    require APPPATH . 'Models/InventorySupplierLinkModel.php';
    require APPPATH . 'Models/InventoryReorderItemModel.php';
    function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
    function view($name) {
        check($name === 'components/studio_context', 'expected import context');
        ob_start();
        require APPPATH.'Views/'.$name.'.php';
        return ob_get_clean();
    }
    function helper($name) {}
    function asset_version($path) { return 'test'; }
    function csrf_field() { return '<input type="hidden" name="csrf" value="test">'; }
    function esc($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
    function formatCurrency($amount) { return (string) $amount; }
    function base_url($path) { return '/' . $path; }
    function workflow_context_url($path) { return base_url($path); }
    function workflow_back($path, $target) { return base_url($target ?? $path); }
    function session($key = null) { return $key ? null : $GLOBALS['fixture']; }
    function settings() { return session(); }
    function has_permission($module, $action) { return $module === 'inventory' && $action === 'edit' && session()->editor; }
    function lang($key, $args = [])
    {
        [$file, $label] = explode('.', $key);
        $text = $GLOBALS['labels'][$file][$label] ?? throw new LogicException("Missing $key");
        return $args ? MessageFormatter::formatMessage($GLOBALS['locale'], $text, $args) : $text;
    }

    class Drafts extends App\Models\InventoryReorderItemModel
    {
        public bool $fail = false;
        public array $writes = [];
        public function insert($data) { $this->writes[] = $data; return !$this->fail; }
        public function getInsertID() { return 72; }
        public function update($id, $data) { $this->writes[] = ['id'=>$id] + $data; return !$this->fail; }
    }

    final class Fixture extends App\Controllers\Inventory
    {
        protected function clinicToday(int $clinicId): string { if ($clinicId !== 1) throw new Error("Clinic scope"); return "2026-12-19"; }
        public bool $editor = true;
        public array $post = ['inventory_id'=>7];
        public int $status = 200;
        public function __construct(PDO $db, Drafts $drafts)
        {
            $this->request = $this->response = $this->inventoryModel = $this->batchModel = $this->supplierModel = $this;
            $this->supplierLinkModel = new App\Models\InventorySupplierLinkModel($db);
            $this->reorderItemModel = $drafts;
        }
        public function get($key, $default = null) { return ['active_clinic_id'=>1, 'user_id'=>19][$key] ?? $default; }
        public function getCurrencySymbol() { return 'X'; }
        public function getCurrentUser() { return (object) ['id'=>19]; }
        public function getGet($key) { return $key === 'return_to' ? 'inventory/low-stock?page=2' : null; }
        public function sanitizeInternalReturnTo($target) { return $target; }
        public function getPost($key) { return $this->post[$key] ?? null; }
        public function setStatusCode($status) { $this->status = $status; return $this; }
        public function setJSON($result) { return $result; }
        public function forReview($clinic, $id) { return $this->find($id) + ['latest_movement_id'=>null]; }
        public function select() { return $this; }
        public function join() { return $this; }
        public function where() { return $this; }
        public function getByInventory() { return []; }
        public function getActiveOptionsByClinic() { return []; }
        public function first() { return $this->find(7); }
        public function find($id)
        {
            return ['id'=>$id,'item_name'=>'Test <item>', 'quantity'=>3, 'min_quantity'=>9, 'unit'=>'boxes',
                'unit_price'=>1,'status'=>'active','category'=>'equipment','supplier'=>'Recorded only'];
        }
        public function section() {}
        public function endSection() {}
        public function extend() {}
        public function view($name, $data = [])
        {
            extract($data);
            ob_start();
            require APPPATH . "Views/$name.php";
            $doc = new DOMDocument();
            $doc->loadHTML('<meta charset="utf-8"><body>'.ob_get_clean().'</body>', LIBXML_NONET | LIBXML_NOERROR);
            return new DOMXPath($doc);
        }
    }

    foreach (['en','ar'] as $locale) {
        foreach (['Inventory','Studio','Finance'] as $file) $labels[$file] = require APPPATH . "Language/$locale/$file.php";
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec("CREATE TABLE suppliers (id INTEGER, clinic_id INTEGER, name, phone, email, whatsapp, contact_person);
            CREATE TABLE inventory_supplier_links (id INTEGER, clinic_id INTEGER, inventory_id INTEGER, supplier_id INTEGER,
                is_preferred INTEGER, preferred_order_qty INTEGER);
            CREATE TABLE inventory_reorder_items (id INTEGER, clinic_id INTEGER, inventory_id INTEGER, supplier_id INTEGER,
                status, requested_qty INTEGER, notes);
            INSERT INTO suppliers (id,clinic_id,name) VALUES (2,2,'Foreign'),(3,1,'Other'),(4,1,'Main <A> & Co');
            INSERT INTO inventory_supplier_links VALUES (1,2,7,2,1,90),(2,1,7,3,0,30),(3,1,7,4,1,5);
            INSERT INTO inventory_reorder_items VALUES (1,2,7,4,'draft',80,NULL),(2,1,8,4,'draft',70,NULL),
                (3,1,7,3,'draft',60,NULL),(4,1,7,4,'ordered',50,NULL),(5,1,7,NULL,'draft',11,NULL),
                (6,1,7,4,'draft',12,'keep');");
        $fixture = new Fixture($db, $drafts = new Drafts($db));
        $dialog = '//*[@id="stock-reorder"]';
        $preview = static function ($supplier, $pending, $add) use ($fixture, $locale, $dialog) {
            $page = $fixture->show(7);
            $fixture->post['record_revision'] = $page->evaluate("string($dialog//input[@name='record_revision']/@value)");
            check(strlen($fixture->post['record_revision']) === 64, "$locale revision");
            check($page->evaluate('count(//*[@id="reorder" and @data-dialog="stock-reorder"])') === 1.0
                && !$page->evaluate('boolean(//*[@data-reorder-qty])')
                && $page->evaluate('count(//form[@data-confirm-mapping])') === 2.0, "$locale single action, mappings retained");
            check($page->evaluate("string($dialog//*[@data-reorder-supplier])") === $supplier
                && $page->evaluate("string($dialog//*[@data-reorder-pending])") === (string) $pending
                && $page->evaluate("string($dialog//input[@name='requested_qty']/@value)") === (string) $add
                && $page->evaluate("string($dialog//output[@data-reorder-total])") === (string) ($pending + $add),
                "$locale supplier and additive draft quantities");
            check($page->evaluate("boolean($dialog//form[@action='/inventory/reorder-list/add']//input[@name='csrf'])")
                && !$page->evaluate("boolean($dialog//input[@name='supplier_id'])")
                && !str_contains($page->evaluate('string(//body)'), 'Foreign')
                && $page->evaluate('string(//header//a[1])') === lang('Inventory.backToLowStock'), "$locale scoped draft form");
        };
        $preview('Main <A> & Co', 12, 5);
        $fixture->post += ['supplier_id'=>3, 'requested_qty'=>'2'];
        $result = $fixture->addToReorder();
        check($drafts->writes === [['id'=>6,'requested_qty'=>14,'notes'=>'keep']]
            && $result['requested_qty'] === 14 && $result['reorder_item_id'] === 6
            && $result['reorder_supplier'] === 'Main <A> & Co'
            && $result['message'] === lang('Inventory.reorderDraftSaved', ['supplier'=>'Main <A> & Co','added'=>'2','total'=>'14']),
            "$locale preferred draft wins and the result uses the submitted increment");
        $drafts->fail = true;
        check(!$fixture->addToReorder()['success'] && $fixture->status === 400, "$locale failed update");
        $drafts->fail = false;
        $fixture->post['requested_qty'] = '0';
        check(!$fixture->addToReorder()['success'] && count($drafts->writes) === 2, "$locale zero denied");
        unset($fixture->post['requested_qty']);
        $db->exec('UPDATE inventory_supplier_links SET is_preferred=0 WHERE clinic_id=1');
        check(!$fixture->addToReorder()['success'] && $fixture->status === 409 && count($drafts->writes) === 2,
            "$locale changed preference cannot redirect the addition");
        $preview(lang('Inventory.noSupplier'), 11, 6);
        check($fixture->addToReorder()['requested_qty'] === 17 && end($drafts->writes)['id'] === 5, "$locale unassigned draft");
        $db->exec("UPDATE inventory_reorder_items SET status='ordered' WHERE id=5");
        $preview(lang('Inventory.noSupplier'), 0, 6);
        $result = $fixture->addToReorder();
        check($result['reorder_item_id'] === 72 && end($drafts->writes) === ['clinic_id'=>1, 'inventory_id'=>7,
            'supplier_id'=>null, 'requested_qty'=>6, 'status'=>'draft', 'notes'=>null, 'created_by'=>19], "$locale new draft");
        $db->exec('UPDATE inventory_supplier_links SET is_preferred=1 WHERE id=3');
        foreach ([2,99] as $stale) {
            $db->exec("UPDATE inventory_supplier_links SET supplier_id=$stale WHERE id=3");
            $prior = $drafts->writes;
            $result = $fixture->addToReorder();
            check(!$result['success'] && $fixture->status === 409 && $drafts->writes === $prior, "$locale unresolved preferred supplier");
            $review = $fixture->show(7);
            check($review->evaluate("boolean($dialog//button[@type='submit' and @disabled])")
                && $review->evaluate("string($dialog//*[@id='reorder-help'])") === lang('Inventory.reviewReorderSupplier')
                && !str_contains($review->evaluate("string($dialog)"), 'Foreign'), "$locale review before reordering");
        }
        foreach ([true,false] as $editor) {
            $fixture->editor = $editor;
            $list = $fixture->view('inventory/low_stock');
            $config = json_decode($list->evaluate('string(//*[@id="records-config"])'), true, 512, JSON_THROW_ON_ERROR);
            check($config['reorder'] === ($editor ? lang('Inventory.lowStockReorder') : null)
                && str_contains($list->evaluate('string(//body)'), lang('Inventory.addToReorderList')) === $editor,
                "$locale low stock permission");
        }
        check(!$fixture->show(7)->evaluate('boolean(//*[@data-dialog="stock-reorder" or @id="stock-reorder"])'),
            "$locale viewer cannot reorder");
    }
    echo "Inventory reorder preview and response checks passed in EN and AR\n";
}
