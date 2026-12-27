<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\ActivityPresentation as History;
use CodeIgniter\Test\CIUnitTestCase;

/** Presentation only. Every input is a synthetic row. */
final class ActivityHistoryTest extends CIUnitTestCase
{
    private const ROW = [
        'id'=>51, 'user_id'=>17, 'entity_id'=>1042, 'user_agent'=>'PRIVATE', 'email'=>'PRIVATE',
        'description'=>'PRIVATE', 'created_at'=>'2026-01-03 10:00:00', 'route'=>'/PRIVATE?token=PRIVATE',
    ];

    public function testCurrentAndHistoricalKeysInBothLanguages(): void
    {
        $families = [
            'patient'=>'create update delete contract_create contract_update contract_delete contract_sign attachment_upload attachment_delete',
            'appointment'=>'create update delete status cancel reschedule schedule_amendment contact_note',
            'examination'=>'create update complete sign_note add_note_addendum',
            'treatment'=>'create update accept delete complete cancel',
            'prescription'=>'create update delete expire',
            'inventory'=>'create update delete receive_stock low_stock stock_add stock_subtract usage',
            'finance'=>'create update delete payment refund void write_off receipt_apply receipt_move receipt_release receipt_classify invoice_correction_approved invoice_correction_issued invoice_replacement_linked invoice_credit_applied invoice_credit_application_returned',
            'finance_transfer'=>'transfer_create transfer_reverse',
            'auth'=>'password_reset_failed denied failed',
            'user'=>'login logout create update delete',
        ];
        $english = require APPPATH . 'Language/en/ActivityLog.php';
        $arabic = require APPPATH . 'Language/ar/ActivityLog.php';
        self::assertEqualsCanonicalizing(array_keys($english), array_keys($arabic));
        $events = array_filter(array_keys($english), static fn ($key) => str_starts_with($key, 'event_'));
        $this->bilingual(function () use ($families, $events): void {
            foreach ($families as $type=>$actions) {
                foreach (explode(' ', $actions) as $action) {
                    $row = self::ROW + ['entity_type'=>$type, 'action'=>$action];
                    $dto = History::present($row, false);
                    self::assertNotSame(lang('ActivityLog.unknownEvent'), History::action($action), $action);
                    self::assertNotSame(lang('ActivityLog.unknownEntity'), History::entity($type), $type);
                    self::assertStringNotContainsString('PRIVATE', json_encode($dto));
                    self::assertDoesNotMatchRegularExpression('/^(UI|ActivityLog|Finance)\./', $dto['title']);
                }
            }
            foreach ($events as $key) {
                $event = substr($key, 6);
                $dto = History::present(self::ROW + ['event_type'=>$event], true);
                self::assertNotSame(lang('ActivityLog.unknownEvent'), $dto['title'], $event);
                self::assertSame(lang('ActivityLog.' . $key), $dto['title']);
                self::assertStringNotContainsString('PRIVATE', json_encode($dto));
            }
        });
    }

    public function testCorrectionPrivacyAndSourceEvidence(): void
    {
        $meta = ['amount_base'=>'50', 'booked_currency'=>'ILS', 'receipt_id'=>83, 'related_payment_id'=>82,
            'due_before'=>'0', 'due_after'=>'50.00', 'reason'=>'دُفعت مرتين', 'settlement_request_id'=>1234,
            'source'=>'web', 'internal_note'=>'PRIVATE', 'request_hash'=>'PRIVATE', 'token'=>'PRIVATE'];
        $row = self::ROW + ['action'=>'void', 'entity_type'=>'finance', 'metadata'=>json_encode($meta)];
        $before = serialize($row);
        $this->bilingual(function () use ($row, $before, $meta): void {
            self::assertSame([], History::present($row, false)['details']);
            $dto = History::present($row, false, true);
            self::assertStringNotContainsString('PRIVATE', json_encode($dto));
            self::assertStringContainsString('50.00 ILS', $dto['title']);
            self::assertSame('82', $dto['details'][lang('ActivityLog.originalReceipt')]);
            self::assertSame('83', $dto['details'][lang('ActivityLog.receipt')]);
            self::assertSame('0.00 ILS', $dto['details'][lang('ActivityLog.dueBefore')]);
            self::assertSame('50.00 ILS', $dto['details'][lang('ActivityLog.dueAfter')]);
            self::assertSame($meta['reason'], $dto['details'][lang('ActivityLog.enteredReason')]);
            self::assertSame($before, serialize($row));
            $unknown = History::present(['metadata'=>'{"amount":200,"currency":"USD"}'] + $row, false, true);
            self::assertSame([], $unknown['details'], 'No invented booked unit');
            foreach (['invoice_credit_applied','invoice_credit_application_returned'] as $event) {
                $credit = ['action'=>$event, 'metadata'=>json_encode(['target_reference'=>'INV-A12'] + $meta)] + $row;
                self::assertSame([], History::present($credit, false)['details']);
                $details = History::present($credit, false, true)['details'];
                self::assertSame('INV-A12', $details[lang('ActivityLog.linkedReference')]);
                self::assertSame('0.00 ILS', $details[lang('ActivityLog.linkedDueBefore')]);
                self::assertSame('50.00 ILS', $details[lang('ActivityLog.linkedDueAfter')]);
                self::assertSame($event === 'invoice_credit_application_returned' ? $meta['reason'] : null,
                    $details[lang('ActivityLog.enteredReason')] ?? null);
                $old = ['metadata'=>'{"amount_base":"50.00","due_after":"0"}'] + $credit;
                self::assertSame([], History::present($old, false, true)['details']);
            }
            foreach (['receipt_apply','receipt_move'] as $event) {
                $allocation = History::present(['action'=>$event, 'metadata'=>json_encode([
                    'source_finance_id'=>1042, 'booked_currency'=>'ILS', 'amount'=>'200',
                    'balances'=>[101=>['number'=>'PRIVATE','before'=>'250','after'=>'50']],
                ])] + $row, false, true);
                self::assertContains('250.00 ILS', $allocation['details']);
                self::assertContains('50.00 ILS', $allocation['details']);
                self::assertStringNotContainsString('PRIVATE', json_encode($allocation));
            }
            $share = History::present(['action'=>'payment','metadata'=>'{"provider_payout_id":12}'] + $row, false, true);
            self::assertSame(lang('ActivityLog.providerPayment'), $share['title']);

            // Receipt release & classify audits with dates, balances, references, reason, and privacy.
            $releaseMeta = [
                'source_finance_id'=>1042, 'link_id'=>77, 'booked_currency'=>'ILS', 'amount'=>'100.00', 'amount_base'=>'100.00',
                'original_receipt_date'=>'2026-12-01', 'original_transaction_date'=>'2026-12-01', 'business_date'=>'2026-12-03',
                'available_before'=>'0.00', 'available_after'=>'100.00', 'refunded_after'=>'0.00',
                'classification'=>'patient_advance', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash',
                'balances'=>[101=>['before'=>'50.00','after'=>'150.00']],
                'released_links'=>[['invoice_id'=>101,'invoice_number'=>'PRIVATE-INV','amount'=>'100.00']],
                'reason'=>'Unlinked to adjust', 'request_key'=>'PRIVATE-KEY', 'input_hash'=>'PRIVATE-HASH',
            ];
            $releaseHidden = History::present(['action'=>'receipt_release','metadata'=>json_encode($releaseMeta)] + $row, false, false);
            self::assertSame([], $releaseHidden['details']);
            self::assertStringNotContainsString('100.00', $releaseHidden['title']);
            self::assertStringNotContainsString('Unlinked', json_encode($releaseHidden));

            $release = History::present(['action'=>'receipt_release','metadata'=>json_encode($releaseMeta)] + $row, false, true);
            self::assertStringContainsString('100.00 ILS', $release['title']);
            self::assertSame('2026-12-01', $release['details'][lang('ActivityLog.originalReceiptDate')]);
            self::assertSame('2026-12-03', $release['details'][lang('ActivityLog.effectiveDate')]);
            self::assertSame('0.00 ILS', $release['details'][lang('ActivityLog.availableBefore')]);
            self::assertSame('100.00 ILS', $release['details'][lang('ActivityLog.availableAfter')]);
            self::assertSame('0.00 ILS', $release['details'][lang('ActivityLog.refundedAfter')]);
            self::assertSame(lang('ActivityLog.classification_patient_advance'), $release['details'][lang('ActivityLog.classification')]);
            self::assertSame(lang('ActivityLog.paymentMethod_cash'), $release['details'][lang('ActivityLog.paymentMethod')]);
            self::assertSame(lang('ActivityLog.account_safe_cash'), $release['details'][lang('ActivityLog.liquidityAccount')]);
            self::assertSame('50.00 ILS', $release['details'][lang('ActivityLog.invoice') . ' #101 · ' . lang('ActivityLog.before')]);
            self::assertSame('150.00 ILS', $release['details'][lang('ActivityLog.invoice') . ' #101 · ' . lang('ActivityLog.after')]);
            self::assertStringContainsString('#101', $release['details'][lang('ActivityLog.releasedLinks')]);
            self::assertStringContainsString('100.00 ILS', $release['details'][lang('ActivityLog.releasedLinks')]);
            self::assertSame('Unlinked to adjust', $release['details'][lang('ActivityLog.enteredReason')]);
            self::assertStringNotContainsString('PRIVATE', json_encode($release));

            $classify = History::present(['action'=>'receipt_classify','metadata'=>json_encode([
                'source_finance_id'=>1042, 'patient_id'=>999, 'booked_currency'=>'ILS', 'total_amount'=>'200.00',
                'classification'=>'separate_income', 'previous_classification'=>null, 'previous_classification_log_id'=>55,
                'original_receipt_date'=>'2026-11-20', 'business_date'=>'2026-12-03', 'reason'=>'Verified retail sale',
                'receipt_terms_hash'=>'PRIVATE-TERMS-HASH', 'request_key'=>'PRIVATE-KEY', 'input_hash'=>'PRIVATE-HASH',
            ])] + $row, false, true);
            self::assertStringContainsString('200.00 ILS', $classify['title']);
            self::assertSame('200.00 ILS', $classify['details'][lang('ActivityLog.amount')]);
            self::assertSame(lang('ActivityLog.classification_separate_income'), $classify['details'][lang('ActivityLog.classification')]);
            self::assertArrayNotHasKey(lang('ActivityLog.previousClassification'), $classify['details']);
            self::assertArrayNotHasKey(lang('ActivityLog.newClassification'), $classify['details']);
            self::assertSame('2026-11-20', $classify['details'][lang('ActivityLog.originalReceiptDate')]);
            self::assertSame('2026-12-03', $classify['details'][lang('ActivityLog.effectiveDate')]);
            self::assertSame('Verified retail sale', $classify['details'][lang('ActivityLog.enteredReason')]);
            self::assertStringNotContainsString('PRIVATE', json_encode($classify));
            self::assertStringNotContainsString('999', json_encode($classify['details']));
            self::assertStringNotContainsString('55', json_encode($classify['details']));

            // Direct re-classification distinguishes prior and new classification in EN/AR.
            $reclassify = History::present(['action'=>'receipt_classify','metadata'=>json_encode([
                'source_finance_id'=>1042, 'booked_currency'=>'ILS', 'total_amount'=>'200.00',
                'previous_classification'=>'separate_income', 'classification'=>'patient_advance',
                'previous_classification_log_id'=>55, 'receipt_terms_hash'=>'PRIVATE-TERMS-HASH',
                'original_receipt_date'=>'2026-11-20', 'business_date'=>'2026-12-03', 'reason'=>'Confirmed patient advance',
            ])] + $row, false, true);
            self::assertStringContainsString('200.00 ILS', $reclassify['title']);
            self::assertSame('200.00 ILS', $reclassify['details'][lang('ActivityLog.amount')]);
            self::assertSame(lang('ActivityLog.classification_separate_income'), $reclassify['details'][lang('ActivityLog.previousClassification')]);
            self::assertSame(lang('ActivityLog.classification_patient_advance'), $reclassify['details'][lang('ActivityLog.newClassification')]);
            self::assertArrayNotHasKey(lang('ActivityLog.classification'), $reclassify['details']);
            self::assertStringNotContainsString('PRIVATE', json_encode($reclassify));
            self::assertStringNotContainsString('55', json_encode($reclassify['details']));

            // Inline classification from ReceiptAllocation::execute omits previous_classification.
            $inlineClassify = History::present(['action'=>'receipt_classify','metadata'=>json_encode([
                'source_finance_id'=>1042, 'patient_id'=>999, 'booked_currency'=>'ILS', 'total_amount'=>'150.00',
                'classification'=>'patient_advance', 'receipt_terms_hash'=>'PRIVATE-TERMS-HASH',
                'original_receipt_date'=>'2026-11-20', 'business_date'=>'2026-12-03', 'reason'=>'Apply older advance',
            ])] + $row, false, true);
            self::assertStringContainsString('150.00 ILS', $inlineClassify['title']);
            self::assertSame('150.00 ILS', $inlineClassify['details'][lang('ActivityLog.amount')]);
            self::assertSame(lang('ActivityLog.classification_patient_advance'), $inlineClassify['details'][lang('ActivityLog.classification')]);
            self::assertStringNotContainsString('PRIVATE', json_encode($inlineClassify));

            // Permission denied withholds classification amount, labels, and reason.
            $classifyHidden = History::present(['action'=>'receipt_classify','metadata'=>json_encode([
                'source_finance_id'=>1042, 'booked_currency'=>'ILS', 'total_amount'=>'200.00',
                'previous_classification'=>'separate_income', 'classification'=>'patient_advance',
                'reason'=>'Confirmed patient advance', 'receipt_terms_hash'=>'PRIVATE-TERMS-HASH',
            ])] + $row, false, false);
            self::assertSame([], $classifyHidden['details']);
            self::assertStringNotContainsString('200.00', $classifyHidden['title']);
            self::assertStringNotContainsString('Confirmed', json_encode($classifyHidden));

            // No invented unit or amount, and total_amount is only used in receipt_classify context.
            $classifyNoUnit = History::present(['action'=>'receipt_classify','metadata'=>json_encode([
                'total_amount'=>'200.00', 'classification'=>'patient_advance',
            ])] + $row, false, true);
            self::assertArrayNotHasKey(lang('ActivityLog.amount'), $classifyNoUnit['details']);
            self::assertStringNotContainsString('200.00', $classifyNoUnit['title']);
            $nonClassifyTotal = History::present(['action'=>'payment','metadata'=>json_encode([
                'total_amount'=>'200.00', 'booked_currency'=>'ILS',
            ])] + $row, false, true);
            self::assertArrayNotHasKey(lang('ActivityLog.amount'), $nonClassifyTotal['details']);
            self::assertStringNotContainsString('200.00', $nonClassifyTotal['title']);

            // Treasury transfer create & reverse with privacy when $canInspect is false.
            $trfCreateMeta = [
                'id'=>88, 'operation'=>'transfer_create', 'from_account'=>'safe_cash', 'to_account'=>'bank',
                'amount'=>'300.00', 'transfer_date'=>'2026-12-20', 'transfer_type'=>'cash_deposit_to_bank',
                'booked_currency'=>'ILS', 'notes'=>'PRIVATE-NOTE', 'request_key'=>'PRIVATE-KEY',
                'client_request_key'=>'PRIVATE-CLIENT', 'input_hash'=>'PRIVATE-HASH',
            ];
            $trfRow = ['entity_type'=>'finance_transfer','entity_id'=>88,'action'=>'transfer_create','metadata'=>json_encode($trfCreateMeta)] + self::ROW;
            $trfHidden = History::present($trfRow, false, false);
            self::assertSame([], $trfHidden['details']);
            self::assertStringNotContainsString('300.00', $trfHidden['title']);
            self::assertStringNotContainsString('PRIVATE', json_encode($trfHidden));
            $trfShown = History::present($trfRow, false, true);
            self::assertStringContainsString('300.00 ILS', $trfShown['title']);
            self::assertSame(lang('ActivityLog.transferType_cash_deposit_to_bank'), $trfShown['details'][lang('ActivityLog.transferType')]);
            self::assertSame(lang('ActivityLog.account_safe_cash'), $trfShown['details'][lang('ActivityLog.fromAccount')]);
            self::assertSame(lang('ActivityLog.account_bank'), $trfShown['details'][lang('ActivityLog.toAccount')]);
            self::assertSame('2026-12-20', $trfShown['details'][lang('ActivityLog.effectiveDate')]);
            self::assertStringNotContainsString('PRIVATE', json_encode($trfShown));

            $trfRevMeta = [
                'id'=>89, 'compensating_transfer_id'=>89, 'original_transfer_id'=>88,
                'original_transfer_date'=>'2026-12-20', 'transfer_date'=>'2026-12-22',
                'from_account'=>'bank', 'to_account'=>'safe_cash', 'amount'=>'300.00',
                'transfer_type'=>'internal_transfer', 'booked_currency'=>'ILS',
                'reason'=>'Entered wrong account', 'request_key'=>'PRIVATE-KEY', 'input_hash'=>'PRIVATE-HASH',
            ];
            $trfRevRow = ['entity_type'=>'finance_transfer','entity_id'=>89,'action'=>'transfer_reverse','metadata'=>json_encode($trfRevMeta)] + self::ROW;
            self::assertSame([], History::present($trfRevRow, false, false)['details']);
            $trfRev = History::present($trfRevRow, false, true);
            self::assertSame('88', $trfRev['details'][lang('ActivityLog.originalTransfer')]);
            self::assertSame('89', $trfRev['details'][lang('ActivityLog.compensatingTransfer')]);
            self::assertSame('2026-12-20', $trfRev['details'][lang('ActivityLog.originalDate')]);
            self::assertSame('2026-12-22', $trfRev['details'][lang('ActivityLog.effectiveDate')]);
            self::assertSame('Entered wrong account', $trfRev['details'][lang('ActivityLog.enteredReason')]);
            self::assertSame(lang('ActivityLog.account_bank'), $trfRev['details'][lang('ActivityLog.fromAccount')]);
            self::assertSame(lang('ActivityLog.account_safe_cash'), $trfRev['details'][lang('ActivityLog.toAccount')]);
            self::assertStringNotContainsString('PRIVATE', json_encode($trfRev));

            // Readable CSV carries localized details column safely and omits details when denied.
            $stream = fopen('php://memory', 'w+');
            History::readableCsv($stream);
            History::readableCsv($stream, $trfRev);
            History::readableCsv($stream, History::present($trfRevRow, false, false));
            rewind($stream);
            $header = fgetcsv($stream, null, ',', '"', '');
            $withDetails = fgetcsv($stream, null, ',', '"', '');
            $withoutDetails = fgetcsv($stream, null, ',', '"', '');
            fclose($stream);
            self::assertSame(lang('ActivityLog.details'), $header[9]);
            self::assertStringContainsString('Entered wrong account', $withDetails[9]);
            self::assertStringContainsString('300.00 ILS', $withDetails[9]);
            self::assertSame('', $withoutDetails[9]);
            self::assertStringNotContainsString('300.00', implode(',', $withoutDetails));
            self::assertStringNotContainsString('Entered wrong account', implode(',', $withoutDetails));
        });
    }

    public function testActorsOutcomesIpAndUnknownData(): void
    {
        $this->bilingual(function (): void {
            $base = ['action'=>'unmapped_key','entity_type'=>'patient'] + self::ROW;
            foreach (['0.0.0.0', '::', null, 'not an address', '198.51.100.1, 10.0.0.2'] as $ip) {
                $dto = History::present(['ip_address'=>$ip, 'metadata'=>'{invalid'] + $base, false);
                self::assertSame('', $dto['ip_address']);
                self::assertSame(lang('ActivityLog.unknownActor') . ' #17', $dto['user_name']);
                self::assertStringContainsString(lang('ActivityLog.unknownEvent'), $dto['title']);
                self::assertStringContainsString('1042', $dto['record']);
                self::assertStringNotContainsString('unmapped_key', $dto['title']);
            }
            $ip = '2001:0db8:abcd:abcd:abcd:abcd:abcd:abcd';
            $system = History::present(['user_id'=>null,'metadata'=>'{"actor_type":"system"}'] + $base, false);
            self::assertSame(lang('ActivityLog.system'), $system['user_name']);
            self::assertSame('', $system['ip_address']);
            self::assertSame($ip, History::present(['ip_address'=>$ip] + $base, false)['ip_address']);
            foreach (['onboarding_fail'=>'failed', 'access_denied'=>'blocked', 'onboarding_attempt'=>'attempt',
                'controlplane_whatsapp_test_send'=>'blocked', 'clinic_room_rename'=>'recorded'] as $event=>$outcome) {
                $row = self::ROW + ['event_type'=>$event,'ip'=>$ip, 'metadata_json'=>json_encode([
                    'clinic_id'=>17, 'notification_status'=>'blocked', 'provider_message_id'=>'PRIVATE',
                    'before'=>['name'=>'A'], 'changes'=>['name'=>'B'], 'patient'=>'PRIVATE',
                ])];
                $dto = History::present($row, true, false, [17=>'عيادة']);
                self::assertSame($ip, $dto['ip_address']);
                self::assertStringContainsString('عيادة', $dto['record']);
                self::assertSame(lang('ActivityLog.' . $outcome), $dto['result']);
                self::assertStringNotContainsString('PRIVATE', json_encode($dto));
            }
            self::assertSame('A', $dto['details'][lang('ActivityLog.before')]);
            self::assertSame('B', $dto['details'][lang('ActivityLog.after')]);
            $surface = ['event_type'=>'surface_get'];
            self::assertSame(17, History::platformClinic($surface + ['route'=>'/controlplane/clinics/17']));
            self::assertNull(History::platformClinic($surface + ['route'=>'/controlplane/clinics/17?token=PRIVATE']));
        });
    }

    public function testScheduleDeltaAndSpreadsheetSafety(): void
    {
        $this->bilingual(function (): void {
            $row = self::ROW + ['entity_type'=>'appointment','action'=>'schedule_amendment','metadata'=>json_encode([
                'audit_context'=>['at'=>'2026-01-03T10:00:00+02:00','channel'=>'web'],
                'before'=>['appointment_time'=>'10:00:00','notes'=>'PRIVATE'],
                'after'=>['appointment_time'=>'11:00:00','chair_name'=>'PRIVATE'],
            ])];
            $dto = History::present($row, false, true);
            self::assertSame('UTC+02:00', $dto['zone']);
            self::assertSame('10:00:00', $dto['details'][lang('ActivityLog.before')]);
            self::assertSame('11:00:00', $dto['details'][lang('ActivityLog.after')]);
            self::assertStringNotContainsString('PRIVATE', json_encode($dto));
            $status = History::present(['action'=>'status', 'description'=>'Appointment visit stage changed from scheduled to arrived'] + $row, false, true);
            self::assertSame(lang('UI.appointmentStageScheduled'), $status['details'][lang('ActivityLog.before')]);
            self::assertSame(lang('UI.appointmentStageArrived'), $status['details'][lang('ActivityLog.after')]);
            $correction = History::present(['entity_type'=>'treatment','action'=>'update','description'=>'Treating doctor #1 → #7'] + self::ROW, false, true);
            self::assertSame('7', $correction['details'][lang('ActivityLog.after')]);
            foreach (['=1','+1','-1','@x',"\t=1","\n +2","\u{FEFF}@x",'＝1'] as $formula) {
                $stream = fopen('php://memory', 'w+');
                History::csv($stream, [$formula, 'سارة, "اختبار"']);
                rewind($stream);
                self::assertSame(["'" . $formula, 'سارة, "اختبار"'], fgetcsv($stream, null, ',', '"', ''));
                fclose($stream);
            }
        });
    }

    private function bilingual(callable $test): void
    {
        $language = service('language');
        $previous = $language->getLocale();
        try {
            foreach (['en','ar'] as $locale) {
                $language->setLocale($locale);
                $test();
            }
        } finally {
            $language->setLocale($previous);
        }
    }
}
