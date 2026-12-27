<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\Examination;
use App\Services\ExaminationNoteGovernanceService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * DB-Free unit test for Examination return_to sanitization and resolveReturnTo.
 */
class TestableExaminationReturnSanitizer extends Examination
{
    public function __construct()
    {
        // DB-free constructor override
    }

    public function testSanitizeInternalReturnTo(?string $returnTo, array $allowedPrefixes): ?string
    {
        return $this->sanitizeInternalReturnTo($returnTo, $allowedPrefixes);
    }

    public function testResolveReturnTo(int $patientId, $returnToRaw): ?string
    {
        $ref = new \ReflectionMethod(Examination::class, 'resolveReturnTo');
        return $ref->invoke($this, $patientId, $returnToRaw);
    }
}

final class ExaminationReturnToSanitizerTest extends CIUnitTestCase
{
    private TestableExaminationReturnSanitizer $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new TestableExaminationReturnSanitizer();
    }

    public function testComplaintPaddingAndClinicalFormatting(): void
    {
        $input = new \ReflectionMethod(Examination::class, 'noteInput');
        foreach (["valid length\xFF", 'a         ', 'س'.str_repeat("\u{200B}", 9), 'a'.str_repeat("\u{FEFF}", 9),
            str_repeat("\u{034F}", 10), 'a'.str_repeat("\u{FE0F}", 9), str_repeat("\u{2800}", 10),
            str_repeat("\u{200F}", 10), "م\u{2002}\n       ر", str_repeat('أ', 9), 1234567890, ['invalid']] as $bad) {
            self::assertSame('', $input->invoke(null, ['chief_complaint'=>$bad])['chief_complaint']);
        }
        foreach (['1234 56789', "أَلَم\u{200F} الأسنان", "ألم\n    الأسنان", str_repeat('أ', 10), str_repeat('ن', 500)] as $note) {
            self::assertSame($note, $input->invoke(null, ['chief_complaint'=>"\t\u{3000}$note\u{00a0} "])['chief_complaint']);
        }
    }

    public function testInvisibleAddendumIsRejectedBeforeTheWriteTransaction(): void
    {
        $db = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $db->expects(self::never())->method('transBegin');
        $notes = new ExaminationNoteGovernanceService($db);
        foreach (["\u{00a0}\u{00a0}\u{00a0}", "أب\u{200B}", "\u{2800}\u{200F}\u{FEFF}", "abc\xFF"] as $body) {
            try {
                $notes->addAddendum(1, 2, 3, 'Author', 'Correction', $body);
                self::fail('Invisible or malformed addendum accepted');
            } catch (\DomainException $error) {
                self::assertStringContainsString('Addendum text', $error->getMessage());
            }
        }
        self::assertSame(3, ExaminationNoteGovernanceService::visibleLength(" أ\n  ب "));
        self::assertSame(5, ExaminationNoteGovernanceService::visibleLength('أَلَم'));
        self::assertSame(0, ExaminationNoteGovernanceService::visibleLength("\u{00a0}\u{2066}"));
    }

    public function testClinicalFieldsUseLocalizedGuidanceAtBothComplaintLimits(): void
    {
        $type = new \ReflectionClass(Examination::class);
        $rules = $type->getConstant('NOTE_RULES');
        $messages = $type->getConstant('NOTE_ERRORS');
        $language = service('language');
        $previous = $language->getLocale();
        try {
            foreach (['en','ar'] as $locale) {
                $language->setLocale($locale);
                foreach ([$rules, $rules + ['appointment_id'=>'permit_empty|integer']] as $fields) {
                    $validator = service('validation')->reset()->setRules($fields, $messages);
                    self::assertFalse($validator->run(array_fill_keys(array_keys($fields), 'invalid')));
                    self::assertSame(array_keys($fields), array_keys($validator->getErrors()));
                    foreach ($validator->getErrors() as $message) {
                        self::assertMatchesRegularExpression($locale === 'ar' ? '/\p{Arabic}/u' : '/^[A-Z]/', $message);
                        self::assertStringNotContainsString('_', $message);
                    }
                    foreach ([0,9,10,500,501] as $length) {
                        $data = ['patient_id'=>'1','examination_type'=>'initial','examination_date'=>'2026-12-01',
                            'chief_complaint'=>str_repeat('x', $length)];
                        $valid = $validator->reset()->setRules($fields, $messages)->run($data);
                        self::assertSame($length >= 10 && $length <= 500, $valid);
                        if (!$valid) self::assertSame(['chief_complaint'=>lang('Examination.describe_complaint')], $validator->getErrors());
                    }
                }
            }
        } finally {
            $language->setLocale($previous);
        }
    }

    public function testDashboardAndDashboardTabArePermitted(): void
    {
        $result1 = $this->controller->testSanitizeInternalReturnTo('dashboard', ['patient', 'patients', 'examination', 'examinations', 'dashboard']);
        $this->assertSame('dashboard', $result1);

        $result2 = $this->controller->testSanitizeInternalReturnTo('dashboard?tab=today', ['patient', 'patients', 'examination', 'examinations', 'dashboard']);
        $this->assertSame('dashboard?tab=today', $result2);

        $resolved = $this->controller->testResolveReturnTo(501, 'dashboard?tab=today');
        $this->assertSame('dashboard?tab=today', $resolved);
    }

    public function testMatchingPatientAndTabArePermitted(): void
    {
        $resolved = $this->controller->testResolveReturnTo(501, 'patient/501?tab=examinations');
        $this->assertSame('patient/501?tab=examinations', $resolved);

        $resolvedBare = $this->controller->testResolveReturnTo(501, 'patient/501');
        $this->assertSame('patient/501', $resolvedBare);
    }

    public function testMismatchedPatientIsRejected(): void
    {
        $resolved = $this->controller->testResolveReturnTo(501, 'patient/999?tab=examinations');
        $this->assertNull($resolved, 'Cross-patient return target must be rejected.');
        foreach (['patients/999?tab=examinations', 'examination/2', 'examinations/2'] as $record) {
            self::assertNull($this->controller->testResolveReturnTo(501, $record));
        }
    }

    public function testOpenRedirectAndProtocolInjectionAreRejected(): void
    {
        $this->assertNull($this->controller->testSanitizeInternalReturnTo('https://evil.com', ['dashboard', 'patient']));
        $this->assertNull($this->controller->testSanitizeInternalReturnTo('http://evil.com/dashboard', ['dashboard', 'patient']));
        $this->assertNull($this->controller->testSanitizeInternalReturnTo('//evil.com', ['dashboard', 'patient']));
        $this->assertNull($this->controller->testSanitizeInternalReturnTo('javascript:alert(1)', ['dashboard', 'patient']));
        $this->assertNull($this->controller->testResolveReturnTo(501, 'https://evil.com'));
    }

    public function testIllegalCharactersAreRejected(): void
    {
        $this->assertNull($this->controller->testSanitizeInternalReturnTo('dashboard<script>', ['dashboard']));
        $this->assertNull($this->controller->testSanitizeInternalReturnTo('dashboard"onclick="alert(1)', ['dashboard']));
        $this->assertNull($this->controller->testResolveReturnTo(501, 'dashboard\0'));
    }
}
