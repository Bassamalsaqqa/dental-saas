<?php
declare(strict_types=1);

// Reuse the real driver/client and its isolated quota, contact and HTTP doubles.
use App\Services\PatientWhatsAppSimulation;

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/WhatsAppCallQuota.php';
foreach (['WhatsAppOptOutText', 'ClinicWorkflowFormatter', 'ClinicWorkflowClaimService',
    'WorkflowTemplatePayload', 'WhatsAppWorkflowService', 'PatientWhatsAppSimulation'] as $service) {
    require __DIR__ . '/../../app/Services/' . $service . '.php';
}

function deniedAction(string $reason, Closure $action): void
{
    try {
        $action();
    } catch (DomainException $e) {
        check($e->getMessage() === $reason, $reason . ' got ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('Expected refusal ' . $reason);
}

$now = new DateTimeImmutable('2026-12-28T09:00:00Z');
$reminder = 'appointment_reminder';
$confirmation = 'appointment_confirmation';
$common = ['verified'=>true, 'subscribed'=>true, 'timezone'=>'UTC', 'start'=>'08:00', 'end'=>'17:00'];
$directory = [
    1=>['name'=>'عيادة تجريبية', 'manager'=>11, 'sender'=>'0000001111', 'account'=>'A', 'reception'=>31] + $common,
    2=>['name'=>'Sample clinic', 'manager'=>22, 'sender'=>'0000002222', 'account'=>'B', 'reception'=>32] + $common,
];
$checks = ['entitled'=>true, 'plan_capacity'=>true, 'call_capacity'=>true, 'sender_valid'=>true, 'staffed'=>true];
foreach (['A'=>'ar', 'B'=>'en'] as $account=>$language) {
    foreach ([$reminder, $confirmation] as $purpose) {
        $checks['templates'][$account][$purpose][$language] = ['approved'=>true, 'version'=>1,
            'name'=>$purpose . '_' . $language, 'checked'=>$now, 'expires'=>$now->modify('+1 day')];
    }
}
$patient = ['id'=>9, 'clinic_id'=>1, 'first_name'=>'PRIVATE', 'number'=>'+0000000001', 'relationship'=>'self',
    'authority_verified'=>true, 'verified'=>true, 'revision'=>1, 'exclusive'=>true, 'disputed'=>false];
$visit = ['id'=>17, 'clinic_id'=>1, 'patient_id'=>9, 'appointment_date'=>'2026-12-28',
    'appointment_time'=>'10:00:00', 'schedule_revision'=>1, 'status'=>'scheduled'];
$pilot = new PatientWhatsAppSimulation($directory, 99);
deniedAction('OWNER_REQUIRED', fn() => $pilot->platform(11, false));
$pilot->platform(99, false);
deniedAction('MANAGER_REQUIRED', fn() => $pilot->begin(1, 22, $now));
$conflict = $directory;
$conflict[2]['sender'] = $directory[1]['sender'];
$invalid = new PatientWhatsAppSimulation($conflict, 99);
deniedAction('SENDER_CONFLICT', fn() => $invalid->connect(1, 11, $invalid->begin(1, 11, $now), $now));
$expired = $pilot->begin(1, 11, $now);
deniedAction('AUTHORIZATION_EXPIRED', fn() => $pilot->connect(1, 11, $expired, $now->modify('+6 minutes')));
resetFixture();
$simulate = static function (int $clinic, string $sender, array $current, array $payload) use ($directory) {
    global $driver, $contact;
    check($sender === $directory[$clinic]['sender'], 'sender scoped');
    check(count($payload['template_components'][0]['parameters']) === 3
        && !str_contains(json_encode($payload), 'PRIVATE'), 'minimal appointment template');
    $contact = ['wa_number'=>ltrim($current['number'], '+')];
    $GLOBALS['owner'] = $clinic;
    $GLOBALS['sender'] = $sender;
    return $driver->send(['recipient_type'=>'patient', 'recipient_id'=>$current['id'],
        'payload_json'=>json_encode($payload, JSON_THROW_ON_ERROR)], $clinic, ['config'=>['phone_number_id'=>$sender]]);
};
foreach ([1=>'ar', 2=>'en'] as $clinic=>$language) {
    $actor = $directory[$clinic]['manager'];
    $sender = $directory[$clinic]['sender'];
    $v = ['clinic_id'=>$clinic] + $visit;
    $p = ['clinic_id'=>$clinic] + $patient;
    $ticket = $pilot->begin($clinic, $actor, $now);
    check($pilot->connect($clinic, $actor, $ticket, $now) === '•••• ' . substr($sender, -4), 'masked connection');
    deniedAction('AUTHORIZATION_EXPIRED', fn() => $pilot->connect($clinic, $actor, $ticket, $now));
    $pilot->preferences($clinic, $actor, [$reminder, $confirmation], 90);
    deniedAction('CONSENT_REQUIRED', fn() => $pilot->queue($clinic, $v, $p, $reminder, $now, $checks));
    $pilot->consent($clinic, $actor, $p, $reminder, $language, 'written', 'notice-1', $now);
    deniedAction('CONSENT_REQUIRED', fn() => $pilot->queue($clinic, $v, $p, $confirmation, $now, $checks));
    $key = $pilot->queue($clinic, $v, $p, $reminder, $now, $checks);
    deniedAction('DUPLICATE', fn() => $pilot->queue($clinic, $v, $p, $reminder, $now, $checks));
    check($pilot->dispatch($clinic, $key, $v, $p, $now, $checks, $simulate) === 'accepted', 'provider acceptance');
    deniedAction('RECEIPT_MISMATCH', fn() => $pilot->receipt($clinic, 'wrong', $key, 'offline', 'delivered'));
    foreach (['delivered','sent','failed'] as $status) {
        check($pilot->receipt($clinic, $sender, $key, 'offline', $status) === 'delivered', 'monotonic receipt');
    }
    $reply = $pilot->inbound($sender, 'reply', $p['number'], 'change visit', $now);
    check($reply === ['clinic_id'=>$clinic, 'reception'=>30+$clinic, 'status'=>'staff_review'], 'staffed routing');
}
check($http->posts === 2 && count($ledger->calls) === 2, 'one call each');
$baseline = clone $pilot;
$visit['id']++;
$key = $pilot->queue(1, $visit, $patient, $reminder, $now, $checks);
$pending = clone $pilot;
foreach ([['schedule_revision'=>2], ['status'=>'cancelled'], ['status'=>'no_show'], ['patient_id'=>12]] as $change) {
    $run = clone $pending;
    check(str_starts_with($run->dispatch(1, $key, $change + $visit, $patient, $now, $checks, $simulate), 'STALE'), 'stale visit');
}
foreach ([['exclusive'=>false], ['authority_verified'=>false], ['disputed'=>true], ['number'=>'+0000000002'],
    ['revision'=>2], ['relationship'=>'guardian'], ['clinic_id'=>2]] as $change) {
    $run = clone $pending;
    check(in_array($run->dispatch(1, $key, $visit, $change + $patient, $now, $checks, $simulate),
        ['VERIFY_RECIPIENT','CONSENT_REQUIRED'], true), 'contact changed');
}
foreach (['entitled','staffed','plan_capacity','call_capacity','sender_valid'] as $gate) {
    $run = clone $pending;
    check($run->dispatch(1, $key, $visit, $patient, $now, [$gate=>false]+$checks, $simulate) === strtoupper($gate), $gate);
}
$invalid = $checks;
$invalid['templates']['A'][$reminder]['ar']['approved'] = false;
deniedAction('TEMPLATE_REQUIRED', fn() => $baseline->queue(1, $visit, $patient, $reminder, $now, $invalid));
check($pilot->dispatch(1, $key, $visit, $patient, $now, $invalid, $simulate) === 'TEMPLATE_REQUIRED', 'approval revoked');
foreach (['payment_reminder', 'follow_up', 'no_show_follow_up'] as $purpose) {
    deniedAction('CHECK_PREFERENCES', fn() => $pilot->preferences(1, 11, [$purpose], 90));
}
$pilot = clone $pending;
$pilot->platform(99, true);
$pilot->platform(99, false);
check($pilot->dispatch(1, $key, $visit, $patient, $now, $checks, $simulate) === 'PLATFORM_PAUSED', 'no resurrection');
$pilot = clone $pending;
$pilot->preferences(1, 11, [], 90);
$pilot->preferences(1, 11, [$reminder], 90);
check($pilot->dispatch(1, $key, $visit, $patient, $now, $checks, $simulate) === 'PURPOSE_PAUSED', 'no stale resume');
$pilot = clone $pending;
$pilot->withdraw(1, 11, $patient, $now);
check($pilot->dispatch(1, $key, $visit, $patient, $now, $checks, $simulate) === 'WITHDRAWN', 'offline withdrawal');
check($http->posts === 2, 'all local refusals uncharged');
$pilot = clone $pending;
$http->responses = [429];
check($pilot->dispatch(1, $key, $visit, $patient, $now, $checks, $simulate) === 'queued', 'rate limited');
check($pilot->inbound('0000001111', 'stop', $patient['number'], 'ما تبعتولي رسائل', $now)['status'] === 'withdrawn', 'objection');
check($pilot->inbound('0000001111', 'stop', $patient['number'], 'STOP', $now)['status'] === 'duplicate', 'replay');
check($pilot->dispatch(1, $key, $visit, $patient, $now->modify('+2 minutes'), $checks, $simulate) === 'WITHDRAWN'
    && $http->posts === 3, 'withdrawal before retry');
deniedAction('WITHDRAWN', fn() => $pilot->consent(1, 11, ['number'=>'+0000000002']+$patient, $reminder, 'ar', 'verbal', '2', $now));
deniedAction('WITHDRAWN', fn() => $pilot->consent(1, 11, ['id'=>10]+$patient, $reminder, 'ar', 'verbal', '2', $now));
$http->responses = [0];
foreach ([0, 5] as $minutes) {
    check($pending->dispatch(1, $key, $visit, $patient, $now->modify("+$minutes minutes"), $checks, $simulate) === 'uncertain', 'timeout');
}
check($http->posts === 4 && count($ledger->calls) === 4, 'timeout charged exactly once');
$other = ['clinic_id'=>2] + $patient;
$otherVisit = ['clinic_id'=>2] + $visit;
$otherKey = $pilot->queue(2, $otherVisit, $other, $reminder, $now, $checks);
check($pilot->dispatch(2, $otherKey, $otherVisit, $other, $now, $checks, $simulate) === 'accepted',
    'withdrawal applies to one clinic only');
$late = clone $baseline;
deniedAction('QUIET_HOURS', fn() => $late->queue(1, $visit, $patient, $reminder, $now->modify('+9 hours'), $checks));
$lateKey = $late->queue(1, $visit, $patient, $reminder, $now, $checks);
check($late->dispatch(1, $lateKey, $visit, $patient, $now->modify('+60 minutes'), $checks, $simulate) === 'STALE_VISIT', 'expiry');
$pilot = clone $baseline;
$pilot->connect(1, 11, $pilot->begin(1, 11, $now), $now);
deniedAction('PURPOSE_PAUSED', fn() => $pilot->queue(1, $visit, $patient, $reminder, $now, $checks));
$pilot = clone $baseline;
$key = $pilot->queue(1, $visit, $patient, $reminder, $now, $checks);
$calls = 0;
$limited = static function () use (&$calls) {
    ++$calls;
    return ['error_code'=>'131056'];
};
foreach ([0=>'queued', 30=>'queued', 60=>'queued', 120=>'failed', 180=>'failed'] as $seconds=>$outcome) {
    check($pilot->dispatch(1, $key, $visit, $patient, $now->modify("+$seconds seconds"), $checks, $limited) === $outcome, 'retry schedule');
}
check($calls === 3, 'bounded backoff');
echo "Patient WhatsApp simulation passed: two clinics, AR/EN, two deliveries, stale and withdrawn jobs held, timeout reserved.\n";

// A synthetic guardian needs a specific, current authority. Never infer it from a shared number.
$pilot = clone $baseline;
$sender = $directory[1]['sender'];
$proof = ['id'=>67, 'patient_id'=>9, 'clinic_id'=>1, 'verified'=>true, 'number'=>'+0000000067', 'revision'=>2];
$guardian = ['relationship'=>'guardian', 'number'=>$proof['number'], 'guardian'=>$proof] + $patient;
foreach ([['verified'=>false], ['id'=>0], ['revision'=>0], ['clinic_id'=>2], ['patient_id'=>10],
    ['number'=>$patient['number']]] as $change) {
    $bad = ['guardian'=>$change + $proof] + $guardian;
    deniedAction('VERIFY_RECIPIENT', fn() => $pilot->consent(1, 11, $bad, $reminder, 'ar', 'written', '1', $now));
}
deniedAction('CONSENT_REQUIRED', fn() => $pilot->queue(1, $visit, $guardian, $reminder, $now, $checks));
$pilot->consent(1, 11, $guardian, $reminder, 'ar', 'written', '1', $now);
$key = $pilot->queue(1, $visit, $guardian, $reminder, $now, $checks);
$sent = [];
$record = static function ($clinic, $sender, $contact, $payload) use (&$sent) {
    $sent[] = [$clinic, $sender, $contact['number']];
    check(array_keys($contact) === ['id', 'number'] && !isset($payload['guardian']) && !isset($payload['guardian_id']),
        'no guardian evidence passed to transport');
    return ['notification_status'=>'sent', 'provider_message_id'=>'receipt-' . count($sent)];
};
foreach ([['id'=>68], ['revision'=>3], ['verified'=>false]] as $change) {
    $copy = clone $pilot;
    $changed = ['guardian'=>$change + $proof] + $guardian;
    check(in_array($copy->dispatch(1, $key, $visit, $changed, $now, $checks, $record),
        ['VERIFY_RECIPIENT', 'CONSENT_REQUIRED'], true) && !$sent, 'guardian change stops dispatch');
}
$shared = clone $pilot;
$shared->consent(1, 11, ['id'=>10, 'number'=>$guardian['number']] + $patient, $reminder, 'ar', 'written', '1', $now);
check($shared->dispatch(1, $key, $visit, $guardian, $now, $checks, $record) === 'VERIFY_RECIPIENT'
    && !$sent, 'conflicting destination evidence');
check($pilot->dispatch(1, $key, $visit, $guardian, $now, $checks, $record) === 'accepted'
    && $sent === [[1, $sender, $guardian['number']]], 'only verified representative receives message');

// No chart or database is loaded. A permissive double must never be consulted for guardians.
class ChartSimulationDouble
{
    public function authorization(...$args): never { throw new LogicException('Unsupported chart guardian'); }
}
class_alias(ChartSimulationDouble::class, App\Services\PatientMessagingPermission::class);
$chartPilot = new PatientWhatsAppSimulation($directory, 99, new ChartSimulationDouble());
$chartPilot->platform(99, false);
$chartPilot->connect(1, 11, $chartPilot->begin(1, 11, $now), $now);
$chartPilot->preferences(1, 11, [$reminder], 90);
deniedAction('VERIFY_RECIPIENT', fn() => $chartPilot->queue(1, $visit, $guardian, $reminder, $now, $checks));

$queue = static function ($run, int $id) use ($visit, $guardian, $reminder, $now, $checks) {
    $next = ['id'=>$id] + $visit;
    return [$next, $run->queue(1, $next, $guardian, $reminder, $now, $checks)];
};
$uncertain = clone $pilot;
[$unknownVisit,$unknownKey] = $queue($uncertain, 41);
check($uncertain->dispatch(1,$unknownKey,$unknownVisit,$guardian,$now,$checks,
    static fn()=>['error_code'=>'WA_OUTCOME_UNKNOWN']) === 'uncertain', 'second delivery could have reached the guardian');
[$waiting,$waitingKey] = $queue($uncertain,42);
check($uncertain->inbound($sender,'unresolved',$guardian['number'],'change visit',$now)['status'] === 'ambiguous',
    'do not guess between confirmed and uncertain deliveries');
check($uncertain->dispatch(1,$waitingKey,$waiting,$guardian,$now,$checks,$record) === 'REPLY_REVIEW',
    'reception must resolve the reply first');
$shared = clone $pilot;
$shared->consent(1, 11, ['id'=>10, 'number'=>$guardian['number']] + $patient, $reminder, 'ar', 'written', '1', $now);
check($shared->inbound($sender, 'shared', $guardian['number'], 'Hello', $now)['status'] === 'ambiguous',
    'a single sent visit does not prove exclusive ownership');
$backoff = clone $pilot;
[$retryVisit, $retryKey] = $queue($backoff, 20);
$calls = 0;
foreach ([0, 60] as $seconds) {
    $time = $now->modify("+$seconds seconds");
    check($backoff->dispatch(1, $retryKey, $retryVisit, $guardian, $time, $checks, $limited) === 'queued', 'transient');
    $backoff->preferences(1, 11, [], 90);
    $backoff->preferences(1, 11, [$reminder], 90);
    $backoff->resume(1, 11, $retryKey, $retryVisit, $guardian, $time, $checks);
    check($backoff->dispatch(1, $retryKey, $retryVisit, $guardian, $time->modify('+59 seconds'), $checks, $limited)
        === 'queued' && $calls === 1 + intdiv($seconds, 60), 'resume respects backoff');
}
check($backoff->dispatch(1, $retryKey, $retryVisit, $guardian, $now->modify('+120 seconds'), $checks, $limited)
    === 'failed' && $calls === 3, 'pause cannot replenish attempts');
deniedAction('JOB_NOT_HELD', fn() => $backoff->resume(1, 11, $retryKey, $retryVisit, $guardian, $now, $checks));
[$next, $nextKey] = $queue($pilot, 21);
check($pilot->dispatch(1, $nextKey, $next, $guardian, $now, $checks, $record) === 'accepted', 'second visit');
[$later, $held] = $queue($pilot, 22);
deniedAction('SENDER_CONFLICT', fn() => $pilot->inbound('unknown', 'x', $guardian['number'], 'STOP', $now));
$reply = $pilot->inbound($sender, 'question', $guardian['number'], 'أي موعد؟', $now);
check($reply === ['clinic_id'=>1, 'reception'=>31, 'status'=>'ambiguous'], 'no guessed appointment');
check($pilot->inbound($sender, 'question', $guardian['number'], 'أي موعد؟', $now) === ['status'=>'duplicate'], 'single task');
check($pilot->inbound($sender, 'unknown', '+0000000123', 'change visit', $now)['status'] === 'ambiguous', 'unmatched reply');
deniedAction('RECEPTION_REQUIRED', fn() => $pilot->followUps(1, 32));
deniedAction('RECEPTION_REQUIRED', fn() => $pilot->resolve(1, 32, 'question', false, $now));
$open = $pilot->followUps(1, 31);
check(count($open) === 3 && $open['question']['masked'] === '•••• 0067'
    && !isset($pilot->followUps(2, 32)['question']) && !str_contains(serialize($pilot), 'أي موعد؟'), 'private staffed inbox');
deniedAction('REPLY_REVIEW', fn() => $queue($pilot, 23));
deniedAction('REPLY_REVIEW', fn() => $pilot->resume(1, 11, $held, $later, $guardian, $now, $checks));
$stopped = clone $pilot;
$stopped->resolve(1, 31, 'question', true, $now);
check($stopped->dispatch(1, $held, $later, $guardian, $now, $checks, $record) === 'WITHDRAWN', 'staff withdrawal');
$pilot->pauseClinic(1, 11, true);
$pilot = unserialize(serialize($pilot));
$pilot->resolve(1, 31, 'question', false, $now);
deniedAction('REPLY_UNAVAILABLE', fn() => $pilot->resolve(1, 31, 'question', false, $now));
check(!isset($pilot->followUps(1, 31)['question']), 'resolved while paused');
deniedAction('CLINIC_PAUSED', fn() => $pilot->resume(1, 11, $held, $later, $guardian, $now, $checks));
$pilot->pauseClinic(1, 11, false);
check($pilot->dispatch(1, $held, $later, $guardian, $now, $checks, $record) === 'REPLY_REVIEW', 'no automatic release');
deniedAction('MANAGER_REQUIRED', fn() => $pilot->resume(1, 22, $held, $later, $guardian, $now, $checks));
deniedAction('STALE_VISIT', fn() => $pilot->resume(1, 11, $held, ['status'=>'cancelled'] + $later, $guardian, $now, $checks));
deniedAction('STAFFED', fn() => $pilot->resume(1, 11, $held, $later, $guardian, $now, ['staffed'=>false]+$checks));
$pilot->resume(1, 11, $held, $later, $guardian, $now, $checks);
$pilot->pauseClinic(1, 11, true);
$pilot->pauseClinic(1, 11, false);
check($pilot->dispatch(1, $held, $later, $guardian, $now, $checks, $record) === 'CLINIC_PAUSED', 'clinic quarantine');
$pilot->resume(1, 11, $held, $later, $guardian, $now, $checks);
check($pilot->dispatch(1, $held, $later, $guardian, $now, $checks, $record) === 'accepted' && count($sent) === 3, 'reviewed recovery');
deniedAction('JOB_NOT_HELD', fn() => $pilot->resume(1, 11, $held, $later, $guardian, $now, $checks));
[$last, $lastKey] = $queue($pilot, 24);
$pilot->platform(99, true);
$pilot->inbound($sender, 'guardian-stop', $guardian['number'], 'توقف', $now);
$pilot->platform(99, false);
check($pilot->dispatch(1, $lastKey, $last, $guardian, $now, $checks, $record) === 'WITHDRAWN'
    && count($sent) === 3, 'guardian STOP survives platform recovery');
echo "Verified guardian, chart exclusion, ambiguous replies, reception ownership, pause and recovery passed.\n";

require __DIR__ . '/../../app/Services/PatientWhatsAppRehearsal.php';
function lang(string $key, array $args = [], ?string $language = null): string
{
    $language ??= $GLOBALS['locale'];
    return $GLOBALS['strings'][$language][substr($key, 7)] ?? throw new RuntimeException($key);
}
function esc($value, $context = null) { return htmlspecialchars($value, ENT_QUOTES); }
function csrf_field() { return '<input name="csrf" type="hidden" value="fixture">'; }
function base_url($path) { return '/' . $path; }
foreach (['en', 'ar'] as $locale) {
    $strings[$locale] = require __DIR__ . "/../../app/Language/$locale/Studio.php";
}
foreach (['en', 'ar'] as $locale) {
    $clinic = 7;
    foreach (['send'=>'delivered', 'reschedule'=>'stale', 'pause'=>'paused', 'withdraw'=>'withdrawn'] as $choice=>$end) {
        $exercise = new App\Services\PatientWhatsAppRehearsal($clinic, 13);
        foreach (['connect', 'choose', 'permit', $choice, 'restart'] as $action) {
            $practice = $exercise->view();
            ob_start();
            require __DIR__ . '/../../app/Views/settings/partials/communications/whatsapp_practice.php';
            $html = ob_get_clean();
            $document = new DOMDocument();
            $document->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NOERROR | LIBXML_NONET);
            $xpath = new DOMXPath($document);
            check($xpath->evaluate('count(//form[@action="/settings/rehearsePatientWhatsApp"]/input[@name="csrf"])') === 1.0
                && $xpath->evaluate('count(//button[@name="action" and @value="'.$action.'"])') === 1.0,
                'scoped rehearsal controls');
            if ($action === 'permit') {
                check(str_contains($html, lang('Studio.wa_practice_copy')) && !str_contains($html, '+0000000001'), 'preview');
            }
            $input = ['revision'=>(string) $practice['revision'], 'action'=>$action,
                'purpose'=>$locale === 'ar' ? $reminder : $confirmation, 'language'=>$locale];
            deniedAction('STALE_REHEARSAL', fn() => $exercise->act(8, 13, $input));
            deniedAction('STALE_REHEARSAL', fn() => $exercise->act(7, 14, $input));
            $exercise->act(7, 13, $input);
            $exercise = unserialize(serialize($exercise));
            deniedAction('STALE_REHEARSAL', fn() => $exercise->act(7, 13, $input));
            if ($action === $choice) {
                check($exercise->view()['stage'] === $end, 'session state ' . $end);
            }
        }
    }
}
echo "Studio rehearsal rendered and submitted EN/AR through session round trips.\n";
