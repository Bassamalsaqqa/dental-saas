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
            'finance'=>'create update delete payment refund void write_off receipt_apply receipt_move invoice_correction_approved invoice_correction_issued invoice_replacement_linked invoice_credit_applied invoice_credit_application_returned',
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
