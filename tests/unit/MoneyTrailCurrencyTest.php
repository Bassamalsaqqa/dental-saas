<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\FinanceDocumentSummary;
use App\Services\MoneyTrailService;
use App\Services\StandaloneReceiptProjection;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;

/** Pure tests: exercises real MoneyTrailService::buildTrail() and studio_money_trail.php without a database. */
final class MoneyTrailCurrencyTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        helper(['navigation', 'settings']);
        $settings = $this->createMock(\App\Services\SettingsService::class);
        $settings->method('formatDate')->willReturnCallback(static fn($date) => (string) $date);
        $settings->method('getCurrencySymbol')->willReturn('₪');
        $settings->method('get')->willReturnCallback(static fn(string $key, $default = null) => $key === 'currency' ? 'ILS' : $default);
        \Config\Services::injectMock('settings', $settings);
    }

    protected function tearDown(): void
    {
        \Config\Services::resetSingle('settings');
        parent::tearDown();
    }

    private function buildTrail(
        array $chargeLines = [],
        array $financeRows = [],
        array $paymentRows = [],
        array $payoutRows = [],
        array $inventoryRows = [],
        string $context = 'patient'
    ): array {
        $service = new MoneyTrailService($this->createMock(BaseConnection::class));
        $method = new \ReflectionMethod(MoneyTrailService::class, 'buildTrail');
        return $method->invoke($service, $chargeLines, $financeRows, $paymentRows, $payoutRows, $inventoryRows, $context);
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

    private function renderTrail(array $trail, bool $isRtl): string
    {
        return view('components/studio_money_trail', [
            'money_trail' => $trail,
            'is_rtl' => $isRtl,
            'return_to' => 'treatment/1',
            'patient_id' => 0,
        ]);
    }

    public function testTrailLabelsAndTimelineSearch(): void
    {
        $this->bilingual(function (string $locale): void {
            self::assertSame(lang('UI.patientNa'), money_trail_label('  '));
            self::assertSame('Legacy type', money_trail_label(' legacy_type '));
            self::assertSame(lang('Finance.payment'), money_trail_label('payment'));
            self::assertSame(lang('UI.moneyTrailProvider'), money_trail_provider([]));
            $provider = ['id' => 9, 'finance_id' => 7, 'created_at' => '2026-10-15', 'provider_name_snapshot' => ' Former '];
            self::assertSame('Former', money_trail_provider($provider));
            $provider += ['provider_first_name' => ' Lina', 'provider_last_name' => 'Ali '];
            self::assertSame('Lina Ali', money_trail_provider($provider));
            foreach (['{', '[]', '[null,{},{"item_name":"Third"}]'] as $json) {
                self::assertSame(lang('UI.moneyTrailInventoryUsage'), inventory_usage_summary(['items_used' => $json]));
            }
            $usage = ['id' => 10, 'treatment_id' => 3, 'usage_date' => '2026-10-14',
                'items_used' => '[null,{"item_name":" شاش ","quantity_used":"0"},{"item_name":"Third"}]'];
            self::assertSame('شاش x0 +2', inventory_usage_summary($usage));
            $context = ['patientContextReturnTo' => 'patient/1', 'providerPayoutName' => money_trail_provider(...),
                'inventoryUsageSummary' => inventory_usage_summary(...),
                'moneyTrailForPatient' => ['provider_payouts' => [$provider], 'inventory_usage_rows' => [$usage]]];
            foreach (['provider_payout' => ['Lina Ali', $provider], 'inventory_usage' => ['شاش x0', $usage]] as $type => [$query, $row]) {
                $key = ['event_type' => $type, 'id' => $row['id'], 'event_at' => $row['created_at'] ?? $row['usage_date'],
                    'source_rank' => array_search($type, \App\Services\PatientWorkspaceHistoryService::TYPES, true), 'source_order' => 0];
                $page = \App\Services\PatientWorkspaceTimelinePresenter::page($context, [$key], null, $query);
                self::assertSame([$row['id']], array_column($page['items'], 'id'));
            }
        });
    }

    public function testCorrectedSourcesAndCopiedDescriptionsAreAbsentFromLedgerSearchRows(): void
    {
        $this->bilingual(function (): void {
            $lines = [
                ['finance_id'=>7, 'entered_in_error'=>1, 'linked_treatment'=>91, 'treatment_name'=>'Private name',
                    'linked_examination'=>93, 'treatment_number'=>'Private reference'],
                ['finance_id'=>7, 'linked_treatment'=>92, 'treatment_name'=>'Unaffected'],
            ];
            $sources = FinanceDocumentSummary::sources($lines, true, true);
            self::assertNull($sources[7][0]['url']);
            self::assertStringContainsString('treatment/92', $sources[7][1]['url']);
            $ledger = new \App\Services\PatientLedgerActions(false, false, false, false);
            $document = ['id'=>7, 'transaction_type'=>'invoice', 'description'=>'Private copy', 'service_type'=>'Private service',
                'transaction_id'=>'SYN', 'payment_status'=>'pending', 'total_amount'=>55, 'booked_currency'=>'ILS'];
            [$rows] = $ledger->rows([$document], [], [], [], [], $sources, []);
            self::assertStringNotContainsString('Private', json_encode($rows));
            self::assertStringContainsString('Unaffected', json_encode($rows));
            self::assertSame('Private copy', $document['description']);
        });
    }

    public function testOnlyMatchedChargeReferencesLinkToInvoices(): void
    {
        $this->bilingual(function (string $locale): void {
            $charge = ['status'=>'invoiced','currency'=>'ILS','net_production_amount'=>'10.00'];
            $trail = $this->buildTrail([
                ['id'=>1,'finance_id'=>1234,'matched_invoice'=>null] + $charge,
                ['id'=>2,'finance_id'=>5678,'matched_invoice'=>5678] + $charge,
            ]);
            $html = html_entity_decode($this->renderTrail($trail, $locale === 'ar'), ENT_QUOTES | ENT_HTML5);
            self::assertStringNotContainsString('finance/1234', $html);
            self::assertStringContainsString('finance/5678', $html);
        });
    }

    public function testSingleKnownCurrencyPreservesScalarsAndNativeDisplay(): void
    {
        $this->bilingual(function (string $locale): void {
            $trail = $this->buildTrail(
                [['id' => 1, 'status' => 'invoiced', 'currency' => 'ILS', 'net_production_amount' => '240.00']],
                [['id' => 10, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-10',
                    'currency' => 'EUR', 'booked_currency' => 'ILS', 'total_amount' => '240.00',
                    'amount_paid' => '100.00', 'balance_due' => '140.00', 'payment_status' => 'partial']],
                [['id' => 20, 'finance_id' => 10, 'type' => 'payment', 'amount' => '100.00',
                    'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-22']],
                [['id' => 30, 'finance_id' => 10, 'currency' => 'ILS', 'status' => 'partial',
                    'provider_share_amount' => '80.00', 'provider_paid_amount' => '30.00', 'provider_balance_due' => '50.00']]
            );

            $s = $trail['summary'];
            self::assertSame(240.0, $s['charged']);
            self::assertSame('240.00 ILS', $s['charged_display']);
            self::assertSame(100.0, $s['paid']);
            self::assertSame('100.00 ILS', $s['paid_display']);
            self::assertSame(140.0, $s['balance_due']);
            self::assertSame('140.00 ILS', $s['balance_due_display']);
            self::assertSame(240.0, $s['net_charged']);
            self::assertSame('240.00 ILS', $s['net_charged_display']);
            self::assertFalse($s['currency_mismatch']);
            self::assertSame([], $s['mismatched_finance_ids']);

            $html = $this->renderTrail($trail, $locale === 'ar');
            self::assertStringContainsString('240.00 ILS', $html);
            self::assertStringContainsString('100.00 ILS', $html);
            self::assertStringContainsString('140.00 ILS', $html);
            // Tender currency EUR must never replace authoritative booked_currency ILS.
            self::assertStringNotContainsString('EUR', $html);
            self::assertStringContainsString(lang('UI.moneyTrailPaid'), $html);
            self::assertStringContainsString('<bdi dir="ltr">100.00 ILS</bdi>', $html);
        });
    }

    public function testMixedUsdAndIlsNeverCollapseIntoOneTotal(): void
    {
        $this->bilingual(function (string $locale): void {
            $trail = $this->buildTrail(
                [],
                [
                    ['id' => 1, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-USD',
                        'currency' => 'USD', 'booked_currency' => 'USD', 'total_amount' => '100.00',
                        'amount_paid' => '100.00', 'balance_due' => '0.00', 'payment_status' => 'paid'],
                    ['id' => 2, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-ILS',
                        'currency' => 'ILS', 'booked_currency' => 'ILS', 'total_amount' => '200.00',
                        'amount_paid' => '50.00', 'balance_due' => '150.00', 'payment_status' => 'partial'],
                ],
                [
                    ['id' => 11, 'finance_id' => 1, 'type' => 'payment', 'amount' => '100.00',
                        'booked_unit' => 'USD', 'payment_method' => 'cash', 'payment_date' => '2025-05-01'],
                    ['id' => 12, 'finance_id' => 2, 'type' => 'payment', 'amount' => '50.00',
                        'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-22'],
                ],
                [
                    ['id' => 21, 'finance_id' => 1, 'currency' => 'USD', 'status' => 'void',
                        'provider_share_amount' => '40.00', 'provider_paid_amount' => '0.00', 'provider_balance_due' => '40.00'],
                ]
            );

            $s = $trail['summary'];
            self::assertNull($s['charged']);
            self::assertNull($s['paid']);
            self::assertNull($s['balance_due']);
            self::assertNull($s['net_charged']);
            self::assertSame('100.00 USD · 200.00 ILS', $s['charged_display']);
            self::assertSame('100.00 USD · 50.00 ILS', $s['paid_display']);
            self::assertSame('0.00 USD · 150.00 ILS', $s['balance_due_display']);
            self::assertSame(lang('Finance.providerCurrencyUnavailable'), $s['net_charged_display']);
            self::assertTrue($s['currency_mismatch']);
            self::assertSame([], $s['mismatched_finance_ids']);

            $html = $this->renderTrail($trail, $locale === 'ar');
            self::assertStringContainsString('100.00 USD · 200.00 ILS', $html);
            self::assertStringContainsString('100.00 USD · 50.00 ILS', $html);
            self::assertStringContainsString('0.00 USD · 150.00 ILS', $html);
            self::assertStringNotContainsString('300.00', $html);
            self::assertStringNotContainsString('150.00 ILS · 150.00', $html);
            // Void provider debt must remain 0.00 USD, never raw 40.00 USD.
            self::assertStringContainsString('<bdi dir="ltr">0.00 USD</bdi>', $html);
            self::assertStringContainsString(lang('Finance.totalSettled'), $html);
            self::assertStringContainsString(lang('Finance.providerCurrencyWarning'), $html);
        });
    }

    public function testUnknownCurrencyAndInventoryWithoutUnitNeverUseCurrentClinicCurrency(): void
    {
        $this->bilingual(function (string $locale): void {
            $trail = $this->buildTrail(
                [],
                [['id' => 5, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-UNK',
                    'currency' => 'ILS', 'booked_currency' => null, 'total_amount' => '75.00',
                    'amount_paid' => '75.00', 'balance_due' => '0.00', 'payment_status' => 'paid']],
                [['id' => 15, 'finance_id' => 5, 'type' => 'payment', 'amount' => '75.00',
                    'booked_unit' => '', 'payment_method' => 'cash', 'payment_date' => '2026-12-22']],
                [],
                [['id' => 40, 'treatment_name' => 'Composite', 'usage_date' => '2026-12-22', 'total_cost' => '18.50']]
            );

            $s = $trail['summary'];
            self::assertNull($s['charged']);
            self::assertNull($s['paid']);
            self::assertNull($s['inventory_cost']);
            self::assertTrue($s['currency_mismatch']);
            self::assertStringContainsString(lang('Finance.providerCurrencyUnknown'), $s['charged_display']);
            self::assertStringContainsString(lang('Finance.providerCurrencyUnknown'), $s['paid_display']);
            self::assertStringContainsString(lang('Finance.providerCurrencyUnknown'), $s['inventory_cost_display']);

            $html = $this->renderTrail($trail, $locale === 'ar');
            // Raw tender column 'ILS' must NOT relabel rows lacking booked_currency / booked_unit / cost_unit.
            self::assertStringNotContainsString('75.00 ILS', $html);
            self::assertStringNotContainsString('18.50 ILS', $html);
            self::assertStringContainsString('18.50 ' . lang('Finance.providerCurrencyUnknown'), $html);
            self::assertStringContainsString(lang('UI.moneyTrailInventoryCost'), $html);
        });
    }

    public function testHistoricalParentChildMismatchSuppressesBalanceAndKeepsAdjustmentDistinction(): void
    {
        $this->bilingual(function (string $locale): void {
            $trail = $this->buildTrail(
                [],
                [['id' => 7, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-MIS',
                    'booked_currency' => 'USD', 'total_amount' => '100.00', 'amount_paid' => '50.00',
                    'balance_due' => '50.00', 'payment_status' => 'partial',
                    'correction_position' => ['credited_base' => 20.0, 'patient_credit_base' => 0.0, 'incoming_base' => 0.0, 'outgoing_base' => 0.0]]],
                [
                    ['id' => 17, 'finance_id' => 7, 'type' => 'payment', 'amount' => '50.00',
                        'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-22'],
                    ['id' => 18, 'finance_id' => 7, 'type' => 'adjustment', 'amount' => '10.00',
                        'booked_unit' => 'USD', 'payment_method' => 'other', 'payment_date' => '2026-12-22'],
                ]
            );

            $s = $trail['summary'];
            self::assertSame(100.0, $s['charged']);
            self::assertSame('100.00 USD', $s['charged_display']);
            self::assertNull($s['paid']);
            self::assertSame('50.00 ILS · 10.00 USD', $s['paid_display']);
            self::assertNull($s['balance_due']);
            self::assertSame(lang('Finance.providerCurrencyUnavailable'), $s['balance_due_display']);
            self::assertSame(80.0, $s['net_charged']);
            self::assertSame('80.00 USD', $s['net_charged_display']);
            self::assertTrue($s['currency_mismatch']);
            self::assertSame([7], $s['mismatched_finance_ids']);

            $html = $this->renderTrail($trail, $locale === 'ar');
            self::assertStringContainsString('50.00 ILS · 10.00 USD', $html);
            self::assertStringContainsString(lang('Finance.totalSettled'), $html);
            self::assertStringContainsString(lang('Finance.providerCurrencyWarning'), $html);
            self::assertStringNotContainsString('<dt>' . lang('UI.moneyTrailPaid') . '</dt>', $html);
        });
    }

    public function testCrossCurrencyCreditSuppressesNetChargedAndLegacySummaryNeverAssumesClinicCurrency(): void
    {
        $this->bilingual(function (string $locale): void {
            $trail = $this->buildTrail(
                [],
                [
                    ['id' => 8, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'USD',
                        'total_amount' => '100.00', 'amount_paid' => '0.00', 'balance_due' => '100.00', 'payment_status' => 'pending',
                        'correction_position' => ['credited_base' => 0.0]],
                    ['id' => 9, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                        'total_amount' => '50.00', 'amount_paid' => '0.00', 'balance_due' => '50.00', 'payment_status' => 'pending',
                        'correction_position' => ['credited_base' => 20.0]],
                ]
            );
            self::assertNull($trail['summary']['net_charged']);
            self::assertSame(lang('Finance.providerCurrencyUnavailable'), $trail['summary']['net_charged_display']);

            // A caller passing a raw numeric summary without *_display proof must never render clinic currency.
            $legacyHtml = $this->renderTrail([
                'has_records' => false,
                'summary' => ['charged' => 99.0, 'paid' => 44.0, 'balance_due' => 55.0, 'provider_remaining' => 0.0],
            ], $locale === 'ar');
            self::assertStringContainsString('99.00 ' . lang('Finance.providerCurrencyUnknown'), $legacyHtml);
            self::assertStringContainsString('44.00 ' . lang('Finance.providerCurrencyUnknown'), $legacyHtml);
            self::assertStringContainsString('55.00 ' . lang('Finance.providerCurrencyUnknown'), $legacyHtml);
            self::assertStringNotContainsString('99.00 ILS', $legacyHtml);
            self::assertStringNotContainsString('₪', $legacyHtml);
        });
    }

    public function testCheckoutSettlementAndCompletionOverridePreserveExistingPolicy(): void
    {
        $completion = new \App\Services\AppointmentCheckoutCompletionService();
        $assess = function (array $trail) use ($completion): array {
            $state = \App\Services\AppointmentCheckoutService::settlementState($trail['summary']);
            $assessment = $completion->assessReview([
                'link_basis' => 'explicit',
                'clinical_state' => 'reviewed',
                'billing_state' => 'invoiced',
                'settlement_state' => $state,
                'has_mixed_invoiceable_currencies' => false,
            ]);
            return [$state, $assessment['requires_override'], $assessment['issue_codes']];
        };

        // 1. verified_ils_due_plus_unposted_inventory -> MUST still require balance_due override.
        $case1 = $this->buildTrail(
            [],
            [['id' => 1, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                'total_amount' => '200.00', 'amount_paid' => '100.00', 'balance_due' => '100.00', 'payment_status' => 'partial']],
            [['id' => 11, 'finance_id' => 1, 'type' => 'payment', 'amount' => '100.00', 'booked_unit' => 'ILS']],
            [],
            [['id' => 50, 'total_cost' => '12.00']]
        );
        self::assertTrue($case1['summary']['currency_mismatch']);
        self::assertSame(['balance_due', true, ['balance_due']], $assess($case1));

        // 2. mixed_invoices_positive_due -> MUST still require balance_due override without summing units.
        $case2 = $this->buildTrail(
            [],
            [
                ['id' => 2, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'USD',
                    'total_amount' => '100.00', 'amount_paid' => '50.00', 'balance_due' => '50.00', 'payment_status' => 'partial'],
                ['id' => 3, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                    'total_amount' => '200.00', 'amount_paid' => '200.00', 'balance_due' => '0.00', 'payment_status' => 'paid'],
            ]
        );
        self::assertNull($case2['summary']['balance_due']);
        self::assertSame('50.00 USD · 0.00 ILS', $case2['summary']['balance_due_display']);
        self::assertSame(['balance_due', true, ['balance_due']], $assess($case2));

        // 3. verified_usd_due_plus_mismatched_ils -> MUST still require balance_due override.
        $case3 = $this->buildTrail(
            [],
            [
                ['id' => 4, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'USD',
                    'total_amount' => '50.00', 'amount_paid' => '0.00', 'balance_due' => '50.00', 'payment_status' => 'pending'],
                ['id' => 5, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                    'total_amount' => '80.00', 'amount_paid' => '80.00', 'balance_due' => '0.00', 'payment_status' => 'paid'],
            ],
            [['id' => 15, 'finance_id' => 5, 'type' => 'payment', 'amount' => '80.00', 'booked_unit' => 'EUR']]
        );
        self::assertSame(['balance_due', true, ['balance_due']], $assess($case3));

        // 4. mismatched_invoice_payment with documented positive balance -> summary suppressed, override preserved.
        $case4 = $this->buildTrail(
            [],
            [['id' => 6, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'USD',
                'total_amount' => '100.00', 'amount_paid' => '50.00', 'balance_due' => '50.00', 'payment_status' => 'partial']],
            [['id' => 16, 'finance_id' => 6, 'type' => 'payment', 'amount' => '50.00', 'booked_unit' => 'ILS']]
        );
        self::assertNull($case4['summary']['balance_due']);
        self::assertSame(['balance_due', true, ['balance_due']], $assess($case4));

        // 5. unposted_inventory_no_invoice -> MUST stay no_invoice (no override, no pollution).
        $case5 = $this->buildTrail([], [], [], [], [['id' => 51, 'total_cost' => '10.00']]);
        self::assertSame(['no_invoice', false, []], $assess($case5));

        // 6. verified_ils_settled_plus_unposted_inventory -> MUST stay settled.
        $case6 = $this->buildTrail(
            [],
            [['id' => 7, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                'total_amount' => '200.00', 'amount_paid' => '200.00', 'balance_due' => '0.00', 'payment_status' => 'paid']],
            [['id' => 17, 'finance_id' => 7, 'type' => 'payment', 'amount' => '200.00', 'booked_unit' => 'ILS']],
            [],
            [['id' => 52, 'total_cost' => '15.00']]
        );
        self::assertSame(['settled', false, []], $assess($case6));

        // 7. mixed_invoices_both_settled -> MUST stay settled (not needs_review, no override, sky tone).
        $case7 = $this->buildTrail(
            [],
            [
                ['id' => 8, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'USD',
                    'total_amount' => '100.00', 'amount_paid' => '100.00', 'balance_due' => '0.00', 'payment_status' => 'paid'],
                ['id' => 9, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                    'total_amount' => '200.00', 'amount_paid' => '200.00', 'balance_due' => '0.00', 'payment_status' => 'paid'],
            ]
        );
        self::assertSame(['settled', false, []], $assess($case7));

        // 8. zero_mixed_invoices -> MUST stay no_invoice (no override).
        $case8 = $this->buildTrail(
            [],
            [
                ['id' => 10, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'USD',
                    'total_amount' => '0.00', 'amount_paid' => '0.00', 'balance_due' => '0.00', 'payment_status' => 'paid'],
                ['id' => 11, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                    'total_amount' => '0.00', 'amount_paid' => '0.00', 'balance_due' => '0.00', 'payment_status' => 'paid'],
            ]
        );
        self::assertSame(['no_invoice', false, []], $assess($case8));

        // 9. null_total_invoice_known_unit -> MUST be needs_review and NEVER display 0.00 ILS.
        $case9 = $this->buildTrail(
            [],
            [['id' => 12, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                'total_amount' => null, 'amount' => null, 'amount_paid' => null, 'balance_due' => '0.00', 'payment_status' => 'pending']]
        );
        self::assertNull($case9['summary']['charged']);
        self::assertSame(lang('Finance.providerCurrencyUnavailable'), $case9['summary']['charged_display']);
        self::assertSame(['needs_review', false, []], $assess($case9));
        $case9Html = $this->renderTrail($case9, false);
        $unavailable = lang('Finance.providerCurrencyUnavailable');
        self::assertStringContainsString('<dt>' . lang('UI.moneyTrailCharged') . '</dt><dd><bdi dir="ltr">' . $unavailable . '</bdi></dd>', $case9Html);
        self::assertStringContainsString('<span>' . lang('Finance.totalSettled') . ' <bdi dir="ltr">' . lang('Finance.historicalBalanceUnavailable') . '</bdi></span>', $case9Html);
        self::assertStringContainsString('<td><bdi dir="ltr">' . $unavailable . '</bdi></td>', $case9Html);

        // 10. zero_invoice_known_unit stays distinct from null_total_invoice_known_unit.
        $case10 = $this->buildTrail(
            [],
            [['id' => 13, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'booked_currency' => 'ILS',
                'total_amount' => '0.00', 'amount_paid' => '0.00', 'balance_due' => '0.00', 'payment_status' => 'paid']]
        );
        self::assertSame(0.0, $case10['summary']['charged']);
        self::assertSame('0.00 ILS', $case10['summary']['charged_display']);
        self::assertSame(['no_invoice', false, []], $assess($case10));
        self::assertStringContainsString('<dt>' . lang('UI.moneyTrailCharged') . '</dt><dd><bdi dir="ltr">0.00 ILS</bdi></dd>', $this->renderTrail($case10, false));

        // 11. mismatched invoice row in studio_money_trail hides raw unverified amount_paid/balance_due.
        $case4Html = $this->renderTrail($case4, false);
        self::assertStringNotContainsString('<bdi dir="ltr">50.00 USD</bdi>', $case4Html);
        self::assertStringContainsString(lang('Finance.providerCurrencyUnavailable'), $case4Html);
    }

    public function testSharedCostUnitHelperAndAppointmentSummaryContract(): void
    {
        $recorded = [];
        $builder = new class($recorded) {
            public function __construct(public array &$recorded) {}
            public function select(string $sql, bool $escape = true): self { $this->recorded['select'] = [$sql, $escape]; return $this; }
            public function join(string $table, string $cond, string $type = '', bool $escape = true): self { $this->recorded['join'] = [$table, $cond, $type, $escape]; return $this; }
        };
        \App\Models\InventoryUsageModel::attachCostUnit($builder, '`p_finances`', true);
        self::assertStringContainsString('cogs.deleted_at IS NULL', $recorded['select'][0]);
        self::assertStringContainsString('iu.total_cost > 0', $recorded['select'][0]);
        self::assertStringContainsString('cogs.balance_due = 0', $recorded['select'][0]);
        self::assertStringContainsString('cogs.patient_id = t.patient_id', $recorded['select'][0]);
        self::assertStringContainsString('FROM `p_finances` other_cost', $recorded['join'][1]);
        self::assertSame('left', $recorded['join'][2]);

        $view = (string) file_get_contents(APPPATH . 'Views/appointment/show.php');
        self::assertStringNotContainsString('formatCurrency(', $view);
        self::assertStringContainsString('<bdi dir="ltr"><?= esc($displayVisitMoney($key)) ?></bdi>', $view);
        self::assertStringContainsString('$visitSettledKey=>\'Finance.totalSettled\'', $view);
        self::assertStringContainsString("lang('Finance.providerCurrencyWarning')", $view);

        $service = (string) file_get_contents(APPPATH . 'Services/MoneyTrailService.php');
        self::assertSame(5, substr_count($service, '$this->inventoryUsage('));
        self::assertStringContainsString('InventoryUsageModel::attachCostUnit(', $service);
        $financeController = (string) file_get_contents(APPPATH . 'Controllers/Finance.php');
        self::assertStringContainsString('InventoryUsageModel::attachCostUnit(', $financeController);
        self::assertStringContainsString('$visitSettledKey', $view);
        self::assertStringContainsString("'net_settled'", $view);
    }

    public function testMoneyTrailShowsEffectiveSettlementForLinkedReceipts(): void
    {
        $linkedInvoice = [
            'id' => 400,
            'clinic_id' => 0,
            'transaction_id' => 'INV-WALK-400',
            'transaction_type' => 'invoice',
            'booked_currency' => 'ILS',
            'total_amount' => '400.00',
            'amount_paid' => '0.00',
            'balance_due' => '250.00',
            'payment_status' => 'partial',
            'correction_position' => [
                'incoming_base' => '150.00',
                'effective_settlement' => '150.00',
                'ledger_settled' => '0.00',
                'remaining_base' => '250.00',
            ],
        ];
        $trail = $this->buildTrail([], [$linkedInvoice]);
        $noteLabel = lang('Finance.settledAfterTransfers');

        $panelHtml = view('components/money_trail_panel', [
            'money_trail' => $trail,
            'invoice_positions' => [400 => ['settled' => 0.0, 'due' => 250.0]],
            'is_rtl' => false,
            'return_to' => null,
        ]);
        self::assertStringContainsString('<bdi dir="ltr">0.00 ILS</bdi>', $panelHtml);
        self::assertStringContainsString('<small>' . $noteLabel . ' <bdi dir="ltr">150.00 ILS</bdi></small>', $panelHtml);
        self::assertStringContainsString('<bdi dir="ltr">250.00 ILS</bdi>', $panelHtml);

        $studioHtml = $this->renderTrail($trail, false);
        self::assertStringContainsString('<small>' . $noteLabel . ' <bdi dir="ltr">150.00 ILS</bdi></small>', $studioHtml);

        // Fail closed: unverified due hides effective settlement note.
        $unverifiedHtml = view('components/money_trail_panel', [
            'money_trail' => $trail,
            'invoice_positions' => [400 => ['settled' => null, 'due' => null]],
            'is_rtl' => false,
            'return_to' => null,
        ]);
        self::assertStringNotContainsString($noteLabel, $unverifiedHtml);
        self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), $unverifiedHtml);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['refund', '20.00'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['void', '100.00'])]
    public function testUnlinkedReversalsLeaveGrossAndInvoiceBalanceKnown(string $type, string $amount): void
    {
        $event = ['id' => 1, 'finance_id' => 14, 'transaction_type' => 'payment', 'type' => $type,
            'amount' => $amount, 'booked_unit' => 'ILS', 'payment_date' => '2026-12-20'];
        $receipt = ['id' => 14, 'transaction_type' => 'payment', 'payment_status' => 'paid',
            'total_amount' => '100.00', 'currency' => 'ILS', 'booked_currency' => 'ILS',
            'standalone_receipt_ambiguous' => StandaloneReceiptProjection::hasUnlinkedReversal([], [$event])];
        $invoice = ['id' => 15, 'transaction_type' => 'invoice', 'payment_status' => 'pending',
            'total_amount' => '75.00', 'balance_due' => '75.00', 'booked_currency' => 'ILS'];
        $positions = [15 => ['id' => 15, 'payment_count' => 0, 'remaining' => '75.00', 'currency' => 'ILS', 'history_unknown' => 0]];
        self::assertTrue(StandaloneReceiptProjection::status($receipt)['unknown']);

        $this->bilingual(function (string $locale) use ($receipt, $invoice, $positions, $event): void {
            // The patient ledger lists linked settlements only. The activity trail keeps the raw event.
            $account = FinanceDocumentSummary::patientAccount([$receipt, $invoice], [], $positions, 'ILS', '2026-12-21');
            $trail = $this->buildTrail([], [$receipt, $invoice], [$event]);
            $summary = $trail['summary'];
            $unknown = lang('Finance.historicalBalanceUnavailable');
            self::assertSame([$event], $trail['payment_rows']);
            self::assertSame('100.00 ILS', $account['amounts']['Finance.moneyReceived']);
            self::assertSame('75.00 ILS', $account['amounts']['Finance.balanceDue']);
            self::assertSame(1, $account['open']);
            self::assertSame(100.0, $summary['cash_received']);
            self::assertSame(75.0, $summary['balance_due']);
            self::assertFalse($summary['currency_mismatch']);
            self::assertSame($unknown, $account['amounts']['Finance.refundsAndVoids']);
            self::assertSame($unknown, $account['amounts']['Finance.netCashReceived']);
            foreach (['refunded', 'net_settled'] as $key) {
                self::assertNull($summary[$key]);
                self::assertSame($unknown, $summary[$key . '_display']);
            }
            $html = $this->renderTrail($trail, $locale === 'ar');
            self::assertStringContainsString('<dt>' . lang('UI.moneyTrailReceived') . '</dt><dd><bdi dir="ltr">100.00 ILS</bdi></dd>', $html);
            self::assertStringContainsString('<dt>' . lang('Finance.refund') . ' / ' . lang('Finance.void')
                . '</dt><dd><bdi dir="ltr">' . $unknown . '</bdi></dd>', $html);
            self::assertStringNotContainsString(lang('Finance.providerCurrencyWarning'), $html);
        });
    }

    public function testUnlinkedPaymentWithoutReversalsUsesOnlyItsVerifiedBookingUnit(): void
    {
        $payment = ['id' => 14, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'total_amount' => '100.00'];
        foreach ([['ILS', 'ILS'], [null, 'ILS'], ['ILS', null]] as [$tender, $booked]) {
            $row = $payment + ['currency' => $tender, 'booked_currency' => $booked];
            $amounts = FinanceDocumentSummary::patientAccount([$row], [], [], 'ILS', '2026-12-21')['amounts'];
            $expected = $booked === null ? lang('Finance.historicalBalanceUnavailable') : '100.00 ILS';
            self::assertSame($expected, $amounts['Finance.moneyReceived']);
            self::assertSame($expected, $amounts['Finance.netCashReceived']);
            self::assertSame('—', $amounts['Finance.refundsAndVoids']);
            $summary = $this->buildTrail([], [$row])['summary'];
            self::assertSame($booked === null ? null : 100.0, $summary['net_settled']);
            self::assertSame('—', $summary['refunded_display']);
            self::assertSame($booked === null, $summary['currency_mismatch']);
        }
    }

    public function testFullVoidPartialRefundAndAdjustmentDistinguishNetSettledInBothLocales(): void
    {
        $this->bilingual(function (string $locale): void {
            // 1. Fully voided 200.00 ILS invoice payment must NOT contribute 200.00 to Total Settled.
            $voidedTrail = $this->buildTrail(
                [],
                [['id' => 101, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-VOID',
                    'booked_currency' => 'ILS', 'total_amount' => '200.00', 'amount_paid' => '0.00',
                    'balance_due' => '200.00', 'payment_status' => 'pending']],
                [
                    ['id' => 1, 'finance_id' => 101, 'type' => 'payment', 'amount' => '200.00', 'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-23'],
                    ['id' => 2, 'finance_id' => 101, 'type' => 'void', 'amount' => '200.00', 'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-23'],
                ]
            );
            $vs = $voidedTrail['summary'];
            self::assertSame(200.0, $vs['cash_received']);
            self::assertSame('200.00 ILS', $vs['cash_received_display']);
            self::assertSame(200.0, $vs['refunded']);
            self::assertSame('200.00 ILS', $vs['refunded_display']);
            self::assertSame(0.0, $vs['net_settled']);
            self::assertSame('0.00 ILS', $vs['net_settled_display']);
            $voidHtml = $this->renderTrail($voidedTrail, $locale === 'ar');
            self::assertStringContainsString('<dt>' . lang('Finance.totalSettled') . '</dt><dd><bdi dir="ltr">0.00 ILS</bdi></dd>', $voidHtml);
            self::assertStringContainsString('<dt>' . lang('Finance.grossCollected') . '</dt><dd><bdi dir="ltr">200.00 ILS</bdi></dd>', $voidHtml);
            self::assertStringContainsString('<dt>' . lang('Finance.refund') . ' / ' . lang('Finance.void') . '</dt><dd><bdi dir="ltr">200.00 ILS</bdi></dd>', $voidHtml);
            self::assertStringNotContainsString('<dt>' . lang('Finance.totalSettled') . '</dt><dd><bdi dir="ltr">200.00 ILS</bdi></dd>', $voidHtml);

            // 2. Partial refund on standalone receipt (200.00 original, 50.00 refund) subtracts ONCE -> 150.00 ILS net.
            $partialTrail = $this->buildTrail(
                [],
                [['id' => 202, 'clinic_id' => 0, 'transaction_type' => 'payment', 'transaction_id' => 'REC-WALK-PARTIAL',
                    'booked_currency' => 'ILS', 'total_amount' => '200.00', 'amount_paid' => '200.00',
                    'balance_due' => '0.00', 'payment_status' => 'paid']],
                [['id' => 3, 'finance_id' => 202, 'type' => 'refund', 'amount' => '50.00', 'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-23']]
            );
            $ps = $partialTrail['summary'];
            self::assertSame(200.0, $ps['cash_received']);
            self::assertSame(50.0, $ps['refunded']);
            self::assertSame(150.0, $ps['net_settled']);
            self::assertSame('150.00 ILS', $ps['net_settled_display']);
            $partialHtml = $this->renderTrail($partialTrail, $locale === 'ar');
            self::assertStringContainsString('<dt>' . lang('Finance.totalSettled') . '</dt><dd><bdi dir="ltr">150.00 ILS</bdi></dd>', $partialHtml);
            self::assertStringContainsString('<dt>' . lang('Finance.grossCollected') . '</dt><dd><bdi dir="ltr">200.00 ILS</bdi></dd>', $partialHtml);
            self::assertStringContainsString('<dt>' . lang('Finance.refund') . ' / ' . lang('Finance.void') . '</dt><dd><bdi dir="ltr">50.00 ILS</bdi></dd>', $partialHtml);
            self::assertStringNotContainsString('<dt>' . lang('UI.moneyTrailPaid') . '</dt>', $partialHtml);

            // 3. Non-cash adjustment is distinguished from cash collected.
            $adjTrail = $this->buildTrail(
                [],
                [['id' => 303, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-ADJ',
                    'booked_currency' => 'ILS', 'total_amount' => '150.00', 'amount_paid' => '150.00',
                    'balance_due' => '0.00', 'payment_status' => 'paid']],
                [
                    ['id' => 4, 'finance_id' => 303, 'type' => 'payment', 'amount' => '50.00', 'booked_unit' => 'ILS', 'payment_method' => 'cash', 'payment_date' => '2026-12-23'],
                    ['id' => 5, 'finance_id' => 303, 'type' => 'adjustment', 'amount' => '100.00', 'booked_unit' => 'ILS', 'payment_method' => 'other', 'payment_date' => '2026-12-23'],
                ]
            );
            $as = $adjTrail['summary'];
            self::assertSame(50.0, $as['cash_received']);
            self::assertSame(100.0, $as['noncash_adjustments']);
            self::assertSame(150.0, $as['net_settled']);
            $adjHtml = $this->renderTrail($adjTrail, $locale === 'ar');
            self::assertStringContainsString('<dt>' . lang('Finance.grossCollected') . '</dt><dd><bdi dir="ltr">50.00 ILS</bdi></dd>', $adjHtml);
            self::assertStringContainsString('<dt>' . lang('Finance.noncashWriteOff') . '</dt><dd><bdi dir="ltr">100.00 ILS</bdi></dd>', $adjHtml);
            self::assertStringContainsString('<dt>' . lang('Finance.totalSettled') . '</dt><dd><bdi dir="ltr">150.00 ILS</bdi></dd>', $adjHtml);
            self::assertStringNotContainsString('<dt>' . lang('UI.moneyTrailPaid') . '</dt>', $adjHtml);

            // 4. Applied and released standalone funds never double-count or double-subtract.
            $linkedTrail = $this->buildTrail(
                [],
                [
                    ['id' => 401, 'clinic_id' => 0, 'transaction_type' => 'payment', 'transaction_id' => 'REC-200',
                        'booked_currency' => 'ILS', 'total_amount' => '200.00', 'amount_paid' => '200.00',
                        'balance_due' => '0.00', 'payment_status' => 'paid'],
                    ['id' => 402, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-400',
                        'booked_currency' => 'ILS', 'total_amount' => '400.00', 'amount_paid' => '0.00',
                        'balance_due' => '300.00', 'payment_status' => 'partial',
                        'correction_position' => ['incoming_base' => '100.00', 'effective_settlement' => '100.00', 'ledger_settled' => '0.00', 'remaining_base' => '300.00']],
                ]
            );
            $ls = $linkedTrail['summary'];
            self::assertSame(200.0, $ls['cash_received']);
            self::assertSame(200.0, $ls['net_settled']);
            self::assertSame(100.0, $ls['credit_applied_in']);
            self::assertSame(300.0, $ls['balance_due']);
            $linkedHtml = $this->renderTrail($linkedTrail, $locale === 'ar');
            self::assertStringContainsString('<dt>' . lang('Finance.creditAppliedHere') . '</dt><dd><bdi dir="ltr">100.00 ILS</bdi></dd>', $linkedHtml);

            // 5. Cross-currency or null reversal never cancels across units or turns null into zero.
            $uncertainTrail = $this->buildTrail(
                [],
                [['id' => 501, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-MIX-REV',
                    'booked_currency' => 'ILS', 'total_amount' => '200.00', 'amount_paid' => '0.00',
                    'balance_due' => '200.00', 'payment_status' => 'pending']],
                [
                    ['id' => 6, 'finance_id' => 501, 'type' => 'payment', 'amount' => '200.00', 'booked_unit' => 'ILS'],
                    ['id' => 7, 'finance_id' => 501, 'type' => 'void', 'amount' => '200.00', 'booked_unit' => 'USD'],
                ]
            );
            self::assertNull($uncertainTrail['summary']['net_settled']);
            self::assertSame('200.00 ILS · -200.00 USD', $uncertainTrail['summary']['net_settled_display']);
            self::assertTrue($uncertainTrail['summary']['currency_mismatch']);

            $nullRevTrail = $this->buildTrail(
                [],
                [['id' => 502, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-NULL-REV',
                    'booked_currency' => 'ILS', 'total_amount' => '200.00', 'amount_paid' => '0.00',
                    'balance_due' => '200.00', 'payment_status' => 'pending']],
                [
                    ['id' => 8, 'finance_id' => 502, 'type' => 'payment', 'amount' => '200.00', 'booked_unit' => 'ILS'],
                    ['id' => 9, 'finance_id' => 502, 'type' => 'refund', 'amount' => null, 'booked_unit' => 'ILS'],
                ]
            );
            self::assertNull($nullRevTrail['summary']['net_settled']);
            self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), $nullRevTrail['summary']['net_settled_display']);
        });
    }

    public function testReopenedR10RenderedFindingsAdjFxAndRelease(): void
    {
        $this->bilingual(function (string $locale): void {
            $unavailable = lang('Finance.providerCurrencyUnavailable');

            // INV-R10-ADJ with blank/invalid finance_payments.type must fail closed (never "—" vs "100.00 ILS").
            $blankTypeTrail = $this->buildTrail(
                [],
                [['id' => 5199, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-R10-ADJ',
                    'booked_currency' => 'ILS', 'total_amount' => '300.00', 'amount_paid' => '100.00',
                    'balance_due' => '200.00', 'payment_status' => 'partial']],
                [['id' => 701, 'finance_id' => 5199, 'type' => '', 'payment_method' => 'adjustment',
                    'amount' => '100.00', 'booked_unit' => 'ILS', 'payment_date' => '2026-12-23']]
            );
            self::assertNull($blankTypeTrail['summary']['net_settled']);
            $history = lang('Finance.historicalBalanceUnavailable');
            self::assertNull($blankTypeTrail['summary']['balance_due']);
            self::assertFalse($blankTypeTrail['summary']['currency_mismatch']);
            self::assertSame($history, $blankTypeTrail['summary']['net_settled_display']);
            self::assertSame($history, $blankTypeTrail['summary']['balance_due_display']);
            $blankTypeHtml = $this->renderTrail($blankTypeTrail, $locale === 'ar');
            self::assertStringContainsString('<dt>' . lang('Finance.totalSettled') . '</dt><dd><bdi dir="ltr">' . $history . '</bdi></dd>', $blankTypeHtml);
            self::assertStringNotContainsString($unavailable, $blankTypeHtml);
            self::assertStringNotContainsString('200.00 ILS', $blankTypeHtml);
            self::assertSame(4, substr_count($blankTypeHtml, $history));
            $patientPanel = view('components/money_trail_panel', ['money_trail'=>$blankTypeTrail, 'is_rtl'=>$locale === 'ar']);
            self::assertStringNotContainsString('200.00 ILS', $patientPanel);
            self::assertStringContainsString($history, $patientPanel);
            self::assertStringNotContainsString('<span>' . lang('Finance.totalSettled') . ' <bdi dir="ltr">100.00 ILS</bdi></span>', $blankTypeHtml);
            self::assertStringNotContainsString('<dt>' . lang('Finance.totalSettled') . '</dt><dd><bdi dir="ltr">—</bdi></dd>', $blankTypeHtml);

            // INV-R10-CUR: 200 ILS invoice + 50 USD @ 3.7 payment whose base amount is 50.00 (not 185.00) must NOT show Paid 50.00 ILS.
            $badFxTrail = $this->buildTrail(
                [],
                [['id' => 5202, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-R10-CUR',
                    'currency' => 'ILS', 'booked_currency' => 'ILS', 'total_amount' => '200.00',
                    'amount_paid' => '50.00', 'balance_due' => '150.00', 'payment_status' => 'partial']],
                [['id' => 702, 'finance_id' => 5202, 'type' => 'payment', 'payment_method' => 'cash',
                    'amount' => '50.00', 'currency' => 'USD', 'amount_original' => '50.00', 'exchange_rate' => '3.7',
                    'booked_unit' => 'ILS', 'payment_date' => '2026-12-23']]
            );
            self::assertNull($badFxTrail['summary']['net_settled']);
            self::assertNull($badFxTrail['summary']['balance_due']);
            self::assertTrue($badFxTrail['summary']['currency_mismatch']);
            $badFxHtml = $this->renderTrail($badFxTrail, $locale === 'ar');
            self::assertStringNotContainsString('50.00 ILS', $badFxHtml);
            self::assertStringNotContainsString('185.00 ILS', $badFxHtml);
            self::assertStringContainsString($unavailable, $badFxHtml);
            self::assertStringContainsString(lang('Finance.providerCurrencyWarning'), $badFxHtml);

            // Legitimate FX payment (50 USD @ 3.7 = 185.00 ILS) reconciles and remains visible.
            $goodFxTrail = $this->buildTrail(
                [],
                [['id' => 5210, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-FX-OK',
                    'currency' => 'ILS', 'booked_currency' => 'ILS', 'total_amount' => '200.00',
                    'amount_paid' => '185.00', 'balance_due' => '15.00', 'payment_status' => 'partial']],
                [['id' => 703, 'finance_id' => 5210, 'type' => 'payment', 'payment_method' => 'cash',
                    'amount' => '185.00', 'currency' => 'USD', 'amount_original' => '50.00', 'exchange_rate' => '3.7',
                    'booked_unit' => 'ILS', 'payment_date' => '2026-12-23']]
            );
            self::assertSame(185.0, $goodFxTrail['summary']['net_settled']);
            self::assertSame('185.00 ILS', $goodFxTrail['summary']['net_settled_display']);
            self::assertFalse($goodFxTrail['summary']['currency_mismatch']);

            // Canonical FX rounding (delta 0.02 at rate 5.0, exceeding naive 0.01) stays valid per FinanceSettlementService.
            $bulkRoundedFx = $this->buildTrail(
                [],
                [['id' => 5211, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-FX-BULK',
                    'currency' => 'ILS', 'booked_currency' => 'ILS', 'total_amount' => '100.03',
                    'amount_paid' => '100.03', 'balance_due' => '0.00', 'payment_status' => 'paid']],
                [['id' => 704, 'finance_id' => 5211, 'type' => 'payment', 'payment_method' => 'cash',
                    'amount' => '100.03', 'currency' => 'USD', 'amount_original' => '20.01', 'exchange_rate' => '5.0',
                    'booked_unit' => 'ILS', 'payment_date' => '2026-12-23']]
            );
            self::assertSame(100.03, $bulkRoundedFx['summary']['net_settled']);
            self::assertFalse($bulkRoundedFx['summary']['currency_mismatch']);

            // Exact full foreign-currency void reversing original booked amount (27.03 USD @ 3.7 vs 100.00 ILS, delta 0.01) yields 0.00 ILS net.
            $fullFxVoid = $this->buildTrail(
                [],
                [['id' => 5212, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-FX-VOID',
                    'currency' => 'ILS', 'booked_currency' => 'ILS', 'total_amount' => '100.00',
                    'amount_paid' => '0.00', 'balance_due' => '100.00', 'payment_status' => 'pending']],
                [
                    ['id' => 705, 'finance_id' => 5212, 'type' => 'payment', 'payment_method' => 'cash',
                        'amount' => '100.00', 'currency' => 'USD', 'amount_original' => '27.03', 'exchange_rate' => '3.7',
                        'booked_unit' => 'ILS', 'payment_date' => '2026-12-23'],
                    ['id' => 706, 'finance_id' => 5212, 'type' => 'void', 'payment_method' => 'cash',
                        'amount' => '100.00', 'currency' => 'USD', 'amount_original' => '27.03', 'exchange_rate' => '3.7',
                        'booked_unit' => 'ILS', 'payment_date' => '2026-12-23'],
                ]
            );
            self::assertSame(0.0, $fullFxVoid['summary']['net_settled']);
            self::assertSame('0.00 ILS', $fullFxVoid['summary']['net_settled_display']);
            self::assertFalse($fullFxVoid['summary']['currency_mismatch']);

            // Partial FX refund/void rounding at high rate (100.49 @ 100.0 -> 1.00 original, delta 0.49 <= 1.01) stays valid.
            $partialFxHighRate = $this->buildTrail(
                [],
                [['id' => 5213, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-FX-PART',
                    'currency' => 'ILS', 'booked_currency' => 'ILS', 'total_amount' => '200.00',
                    'amount_paid' => '99.51', 'balance_due' => '100.49', 'payment_status' => 'partial']],
                [
                    ['id' => 707, 'finance_id' => 5213, 'type' => 'payment', 'payment_method' => 'cash',
                        'amount' => '200.00', 'currency' => 'USD', 'amount_original' => '2.00', 'exchange_rate' => '100.0',
                        'booked_unit' => 'ILS', 'payment_date' => '2026-12-23'],
                    ['id' => 708, 'finance_id' => 5213, 'type' => 'refund', 'payment_method' => 'cash',
                        'amount' => '100.49', 'currency' => 'USD', 'amount_original' => '1.00', 'exchange_rate' => '100.0',
                        'booked_unit' => 'ILS', 'payment_date' => '2026-12-23'],
                ]
            );
            self::assertSame(99.51, $partialFxHighRate['summary']['net_settled']);
            self::assertFalse($partialFxHighRate['summary']['currency_mismatch']);

            // Null payment amount must fail closed to unavailable, never zero.
            $nullPayAmt = $this->buildTrail(
                [],
                [['id' => 5214, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-NULL-PAY',
                    'currency' => 'ILS', 'booked_currency' => 'ILS', 'total_amount' => '100.00',
                    'amount_paid' => '0.00', 'balance_due' => '100.00', 'payment_status' => 'pending']],
                [['id' => 709, 'finance_id' => 5214, 'type' => 'payment', 'payment_method' => 'cash',
                    'amount' => null, 'booked_unit' => 'ILS', 'payment_date' => '2026-12-23']]
            );
            self::assertNull($nullPayAmt['summary']['net_settled']);
            self::assertStringContainsString($history, $nullPayAmt['summary']['net_settled_display']);

            // INV-R10-REL: REC-R10-REL status must be localized (never raw lowercase "paid") and show 60 applied / 40 remaining.
            $relTrail = $this->buildTrail(
                [],
                [
                    ['id' => 5201, 'clinic_id' => 0, 'transaction_type' => 'payment', 'transaction_id' => 'REC-R10-REL',
                        'booked_currency' => 'ILS', 'currency' => 'ILS', 'total_amount' => '100.00',
                        'amount_paid' => '100.00', 'balance_due' => '0.00', 'payment_status' => 'paid',
                        'standalone_receipt' => [
                            'currency' => 'ILS', 'original_base' => '100.00', 'void_base' => '0.00',
                            'refund_base' => '0.00', 'net_base' => '100.00',
                            'allocated_base' => '60.00', 'available_base' => '40.00',
                        ]],
                    ['id' => 5200, 'clinic_id' => 0, 'transaction_type' => 'invoice', 'transaction_id' => 'INV-R10-REL',
                        'booked_currency' => 'ILS', 'currency' => 'ILS', 'total_amount' => '300.00',
                        'amount_paid' => '0.00', 'balance_due' => '240.00', 'payment_status' => 'partial',
                        'correction_position' => [
                            'incoming_base' => '60.00', 'effective_settlement' => '60.00',
                            'ledger_settled' => '0.00', 'remaining_base' => '240.00',
                        ]],
                ]
            );
            $relHtml = $this->renderTrail($relTrail, $locale === 'ar');
            foreach (['moneyTrailReceived'=>100, 'moneyTrailApplied'=>60, 'moneyTrailUnapplied'=>40, 'moneyTrailBalanceDue'=>240] as $key=>$amount) {
                self::assertStringContainsString('<dt>' . lang('UI.' . $key) . '</dt><dd><bdi dir="ltr">' . $amount . '.00 ILS</bdi></dd>', $relHtml);
            }
            self::assertStringNotContainsString('<dt>' . lang('UI.moneyTrailPaid') . '</dt>', $relHtml);
            self::assertStringNotContainsString('<td>paid</td>', $relHtml);
            self::assertStringContainsString(lang('Finance.paid'), $relHtml);
            self::assertStringContainsString('<bdi dir="ltr">60.00 ILS</bdi>', $relHtml);
            self::assertStringContainsString('<bdi dir="ltr">40.00 ILS</bdi>', $relHtml);
            self::assertStringContainsString('<bdi dir="ltr">240.00 ILS</bdi>', $relHtml);
            self::assertSame(100.0, $relTrail['summary']['cash_received']);
            self::assertSame(100.0, $relTrail['summary']['net_settled']);
            $rows = $relTrail['finance_rows'];
            $refunded = $rows[0];
            $refunded['standalone_receipt'] = [
                'refund_base'=>'10.00', 'net_base'=>'90.00', 'available_base'=>'30.00',
            ] + $refunded['standalone_receipt'];
            $receiptRefund = ['finance_id'=>5201, 'transaction_type'=>'payment', 'type'=>'refund', 'amount'=>'10.00', 'booked_unit'=>'ILS'];
            $partial = $this->buildTrail([], [$refunded, $rows[1]], [$receiptRefund]);
            $partialHtml = $this->renderTrail($partial, $locale === 'ar');
            self::assertSame(90.0, $partial['summary']['net_settled']);
            self::assertStringNotContainsString('<dt>' . lang('Finance.totalSettled') . '</dt>', $partialHtml);
            self::assertStringNotContainsString('<dt>' . lang('UI.moneyTrailDirectSettlement') . '</dt>', $partialHtml);
            foreach (['moneyTrailReceived'=>100, 'moneyTrailApplied'=>60, 'moneyTrailUnapplied'=>30, 'moneyTrailBalanceDue'=>240] as $key=>$amount) {
                self::assertStringContainsString('<dt>' . lang('UI.' . $key) . '</dt><dd><bdi dir="ltr">' . $amount . '.00 ILS</bdi></dd>', $partialHtml);
            }

            // A reversal belongs to its own parent, even when both kinds of receipts appear together.
            $direct = ['finance_id'=>5200, 'transaction_type'=>'invoice', 'type'=>'payment', 'amount'=>'50.00', 'booked_unit'=>'ILS'];
            foreach (['payment'=>50, 'refund'=>35, 'void'=>0] as $operation=>$net) {
                $invoice = $rows[1];
                $invoice['amount_paid'] = $net;
                $invoice['balance_due'] = 240 - $net;
                $invoice['correction_position'] = ['incoming_base'=>60, 'ledger_settled'=>$net,
                    'effective_settlement'=>60 + $net, 'remaining_base'=>240 - $net];
                $payments = [$direct];
                if ($operation !== 'payment') {
                    $payments[] = ['type'=>$operation, 'amount'=>50 - $net] + $direct;
                    $payments[] = $receiptRefund;
                }
                $mixed = $this->buildTrail([], [$operation === 'payment' ? $rows[0] : $refunded, $invoice], $payments);
                $mixedHtml = $this->renderTrail($mixed, $locale === 'ar');
                foreach (['moneyTrailReceived'=>150, 'moneyTrailDirectSettlement'=>$net, 'moneyTrailApplied'=>60,
                    'moneyTrailUnapplied'=>$operation === 'payment' ? 40 : 30, 'moneyTrailBalanceDue'=>240 - $net] as $key=>$amount) {
                    self::assertStringContainsString('<dt>' . lang('UI.' . $key) . '</dt><dd><bdi dir="ltr">' . $amount . '.00 ILS</bdi></dd>', $mixedHtml);
                }
                self::assertStringNotContainsString('<dt>' . lang('Finance.totalSettled') . '</dt>', $mixedHtml);
                self::assertStringNotContainsString('<dt>' . lang('Finance.creditAppliedHere') . '</dt>', $mixedHtml);
            }
            $mismatch = $this->buildTrail([], $rows, [['booked_unit'=>'USD'] + $direct]);
            self::assertNull($mismatch['summary']['direct_settlement']);
            self::assertNull($mismatch['summary']['balance_due']);
            $rows[0]['standalone_receipt']['available_base'] = null;
            $unknown = $this->buildTrail([], $rows)['summary'];
            self::assertNull($unknown['receipt_applied']);
            self::assertNull($unknown['receipt_unapplied']);
            self::assertSame($history, $unknown['receipt_unapplied_display']);
            self::assertFalse($unknown['currency_mismatch']);
            $rows[1]['balance_due'] = '0.00';
            $rows[1]['correction_position'] = ['incoming_base'=>'300.00', 'effective_settlement'=>'300.00'];
            $visit = $this->buildTrail([], [$rows[1]], context: 'appointment_checkout')['summary'];
            self::assertSame('300.00 ILS', $visit['credit_applied_in_display']);
            self::assertSame('0.00 ILS', $visit['balance_due_display']);
            self::assertSame(0.0, $visit['cash_received']);
            $earlier = $this->renderTrail($this->buildTrail([], [$rows[1]]), $locale === 'ar');
            self::assertStringContainsString('<dt>' . lang('Finance.creditAppliedHere') . '</dt><dd><bdi dir="ltr">300.00 ILS</bdi></dd>', $earlier);
            self::assertStringNotContainsString('<dt>' . lang('UI.moneyTrailReceived') . '</dt>', $earlier);
            self::assertStringNotContainsString('<dt>' . lang('Finance.totalSettled') . '</dt>', $earlier);
        });
    }
}
