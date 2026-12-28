<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AppointmentModel;
use DateTimeImmutable;

final class ClinicAssistantReads
{
    public static function visits(AppointmentModel $model, int $clinic, DateTimeImmutable $now, string $intent, bool $ar): string
    {
        if (!in_array($intent, ['remaining','tomorrow'], true) || $clinic < 1) throw new \InvalidArgumentException();
        $tomorrow = $intent === 'tomorrow';
        $date = ($tomorrow ? $now->modify('+1 day') : $now)->format('Y-m-d');
        $time = $tomorrow ? '16:00' : $now->format('H:i');
        $count = $model->countScheduledFrom($clinic, $date, $time . ':00');
        $asOf = $now->format('Y-m-d H:i');
        return $ar ? "المواعيد المجدولة والمؤكدة · $date من $time · $count · آخر تحديث $asOf"
            : "Scheduled and confirmed · $date from $time · $count · checked $asOf";
    }

    /** ISO week to date and matching weekdays in the preceding week, in clinic time. */
    public static function periods(array $query, DateTimeImmutable $now): array
    {
        $weekly = !empty($query['week']);
        $first = $weekly ? $now->modify('monday this week') : $now;
        $periods = [[$first->format('Y-m-d'), $now->format('Y-m-d')]];
        if ($query['compare']) {
            $offset = $weekly ? '-7 days' : '-1 day';
            $periods[] = [$first->modify($offset)->format('Y-m-d'), $now->modify($offset)->format('Y-m-d')];
        }
        return $periods;
    }

    public static function report(array $query, DateTimeImmutable $now, bool $ar, callable $receipts, callable $outstanding): string
    {
        $lines = [$ar ? 'دفعات المرضى قبل الاسترداد والإلغاء' : 'Patient payments before refunds and voids'];
        $unknown = $ar ? 'غير متاح' : 'Unavailable';
        $method = $query['cash'] ? ($ar ? 'نقدي' : 'Cash') : ($ar ? 'كل الطرق' : 'All methods');
        $today = $now->format('Y-m-d');
        if (!empty($query['week'])) {
            $lines[] = $ar ? 'من الإثنين حتى اليوم · اليوم غير مكتمل' : 'Monday to date · today is incomplete';
        }
        foreach (self::periods($query, $now) as [$start, $end]) {
            $day = $start === $end ? $end : "$start – $end";
            try {
                $row = $receipts($start, $end);
                $amount = $row[$query['cash'] ? 'cash' : 'total'] ?? null;
                $unit = $row['currency'] ?? null;
                $value = is_numeric($amount) && is_finite((float)$amount) && $amount >= 0
                    && is_string($unit) && preg_match('/^[A-Z]{3}$/D', $unit)
                    ? number_format((float)$amount, 2, '.', '') . ' ' . $unit : $unknown;
            } catch (\Throwable) {
                $value = $unknown;
            }
            $lines[] = "$day · $method · $value";
        }
        if ($query['due']) {
            try {
                $value = $outstanding($today) ?? $unknown;
            } catch (\Throwable) {
                $value = $unknown;
            }
            $lines[] = ($ar ? 'الفواتير المفتوحة حتى ' : 'Open invoices as of ') . "$today · $value";
            $lines[] = $ar ? 'أرصدة المرضى الدائنة منفصلة وغير متاحة هنا.' : 'Patient credits are separate and unavailable here.';
        }
        return implode("\n", $lines) . "\n" . $now->format('Y-m-d H:i');
    }
}
