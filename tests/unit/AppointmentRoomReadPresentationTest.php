<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Libraries\AppointmentRoomLabel;
use PHPUnit\Framework\TestCase;

/** Pure formatting and CLI synthetic presenter fixtures; no application, SQL or HTTP target. */
final class AppointmentRoomReadPresentationTest extends TestCase
{
    public function testPatientHistoryProjectsOnlyInstalledResourceFields(): void
    {
        foreach ([[], ['provider_user_id'], ['provider_user_id', 'room_id', 'room_name_snapshot']] as $installed) {
            $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
            $db->method('fieldExists')->willReturnCallback(static fn($field, $table) => $table === 'appointments' && in_array($field, $installed, true));
            $builder = $this->getMockBuilder(\CodeIgniter\Database\BaseBuilder::class)->disableOriginalConstructor()
                ->onlyMethods(['select', 'join', 'where', 'whereIn', 'get'])->getMock();
            $builder->expects(self::once())->method('select')->willReturnCallback(function ($fields) use ($builder, $installed) {
                foreach (['provider_user_id', 'room_id', 'room_name_snapshot'] as $field) {
                    self::assertSame(in_array($field, $installed, true), str_contains($fields, 'h.' . $field));
                }
                return $builder;
            });
            foreach (['join', 'where', 'whereIn'] as $method) $builder->method($method)->willReturnSelf();
            $result = $this->createMock(\CodeIgniter\Database\BaseResult::class);
            $result->method('getResultArray')->willReturn([]);
            $builder->method('get')->willReturn($result);
            $db->method('table')->with('appointments h')->willReturn($builder);
            (new \App\Services\PatientWorkspaceHistoryService($db))->clinicalRows(7, 11, [['event_type' => 'appointment', 'id' => 3]]);
        }
    }

    public function testStoredEvidenceIsIndependentFromCurrentRoomAndProviderNames(): void
    {
        self::assertSame('', AppointmentRoomLabel::forAppointment(['chair_name'=>'Room-looking legacy label']));
        self::assertSame('', AppointmentRoomLabel::forAppointment(['room_id'=>null,'room_name_snapshot'=>null]));
        self::assertSame('#4', AppointmentRoomLabel::forAppointment(['room_id'=>4]));
        self::assertSame('Historical snapshot', AppointmentRoomLabel::forAppointment(['room_name_snapshot'=>'Historical snapshot']));
        self::assertSame('#4 - Recorded room', AppointmentRoomLabel::forAppointment([
            'room_id'=>4,'room_name_snapshot'=>'Recorded room','name'=>'Renamed room',
            'is_active'=>0,'provider_user_id'=>4,'chair_name'=>'Different doctor',
        ]));
    }

    private function render(string $locale, string $scenario): \DOMXPath
    {
        $fixture=dirname(__DIR__).'/_support/fixtures/BookingPresenter.php';
        $lines=[]; $exitCode=0;
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture).' '.escapeshellarg($locale).' '.escapeshellarg($scenario).' 2>&1', $lines, $exitCode);
        self::assertSame(0,$exitCode,implode("\n",$lines));
        $html=implode("\n",$lines);
        $dom=new \DOMDocument(); @$dom->loadHTML($html);
        return new \DOMXPath($dom);
    }

    public function testReadCardKeepsDoctorAndRoomSeparateAndEscapedInBothLocales(): void
    {
        foreach (['en','ar'] as $locale) {
            $xp=$this->render($locale,'room-record');
            $text=$xp->query('//a')->item(0)->textContent;
            self::assertStringContainsString('Doctor snapshot - #11',$text);
            self::assertStringContainsString('#4 - Recorded <room>',$text);
            self::assertSame(0,$xp->query('//room')->length);
            self::assertSame(1,$xp->query('//a[contains(@href,"appointment/9")]')->length);
        }
    }

    public function testTodayRendersSeparateRecordedRoomInBothLocales(): void
    {
        foreach (['en','ar'] as $locale) {
            $lines=[]; $exitCode=0;
            $fixture=dirname(__DIR__).'/_support/fixtures/DashboardTodayTablePresenter.php';
            exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture).' '.escapeshellarg($locale).' allowed all_stages 2>&1',$lines,$exitCode);
            self::assertSame(0,$exitCode,implode("\n",$lines));
            $dom=new \DOMDocument(); @$dom->loadHTML(implode("\n",$lines)); $xp=new \DOMXPath($dom);
            $room=$xp->query('//*[@data-visit-id="101"]//small[contains(@class,"resource-room")]');
            self::assertSame(1,$room->length);
            self::assertSame('Recorded <room>', $room->item(0)->textContent);
            $reference = '//*[@data-visit-id="101"]//small[contains(@class,"resource-reference")]/bdi[2]';
            self::assertSame('#4 - Recorded <room>', $xp->evaluate('string('.$reference.')'));
            self::assertSame('#4 - Recorded <room>', $xp->evaluate('string(//*[@data-visit-id="101"]/@data-room)'));
            self::assertSame(0,$xp->query('//room')->length);
        }
    }

    public function testHistoricalModesRenderTheSameLocalizedClinicHoursForm(): void
    {
        foreach (['en','ar'] as $locale) {
            $labels=require dirname(__DIR__,2).'/app/Language/'.$locale.'/DoctorScheduleSettings.php';
            foreach (['hours','hours-clinic','hours-advanced'] as $scenario) {
                $xp=$this->render($locale,$scenario);
                $form='//form[contains(@action,"settings/save-schedule") and @method="post"]';
                self::assertSame(1,$xp->query($form)->length);
                foreach (['target_type'=>'clinic_hours','working_hours_start'=>'09:00','working_hours_end'=>'17:00','csrf_test'=>'synthetic'] as $name=>$value) {
                    self::assertSame(1,$xp->query($form.'//input[@name="'.$name.'" and @value="'.$value.'"]')->length);
                }
                self::assertSame(5,$xp->query($form.'//input[@name="working_days[]" and @checked]')->length);
                self::assertSame(1,$xp->query($form.'//select[@name="appointment_duration"]/option[@value="30" and @selected]')->length);
                self::assertSame($labels['saveHours'],$xp->evaluate('string('.$form.'//button[@type="submit" and not(@disabled)])'));
                self::assertSame(1,$xp->query('//a[contains(@href,"settings/schedule-impact-recheck")]')->length);
                self::assertSame(0,$xp->query('//*[@name="scheduling_mode" or @name="dynamic_doctor_scheduling_enabled" or @name="provider_user_id" or @data-legacy-scheduling]')->length);
                self::assertSame(1,$xp->query('//section[@id="clinic-doctors"]')->length);
                self::assertSame(1,$xp->query('//section[@id="treatment-rooms"]')->length);
            }
        }
    }
}
