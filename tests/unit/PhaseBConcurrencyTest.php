<?php

declare(strict_types=1);
namespace Tests\Unit;
use Tests\Support\PhaseBFixture;

final class PhaseBConcurrencyTest extends PhaseBFixture
{
    public function testSimultaneousBookingsRevalidateAfterWaitingForClinicLock(): void
    {
        $this->db->table('clinic_rooms')->insert([
            'clinic_id' => $this->clinic, 'name' => 'Room A', 'is_active' => 1,
            'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
        ]);
        $room = (int) $this->db->insertID();
        $this->assertGreaterThan(0, $room);
        $payload = $this->payload(['room_id' => $room]);
        $results = $this->race('booking', $payload);
        $this->assertSame(1,count(array_filter($results,static fn($r)=>$r['success']===true)),json_encode($results));
        $failures = array_filter($results, static fn($result) => $result['success'] === false);
        $this->assertSame(['SLOT_UNAVAILABLE'], array_column($failures, 'code'));
        $rows = $this->db->table('appointments')->where('clinic_id', $this->clinic)->get()->getResultArray();
        $this->assertCount(1, $rows);
        $this->assertSame($room, (int) $rows[0]['room_id']);
        $this->assertSame($this->patient, (int) $rows[0]['patient_id']);
        $this->assertSame($this->providers[0], (int) $rows[0]['provider_user_id']);
        $this->assertSame($payload['appointment_date'], $rows[0]['appointment_date']);
        $this->assertSame($payload['appointment_time'] . ':00', $rows[0]['appointment_time']);
        $this->assertSame($payload['duration'], (int) $rows[0]['duration']);
    }

    #[\PHPUnit\Framework\Attributes\RequiresFunction('verifyProviderCopy')]
    public function testSimultaneousWithdrawalsConsumeTheSameTrackedBatch(): void
    {
        if (getenv('PERF_WORKLOAD') !== 'administrator') {
            self::markTestSkipped('Requires administrator/run.py --booking-race and an owned lock observer.');
        }
        \verifyProviderCopy();
        $this->assertTrue($this->db->table('inventory')->insert([
            'clinic_id' => $this->clinic, 'item_name' => $this->prefix, 'category' => 'supplies',
            'quantity' => 5, 'unit_price' => 0, 'status' => 'active',
        ]));
        $item = (int) $this->db->insertID();
        $this->assertGreaterThan(0, $item);
        $stock = ['clinic_id' => $this->clinic, 'inventory_id' => $item];
        $usage = ['clinic_id' => $this->clinic, 'recorded_by' => $this->actor, 'notes' => $this->prefix];
        try {
            // A committed receipt into empty stock, linked in both directions before either worker starts.
            $this->assertTrue($this->db->table('inventory_stock_movements')->insert($stock + [
                'movement_type' => 'receive_stock', 'reference_type' => 'inventory_receive', 'reference_id' => $item,
                'quantity_before' => 0, 'quantity_change' => 5, 'quantity_after' => 5,
                'unit_cost' => 0, 'total_cost' => 0, 'created_by' => $this->actor,
            ]));
            $receipt = (int) $this->db->insertID();
            $this->assertTrue($this->db->table('inventory_batches')->insert($stock + [
                'lot_number' => $this->prefix, 'received_qty' => 5, 'remaining_qty' => 5,
                'unit_cost' => 0, 'source_movement_id' => $receipt, 'created_by' => $this->actor,
            ]));
            $batch = (int) $this->db->insertID();
            $this->assertGreaterThan(0, min($receipt, $batch));
            $this->db->table('inventory_stock_movements')->where($stock + ['id' => $receipt])->update(['batch_id' => $batch]);
            $this->assertSame(1, $this->db->affectedRows());

            $results = $this->race('usage', [
                'usage_date' => '2026-12-19', 'notes' => $this->prefix,
                'items' => [['item_id' => $item, 'quantity' => 2]],
            ]);
            $this->assertSame([true, true], array_column($results, 'success'), json_encode($results));
            $usageIds = array_column($results, 'usage_id');
            $this->assertCount(2, array_unique($usageIds));
            sort($usageIds, SORT_NUMERIC); // The lock winner need not be the first process launched.

            $this->assertSame(1, (int) $this->db->table('inventory')->where([
                'clinic_id' => $this->clinic, 'id' => $item,
            ])->get()->getRow('quantity'));
            $batches = $this->db->table('inventory_batches')->where($stock)->get()->getResultArray();
            $this->assertCount(1, $batches);
            $this->assertSame($batch, (int) $batches[0]['id']);
            $this->assertSame($receipt, (int) $batches[0]['source_movement_id']);
            $this->assertSame(5, (int) $batches[0]['received_qty']);
            $this->assertSame(1, (int) $batches[0]['remaining_qty']);

            $moves = $this->db->table('inventory_stock_movements')->where($stock)->orderBy('id')->get()->getResultArray();
            $this->assertSame($receipt, (int) ($moves[0]['id'] ?? 0));
            $this->assertSame([
                ['receive_stock', 0, 5, 5, $batch, 'inventory_receive', $item],
                ['usage_consume', 5, -2, 3, $batch, 'inventory_usage', $usageIds[0]],
                ['usage_consume', 3, -2, 1, $batch, 'inventory_usage', $usageIds[1]],
            ], array_map(static fn(array $row) => [
                $row['movement_type'], (int) $row['quantity_before'], (int) $row['quantity_change'],
                (int) $row['quantity_after'], (int) $row['batch_id'], $row['reference_type'], (int) $row['reference_id'],
            ], $moves));
            $rows = $this->db->table('inventory_usage')->where($usage)->orderBy('id')->get()->getResultArray();
            $this->assertSame($usageIds, array_map('intval', array_column($rows, 'id')));
            foreach ($rows as $row) {
                $this->assertSame('2026-12-19', $row['usage_date']);
                $this->assertIsNumeric($row['total_cost']);
                $this->assertSame(0.0, (float) $row['total_cost']);
                $this->assertSame([[
                    'item_id' => $item, 'item_name' => $this->prefix, 'quantity_used' => 2, 'unit_cost' => 0, 'total_cost' => 0,
                ]], json_decode($row['items_used'], true, 512, JSON_THROW_ON_ERROR));
            }
        } finally {
            $this->db->table('inventory_batches')->where($stock)->delete();
            $this->db->table('inventory_stock_movements')->where($stock)->delete();
            $this->db->table('inventory_usage')->where($usage)->delete();
            $this->db->table('inventory')->where(['clinic_id' => $this->clinic, 'id' => $item, 'item_name' => $this->prefix])->delete();
        }
    }

    private function race(string $operation, array $payload): array
    {
        $lockStatement = match ($operation) {
            'booking' => "SELECT id, status FROM clinics WHERE id = {$this->clinic} FOR UPDATE",
            'usage' => "SELECT id FROM `clinics` WHERE id = {$this->clinic} FOR UPDATE",
        };
        $directory=ROOTPATH.'tmp/phase-b-race-'.bin2hex(random_bytes(6));
        mkdir($directory,0700,true);
        $input=$directory.'/input.json';
        file_put_contents($input, json_encode([
            'actor' => $this->actor, 'email' => $this->email, 'clinic' => $this->clinic,
            'operation' => $operation, 'payload' => $payload,
        ], JSON_THROW_ON_ERROR));
        $processes=[]; $pipes=[];
        try {
            $this->assertTrue($this->db->transBegin());
            $locked = $this->db->query('SELECT id FROM clinics WHERE id=? FOR UPDATE', [$this->clinic]);
            $this->assertSame($this->clinic, (int) $locked->getRow('id'));
            for($i=0;$i<2;$i++) {
                $processes[$i]=proc_open([PHP_BINARY,ROOTPATH.'tests/_support/phase_b_booking_worker.php',$input,$directory.'/ready'.$i],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],ROOTPATH);
                $this->assertIsResource($processes[$i]); fclose($pipes[$i][0]);
            }
            $deadline=microtime(true)+15;
            do {
                clearstatcache();
                if (is_file($directory.'/ready0') && filesize($directory.'/ready0')
                    && is_file($directory.'/ready1') && filesize($directory.'/ready1')) break;
                usleep(20000);
            } while(microtime(true)<$deadline);
            $this->assertFileExists($directory.'/ready0');
            $this->assertFileExists($directory.'/ready1');
            $ids = [(int) file_get_contents($directory.'/ready0'), (int) file_get_contents($directory.'/ready1')];
            $this->assertGreaterThan(0, min($ids));
            $this->assertNotSame($ids[0], $ids[1]);
            if (getenv('PERF_WORKLOAD') === 'administrator') {
                // Both independent workers must actually be waiting on this clinic before release.
                $observer = \Config\Database::connect('tests', false);
                $lockId = (int) $this->db->query('SELECT CONNECTION_ID() id')->getRow('id');
                $deadline = hrtime(true) + 5_000_000_000;
                do {
                    $waiting = $observer->query('SELECT COUNT(DISTINCT r.trx_mysql_thread_id) AS n
                        FROM information_schema.INNODB_LOCK_WAITS w
                        JOIN information_schema.INNODB_TRX r ON r.trx_id = w.requesting_trx_id
                        JOIN information_schema.INNODB_TRX b ON b.trx_id = w.blocking_trx_id
                        WHERE r.trx_mysql_thread_id IN (?, ?) AND b.trx_mysql_thread_id = ?
                        AND r.trx_query = ?', [...$ids, $lockId, $lockStatement])->getRow('n');
                    if ((int) $waiting === 2) break;
                    usleep(150000);
                } while (hrtime(true) < $deadline);
                $observer->close();
                $this->assertSame(2, (int) $waiting, 'Both workers must compete for the same clinic lock.');
            }
            $this->assertTrue($this->db->transCommit());
            $results=[];
            foreach($processes as $i=>$process) {
                $out=stream_get_contents($pipes[$i][1]); $err=stream_get_contents($pipes[$i][2]);
                fclose($pipes[$i][1]); fclose($pipes[$i][2]);
                $code=proc_close($process); unset($processes[$i]);
                $this->assertSame(0,$code,$err.' '.$out);
                $result=json_decode($out,true);
                $this->assertIsArray($result,$out.' '.$err); $results[]=$result;
            }
            return $results;
        } finally {
            while($this->db->transDepth>0) $this->db->transRollback();
            foreach($processes as $process) { proc_terminate($process); proc_close($process); }
            foreach([$input,$directory.'/ready0',$directory.'/ready1'] as $path) if(is_file($path)) unlink($path);
            rmdir($directory);
        }
    }
}
