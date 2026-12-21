<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filters\StudioSubmissionFilter;
use App\Libraries\FormRetry;
use App\Libraries\StudioContext;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Services;
use Tests\Support\StudioFormInputs;

/** Native and fetch callers share one session check. No tenant, database or live service. */
final class StudioSubmissionTest extends CIUnitTestCase
{
    private const OPERATOR = [
        'user_id'=>15, 'active_clinic_id'=>7, 'active_clinic_membership_id'=>23,
        'is_impersonating'=>false, 'global_mode'=>false,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        session()->set(self::OPERATOR);
    }

    private function request(array $fields, ?string $header = null, bool $ajax = false): IncomingRequest
    {
        $request = Services::incomingrequest(null, false);
        $request->setGlobal('post', $fields);
        if ($ajax) $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        if ($header !== null) $request->setHeader('X-Studio-Context', $header);
        return $request;
    }

    public function testFormsAndAliasesKeepThePermissionBoundaryAndExcludeOtherPlanes(): void
    {
        $actions = [
            'contracts/create/7', 'contracts/7/update', 'finance/store', 'finance/expenses/store',
            'finance/export', 'reports/export',
            'finance/employees', 'finance/transfers/store', 'finance/7/update', 'inventory/templates/import',
            'inventory/suppliers/quick-create', 'inventory/store', 'inventory/7/update',
            'inventory/7/supplier-link', 'inventory/7/supplier-link/7/delete', 'settings/appearance',
            'users/store', 'users/7/doctor', 'users/7/employee', 'users/7/update', 'roles/store', 'roles/7/update',
            'examination/7/duplicate', 'examinations/7/duplicate',
            'profile/update', 'profile/change-password',
        ];
        foreach (['appointment', 'examination', 'prescription', 'treatment'] as $record) {
            foreach ([$record, $record.'s'] as $group) {
                $actions[] = $group.'/store';
                $actions[] = $group.'/7/update';
            }
        }

        $routes = service('routes', false);
        $routes->loadRoutes();
        $actual = [];
        foreach (array_keys($routes->getRoutes('POST')) as $path) {
            $filters = $routes->getFiltersForRoute($path, 'POST');
            if (!in_array('studioform', $filters, true)) continue;
            $actual[] = str_replace('([0-9]+)', '7', $path);
            self::assertSame(['auth','tenant','subscription'], array_slice($filters, 0, 3), $path);
            self::assertSame('studioform', end($filters), $path);
            if (!str_starts_with($path, 'profile/')) {
                self::assertStringStartsWith('permission:', $filters[3], $path);
            }
        }
        self::assertEqualsCanonicalizing($actions, $actual);
        foreach (['examination', 'examinations'] as $alias) {
            $get = $routes->getFiltersForRoute($alias.'/([0-9]+)/duplicate', 'GET');
            self::assertContains('permission:examinations,create', $get);
            self::assertNotContains('studioform', $get);
        }
        foreach ($actions as $path) {
            self::assertSame(['rendered_context'=>StudioContext::marker()], StudioFormInputs::fill('/'.$path, []), $path);
            self::assertSame(['rendered_context'=>'stale'], StudioFormInputs::fill($path, ['rendered_context'=>'stale']));
        }
        foreach (['controlplane/settings/appearance', 'controlplane/roles/store', 'api/v1/patients', 'app-api/v1/patients', 'patients/store',
            'settings/rooms', 'auth/login', 'kiosk/check-in'] as $path) {
            self::assertSame([], StudioFormInputs::fill($path, []));
        }
    }

    public function testOnlyBusinessFieldsReachTheController(): void
    {
        $marker = StudioContext::marker();
        $native = ['rendered_context'=>$marker];
        $data = ['other'=>'0', 'notes'=>"line 1\nline 2", 'items'=>[['id'=>'5', 'value'=>'0.00']]];
        $filter = new StudioSubmissionFilter();
        foreach ([[$native, null, false], [$native, $marker, true], [[], $marker, true]] as [$proof, $header, $ajax]) {
            $request = $this->request($proof + $data, $header, $ajax);
            self::assertNull($filter->before($request));
            self::assertSame($data, $request->getPost());
        }
    }

    public function testMissingAndConflictingProofsDoNotRetainInput(): void
    {
        $marker = StudioContext::marker();
        $filter = new StudioSubmissionFilter();
        foreach ([[], ['rendered_context'=>[$marker]], ['rendered_context'=>'stale']] as $proof) {
            $response = $filter->before($this->request($proof + ['notes'=>'private'], $marker));
            self::assertSame(303, $response->getStatusCode());
            self::assertSame(base_url('clinic/select'), $response->getHeaderLine('Location'));
            self::assertNull(session()->getFlashdata('_ci_old_input'));
        }
        foreach ([[[], null], [['rendered_context'=>'stale'], $marker], [['rendered_context'=>$marker], 'stale']] as [$proof, $header]) {
            $response = $filter->before($this->request($proof + ['notes'=>'private'], $header, true));
            self::assertSame(403, $response->getStatusCode());
            self::assertSame('tenant_context_changed', json_decode($response->getBody(), true)['error']['code']);
            self::assertStringNotContainsString('private', $response->getBody());
        }
    }

    public function testChangedClinicActorMembershipAndNewVisitCannotReuseAFormOrDraft(): void
    {
        $visit = ['is_impersonating'=>true, 'impersonated_clinic_id'=>7,
            'impersonation_visit'=>['operator'=>15, 'clinic'=>7, 'id'=>str_repeat('a', 32)]];
        foreach ([
            [[], ['user_id'=>18]], [[], ['active_clinic_id'=>9]], [[], ['active_clinic_membership_id'=>24]],
            [[], $visit], [$visit, ['impersonation_visit'=>array_replace($visit['impersonation_visit'], ['id'=>str_repeat('b', 32)])]],
        ] as [$before, $after]) {
            session()->set($before + self::OPERATOR + ['impersonated_clinic_id'=>null, 'impersonation_visit'=>null]);
            $marker = StudioContext::marker();
            $token = FormRetry::issue(session(), 'users/create', ['draft'=>['notes'=>'private']]);
            session()->set($after);
            self::assertNotSame($marker, StudioContext::marker());
            $response = (new StudioSubmissionFilter())->before($this->request(['rendered_context'=>$marker]));
            self::assertSame(303, $response->getStatusCode());
            self::assertSame(base_url(session('is_impersonating') ? 'dashboard' : 'clinic/select'), $response->getHeaderLine('Location'));
            try {
                FormRetry::take(session(), 'users/create', $token);
                self::fail('An obsolete draft was opened in a different workspace.');
            } catch (PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
        }
    }
}
