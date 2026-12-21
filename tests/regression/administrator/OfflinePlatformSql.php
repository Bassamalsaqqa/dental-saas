<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/_support/RoleFormRecovery.php';

use App\Models\PlanModel;
use App\Services\PlatformPlanEditor;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/** Routes in an uncommitted fixture. The administrator runner verifies the private copy first. */
final class OfflinePlatformSql extends CIUnitTestCase
{
    use FeatureTestTrait;
    use \Tests\Support\RoleFormRecovery;

    private array $operator;
    private \CodeIgniter\Database\BaseConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('administrator', getenv('PERF_WORKLOAD'));
        verifyProviderCopy();
        $this->connection = Config\Database::connect();
        $actor = $this->connection->table('users u')->select('u.id, u.email')
            ->join('user_roles r', 'r.user_id=u.id')->join('roles s', 's.id=r.role_id')
            ->where('s.slug', 'super_admin')->where('u.active', 1)->get()->getRowArray();
        self::assertNotEmpty($actor);
        $this->operator = ['identity'=>$actor['email'], 'email'=>$actor['email'], 'user_id'=>(int) $actor['id'],
            'last_check'=>time(), 'logged_in'=>true, 'global_mode'=>true];
        self::assertTrue($this->connection->transBegin());
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) self::assertTrue($this->connection->transRollback());
        session()->destroy();
        parent::tearDown();
    }

    private function screen(string $path, bool $retain = false): DOMXPath
    {
        $this->withHeaders([]);
        $screen = ($retain ? $this->withSession() : $this->withSession($this->operator))->get($path);
        $screen->assertStatus(200);
        $doc = new DOMDocument();
        self::assertTrue($doc->loadHTML($screen->response()->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        return new DOMXPath($doc);
    }

    private function fields(DOMXPath $xpath, string $form): array
    {
        $fields = [];
        foreach ($xpath->query($form . '//*[@name]') as $field) {
            if ($field->hasAttribute('disabled') || $field->tagName === 'button') continue;
            if (in_array($field->getAttribute('type'), ['checkbox','radio'], true) && !$field->hasAttribute('checked')) continue;
            $value = match ($field->tagName) {
                'textarea'=>$field->textContent,
                'select'=>$xpath->evaluate('string((option[@selected] | option[1][not(../option[@selected])])[1]/@value)', $field),
                default=>$field->getAttribute('value'),
            };
            $fields[] = urlencode($field->getAttribute('name')) . '=' . urlencode($value);
        }
        parse_str(implode('&', $fields), $post);
        return $post;
    }

    private function submit(string $path, array $post): string
    {
        $token = service('security')->getHash();
        $response = $this->withSession()->withHeaders([
            'Cookie'=>config('Security')->cookieName . '=' . $token, 'X-CSRF-TOKEN'=>$token,
        ])->post($path, [config('Security')->tokenName=>$token] + $post);
        $response->assertStatus(302);
        $location = $response->response()->getHeaderLine('Location');
        self::assertMatchesRegularExpression('/[?&]retry=[a-f0-9]{32}(?:#|$)/', $location);
        foreach (['planDraft','savedPlan','errors','error','success','_ci_old_input'] as $key) {
            self::assertNull(session()->getFlashdata($key), $key);
        }
        return $location;
    }

    private function follow(string $href): DOMXPath
    {
        self::assertStringStartsWith(base_url(), $href);
        $path = explode('#', substr($href, strlen(base_url())), 2)[0];
        return $this->screen('/' . ltrim($path, '/'), true);
    }

    public function testPlatformRoleFormsKeepTheChosenRecordAfterAnotherTabOpens(): void
    {
        session()->set($this->operator + ['cp_ui_locale'=>'en']);
        $ids = [];
        foreach (['fixture-global-a','fixture-global-b'] as $slug) {
            $this->connection->table('roles')->insert(['name'=>$slug,'slug'=>$slug,'clinic_id'=>null,
                'is_active'=>1,'is_system'=>0,'created_by'=>$this->operator['user_id']]);
            $ids[] = (int) $this->connection->insertID();
        }
        $permission = (int) $this->connection->table('permissions')->orderBy('id')->get(1)->getRow('id');
        self::assertGreaterThan(0, $permission);
        $this->assertRoleFormRecovery('controlplane/roles', $ids[0], $ids[1], 'fixture-global-b', $permission);
    }

    public function testQueueFailureWithNoRemainingPlan(): void
    {
        session()->set($this->operator);
        foreach (['ar','en'] as $locale) {
            service('language')->setLocale($locale);
            session()->set('cp_ui_locale', $locale);
            $message = lang('Studio.platformPlanUnavailable', [], $locale);
            session()->setFlashdata(['error'=>$message, 'queue_request_error'=>true]);
            $html = view('control_plane/plan_requests', [
                'title'=>lang('UI.cpRequests'), 'planRequests'=>[], 'requestDetails'=>[], 'selectedRequest'=>0,
                'requestPlans'=>[], 'requestClinics'=>[['id'=>1, 'name'=>'Fixture']],
                'requestStats'=>[], 'requestFilters'=>['request_status'=>'','request_q'=>''],
                'paging'=>new \App\Libraries\PlatformPage(0, 1),
            ]);
            $doc = new DOMDocument();
            @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
            $xpath = new DOMXPath($doc);
            self::assertSame(0, $xpath->query('//dialog[@id="platform-request-queue"]')->length);
            self::assertSame($message, trim($xpath->evaluate('string(//*[@role="alert" and @autofocus])')));
            self::assertSame(1, $xpath->query('//a[contains(@href,"controlplane/plans/create")]')->length);
        }
    }

    public function testSameNamePlanReviewAndRetirement(): void
    {
        $plans = new PlanModel();
        $spec = ['name'=>'Shared Name', 'status'=>'active', 'features_json'=>'{}'];
        $old = (int) $plans->insert($spec + ['limits_json'=>'{"users_max":3}']);
        $target = (int) $plans->insert($spec + ['limits_json'=>'{"users_max":12}']);
        self::assertGreaterThan($old, $target);
        $clinic = (int) $this->connection->table('clinics')->get(1)->getRow('id');
        self::assertTrue($this->connection->table('plan_requests')->insert([
            'clinic_id'=>$clinic, 'current_plan_id'=>$old, 'requested_plan_id'=>$target,
            'requested_duration'=>'lifetime', 'status'=>'pending', 'created_at'=>gmdate('Y-m-d H:i:s'),
        ]));
        $request = (int) $this->connection->insertID();
        foreach (['ar','en'] as $language) {
            $this->operator['cp_ui_locale'] = $language;
            foreach (['active','inactive'] as $state) {
                self::assertTrue($plans->update($target, ['status'=>$state]));
                $xpath = $this->screen('/controlplane/plan-requests?request_id=' . $request);
                $rows = json_decode($xpath->evaluate('string(//*[@id="platform-requests-config"])'), true, flags: JSON_THROW_ON_ERROR);
                self::assertStringContainsString('#' . $old, $rows[$request]['from']);
                self::assertStringContainsString('#' . $target, $rows[$request]['plan']);
                self::assertSame($state === 'active' ? ['approve','reject'] : ['reject'], array_keys($rows[$request]['actions']));
                self::assertSame($state === 'active' ? '' : lang('Studio.platformPlanUnavailable', [], $language), $rows[$request]['unavailable']);
                self::assertSame(2, $xpath->query('//dialog//*[@data-fact="plan"]')->length);
            }
        }
    }

    public function testPlanRetriesIsolateTheDialogPageAndEditorAcrossTabsAndLanguages(): void
    {
        session()->set($this->operator + ['cp_ui_locale'=>'en']);
        $plans = new PlanModel();
        $id = $plans->insert(['name'=>'Fixture A', 'status'=>'active',
            'limits_json'=>'{"duration":"monthly","unknown":12}', 'features_json'=>'{"reports":true}']);
        $prior = $plans->find($id);
        $list = '/controlplane/plans';
        $filters = '?q=Fixture&status=active&duration=monthly';
        $form = '//form[@id="platform-plan-form"]';
        $dialog = '//dialog[@id="platform-plan-create-dialog"]';
        $modal = $this->fields($this->screen($list . $filters, true), $form);
        $create = $this->fields($this->screen($list . '/create' . $filters, true), $form);
        $edit = $this->fields($this->screen("$list/$id/edit" . $filters, true), $form);
        self::assertSame('studio_platform_plan_create', $modal['source_modal']);
        self::assertArrayNotHasKey('source_modal', $create);
        self::assertSame(PlatformPlanEditor::revision($prior), $edit['plan_revision']);

        $modal['name'] = 'Draft dialog';
        $modal['price'] = '7.555';
        $modal['features']['finance_reports']['enabled'] = '0';
        $modal['features']['contracts']['signature']['enabled'] = '1';
        $dialogUrl = $this->submit($list . $filters, $modal);
        $createUrl = $this->submit($list . $filters, ['name'=>'Draft page','trial_days'=>'-2'] + $create);
        $editUrl = $this->submit("$list/$id" . $filters, ['name'=>'Draft edit','patient_limit'=>'bad'] + $edit);
        self::assertStringContainsString($list . $filters . '&retry=', $dialogUrl);
        self::assertStringContainsString($list . '/create' . $filters . '&retry=', $createUrl);
        self::assertStringContainsString("$list/$id/edit" . $filters . '&retry=', $editUrl);
        self::assertSame($prior, $plans->find($id));

        $fresh = $this->screen($list . $filters, true);
        self::assertSame('false', $fresh->evaluate("string($dialog/@data-open-on-load)"));
        self::assertSame('', $this->fields($fresh, $form)['name']);
        self::assertSame('', $this->fields($this->screen($list . '/create', true), $form)['name']);
        self::assertSame('Fixture A', $this->fields($this->screen("$list/$id/edit", true), $form)['name']);
        $page = $this->follow($createUrl);
        self::assertSame('Draft page', $this->fields($page, $form)['name']);
        self::assertSame(1, $page->query($form . '[@data-recovered and @data-unsaved-form and @data-prevent-repeat]')->length);
        self::assertSame(1, $page->query('//*[@id="plan-trial_days" and @aria-invalid="true"]')->length);
        self::assertSame(2, $page->query('//a[@data-form-cancel and contains(@href,"#plan-create")]')->length);

        $retry = $this->follow($dialogUrl);
        self::assertSame('true', $retry->evaluate("string($dialog/@data-open-on-load)"));
        self::assertSame(1, $retry->query($dialog . '//*[@data-native-errors]//a[@href="#plan-price"]')->length);
        self::assertSame('plan-price-error', $retry->evaluate('string(//*[@id="plan-price"]/@aria-describedby)'));
        self::assertSame('Fixture', $retry->evaluate('string(//*[@id="plan-search"]/@value)'));
        self::assertStringEndsWith($list . $filters, $retry->evaluate("string($form/@action)"));
        $language = $retry->evaluate('string(//a[@data-retry-language]/@href)');
        self::assertStringContainsString('lang=ar', $language);
        $arabic = $this->follow($language);
        self::assertSame('rtl', $arabic->evaluate('string(/html/@dir)'));
        self::assertStringContainsString(lang('Studio.planCheckValue', [], 'ar'),
            $arabic->evaluate('string(//*[@id="plan-price-error"])'));
        $fullPage = $this->follow($arabic->evaluate("string($dialog//footer/a/@href)"));
        self::assertSame(0, $fullPage->query('//*[@name="source_modal"]')->length);
        foreach ([$retry, $arabic, $fullPage] as $screen) {
            $fields = $this->fields($screen, $form);
            foreach (['name','price','features'] as $field) self::assertSame($modal[$field], $fields[$field]);
        }
        $editor = $this->follow($editUrl);
        self::assertSame('Draft edit', $this->fields($editor, $form)['name']);
        self::assertSame('bad', $this->fields($editor, $form)['patient_limit']);
        self::assertSame(1, $editor->query('//a[@href="#plan-patient_limit"]')->length);
        self::assertSame(2, $editor->query('//a[@data-form-cancel and contains(@href,"#plan-' . $id . '")]')->length);
        $switch = $editor->evaluate('string(//a[@data-retry-language]/@href)');
        $savedUrl = $this->submit("$list/$id" . $filters, ['name'=>'Newer version'] + $edit);
        $stale = $this->follow($switch);
        $current = $this->fields($stale, $form);
        self::assertSame('Newer version', $current['name']);
        self::assertSame('', $current['patient_limit']);
        self::assertSame(PlatformPlanEditor::revision($plans->find($id)), $current['plan_revision']);
        self::assertSame(0, $stale->query('//*[@data-recovered or @aria-invalid="true"]')->length);
        self::assertStringContainsString(lang('Studio.planChanged'), $stale->evaluate('string(//*[@role="alert" and @autofocus])'));
        self::assertStringEndsWith('#plan-' . $id, $savedUrl);
        $saved = $this->follow($savedUrl);
        self::assertStringContainsString(lang('Studio.planUpdated'), $saved->evaluate('string(//*[@class="studio-flash"])'));
        self::assertSame(1, $saved->query('//a[@id="plan-' . $id . '" and @autofocus]')->length);
        self::assertStringEndsWith("$list/$id/edit" . $filters, $saved->evaluate('string(//*[@id="plan-' . $id . '"]/@href)'));
        self::assertSame(0, $saved->query('//tr[@data-platform-row]//a[@id="plan-' . $id . '"]')->length);
    }

    public function testIndependentPlanCreatesReturnOnlyTheirOwnSavedRecord(): void
    {
        session()->set($this->operator + ['cp_ui_locale'=>'en']);
        $list = '/controlplane/plans?status=inactive';
        $form = '//form[@id="platform-plan-form"]';
        $post = $this->fields($this->screen($list, true), $form);
        $first = $this->submit($list, ['name'=>'First fixture'] + $post);
        unset($post['source_modal']);
        $second = $this->submit($list, ['name'=>'Second fixture'] + $post);
        $fresh = $this->screen($list, true);
        self::assertSame(0, $fresh->query('//*[@class="studio-flash"] | //a[@autofocus]')->length);
        foreach ([$second=>'Second fixture', $first=>'First fixture'] as $location=>$name) {
            $anchor = parse_url($location, PHP_URL_FRAGMENT);
            self::assertMatchesRegularExpression('/^plan-[1-9][0-9]*$/', $anchor);
            self::assertSame($name, (new PlanModel())->find((int) substr($anchor, 5))['name']);
            $saved = $this->follow($location);
            self::assertStringContainsString(lang('Studio.planCreated'), $saved->evaluate('string(//*[@class="studio-flash"])'));
            self::assertSame($name, $saved->evaluate('string(//a[@id="' . $anchor . '" and @autofocus]/bdi)'));
            self::assertSame('', $this->fields($saved, $form)['name']);
            self::assertSame(0, $saved->query('//*[@data-open-on-load="true"]')->length);
        }
    }

    public function testPlanRenamePreservesLegacyFlagsAndStaleEditorCannotWrite(): void
    {
        $plans = new PlanModel();
        $id = $plans->insert([
            'name'=>'Old "Plan" عيادة', 'status'=>'inactive',
            'limits_json'=>'{"patients_active_max":0,"exports":-1,"notifications_whatsapp":34,"extra":{}}',
            'features_json'=>'{"reports":true,"notifications":{"sms":{"enabled":true}},"future":{}}',
        ]);
        self::assertGreaterThan(0, $id);
        $prior = $plans->find($id);
        $path = '/controlplane/plans/' . $id;
        $post = $this->fields($this->screen($path . '/edit'), "//form[@id='platform-plan-form']");
        self::assertSame('', $post['user_seats']);
        self::assertSame('0', $post['features']['finance_reports']['enabled']);
        $post['name'] = 'اسم مختصر';
        $this->follow($this->submit($path, $post));
        $saved = $plans->find($id);
        self::assertSame($post['name'], $saved['name']);
        foreach (['limits_json','features_json','status'] as $field) self::assertSame($prior[$field], $saved[$field]);
        $post['user_seats'] = '-1';
        $rejected = $this->follow($this->submit($path, $post));
        self::assertStringContainsString(lang('Studio.planChanged'), $rejected->evaluate('string(//*[@role="alert" and @autofocus])'));
        self::assertSame('', $this->fields($rejected, "//form[@id='platform-plan-form']")['user_seats']);
        self::assertSame($saved, $plans->find($id));
        $edit = $this->fields($this->screen($path . '/edit'), "//form[@id='platform-plan-form']");
        $edit['user_seats'] = '٣';
        $edit['features']['notifications']['whatsapp']['enabled'] = '1';
        $this->follow($this->submit($path, $edit));
        $after = $plans->find($id);
        self::assertSame(3, json_decode($after['limits_json'])->users_max);
        self::assertTrue(json_decode($after['features_json'])->notifications->sms->enabled);
        self::assertTrue(json_decode($after['features_json'])->notifications->whatsapp->enabled);
    }
}
