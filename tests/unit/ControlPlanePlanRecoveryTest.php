<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\ControlPlane\Plans;
use App\Libraries\PlatformFormResult;
use App\Libraries\PlatformPage;
use App\Services\ControlPlaneAuditService;
use App\Services\PlatformPlanEditor;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;

/** Exercise the real editor and session handoff with a synthetic row and no model or database. */
final class ControlPlanePlanRecoveryTest extends CIUnitTestCase
{
    private const PATH = 'controlplane/plans/41/edit?q=First+plan&status=active&page=2';
    private const PLAN = ['id'=>41, 'name'=>'First plan', 'status'=>'active', 'limits_json'=>'{}', 'features_json'=>'{}'];

    protected function setUp(): void
    {
        parent::setUp();
        Services::resetSingle('renderer');
        self::assertFalse(config('StudioThemes')->enabled);
        session()->set(['user_id'=>7, 'global_mode'=>true, 'active_clinic_id'=>null, 'is_impersonating'=>false]);
    }

    protected function tearDown(): void
    {
        // The application renderer retains view variables between calls in the same PHP process.
        Services::resetSingle('renderer');
        session()->destroy();
        parent::tearDown();
    }

    private function controller(string $path): Plans
    {
        $config = config('App');
        $request = new IncomingRequest($config, new SiteURI($config, $path), null, new UserAgent());
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $request->setGlobal('get', $query);
        $request->setLocale($query['lang'] ?? 'en');
        service('language')->setLocale($request->getLocale());
        Services::injectMock('request', $request);
        $plans = (new \ReflectionClass(Plans::class))->newInstanceWithoutConstructor();
        self::setPrivateProperty($plans, 'request', $request);
        self::setPrivateProperty($plans, 'auditService', $this->createStub(ControlPlaneAuditService::class));
        return $plans;
    }

    private function render(string $path, ?array $plan): \DOMXPath
    {
        $html = self::getPrivateMethodInvoker($this->controller($path), 'editor')($plan);
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR));
        return new \DOMXPath($doc);
    }

    public function testLanguageRetryRechecksTheRevisionAndCannotReviveAStaleDraft(): void
    {
        $token = PlatformFormResult::issue(session(), self::PATH, ['draft'=>[
            'name'=>'Unsubmitted edit', 'price'=>'1.999', 'plan_revision'=>PlatformPlanEditor::revision(self::PLAN),
        ]]);
        $first = $this->render(self::PATH . '&retry=' . $token, self::PLAN);
        self::assertSame('Unsubmitted edit', $first->evaluate('string(//*[@id="plan-name"]/@value)'));
        self::assertSame(1, $first->query('//form[@data-recovered]//*[@id="plan-price" and @aria-invalid="true"]')->length);
        $switch = $first->evaluate('string(//a[@data-retry-language]/@href)');
        self::assertStringContainsString(self::PATH . '&retry=', $switch);
        self::assertStringNotContainsString($token, $switch);
        $updated = ['name'=>'Current plan'] + self::PLAN;
        $stale = $this->render(substr($switch, strlen(base_url())), $updated);
        self::assertSame('Current plan', $stale->evaluate('string(//*[@id="plan-name"]/@value)'));
        self::assertSame(PlatformPlanEditor::revision($updated), $stale->evaluate('string(//*[@name="plan_revision"]/@value)'));
        self::assertSame(0, $stale->query('//*[@aria-invalid="true" or @data-recovered]')->length);
        self::assertStringContainsString(lang('Studio.planChanged', [], 'ar'), $stale->evaluate('string(//*[@role="alert" and @autofocus])'));
        $back = $stale->evaluate('string(//a[@data-retry-language]/@href)');
        $again = $this->render(substr($back, strlen(base_url())), self::PLAN);
        self::assertSame('First plan', $again->evaluate('string(//*[@id="plan-name"]/@value)'));
        self::assertSame(0, $again->query('//*[@data-recovered]')->length);
    }

    public function testFreshCreateIgnoresGlobalInputAndFeedback(): void
    {
        session()->set(['planDraft'=>['name'=>'Other tab'], 'errors'=>['plan-name'=>'Wrong field'],
            'error'=>'Wrong problem', 'success'=>'Wrong outcome', '_ci_old_input'=>['post'=>['name'=>'Another tab']]]);
        $page = $this->render('controlplane/plans/create', null);
        self::assertSame('', $page->evaluate('string(//*[@id="plan-name"]/@value)'));
        self::assertSame(0, $page->query('//*[@data-recovered or @aria-invalid="true" or @class="studio-flash"]')->length);
        self::assertSame(0, $page->query('//*[@role="alert" and @autofocus]')->length);
        self::assertSame(2, $page->query('//a[@data-form-cancel and contains(@href,"#plan-create")]')->length);
    }

    public function testDialogRestoresOnlyItsOwnNamedControlsAndLeavesOtherFlashDataAlone(): void
    {
        $modal = 'studio_platform_plan_create';
        $path = 'controlplane/plans?status=active';
        $filters = ['q'=>'','status'=>'active','duration'=>'','page'=>''];
        $other = ['post'=>['name'=>'Other dialog','source_modal'=>$modal]];
        session()->set(['_ci_old_input'=>$other, 'errors'=>['plan-name'=>'Unrelated'], 'success'=>'Other success']);
        $controller = $this->controller($path);
        $post = ['name'=>'Dialog draft','price'=>'bad','status'=>'active','csrf_test_name'=>'ignore',
            'features'=>['reports'=>'0','contracts'=>['signature'=>['enabled'=>'1']], 'hidden_flag'=>'1']];
        service('request')->setGlobal('post', $post);
        $draft = self::getPrivateMethodInvoker($controller, 'draft')($post);
        self::assertArrayNotHasKey('csrf_test_name', $draft);
        self::assertArrayNotHasKey('hidden_flag', $draft['features']);
        $draft['source_modal'] = $modal;
        $token = PlatformFormResult::issue(session(), $path, ['draft'=>$draft, 'fullPagePath'=>'controlplane/plans/create']);
        foreach (['&retry=' . $token, ''] as $query) {
            $controller = $this->controller($path . $query);
            $feedback = self::getPrivateMethodInvoker($controller, 'feedback')($path);
            $html = self::getPrivateMethodInvoker($controller, 'directory')($filters, new PlatformPage(1, 1), [self::PLAN], [], $feedback);
            $doc = new \DOMDocument();
            self::assertTrue($doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR));
            $page = new \DOMXPath($doc);
            self::assertSame($query ? 'true' : 'false', $page->evaluate('string(//*[@data-native-create-dialog]/@data-open-on-load)'));
            self::assertSame($query ? 'Dialog draft' : '', $page->evaluate('string(//*[@id="plan-name"]/@value)'));
            self::assertSame($query ? 1 : 0, $page->query('//*[@data-native-errors]//a[@href="#plan-price"]')->length);
            self::assertSame($query ? 1 : 0, $page->query('//*[@id="plan-signature" and @checked]')->length);
            self::assertSame($query ? 0 : 1, $page->query('//*[@id="plan-reports" and @checked]')->length);
            self::assertSame(0, $page->query('//*[@class="studio-flash" or @name="plan_revision"]')->length);
            self::assertSame($other, session('_ci_old_input'));
            self::assertSame(['plan-name'=>'Unrelated'], session('errors'));
        }
    }

    public function testDraftBelongsToOneOperatorRecordIntentAndFilterSet(): void
    {
        $token = PlatformFormResult::issue(session(), self::PATH, ['draft'=>['name'=>'One tab']]);
        foreach (['controlplane/plans', 'controlplane/plans/create', str_replace('/41/', '/42/', self::PATH),
            str_replace('page=2', 'page=3', self::PATH), self::PATH] as $path) {
            session()->set('user_id', $path === self::PATH ? 8 : 7);
            try {
                PlatformFormResult::take(session(), $path, $token);
                self::fail('Unexpected plan draft');
            } catch (PageNotFoundException) {
                self::assertNotNull(session()->getTempdata('platform_form_7_' . $token));
            }
        }
        session()->set('user_id', 7);
        self::assertSame('One tab', PlatformFormResult::take(session(), self::PATH, $token)['draft']['name']);
        $this->expectException(PageNotFoundException::class);
        PlatformFormResult::take(session(), self::PATH, $token);
    }
}
