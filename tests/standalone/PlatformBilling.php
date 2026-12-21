<?php

declare(strict_types=1);

// Native views and projected balances with synthetic facts. No application bootstrap or database.
use App\Services\PlatformInvoiceOverview as Projection;

if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['en','ar'], true)) exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
require APPPATH . 'Services/ProviderCurrencySummary.php';
require APPPATH . 'Services/PlatformInvoiceOverview.php';
require APPPATH . 'Services/PlatformInvoiceInput.php';
require APPPATH . 'Libraries/PlatformPage.php';
$locale = $argv[1];
function helper(string $name): void {}
function asset_version(string $path): string { return 'fixture'; }
function session(string $field): mixed { return null; }
function old(string $key, mixed $fallback = null, bool $escape = true): mixed { return $fallback; }
function esc($value, $context = 'html'): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="fixture">'; }
function base_url(string $path): string { return '/' . $path; }
function lang(string $key): string
{
    global $locale;
    static $cache = [];
    [$file, $name] = explode('.', $key);
    if (!in_array($file, ['Finance','Studio','UI'], true)) throw new RuntimeException($file);
    $cache[$file] ??= require APPPATH . "Language/$locale/$file.php";
    return $cache[$file][$name] ?? throw new RuntimeException($key);
}
function view(string $name, array $data): string
{
    extract($data, EXTR_SKIP);
    ob_start();
    require APPPATH . 'Views/' . $name . '.php';
    return ob_get_clean();
}
final class InvoicePage
{
    public function extend($layout): void {}
    public function section($slot): void {}
    public function endSection(): void {}
    public function render(string $case, ?array $receiptResult = null): void
    {
        global $locale;
        $clinic = ['id'=>34, 'name'=>'=Demo "Clinic" عيادة'];
        $clinics = [$clinic];
        $invoice = [
            'id'=>1,'clinic_id'=>34,'clinic_name'=>$clinic['name'],'invoice_number'=>'SAAS-2026-0042',
            'total_amount'=>'100.00','subtotal'=>'100.00','tax_percentage'=>'0.00','tax_amount'=>'0.00','currency'=>'ILS',
            'issue_date'=>'2026-12-10','due_date'=>'2026-12-20','paid_at'=>null,'status'=>'sent',
            'items_json'=>'[{"description":"Demo <Test> اشتراك","quantity":1,"unit_price":"100.00"}]',
            'notes'=>'Example public note','private_notes'=>'Internal fixture',
        ];
        $payments = [[
            'id'=>51, 'payment_method'=>'cash', 'amount'=>'60.00', 'status'=>'completed',
            'transaction_reference'=>'Example-60', 'notes'=>'Internal payment note', 'paid_at'=>'2026-12-20 08:02:04',
        ]];
        if ($case === 'draft') {
            $payments = [];
            $invoice['status'] = 'draft';
        } elseif ($case === 'disputed') {
            $invoice['status'] = 'paid';
        } elseif ($case === 'settled') {
            $invoice['status'] = 'paid';
            $invoice['paid_at'] = '2026-12-20 08:10:00';
            array_unshift($payments, [
                'id'=>52, 'payment_method'=>'card', 'amount'=>'40.00', 'status'=>'completed',
                'transaction_reference'=>'Example-40', 'notes'=>'', 'paid_at'=>$invoice['paid_at'],
            ]);
        }
        $position = Projection::position($invoice, $payments);
        $attempt = $billingError = null;
        $review = $invoiceKey = 'fixture';
        $filters = ['clinic_id'=>34, 'status'=>'sent'];
        [$invoices, $invoiceStats] = Projection::summarize([$invoice + ['payment_total'=>'60.00','payment_count'=>1]], '2026-12');
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';
        echo '<!doctype html><html lang="',$locale,'" dir="',$dir,'"><meta charset="utf-8">';
        foreach (['studio','studio-platform','studio-theme','studio-workspace','studio-scale','studio-controls'] as $asset) {
            echo '<link rel="stylesheet" href="/assets/css/', $asset, '.css">';
        }
        echo '<body class="studio"><script src="/assets/js/studio.js" defer></script>',
            '<script src="/assets/js/studio-grid.js" defer></script><main id="main" class="canvas">';
        require APPPATH . 'Views/control_plane/invoices/' . ($case === 'list' ? 'index' : 'view') . '.php';
        echo '</main></body></html>';
    }
}
$page = new InvoicePage();
if (($argv[2] ?? '') !== 'verify-receipts') {
    $page->render($argv[2] ?? 'partial');
    exit;
}

foreach ([
    ['partial', 51, 'PartRecorded', 'PartRecorded', '60.00', '40.00'],
    ['settled', 51, 'PartRecorded', 'PartRecordedNowPaid', '60.00', '0.00'],
    ['disputed', 51, 'PartRecorded', 'PartRecordedOnly', '60.00', null],
    ['settled', 52, 'Paid', 'Paid', '40.00', '0.00'],
    ['settled', 51, 'AlreadyRecorded', 'AlreadyRecorded', '60.00', '0.00'],
] as [$case, $id, $result, $expected, $amount, $balance]) {
    ob_start();
    $page->render($case, ['payment_id'=>$id, 'result'=>$result]);
    $doc = new DOMDocument();
    $doc->loadHTML(ob_get_clean(), LIBXML_NONET | LIBXML_NOERROR);
    $xpath = new DOMXPath($doc);
    $row = "//li[@id='platform-payment-$id']";
    $message = $xpath->evaluate("string($row/*[@role='status'])");
    $remaining = lang('Studio.platformBalanceNow');
    $text = $xpath->evaluate("normalize-space($row)");
    if ($xpath->query("//li/*[@role='status']")->length !== 1
        || $message !== lang('Studio.platform'.$expected)
        || $xpath->evaluate("string($row//strong/bdi)") !== "ILS $amount"
        || ($balance === null ? str_contains($text, $remaining) : !str_contains($text, "$remaining ILS $balance"))) {
        throw new RuntimeException("$locale $case #$id $result: $message");
    }
}
echo "Verified $locale receipt confirmations", PHP_EOL;
