<?php

namespace App\Services;

use App\Libraries\ApiRuntimeContext;
use App\Libraries\RecordRevision;
use App\Models\InventorySupplierLinkModel;
use Config\Database;

/** Shared clinic-first transaction and stock-row contract for inventory writers. */
class InventoryStockService
{
    private \CodeIgniter\Database\BaseConnection $db;

    public function __construct(?\CodeIgniter\Database\BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public static function integer($value, bool $allowZero = false): int
    {
        if ((!is_int($value) && !is_string($value))
            || !preg_match($allowZero ? '/^(0|[1-9][0-9]*)$/D' : '/^[1-9][0-9]*$/D', (string) $value)
            || strlen((string) $value) > 10 || (float) $value > 2147483647) {
            throw new \DomainException(lang('Inventory.stockWholeNumber'));
        }
        return (int) $value;
    }

    public static function failureMessage(\Throwable $error): string
    {
        log_message('error', 'Inventory operation failed: event=INVENTORY_OPERATION_FAILED exception={exception}', [
            'exception' => get_class($error),
        ]);
        if ($error instanceof PatientWriteUnconfirmed) {
            return lang('Inventory.saveUnconfirmed');
        }
        if ($error instanceof \DomainException) {
            $message = $error->getMessage();
            if ($message !== '' && !self::looksLikeDatabaseDiagnostic($message)) {
                return $message;
            }
        }
        return lang('Inventory.stockOperationFailed');
    }

    private static function looksLikeDatabaseDiagnostic(string $message): bool
    {
        return preg_match('/SQLSTATE\[|mysqli_sql_exception|Stack trace:|You have an error in your SQL syntax|Duplicate entry .+ for key|Cannot (?:add or update|delete or update) a (?:child|parent) row|doesn\'t exist|Unknown column /i', $message) === 1;
    }

    public function transaction(int $clinicId, callable $operation)
    {
        $active = (int) (ApiRuntimeContext::getClinicId() ?: session()->get('active_clinic_id'));
        if ($clinicId <= 0 || $clinicId !== $active) {
            throw new \DomainException('Inventory clinic does not match the active context.');
        }
        self::actor();
        return ClinicalWriteTransaction::run($this->db, function () use ($clinicId, $operation) {
            (new FinanceCreationGuard($this->db))->lockParents($clinicId);
            return $operation();
        });
    }

    public static function actor(): int
    {
        return self::integer(ApiRuntimeContext::getClinicId() !== null
            ? ApiRuntimeContext::getUserId() : session()->get('user_id'));
    }

    public static function unitCost(mixed $cost): float
    {
        if (!is_numeric($cost) || !is_finite((float) $cost) || (float) $cost < 0 || (float) $cost > 99999999.99) {
            throw new \DomainException('Invalid inventory unit cost.');
        }
        return round((float) $cost, 2);
    }

    /** Caller holds the clinic lock. NOWAIT avoids child-first legacy writer cycles. */
    public function lockRow(int $clinicId, int $id): array
    {
        if ((int) $this->db->transDepth < 1 || !$this->db->transStatus()) {
            throw new \RuntimeException('Stock locking requires a healthy transaction.');
        }
        $query = $this->db->query('SELECT * FROM '.$this->db->escapeIdentifiers($this->db->prefixTable('inventory')).' WHERE clinic_id = ? AND id = ? FOR UPDATE NOWAIT', [$clinicId, $id]);
        if ($query === false) {
            throw new \DomainException('Inventory is busy. Refresh and retry.');
        }
        $row = $query->getRowArray();
        if (!$row) {
            throw new \DomainException(lang('Inventory.stockItemMissing'));
        }
        return $row;
    }

    /** The clinic and item locks serialize movements and supplier changes with this review. */
    public function lockReviewedRow(int $clinicId, int $id, mixed $submitted): array
    {
        $row = $this->lockRow($clinicId, $id);
        $row['latest_movement_id'] = $this->db->table('inventory_stock_movements')->selectMax('id')
            ->where('clinic_id', $clinicId)->where('inventory_id', $id)->get()->getRow('id');
        $links = (new InventorySupplierLinkModel($this->db))->getByInventory($clinicId, $id);
        RecordRevision::check($submitted, InventoryItemReview::revision($row, $links));
        return $row;
    }

    public function writeQuantity(int $clinicId, array $row, int $after, array $extra = []): void
    {
        if ($after < -2147483648 || $after > 2147483647) {
            throw new \DomainException(lang('Inventory.stockWholeNumber'));
        }
        $data = array_merge($extra, ['quantity'=>$after, 'updated_at'=>date('Y-m-d H:i:s')]);
        $ok = $this->db->table('inventory')->where('clinic_id', $clinicId)->where('id', $row['id'])->where('quantity', $row['quantity'])->update($data);
        if (!$ok || ($after !== (int) $row['quantity'] && $this->db->affectedRows() !== 1)) {
            throw new \RuntimeException('Inventory changed. Refresh and retry.');
        }
    }

    public function receive(int $clinicId, int $id, int $quantity, mixed $cost, mixed $revision,
        string $reason, string $currency, string $lotNumber = '', ?string $expiry = null, ?int $purchaseCents = null): array
    {
        self::integer($quantity);
        return $this->transaction($clinicId, function () use ($clinicId, $id, $quantity, $cost, $revision,
            $reason, $currency, $lotNumber, $expiry, $purchaseCents) {
            $actor = self::actor();
            $row = $this->lockReviewedRow($clinicId, $id, $revision);
            if ($purchaseCents !== null) {
                if ($row['status'] !== 'active') throw new \DomainException(lang('Inventory.stockItemMissing'));
                if ($purchaseCents <= 0) throw new \DomainException(lang('Finance.creationFields.amount_original'));
                // Round only the displayed unit price. The receipt retains the exact bill amount.
                $cost = intdiv($purchaseCents + intdiv($quantity, 2), $quantity) / 100;
            }
            $cost = self::unitCost($cost === '' || $cost === null ? $row['unit_price'] : $cost);
            $before = (int)$row['quantity'];
            $after = $before+$quantity;
            $this->writeQuantity($clinicId,$row,$after,['unit_price'=>$cost]);
            $movement = (new InventoryMovementService($this->db))->record($clinicId,$id,'receive_stock',$quantity,$before,$after,$cost,'inventory_receive',$id,$reason,$actor, purchaseCents: $purchaseCents);
            $batchId = null;
            if ($lotNumber !== '' || $expiry) {
                $db = $this->db;
                $batches = new \App\Models\InventoryBatchModel($db);
                if ($batches->db !== $db || !$batches->insert(['clinic_id'=>$clinicId,'inventory_id'=>$id,'lot_number'=>$lotNumber!==''?$lotNumber:null,'expiry_date'=>$expiry?:null,'received_qty'=>$quantity,'remaining_qty'=>min($quantity, max(0, $after)),'unit_cost'=>$cost,'currency'=>$currency,'source_movement_id'=>$movement,'notes'=>$reason!==''?$reason:null,'created_by'=>$actor]) || $db->affectedRows() !== 1) {
                    $rawErrors = $batches->errors();
                    $errorFields = is_array($rawErrors) ? array_keys($rawErrors) : [];
                    log_message('error', 'Inventory batch insert failed: event=INVENTORY_BATCH_INSERT_FAILED fields={fields}', [
                        'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
                    ]);
                    throw new \RuntimeException('Failed to record received batch.');
                }
                $batchId = InventoryStockService::integer($batches->getInsertID());
                if (!(new \App\Models\InventoryStockMovementModel($db))->where(['clinic_id'=>$clinicId,'inventory_id'=>$id,
                    'movement_type'=>'receive_stock','batch_id'=>null])->update($movement,['batch_id'=>$batchId])
                    || $db->affectedRows() !== 1) {
                    throw new \RuntimeException('Failed to link receipt movement to batch.');
                }
            }
            $logger = new ActivityLogger(new \App\Models\ActivityLogModel($this->db));
            if (!$logger->logInventoryActivity('receive_stock',$id,"Stock received for '{$row['item_name']}' - Qty: {$quantity}, Unit Cost: ".settings()->getCurrencySymbol().number_format($cost,2).($reason!==''?", Ref: {$reason}":''))) {
                throw new \RuntimeException('Cannot audit stock receipt.');
            }
            return ['new_quantity'=>$after,'batch_id'=>$batchId,'movement_id'=>$movement];
        });
    }

    public function adjust(int $clinicId, $id, $quantity, string $type, string $reason, ?int $actor, ?string $reviewed = null): int
    {
        $id = self::integer($id);
        $quantity = self::integer($quantity);
        if (!in_array($type, ['add','subtract'], true)) {
            throw new \DomainException('Adjustment type must be add or subtract.');
        }
        return $this->transaction($clinicId, function () use ($clinicId,$id,$quantity,$type,$reason,$actor,$reviewed) {
            // Internal adjustments use the locked balance. Web forms always pass their reviewed revision.
            $row = $reviewed === null ? $this->lockRow($clinicId, $id) : $this->lockReviewedRow($clinicId, $id, $reviewed);
            $before = (int) $row['quantity'];
            $delta = $type === 'add' ? $quantity : -$quantity;
            $after = $before + $delta;
            if ($after < 0 && $delta < 0) {
                throw new \DomainException('Insufficient stock or quantity exceeds the supported range.');
            }
            $this->writeQuantity($clinicId,$row,$after);
            (new InventoryMovementService($this->db))->record($clinicId,$id,$type==='add'?'manual_adjust_in':'manual_adjust_out',$delta,$before,$after,self::unitCost($row['unit_price'] ?? null),'inventory_adjustment',$id,$reason,$actor);
            return $after;
        });
    }
}
