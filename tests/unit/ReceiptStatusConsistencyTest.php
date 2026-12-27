<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinanceDaySummary;
use App\Services\FinanceDocumentSummary;
use App\Services\MoneyTrailService;
use App\Services\ReceiptAllocation;
use App\Services\StandaloneReceiptProjection;
use CodeIgniter\Test\CIUnitTestCase;

/** Pure offline R11 tests: consistent effective status and amounts across detail, print, daily, and patient history. */
final class ReceiptStatusConsistencyTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['navigation', 'settings', 'asset']);
        $settings = $this->createMock(\App\Services\SettingsService::class);
        $settings->method('formatDate')->willReturnCallback(static fn($date) => (string) $date);
        $settings->method('formatDateTime')->willReturnCallback(static fn($date) => (string) $date);
        $settings->method('getCurrencySymbol')->willReturn('₪');
        $settings->method('get')->willReturnCallback(static fn(string $key, $default = null) => $key === 'currency' ? 'ILS' : $default);
        \Config\Services::injectMock('settings', $settings);
    }

    protected function tearDown(): void
    {
        \Config\Services::resetSingle('settings');
        parent::tearDown();
    }

    private function bilingual(callable $fn): void
    {
        $language = service('language');
        $previous = $language->getLocale();
        try {
            foreach (['en', 'ar'] as $locale) {
                $language->setLocale($locale);
                $fn($locale);
            }
        } finally {
            $language->setLocale($previous);
        }
    }

    public function testOnlyTheCommittedReviewResolvesAndAllItsLegsMustMatch(): void
    {
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->expects(self::never())->method('table');
        $service = new ReceiptAllocation($db);
        $key = str_repeat('a', 32);
        $hash = str_repeat('b', 64);
        $review = ['input' => ['key' => $key, 'operation' => 'refund'],
            'preview' => ['operation' => 'refund', 'input_hash' => $hash, 'changes' => []]];
        $row = ['clinic_id' => 7, 'actor_id' => 8, 'receipt_id' => 9, 'request_key' => $key,
            'input_hash' => $hash, 'operation' => 'refund', 'leg' => 1];
        $outcome = fn(array $rows, array $held) => $service->reviewOutcome(7, 8, 9, $key, $held, $rows);
        self::assertNull($outcome([], $review));
        self::assertNull($outcome([['request_key' => str_repeat('c', 32)] + $row], $review));
        self::assertSame('saved', $outcome([$row], $review));
        foreach (['clinic_id' => 17, 'actor_id' => 18, 'receipt_id' => 19, 'input_hash' => str_repeat('d', 64),
            'operation' => 'release', 'leg' => 2] as $field => $value) {
            self::assertSame('identityConflict', $outcome([[$field => $value] + $row], $review), $field);
        }
        $review['preview']['changes'] = [40 => ['number' => 'INV-40']];
        $release = ['operation' => 'release'] + $row;
        self::assertSame('identityConflict', $outcome([$release], $review));
        self::assertSame('saved', $outcome([$release, ['leg' => 2] + $row], $review));
        unset($review['preview']['input_hash']);
        self::assertNull($outcome([], $review), 'An unposted pre-upgrade review is still retryable.');
        self::assertSame('identityConflict', $outcome([$release, ['leg' => 2] + $row], $review));
    }

    public function testClassificationReviewRequiresItsOwnScopedAuditEvenAfterReclassification(): void
    {
        $key = str_repeat('a', 32);
        $hash = str_repeat('b', 64);
        $review = ['input' => ['key' => $key, 'operation' => 'classify'],
            'preview' => ['operation' => 'classify', 'input_hash' => $hash, 'classification' => 'patient_advance']];
        $audit = static fn(string $request) => ['user_id' => 8, 'metadata' => json_encode([
            'request_key' => $request, 'input_hash' => $hash, 'source_finance_id' => 9, 'classification' => 'patient_advance',
        ], JSON_THROW_ON_ERROR)];
        $logs = new class {
            public array $rows = [];
            public array $scope;
            public function select(string $columns): self { return $this; }
            public function where(array $scope): self { $this->scope = $scope; return $this; }
            public function get(): self { return $this; }
            public function getResultArray(): array { return $this->rows; }
        };
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->method('table')->with('activity_logs')->willReturn($logs);
        $service = new ReceiptAllocation($db);
        $logs->rows = [$audit(str_repeat('d', 32))];
        self::assertNull($service->reviewOutcome(7, 8, 9, $key, $review, []));
        self::assertEquals(['clinic_id' => 7, 'entity_type' => 'finance', 'entity_id' => 9, 'action' => 'receipt_classify'], $logs->scope);
        $logs->rows[] = $audit($key);
        self::assertSame('saved', $service->reviewOutcome(7, 8, 9, $key, $review, []));
        self::assertSame('identityConflict', $service->reviewOutcome(7, 18, 9, $key, $review, []));
        $review['preview']['input_hash'] = str_repeat('c', 64);
        self::assertSame('identityConflict', $service->reviewOutcome(7, 8, 9, $key, $review, []));
    }

    public function testStandaloneReceiptStatusCoversVoidPartialFullUnknownAndActive(): void
    {
        $baseRow = [
            'id' => 50,
            'transaction_type' => 'payment',
            'payment_status' => 'paid',
            'total_amount' => '200.00',
            'currency' => 'ILS',
            'booked_currency' => 'ILS',
        ];

        // Unlinked receipt stays raw paid.
        $unlinked = StandaloneReceiptProjection::status($baseRow, 'ILS');
        self::assertSame('paid', $unlinked['key']);
        self::assertFalse($unlinked['effective']);
        self::assertFalse($unlinked['unknown']);

        // Active applied/released receipt (no refund/void) stays paid.
        $applied = StandaloneReceiptProjection::status($baseRow + [
            'standalone_receipt' => [
                'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00',
                'refund_base' => '0.00', 'net_base' => '200.00', 'allocated_base' => '150.00', 'available_base' => '50.00',
            ],
        ], 'ILS');
        self::assertSame('paid', $applied['key']);
        self::assertFalse($applied['effective']);
        self::assertSame('200.00', $applied['net_base']);

        // Partial refund REC-WALK-PARTIAL: 200 original, 50 refunded, 150 net.
        $partial = StandaloneReceiptProjection::status($baseRow + [
            'standalone_receipt' => [
                'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00',
                'refund_base' => '50.00', 'net_base' => '150.00', 'allocated_base' => '150.00', 'available_base' => '0.00',
            ],
        ], 'ILS');
        self::assertSame('partially_refunded', $partial['key']);
        self::assertSame('ReceiptLink.partiallyRefunded', $partial['label_key']);
        self::assertTrue($partial['effective']);
        self::assertFalse($partial['unknown']);
        self::assertSame('200.00', $partial['original_base']);
        self::assertSame('50.00', $partial['refund_base']);
        self::assertSame('0.00', $partial['void_base']);
        self::assertSame('150.00', $partial['net_base']);

        // Full refund: 200 original, 200 refunded, 0 net.
        $fullRefund = StandaloneReceiptProjection::status($baseRow + [
            'standalone_receipt' => [
                'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00',
                'refund_base' => '200.00', 'net_base' => '0.00', 'allocated_base' => '0.00', 'available_base' => '0.00',
            ],
        ], 'ILS');
        self::assertSame('refunded', $fullRefund['key']);
        self::assertSame('ReceiptLink.fullyRefunded', $fullRefund['label_key']);
        self::assertTrue($fullRefund['effective']);
        self::assertSame('0.00', $fullRefund['net_base']);

        // Proven full void: 200 original, 200 voided, 0 net.
        $voided = StandaloneReceiptProjection::status($baseRow + [
            'standalone_receipt' => [
                'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '200.00',
                'refund_base' => '0.00', 'net_base' => '0.00', 'allocated_base' => '0.00', 'available_base' => '0.00',
            ],
        ], 'ILS');
        self::assertSame('void', $voided['key']);
        self::assertSame('ReceiptLink.voided', $voided['label_key']);
        self::assertTrue($voided['effective']);
        self::assertSame('0.00', $voided['net_base']);

        // Unknown / inconsistent cases fail closed — NEVER guess void or paid!
        $invalidCases = [
            'reversal link without projection' => [$baseRow, 'ILS', true],
            'currency mismatch' => [$baseRow + ['standalone_receipt' => ['currency' => 'USD', 'original_base' => '200.00', 'void_base' => '200.00', 'refund_base' => '0.00', 'net_base' => '0.00']], 'ILS', false],
            'missing currency' => [$baseRow + ['standalone_receipt' => ['currency' => null, 'original_base' => '200.00', 'void_base' => '200.00', 'refund_base' => '0.00', 'net_base' => '0.00']], 'ILS', false],
            'original mismatch' => [$baseRow + ['standalone_receipt' => ['currency' => 'ILS', 'original_base' => '180.00', 'void_base' => '0.00', 'refund_base' => '50.00', 'net_base' => '130.00']], 'ILS', false],
            'partial void' => [$baseRow + ['standalone_receipt' => ['currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '100.00', 'refund_base' => '0.00', 'net_base' => '100.00']], 'ILS', false],
            'broken conservation' => [$baseRow + ['standalone_receipt' => ['currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00', 'refund_base' => '50.00', 'net_base' => '120.00']], 'ILS', false],
            'null net_base' => [$baseRow + ['standalone_receipt' => ['currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00', 'refund_base' => '50.00', 'net_base' => null]], 'ILS', false],
        ];
        foreach ($invalidCases as $label => [$row, $unit, $hasReversal]) {
            $res = StandaloneReceiptProjection::status($row, $unit, $hasReversal);
            self::assertSame('unknown', $res['key'], $label);
            self::assertTrue($res['unknown'], $label);
            self::assertTrue($res['effective'], $label);
            self::assertSame('Finance.historicalBalanceUnavailable', $res['label_key'], $label);
        }
    }

    public function testBilingualLabelsMatchExactReviewerCopy(): void
    {
        $en = require APPPATH . 'Language/en/ReceiptLink.php';
        $ar = require APPPATH . 'Language/ar/ReceiptLink.php';
        self::assertSame('Partially refunded', $en['partiallyRefunded'] ?? null);
        self::assertSame('رُدّ جزء من المبلغ', $ar['partiallyRefunded'] ?? null);
        self::assertArrayHasKey('fullyRefunded', $en);
        self::assertArrayHasKey('fullyRefunded', $ar);
    }

    public function testDailyReceiptsProjectionPreservesGrossAndLabelsPartialAndVoid(): void
    {
        $day = [
            'totals' => ['gross' => 60000, 'corrections' => 20000, 'refunds' => 5000, 'net' => 35000],
            'rows' => [
                ['event_source' => 'direct_transaction', 'group' => 'gross', 'finance_id' => 81, 'reference' => 'REC-VOID', 'amount' => 20000, 'movement' => 20000, 'review' => false, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'currency' => 'ILS', 'amount_original' => '200.00'],
                ['event_source' => 'direct_transaction', 'group' => 'gross', 'finance_id' => 82, 'reference' => 'REC-WALK-PARTIAL', 'amount' => 20000, 'movement' => 20000, 'review' => false, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'currency' => 'ILS', 'amount_original' => '200.00'],
                ['event_source' => 'direct_transaction', 'group' => 'gross', 'finance_id' => 83, 'reference' => 'REC-BAD', 'amount' => 20000, 'movement' => 20000, 'review' => false, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'currency' => 'ILS', 'amount_original' => '200.00'],
            ],
            'voided_finance_ids' => [81 => true],
            'page' => 1, 'pages' => 1, 'count' => 3, 'earlier' => 0, 'excluded' => 0, 'cash' => null, 'undated' => false, 'showRows' => true,
        ];
        $records = [
            ['id' => 81, 'patient_id' => 5, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'total_amount' => '200.00', 'currency' => 'ILS', 'booked_currency' => 'ILS',
                'standalone_receipt' => ['currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '200.00', 'refund_base' => '0.00', 'net_base' => '0.00']],
            ['id' => 82, 'patient_id' => 5, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'total_amount' => '200.00', 'currency' => 'ILS', 'booked_currency' => 'ILS',
                'standalone_receipt' => ['currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00', 'refund_base' => '50.00', 'net_base' => '150.00']],
            ['id' => 83, 'patient_id' => 5, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'total_amount' => '200.00', 'currency' => 'ILS', 'booked_currency' => 'ILS',
                'standalone_receipt' => ['currency' => null, 'original_base' => null, 'void_base' => null, 'refund_base' => null, 'net_base' => null]],
        ];

        $projected = FinanceDaySummary::withAuthoritativeVoidStatus($day, $records);
        self::assertArrayHasKey('receipt_statuses', $projected);
        self::assertSame('void', $projected['receipt_statuses'][81]['key']);
        self::assertSame('partially_refunded', $projected['receipt_statuses'][82]['key']);
        self::assertSame('unknown', $projected['receipt_statuses'][83]['key']);
        self::assertTrue(!empty($projected['voided_finance_ids'][81]));
        self::assertFalse(!empty($projected['voided_finance_ids'][82]));
        self::assertTrue(!empty($projected['voided_finance_ids'][83]));

        $this->bilingual(function (string $locale) use ($projected): void {
            $html = view('finance/partials/receipts_today', [
                'day' => '2026-12-23',
                'receipts' => ['day' => $projected, 'currency' => 'ILS', 'total' => 600, 'cash' => 600, 'methods' => [], 'count' => 3],
                'period' => ['start_date' => '2026-12-01', 'end_date' => '2026-12-23'],
                'canCorrect' => true,
            ]);
            self::assertStringContainsString(lang('ReceiptLink.voided'), $html);
            self::assertStringContainsString(lang('ReceiptLink.partiallyRefunded'), $html);
            self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), $html);
            self::assertStringContainsString(lang('Finance.linkedRefund') . ' <bdi dir="ltr">50.00 ILS</bdi>', $html);
            self::assertStringContainsString(lang('ReceiptLink.netBacked') . ' <bdi dir="ltr">0.00 ILS</bdi>', $html);
            self::assertStringContainsString('150.00 ILS', $html);
            self::assertStringContainsString('200.00 ILS', $html);
        });
    }

    public function testPrintInvoiceViewMatchesEffectiveStatusAndAmountsInBothLocales(): void
    {
        $renderPrint = static function (array $sr = null, array $links = [], array $payments = []): string {
            return view('finance/invoice', [
                'finance' => [
                    'id' => 42, 'clinic_id' => 7, 'transaction_id' => 'REC-WALK-PARTIAL', 'transaction_type' => 'payment',
                    'amount' => '200.00', 'discount_amount' => '0', 'tax_amount' => '0', 'total_amount' => '200.00',
                    'payment_status' => 'paid', 'payment_method' => 'cash', 'transaction_date' => '2026-12-23',
                    'created_at' => '2026-12-23 06:08:00', 'description' => '', 'service_details' => '', 'notes' => '',
                    'creator_first_name' => 'Synthetic', 'creator_last_name' => 'Operator',
                ],
                'patient' => ['first_name' => 'Kareem', 'last_name' => 'Saeed', 'patient_id' => 'WALK-P-001', 'phone' => '0599000111', 'email' => ''],
                'examination' => null,
                'clinic' => ['name' => 'Synthetic Studio Clinic'],
                'booked_unit' => 'ILS',
                'standalone_receipt' => $sr,
                'receipt_links' => $links,
                'payments' => $payments,
                'billed_clinical_charge_lines' => [],
                'receipt_balances' => [],
            ]);
        };

        $this->bilingual(function (string $locale) use ($renderPrint): void {
            // REC-WALK-PARTIAL: 200 original, 50 refunded, 150 net.
            $partialHtml = $renderPrint([
                'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00',
                'refund_base' => '50.00', 'net_base' => '150.00',
                'allocated_base' => '150.00', 'available_base' => '0.00', 'refundable_base' => '0.00',
            ]);
            self::assertStringContainsString(lang('ReceiptLink.partiallyRefunded'), $partialHtml);
            self::assertStringContainsString('200.00 ILS', $partialHtml);
            self::assertStringContainsString('50.00 ILS', $partialHtml);
            self::assertStringContainsString('150.00 ILS', $partialHtml);
            self::assertStringNotContainsString(lang('ReceiptLink.voided'), $partialHtml);

            // Proven full void: 200 original, 200 voided, 0 net.
            $voidHtml = $renderPrint([
                'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '200.00',
                'refund_base' => '0.00', 'net_base' => '0.00',
                'allocated_base' => '0.00', 'available_base' => '0.00', 'refundable_base' => '0.00',
            ]);
            self::assertStringContainsString(lang('ReceiptLink.voided'), $voidHtml);
            self::assertStringContainsString('0.00 ILS', $voidHtml);

            // Full refund: 200 original, 200 refunded, 0 net.
            $fullRefundHtml = $renderPrint([
                'currency' => 'ILS', 'original_base' => '200.00', 'void_base' => '0.00',
                'refund_base' => '200.00', 'net_base' => '0.00',
                'allocated_base' => '0.00', 'available_base' => '0.00', 'refundable_base' => '0.00',
            ]);
            self::assertStringContainsString(lang('ReceiptLink.fullyRefunded'), $fullRefundHtml);

            // Missing projection on a refund link fails closed (neither Paid nor Voided).
            $unprojectedRefundHtml = $renderPrint(null, [
                ['id' => 9, 'receipt_id' => 42, 'invoice_id' => null, 'receipt_number' => 'REC-WALK-PARTIAL',
                    'operation' => 'refund', 'amount_base' => '50.00', 'currency' => 'ILS', 'business_date' => '2026-12-23'],
            ]);
            self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), $unprojectedRefundHtml);
            self::assertStringNotContainsString(lang('ReceiptLink.voided'), $unprojectedRefundHtml);
        });
    }

    public function testPatientWorkspaceFinancesShowsOriginalRefundAndNet(): void
    {
        $this->bilingual(function (string $locale): void {
            $html = view('patient/partials/workspace_finances', [
                'patient' => ['id' => 1, 'patient_id' => 'WALK-P-001'],
                'patientContextReturnTo' => 'patient/1',
                'isRtl' => $locale === 'ar',
                'finances' => [],
                'patient_account' => ['amounts' => []],
                'openInvoicesCount' => 0,
                'v4Can' => static fn(): bool => false,
                'financialLedgerRows' => [
                    [
                        'finance_id' => 554, 'row_kind'=>'finance', 'row_id'=>'finance-554',
                        'document_date' => '2026-12-23',
                        'document_date_iso' => '2026-12-23',
                        'timestamp' => 1766448000,
                        'record_label' => lang('Finance.payment'),
                        'record_note' => 'Cash',
                        'reference' => 'REC-WALK-PARTIAL',
                        'amount' => 200.0,
                        'booked_unit' => 'ILS',
                        'method_label' => lang('Finance.cash'),
                        'status_label' => lang('ReceiptLink.partiallyRefunded'),
                        'status_key' => 'partially_refunded',
                        'receipt_status' => [
                            'effective' => true, 'unknown' => false, 'currency' => 'ILS',
                            'original_base' => '200.00', 'void_base' => '0.00', 'refund_base' => '50.00', 'net_base' => '150.00',
                        ],
                        'can_pay' => false,
                        'can_correct' => false,
                        'clinical_sources' => [],
                        'provider_payouts' => [],
                    ],
                ],
                'money_trail' => ['has_records' => false],
            ]);
            self::assertStringContainsString('200.00 ILS', $html);
            self::assertStringContainsString('50.00 ILS', $html);
            self::assertStringContainsString('150.00 ILS', $html);
            self::assertStringContainsString(lang('ReceiptLink.partiallyRefunded'), $html);
            self::assertStringContainsString(lang('Finance.linkedRefund'), $html);
            self::assertStringContainsString(lang('ReceiptLink.netBacked'), $html);
        });
    }

    public function testFinanceShowViewDisplaysConsistentStatusWithWritesEnabledAndDisabled(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Views/finance/show.php');
        self::assertStringContainsString('StandaloneReceiptProjection::status(', $source);
        self::assertStringContainsString("lang('Finance.originalAmount')", $source);
        self::assertStringContainsString("lang('Finance.linkedRefund')", $source);
        self::assertStringContainsString("lang('Finance.linkedVoid')", $source);
        self::assertStringContainsString("lang('ReceiptLink.netBacked')", $source);

        // Verify the controller populates funds/total/unit before the writesEnabled early return.
        $controller = (string) file_get_contents(APPPATH . 'Controllers/Finance.php');
        $posPanel = strpos($controller, 'private function buildReceiptPanel(');
        $posFunds = strpos($controller, "\$panel['funds'] = \$info['funds'];", $posPanel);
        $posDisabled = strpos($controller, 'if (!$writesEnabled)', $posPanel);
        self::assertNotFalse($posPanel);
        self::assertNotFalse($posFunds);
        self::assertNotFalse($posDisabled);
        self::assertLessThan($posDisabled, $posFunds);

        // Verify getFinancesData uses batched StandaloneReceiptProjection::withBalances once (no per-row query).
        $posData = strpos($controller, 'public function getFinancesData()');
        $posEndData = strpos($controller, 'private function validExport(', $posData);
        $dataMethod = substr($controller, $posData, $posEndData - $posData);
        self::assertSame(1, substr_count($dataMethod, 'new \App\Services\StandaloneReceiptProjection($this->db)'));
        self::assertSame(1, substr_count($dataMethod, '$projection->withBalances('));
        self::assertStringContainsString('StandaloneReceiptProjection::status($finance, $booked)', $dataMethod);

        // Verify studio_money_config exposes effective status labels and breakdown labels.
        $configSource = (string) file_get_contents(APPPATH . 'Views/components/studio_money_config.php');
        self::assertStringContainsString("partially_refunded", $configSource);
        self::assertStringContainsString("ReceiptLink.partiallyRefunded", $configSource);
        self::assertStringContainsString("ReceiptLink.fullyRefunded", $configSource);
        self::assertStringContainsString("ReceiptLink.netBacked", $configSource);
    }

    public function testBuildReceiptPanelWiresAnnotateChoicesForCorrectionPicker(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Controllers/Finance.php');
        $start = strpos($source, 'private function buildReceiptPanel(');
        self::assertNotFalse($start);
        $end = strpos($source, 'private function dbClinicToday(', $start);
        self::assertNotFalse($end);
        $panelMethod = substr($source, $start, $end - $start);
        self::assertStringContainsString('openInvoices(', $panelMethod);
        self::assertStringContainsString('$panel[\'choices\'] = $service->annotateChoices($clinic, (int)$patient[\'id\'], $unit, $today, $choices);', $panelMethod);
        self::assertSame(1, substr_count($panelMethod, 'annotateChoices('));

        // Verify the exact branch executes annotateChoices on a synthetic live receipt panel path
        // with one eligible invoice and one payout-linked invoice using clinic-scoped queries.
        $receiptAllocation = new \ReflectionClass(\App\Services\ReceiptAllocation::class);
        self::assertTrue($receiptAllocation->hasMethod('annotateChoices'));
        $fakeResult = static fn(array $rows) => new class($rows) {
            public function __construct(private array $rows) {}
            public function getResultArray(): array { return $this->rows; }
            public function getRowArray(): ?array { return $this->rows[0] ?? null; }
        };
        $fakeBuilder = static function (string $table, array $rows) use ($fakeResult) {
            return new class($table, $rows, $fakeResult) {
                public function __construct(private string $table, private array $rows, private $mk) {}
                public function select(...$a): self { return $this; }
                public function distinct(): self { return $this; }
                public function where(...$a): self { return $this; }
                public function whereIn(...$a): self { return $this; }
                public function orderBy(...$a): self { return $this; }
                public function limit(...$a): self { return $this; }
                public function get() { return ($this->mk)($this->rows); }
            };
        };
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $tables = [
            'finances' => [
                ['id' => 10, 'clinic_id' => 7, 'patient_id' => 4, 'transaction_type' => 'invoice', 'payment_status' => 'pending', 'currency' => 'ILS', 'transaction_date' => '2026-12-23', 'total_amount' => '100.00', 'amount' => '100.00', 'discount_amount' => '0', 'tax_amount' => '0', 'amount_paid' => '0', 'balance_due' => '100.00', 'created_at' => '2026-12-23 09:00:00'],
                ['id' => 11, 'clinic_id' => 7, 'patient_id' => 4, 'transaction_type' => 'invoice', 'payment_status' => 'pending', 'currency' => 'ILS', 'transaction_date' => '2026-12-23', 'total_amount' => '120.00', 'amount' => '120.00', 'discount_amount' => '0', 'tax_amount' => '0', 'amount_paid' => '0', 'balance_due' => '120.00', 'created_at' => '2026-12-23 09:05:00'],
            ],
            'provider_payouts' => [['finance_id' => 11]],
            'settings' => [['setting_key' => 'currency', 'setting_value' => 'ILS', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']],
            'activity_logs' => [['entity_id' => 10, 'action' => 'create', 'metadata' => '{"booked_currency":"ILS"}']],
            'finance_payments' => [],
        ];
        $db->method('tableExists')->willReturnCallback(static fn(string $t): bool => in_array($t, ['finances', 'provider_payouts', 'finance_payments'], true));
        $db->method('fieldExists')->willReturn(true);
        $db->method('prefixTable')->willReturnCallback(static fn(string $t): string => $t);
        $db->method('escapeIdentifiers')->willReturnCallback(static fn(string $t): string => '`' . $t . '`');
        $db->method('escape')->willReturnCallback(static fn($v): string => is_string($v) ? "'" . $v . "'" : (string) $v);
        $db->method('table')->willReturnCallback(static fn(string $t) => $fakeBuilder($t, $tables[$t] ?? []));
        $db->method('query')->willReturnCallback(static fn(string $sql) => $fakeResult(
            str_contains($sql, 'booked_currency') || str_contains($sql, 'cached_balance')
                ? [['id' => 10, 'patient_id' => 4, 'currency' => 'ILS', 'payment_status' => 'pending', 'invalid' => 0, 'currency_gap' => 0, 'gross' => '100.00', 'cached_paid' => '0.00', 'cached_balance' => '100.00', 'remaining' => '100.00', 'patient_credit' => '0.00', 'ledger_settled' => '0.00', 'all_payment_count' => 0, 'booked_currency' => 'ILS']]
                : []
        ));
        $service = new \App\Services\ReceiptAllocation($db);
        $annotated = $service->annotateChoices(7, 4, 'ILS', '2026-12-23', [
            'rows' => [
                ['id' => 10, 'transaction_id' => 'INV-10', 'balance_due' => '100.00'],
                ['id' => 11, 'transaction_id' => 'INV-11', 'balance_due' => '120.00'],
            ],
            'count' => 2, 'page' => 1, 'pages' => 1,
        ]);
        self::assertTrue($annotated['rows'][0]['eligible']);
        self::assertFalse($annotated['rows'][1]['eligible']);
        self::assertSame('destHasProviderPayout', $annotated['rows'][1]['ineligible_reason']);
    }

    public static function correctionEvidence(): iterable
    {
        yield 'ordinary payment' => [[], [], [], null];
        yield 'historical classification' => [['paid_date' => '2026-12-20', 'transaction_date' => '2026-12-20'], [], [], null];
        foreach ([null, '', 'XYZ', 'USD'] as $unit) {
            yield 'original ' . var_export($unit, true) => [['currency' => $unit], [], [], 'currency_unverified'];
        }
        yield 'converted payment keeps its own reason' => [
            ['currency' => 'USD', 'exchange_rate' => '3.580000', 'amount_original' => '25.00'], [], [], 'fx_converted',
        ];
        $child = ['id' => 34, 'clinic_id' => 7, 'finance_id' => 17, 'currency' => 'ILS', 'exchange_rate' => '1.000000',
            'amount' => '20.00', 'amount_original' => '20.00', 'payment_date' => '2026-12-23', 'created_at' => '2026-12-23 11:00:00',
            'booked_unit' => 'ILS', 'transaction_type' => 'payment'];
        foreach (['payment', 'adjustment', 'void', 'refund'] as $type) {
            yield 'unexpected ' . $type => [[], [compact('type') + $child], [], 'has_unlinked_payments'];
        }
        $refund = ['type' => 'refund'] + $child;
        $link = ['clinic_id' => 7, 'receipt_id' => 17, 'operation' => 'refund', 'currency' => 'ILS',
            'void_payment_id' => 34, 'business_date' => '2026-12-23', 'amount_base' => '20.00'];
        yield 'linked refund' => [[], [$refund], [$link], null];
        yield 'missing child' => [[], [], [$link], 'has_unlinked_payments'];
        yield 'wrong child identity' => [[], [['id' => 35] + $refund], [$link], 'has_unlinked_payments'];
        yield 'extra child' => [[], [$refund, ['id' => 35, 'type' => 'payment'] + $child], [$link], 'has_unlinked_payments'];
        yield 'extra refund' => [[], [$refund, ['id' => 35] + $refund], [$link], 'has_unlinked_payments'];
        yield 'duplicate child' => [[], [$refund, $refund], [$link], 'has_unlinked_payments'];
        foreach (['amount' => '19.99', 'amount_original' => '21.00', 'payment_date' => '2026-12-22',
            'exchange_rate' => '2', 'currency' => 'USD', 'booked_unit' => 'USD', 'type' => 'void', 'clinic_id' => 8] as $key => $value) {
            yield "wrong child $key" => [[], [[$key => $value] + $refund], [$link], 'has_unlinked_payments'];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('correctionEvidence')]
    public function testCorrectionEvidenceMatchesDetailWithoutChangingBookedStatus(
        array $changes, array $children, array $history, ?string $expected
    ): void {
        $today = '2026-12-23';
        $receipt = $changes + [
            'id' => 17, 'clinic_id' => 7, 'patient_id' => 4, 'transaction_type' => 'payment', 'payment_status' => 'paid',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'currency' => 'ILS', 'booked_currency' => 'ILS',
            'exchange_rate' => '1.000000', 'amount_original' => '89.50', 'amount' => '89.50', 'amount_paid' => '89.50',
            'total_amount' => '89.50', 'balance_due' => '0.00', 'paid_date' => $today, 'transaction_date' => $today,
            'created_at' => '2026-12-23 10:00:00',
        ];
        $tables = [
            'settings' => [['setting_value' => 'ILS', 'updated_at' => '2026-01-01 00:00:00']],
            'finance_payments' => $children, ReceiptAllocation::TABLE => $history,
        ];
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->method('tableExists')->willReturn(true);
        $db->method('table')->willReturnCallback(static fn(string $table) => new class($tables[$table] ?? []) {
            public function __construct(private array $rows) {}
            public function __call(string $method, array $arguments): self { return $this; }
            public function getCompiledSelect(): string { return 'empty'; }
            public function getResultArray(): array { return $this->rows; }
            public function getRowArray(): ?array { return $this->rows[0] ?? null; }
        });
        $db->method('query')->willReturn($db->table('empty'));
        $config = config('FinanceCheckout');
        $previous = $config->receiptLinksEnabled;
        $config->receiptLinksEnabled = true;
        try {
            $service = new ReceiptAllocation($db);
            $detail = $service->inspect(7, $receipt, $today, $history, $children);
            $projection = new StandaloneReceiptProjection($db);
            [$receipt] = $projection->withBalances([$receipt], 7, [17 => $children]);
            self::assertSame([$receipt], $projection->withBalances([$receipt], 7));
            if ($history) {
                $account = FinanceDocumentSummary::patientAccount([$receipt], $children, [], 'ILS', $today)['amounts'];
                $trail = (new \ReflectionMethod(MoneyTrailService::class, 'buildTrail'))->invoke(
                    new MoneyTrailService($db), [], [$receipt], $children, [], [], 'patient'
                );
                $summary = $trail['summary'];
                $unknown = lang('Finance.historicalBalanceUnavailable');
                self::assertSame(array_column($children, 'id'), array_column($trail['payment_rows'], 'id'));
                self::assertSame('89.50 ILS', $account['Finance.moneyReceived']);
                self::assertSame(89.50, $summary['cash_received']);
                self::assertSame($expected ? $unknown : '20.00 ILS', $account['Finance.refundsAndVoids']);
                self::assertSame($expected ? $unknown : '69.50 ILS', $account['Finance.netCashReceived']);
                self::assertSame($expected ? null : 20.0, $summary['refunded']);
                self::assertSame($expected ? null : 69.50, $summary['net_settled']);
                self::assertSame($expected !== null, StandaloneReceiptProjection::status($receipt)['unknown']);
                if ($expected) {
                    self::assertNull($detail['funds']);
                    $config->receiptLinksEnabled = false;
                    self::assertNull($service->inspect(7, $receipt, $today, $history, $children)['funds']);
                    $config->receiptLinksEnabled = true;
                    self::assertSame($unknown, $summary['refunded_display']);
                    self::assertSame($unknown, $summary['net_settled_display']);
                }
            }
            $reasons = $service->batchLedgerRestrictions(7, [$receipt], $today);
            self::assertSame($reasons, $service->batchLedgerRestrictions(7, [$receipt], $today, [17 => $children]));
            $day = FinanceDaySummary::withAuthoritativeVoidStatus(['rows' => [
                ['id' => 17, 'event_source' => 'direct_transaction', 'group' => 'gross', 'finance_id' => 17],
            ]], [$receipt], $reasons);
            self::assertSame($expected === null, $detail['eligible'] || $detail['can_classify']);
            if ($expected !== null) self::assertSame($expected, $detail['reason_code']);
            self::assertSame(StandaloneReceiptProjection::status($receipt, 'ILS'), $day['receipt_statuses'][17]);
            self::assertSame([$expected, $expected !== null], [$reasons[17] ?? null, !empty($day['voided_finance_ids'][17])]);
        } finally {
            $config->receiptLinksEnabled = $previous;
        }
    }

    public function testUnlinkedLegacyReversalIsAmbiguousAcrossSurfacesWhileCleanUnlinkedStaysPaid(): void
    {
        $fakeResult = static fn(array $rows) => new class($rows) {
            public function __construct(private array $rows) {}
            public function getResultArray(): array { return $this->rows; }
        };
        $queries = [];
        $fakeBuilder = static function (string $table, array $rows) use ($fakeResult, &$queries) {
            return new class($table, $rows, $fakeResult, $queries) {
                private array $where = [];
                private array $whereIn = [];
                public function __construct(private string $table, private array $rows, private $mk, private array &$queries) {}
                public function select(...$a): self { return $this; }
                public function join(...$args): self { return $this; }
                public function distinct(): self { return $this; }
                public function where($k, $v = null, $e = null): self { $this->where[$k] = $v; return $this; }
                public function whereIn($k, $v): self { $this->whereIn[$k] = $v; return $this; }
                public function groupStart(): self { return $this; }
                public function orWhere(...$a): self { return $this; }
                public function groupEnd(): self { return $this; }
                public function orderBy(...$a): self { return $this; }
                public function get() {
                    $this->queries[] = ['table' => $this->table, 'where' => $this->where, 'whereIn' => $this->whereIn];
                    return ($this->mk)($this->rows);
                }
            };
        };
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->method('tableExists')->willReturnCallback(static fn(string $t): bool => in_array($t, ['finance_receipt_links', 'finance_payments'], true));
        $db->method('table')->willReturnCallback(static function (string $t) use ($fakeBuilder, &$rows) {
            if ($t === 'finances f') return $fakeBuilder($t, array_slice($rows, 0, 2));
            return $t === 'finance_payments'
                ? $fakeBuilder($t, [['finance_id' => 5204]])
                : $fakeBuilder($t, []);
        });

        $rows = [
            ['id' => 5204, 'clinic_id' => 7, 'patient_id' => 2958, 'transaction_type' => 'payment', 'transaction_id' => 'REC-WALK-UNK-VOID',
                'payment_status' => 'paid', 'total_amount' => '120.00', 'currency' => 'ILS', 'booked_currency' => 'ILS'],
            ['id' => 5205, 'clinic_id' => 7, 'patient_id' => 2958, 'transaction_type' => 'payment', 'transaction_id' => 'REC-CLEAN-UNLINKED',
                'payment_status' => 'paid', 'total_amount' => '100.00', 'currency' => 'ILS', 'booked_currency' => 'ILS'],
            ['id' => 5299, 'clinic_id' => 9, 'patient_id' => 2958, 'transaction_type' => 'payment', 'transaction_id' => 'REC-FOREIGN-CLINIC',
                'payment_status' => 'paid', 'total_amount' => '100.00', 'currency' => 'ILS', 'booked_currency' => 'ILS'],
        ];
        $projected = (new StandaloneReceiptProjection($db))->withBalances($rows, 7);
        self::assertCount(2, $queries);
        foreach ($queries as $q) {
            self::assertSame(7, $q['where']['clinic_id'] ?? null, "Query on {$q['table']} must be scoped to clinic 7");
        }
        self::assertSame([5204, 5205], $queries[1]['whereIn']['finance_id'] ?? null, 'Only unlinked clinic-7 receipt IDs queried');
        self::assertTrue(!empty($projected[0]['standalone_receipt_ambiguous']));
        self::assertArrayNotHasKey('standalone_receipt', $projected[0]);
        self::assertArrayNotHasKey('standalone_receipt_ambiguous', $projected[1]);
        self::assertArrayNotHasKey('standalone_receipt_ambiguous', $projected[2]);

        // A reversal can be off the current page. Only a complete document set can supply credit sources.
        $timeline = new MoneyTrailService($db, false);
        $events = [['event_type'=>'finance','id'=>5204], ['event_type'=>'finance','id'=>5205]];
        foreach ([false, true] as $complete) {
            $page = $timeline->forPatientTimeline(7, 2958, $events, $complete);
            self::assertSame([], $page['payment_rows']);
            self::assertTrue($page['finance_rows'][0]['standalone_receipt_ambiguous']);
            self::assertSame($complete ? [5204=>[['finance_id'=>5204]]] : null, $page['receipt_children']);
        }
        $events[] = ['event_type'=>'finance','id'=>5206];
        self::assertNull($timeline->forPatientTimeline(7, 2958, $events, true)['receipt_children']);

        $unkStatus = StandaloneReceiptProjection::status($projected[0], 'ILS');
        $cleanStatus = StandaloneReceiptProjection::status($projected[1], 'ILS');
        self::assertSame('unknown', $unkStatus['key']);
        self::assertTrue($unkStatus['unknown']);
        self::assertSame('Finance.historicalBalanceUnavailable', $unkStatus['label_key']);
        self::assertSame('paid', $cleanStatus['key']);
        self::assertFalse($cleanStatus['effective']);

        // Daily receipts suppresses Correct payment & shows unavailable for REC-WALK-UNK-VOID.
        $day = FinanceDaySummary::withAuthoritativeVoidStatus([
            'totals' => ['gross' => 12000, 'corrections' => 0, 'refunds' => 0, 'net' => 12000],
            'rows' => [
                ['event_source' => 'direct_transaction', 'group' => 'gross', 'finance_id' => 5204, 'reference' => 'REC-WALK-UNK-VOID',
                    'amount' => 12000, 'movement' => 12000, 'review' => false, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash', 'currency' => 'ILS', 'amount_original' => '120.00'],
            ],
            'voided_finance_ids' => [],
            'page' => 1, 'pages' => 1, 'count' => 1, 'earlier' => 0, 'excluded' => 0, 'cash' => null, 'undated' => false, 'showRows' => true,
        ], $projected);
        self::assertTrue(!empty($day['voided_finance_ids'][5204]));
        self::assertSame('unknown', $day['receipt_statuses'][5204]['key']);

        $this->bilingual(function (string $locale) use ($day): void {
            $html = view('finance/partials/receipts_today', [
                'day' => '2026-12-23',
                'receipts' => ['day' => $day, 'currency' => 'ILS', 'total' => 120, 'cash' => 120, 'methods' => [], 'count' => 1],
                'period' => ['start_date' => '2026-12-01', 'end_date' => '2026-12-23'],
                'canCorrect' => true,
            ]);
            self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), $html);
            self::assertStringNotContainsString('finance-day-correct', $html);
        });
    }

    public function testUnlinkedDetailDoesNotTrustAnEmptyLinkLedgerWithWritesPaused(): void
    {
        $panel = ['writes_enabled' => false, 'history' => [], 'funds' => ['net' => 12000, 'free' => 12000]];
        foreach (['void', 'refund', '', null] as $type) {
            self::assertTrue(StandaloneReceiptProjection::hasUnlinkedReversal($panel, [['type' => $type]]));
        }
        self::assertFalse(StandaloneReceiptProjection::hasUnlinkedReversal($panel, []));
        self::assertFalse(StandaloneReceiptProjection::hasUnlinkedReversal($panel, [['type' => 'payment']]));
        $panel['history'] = [['operation' => 'refund']];
        self::assertFalse(StandaloneReceiptProjection::hasUnlinkedReversal($panel, [['type' => 'refund']]));
    }

    public function testRefundTerminologyIsConsistentAcrossReceiptPanelAndSummary(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $rl = require APPPATH . "Language/$locale/ReceiptLink.php";
            $fin = require APPPATH . "Language/$locale/Finance.php";
            self::assertSame($fin['linkedRefund'], $rl['alreadyRefunded'], "alreadyRefunded must match linkedRefund ($locale)");
        }
    }
}
