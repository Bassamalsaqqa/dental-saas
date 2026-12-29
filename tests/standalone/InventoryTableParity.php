<?php

declare(strict_types=1);

use App\Controllers\Inventory;
use App\Models\InventoryModel;
use App\Models\InventoryBatchModel;
use App\Models\InventoryReorderItemModel;
use App\Models\InventorySupplierLinkModel;
use App\Models\InventoryUsageModel;
use App\Models\SupplierModel;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\I18n\Time;
use CodeIgniter\View\View;
use Config\Database;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__, 2) . '/system/Test/bootstrap.php';
// The framework's testing exception handler prints uncaught failures but exits successfully.
restore_exception_handler();

// Both the controller and the included PHP template use these process-local helpers.
function has_permission(string $module, string $action): bool { return false; }
function settings(): object
{
    static $fixture;
    return $fixture ??= new class {
        public string $format = 'Y-m-d';

        public function get(string $key, string $default): string
        {
            checkTable($key === 'date_format', 'Unexpected setting');
            return $this->format;
        }
    };
}
function formatDate(string $date): string { return (new DateTimeImmutable($date))->format(settings()->format); }
function formatCurrency($amount): string { return number_format((float) $amount, 2).' ₪'; }

function checkTable(bool $ok, string $message): void
{
    if (!$ok) throw new \RuntimeException($message);
}

// show() constructs its own movement model. Pin its shared test connection before any query.
checkTable(ENVIRONMENT === 'testing' && Database::getConnections() === [], 'Expected a fresh test process');
config(Database::class)->tests = ['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBDebug' => true];
$db = Database::connect('tests');
checkTable($db->DBDriver === 'SQLite3' && $db->database === ':memory:', 'Memory database required');
$db->initialize();
$db->connID->createFunction('FORMAT', 'number_format', 2);
$db->connID->createFunction('DATE_FORMAT', static fn($date, $format) =>
    (new DateTimeImmutable($date))->format(str_replace('%', '', $format)), 2);
foreach ([
    'settings' => 'clinic_id, setting_key, setting_value, setting_type',
    'inventory' => "id INTEGER PRIMARY KEY, clinic_id, item_name, category, supplier, description, quantity, min_quantity,
        unit, expiry_date, created_by, unit_price DEFAULT 1, status DEFAULT 'active'",
    'inventory_batches' => 'id INTEGER PRIMARY KEY, clinic_id, inventory_id, expiry_date, received_qty, remaining_qty,
        source_movement_id, lot_number, created_at',
    'inventory_stock_movements' => 'id INTEGER PRIMARY KEY, clinic_id, inventory_id, batch_id, movement_type,
        reference_type, reference_id, quantity_before, quantity_change, quantity_after, created_by, created_at',
    'inventory_reorder_items' => 'id, clinic_id, inventory_id, created_at',
    'inventory_supplier_links' => 'clinic_id, inventory_id, supplier_id, is_preferred, supplier_sku, pack_size_label',
    'suppliers' => 'id, clinic_id, name, phone, email, whatsapp, contact_person, is_active',
    'inventory_usage' => 'id INTEGER PRIMARY KEY, clinic_id, treatment_id, recorded_by, usage_date, items_used, total_cost',
    'treatments' => 'id, clinic_id, patient_id, treatment_id, treatment_name, deleted_at',
    'patients' => 'id, clinic_id, first_name, last_name, deleted_at',
    'users' => 'id, first_name, last_name',
    'finances' => 'id, clinic_id, source_entity_id, source_entity_type, transaction_type, expense_category, currency,
        amount, amount_original, exchange_rate, transaction_date, patient_id, deleted_at',
] as $table => $columns) {
    $db->query("CREATE TABLE $table ($columns)");
}
$db->query("INSERT INTO inventory (id,clinic_id,item_name,category,quantity,min_quantity) VALUES
    (1,1,'A0','B',1,2),(2,1,'B0','B',1,2),(3,1,'C0','A',1,2),(4,1,'Plain','A',1,2),
    (5,2,'Foreign0','A',1,2),(6,1,'Full','A',5,2)");
$db->query("INSERT INTO suppliers (id,clinic_id,name) VALUES (1,1,'Local'),(2,2,'Foreign0')");
$db->query("INSERT INTO inventory_supplier_links (clinic_id,inventory_id,supplier_id,is_preferred,supplier_sku)
    VALUES (1,1,1,1,'LocalSKU'),(2,4,2,1,'Foreign0'),(1,4,2,1,NULL)");
$db->query("INSERT INTO patients VALUES (1,1,'B','Local',NULL),(2,2,'Foreign0','Hidden',NULL),
    (3,1,'A','Local',NULL),(4,1,'Deleted0','Hidden','2025-01-01')");
$db->query("INSERT INTO treatments VALUES (1,1,1,'T','Local0',NULL),(2,2,2,'F','Foreign0',NULL),
    (3,1,3,'T','Local0',NULL),(4,1,2,'F','Hidden0',NULL),(5,1,4,'D','Hidden0',NULL),
    (6,1,1,'D','Deleted0','2025-01-01')");
foreach ([1,1,3,2,4,null,5,6,1] as $index => $treatment) {
    $db->table('inventory_usage')->insert([
        'id' => $index + 1, 'clinic_id' => $index === 8 ? 2 : 1, 'treatment_id' => $treatment,
        'usage_date' => '2026-01-01', 'items_used' => json_encode([['item_name' => 'Item'.($index + 1)]]),
    ]);
}

session()->set('active_clinic_id', 1);
$history = new InventoryUsageModel($db);
checkTable($history->historyRecord(1, 9, false) === null, 'Foreign usage concealed');
checkTable($history->historyRecord(1, 1, false)['treatment_reference'] === 'T', 'Valid record retained');
foreach ([4, 5, 6, 7, 8] as $id) {
    $record = $history->historyRecord(1, $id, false);
    checkTable($record !== null && $record['linked_patient'] === null && $record['treatment_reference'] === null,
        "Usage $id retained without inaccessible links");
}

$controller = new class($db) extends Inventory {
    public function __construct($db)
    {
        $this->db = $db;
        $this->inventoryModel = new InventoryModel($db);
        $this->batchModel = new InventoryBatchModel($db);
        $this->usageModel = new InventoryUsageModel($db);
        $this->supplierModel = new SupplierModel($db);
        $this->supplierLinkModel = new InventorySupplierLinkModel($db);
        $this->reorderItemModel = new InventoryReorderItemModel($db);
    }

    public function useInventoryModel(InventoryModel $model): void
    {
        $this->inventoryModel = $model;
    }

    private function prepareRequest(string $method, array $input): void
    {
        $app = config('App');
        $this->request = new IncomingRequest($app, new SiteURI($app), null, new UserAgent());
        $this->request->setMethod($method);
        $this->request->setGlobal('get', $method === 'GET' ? $input : []);
        $this->request->setGlobal('post', $method === 'POST' ? $input : []);
        $this->response = new Response($app);
    }

    public function page(string $endpoint, string $method, array $input): array
    {
        $this->prepareRequest($method, $input);
        return json_decode($this->$endpoint()->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function view(string $name, array $data = [], array $options = []): string
    {
        checkTable(in_array($name, ['inventory/show', 'inventory/expired'], true), 'Unexpected inventory template');
        helper('navigation');
        $renderer = new class(config('View'), APPPATH . 'Views') extends View {
            public function extend(string $layout) {} // Render the detail content without the signed-in shell.
        };
        $renderer->setData($data)->render($name);
        return $renderer->renderSection('content');
    }

    public function detail(int $id, array $input = []): DOMXPath
    {
        $this->prepareRequest('GET', $input);
        $doc = new DOMDocument();
        $doc->loadHTML('<meta charset="utf-8">' . $this->show($id), LIBXML_NOERROR | LIBXML_NONET);
        return new DOMXPath($doc);
    }

    public function expiryList(string $scope, array $input = []): DOMXPath
    {
        $this->prepareRequest('GET', ['scope'=>$scope] + $input);
        $doc = new DOMDocument();
        $doc->loadHTML('<meta charset="utf-8">' . $this->expired(), LIBXML_NOERROR | LIBXML_NONET);
        return new DOMXPath($doc);
    }
};

foreach (['getInventoryData' => 5, 'getLowStockData' => 4, 'getUsageHistoryData' => 8] as $endpoint => $total) {
    $usage = $endpoint === 'getUsageHistoryData';
    foreach (['asc' => [3,1,2], 'desc' => [2,1,3]] as $direction => $ids) {
        foreach ([0,2,4] as $start) {
            $input = ['draw' => '7', 'start' => $start, 'length' => 2, 'search' => ['value' => '0'],
                'order' => [['column' => 2, 'dir' => $direction]]];
            $page = $controller->page($endpoint, 'GET', $input);
            $case = "$endpoint $direction offset $start";
            checkTable($page === $controller->page($endpoint, 'POST', $input), "$case method parity");
            checkTable([$page['draw'], $page['recordsTotal'], $page['recordsFiltered']] === [7,$total,3], "$case counts " . json_encode(array_diff_key($page, ['data'=>1])));
            $expected = array_slice($ids, $start, 2);
            if ($usage) $expected = array_map(fn ($id) => "Item$id", $expected);
            checkTable(array_column($page['data'], $usage ? 3 : 0) === $expected, "$case order");
        }
    }
    $rows = $controller->page($endpoint, 'GET', ['length' => 20, 'order' => [['column'=>0,'dir'=>'asc']]])['data'];
    checkTable(count($rows) === $total && !preg_match('/Foreign|Hidden|Deleted/', json_encode($rows)), "$endpoint isolation");
    if ($usage) {
        checkTable($rows[0][1] === 'B Local' && $rows[0][2] === 'Local0 T', 'Valid treatment and patient');
        foreach (array_slice($rows, 3) as $row) checkTable($row[1] === '—', 'Broken link retained without patient');
    } elseif ($endpoint === 'getLowStockData') {
        checkTable(str_contains($rows[0][6], 'LocalSKU') && str_contains($rows[0][6], '>Local<'), 'Preferred supplier');
    }
}

// Simulate a receipt and a depletion committing between the page and batch reads.
$db->query('UPDATE inventory SET quantity=0 WHERE id=1');
$db->query("INSERT INTO inventory_stock_movements (id,clinic_id,inventory_id,batch_id,movement_type,
    reference_type,reference_id,quantity_before,quantity_change,quantity_after) VALUES
    (1,1,2,12,'receive_stock','inventory_receive',2,0,1,1),
    (2,1,3,13,'receive_stock','inventory_receive',3,0,1,1)");
$db->query("INSERT INTO inventory_batches (id,clinic_id,inventory_id,expiry_date,received_qty,remaining_qty,source_movement_id) VALUES
    (12,1,2,'2029-01-02',1,1,1),(13,1,3,'2029-01-03',1,1,2)");
$controller->useInventoryModel(new class($db) extends InventoryModel {
    public function getInventoryByClinic($clinicId, ...$args)
    {
        $rows = parent::getInventoryByClinic($clinicId, ...$args);
        $this->db->query('UPDATE inventory SET quantity=1 WHERE id=1');
        $this->db->query('UPDATE inventory SET quantity=0 WHERE id=2');
        $this->db->query("INSERT INTO inventory_stock_movements (id,clinic_id,inventory_id,batch_id,movement_type,
            reference_type,reference_id,quantity_before,quantity_change,quantity_after) VALUES
            (3,1,1,11,'receive_stock','inventory_receive',1,0,1,1),
            (4,1,2,12,'manual_adjust_out','inventory_adjustment',2,1,-1,0)");
        $this->db->query("INSERT INTO inventory_batches (id,clinic_id,inventory_id,expiry_date,received_qty,remaining_qty,
            source_movement_id) VALUES (11,1,1,'2029-01-01',1,1,3)");
        $this->db->query('UPDATE inventory_batches SET remaining_qty=0 WHERE id=12');
        return $rows;
    }
});
$page = $controller->page('getInventoryData', 'POST', ['length'=>3]);
checkTable(array_column($page['data'], 3) === ['0 pieces','1 pieces','1 pieces'], 'Original catalogue quantities');
foreach ([1,2] as $item) {
    checkTable($page['batch_dates'][$item] === ['stock_changed'=>true], 'Suppress conflicting batch dates for item '.$item);
}
checkTable($page['batch_dates'][3]['batch_expiry'] === '2029-01-03', 'Keep unrelated confirmed dates');
$controller->useInventoryModel(new InventoryModel($db));
$fresh = $controller->page('getInventoryData', 'GET', ['length'=>3]);
checkTable(array_column($fresh['data'], 3) === ['1 pieces','0 pieces','1 pieces']
    && $fresh['batch_dates'][1]['batch_expiry'] === '2029-01-01'
    && $fresh['batch_dates'][2]['batch_expiry'] === null && $fresh['batch_dates'][2]['review_expiry'] === null,
    'Refresh restores the matching receipt and hides the depleted date');

Time::setTestNow('2029-01-04 12:00:00');
foreach (['en', 'ar'] as $locale) {
    service('language')->setLocale($locale);
    $labels = require APPPATH . "Language/$locale/Inventory.php";
    $db->transBegin();
    $db->query("UPDATE inventory SET expiry_date='2028-12-31', category='supplies', unit='pieces'");
    $db->query("UPDATE inventory SET status='inactive' WHERE id=1");
    $db->query("UPDATE inventory_batches SET expiry_date='2030-01-01' WHERE id=13");
    $db->query("UPDATE inventory SET quantity=0 WHERE id=4");
    $data = $controller->page('getInventoryData', 'GET', ['length'=>10]);
    checkTable($data['expiry_alerts'] === [6=>['expiry_date'=>'expiredLabel']]
        && $data['batch_dates'][1]['batch_expiry'] === '2029-01-01'
        && $data['batch_dates'][3]['batch_expiry'] === '2030-01-01',
        "$locale only active unbatched stock warns on the old date when dated lots fully cover the other stock");
    foreach ([1,2,3,4] as $id) {
        $record = $controller->detail($id);
        checkTable(!$record->evaluate('boolean(//*[@class="record-expired-notice"])')
            && str_contains($record->evaluate('string(//body)'), '2028-12-31'), "$locale item $id retains the date without an alert");
    }
    $active = $controller->expiryList('expired');
    $history = $controller->expiryList('history');
    checkTable($active->evaluate('count(//tbody/tr)') === 1.0
        && $active->evaluate('string(//tbody/tr/td/a/strong)') === 'Full'
        && $history->evaluate('count(//tbody/tr)') === 5.0
        && str_contains($history->evaluate('string(//tbody)'), $labels['depletedBatchExpiry'])
        && str_contains($history->evaluate('string(//tbody)'), $labels['statusInactive'])
        && !str_contains($history->evaluate('string(//tbody)'), 'Foreign')
        && str_contains(urldecode($history->evaluate('string(//tbody/tr/td/a/@href)')), 'return_to=inventory/expired?scope=history'),
        "$locale separate history preserves inactive and depleted dates, clinic scope and the return link");
    $db->query("UPDATE inventory SET quantity=2 WHERE id=3");
    $review = $controller->expiryList('review');
    $data = $controller->page('getInventoryData', 'GET', ['length'=>10]);
    checkTable($review->evaluate('count(//tbody/tr)') === 1.0
        && $review->evaluate('string(//tbody/tr/td/a/strong)') === 'C0'
        && str_contains($review->evaluate('string(//tbody)'), $labels['itemExpiryReview'])
        && $data['expiry_alerts'][3] === ['expiry_date'=>'itemExpiryReview']
        && str_contains($controller->detail(3)->evaluate('string(//body)'), $labels['itemExpiryReview']),
        "$locale unresolved coverage puts the old date in review across the queue, catalogue and detail");
    $db->transRollback();
    $db->transBegin();
    // Add two loose units between show()'s item and batch reads. The confirmed lot still holds one.
    $controller->useInventoryModel(new class($db) extends InventoryModel {
        public function first()
        {
            $item = parent::first();
            $this->db->query('UPDATE inventory SET quantity=3 WHERE id=3');
            $this->db->query("INSERT INTO inventory_stock_movements (clinic_id,inventory_id,movement_type,
                reference_type,reference_id,quantity_before,quantity_change,quantity_after)
                VALUES (1,3,'manual_adjust_in','inventory_adjustment',3,1,2,3)");
            return $item;
        }
    });
    $stale = $controller->detail(3);
    $stock = "//span[.='{$labels['recordedStock']}']/following-sibling::strong";
    checkTable($stale->evaluate("string($stock)") === '1 ' . $labels['unitPieces']
        && $stale->evaluate('normalize-space(//*[@role="alert"])') === $labels['batchStockChanged'],
        "$locale detail warns when the item and batch reads disagree");
    $batchPanel = '//section[@id="batches"]';
    checkTable(str_contains($stale->evaluate("string($batchPanel)"), $labels['batchStockChanged'])
        && !str_contains($stale->evaluate("string($batchPanel)"), $labels['noBatchesYet'])
        && !$stale->evaluate("boolean($batchPanel//table)")
        && !str_contains($stale->evaluate('string(//body)'), '2029-01-03')
        && !str_contains($stale->evaluate('string(//body)'), $labels['unallocatedQty']),
        "$locale stale detail withholds batch balances, allocation and expiry");

    $controller->useInventoryModel(new InventoryModel($db));
    $current = $controller->detail(3);
    $remaining = "$batchPanel//td[@data-label='{$labels['remainingQty']}']";
    $expiry = "$batchPanel//td[@data-label='{$labels['expiry']}']/small";
    $notice = '//p[bdi="2029-01-03"]';
    $loose = "//p[contains(.,'{$labels['unallocatedQty']}')]/strong";
    checkTable($current->evaluate("string($stock)") === '3 ' . $labels['unitPieces']
        && $current->evaluate("string($loose)") === '2 ' . $labels['unitPieces']
        && $current->evaluate("normalize-space($remaining)") === '1'
        && $current->evaluate("string($expiry)") === $labels['batchExpired']
        && str_contains($current->evaluate("string($notice)"), $labels['batchExpired'])
        && !str_contains($current->evaluate('string(//body)'), $labels['batchStockChanged']),
        "$locale refresh restores the confirmed balance and expiry");

    // A historical count edit without a movement leaves the same receipt uncertain even after refresh.
    $db->query('UPDATE inventory SET quantity=2 WHERE id=3');
    $unknown = $controller->detail(3);
    checkTable($unknown->evaluate("normalize-space($remaining)") === $labels['unknownBalance']
        && $unknown->evaluate("string($expiry)") === $labels['batchReview']
        && str_contains($unknown->evaluate("string($notice)"), $labels['batchReviewDate'])
        && !str_contains($unknown->evaluate('string(//body)'), $labels['batchStockChanged'])
        && !str_contains($unknown->evaluate('string(//body)'), $labels['batchExpired']),
        "$locale unknown balance calls for review without confirming expired stock");
    $db->transRollback();
}

// Tied names span pages. Each item has a known expired lot and an unresolved one.
$db->query("WITH RECURSIVE ids(id) AS (SELECT 101 UNION ALL SELECT id+1 FROM ids WHERE id < 205)
    INSERT INTO inventory (id,clinic_id,item_name,category,quantity,min_quantity,unit,unit_price,description,supplier)
    SELECT id,1,'Equal','equipment',3,1,'boxes',1234.50,'Batch 0', 'مورد محلي' FROM ids");
$db->query("INSERT INTO inventory_stock_movements (id,clinic_id,inventory_id,batch_id,movement_type,
    reference_type,reference_id,quantity_before,quantity_change,quantity_after)
    SELECT id,1,id,id,'receive_stock','inventory_receive',id,0,3,3 FROM inventory WHERE id >= 101");
$db->query("INSERT INTO inventory_batches (id,clinic_id,inventory_id,expiry_date,received_qty,remaining_qty,source_movement_id)
    SELECT id,1,id,'2028-03-07',3,2,id FROM inventory WHERE id >= 101");
$db->query("INSERT INTO inventory_batches (clinic_id,inventory_id,expiry_date,received_qty,remaining_qty)
    SELECT 1,id,'2028-04-08',1,1 FROM inventory WHERE id >= 101");
$db->query("UPDATE inventory SET description='Gloves (M) · Literal %_Zero' WHERE id=205");
$db->query("UPDATE inventory SET category='supplies',unit='pieces',status='inactive',expiry_date='2028-03-01' WHERE id=4");
$db->query("UPDATE inventory SET expiry_date='2028-03-01' WHERE clinic_id=2");
$db->query("UPDATE inventory SET category='supplies',unit='pieces' WHERE id<101");
$db->query("INSERT INTO inventory_batches (clinic_id,inventory_id,expiry_date,received_qty,remaining_qty)
    VALUES (2,6,'2028-01-01',1,1)");
$rowIds = static function (DOMXPath $list): array {
    $ids = [];
    foreach ($list->query('//tbody/tr/td/a[@data-record-link]/@href') as $link) {
        $ids[] = (int) basename(parse_url($link->value, PHP_URL_PATH));
    }
    return $ids;
};
foreach (['en','ar'] as $locale) {
    service('language')->setLocale($locale);
    $labels = require APPPATH . "Language/$locale/Inventory.php";
    $stats = $controller->page('getInventoryStats', 'GET', []);
    checkTable([$stats['expired_items'], $stats['batch_review_items']] === [107,105],
        "$locale count the overlapping lots once per queue");
    foreach (['expired','review','history'] as $scope) {
        $first = $controller->expiryList($scope, ['size'=>'5000', 'clinic_id'=>2]);
        checkTable(count($rowIds($first)) === 100 && $first->evaluate('string(//select[@name="size"]/option[@selected])') === '100'
            && !$first->evaluate('boolean(//a[@rel="prev"])') && $first->evaluate('boolean(//a[@rel="next"])'),
            "$locale $scope caps the first page at 100");
        $tail = $controller->expiryList($scope, ['page'=>(string) PHP_INT_MAX]);
        $expected = match ($scope) {
            'expired'=>[1,3,...range(101,205)],
            'review'=>range(101,205),
            'history'=>[1,3,...range(101,205),2,4],
        };
        checkTable([...$rowIds($first), ...$rowIds($tail)] === $expected
            && str_contains($tail->evaluate('string(//footer)'), (string) count($expected)),
            "$locale $scope clamps stale pages, retains ordering and excludes foreign lots");
        $filters = ['search'=>'مورد محلي','page'=>'11','size'=>'10'];
        $last = $controller->expiryList($scope, $filters);
        checkTable($rowIds($last) === range(201,205)
            && $last->evaluate('string(//select[@name="size"]/option[@selected])') === '10'
            && !$last->evaluate('boolean(//a[@rel="next"])')
            && str_contains($last->evaluate('string(//footer)'), '105')
            && $last->evaluate('boolean(//*[@data-records-print])'),
            "$locale $scope includes the last match and the filtered count");
        parse_str(parse_url($last->evaluate('string(//a[@rel="prev"]/@href)'), PHP_URL_QUERY), $back);
        checkTable($back['scope'] === $scope && $back['search'] === $filters['search']
            && $rowIds($controller->expiryList($scope, $back)) === range(191,200), "$locale $scope previous page");
        parse_str(parse_url($last->evaluate('string(//a[@data-record-link]/@href)'), PHP_URL_QUERY), $detail);
        $return = $controller->detail(201, $detail)->evaluate('string(//header//a/@href)');
        parse_str(parse_url($return, PHP_URL_QUERY) ?? '', $query);
        checkTable(str_ends_with(parse_url($return, PHP_URL_PATH), '/inventory/expired')
            && $query == ['scope'=>$scope] + $filters, "$locale $scope detail returns to the filtered page");
        foreach (['bATch 0','%_','Gloves (M) · Literal', $labels['categoryEquipment'], $labels['unitBoxes'], '1,234.50 ₪',
            '2028-04-08', $labels[$scope === 'history' ? 'batchReviewDate' : 'batchReview']] as $term) {
            $list = $controller->expiryList($scope, ['search'=>$term,'size'=>10]);
            checkTable(in_array(in_array($term, ['%_', 'Gloves (M) · Literal'], true) ? 205 : 101, $rowIds($list), true)
                && ($term !== '%_' || $rowIds($list) === [205]), "$locale $scope literal search for $term");
            $url = $list->evaluate('string(//a[@data-record-link]/@href)');
            parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $detail);
            $backLink = $controller->detail($rowIds($list)[0], $detail)->evaluate('string(//header//a/@href)');
            parse_str(parse_url($backLink, PHP_URL_QUERY) ?? '', $restored);
            checkTable(($restored['search'] ?? null) === $term, "$locale $scope detail restores punctuation in $term");
        }
        $none = $controller->expiryList($scope, ['search'=>'Foreign0']);
        checkTable(!$rowIds($none) && $none->evaluate('boolean(//*[@data-records-print and @disabled])')
            && $none->evaluate('string(//*[@role="status"])') === $labels['zeroRecords'], "$locale $scope clinic search boundary");
    }
    $inactive = $controller->expiryList('history', ['search'=>$labels['statusInactive']]);
    checkTable($rowIds($inactive) === [4], "$locale localized status finds history only");
    foreach (['m/d/Y'=>'03/07/2028', 'd/m/Y'=>'07/03/2028'] as $format=>$date) {
        settings()->format = $format;
        $term = $labels['batchExpired'].' · '.$date;
        $list = $controller->expiryList('expired', ['search'=>$term,'size'=>25]);
        checkTable($rowIds($list) === range(101,125) && str_contains($list->evaluate('string(//tbody)'), $term)
            && str_contains(urldecode($list->evaluate('string(//a[@data-record-link]/@href)')), rawurlencode($term)),
            "$locale $format search and return use the visible date");
    }
    settings()->format = 'Y-m-d';
}
echo "Inventory table parity passed\n";
