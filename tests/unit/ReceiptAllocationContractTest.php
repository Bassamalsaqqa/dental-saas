<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinanceDocumentSummary;
use App\Services\ReceiptAllocation;
use App\Services\StandaloneReceiptProjection;
use CodeIgniter\Database\Migration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pure database-free contract checks for R1-R6 receipt allocation rules.
 * Safe to run without SQL, sockets, or disposable MariaDB fixtures.
 */
final class ReceiptAllocationContractTest extends TestCase
{
    public function testFinanceCheckoutFlagsDefaultDisabled(): void
    {
        $config = new \Config\FinanceCheckout();
        self::assertFalse($config->enabled, 'Combined checkout must stay disabled by default.');
        self::assertTrue(
            property_exists($config, 'receiptLinksEnabled'),
            'Config\\FinanceCheckout::$receiptLinksEnabled must exist to gate new link writes independently of table presence (R5).'
        );
        self::assertFalse($config->receiptLinksEnabled, 'Receipt link writes must default to false (R5).');
    }

    public function testFinanceCheckoutEnvKeyLowercasePrefixContract(): void
    {
        $root = dirname(__DIR__, 2);
        $cases = [
            'default' => ['env' => null, 'receiptLinksEnabled' => false, 'enabled' => false],
            'camel_ignored' => ['env' => ['financeCheckout.receiptLinksEnabled' => 'true'], 'receiptLinksEnabled' => false, 'enabled' => false],
            'lower_enabled' => ['env' => ['financecheckout.receiptLinksEnabled' => 'true'], 'receiptLinksEnabled' => true, 'enabled' => false],
            'underscore_lower_enabled' => ['env' => ['financecheckout_receiptLinksEnabled' => 'true'], 'receiptLinksEnabled' => true, 'enabled' => false],
            'lower_false' => ['env' => ['financecheckout.receiptLinksEnabled' => 'false'], 'receiptLinksEnabled' => false, 'enabled' => false],
        ];
        $script = 'require "system/Test/bootstrap.php"; $c = new Config\FinanceCheckout(); '
            . 'echo json_encode(["enabled" => $c->enabled, "receiptLinksEnabled" => $c->receiptLinksEnabled], JSON_THROW_ON_ERROR);';

        foreach ($cases as $label => $case) {
            $env = getenv();
            foreach (array_keys($env) as $k) {
                if (stripos($k, 'financecheckout') === 0 || stripos($k, 'Config\\FinanceCheckout') === 0) {
                    unset($env[$k]);
                }
            }
            if ($case['env'] !== null) {
                $env = $case['env'] + $env;
            }
            $pipes = [];
            $proc = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
            self::assertIsResource($proc, "Failed to spawn fresh PHP process for {$label}.");
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            self::assertSame(0, $exit, "Fresh config check {$label} failed: {$stderr}");
            $actual = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($case['receiptLinksEnabled'], $actual['receiptLinksEnabled'], "receiptLinksEnabled mismatch for {$label}");
            self::assertSame($case['enabled'], $actual['enabled'], "combined checkout enabled must remain false for {$label}");
        }
    }

    public function testBothReceiptDatesMustMatchTheClinicDay(): void
    {
        $clock = new \App\Services\ClinicWorkflowFormatter(['timezone' => 'Asia/Jerusalem']);
        $beforeMidnight = $clock->currentDate(new \DateTimeImmutable('2026-12-21T21:59:00Z'));
        $today = $clock->currentDate(new \DateTimeImmutable('2026-12-21T22:01:00Z'));
        self::assertSame('2026-12-21', $beforeMidnight);
        self::assertSame('2026-12-22', $today);
        $service = new ReceiptAllocation($this->stubReceiptDb([], []));
        $receipt = [
            'id' => 50, 'clinic_id' => 1, 'patient_id' => 7, 'transaction_type' => 'payment',
            'payment_status' => 'paid', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'currency' => 'ILS', 'exchange_rate' => '1', 'amount' => '50', 'amount_paid' => '50',
            'amount_original' => '50', 'total_amount' => '50', 'balance_due' => '0',
            'paid_date' => $today, 'transaction_date' => $today,
        ];
        self::assertFalse(ReceiptAllocation::writesEnabled());
        self::assertSame('same_day_direct', $service->inspect(1, $receipt, $today, [])['classification']);
        self::assertSame('future_receipt_date', $service->inspect(1, $receipt, $beforeMidnight, [])['reason_code']);
        self::assertArrayNotHasKey('refundable', $service->inspect(1, $receipt, $beforeMidnight, [])['funds']);
        self::assertArrayNotHasKey('refundable_with_release', $service->inspect(1, $receipt, $beforeMidnight, [])['funds']);
        foreach (['paid_date', 'transaction_date'] as $field) {
            $partial = $receipt;
            unset($partial[$field]);
            $partialInfo = $service->inspect(1, $partial, $today, []);
            self::assertSame('invalid_receipt_date', $partialInfo['reason_code']);
            self::assertArrayNotHasKey('refundable', $partialInfo['funds']);
            self::assertArrayNotHasKey('refundable_with_release', $partialInfo['funds']);
            $empty = [$field => ''] + $receipt;
            self::assertSame('invalid_receipt_date', $service->inspect(1, $empty, $today, [])['reason_code']);
            $mixed = [$field => '2026-12-21'] + $receipt;
            self::assertSame('unclassified_historical', $service->inspect(1, $mixed, $today, [])['classification']);
            foreach (['patient_advance' => 'classified_advance', 'separate_income' => 'classified_income'] as $type => $status) {
                $log = ['clinic_id' => 1, 'entity_id' => 50, 'action' => 'receipt_classify',
                    'metadata' => json_encode(['classification' => $type,
                        'receipt_terms_hash' => ReceiptAllocation::classificationTermsHash($mixed)], JSON_THROW_ON_ERROR)];
                $reviewed = new ReceiptAllocation($this->stubReceiptDb([], [$log]));
                $info = $reviewed->inspect(1, $mixed, $today, []);
                self::assertSame($status, $info['classification']);
                self::assertSame(5000, $info['recorded_remainder_cents']);
                self::assertSame(0, $info['usable_now_cents']);
                self::assertFalse($info['eligible']);
                self::assertFalse($info['can_classify']);
                self::assertSame([], $info['operations']);
                self::assertArrayNotHasKey('refundable', $info['funds']);
                self::assertArrayNotHasKey('refundable_with_release', $info['funds']);
                self::assertSame('unclassified_historical', $reviewed->inspect(1, $receipt, $today, [])['classification']);
            }
        }
    }

    public function testInvoiceCorrectionPreservesOtherFundingAndBindsItsReview(): void
    {
        $position = \App\Services\InvoiceCorrectionPosition::calculate(50000, 5000, 25000, 1000, 0, 2000);
        $class = \App\Services\InvoicePaymentCorrection::class;
        $edit = $class::balances($position, 20000, 15001);
        self::assertSame('170.00', $edit['due_before']);
        self::assertSame('219.99', $edit['due_after']);
        self::assertSame('370.00', $class::balances($position, 20000, 0)['due_after']);
        $credit = \App\Services\InvoiceCorrectionPosition::calculate(50000, 30000, 25000, 0);
        self::assertSame('150.00', $class::balances($credit, 20000, 0)['due_after']);
        $proof = $class::proof($edit, 'first', 'revision');
        self::assertNotSame($proof, $class::proof($edit, 'first', 'changed'));
        self::assertNotSame($proof, $class::proof($edit + ['patient'=>2], 'first', 'revision'));
        self::assertNotSame($proof, $class::proof($edit, 'second', 'revision'));
        $this->expectException(\App\Services\FinanceSettlementConflict::class);
        $class::balances($position, 20000, 37001);
    }

    public function testLinkedCorrectionBindsPaidCommissionButMasksItForRestrictedStaff(): void
    {
        $class = \App\Services\InvoicePaymentCorrection::class;
        $position = \App\Services\InvoiceCorrectionPosition::calculate(100000, 0, 100000, 0);
        $payout = ['earning_basis'=>'collected','status'=>'paid','split_value'=>'30.00','provider_name_snapshot'=>'Test',
            'provider_paid_amount'=>'300.00','provider_share_amount'=>'300.00','currency'=>'ILS'];
        $review = $class::balances($position, 100000, 80000, [$payout]);
        self::assertSame('240.00', $review['earnings'][0]['revised_share']);
        self::assertSame('60.00', $review['earnings'][0]['overpayment']);
        $visible = $class::visibleReview($review + ['show_earnings'=>false]);
        self::assertArrayNotHasKey('earnings',$visible);
        self::assertSame('200.00',$visible['due_after']);
        self::assertNotSame($class::proof($review,'key','revision'), $class::proof($visible,'key','revision'));
        self::assertSame([], $class::balances($position,100000,80000,[['earning_basis'=>'completed']+$payout])['earnings']);
    }

    public function testLinkedPaymentRequiresFullUnadjustedBaseCurrencyEvidence(): void
    {
        $row = ['amount'=>'200.00','amount_original'=>'200.00','type'=>'payment','payment_method'=>'cash',
            'currency'=>'ILS','exchange_rate'=>'1.000000','payment_date'=>'2026-12-27'];
        $eligible = fn(array $changes, string $amount = '200.00') =>
            \App\Services\InvoicePaymentCorrection::eligible($changes + $row, $amount, 'ILS');
        self::assertTrue($eligible([]));
        self::assertFalse($eligible([], '199.99'));
        foreach (['currency'=>'USD','amount_original'=>'199.99','exchange_rate'=>'1.000001',
            'payment_date'=>'2026-02-30','payment_method'=>'check','type'=>'refund','related_payment_id'=>5] as $key=>$value) {
            self::assertFalse($eligible([$key=>$value]));
        }
    }

    public function testReplacementKeepsCoveredLinksWithoutChoosingAnInvoiceToShort(): void
    {
        $plan = static fn(string $amount,array $links,string $kind='replace') =>
            \App\Services\ReceiptReplacement::allocation(compact('amount','kind'),$links);
        $links = [12=>50000,7=>20000];
        foreach (['800.00'=>'100.00','750.00'=>'50.00','700.00'=>'0.00','900.00'=>'200.00'] as $amount=>$free) {
            self::assertSame(['retained_cents'=>$links,'available'=>$free],$plan($amount,$links));
        }
        self::assertSame(['retained_cents'=>[7=>7000],'available'=>'0.00'],$plan('70.00',[7=>7500]));
        self::assertSame(['retained_cents'=>[],'available'=>'800.00'],$plan('800.00',$links,'transfer'));
        foreach ([101,254] as $count) {
            $many = array_fill(1,$count,100);
            self::assertSame($many,$plan('254.00',$many)['retained_cents']);
        }
        foreach ([[$links,'RECEIPT_REVIEW_SPLIT'],[array_fill(1,255,100),'RECEIPT_RESTRICTED']] as [$rows,$reason]) {
            try {
                $plan('699.99',$rows);
                self::fail('Unsafe split accepted');
            } catch (\App\Services\FinanceSettlementConflict $error) {
                self::assertSame($reason,$error->reason);
            }
        }
    }

    public function testFundsConservesApplyMoveReleaseRefundAndVoid(): void
    {
        $applied = ReceiptAllocation::funds(50000, [
            ['invoice_id' => 11, 'operation' => 'apply', 'amount_base' => '300.00'],
        ]);
        self::assertSame(20000, $applied['free']);
        self::assertSame([11 => 30000], $applied['linked']);
        self::assertFalse($applied['void']);

        // Split + move (150 split 100/50 against A/B, move 50 from A to B)
        $moved = ReceiptAllocation::funds(15000, [
            ['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '100.00'],
            ['invoice_id' => 2, 'operation' => 'apply', 'amount_base' => '50.00'],
            ['invoice_id' => 1, 'operation' => 'move', 'amount_base' => '-50.00'],
            ['invoice_id' => 2, 'operation' => 'move', 'amount_base' => '50.00'],
        ]);
        self::assertSame(0, $moved['free']);
        self::assertSame([1 => 5000, 2 => 10000], $moved['linked']);
        self::assertFalse($moved['void']);

        // Partial & full release restore free funds and reduce linked invoice total (R3)
        $released = ReceiptAllocation::funds(20000, [
            ['invoice_id' => 10, 'operation' => 'apply', 'amount_base' => '200.00'],
            ['invoice_id' => 10, 'operation' => 'release', 'amount_base' => '-75.00'],
        ]);
        self::assertSame(7500, $released['free']);
        self::assertSame([10 => 12500], $released['linked']);
        self::assertFalse($released['void']);

        $fullReleaseThenVoid = ReceiptAllocation::funds(20000, [
            ['invoice_id' => 10, 'operation' => 'apply', 'amount_base' => '200.00'],
            ['invoice_id' => 10, 'operation' => 'release', 'amount_base' => '-200.00'],
            ['invoice_id' => null, 'operation' => 'void', 'amount_base' => '200.00'],
        ]);
        self::assertSame(0, $fullReleaseThenVoid['free']);
        self::assertTrue($fullReleaseThenVoid['void']);

        // Exact cents without float drift
        $cents = ReceiptAllocation::funds(30, [
            ['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '0.10'],
            ['invoice_id' => 2, 'operation' => 'apply', 'amount_base' => '0.20'],
        ]);
        self::assertSame(0, $cents['free']);
        self::assertSame([1 => 10, 2 => 20], $cents['linked']);

        // Genuine 200 receipt, return 50 -> at most 150 remains refundable and free (R2)
        $refunded = ReceiptAllocation::funds(20000, [
            ['invoice_id' => null, 'operation' => 'refund', 'amount_base' => '50.00'],
        ]);
        self::assertSame(15000, $refunded['free']);
        self::assertSame(15000, $refunded['recorded_free'], 'funds() must expose recorded_free integer cents.');
        self::assertSame(5000, $refunded['refunded'], 'funds() must track refunded cents (R2/R3).');
        self::assertSame(15000, $refunded['refundable'], 'funds() must track remaining refundable cents (R2/R3).');
        self::assertSame(15000, $refunded['refundable_with_release'], 'funds() must track refundable_with_release integer cents.');
        self::assertFalse($refunded['void']);
    }

    #[DataProvider('invalidFundsHistoryProvider')]
    public function testFundsRejectsInvalidOrInconsistentHistory(int $total, array $history): void
    {
        $this->expectException(\DomainException::class);
        ReceiptAllocation::funds($total, $history);
    }

    public static function invalidFundsHistoryProvider(): array
    {
        return [
            'zero amount' => [10000, [['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '0.00']]],
            'apply exceeds receipt' => [10000, [['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '100.01']]],
            'op after void' => [10000, [
                ['invoice_id' => null, 'operation' => 'void', 'amount_base' => '100.00'],
                ['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '1.00'],
            ]],
            'void while allocated' => [10000, [
                ['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '10.00'],
                ['invoice_id' => null, 'operation' => 'void', 'amount_base' => '100.00'],
            ]],
            'release exceeds linked' => [20000, [
                ['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '50.00'],
                ['invoice_id' => 1, 'operation' => 'release', 'amount_base' => '-50.01'],
            ]],
            'release with positive amount' => [20000, [
                ['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '50.00'],
                ['invoice_id' => 1, 'operation' => 'release', 'amount_base' => '10.00'],
            ]],
            'refund exceeds total' => [20000, [
                ['invoice_id' => null, 'operation' => 'refund', 'amount_base' => '200.01'],
            ]],
            'void after partial refund' => [20000, [
                ['invoice_id' => null, 'operation' => 'refund', 'amount_base' => '50.00'],
                ['invoice_id' => null, 'operation' => 'void', 'amount_base' => '200.00'],
            ]],
            'apply refunded money' => [20000, [
                ['invoice_id' => null, 'operation' => 'refund', 'amount_base' => '50.00'],
                ['invoice_id' => 1, 'operation' => 'apply', 'amount_base' => '150.01'],
            ]],
        ];
    }

    public function testStandaloneReceiptProjectionHandlesAllOperationsAndInvalidHistory(): void
    {
        $receipt = [
            'id' => 3,
            'clinic_id' => 7,
            'patient_id' => 4,
            'transaction_type' => 'payment',
            'payment_status' => 'paid',
            'total_amount' => '200.00',
            'currency' => 'ILS',
            'booked_currency' => 'ILS',
        ];

        // Unlinked historical receipt must never fabricate available credit (R1).
        self::assertNull(StandaloneReceiptProjection::position($receipt, []));

        // Apply then partial release preserves net received and restores available funds (R3).
        $released = StandaloneReceiptProjection::position($receipt, [
            ['receipt_id' => 3, 'invoice_id' => 8, 'operation' => 'apply', 'amount_base' => '120.00', 'currency' => 'ILS'],
            ['receipt_id' => 3, 'invoice_id' => 8, 'operation' => 'release', 'amount_base' => '-20.00', 'currency' => 'ILS'],
        ]);
        self::assertSame('ILS', $released['currency']);
        self::assertSame('200.00', $released['original_base']);
        self::assertSame('0.00', $released['void_base']);
        self::assertSame('200.00', $released['net_base']);
        self::assertSame('100.00', $released['allocated_base']);
        self::assertSame('100.00', $released['available_base']);

        // Refund reduces net and available without inflating allocated (R2/R3).
        $refunded = StandaloneReceiptProjection::position($receipt, [
            ['receipt_id' => 3, 'invoice_id' => null, 'operation' => 'refund', 'amount_base' => '50.00', 'currency' => 'ILS'],
        ]);
        self::assertSame('200.00', $refunded['original_base']);
        self::assertSame('0.00', $refunded['void_base']);
        self::assertSame('150.00', $refunded['net_base']);
        self::assertSame('0.00', $refunded['allocated_base']);
        self::assertSame('150.00', $refunded['available_base']);
        self::assertSame('50.00', $refunded['refund_base'] ?? null, 'Projection should expose refund_base for readers.');
        self::assertSame('150.00', $refunded['refundable_base'] ?? null, 'Projection should expose refundable_base for readers.');

        // Mismatched currency returns unknown shape.
        $badCurrency = StandaloneReceiptProjection::position($receipt, [
            ['receipt_id' => 3, 'invoice_id' => 8, 'operation' => 'apply', 'amount_base' => '10.00', 'currency' => 'USD'],
        ]);
        self::assertNull($badCurrency['available_base']);
        self::assertNull($badCurrency['net_base']);
    }

    public function testPatientAccountReconcilesVoidReleaseAndRefund(): void
    {
        $invoice = [
            'id' => 8,
            'transaction_type' => 'invoice',
            'total_amount' => '500.00',
            'payment_status' => 'pending',
            'booked_currency' => 'ILS',
        ];
        $receipt = [
            'id' => 3,
            'transaction_type' => 'payment',
            'total_amount' => '200.00',
            'payment_status' => 'paid',
            'booked_currency' => 'ILS',
        ];

        // Void counted once
        $voided = $receipt + [
            'standalone_receipt' => [
                'currency' => 'ILS',
                'original_base' => '200.00',
                'void_base' => '200.00',
                'net_base' => '0.00',
                'allocated_base' => '0.00',
                'available_base' => '0.00',
            ],
        ];
        $voidEvent = ['finance_id' => 3, 'transaction_type' => 'payment', 'type' => 'void', 'amount' => '200.00', 'booked_unit' => 'ILS'];
        $account = FinanceDocumentSummary::patientAccount(
            [$voided, $invoice],
            [$voidEvent],
            [8 => ['id' => 8, 'payment_count' => 0, 'remaining' => '500.00', 'currency' => 'ILS', 'history_unknown' => 0]],
            'ILS',
            '2026-12-22'
        )['amounts'];
        self::assertSame('200.00 ILS', $account['Finance.moneyReceived']);
        self::assertSame('200.00 ILS', $account['Finance.refundsAndVoids']);
        self::assertSame('0.00 ILS', $account['Finance.netCashReceived']);
        self::assertSame('500.00 ILS', $account['Finance.balanceDue']);

        // Refund of 50 counted once (no void)
        $refunded = $receipt + [
            'standalone_receipt' => [
                'currency' => 'ILS',
                'original_base' => '200.00',
                'void_base' => '0.00',
                'refund_base' => '50.00',
                'refundable_base' => '150.00',
                'net_base' => '150.00',
                'allocated_base' => '0.00',
                'available_base' => '150.00',
            ],
        ];
        $refundEvent = ['finance_id' => 3, 'transaction_type' => 'payment', 'type' => 'refund', 'amount' => '50.00', 'booked_unit' => 'ILS'];
        $refundAccount = FinanceDocumentSummary::patientAccount(
            [$refunded, $invoice],
            [$refundEvent],
            [8 => ['id' => 8, 'payment_count' => 0, 'remaining' => '500.00', 'currency' => 'ILS', 'history_unknown' => 0]],
            'ILS',
            '2026-12-22'
        )['amounts'];
        self::assertSame('200.00 ILS', $refundAccount['Finance.moneyReceived']);
        self::assertSame('50.00 ILS', $refundAccount['Finance.refundsAndVoids']);
        self::assertSame('150.00 ILS', $refundAccount['Finance.netCashReceived']);
        self::assertSame('500.00 ILS', $refundAccount['Finance.balanceDue']);
    }

    public function testMigrationDownRefusesToDropTableStaticGuard(): void
    {
        // Static guard only; populated recovery across reads/writes is verified in ReceiptAllocationTest::testR5RecoverySwitchAndMigrationSafety().
        require_once APPPATH . 'Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php';
        $ref = new \ReflectionClass(\App\Database\Migrations\LinkStandaloneReceipts::class);
        self::assertTrue($ref->isSubclassOf(Migration::class));
        $migration = $ref->newInstanceWithoutConstructor();
        $this->expectException(\LogicException::class);
        $migration->down();
    }

    public function testReceiptLinkTranslationsHaveParityAndNoEncodingReplacements(): void
    {
        $enPath = dirname(__DIR__, 2) . '/app/Language/en/ReceiptLink.php';
        $arPath = dirname(__DIR__, 2) . '/app/Language/ar/ReceiptLink.php';
        foreach ([$enPath, $arPath] as $path) {
            $raw = (string) file_get_contents($path);
            self::assertSame(1, preg_match('//u', $raw), basename($path) . ' must be valid UTF-8.');
            self::assertDoesNotMatchRegularExpression('/\?{2,}|\x{FFFD}/u', $raw, basename($path) . ' contains encoding replacements.');
        }

        $en = require $enPath;
        $ar = require $arPath;
        $enKeys = array_keys($en);
        $arKeys = array_keys($ar);
        sort($enKeys);
        sort($arKeys);
        self::assertSame($enKeys, $arKeys, 'EN and AR ReceiptLink language keys must match.');

        $required = [
            'apply', 'move', 'release', 'refund', 'void',
            'applied', 'moved', 'released', 'refunded', 'voided',
            'confirm_apply', 'confirm_move', 'confirm_release', 'confirm_refund', 'confirm_void',
            'writesDisabled', 'restrictedTitle', 'restrictedNoRefund', 'noEligibleActions',
            'originalReceiptDate', 'effectiveDate', 'recordedAt',
            'available', 'recordedRemainder', 'refundable', 'alreadyLinked', 'alreadyRefunded', 'netBacked',
            'linkRefund', 'locked', 'restricted',
        ];
        foreach ($required as $key) {
            self::assertArrayHasKey($key, $en, "Missing EN key ReceiptLink.$key");
            self::assertArrayHasKey($key, $ar, "Missing AR key ReceiptLink.$key");
            self::assertNotSame('', trim((string) $en[$key]), "Empty EN value ReceiptLink.$key");
            self::assertNotSame('', trim((string) $ar[$key]), "Empty AR value ReceiptLink.$key");
        }
    }

    public function testReceiptLinkAndApiFinanceRoutesPreserveAuthAndPermissions(): void
    {
        $routesSource = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        self::assertStringContainsString(
            "\$routes->post('(:num)/receipt-link', 'Finance::receiptLink/\$1', ['filter' => 'permission:finance,edit']);",
            $routesSource
        );
        self::assertStringContainsString(
            "\$routes->group('v1', ['filter' => 'apiv1'], function (\$routes) {",
            $routesSource
        );
        foreach ([
            "get('finances', 'Api\\Finance::index', ['filter' => 'permission:finance,view'])",
            "get('finances/(:segment)', 'Api\\Finance::show/\$1', ['filter' => 'permission:finance,view'])",
            "post('finances', 'Api\\Finance::create', ['filter' => 'permission:finance,create'])",
            "put('finances/(:segment)', 'Api\\Finance::update/\$1', ['filter' => 'permission:finance,edit'])",
            "delete('finances/(:segment)', 'Api\\Finance::delete/\$1', ['filter' => 'permission:finance,delete'])",
        ] as $route) {
            self::assertStringContainsString($route, $routesSource, "Missing expected API finance route: $route");
        }
    }

    public static function validSchemaDdlProvider(): array
    {
        $migrationDdl = <<<'SQL'
CREATE TABLE `finance_receipt_links` (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    clinic_id INT UNSIGNED NOT NULL,
    receipt_id INT UNSIGNED NOT NULL,
    invoice_id INT UNSIGNED NULL,
    void_payment_id INT UNSIGNED NULL,
    actor_id INT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    input_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    leg TINYINT UNSIGNED NOT NULL,
    operation ENUM('apply','move','release','refund','void') NOT NULL,
    amount_base DECIMAL(12,2) NOT NULL,
    currency CHAR(3) NOT NULL,
    reason VARCHAR(240) NOT NULL,
    business_date DATE NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_receipt_leg (clinic_id, request_key, leg),
    UNIQUE KEY receipt_void (clinic_id, void_payment_id),
    KEY receipt_history (clinic_id, receipt_id, id),
    KEY invoice_history (clinic_id, invoice_id, business_date),
    CHECK ((operation IN ('void','refund')) = (void_payment_id IS NOT NULL)),
    CHECK (invoice_id IS NULL OR invoice_id <> receipt_id),
    CHECK (leg >= 1 AND amount_base <> 0),
    CHECK ((operation IN ('void','refund') AND invoice_id IS NULL AND amount_base>0)
        OR (operation='apply' AND invoice_id IS NOT NULL AND amount_base>0)
        OR (operation='release' AND invoice_id IS NOT NULL AND amount_base<0)
        OR (operation='move' AND invoice_id IS NOT NULL AND leg IN (1,2) AND
            ((leg=1 AND amount_base<0) OR (leg=2 AND amount_base>0))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

        $mariaDb118Ddl = <<<'SQL'
CREATE TABLE `finance_receipt_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `clinic_id` int(10) unsigned NOT NULL,
  `receipt_id` int(10) unsigned NOT NULL,
  `invoice_id` int(10) unsigned DEFAULT NULL,
  `void_payment_id` int(10) unsigned DEFAULT NULL,
  `actor_id` int(10) unsigned NOT NULL,
  `request_key` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `input_hash` char(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  `leg` tinyint(3) unsigned NOT NULL,
  `operation` enum('apply','move','release','refund','void') NOT NULL,
  `amount_base` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `reason` varchar(240) NOT NULL COMMENT 'check (fake comment)',
  `business_date` date NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_receipt_leg` (`clinic_id`,`request_key`,`leg`),
  UNIQUE KEY `receipt_void` (`clinic_id`,`void_payment_id`),
  KEY `receipt_history` (`clinic_id`,`receipt_id`,`id`),
  KEY `invoice_history` (`clinic_id`,`invoice_id`,`business_date`),
  CONSTRAINT `CONSTRAINT_1` CHECK (`operation` in ('void','refund') = (`void_payment_id` is not null)),
  CONSTRAINT `CONSTRAINT_2` CHECK (`invoice_id` is null or `invoice_id` <> `receipt_id`),
  CONSTRAINT `CONSTRAINT_3` CHECK (`leg` >= 1 and `amount_base` <> 0),
  CONSTRAINT `CONSTRAINT_4` CHECK (`operation` in ('void','refund') and `invoice_id` is null and `amount_base` > 0 or `operation` = 'apply' and `invoice_id` is not null and `amount_base` > 0 or `operation` = 'release' and `invoice_id` is not null and `amount_base` < 0 or `operation` = 'move' and `invoice_id` is not null and `leg` in (1,2) and (`leg` = 1 and `amount_base` < 0 or `leg` = 2 and `amount_base` > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL;

        $mariaDbIntroducerAndReordered = <<<'SQL'
CREATE TABLE `finance_receipt_links` (
  `operation` enum('apply','move','release','refund','void') NOT NULL,
  UNIQUE KEY `uq_receipt_leg` (`clinic_id`,`request_key`,`leg`),
  UNIQUE KEY `receipt_void` (`clinic_id`,`void_payment_id`),
  CONSTRAINT `chk_1` CHECK ((`void_payment_id` is not null) = (`operation` in (_utf8mb4'refund', _utf8mb4'void'))),
  CONSTRAINT `chk_2` CHECK (`receipt_id` != `invoice_id` or `invoice_id` is null),
  CONSTRAINT `chk_3` CHECK (`amount_base` != 0.00 and 1 <= `leg`),
  CONSTRAINT `chk_4` CHECK ((`operation` = _utf8mb4'move' and `invoice_id` is not null and `leg` in (2, 1) and ((`leg` = 2 and `amount_base` > 0.00) or (`leg` = 1 and `amount_base` < 0.00)))
    or (`operation` = _utf8mb4'release' and `invoice_id` is not null and `amount_base` < 0)
    or (`operation` = _utf8mb4'apply' and `invoice_id` is not null and `amount_base` > 0)
    or (`operation` in (_utf8mb4'refund', _utf8mb4'void') and `invoice_id` is null and `amount_base` > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

        return [
            'migration DDL' => [$migrationDdl],
            'MariaDB 11.8.6 SHOW CREATE TABLE' => [$mariaDb118Ddl],
            'charset introducers and reordered clauses' => [$mariaDbIntroducerAndReordered],
        ];
    }

    #[DataProvider('validSchemaDdlProvider')]
    public function testCompatibleDefinitionAcceptsValidMariaDbSchemas(string $ddl): void
    {
        self::assertTrue(ReceiptAllocation::compatibleDefinition($ddl));
    }

    public static function invalidSchemaDdlProvider(): array
    {
        $base = <<<'SQL'
CREATE TABLE `finance_receipt_links` (
  `operation` enum('apply','move','release','refund','void') NOT NULL,
  UNIQUE KEY `uq_receipt_leg` (`clinic_id`,`request_key`,`leg`),
  UNIQUE KEY `receipt_void` (`clinic_id`,`void_payment_id`),
  CONSTRAINT `CONSTRAINT_1` CHECK (`operation` in ('void','refund') = (`void_payment_id` is not null)),
  CONSTRAINT `CONSTRAINT_2` CHECK (`invoice_id` is null or `invoice_id` <> `receipt_id`),
  CONSTRAINT `CONSTRAINT_3` CHECK (`leg` >= 1 and `amount_base` <> 0),
  CONSTRAINT `CONSTRAINT_4` CHECK (`operation` in ('void','refund') and `invoice_id` is null and `amount_base` > 0 or `operation` = 'apply' and `invoice_id` is not null and `amount_base` > 0 or `operation` = 'release' and `invoice_id` is not null and `amount_base` < 0 or `operation` = 'move' and `invoice_id` is not null and `leg` in (1,2) and (`leg` = 1 and `amount_base` < 0 or `leg` = 2 and `amount_base` > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

        $preRelease2417 = <<<'SQL'
CREATE TABLE `finance_receipt_links` (
  `operation` enum('apply','move','void') NOT NULL,
  UNIQUE KEY `uq_receipt_leg` (`clinic_id`,`request_key`,`leg`),
  UNIQUE KEY `receipt_void` (`clinic_id`,`void_payment_id`),
  CONSTRAINT `CONSTRAINT_1` CHECK ((`operation` = 'void') = (`void_payment_id` is not null)),
  CONSTRAINT `CONSTRAINT_2` CHECK (`leg` in (1,2) and `amount_base` <> 0),
  CONSTRAINT `CONSTRAINT_3` CHECK (`operation` = 'void' and `invoice_id` is null and `amount_base` > 0 or `operation` = 'apply' and `invoice_id` is not null and `amount_base` > 0 or `operation` = 'move' and `invoice_id` is not null and (`leg` = 1 and `amount_base` < 0 or `leg` = 2 and `amount_base` > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

        return [
            'pre-release 2417a4bf draft' => [$preRelease2417],
            'partly updated void-only void_payment_id + new matrix' => [
                str_replace(
                    "CHECK (`operation` in ('void','refund') = (`void_payment_id` is not null))",
                    "CHECK ((`operation` = 'void') = (`void_payment_id` is not null))",
                    $base
                ),
            ],
            'valid void_payment_id plus leftover draft void-only check' => [
                str_replace(
                    ') ENGINE=InnoDB',
                    ",\n  CONSTRAINT `CONSTRAINT_5` CHECK ((`operation` = 'void') = (`void_payment_id` is not null))\n) ENGINE=InnoDB",
                    $base
                ),
            ],
            'missing move leg in (1,2)' => [
                str_replace("and `leg` in (1,2) ", '', $base),
            ],
            'missing move invoice_id is not null' => [
                str_replace("`operation` = 'move' and `invoice_id` is not null", "`operation` = 'move'", $base),
            ],
            'flipped move leg signs' => [
                str_replace(
                    "(`leg` = 1 and `amount_base` < 0 or `leg` = 2 and `amount_base` > 0)",
                    "(`leg` = 1 and `amount_base` > 0 or `leg` = 2 and `amount_base` < 0)",
                    $base
                ),
            ],
            'missing move leg sign check' => [
                str_replace("and (`leg` = 1 and `amount_base` < 0 or `leg` = 2 and `amount_base` > 0)", '', $base),
            ],
            'wrong sign on release' => [
                str_replace(
                    "`operation` = 'release' and `invoice_id` is not null and `amount_base` < 0",
                    "`operation` = 'release' and `invoice_id` is not null and `amount_base` > 0",
                    $base
                ),
            ],
            'missing release invoice_id is not null' => [
                str_replace("`operation` = 'release' and `invoice_id` is not null", "`operation` = 'release'", $base),
            ],
            'missing release branch' => [
                str_replace(" or `operation` = 'release' and `invoice_id` is not null and `amount_base` < 0", '', $base),
            ],
            'wrong sign on apply' => [
                str_replace(
                    "`operation` = 'apply' and `invoice_id` is not null and `amount_base` > 0",
                    "`operation` = 'apply' and `invoice_id` is not null and `amount_base` < 0",
                    $base
                ),
            ],
            'leftover draft leg in (1,2) and amount_base <> 0' => [
                str_replace("`leg` >= 1 and `amount_base` <> 0", "`leg` in (1,2) and `amount_base` <> 0", $base),
            ],
            'extra leftover leg in (1,2) check' => [
                str_replace(') ENGINE=InnoDB', ",\n  CONSTRAINT `CONSTRAINT_5` CHECK (`leg` in (1,2))\n) ENGINE=InnoDB", $base),
            ],
            'self-ref missing invoice_id is null' => [
                str_replace("`invoice_id` is null or `invoice_id` <> `receipt_id`", "`invoice_id` <> `receipt_id`", $base),
            ],
            'extra conflicting amount_base check' => [
                str_replace(') ENGINE=InnoDB', ",\n  CONSTRAINT `CONSTRAINT_5` CHECK (`amount_base` <= 1000)\n) ENGINE=InnoDB", $base),
            ],
            'wrong engine' => [str_replace('ENGINE=InnoDB', 'ENGINE=MyISAM', $base)],
            'missing refund enum value' => [str_replace(",'refund'", '', $base)],
            'missing unique key uq_receipt_leg' => [str_replace('UNIQUE KEY `uq_receipt_leg` (`clinic_id`,`request_key`,`leg`),', '', $base)],
            'non-unique receipt_void index' => [str_replace('UNIQUE KEY `receipt_void`', 'KEY `receipt_void`', $base)],
            'unbalanced paren in check' => [str_replace("(`leg` = 1 and `amount_base` < 0", "((`leg` = 1 and `amount_base` < 0", $base)],
        ];
    }

    #[DataProvider('invalidSchemaDdlProvider')]
    public function testCompatibleDefinitionRejectsDraftAndIncompleteSchemas(string $ddl): void
    {
        self::assertFalse(ReceiptAllocation::compatibleDefinition($ddl));
    }

    public function testSharedConflictMappingCoversMaterialReasonsAndReusedByWebAndApi(): void
    {
        $en = require dirname(__DIR__, 2) . '/app/Language/en/ReceiptLink.php';
        $ar = require dirname(__DIR__, 2) . '/app/Language/ar/ReceiptLink.php';
        $expected = [
            'RECEIPT_LINKS_DISABLED' => 'writesDisabled',
            'RECEIPT_LINKS_SCHEMA_REQUIRED' => 'schemaRequired',
            'RECEIPT_ALREADY_VOIDED' => 'alreadyVoided',
            'RECEIPT_UNAUTHORIZED' => 'unauthorized',
            'RECEIPT_DATE_BACKDATE_FORBIDDEN' => 'date',
            'REFUND_PROOF_INCOMPLETE' => 'refundPatientRequired',
            'RECEIPT_EVIDENCE_MISMATCH' => 'evidenceMismatch',
            'SETTLEMENT_NOT_FOUND' => 'receiptNotFound',
            'RECEIPT_CLASSIFICATION_REQUIRED' => 'classifyNeeded',
            'RECEIPT_CLASSIFICATION_LOCKED' => 'classificationLocked',
            'RECEIPT_CLASSIFICATION_EDIT_LOCKED' => 'classificationEditLocked',
            'RECEIPT_AMBIGUOUS_REFUND' => 'evidence_review_patient_refunds',
            'RECEIPT_CLASSIFIED_SEPARATE_INCOME' => 'class_classified_income',
            'RECEIPT_PARTIALLY_REFUNDED' => 'restrictedNoRefund',
            'RECEIPT_RESTRICTED' => 'restricted',
            'RECEIPT_FUNDS_INSUFFICIENT' => 'amountExceedsFree',
            'RECEIPT_LINKED_INSUFFICIENT' => 'amountExceedsLinked',
            'RECEIPT_DUE_EXCEEDED' => 'amountExceedsDue',
            'RECEIPT_REFUND_EXCEEDED' => 'amountExceedsRefundable',
            'RECEIPT_REASON_REQUIRED' => 'reasonRequired',
            'RECEIPT_INVALID_AMOUNT' => 'invalidAmount',
            'RECEIPT_SAME_INVOICE' => 'sameInvoiceError',
            'RECEIPT_UNSUPPORTED_OPERATION' => 'unsupportedAction',
            'RECEIPT_INVALID_METHOD_ACCOUNT' => 'selectAccount',
            'SETTLEMENT_STALE' => 'staleReview',
            'SETTLEMENT_IDENTITY_CONFLICT' => 'identityConflict',
            'SETTLEMENT_CONTEXT_REQUIRED' => 'contextRequired',
            'UNKNOWN_FUTURE_REASON' => 'locked',
        ];
        foreach ($expected as $reason => $key) {
            self::assertSame($key, ReceiptAllocation::conflictMessageKey($reason), "Unexpected mapping for $reason");
            self::assertArrayHasKey($key, $en, "Missing EN ReceiptLink.$key for $reason");
            self::assertArrayHasKey($key, $ar, "Missing AR ReceiptLink.$key for $reason");
            self::assertNotSame('', trim((string) $en[$key]));
            self::assertNotSame('', trim((string) $ar[$key]));
            foreach ([(string) $en[$key], (string) $ar[$key]] as $text) {
                self::assertDoesNotMatchRegularExpression('/finance_receipt_links|finance_payments|SHOW CREATE|SELECT |migration|CHECK \(/i', $text);
            }
        }

        $webController = (string) file_get_contents(APPPATH . 'Controllers/Finance.php');
        $apiController = (string) file_get_contents(APPPATH . 'Controllers/Api/Finance.php');
        self::assertStringContainsString('ReceiptAllocation::conflictMessageKey($e->reason)', $webController);
        self::assertStringContainsString('ReceiptAllocation::conflictMessageKey($e->reason)', $apiController);
        self::assertStringContainsString(
            "if (\$saved['message'] !== null && \$saved['message'] !== '') {\n                            \$panel['message'] = \$saved['message'];\n                        }",
            $webController,
            'buildReceiptPanel must preserve flash message when draft message is null/empty.'
        );
        self::assertStringContainsString(
            "if (\$e->reason === 'RECEIPT_LINKS_DISABLED') {\n                return \$this->response->setStatusCode(403)->setBody(esc(lang('ReceiptLink.writesDisabled')));",
            $webController
        );
        self::assertStringContainsString("(\$terms['operation'] ?? '') === 'classify'", $webController);
        self::assertStringContainsString('$service->classify(', $webController);
        self::assertStringNotContainsString(
            "['operation','target','second','from','amount','split','reason','payment_method','liquidity_account','classification']",
            $webController,
            'storeCorrectionDraft must never retain classification attestation.'
        );
        $serviceSource = (string) file_get_contents(APPPATH . 'Services/ReceiptAllocation.php');
        self::assertStringContainsString("'previous_classification' => \$priorClassification", $serviceSource);
        self::assertStringContainsString("'previous_classification_log_id' => \$priorAuditId ?: null", $serviceSource);
        self::assertStringContainsString('RECEIPT_CLASSIFICATION_LOCKED', $serviceSource);
        self::assertStringContainsString('$priorClassEvidence', $serviceSource);
        self::assertStringContainsString("'receipt_terms_hash' => self::classificationTermsHash(\$receipt)", $serviceSource);
        self::assertStringContainsString('self::hasClassification($db, $clinic, $id, $lock)', $serviceSource);
        self::assertStringContainsString('ReceiptAllocation::EDITABLE_DETAILS', $webController);
        self::assertStringContainsString("'classificationEditLocked'", $webController);
        $apiMutation = (string) file_get_contents(APPPATH . 'Services/FinanceApiMutationService.php');
        self::assertStringContainsString('ReceiptAllocation::directEditLockReason', $apiMutation);
        self::assertStringContainsString('ReceiptAllocation::editLockMessageKey', $apiMutation);
        self::assertStringContainsString('ReceiptAllocation::changesClassifiedTerms', $apiMutation);
        self::assertStringContainsString('ReceiptAllocation::latestClassificationId', $apiController);
        self::assertStringNotContainsString("['corrections']['receipt_links'] ?? []", $serviceSource);
        $lines = file(APPPATH . 'Services/ReceiptAllocation.php');
        foreach (['classify'=>'self::lockedHistory', 'lockedReceipt'=>'self::lockedHistory',
            'execute'=>'$this->run', 'run'=>'$this->lockedReceipt', 'applyCredit'=>'$this->runCredit',
            'checkoutCredit'=>'$this->runCredit', 'runCredit'=>'$this->lockedReceipt'] as $method=>$read) {
            $reflection = new \ReflectionMethod(ReceiptAllocation::class, $method);
            $body = implode('', array_slice($lines, $reflection->getStartLine() - 1,
                $reflection->getEndLine() - $reflection->getStartLine() + 1));
            self::assertStringContainsString($read.'(', $body, "$method must use the locked receipt history");
        }
    }

    public function testCheckoutReviewTracksSourceIdentityTermsDayAndReallocatedFunds(): void
    {
        $row = ['id'=>4, 'clinic_id'=>7, 'patient_id'=>9, 'transaction_id'=>'R1', 'total_amount'=>'50.00',
            'currency'=>'ILS', 'updated_at'=>null, 'payment_method'=>'cash'];
        $revision = ReceiptAllocation::sourceRevision($row, '2026-12-27', 2500, 12);
        foreach (['patient_id'=>8, 'clinic_id'=>8, 'id'=>5, 'transaction_id'=>'R2', 'total_amount'=>'51.00',
            'currency'=>'USD', 'payment_method'=>'card'] as $field=>$value) {
            self::assertNotSame($revision, ReceiptAllocation::sourceRevision([$field=>$value] + $row, '2026-12-27', 2500, 12));
        }
        self::assertNotSame($revision, ReceiptAllocation::sourceRevision($row, '2026-12-28', 2500, 12));
        self::assertNotSame($revision, ReceiptAllocation::sourceRevision($row, '2026-12-27', 2499, 12));
        self::assertNotSame($revision, ReceiptAllocation::sourceRevision($row, '2026-12-27', 2500, 14));
    }

    public function testReceiptSnapshotRequiresCompleteLockedHistoryWithoutChangingRevision(): void
    {
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->method('__get')->with('transDepth')->willReturn(1);
        $db->method('transStatus')->willReturn(true);
        $db->method('prefixTable')->willReturnArgument(0);
        $db->method('escapeIdentifiers')->willReturnArgument(0);
        $mode = 'available';
        $db->method('tableExists')->willReturnCallback(static function ($table) use (&$mode) {
            return $table === ReceiptAllocation::TABLE && $mode !== 'missing';
        });
        $db->method('table')->with(ReceiptAllocation::TABLE)->willReturnCallback(function () {
            $builder = $this->createMock(\CodeIgniter\Database\BaseBuilder::class);
            $id = null;
            $builder->method('where')->willReturnCallback(static function ($field, $value) use (&$id, $builder) {
                if ($field === 'clinic_id') self::assertSame(7, $value);
                else {
                    self::assertSame('receipt_id', $field);
                    $id = $value;
                }
                return $builder;
            });
            $builder->method('orWhere')->willReturnCallback(static function ($field, $value) use (&$id, $builder) {
                self::assertSame(['invoice_id',$id], [$field,$value]);
                return $builder;
            });
            foreach (['groupStart','groupEnd','orderBy'] as $method) $builder->method($method)->willReturnSelf();
            $builder->method('getCompiledSelect')->willReturnCallback(static function () use (&$id) { return "history $id"; });
            return $builder;
        });
        $links = [['id'=>31, 'receipt_id'=>12, 'amount_base'=>'25.00']];
        $locked = [];
        $db->method('query')->willReturnCallback(function ($sql, $binds = null) use (&$locked, &$mode, $links) {
            self::assertStringEndsWith(' FOR UPDATE', $sql);
            $result = $this->createStub(\CodeIgniter\Database\BaseResult::class);
            if (str_starts_with($sql, 'history ')) {
                self::assertSame([11,12], $locked);
                self::assertContains($sql, ['history 11 FOR UPDATE', 'history 12 FOR UPDATE']);
                if ($mode === 'failed' && $sql === 'history 12 FOR UPDATE') throw new \RuntimeException('History read failed');
                $result->method('getResultArray')->willReturn($sql === 'history 11 FOR UPDATE' ? [] : $links);
            } elseif (str_contains($sql, 'FROM finances ')) {
                self::assertSame(7, $binds[0]);
                $locked[] = $binds[1];
                $result->method('getRowArray')->willReturn(['id'=>$binds[1], 'clinic_id'=>7]);
            } else {
                self::assertMatchesRegularExpression('/FROM (finance_payments|provider_payouts) /', $sql);
                $result->method('getResultArray')->willReturn([]);
            }
            return $result;
        });
        $service = new \App\Services\FinanceSettlementRequestService($db);
        (new \ReflectionProperty($service, 'schemaChecked'))->setValue($service, true);
        helper('settings');
        $settings = $this->createStub(\App\Services\SettingsService::class);
        $settings->method('get')->willReturn('ILS');
        \Config\Services::injectMock('settings', $settings);
        try {
            $snapshot = $service->receiptSnapshot(7, [12,11]);
            $read = new \ReflectionMethod(ReceiptAllocation::class, 'lockedHistory');
            self::assertSame([], $read->invoke(null, $snapshot, 11));
            self::assertSame($links, $read->invoke(null, $snapshot, 12));
            self::assertSame([], $snapshot['state'][0]['corrections']);
            self::assertSame(['receipt_links'=>$links], $snapshot['state'][1]['corrections']);
            self::assertSame(hash('sha256', json_encode(['state'=>$snapshot['state'],'base_currency'=>'ILS'], JSON_THROW_ON_ERROR)),
                $snapshot['revision']);
            unset($snapshot['entries'][11]['corrections']['receipt_links']);
            try {
                $read->invoke(null, $snapshot, 11);
                self::fail('Unread history treated as empty');
            } catch (\App\Services\FinanceSettlementConflict $error) {
                self::assertSame('RECEIPT_RESTRICTED', $error->reason);
            }
            foreach (['missing','failed'] as $mode) {
                $locked = [];
                try {
                    $service->receiptSnapshot(7, [12,11]);
                    self::fail('Incomplete snapshot returned');
                } catch (\App\Services\FinanceSettlementConflict $error) {
                    self::assertSame('missing', $mode);
                    self::assertSame('RECEIPT_LINKS_SCHEMA_REQUIRED', $error->reason);
                } catch (\RuntimeException $error) {
                    self::assertSame('failed', $mode);
                    self::assertSame('History read failed', $error->getMessage());
                }
            }
        } finally {
            \Config\Services::resetSingle('settings');
        }
    }

    public function testClassificationTermsHashDetectsMaterialChangesAndAllowsNotesOnly(): void
    {
        $base = [
            'clinic_id' => 1,
            'patient_id' => 10,
            'examination_id' => null,
            'source_entity_type' => null,
            'source_entity_id' => null,
            'transaction_type' => 'payment',
            'payment_status' => 'paid',
            'currency' => 'ILS',
            'exchange_rate' => '1.000000',
            'amount' => '200.00',
            'amount_original' => '200.00',
            'total_amount' => '200.00',
            'amount_paid' => '200.00',
            'balance_due' => '0.00',
            'discount_amount' => '0.00',
            'tax_percentage' => '0.00',
            'tax_amount' => '0.00',
            'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash',
            'paid_date' => '2026-12-21',
            'transaction_date' => '2026-12-21',
            'notes' => 'Original note',
            'description' => 'Receipt',
        ];

        // Safe metadata & equivalent formatting changes do NOT alter classified terms.
        foreach ([
            'notes only' => ['notes' => 'Updated note'],
            'description only' => ['description' => 'Updated desc'],
            'service fields' => ['service_type' => 'treatment', 'service_details' => 'Crown'],
            'equivalent formatting' => [
                'patient_id' => '10',
                'examination_id' => '',
                'exchange_rate' => 1,
                'amount' => 200,
                'discount_amount' => '',
                'tax_percentage' => 0,
            ],
        ] as $label => $change) {
            self::assertFalse(ReceiptAllocation::changesClassifiedTerms($base, $change), "Should allow $label");
        }

        // Every ownership & financial term change MUST be detected.
        foreach ([
            'patient_id' => ['patient_id' => 11],
            'examination_id' => ['examination_id' => 42],
            'source_entity_type' => ['source_entity_type' => 'legacy'],
            'source_entity_id' => ['source_entity_id' => 9],
            'transaction_type' => ['transaction_type' => 'invoice'],
            'payment_status' => ['payment_status' => 'pending'],
            'currency' => ['currency' => 'USD'],
            'exchange_rate' => ['exchange_rate' => '3.700000'],
            'amount' => ['amount' => '201.00'],
            'amount_original' => ['amount_original' => '201.00'],
            'total_amount' => ['total_amount' => '201.00'],
            'amount_paid' => ['amount_paid' => '199.00'],
            'balance_due' => ['balance_due' => '1.00'],
            'discount_amount' => ['discount_amount' => '5.00'],
            'tax_percentage' => ['tax_percentage' => '17.00'],
            'tax_amount' => ['tax_amount' => '34.00'],
            'payment_method' => ['payment_method' => 'card'],
            'liquidity_account' => ['liquidity_account' => 'bank_main'],
            'paid_date' => ['paid_date' => '2026-12-20'],
            'transaction_date' => ['transaction_date' => '2026-12-20'],
        ] as $label => $change) {
            self::assertTrue(ReceiptAllocation::changesClassifiedTerms($base, $change), "Must block $label change");
        }
    }

    public function testOneToOneReceiptRatePreservesVerifiedCurrencyAndCannotProveMissingUnits(): void
    {
        $history = [['clinic_id'=>7,'receipt_id'=>8,'void_payment_id'=>9,'operation'=>'void',
            'currency'=>'USD','amount_base'=>'50.00','business_date'=>'2026-12-25']];
        $payment = ['clinic_id'=>7,'finance_id'=>8,'id'=>9,'type'=>'void','currency'=>'USD',
            'amount'=>'50.00','amount_original'=>'50.00','exchange_rate'=>'1.000000','payment_date'=>'2026-12-25'];
        foreach (['USD'=>true, 'ILS'=>false, ''=>false] as $booked=>$valid) {
            self::assertSame($valid, ReceiptAllocation::verifyReceiptPayments(7,8,'USD',
                [['booked_unit'=>$booked] + $payment], $history));
        }
    }

    public function testDisplayHistoryScopesMultiLegNotesAndPrintHistoryNeverExposesNotes(): void
    {
        $linkRows = [
            ['id' => 101, 'clinic_id' => 1, 'receipt_id' => 50, 'invoice_id' => 11, 'actor_id' => 9, 'operation' => 'apply', 'amount_base' => '60.00', 'currency' => 'ILS', 'reason' => 'Split apply', 'business_date' => '2026-12-22'],
            ['id' => 102, 'clinic_id' => 1, 'receipt_id' => 50, 'invoice_id' => 12, 'actor_id' => 9, 'operation' => 'apply', 'amount_base' => '40.00', 'currency' => 'ILS', 'reason' => 'Split apply', 'business_date' => '2026-12-22'],
            ['id' => 201, 'clinic_id' => 1, 'receipt_id' => 50, 'invoice_id' => 11, 'actor_id' => 9, 'operation' => 'move', 'amount_base' => '-20.00', 'currency' => 'ILS', 'reason' => 'Move between', 'business_date' => '2026-12-22'],
            ['id' => 202, 'clinic_id' => 1, 'receipt_id' => 50, 'invoice_id' => 12, 'actor_id' => 9, 'operation' => 'move', 'amount_base' => '20.00', 'currency' => 'ILS', 'reason' => 'Move between', 'business_date' => '2026-12-22'],
            ['id' => 301, 'clinic_id' => 1, 'receipt_id' => 51, 'invoice_id' => 11, 'actor_id' => 9, 'operation' => 'move', 'amount_base' => '-10.00', 'currency' => 'ILS', 'reason' => 'Legacy move', 'business_date' => '2026-12-22'],
            ['id' => 302, 'clinic_id' => 1, 'receipt_id' => 51, 'invoice_id' => 12, 'actor_id' => 9, 'operation' => 'move', 'amount_base' => '10.00', 'currency' => 'ILS', 'reason' => 'Legacy move', 'business_date' => '2026-12-22'],
            ['id' => 401, 'clinic_id' => 1, 'receipt_id' => 52, 'invoice_id' => 11, 'actor_id' => 9, 'operation' => 'release', 'amount_base' => '-15.00', 'currency' => 'ILS', 'reason' => 'Voided receipt', 'business_date' => '2026-12-22'],
        ];
        $linkRows[] = ['id'=>501,'receipt_id'=>53] + $linkRows[0];
        $logRows = [
            ['entity_id'=>53, 'action'=>'create', 'description'=>'receipt_replacement',
                'metadata'=>json_encode(['source_finance_id'=>52,'replacement_id'=>53,'link_ids'=>[501],'note'=>'Retained'])],
            ['entity_id'=>53, 'action'=>'create', 'description'=>'receipt_replacement',
                'metadata'=>json_encode(['source_finance_id'=>52,'replacement_id'=>54,'link_ids'=>[501],'note'=>'Wrong receipt'])],
            ['entity_id' => 50, 'action' => 'receipt_apply', 'metadata' => json_encode(['source_finance_id' => 50, 'link_id' => 102, 'link_ids' => [101, 102], 'note' => 'Split note'])],
            ['entity_id' => 50, 'action' => 'receipt_move', 'metadata' => json_encode(['source_finance_id' => 50, 'link_id' => 202, 'link_ids' => [201, 202], 'note' => 'Move note'])],
            // Legacy entry with link_id only: applies to 302 only, never guessed onto 301.
            ['entity_id' => 51, 'action' => 'receipt_move', 'metadata' => json_encode(['source_finance_id' => 51, 'link_id' => 302, 'note' => 'Legacy leg 2 note'])],
            // Spoofed cross-receipt / wrong-source / wrong-action log entries MUST be ignored.
            ['entity_id' => 50, 'action' => 'receipt_move', 'metadata' => json_encode(['source_finance_id' => 50, 'link_ids' => [301], 'note' => 'Wrong receipt spoof'])],
            ['entity_id' => 51, 'action' => 'receipt_move', 'metadata' => json_encode(['source_finance_id' => 999, 'link_ids' => [301], 'note' => 'Wrong source_finance_id spoof'])],
            ['entity_id' => 51, 'action' => 'receipt_apply', 'metadata' => json_encode(['source_finance_id' => 51, 'link_ids' => [301], 'note' => 'Wrong action spoof'])],
            // Void releasing invoice 11 link 401.
            ['entity_id' => 52, 'action' => 'void', 'metadata' => json_encode(['source_finance_id' => 52, 'link_id' => 402, 'link_ids' => [401, 402], 'note' => 'Void release note'])],
        ];
        $db = $this->stubReceiptDb($linkRows, $logRows);

        $inv11 = array_column(ReceiptAllocation::displayHistory($db, 1, 11), 'note', 'id');
        $inv12 = array_column(ReceiptAllocation::displayHistory($db, 1, 12), 'note', 'id');
        self::assertSame('Split note', $inv11[101]);
        self::assertSame('Split note', $inv12[102]);
        self::assertSame('Move note', $inv11[201]);
        self::assertSame('Move note', $inv12[202]);
        self::assertNull($inv11[301]);
        self::assertSame('Legacy leg 2 note', $inv12[302]);
        self::assertSame('Void release note', $inv11[401]);
        self::assertSame('Retained', $inv11[501]);

        foreach (ReceiptAllocation::printHistory($db, 1, 11) as $printed) {
            self::assertArrayNotHasKey('note', $printed);
            self::assertArrayNotHasKey('reason', $printed);
            self::assertArrayNotHasKey('actor_name', $printed);
        }
    }

    /** Minimal offline BaseConnection stub for receipt history and classification checks. */
    private function stubReceiptDb(array $links, array $logs): \CodeIgniter\Database\BaseConnection
    {
        $finances = [
            ['id' => 11, 'transaction_id' => 'INV-11'],
            ['id' => 12, 'transaction_id' => 'INV-12'],
            ['id' => 50, 'transaction_id' => 'PAY-50'],
            ['id' => 51, 'transaction_id' => 'PAY-51'],
            ['id' => 52, 'transaction_id' => 'PAY-52'],
        ];
        $users = [['id' => 9, 'first_name' => 'Staff', 'last_name' => 'User']];

        $makeResult = static fn(array $rows): object => new class($rows) {
            public function __construct(private array $rows) {}
            public function getRowArray(): ?array { return $this->rows[0] ?? null; }
            public function getResultArray(): array { return $this->rows; }
        };
        $makeBuilder = static function (string $table) use ($links, $logs, $finances, $users, $makeResult): object {
            return new class($table, $links, $logs, $finances, $users, $makeResult) {
                private array $filters = [];
                public function __construct(
                    private string $table,
                    private array $links,
                    private array $logs,
                    private array $finances,
                    private array $users,
                    private \Closure $makeResult,
                ) {}
                public function select(...$args): self { return $this; }
                public function where($key, $val = null): self {
                    if (is_array($key)) {
                        foreach ($key as $k => $v) $this->filters[$k] = $v;
                    } elseif ($val !== null) {
                        $this->filters[$key] = $val;
                    }
                    return $this;
                }
                public function whereIn(string $key, array $vals): self { $this->filters['in:' . $key] = $vals; return $this; }
                public function groupStart(): self { return $this; }
                public function orWhere($key, $val = null): self { $this->filters['or:' . $key] = $val; return $this; }
                public function groupEnd(): self { return $this; }
                public function limit(int $limit): self { return $this; }
                public function orderBy(...$args): self { return $this; }
                public function getCompiledSelect(): string {
                    return json_encode(['table' => $this->table, 'filters' => $this->filters], JSON_THROW_ON_ERROR);
                }
                public function get(): object {
                    $rows = match ($this->table) {
                        'finances' => array_values(array_filter($this->finances, fn(array $r): bool => in_array($r['id'], $this->filters['in:id'] ?? [], true))),
                        'users' => array_values(array_filter($this->users, fn(array $r): bool => in_array($r['id'], $this->filters['in:id'] ?? [], true))),
                        'activity_logs' => array_values(array_filter($this->logs, fn(array $r): bool =>
                            in_array($r['entity_id'], $this->filters['in:entity_id'] ?? [], true)
                            && in_array($r['action'], $this->filters['in:action'] ?? [], true))),
                        default => [],
                    };
                    return ($this->makeResult)($rows);
                }
            };
        };

        $db = $this->getMockBuilder(\CodeIgniter\Database\BaseConnection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['tableExists', 'table', 'query', 'initialize', '_escapeString', 'connect', 'reconnect', 'setDatabase', 'getVersion', 'getFieldNames', 'getIndexData', 'getForeignKeyData', '_fieldData', '_indexData', '_foreignKeyData', '_listTables', '_listColumns', 'affectedRows', 'insertID', 'error', 'escapeIdentifiers', '_close', 'execute', '_transBegin', '_transCommit', '_transRollback'])
            ->getMock();
        $db->method('tableExists')->willReturnCallback(static fn(string $t): bool => $t === ReceiptAllocation::TABLE);
        $db->method('table')->willReturnCallback(static fn(string $t): object => $makeBuilder($t));
        $db->method('query')->willReturnCallback(static function (string $sql) use ($links, $logs, $makeResult): object {
            $spec = json_decode($sql, true, flags: JSON_THROW_ON_ERROR);
            $f = $spec['filters'];
            if ($spec['table'] === 'activity_logs') {
                return $makeResult(array_values(array_filter($logs, static fn(array $row): bool =>
                    $row['clinic_id'] === $f['clinic_id'] && $row['entity_id'] === $f['entity_id']
                    && $row['action'] === $f['action'])));
            }
            $rows = array_values(array_filter($links, static fn(array $r): bool =>
                $r['clinic_id'] === ($f['clinic_id'] ?? null)
                && ($r['receipt_id'] === ($f['receipt_id'] ?? null) || $r['invoice_id'] === ($f['or:invoice_id'] ?? null))));
            return $makeResult($rows);
        });
        return $db;
    }

    public function testR8ApiRefundBilingualErrorsAndUncertainCompletionGuidance(): void
    {
        $en = require dirname(__DIR__, 2) . '/app/Language/en/ReceiptLink.php';
        $ar = require dirname(__DIR__, 2) . '/app/Language/ar/ReceiptLink.php';
        foreach (['refundAuthRequired', 'refundForbidden', 'refundNotFoundVerify', 'refundServerError'] as $key) {
            self::assertArrayHasKey($key, $en, "Missing EN ReceiptLink.$key");
            self::assertArrayHasKey($key, $ar, "Missing AR ReceiptLink.$key");
            self::assertNotSame('', trim((string) $en[$key]));
            self::assertNotSame('', trim((string) $ar[$key]));
            foreach ([(string) $en[$key], (string) $ar[$key]] as $text) {
                self::assertDoesNotMatchRegularExpression('/finance_receipt_links|finance_payments|SHOW CREATE|SELECT |migration|CHECK \(/i', $text);
            }
        }
        // Verify new EN/AR keys exist, are non-empty, plain-text, and guide retry verification.
        self::assertSame('Authentication required.', $en['refundAuthRequired']);
        self::assertNotSame($en['refundAuthRequired'], $ar['refundAuthRequired']);
        self::assertNotSame($en['refundForbidden'], $ar['refundForbidden']);
        self::assertStringContainsString('before trying again', strtolower($en['refundNotFoundVerify']));
        self::assertStringContainsString('قبل المحاولة مرة أخرى', $ar['refundNotFoundVerify']);
        self::assertStringContainsString('before attempting another refund', strtolower($en['refundServerError']));
        self::assertStringContainsString('قبل محاولة استرداد آخر', $ar['refundServerError']);

        $makeDb = function (bool $grantPermission, bool $throwSecret, bool $failTransBegin, bool $tableExists = true): object {
            $db = $this->getMockBuilder(\CodeIgniter\Database\BaseConnection::class)
                ->disableOriginalConstructor()
                ->onlyMethods([
                    'tableExists', 'table', 'query', 'initialize', '_escapeString', 'connect', 'reconnect',
                    'setDatabase', 'getVersion', 'getFieldNames', 'getIndexData', 'getForeignKeyData',
                    '_fieldData', '_indexData', '_foreignKeyData', '_listTables', '_listColumns',
                    'affectedRows', 'insertID', 'error', 'escapeIdentifiers', '_close', 'execute',
                    '_transBegin', '_transCommit', '_transRollback', 'transBegin',
                ])
                ->getMock();
            (new \ReflectionProperty(\CodeIgniter\Database\BaseConnection::class, 'transDepth'))->setValue($db, 0);
            $makeQueryBuilder = static fn(?array $row, bool $hasRow = false): object => new class($row, $hasRow) {
                public function __construct(private ?array $row, private bool $hasRow) {}
                public function __call(string $name, array $args): self { return $this; }
                public function get($limit = null): object {
                    return new class($this->row) {
                        public function __construct(private ?array $row) {}
                        public function getRow(): ?object { return $this->row === null ? null : (object) $this->row; }
                        public function getRowArray(): ?array { return $this->row; }
                        public function getResultArray(): array { return $this->row === null ? [] : [$this->row]; }
                    };
                }
                public function countAllResults(): int { return $this->hasRow ? 1 : 0; }
            };
            $emptyBuilder = $makeQueryBuilder(null);
            $db->method('table')->willReturnCallback(static fn(string $table): object => match (true) {
                $grantPermission && $table === 'clinic_users cu' => $makeQueryBuilder([
                    'role_id' => 9, 'user_active' => 1, 'clinic_status' => 'active',
                    'validated_role_id' => 9, 'role_active' => 1, 'role_slug' => 'owner', 'role_clinic_id' => 7,
                ], true),
                $grantPermission && $table === 'roles' => $makeQueryBuilder(['id' => 9, 'clinic_id' => 7, 'is_active' => 1, 'slug' => 'owner'], true),
                $grantPermission && $table === 'role_permissions rp' => $makeQueryBuilder(['granted' => 1], true),
                default => $emptyBuilder,
            });
            $db->method('tableExists')->willReturnCallback(static function (string $table) use ($throwSecret, $tableExists): bool {
                // This fixture supplies primary-role grants. The switch describes the receipt ledger only.
                if ($table === 'clinic_membership_roles') return false;
                if ($throwSecret) {
                    throw new \RuntimeException('SENTINEL_DB_SECRET');
                }
                return $tableExists;
            });
            $db->method('getFieldNames')->willReturn(['currency', 'amount_original', 'exchange_rate']);
            $db->method('escapeIdentifiers')->willReturnCallback(static fn(string $id): string => $id);
            $db->method('query')->willReturnCallback(static function (string $sql): object {
                $row = stripos($sql, 'SHOW CREATE TABLE') === 0 ? [
                    'Create Table' => "CREATE TABLE `finance_receipt_links` ("
                        . "`id` int NOT NULL, "
                        . "`operation` enum('apply','move','release','refund','void') NOT NULL, "
                        . "`amount_base` decimal(12,2) NOT NULL, "
                        . "`leg` int NOT NULL, "
                        . "`void_payment_id` int DEFAULT NULL, "
                        . "`receipt_id` int NOT NULL, "
                        . "`invoice_id` int DEFAULT NULL, "
                        . "UNIQUE KEY `uq_receipt_leg` (`clinic_id`,`request_key`,`leg`), "
                        . "UNIQUE KEY `receipt_void` (`clinic_id`,`void_payment_id`), "
                        . "CHECK ((`operation` IN ('void','refund')) = (`void_payment_id` IS NOT NULL)), "
                        . "CHECK (`invoice_id` IS NULL OR `invoice_id` <> `receipt_id`), "
                        . "CHECK (`leg` >= 1 AND `amount_base` <> 0), "
                        . "CHECK (((`operation` IN ('void','refund') AND `invoice_id` IS NULL AND `amount_base` > 0) "
                        . "OR (`operation` = 'apply' AND `invoice_id` IS NOT NULL AND `amount_base` > 0) "
                        . "OR (`operation` = 'release' AND `invoice_id` IS NOT NULL AND `amount_base` < 0) "
                        . "OR (`operation` = 'move' AND `invoice_id` IS NOT NULL AND `leg` IN (1,2) AND ((`leg` = 1 AND `amount_base` < 0) OR (`leg` = 2 AND `amount_base` > 0)))))"
                        . ") ENGINE=InnoDB",
                ] : null;
                return new class($row) {
                    public function __construct(private ?array $row) {}
                    public function getRowArray(): ?array { return $this->row; }
                    public function getResultArray(): array { return []; }
                };
            });
            $db->method('transBegin')->willReturn(!$failTransBegin);
            return $db;
        };

        $invoke = static function (array $payload, ?string $acceptLang, ?int $actorId, object $db): array {
            \Config\Services::resetSingle('negotiator');
            $request = \Config\Services::incomingrequest(null, false);
            $request->setMethod('post');
            $request->setHeader('Content-Type', 'application/json');
            if ($acceptLang !== null) {
                $request->setHeader('Accept-Language', $acceptLang);
            }
            $request->setBody(json_encode($payload, JSON_THROW_ON_ERROR));

            $controller = new \App\Controllers\Api\Finance();
            $controller->initController($request, \Config\Services::response(null, false), \Config\Services::logger());
            (new \ReflectionProperty($controller, 'model'))->setValue($controller, new class($db) {
                public function __construct(public object $db) {}
            });

            \App\Libraries\ApiRuntimeContext::clear();
            \App\Libraries\ApiRuntimeContext::setClinicId(7);
            if ($actorId !== null) {
                \App\Libraries\ApiRuntimeContext::setUserId($actorId);
            }
            try {
                $res = $controller->create();
                return [$res->getStatusCode(), json_decode($res->getBody(), true, flags: JSON_THROW_ON_ERROR), $res->getBody()];
            } finally {
                \App\Libraries\ApiRuntimeContext::clear();
            }
        };

        $validPayload = [
            'transaction_type' => 'refund',
            'source_receipt_id' => 50,
            'patient_id' => 11,
            'amount' => '10.00',
            'reason' => 'Returning overpayment',
            'request_key' => '0123456789abcdef0123456789abcdef',
            'payment_method' => 'cash',
        ];
        $locales = [
            ['header' => 'en', 'expected' => 'en'],
            ['header' => 'ar', 'expected' => 'ar'],
            ['header' => 'ar-SA,en;q=0.5', 'expected' => 'ar'],
            ['header' => 'fr-FR', 'expected' => 'en'],
            ['header' => null, 'expected' => 'en'],
        ];

        $denyDb = $makeDb(false, false, false, true);
        $grantDb = $makeDb(true, false, false, true);
        $grantNoTableDb = $makeDb(true, false, false, false);
        $grantThrowDb = $makeDb(true, true, false, true);
        $grantDomainDb = $makeDb(true, false, true, true);

        $checkoutConfig = config('FinanceCheckout');
        $originalEnabled = $checkoutConfig->receiptLinksEnabled;
        try {
            foreach ($locales as $case) {
                $loc = $case['expected'];
                $hdr = $case['header'];

                // Default-OFF (table present): 400 guidance reports paused refunds.
                $checkoutConfig->receiptLinksEnabled = false;
                $pausedMsg = lang('ReceiptLink.refundPaused', [], $loc);
                [$status, $json] = $invoke(['transaction_type' => 'refund'], $hdr, 12, $denyDb);
                self::assertSame(400, $status);
                self::assertSame('refund_receipt_required', $json['error']['code'] ?? null);
                self::assertSame($pausedMsg, $json['error']['message'] ?? null);
                self::assertSame($pausedMsg, $json['messages']['transaction_type'] ?? null);

                [$status, $json] = $invoke(['transaction_type' => 'refund', 'source_receipt_id' => 50], $hdr, 12, $grantDb);
                self::assertSame(400, $status);
                self::assertSame('refund_proof_incomplete', $json['error']['code'] ?? null);
                self::assertSame($pausedMsg, $json['error']['message'] ?? null);
                self::assertSame($pausedMsg, $json['messages']['receipt'] ?? null);

                // Enabled with ledger table absent: 400 guidance still reports paused/unavailable.
                $checkoutConfig->receiptLinksEnabled = true;
                [$status, $json] = $invoke(['transaction_type' => 'refund'], $hdr, 12, $grantNoTableDb);
                self::assertSame(400, $status);
                self::assertSame('refund_receipt_required', $json['error']['code'] ?? null);
                self::assertSame($pausedMsg, $json['error']['message'] ?? null);
                self::assertSame($pausedMsg, $json['messages']['transaction_type'] ?? null);

                [$status, $json] = $invoke(['transaction_type' => 'refund', 'source_receipt_id' => 50], $hdr, 12, $grantNoTableDb);
                self::assertSame(400, $status);
                self::assertSame('refund_proof_incomplete', $json['error']['code'] ?? null);
                self::assertSame($pausedMsg, $json['error']['message'] ?? null);
                self::assertSame($pausedMsg, $json['messages']['receipt'] ?? null);

                // Enabled with ledger table present: 400 guidance points to receipt/invoice correction flow.
                [$status, $json] = $invoke(['transaction_type' => 'refund'], $hdr, 12, $denyDb);
                $msg = lang('ReceiptLink.linkRefund', [], $loc);
                self::assertSame(400, $status);
                self::assertSame('refund_receipt_required', $json['error']['code'] ?? null);
                self::assertSame($msg, $json['error']['message'] ?? null);
                self::assertSame($msg, $json['messages']['transaction_type'] ?? null);

                // 401 unauthenticated (after locale negotiation inside refund branch)
                [$status, $json] = $invoke($validPayload, $hdr, null, $denyDb);
                $msg = lang('ReceiptLink.refundAuthRequired', [], $loc);
                self::assertSame(401, $status);
                self::assertSame([
                    'status' => 401,
                    'error' => ['code' => 'unauthenticated', 'message' => $msg, 'details' => []],
                    'messages' => ['receipt' => $msg],
                ], $json);

                // 403 forbidden
                [$status, $json] = $invoke($validPayload, $hdr, 12, $denyDb);
                $msg = lang('ReceiptLink.refundForbidden', [], $loc);
                self::assertSame(403, $status);
                self::assertSame([
                    'status' => 403,
                    'error' => ['code' => 'forbidden', 'message' => $msg, 'details' => []],
                    'messages' => ['receipt' => $msg],
                ], $json);

                // 400 refund_proof_incomplete (enabled + table present)
                [$status, $json] = $invoke(['transaction_type' => 'refund', 'source_receipt_id' => 50], $hdr, 12, $grantDb);
                $msg = lang('ReceiptLink.linkRefund', [], $loc);
                self::assertSame(400, $status);
                self::assertSame('refund_proof_incomplete', $json['error']['code'] ?? null);
                self::assertSame($msg, $json['error']['message'] ?? null);
                self::assertSame($msg, $json['messages']['receipt'] ?? null);

                // 409 receipt_classification_required (FinanceSettlementConflict)
                [$status, $json] = $invoke(['classification' => 'patient_advance'] + $validPayload, $hdr, 12, $grantThrowDb);
                $msg = lang('ReceiptLink.classifyNeeded', [], $loc);
                self::assertSame(409, $status);
                self::assertSame('receipt_classification_required', $json['error']['code'] ?? null);
                self::assertSame($msg, $json['error']['message'] ?? null);
                self::assertSame($msg, $json['messages']['receipt'] ?? null);

                // 409 receipt_refund_rejected (DomainException)
                [$status, $json] = $invoke($validPayload, $hdr, 12, $grantDomainDb);
                $msg = lang('ReceiptLink.locked', [], $loc);
                self::assertSame(409, $status);
                self::assertSame([
                    'status' => 409,
                    'error' => ['code' => 'receipt_refund_rejected', 'message' => $msg, 'details' => []],
                    'messages' => ['receipt' => $msg],
                ], $json);

                // 500 via CI4 ResponseTrait::failServerError() — exact pre-change shape, no secret leak
                [$status, $json, $raw] = $invoke($validPayload, $hdr, 12, $grantThrowDb);
                $msg = lang('ReceiptLink.refundServerError', [], $loc);
                self::assertSame(500, $status);
                self::assertSame([
                    'status' => 500,
                    'error' => 500,
                    'messages' => ['error' => $msg],
                ], $json);
                self::assertStringNotContainsString('SENTINEL_DB_SECRET', $raw);
            }
        } finally {
            $checkoutConfig->receiptLinksEnabled = $originalEnabled;
        }
    }

    public function testR12AnnotateChoicesMirrorsDestinationRulesAndBatchesQueries(): void
    {
        $makeResult = static fn(array $rows): object => new class($rows) {
            public function __construct(private array $rows) {}
            public function getResultArray(): array { return $this->rows; }
            public function getRowArray(): ?array { return $this->rows[0] ?? null; }
        };

        $makeDb = function (array $fixtures) use ($makeResult): array {
            $queries = new \ArrayObject();
            $tablesPresent = $fixtures['tables'] ?? [
                'provider_payouts',
                'invoice_corrections',
                'invoice_credit_applications',
                'finance_receipt_links',
            ];
            $tableData = $fixtures['data'] ?? [];

            $makeBuilder = function (string $table) use ($queries, $tableData, $makeResult): object {
                return new class($table, $queries, $tableData, $makeResult) {
                    private array $where = [];
                    private array $whereIn = [];
                    private array $orWhereIn = [];
                    private bool $inGroup = false;
                    public function __construct(
                        private string $table,
                        private \ArrayObject $queries,
                        private array $tableData,
                        private \Closure $makeResult,
                    ) {}
                    public function select(string $cols): self { return $this; }
                    public function distinct(bool $val = true): self { return $this; }
                    public function where(string|array $key, mixed $val = null): self {
                        if (is_array($key)) {
                            foreach ($key as $k => $v) $this->where[$k] = $v;
                        } else {
                            $this->where[$key] = $val;
                        }
                        return $this;
                    }
                    public function whereIn(string $col, array $vals): self {
                        $this->whereIn[$col] = $vals;
                        return $this;
                    }
                    public function orWhereIn(string $col, array $vals): self {
                        $this->orWhereIn[$col] = $vals;
                        return $this;
                    }
                    public function groupStart(): self { $this->inGroup = true; return $this; }
                    public function groupEnd(): self { $this->inGroup = false; return $this; }
                    public function get(): object {
                        $this->queries[] = ['table' => $this->table, 'where' => $this->where, 'whereIn' => $this->whereIn, 'orWhereIn' => $this->orWhereIn];
                        $rows = $this->tableData[$this->table] ?? [];
                        $filtered = array_values(array_filter($rows, function (array $row): bool {
                            foreach ($this->where as $k => $v) {
                                if (($row[$k] ?? null) != $v) return false;
                            }
                            if ($this->orWhereIn) {
                                $groupHit = false;
                                foreach ($this->whereIn as $k => $vals) {
                                    if (in_array($row[$k] ?? null, $vals, false)) $groupHit = true;
                                }
                                foreach ($this->orWhereIn as $k => $vals) {
                                    if (in_array($row[$k] ?? null, $vals, false)) $groupHit = true;
                                }
                                if (!$groupHit) return false;
                            } else {
                                foreach ($this->whereIn as $k => $vals) {
                                    if (!in_array($row[$k] ?? null, $vals, false)) return false;
                                }
                            }
                            return true;
                        }));
                        return ($this->makeResult)($filtered);
                    }
                };
            };

            $db = $this->getMockBuilder(\CodeIgniter\Database\BaseConnection::class)
                ->disableOriginalConstructor()
                ->onlyMethods([
                    'tableExists', 'fieldExists', 'table', 'query', 'initialize', '_escapeString',
                    'connect', 'reconnect', 'setDatabase', 'getVersion', 'getFieldNames', 'getIndexData',
                    'getForeignKeyData', '_fieldData', '_indexData', '_foreignKeyData', '_listTables',
                    '_listColumns', 'affectedRows', 'insertID', 'error', 'escapeIdentifiers', '_close',
                    'execute', '_transBegin', '_transCommit', '_transRollback',
                ])
                ->getMock();
            $db->method('tableExists')->willReturnCallback(static fn(string $t): bool => in_array($t, $tablesPresent, true));
            $db->method('fieldExists')->willReturn(true);
            $db->method('escapeIdentifiers')->willReturnCallback(static fn(string $id): string => $id);
            $db->method('table')->willReturnCallback(static fn(string $t): object => $makeBuilder($t));
            $db->method('query')->willReturnCallback(static function (string $sql) use ($queries, $tableData, $makeResult): object {
                $queries[] = ['sql' => $sql];
                return ($makeResult)($tableData['__projection'] ?? []);
            });
            return [$db, $queries];
        };

        $today = '2026-12-22';
        $emptyChoices = ['rows' => [], 'count' => 0, 'page' => 1, 'pages' => 1, 'total' => '0.00', 'currency' => 'ILS', 'uncertain' => false, 'incompatible' => false];
        [$emptyDb, $emptyQueries] = $makeDb([]);
        self::assertSame($emptyChoices, (new ReceiptAllocation($emptyDb))->annotateChoices(7, 11, 'ILS', $today, $emptyChoices));
        self::assertCount(0, $emptyQueries, 'Empty choice list must perform zero queries.');

        // Fail closed on invalid context without querying.
        $baseChoices = [
            'rows' => [
                ['id' => 101, 'number' => 'INV-101', 'date' => '2026-12-10', 'due' => '150.00'],
            ],
            'count' => 1, 'page' => 1, 'pages' => 1, 'total' => '150.00', 'currency' => 'ILS', 'uncertain' => false, 'incompatible' => false,
        ];
        foreach ([[0, 11, 'ILS', $today], [7, 0, 'ILS', $today], [7, 11, 'bad', $today], [7, 11, 'ILS', '2026-13-01']] as [$c, $p, $u, $d]) {
            [$badDb, $badQueries] = $makeDb([]);
            $res = (new ReceiptAllocation($badDb))->annotateChoices($c, $p, $u, $d, $baseChoices);
            self::assertFalse($res['rows'][0]['eligible']);
            self::assertSame('destRestricted', $res['rows'][0]['ineligible_reason']);
            self::assertCount(0, $badQueries);
        }

        // Full matrix mirroring ReceiptAllocation::execute() destination checks.
        $matrixIds = [101, 102, 103, 104, 105, 106, 107, 108, 109, 110, 111, 112];
        $makeFin = static fn(int $id, array $over = []): array => $over + [
            'id' => $id, 'clinic_id' => 7, 'patient_id' => 11, 'transaction_type' => 'invoice',
            'payment_status' => 'pending', 'currency' => 'ILS', 'transaction_date' => '2026-12-10',
            'total_amount' => '150.00', 'amount' => '150.00', 'discount_amount' => '0.00',
            'tax_amount' => '0.00', 'amount_paid' => '0.00', 'balance_due' => '150.00',
            'created_at' => '2026-12-10 10:00:00',
        ];
        $makeProj = static fn(int $id, array $over = []): array => $over + [
            'id' => $id, 'patient_id' => 11, 'currency' => 'ILS', 'invalid' => 0, 'payment_count' => 0, 'all_payment_count' => 0,
            'cached_paid' => '0.00', 'cached_balance' => '150.00', 'gross' => '150.00',
            'remaining' => '150.00', 'patient_credit' => '0.00', 'ledger_settled' => '0.00',
            'payment_status' => 'pending',
        ];
        [$matrixDb, $matrixQueries] = $makeDb([
            'data' => [
                'settings' => [['clinic_id' => 7, 'setting_key' => 'currency', 'setting_value' => 'ILS', 'updated_at' => '2026-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00']],
                'finances' => [
                    $makeFin(101), // eligible
                    $makeFin(102), // provider_payouts
                    $makeFin(103), // invoice_corrections
                    $makeFin(104), // invoice_credit_applications (source)
                    $makeFin(105), // invoice_credit_applications (target)
                    $makeFin(106, ['transaction_date' => '2026-12-23']), // future date
                    $makeFin(107, ['transaction_date' => null]), // missing date
                    $makeFin(108, ['currency' => 'USD']), // currency mismatch
                    $makeFin(109, ['created_at' => '2025-12-01 00:00:00']), // booking currency unverified (before setting)
                    $makeFin(110, ['patient_id' => 99]), // wrong patient
                    $makeFin(111, ['balance_due' => '140.00']), // stale balance_due mismatch vs projection
                    // 112 intentionally omitted from finances -> missing row fails closed
                ],
                'provider_payouts' => [
                    ['clinic_id' => 7, 'finance_id' => 102],
                    ['clinic_id' => 99, 'finance_id' => 101], // foreign clinic must NOT block clinic 7
                ],
                'invoice_corrections' => [
                    ['clinic_id' => 7, 'finance_id' => 103],
                    ['clinic_id' => 99, 'finance_id' => 101], // foreign clinic must NOT block clinic 7
                ],
                'invoice_credit_applications' => [
                    ['clinic_id' => 7, 'source_finance_id' => 104, 'target_finance_id' => 999],
                    ['clinic_id' => 7, 'source_finance_id' => 998, 'target_finance_id' => 105],
                ],
                'finance_payments' => [],
                'activity_logs' => [],
                '__projection' => array_map(static fn(int $id): array => $id === 111
                    ? $makeProj(111, ['cached_balance' => '140.00', 'remaining' => '150.00'])
                    : $makeProj($id), $matrixIds),
            ],
        ]);
        $choices = [
            'rows' => array_map(static fn(int $id): array => ['id' => $id, 'number' => "INV-$id", 'date' => '2026-12-10', 'due' => '150.00'], $matrixIds),
            'count' => 125, 'page' => 1, 'pages' => 2, 'total' => '1800.00', 'currency' => 'ILS', 'uncertain' => false, 'incompatible' => false,
        ];
        $annotated = (new ReceiptAllocation($matrixDb))->annotateChoices(7, 11, 'ILS', $today, $choices);
        self::assertSame(125, $annotated['count'], 'Keeps valid debt count intact.');
        self::assertSame(2, $annotated['pages'], 'Keeps pagination intact.');
        self::assertSame('1800.00', $annotated['total'], 'Keeps open total intact.');

        $byId = array_column($annotated['rows'], null, 'id');
        self::assertTrue($byId[101]['eligible']);
        self::assertNull($byId[101]['ineligible_reason']);
        self::assertFalse($byId[102]['eligible']);
        self::assertSame('destHasProviderPayout', $byId[102]['ineligible_reason']);
        self::assertFalse($byId[103]['eligible']);
        self::assertSame('destHasInvoiceCorrection', $byId[103]['ineligible_reason']);
        self::assertFalse($byId[104]['eligible']);
        self::assertSame('destHasInvoiceCorrection', $byId[104]['ineligible_reason']);
        self::assertFalse($byId[105]['eligible']);
        self::assertSame('destHasInvoiceCorrection', $byId[105]['ineligible_reason']);
        self::assertFalse($byId[106]['eligible']);
        self::assertSame('destFutureDate', $byId[106]['ineligible_reason']);
        self::assertFalse($byId[107]['eligible']);
        self::assertSame('destInvalidDate', $byId[107]['ineligible_reason']);
        self::assertFalse($byId[108]['eligible']);
        self::assertSame('destCurrencyUnverified', $byId[108]['ineligible_reason']);
        self::assertFalse($byId[109]['eligible']);
        self::assertSame('destCurrencyUnverified', $byId[109]['ineligible_reason']);
        self::assertFalse($byId[110]['eligible']);
        self::assertSame('destRestricted', $byId[110]['ineligible_reason']);
        self::assertFalse($byId[111]['eligible']);
        self::assertSame('destRestricted', $byId[111]['ineligible_reason']);
        self::assertFalse($byId[112]['eligible']);
        self::assertSame('destRestricted', $byId[112]['ineligible_reason']);

        $assertReads = static function (int $projections) use ($matrixQueries): void {
            $reads = $matrixQueries->exchangeArray([]);
            self::assertCount(7 + $projections, $reads);
            self::assertCount($projections, array_column($reads, 'sql'));
            foreach ($reads as $q) {
                if (isset($q['table'])) {
                    self::assertSame(7, $q['where']['clinic_id'] ?? null, "Table {$q['table']} query must be clinic-scoped.");
                } else {
                    self::assertStringContainsString('f.clinic_id=7', $q['sql']);
                    self::assertStringContainsString('f.patient_id=11', $q['sql']);
                }
            }
        };
        $assertReads(1);

        // Reusing the patient projection skips SQL only. Destination restrictions still apply.
        $matrixDb->expects(self::never())->method('query');
        $positions = array_column(array_map($makeProj, $matrixIds), null, 'id');
        $positions[111]['cached_balance'] = '140.00';
        $service = new ReceiptAllocation($matrixDb);
        self::assertSame($annotated, $service->annotateChoices(7, 11, 'ILS', $today, $choices, $positions));
        $assertReads(0);
        foreach ([
            [], [101=>$makeProj(101, ['invalid'=>1, 'history_unknown'=>0])],
            [101=>$makeProj(101, ['patient_id'=>12])], [101=>$makeProj(101, ['currency'=>'USD'])],
            [101=>$makeProj(101, ['cached_paid'=>'1.00'])], [101=>$makeProj(101, ['gross'=>null])],
            [101=>$makeProj(101, ['remaining'=>'120.00', 'cached_balance'=>'120.00'])],
            [101=>$makeProj(101, ['payment_status'=>'cancelled'])],
        ] as $stale) {
            $result = $service->annotateChoices(7, 11, 'ILS', $today, ['rows'=>[['id'=>101]]], $stale);
            self::assertFalse($result['rows'][0]['eligible']);
            $assertReads(0);
        }
    }

    public function testRefundHelperCopyIsConciseAndPreservesSafetyContracts(): void
    {
        $en = require dirname(__DIR__, 2) . '/app/Language/en/ReceiptLink.php';
        $ar = require dirname(__DIR__, 2) . '/app/Language/ar/ReceiptLink.php';

        // New R12 keys exist in both locales with plain text (no SQL/schema terms).
        foreach ([
            'destHasProviderPayout', 'destHasInvoiceCorrection', 'destCurrencyUnverified',
            'destInvalidDate', 'destFutureDate', 'destRestricted',
            'destSomeUnavailable', 'destPageUnavailable', 'destDraftIneligible',
        ] as $key) {
            self::assertArrayHasKey($key, $en, "Missing EN ReceiptLink.$key");
            self::assertArrayHasKey($key, $ar, "Missing AR ReceiptLink.$key");
            self::assertNotSame('', trim($en[$key]));
            self::assertNotSame('', trim($ar[$key]));
            foreach ([$en[$key], $ar[$key]] as $text) {
                self::assertDoesNotMatchRegularExpression('/finance_receipt_links|finance_payments|provider_payouts|SHOW CREATE|SELECT |migration|CHECK \(/i', $text);
            }
        }

        // Concise length bounds on simplified EN/AR refund helper keys while retaining all meaning.
        $maxLengths = [
            'refundableTotalAcrossSources' => 42,
            'refundMultiSourceHint' => 90,
            'refundAmountHelp' => 45,
            'refundUnassignedLimitHelp' => 120,
            'refundChooseSourceHelp' => 90,
            'refundSelectedInvoiceLimitHelp' => 75,
            'refundDateFixed' => 75,
            'refundNotFoundVerify' => 95,
            'refundServerError' => 100,
        ];
        foreach ($maxLengths as $key => $maxLen) {
            self::assertLessThanOrEqual($maxLen, mb_strlen($en[$key]), "EN ReceiptLink.$key is too verbose: {$en[$key]}");
            self::assertLessThanOrEqual($maxLen, mb_strlen($ar[$key]), "AR ReceiptLink.$key is too verbose: {$ar[$key]}");
        }
        foreach (['refundUnassignedLimitHelp', 'refundSelectedInvoiceLimitHelp'] as $key) {
            self::assertStringContainsString('{amount}', $en[$key]);
            self::assertStringContainsString('{amount}', $ar[$key]);
        }
        self::assertStringContainsString('{date}', $en['refundDateFixed']);
        self::assertStringContainsString('{date}', $ar['refundDateFixed']);
        self::assertStringContainsString('{count}', $en['destSomeUnavailable']);
        self::assertStringContainsString('{count}', $ar['destSomeUnavailable']);
        // Release-before-larger-refund guidance preserved.
        self::assertStringContainsString('remove', strtolower($en['refundMultiSourceHint']));
        self::assertStringContainsString('ألغِ', $ar['refundMultiSourceHint']);
        self::assertStringContainsString('remove links', strtolower($en['refundUnassignedLimitHelp']));
        self::assertStringContainsString('ألغِ الروابط', $ar['refundUnassignedLimitHelp']);
        self::assertStringContainsString('remove links', strtolower($en['refundChooseSourceHelp']));
        self::assertStringContainsString('ألغِ الروابط', $ar['refundChooseSourceHelp']);
        self::assertStringContainsString('remove links', strtolower($en['refundSelectedInvoiceLimitHelp']));
        self::assertStringContainsString('ألغِ الروابط', $ar['refundSelectedInvoiceLimitHelp']);
    }
}
