<?php

namespace App\Services;

/** Validate parallel form columns without rewriting the raw checkout request. */
final class ProviderAllocationInput
{
    private const CREATE_FIELDS = [
        'provider_split_enabled', 'provider_type', 'provider_user_id', 'provider_name_snapshot',
        'provider_split_mode', 'provider_split_value', 'provider_split_notes', 'provider_mark_paid_now',
        'provider_paid_amount', 'provider_paid_method', 'provider_paid_date',
    ];

    public static function createDraft(array $post, int $clinic, int $actor): array
    {
        $patient = $post['patient_id'] ?? null;
        if ($clinic <= 0 || $actor <= 0 || !is_scalar($patient) || !self::positiveId((string) $patient)
            || !is_string($post['source_modal'] ?? null) || !is_string($post['transaction_type'] ?? null)
            || !self::validShape($post)) {
            return [];
        }
        return [
            'scope' => [$clinic, $actor, (string) $patient, $post['source_modal'], $post['transaction_type']],
            'fields' => array_intersect_key($post, array_flip(self::CREATE_FIELDS)),
        ];
    }

    public static function restoredCreateDraft(array $picker): array
    {
        if (!$picker['restore']) {
            return [];
        }
        $draft = session()->getFlashdata('finance_create_providers');
        $expected = self::createDraft(session('_ci_old_input')['post'] ?? [],
            (int) session('active_clinic_id'), (int) session('user_id'));
        return $draft === $expected ? ($draft['fields'] ?? []) : [];
    }

    public static function validEdit(array $post, array $allocations): bool
    {
        if (!self::validShape($post)
            || ($allocations && isset($post['provider_split_enabled']) && !isset($post['provider_payout_id']))) {
            return false;
        }
        // validShape checks exact keys when the column exists. Blank IDs are explicit additions.
        $existing = array_column($allocations, null, 'id');
        foreach ($post['provider_payout_id'] ?? [] as $id) {
            if ($id !== '' && !isset($existing[$id])) {
                return false;
            }
        }
        return true;
    }

    public static function validShape(array $post): bool
    {
        $enabled = $post['provider_split_enabled'] ?? null;
        $types = $post['provider_type'] ?? [];
        if (!in_array($enabled, [null, '1'], true) || !is_array($types) || ($enabled && !$types)) {
            return false;
        }
        foreach ($post as $key => $column) {
            if (!str_starts_with((string) $key, 'provider_')
                || in_array($key, ['provider_split_enabled', 'provider_split_version'], true)) {
                continue;
            }
            if ((!in_array($key, self::CREATE_FIELDS, true) && $key !== 'provider_payout_id')
                || !is_array($column) || array_diff_key($column, $types)
                || (in_array($key, ['provider_payout_id', 'provider_mark_paid_now'], true) && array_diff_key($types, $column))) {
                return false;
            }
            foreach ($column as $value) {
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    return false;
                }
            }
        }
        $ids = [];
        foreach ($types as $index => $type) {
            $id = (string) ($post['provider_payout_id'][$index] ?? '');
            $user = (string) ($post['provider_user_id'][$index] ?? '');
            $guest = trim($post['provider_name_snapshot'][$index] ?? '');
            $pay = (string) ($post['provider_mark_paid_now'][$index] ?? '0');
            if (!is_int($index) || $index < 0 || !in_array($type, ['user', 'guest'], true)
                || !in_array($pay, ['0', '1'], true) || (!$enabled && $pay === '1')
                || ($id !== '' && (!self::positiveId($id) || isset($ids[$id])))
                || ($type === 'user' && $guest !== '') || ($type === 'guest' && !in_array($user, ['', '0'], true))) {
                return false;
            }
            $ids[$id] = true;
            if ($enabled && (($type === 'user' ? !self::positiveId($user) : $guest === '')
                || !in_array($post['provider_split_mode'][$index] ?? null, ['percent', 'fixed'], true)
                || !is_numeric($post['provider_split_value'][$index] ?? null)
                || ($pay === '1' && (!isset($post['provider_paid_amount'][$index])
                    || !in_array($post['provider_paid_method'][$index] ?? 'cash', ['cash', 'card', 'bank_transfer', 'check', 'other'], true))))) {
                return false;
            }
        }
        return true;
    }

    private static function positiveId(string $id): bool
    {
        return (int) $id > 0 && (string) (int) $id === $id;
    }
}
