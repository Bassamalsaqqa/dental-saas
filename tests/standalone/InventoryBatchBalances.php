<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InventoryBatchModel;
use App\Models\InventoryStockMovementModel;

if (PHP_SAPI !== 'cli') exit(2);
require dirname(__DIR__, 2) . '/system/Test/bootstrap.php';
restore_exception_handler(); // An uncaught assertion must fail the CLI process.

// Exercise the real stock writers without a server. SQLite cannot check MariaDB lock semantics.
final class BatchResult extends \CodeIgniter\Database\SQLite3\Result {}
final class BatchBuilder extends \CodeIgniter\Database\SQLite3\Builder {}
final class BatchConnection extends \CodeIgniter\Database\SQLite3\Connection
{
    public function query(string $sql, $binds = null, bool $setEscapeFlags = true, string $queryClass = '')
    {
        return parent::query(preg_replace('/\s+FOR UPDATE(?: NOWAIT)?\b/i', '', $sql), $binds, $setEscapeFlags, $queryClass);
    }
}

function settings(): object
{
    return new class {
        public function get(string $key): int
        {
            expectBatch($key === 'finance_auto_post_inventory_cogs', 'Unexpected setting');
            return 0;
        }
    };
}

function expectBatch(bool $ok, string $message): void
{
    if (!$ok) throw new \RuntimeException($message);
}

$db = new BatchConnection(['database'=>':memory:', 'DBDebug'=>true]);
expectBatch($db->DBDriver === 'SQLite3' && $db->database === ':memory:', 'Memory database required');
session()->set(['active_clinic_id'=>1, 'user_id'=>7]);
foreach ([
    'clinics' => 'id INTEGER PRIMARY KEY',
    'inventory' => "id INTEGER PRIMARY KEY, clinic_id INTEGER, quantity INTEGER, item_name DEFAULT 'Item',
        status DEFAULT 'active', unit_price DEFAULT 4.25, min_quantity DEFAULT 1, expiry_date, updated_at",
    'inventory_batches' => 'id INTEGER PRIMARY KEY, clinic_id INTEGER, inventory_id INTEGER, lot_number, expiry_date,
        received_qty INTEGER, remaining_qty INTEGER, source_movement_id INTEGER, created_at, updated_at',
    'inventory_stock_movements' => 'id INTEGER PRIMARY KEY, clinic_id INTEGER, inventory_id INTEGER, batch_id INTEGER,
        movement_type, quantity_change INTEGER, quantity_before INTEGER, quantity_after INTEGER, unit_cost, total_cost,
        reference_type, reference_id INTEGER, notes, created_by, created_at, updated_at',
    'inventory_usage' => 'id INTEGER PRIMARY KEY, clinic_id, treatment_id, usage_date, items_used, total_cost, notes,
        recorded_by, created_at, updated_at',
    'users' => 'id INTEGER PRIMARY KEY, first_name, last_name',
] as $table=>$columns) {
    $db->query("CREATE TABLE $table ($columns)");
}
$db->query('INSERT INTO clinics VALUES (1),(2)');
$db->query('INSERT INTO inventory (id, clinic_id, quantity) VALUES (1,1,6),(2,1,8),(3,2,4),(4,1,6),(5,1,2)');
$db->query("INSERT INTO inventory_stock_movements
    (id,clinic_id,inventory_id,batch_id,movement_type,reference_type,reference_id,quantity_change,quantity_before,quantity_after)
    VALUES (1,1,1,11,'receive_stock','inventory_receive',1,6,0,6),
           (2,1,2,12,'receive_stock','inventory_receive',2,3,0,3),
           (3,1,2,13,'receive_stock','inventory_receive',2,5,3,8),
           (4,2,3,14,'receive_stock','inventory_receive',3,4,0,4),
           (5,1,4,15,'receive_stock','inventory_receive',4,4,2,6),
           (6,1,5,16,'receive_stock','inventory_receive',5,5,0,5),
           (7,1,5,NULL,'usage_consume','inventory_usage',50,-3,5,2)");
$db->query("INSERT INTO inventory_batches
    (id,clinic_id,inventory_id,lot_number,expiry_date,received_qty,remaining_qty,source_movement_id)
    VALUES (11,1,1,'Sole','2030-01-07',6,6,1),
           (12,1,2,'First','2030-01-05',3,3,2),
           (13,1,2,'Second','2030-01-06',5,5,3),
           (14,2,3,'Foreign','2030-01-01',4,4,4),
           (15,1,4,'Mixed',NULL,4,4,5),
           (16,1,5,'Legacy','2030-01-08',5,5,6)");

$stock = new InventoryStockService($db);
$usage = new InventoryUsageService($db);
$batches = new InventoryBatchModel($db);
$firstPage = $batches->getByInventory(1, 2, 1);
$nextPage = $batches->getByInventory(1, 2, 1, 1);
expectBatch((int)$firstPage[0]['batch_count'] === 2 && (int)$firstPage[0]['balance_qty'] === 3
    && (int)$nextPage[0]['balance_qty'] === 5 && (int)$nextPage[0]['unallocated_qty'] === 0
    && $nextPage[0]['batch_expiry'] === '2030-01-05', 'Balances and dates cover lots on other pages');
try {
    $batches->expiryReview(2, '2030-01-09');
    throw new \RuntimeException('Foreign clinic summary allowed');
} catch (\CodeIgniter\Exceptions\PageNotFoundException) {
    // Same concealment as other tenant-scoped reads.
}
$stored = fn(int $id) => $db->table('inventory_batches')->where('id', $id)->get()->getRowArray();
$latest = fn() => $db->table('inventory_stock_movements')->orderBy('id','DESC')->get()->getRowArray();
$receipt = $stored(11);
$usageInput = ['usage_date'=>'2030-01-07', 'items'=>[['item_id'=>1,'quantity'=>1],['item_id'=>1,'quantity'=>2]]];
$result = $usage->record(1, $usageInput, 7);
expectBatch($result['success'] && $result['total_cost'] === 12.75, 'Usage and item cost');
expectBatch((int)$latest()['batch_id'] === 11 && (int)$stored(11)['remaining_qty'] === 3, 'Sole lot did not follow usage');
expectBatch($stock->adjust(1, 1, 1, 'subtract', 'Count', 7) === 2 && (int)$stored(11)['remaining_qty'] === 2,
    'Adjustment should follow the same lot');
expectBatch((int)$latest()['batch_id'] === 11 && (int)$latest()['quantity_change'] === -1, 'Linked adjustment');
$db->transBegin();
$deficit = $usage->record(1, $usageInput, 7);
expectBatch($deficit['success'] && $deficit['shortage'] && (int)$stored(11)['remaining_qty'] === 0
    && $latest()['batch_id'] === null && (int)$latest()['quantity_after'] < 0, 'Unassigned shortage');
$db->transRollback();
$single = ['usage_date'=>'2030-01-07', 'items'=>[['item_id'=>1,'quantity'=>1]]];
$before = $latest();
$failed = $usage->record(1, $single, 7, [], static fn()=>false);
expectBatch(!$failed['success'] && $latest() === $before && (int)$stored(11)['remaining_qty'] === 2, 'Audit rollback');
$db->transBegin();
expectBatch($usage->record(1, $single, 7)['success'] && (int)$stored(11)['remaining_qty'] === 1, 'Caller transaction');
$db->transRollback();
expectBatch($latest() === $before && (int)$stored(11)['remaining_qty'] === 2, 'Caller rollback');
expectBatch(!$usage->record(1, ['usage_date'=>'2030-01-07', 'items'=>[['item_id'=>3,'quantity'=>1]]], 7)['success'],
    'Foreign usage blocked');
expectBatch($stock->adjust(1, 2, 2, 'subtract', 'Count', 7) === 6 && $latest()['batch_id'] === null,
    'Mixed lots cannot be assigned by date');
expectBatch($stock->adjust(1, 4, 2, 'subtract', 'Count', 7) === 4 && $latest()['batch_id'] === null,
    'Starting with loose stock is ambiguous even when totals later match');
expectBatch((int)$stored(14)['remaining_qty'] === 4, 'Clinic isolation');

$rows = fn(int $id) => $batches->getByInventory(1, $id);
expectBatch((int)$rows(1)[0]['balance_qty'] === 2 && (int)$rows(1)[0]['unallocated_qty'] === 0, 'Known balance');
expectBatch(array_column($rows(2), 'balance_qty') === [null,null] && (int)$rows(2)[0]['unallocated_qty'] === 6,
    'Mixed stock cannot show receipt amounts as left');
expectBatch($rows(4)[0]['balance_qty'] === null && (int)$rows(4)[0]['unallocated_qty'] === 4, 'Loose stock');
expectBatch((int)$rows(5)[0]['balance_qty'] === 2 && (int)$stored(16)['remaining_qty'] === 5,
    'Sole historic lot can be reconciled without replacing the receipt');

$counts = fn(string $day) => $batches->expiryReview(1, $day, true);
$queue = fn(string $day, string $scope) => array_map('intval',
    array_column($batches->expiryReview(1, $day, false, $scope), 'id'));
expectBatch($counts('2030-01-07') === ['expired_items'=>0,'batch_review_items'=>1], 'Date equal to clinic day');
expectBatch($counts('2030-01-08') === ['expired_items'=>1,'batch_review_items'=>1], 'Clinic midnight');
expectBatch($counts('2030-01-09') === ['expired_items'=>2,'batch_review_items'=>1], 'Legacy balance has expiry');
$dates = $batches->expiryByItem(1, [1,2,3,4]);
expectBatch(count($dates) === 3 && $dates[1]['batch_expiry'] === '2030-01-07'
    && (int)$dates[4]['dated_qty'] === 0
    && $dates[2]['review_expiry'] === '2030-01-05' && $dates[2]['batch_expiry'] === null, 'Catalogue scope and state');
expectBatch($batches->getByInventory(1, 3) === [], 'Foreign detail concealed');
$db->query("UPDATE inventory SET expiry_date='2030-01-01' WHERE id=1");
$db->query("UPDATE inventory SET status='inactive' WHERE id=2");
expectBatch($counts('2030-01-08') === ['expired_items'=>1,'batch_review_items'=>0], 'Item and lot counted once, active only');
expectBatch($queue('2030-01-08', 'expired') === [1] && $queue('2030-01-08', 'review') === []
    && $queue('2030-01-08', 'history') === [1,2], 'Inactive review belongs only to history');
$db->query("UPDATE inventory SET expiry_date=NULL, status='active' WHERE id IN (1,2)");
$stock->adjust(1, 1, 2, 'add', 'Count', 7);
expectBatch($latest()['batch_id'] === null && (int)$rows(1)[0]['unallocated_qty'] === 2
    && (int)$rows(1)[0]['balance_qty'] === 2, 'An addition does not reverse or refill a batch');
$stock->adjust(1, 1, 2, 'subtract', 'Count', 7);
expectBatch($latest()['batch_id'] === null && $rows(1)[0]['balance_qty'] === null, 'Matching totals do not restore certainty');
$stock->adjust(1, 2, 2, 'add', 'Count', 7);
expectBatch((int)$rows(2)[0]['unallocated_qty'] === 8 && array_column($rows(2),'balance_qty') === [null,null],
    'An addition does not erase an earlier unassigned withdrawal');
$stock->adjust(1, 2, 8, 'subtract', 'Count', 7);
expectBatch((int)$stored(12)['remaining_qty'] === 0 && (int)$stored(13)['remaining_qty'] === 0
    && $latest()['batch_id'] === null, 'Zero stock exhausts every lot without splitting the ledger entry');
expectBatch($queue('2030-01-07', 'review') === [] && $queue('2030-01-07', 'history') === [2],
    'An exhausted batch with no item date remains in history');
$stock->adjust(1, 2, 2, 'add', 'Count', 7);
expectBatch((int)$rows(2)[0]['unallocated_qty'] === 2 && !isset($batches->expiryByItem(1, [2])[2]['review_expiry']),
    'Replenishment does not resurrect depleted stock');
expectBatch((int)$stored(11)['received_qty'] === 6 && $receipt['source_movement_id'] === $stored(11)['source_movement_id'],
    'Original receipt intact');

$db->query("INSERT INTO inventory_batches (id,clinic_id,inventory_id,lot_number,expiry_date,received_qty,remaining_qty,
    source_movement_id) VALUES (17,1,4,'Broken','2029-01-01',4,4,4)");
expectBatch($rows(4)[0]['balance_qty'] === null, 'Foreign source cannot establish a balance');
$db->query("INSERT INTO inventory_stock_movements (clinic_id,inventory_id,batch_id,movement_type,quantity_before,
    quantity_change,quantity_after) VALUES (1,4,11,'manual_adjust_out',5,-1,4)");
$ledger = new InventoryStockMovementModel($db);
expectBatch($ledger->getRecentByInventory(1,4,1)[0]['batch_lot_number'] === null, 'Other item lot concealed');
$db->query("INSERT INTO inventory_stock_movements
    (id,clinic_id,inventory_id,batch_id,movement_type,reference_type,reference_id,quantity_change,quantity_before,quantity_after)
    VALUES (99,1,1,19,'receive_stock','inventory_receive',1,3,2,5)");
$db->query("INSERT INTO inventory_batches (id,clinic_id,inventory_id,lot_number,expiry_date,received_qty,remaining_qty,
    source_movement_id) VALUES (19,1,1,'New','2030-02-01',3,3,99)");
$db->query('UPDATE inventory SET quantity=5 WHERE id=1');
expectBatch((int)$rows(1)[0]['unallocated_qty'] === 2 && (int)$rows(1)[1]['balance_qty'] === 3
    && $rows(1)[0]['balance_qty'] === null && $rows(1)[0]['review_expiry'] === '2030-01-07',
    'A new receipt can be known even when earlier lots are unresolved');

// The old editor could change the count without recording a movement. A later addition can hide that loss.
$prior = $counts('2029-01-05');
$db->query('INSERT INTO inventory (id, clinic_id, quantity) VALUES (6,1,70),(7,1,90),(8,1,110),(9,1,110)');
$db->query("INSERT INTO inventory_stock_movements
    (id,clinic_id,inventory_id,batch_id,movement_type,reference_type,reference_id,quantity_change,quantity_before,quantity_after)
    VALUES (100,1,6,20,'receive_stock','inventory_receive',6,100,0,100),
           (101,1,7,21,'receive_stock','inventory_receive',7,100,0,100),
           (102,1,7,NULL,'usage_consume','inventory_usage',51,-30,100,70),
           (103,1,7,22,'receive_stock','inventory_receive',7,20,70,90),
           (104,1,8,23,'receive_stock','inventory_receive',8,100,0,100),
           (105,1,9,24,'receive_stock','inventory_receive',9,100,0,100),
           (106,1,9,NULL,'manual_adjust_in','inventory_adjustment',9,20,100,110)");
$db->query("INSERT INTO inventory_batches
    (id,clinic_id,inventory_id,lot_number,expiry_date,received_qty,remaining_qty,source_movement_id)
    VALUES (20,1,6,'Gap','2029-01-01',100,100,100),
           (21,1,7,'Old','2029-01-02',100,100,101),
           (22,1,7,'New','2031-01-01',20,20,103),
           (23,1,8,'Changed','2029-01-03',100,100,104),
           (24,1,9,'Bad delta','2029-01-04',100,100,105)");
$stock->adjust(1, 6, 30, 'add', 'Loose', 7);
$gap = $rows(6)[0];
expectBatch($gap['balance_qty'] === null && (int)$gap['unallocated_qty'] === 100
    && $gap['batch_expiry'] === null && $gap['review_expiry'] === '2029-01-01',
    'Restoring the total after an unrecorded edit cannot restore the lot');
expectBatch($rows(8)[0]['balance_qty'] === null, 'Final movement must agree with item stock even with a surplus');
expectBatch($rows(9)[0]['balance_qty'] === null, 'Each movement must reconcile its before, delta and after');
$legacy = $rows(7);
expectBatch(array_map('intval', array_column($legacy, 'balance_qty')) === [70,20]
    && (int)$legacy[0]['unallocated_qty'] === 0 && (int)$stored(21)['remaining_qty'] === 100,
    'A later receipt preserves the sole source balance without rewriting the legacy lot');
$dates = $batches->expiryByItem(1, [6,7]);
expectBatch($dates[6]['batch_expiry'] === null && $dates[6]['review_expiry'] === '2029-01-01'
    && $dates[7]['batch_expiry'] === '2029-01-02' && $dates[7]['review_expiry'] === null,
    'Catalogue distinguishes the gap from the sole source withdrawal');
expectBatch($counts('2029-01-05') === ['expired_items'=>$prior['expired_items'] + 1,
    'batch_review_items'=>$prior['batch_review_items'] + 3], 'Only the reconciled legacy lot is confirmed expired');
$stock->adjust(1, 7, 1, 'subtract', 'Mixed', 7);
expectBatch($latest()['batch_id'] === null && array_column($rows(7), 'balance_qty') === [null,null]
    && (int)$rows(7)[0]['unallocated_qty'] === 89, 'Withdrawal after mixing makes both lots uncertain');
// A verified count of zero exhausts the old receipt even after an earlier ledger gap.
$db->query("INSERT INTO inventory_stock_movements
    (id,clinic_id,inventory_id,batch_id,movement_type,reference_type,reference_id,quantity_change,quantity_before,quantity_after)
    VALUES (120,1,8,NULL,'usage_consume','inventory_usage',52,-70,70,0),
           (121,1,8,25,'receive_stock','inventory_receive',8,5,0,5)");
$db->query("INSERT INTO inventory_batches
    (id,clinic_id,inventory_id,lot_number,expiry_date,received_qty,remaining_qty,source_movement_id)
    VALUES (25,1,8,'Replacement','2032-01-01',5,5,121)");
$db->query('UPDATE inventory SET quantity=5 WHERE id=8');
$restock = array_column($rows(8), 'balance_qty', 'id');
expectBatch($restock[23] === 0 && $restock[25] === 5 && $batches->expiryByItem(1, [8])[8]['review_expiry'] === null,
    'Restocking after depletion must not revive a review of the exhausted lot');

// One old item date, with and without reliable dated stock. Use a day before all lot dates.
$day = '2028-04-01';
$db->query("INSERT INTO inventory (id,clinic_id,quantity,status,expiry_date) VALUES
    (10,1,0,'active','2028-02-01'),(11,1,2,'inactive','2028-02-01'),(12,2,3,'active','2028-02-01'),
    (13,1,1,'active','2028-02-01'),(14,1,2,'active','2028-04-01')");
$db->query("UPDATE inventory SET expiry_date='2028-02-01' WHERE id IN (1,4,8)");
expectBatch($counts($day) === ['expired_items'=>1,'batch_review_items'=>2]
    && $queue($day, 'expired') === [13] && $queue($day, 'review') === [1,4],
    'Only positive active unbatched stock is confirmed by the item date. Partial or uncertain coverage needs review');
expectBatch($queue($day, 'history') === [1,4,8,13,10,11],
    'Past dates remain visible, including replacement lots, zero stock and inactive items, active stock first');
$db->query("UPDATE inventory SET status='active' WHERE id=11");
expectBatch($counts($day) === ['expired_items'=>2,'batch_review_items'=>2]
    && $queue($day, 'expired') === [11,13], 'Reactivation restores the warning without a date edit');
expectBatch($db->table('inventory')->where('id',8)->get()->getRow('expiry_date') === '2028-02-01'
    && $stored(23)['remaining_qty'] === 100 && $stored(25)['remaining_qty'] === 5, 'History remains untouched');

// An item may have both a known expired lot and an unresolved earlier one.
// Each count must match its own links and tags, even when the two sets overlap.
$items = $db->table('inventory')->where('clinic_id', 1)->orderBy('id')->get()->getResultArray();
$dates = $batches->expiryByItem(1, array_column($items, 'id'));
foreach ([$day, '2030-01-07', '2030-02-02'] as $date) {
    $expired = $review = [];
    foreach ($items as $item) {
        $id = (int) $item['id'];
        $tags = InventoryBatchModel::expiryAlerts($item + ($dates[$id] ?? []), $date);
        if (array_intersect($tags, ['expiredLabel','batchExpired'])) $expired[] = $id;
        if (array_intersect($tags, ['itemExpiryReview','batchReview'])) $review[] = $id;
    }
    expectBatch($queue($date, 'expired') === $expired && $queue($date, 'review') === $review
        && $counts($date) === ['expired_items'=>count($expired),'batch_review_items'=>count($review)],
        "Counts, click-through lists and tags must agree on $date");
}
expectBatch(in_array(1, $expired, true) && in_array(1, $review, true), 'Known and uncertain lots stay distinct');
echo "Inventory batch balances passed\n";
