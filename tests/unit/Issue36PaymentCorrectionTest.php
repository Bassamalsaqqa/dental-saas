<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\FinancePaymentModel;
use App\Services\ReceiptAllocation;
use App\Services\StandaloneReceiptProjection;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Pure synthetic regressions for Issue #36 and its live Arabic walkthrough follow-up:
 * - Case A: invoice settlement rows target exact #receipt-<id> with Correct payment and clear omissions.
 * - Case B: 3 paid payment docs (ordinary paused, exam-linked, unlinked reversal) + unknown invoice status,
 *           detail restriction panel visibility, and Edit vs correction policy parity.
 * - Case C: validated local return_to preservation across receipt corrections and bilingual EN/AR parity.
 */
final class Issue36PaymentCorrectionTest extends CIUnitTestCase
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

    public function testRestrictionReasonKeyMapsEveryInspectCodeToSpecificLocalizedKey(): void
    {
        self::assertTrue(method_exists(ReceiptAllocation::class, 'restrictionReasonKey'));

        $cases = [
            'already_voided' => 'alreadyVoided',
            'receipt_links_disabled' => 'writesDisabled',
            'has_clinical_link' => 'reasonClinicalLink',
            'has_provider_payouts' => 'reasonProviderPayout',
            'has_unlinked_payments' => 'reasonUnlinkedPayments',
            'ambiguous_legacy_refund' => 'evidence_review_patient_refunds',
            'currency_unverified' => 'reasonCurrencyUnverified',
            'fx_converted' => 'reasonFxConverted',
            'has_discount_or_tax' => 'reasonDiscountOrTax',
            'unsupported_method' => 'reasonUnsupportedMethod',
            'invalid_receipt_date' => 'reasonInvalidDate',
            'future_receipt_date' => 'reasonFutureDate',
            'ledger_mismatch' => 'reasonLedgerMismatch',
            'invalid_status' => 'reasonInvalidStatus',
            'invalid_link_history' => 'reasonInvalidHistory',
            'classified_separate_income' => 'class_classified_income',
            'historical_unclassified' => 'class_unclassified_historical',
            'classification_terms_changed' => 'reasonClassificationChanged',
            'unexpected_future_code' => 'restricted',
            null => 'restricted',
        ];
        foreach ($cases as $code => $expected) {
            self::assertSame($expected, ReceiptAllocation::restrictionReasonKey($code === '' ? null : $code), "Code: {$code}");
        }

        $en = require APPPATH . 'Language/en/ReceiptLink.php';
        $ar = require APPPATH . 'Language/ar/ReceiptLink.php';
        foreach (array_unique(array_values($cases)) as $key) {
            self::assertArrayHasKey($key, $en, "EN missing ReceiptLink.{$key}");
            self::assertArrayHasKey($key, $ar, "AR missing ReceiptLink.{$key}");
        }
    }

    public function testLiveArabicPatternExplainsThreePaidPaymentsAndUnknownInvoice(): void
    {
        self::assertTrue(method_exists(ReceiptAllocation::class, 'ledgerPaymentRestriction'));

        $basePayment = [
            'id' => 101,
            'transaction_type' => 'payment',
            'payment_status' => 'paid',
            'total_amount' => '150.00',
            'currency' => 'ILS',
            'booked_currency' => 'ILS',
        ];

        // 1. Ordinary payment when receipt links writes are paused.
        $ordinaryPaused = StandaloneReceiptProjection::status($basePayment, 'ILS');
        self::assertSame(
            'writesDisabled',
            ReceiptAllocation::ledgerPaymentRestriction($basePayment, $ordinaryPaused, false, true, false, false)
        );

        // 2. Examination-linked payment.
        $examLinked = ['id' => 102, 'examination_id' => 55] + $basePayment;
        self::assertSame(
            'reasonClinicalLink',
            ReceiptAllocation::ledgerPaymentRestriction($examLinked, $ordinaryPaused, true, true, true, false)
        );

        // 3. Payment with unlinked reversal (shows historicalBalanceUnavailable on detail).
        $unlinkedRev = ['id' => 103, 'standalone_receipt_ambiguous' => true] + $basePayment;
        $unlinkedStatus = StandaloneReceiptProjection::status($unlinkedRev, 'ILS');
        self::assertSame('unknown', $unlinkedStatus['key']);
        self::assertSame(
            'reasonUnlinkedPayments',
            ReceiptAllocation::ledgerPaymentRestriction($unlinkedRev, $unlinkedStatus, true, true, true, false)
        );

        // 4. View-only role.
        self::assertSame(
            'reasonViewOnly',
            ReceiptAllocation::ledgerPaymentRestriction($basePayment, $ordinaryPaused, false, false, true, false)
        );

        // 5. Impersonating / global_mode session.
        self::assertSame(
            'reasonSessionRestricted',
            ReceiptAllocation::ledgerPaymentRestriction($basePayment, $ordinaryPaused, false, true, true, true)
        );

        // 6. Eligible payment returns null (no omission reason).
        self::assertNull(
            ReceiptAllocation::ledgerPaymentRestriction($basePayment, $ordinaryPaused, true, true, true, false)
        );

        // 7. Voided payment returns alreadyVoided.
        $voided = $basePayment + [
            'standalone_receipt' => [
                'currency' => 'ILS', 'original_base' => '150.00', 'void_base' => '150.00',
                'refund_base' => '0.00', 'net_base' => '0.00', 'allocated_base' => '0.00', 'available_base' => '0.00',
            ],
        ];
        self::assertSame(
            'alreadyVoided',
            ReceiptAllocation::ledgerPaymentRestriction($voided, StandaloneReceiptProjection::status($voided, 'ILS'), true, true, true, false)
        );
    }

    public function testDirectEditLockReasonDistinguishesLinkedClassifiedUnlinkedAndOrdinary(): void
    {
        self::assertTrue(method_exists(ReceiptAllocation::class, 'directEditLockReason'));

        $makeDb = function (array $tables) {
            $fakeResult = static fn(array $rows) => new class($rows) {
                public function __construct(private array $rows) {}
                public function getResultArray(): array { return $this->rows; }
                public function getRowArray(): ?array { return $this->rows[0] ?? null; }
            };
            $fakeBuilder = static function (string $table, array $rows) use ($fakeResult) {
                return new class($table, $rows, $fakeResult) {
                    public function __construct(private string $table, private array $rows, private $mk) {}
                    public function select(...$a): self { return $this; }
                    public function where(...$a): self { return $this; }
                    public function orWhere(...$a): self { return $this; }
                    public function groupStart(): self { return $this; }
                    public function groupEnd(): self { return $this; }
                    public function orderBy(...$a): self { return $this; }
                    public function limit(...$a): self { return $this; }
                    public function getCompiledSelect(): string { return 'SELECT * FROM ' . $this->table; }
                    public function get() { return ($this->mk)($this->rows); }
                };
            };
            $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
            $db->method('tableExists')->willReturnCallback(static fn(string $t): bool => array_key_exists($t, $tables));
            $db->method('table')->willReturnCallback(static fn(string $t) => $fakeBuilder($t, $tables[$t] ?? []));
            $db->method('query')->willReturnCallback(static function (string $sql) use ($tables, $fakeResult) {
                foreach ($tables as $name => $rows) {
                    if (str_contains($sql, $name)) {
                        return $fakeResult($rows);
                    }
                }
                return $fakeResult([]);
            });
            return $db;
        };

        $payment = ['id' => 50, 'clinic_id' => 7, 'transaction_type' => 'payment'];
        $invoice = ['id' => 51, 'clinic_id' => 7, 'transaction_type' => 'invoice'];

        self::assertNull(ReceiptAllocation::directEditLockReason($makeDb([
            'finance_receipt_links' => [],
            'finance_payments' => [],
            'activity_logs' => [],
        ]), 7, $invoice));

        foreach (['refund', 'adjustment'] as $type) {
            $row = ['transaction_type' => $type] + $payment;
            self::assertSame('direct_history', ReceiptAllocation::directEditLockReason($makeDb([]), 7, $row));
        }
        foreach (['contract' => 'reasonContractLink', 'legacy_import' => 'reasonSourceLink'] as $source => $key) {
            $row = $payment + ['source_entity_type' => $source];
            self::assertSame($key, ReceiptAllocation::restrictionReasonKey('has_clinical_link', $row));
            self::assertSame($key, ReceiptAllocation::editLockMessageKey(
                ReceiptAllocation::directEditLockReason($makeDb([]), 7, $row)
            ));
        }

        self::assertSame('posted', ReceiptAllocation::directEditLockReason($makeDb([
            'finance_receipt_links' => [],
            'finance_payments' => [],
            'activity_logs' => [],
        ]), 7, $payment));

        self::assertSame('linked', ReceiptAllocation::directEditLockReason($makeDb([
            'finance_receipt_links' => [['id' => 1]],
            'finance_payments' => [],
            'activity_logs' => [],
        ]), 7, $payment));

        self::assertSame('unlinked_payments', ReceiptAllocation::directEditLockReason($makeDb([
            'finance_receipt_links' => [],
            'finance_payments' => [['id' => 9]],
            'activity_logs' => [],
        ]), 7, $payment));

        self::assertSame('classified', ReceiptAllocation::directEditLockReason($makeDb([
            'finance_receipt_links' => [],
            'finance_payments' => [],
            'activity_logs' => [['id' => 77]],
        ]), 7, $payment));

        self::assertSame('clinical_linked', ReceiptAllocation::directEditLockReason($makeDb([
            'finance_receipt_links' => [],
            'finance_payments' => [],
            'activity_logs' => [],
        ]), 7, $payment + ['examination_id' => 14]));

        self::assertSame('clinical_linked', ReceiptAllocation::directEditLockReason($makeDb([
            'finance_receipt_links' => [],
            'finance_payments' => [],
            'activity_logs' => [],
        ]), 7, $payment + ['source_entity_type' => 'treatment']));

        self::assertSame('locked', ReceiptAllocation::editLockMessageKey('linked'));
        self::assertSame('unlinkedEditLocked', ReceiptAllocation::editLockMessageKey('unlinked_payments'));
        self::assertSame('clinicalEditLocked', ReceiptAllocation::editLockMessageKey('clinical_linked'));
        self::assertSame('postedEditLocked', ReceiptAllocation::editLockMessageKey('posted'));
        self::assertSame('classificationEditLocked', ReceiptAllocation::editLockMessageKey('classified'));
    }

    public function testPatientFinancesWorkspaceTargetsExactSettlementReceiptsAndExplainsOmissions(): void
    {
        $this->bilingual(function (string $locale): void {
            $data = [
                'patient' => ['id' => 12, 'patient_id' => 'P-012'],
                'patientContextReturnTo' => 'patient/12',
                'isRtl' => $locale === 'ar',
                'finances' => [],
                'patient_account' => ['amounts' => []],
                'openInvoicesCount' => 0,
                'v4Can' => static fn(string $mod, string $act): bool => $mod === 'finance' && in_array($act, ['view', 'edit'], true),
                'financialLedgerRows' => [
                    [
                        'row_kind' => 'settlement',
                        'row_id' => 'settlement-301',
                        'payment_id' => 301,
                        'finance_id' => 90,
                        'document_date' => '2026-12-23',
                        'document_date_iso' => '2026-12-23',
                        'timestamp' => 1766448000,
                        'record_label' => lang('Finance.payment'),
                        'record_note' => 'INV-90',
                        'reference' => 'INV-90',
                        'amount' => 100.0,
                        'booked_unit' => 'ILS',
                        'method_label' => lang('Finance.cash'),
                        'status_label' => lang('Finance.payment'),
                        'status_key' => 'recorded',
                        'can_pay' => false,
                        'can_correct' => false,
                        'can_correct_settlement' => true,
                        'restriction_reason' => null,
                        'clinical_sources' => [],
                        'provider_payouts' => [],
                    ],
                    [
                        'row_kind' => 'settlement',
                        'row_id' => 'settlement-302',
                        'payment_id' => 302,
                        'finance_id' => 90,
                        'document_date' => '2026-12-23',
                        'document_date_iso' => '2026-12-23',
                        'timestamp' => 1766448000,
                        'record_label' => lang('Finance.payment'),
                        'record_note' => 'INV-90',
                        'reference' => 'INV-90',
                        'amount' => 100.0,
                        'booked_unit' => 'ILS',
                        'method_label' => lang('Finance.cash'),
                        'status_label' => lang('Finance.payment'),
                        'status_key' => 'recorded',
                        'can_pay' => false,
                        'can_correct' => false,
                        'can_correct_settlement' => true,
                        'restriction_reason' => null,
                        'clinical_sources' => [],
                        'provider_payouts' => [],
                    ],
                    [
                        'row_kind' => 'finance',
                        'row_id' => 'finance-91',
                        'finance_id' => 91,
                        'document_date' => '2026-12-20',
                        'document_date_iso' => '2026-12-20',
                        'timestamp' => 1766188800,
                        'record_label' => lang('Finance.invoice'),
                        'record_note' => 'Crown',
                        'reference' => 'INV-91',
                        'amount' => 400.0,
                        'booked_unit' => 'ILS',
                        'method_label' => lang('Finance.cash'),
                        'status_label' => lang('Finance.unknown'),
                        'status_key' => 'unknown',
                        'can_pay' => false,
                        'can_correct' => false,
                        'restriction_reason' => lang('ReceiptLink.invoiceBalanceUnavailableReason'),
                        'clinical_sources' => [],
                        'provider_payouts' => [],
                    ],
                    [
                        'row_kind' => 'finance',
                        'row_id' => 'finance-92',
                        'finance_id' => 92,
                        'document_date' => '2026-12-19',
                        'document_date_iso' => '2026-12-19',
                        'timestamp' => 1766102400,
                        'record_label' => lang('Finance.payment'),
                        'record_note' => 'Unlinked reversal',
                        'reference' => 'PAY-92',
                        'amount' => 150.0,
                        'booked_unit' => 'ILS',
                        'method_label' => lang('Finance.cash'),
                        'status_label' => lang('Finance.historicalBalanceUnavailable'),
                        'status_key' => 'unknown',
                        'can_pay' => false,
                        'can_correct' => false,
                        'restriction_reason' => lang('ReceiptLink.reasonUnlinkedPayments'),
                        'clinical_sources' => [],
                        'provider_payouts' => [],
                    ],
                ],
                'money_trail' => ['has_records' => false],
            ];
            $data['finances'] = [['id'=>93]];
            $data['eligibleInvoices'] = [94=>'8,600.00 ILS'];
            $data['patient_account'] = [
                'amounts'=>['Finance.balanceDue'=>'8,600.00 ILS', 'Finance.moneyReceived'=>'1,690.00 ILS'],
                'net_cents'=>691000, 'available_cents'=>169000, 'unit'=>'ILS', 'receipt_credits'=>[93=>80000],
            ];
            $data['financialLedgerRows'][] = [
                'row_id'=>'finance-93', 'finance_id'=>93, 'can_correct'=>true, 'restriction_reason'=>null,
                'operations'=>['apply','release','refund','void'], 'collection_date'=>'2026-09-19', 'posting_date'=>'2026-09-20',
                'status_key'=>'paid', 'status_label'=>lang('Finance.paid'),
            ] + $data['financialLedgerRows'][3];
            ob_start();
            (static function (array $__data): void {
                extract($__data, EXTR_SKIP);
                require APPPATH . 'Views/patient/partials/workspace_finances.php';
            })($data);
            $html = (string) ob_get_clean();

            // Distinct receipt anchors for two equal same-day invoice payments.
            $decoded = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            self::assertStringContainsString('finance/90?return_to=patient%2F12%3Ftab%3Dfinances#receipt-301', $decoded);
            self::assertStringContainsString('finance/90?return_to=patient%2F12%3Ftab%3Dfinances#receipt-302', $decoded);
            self::assertStringContainsString('correct_receipt=301#receipt-301', $decoded);
            self::assertStringContainsString('correct_receipt=302#receipt-302', $decoded);
            self::assertStringContainsString('receipt_action=refund&correct_receipt=301#receipt-301', $decoded);
            self::assertStringNotContainsString('receipt_action=void&correct_receipt=301', $decoded);
            self::assertStringContainsString('finance/93?return_to=patient%2F12%3Ftab%3Dfinances&correct=1&receipt_action=apply#receipt-links', $decoded);
            self::assertStringContainsString(lang('Finance.patientOwes'), $html);
            foreach (['release','refund','void'] as $operation) {
                self::assertStringContainsString("receipt_action=$operation#receipt-links", $decoded);
            }
            self::assertStringContainsString(lang('Finance.collectedOn'), $html);
            self::assertStringContainsString(lang('Finance.postedOn'), $html);
            foreach (['6,910.00','8,600.00','1,690.00'] as $amount) {
                self::assertStringContainsString('<bdi dir="ltr">' . $amount . ' ILS</bdi>', $html);
            }
            // Localized omission reasons visible directly on the rows.
            self::assertStringContainsString(lang('ReceiptLink.invoiceBalanceUnavailableReason'), $html);
            self::assertStringContainsString(lang('ReceiptLink.reasonUnlinkedPayments'), $html);
            // Exact receipt ID preserved in row data-href.
            self::assertStringContainsString('data-href="', $html);
            self::assertStringContainsString('#receipt-301', $decoded);
            self::assertStringContainsString('#receipt-302', $decoded);
        });
    }

    public function testReplacementReviewShowsBothAccountsRetainedAmountAndFinalDue(): void
    {
        $this->bilingual(function (): void {
            $preview = [
                'identity'=>['P7','Synthetic','Family'],'operation'=>'void','number'=>'R3','unit'=>'ILS',
                'amount'=>'75.00','reason'=>'Correction','liquidity_account'=>'safe_cash','payment_method'=>'cash',
                'replacement'=>['kind'=>'replace','identity'=>['P7','Synthetic','Family'],'amount'=>'70.00',
                    'method'=>'card','account'=>'bank','date'=>'2026-12-25','available'=>'0.00','retained_cents'=>[12=>7000]],
                'released_links'=>[['invoice_id'=>12,'invoice_number'=>'INV12','amount'=>'75.00']],
                'changes'=>[12=>['number'=>'INV12','before'=>'0.00','after'=>'5.00']],
            ];
            $html = view('finance/partials/receipt_link', [
                'record'=>['id'=>93,'clinic_id'=>7,'transaction_type'=>'payment','currency'=>'ILS'],
                'panel'=>['review'=>['preview'=>$preview,'input'=>['key'=>str_repeat('a',32)]],
                    'can_edit'=>true,'writes_enabled'=>true],
                'clinic_today'=>'2026-12-25','liquidity_account_options'=>['safe_cash'=>'Drawer A','bank'=>''],
            ]);
            foreach (['Drawer A',lang('Finance.liquidityAccount.bank'),'INV12','75.00 ILS','70.00 ILS','0.00 ILS','5.00 ILS',
                lang('ReceiptLink.appliedAfter'),lang('ReceiptLink.replacementCredit')] as $visible) {
                self::assertStringContainsString($visible,$html);
            }
            self::assertStringNotContainsString(lang('ReceiptLink.releasedLinksHeading'),$html);
        });
    }

    public function testEditDistinguishesRetainedLinksFromTransferAndVoid(): void
    {
        $this->bilingual(function (): void {
            foreach ([[11=>5000], [11=>5000,12=>2000]] as $linked) {
                $html = view('finance/partials/receipt_link', [
                    'record'=>['id'=>93,'clinic_id'=>7,'transaction_type'=>'payment','currency'=>'ILS',
                        'total_amount'=>'80.00','payment_method'=>'cash','paid_date'=>'2026-12-25'],
                    'panel'=>['funds'=>['free'=>8000-array_sum($linked),'linked'=>$linked,'refunded'=>0,'void'=>false],
                        'total'=>8000,'unit'=>'ILS','clinic_today'=>'2026-12-25','choices'=>['rows'=>[]],
                        'can_edit'=>true,'writes_enabled'=>true,'can_replace'=>true,'operations'=>['void']],
                ]);
                foreach (['replace'=>count($linked) === 1 ? 'retainSingle' : 'retainSplit',
                    'transfer'=>'transferWillRestore','void'=>'voidWillRestore'] as $op=>$label) {
                    self::assertSame(1,preg_match('~data-rl-form="'.$op.'".*?</form>~s',$html,$form));
                    self::assertStringContainsString(lang('ReceiptLink.'.$label),$form[0]);
                    if ($op !== 'void') self::assertStringNotContainsString(lang('ReceiptLink.voidWillRestore'),$form[0]);
                }
            }
        });
    }

    public function testReceiptLinkPanelPreservesReturnToAndRendersRestrictedUnlinkedReason(): void
    {
        $this->bilingual(function (string $locale): void {
            $returnTo = 'patient/12?tab=finances&ledger_page=2';
            $html = view('finance/partials/receipt_link', [
                'record' => ['id' => 92, 'clinic_id' => 7, 'transaction_type' => 'payment', 'currency' => 'ILS'],
                'panel' => [
                    'restricted' => true,
                    'restricted_reason' => 'reasonUnlinkedPayments',
                    'evidence_needed' => 'manager_reconciliation',
                    'reviewer_role' => 'clinic_manager',
                    'history' => [],
                    'writes_enabled' => false,
                    'can_edit' => true,
                    'return_to' => $returnTo,
                ],
                'can_edit' => true,
                'clinic_today' => '2026-12-25',
                'liquidity_account_options' => [],
            ]);
            self::assertStringContainsString(lang('ReceiptLink.restrictedTitle'), $html);
            self::assertStringContainsString(lang('ReceiptLink.reasonUnlinkedPayments'), $html);
            self::assertStringContainsString(lang('ReceiptLink.reconcileEvidence'), $html);
            self::assertStringContainsString(lang('ReceiptLink.reviewer_clinic_manager'), $html);
            self::assertStringNotContainsString('data-rl-form=', $html);

            $formHtml = view('finance/partials/receipt_link', [
                'record' => ['id' => 93, 'clinic_id' => 7, 'transaction_type' => 'payment', 'currency' => 'ILS', 'paid_date' => '2026-12-25', 'transaction_date' => '2026-12-25'],
                'panel' => [
                    'funds' => ['free' => 10000, 'linked' => [], 'refunded' => 0, 'refundable' => 10000, 'void' => false],
                    'total' => 10000,
                    'unit' => 'ILS',
                    'can_edit' => true,
                    'writes_enabled' => true,
                    'operations' => ['apply', 'void'],
                    'choices' => [
                        'rows' => [['id' => 10, 'number' => 'INV-10', 'date' => '2026-12-25', 'due' => '100.00', 'eligible' => true]],
                        'page' => 1, 'pages' => 2, 'count' => 120,
                    ],
                    'history' => [],
                    'return_to' => $returnTo,
                ],
                'can_edit' => true,
                'clinic_today' => '2026-12-25',
                'liquidity_account_options' => [],
            ]);
            $decodedForm = html_entity_decode($formHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            self::assertStringContainsString('name="return_to" value="' . $returnTo . '"', $decodedForm);
            self::assertStringContainsString('return_to=' . rawurlencode($returnTo), $decodedForm);
        });
    }

    public function testControllerPreservesReturnToInReceiptLinkRedirectsAndEnforcesEditLock(): void
    {
        $financeController = (string) file_get_contents(APPPATH . 'Controllers/Finance.php');

        // handleReceiptLink sanitizes and propagates return_to.
        $start = strpos($financeController, 'private function handleReceiptLink(');
        $end = strpos($financeController, 'private function buildReceiptPanel(', $start);
        $handleMethod = substr($financeController, $start, $end - $start);
        self::assertStringContainsString('return_to', $handleMethod);
        self::assertStringContainsString('sanitizeInternalReturnTo', $handleMethod);

        // Finance::update enforces directEditLockReason for unlinked_payments as well as linked/classified.
        $updStart = strpos($financeController, 'public function update($id)');
        $updEnd = strpos($financeController, 'private function editExpense(', $updStart);
        $updateMethod = substr($financeController, $updStart, $updEnd - $updStart);
        self::assertStringContainsString('directEditLockReason', $updateMethod);
        self::assertStringContainsString('editLockMessageKey', $updateMethod);

        // Finance::show reads correct_receipt; show.php consumes $selected_receipt_id and renders targeted choices.
        self::assertStringContainsString("getGet('correct_receipt')", $financeController);
        $showView = (string) file_get_contents(APPPATH . 'Views/finance/show.php');
        self::assertStringContainsString('$selected_receipt_id', $showView);
        self::assertStringContainsString('data-preselect-receipt', $showView);
        self::assertStringContainsString('enteredByMistake', $showView);
        self::assertStringContainsString('returnMoneyToPatient', $showView);

        // Shared posted-record policy wired in API service too.
        $apiService = (string) file_get_contents(APPPATH . 'Services/FinanceApiMutationService.php');
        self::assertStringContainsString('ReceiptAllocation::directEditLockReason(', $apiService);
        self::assertStringContainsString('ReceiptAllocation::editLockMessageKey(', $apiService);

        // Targeted refund binds explicit expected_receipt_id (never a mutable boolean).
        $refStart = strpos($financeController, 'private function reverseInvoicePayment(');
        $refEnd = strpos($financeController, 'private function prepareVoid(', $refStart);
        $refundMethod = substr($financeController, $refStart, $refEnd - $refStart);
        self::assertStringContainsString('expected_receipt_id', $refundMethod);
        self::assertStringContainsString('$selectedId !== $expectedReceiptId', $refundMethod);
        self::assertStringContainsString('selectedReceiptStale', $refundMethod);

        // Metadata-only edit uses locked original $before for audit identity, never stripped metadata fields.
        self::assertStringContainsString("\$auditPatientId = (int) (\$before['patient_id']", $updateMethod);
        self::assertStringContainsString("\$auditType = (string) (\$before['transaction_type']", $updateMethod);
        self::assertStringNotContainsString("\$financeData['patient_id']", substr($updateMethod, strpos($updateMethod, 'logFinanceActivity') - 450, 500));

        // reverseTransfer propagates sanitized return_to.
        $rtStart = strpos($financeController, 'public function reverseTransfer($id)');
        $rtMethod = substr($financeController, $rtStart);
        self::assertStringContainsString('return_to', $rtMethod);
        self::assertStringContainsString('sanitizeInternalReturnTo', $rtMethod);
    }

    public function testAccountingCounterexampleTwoFiftyReceiptsWithRefundAndAdjustment(): void
    {
        // Invoice receipts #11 and #12 each 50.00, refund 20.00 against #12, adjustment 10.00.
        // Net cash = 50 + 50 - 20 = 80.00 (adjustment contributes NO cash).
        // Verified reversible limits: #11 = 50.00, #12 = 30.00.
        $entries = [
            ['id' => 11, 'type' => 'payment', 'amount' => '50.00', 'payment_date' => '2026-12-20', 'related_payment_id' => null],
            ['id' => 12, 'type' => 'payment', 'amount' => '50.00', 'payment_date' => '2026-12-20', 'related_payment_id' => null],
            ['id' => 13, 'type' => 'refund', 'amount' => '20.00', 'payment_date' => '2026-12-21', 'related_payment_id' => 12],
            ['id' => 14, 'type' => 'adjustment', 'amount' => '10.00', 'payment_date' => '2026-12-22', 'related_payment_id' => null],
        ];
        $reversible = FinancePaymentModel::reversibleReceipts($entries, 80.00);
        self::assertSame('50.00', $reversible[11]['amount']);
        self::assertSame('30.00', $reversible[12]['amount']);
        self::assertArrayNotHasKey(13, $reversible);
        self::assertArrayNotHasKey(14, $reversible);
    }

    public function testInvoiceVoidEvidenceRequiresReconciledReversalsAcrossAllReceipts(): void
    {
        $payment = ['type' => 'payment', 'amount' => '50.00', 'payment_date' => '2026-12-20'];
        $siblings = [['id' => 11] + $payment, ['id' => 12] + $payment];
        $void = ['id' => 13, 'related_payment_id' => 11, 'type' => 'void', 'amount' => '50.00'];
        $preview = static fn(array $rows, float $cap) => FinancePaymentModel::receiptReversalPreview($rows, $cap);
        $empty = ['reversible' => [], 'fully_voided' => []];
        self::assertSame($empty, $preview([...$siblings, ['amount' => '60.00'] + $void], 40));
        foreach ([['related_payment_id' => 99], ['related_payment_id' => null],
            ['related_payment_id' => 12, 'amount' => '50.01']] as $conflict) {
            $other = $conflict + ['id' => 14, 'type' => 'refund', 'amount' => '1.00'];
            self::assertSame($empty, $preview([...$siblings, $void, $other], 0));
        }
        $valid = $preview([$void, ...$siblings], 50);
        self::assertSame([11 => true], $valid['fully_voided']);
        self::assertSame([12 => ['amount' => '50.00', 'date' => '2026-12-20']], $valid['reversible']);
        self::assertSame($valid['reversible'], FinancePaymentModel::reversibleReceipts([$void, ...$siblings], 50));
    }

    public function testZeroInvoiceCashDoesNotProveTheSelectedReceiptWasVoided(): void
    {
        $payment = ['id' => 11, 'type' => 'payment', 'amount' => '50.00', 'payment_date' => '2026-12-20'];
        $void = ['id' => 12, 'related_payment_id' => 11, 'type' => 'void', 'amount' => '50.00'];
        $refund = ['id' => 13, 'type' => 'refund'] + $void;
        $proof = static fn(array $rows) => FinancePaymentModel::receiptReversalPreview([$payment, ...$rows], 0)['fully_voided'];
        self::assertSame([], $proof([]));
        self::assertSame([], $proof([$refund]));
        self::assertSame([], $proof([['amount' => '49.99'] + $void]));
        self::assertSame([], $proof([$refund, ['amount' => '0.00'] + $void]));
        self::assertSame([11 => true], $proof([$void]));
        self::assertSame([11 => true], $proof([['amount' => '49.99'] + $refund, ['amount' => '0.01'] + $void]));
        self::assertSame([], FinancePaymentModel::reversibleReceipts([$payment], 0));
    }

    public function testSecondarySurfacesPreserveExactReceiptAnchorsReturnContextAndBookedUnits(): void
    {
        $moneyTrail = (string) file_get_contents(APPPATH . 'Views/components/money_trail_panel.php');
        self::assertStringContainsString("'#receipt-' . \$pRowId", $moneyTrail);

        $statementResults = (string) file_get_contents(APPPATH . 'Views/finance/partials/statement_results.php');
        self::assertStringContainsString("=== 'invoice_settlement'", $statementResults);
        self::assertStringContainsString("'receipt-' . (int) \$event['id']", $statementResults);
        self::assertStringNotContainsString("=== 'invoice_payment'", $statementResults);

        $daySummary = \App\Services\FinanceDaySummary::project([
            'reporting_currency' => 'ILS',
            'summary' => ['undated_expense_accounts' => []],
            'rows' => [[
                'id' => 455, 'finance_id' => 90, 'event_source' => 'invoice_settlement',
                'event_type' => 'payment', 'report_date' => '2026-12-25', 'amount_base' => 50.0,
                'signed_amount_base' => 50.0, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
                'currency' => 'ILS', 'base_currency' => 'ILS', 'exchange_rate' => 1.0,
                'amount_original' => 50.0, 'reference' => 'INV-90 / PMT-455',
                'patient_label' => 'Mona', 'original_id' => null, 'original_date' => null,
            ]],
        ], '2026-12-25', 1);
        self::assertSame(455, $daySummary['rows'][0]['id'] ?? null, 'FinanceDaySummary must preserve event id');

        $studioMoneyJs = (string) file_get_contents(FCPATH . 'assets/js/studio-money.js');
        self::assertStringContainsString('row.can_correct_receipt===true', $studioMoneyJs);
        self::assertStringContainsString("row.edit_mode!=='locked'", $studioMoneyJs);
        self::assertStringContainsString('withReturn(row.correct_url)', $studioMoneyJs);
        self::assertStringContainsString('ledger_ref', $studioMoneyJs);

        // Standalone reversal row in workspace_finances routes to #receipt-links (not #receipt-<id>).
        $standaloneRevData = [
            'patient' => ['id' => 12, 'patient_id' => 'P-012'],
            'patientContextReturnTo' => 'patient/12',
            'isRtl' => false,
            'finances' => [],
            'patient_account' => ['amounts' => []],
            'openInvoicesCount' => 0,
            'v4Can' => static fn(): bool => true,
            'financialLedgerRows' => [[
                'row_kind' => 'settlement', 'parent_type' => 'payment', 'row_id' => 'settlement-701',
                'payment_id' => 701, 'finance_id' => 99, 'document_date' => '2026-12-25', 'document_date_iso' => '2026-12-25',
                'timestamp' => 1766620800, 'record_label' => 'Refund', 'record_note' => 'REC-99', 'reference' => 'REC-99',
                'amount' => -20.0, 'booked_unit' => 'ILS', 'method_label' => 'Cash', 'status_label' => 'Refund',
                'status_key' => 'recorded', 'can_pay' => false, 'can_correct' => false, 'can_correct_settlement' => false,
                'restriction_reason' => 'Refund already recorded; view original receipt history.', 'clinical_sources' => [], 'provider_payouts' => [],
            ]],
            'money_trail' => ['has_records' => false],
        ];
        ob_start();
        (static function (array $__data): void { extract($__data, EXTR_SKIP); require APPPATH . 'Views/patient/partials/workspace_finances.php'; })($standaloneRevData);
        $srDecoded = html_entity_decode((string) ob_get_clean(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        self::assertStringContainsString('finance/99?return_to=patient%2F12%3Ftab%3Dfinances#receipt-links', $srDecoded);
        self::assertStringNotContainsString('#receipt-701', $srDecoded);

        $receiptsToday = (string) file_get_contents(APPPATH . 'Views/finance/partials/receipts_today.php');
        self::assertStringContainsString('workflow_context_url($url, $dayReturnTo)', $receiptsToday);
        self::assertStringContainsString("'#receipt-' . (int) \$row['id']", $receiptsToday);

        $moneyConfig = (string) file_get_contents(APPPATH . 'Views/components/studio_money_config.php');
        self::assertStringContainsString("ProviderCurrencySummary::native(\$row['total_amount']", $moneyConfig);
        self::assertStringContainsString("booked_currency", $moneyConfig);

        $transfers = (string) file_get_contents(APPPATH . 'Views/finance/transfers.php');
        self::assertStringContainsString("workflow_cancel('finance', \$return_to ?? null)", $transfers);

        $obligation = (string) file_get_contents(APPPATH . 'Services/FinanceObligationReadService.php');
        self::assertStringContainsString('a.booked_currency, a.gross total_amount', $obligation);
    }

    public function testReversibleReceiptsSelectionDoesNotInferByAmountOrOrder(): void
    {
        // Two identical same-day receipts of 100.00 ILS each; receipt #302 is already refunded.
        $entries = [
            ['id' => 301, 'type' => 'payment', 'amount' => '100.00', 'payment_date' => '2026-12-23', 'related_payment_id' => null],
            ['id' => 302, 'type' => 'payment', 'amount' => '100.00', 'payment_date' => '2026-12-23', 'related_payment_id' => null],
            ['id' => 303, 'type' => 'refund', 'amount' => '100.00', 'payment_date' => '2026-12-23', 'related_payment_id' => 302],
        ];
        $reversible = FinancePaymentModel::reversibleReceipts($entries, 100.0);
        self::assertArrayHasKey(301, $reversible);
        self::assertArrayNotHasKey(302, $reversible);
        self::assertSame('100.00', $reversible[301]['amount']);
    }

    public function testGetFinancesDataTreatsZeroSearchAsFilteredMatchingModelCounts(): void
    {
        $session = \Config\Services::session();
        $session->set(['active_clinic_id' => 7, 'is_impersonating' => false, 'global_mode' => false, 'user_id' => 1]);

        $rows = [
            ['id' => 10, 'transaction_id' => 'TXN-000010', 'transaction_type' => 'payment', 'amount' => '50.00', 'total_amount' => '50.00', 'payment_status' => 'paid', 'booked_currency' => 'ILS', 'first_name' => 'Amira', 'last_name' => 'Saleh'],
            ['id' => 11, 'transaction_id' => 'TXN-000011', 'transaction_type' => 'payment', 'amount' => '75.00', 'total_amount' => '75.00', 'payment_status' => 'paid', 'booked_currency' => 'ILS', 'first_name' => 'Omar', 'last_name' => 'Haddad'],
            ['id' => 22, 'transaction_id' => 'TXN-111122', 'transaction_type' => 'payment', 'amount' => '90.00', 'total_amount' => '90.00', 'payment_status' => 'paid', 'booked_currency' => 'ILS', 'first_name' => 'Lina', 'last_name' => 'Nasser'],
        ];
        $filterFn = static function (array $items, string $search): array {
            $norm = \App\Libraries\PersonNameSearch::normalize($search);
            if ($norm === '') {
                return $items;
            }
            return array_values(array_filter(
                $items,
                static fn(array $r): bool => str_contains((string) $r['id'], $norm)
                    || str_contains((string) $r['transaction_id'], $norm)
            ));
        };

        $model = $this->createMock(\App\Models\FinanceModel::class);
        $model->method('visibleDocuments')->willReturnSelf();
        $model->method('countFinancesByClinic')->willReturnCallback(
            static fn($clinicId, $search = '') => count($filterFn($rows, (string) $search))
        );
        $model->method('getFinancesByClinic')->willReturnCallback(
            static fn($clinicId, $limit = 100, $offset = 0, $search = '') => array_slice($filterFn($rows, (string) $search), $offset, $limit)
        );

        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->method('tableExists')->willReturn(false);

        $controller = new \App\Controllers\Finance();
        $ref = new \ReflectionClass($controller);
        foreach (['financeModel' => $model, 'db' => $db, 'permissionService' => $this->createMock(\App\Services\PermissionService::class)] as $prop => $val) {
            $p = $ref->getProperty($prop);
            $p->setValue($controller, $val);
        }

        $run = static function (string $searchVal) use ($controller): array {
            $req = \Config\Services::incomingrequest(null, false);
            $req->setMethod('POST');
            $req->setGlobal('post', ['draw' => '1', 'start' => '0', 'length' => '50', 'search' => ['value' => $searchVal]]);
            $controller->initController($req, \Config\Services::response(null, false), \Config\Services::logger());
            $resp = $controller->getFinancesData();
            return json_decode((string) $resp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        };

        $zero = $run('0');
        self::assertSame(3, $zero['recordsTotal']);
        self::assertSame(2, $zero['recordsFiltered']);
        self::assertCount(2, $zero['data']);

        $empty = $run('');
        self::assertSame(3, $empty['recordsTotal']);
        self::assertSame(3, $empty['recordsFiltered']);
        self::assertCount(3, $empty['data']);

        $nbsp = $run(" \u{00A0} ");
        self::assertSame(3, $nbsp['recordsTotal']);
        self::assertSame(3, $nbsp['recordsFiltered']);
        self::assertCount(3, $nbsp['data']);

        $session->remove(['active_clinic_id', 'is_impersonating', 'global_mode', 'user_id']);
    }

    public function testNonClinicalSourceContractDistinguishedFromClinicalInBothLocales(): void
    {
        $base = [
            'id' => 50,
            'transaction_type' => 'payment',
            'payment_status' => 'paid',
            'patient_id' => 12,
        ];
        self::assertTrue(ReceiptAllocation::isClinicalSource($base + ['examination_id' => 9]));
        self::assertTrue(ReceiptAllocation::isClinicalSource($base + ['source_entity_type' => 'treatment']));
        self::assertFalse(ReceiptAllocation::isClinicalSource($base + ['source_entity_type' => 'contract']));
        self::assertFalse(ReceiptAllocation::isClinicalSource($base + ['source_entity_type' => 'inventory_receive']));

        self::assertSame('reasonClinicalLink', ReceiptAllocation::ledgerPaymentRestriction($base + ['examination_id' => 9], null, true, true, true));
        self::assertSame('reasonContractLink', ReceiptAllocation::ledgerPaymentRestriction($base + ['source_entity_type' => 'contract'], null, true, true, true));
        self::assertSame('reasonSourceLink', ReceiptAllocation::ledgerPaymentRestriction($base + ['source_entity_type' => 'legacy_import'], null, true, true, true));

        $this->bilingual(static function (string $locale): void {
            $clinical = lang('ReceiptLink.reasonClinicalLink');
            $contract = lang('ReceiptLink.reasonContractLink');
            $other = lang('ReceiptLink.reasonSourceLink');
            self::assertNotSame('ReceiptLink.reasonContractLink', $contract);
            self::assertNotSame('ReceiptLink.reasonSourceLink', $other);
            self::assertNotSame($clinical, $contract, "Contract must differ from clinical in $locale");
            self::assertNotSame($clinical, $other, "Generic non-clinical source must differ from clinical in $locale");
            if ($locale === 'en') {
                self::assertStringContainsString('not a clinical record', $contract);
            } else {
                self::assertStringContainsString('غير سريري', $contract);
            }
        });
    }

    public function testDailyReceiptsHonorBatchedAdvisoryRestrictions(): void
    {
        $day = [
            'rows' => [
                ['id' => 1, 'event_source' => 'direct_transaction', 'group' => 'gross', 'finance_id' => 81],
                ['id' => 2, 'event_source' => 'direct_transaction', 'group' => 'gross', 'finance_id' => 82],
            ],
        ];
        $records = [
            ['id' => 81, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'patient_id' => 1, 'total_amount' => '50.00', 'currency' => 'ILS', 'booked_currency' => 'ILS'],
            ['id' => 82, 'transaction_type' => 'payment', 'payment_status' => 'paid', 'patient_id' => 1, 'total_amount' => '75.00', 'currency' => 'ILS', 'booked_currency' => 'ILS'],
        ];
        $updated = \App\Services\FinanceDaySummary::withAuthoritativeVoidStatus($day, $records, [81 => 'reasonProviderPayout']);
        self::assertTrue(!empty($updated['voided_finance_ids'][81]), 'Payout-restricted receipt must suppress Correct in daily receipts');
        self::assertTrue(empty($updated['voided_finance_ids'][82]), 'Eligible receipt remains correctable in daily receipts');
    }

    public function testSettlementReviewPreservesServerBoundTargetReceipt(): void
    {
        $session = \Config\Services::session();
        $session->set(['user_id' => 1, 'active_clinic_id' => 7, 'active_clinic_membership_id' => 1, 'is_impersonating' => false, 'global_mode' => false]);
        $scope = \App\Libraries\StudioContext::marker() . ':200:refund';
        $rk = 'rfnd_' . str_repeat('a', 32);
        $session->set('studio_settlement_reviews', [
            $scope => [
                'request_key' => $rk,
                'settlement_revision' => str_repeat('b', 64),
                'submitted' => false,
                'target_receipt_id' => 12,
            ],
        ]);
        self::assertSame(12, \App\Libraries\SettlementReview::boundTarget(200, 'refund', $rk));
        self::assertNull(\App\Libraries\SettlementReview::boundTarget(200, 'refund', 'rfnd_' . str_repeat('f', 32)));
        \App\Libraries\SettlementReview::submitted(200, 'refund', [
            'request_key' => $rk,
            'settlement_revision' => str_repeat('b', 64),
        ], true);
        self::assertSame(12, \App\Libraries\SettlementReview::boundTarget(200, 'refund', $rk));
        $session->remove(['studio_settlement_reviews', 'studio_settlement_refund_targets', 'user_id', 'active_clinic_id', 'active_clinic_membership_id', 'is_impersonating', 'global_mode']);
    }

    public function testTwoTabRefundTargetsPreservePerRequestKeyBindingsAndRejectMissingDocumentBinding(): void
    {
        $session = \Config\Services::session();
        $session->set(['user_id' => 1, 'active_clinic_id' => 7, 'active_clinic_membership_id' => 1, 'is_impersonating' => false, 'global_mode' => false]);
        $session->remove(['studio_settlement_reviews', 'studio_settlement_refund_targets']);

        $issued = 0;
        $fake = $this->createMock(\App\Services\FinanceSettlementRequestService::class);
        $fake->method('issue')->willReturnCallback(static function () use (&$issued): array {
            $issued++;
            return [
                'request_key' => 'v1.7.1.refund.' . str_repeat('0', 16) . '.' . str_pad((string) $issued, 32, '0', STR_PAD_LEFT),
                'settlement_revision' => str_repeat('b', 64),
                'reversible' => [11 => ['amount' => '50.00'], 12 => ['amount' => '50.00']],
            ];
        });

        // Tab A targets #12, Tab B targets #11, Tab C opens untargeted.
        $ctx12 = \App\Libraries\SettlementReview::issue($fake, 7, 1, 'refund', 200, '', 12);
        $ctx11 = \App\Libraries\SettlementReview::issue($fake, 7, 1, 'refund', 200, '', 11);
        $ctxUntargeted = \App\Libraries\SettlementReview::issue($fake, 7, 1, 'refund', 200, '', null);

        // Both targeted bindings and the untargeted binding remain distinguishable by request_key.
        self::assertSame(12, \App\Libraries\SettlementReview::boundTarget(200, 'refund', $ctx12['request_key']));
        self::assertSame(11, \App\Libraries\SettlementReview::boundTarget(200, 'refund', $ctx11['request_key']));
        self::assertNull(\App\Libraries\SettlementReview::boundTarget(200, 'refund', $ctxUntargeted['request_key']));

        // Submitting Tab A (after Tab B and Tab C replaced the active slot) preserves target #12.
        \App\Libraries\SettlementReview::submitted(200, 'refund', $ctx12, true);
        self::assertSame(12, \App\Libraries\SettlementReview::boundTarget(200, 'refund', $ctx12['request_key']));
        self::assertSame(11, \App\Libraries\SettlementReview::boundTarget(200, 'refund', $ctx11['request_key']));

        // Lost/expired document refund binding is distinguishable from an explicitly issued untargeted attempt.
        $unknownKey = 'v1.7.1.refund.' . str_repeat('0', 16) . '.' . str_repeat('e', 32);
        self::assertSame('targeted', \App\Libraries\SettlementReview::refundBinding(200, $ctx12['request_key'])['status']);
        self::assertSame('targeted', \App\Libraries\SettlementReview::refundBinding(200, $ctx11['request_key'])['status']);
        self::assertSame('untargeted', \App\Libraries\SettlementReview::refundBinding(200, $ctxUntargeted['request_key'])['status']);
        self::assertSame('missing', \App\Libraries\SettlementReview::refundBinding(200, $unknownKey)['status']);

        $session->remove(['studio_settlement_reviews', 'studio_settlement_refund_targets', 'user_id', 'active_clinic_id', 'active_clinic_membership_id', 'is_impersonating', 'global_mode']);
    }

    public function testBrowserFindingGuardsRetryMaskingUnknownInvoiceCurrencyAndDuplicateBanner(): void
    {
        $financeController = (string) file_get_contents(APPPATH . 'Controllers/Finance.php');
        $editStart = strpos($financeController, 'public function edit($id)');
        $editEnd = strpos($financeController, 'public function update($id)', $editStart);
        $editMethod = substr($financeController, $editStart, $editEnd - $editStart);
        self::assertStringNotContainsString('restoreChoices', $editMethod);
        self::assertStringContainsString("'patients' => \$patient ? [\$patient] : []", $editMethod);
        self::assertStringContainsString('$paymentEditLock = \App\Services\ReceiptAllocation::directEditLockReason(', $editMethod);

        $showStart = strpos($financeController, 'public function show($id)');
        $showEnd = strpos($financeController, 'public function edit($id)', $showStart);
        $showMethod = substr($financeController, $showStart, $showEnd - $showStart);
        self::assertStringContainsString("FinancePaymentModel::reversalEvidenceIssue(", $showMethod);
        self::assertStringContainsString("'reversal_issues' => \$reversalIssues", $showMethod);

        // Void writer must NOT fabricate exchange_rate=1 or settings()->get('currency', 'ILS').
        $voidStart = strpos($financeController, 'private function prepareVoid(');
        $voidEnd = strpos($financeController, 'public function closeInvoiceBalance', $voidStart);
        $voidMethod = substr($financeController, $voidStart, $voidEnd - $voidStart);
        self::assertStringContainsString('FinancePaymentModel::reversalEvidenceIssue(', $voidMethod);
        self::assertStringNotContainsString("\$payment['exchange_rate'] ?? 1", $voidMethod);
        self::assertStringNotContainsString("\$payment['currency'] ?? settings()->get('currency', 'ILS')", $voidMethod);

        $formView = (string) file_get_contents(APPPATH . 'Views/finance/partials/studio_transaction_form.php');
        self::assertStringNotContainsString("ReceiptLink.metadataOnlyEditNotice", $formView);

        // Refund target binding guard checks missing binding for document requests without silent fallback.
        $refStart = strpos($financeController, 'private function reverseInvoicePayment(');
        $refEnd = strpos($financeController, 'private function prepareVoid(', $refStart);
        $refundMethod = substr($financeController, $refStart, $refEnd - $refStart);
        self::assertStringContainsString("in_array(\$refundBinding['status'], ['missing', 'expired'], true)", $refundMethod);
        self::assertStringContainsString("\$isDocumentRefund && \$refundBinding['status'] === 'non_document'", $refundMethod);

        // Patient ledger and settlement-context picker both pass SUPPORTED_CURRENCIES and booked currency.
        $patientView = (string) file_get_contents(APPPATH . 'Services/PatientLedgerActions.php');
        self::assertStringContainsString('FinanceTransferService::SUPPORTED_CURRENCIES', $patientView);
        self::assertStringContainsString('$parentBookedUnit', $patientView);
        $reqSvc = (string) file_get_contents(APPPATH . 'Services/FinanceSettlementRequestService.php');
        self::assertStringContainsString('FinanceTransferService::SUPPORTED_CURRENCIES', $reqSvc);
        self::assertStringContainsString("claimSettlement('refund', [\$id], [], false)", $refundMethod);
        self::assertStringContainsString("FinancePaymentModel::reversalEvidenceIssue(", $refundMethod);
    }

    public function testReversalEvidenceGateDistinguishesInvoice23FromValidAndLegacyReceipts(): void
    {
        $allowed = ['ILS', 'USD', 'EUR', 'GBP', 'JOD'];

        // 1. Receipt #104 pattern on Invoice #23: booked 200 ILS due stays valid, reversal blocked (missing original currency/rate/amount).
        $inv23 = ['id' => 23, 'transaction_type' => 'invoice', 'payment_status' => 'partial', 'total_amount' => '250.00', 'due_date' => null];
        $pos23 = ['id' => 23, 'history_unknown' => 0, 'remaining' => '200.00', 'payment_count' => 1, 'currency' => 'ILS', 'ledger_settled' => '50.00'];
        $summary23 = \App\Services\FinanceDocumentSummary::invoicePosition($inv23, $pos23, 1, 'ILS', 'ILS', '2026-12-25');
        self::assertSame(200.0, $summary23['due']);
        self::assertTrue($summary23['eligible']);
        self::assertSame('partial', $summary23['status']);

        $pmt104 = ['id' => 104, 'type' => 'payment', 'amount' => '50.00', 'currency' => null, 'amount_original' => null, 'exchange_rate' => null, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash'];
        self::assertSame('reasonCurrencyUnverified', FinancePaymentModel::reversalEvidenceIssue($pmt104, true, $allowed));
        $pmtMissingRate = ['currency' => 'ILS', 'amount_original' => '50.00', 'exchange_rate' => null] + $pmt104;
        self::assertSame('reasonReversalEvidenceMissing', FinancePaymentModel::reversalEvidenceIssue($pmtMissingRate, true, $allowed));

        // 2. Valid USD invoice settled in ILS (or USD FX receipt) passes.
        $usdSettledInIls = ['id' => 105, 'type' => 'payment', 'amount' => '50.00', 'currency' => 'ILS', 'amount_original' => '50.00', 'exchange_rate' => '1.000000', 'payment_method' => 'card', 'liquidity_account' => 'bank'];
        self::assertNull(FinancePaymentModel::reversalEvidenceIssue($usdSettledInIls, true, $allowed));
        $fxReceipt = ['id' => 106, 'type' => 'payment', 'amount' => '187.50', 'currency' => 'USD', 'amount_original' => '50.00', 'exchange_rate' => '3.750000', 'payment_method' => 'bank_transfer', 'liquidity_account' => 'bank'];
        self::assertNull(FinancePaymentModel::reversalEvidenceIssue($fxReceipt, true, $allowed));

        // 3. Legitimate legacy base receipt on schema without exchange columns passes if custody matches.
        self::assertNull(FinancePaymentModel::reversalEvidenceIssue($pmt104, false, $allowed));

        // 4. Incompatible custody blocks reversal.
        $badCustody = ['payment_method' => 'cash', 'liquidity_account' => 'bank'] + $usdSettledInIls;
        self::assertSame('reasonUnsupportedMethod', FinancePaymentModel::reversalEvidenceIssue($badCustody, true, $allowed));

        // 5. Noncash adjustment cannot be reversed as cash.
        $adj = ['id' => 107, 'type' => 'adjustment', 'amount' => '10.00', 'currency' => 'ILS', 'amount_original' => '10.00', 'exchange_rate' => '1.000000', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash'];
        self::assertSame('reasonNoncashAdjustment', FinancePaymentModel::reversalEvidenceIssue($adj, true, $allowed));

        // 6. Contradictory original vs booked terms must fail closed (prevents fabricated 25 ILS original on full void).
        $contradictoryRate = ['amount' => '50.00', 'currency' => 'ILS', 'amount_original' => '50.00', 'exchange_rate' => '2.000000'] + $usdSettledInIls;
        self::assertSame('reasonReversalEvidenceMissing', FinancePaymentModel::reversalEvidenceIssue($contradictoryRate, true, $allowed, null, 'ILS'));
        $contradictoryOrig = ['amount' => '50.00', 'currency' => 'ILS', 'amount_original' => '60.00', 'exchange_rate' => '1.000000'] + $usdSettledInIls;
        self::assertSame('reasonReversalEvidenceMissing', FinancePaymentModel::reversalEvidenceIssue($contradictoryOrig, true, $allowed, null, 'ILS'));
        $contradictoryFx = ['amount' => '187.50', 'currency' => 'USD', 'amount_original' => '50.00', 'exchange_rate' => '2.000000'] + $fxReceipt;
        self::assertSame('reasonReversalEvidenceMissing', FinancePaymentModel::reversalEvidenceIssue($contradictoryFx, true, $allowed, null, 'ILS'));
        $unsupportedCurr = ['amount' => '50.00', 'currency' => 'CAD', 'amount_original' => '20.00', 'exchange_rate' => '2.500000'] + $fxReceipt;
        self::assertSame('reasonCurrencyUnverified', FinancePaymentModel::reversalEvidenceIssue($unsupportedCurr, true, $allowed, null, 'ILS'));
        self::assertNull(FinancePaymentModel::reversalEvidenceIssue($fxReceipt, true, $allowed, null, 'ILS'));

        // 7. Evicted targeted binding becomes 'expired' (distinct from 'missing' and freshly issued 'untargeted').
        $session = \Config\Services::session();
        $session->set(['user_id' => 1, 'active_clinic_id' => 7, 'active_clinic_membership_id' => 1, 'is_impersonating' => false, 'global_mode' => false]);
        $session->remove(['studio_settlement_reviews', 'studio_settlement_refund_targets', 'studio_settlement_refund_evicted']);
        $fake = $this->createMock(\App\Services\FinanceSettlementRequestService::class);
        $seq = 0;
        $fake->method('issue')->willReturnCallback(static function () use (&$seq): array {
            $seq++;
            return [
                'request_key' => 'v1.7.1.refund.' . str_repeat('0', 16) . '.' . str_pad((string) $seq, 32, '0', STR_PAD_LEFT),
                'settlement_revision' => str_repeat('b', 64),
                'reversible' => [11 => ['amount' => '50.00'], 12 => ['amount' => '50.00']],
            ];
        });
        $targeted = \App\Libraries\SettlementReview::issue($fake, 7, 1, 'refund', 200, '', 12);
        // Open another tab on the same invoice (so targeted #12 leaves the active single slot) and evict it from REFUND_TARGETS.
        \App\Libraries\SettlementReview::issue($fake, 7, 1, 'refund', 200, '', 11);
        for ($i = 0; $i < 130; $i++) {
            \App\Libraries\SettlementReview::rememberUntargetedRefund(500 + $i, 'v1.7.1.refund.' . str_repeat('0', 16) . '.' . str_pad(dechex($i + 1), 32, '0', STR_PAD_LEFT));
        }
        self::assertSame('expired', \App\Libraries\SettlementReview::refundBinding(200, $targeted['request_key'])['status']);
        $freshUntargeted = \App\Libraries\SettlementReview::issue($fake, 7, 1, 'refund', 200, '', null);
        self::assertSame('untargeted', \App\Libraries\SettlementReview::refundBinding(200, $freshUntargeted['request_key'])['status']);
        $session->remove(['studio_settlement_reviews', 'studio_settlement_refund_targets', 'studio_settlement_refund_evicted', 'user_id', 'active_clinic_id', 'active_clinic_membership_id', 'is_impersonating', 'global_mode']);

        // 8. Bilingual EN/AR reason strings exist.
        $this->bilingual(static function (string $locale): void {
            self::assertNotSame('ReceiptLink.reasonReversalEvidenceMissing', lang('ReceiptLink.reasonReversalEvidenceMissing'));
        });
    }
}
