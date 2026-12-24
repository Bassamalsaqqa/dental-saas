<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Kiosk;
use App\Libraries\ApiRuntimeContext;
use App\Models\ClinicModel;
use App\Models\PatientModel;
use App\Models\SettingsModel;
use App\Services\PlanGuard;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionClass;
use ReflectionMethod;

final class KioskPrivacyTest extends CIUnitTestCase
{
    private Kiosk $controller;
    private const PATIENT_STATE = [
        'kiosk_selected' => 11,
        'kiosk_revision' => 'revision',
        'kiosk_draft' => 21,
        'kiosk_pending' => ['step' => 'review'],
        'kiosk_cursors' => [0, 20],
        'kiosk_start' => 'initial',
        'kiosk_last_clinic' => 7,
        'kiosk_last_phone' => '0501234567',
        'kiosk_activity_key' => 'synthetic',
        'kiosk_allowed_patients' => [11, 12],
        'kiosk_allowed_contracts' => [21],
        'kiosk_allowed_appointments' => [31],
        'kiosk_completion' => ['clinic_id' => 7],
        'kiosk_confirm_replay' => ['clinic_id' => 7, 'digest' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'expires' => 9999999999],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = (new ReflectionClass(Kiosk::class))->newInstanceWithoutConstructor();
        session()->set(self::PATIENT_STATE + [
            'kiosk_patient_until' => time() + Kiosk::PATIENT_IDLE_SECONDS,
            'kiosk_pin_clinic_id' => 7,
            'kiosk_pin_ok_until' => time() + 3600,
        ]);
    }

    protected function tearDown(): void
    {
        session()->remove(array_merge(array_keys(self::PATIENT_STATE), [
            'kiosk_patient_until', 'kiosk_pin_clinic_id', 'kiosk_pin_ok_until',
        ]));
        parent::tearDown();
    }

    private function invoke(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(Kiosk::class, $method))->invoke($this->controller, ...$args);
    }

    private function assertCleared(): void
    {
        foreach (array_keys(self::PATIENT_STATE) as $key) {
            self::assertNull(session()->get($key), $key);
        }
        self::assertNull(session()->get('kiosk_patient_until'));
    }

    public function testPatientExpiryCannotBeExtendedByDevicePin(): void
    {
        self::assertTrue($this->invoke('hasPatientSession', 7));
        session()->set('kiosk_patient_until', time());
        self::assertFalse($this->invoke('hasPatientSession', 7));
        $this->assertCleared();
        self::assertTrue($this->invoke('isPinVerified', 7));
    }

    public function testOtherClinicAndExpiredPinClearPatientGrants(): void
    {
        self::assertFalse($this->invoke('hasPatientSession', 8));
        $this->assertCleared();
        session()->set(self::PATIENT_STATE + ['kiosk_pin_ok_until' => time() - 1]);
        self::assertFalse($this->invoke('isPinVerified', 7));
        $this->assertCleared();
    }

    public function testResetPreservesOnlyDeviceAccess(): void
    {
        $this->invoke('clearKioskSession');
        $this->assertCleared();
        self::assertTrue($this->invoke('isPinVerified', 7));
        self::assertFalse($this->invoke('hasPatientSession', 7));
    }

    public function testNormalizationKeepsLeadingZerosAndDoesNotInferCountryCodes(): void
    {
        foreach (['(050) 123-4567', '050.123.4567', '050/1234567', '٠٥٠ ١٢٣ ٤٥٦٧', '۰۵۰۱۲۳۴۵۶۷'] as $input) {
            self::assertSame('0501234567', $this->invoke('normalizePhone', $input));
        }
        self::assertSame('970501234567', $this->invoke('normalizePhone', '+970 501234567'));
        self::assertSame('', $this->invoke('normalizePhone', '()---'));
        self::assertSame('********67', $this->invoke('maskPhone', '0501234567'));
    }

    public function testOnlyDistinctMaskedLabelsAreSelectableEvenAcrossPages(): void
    {
        $rows = [
            ['id'=>1, 'first_name'=>'نور', 'last_name'=>'سالم'],
            ['id'=>2, 'first_name'=>'ريم', 'last_name'=>'حسن'],
            ['id'=>3, 'first_name'=>'نُور', 'last_name'=>'سليم'],
            ['id'=>4, 'first_name'=>'Rami', 'last_name'=>'smith'],
        ];
        $other = [['first_name'=>'rami','last_name'=>'S']];
        self::assertSame([['id'=>2,'name'=>'ريم ح']], $this->invoke('distinctChoices',$rows,$other));
        self::assertSame('نور س', $this->invoke('patientLabel',$rows[0]));
        self::assertSame('Rami S', $this->invoke('patientLabel',$rows[3]));
        self::assertSame('', $this->invoke('safeInitial','<test>'));
    }

    public function testUnscopedAndUnnormalizedQueriesFailBeforeDatabaseAccess(): void
    {
        $model = (new ReflectionClass(PatientModel::class))->newInstanceWithoutConstructor();
        foreach ([[0, '123456'], [7, ''], [7, '+123456'], [7, '123 OR 1']] as [$clinic, $phone]) {
            try {
                $model->kioskPhoneMatches($clinic, $phone);
                self::fail('Unsafe lookup accepted');
            } catch (\DomainException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testLookupBindsClinicAndDigitsAndPreservesCollisions(): void
    {
        $model = new class extends PatientModel {
            public array $calls = [];
            public function __construct() {}
            public function __call(string $name, array $params)
            {
                $this->calls[] = [$name, $params];
                return $this;
            }
            public function findAll(?int $limit = null, int $offset = 0)
            {
                $this->calls[] = ['findAll', [$limit]];
                return [['id' => 11], ['id' => 12]];
            }
        };
        self::assertSame([11, 12], array_column($model->kioskPhoneMatches(7, '0501234567'), 'id'));
        $model->kioskPhoneMatches(7, '0501234567', 42);
        self::assertContains(['where', ['id >', 42]], $model->calls);
        self::assertContains(['orderBy', ['id', 'ASC']], $model->calls);
        self::assertContains(['where', ['clinic_id', 7]], $model->calls);
        self::assertContains(['where', ["REGEXP_REPLACE(phone, '[^0-9]', '') =", '0501234567']], $model->calls);
        self::assertContains(['findAll', [PatientModel::KIOSK_MATCH_LIMIT + 1]], $model->calls);
    }

    public function testStaleOrSiblingActionsStopBeforeReadingPatient(): void
    {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getPost')->willReturnOnConsecutiveCalls(11, 'old', 12, 'synthetic', 11, 'synthetic');
        (new ReflectionClass(Kiosk::class))->getProperty('request')->setValue($this->controller, $request);
        self::assertNull($this->invoke('selectedPatient', 7));
        self::assertNull($this->invoke('selectedPatient', 7));
        self::assertNull($this->invoke('selectedPatient', 8));
    }

    public function testSharedNumberRequiresExplicitSelectionInBothDirections(): void
    {
        $language = service('language');
        $original = $language->getLocale();
        try {
            foreach (['en' => 'ltr', 'ar' => 'rtl'] as $locale => $dir) {
                $language->setLocale($locale);
                $html = view('kiosk/check_in', [
                    'locale' => $locale, 'is_rtl' => $dir === 'rtl', 'pin_verified' => true,
                    'clinic' => ['uuid' => 'synthetic', 'name' => 'Example'],
                    'previous' => false, 'next' => false, 'choices' => [['id' => 11, 'name' => 'A'], ['id' => 12, 'name' => 'B']],
                    'settings' => [], 'appointments' => [], 'contracts' => [],
                    'lookup_phone' => '********67', 'activity_key' => 'synthetic',
                ]);
                self::assertStringNotContainsString('data-email=', $html);
                self::assertStringNotContainsString('kioskBalance', $html);
                self::assertStringNotContainsString('id="kioskDetailsForm"', $html);
                self::assertStringContainsString('dir="' . $dir . '"', $html);
                self::assertStringContainsString('data-timeout-ms="90000"', $html);
                self::assertStringContainsString('id="kioskPatientSelect" required', $html);
                self::assertStringContainsString('<option value="">' . lang('Kiosk.selectPatient'), $html);
            }
        } finally {
            $language->setLocale($original);
        }
    }

    public function testActivityCannotReviveExpiredOrRefreshReplacedLookup(): void
    {
        $clinics = $this->createMock(ClinicModel::class);
        $clinics->method('__call')->willReturnSelf();
        $clinics->method('first')->willReturn(['id' => 7]);
        $settings = $this->createMock(SettingsModel::class);
        $settings->method('withoutTenantScope')->willReturnSelf();
        $settings->method('__call')->willReturnSelf();
        $settings->method('findAll')->willReturn([
            ['setting_key' => 'kiosk_enabled', 'setting_value' => '1', 'setting_type' => 'number'],
            ['setting_key' => 'kiosk_pin_hash', 'setting_value' => 'synthetic', 'setting_type' => 'string'],
        ]);
        $guard = $this->createMock(PlanGuard::class);
        $guard->expects(self::exactly(2))->method('isFeatureEnabled')->with(7, 'kiosk.enabled', false)->willReturn(true);
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getPost')->with('activity_key')->willReturnOnConsecutiveCalls('stale', 'synthetic', 'synthetic');
        $reflection = new ReflectionClass(Kiosk::class);
        foreach (['clinicModel' => $clinics, 'settingsModel' => $settings, 'planGuard' => $guard,
            'request' => $request] as $property => $value) {
            $reflection->getProperty($property)->setValue($this->controller, $value);
        }
        $call = function () use ($reflection) {
            $reflection->getProperty('response')->setValue($this->controller, new Response(config('App')));
            return $this->controller->activity('synthetic');
        };
        try {
            $until = time() + 10;
            session()->set('kiosk_patient_until', $until);
            self::assertSame(403, $call()->getStatusCode());
            self::assertSame($until, session()->get('kiosk_patient_until'));
            $response = $call();
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertGreaterThan($until, session()->get('kiosk_patient_until'));
            session()->set('kiosk_patient_until', time() - 1);
            self::assertSame(403, $call()->getStatusCode());
            $this->assertCleared();
        } finally {
            ApiRuntimeContext::clear();
        }
    }
}
