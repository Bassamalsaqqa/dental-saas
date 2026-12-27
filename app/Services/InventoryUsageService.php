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
                $identity = [];
                if (array_key_exists('request_key', $options)) {
                    $key = $options['request_key'];
                    if (!is_string($key) || !preg_match('/^[a-f0-9]{48}$/D', $key)) {
                        return ['success'=>false, 'conflict'=>true];
                    }
                    if (!$this->db->fieldExists('request_key', 'inventory_usage')
                        || !$this->db->fieldExists('request_hash', 'inventory_usage')) {
                        throw new \DomainException(lang('Inventory.usageUnavailable'));
                    }
                    $hash = hash('sha256', json_encode([$actorUserId,$date,$notes,$treatmentId,$items], JSON_THROW_ON_ERROR));
                    // A current read after the clinic lock also sees a concurrent winner under repeatable read.
                    $table = $this->db->escapeIdentifiers($this->db->prefixTable('inventory_usage'));
                    $prior = $this->db->query("SELECT id, request_hash FROM $table WHERE clinic_id = ? AND request_key = ? FOR UPDATE",
                        [$clinicId,$key])->getRowArray();
                    if ($prior) {
                        return hash_equals((string)$prior['request_hash'], $hash)
                            ? ['success'=>true, 'replayed'=>true, 'usage_id'=>(int)$prior['id']]
                            : ['success'=>false, 'conflict'=>true];
                    }
                    $identity = ['request_key'=>$key, 'request_hash'=>$hash];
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
                $warning = $shortage ? ' '.lang('Inventory.usageShortage') : '';
                if ($treatmentId !== null) {
                    $alerts = InventoryUsageOptions::warnings($clinicId, $rows,
                        new \App\Models\InventoryBatchModel($this->db), date('Y-m-d'));
                    foreach ($alerts as $id=>$alert) {
                        $warning .= ' '.$rows[$id]['item_name'].' · '.$alert;
                    }
                }
                $totalCost = round($totalCost,2);
                $usage = $identity + ['clinic_id'=>$clinicId,'treatment_id'=>$treatmentId,'usage_date'=>$date,'items_used'=>json_encode($usageData,JSON_THROW_ON_ERROR),'total_cost'=>$totalCost,'notes'=>$notes!==''?$notes:null,'recorded_by'=>$actorUserId,'created_at'=>date('Y-m-d H:i:s')];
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
