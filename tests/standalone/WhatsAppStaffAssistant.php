<?php

declare(strict_types=1);

use App\Services\WhatsAppStaffAssistant;
use App\Services\ClinicAssistantLanguage;
use App\Services\ClinicAssistantReads;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Model;

if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/WhatsAppWebhookJournal.php';
require_once __DIR__ . '/../../app/Services/ClinicAssistantReads.php';
require __DIR__ . '/../../app/Models/ClinicSubscriptionModel.php';
require __DIR__ . '/../../app/Services/WhatsAppStaffSession.php';

$db = new BaseConnection();
Model::useJournal($db);
$db->valid = false;
try {
    Model::$store->accept($db, fn() => true, fn() => throw new LogicException('unexpected acceptance'));
    throw new LogicException('entered a failed transaction');
} catch (RuntimeException $error) {
    check(!$db->transStatus() && $error->getMessage() === 'Staff transaction unavailable', 'preserve caller failure');
}
$db->resetTransStatus();
$now = new DateTimeImmutable('2026-12-18T19:00:00Z');
$app = new class implements CodeIgniter\Session\SessionInterface {
    public int $clinic = 7;
    public function get(string $key): mixed {
        return match ($key) {
            'global_mode' => false, 'active_clinic_id' => $this->clinic,
            'active_clinic_membership_id' => 51, 'active_clinic_role_id' => 19, default => null,
        };
    }
};
$auth = new App\Libraries\IonAuth();
$membership = new App\Models\ClinicUserModel();
$subscription = ['status'=>'active'];
$owners = [];
$withdrawals = [];
$permissions = new App\Services\PermissionService();
$roles = new App\Models\RoleModel();
$plan = new App\Services\PlanGuard();
$session = new App\Services\WhatsAppStaffSession($auth, $app, $membership, $permissions);
$restart = function () use ($permissions, $roles, $plan, $session, &$owners, &$withdrawals, &$now, &$subscription) {
    return new WhatsAppStaffAssistant(Model::$store, $permissions, $roles, $plan, str_repeat('k', 32),
        $session->confirm(7),
        function ($clinic, $sender, $identity) use (&$owners, &$withdrawals, &$now, &$subscription) {
            if (!App\Models\ClinicSubscriptionModel::evaluateStanding($subscription, $now->getTimestamp())['is_valid']) return [];
            return array_intersect_assoc($identity, $withdrawals) ? [] : $owners;
        },
        function () use (&$now) { return $now; }, 60, 300, 10, 5, 3);
};
$assistant = $restart();
$number = '009876';
$owners[] = ['sender_digest' => $assistant->senderDigest($number), 'patientMatches' => 0,
    'appointments.create' => true, 'finance.reports' => true, 'reportsEntitled' => true,
    'clinicNow' => new DateTimeImmutable('2026-12-18T23:59:00+02:00')] + $staffRow;

// Feed only fresh rows accepted by the canonical signed webhook in its synthetic environment.
$send = function (int $event, string $body, bool $tamper = false, string $from = '009876',
    array $identifiers = [], array $contacts = [])
    use (&$assistant, $db, $direct) {
    $id = "candidate-$event";
    $message = ['id' => $id, 'type' => 'text', 'from' => $from, 'text' => ['body' => $body]] + $identifiers;
    Model::$sequence = $event - 1;
    $result = signedBatch(function ($row, ...$args) use ($db, $assistant) {
        $db->journal[$row['id']] = $row;
        return ['status' => $assistant->inbound($row['id'], ...$args)];
    }, [['metadata' => $direct, 'messages' => [$message], 'contacts' => $contacts]], $tamper);
    return $result[$id]['status'] ?? 'silent';
};
$replay = static function (int $event) use (&$assistant, $db, $number) {
    return $assistant->inbound($event, 7, $number, false, json_decode($db->journal[$event]['payload_json'], true));
};
$auth->authenticated = false;
check(!$assistant->begin($number), 'unverified app');
$auth->authenticated = true;
$grants = $permissions->grants;
$permissions->grants = [];
check(!$assistant->begin($number), 'no authorized shortcut');
$permissions->grants = $grants;
$owners[0]['number'] = '000123';
check(!$assistant->begin($number), 'approved profile must match the keyed sender');
$owners[0]['number'] = $number;
$owners[] = $owners[0];
check(!$assistant->begin($number), 'ambiguous sender');
array_pop($owners);
$first = $assistant->begin($number);
$now = $now->modify('+60 seconds');
check($send(1, $first) === 'silent', 'expired proof');
$proof = $assistant->begin($number);
check($send(2, $first) === 'silent' && $send(3, $proof, true) === 'silent', 'rotated and unsigned proofs');
$permissions->active = false;
check($send(4, $proof) === 'silent', 'membership lost before verification');
$permissions->active = true;
check($send(50, $proof) === 'silent', 'restored access must not revive an invalidated challenge');
$proof = $assistant->begin($number);
check($send(5, $proof) === 'linked' && $send(6, $proof) === 'silent', 'single use');
$interrupted = null;
signedBatch(static function ($row, ...$args) use ($db, $assistant, &$interrupted) {
    $db->journal[$row['id']] = $row;
    $interrupted = $assistant->inbound($row['id'], ...$args);
    $db->valid = false; // CI marks a failed statement before the callback unwinds.
    throw new RuntimeException('private interruption after enqueue');
}, [['metadata' => $direct, 'messages' => [['id' => 'candidate-7', 'type' => 'text', 'from' => $number,
    'text' => ['body' => 'شو في فاضي بكرا']]], 'contacts' => []]], interrupted: true);
check($interrupted === 'queued' && !$db->jobs && !isset($db->journal[7]) && !$db->transDepth, 'no orphan command');
check($db->transStatus(), 'rolled back acceptance permits retry on the isolated connection');
check($send(7, 'help', true) === 'silent' && !$db->jobs, 'retry still requires a signature');
$assistant = $restart();
check($send(7, 'شو في فاضي بكرا') === 'queued' && $db->jobs[7]['target_date'] === '2026-12-19', 'clinic day');
check($send(7, 'help') === 'silent' && count($db->jobs) === 1 && $db->transStatus(), 'one command after retry');
check(!str_contains(serialize([$db->jobs, $db->links]), $number)
    && !str_contains(serialize([$db->jobs, $db->links]), $proof)
    && !str_contains(serialize($db->jobs), 'شو في فاضي بكرا'), 'no source data copies');
$assistant = $restart();
$db->journal[8] = ['id' => 8] + $db->journal[7];
check($replay(7) === 'silent' && $replay(8) === 'silent', 'event and provider replay');
$db->journal[8]['provider_event_id'] = 'different';
check($replay(8) === 'silent', 'mismatched provider id');
check(!$assistant->claim(7, 8), 'another clinic cannot claim the command');
$token = $assistant->claim(7);
check($token && !$assistant->claim(7), 'exclusive lease');
$now = $now->modify('+10 seconds');
$new = $assistant->claim(7);
$never = fn () => throw new LogicException('unexpected enqueue');
check($new && $assistant->process(7, $token, $never) === 'stale', 'expired worker fenced');
check($assistant->process(7, $new, fn () => null) === 'queued' && !$assistant->claim(7), 'retry delay');
$now = $now->modify('+5 seconds');
$receipt = fn ($job) => ['status' => 'queued', 'recipient_type' => 'user', 'recipient_id' => 42,
    'clinic_id' => 7, 'message_digest' => $job['message_digest'], 'notification_id' => 91, 'quotaConfirmed' => true];
$token = $assistant->claim(7);
check($assistant->process(7, $token, function ($job, $reply) use ($receipt) {
    check($reply['path'] === '/appointment/create?appointment_date=2026-12-19'
        && str_contains($reply['text'], 'الطبيب'), 'Arabic handoff');
    return $receipt($job);
}) === 'completed' && !$assistant->claim(7), 'confirmed queue only');
check($assistant->open(7) === '/appointment/create?appointment_date=2026-12-19', 'authenticated handoff');
$app->clinic = 8;
check(!$assistant->open(7), 'explicit selection required');
$app->clinic = 7;
$permissions->grants['appointments.create'] = false;
check(!$assistant->open(7) && $send(9, 'slots tomorrow') === 'silent', 'no stale directory grant');
$permissions->grants['appointments.create'] = true;
$subject = ['user_id' => 'private-subject'];
$contacts = [['wa_id' => '00222', 'user_id' => 'other'], ['wa_id' => '+' . $number, 'parent_user_id' => 'private-parent']];
foreach (['bsuid' => 'private-subject', 'parent_bsuid' => 'private-parent'] as $key => $withdrawal) {
    $event = $key === 'bsuid' ? 80 : 82;
    $withdrawals = [$key => $withdrawal];
    check($send($event, 'help', identifiers: $subject, contacts: $contacts) === 'silent', 'withdrawn ' . $key);
    $withdrawals = [];
    check($send(++$event, 'help', identifiers: $subject, contacts: $contacts) === 'queued', 'clean identifiers');
    check(!str_contains(serialize([$db->jobs, $db->links]), $withdrawal), 'no identity copies');
    $withdrawals = [$key => $withdrawal];
    check(!$restart()->claim($event) && $db->jobs[$event]['status'] === 'cancelled', 'late withdrawal ' . $key);
    $withdrawals = [];
}
$gates = [&$owners[0]['enabled'], &$plan->whatsApp, &$owners[0]['canReceive'], &$plan->reports,
    &$permissions->grants['finance.reports'], &$permissions->active];
foreach ($gates as $i => &$gate) {
    $event = 10 + $i;
    check($send($event, 'cash today') === 'queued', 'cash intake');
    $token = $assistant->claim($event);
    $gate = false;
    check($assistant->process($event, $token, $never) === 'cancelled', "lost gate $i");
    $gate = true;
}
unset($gate);
check($send(16, 'help') === 'queued', 'interrupted claim');
$token = $assistant->claim(16);
try {
    $assistant->process(16, $token, $never);
    throw new RuntimeException('exception lost');
} catch (LogicException $error) {
    check($error->getMessage() === 'unexpected enqueue' && $db->jobs[16]['status'] === 'processing', 'rollback');
}
$now = $now->modify('+10 seconds');
foreach (['queued', 'failed'] as $expected) {
    check($assistant->process(16, $assistant->claim(16), fn () => null) === $expected, 'bounded retries');
    $now = $now->modify('+5 seconds');
}
check($send(17, 'help') === 'queued', 'expiry intake');
$now = $now->modify('+300 seconds');
check(!$assistant->claim(17) && $db->jobs[17]['status'] === 'failed', 'expired job');
$owners[0]['patientMatches'] = 1;
check($send(18, 'help') === 'silent', 'patient overlap');
$owners[0]['patientMatches'] = 0;
$owners[0]['entitled'] = false;
check($send(19, 'help') === 'silent', 'assistant entitlement required independently of WhatsApp setup');
$owners[0]['entitled'] = true;
check($send(20, 'help') === 'queued' && $assistant->process(20, $assistant->claim(20),
    fn ($job) => ['status' => 'blocked'] + $receipt($job)) === 'failed', 'blocked ID');
$permissions->grants['appointments.view'] = false;
$permissions->grants['appointments.read'] = true;
check($send(63, 'schedule today') === 'queued', 'read alias intake');
check($assistant->process(63, $assistant->claim(63), $receipt) === 'completed' && $assistant->open(63), 'read alias permitted');
$permissions->grants['appointments.read'] = false;
check(!$assistant->open(63), 'read alias revoked');
$permissions->grants['appointments.view'] = true;
foreach ([60 => 'lease', 61 => 'midnight', 62 => 'both'] as $event => $case) {
    check($send($event, 'schedule today') === 'queued', 'slow handoff intake');
    $before = $owners[0]['clinicNow'];
    $outcome = $assistant->process($event, $assistant->claim($event), function ($job) use (&$now, &$owners, $case, $receipt) {
        if ($case !== 'midnight') $now = $now->modify('+10 seconds');
        if ($case !== 'lease') $owners[0]['clinicNow'] = $owners[0]['clinicNow']->modify('+1 minute');
        return $receipt($job);
    });
    check($outcome === ($case === 'midnight' ? 'cancelled' : 'stale') && empty($db->jobs[$event]['notification_id']), $case);
    $owners[0]['clinicNow'] = $before;
}
// Model one claimed DispatchService notification per completed command.
// The guarded SQL scenario below the CLI tier uses DispatchService itself.
$prepare = static function (int $event, string $text, array $contacts = []) use ($send, $assistant, $receipt, $db): int {
    check($send($event, $text, contacts: $contacts) === 'queued', 'accepted signed command');
    $id = 1000 + $event;
    $status = $assistant->process($event, $assistant->claim($event), function ($job, $reply) use ($receipt, $db, $id, $event) {
        $db->notifications[$id] = ['id' => $id, 'clinic_id' => 7, 'recipient_type' => 'user', 'recipient_id' => 42,
            'channel_type' => 'whatsapp', 'initiated_by_user_id' => 42, 'recipient_address' => null,
            'parent_notification_id' => null, 'locked_by' => 'recorder', 'locked_at' => 'claimed', 'status' => 'processing',
            'payload_json' => json_encode(['text' => $reply['text'], 'staff_command_event' => $event], JSON_THROW_ON_ERROR)];
        $db->attempts[$id] = [['status' => 'sending', 'provider_message_id' => null]];
        return ['notification_id' => $id] + $receipt($job);
    });
    check($status === 'completed', 'reply queued');
    return $id;
};
$recorded = [];
$record = static function (int $event) use ($assistant, &$recorded): bool {
    return $assistant->recordReply(7, 1000 + $event, $event, 'recorder', static function ($reply) use (&$recorded) {
        $recorded[] = $reply;
        return true;
    });
};
foreach ([70 => ['help', 'Cash received today', null], 71 => ['شو في فاضي بكرا', 'الطبيب', 71],
    72 => ['cash today', 'marked as cash', 72], 73 => ['جدول اليوم', 'مواعيد اليوم', 73]] as $event => [$text, $expected, $open]) {
    $id = $prepare($event, $text);
    check(!$assistant->recordReply(8, $id, $event, 'recorder', $never)
        && !$assistant->recordReply(7, $id + 1, $event, 'recorder', $never)
        && !$assistant->recordReply(7, $id, $event, 'former', $never), 'exact scope, receipt and claim');
    check($record($event), 'recorded fresh reply');
    $last = end($recorded);
    check($last['sender_digest'] === $assistant->senderDigest($number) && $last['user_id'] === 42
        && $last['clinic_id'] === 7 && str_contains($last['text'], $expected)
        && !isset($last['path']) && $last['open_event'] === $open, 'localized reply to enrolled actor only');
    $db->notifications[$id]['status'] = $db->attempts[$id][0]['status'] = 'sent';
    check(!$record($event) && $send($event, 'help') === 'silent' && !$assistant->claim($event), 'no repeat delivery');
}
$savedGrants = $permissions->grants;
$permissions->grants += ['patients.view'=>true, 'finance.view'=>true, 'finance.edit'=>true];
$owners[0]['dailySummary'] = static fn($intent, $locale) => $intent . '/' . $locale;
foreach ([120=>['كم موعد ضايل اليوم؟','remaining/ar','2026-12-18'],121=>['وبكرا بعد الأربعة؟','tomorrow/ar','2026-12-19'],
          122=>['How many visits are left today?', 'remaining/en','2026-12-18'],123=>['And tomorrow after four?', 'tomorrow/en','2026-12-19']]
        as $event=>[$question,$summary,$date]) {
    $id = $prepare($event, $question);
    check($db->jobs[$event]['target_date'] === $date && $db->jobs[$event]['intent'] === 'schedule', 'scoped schedule family');
    check($record($event) && str_starts_with(end($recorded)['text'], $summary), 'fresh visit count');
    $db->notifications[$id]['status'] = 'sent';
}
foreach ([124=>'طيب احجز أول موعد لنور',125=>'Received from Noor 75.50 ILS card',126=>'تحصيلات المرضى اليوم',
          127=>'Book Noor Salem tomorrow afternoon with Dr. Layla, 30 minutes'] as $event=>$question) {
    $id = $prepare($event, $question);
    check($record($event), 'simulated draft accepted');
    $reply = end($recorded);
    $handle = $reply['continuation'];
    check(is_string($handle) && strlen($handle) === 48 && !$assistant->open($event)
        && !preg_match('/Noor|نور|75[.]50/u', serialize($reply)), 'opaque continuation only');
    if ($event === 125) $permissions->grants['finance.edit'] = false;
    if ($event === 126) $app->clinic = 8;
    $draft = $assistant->resume($handle);
    check(match ($event) {
        124 => $draft['name'] === 'نور' && $draft['after'] === '16:00',
        127 => $draft['name'] === 'noor salem' && $draft['minutes'] === 30,
        default => $draft === null,
    }, 'same verified actor, selection and current rights');
    $permissions->grants['finance.edit'] = true;
    $app->clinic = 7;
    check(!$assistant->resume($handle), 'continuation single use');
    $db->notifications[$id]['status'] = 'sent';
}
// Read the same structured task on each channel. Money stays behind authenticated continuation.
$continue = static function (int $event, string $text) use ($prepare, $assistant, $db): ?string {
    $id = $prepare($event, $text);
    $reply = null;
    check($assistant->recordReply(7, $id, $event, 'recorder', static function ($row) use (&$reply) {
        $reply = $row;
        return true;
    }), 'isolated reply');
    $db->notifications[$id]['status'] = 'sent';
    check(!preg_match('/Noor|نور|USD|75[.]50|120[.]00/u', serialize($reply)), 'no draft details in chat');
    return $reply['continuation'] ?? null;
};
$event = 200;
foreach (['مية وعشرين'=>12000,'مية و عشرين'=>12000,'ألف و ميتين'=>120000,'ألف و مية و خمسة و عشرين و نص'=>112550,
    'ميتين وربع'=>20025,'ألفين و ثلاث أرباع'=>200075,'١٢٣٫٤٥'=>12345] as $words=>$amount) {
    $body = "قبضت من سارة $words شيكل كاش";
    $local = ClinicAssistantLanguage::parse($body);
    check($local['name'] === 'سارة' && $local['cents'] === $amount, 'complete amount and patient');
    check($restart()->resume($continue(++$event, $body)) === $local, 'staff and app amount match');
    $continue(++$event, 'قبضت من سارة ١ شيكل كاش');
    $edit = "لا، $words بالبطاقة";
    $updated = $restart()->resume($continue(++$event, $edit));
    check($updated['edit'] && $updated['name'] === 'سارة' && $updated['cents'] === $amount && $updated['method'] === 'card', 'staff correction');
}
foreach (['مية و','مليون و ميتين','مية عشرين','مية و 20','مية و و عشرين','١،٢٠٠','نص وربع','ألف و ميتين أو مية'] as $invalid) {
    $body = "قبضت من سارة $invalid شيكل كاش";
    check(ClinicAssistantLanguage::parse($body) === ['intent'=>'clarify'] && !$continue(++$event,$body), 'no partial amount');
    $continue(++$event, 'قبضت من سارة ١ شيكل كاش');
    check(!$continue(++$event,"لا، $invalid بالبطاقة"), 'no partial correction');
}
foreach (['خمسمية','تلاتمية','وَأَرْبَعْمِيّة','ثلاثمائة','أحدعش','وحداش','تسعتعش','طعش'] as $fragment) {
    $body = "قبضت من سارة $fragment مبلغ عشرين شيكل كاش";
    check(ClinicAssistantLanguage::parse($body) === ['intent'=>'clarify'] && !$continue(++$event, $body), 'fused number in name');
}
foreach (['قبضت من سارة مية مبلغ عشرين شيكل كاش', 'قبضت من سارة ومية مبلغ عشرين شيكل كاش',
    'received from Noor one hundred 20 ILS cash', 'received from Noor twenty-five 20 ILS cash'] as $body) {
    check(ClinicAssistantLanguage::parse($body) === ['intent'=>'clarify'] && !$continue(++$event, $body), 'amount in patient name');
}
check(ClinicAssistantLanguage::parse('قبضت من سارة سالم مبلغ مية و عشرين شيكل كاش')['name'] === 'سارة سالم', 'explicit name boundary');
$boundary = new DateTimeImmutable('2027-01-01T01:10:00+02:00');
foreach ([
    ['Patient collections this week', 'Just cash', 'Compare with last week', 'All methods'],
    ['قديش قبضنا من المرضى هالأسبوع؟', 'طيب بس نقدي؟', 'وقارنها بالأسبوع اللي قبله', 'كل الطرق'],
    ['How much have patients paid today and what do they still owe?', 'Cash only, compare to yesterday'],
    ['كم قبضنا من المرضى اليوم وكم بقي عليهم؟', 'بس الكاش، وقارنه بمبارح'],
] as $index=>$questions) {
    $local = [];
    foreach ($questions as $step=>$question) {
        $local = ClinicAssistantLanguage::parse($question, $local);
        $handle = $continue(++$event, $question);
        $resumed = $assistant->resume($handle);
        check($local === $resumed && $local['intent'] === 'report' && !$assistant->resume($handle), 'private report parity');
        check($resumed['cash'] === ($step > 0 && $step < 3), 'method retained or reset');
    }
    $weekly = $index < 2;
    $expected = $weekly ? [['2026-12-28','2027-01-01'],['2026-12-21','2026-12-25']]
        : [['2027-01-01','2027-01-01'],['2026-12-31','2026-12-31']];
    $dates = [];
    $answer = ClinicAssistantReads::report($resumed, $boundary, (bool)($index%2),
        static function ($from,$to) use (&$dates) {
            $dates[] = [$from,$to];
            return ['cash'=>75.50,'total'=>120.00,'currency'=>count($dates) === 1 ? 'USD' : 'UNKNOWN'];
        }, static fn($day)=>$day === '2027-01-01' ? '44.50 USD' : null);
    check($dates === $expected && str_contains($answer, $weekly ? '120.00 USD' : '75.50 USD')
        && !str_contains($answer, 'UNKNOWN') && str_contains($answer,'44.50 USD') === !$weekly, 'dates, separate position and unknown unit');
}
foreach ([['Received from Noor 120 USD cash','Actually 75.50 card'],['قبضت من نور ١٢٠ USD كاش','لا، ٧٥٫٥٠ بالبطاقة']] as [$initial,$edit]) {
    $old = $continue(++$event,$initial);
    $new = $continue(++$event,$edit);
    $draft = $assistant->resume($new);
    check(!$assistant->resume($old) && $draft === ClinicAssistantLanguage::parse($edit, ClinicAssistantLanguage::parse($initial))
        && $draft['currency'] === 'USD' && $draft['cents'] === 7550 && $draft['method'] === 'card', 'edit supersedes draft');
}
$stale = $continue(++$event,'Patient collections today');
$delayed = ++$event;
$lateId = $prepare($delayed,'Just cash');
$replacement = $continue(++$event,'Patient collections this week');
check(!$assistant->resume($stale) && !$assistant->recordReply(7,$lateId,$delayed,'recorder',$never)
    && $assistant->resume($replacement)['week'], 'late daily filter cannot move to weekly report');
$interrupted = ++$event;
$interruptedId = $prepare($interrupted,'Just cash');
$recovered = null;
check($restart()->recordReply(7,$interruptedId,$interrupted,'recorder',static function ($reply) use (&$recovered) {
    $recovered = $reply['continuation'];
    return true;
}), 'new worker recovers journal-bound context');
check(!str_contains(serialize($db->jobs), $recovered), 'handle omitted from command storage');
$restored = $restart()->resume($recovered);
check($restored['cash'] && $restored['week'] && !$restart()->resume($recovered), 'exact filters recovered once after restart');
check(!$restart()->recordReply(7,$interruptedId,$interrupted,'recorder',$never), 'restart refuses repeated delivery');
$lost = $continue(++$event, 'Patient collections today');
unset($db->journal[$event]);
check(!$restart()->resume($lost), 'retired journal cannot be inferred from cash enum');
foreach (['yes','لا تسجل','compare with yesterday','احجز لنور اليوم بكرا بعد العصر عند د. ليلى نص ساعة'] as $refusal) {
    check($continue(++$event,$refusal) === null, 'no continuation on refusal or orphan follow-up');
}
$old = $continue(++$event,'Received from Noor 120 USD cash');
check($continue(++$event,'cancel') === null && !$assistant->resume($old), 'cancel invalidates a pending draft');
$before = $now;
$revoked = $continue(++$event,'Patient collections today');
$permissions->grants['finance.reports'] = false;
check(!$assistant->resume($revoked), 'report grant checked at handoff');
$permissions->grants['finance.reports'] = true;
check(!$continue(++$event,'Just cash'), 'restored permission cannot revive discarded context');
$localTime = $owners[0]['clinicNow'];
$owners[0]['clinicNow'] = new DateTimeImmutable('2026-12-18T23:59:00+02:00');
$now = $owners[0]['clinicNow']->setTimezone(new DateTimeZone('UTC'));
$priorDay = $continue(++$event,'Patient collections today');
$owners[0]['clinicNow'] = $owners[0]['clinicNow']->modify('+2 minutes');
$now = $now->modify('+2 minutes');
check(!$continue(++$event,'بس نقدي') && !$assistant->resume($priorDay), 'clinic midnight breaks context before expiry');
$owners[0]['clinicNow'] = $localTime;
$now = $before;
$expired = $continue(++$event,'Patient collections today');
$now = $now->modify('+301 seconds');
check(!$assistant->resume($expired) && !$continue(++$event,'Just cash'), 'expired handoff and follow-up');
$now = $before;
echo "Signed channel parity passed for daily and weekly reports, edits, interruptions and refusals.\n";
check($send(128, 'schedule today', identifiers:['context'=>['forwarded'=>true]]) === 'silent', 'forwarded');
check($send(129, 'schedule today', identifiers:['group_id'=>'synthetic']) === 'silent', 'group');
$permissions->grants = $savedGrants;
$reads = [];
$owners[0]['dailySummary'] = static function ($intent, $locale) use (&$reads) {
    $reads[] = [$intent, $locale];
    return $intent === 'cash' ? '100.00 ILS' : '300.00 ILS';
};
foreach ([84 => ['Received today', 'received', 'en', '300.00 ILS'], 85 => ['قديش استلمنا نقدي؟', 'cash', 'ar', '100.00 ILS']]
    as $event => [$command, $intent, $locale, $amount]) {
    $reads = [];
    $id = $prepare($event, $command);
    $job = $db->jobs[$event];
    check($job['intent'] === 'cash' && $job['target_date'] === '2026-12-18' && $job['locale'] === $locale
        && $job['message_digest'] === hash('sha256', "candidate-$event", true), 'staged finance category, date and replay identity');
    check(!str_contains(serialize([$job, $db->notifications[$id]]), $amount) && !$reads, 'defer amount');
    $fresh = $restart();
    check($fresh->open($event) === '/finance/reports?start_date=2026-12-18&end_date=2026-12-18' && !$reads, 'open only');
    $plan->reports = false;
    check(!$fresh->open($event) && !$record($event) && !$reads, 'report entitlement refreshed');
    $plan->reports = true;
    $permissions->grants['finance.reports'] = false;
    check(!$fresh->open($event) && !$record($event) && !$reads, 'report permission refreshed');
    $permissions->grants['finance.reports'] = true;
    check($fresh->recordReply(7, $id, $event, 'recorder', static fn($reply) => str_starts_with($reply['text'], "$amount\n"))
        && $reads === [[$intent, $locale]], 'exact summary after restart');
    $db->notifications[$id]['status'] = 'sent';
    check(!$record($event) && $send($event, 'cash today') === 'silent' && !$fresh->claim($event)
        && count($reads) === 1, 'no duplicate summary');
}
$reads = [];
$id = $prepare(87, 'Openings tomorrow');
check($assistant->recordReply(7, $id, 87, 'recorder', static fn($reply) => str_contains($reply['text'], 'booking form')
    && str_contains($reply['text'], 'Nothing is booked.')) && !$reads, 'no openings summary or reservation');
$prepare(86, 'received today');
foreach (['cash today', 'تحصيلات اليوم', 'schedule today', 'help', 'STOP', null] as $changed) {
    $payload = json_decode($db->journal[86]['payload_json'], true);
    $payload['message']['text']['body'] = $changed;
    $db->journal[86]['payload_json'] = json_encode($payload, JSON_THROW_ON_ERROR);
    check(!$record(86) && !$reads, 'mismatched request cannot switch the queued summary');
}
unset($owners[0]['dailySummary']);
$savedTime = $now;
$localTime = $owners[0]['clinicNow'];
$owners[0]['clinicNow'] = new DateTimeImmutable('2026-12-18T23:59:59+02:00');
foreach ([95 => 'schedule today', 96 => 'received today', 97 => 'كاش اليوم'] as $event => $text) {
    $now = $owners[0]['clinicNow']->setTimezone(new DateTimeZone('UTC'));
    $prepare($event, $text);
    $owners[0]['dailySummary'] = static function () use (&$now) {
        $now = $now->modify('+2 seconds');
        return 'Private summary';
    };
    check(!$record($event) && count($recorded) === 12, 'summary crossing clinic midnight is discarded');
}
unset($owners[0]['dailySummary']);
$owners[0]['clinicNow'] = $localTime;
$now = $savedTime;
$id = $prepare(74, 'schedule today');
$original = $db->notifications[$id];
foreach (['recipient_type' => 'patient', 'recipient_id' => 43, 'recipient_address' => 'external',
    'parent_notification_id' => 77, 'payload_json' => '{"text":"forged"}'] as $field => $value) {
    $db->notifications[$id][$field] = $value;
    check(!$record(74), 'forged reply ' . $field);
    $db->notifications[$id] = $original;
}
$db->attempts[$id][] = $db->attempts[$id][0];
check(!$record(74), 'no repeat after uncertain attempt');
$prepare(78, 'schedule today', $contacts);
check($assistant->open(78) !== null, 'completed shortcut with matching contact');
$withdrawals = ['parent_bsuid' => 'private-parent'];
check(!$record(78) && !$assistant->open(78), 'late parent withdrawal prevents both delivery and opening');
$withdrawals = [];
$db->journal[78]['provider_event_id'] = 'different';
check(!$record(78) && !$assistant->open(78), 'mismatched original evidence cannot authorize a reply');
$prepare(75, 'schedule today');
$permissions->grants['appointments.view'] = false;
check(!$record(75), 'permission lost after enqueue');
$permissions->grants['appointments.view'] = true;
$owners[0]['patientMatches'] = 1;
check(!$record(75), 'late patient overlap');
$owners[0]['patientMatches'] = 0;
$now = $now->modify('+300 seconds');
check(!$record(75), 'late delivery');
$subscription = ['status'=>'active', 'end_at'=>gmdate('Y-m-d H:i:s', $now->getTimestamp()-86399), 'grace_days'=>1];
check($send(101, 'help') === 'queued' && $send(102, 'help') === 'queued', 'grace allows intake');
$claim = $assistant->claim(102);
$prepare(103, 'help');
$now = $now->modify('+1 second');
check(!$assistant->claim(101), 'archive before claim');
check($assistant->process(102, $claim, $never) === 'cancelled', 'archive before handoff');
check(!$record(103) && !$assistant->open(103) && $send(104, 'help') === 'silent', 'archive before recording and intake');
$subscription = ['status'=>'active'];
$prepare(76, 'help');
check($send(21, 'schedule today') === 'queued', 'schedule');
$owners[0]['clinicNow'] = $owners[0]['clinicNow']->modify('+1 minute');
check(!$assistant->claim(21) && $db->jobs[21]['status'] === 'cancelled', 'midnight');
check($send(22, 'help') === 'queued' && $assistant->disconnect($number), 'disconnect');
check($send(23, $assistant->begin($number)) === 'linked' && !$assistant->claim(22), 'revision fence');
check(!$record(76), 'relink cannot revive an old notification');
$prepare(77, 'help');
check($send(24, 'help') === 'queued', 'before stop');
$token = $assistant->claim(24);
$db->journal[51] = ['id' => 51, 'provider_event_id' => 'unexpected'] + $db->journal[24];
$db->journal[51]['payload_json'] = json_encode(['message' => [
    'type' => 'text', 'id' => 'wrong', 'from' => '000111', 'text' => ['body' => 'STOP']]]);
check($replay(51) === 'silent', 'inconsistent withdrawal routing');
$db->journal[51]['provider_event_id'] = 'wrong';
check($replay(51) === 'silent', 'matching provider id cannot override a different address');
check($send(25, 'توقف') === 'opt_out' && $assistant->process(24, $token, $never) === 'cancelled', 'withdrawal');
check(!$record(77) && count($recorded) === 12, 'withdrawal cancels confirmed handoff before delivery');
$owners[0]['actor'] = $auth->actor = $membership->row['user_id'] = 43;
check(!$restart()->begin($number), 'suppression survives reassignment and service recreation');
check($send(26, 'STOP', false, '001234') === 'opt_out', 'patient-only withdrawal');
check($db->links[7][bin2hex($assistant->senderDigest('001234'))]['state'] === 'suppressed', 'no owner needed');
echo "Staff candidate lifecycle passed with synthetic storage.\n";
