<?php

namespace App\Services;

use App\Models\InventoryModel;
use App\Models\InventoryBatchModel;
use App\Models\SettingsModel;
use App\Libraries\RecordRevision;
use App\Libraries\TreatmentCatalog;

final class TreatmentStock
{
    public static function usageErrorKeys(bool $canViewCost): array
    {
        $keys = ['Inventory.stockItemMissing', 'Inventory.usageQuantityHint',
            'Treatment.materialDateRequired', 'Treatment.materialItemRequired'];
        if ($canViewCost) {
            $keys[] = 'Inventory.usagePriceInvalid';
            $keys[] = 'Inventory.usageCostLimit';
        }
        return $keys;
    }

    public static function usageErrorKey(string $message, bool $canViewCost): string
    {
        foreach (self::usageErrorKeys($canViewCost) as $key) {
            if ($message === lang($key)) return $key;
        }
        return 'Treatment.checkMaterials';
    }

    public static function usageError(string $message, bool $canViewCost): string
    {
        return lang(self::usageErrorKey($message, $canViewCost));
    }

    public static function historyAvailable($db): bool
    {
        return $db->tableExists('inventory_usage');
    }

    public static function canRecord($db): bool
    {
        return self::historyAvailable($db) && $db->tableExists('inventory')
            && $db->tableExists('inventory_stock_movements') && $db->tableExists('inventory_batches');
    }

    private static function presetKey(int $actor, string $type): string
    {
        return "treatment_materials_{$actor}_{$type}";
    }

    /** Only item IDs and quantities are reusable. Notes, costs and patient data belong to one visit. */
    public static function completion(int $clinic, int $actor, array $record, bool $additional): array
    {
        $type = (string) $record['treatment_type'];
        $known = !$additional && isset(TreatmentCatalog::all()[$type]);
        $rows = $known ? (new SettingsModel())->getSetting(self::presetKey($actor, $type), []) : [];
        if (!is_array($rows)) $rows = [];
        return [
            'record'=>$record, 'additional'=>$additional,
            'usageRows'=>$rows ?: [['item_id'=>'', 'quantity'=>'']],
            'inventory_items'=>self::selected($clinic, $rows),
            'presetRevision'=>$known ? RecordRevision::of('materials', [$clinic, $actor, $type], $rows) : null,
        ];
    }

    /** The stock write already holds the clinic lock. A stale preference must not overwrite a newer one. */
    public static function remember($db, int $clinic, int $actor, string $type, array $lines, mixed $revision): void
    {
        if (!isset(TreatmentCatalog::all()[$type]) || (int)session('active_clinic_id') !== $clinic || !$db->transDepth) {
            throw new \RuntimeException('Missing materials context.');
        }
        $key = self::presetKey($actor, $type);
        $table = $db->escapeIdentifiers($db->prefixTable('settings'));
        $row = $db->query("SELECT setting_value FROM $table WHERE clinic_id = ? AND setting_key = ? FOR UPDATE",
            [$clinic, $key])->getRowArray();
        $old = $row ? json_decode($row['setting_value'], true, 512, JSON_THROW_ON_ERROR) : [];
        if (!RecordRevision::matches($revision, RecordRevision::of('materials', [$clinic, $actor, $type], $old))) {
            throw new ClinicalRecordChanged();
        }
        $items = array_map(static fn($item) => ['item_id'=>$item['item_id'], 'quantity'=>$item['quantity_used']], $lines);
        if (!(new SettingsModel($db))->setSetting($key, $items, 'json')) {
            throw new \RuntimeException('Could not save material defaults.');
        }
    }

    public static function drawerDraft(int $patientId): array
    {
        if (old('source_modal', '', false) !== 'patient_treatment_drawer'
            || ClinicSchedulingSettings::positiveInt(old('patient_id', null, false)) !== $patientId) {
            return [];
        }
        $draft = [];
        foreach ([
            'treating_user_id', 'procedure_intent', 'treatment_type', 'tooth_number', 'start_date',
            'estimated_duration', 'description', 'usage_enabled', 'usage_date', 'usage_notes',
            'charge_enabled', 'charge_procedure_name', 'charge_status', 'charge_quantity',
            'charge_currency', 'charge_unit_price', 'charge_discount_amount', 'charge_tax_amount',
            'charge_provider_type', 'charge_provider_user_id', 'charge_provider_name_snapshot', 'charge_notes',
        ] as $key) {
            $value = old($key, null, false);
            if (is_scalar($value)) {
                $draft[$key] = $value;
            }
        }
        foreach ((array) old('usage_items', [], false) as $row) {
            if (is_array($row)) {
                $draft['usage_items'][] = array_filter(array_intersect_key($row, ['item_id'=>true, 'quantity'=>true]), 'is_scalar');
            }
        }
        return $draft;
    }

    private static function available(int $clinicId, $model)
    {
        return $model->select('id, item_name, quantity, unit, unit_price, status, expiry_date')
            ->where('clinic_id', $clinicId)
            ->where('status', 'active');
    }

    /** One extra row answers whether another page exists without counting the catalogue. */
    public static function page(int $clinicId, $model, string $query, int $page): array
    {
        $stock = self::available($clinicId, $model);
        if (trim($query) !== '') {
            $stock->like('item_name', trim($query));
        }
        return $stock->orderBy('item_name', 'ASC')->orderBy('id', 'ASC')->findAll(6, ($page - 1) * 5);
    }

    public static function selected(int $clinicId, $rows, $model = null, bool $raw = false): array
    {
        $ids = [];
        foreach ((array) $rows as $row) {
            $id = \App\Services\ClinicSchedulingSettings::positiveInt($row['item_id'] ?? null);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }
        if (!$ids) {
            return [];
        }
        $model ??= new InventoryModel();
        $items = self::available($clinicId, $model)->whereIn('id', array_values($ids))->findAll(count($ids));
        if (!$raw && $items) {
            $warnings = InventoryUsageOptions::alerts($clinicId, $items, new InventoryBatchModel($model->db),
                (new ClinicSchedulingSettings($model->db))->today($clinicId));
            foreach ($items as &$item) $item['warning'] = InventoryUsageOptions::warningText($warnings[$item['id']] ?? []);
        }
        return array_column($items, null, 'id');
    }
}
