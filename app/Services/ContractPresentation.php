<?php

declare(strict_types=1);

namespace App\Services;

/** One patient-facing projection for the kiosk, agreement review, and printable copy. */
final class ContractPresentation
{
    public static function total(array $contract): string
    {
        $currency = trim((string) ($contract['currency'] ?? ''));
        $amount = $contract['total_cost'] ?? null;
        if (!is_numeric($amount)) return lang('Studio.crUnknown');
        return ($currency !== '' ? $currency : lang('Studio.crItemsUnit')) . ' ' . number_format((float) $amount, 2);
    }

    public static function status(array $contract): string
    {
        return match ($contract['status'] ?? '') {
            'signed' => lang('Studio.crSigned'),
            'draft' => lang('Studio.crDraft'),
            '' => lang('Studio.crUnknown'),
            default => $contract['status'],
        };
    }

    /** Receives an already decoded drawing. Never substitute the current patient chart. */
    public static function fromSnapshot(?array $snapshot): array
    {
        if (!empty($snapshot['svg_snapshot'])) {
            return ['snapshot_svg'=>$snapshot['svg_snapshot'], 'chart_state'=>'image', 'conditions'=>[]];
        }

        $raw = (string) ($snapshot['data_snapshot_json'] ?? '');
        $rows = json_decode($raw);
        $state = $raw === '' ? 'missing' : (!is_array($rows) ? 'unreadable' : 'empty');
        $conditions = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_object($row) || !is_string($row->condition_type ?? null) || $row->condition_type === ''
                || !is_scalar($row->tooth_number ?? '--') || !is_scalar($row->condition_description ?? '')
                || !is_scalar($row->treatment_notes ?? '')) {
                $state = 'unreadable';
                continue;
            }
            // Retain the existing consent scope, including the single patient-facing note.
            if ($row->condition_type === 'healthy') {
                if ($state !== 'unreadable') $state = 'noConditions';
                continue;
            }
            $description = (string) ($row->condition_description ?? '');
            $conditions[] = [
                'tooth'=>$row->tooth_number ?? '--',
                'condition'=>str_replace('_', ' ', $row->condition_type),
                'notes'=>$description !== '' ? $description : ($row->treatment_notes ?? '—'),
            ];
        }
        if ($conditions && $state !== 'unreadable') $state = 'recorded';
        return ['snapshot_svg'=>null, 'chart_state'=>$state, 'conditions'=>$conditions];
    }

    public static function message(string $state): ?string
    {
        return match ($state) {
            'image', 'recorded' => null,
            'empty' => lang('Studio.cbEmptyChart'),
            'noConditions' => lang('Studio.cbAllHealthy'),
            'unreadable' => lang('Studio.crChartUnavailable'),
            default => lang('Studio.crNoSnapshot'),
        };
    }
}
