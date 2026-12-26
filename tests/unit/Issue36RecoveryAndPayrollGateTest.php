<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\TenantFilter;
use App\Libraries\StudioContext;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use Locale;

/**
 * Focused tests for Issue #36:
 * - Stale context HTML 403 vs JSON 403 preservation
 * - Control Plane active multi-tab 404 recovery vs concealment
 * - users/show payroll link form gating and localized restrictions
 */
final class Issue36RecoveryAndPayrollGateTest extends CIUnitTestCase
{
    private string $originalDefaultLocale;
    private string $originalLanguageLocale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalDefaultLocale = Locale::getDefault();
        $this->originalLanguageLocale = service('language')->getLocale();
    }

    protected function tearDown(): void
    {
        Locale::setDefault($this->originalDefaultLocale);
        service('language')->setLocale($this->originalLanguageLocale);
        Services::resetSingle('permission');
        Services::resetSingle('request');
        session()->destroy();
        parent::tearDown();
    }

    public function testStudioStatusRendersStaleContext403EnAndArWithoutAutoResubmit(): void
    {
        session()->set([
            'user_id' => 15,
            'identity' => 'operator@example.test',
            'active_clinic_id' => 7,
            'active_clinic_membership_id' => 23,
            'global_mode' => false,
            'is_impersonating' => false,
        ]);

        foreach (['en' => 'Your clinic or account changed', 'ar' => 'تغيّرت العيادة أو الحساب'] as $locale => $expectedTitle) {
            session()->set('ui_locale', $locale);
            $request = Services::incomingrequest(null, false);
            $request->setLocale($locale);
            Services::injectMock('request', $request);

            $html = view('errors/html/studio_status', [
                'statusPageCode' => 403,
                'statusContextReason' => 'stale_context',
            ], ['saveData' => false]);

            self::assertStringContainsString($expectedTitle, $html);
            self::assertStringContainsString(lang('Studio.status403ContextHelp', [], $locale), $html);
            self::assertStringContainsString(lang('Studio.statusCheckRecord', [], $locale), $html);
            self::assertStringContainsString('clinic/select', $html);
            self::assertStringNotContainsString('http-equiv="refresh"', strtolower($html));
            self::assertStringNotContainsString('.submit(', $html);
        }
    }

    public function testStudioStatusGlobalMode404OffersExitOnlyForVerifiedSuperAdmin(): void
    {
        session()->set([
            'user_id' => 99,
            'identity' => 'platform@example.test',
            'global_mode' => true,
            'is_impersonating' => false,
            'cp_ui_locale' => 'en',
        ]);

        // Verified Super Admin gets recovery UI + secure POST controlplane/exit with rendered_context
        $superAdminStub = new class {
            public function isSuperAdmin(int $userId): bool
            {
                return $userId === 99;
            }
        };
        Services::injectMock('permission', $superAdminStub);
        $request = Services::incomingrequest(null, false);
        $request->setLocale('en');
        Services::injectMock('request', $request);

        $adminHtml = view('errors/html/studio_status', [
            'statusPageCode' => 404,
            'statusContextReason' => 'global_mode_active',
            'statusRequestMethod' => 'POST',
        ], ['saveData' => false]);

        self::assertStringContainsString(lang('Studio.status404GlobalTitle', [], 'en'), $adminHtml);
        self::assertStringContainsString(lang('Studio.status404GlobalHelp', [], 'en'), $adminHtml);
        self::assertStringContainsString(lang('Studio.statusCheckRecord', [], 'en'), $adminHtml);
        self::assertStringContainsString('controlplane/exit', $adminHtml);
        self::assertStringContainsString('name="rendered_context"', $adminHtml);
        self::assertStringContainsString(StudioContext::marker(), $adminHtml);
        self::assertStringContainsString('controlplane/dashboard', $adminHtml);
        self::assertStringNotContainsString('clinic/select', $adminHtml);

        // Non-super-admin MUST stay concealed (standard 404, no exit form, no Control Plane explanation)
        $nonAdminStub = new class {
            public function isSuperAdmin(int $userId): bool
            {
                return false;
            }
        };
        Services::injectMock('permission', $nonAdminStub);

        $concealedHtml = view('errors/html/studio_status', [
            'statusPageCode' => 404,
            'statusContextReason' => 'global_mode_active',
            'statusRequestMethod' => 'GET',
        ], ['saveData' => false]);

        self::assertStringContainsString(lang('Studio.status404Title', [], 'en'), $concealedHtml);
        self::assertStringNotContainsString('controlplane/exit', $concealedHtml);
        self::assertStringNotContainsString(lang('Studio.status404GlobalTitle', [], 'en'), $concealedHtml);
    }

    private function makeRequest(string $path, string $method = 'GET', string $accept = 'text/html'): IncomingRequest
    {
        $request = new IncomingRequest(config('App'), new SiteURI(config('App'), ltrim($path, '/')), null, new UserAgent());
        $request->setMethod($method);
        $request->setHeader('Accept', $accept);
        return $request;
    }

    public function testTenantFilterGlobalModePreservesJson403ConcealmentAndAdminHtml404Recovery(): void
    {
        session()->set([
            'user_id' => 99,
            'identity' => 'platform@example.test',
            'global_mode' => true,
            'is_impersonating' => false,
            'cp_ui_locale' => 'ar',
        ]);

        $superAdminStub = new class {
            public function isSuperAdmin(int $userId): bool
            {
                return $userId === 99;
            }
        };
        Services::injectMock('permission', $superAdminStub);

        // JSON/API keeps exact 403 contract
        $apiRequest = $this->makeRequest('api/search/patients', 'GET', 'application/json');
        $apiRes = (new TenantFilter())->before($apiRequest);
        self::assertSame(403, $apiRes->getStatusCode());
        self::assertSame('forbidden', json_decode((string) $apiRes->getBody(), true)['error']['code'] ?? null);

        // Super Admin HTML GET /finance returns concealed HTTP 404 with recovery UI
        $htmlRequest = $this->makeRequest('finance', 'GET', 'text/html');
        Services::injectMock('request', $htmlRequest);

        $htmlRes = (new TenantFilter())->before($htmlRequest);
        self::assertNotNull($htmlRes, 'Expected 404 recovery Response for active Control Plane HTML navigation.');
        self::assertSame(404, $htmlRes->getStatusCode());
        self::assertStringContainsString('controlplane/exit', (string) $htmlRes->getBody());
        self::assertStringContainsString(lang('Studio.status404GlobalTitle', [], 'ar'), (string) $htmlRes->getBody());
        self::assertStringContainsString('no-store', strtolower($htmlRes->getHeaderLine('Cache-Control')));

        // Non-super-admin HTML GET /finance still throws PageNotFoundException
        $nonAdminStub = new class {
            public function isSuperAdmin(int $userId): bool
            {
                return false;
            }
        };
        Services::injectMock('permission', $nonAdminStub);

        $this->expectException(PageNotFoundException::class);
        (new TenantFilter())->before($htmlRequest);
    }

    public function testUsersShowGatesPayrollFormsBehindUsersEditAndExplainsRestriction(): void
    {
        $source = file_get_contents(APPPATH . 'Views/users/show.php');
        self::assertIsString($source);

        // View must explicitly gate payroll create/link forms with both users:edit and finance:edit
        self::assertMatchesRegularExpression(
            '/\$canLinkPayroll\s*=\s*.*\$canEditUsers.*\$canEditFinance/s',
            $source,
            'users/show must enforce $canEditUsers and $canEditFinance before rendering payroll link forms.'
        );
        self::assertStringContainsString('DoctorScheduleSettings.payrollLinkPermissionDenied', $source);
        self::assertStringContainsString('DoctorScheduleSettings.payrollLinkContextBlocked', $source);
        self::assertStringContainsString('DoctorScheduleSettings.payrollLinkUnavailable', $source);

        // Bilingual keys must exist in both EN and AR
        foreach (['payrollLinkPermissionDenied', 'payrollLinkContextBlocked', 'payrollLinkUnavailable'] as $key) {
            self::assertNotSame('DoctorScheduleSettings.' . $key, lang('DoctorScheduleSettings.' . $key, [], 'en'));
            self::assertNotSame('DoctorScheduleSettings.' . $key, lang('DoctorScheduleSettings.' . $key, [], 'ar'));
        }
    }

    public function testNativeStaleRenderedContextKeeps303RecoveryAndAjaxKeeps403Json(): void
    {
        session()->set([
            'user_id' => 15,
            'identity' => 'operator@example.test',
            'active_clinic_id' => 7,
            'active_clinic_membership_id' => 23,
            'global_mode' => false,
            'is_impersonating' => false,
        ]);

        // Ordinary native form submission with stale rendered_context stays on StudioSubmissionFilter 303 redirect
        $nativeReq = $this->makeRequest('inventory/store', 'POST', 'text/html');
        $nativeReq->setGlobal('post', ['rendered_context' => 'stale-marker', 'notes' => 'do-not-save']);
        $nativeRes = (new \App\Filters\StudioSubmissionFilter())->before($nativeReq);
        self::assertSame(303, $nativeRes->getStatusCode());
        self::assertStringContainsString('clinic/select', $nativeRes->getHeaderLine('Location'));
        self::assertSame(lang('Studio.submissionChanged'), session()->getFlashdata('error'));

        // AJAX stale rendered_context keeps JSON 403 tenant_context_changed contract
        $ajaxReq = $this->makeRequest('inventory/store', 'POST', 'application/json');
        $ajaxReq->setHeader('X-Requested-With', 'XMLHttpRequest');
        $ajaxReq->setGlobal('post', ['rendered_context' => 'stale-marker']);
        $ajaxRes = (new \App\Filters\StudioSubmissionFilter())->before($ajaxReq);
        self::assertSame(403, $ajaxRes->getStatusCode());
        self::assertSame('tenant_context_changed', json_decode((string) $ajaxRes->getBody(), true)['error']['code'] ?? null);

        // TenantFilter stale X-Studio-Context header check (JSON vs HTML branch)
        $staleHeaderReq = $this->makeRequest('finance', 'GET', 'text/html');
        $staleHeaderReq->setHeader('X-Studio-Context', 'stale-header');
        self::assertTrue(StudioContext::stale($staleHeaderReq));
    }
}
