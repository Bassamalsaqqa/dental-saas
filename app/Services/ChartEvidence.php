<?php

namespace App\Services;

final class ChartEvidence
{
    // Zero-based native shape indices measured from the full chart in both directions.
    // Each quadrant repeats this order. Only valid with the byte-pinned template below.
    public const SHAPES = [0, 0, 0, 105, 33, 23, 0, 33];

    public const COLORS = [
        'healthy' => '#10b981', 'cavity' => '#fbbf24', 'filling' => '#3b82f6',
        'crown' => '#a855f7', 'root_canal' => '#ec4899', 'extracted' => '#ef4444',
        'implant' => '#6366f1', 'bridge' => '#0ea5e9', 'partial_denture' => '#f97316',
        'full_denture' => '#f59e0b', 'other' => '#6b7280',
    ];

    public static function labels(): array
    {
        $labels = [];
        foreach (self::COLORS as $key => $_) {
            $labels[$key] = lang('UI.patientCondition' . str_replace(' ', '', ucwords(str_replace('_', ' ', $key))));
        }
        return $labels;
    }

    // Validate each layer independently. An explicit visit finding may replace a baseline key.
    public static function valid(array $rows): bool
    {
        $seen = [];
        foreach ($rows as $row) {
            $key = $row['tooth_number'] ?? null;
            $condition = $row['condition_type'] ?? null;
            if (!is_array($row) || (!is_int($key) && !is_string($key))
                || !preg_match('/^[1-9][0-9]?$/D', (string) $key) || $key > 32 || isset($seen[$key])
                || !is_string($condition) || !isset(self::COLORS[$condition])) {
                return false;
            }
            foreach (['condition_description','treatment_notes','treatment_status','treatment_date'] as $field) {
                if (isset($row[$field]) && !is_string($row[$field])) {
                    return false;
                }
            }
            $seen[$key] = true;
        }
        return true;
    }

    public static function history(string $json): ?array
    {
        // Preserve the distinction between an empty object and an empty list.
        $items = json_decode($json);
        if (!is_array($items)) {
            return null;
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_object($item)) {
                return null;
            }
            $rows[] = (array) $item;
        }
        return self::valid($rows) ? $rows : null;
    }

    public static function attention(?string $status): string
    {
        return match ($status) {
            'completed' => lang('Studio.chartCompleted'),
            'pending' => lang('Studio.chartPending'),
            'needs_attention' => lang('Studio.chartNeedsAttention'),
            'in_progress' => lang('Studio.chartInProgress'),
            default => '—',
        };
    }

    public static function secondary(int $key): int
    {
        return $key + 10 + 2 * intdiv($key - 1, 8);
    }

    /** The same stored groups drive the picker, condition table and print. */
    public static function positions(): array
    {
        return array_map(
            static fn(string $side): string => lang('Studio.chartPosition' . $side),
            ['UpperRight', 'UpperLeft', 'LowerLeft', 'LowerRight']
        );
    }

    /** Examination archives can be reopened without access to the full patient chart. */
    public static function examinationFinding(array $row): array
    {
        $key = (int) $row['tooth_number'];
        return [
            'Examination.tooth' => $key . ' (FDI ' . self::secondary($key) . ')',
            'UI.patientConditionType' => lang('UI.patientCondition' . str_replace(' ', '', ucwords(str_replace('_', ' ', $row['condition_type'])))),
            'UI.patientConditionDescription' => $row['condition_description'] ?? null,
        ];
    }

    /** Supplementary chart details require access to the patient file. */
    public static function finding(array $row): array
    {
        $fields = self::examinationFinding($row) + [
            'Studio.chartTreatmentNotes' => $row['treatment_notes'] ?? null,
            'Studio.chartTreatmentStatus' => self::attention($row['treatment_status'] ?? null),
        ];
        if (!empty($row['treatment_date'])) {
            $fields['Studio.chartRecordedDate'] = $row['treatment_date'];
        }
        return $fields;
    }

    public static function preview(array $rows): string
    {
        if (!$rows || !self::valid($rows) || !class_exists(\DOMDocument::class)) {
            return '';
        }
        $source = self::template();
        $document = new \DOMDocument();
        if (!$source || !$document->loadXML($source, LIBXML_NONET)) {
            return '';
        }
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.w3.org/2000/svg');
        foreach ($rows as $row) {
            $number = (int) $row['tooth_number'];
            $condition = $row['condition_type'];
            if ($condition === 'healthy') {
                continue;
            }
            $groups = $xpath->query("//s:g[@id='tooth-{$number}']");
            if ($groups->length !== 1) {
                return '';
            }
            $group = $groups->item(0);
            $shapes = $xpath->query('.//s:path | .//s:polygon | .//s:rect | .//s:circle | .//s:ellipse', $group);
            $base = $shapes->item(self::SHAPES[($number - 1) % 8]);
            if (!$base instanceof \DOMElement || !$base->hasAttribute('d')) {
                return '';
            }
            $overlay = $base->cloneNode(true);
            $overlay->removeAttribute('id');
            $overlay->setAttribute('class', 'tooth-overlay');
            $overlay->setAttribute('fill', self::COLORS[$condition]);
            $overlay->setAttribute('opacity', '0.28');
            $group->appendChild($overlay);
        }
        return (string) $document->saveXML($document->documentElement);
    }

    public static function template(): string
    {
        $path = APPPATH . 'Views/odontogram/odontogram.svg';
        $svg = is_readable($path) ? file_get_contents($path) : false;
        if (!$svg || hash('sha256', $svg) !== 'bde54c7242673ea1fcb8d535e2da61dbff89620bea376ec4ebd35b2bea818917') {
            return '';
        }
        return preg_replace('/<\?xml.*?\?>/i', '', $svg, 1);
    }
}
