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
            self::assertStringContainsString('#11 - Doctor snapshot',$text);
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
            self::assertStringContainsString('#4 - Recorded <room>',$room->item(0)->textContent);
            self::assertSame(0,$xp->query('//room')->length);
        }
    }

    public function testClinicOnlySettingsDiscloseIgnoredAdvancedControlsAndRetainProofPreview(): void
    {
        foreach (['en','ar'] as $locale) {
            $legacy=$this->render($locale,'hours');
            self::assertSame(0,$legacy->query('//form[contains(@action,"preview-schedule-impact")]//p[contains(@class,"settings-warning")]')->length);
            $xp=$this->render($locale,'hours-clinic');
            self::assertSame(1,$xp->query('//select[@name="scheduling_mode"]/option[@value="clinic_only"][@selected]')->length);
            self::assertSame(1,$xp->query('//section[contains(@class,"provider-schedules") and not(ancestor::details)]')->length);
            self::assertSame(1,$xp->query('//p[contains(@class,"settings-information")][following-sibling::section[contains(@class,"provider-schedules")]]')->length);
            self::assertSame(1,$xp->query('//form[contains(@action,"preview-schedule-impact")]')->length);
            self::assertSame(0,$xp->query('//input[@name="dynamic_doctor_scheduling_enabled"]')->length);
            self::assertSame(1,$xp->query('//fieldset[@data-legacy-scheduling][@disabled][@hidden]')->length);
            $advanced=$this->render($locale,'hours-advanced');
            self::assertSame(0,$advanced->query('//details//section[contains(@class,"provider-schedules")]')->length);
        }
    }
}
