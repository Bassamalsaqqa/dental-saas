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

    public function testManualBookingUsesTruthfulLabelsAndExplicitChoice(): void
    {
        foreach (['en','ar'] as $locale) {
            $dom = $this->render($locale,'legacy');
            $xp = new \DOMXPath($dom);
            self::assertSame(1,$xp->query('//select[@name="chair_name"]')->length);
            self::assertSame(0,$xp->query('//select[@name="provider_user_id"]')->length);
            self::assertSame(0,$xp->query('//select[@name="chair_name"]/option[@selected]')->length);
            self::assertSame(0,$xp->query('//a[contains(@href,"settings")]')->length,'Unauthorized settings navigation stays hidden.');
            self::assertSame($locale==='ar'?'عمود الحجز:':'Booking column:',trim(str_replace(' *','',$xp->query('//label[@for="chairName"]')->item(0)->textContent)));
        }
    }

    public function testHistoricalAndValidationColumnSelectionsArePreserved(): void
    {
        foreach (['edit'=>'Historical column','reentry'=>'Column B'] as $scenario=>$expected) {
            $xp = new \DOMXPath($this->render('en',$scenario));
            self::assertSame($expected,$xp->query('//select[@name="chair_name"]/option[@selected]')->item(0)->getAttribute('value'));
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

    public function testLegacyBookingColumnsDisplayDistinctionHelp(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $dom = $this->render($locale, 'hours');
            $xp = new \DOMXPath($dom);
            $help = $xp->query('//fieldset[@data-legacy-scheduling]//p[contains(@class, "settings-information")]');
            self::assertSame(1, $help->length, "Legacy booking column distinction help must be rendered in {$locale}");
            self::assertStringContainsString(
                $locale === 'ar' ? 'هاي أسماء بتكتبها لأعمدة الحجز. إضافة طبيب ما بتغيّرها وما بتربط المواعيد بحسابه.' : 'These names are manual booking-column labels',
                $help->item(0)->textContent
            );
        }
    }

    public function testStaffProfileRendersSalaryDistinctionGuidance(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $dom = $this->render($locale, 'user-show');
            $xp = new \DOMXPath($dom);
            self::assertSame(1, $xp->query('//a[contains(@href,"settings?tab=hours&provider_user_id=15#provider-15")]')->length);
            $staff = new \DOMXPath($this->render($locale, 'user-staff'));
            self::assertSame(0, $staff->query('//a[contains(@href,"provider_user_id=")]')->length);
            $paused = new \DOMXPath($this->render($locale, 'user-paused'));
            $link = $paused->query('//a[contains(@href,"provider_user_id=15#provider-15")]');
            self::assertSame(1, $link->length);
            $labels = require APPPATH . 'Language/' . $locale . '/DoctorScheduleSettings.php';
            self::assertStringContainsString($labels['paused'], $link->item(0)->textContent);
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
