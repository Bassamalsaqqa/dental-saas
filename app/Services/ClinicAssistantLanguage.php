<?php

declare(strict_types=1);

namespace App\Services;

/** Local grammar. Only structured, server-selected continuations may reuse context. */
final class ClinicAssistantLanguage
{
    /** Classify an unclear message for guidance only. */
    public static function isPaymentRequest(string $text): bool
    {
        if (strlen($text) > 1200) return false;
        $command = strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? ''));
        if (preg_match('/^(?:قبضت من |received from )/u', $command)) return true;
        if (!preg_match('/^(?:لا|actually|no)[،, ]+(.+) (?:كاش|نقدي|بالبطاقة|cash|card)[.?!؟ ]*$/u', $command, $match)) {
            return false;
        }
        // A correction needs an amount cue. “Appointment card” is not a payment.
        $first = explode(' ', $match[1], 2)[0];
        return preg_match('/^[0-9٠-٩۰-۹]/u', $first) === 1 || self::containsAmountWord($first);
    }

    public static function parse(string $text, array $previous = []): array
    {
        $unknown = ['intent'=>'clarify'];
        if (strlen($text) > 1200 || !preg_match('//u', $text)) return $unknown;
        $text = strtr(strtolower(trim($text)), array_combine(
            preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789.')
        ));
        // A comma between digits might be a decimal or grouping mark. Never split it into two fields.
        if (preg_match('/[0-9] *[,،] *[0-9]/u', $text)) return $unknown;
        $text = trim(preg_replace('/[\s،,؟?!]+/u', ' ', $text));
        $text = rtrim($text, '.');
        if (($previous['intent'] ?? '') === 'book' && array_key_exists('after', $previous)
            && $previous['after'] === null) {
            if (preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/D', $text, $time)) {
                return ['after'=>sprintf('%02d:%s', $time[1], $time[2])] + $previous;
            }
            if (preg_match('/^(1[0-2]|[1-9])(?::([0-5][0-9]))? ?(am|pm|ص|م)$/uD', $text, $time)) {
                $hour = (int)$time[1] % 12 + (in_array($time[3], ['pm','م'], true) ? 12 : 0);
                return ['after'=>sprintf('%02d:%02d', $hour, (int)$time[2])] + $previous;
            }
            if (preg_match('/^[0-9: ]+(?:am|pm|ص|م)?$/uD', $text)) return $previous;
        }
        if (preg_match('/^(cancel|stop|الغ|ألغ|الغِ|لا تسجل|لا تحجز|never mind)$/u', $text)) return ['intent'=>'cancel'];
        if (preg_match('/^(كم موعد ضايل اليوم|كم موعد متبقي اليوم|كم موعد بقي اليوم|شو ضل مواعيد اليوم|how many (?:visits|appointments) (?:are )?left today|remaining (?:visits|appointments) today|what appointments are left today)$/u', $text)) {
            return ['intent'=>'remaining'];
        }
        if (preg_match('/^(وبكرا بعد الأربعة|وبكرا بعد الاربعة|غدا بعد الرابعة|وبكرا بعد 4|(?:and |what about )?tomorrow after (?:4(?: pm)?|four|16:00))$/u', $text)) {
            return ['intent'=>'tomorrow'];
        }
        if (preg_match('/^(قديش قبضنا من المرضى اليوم|تحصيلات المرضى اليوم|كم قبضنا من المرضى اليوم|كم حصلنا من المرضى اليوم|(?:how much did we collect from patients|how much have patients paid|patient collections) today)( وشو ضل إلنا عليهم| وكم بقي عليهم| and (?:what is still due|what do they still owe|what is outstanding))?$/u', $text, $m)) {
            return ['intent'=>'report','cash'=>false,'compare'=>false,'due'=>isset($m[2])];
        }
        if (in_array($text, ['قديش قبضنا من المرضى هالأسبوع','تحصيلات المرضى هذا الأسبوع',
            'patient collections this week','how much did we collect from patients this week'], true)) {
            return ['intent'=>'report','cash'=>false,'compare'=>false,'due'=>false,'week'=>true];
        }
        if (($previous['intent'] ?? '') === 'report' && isset($previous['cash'], $previous['compare'], $previous['due'])) {
            $week = !empty($previous['week']);
            $comparison = $week
                ? '(?:وقارنها بالأسبوع اللي قبله|قارن بالأسبوع السابق|(?:and )?compare (?:with |to )?(?:last week|the previous week))'
                : '(?:وقارنه بمبارح|قارن مع أمس|وقارنها بمبارح|(?:and )?compare (?:with |to )?yesterday)';
            if ($text !== '' && preg_match('/^((?:طيب )?بس (?:الكاش|نقدي)|نقدي فقط|cash only|just cash|all methods|كل الطرق)? ?('.$comparison.')?$/u', $text, $m)) {
                $cash = empty($m[1]) ? $previous['cash'] : !in_array($m[1], ['all methods','كل الطرق'], true);
                return ['cash'=>$cash,'compare'=>!empty($m[2]) || $previous['compare']] + $previous;
            }
        }
        $name = "([\\p{L}\\p{M}]+(?: [\\p{L}\\p{M}]+){0,3}?)";
        // Do not absorb contradictory instructions or relative dates into a person's name.
        if (preg_match('/(?:^| )(?:cancel|refund|instead|yesterday|today|لا تسجل|لا تحجز|الغِ|اليوم|مبارح|أمس)(?: |$)/u', $text)) return $unknown;
        if (preg_match("/^(?:احجز ل|book (?:for )?)$name (?:بكرا بعد العصر عند د\\.? |tomorrow afternoon with dr\\.? )$name (?:نص ساعة|30 minutes|half an hour)$/u", $text, $m)) {
            return ['intent'=>'book','name'=>$m[1],'doctor'=>$m[2],'minutes'=>30,'after'=>null];
        }
        if (($previous['intent'] ?? '') === 'tomorrow'
            && preg_match("/^(?:طيب احجز أول موعد ل|book (?:the )?first (?:slot|appointment) for )$name$/u", $text, $m)) {
            return ['intent'=>'book','name'=>$m[1],'doctor'=>'','minutes'=>null,'after'=>'16:00'];
        }
        // Never search for an amount suffix. A number word must not become part of a name.
        // A multi-word Arabic name needs an explicit boundary before the whole amount.
        $person = "([\\p{L}\\p{M}]+)";
        $paymentTail = ' (شيكل|ils|usd|eur|gbp|jod) (كاش|نقدي|بالبطاقة|cash|card)(?: عالفاتورة| on the invoice)?$';
        if (preg_match("/^قبضت من $name مبلغ (.+)$paymentTail/u", $text, $m)
            || preg_match("/^received from ([a-z]+(?: [a-z]+){1,3}) ([0-9.]+)$paymentTail/u", $text, $m)
            || preg_match("/^(?:قبضت من |received from )$person (.+)$paymentTail/u", $text, $m)) {
            if (self::containsAmountWord($m[1])) return $unknown;
            $amount = self::amountToken($m[2]);
            return $amount === null ? $unknown : self::payment($m[1], $amount, $m[4], $m[3]);
        }
        if (($previous['intent'] ?? '') === 'payment' && isset($previous['name'], $previous['currency'])
            && preg_match('/^(?:لا|no|actually) (.+) (كاش|نقدي|بالبطاقة|cash|card)$/u', $text, $m)) {
            $amount = self::amountToken($m[1]);
            return $amount === null ? $unknown : self::payment($previous['name'], $amount, $m[2], $previous['currency']) + ['edit'=>true];
        }
        if (preg_match('/^(?:stock purchase|شراء مخزون) (.+?) (شيكل|ils|usd|eur|gbp|jod)(?: (?:paid|دفعت) (.+))?$/u', $text, $m)) {
            $totalToken = self::amountToken($m[1]);
            $paidToken = isset($m[3]) ? self::amountToken($m[3]) : null;
            if ($totalToken === null || (isset($m[3]) && $paidToken === null)) return $unknown;
            $total = self::cents($totalToken);
            $paid = $paidToken === null ? null : self::cents($paidToken);
            return $total && $paid <= $total ? ['intent'=>'purchase','currency'=>self::unit($m[2]),'total'=>$total,'paid'=>$paid] : $unknown;
        }
        if (in_array($text, ['شو المواد اللي قربت تخلص','low stock','what is running low'], true)) return ['intent'=>'stock'];
        return $unknown;
    }

    private const SCALES = [
        ['ألف'=>1000, 'الف'=>1000, 'ألفين'=>2000, 'الفين'=>2000, 'ثلاث آلاف'=>3000, 'ثلاث الاف'=>3000],
        ['مية'=>100, 'مئة'=>100, 'ميتين'=>200, 'مئتين'=>200],
        ['واحد'=>1, 'اثنين'=>2, 'تنين'=>2, 'ثلاثة'=>3, 'تلاتة'=>3, 'أربعة'=>4, 'اربعة'=>4,
            'خمسة'=>5, 'ستة'=>6, 'سبعة'=>7, 'ثمانية'=>8, 'تمانية'=>8, 'تسعة'=>9],
        ['عشرين'=>20, 'ثلاثين'=>30, 'تلاتين'=>30, 'أربعين'=>40, 'اربعين'=>40, 'خمسين'=>50,
            'ستين'=>60, 'سبعين'=>70, 'ثمانين'=>80, 'تمانين'=>80, 'تسعين'=>90],
    ];

    private static function containsAmountWord(string $name): bool
    {
        $words = preg_replace('/[\p{M}ـ]/u', '', $name);
        foreach (explode(' ', $words) as $word) {
            if (self::amountWord($word)) return true;
            // Check every possible conjunction boundary, including after a leading waw
            // in واحد. Even a malformed remainder makes the patient boundary uncertain.
            for ($pos = 1; ($pos = strpos($word, 'و', $pos)) !== false; $pos += strlen('و')) {
                if (self::amountWord(substr($word, 0, $pos))
                    || self::amountWord(substr($word, $pos + strlen('و')))) return true;
            }
        }
        return false;
    }

    private static function amountWord(string $word): bool
    {
        if (preg_match('/^(?:zero|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|thousand|million|half|quarter|point|and)$/D', $word)) return true;
        if (preg_match('/^و?(?:صفر|عشرة|عشر|ميه|مئه|مائة|مئتان|مليون|آلاف|الاف|ثلاث|نص|نصف|ربع|أرباع|ارباع|مبلغ|و)$/uD', $word)) return true;
        // Even unsupported spoken hundreds and teens cannot safely identify a patient.
        if (preg_match('/^و?(?:ثلاث|تلات|[أا]ربع|خمس|ست|سبع|ثمان|تمان|تسع)(?:مي[ةه]|مائ[ةه]|مئ[ةه])$/uD', $word)) return true;
        if (preg_match('/^و?(?:[أا]حد|حد|[إا]ثن|تن|ثلاث|تلات|[أا]ربع|خمس|ست|سبع|ثمان|تمان|تسع)?(?:ت?عش|طعش|ت?اش|طاش)$/uD', $word)) return true;
        // Normalize spelling only to reject ambiguous names, never to authorize an amount.
        $word = strtr($word, ['أ'=>'ا','إ'=>'ا','آ'=>'ا','ه'=>'ة']);
        if (preg_match('/^و?(?:احد|احدى|واحدة|اتنين|تلات|اربع|خمس|ست|سبع|ثمان|تمان|تسع|اثنان|اثنتان|اثنتين|تنتين|اثنا|عشرون|ثلاثون|اربعون|خمسون|ستون|سبعون|ثمانون|تسعون|الفان|الاف)$/uD', $word)) return true;
        $withoutAnd = preg_replace('/^و/u', '', $word);
        foreach (self::SCALES as $scale) {
            if (isset($scale[$word]) || isset($scale[$withoutAnd])) return true;
        }
        return false;
    }

    private static function amountToken(string $text): ?string
    {
        if (preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,2})?$/D', $text)) return $text;
        return self::spokenAmount($text);
    }

    /** Require descending scales and explicit conjunctions, including spaced Palestinian Arabic. */
    private static function spokenAmount(string $words): ?string
    {
        $parts = preg_split('/ و ?/u', $words);
        $fraction = ['نص'=>'.50', 'نصف'=>'.50', 'ربع'=>'.25', 'ثلاث ارباع'=>'.75', 'ثلاث أرباع'=>'.75'][end($parts)] ?? '';
        if ($fraction !== '') array_pop($parts);
        $amount = 0;
        foreach (self::SCALES as $scale) {
            if (isset($parts[0], $scale[$parts[0]])) $amount += $scale[array_shift($parts)];
        }
        return $parts || !$amount ? null : (string)$amount . $fraction;
    }

    private static function unit(string $currency): string
    {
        return $currency === 'شيكل' ? 'ILS' : strtoupper($currency);
    }

    private static function payment(string $name, string $amount, string $method, string $currency): array
    {
        $cents = self::cents($amount);
        return $cents > 0 ? ['intent'=>'payment','name'=>$name,'cents'=>$cents,'currency'=>self::unit($currency),
            'method'=>in_array($method, ['cash','كاش','نقدي'], true) ? 'cash' : 'card'] : ['intent'=>'clarify'];
    }

    public static function cents(string $amount): int
    {
        if (!preg_match('/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/D', $amount)) throw new \DomainException();
        [$whole, $fraction] = explode('.', $amount . '.');
        return (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
    }

    public static function amount(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
