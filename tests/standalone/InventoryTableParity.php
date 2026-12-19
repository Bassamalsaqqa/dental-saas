<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\InventoryModel;
use App\Models\InventoryUsageModel;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use Config\Database;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__, 2) . '/system/Test/bootstrap.php';

// Process-local helpers keep permissions and date preferences off the application database.
function has_permission(string $module, string $action): bool { return false; }
function formatDate(string $date): string { return $date; }

function checkTable(bool $ok, string $message): void
{
    if (!$ok) throw new \RuntimeException($message);
}

$db = Database::connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBDebug' => true], false);
checkTable($db->DBDriver === 'SQLite3' && $db->database === ':memory:', 'Memory database required');
foreach ([
    'inventory' => 'id INTEGER PRIMARY KEY, clinic_id, item_name, category, supplier, description, quantity, min_quantity, unit, expiry_date',
    'inventory_supplier_links' => 'clinic_id, inventory_id, supplier_id, is_preferred, supplier_sku, pack_size_label',
    'suppliers' => 'id, clinic_id, name, phone, email, whatsapp',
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
        $this->inventoryModel = new InventoryModel($db);
        $this->usageModel = new InventoryUsageModel($db);
    }

    public function page(string $endpoint, string $method, array $input): array
    {
        $app = config('App');
        $this->request = new IncomingRequest($app, new SiteURI($app), null, new UserAgent());
        $this->request->setMethod($method);
        $this->request->setGlobal('get', $method === 'GET' ? $input : []);
        $this->request->setGlobal('post', $method === 'POST' ? $input : []);
        $this->response = new Response($app);
        return json_decode($this->$endpoint()->getBody(), true, 512, JSON_THROW_ON_ERROR);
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
echo "Inventory table parity passed\n";
