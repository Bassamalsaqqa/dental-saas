<?php
// Focused real-view rendering with synthetic values and framework helpers only; no database bootstrap.
declare(strict_types=1);
use App\Libraries\ClinicSettingsReview;
$root = dirname(__DIR__, 2);
define('APPPATH', $root.'/app/');
require APPPATH.'Libraries/RecordRevision.php';
require APPPATH.'Libraries/ClinicSettingsReview.php';
$locale = 'en';
$canEdit = true;
function helper(string $name): void {}
function asset_version(string $path): string { return 'synthetic'; }
$sessionFlags = [];
function session(string $name) { return $GLOBALS['sessionFlags'][$name] ?? null; }
function site_url(string $path): string { return base_url($path); }
function lang(string $key, array $args = []): string {
    global $root, $locale; [$file,$item] = explode('.', $key, 2);
    static $catalog = [];
    $catalog[$locale][$file] ??= require $root.'/app/Language/'.$locale.'/'.$file.'.php';
    $value = $catalog[$locale][$file][$item] ?? $key;
    foreach ($args as $name=>$text) $value = str_replace('{'.$name.'}', (string)$text, $value);
    return $value;
}
function esc($value, string $context = 'html'): string { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function old(string $key, $default = null) { return $GLOBALS['old'][$key] ?? $default; }
function config(string $key) { return (object) ['enabled'=>false]; }
function base_url(string $path): string { return 'https://synthetic.invalid/'.$path; }
function csrf_field(): string { return '<input type="hidden" name="csrf_test" value="synthetic">'; }
function has_permission(...$args): bool { return $GLOBALS['canEdit'] && $args === ['settings','edit']; }
function view(string $file, array $data = []): string { return (new ScheduleUiRenderer())->render($file, $data); }
final class ScheduleUiRenderer {
    private array $data;
    public function getData(): array { return $this->data; }
    public function extend(string $layout): string { return ''; }
    public function section(string $name): string { return ''; }
    public function endSection(): string { return ''; }
    public function render(string $file, array $data): string { global $root; $this->data=$data; extract($data); ob_start(); include $root.'/app/Views/'.$file.'.php'; return ob_get_clean(); }
}
$checks = 0;
function check(bool $condition, string $message): void { global $checks; if (!$condition) throw new RuntimeException($message); ++$checks; }
function dom(string $html): DOMXPath { $doc = new DOMDocument(); @$doc->loadHTML('<?xml encoding="UTF-8">'.$html); return new DOMXPath($doc); }
function checkCatalog(array $en, array $ar, string $path): void {
    ksort($en);
    ksort($ar);
    check(array_keys($en) === array_keys($ar), 'Translation key parity '.$path);
    foreach ($en as $key=>$value) {
        $label = $path.'.'.$key;
        if (is_array($value)) {
            check(is_array($ar[$key]), 'Expected nested translations '.$label);
            checkCatalog($value, $ar[$key], $label);
            continue;
        }
        foreach ([$value,$ar[$key]] as $text) {
            check(is_string($text) && trim($text)!=='' && preg_match('//u',$text)===1
                && !preg_match('/\?{2,}|\x{FFFD}|[ØÙ]/u',$text), 'Valid translation '.$label);
        }
    }
}
foreach (['DoctorScheduleSettings','ClinicRooms','Settings'] as $group) {
    checkCatalog(require APPPATH.'Language/en/'.$group.'.php', require APPPATH.'Language/ar/'.$group.'.php', $group);
}
foreach (['en','ar'] as $locale) {
    $context = [
        'settingsEdit'=>true, 'is_rtl'=>$locale==='ar', 'canViewDoctor'=>true,
        'settings'=>['working_hours_start'=>'09:00','working_hours_end'=>'17:00','working_days'=>['monday']],
        'provider_settings'=>['schema_ready'=>true,'has_bookable_doctors'=>true,'members'=>[['user_id'=>12,'name'=>'<b>Doctor</b>']]],
        'room_settings'=>['ready'=>true,'rooms'=>[['id'=>4,'name'=>'<b>Room</b>','is_active'=>1]]],
    ];
    $context['renderedClinicId'] = 18;
    $context['settingsRevision'] = ClinicSettingsReview::revision('hours', 18, $context['settings']);
    if (($argv[1] ?? '') === $locale && in_array($argv[2] ?? '', ['hours','email','sms','kiosk'], true)) {
        require APPPATH.'Services/ClinicChannelSettings.php';
        $case = $argv[2];
        $sessionFlags = ['active_clinic_id'=>18, 'user_id'=>5];
        $context['settingsNav'] = ['hours'=>'UI.settingsOperations', 'kiosk'=>'Studio.settingsKioskName', 'communications'=>'UI.settingsCommunications'];
        $context['communicationLabels'] = ['email'=>'UI.settingsEmailSettings','sms'=>'UI.settingsSmsGateway'];
        $context['active_tab'] = in_array($case, ['hours','kiosk'], true) ? $case : 'communications';
        $context['active_subtab'] = $case;
        if ($case === 'hours') $context['settingsRecovery'] = ['room_action'=>'create','name'=>'Room “A” & B'];
        $context['kiosk_feature_enabled'] = true;
        $context['kiosk_revision'] = 'fixture';
        $context['settings']['kiosk_default_language'] = 'en';
        if ($case === 'kiosk') {
            $state = $argv[3] ?? '';
            $context['kiosk_feature_enabled'] = $state !== 'plan';
            $canEdit = $state !== 'view';
            $context['kiosk_pin_set'] = $state === 'saved';
            if (in_array($state, ['recovered','changed'], true)) {
                $context['settingsRecovery'] = ['revision'=>$state === 'changed' ? 'stale' : 'fixture',
                    'enabled'=>true, 'errors'=>['kiosk_pin'=>lang('Studio.kioskPinMismatch')]];
            }
        }
        if (in_array($case, ['email','sms'], true)) {
            $config = $case === 'email' ? ['smtp_host'=>'a.invalid','smtp_crypto'=>''] : ['provider'=>'legacy'];
            $attempt = $case === 'email' ? ['smtp_host'=>'b.invalid','smtp_pass'=>'private_password']
                : ['base_url'=>'https://gateway.invalid/private_path','sender_id'=>'Desk','api_key'=>'private_key'];
            $context['editor'] = ['config'=>$config, 'revision'=>'fixture', 'readable'=>true, 'validated'=>false,
                'protectedAddress'=>false, 'retry'=>\App\Services\ClinicChannelSettings::draft($case, $attempt, 'fixture')];
            $context['settingsRecovery'] = ['connection'=>$context['editor']['retry'], 'message'=>lang('Studio.channelCredentialNeeded')];
            if (($argv[3] ?? '') === 'unrelated') {
                unset($context['settingsRecovery'], $context['editor']['retry']);
                $sessionFlags['error'] = lang('UI.settingsClinicChanged');
            }
        }
        echo '<!doctype html><html lang="'.$locale.'" dir="'.($locale==='ar'?'rtl':'ltr').'"><meta charset="utf-8">
            <meta name="csrf-header" content="X-CSRF"><meta name="csrf-name" content="csrf_test"><meta name="csrf-token" content="synthetic">
            <body class="studio">';
        if ($case === 'hours') {
            echo '<a class="language-switch" data-retry-language href="/switch?retry='.str_repeat('b', 32).'">Language</a>';
        } elseif (isset($context['settingsRecovery']['connection'])) {
            $return = base_url('settings?tab=communications&subtab='.$case.'&retry='.str_repeat('b', 32));
            echo '<a class="language-switch" data-retry-language href="/switch?return_to='.urlencode($return).'">Language</a>';
        }
        echo '<script src="https://synthetic.invalid/assets/js/studio.js" defer></script>';
        echo view('settings/index', $context), '</body></html>';
        exit;
    }
    foreach (['clinic'=>ClinicSettingsReview::PROFILE, 'system'=>ClinicSettingsReview::SYSTEM, 'hours'=>ClinicSettingsReview::HOURS] as $section=>$fields) {
        $revision = ClinicSettingsReview::revision($section, 18, $fields);
        $draft = ['revision' => $revision, 'draft' => ['ignored' => 'draft']];
        check(ClinicSettingsReview::canRestore($draft, $revision, 18, []), 'Unchanged revision');
        check(!ClinicSettingsReview::canRestore($draft, ClinicSettingsReview::revision($section, 19, $fields), 19, []), 'Clinic boundary');
        check($revision === ClinicSettingsReview::revision($section, 18, $fields + ['currency'=>'USD','finance_auto_post_inventory_cogs'=>'0']), 'Unrelated settings');
        foreach (array_keys($fields) as $field) {
            $changed = ClinicSettingsReview::revision($section, 18, [$field => 'changed'] + $fields);
            check(!ClinicSettingsReview::canRestore($draft, $changed, 18, []), 'No rebase after changed '.$field);
        }
        $form = dom(view('settings/partials/'.$section, ['settingsRevision'=>$revision, 'settings'=>$fields]+$context));
        check($form->evaluate('string(//input[@name="settings_revision"]/@value)') === $revision, $section.' native form revision');
        check(!$form->query('//*[@name="currency" or @name="currency_position" or @name="finance_auto_post_inventory_cogs"]')->length, 'No hidden financial edits');
    }
    $rooms = $context['room_settings']['rooms'];
    $retry = ['room_action'=>'rename','room_id'=>4,'revision'=>ClinicSettingsReview::room(18, $rooms[0])];
    check(ClinicSettingsReview::canRestore($retry, $context['settingsRevision'], 18, $rooms), 'Room retry');
    check(!ClinicSettingsReview::canRestore($retry, $context['settingsRevision'], 18, []), 'Missing room');
    $rooms[0]['name'] = 'New name';
    check(!ClinicSettingsReview::canRestore($retry, $context['settingsRevision'], 18, $rooms), 'Renamed room');
    $old = ['rendered_clinic_id' => '18', 'target_type' => 'clinic_hours', 'working_hours_start' => '05:00'];
    $hours = view('settings/partials/hours',$context);
    $xp = dom($hours);
    check($xp->evaluate('string(//form[contains(@action,"save-schedule")]//input[@name="settings_revision"]/@value)') === $context['settingsRevision'], 'Hours revision');
    check($xp->evaluate('string(//input[@name="working_hours_start"]/@value)') === '09:00', 'Unscoped old input ignored');
    check($xp->evaluate('string(//form[.//input[@name="room_id" and @value="4"]]//input[@name="settings_revision"]/@value)') ===
        ClinicSettingsReview::room(18, $context['room_settings']['rooms'][0]), 'Stable room revision');
    check($xp->query('//form[contains(@action,"save-schedule") and @method="post"]//input[@name="target_type" and @value="clinic_hours"]')->length===1,'Hours save POST');
    check($xp->query('//*[@name="scheduling_mode" or @name="dynamic_doctor_scheduling_enabled" or @name="provider_user_id"]')->length===0,'No retired controls');
    check($xp->query('//form[not(.//input[@name="csrf_test" and @value="synthetic"])]')->length===0,'Hours and rooms CSRF');
    check($xp->query('//form[contains(@action,"preview-schedule-impact") and .//input[@name="target_type" and @value="room_retirement"]]//input[@name="room_id" and @value="4"]')->length===1,'Room retirement preview');
    check($xp->query('//a[contains(@href,"users/12")]')->length===1,'Stable doctor identity');
    check(str_contains($hours,'&lt;b&gt;Doctor&lt;/b&gt;') && str_contains($hours,'&lt;b&gt;Room&lt;/b&gt;') && !$xp->query('//b')->length,'Resource names escaped');
    check(str_contains($hours,esc(lang('DoctorScheduleSettings.saveHours'))) && !preg_match('/\?{2,}/',$hours),'Localized hours');
    $readonly=dom(view('settings/partials/hours',['settingsEdit'=>false]+$context));
    check($readonly->query('//form[contains(@action,"save-schedule")]//button[@disabled]')->length===1,'Read-only hours');
    check($readonly->query('//button[not(@disabled)]|//input[@value="room_retirement"]')->length===0,'Read-only rooms');
    foreach (['global_mode'=>true, 'is_impersonating'=>true, 'impersonated_clinic_id'=>4] as $flag=>$value) {
        $sessionFlags = [$flag=>$value];
        $restricted = dom(view('settings/partials/hours', $context));
        check($restricted->query('//form[contains(@action,"save-schedule")]//button[@disabled]')->length===1, $flag.' disables hours');
        check($restricted->query('//button[not(@disabled)]|//input[@value="room_retirement"]')->length===0, $flag.' blocks room changes');
    }
    $sessionFlags = ['active_clinic_id' => 18];
    $outcome=['compliant'=>false,'code'=>'OUTSIDE_CLINIC_HOURS','reason'=>'<img src=x onerror=alert(1)>'];
    $item=['appointment_id'=>7,'appointment_date'=>'2030-01-07','appointment_time'=>'10:00','end_time'=>'10:30','duration'=>30,'status'=>'scheduled','provider_user_id'=>null,'chair_name'=>'<script>bad()</script>','before_outcome'=>$outcome,'after_outcome'=>$outcome,'edit_url'=>null];
    $dto=['working_hours_start'=>'11:00','working_hours_end'=>'17:00','working_days'=>['monday'],'appointment_duration'=>'45','dynamic_doctor_scheduling_enabled'=>'0','booking_chair_count'=>'1','booking_chair_names'=>['<b>Proposed</b>']];
    $report=['total_future_visits'=>1,'before_conflicts_count'=>1,'after_conflicts_count'=>1,'state_digest'=>str_repeat('b',64),'items'=>[$item],'affected_appointment_ids'=>[7]];
    $data=['is_rtl'=>$locale==='ar','target_label'=>'Clinic','target_type'=>'clinic_hours','target_id'=>null,'proof_token'=>str_repeat('a',64),'proposed_dto_json'=>json_encode($dto),'report'=>$report,'latest_audit'=>null,'retained_exceptions'=>[],'current_dto'=>$dto];
    $data['settingsRevision'] = $context['settingsRevision'];
    $preview=view('settings/schedule_impact_preview',$data); $xp=dom($preview);
    check($xp->evaluate('string(//input[@name="rendered_clinic_id"]/@value)') === '18', 'Preview clinic preserved');
    check($xp->evaluate('string(//input[@name="settings_revision"]/@value)') === $data['settingsRevision'], 'Frozen hours revision preserved');
    check($xp->query('//form[@id="schedule-impact-apply" and contains(@action,"apply-schedule-impact")]')->length===1,'Apply endpoint preserved');
    check($xp->query('//input[@name="proof_token" and @value="'.str_repeat('a',64).'"]')->length===1,'Proof preserved');
    check($xp->query('//input[@name="acknowledged" and @required and not(@checked)]')->length===1,'Explicit acknowledgment');
    check($xp->query('//textarea[@name="dispositions[7][reason]" and @required and @minlength="3"]')->length===1,'One required retention reason');
    check($xp->query('//button[@name="refresh_preview" and @formnovalidate and contains(@formaction,"preview-schedule-impact")]')->length===1,'Safe refresh preserved');
    check($xp->query('//script[contains(.,"bad()")]|//img')->length===0,'Impact content escaped');
    check($xp->evaluate('string(//input[@name="proposed_dto_json"]/@value)')===$data['proposed_dto_json'],'Exact escaped proposal round trip');
    check(str_contains($xp->evaluate('string(//*[@data-proposed-settings])'),'11:00') && str_contains($xp->evaluate('string(//*[@data-proposed-settings])'),'45'),'Visible proposed hours and duration');
    check($xp->query('//form[@id="schedule-impact-apply"]//input[@name="csrf_test"]')->length===1,'Apply CSRF');
    check(!str_contains($preview,'OUTSIDE_CLINIC_HOURS') && !preg_match('/\?{2,}/',$preview),'Readable localized preview');
    $recheck=view('settings/schedule_impact_report',$data); $xp=dom($recheck);
    check($xp->evaluate('string(//input[@name="rendered_clinic_id"]/@value)') === '18', 'Review clinic preserved');
    check($xp->query('//form[@method="post"]//input[@name="csrf_test" and @value="synthetic"]')->length === 1, 'Review CSRF');
    check($xp->evaluate('string(//input[@name="settings_revision"]/@value)') === $data['settingsRevision'], 'Current hours revision preserved');
    check($xp->query('//form[contains(@action,"apply-schedule-impact")]')->length===0,'Current report never applies changes');
    check($xp->query('//form[contains(@action,"preview-schedule-impact")]')->length===1,'Current report can start explicit review');
    $review = $xp->query('//div[contains(concat(" ",normalize-space(@class)," ")," impact-workspace ")]'
        . '/form[contains(concat(" ",normalize-space(@class)," ")," form-section ")]'
        . '/button[@type="submit" and contains(concat(" ",normalize-space(@class)," ")," primary ")]');
    check($review->length === 1 && trim($review->item(0)->textContent) === lang('DoctorScheduleSettings.reviewCurrent'),
        'Current schedule review uses the scoped wrapping button');
    check(preg_match('/\.impact-workspace\s*>\s*form\.form-section\s*>\s*button\.primary\s*\{[^}]*white-space:\s*normal\b/',
        file_get_contents($root.'/public/assets/css/studio-settings.css')) === 1, 'Review label can wrap on narrow screens');
    check(!str_contains($recheck,'OUTSIDE_CLINIC_HOURS') && !preg_match('/\?{2,}/',$recheck),'Readable current report');
    foreach (['clinic_hours'=>'DoctorScheduleSettings.clinicHours', 'provider_profile'=>'DoctorScheduleSettings.doctorAvailability',
        'room_retirement'=>'ClinicRooms.retirement'] as $type=>$key) {
        $audit=['target_type'=>$type,'target_id'=>$type==='clinic_hours'?null:4];
        $history=dom(view('settings/schedule_impact_report',['latest_audit'=>$audit]+$data));
        $actual=trim($history->evaluate('string(//dl[@class="settings-summary"]/div[last()]/dd)'));
        check($actual===lang($key).($audit['target_id']?' #4':''),'Audit label '.$type.' in '.$locale);
    }
    $mixed = $data;
    $mixed['report'] = [
        'total_future_visits' => 3, 'before_conflicts_count' => 3, 'after_conflicts_count' => 2,
        'affected_appointment_ids' => [7, 8],
        'items' => [
            ['edit_url' => base_url('appointment/7/edit')] + $item,
            ['appointment_id' => 8, 'after_outcome' => ['compliant' => false, 'code' => 'ROOM_NOT_AVAILABLE']] + $item,
            ['appointment_id' => 9, 'after_outcome' => ['compliant' => true]] + $item,
        ],
    ];
    $mixed['retained_exceptions'] = [7 => ['reason' => 'Keep <b>visit</b>'], 9 => ['reason' => 'Old exception']];
    $mixed['current_dto']['working_hours_start'] = '09:00';
    $pending = dom(view('settings/schedule_impact_preview', $mixed));
    $current = dom(view('settings/schedule_impact_report', $mixed));
    foreach ([$pending, $current] as $page) {
        check($page->query('//a[@href="'.base_url('settings?tab=hours').'"]')->length === 1, 'Return to hours');
        check($page->query('//dl[contains(@class,"workspace-counts")]/div[3]/dd[text()="2"]')->length === 1, 'Conflict count');
        check($page->query('//a[@href="'.base_url('appointment/7/edit').'" and @target="_blank" and @rel="noopener noreferrer"]')->length === 1, 'Reschedule authorized visit');
    }
    check($pending->query('//*[@data-copy-reason]')->length === 1 && $pending->query('//textarea')->length === 2, 'Copy reason for two conflicts');
    check($pending->query('//*[@data-unresolved-impact or starts-with(@id,"impact-retained-") or @id="impact-resolution-9"]')->length === 0, 'Preview only resolves current conflicts');
    check($pending->evaluate('normalize-space(//*[@id="impact-resolution-8"]/p)') === lang('ClinicRooms.unavailableReason'), 'Localized room conflict');
    check($current->evaluate('string(//input[@name="proposed_dto_json"]/@value)') === json_encode($mixed['current_dto']), 'Review submits current hours only');
    check($current->query('//*[@data-proposed-settings or @data-copy-reason or @name="proof_token" or @name="acknowledged"]|//textarea')->length === 0, 'Report excludes preview controls');
    check($current->evaluate('normalize-space(//*[@data-unresolved-impact])') === lang('DoctorScheduleSettings.unresolvedVisit').' · 1', 'Only unresolved conflict counted');
    $canEdit=false;
    $readOnly = dom(view('settings/schedule_impact_report', $mixed));
    check($readOnly->query('//form')->length === 0, 'Read-only recheck');
    check($readOnly->query('//a[@href="#impact-retained-7"]')->length === 1
        && $readOnly->evaluate('string(//*[@id="impact-retained-7"]/p)') === 'Keep <b>visit</b>'
        && !$readOnly->query('//*[@id="impact-retained-9"]')->length, 'Read-only report links only active retained evidence and escapes the reason');
    $canEdit=true;
    $roomData=[
        'target_type'=>'room_retirement','target_id'=>4,'target_label'=>'<script>Room</script>',
        'proposed_dto_json'=>json_encode(['room_id'=>4]),
    ]+$data;
    $roomPreview=view('settings/schedule_impact_preview',$roomData);
    $xp=dom($roomPreview);
    check(!$xp->query('//input[@name="settings_revision"]')->length, 'Retirement excludes hours revision');
    check($xp->query('//input[@name="target_id" and @value="4"]')->length===1,'Retirement target retained');
    check(str_contains($roomPreview,esc(lang('ClinicRooms.retire'))) && str_contains($roomPreview,'&lt;script&gt;Room&lt;/script&gt;') && !$xp->query('//script[not(@src)]')->length,'Retirement proposal escaped');
    foreach ([true, false] as $conflict) {
        $scenario = $roomData;
        if (!$conflict) {
            $scenario['report'] = array_replace($report, [
                'items'=>[], 'affected_appointment_ids'=>[], 'total_future_visits'=>0,
                'before_conflicts_count'=>0, 'after_conflicts_count'=>0,
            ]);
        }
        $html = view('settings/schedule_impact_preview', $scenario);
        $xp = dom($html);
        $form = '//form[@id="schedule-impact-apply" and @method="post" and @action="'.base_url('settings/apply-schedule-impact').'"]';
        check($xp->query($form)->length===1 && str_contains($html,esc(lang('DoctorScheduleSettings.pendingPreview'))), 'Pending retirement');
        foreach (['csrf_test'=>'synthetic', 'target_type'=>'room_retirement', 'target_id'=>'4',
            'proof_token'=>$scenario['proof_token'], 'proposed_dto_json'=>$scenario['proposed_dto_json']] as $name=>$expected) {
            $fields = $xp->query($form.'//input[@name="'.$name.'" and @type="hidden" and not(@disabled)]');
            check($fields->length===1 && $fields->item(0)->getAttribute('value')===$expected, 'Retirement '.$name);
        }
        check($xp->query($form.'//input[@name="acknowledged" and @type="checkbox" and @value="1" and @required and not(@checked or @disabled)]')->length===1, 'Explicit retirement acknowledgment');
        check($xp->query($form.'//textarea[@name="dispositions[7][reason]" and @required]')->length===(int)$conflict, 'Retirement reason only for conflict');
        check($xp->query($form.'//button[@type="submit" and @name="refresh_preview" and @value="1" and @formnovalidate and not(@disabled) and @formaction="'.base_url('settings/preview-schedule-impact').'"]')->length===1, 'Refresh frozen retirement');
        check($xp->query($form.'//button[@type="submit" and not(@formaction or @formnovalidate or @disabled)]')->length===1, 'Validated retirement apply');
    }
    $dto['working_days']=[];$data['proposed_dto_json']=json_encode($dto);
    $data['report']['items']=[];$data['report']['after_conflicts_count']=0;
    $empty=view('settings/schedule_impact_preview',$data);
    check(str_contains($empty,esc(lang('DoctorScheduleSettings.noWorkingDays'))),'Closed clinic proposal explained');
    check(str_contains($empty,esc(lang('DoctorScheduleSettings.pendingPreview'))),'No-conflict preview remains pending');

}
echo "PASS: $checks focused translation/rendering safeguards; no database connection.\n";
