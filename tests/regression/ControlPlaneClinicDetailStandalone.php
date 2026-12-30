<?php
declare(strict_types=1);

// Synthetic invoice projection and native form markup. No application bootstrap or database.
namespace App\Controllers {
    class BaseController {}
}
namespace App\Models {
    class TenantAwareModel {}
}
namespace {
    use App\Models\ClinicSubscriptionModel;
    use App\Services\SubscriptionReplacementReview;

    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    require APPPATH . 'Models/ClinicSubscriptionModel.php';
    require APPPATH . 'Libraries/RecordRevision.php';
    require APPPATH . 'Services/SubscriptionReplacementReview.php';
    require APPPATH . 'Services/ControlPlaneSubscriptionService.php';
    require APPPATH . 'Services/ProviderCurrencySummary.php';
    require APPPATH . 'Services/PlatformInvoiceOverview.php';
    require APPPATH . 'Services/WhatsAppWorkflowService.php';
    require APPPATH . 'Services/WhatsAppPolicyEditor.php';
    require APPPATH . 'Libraries/WhatsAppNavigation.php';
    require APPPATH . 'Controllers/ControlPlane/Clinics.php';

    function helper(array $names): void {}
    function asset_version(string $file): string { return 'fixture'; }
    function session(string $key): mixed { return $GLOBALS['flash'][$key] ?? null; }
    function clinic_review_label(int $id, string $label): string { return "#$id $label"; }
    function base_url(string $path): string { return (defined('CLINIC_SCREEN') ? 'http://127.0.0.1:57526/' : '/') . $path; }
    function csrf_field(): string { return '<input type="hidden" name="csrf" value="fixture">'; }
    function esc(mixed $value, string $context = 'html'): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
    function lang(string $key): string {
        global $messages, $reviewMessages, $statusMessages;
        if (str_starts_with($key, 'ClinicStatus.')) return $statusMessages[substr($key, 13)] ?? $key;
        if (str_starts_with($key, 'SubscriptionReview.')) return $reviewMessages[substr($key, 19)] ?? $key;
        if (str_starts_with($key, 'UI.')) return $GLOBALS['ui'][substr($key, 3)] ?? $key;
        return str_starts_with($key, 'Studio.') ? ($messages[substr($key, 7)] ?? $key) : $key;
    }
    function check(bool $pass, string $description): void {
        if (!$pass) throw new RuntimeException($description);
    }

    final class ClinicDetailFixture
    {
        public function extend(string $name): void {}
        public function section(string $name): void {}
        public function endSection(): void {}
        public function render(array $rows, bool $available = true, ?string $status = 'paused', array $additional = [], ?array $platformOutcome = null, bool $support = false): string
        {
            $can_review = $can_impersonate = $support;
            $wa_editor = ['revision'=>str_repeat('a',64), 'readable'=>false];
            $clinic = ['id'=>23, 'name'=>'Clinic <A>', 'status'=>'active', 'uuid'=>'fixture', 'slug'=>'clinic'];
            $plan_name = 'Original <B>';
            $subscription_summary = $status === null ? '' : '#9';
            $subscription = $status === null ? null : ['id'=>9, 'clinic_id'=>23, 'plan_id'=>8, 'status'=>$status,
                'start_at'=>'2026-10-25 01:30:17', 'end_at'=>null, 'updated_at'=>null];
            $subscription_plan_names = [8=>'Original <B>', 7=>'Second <C>'];
            $terms = in_array($status, ['active', 'paused'], true) ? [...$additional, $subscription] : $additional;
            $subscription_review = SubscriptionReplacementReview::fromRows(new ClinicSubscriptionModel(), 23, $subscription, $terms);
            $actions = new ReflectionMethod(\App\Services\ControlPlaneSubscriptionService::class, 'statusActions');
            $clinic_status_reviews = $actions->invoke(null, $clinic, $subscription_review, 0);
            $plans = [['id'=>4, 'name'=>'Plan <A>']];
            $invoice_data_available = $available;
            [$invoices, $invoiceStats] = \App\Services\PlatformInvoiceOverview::summarize($rows, '2026-12', 5);
            ob_start();
            require APPPATH . 'Views/control_plane/clinic_detail.php';
            return ob_get_clean();
        }
    }

    function invoice(int $id, ?string $unit, string $amount, string $status, string $date = '2026-12-01'): array {
        return ['id'=>$id, 'invoice_number'=>"INV-$id", 'issue_date'=>$date, 'paid_at'=>$status==='paid' ? '2026-12-12' : null,
            'currency'=>$unit, 'total_amount'=>$amount, 'status'=>$status];
    }

    if (($argv[1] ?? '') === '--screen') {
        define('CLINIC_SCREEN', true);
        $locale = ($argv[2] ?? '') === 'ar' ? 'ar' : 'en';
        $messages = require APPPATH . "Language/$locale/Studio.php";
        $reviewMessages = require APPPATH . "Language/$locale/SubscriptionReview.php";
        $statusMessages = require APPPATH . "Language/$locale/ClinicStatus.php";
        $ui = require APPPATH . "Language/$locale/UI.php";
        echo (new ClinicDetailFixture())->render([invoice(1, 'ILS', '125.00', 'overdue')], true, 'active', support: ($argv[3] ?? '') === 'support');
        exit;
    }
    $rows = [
        invoice(1, 'ILS', '12.01', 'overdue'), invoice(2, 'EUR', '8.50', 'paid'),
        invoice(3, null, '6.78', 'overdue'), invoice(4, '<x>', '5.00', 'paid'),
        invoice(5, 'ils', '-0.01', 'draft'), invoice(6, 'EUR', '1.00', 'cancelled'),
        invoice(7, 'ILS', '0.30', 'void'), invoice(8, 'EUR', '0.05', 'paid'),
        invoice(9, 'EUR', '900.00', 'paid', '2026-11-30'),
    ];
    [$list, $all] = \App\Services\PlatformInvoiceOverview::summarize($rows, '2026-12');
    check(count($list) === 9 && $all['unknown_currency'] === 2 && $all['overdue'] === 2
        && $all['by_currency'] === ['ILS'=>['outstanding'=>1230, 'revenue_month'=>0],
            'EUR'=>['outstanding'=>100, 'revenue_month'=>855]], 'Filtered invoice list keeps all entries by stored unit');
    $fixture = new ClinicDetailFixture();
    $model = new ClinicSubscriptionModel();
    $absent = SubscriptionReplacementReview::fromRows($model, 23, null, [])['revision'];
    check($absent !== SubscriptionReplacementReview::fromRows($model, 24, null, [])['revision'], 'Absence belongs to one clinic');
    $term = ['id'=>5, 'clinic_id'=>23, 'plan_id'=>7, 'status'=>'active', 'start_at'=>'2001-01-01 00:00:00',
        'end_at'=>'2002-01-01 00:00:00', 'updated_at'=>null];
    $winner = ['id'=>9, 'status'=>'canceled', 'end_at'=>null] + $term;
    $snapshot = SubscriptionReplacementReview::fromRows($model, 23, $winner, [$term]);
    check($snapshot['replacements'][0]['status'] === 'expired', 'Elapsed active row remains in the cancellation set');
    check(SubscriptionReplacementReview::fromRows($model, 23, $winner, [])['revision'] !== $absent, 'Closed winner differs from absence');
    foreach (['id'=>6, 'plan_id'=>8, 'status'=>'paused', 'start_at'=>null, 'end_at'=>null, 'updated_at'=>'2001-01-01 00:00:00'] as $field=>$value) {
        $changed = SubscriptionReplacementReview::fromRows($model, 23, $winner, [[$field=>$value] + $term]);
        check($snapshot['revision'] !== $changed['revision'], "Non-winning term change to $field");
    }
    $actions = new ReflectionMethod(\App\Services\ControlPlaneSubscriptionService::class, 'statusActions');
    $target = ['id'=>23, 'uuid'=>'one', 'slug'=>'test', 'name'=>'Demo', 'status'=>'suspended'];
    $original = $actions->invoke(null, $target, $snapshot, 7);
    foreach (['name'=>'Renamed', 'uuid'=>'two', 'slug'=>'new', 'id'=>24, 'status'=>'inactive'] as $field=>$value) {
        $next = $actions->invoke(null, [$field=>$value] + $target, $snapshot, 7);
        check(!array_intersect($original, $next), "Reviewed identity or status changed ($field)");
    }
    check(!array_intersect($original, $actions->invoke(null, $target, $snapshot, 9)), 'Reversed state still has a later audit');
    check(!array_intersect($original, $actions->invoke(null, $target, $changed, 7)), 'Reviewed subscription set changed');
    foreach (['en', 'ar'] as $locale) {
        $messages = require APPPATH . "Language/$locale/Studio.php";
        $reviewMessages = require APPPATH . "Language/$locale/SubscriptionReview.php";
        $statusMessages = require APPPATH . "Language/$locale/ClinicStatus.php";
        $html = $fixture->render($rows);
        $tokens = [];
        foreach (['suspend', 'terminate'] as $action) {
            check(preg_match('~<form [^>]*action="/controlplane/clinics/23/'.$action.'"[^>]*>.*?</form>~s', $html, $statusForm)
                && preg_match('~name="expected_clinic_review" value="([a-f0-9]{64})"~', $statusForm[0], $match)
                && str_contains($statusForm[0], 'Original &lt;B&gt;') && str_contains($statusForm[0], '#9')
                && str_contains($statusForm[0], esc($action === 'terminate' ? $statusMessages['terminateEffect'] : $messages['platformSuspendHelp'])),
                "$locale $action confirmation includes reviewed term and effect");
            $tokens[] = $match[1];
        }
        check($tokens[0] !== $tokens[1], 'Review belongs to one operation');
        check(str_contains($html, 'action="/controlplane/whatsapp/emergency-pause"')
            && str_contains($html, 'name="suspend" value="1"') && !str_contains($html, 'name="suspend" value="0"')
            && !str_contains($html, 'action="/controlplane/whatsapp/policy"'), 'Unreadable settings still allow emergency stop');
        check((bool) preg_match('~<form [^>]*action="/controlplane/clinics/23/subscription/start"[^>]*>.*?</form>~s', $html, $form), 'Start form');
        check(str_contains($html, esc($messages['pcState_paused'])), 'Localized paused subscription');
        $start = $form[0];
        check(preg_match('~name="expected_subscription_review" value="([a-f0-9]{64})"~', $start, $token) === 1
            && $token[1] !== $absent && str_contains($start, 'Original &lt;B&gt;'), "$locale scoped replacement review");
        $first = $fixture->render([], true, null);
        check(str_contains($first, 'name="expected_subscription_review" value="'.$absent.'"')
            && str_contains($first, esc($reviewMessages['none'])) && str_contains($first, esc($reviewMessages['confirm'])),
            "$locale explicit start with no existing term");
        $flash = ['subscription_review_clinic'=>23, 'policy_saved'=>'Unrelated save', 'policy_error'=>'Unrelated error'];
        $ordinary = $fixture->render([]);
        check(!str_contains($ordinary, esc($reviewMessages['retry'])) && !str_contains($ordinary, 'Unrelated'),
            "$locale unscoped messages cannot appear on another detail page");
        $retry = $fixture->render([], true, 'paused', [$term], [
            'section'=>'subscription', 'retryOperation'=>'start', 'saved'=>false, 'message'=>$reviewMessages['retry'],
        ]);
        check(str_contains($retry, 'role="alert">'.esc($reviewMessages['retry']))
            && str_contains($retry, '<div class="clinic-advanced">') && !str_contains($retry, '<details')
            && str_contains($retry, esc($reviewMessages['replaced']))
            && str_contains($retry, 'Second &lt;C&gt;') && str_contains($retry, esc($messages['pcState_expired']))
            && !str_contains($retry, $token[1]), "$locale reopen with changed terms and a fresh review");
        $flash = [];
        foreach (['method="post"', 'data-clinic-review', csrf_field(), 'name="plan_id" required', 'Plan &lt;A&gt;',
            '<label for="clinic-start-duration">', '<input type="checkbox" required>'] as $fragment) {
            check(str_contains($start, $fragment), "$locale start form missing $fragment");
        }
        check((bool) preg_match('~<select id="clinic-start-duration" name="duration" required>(.*?)</select>~s', $start, $select), 'Explicit term');
        preg_match_all('~<option value="([^"]*)"~', $select[1], $options);
        check($options[1] === ['', 'monthly', 'yearly', 'lifetime'] && !str_contains($select[1], 'selected'), 'No default term');
        foreach (['ChangePlan','NewTerm','ChooseTerm','Month','Year','Lifetime','ConfirmReplacement','StartSubscription'] as $key) {
            check(str_contains($start, esc($messages['pc'.$key])), "$locale missing $key");
        }
        check(str_contains($start, '<h3>'.esc($messages['pcChangePlan']).'</h3>') && str_contains($html, 'data-clinic-proceed')
            && str_contains($html, 'data-clinic-cancel'), 'Replacement action enters the existing review');
        check(substr_count($html, 'value="lifetime"') === 1 && str_contains($html, 'name="expected_end_at" value="__NULL__"'), 'Extension remains separate');

        check(!str_contains($html, '/subscription/extend"') && str_contains($html, '/subscription/update-dates"')
            && str_contains($html, '/subscription/cancel"'), 'Paused terms can change dates or cancel only');
        $active = $fixture->render($rows, true, 'active');
        check(str_contains($active, '/subscription/extend"') && str_contains($active, esc($messages['pcUnboundedNote'])),
            'Extending an open-ended term has a consequence');
        $closed = $fixture->render($rows, true, 'canceled');
        check(!str_contains($closed, '/subscription/update-dates"') && !str_contains($closed, '/subscription/cancel"')
            && !str_contains($closed, '/subscription/extend"'), 'Closed terms have no invalid date or extension actions');
        $dates = (new ReflectionClass(\App\Services\ControlPlaneSubscriptionService::class))->newInstanceWithoutConstructor();
        $original = date_default_timezone_get();
        try {
            foreach (['Asia/Jerusalem', 'America/Los_Angeles', 'Europe/London'] as $zone) {
                date_default_timezone_set($zone);
                $screen = $fixture->render([]);
                check(str_contains($screen, 'name="time_basis" type="hidden" value="UTC"')
                    && str_contains($screen, 'name="expected_start_at" value="2026-10-25 01:30:17"'), 'UTC and unchanged lock value');
                check((bool) preg_match('/id="clinic-start_at"[^>]+value="([^"]+)"/', $screen, $field), 'Editable start');
                check($dates->normalizeDateTime($field[1], 'UTC') === '2026-10-25 01:30:17', "$zone unchanged start");
                check($dates->normalizeDateTime('2027-03-28T01:30', 'UTC') === '2027-03-28 01:30:00', "$zone new end");
            }
        } finally {
            date_default_timezone_set($original);
        }

        $billing = explode('<section id="clinic-whatsapp"', explode('<section id="clinic-billing"', $html)[1])[0];
        [$totals, $latest] = explode('<table', $billing);
        foreach (['ILS 12.30', 'ILS 0.00', 'EUR 1.00', 'EUR 8.55'] as $value) {
            check(str_contains($totals, '<bdi dir="ltr">'.$value.'</bdi>'), "$locale total $value");
        }
        check(str_contains($totals, esc($messages['pcOverdue'])."</dt>\n<dd>2</dd>"), 'Overdue count includes unknown units');
        check(str_contains($totals, esc($messages['pcUnclassifiedInvoices']).' · <bdi>2</bdi>'), 'Excluded invoices identified');
        check(!str_contains($billing, '$') && !str_contains($billing, 'USD') && !str_contains($billing, '<x>'), 'No false currency');
        check(substr_count($latest, 'data-clinic-invoice') === 5 && !str_contains($latest, 'INV-6'), 'Latest five only');
        check(str_contains($latest, 'ILS 12.01') && str_contains($latest, 'EUR 8.50') && str_contains($latest, 'ILS -0.01')
            && str_contains($latest, '6.78') && str_contains($latest, '5.00')
            && substr_count($latest, esc($messages['pcUnknownCurrency'])) === 2, 'Currency per invoice');

        $large = array_fill(0, 101, invoice(10, 'JOD', '999999999999.99', 'sent'));
        check(str_contains($fixture->render($large), 'JOD 100,999,999,999,998.99'), 'Exact sum above 2^53 cents');
        $unknown = $fixture->render([invoice(11, ' ', '4.00', 'draft'), invoice(12, null, '3.00', 'draft')]);
        check(!str_contains($unknown, '7.00') && !str_contains($unknown, 'USD') && substr_count(explode('<section id="clinic-billing"', $unknown)[1], '<dd>—</dd>') === 2, 'No unknown-unit sum');
        $single = $fixture->render([invoice(13, 'USD', '1500.09', 'sent')]);
        check(substr_count($single, 'USD 1,500.09') === 5 && !str_contains($single, '$'), 'Recorded USD in table and summary');
        $partial = $fixture->render([invoice(14,'ILS','100.00','sent') + ['payment_count'=>1, 'payment_total'=>'60.00']]);
        check(substr_count($partial, 'ILS 40.00') === 3 && str_contains($partial, 'ILS 60.00') && str_contains($partial, esc($messages['pcInvoicePartial'])),
            'Part payment and remaining balance on both clinic row and summary');
        $empty = $fixture->render([]);
        $failed = $fixture->render([], false);
        check(str_contains($empty, esc($messages['pcNoInvoices'])) && !str_contains($empty, 'UI.billingDataUnavailable'), 'Empty billing');
        check(str_contains($failed, 'UI.billingDataUnavailable') && !str_contains($failed, esc($messages['pcNoInvoices'])), 'Unavailable billing');
    }
    echo "Control Plane clinic subscription and invoice overview EN/AR passed\n";
}
