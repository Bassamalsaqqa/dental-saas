<?php

namespace App\Services;

use App\Models\InventoryModel;

final class TreatmentStock
{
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

    private static function available(int $clinicId, $model, bool $withExpiry)
    {
        return $model->select('id, item_name, quantity, unit, unit_price'.($withExpiry ? ', status, expiry_date' : ''))
            ->where('clinic_id', $clinicId)
            ->where('status', 'active')
            ->where('quantity >', 0);
    }

    /** One extra row answers whether another page exists without counting the catalogue. */
    public static function page(int $clinicId, $model, string $query, int $page, bool $withExpiry = false): array
    {
        $stock = self::available($clinicId, $model, $withExpiry);
        if (trim($query) !== '') {
            $stock->like('item_name', trim($query));
        }
        return $stock->orderBy('item_name', 'ASC')->orderBy('id', 'ASC')->findAll(6, ($page - 1) * 5);
    }

    public static function selected(int $clinicId, $rows, $model = null, bool $withExpiry = false): array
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
        $items = self::available($clinicId, $model ?? new InventoryModel(), $withExpiry)->whereIn('id', array_values($ids))->findAll(count($ids));
        return array_column($items, null, 'id');
    }
}
