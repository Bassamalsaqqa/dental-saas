<?php

namespace App\Services;

use App\Libraries\TreatmentCatalog;
use App\Models\InventoryBatchModel;
use App\Models\InventoryModel;
use App\Models\TreatmentModel;

/** Share the same labels and lot evidence between search and a rejected entry. */
final class InventoryUsageOptions
{
    public function __construct(
        private int $clinicId,
        private string $today,
        private InventoryModel $stock,
        private InventoryBatchModel $batches,
        private bool $showStock = true
    ) {
    }

    public function selected(array $rows, mixed $treatmentId): array
    {
        $items = TreatmentStock::selected($this->clinicId, $rows, $this->stock, true);
        $id = ClinicSchedulingSettings::positiveInt($treatmentId);
        $treatment = $id ? (new TreatmentModel())->usageOptions($this->clinicId, '', 1, $id) : [];
        return [
            'stockOptions' => array_column($this->stockLabels($items), null, 'id'),
            'treatmentOption' => $treatment ? self::treatmentLabel($treatment[0]) : null,
        ];
    }

    public function page(string $lookup, string $term, int $page): array
    {
        if ($lookup === 'treatments') {
            $rows = (new TreatmentModel())->usageOptions($this->clinicId, trim($term), $page);
            $options = array_map(self::treatmentLabel(...), array_slice($rows, 0, 5));
        } else {
            $rows = TreatmentStock::page($this->clinicId, $this->stock, $term, $page);
            $options = $this->stockLabels(array_slice($rows, 0, 5));
        }
        return ['results' => $options, 'pagination' => ['more' => count($rows) > 5]];
    }

    private static function treatmentLabel(array $row): array
    {
        $name = trim($row['first_name'].' '.$row['last_name']);
        return [
            'id' => $row['id'],
            'text' => implode(' · ', [$name, TreatmentCatalog::recordName($row), "\u{2066}".$row['treatment_id']."\u{2069}"]),
        ];
    }

    /** Read all selected lots together, before withdrawal can deplete the last dated batch. */
    public static function alerts(int $clinic, array $items, InventoryBatchModel $batches, string $today): array
    {
        $lots = $batches->expiryByItem($clinic, array_column($items, 'id'));
        $results = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $summary = $lots[$id] ?? [];
            $warnings = [];
            if ($summary && (int) $summary['recorded_qty'] !== (int) $item['quantity']) {
                $warnings['batchStockChanged'] = null;
            } else {
                $row = $item + $summary;
                foreach (InventoryBatchModel::expiryAlerts($row, $today) as $date => $message) {
                    $warnings[$message] = $row[$date];
                }
            }
            if ($warnings) $results[$id] = $warnings;
        }
        return $results;
    }

    public static function warningText(array $alerts): string
    {
        $messages = [];
        foreach ($alerts as $key=>$date) {
            $messages[] = lang('Inventory.'.$key).($date ? " \u{2066}".$date."\u{2069}" : '');
        }
        return implode(' · ', $messages);
    }

    private function stockLabels(array $items): array
    {
        $warnings = self::alerts($this->clinicId, $items, $this->batches, $this->today);
        $results = [];
        foreach ($items as $item) {
            $id = (int)$item['id'];
            $quantity = (int) $item['quantity'];
            $unit = (string) $item['unit'];
            $key = 'Inventory.unit'.ucfirst($unit);
            $unitLabel = $unit !== '' && lang($key) !== $key ? lang($key) : $unit;
            $results[] = [
                'id' => $id,
                'text' => $item['item_name']." · \u{2066}#".$id."\u{2069} · ".($this->showStock ? $quantity.' ' : '').$unitLabel,
                ...($this->showStock ? ['quantity'=>$quantity, 'price'=>$item['unit_price']] : []),
                'warning' => self::warningText($warnings[$id] ?? []),
            ];
        }
        return $results;
    }
}
