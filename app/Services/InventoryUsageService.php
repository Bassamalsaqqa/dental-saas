<?php

namespace App\Services;

use App\Models\InventoryUsageModel;
use Config\Database;

class InventoryUsageService
{
    private InventoryUsageModel $usageModel;
    private InventoryMovementService $movementService;
    private FinanceLedgerService $financeLedgerService;
    private \CodeIgniter\Database\BaseConnection $db;

    public function __construct(?\CodeIgniter\Database\BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
        $this->usageModel = new InventoryUsageModel($this->db);
        $this->movementService = new InventoryMovementService($this->db);
        $this->financeLedgerService = new FinanceLedgerService($this->db);
    }

    /** The lower bound is part of the key. A changed bound is a different operation. */
    public function requestKey(int $clinic): string
    {
        $last = $this->db->table('inventory_usage')->select('id')->where('clinic_id', $clinic)
            ->orderBy('id', 'DESC')->limit(1)->get()->getRow('id');
        return sprintf('%08x', (int)$last).bin2hex(random_bytes(20));
    }

    /** Called under the clinic write lock. Use a current read even in an outer repeatable-read transaction. */
    private function replay(int $clinic, mixed $key, string $hash): ?array
    {
        $conflict = ['success'=>false, 'conflict'=>true];
        if (!is_string($key) || !preg_match('/^[a-f0-9]{48}$/D', $key)) return $conflict;
        $after = hexdec(substr($key, 0, 8));
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('inventory_usage'));
        if ($after && !$this->db->query("SELECT id FROM $table WHERE clinic_id = ? AND id = ? FOR UPDATE",
            [$clinic,$after])->getRowArray()) return $conflict;

        // Match any line, including after reordering. A malformed legacy list cannot own a form key.
        $prior = $this->db->query("SELECT id, items_used FROM $table WHERE clinic_id = ? AND id > ?
            AND JSON_CONTAINS(IF(JSON_VALID(items_used), items_used, '[]'), ?)
            LIMIT 1 FOR UPDATE", [$clinic,$after,json_encode(['usage_request'=>['key'=>$key]], JSON_THROW_ON_ERROR)])->getRowArray();
        if (!$prior) return null;
        $items = json_decode($prior['items_used'], true, 512, JSON_THROW_ON_ERROR);
        foreach ($items as $line) {
            $request = $line['usage_request'] ?? null;
            if (($request['key'] ?? null) !== $key) continue;
            if (!hash_equals((string)$request['hash'], $hash)) return $conflict;
            $balances = [];
            if ($request['shortage']) {
                // A later correction or delivery must never change this receipt.
                $moves = $this->db->table('inventory_stock_movements')
                    ->select('inventory_id, quantity_before, quantity_change, quantity_after')
                    ->where(['clinic_id'=>$clinic, 'reference_type'=>'inventory_usage',
                        'reference_id'=>$prior['id'], 'movement_type'=>'usage_consume']);
                $history = $this->db->query($moves->getCompiledSelect().' FOR UPDATE')->getResultArray();
                foreach ($history as $move) {
                    $id = $move['inventory_id'];
                    // Ambiguous evidence leaves the generic warning intact.
                    $balances[$id] = array_key_exists($id, $balances) ? null : $move;
                }
            }
            return ['success'=>true, 'replayed'=>true, 'usage_id'=>(int)$prior['id'],
                'shortage'=>$request['shortage'], 'warning'=>self::warning($items, $request, $balances)];
        }
        return $conflict;
    }

    private static function warning(array $items, array $evidence, array $balances): string
    {
        $warning = $evidence['shortage'] ? ' '.lang('Inventory.usageShortage') : '';
        foreach ($items as $item) {
            $move = $balances[$item['item_id']] ?? null;
            if (isset($move['quantity_before'], $move['quantity_after'], $move['quantity_change'])
                && (int)$move['quantity_after'] < 0 && (int)$move['quantity_change'] === -(int)$item['quantity_used']
                && (int)$move['quantity_before'] + (int)$move['quantity_change'] === (int)$move['quantity_after']) {
                $warning .= ' '.$item['item_name']." · \u{2066}".(int)$move['quantity_before'].' − '.(int)$item['quantity_used']
                    .' → '.(int)$move['quantity_after']."\u{2069}";
            }
            $alerts = $evidence['alerts'][$item['item_id']] ?? [];
            if ($alerts) $warning .= ' '.$item['item_name'].' · '.InventoryUsageOptions::warningText($alerts);
        }
        return $warning;
    }

    public function record(int $clinicId, array $payload, ?int $actorUserId, array $options = [], ?callable $audit = null): array
    {
        try {
            if ($actorUserId !== InventoryStockService::actor()) {
                throw new \DomainException('Authenticated inventory actor required.');
            }
            $date = $payload['usage_date'] ?? null;
            $parsed = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
            if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < '1000-01-01') {
                throw new \DomainException(lang('Inventory.checkUsage'));
            }
            $notes = trim((string) ($payload['notes'] ?? ''));
            $treatmentId = ($payload['treatment_id'] ?? null) !== null && ($payload['treatment_id'] ?? '') !== ''
                ? InventoryStockService::integer($payload['treatment_id']) : null;
            $items = $this->normalizeItems($payload['items'] ?? []);
            $stock = new InventoryStockService($this->db);
            return $stock->transaction($clinicId, function () use ($clinicId,$date,$notes,$treatmentId,$items,$actorUserId,$options,$stock,$audit) {
                if (array_key_exists('request_key', $options)) {
                    $key = $options['request_key'];
                    $hash = hash('sha256', json_encode([$actorUserId,$date,$notes,$treatmentId,$items], JSON_THROW_ON_ERROR));
                    $prior = $this->replay($clinicId, $key, $hash);
                    if ($prior) return $prior;
                }
                $patientId = null;
                $patientName = null;
                $treatmentLabel = null;
                if ($treatmentId !== null) {
                    // Clinic is locked before discovery; then lock canonical parents before treatment.
                    $treatment = $this->db->table('treatments')->where('clinic_id',$clinicId)->where('id',$treatmentId)->where('deleted_at', null)->get()->getRowArray();
                    if (!$treatment) {
                        throw new \DomainException(lang('Inventory.usageTreatmentChanged'));
                    }
                    $patientId = InventoryStockService::integer($treatment['patient_id']);
                    $examId = $treatment['examination_id'] !== null ? InventoryStockService::integer($treatment['examination_id']) : null;
                    ClinicalWriteTransaction::lockParents($this->db, $clinicId, $patientId, $examId);
                    $query = $this->db->query('SELECT id, patient_id, examination_id, treatment_id FROM '.$this->db->escapeIdentifiers($this->db->prefixTable('treatments')).' WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL FOR UPDATE NOWAIT',[$clinicId,$treatmentId]);
                    if ($query === false) {
                        throw new \DomainException(lang('Inventory.usageTreatmentRetry'));
                    }
                    $locked = $query->getRowArray();
                    if (!$locked || (int)$locked['patient_id'] !== $patientId || ((int)($locked['examination_id']??0)) !== (int)($examId??0)) {
                        throw new \DomainException(lang('Inventory.usageTreatmentRetry'));
                    }
                    $treatmentLabel = (string) ($locked['treatment_id'] ?: '#'.$treatmentId);
                    $patient = $this->db->table('patients')->select('first_name,last_name')->where('clinic_id',$clinicId)->where('id',$patientId)->get()->getRowArray();
                    $patientName = trim(($patient['first_name']??'').' '.($patient['last_name']??''));
                }
                $rows = [];
                $this->movementService->requireConnection($this->db);
                $shortage = false;
                $usageData = [];
                $totalCost = 0.0;
                foreach ($items as $id=>$quantity) {
                    $row = $stock->lockRow($clinicId,$id);
                    if ($row['status'] !== 'active') throw new \DomainException(lang('Inventory.stockItemMissing'));
                    $shortage = $shortage || (int) $row['quantity'] < $quantity;
                    $cost = $row['unit_price'] ?? null;
                    if (!is_numeric($cost) || !is_finite((float)$cost) || (float)$cost < 0 || (float)$cost > 99999999.99) {
                        throw new \DomainException(lang('Inventory.usagePriceInvalid'));
                    }
                    $rows[$id] = $row;
                    $lineCost = $this->movementService->withdrawalCost($clinicId, $id, (int) $row['quantity'], $quantity, (float) $cost);
                    if (!is_finite($lineCost) || $lineCost > 99999999.99 || round($totalCost+$lineCost, 2) > 99999999.99) {
                        throw new \DomainException(lang('Inventory.usageCostLimit'));
                    }
                    $usageData[] = ['item_id'=>$id,'item_name'=>(string)$row['item_name'],'quantity_used'=>$quantity,'unit_cost'=>(float)$row['unit_price'],'total_cost'=>$lineCost];
                    $totalCost += $lineCost;
                }
                $evidence = ['shortage'=>$shortage, 'alerts'=>InventoryUsageOptions::alerts($clinicId, $rows,
                    new \App\Models\InventoryBatchModel($this->db), (new ClinicSchedulingSettings($this->db))->today($clinicId))];
                $balances = [];
                $stored = $usageData;
                if (isset($key)) {
                    // Keep the original list shape, without adding a phantom stock line or changing notes.
                    $stored[0]['usage_request'] = ['key'=>$key, 'hash'=>$hash] + $evidence;
                }
                $json = json_encode($stored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if (strlen($json) > 65535) throw new \DomainException(lang('Inventory.checkUsage'));
                $totalCost = round($totalCost,2);
                $usage = ['clinic_id'=>$clinicId,'treatment_id'=>$treatmentId,'usage_date'=>$date,'items_used'=>$json,'total_cost'=>$totalCost,'notes'=>$notes!==''?$notes:null,'recorded_by'=>$actorUserId,'created_at'=>date('Y-m-d H:i:s')];
                if ($this->usageModel->db !== $this->db || !$this->usageModel->insert($usage) || $this->db->affectedRows() !== 1) {
                    $rawErrors = $this->usageModel->errors();
                    $errorFields = is_array($rawErrors) ? array_keys($rawErrors) : [];
                    log_message('error', 'Inventory usage insert failed: event=INVENTORY_USAGE_INSERT_FAILED fields={fields}', [
                        'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
                    ]);
                    throw new \RuntimeException('Failed to record inventory usage.');
                }
                $usageId = InventoryStockService::integer($this->usageModel->getInsertID());
                foreach ($usageData as $line) {
                    $row = $rows[$line['item_id']];
                    $before = (int)$row['quantity'];
                    $after = $before-$line['quantity_used'];
                    if ($after < 0) {
                        $balances[$line['item_id']] = ['quantity_before'=>$before, 'quantity_change'=>-$line['quantity_used'], 'quantity_after'=>$after];
                    }
                    $stock->writeQuantity($clinicId,$row,$after);
                    $this->movementService->record($clinicId,$line['item_id'],'usage_consume',-$line['quantity_used'],$before,$after,$line['unit_cost'],'inventory_usage',$usageId,trim((string)($options['movement_note']??'Inventory usage recorded')),$actorUserId);
                }
                if ($totalCost > 0 && (int)settings()->get('finance_auto_post_inventory_cogs',1) === 1) {
                    // FinanceLedgerService joins this transaction. A failure cannot leave stock committed.
                    $expenseId = $this->financeLedgerService->upsertInventoryUsageCogsExpense($clinicId,$usageId,$usage,$patientId,$actorUserId,['patient_name'=>$patientName,'treatment_label'=>$treatmentLabel]);
                    if ($expenseId === null || $expenseId < 1) {
                        throw new \RuntimeException('Inventory expense was not recorded.');
                    }
                }
                $warning = self::warning($usageData, $evidence, ($options['show_balances'] ?? true) ? $balances : []);
                $result = ['success'=>true,'warning'=>$warning,'shortage'=>$shortage,'usage_id'=>$usageId,'usage_data'=>$usageData,'total_cost'=>$totalCost,'patient_name'=>$patientName,'treatment_label'=>$treatmentLabel,'message'=>'Inventory usage recorded.'];
                if ($audit !== null && !$audit($result)) {
                    throw new \RuntimeException('Failed to record inventory usage activity.');
                }
                return $result;
            });
        } catch (\Throwable $e) {
            // The transaction wrapper rolls back only its own transaction; Treatment owns its rollback.
            log_message('error', 'Inventory usage failed: event=INVENTORY_USAGE_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return [
                'success' => false,
                'unconfirmed' => $e instanceof PatientWriteUnconfirmed,
                'message' => InventoryStockService::failureMessage($e),
            ];
        }
    }

    private function normalizeItems($items): array
    {
        if (!is_array($items) || $items === []) {
            throw new \DomainException(lang('Inventory.pleaseSelectAtLeastOneItem'));
        }
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new \DomainException(lang('Inventory.checkUsage'));
            }
            $id = InventoryStockService::integer($item['item_id']??null);
            $quantity = InventoryStockService::integer($item['quantity']??null);
            $sum = ($normalized[$id]??0)+$quantity;
            if ($sum > 2147483647) {
                throw new \DomainException(lang('Inventory.usageQuantityHint'));
            }
            $normalized[$id] = $sum;
        }
        ksort($normalized,SORT_NUMERIC);
        return $normalized;
    }
}
