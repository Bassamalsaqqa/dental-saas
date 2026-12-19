<?php
declare(strict_types=1);

use App\Models\InventoryBatchModel;
use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use Tests\Support\PhaseBFixture;

require_once dirname(__DIR__, 2) . '/_support/PhaseBFixture.php';

/** Dedicated administrator/run.py process. Times routed CI requests, excluding seeding and assertions. */
final class InventoryBenchmark extends PhaseBFixture
{
    protected function setUp(): void
    {
        self::assertContains(__DIR__ . '/bootstrap.php', get_included_files());
        self::assertSame('administrator', getenv('PERF_WORKLOAD'));
        self::assertContains(getenv('INVENTORY_BENCHMARK'), ['current', 'a58e321e']);
        verifyProviderCopy();
        // The supervisor can extract just these two reviewed blobs into its private runtime.
        if (getenv('INVENTORY_BENCHMARK') === 'a58e321e') {
            foreach ([
                'InventoryBatchModel.php' => '90233b389e35c87251afaec9e9d956ef2d89f14833bdebe72238dc1cbe4ed93b',
                'Inventory.php' => 'bda5417afb3cf63116ef5129feffcd0f5d4cf814cb23051371bfa3203d2e689e',
            ] as $file => $digest) {
                self::assertSame($digest, hash_file('sha256', WRITEPATH . $file));
                require WRITEPATH . $file;
            }
        }
        parent::setUp();
        self::assertTrue($this->db->transBegin());
    }

    private function receive(array $item, int $before, int $quantity, int $remaining, string $expiry): int
    {
        $this->db->table('inventory_stock_movements')->insert($item + [
            'movement_type'=>'receive_stock', 'reference_type'=>'inventory_receive', 'reference_id'=>$item['inventory_id'],
            'quantity_before'=>$before, 'quantity_change'=>$quantity, 'quantity_after'=>$before + $quantity,
            'created_at'=>$before === 0 ? '2029-09-01 08:00:00' : '2029-12-08 08:00:00',
        ]);
        $source = (int) $this->db->insertID();
        $this->db->table('inventory_batches')->insert($item + [
            'lot_number'=>'Lot-' . $source, 'expiry_date'=>$expiry, 'source_movement_id'=>$source,
            'received_qty'=>$quantity, 'remaining_qty'=>$remaining,
        ]);
        $batch = (int) $this->db->insertID();
        $this->db->table('inventory_stock_movements')->where($item + ['id'=>$source])->update(['batch_id'=>$batch]);
        return $batch;
    }

    private function seedHistory(): array
    {
        $past = '2030-01-01';
        $future = '2031-01-01';
        $page = [];
        $dates = [];
        for ($day = 1; $day <= 99; $day++) {
            $dates[$day] = gmdate('Y-m-d H:i:s', strtotime("2029-09-01 08:00 UTC +$day days"));
        }
        $this->db->table('inventory')->insert(['clinic_id'=>$this->otherClinic, 'item_name'=>'ForeignSentinel',
            'category'=>'supplies', 'quantity'=>1, 'expiry_date'=>$past, 'status'=>'active']);
        for ($i = 0; $i < 1000; $i++) {
            // Each block has empty loose stock, mixed lots, a stale item date, linked and legacy expired lots.
            $kind = $i % 20;
            $quantity = match ($kind) { 0 => 0, 1 => 60, default => 70 };
            $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>sprintf('Supply %04d', $i < 100 ? 99 - $i : $i),
                'category'=>'supplies', 'quantity'=>$quantity, 'unit'=>'pieces', 'status'=>'active',
                'expiry_date'=>in_array($kind, [0, 2], true) ? $past : null]);
            $id = (int) $this->db->insertID();
            if ($i < 100) {
                $page[$id] = "$quantity pieces";
            }
            $item = ['clinic_id'=>$this->clinic, 'inventory_id'=>$id];
            // Item adjustments keep the ledger self-contained without inventing usage records.
            $adjustment = $item + ['reference_type'=>'inventory_adjustment', 'reference_id'=>$id, 'created_by'=>$this->actor];
            $start = match ($kind) { 0 => 99, 1 => 147, default => 169 };
            $batch = null;
            if ($kind === 0) {
                $this->db->table('inventory_stock_movements')->insert($adjustment + ['movement_type'=>'manual_adjust_in',
                    'quantity_before'=>0, 'quantity_change'=>$start, 'quantity_after'=>$start, 'created_at'=>'2029-09-01 08:00:00']);
            } else {
                $remaining = match ($kind) { 1 => 50, 4 => $start, default => 70 };
                $batch = $this->receive($item, 0, $start, $remaining, in_array($kind, [1, 3, 4], true) ? $past : $future);
            }
            $withdrawals = [];
            for ($day = 1; $day <= ($kind === 1 ? 97 : 99); $day++) {
                $withdrawals[] = $adjustment + ['movement_type'=>'manual_adjust_out', 'batch_id'=>$kind === 4 ? null : $batch,
                    'quantity_before'=>$start - $day + 1, 'quantity_change'=>-1, 'quantity_after'=>$start - $day,
                    'created_at'=>$dates[$day]];
            }
            $this->db->table('inventory_stock_movements')->insertBatch($withdrawals);
            if ($kind === 1) {
                $this->receive($item, 50, 40, 40, $future);
                $this->db->table('inventory_stock_movements')->insert($adjustment + ['movement_type'=>'manual_adjust_out',
                    'quantity_before'=>90, 'quantity_change'=>-30, 'quantity_after'=>60, 'created_at'=>'2029-12-09 08:00:00']);
            }
        }
        self::assertSame(100000, $this->db->table('inventory_stock_movements')->where('clinic_id', $this->clinic)->countAllResults());
        return $page;
    }

    public function testInventoryReads(): void
    {
        $permission = $this->db->table('permissions')->where(['module'=>'inventory', 'action'=>'view'])->get()->getRow('id');
        self::assertGreaterThan(0, (int) $permission);
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>$permission, 'granted'=>1]);
        Time::setTestNow('2030-01-07 12:00:00', 'UTC');
        $page = $this->seedHistory();
        $this->login();
        $ids = array_keys($page);
        $model = new InventoryBatchModel($this->db);
        $mixed = $model->getByInventory($this->clinic, $ids[1]);
        self::assertSame([null, null], array_column($mixed, 'balance_qty'));
        self::assertSame(60, (int) $mixed[0]['unallocated_qty']);
        foreach ([3, 4] as $index) {
            self::assertSame(70, (int) $model->getByInventory($this->clinic, $ids[$index])[0]['balance_qty']);
        }

        $build = getenv('INVENTORY_BENCHMARK');
        // The reviewed build additionally flags 50 empty items and 50 stale item dates.
        $expired = $build === 'a58e321e' ? 200 : 100;
        $ordered = array_reverse($ids);
        $expectedAlerts = [];
        foreach (array_reverse($ids, true) as $offset=>$id) {
            if ($offset % 20 === 1) $expectedAlerts[$id] = ['review_expiry'=>'batchReview'];
            if (in_array($offset % 20, [3, 4], true)) $expectedAlerts[$id] = ['batch_expiry'=>'batchExpired'];
        }
        $input = ['presentation'=>'studio', 'start'=>'0', 'length'=>'100', 'search'=>['value'=>''],
            'order'=>[['column'=>'1', 'dir'=>'asc']]];
        $samples = [];
        $listener = static function ($query) use (&$queries, &$errors, &$dbMs): void {
            $queries++;
            $errors += (int) $query->hasError();
            $dbMs += 1000 * (float) $query->getDuration(9);
        };
        Events::on('DBQuery', $listener);
        try {
            // Prime each route once, then alternate 30 pairs in the same session.
            for ($i = 0; $i <= 30; $i++) {
                foreach (['getInventoryData', 'getInventoryStats'] as $route) {
                    $security = config('Security');
                    $hash = service('security')->getHash();
                    $this->withSession($_SESSION)->withHeaders(['Cookie'=>$security->cookieName.'='.$hash,
                        'X-CSRF-TOKEN'=>$hash, 'X-Requested-With'=>'XMLHttpRequest']);
                    $queries = $errors = $dbMs = 0;
                    $start = hrtime(true);
                    $response = $route === 'getInventoryData'
                        ? $this->post('/inventory/' . $route, $input + ['draw'=>(string)($i + 1), $security->tokenName=>$hash])
                        : $this->get('/inventory/' . $route);
                    $ms = (hrtime(true) - $start) / 1e6;
                    $response->assertStatus(200);
                    self::assertGreaterThan(0, $queries);
                    self::assertSame(0, $errors);
                    $body = $response->getJSON();
                    $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                    if ($route === 'getInventoryData') {
                        self::assertSame('2030-01-07', $data['clinic_today']);
                        self::assertSame([1000, 1000], [$data['recordsTotal'], $data['recordsFiltered']]);
                        self::assertSame($i + 1, $data['draw']);
                        self::assertSame($ordered, array_column($data['data'], 0));
                        self::assertSame(array_reverse(array_values($page)), array_column($data['data'], 3));
                        self::assertCount(95, $data['batch_dates']);
                        self::assertSame('2030-01-01', $data['batch_dates'][$ids[1]]['review_expiry']);
                        if ($build === 'current') {
                            self::assertSame([''], array_unique(array_column($data['data'], 8)));
                            self::assertSame([esc(lang('Inventory.statusActive'))], array_unique(array_column($data['data'], 7)));
                            self::assertSame($expectedAlerts, $data['expiry_alerts']);
                        }
                    } else {
                        self::assertSame([1000, 1000, 50, 50, $expired, 50], [$data['total_items'], $data['active_items'],
                            $data['out_of_stock_items'], $data['low_stock_items'], $data['expired_items'], $data['batch_review_items']]);
                    }
                    if ($i > 0) {
                        $samples[$route][] = compact('ms', 'dbMs', 'queries') + ['bytes'=>strlen($body)];
                    }
                }
            }
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
        if ($build === 'current') {
            // Verify the same stock in the routed queues, outside the timing sample.
            foreach (['en', 'ar'] as $locale) {
                $this->login($locale);
                $labels = require APPPATH . 'Language/' . $locale . '/Inventory.php';
                foreach ([
                    ['expired', '', 100, [3, 4]],
                    ['review', 'Supply 0', 50, [1]],
                    ['history', '', 250, [1, 2, 3, 4]],
                    ['history', $labels['batchReviewDate'], 50, [1]],
                ] as [$scope, $search, $count, $kinds]) {
                    $query = http_build_query(compact('scope', 'search') + ['size'=>10, 'page'=>2]);
                    $response = $this->withSession($_SESSION)->get('/inventory/expired?' . $query);
                    $response->assertStatus(200);
                    $html = $response->getBody();
                    self::assertStringContainsString('lang="' . $locale . '"', $html);
                    self::assertStringNotContainsString('ForeignSentinel', $html);
                    self::assertStringContainsString('<option value="10" selected>', $html);
                    self::assertStringContainsString('rel="prev"', $html);
                    self::assertStringContainsString('rel="next"', $html);
                    self::assertSame(1, preg_match('~<footer class="directory-table-footer">\s*<p>(.*?)</p>~s', $html, $footer));
                    self::assertSame(lang($search === '' ? 'Studio.stockListCount' : 'Studio.stockFilteredCount',
                        ['from'=>11, 'to'=>20, 'total'=>$count]), html_entity_decode($footer[1]), $scope);
                    preg_match_all('~<a data-record-link [^>]+><strong>Supply (\d+)</strong>~', $html, $matches);
                    $expected = array_filter(range(0, 999), static function (int $number) use ($kinds): bool {
                        $offset = $number < 100 ? 99 - $number : $number;
                        return in_array($offset % 20, $kinds, true);
                    });
                    self::assertSame(array_slice($expected, 10, 10), array_map('intval', $matches[1]));
                }
            }
        }
        self::assertTrue($this->db->transStatus());
        self::assertTrue($this->db->transRollback());
        foreach (['inventory_stock_movements', 'inventory_batches', 'inventory'] as $table) {
            self::assertSame(0, $this->db->table($table)->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->countAllResults());
        }
        $report = [];
        foreach ($samples as $route => $rows) {
            $result = ['build'=>$build, 'route'=>$route, 'warm'=>count($rows), 'items'=>1000, 'movements'=>100000];
            $result += $route === 'getInventoryData' ? ['rows'=>count($page)] : ['expired'=>$expired, 'review'=>50];
            foreach (array_keys($rows[0]) as $metric) {
                $values = array_column($rows, $metric);
                sort($values);
                $result[$metric] = ['p50'=>round(($values[14] + $values[15]) / 2, 2), 'p95'=>round($values[28], 2)];
            }
            $report[] = $result;
        }
        self::assertNotFalse(file_put_contents(WRITEPATH . 'inventory-benchmark.json', json_encode($report, JSON_THROW_ON_ERROR)));
    }
}
