<?php

declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/ClinicAssistantLanguage.php';

/**
 * Offline only. The trusted resolver must independently bind the current inbound
 * event to one verified staff link and explicit clinic, reloading access on each call.
 * Never construct access from message fields. Paths convey no session or authority.
 */
final class WhatsAppStaffText
{
    public function __construct(private readonly \Closure $revalidate)
    {
    }

    /** @return array{status:string,text?:string,path?:string} */
    public function reply(int $actorId, int $clinicId, string $text): array
    {
        $silent = ['status' => 'silent'];
        if (self::isOptOut($text)) {
            return ['status' => 'opt_out'];
        }
        $parsed = self::parse($text);
        if ($parsed === null) {
            return $silent;
        }
        if ($actorId <= 0 || $clinicId <= 0) {
            return $silent;
        }
        try {
            $access = ($this->revalidate)($actorId, $clinicId);
        } catch (\Throwable) {
            return $silent;
        }
        if (!is_array($access) || ($access['actor'] ?? null) !== $actorId
            || ($access['clinic'] ?? null) !== $clinicId
            || !(($access['clinicNow'] ?? null) instanceof \DateTimeImmutable)) {
            return $silent;
        }
        if (!self::eligible($access) || ($access['connected'] ?? null) !== true) {
            return $silent;
        }

        return self::render($parsed['intent'], $parsed['locale'], $access);
    }

    /** @return array{intent:string,locale:string}|null */
    public static function parse(string $text, array $previous = []): ?array
    {
        $command = self::normalize($text);
        if ($command === null || self::isOptOut($text)) {
            return null;
        }
        $ar = preg_match('/\p{Arabic}/u', $command) === 1;
        $intent = match (preg_replace('/[ ?؟!]+$/u', '', $command)) {
            'help', '/help', 'menu', 'what can i ask', 'شو أكتب', 'شو اكتب', 'مساعدة', 'ساعدني', 'شو بتقدر تعمل' => 'help',
            'today’s visits', "today's visits", 'all bookings today', 'كل مواعيد اليوم',
            'appointments today', 'show me today’s schedule', "show me today's schedule", 'شو عنا مواعيد اليوم', 'ورجيني مواعيد اليوم',
            'schedule today', 'today’s schedule', "today's schedule", 'مواعيد اليوم', 'جدول اليوم', 'شو مواعيد اليوم' => 'schedule',
            'open tomorrow’s booking form', "open tomorrow's booking form", 'افتح جدول بكرا', 'افتح جدول بكره',
            'openings tomorrow', 'any openings tomorrow', 'any slots tomorrow', 'في مواعيد فاضية بكرا', 'شو في فاضي بكره',
            'open slots tomorrow', 'slots tomorrow', 'مواعيد فاضية بكرا', 'شو في فاضي بكرا', 'المواعيد المتاحة غدا' => 'slots',
            'received today', 'total received today', 'how much did we receive today', 'تحصيلات اليوم', 'قديش استلمنا اليوم' => 'received',
            'cash received today', 'cash receipts today', 'قديش استلمنا نقدي', 'قديش استلمنا نقدي اليوم', 'نقدي اليوم',
            'قديش استلمنا اليوم نقدي', 'قديش استلمنا كاش اليوم',
            'today’s cash summary', "today's cash summary", 'قديش الكاش اليوم',
            'cash today', 'cash summary today', 'كاش اليوم', 'ملخص الكاش اليوم', 'قديش دخلنا كاش اليوم' => 'cash',
            'appointments', 'open slots', 'cash summary', 'جدول', 'مواعيد فاضية', 'received', 'تحصيلات', 'نقدي',
            'schedule', 'slots', 'cash', 'today', 'tomorrow', 'مواعيد', 'كاش', 'اليوم', 'بكرا' => 'clarify',
            default => match (ClinicAssistantLanguage::parse($command, $previous)['intent']) {
                'remaining' => 'remaining',
                'tomorrow' => 'tomorrow',
                'book' => 'book',
                'payment' => 'payment',
                'report' => 'report',
                'clarify' => preg_match('/^(?:قبضت من |received from |(?:لا[، ]|actually |no[ ,]).* (?:كاش|نقدي|بالبطاقة|cash|card)[.?!؟ ]*$)/u', $command)
                    ? 'clarifyPayment' : 'unsupported',
                default => 'unsupported',
            },
        };
        return ['intent' => $intent, 'locale' => $ar ? 'ar' : 'en'];
    }

    /** Only render a parsed command after the caller reloads the binding and access. */
    public static function render(string $intent, string $locale, array $access): array
    {
        if (!self::eligible($access) || ($access['connected'] ?? null) !== true
            || !(($access['clinicNow'] ?? null) instanceof \DateTimeImmutable)) {
            return ['status' => 'silent'];
        }
        $ar = $locale === 'ar';
        $allowed = [
            'schedule' => ($access['appointments.view'] ?? null) === true,
            'received' => ($access['finance.reports'] ?? null) === true && ($access['reportsEntitled'] ?? null) === true,
        ];
        $allowed['remaining'] = $allowed['tomorrow'] = $allowed['schedule'];
        $allowed['book'] = $allowed['schedule'] && !empty($access['appointments.create']) && !empty($access['patients.view']);
        $allowed['payment'] = !empty($access['paymentDraft']);
        $allowed['report'] = $allowed['received'];
        $allowed['cash'] = $allowed['received'];
        $allowed['slots'] = $allowed['schedule'] && ($access['appointments.create'] ?? null) === true;
        if ($intent === 'clarifyPayment' && $allowed['payment']) {
            return ['status' => 'clarify', 'text' => $ar
                ? 'وضّح تفاصيل الدفعة. اكتب «قبضت من» ثم اسم المريض ثم «مبلغ» ثم القيمة والعملة وطريقة الدفع.'
                : 'Please clarify the payment. Write “Received from” followed by the patient, amount, currency and method.'];
        }
        if (in_array($intent, ['help', 'clarify', 'unsupported'], true)) {
            $choices = $ar
                ? ['schedule' => 'مواعيد اليوم', 'slots' => 'افتح جدول بكرا', 'received' => 'تحصيلات اليوم', 'cash' => 'قديش استلمنا نقدي اليوم؟']
                : ['schedule' => 'Schedule today', 'slots' => 'Open tomorrow’s booking form', 'received' => 'Received today', 'cash' => 'Cash received today'];
            $choices = array_intersect_key($choices, array_filter($allowed));
            if ($choices) {
                $intro = match ($intent) {
                    'help' => $ar ? 'ابعث طلب واحد من هدول' : 'Send one of these requests',
                    'clarify' => $ar ? 'وضّح الطلب والتاريخ.' : 'Which one do you mean? Include the day as shown.',
                    'unsupported' => $ar ? 'هالطلب مش متاح هون. ما تغيّر إشي. اختار طلب من هدول وابعته زي ما هو.'
                        : 'I can’t do that here. Nothing changed. Try one of these with the day shown.',
                };
                return ['status' => $intent, 'text' => $intro . "\n" . implode("\n", $choices)];
            }
        }
        if (empty($allowed[$intent])) {
            return ['status' => 'denied', 'text' => $ar ? 'هالطلب مش متاح إلك.' : 'You don’t have access to this request.'];
        }

        $today = $access['clinicNow']->format('Y-m-d');
        $tomorrow = $access['clinicNow']->modify('+1 day')->format('Y-m-d');
        [$path, $instruction] = match ($intent) {
            'book', 'payment', 'report' => ['/assistant', $ar
                ? 'تابع الطلب داخل العيادة. ما حفظنا إشي.' : 'Continue inside the app. Nothing has been saved.'],
            'remaining' => ["/appointment?date=$today", $ar ? 'راجع المواعيد المتبقية اليوم.' : 'Review remaining visits today.'],
            'tomorrow' => ["/appointment?date=$tomorrow", $ar ? 'راجع مواعيد بكرا من الساعة 16:00.' : 'Review tomorrow’s visits from 16:00.'],
            'schedule' => ["/appointment?date=$today", $ar ? 'شوف كل مواعيد اليوم.' : 'View today’s schedule.'],
            'slots' => ["/appointment/create?appointment_date=$tomorrow", $ar
                ? "افتح نموذج الحجز لبكرا ($tomorrow). اختار الطبيب والغرفة والمدة عشان تتأكّد شو في فاضي. ما حجزنا إشي."
                : "Open tomorrow’s booking form ($tomorrow). Choose a doctor, room and duration to check availability. Nothing is booked."],
            'received' => ["/finance/reports?start_date=$today&end_date=$today", $ar
                ? 'شوف تحصيلات اليوم بكل طرق الدفع في التقرير.' : 'Review today’s receipts across all payment methods in the report.'],
            'cash' => ["/finance/reports?start_date=$today&end_date=$today", $ar
                ? 'راجع دفعات اليوم المسجّلة نقدي في التقرير.' : 'Check today’s payments marked as cash in the report.'],
        };
        return ['status' => 'handoff', 'text' => ($ar ? 'سجّل دخولك وتأكد من العيادة. ' : 'Sign in and check the clinic. ') . $instruction,
            'path' => $path];
    }

    private static function normalize(string $text): ?string
    {
        if (strlen($text) > 256 || !preg_match('//u', $text)) {
            return null;
        }
        return strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
    }

    public static function isOptOut(string $text): bool
    {
        return WhatsAppOptOutText::matches($text);
    }

    /** Shared prerequisites before possession verification and on every command. */
    public static function eligible(array $access): bool
    {
        foreach (['uniqueStaff', 'clinicSelected', 'activeMember', 'entitled', 'enabled', 'canReceive'] as $gate) {
            if (($access[$gate] ?? null) !== true) {
                return false;
            }
        }
        return true;
    }
}
