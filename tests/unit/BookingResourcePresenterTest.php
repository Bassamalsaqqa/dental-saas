<?php
namespace Tests\unit;

use PHPUnit\Framework\TestCase;

final class BookingResourcePresenterTest extends TestCase
{
    private function render(string $locale, string $scenario): \DOMDocument
    {
        $fixture = dirname(__DIR__).'/_support/fixtures/BookingPresenter.php';
        $html = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture).' '.escapeshellarg($locale).' '.escapeshellarg($scenario));
        self::assertIsString($html);
        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        return $dom;
    }

    public function testPreferredRoomIsOfferedWithoutSelectingEitherResource(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $xp = new \DOMXPath($this->render($locale, 'clinic-registration'));
            self::assertSame(1, $xp->query('//option[@value="11" and @data-preferred-room="32"]')->length);
            self::assertSame(1, $xp->query('//button[@id="booking-preferred-room" and @type="button" and @hidden]')->length);
            self::assertSame(0, $xp->query('//select[@id="roomSelect" or @id="providerSelect"]/option[@selected and @value!=""]')->length);
        }
    }

    public function testOnlyMissingAuthorizedResourcesAreOfferedBeforeFirstBooking(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['both'=>[1,1], 'room'=>[0,1], 'doctor'=>[1,0], 'reader'=>[0,0]] as $scenario=>[$doctor,$room]) {
                $xp = new \DOMXPath($this->render($locale, 'setup-'.$scenario));
                self::assertSame($doctor, $xp->query('//a[contains(@href,"users/create")]')->length);
                self::assertSame($room, $xp->query('//a[contains(@href,"setting-room-name-new")]')->length);
                self::assertSame(0, $xp->query('//*[@name="patient_id"]')->length);
                $messages = array_map(static fn($node) => trim($node->textContent),
                    iterator_to_array($xp->query('//section[@role="status"]//p')));
                $schedule = require dirname(__DIR__, 2)."/app/Language/$locale/DoctorScheduling.php";
                $studio = require dirname(__DIR__, 2)."/app/Language/$locale/Studio.php";
                self::assertSame($scenario === 'reader', in_array($schedule['askManager'], $messages, true));
                self::assertSame((bool) $doctor, in_array($studio['deskNewDoctor'], $messages, true));
            }
        }
    }

    public function testRetiredSettingsNeverRestoreManualColumns(): void
    {
        foreach (['en','ar'] as $locale) {
            $xp = new \DOMXPath($this->render($locale, 'legacy'));
            self::assertSame(0,$xp->query('//*[@name="chair_name"]')->length);
            foreach (['provider_user_id', 'room_id'] as $name) {
                self::assertSame(1,$xp->query('//select[@name="'.$name.'"][@required]')->length);
            }
            self::assertSame(0,$xp->query('//a[contains(@href,"settings")]')->length);
            $edit = new \DOMXPath($this->render($locale,'edit'));
            self::assertStringContainsString('Historical column', $edit->document->textContent);
            $retry = new \DOMXPath($this->render($locale,'reentry'));
            self::assertSame('32',$retry->query('//select[@name="room_id"]/option[@selected]')->item(0)->getAttribute('value'));
        }
    }

    public function testBookingSettingsLinkIsLocalizedForAuthorizedReaders(): void
    {
        foreach (['en'=>'Booking settings','ar'=>'إعدادات الحجز'] as $locale=>$text) {
            $xp=new \DOMXPath($this->render($locale,'settings'));
            $links=$xp->query('//a[contains(@href,"settings?tab=hours")]');
            self::assertSame(1,$links->length);
            self::assertSame($text,$links->item(0)->textContent);
            self::assertSame($locale==='ar'?'rtl':'ltr',$xp->query('//html')->item(0)->getAttribute('dir'));
        }
    }

    public function testDynamicSchedulingRetainsStableDoctorIdsAndUnavailableGuard(): void
    {
        foreach (['en','ar'] as $locale) {
            $xp = new \DOMXPath($this->render($locale,'dynamic'));
            self::assertSame(1,$xp->query('//select[@name="provider_user_id"]/option[@value="11"]')->length);
            self::assertSame(0,$xp->query('//select[@name="chair_name"]')->length);
            $xp = new \DOMXPath($this->render($locale,'unavailable'));
            self::assertSame(1,$xp->query('//select[@name="provider_user_id"][@disabled]')->length);
        }
    }

    public function testClinicHoursAlwaysUseOneRosterAndNamedRooms(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['hours','hours-clinic','hours-advanced'] as $fixture) {
                $xp = new \DOMXPath($this->render($locale, $fixture));
                self::assertSame(1, $xp->query('//*[@id="clinic-doctors"]')->length);
                self::assertSame(1, $xp->query('//*[@id="treatment-rooms"]')->length);
                self::assertSame(0, $xp->query('//details|//*[@data-legacy-scheduling or @name="scheduling_mode"]')->length);
            }
        }
    }

    public function testStaffProfileRendersSalaryDistinctionGuidance(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $dom = $this->render($locale, 'user-show');
            $xp = new \DOMXPath($dom);
            self::assertSame(1, $xp->query('//a[contains(@href,"appointment/create?provider_user_id=15")]')->length);
            $staff = new \DOMXPath($this->render($locale, 'user-staff'));
            self::assertSame(0, $staff->query('//a[contains(@href,"provider_user_id=")]')->length);
            $paused = new \DOMXPath($this->render($locale, 'user-paused'));
            $link = $paused->query('//a[contains(@href,"provider_user_id=15")]');
            self::assertSame(1, $link->length);
            $labels = require APPPATH . 'Language/' . $locale . '/DoctorScheduleSettings.php';
            self::assertStringNotContainsString($labels['paused'], $link->item(0)->textContent);
            $guidance = $xp->query('//section[contains(@class, "staff-provider-section")]//p[contains(@class, "staff-provider-guidance")]');
            self::assertSame(1, $guidance->length, "Staff profile provider section must render salary distinction guidance in {$locale}");
            self::assertStringContainsString(
                $locale === 'ar' ? 'ادفع هنا الحصص المسجلة على معاملات المرضى' : 'Pay shares recorded on patient transactions here',
                $guidance->item(0)->textContent
            );
        }
    }

    public function testDesignProofPresenterAnnotatesOnlyCanonicalPatientForm(): void
    {
        $fixture = dirname(__DIR__) . '/_support/fixtures/DesignProofPresenter.php';
        foreach (['en', 'ar'] as $locale) {
            foreach (['direction-1', 'direction-2', 'direction-3'] as $dir) {
                $html = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' ' . escapeshellarg($locale) . ' ' . escapeshellarg($dir) . ' default');
                self::assertIsString($html);
                $dom = new \DOMDocument();
                @$dom->loadHTML($html);
                $xp = new \DOMXPath($dom);

                // Assert exactly one form carries data-proof-direction
                $annotated = $xp->query('//form[@data-proof-direction]');
                self::assertSame(1, $annotated->length, "Exactly 1 form must carry data-proof-direction for {$locale} {$dir}");

                // Assert it is the canonical form carrying data-patient-create-form
                $patientForm = $xp->query('//form[@data-patient-create-form and @data-proof-direction="' . $dir . '"]');
                self::assertSame(1, $patientForm->length, "data-proof-direction must be attached to form[data-patient-create-form] for {$locale} {$dir}");

                // Assert zero dialog forms carry data-proof-direction
                $dialogForms = $xp->query('//dialog//form[@data-proof-direction]');
                self::assertSame(0, $dialogForms->length, "Dialog forms must never receive data-proof-direction for {$locale} {$dir}");
            }
        }
    }
}
