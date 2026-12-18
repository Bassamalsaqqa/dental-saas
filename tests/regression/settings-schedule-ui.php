<?php
// Focused real-view rendering with synthetic values and framework helpers only; no database bootstrap.
declare(strict_types=1);
$root = dirname(__DIR__, 2);
define('APPPATH', $root.'/app/');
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
function old(string $key, $default = null) { return $default; }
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
foreach (['DoctorScheduleSettings','ClinicRooms'] as $group) {
    checkCatalog(require APPPATH.'Language/en/'.$group.'.php', require APPPATH.'Language/ar/'.$group.'.php', $group);
}
foreach (['en','ar'] as $locale) {
    $context = [
        'settingsEdit'=>true, 'is_rtl'=>$locale==='ar', 'canViewDoctor'=>true,
        'settings'=>['working_hours_start'=>'09:00','working_hours_end'=>'17:00','working_days'=>['monday']],
        'provider_settings'=>['schema_ready'=>true,'has_bookable_doctors'=>true,'members'=>[['user_id'=>12,'name'=>'<b>Doctor</b>']]],
        'room_settings'=>['ready'=>true,'rooms'=>[['id'=>4,'name'=>'<b>Room</b>','is_active'=>1]]],
    ];
    $hours = view('settings/partials/hours',$context);
    $xp = dom($hours);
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
    $sessionFlags = [];
    $outcome=['compliant'=>false,'code'=>'OUTSIDE_CLINIC_HOURS','reason'=>'<img src=x onerror=alert(1)>'];
    $item=['appointment_id'=>7,'appointment_date'=>'2030-01-07','appointment_time'=>'10:00','end_time'=>'10:30','duration'=>30,'status'=>'scheduled','provider_user_id'=>null,'chair_name'=>'<script>bad()</script>','before_outcome'=>$outcome,'after_outcome'=>$outcome,'edit_url'=>null];
    $dto=['working_hours_start'=>'11:00','working_hours_end'=>'17:00','working_days'=>['monday'],'appointment_duration'=>'45','dynamic_doctor_scheduling_enabled'=>'0','booking_chair_count'=>'1','booking_chair_names'=>['<b>Proposed</b>']];
    $report=['total_future_visits'=>1,'before_conflicts_count'=>1,'after_conflicts_count'=>1,'state_digest'=>str_repeat('b',64),'items'=>[$item],'affected_appointment_ids'=>[7]];
    $data=['is_rtl'=>$locale==='ar','target_label'=>'Clinic','target_type'=>'clinic_hours','target_id'=>null,'proof_token'=>str_repeat('a',64),'proposed_dto_json'=>json_encode($dto),'report'=>$report,'latest_audit'=>null,'retained_exceptions'=>[],'current_dto'=>$dto];
    $preview=view('settings/schedule_impact_preview',$data); $xp=dom($preview);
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
    $canEdit=false;
    check(dom(view('settings/schedule_impact_report',$data))->query('//form')->length===0,'Read-only recheck');
    $canEdit=true;
    $roomData=[
        'target_type'=>'room_retirement','target_id'=>4,'target_label'=>'<script>Room</script>',
        'proposed_dto_json'=>json_encode(['room_id'=>4]),
    ]+$data;
    $roomPreview=view('settings/schedule_impact_preview',$roomData);
    $xp=dom($roomPreview);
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