<?php
// Standalone synthetic renders only. No application bootstrap, SQL or HTTP.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
require APPPATH . 'Libraries/StudioContext.php';
require APPPATH . 'Libraries/ProviderDisplayLabel.php';
require APPPATH . 'Libraries/AppointmentRoomLabel.php';
require APPPATH . 'Libraries/AppointmentLabels.php';
require APPPATH . 'Services/PatientWorkspaceTimelinePresenter.php';
require APPPATH . 'Views/layouts/partials/studio_icons.php';

function esc($value, $context = 'html') { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function base_url($path) { return '/' . $path; }
function workflow_context_url($path, $context) { return base_url($path) . '?from=' . $context; }
function formatDate($value) { return $value; }
function view($path, $data) { return ''; }
function formatTime($value) { return $value; }
function csrf_field() { return ''; }
function session($key) { return null; }
function lang($key) {
    [$group, $name] = explode('.', $key, 2);
    return $GLOBALS['translations'][$group][$name] ?? throw new Error("Missing translation $key");
}
function has_permission($module, $action) {
    $GLOBALS['checks'][] = [$module, $action];
    return $GLOBALS['allowRead'];
}
function renderPartial(string $path, array $data): DOMXPath {
    extract($data, EXTR_SKIP);
    ob_start();
    require APPPATH . 'Views/' . $path . '.php';
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . ob_get_clean(), LIBXML_NOERROR | LIBXML_NONET);
    return new DOMXPath($doc);
}
function verify(bool $passed, string $message): void {
    if (!$passed) throw new Error($GLOBALS['locale'] . ' ' . $message);
}

foreach (['en', 'ar'] as $locale) {
    foreach (['Studio', 'UI', 'UserRole', 'DoctorScheduling', 'DoctorScheduleSettings', 'ClinicRooms'] as $group) {
        $translations[$group] = require APPPATH . "Language/$locale/$group.php";
    }

    verify(App\Libraries\ProviderDisplayLabel::forUnassignedOption('') === lang('DoctorScheduling.unassignedDoctor'), 'no chair snapshot');
    verify(App\Libraries\ProviderDisplayLabel::forInactiveOption(99, null) ===
        ($locale === 'ar' ? 'طبيب' : 'Doctor') . ' - #99 (' . lang('DoctorScheduling.inactiveProviderLabel') . ')', 'unnamed inactive doctor');

    $visit = [
        'id'=>9, 'first_name'=>'Demo', 'appointment_time'=>'9:30 AM', 'appointment_type'=>'consultation',
        'status'=>'scheduled', 'chair_name'=>'سامي <old>', 'room_id'=>4, 'room_name_snapshot'=>'غرفة 2',
    ];
    foreach ([null, 0, 11] as $providerId) {
        $visit['provider_user_id'] = $providerId;
        $card = renderPartial('components/workflows/appointment_record', [
            'visit'=>$visit, 'returnContext'=>'appointments', 'stageLabels'=>['scheduled'=>'Scheduled'],
        ]);
        $expected = $providerId ? 'سامي <old> - #11'
            : lang('DoctorScheduling.unassignedDoctor') . ' - سامي <old> (' . lang('DoctorScheduling.legacyStoredChairOption') . ')';
        verify($card->evaluate('string(//strong[@dir="ltr"])') === '9:30 AM', 'time direction');
        verify($card->evaluate('string(//small[1]/bdi)') === $expected, 'isolated doctor evidence');
        verify($card->evaluate('string(//small[2]/bdi)') === '#4 - غرفة 2', 'isolated numbered room');
        verify($card->evaluate('string(//small[2])') === lang('ClinicRooms.required') . ': #4 - غرفة 2', 'room snapshot');
        verify($card->evaluate('string(//a/@href)') === '/appointment/9?from=appointments', 'return link');
    }
    $unassigned = lang('DoctorScheduling.unassignedDoctor');
    foreach ([
        [42, null, '#42'],
        [null, ' ', $unassigned],
        [0, 'سامي <old>', $unassigned . ' - سامي <old> (' . lang('DoctorScheduling.legacyStoredChairOption') . ')'],
        [42, 'سامي <old>', 'سامي <old> - #42'],
    ] as [$id, $name, $label]) {
        $history = renderPartial('patient/partials/workspace_appointments', [
            'appointments'=>[array_replace($visit, ['appointment_date'=>'2026-12-27', 'provider_user_id'=>$id, 'chair_name'=>$name])],
            'patientContextReturnTo'=>'patient', 'isRtl'=>$locale === 'ar', 'v4Can'=>static fn() => false,
        ]);
        verify($history->evaluate('string(//tbody/tr/td[2]/div/bdi)') === $label, 'patient history doctor ' . $label);
    }
    $visit['room_name_snapshot'] = str_repeat('Room <A> ', 12);
    $card = renderPartial('components/workflows/appointment_record', [
        'visit'=>$visit, 'returnContext'=>'appointments', 'stageLabels'=>['scheduled'=>'Scheduled'],
    ]);
    verify($card->evaluate('string(//small[2]/bdi)') === '#4 - ' . trim($visit['room_name_snapshot']), 'full escaped room name');

    $common = [
        'appointment_date'=>'2030-01-01', 'appointment_time'=>'09:00', 'end_time'=>'09:30', 'duration'=>30,
        'status'=>'scheduled', 'provider_user_id'=>11, 'provider_name'=>'Demo <doctor>',
        'before_outcome'=>['compliant'=>true],
    ];
    $report = ['items'=>[
        $common + ['appointment_id'=>1, 'after_outcome'=>['compliant'=>false, 'reason'=>'Conflict <reason>']],
        $common + ['appointment_id'=>2, 'after_outcome'=>['compliant'=>true], 'edit_url'=>'/appointment/2/edit'],
    ]];
    foreach ([false, true] as $allowRead) {
        foreach ([false, true] as $preview) {
            $checks = [];
            $rows = renderPartial('settings/partials/studio_impact_rows', [
                'report'=>$report, 'preview'=>$preview, 'retained_exceptions'=>[1=>['reason'=>'Demo']],
            ]);
            $local = $preview ? '#impact-resolution-1' : '#impact-retained-1';
            verify($rows->evaluate('string(//tbody/tr[1]/td[last()]/a/@href)') === $local, 'resolution action');
            verify($rows->evaluate('string(//tbody/tr[2]/td[last()]/a/@href)') === '/appointment/2/edit', 'independent edit');
            foreach ([1, 2] as $id) {
                $cell = "//tbody/tr[$id]/td[1]";
                $expected = $preview && $id === 1 ? $local : ($allowRead ? "/appointment/$id" : '');
                verify($rows->evaluate("normalize-space($cell)") === "#$id", 'visit number');
                verify($rows->evaluate("string($cell/a[@class='impact-visit-link']/@href)") === $expected, 'row target');
                if ($expected === '') verify(!$rows->query("$cell//a")->length, 'inert visit number');
            }
            verify($checks === [['appointments', 'view']], 'one permission check per report');
            verify(!$rows->query('//doctor|//reason')->length, 'escaped report text');
        }
    }

    $toolbar = [
        'studioIcon'=>$studioIcon, 'studioInitials'=>$studioInitials, 'studioName'=>'Demo', 'clinicName'=>'',
        'allowSwitch'=>false, 'platformEntry'=>false, 'hasSearch'=>false, 'moreLinks'=>[],
        'languageHref'=>'/language', 'otherLocale'=>$locale === 'ar' ? 'en' : 'ar',
    ];
    $providerDirectoryLabel = 'Studio.partnerDirectory';
    foreach ([
        [[], 'dashboard', '', null, [], [], null],
        [['patients:view','appointments:view'], 'patient', '', null, ['appointments','patients'], [], 'patients'],
        [['users:view','settings:view'], 'settings', '', null, ['users','settings'], [], 'settings'],
        [['users:view','users:roles','activity_log:view'], 'roles', '', null, ['users','roles','activity-log'], [], 'roles'],
        [['dashboard:view','appointments:view','patients:view','examinations:view','treatments:view'], 'examination', '', null,
            ['dashboard','appointments','patients','examinations'], ['treatments'], 'examinations'],
        [['dashboard:view','appointments:view','patients:view','finance:view','inventory:view'], 'finance', 'reports', 'finance/reports',
            ['dashboard','appointments','patients','finance'], ['inventory','providers','finance/reports'], 'finance/reports'],
        [['finance:view'], 'finance', 'payouts', null, ['finance','providers'], [], 'providers'],
    ] as [$grants, $segment1, $segment2, $studioAnalysisUrl, $primary, $more, $current]) {
        $v4Can = static fn(string $module, string $action): bool => in_array("$module:$action", $grants, true);
        include APPPATH.'Views/layouts/partials/studio_navigation.php';
        verify(array_column($primaryLinks, 0) === $primary, 'permitted daily shortcuts');
        verify(array_column(array_merge(...array_values($moreLinks)), 0) === $more, 'other permitted destinations');
        $header = renderPartial('layouts/partials/studio_toolbar', array_replace($toolbar, compact('primaryLinks','moreLinks'), ['platformShell'=>false]));
        $pages = $header->query('//a[@aria-current="page"]');
        verify($pages->length === (int)($current !== null) && (!$current || $pages->item(0)->getAttribute('href') === '/'.$current), 'current destination');
    }
    foreach ([
        [null, [['dashboard', 'Studio.today', 'home', false]], ''],
        [false, [], ''],
        [false, [['settings', 'UI.menuSettings', 'settings', true]], ''],
        [false, [['dashboard', 'Studio.today', 'home', false]], '/dashboard'],
        [true, [], '/controlplane/dashboard'],
    ] as [$platformShell, $primaryLinks, $target]) {
        $header = renderPartial('layouts/partials/studio_toolbar', $toolbar + compact('platformShell', 'primaryLinks'));
        $brand = '//*[@class="brand" and @dir="ltr"]';
        verify($header->evaluate("normalize-space($brand)") === 'denta+', 'brand identity');
        verify($header->evaluate("string($brand/@href)") === $target, 'dashboard target');
        if ($target === '') {
            verify($header->query("{$brand}[self::span and not(@tabindex or @aria-label)]")->length === 1, 'static brand');
            verify(!$header->query('//div[@class="brand-row"]//a')->length, 'no dashboard link in brand');
        }
    }
    echo "$locale visit cards, schedule impact and toolbar passed\n";
}
