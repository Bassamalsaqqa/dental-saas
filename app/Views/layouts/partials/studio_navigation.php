<?php
// Use the same order for every clinic. Only permitted destinations compete for the four shortcuts.
$activeDestination = match ($segment1) {
    'patient', 'appointment', 'examination', 'treatment', 'prescription' => $segment1 . 's',
    'finance' => match ($segment2) {
        'payouts' => 'providers',
        'reports' => $studioAnalysisUrl,
        default => 'finance',
    },
    default => $segment1,
};

$primaryLinks = $moreLinks = [];
$groups = [
    'primary' => [
        ['dashboard', 'Studio.today', 'home'],
        ['appointments', 'Studio.deskVisits', 'calendar'],
        ['patients', 'UI.menuPatients', 'people'],
        ['finance', 'Studio.deskMoney', 'wallet'],
    ],
    'Studio.deskWork' => [
        ['inventory', 'UI.menuInventory', 'box'],
        ['providers', $providerDirectoryLabel, 'people', $v4Can('inventory', 'view') || $v4Can('finance', 'view')],
        [$studioAnalysisUrl, 'Studio.insightsWorkspace', 'report', $studioAnalysisUrl !== null],
    ],
    'Studio.deskCare' => [
        ['examinations', 'UI.menuExaminations', 'chart'],
        ['treatments', 'UI.menuTreatments', 'tooth'],
        ['prescriptions', 'UI.menuPrescriptions', 'pill'],
    ],
    'Studio.deskAdmin' => [
        ['users', 'UI.menuUserManagement', 'people'],
        ['roles', 'UI.menuRoleManagement', 'shield', $v4Can('users', 'view') && $v4Can('users', 'roles')],
        ['activity-log', 'UI.menuActivityLog', 'clock', $v4Can('activity_log', 'view')],
        ['settings', 'UI.menuSettings', 'settings'],
    ],
];
foreach ($groups as $group => $items) {
    foreach ($items as $item) {
        [$url, $label, $icon] = $item;
        if (!($item[3] ?? $v4Can($url, 'view'))) continue;
        $link = [$url, $label, $icon, $url === $activeDestination];
        if ($group === 'primary') $primaryLinks[] = $link;
        else $moreLinks[$group][] = $link;
    }
}
foreach (['Studio.deskCare', 'Studio.deskWork', 'Studio.deskAdmin'] as $group) {
    while (count($primaryLinks) < 4 && !empty($moreLinks[$group])) {
        $primaryLinks[] = array_shift($moreLinks[$group]);
    }
}
