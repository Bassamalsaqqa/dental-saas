<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Models\InventoryBatchModel;
use App\Models\InventoryStockMovementModel;
use App\Services\InventoryStockService;
use App\Services\InventoryUsageService;
use Scripts\TestDatabasePreflight;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2).'/scripts/TestDatabasePreflight.php';

/** Requires the owned synthetic schema and scripts/safe_test_runner.php. */
final class InventoryMovementLedgerTest extends \Tests\Support\PhaseBFixture
{

    protected function setUp(): void
    {
        $config = config('Database');
        if ($config->defaultGroup !== 'tests' || TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default)) {
            throw new \RuntimeException('Isolated test configuration required.');
        }
        $db = \Config\Database::connect('tests');
        if (TestDatabasePreflight::validateLiveConnection($db) || !$db->tableExists('_test_db_marker')
            || !TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']) {
            throw new \RuntimeException('Isolated test ownership required.');
        }
        parent::setUp();
        $this->db->transBegin();
    }

    public function testExpiryChangesAtClinicMidnight(): void
    {
        $permission = $this->db->table('permissions')->where(['module'=>'inventory', 'action'=>'view'])->get()->getRow('id');
        self::assertGreaterThan(0, (int) $permission);
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>$permission, 'granted'=>1]);
        $this->setting('timezone', 'Asia/Tokyo');
        $ids = [];
        foreach (['Inactive'=>'2030-01-01', 'Empty'=>'2030-01-01', 'Yesterday'=>'2030-01-06', 'Today'=>'2030-01-07', 'Unknown'=>null, 'ForeignSentinel'=>'2030-01-01'] as $name=>$expiry) {
            $this->db->table('inventory')->insert([
                'clinic_id'=>$name === 'ForeignSentinel' ? $this->otherClinic : $this->clinic,
                'item_name'=>'Expiry' . $name, 'category'=>'supplies', 'quantity'=>$name === 'Empty' ? 0 : 1,
                'expiry_date'=>$expiry, 'status'=>$name === 'Inactive' ? 'inactive' : 'active',
            ]);
            $ids[$name] = $this->db->insertID();
        }

        // Tokyo crosses midnight while UTC and the application fallback remain on January 7.
        foreach (['14:59:59'=>1, '15:00:00'=>2] as $utc=>$count) {
            \CodeIgniter\I18n\Time::setTestNow('2030-01-07 ' . $utc, 'UTC');
            $this->login();
            $stats = $this->get('/inventory/stats');
            $stats->assertStatus(200);
            self::assertSame($count, (int) json_decode($stats->getJSON(), true, 512, JSON_THROW_ON_ERROR)['expired_items']);
            $list = $this->get('/inventory/expired');
            $list->assertStatus(200);
            $list->assertSee('ExpiryYesterday');
            $list->assertDontSee('ExpiryInactive');
            $list->assertDontSee('ExpiryEmpty');
            $history = $this->get('/inventory/expired?scope=history');
            $history->assertSee('ExpiryInactive');
            $history->assertSee('ExpiryEmpty');
            $history->assertDontSee('ForeignSentinel');
            $catalogue = $this->get('/inventory/getInventoryData');
            $catalogue->assertStatus(200);
            $data = json_decode($catalogue->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($count === 1 ? '2030-01-07' : '2030-01-08', $data['clinic_today']);
            self::assertContains('ExpiryToday', array_column($data['data'], 1));
            self::assertCount($count, $data['expiry_alerts']);
            self::assertArrayNotHasKey($ids['Empty'], $data['expiry_alerts']);
            self::assertArrayNotHasKey($ids['Inactive'], $data['expiry_alerts']);
            $this->get('/inventory/' . $ids['Empty'])->assertDontSee('record-expired-notice');
            $list->assertDontSee('ExpiryUnknown');
            $list->assertDontSee('ForeignSentinel');
            $detail = $this->get('/inventory/' . $ids['Today']);
            $detail->assertStatus(200);
            if ($count === 1) {
                $list->assertDontSee('ExpiryToday');
                $detail->assertDontSee('record-expired-notice');
            } else {
                $list->assertSee('ExpiryToday');
                $detail->assertSee('record-expired-notice');
            }
        }
        $this->db->table('inventory')->where(['id'=>$ids['Inactive'], 'clinic_id'=>$this->clinic])->update(['status'=>'active']);
        $this->get('/inventory/expired')->assertSee('ExpiryInactive');
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([3, 0], [$stats['expired_items'], $stats['batch_review_items']]);
    }

    public function testReceiptsConsumptionAndMixedBatchReview(): void
    {
        foreach (['view', 'edit'] as $action) {
            $permission = $this->db->table('permissions')->where(['module'=>'inventory', 'action'=>$action])->get()->getRow('id');
            self::assertGreaterThan(0, (int) $permission);
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>$permission, 'granted'=>1]);
        }
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Batch fixture',
            'category'=>'supplies', 'quantity'=>0, 'unit_price'=>0, 'status'=>'active']);
        $item = (int) $this->db->insertID();
        $receive = function (string $lot, string $expiry = '2020-01-01') use ($item): int {
            $this->login();
            try {
                $response = $this->withBody(json_encode(['quantity'=>4, 'lot_number'=>$lot, 'batch_expiry_date'=>$expiry]))
                    ->withHeaders(['X-Requested-With'=>'XMLHttpRequest', 'X-CSRF-TOKEN'=>service('security')->getHash()])
                    ->post("/inventory/$item/receive");
                $response->assertOK();
                $data = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
                self::assertTrue($data['success']);
                return (int) $data['batch_id'];
            } finally {
                $this->withBody('')->withHeaders([]);
            }
        };
        $batchId = $receive('Only source');
        $stock = new InventoryStockService($this->db);
        $batches = new InventoryBatchModel($this->db);
        $rows = fn() => $batches->getByInventory($this->clinic, $item);
        $usage = (new InventoryUsageService($this->db))->record($this->clinic, [
            'usage_date'=>'2026-12-19', 'items'=>[['item_id'=>$item, 'quantity'=>2]],
        ], $this->actor);
        self::assertTrue($usage['success']);
        self::assertSame(2, (int) $rows()[0]['remaining_qty']);
        $history = (new InventoryStockMovementModel($this->db))->getLedgerByClinic($this->clinic, ['inventory_id'=>$item]);
        self::assertSame($batchId, (int) $history['rows'][0]['batch_id']);
        self::assertSame(1, $stock->adjust($this->clinic, $item, 1, 'subtract', 'Count', $this->actor));
        self::assertSame(1, (int) $rows()[0]['balance_qty']);
        $this->login();
        $this->get('/inventory/expired')->assertSee('Batch fixture');
        $this->get("/inventory/$item")->assertSee('Expired batch');
        $receive('Other source');
        self::assertSame(4, $stock->adjust($this->clinic, $item, 1, 'subtract', 'Count', $this->actor));
        self::assertSame([null, null], array_column($rows(), 'balance_qty'));
        self::assertSame(4, (int) $rows()[0]['unallocated_qty']);
        $this->login('ar');
        $this->get("/inventory/$item")->assertSee('غير معروفة');
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([0, 1], [$stats['expired_items'], $stats['batch_review_items']]);
        $this->get('/inventory/expired')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=review')->assertSee('Batch fixture');
        self::assertSame(0, $stock->adjust($this->clinic, $item, 4, 'subtract', 'Count', $this->actor));
        self::assertSame([0, 0], array_map('intval', array_column($rows(), 'remaining_qty')));
        $this->get('/inventory/expired')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=review')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=history')->assertSee('Batch fixture');

        $key = ['id'=>$item, 'clinic_id'=>$this->clinic];
        $this->db->table('inventory')->where($key)->update(['expiry_date'=>'2020-01-01']);
        $receive('Replacement', '2099-01-01');
        $this->get('/inventory/expired')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=review')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=history')->assertSee('Batch fixture');
        $this->get("/inventory/$item")->assertDontSee('record-expired-notice');
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([0, 0], [$stats['expired_items'], $stats['batch_review_items']]);
        self::assertSame('2020-01-01', $this->db->table('inventory')->where($key)->get()->getRow('expiry_date'));
        self::assertSame([4, 0, 0], array_map('intval', array_column($rows(), 'remaining_qty')));
        self::assertSame(5, $stock->adjust($this->clinic, $item, 1, 'add', 'Loose', $this->actor));
        $this->get('/inventory/expired?scope=review')->assertSee('Batch fixture');
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([0, 1], [$stats['expired_items'], $stats['batch_review_items']]);
    }

    public function testTiedPagesAndHistoricalOptionsAreClinicScoped(): void
    {
        $ledger = new InventoryStockMovementModel($this->db);
        foreach ([$this->clinic => 237, $this->otherClinic => 13] as $clinic => $count) {
            $items = array_fill(0, 106, [
                'clinic_id'=>$clinic, 'item_name'=>'Same name', 'category'=>'supplies', 'quantity'=>0,
            ]);
            $items[105]['item_name'] = 'Zinc نهاية';
            $this->db->table('inventory')->insertBatch($items);
            $ids = array_column($this->db->table('inventory')->where('clinic_id', $clinic)
                ->orderBy('id')->get()->getResultArray(), 'id');
            if ($clinic === $this->clinic) $ours = $ids;
            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'clinic_id'=>$clinic, 'inventory_id'=>$ids[$i === 0 ? 105 : 0],
                    'movement_type'=>'usage_consume', 'quantity_change'=>-1,
                    'quantity_before'=>1, 'quantity_after'=>0, 'notes'=>'Movement '.$i,
                    'created_at'=>'2026-12-10 23:59:59',
                ];
            }
            $this->db->table('inventory_stock_movements')->insertBatch($rows);
        }

        self::assertSame(0, $ledger->getLedgerByClinic($this->otherClinic)['total']);
        self::assertSame([], $ledger->ledgerItems($this->otherClinic, '', 1)['results']);
        $filters = ['date_from'=>'2026-12-10', 'date_to'=>'2026-12-10', 'movement_type'=>'usage_consume', 'q'=>'Movement'];
        $all = [];
        foreach ([1=>100, 2=>100, 3=>37] as $page=>$count) {
            $result = $ledger->getLedgerByClinic($this->clinic, $filters + compact('page'));
            self::assertSame(237, $result['total']);
            self::assertCount($count, $result['rows']);
            array_push($all, ...array_column($result['rows'], 'notes'));
        }
        self::assertSame(array_map(static fn($i) => 'Movement '.$i, range(236, 0)), $all);
        self::assertSame(0, $ledger->getLedgerByClinic($this->clinic, ['date_from'=>'2026-12-11'])['total']);
        self::assertSame(0, $ledger->getLedgerByClinic($this->clinic, ['inventory_id'=>$ids[0]])['total']);
        $last = $ledger->getLedgerByClinic($this->clinic, ['inventory_id'=>$ours[105], 'page'=>99]);
        self::assertSame(1, $last['total']);
        self::assertSame('Zinc نهاية', $last['rows'][0]['item_name']);
        self::assertCount(37, $ledger->getLedgerByClinic($this->clinic, ['limit'=>200, 'page'=>2])['rows']);
        self::assertSame(array_map('intval', array_slice($ours, 5, 5)),
            array_column($ledger->ledgerItems($this->clinic, '', 2)['results'], 'id'));
        self::assertSame([(int) $ours[105]], array_column($ledger->ledgerItems($this->clinic, 'نهاية', 1)['results'], 'id'));
        // A historical item no longer in this clinic cannot supply its current label.
        $this->db->table('inventory')->where('id', $ours[105])->update(['clinic_id'=>$this->otherClinic]);
        $orphan = $ledger->getLedgerByClinic($this->clinic, ['inventory_id'=>$ours[105]]);
        self::assertSame(1, $orphan['total']);
        self::assertNull($orphan['rows'][0]['item_name']);
        self::assertNull($orphan['rows'][0]['batch_lot_number']);
    }
}
