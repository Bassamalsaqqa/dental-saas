<?php

declare(strict_types=1);

use App\Services\WhatsAppStaffText;

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../../app/Services/WhatsAppOptOutText.php';
require __DIR__ . '/../../app/Services/WhatsAppStaffText.php';

function check(bool $ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException($case);
    }
}

$full = ['actor' => 7, 'clinic' => 8, 'clinicNow' => new DateTimeImmutable('2026-12-31T23:59:00-04:00'),
    'uniqueStaff' => true, 'connected' => true, 'clinicSelected' => true, 'activeMember' => true,
    'entitled' => true, 'enabled' => true, 'canReceive' => true, 'appointments.view' => true,
    'appointments.create' => true, 'finance.reports' => true, 'reportsEntitled' => true];
$current = $full;
$calls = 0;
$staff = new WhatsAppStaffText(function (...$args) use (&$current, &$calls) {
    $calls++;
    if ($args !== [7, 8]) {
        return null;
    }
    return $current;
});
foreach ([' STOP ', 'unsubscribe', 'إلغاء الاشتراك', 'الغاء  الاشتراك', 'توقف'] as $text) {
    check($staff->reply(7, 8, $text) === ['status' => 'opt_out'], 'suppression');
}
check($calls === 0, 'opt-out precedes staff routing');
$ask = fn ($text) => $staff->reply(7, 8, $text);
foreach (['help', 'مساعدة'] as $text) {
    $help = $ask($text);
    check($help['status'] === 'help' && substr_count($help['text'], "\n") === 3, 'help');
    foreach (array_slice(explode("\n", $help['text']), 1) as $shortcut) {
        check($ask($shortcut)['status'] === 'handoff', 'menu shortcut');
    }
}
foreach ([
    ['/appointment?date=2026-12-31', '  Schedule TODAY ', 'شو مواعيد اليوم؟'],
    ['/appointment/create?appointment_date=2027-01-01', 'open slots tomorrow', 'شو في فاضي بكرا؟'],
    ['/finance/reports?start_date=2026-12-31&end_date=2026-12-31', 'cash today', 'كاش اليوم'],
] as [$path, $en, $ar]) {
    check($ask($en)['path'] === $path && $ask($ar)['path'] === $path, 'date and destination');
    check(preg_match('/\p{Arabic}/u', $ask($ar)['text']) === 1, 'localized');
}
foreach ([
    ['menu', 'شو أكتب؟', 'help'],
    ["Show me today's schedule?", 'شو عنا مواعيد اليوم ؟', 'Schedule today'],
    ['Any openings tomorrow?', 'في مواعيد فاضية بكرا؟', 'Open slots tomorrow'],
    ["Today's cash summary", 'قديش الكاش اليوم؟', 'Cash today'],
] as [$en, $ar, $shortcut]) {
    $expected = $ask($shortcut);
    check($ask($en) === $expected && $ask($ar)['status'] === $expected['status']
        && ($ask($ar)['path'] ?? null) === ($expected['path'] ?? null), 'natural shortcuts');
}
foreach (['cash', 'بكرا', 'open slots', 'مواعيد فاضية'] as $text) {
    check($ask($text)['status'] === 'clarify', 'ambiguous');
}
foreach (['book tomorrow', 'احجز بكرا', 'refund', 'record payment', 'schedule today or cash today',
    'cash today clinic=9', 'help https://invalid.example', 'مواعيد اليوم لشخص'] as $text) {
    $reply = $ask($text);
    check($reply['status'] === 'unsupported' && !isset($reply['path']) && !str_contains($reply['text'], $text), 'refusal');
}
foreach (['actor' => 9, 'clinic' => 9, 'clinicNow' => null, 'uniqueStaff' => false, 'connected' => false,
    'clinicSelected' => false, 'activeMember' => false, 'enabled' => 1, 'entitled' => false, 'canReceive' => false] as $key => $bad) {
    $current = [$key => $bad] + $full;
    check($ask('help') === ['status' => 'silent'], $key);
    unset($current[$key]);
    check($ask('cash today') === ['status' => 'silent'], 'missing ' . $key);
}
foreach (['finance.reports' => 'cash today', 'reportsEntitled' => 'cash today',
    'appointments.view' => 'schedule today', 'appointments.create' => 'open slots tomorrow'] as $key => $text) {
    $current = $full;
    check(isset($ask($text)['path']), 'restored');
    $current[$key] = false;
    $reply = $ask($text);
    check($reply['status'] === 'denied' && !isset($reply['path']) && stripos($ask('help')['text'], $text) === false, $key);
}
$current = ['appointments.create' => false, 'reportsEntitled' => false] + $full;
foreach (['schedule tomorrow', 'cash yesterday', 'slots today', 'مواعيد بكرا', 'كاش مبارح', 'شو في فاضي اليوم', 'schedule', 'مواعيد'] as $text) {
    $reply = $ask($text);
    $example = preg_match('/\p{Arabic}/u', $text) ? 'مواعيد اليوم' : 'Schedule today';
    check(in_array($reply['status'], ['clarify', 'unsupported'], true) && !isset($reply['path'])
        && array_slice(explode("\n", $reply['text']), 1) === [$example], 'only permitted dated recovery');
}
$current['appointments.view'] = false;
foreach (['help', 'مواعيد', 'cash yesterday'] as $text) {
    check($ask($text)['status'] === 'denied', 'no shortcuts without grants');
}
check($staff->reply(7, 9, 'help') === ['status' => 'silent'], 'wrong selection');
check((new WhatsAppStaffText(fn () => throw new RuntimeException('private')))->reply(7, 8, 'help')
    === ['status' => 'silent'], 'unavailable');
echo "Staff text offline checks passed\n";

require __DIR__ . '/../_support/fixtures/OfflineStaffLink.php';

foreach (['en' => ['help', 'open slots tomorrow', 'stop'], 'ar' => ['مساعدة', 'شو في فاضي بكرا؟', 'توقف']]
    as $locale => [$help, $slots, $stop]) {
    $fixture = new OfflineStaffLink();
    $session = ['verified' => true, 'actor' => 7, 'clinic' => 8];
    unset($full['connected']);
    $row = ['sender' => 'alpha', 'revision' => 1] + $full;
    $fixture->directory = [$row, ['clinic' => 9] + $row, ['sender' => 'beta', 'actor' => 10] + $row];
    $event = 0;
    $send = function (string $body, string $sender = 'alpha', int $clinic = 8, string $lane = 'staff')
        use ($fixture, &$event): array {
        return $fixture->inbound((string) ++$event, $lane, $sender, $clinic, $body);
    };
    $silent = ['status' => 'silent'];
    check($fixture->begin('alpha') === null && $send($help) === $silent, 'no app verification or link');
    foreach (['verified' => 1, 'clinic' => 0, 'actor' => 10] as $key => $value) {
        $fixture->session = [$key => $value] + $session;
        check($fixture->begin('alpha') === null, 'invalid app context');
    }
    $fixture->session = $session;
    check($fixture->begin('beta') === null, 'another staff member');
    $expired = $fixture->begin('alpha');
    $fixture->seconds += 60;
    check($send($expired) === $silent, 'expiry boundary');
    $old = $fixture->begin('alpha');
    $code = $fixture->begin('alpha');
    check($send($old) === $silent && $send($help) === $silent, 'replacement and possession');
    check($send($code, 'beta') === $silent && $send($code, clinic: 9) === $silent, 'wrong sender or clinic');
    check($send($code, lane: 'patient') === $silent && $send($code . ' actor=7') === $silent, 'untrusted identity');
    $fixture->directory[] = ['actor' => 11, 'clinic' => 9] + $row;
    check($send($code) === $silent && $fixture->begin('alpha') === null, 'shared sender');
    array_pop($fixture->directory);
    $fixture->reviseMembership(0, 7, false);
    check($fixture->begin('alpha') === null, 'revoked before confirmation');
    $fixture->reviseMembership(0, 7, true);
    check($fixture->directory[0]['revision'] === 3 && !$fixture->disconnect('alpha')
        && $send($code) === $silent, 'restoration cannot revive a pending challenge');
    $code = $fixture->begin('alpha');
    check($send($code) === ['status' => 'linked'], 'possession');
    check($fixture->inbound((string) $event, 'staff', 'alpha', 8, $code) === $silent
        && $send($code) === $silent, 'duplicate and consumed challenge');
    check($send($help, lane: 'patient') === $silent && $send($help, clinic: 9) === $silent, 'lane and clinic');
    check($send('actor=7 clinic=8 ' . $help, 'beta') === $silent, 'no identity via body');
    check($send($help)['status'] === 'help', 'linked menu');
    $reply = $send($slots);
    check($reply['status'] === 'handoff' && !isset($reply['path']), 'gated destination');
    $open = $reply['open'];
    check($open() === '/appointment/create?appointment_date=2027-01-01', 'selected app');
    check($fixture->inbound((string) $event, 'staff', 'alpha', 8, $slots) === $silent, 'command replay');
    foreach (['verified' => false, 'actor' => 10, 'clinic' => 9] as $key => $value) {
        $fixture->session = [$key => $value] + $session;
        check($open() === null && !$fixture->disconnect('alpha'), 'foreign session');
    }
    $fixture->session = $session;
    foreach (['enabled', 'canReceive', 'entitled', 'appointments.create'] as $gate) {
        $fixture->directory[0][$gate] = false;
        check($open() === null && $send($slots)['status'] === ($gate === 'appointments.create' ? 'denied' : 'silent'), $gate);
        $fixture->directory[0][$gate] = true;
    }
    $fixture->directory[] = $row;
    check($send($help) === $silent && $open() === null, 'ambiguous membership');
    array_pop($fixture->directory);
    $fixture->reviseMembership(0, 7, false);
    $fixture->reviseMembership(0, 7, true);
    check($fixture->directory[0]['revision'] === 5 && $send($help) === $silent && $open() === null && !$fixture->disconnect('alpha'),
        'restoration cannot revive a link without intervening messages');
    $cancel = $fixture->begin('alpha');
    check($fixture->disconnect('alpha') && $send($cancel) === $silent, 'cancel pending');
    check($send($fixture->begin('alpha'))['status'] === 'linked' && $open() === null, 'old handoff stays invalid');
    $next = $send($slots)['open'];
    check($fixture->disconnect('alpha') && $next() === null && $send($help) === $silent, 'user disconnect');
    $pending = $fixture->begin('alpha');
    check($send($stop, lane: 'patient') === ['status' => 'opt_out']
        && $send($pending) === $silent && $fixture->begin('alpha') === null, 'STOP before confirmation');
    $fixture->session['clinic'] = 9;
    check($send($fixture->begin('alpha'), clinic: 9)['status'] === 'linked', 'explicit new clinic');
    $other = $send($slots, clinic: 9)['open'];
    $fixture->reviseMembership(0, 7, false);
    $fixture->reviseMembership(0, 7, true);
    check($other() !== null, 'another clinic retains its link');
    check($send($stop, clinic: 9)['status'] === 'opt_out' && $other() === null
        && $send($help, clinic: 9) === $silent, 'STOP before command');
    $fixture->session = $session;
    check($fixture->begin('alpha') === null, 'directory updates preserve suppression');

    // An unambiguous sender changes owners with no former-owner disconnect.
    $fixture->session['actor'] = 10;
    $prior = $fixture->begin('beta');
    $fixture->session = [];
    $fixture->reviseMembership(2, 11, true);
    check($send($prior, 'beta') === $silent && $fixture->begin('beta') === null, 'pending reassignment');
    $fixture->session = ['actor' => 11] + $session;
    $fresh = $fixture->begin('beta');
    check($send($prior, 'beta') === $silent && $send($fresh, 'beta')['status'] === 'linked', 'new possession');
    $former = $send($slots, 'beta')['open'];
    check($former() !== null, 'valid prior handoff');
    $fixture->session = [];
    $fixture->reviseMembership(2, 12, true);
    check($send($help, 'beta') === $silent && $fixture->begin('beta') === null, 'fresh verification required');
    $fixture->session = ['actor' => 12] + $session;
    $replacement = $fixture->begin('beta');
    check($send($fresh, 'beta') === $silent && $send($replacement, 'beta')['status'] === 'linked'
        && $send($slots, 'beta')['open']() !== null, 'replacement without former session');
    $fixture->session['actor'] = 11;
    check($former() === null && !$fixture->disconnect('beta') && $fixture->begin('beta') === null,
        'former actor cannot open or replace the new link');
    echo "Offline staff workflow $locale passed\n";
}
