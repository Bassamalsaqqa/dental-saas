<?php

// CLI-only synthetic view fixtures. No controllers, models or application sessions.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require 'system/Test/bootstrap.php';
$locale = $argv[1];
$state = $argv[2];
service('language')->setLocale($locale);
service('request')->setLocale($locale);
config('App')->baseURL = 'https://fixture.invalid/';
config('Security')->tokenName = 'fixture_nonce';
$name = str_repeat('ندى Example <Test> ', 5) . 'Smith';
$clinicName = str_repeat('عيادة Clinic ', 6) . 'West';
$info = static function ($state) use ($name) {
    if ($state === 'assign') {
        return [];
    }
    $id = in_array($state, ['fallback', 'restore'], true) ? 41 : 42;
    return [
        'membership' => ['id' => 91],
        'admin_user' => ['id' => $id, 'first_name' => $name],
        'admin_name' => $name, 'admin_email' => 'synthetic@example.test',
        'has_admin' => true, 'is_fallback' => in_array($state, ['fallback', 'other'], true),
        'is_healthy' => $state !== 'restore', 'account_active' => true,
    ];
};
$data = compact('locale');
if ($state === 'profile') {
    $data['adminReviews'] = array_fill_keys(range(71, 76), [41 => str_repeat('a', 64)]);
    $data['restoreClinics'] = [76 => ['name' => $clinicName, 'issue_codes' => ['clinicAdminIssueMembershipMissing']]];
    $data['userProfile'] = ['id' => 41, 'first_name' => $name, 'active' => 1];
    foreach (['assign', 'fallback', 'replace', 'other', 'restore'] as $i => $mode) {
        $data['memberships'][] = [
            'id' => 51 + $i, 'clinic_id' => 71 + $i, 'clinic_name' => $clinicName,
            'role_id' => 5, 'role_name' => 'Synthetic', 'admin_info' => $info($mode),
            'is_designated_admin' => $mode === 'restore', 'is_fallback_candidate' => $mode === 'fallback',
        ];
    }
    echo view('control_plane/users/show', $data);
} else {
    $data['clinic'] = ['id' => 71, 'name' => $clinicName, 'status' => 'active'];
    $data['admin_info'] = $info($state);
    if (!empty($data['admin_info']['admin_user'])) $data['adminPasswordReview'] = str_repeat('a', 48);
    $data['invoice_data_available'] = false;
    $data['wa_editor'] = ['readable'=>false, 'revision'=>str_repeat('0', 64)];
    $data['subscription'] = ['id'=>31, 'status'=>'active', 'start_at'=>'2026-10-25 01:30:00', 'end_at'=>'2026-11-25 01:30:00', 'updated_at'=>null];
    $data['plan_name'] = 'Example';
    foreach ([41, 42, 43] as $id) {
        $data['adminReviews'][$id] = hash('sha256', (string) $id);
        $data['eligible_admin_users'][] = compact('id', 'name') + ['email' => 'synthetic@example.test'];
    }
    echo view('control_plane/clinic_detail', $data);
}
