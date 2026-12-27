<?php
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Pure synthetic CLI fixtures; never opens an SQL or HTTP connection. */
final class StaffMilestoneTest extends TestCase
{
    private function render(string $locale, string $scenario): string
    {
        $output=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/_support/fixtures/StaffMilestonePresenter.php').' '.escapeshellarg($locale).' '.escapeshellarg($scenario));
        self::assertIsString($output);
        return $output;
    }

    public function testInvalidUpdateRetainsRoleAndSerializableErrorsInScopedRetry(): void
    {
        foreach(['en','ar'] as $locale) {
            $result=json_decode($this->render($locale,'invalid-update'),true,512,JSON_THROW_ON_ERROR);
            self::assertSame(['role'=>'invalid'], $result['draft']);
            self::assertSame(str_repeat('a', 64), $result['reviewed']);
            self::assertIsArray($result['errors']);
            self::assertArrayHasKey('role',$result['errors']);
            self::assertArrayNotHasKey('validation',$result);
        }
    }

    public function testIdentityFactsAndRetainedRoleAreEscapedAndEditableScopeIsBounded(): void
    {
        foreach(['en','ar'] as $locale) {
            $html=$this->render($locale,'edit');
            $dom=new \DOMDocument();@$dom->loadHTML($html);$xp=new \DOMXPath($dom);
            self::assertSame(0,$xp->query('//input[not(@type="hidden" and @name="role_reviews")]')->length);
            self::assertSame(1,$xp->query('//input[@type="hidden" and @name="role_reviews"]')->length);
            self::assertSame(1,$xp->query('//select[@name="role"]/option[@value="3" and @selected]')->length);
            $platform = $locale === 'ar' ? 'المنصة' : 'Platform';
            $clinic = $locale === 'ar' ? 'العيادة' : 'Clinic';
            self::assertSame("$platform · Desk <A>", trim($xp->evaluate('string(//option[@value="2"])')));
            self::assertSame("$clinic · Desk <A>", trim($xp->evaluate('string(//option[@value="3"])')));
            self::assertSame("$platform · Desk <A>", trim($xp->evaluate('string(//p/bdi)')));
            self::assertSame(1,$xp->query('//select[@aria-invalid="true" and @aria-describedby="role-error"]')->length);
            self::assertSame(1,$xp->query('//p[@id="role-error"]')->length);
            self::assertStringContainsString('Target &lt;name&gt;',$html);
            self::assertStringContainsString('Synthetic department',$html);
            self::assertStringNotContainsString('<invalid name>',$html);
        }
    }

    public function testEditPageTargetsMemberAndPreservesLayoutActor(): void
    {
        foreach(['en','ar'] as $locale) {
            $html=$this->render($locale,'edit-page');
            $dom=new \DOMDocument();@$dom->loadHTML($html);$xp=new \DOMXPath($dom);
            self::assertSame(1,$xp->query('//form[@action="http://synthetic.invalid/users/25/update"]')->length);
            self::assertSame(1,$xp->query('//*[@data-layout-actor="1"]')->length);
            self::assertSame(1,$xp->query('//button[@data-url="http://synthetic.invalid/users/25/toggle-status" and @disabled]')->length);
            self::assertSame(0,$xp->query('//input[@name="email" or @name="password" or @name="status"]')->length);
        }
    }

    public function testBothCreationPresentersShowArrayErrorsAndOmitIgnoredStatus(): void
    {
        foreach(['en','ar'] as $locale) foreach(['create','legacy-create'] as $scenario) {
            $html=$this->render($locale,$scenario);
            $dom=new \DOMDocument();@$dom->loadHTML($html);$xp=new \DOMXPath($dom);
            self::assertSame(0,$xp->query('//*[@name="status"]')->length);
            self::assertSame(1,$xp->query('//select[@name="role"]/option[@value="3" and @selected]')->length);
            self::assertStringContainsString($locale==='ar'?'يرجى اختيار دور صالح.':'Choose a valid role.',$html);
            self::assertStringContainsString('&lt;invalid name&gt;',$html);
            self::assertSame(1,$xp->query('//select[@name="department"]/option[@value="dental" and @selected]')->length);
            self::assertSame(2,$xp->query('//input[@type="password" and not(@value) and (@name="password" or @name="password_confirm")]')->length);
            self::assertStringNotContainsString('never-redisplay', $html);
            foreach (['last_name'=>'Second "name"', 'phone'=>'0123456789', 'email'=>'staff@synthetic.invalid', 'hire_date'=>'2026-01-02'] as $field=>$expected) {
                self::assertSame($expected, $xp->evaluate('string(//input[@name="'.$field.'"]/@value)'));
            }
            self::assertSame('Retained <name>',$xp->query('//input[@name="first_name"]')->item(0)->getAttribute('value'));
        }
    }
}
