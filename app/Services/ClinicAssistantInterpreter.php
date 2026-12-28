<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Offline adapter contract. The trusted fixture supplies a redacted excerpt, a
 * purpose-specific processor and its timeout. No provider URL or network client.
 * An interpretation can suggest a task, never select a patient or authorize a post.
 */
final class ClinicAssistantInterpreter
{
    public function __construct(private readonly \Closure $processor, private readonly int $timeoutMs = 2000)
    {
        if ($timeoutMs < 1 || $timeoutMs > 4000) throw new \InvalidArgumentException();
    }

    public function suggest(string $purpose, string $excerpt, array $allowed): array
    {
        $unknown = ['intent'=>'clarify'];
        if (PHP_SAPI !== 'cli' || !in_array($purpose, ['language','speech','purchase_document'], true)
            || trim($excerpt) === '' || strlen($excerpt) > 1200 || !preg_match('//u', $excerpt)) return $unknown;
        $start = hrtime(true);
        try {
            $json = ($this->processor)($purpose, $excerpt, $this->timeoutMs);
            if (!is_string($json) || strlen($json) > 2048 || hrtime(true)-$start > $this->timeoutMs*1000000) return $unknown;
            $fields = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
            if (!is_array($fields)) return $unknown;
            if ($purpose === 'purchase_document') {
                if (array_diff(array_keys($fields), ['total','paid','currency','date','reference'])
                    || !in_array($fields['currency'] ?? null, FinanceBookedCurrency::UNITS, true) || !is_string($fields['total'] ?? null)
                    || !preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,2})?$/D', $fields['total'])
                    || !is_string($fields['reference'] ?? null) || !preg_match('/^[A-Za-z0-9-]{1,48}$/D', $fields['reference'])
                    || !is_string($fields['date'] ?? null) || !ClinicSchedulingSettings::validDate($fields['date'])
                    || (isset($fields['paid']) && (!is_string($fields['paid']) || !preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,2})?$/D', $fields['paid'])))) return $unknown;
                $query = ClinicAssistantLanguage::parse('stock purchase '.$fields['total'].' '.$fields['currency']
                    . (isset($fields['paid']) ? ' paid '.$fields['paid'] : ''));
                if ($query['intent'] !== 'purchase') return $unknown;
                $query += ['date'=>$fields['date'],'reference'=>$fields['reference']];
            } elseif (isset($fields['intent'])) {
                // A processor can map unseen phrasing directly to this bounded read contract.
                // It has no authority over accounts, subjects, clinic time, routes or writes.
                $query = self::readIntent($fields);
                if ($query === null) return $unknown;
            } else {
                if (array_keys($fields) !== ['phrase'] || !is_string($fields['phrase'])) return $unknown;
                $query = ClinicAssistantLanguage::parse($fields['phrase']);
                if (!in_array($query['intent'], ['remaining','tomorrow','report','stock'], true)) return $unknown;
            }
            if (!in_array($query['intent'], $allowed, true)) return $unknown;
            return $query + ['reviewRequired'=>true,'simulated'=>$purpose];
        } catch (\Throwable) {
            return $unknown;
        }
    }

    private static function readIntent(array $fields): ?array
    {
        if (in_array($fields['intent'], ['remaining','tomorrow','stock'], true)) {
            return count($fields) === 1 ? $fields : null;
        }
        if ($fields['intent'] !== 'report' || count($fields) !== 5
            || !in_array($fields['period'] ?? null, ['today','week_to_date'], true)
            || !in_array($fields['method'] ?? null, ['cash','all'], true)
            || !is_bool($fields['compare'] ?? null) || !is_bool($fields['due'] ?? null)) return null;
        return ['intent'=>'report', 'cash'=>$fields['method'] === 'cash', 'compare'=>$fields['compare'],
            'due'=>$fields['due'], 'week'=>$fields['period'] === 'week_to_date'];
    }
}
