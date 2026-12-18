<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Models\InventoryStockMovementModel;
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
