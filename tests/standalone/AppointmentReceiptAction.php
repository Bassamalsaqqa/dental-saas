<?php
// Render the visit without bootstrapping CI, a session or a database.
define('APPPATH', dirname(__DIR__, 2) . '/app/');
require APPPATH . 'Libraries/AppointmentLabels.php';
require APPPATH . 'Libraries/AppointmentRoomLabel.php';
require APPPATH . 'Services/AppointmentEffectiveSchedule.php';
require APPPATH . 'Services/ProviderCurrencySummary.php';
require APPPATH . 'Services/NavigationService.php';
require APPPATH . 'Helpers/navigation_helper.php';

function service($name) { return new App\Services\NavigationService(); }
function helper() {}
function session() { return null; }
function view() { return ''; }
function asset_version() { return 'local'; }
function base_url($path = '') { return '/' . $path; }
function formatDate($date) { return $date; }
function formatTime($time) { return $time; }
function formatCurrency($amount) { return number_format($amount, 2); }
function esc($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function has_permission($module, $action) { return $GLOBALS['permissions'][$module][$action] ?? false; }
function lang($key) {
    static $labels = [];
    [$group, $field] = explode('.', $key, 2);
    $locale = $GLOBALS['locale'];
    $labels[$locale][$group] ??= require APPPATH . "Language/$locale/$group.php";
    return $labels[$locale][$group][$field] ?? $key;
}

$renderer = new class {
    function extend() {}
    function section() {}
    function endSection() {}
    function render($patient, $due, array $summary = []): string {
        $appointment = ['id' => 91, 'appointment_id' => 'V91', 'patient_id' => $patient,
            'appointment_date' => '2027-05-03', 'appointment_time' => '10:15:00',
            'appointment_type' => 'cleaning', 'duration' => 45, 'status' => 'checkout'];
        $return_to = 'dashboard';
        $appointment_linked_examinations = [
            ['id'=>75,'for_visit'=>true,'examination_date'=>'2027-05-03'],
            ['id'=>76,'for_visit'=>false,'examination_date'=>'2027-05-02'],
        ];
        $appointment_money_summary = ['balance_due' => $due] + $summary;
        $appointment_checkout = ['invoiceable_charge_line_ids' => [17],
            'quote' => ['total' => '25.00', 'currency' => 'USD']];
        ob_start();
        include APPPATH . 'Views/appointment/show.php';
        return ob_get_clean();
    }
};

foreach (['en', 'ar'] as $locale) {
    $payment = lang('UI.checkoutRecordPayment');
    $statement = lang('Finance.receiveFullHistory');
    if ($payment === 'UI.checkoutRecordPayment' || $statement === 'Finance.receiveFullHistory') {
        throw new RuntimeException("Missing $locale action label");
    }
    $permissions = ['examinations'=>['view'=>true]];
    $care = $renderer->render(42, 0);
    if (!str_contains($care, 'href="/examination/75?return_to=appointment%2F91%3Freturn_to%3Ddashboard"')
        || !str_contains($care, 'href="/examination/76?return_to=appointment%2F91"')) {
        throw new RuntimeException("Wrong clinical return ($locale)");
    }
    $permissions = ['finance'=>['view'=>true]];
    $linked = $renderer->render(42, 0, [
        'charged_display'=>'300.00 ILS', 'balance_due_display'=>'0.00 ILS',
        'net_settled_display'=>'—', 'credit_applied_in_display'=>'300.00 ILS',
    ]);
    if (str_contains($linked, 'href="/examination/')) throw new RuntimeException("Unauthorized examination ($locale)");
    if (!str_contains($linked, '<dt>' . lang('Finance.creditAppliedHere') . '</dt><dd><bdi dir="ltr">300.00 ILS</bdi></dd>')
        || str_contains($linked, '<dt>' . lang('Finance.totalSettled') . '</dt>')) {
        throw new RuntimeException("Missing linked visit settlement ($locale)");
    }
    for ($mask = 0; $mask < 16; ++$mask) {
        $view = (bool) ($mask & 1);
        $edit = (bool) ($mask & 2);
        $create = (bool) ($mask & 4);
        $permissions = ['finance' => compact('view', 'edit', 'create'), 'patients' => ['view' => (bool) ($mask & 8)]];
        foreach ([
            ['42', '0.01', true], [73, 25, true], [42, 0.009, false], [42, 0, false],
            [0, 25, false], [null, 25, false], ['42x', 25, false],
        ] as [$patient, $due, $eligible]) {
            $html = $renderer->render($patient, $due);
            $show = $view && $eligible;
            $href = '/finance/statements?kind=patient&account=' . $patient
                . ($edit ? '&task=receive' : '') . '&return_to=appointment%2F91';
            if (substr_count($html, 'href="/finance/statements') !== (int) $show
                || ($show && !str_contains($html, 'href="' . esc($href) . '"'))
                || str_contains($html, $payment) !== ($show && $edit)
                || str_contains($html, $statement) !== ($show && !$edit)
                || str_contains($html, '?tab=finances')
                || ($eligible && str_contains($html, 'href="/finance/create?') !== $create)) {
                throw new RuntimeException("Unexpected visit actions ($locale, permissions $mask, patient $patient, due $due)");
            }
        }
    }
}
echo "Appointment receipt and statement actions passed (EN/AR).\n";
