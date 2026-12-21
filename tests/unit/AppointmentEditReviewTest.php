<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\AppointmentEditReview;
use App\Libraries\FormRetry;
use CodeIgniter\Exceptions\PageNotFoundException;
use PHPUnit\Framework\TestCase;

final class AppointmentEditReviewTest extends TestCase
{
    public function testJoinedEditorAndLockedRowAgreeAndSameSecondEditsInvalidateReview(): void
    {
        $row = [
            'id'=>7, 'clinic_id'=>2, 'patient_id'=>8, 'appointment_date'=>'2030-01-07',
            'appointment_time'=>'09:00:00', 'duration'=>30, 'provider_user_id'=>4, 'room_id'=>3,
            'chair_name'=>'Doctor', 'room_name_snapshot'=>'Room', 'status'=>'scheduled',
            'appointment_type'=>'cleaning', 'notes'=>null, 'updated_at'=>'2030-01-01 09:00:00',
        ];
        $joined = ['patient_number'=>'P4', 'creator_first_name'=>'Test', 'creator_last_name'=>'Operator',
            'first_name'=>'Test', 'last_name'=>'Patient', 'gender'=>'female', 'email'=>null, 'phone'=>''] + $row;
        $reviewed = AppointmentEditReview::revision($joined);
        self::assertSame($reviewed, AppointmentEditReview::revision(array_reverse($row, true)));
        foreach (array_keys($row) as $field) {
            self::assertNotSame($reviewed, AppointmentEditReview::revision([$field=>'changed'] + $row), $field);
        }
    }

    public function testRetryOnlyRestoresVisibleFieldsWhileTheReviewedRowStillMatches(): void
    {
        $request = new class {
            public function getPost(string $name): mixed
            {
                return ['notes'=>'Keep me', 'appointment_time'=>'11:15', 'provider_user_id'=>['bad'],
                    'patient_id'=>25, 'status'=>'completed', 'amendment_key'=>str_repeat('a', 32)][$name] ?? null;
            }
        };
        $draft = AppointmentEditReview::draft($request, false);
        self::assertSame(['appointment_time'=>'11:15', 'notes'=>'Keep me'], $draft);
        $revision = AppointmentEditReview::revision(['id'=>1, 'notes'=>'current']);
        $retry = ['reviewed'=>$revision, 'draft'=>$draft, 'errors'=>['appointment_time'=>'invalid'], 'message'=>'invalid'];
        self::assertSame($retry, AppointmentEditReview::recover($retry, $revision, true, null));
        $locked = AppointmentEditReview::recover($retry, $revision, false, null);
        self::assertSame(['notes'=>'Keep me'], $locked['draft']);
        self::assertSame([], $locked['errors']);
        foreach (['', null, [$revision], str_repeat('0', 64)] as $submitted) {
            $stale = AppointmentEditReview::recover(['reviewed'=>$submitted] + $retry, $revision, true, null);
            self::assertSame([], $stale['draft']);
            self::assertSame([], $stale['errors']);
            self::assertSame('AppointmentEdit.changed', $stale['message']);
        }
    }

    public function testBilingualBookingFieldsRenderOnlyTheScopedDraftAndSavedStage(): void
    {
        $render = static function (array $edit_retry): string {
            $editing = $is_reschedulable = true;
            $errors = [];
            $clinic_today = '2030-01-01';
            $v4Can = static fn() => false;
            $appointment = [
                'id'=>7, 'patient_id'=>8, 'appointment_date'=>'2030-01-07', 'appointment_time'=>'09:00:00',
                'duration'=>30, 'provider_user_id'=>4, 'room_id'=>3, 'status'=>'confirmed',
                'appointment_type'=>'cleaning', 'notes'=>'Current visit',
            ];
            $booking_context = ['providers'=>[['user_id'=>4, 'name'=>'Doctor']], 'rooms'=>[['id'=>3, 'name'=>'Room']]];
            ob_start();
            try {
                require APPPATH . 'Views/appointment/partials/studio_booking_fields.php';
                return ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };
        $language = service('language');
        $initial = $language->getLocale();
        try {
            foreach (['en', 'ar'] as $locale) {
                $language->setLocale($locale);
                $html = $render(['draft'=>['notes'=>'<draft>', 'appointment_time'=>'11:00']]);
                self::assertStringContainsString('&lt;draft&gt;', $html);
                self::assertStringContainsString('"selectedTime":"11:00"', $html);
                self::assertStringContainsString('"originalTime":"09:00"', $html);
                self::assertStringNotContainsString('name="status"', $html);
                self::assertStringContainsString(lang('UI.appointmentStageConfirmed'), $html);
                $current = $render(['draft'=>[]]);
                self::assertStringContainsString('Current visit', $current);
                self::assertStringContainsString('"selectedTime":"09:00"', $current);
            }
        } finally {
            $language->setLocale($initial);
        }
    }

    public function testAmendmentValidationRetainsTheRequestKeyOnlyAtTheReviewedSchedule(): void
    {
        $draft = ['amendment_key'=>str_repeat('a', 32), 'amendment_revision'=>'2', 'appointment_time'=>'11:15'];
        $retry = ['draft'=>$draft, 'errors'=>['amendment_reason'=>'required'], 'message'=>'invalid'];
        self::assertSame($retry, AppointmentEditReview::recover($retry, '', false, 2));
        $changed = AppointmentEditReview::recover($retry, '', false, 3);
        self::assertSame([], $changed['draft']);
        self::assertSame('AppointmentEdit.correctionChanged', $changed['message']);
    }

    public function testTabTokensAreSingleUseAndBoundToActorClinicRecordAndEditorMode(): void
    {
        $session = new class {
            public array $context = ['active_clinic_id'=>3, 'user_id'=>2];
            private array $temp = [];
            public function get($key) { return $this->context[$key] ?? null; }
            public function getTempKeys() { return array_keys($this->temp); }
            public function getTempdata($key) { return $this->temp[$key] ?? null; }
            public function setTempdata($key, $value, $ttl) { $this->temp[$key] = $value; }
            public function removeTempdata($key) { unset($this->temp[$key]); }
        };
        $path = AppointmentEditReview::path(1, false);
        $one = FormRetry::issue($session, $path, ['draft'=>['notes'=>'one']]);
        $two = FormRetry::issue($session, $path, ['draft'=>['notes'=>'two']]);
        $context = $session->context;
        foreach ([[$path, ['user_id'=>8]], [$path, ['active_clinic_id'=>9]],
            [AppointmentEditReview::path(1, true), []], [AppointmentEditReview::path(2, false), []]] as [$target, $override]) {
            $session->context = $override + $context;
            try {
                FormRetry::take($session, $target, $one);
                self::fail('Unrelated editor accepted the draft');
            } catch (PageNotFoundException $exception) {
                self::assertSame(404, $exception->getCode());
            }
        }
        self::assertSame('two', FormRetry::take($session, $path, $two)['draft']['notes']);
        $first = FormRetry::take($session, $path, $one);
        self::assertSame('one', $first['draft']['notes']);
        self::assertNotSame($one, $first['languageRetry']);
        $this->expectException(PageNotFoundException::class);
        FormRetry::take($session, $path, $one);
    }
}
