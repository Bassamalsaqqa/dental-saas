<?php

declare(strict_types=1);

namespace App\Services;

/** Changes to unsigned drafts only. The signing service still owns locks, revisions and audit. */
final class TreatmentContractDraft
{
    public const CURRENCIES = ['ILS', 'USD', 'JOD', 'EUR', 'GBP'];
    private const TERMS = ['notes', 'terms_conditions', 'payment_terms', 'duration_plan', 'cost_details'];
    private const CHART_FIELDS = ['tooth_number', 'condition_type', 'condition_description', 'treatment_notes', 'treatment_status'];

    /** The last field in the editor is omitted by PHP when input limits truncate a request. */
    public static function requireComplete(array $post, bool $editing): void
    {
        if ($editing && (array_key_exists('odontogram_json', $post) || array_key_exists('odontogram_svg', $post))) {
            throw new \DomainException('CONTRACT_EDITOR_CHANGED');
        }
        if (($post['draft_complete'] ?? null) !== '1') {
            throw new \DomainException('CONTRACT_FORM_INCOMPLETE');
        }
    }

    /** Preserve omitted values, literal "0", whitespace and the original line endings of unchanged text. */
    public static function terms(array $post, array $stored = []): array
    {
        $changes = [];
        foreach (self::TERMS as $field) {
            if (!array_key_exists($field, $post)) continue;
            if (!is_string($post[$field])) throw new \DomainException('CONTRACT_TERMS_INVALID');
            if (self::sameText($post[$field], $stored[$field] ?? null)) continue;
            $value = trim($post[$field]);
            $changes[$field] = $value === '' ? null : $value;
        }
        return $changes;
    }

    private static function sameText(string $submitted, ?string $before): bool
    {
        $lines = static fn(string $text): string => str_replace(["\r\n", "\r"], "\n", $text);
        return $lines($submitted) === $lines($before ?? '');
    }

    /** A manual total remains authoritative. An omitted edit must not reset the stored total or unit. */
    public static function fields(array $post, string $base, array $stored = []): array
    {
        $changes = self::terms($post, $stored);
        if (!$stored || array_key_exists('currency', $post)) {
            $currency = $post['currency'] ?? $base;
            if (!is_string($currency)) throw new \DomainException('CONTRACT_CURRENCY_INVALID');
            if (!$stored && $currency === '') $currency = $base;
            if ($currency !== ($stored['currency'] ?? null)) {
                if (!in_array($currency, self::CURRENCIES, true) && $currency !== $base) {
                    throw new \DomainException('CONTRACT_CURRENCY_INVALID');
                }
                $changes['currency'] = $currency;
            }
        }

        if (!$stored || array_key_exists('total_cost', $post)) {
            $total = $post['total_cost'] ?? '';
            if ($total !== '' && (!is_scalar($total) || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', (string) $total))) {
                throw new \DomainException('CONTRACT_TOTAL_INVALID');
            }
            if ($total === '') {
                $total = 0;
                foreach ($post['items'] ?? [] as $item) {
                    $total += (int) ($item['qty'] ?? 1) * (float) ($item['price'] ?? 0);
                }
            }
            if (!is_numeric($total) || !is_finite((float) $total) || $total < 0 || $total > 99999999.99) {
                throw new \DomainException('CONTRACT_TOTAL_INVALID');
            }
            $total = round((float) $total, 2);
            if (!isset($stored['total_cost']) || (float) $stored['total_cost'] !== $total) {
                $changes['total_cost'] = $total;
            }
        }
        return $changes;
    }

    /** Match every existing ID once. No inferred removals or updates to untouched values. */
    public static function lines(array $post, array $stored = [], bool $editing = false): array
    {
        $existing = array_column($stored, null, 'id');
        $remove = $writes = [];
        $removed = $post['removed_item_ids'] ?? [];
        $items = $post['items'] ?? [];
        if (!is_array($removed) || !is_array($items)) throw new \DomainException('CONTRACT_ITEMS_INCOMPLETE');
        foreach ($removed as $id) {
            self::requireLine($id, $existing, $remove);
            $remove[(int) $id] = true;
        }

        $used = $remove;
        $line = 0;
        foreach ($items as $item) {
            $line++;
            if (!is_array($item) || array_filter($item, static fn($value) => !is_scalar($value))) {
                throw new \DomainException('CONTRACT_ITEMS_INCOMPLETE');
            }
            $id = $item['id'] ?? '';
            if ($id !== '') {
                self::requireLine($id, $existing, $used);
                $used[(int) $id] = true;
            }
            if (!$editing) $item += ['qty'=>1, 'price'=>0, 'description'=>'', 'code'=>'', 'tooth'=>''];
            if (!isset($item['qty'], $item['price'], $item['code'], $item['tooth'], $item['description'])) {
                throw new \DomainException('CONTRACT_ITEMS_INCOMPLETE');
            }
            // Only an already stored zero may stay zero. Do not force a price change to edit a note.
            $oldZero = $id !== '' && (string) ($existing[$id]['qty'] ?? '') === '0';
            if (!preg_match('/^[0-9]+(?:\.0+)?$/D', (string) $item['qty'])
                || (float) $item['qty'] > 2147483647 || (!$oldZero && (int) $item['qty'] < 1)) {
                throw new \DomainException('CONTRACT_QUANTITY_INVALID', $line);
            }
            if (!preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', (string) $item['price']) || (float) $item['price'] > 99999999.99) {
                throw new \DomainException('CONTRACT_PRICE_INVALID', $line);
            }
            $values = ['qty'=>(int) $item['qty'], 'price'=>$item['price']];
            foreach (['code'=>'procedure_code', 'tooth'=>'tooth_no', 'description'=>'description'] as $input => $key) {
                $text = (string) $item[$input];
                if ($id === '') {
                    $values[$key] = trim($text) === '' ? null : trim($text);
                } elseif (!self::sameText($text, $existing[$id][$key] ?? null)) {
                    $values[$key] = $text;
                }
            }
            if ($id !== '') {
                foreach (['qty', 'price'] as $key) {
                    if ((string) (0 + $existing[$id][$key]) === (string) (0 + $values[$key])) unset($values[$key]);
                }
            }
            if ($values) $writes[] = [(int) $id, $values];
        }
        if (count($used) !== count($existing)) throw new \DomainException('CONTRACT_ITEMS_INCOMPLETE');
        return ['writes'=>$writes, 'remove'=>array_keys($remove)];
    }

    private static function requireLine(mixed $id, array $existing, array $used): void
    {
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
            || !isset($existing[(int) $id]) || isset($used[(int) $id])) {
            throw new \DomainException('CONTRACT_ITEMS_INCOMPLETE');
        }
    }

    /** A missing or deliberately empty frozen chart must never fall back to today's findings. */
    public static function chart(?array $snapshot): array
    {
        $raw = (string) ($snapshot['data_snapshot_json'] ?? '');
        if ($raw === '') {
            return ['state'=>!empty($snapshot['svg_snapshot']) ? 'image' : 'missing', 'rows'=>[]];
        }
        $rows = ChartEvidence::history($raw);
        if ($rows === null) return ['state'=>'unreadable', 'rows'=>[]];
        return ['state'=>$rows ? 'saved' : 'empty', 'rows'=>self::editableRows($rows)];
    }

    public static function editableRows(array $source): array
    {
        $keys = array_flip(self::CHART_FIELDS);
        $rows = [];
        foreach ($source as $row) {
            $rows[] = array_intersect_key($row, $keys);
        }
        return $rows;
    }

    /**
     * A full chart from an older browser is not an instruction to replace the snapshot.
     * Merge explicitly confirmed teeth into the locked evidence. Never remove other teeth
     * or replace a saved drawing with text findings without separate acknowledgement.
     */
    public static function chartChanges(?array $snapshot, array $post): ?array
    {
        $json = $post['changed_teeth'] ?? '';
        if ($json === '') return null;
        $patch = is_string($json) ? ChartEvidence::history($json) : null;
        if ($patch === null) throw new \DomainException('CONTRACT_CHART_INVALID');
        if (!$patch) return null;

        $raw = (string) ($snapshot['data_snapshot_json'] ?? '');
        $stored = $raw === '' ? [] : ChartEvidence::history($raw);
        if ($stored === null) throw new \DomainException('CONTRACT_CHART_UNREADABLE');
        $before = array_column($stored, null, 'tooth_number');
        $rows = $before;
        foreach ($patch as $row) {
            $id = (int) $row['tooth_number'];
            $keepStatus = isset($before[$id]) && ($row['treatment_status'] ?? null) === ($before[$id]['treatment_status'] ?? null);
            if (!$keepStatus && !in_array($row['treatment_status'] ?? '', ['pending', 'in_progress', 'completed', 'needs_attention'], true)) {
                throw new \DomainException('CONTRACT_CHART_INVALID');
            }
            $rows[$id] ??= ['tooth_number'=>$id];
            foreach (self::CHART_FIELDS as $field) {
                if ($field === 'tooth_number' || ($field === 'treatment_status' && $keepStatus)) continue;
                if (!is_string($row[$field] ?? null)) throw new \DomainException('CONTRACT_CHART_INVALID');
                if (!isset($before[$id]) || !self::sameText($row[$field], $rows[$id][$field] ?? null)) {
                    $rows[$id][$field] = $row[$field];
                }
            }
        }
        if ($rows === $before) return null;
        if (!empty($snapshot['svg_snapshot']) && ($post['replace_drawing'] ?? '') !== '1') {
            throw new \DomainException('CONTRACT_DRAWING_CONFIRMATION_REQUIRED');
        }
        return [
            'data_snapshot_json'=>json_encode(array_values($rows), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'svg_snapshot'=>null,
        ];
    }
}
