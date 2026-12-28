<?php

declare(strict_types=1);

namespace App\Services;

/** Local grammar. Only structured, server-selected continuations may reuse context. */
final class ClinicAssistantLanguage
{
    public static function parse(string $text, array $previous = []): array
    {
        $unknown = ['intent'=>'clarify'];
        if (strlen($text) > 1200 || !preg_match('//u', $text)) return $unknown;
        $text = strtr(strtolower(trim($text)), array_combine(
            preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789.')
        ));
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
        // Restrict spoken amounts to a currency or method boundary.
        $text = preg_replace_callback(
            '/(?:^| )([ء-ي]+(?: و[ء-ي]+){0,3})(?= (?:شيكل|ils|usd|eur|gbp|jod|كاش|نقدي|بالبطاقة|cash|card)(?: |$))/u',
            static function ($match) {
                $amount = self::spokenAmount($match[1]);
                return $amount === null ? $match[0] : substr($match[0], 0, -strlen($match[1])).$amount;
            },
            $text
        );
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
        if (preg_match("/^(?:قبضت من |received from )$name ([0-9]{1,9}(?:\\.[0-9]{1,2})?) (شيكل|ils|usd|eur|gbp|jod) (كاش|نقدي|بالبطاقة|cash|card)(?: عالفاتورة| on the invoice)?$/u", $text, $m)) {
            return self::payment($m[1], $m[2], $m[4], $m[3]);
        }
        if (($previous['intent'] ?? '') === 'payment' && isset($previous['name'], $previous['currency'])
            && preg_match('/^(?:لا|no|actually) ([0-9]{1,9}(?:\.[0-9]{1,2})?) (كاش|نقدي|بالبطاقة|cash|card)$/u', $text, $m)) {
            return self::payment($previous['name'], $m[1], $m[2], $previous['currency']) + ['edit'=>true];
        }
        if (preg_match('/^(?:stock purchase|شراء مخزون) ([0-9]{1,9}(?:\.[0-9]{1,2})?) (شيكل|ils|usd|eur|gbp|jod)(?: (?:paid|دفعت) ([0-9]{1,9}(?:\.[0-9]{1,2})?))?$/u', $text, $m)) {
            $total = self::cents($m[1]);
            $paid = isset($m[3]) ? self::cents($m[3]) : null;
            return $total && $paid <= $total ? ['intent'=>'purchase','currency'=>self::unit($m[2]),'total'=>$total,'paid'=>$paid] : $unknown;
        }
        if (in_array($text, ['شو المواد اللي قربت تخلص','low stock','what is running low'], true)) return ['intent'=>'stock'];
        return $unknown;
    }

    /** Colloquial units, tens and halves. Reject unsupported order instead of estimating. */
    private static function spokenAmount(string $words): ?string
    {
        $parts = explode(' و', $words);
        $half = end($parts) === 'نص';
        if ($half) array_pop($parts);
        $amount = 0;
        foreach ([
            ['مية'=>100, 'مئة'=>100, 'ميتين'=>200, 'مئتين'=>200],
            ['واحد'=>1, 'اثنين'=>2, 'تنين'=>2, 'ثلاثة'=>3, 'تلاتة'=>3, 'أربعة'=>4, 'اربعة'=>4,
                'خمسة'=>5, 'ستة'=>6, 'سبعة'=>7, 'ثمانية'=>8, 'تمانية'=>8, 'تسعة'=>9],
            ['عشرين'=>20, 'ثلاثين'=>30, 'تلاتين'=>30, 'أربعين'=>40, 'اربعين'=>40, 'خمسين'=>50,
                'ستين'=>60, 'سبعين'=>70, 'ثمانين'=>80, 'تمانين'=>80, 'تسعين'=>90],
        ] as $scale) {
            if (isset($parts[0], $scale[$parts[0]])) $amount += $scale[array_shift($parts)];
        }
        return $parts || !$amount ? null : (string)$amount . ($half ? '.50' : '');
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
