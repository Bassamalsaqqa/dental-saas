<?php
declare(strict_types=1);

// Inspect actual layout ownership. Controller flags alone cannot establish which head is rendered.
function source(string $view): string
{
    return file_get_contents(__DIR__ . '/../../app/Views/' . $view . '.php');
}

$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
}

foreach (['main_auth', 'main_control_plane', 'studio', 'studio_control_plane'] as $layout) {
    $html = source('layouts/' . $layout);
    check(!preg_match('~(?:chart\.js|fullcalendar|datatables\.net|jszip|pdfmake|vfs_fonts)~i', $html),
        "$layout includes a page-specific vendor");
    preg_match_all('~<script\b[^>]*\bsrc=["\x27](https?://[^"\x27]+)~i', $html, $matches);
    $legacy = str_starts_with($layout, 'main_');
    check($matches[1] === ($legacy ? [
        'https://code.jquery.com/jquery-3.7.1.min.js',
        'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js',
    ] : []), "$layout remote script versions or order changed");
    if ($legacy) {
        check(str_contains($html, 'select2@4.1.0-rc.0/dist/css/select2.min.css'), "$layout Select2 CSS");
        check(str_contains($html, 'assets/js/select2-init.js'), "$layout Select2 initialization");
    }
}

foreach (['debug/rbac', 'debug/role_permissions', 'dashboard/simple', 'notifications/index',
          'finance/corrections/document', 'control_plane/email_templates', 'components/toast',
          'components/studio_impersonation_banner'] as $view) {
    check(!preg_match('~jquery|select2|\$(?:\(|\.)~i', source($view)), "$view needs a vendor audit");
}
$tenant = source('layouts/main_auth');
check(str_contains($tenant, 'if (window.jQuery && $.ajaxPrefilter)')
    && str_contains($tenant, '$(document).ajaxComplete')
    && strpos($tenant, 'jquery-3.7.1') < strpos($tenant, '$.ajaxPrefilter'), 'tenant AJAX CSRF integration');
foreach (['patient', 'appointment', 'examination'] as $module) {
    check(str_contains(source('components/global_quick_create_modals'), $module . '/partials/quick_create_modal')
        && str_contains(source($module . '/partials/quick_create_modal'), 'data-select2-dropdown-parent'),
        "$module quick-create dependency");
}
foreach (['prescription', 'appointment'] as $module) {
    $form = source($module . '/studio_form_page');
    $fields = source($module . '/partials/' . ($module === 'appointment' ? 'studio_booking_fields' : 'studio_form_fields'));
    check(!preg_match('/jquery|select2/i', $form) && str_contains($form, 'studio-patient-picker.js')
        && str_contains($fields, 'data-studio-patient-picker') && str_contains($fields, 'data-show-patient-code'),
        "$module uses the native patient picker with patient codes");
}
$inventory = source('inventory/studio_form_page') . source('inventory/partials/studio_item_fields');
check(!preg_match('~(?:jquery|select2)[^"]*\.(?:css|js)~i', $inventory)
    && str_contains($inventory, 'studio-patient-picker.js') && str_contains($inventory, 'data-studio-local-picker'),
    'Inventory uses the shared native supplier search');

foreach (['patient/show', 'appointment/studio_form_page', 'dashboard/index', 'reports/index',
          'finance/reports', 'finance/index', 'appointment/calendar', 'examination/calendar'] as $view) {
    $html = source($view);
    check(str_contains($html, "extend('layouts/studio')"), "$view layout changed");
    check(!preg_match('~chart\.js|datatables\.net|jszip|pdfmake|vfs_fonts|finance-index\.js~i', $html),
        "$view includes unused chart or export code");
    if (!str_ends_with($view, '/calendar')) {
        check(!str_contains($html, 'fullcalendar@'), "$view includes calendar");
    }
}

check(str_contains(source('layouts/studio'), "renderSection('scripts')"), 'Studio renders page scripts');
foreach ([
    'appointment/calendar' => ['fullcalendar@5.11.3/main.min.js', 'fullcalendar@5.11.3/locales-all.min.js', 'calendar_runtime.php'],
    'examination/calendar' => ['fullcalendar@6.1.8/index.global.min.js', 'studio-exam-calendar.js'],
    'finance/index' => ['data-money-export', 'data-money-print', 'studio-money.js'],
    'finance/reports' => ['method="post"', "base_url('finance/export')", 'data-analysis-print'],
] as $view => $assets) {
    $html = source($view);
    $offset = 0;
    foreach ($assets as $asset) {
        $position = strpos($html, $asset, $offset);
        check($position !== false, "$view missing or misordered $asset");
        $offset = $position + strlen($asset);
    }
}
echo json_encode(['status' => 'PASS', 'checks' => $checks, 'scope' => 'Offline layout and page source']), PHP_EOL;
