<?php
declare(strict_types=1);

// Synthetic invoice projection and native form markup. No application bootstrap or database.
namespace App\Controllers {
    class BaseController {}
}
namespace App\Models {
    class ClinicSubscriptionModel {
        public static function formatDisplay(?string $value): string { return $value ?? '--'; }
    }
}
namespace {
    use App\Controllers\ControlPlane\Clinics;

    if (PHP_SAPI !== 'cli') exit(2);
    define('APPPATH', dirname(__DIR__, 2) . '/app/');
    require APPPATH . 'Services/ProviderCurrencySummary.php';
    require APPPATH . 'Controllers/ControlPlane/Clinics.php';

    function helper(array $names): void {}
    function asset_version(string $file): string { return 'fixture'; }
    function session(string $key): mixed { return null; }
    function clinic_review_label(int $id, string $label): string { return "#$id $label"; }
    function base_url(string $path): string { return '/' . $path; }
    function csrf_field(): string { return '<input type="hidden" name="csrf" value="fixture">'; }
    function esc(mixed $value, string $context = 'html'): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
    function lang(string $key): string {
        global $messages;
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
        public function render(array $rows, bool $available = true): string
        {
            $clinic = ['id'=>23, 'name'=>'Clinic <A>', 'status'=>'active'];
            $subscription = ['id'=>9, 'status'=>'paused', 'start_at'=>'2026-09-01', 'end_at'=>null, 'updated_at'=>null];
            $plans = [['id'=>4, 'name'=>'Plan <A>']];
            $invoice_data_available = $available;
            [$invoices, $invoiceStats] = (new ReflectionMethod(Clinics::class, 'invoiceOverview'))
                ->invoke(null, $rows, '2026-12');
            ob_start();
            require APPPATH . 'Views/control_plane/clinic_detail.php';
            return ob_get_clean();
        }
    }

    function invoice(int $id, ?string $unit, string $amount, string $status, string $date = '2026-12-01'): array {
        return ['id'=>$id, 'invoice_number'=>"INV-$id", 'issue_date'=>$date, 'paid_at'=>'2026-12-12',
            'currency'=>$unit, 'total_amount'=>$amount, 'status'=>$status];
    }

    $rows = [
        invoice(1, 'ILS', '12.01', 'overdue'), invoice(2, 'EUR', '8.50', 'paid'),
        invoice(3, null, '6.78', 'overdue'), invoice(4, '<x>', '5.00', 'paid'),
        invoice(5, 'ils', '-0.01', 'draft'), invoice(6, 'EUR', '1.00', 'cancelled'),
        invoice(7, 'ILS', '0.30', 'void'), invoice(8, 'EUR', '0.05', 'paid'),
        invoice(9, 'EUR', '900.00', 'paid', '2026-11-30'),
    ];
    $fixture = new ClinicDetailFixture();
    foreach (['en', 'ar'] as $locale) {
        $messages = require APPPATH . "Language/$locale/Studio.php";
        $html = $fixture->render($rows);
        check((bool) preg_match('~<form [^>]*action="/controlplane/clinics/23/subscription/start"[^>]*>.*?</form>~s', $html, $form), 'Start form');
        check(str_contains($html, esc($messages['pcState_paused'])), 'Localized paused subscription');
        $start = $form[0];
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
        check(!str_contains($unknown, '7.00') && !str_contains($unknown, 'USD') && substr_count($unknown, '<dd>—</dd>') === 2, 'No unknown-unit sum');
        $single = $fixture->render([invoice(13, 'USD', '1500.09', 'sent')]);
        check(substr_count($single, 'USD 1,500.09') === 2 && !str_contains($single, '$'), 'Recorded USD in table and summary');
        $empty = $fixture->render([]);
        $failed = $fixture->render([], false);
        check(str_contains($empty, esc($messages['pcNoInvoices'])) && !str_contains($empty, 'UI.billingDataUnavailable'), 'Empty billing');
        check(str_contains($failed, 'UI.billingDataUnavailable') && !str_contains($failed, esc($messages['pcNoInvoices'])), 'Unavailable billing');
    }
    echo "Control Plane clinic subscription and invoice overview EN/AR passed\n";
}
