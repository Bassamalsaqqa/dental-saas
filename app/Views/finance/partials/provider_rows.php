<?php
$providerRows = [];
$draftValue = static fn ($key, $default = null) => $providerDraft[$key] ?? $default;
$oldTypes = $draftValue('provider_type');
if (is_array($oldTypes)) {
    foreach ($oldTypes as $index => $type) {
        $providerRows[] = [
            'id' => $draftValue('provider_payout_id')[$index] ?? '',
            'provider_type' => $type ?: 'user',
            'provider_user_id' => $draftValue('provider_user_id')[$index] ?? '',
            'provider_name_snapshot' => $draftValue('provider_name_snapshot')[$index] ?? '',
            'split_mode' => $draftValue('provider_split_mode')[$index] ?? 'percent',
            'split_value' => $draftValue('provider_split_value')[$index] ?? '',
            'notes' => $draftValue('provider_split_notes')[$index] ?? '',
            'amountSubmitted' => isset($draftValue('provider_paid_amount')[$index]),
            'mark_paid_now' => ($draftValue('provider_mark_paid_now')[$index] ?? '0') === '1',
            'provider_paid_amount' => $draftValue('provider_paid_amount')[$index] ?? '',
            'provider_paid_method' => $draftValue('provider_paid_method')[$index] ?? 'cash',
            'provider_paid_date' => $draftValue('provider_paid_date')[$index] ?? date('Y-m-d'),
        ];
    }
} elseif (!empty($provider_payouts)) {
    foreach (($provider_payouts ?? []) as $row) {
        $providerRows[] = [
            'id' => $row['id'] ?? '',
            'provider_type' => $row['provider_type'] ?? 'user',
            'provider_user_id' => $row['provider_user_id'] ?? '',
            'provider_name_snapshot' => $row['provider_name_snapshot'] ?? '',
            'split_mode' => $row['split_mode'] ?? 'percent',
            'split_value' => $row['split_value'] ?? '',
            'notes' => $row['notes'] ?? '',
            'mark_paid_now' => false,
            'provider_paid_amount' => '',
            'provider_paid_method' => 'cash',
            'provider_paid_date' => date('Y-m-d'),
        ];
    }
}

if (empty($providerRows)) {
    $providerRows[] = [
        'id' => '',
        'provider_type' => 'user',
        'provider_user_id' => '',
        'provider_name_snapshot' => '',
        'split_mode' => 'percent',
        'split_value' => '',
        'notes' => '',
        'mark_paid_now' => false,
        'provider_paid_amount' => '',
        'provider_paid_method' => 'cash',
        'provider_paid_date' => date('Y-m-d'),
    ];
}

$splitEnabled = $draftValue('provider_split_enabled', !$draftValue('provider_split_version') && !empty($provider_payouts) ? '1' : '');
$idPrefix = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($id_prefix ?? ''));
$fieldId = static function (string $id) use ($idPrefix): string {
    return $idPrefix !== '' ? $idPrefix . '_' . $id : $id;
};
$providerOptions = [];
foreach (($clinic_providers ?? []) as $provider) {
    $providerOptions[] = [
        'basis' => $provider['earning_basis'] ?? '',
        'id' => (int) ($provider['id'] ?? 0),
        'label' => trim((string) (($provider['first_name'] ?? '') . ' ' . ($provider['last_name'] ?? ''))),
    ];
}

// Only names that collide need a second identifier.
$names = array_count_values(array_column($providerOptions,'label'));
foreach ($providerOptions as $index=>$option) {
    if ($option['label'] === '' || $names[$option['label']] > 1) {
        $providerOptions[$index]['label'] .= ' · #'.$option['id'];
    }
}
$showBasis = empty($provider_payouts) && !empty($commission_review);
if ($showBasis): ?>
<input type="hidden" name="commission_review" value="1">
<?php endif;
