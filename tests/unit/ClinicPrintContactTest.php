<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SettingsService;
use CodeIgniter\Test\CIUnitTestCase;

final class ClinicPrintContactTest extends CIUnitTestCase
{
    private function contact(array $settings, string $locale): array
    {
        $source = new class($settings) extends SettingsService {
            public function __construct(array $settings)
            {
                $this->settings = $settings + ['clinic_name' => 'Synthetic'];
            }
        };
        $clinic = $source->getClinicInfo();
        $language = service('language');
        $original = $language->getLocale();
        $language->setLocale($locale);
        ob_start();
        try {
            include APPPATH . 'Views/components/clinic_print_contact.php';
            return [$clinic, trim(ob_get_contents())];
        } finally {
            ob_end_clean();
            $language->setLocale($original);
        }
    }

    public function testMissingContactsPrintNothing(): void
    {
        foreach (['ar', 'en'] as $locale) {
            [$clinic, $html] = $this->contact([], $locale);
            self::assertSame('', $html);
            foreach (['address', 'phone', 'email', 'website', 'tagline'] as $field) {
                self::assertSame('', $clinic[$field]);
            }
        }
    }

    public function testOnlyConfiguredFieldsAppearWithEscapingAndDirection(): void
    {
        foreach (['ar' => 'الهاتف', 'en' => 'Phone'] as $locale => $label) {
            [, $html] = $this->contact(['clinic_phone' => '+970 000', 'clinic_address' => '<b>Clinic</b>'], $locale);
            self::assertStringContainsString($label, $html);
            self::assertStringContainsString('<bdi dir="ltr">+970 000</bdi>', $html);
            self::assertStringContainsString('&lt;b&gt;Clinic&lt;/b&gt;', $html);
            self::assertSame(1, substr_count($html, '<bdi '));
        }
    }
}
