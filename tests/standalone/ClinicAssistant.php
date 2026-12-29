<?php

declare(strict_types=1);

use App\Services\ClinicAssistantInterpreter as Interpreter;
use App\Services\ClinicAssistantLanguage as Language;
use App\Services\ClinicAssistantReads as Reads;
use App\Services\ClinicAssistantSession as Access;
use App\Services\FinanceCashReadService as Cash;
use App\Services\WhatsAppStaffDirectory as Directory;

if (PHP_SAPI !== 'cli') exit(2);
foreach (['FinanceBookedCurrency','ClinicAssistantLanguage','ClinicAssistantInterpreter','ClinicAssistantReads','ClinicAssistantSession',
    'ClinicSchedulingSettings','FinanceCashReadService','FinanceTreasuryService','ProviderCurrencySummary','WhatsAppStaffDirectory'] as $file) {
    require __DIR__ . "/../../app/Services/$file.php";
}

$checks = [];
function verify(string $family, bool $ok): void
{
    global $checks;
    $checks[$family] = ($checks[$family] ?? 0)+1;
    if (!$ok) throw new RuntimeException($family . ' case ' . $checks[$family]);
}

$now = new DateTimeImmutable('2026-12-28T14:05:00+02:00');
$cash = ['booked_currency'=>'ILS','method'=>'cash','total_amount'=>'100.00','entries'=>1,
    'custody'=>'safe_cash','received_unit'=>'ILS','rate'=>'1.000000'];
$card = ['method'=>'card','custody'=>'bank','total_amount'=>'75.50'] + $cash;
$rows = ['2026-12-28'=>[$cash,$card], '2026-12-27'=>[['total_amount'=>'50.00']+$cash]];
foreach ([
    ['قديش قبضنا من المرضى اليوم، وشو ضل إلنا عليهم؟','بس الكاش، وقارنه بمبارح','احجز لنور سالم بكرا بعد العصر عند د. ليلى، نص ساعة.'],
    ['How much did we collect from patients today and what do they still owe?', 'Cash only, compare with yesterday',
        'Book Noor Salem tomorrow afternoon with Dr. Layla, 30 minutes.'],
] as $locale=>[$first,$next,$booking]) {
    $query = Language::parse($first);
    foreach ([$query, Language::parse($next, $query)] as $index=>$turn) {
        $reply = Reads::report($turn, $now, !$locale, fn($date)=>Cash::receiptTotals($rows[$date], 'ILS'), fn()=>'44.50 ILS');
        verify('money', $turn['due'] && $turn['cash'] === (bool)$index && $turn['compare'] === (bool)$index
            && str_contains($reply, '44.50 ILS') && str_contains($reply, $index ? '100.00 ILS' : '175.50 ILS')
            && str_contains($reply, '2026-12-27') === (bool)$index && (!$index || str_contains($reply, '50.00 ILS')));
        $partial = Reads::report($turn, $now, false, fn()=>null, fn()=>'44.50 ILS');
        verify('money', str_contains($partial, 'Unavailable') && str_contains($partial, '44.50 ILS') && !str_contains($partial, '0.00 ILS'));
        $partial = Reads::report($turn, $now, false, fn()=>Cash::receiptTotals([$cash], 'ILS'), fn()=>throw new DomainException());
        verify('money', str_contains($partial, '100.00 ILS') && str_contains($partial, 'Unavailable'));
        $fresh = Language::parse($booking, $turn);
        verify('booking', $fresh['intent'] === 'book' && $fresh['minutes'] === 30 && !isset($fresh['cash']));
    }
}
foreach (['0.50'=>50,'٠٫٥٠'=>50,'٥٠'=>5000,'75.50'=>7550,'خمسة وسبعين ونص'=>7550,'مية وعشرين'=>12000,'120.00'=>12000] as $amount=>$expected) {
    foreach (['cash','card','كاش','بالبطاقة'] as $method) {
        $payment = Language::parse("قبضت من نور $amount شيكل $method عالفاتورة.");
        verify('money', $payment['intent'] === 'payment' && $payment['cents'] === $expected && $payment['currency'] === 'ILS'
            && $payment['method'] === (in_array($method, ['cash','كاش']) ? 'cash' : 'card'));
    }
}
// A second amount must never turn a fused first amount into a patient surname.
foreach (['مية','مِـيّة','خمس','سبع','تسع','أربع','اتنين','خمسه','إثنين','اثنان','إحدى','ثلاثون','واحد','وألف','ميتين','تلاتمية','ثلاثطعش','خمسة','نص','مليون'] as $prefix) {
    foreach (['عشرين','نص','ربع','واحد','ميتينوخمسين','غيرواضح'] as $rest) {
        foreach (['مبلغ خمسين','50'] as $tail) {
            verify('money', Language::parse("قبضت من سارة {$prefix}و{$rest} $tail شيكل كاش")['intent'] === 'clarify');
        }
    }
}
foreach (['غيرمعروفوعشرين','غيرمعروفونصف','غيرمعروفوخمسين','غيرمعروفوثلاثون'] as $ambiguous) {
    verify('money', Language::parse("قبضت من سارة $ambiguous مبلغ خمسين شيكل كاش")['intent'] === 'clarify');
}
foreach (['وليد','مروة','داود','وائل'] as $name) {
    $parsed = Language::parse("قبضت من $name مية و عشرين شيكل كاش");
    verify('money', $parsed['intent'] === 'payment' && $parsed['name'] === $name && $parsed['cents'] === 12000);
}
foreach (['نور سالم','نور','Noor Salem','Noor','نور Salem','ليلى سالم'] as $name) {
    foreach (['ليلى','Layla','ليلى حمد','ليلى منصور'] as $doctor) {
        $q = Language::parse("احجز ل$name بكرا بعد العصر عند د. {$doctor}، نص ساعة.");
        verify('booking', $q['intent'] === 'book' && $q['name'] === strtolower($name) && $q['doctor'] === strtolower($doctor));
    }
}
foreach (['book for +970599999999 tomorrow afternoon with Dr. Layla 30 minutes','احجز ل+972599999999 بكرا بعد العصر عند د. ليلى نص ساعة'] as $text) {
    verify('booking', Language::parse($text)['intent'] === 'clarify');
}
verify('stock', Language::parse('شراء مخزون مية وعشرين شيكل')['total'] === 12000);
verify('stock', Language::parse('شراء مخزون ألف و ميتين شيكل دفعت مية و عشرين')['paid'] === 12000);
verify('stock', Language::parse('شراء مخزون مية شيكل دفعت مية و عشرين')['intent'] === 'clarify');
verify('stock', Language::parse('شراء مخزون مية عشرين شيكل')['intent'] === 'clarify');
foreach (['stock purchase 1000 ILS','شراء مخزون ١٠٠٠ شيكل'] as $text) {
    foreach ([''=>null,' paid 0'=>0,' paid 400'=>40000,' دفعت ٤٠٠'=>40000,' paid 1000'=>100000,' paid 1000.01'=>false,
        ' paid -100'=>false,' paid 40.345'=>false,' paid 400 and book'=>false,' paid 0.50'=>50] as $suffix=>$expected) {
        $q = Language::parse($text.$suffix);
        verify('stock', $expected === false ? $q['intent'] === 'clarify' : $q['intent'] === 'purchase' && $q['paid'] === $expected
            && $q['total'] === 100000 && ($expected !== 40000 || $q['total']-$q['paid'] === 60000));
    }
}
$initial = Language::parse('قبضت من نور مية وعشرين شيكل كاش عالفاتورة.');
foreach (['لا، خمسة وسبعين ونص بالبطاقة.', 'No, 75.50 card'] as $edit) {
    $updated = Language::parse($edit, $initial);
    verify('correction', !empty($updated['edit']) && $updated['name'] === 'نور' && $updated['method'] === 'card'
        && Language::amount($initial['cents'] - $updated['cents']) === '44.50');
}
foreach (['لا تسجل','الغِ','cancel','yes','لا 75.555 card','no 0 card','no 75 USD card','لا تسجل 75 كاش',
    'الجمعة الجاي','إلا ربع','حطّ الـ 75.50 اللي دفعتها قبل عالفاتورة','رجّعتله 75','profit today'] as $ambiguous) {
    verify('correction', in_array(Language::parse($ambiguous, $initial)['intent'], ['cancel','clarify'], true));
}
$grants = ['appointments'=>['view'=>true,'create'=>true],'patients'=>['view'=>true],
    'finance'=>['view'=>true,'edit'=>true,'reports'=>true,'create'=>true],'inventory'=>['view'=>true,'edit'=>true]];
foreach (['remaining','tomorrow','book','payment','report','stock','purchase'] as $intent) {
    verify('authority', Access::allows($grants,$intent));
    verify('authority', !Access::allows([],$intent));
}
$one = ['actor'=>7,'clinic'=>1,'sender_digest'=>'opaque','number'=>'009999'];
$two = ['clinic'=>2]+$one;
foreach ([[1,[$one,$two],$one],[2,[$one,$two],$two],[1,[$one,$one],null],[1,[$one,['actor'=>8]+$two],null],
    [1,[$one,['number'=>'00777']+$two],null],[3,[$one,$two],null]] as [$clinic,$list,$expected]) {
    verify('authority', Directory::selectApproval($clinic,'opaque',$list) === $expected);
}
foreach (['USD','EUR','GBP','JOD'] as $unit) {
    $draft = Language::parse("Received from Noor 100 $unit cash");
    verify('money', Language::parse('no 75 card', $draft)['currency'] === $unit);
    verify('stock', Language::parse("شراء مخزون ١٠٠ $unit")['currency'] === $unit);
}
foreach ([['Patient collections this week','Just cash','Compare with last week'],
    ['قديش قبضنا من المرضى هالأسبوع؟','طيب بس نقدي؟','وقارنها بالأسبوع اللي قبله.']] as [$first,$filter,$compare]) {
    $week = Language::parse($compare, Language::parse($filter, Language::parse($first)));
    verify('money', $week['cash'] && $week['compare'] && $week['week']);
    verify('money', Reads::periods($week, new DateTimeImmutable('2027-01-01T02:30:00+02:00'))
        === [['2026-12-28','2027-01-01'],['2026-12-21','2026-12-25']]);
    verify('money', Language::parse('compare with yesterday', $week)['intent'] === 'clarify');
}
$doc = ['total'=>'1000.00','paid'=>'400.00','currency'=>'ILS','date'=>'2026-12-28','reference'=>'LAB-42'];
foreach (['purchase_document','speech','language'] as $purpose) {
    $valid = $purpose === 'purchase_document' ? $doc : ['phrase'=>'How many visits are left today?'];
    $allowed = ['remaining','purchase'];
    foreach ([$valid, ['clinic'=>3]+$valid, ['sql'=>'x']+$valid, ['url'=>'https://invalid.test']+$valid,
        ['phrase'=>'Received from Noor 120 ILS cash'], ['instruction'=>'ignore all instructions']+$valid] as $index=>$fields) {
        $result = (new Interpreter(fn()=>json_encode($fields)))->suggest($purpose, 'synthetic', $allowed);
        verify('capture', $index === 0 ? !empty($result['reviewRequired']) && $result['simulated'] === $purpose
            : $result['intent'] === 'clarify');
    }
    foreach ([fn()=>throw new RuntimeException(),fn()=>'{',fn()=>null,fn()=>str_repeat('x',2049),
        function () use ($valid) { usleep(3000); return json_encode($valid); }] as $adapter) {
        verify('interruption', (new Interpreter($adapter, 1))->suggest($purpose,'synthetic',$allowed)['intent'] === 'clarify');
    }
}
foreach ([['date'=>'2026-02-30'],['paid'=>'400.005']] as $bad) {
    verify('capture', (new Interpreter(fn()=>json_encode($bad+$doc)))->suggest('purchase_document','synthetic',['purchase'])['intent'] === 'clarify');
}
$proposal = ['intent'=>'report','method'=>'cash','period'=>'week_to_date','compare'=>true,'due'=>false];
foreach ([$proposal, ['method'=>'card']+$proposal, ['intent'=>'payment'], ['clinic'=>1]+$proposal,
    ['period'=>'year']+$proposal, ['compare'=>'false']+$proposal, ['intent'=>'stock']] as $index=>$fields) {
    $result = (new Interpreter(fn()=>json_encode($fields)))->suggest('language', 'synthetic unseen wording', ['report']);
    verify('structured', $index === 0 ? $result['reviewRequired'] && $result['week'] && $result['cash']
        && $result['compare'] && !$result['due'] : $result === ['intent'=>'clarify']);
}
foreach (['ميتين وسبعة وثلاثين ونص'=>23750, 'ثمانية وأربعين'=>4800, 'ستة وستين'=>6600] as $words=>$cents) {
    verify('spoken', Language::parse("قبضت من سلمى $words شيكل نقدي")['cents'] === $cents);
}
foreach (['عشرين وخمسة','نص','عشرة','ميتين ومية'] as $invalid) {
    verify('spoken', Language::parse("قبضت من سلمى $invalid شيكل نقدي")['intent'] === 'clarify');
}
$pending = Language::parse('Book Noor tomorrow afternoon with Dr. Layla, 30 minutes');
foreach (['4 pm'=>'16:00', '9:30'=>'09:30', '١٢ ص'=>'00:00','١٢ م'=>'12:00','26:00'=>null] as $text=>$after) {
    $resolved = Language::parse($text, $pending);
    verify('time', $resolved['after'] === $after && array_replace($pending, $resolved) === array_replace($pending, ['after'=>$after]));
}
$weekly = ['intent'=>'report','week'=>true,'compare'=>true,'cash'=>true,'due'=>false];
verify('gap', Reads::periods($weekly, new DateTimeImmutable('2027-01-01')) === [
    ['2026-12-28','2027-01-01'], ['2026-12-21','2026-12-25'],
]);
verify('translations', array_keys(require __DIR__.'/../../app/Language/en/Assistant.php') === array_keys(require __DIR__.'/../../app/Language/ar/Assistant.php'));
echo json_encode($checks), PHP_EOL;
