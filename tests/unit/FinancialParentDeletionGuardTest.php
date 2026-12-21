<?php

namespace Tests\Unit;

use App\Libraries\RecordChanged;
use App\Services\FinancialParentDeletionException;
use App\Services\FinancialParentDeletionGuard;
use App\Services\FinancialParentHasHistoryException;
use App\Services\FinancialParentNotFoundException;
use App\Services\ParentRemovalReview;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\BaseResult;
use CodeIgniter\Test\CIUnitTestCase;

final class FinancialParentDeletionGuardTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        class_exists(FinancialParentDeletionGuard::class);
    }

    private function setDepth(BaseConnection $db, int $depth): void
    {
        (new \ReflectionProperty(BaseConnection::class, 'transDepth'))->setValue($db, $depth);
    }

    private function createMockDb(): BaseConnection
    {
        $mockDb = $this->createMock(BaseConnection::class);
        $this->setDepth($mockDb, 0);
        $mockDb->method('__get')->willReturnCallback(static function (string $key) use ($mockDb) {
            return $key === 'transDepth' ? (new \ReflectionProperty(BaseConnection::class, 'transDepth'))->getValue($mockDb) : null;
        });
        $mockDb->method('prefixTable')->willReturnCallback(static fn (string $table) => $table);
        $mockDb->method('escapeIdentifiers')->willReturnCallback(static fn (string $table) => "`{$table}`");
        $mockDb->method('transStatus')->willReturn(true);
        $mockDb->method('transBegin')->willReturnCallback(function () use ($mockDb) { $this->setDepth($mockDb, 1); return true; });
        $mockDb->method('transCommit')->willReturnCallback(function () use ($mockDb) { $this->setDepth($mockDb, 0); return true; });
        $mockDb->method('transRollback')->willReturnCallback(function () use ($mockDb) { $this->setDepth($mockDb, 0); return true; });
        $mockDb->method('tableExists')->willReturn(true);

        return $mockDb;
    }

    private function createResultMock(?array $row): BaseResult
    {
        $mockResult = $this->createMock(BaseResult::class);
        $mockResult->method('getRowArray')->willReturn($row);
        return $mockResult;
    }

    public function testExceptionHierarchy(): void
    {
        $base = new FinancialParentDeletionException('base');
        $this->assertInstanceOf(\DomainException::class, $base);

        $history = new FinancialParentHasHistoryException('history');
        $this->assertInstanceOf(FinancialParentDeletionException::class, $history);
        $this->assertInstanceOf(\DomainException::class, $history);

        $notFound = new FinancialParentNotFoundException('not found');
        $this->assertInstanceOf(FinancialParentDeletionException::class, $notFound);
        $this->assertInstanceOf(\DomainException::class, $notFound);
    }

    public function testRejectsInvalidIds(): void
    {
        $mockDb = $this->createMockDb();
        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(FinancialParentNotFoundException::class);
        $guard->deleteClinic(0, static fn () => true);
    }

    public function testRejectsInvalidPatientIds(): void
    {
        $mockDb = $this->createMockDb();
        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(FinancialParentNotFoundException::class);
        $guard->deletePatient(1, 0, static fn () => true);
    }

    public function testRejectsInvalidExaminationIds(): void
    {
        $mockDb = $this->createMockDb();
        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(FinancialParentNotFoundException::class);
        $guard->deleteExamination(0, 1, static fn () => true);
    }

    public function testRejectsNestedTransaction(): void
    {
        $mockDb = $this->createMockDb();
        $this->setDepth($mockDb, 1);

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('independent, healthy transaction');
        $guard->deletePatient(1, 1, static fn () => true);
    }

    public function testRejectsFailedTransactionStatus(): void
    {
        $mockDb = $this->createMock(BaseConnection::class);
        $this->setDepth($mockDb, 0);
        $mockDb->method('transStatus')->willReturn(false);

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('independent, healthy transaction');
        $guard->deletePatient(1, 1, static fn () => true);
    }

    public function testRollsBackWhenCallbackReturnsFalse(): void
    {
        $mockDb = $this->createMockDb();
        $clinicResult = $this->createResultMock(['id' => 1, 'clinic_id' => 1]);
        $emptyResult = $this->createResultMock(null);

        $mockDb->method('query')->willReturnCallback(function (string $sql) use ($clinicResult, $emptyResult) {
            if (str_contains($sql, '`clinics`') || str_contains($sql, '`patients`')) {
                return $clinicResult;
            }
            return $emptyResult;
        });

        $mockDb->expects($this->once())->method('transRollback');
        $mockDb->expects($this->never())->method('transCommit');

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Patient deletion operation failed.');
        $guard->deletePatient(1, 1, static fn () => false);
    }

    public function testRollsBackWhenCallbackThrows(): void
    {
        $mockDb = $this->createMockDb();
        $clinicResult = $this->createResultMock(['id' => 1, 'clinic_id' => 1]);
        $emptyResult = $this->createResultMock(null);

        $mockDb->method('query')->willReturnCallback(function (string $sql) use ($clinicResult, $emptyResult) {
            if (str_contains($sql, '`clinics`') || str_contains($sql, '`patients`')) {
                return $clinicResult;
            }
            return $emptyResult;
        });

        $mockDb->expects($this->once())->method('transRollback');
        $mockDb->expects($this->never())->method('transCommit');

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Audit service write failed.');
        $guard->deletePatient(1, 1, function () {
            throw new \LogicException('Audit service write failed.');
        });
    }

    public function testFailsClosedOnMissingClinic(): void
    {
        $mockDb = $this->createMockDb();
        $mockDb->method('query')->willReturn($this->createResultMock(null));
        $mockDb->expects($this->once())->method('transRollback');

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(FinancialParentNotFoundException::class);
        $this->expectExceptionMessage('Clinic 5 not found.');
        $guard->deletePatient(5, 1, static fn () => true);
    }

    public function testClinicDeletionDeniedBeforeAnyDatabaseOrCallback(): void
    {
        $mockDb = $this->createMockDb();
        foreach (['query', 'transBegin', 'transCommit', 'transRollback'] as $method) {
            $mockDb->expects($this->never())->method($method);
        }
        $guard = new FinancialParentDeletionGuard($mockDb);
        $this->expectException(FinancialParentDeletionException::class);
        $this->expectExceptionMessage('Physical clinic deletion is disabled');
        $guard->deleteClinic(5, static function () { throw new \LogicException('Destructive callback must not run'); });
    }

    public function testFailsClosedOnPatientDirectFinances(): void
    {
        $mockDb = $this->createMockDb();
        $clinicResult = $this->createResultMock(['id' => 2]);
        $patientResult = $this->createResultMock(['id' => 10, 'clinic_id' => 2]);
        $financeResult = $this->createResultMock(['id' => 101]);

        $mockDb->method('query')->willReturnCallback(function (string $sql) use ($clinicResult, $patientResult, $financeResult) {
            if (str_contains($sql, '`clinics`')) {
                return $clinicResult;
            }
            if (str_contains($sql, '`patients`')) {
                return $patientResult;
            }
            if (str_contains($sql, '`finances`')) {
                return $financeResult;
            }
            return $this->createResultMock(null);
        });

        $mockDb->expects($this->once())->method('transRollback');

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(FinancialParentHasHistoryException::class);
        $this->expectExceptionMessage('Cannot delete patient 10 with linked financial records.');
        $guard->deletePatient(2, 10, static fn () => true);
    }

    public function testFailsClosedOnPatientClinicalChargeLinesWithFinance(): void
    {
        $mockDb = $this->createMockDb();
        $clinicResult = $this->createResultMock(['id' => 2]);
        $patientResult = $this->createResultMock(['id' => 10, 'clinic_id' => 2]);
        $cclResult = $this->createResultMock(['id' => 301]);

        $mockDb->method('query')->willReturnCallback(function (string $sql) use ($clinicResult, $patientResult, $cclResult) {
            if (str_contains($sql, '`clinics`')) {
                return $clinicResult;
            }
            if (str_contains($sql, '`patients`')) {
                return $patientResult;
            }
            if (str_contains($sql, '`finances`')) {
                return $this->createResultMock(null);
            }
            if (str_contains($sql, '`clinical_charge_lines`')) {
                return $cclResult;
            }
            return $this->createResultMock(null);
        });

        $mockDb->expects($this->once())->method('transRollback');

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(FinancialParentHasHistoryException::class);
        $this->expectExceptionMessage('Patient has linked records.');
        $guard->deletePatient(2, 10, static fn () => true);
    }

    public function testFailsClosedOnExaminationDirectFinances(): void
    {
        $mockDb = $this->createMockDb();
        $clinicResult = $this->createResultMock(['id' => 3]);
        $examResult = $this->createResultMock(['id' => 20, 'clinic_id' => 3]);
        $financeResult = $this->createResultMock(['id' => 501]);

        $mockDb->method('query')->willReturnCallback(function (string $sql) use ($clinicResult, $examResult, $financeResult) {
            if (str_contains($sql, '`clinics`')) {
                return $clinicResult;
            }
            if (str_contains($sql, '`examinations`')) {
                return $examResult;
            }
            if (str_contains($sql, '`finances`')) {
                return $financeResult;
            }
            return $this->createResultMock(null);
        });

        $mockDb->expects($this->once())->method('transRollback');

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(FinancialParentHasHistoryException::class);
        $this->expectExceptionMessage('Cannot delete examination 20 with linked financial records.');
        $guard->deleteExamination(3, 20, static fn () => true);
    }

    public function testFailsClosedOnExaminationClinicalChargeLinesWithFinance(): void
    {
        $mockDb = $this->createMockDb();
        $clinicResult = $this->createResultMock(['id' => 3]);
        $examResult = $this->createResultMock(['id' => 20, 'clinic_id' => 3]);
        $cclResult = $this->createResultMock(['id' => 601]);

        $mockDb->method('query')->willReturnCallback(function (string $sql) use ($clinicResult, $examResult, $cclResult) {
            if (str_contains($sql, '`clinics`')) {
                return $clinicResult;
            }
            if (str_contains($sql, '`examinations`')) {
                return $examResult;
            }
            if (str_contains($sql, '`finances`')) {
                return $this->createResultMock(null);
            }
            if (str_contains($sql, '`clinical_charge_lines`')) {
                return $cclResult;
            }
            return $this->createResultMock(null);
        });

        $mockDb->expects($this->once())->method('transRollback');

        $guard = new FinancialParentDeletionGuard($mockDb);

        $this->expectException(FinancialParentHasHistoryException::class);
        $this->expectExceptionMessage('Cannot delete examination 20 with clinical charge lines linked to financial records.');
        $guard->deleteExamination(3, 20, static fn () => true);
    }

    public function testDirectClinicAssertionAlsoDeniesWithoutDatabaseAccess(): void
    {
        $mockDb = $this->createMockDb();
        $mockDb->expects($this->never())->method('query');
        $guard = new FinancialParentDeletionGuard($mockDb);
        $this->expectException(FinancialParentDeletionException::class);
        $guard->assertClinicCanBeDeleted(7);
    }

    public function testSuccessfulPatientDeleteCommitsTransaction(): void
    {
        $mockDb = $this->createMockDb();
        $clinicResult = $this->createResultMock(['id' => 7]);
        $patientResult = $this->createResultMock(['id' => 15, 'clinic_id' => 7]);

        $mockDb->method('query')->willReturnCallback(function (string $sql) use ($clinicResult, $patientResult) {
            if (str_contains($sql, '`clinics`')) {
                return $clinicResult;
            }
            if (str_contains($sql, '`patients`')) {
                return $patientResult;
            }
            return $this->createResultMock(null);
        });

        $mockDb->expects($this->once())->method('transCommit')->willReturn(true);
        $mockDb->expects($this->never())->method('transRollback');

        $guard = new FinancialParentDeletionGuard($mockDb);
        $executed = false;
        $result = $guard->deletePatient(7, 15, function () use (&$executed) {
            $executed = true;
            return true;
        });

        $this->assertTrue($executed);
        $this->assertTrue($result);
    }

    public function testSuccessfulExaminationDeleteCommitsTransaction(): void
    {
        $mockDb = $this->createMockDb();
        $clinicResult = $this->createResultMock(['id' => 7]);
        $examResult = $this->createResultMock(['id' => 25, 'clinic_id' => 7]);

        $mockDb->method('query')->willReturnCallback(function (string $sql) use ($clinicResult, $examResult) {
            if (str_contains($sql, '`clinics`')) {
                return $clinicResult;
            }
            if (str_contains($sql, '`examinations`')) {
                return $examResult;
            }
            return $this->createResultMock(null);
        });

        $mockDb->expects($this->once())->method('transCommit')->willReturn(true);
        $mockDb->expects($this->never())->method('transRollback');

        $guard = new FinancialParentDeletionGuard($mockDb);
        $executed = false;
        $result = $guard->deleteExamination(7, 25, function () use (&$executed) {
            $executed = true;
            return true;
        });

        $this->assertTrue($executed);
        $this->assertTrue($result);
    }

    public static function removalReviews(): iterable
    {
        foreach (['patients', 'examinations'] as $module) {
            foreach (['fresh', 'missing', 'edited', 'other user', 'new membership', 'other record', 'deleted',
                'other clinic', 'impersonation', 'membership removed', 'membership mismatch'] as $case) {
                yield "$module $case" => [$module, $case];
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('removalReviews')]
    public function testSessionRemovalChecksTheGuardLockedRow(string $module, string $case): void
    {
        $this->mockSession();
        session()->set(['active_clinic_id' => 2, 'user_id' => 7]);
        $patient = $module === 'patients';
        $record = ['id' => 10, 'clinic_id' => 2, 'updated_at' => '2026-12-21 10:00:00', 'deleted_at' => null]
            + ($patient ? ['first_name' => 'Synthetic', 'allergies' => null] : ['patient_id' => 12, 'diagnosis' => null]);
        $joined = ['creator_first_name' => 'Operator', 'creator_last_name' => 'One']
            + ($patient ? [] : ['first_name' => 'Synthetic', 'last_name' => 'Test', 'gender' => 'other', 'patient_number' => 'P12']);
        $locked = $record;
        if ($case === 'edited') $locked[$patient ? 'allergies' : 'diagnosis'] = 'Changed in the same second';
        if ($case === 'deleted') $locked['deleted_at'] = '2026-12-21 10:00:01';
        if ($case === 'other record') $record['id'] = 11;
        $db = $this->createMockDb();
        $db->method('query')->willReturnCallback(function ($sql, $binds) use ($module, $db, $record, $locked, $case) {
            if (str_contains($sql, 'AS eligible')) {
                self::assertSame(0, $db->transDepth);
                self::assertStringNotContainsString('FOR UPDATE', $sql);
                self::assertStringContainsString('`finances`', $sql);
                self::assertStringContainsString($module === 'patients' ? '`activity_logs`' : 'finance_id IS NOT NULL', $sql);
                foreach (array_chunk($binds, 2) as $pair) self::assertSame([2, $record['id']], $pair);
                return $this->createResultMock(['eligible' => 1]);
            }
            if (str_contains($sql, '`clinic_users`')) {
                self::assertSame($db->transDepth === 1, str_contains($sql, 'FOR UPDATE'));
                self::assertSame([2, (int) session('user_id')], $binds);
                if ($case === 'membership removed' && $db->transDepth) return $this->createResultMock(null);
                return $this->createResultMock(['id' => $case === 'new membership' && $db->transDepth ? 19 : 18, 'role_id' => 6]);
            }
            self::assertSame(1, $db->transDepth);
            if (str_contains($sql, '`clinics`')) return $this->createResultMock(['id' => 2]);
            if (str_contains($sql, "`{$module}`")) {
                self::assertStringContainsString('SELECT *', $sql);
                self::assertStringContainsString('FOR UPDATE', $sql);
                self::assertSame([10, 2], $binds);
                return $this->createResultMock($locked);
            }
            return $this->createResultMock(null);
        });
        $review = new ParentRemovalReview($db);
        $token = $review->details($module, $record + $joined);
        self::assertNotNull($token);
        if ($case === 'missing') $token = '';
        if ($case === 'other user') session()->set('user_id', 8);
        if ($case === 'other clinic') session()->set('active_clinic_id', 3);
        if ($case === 'membership mismatch') session()->set('active_clinic_membership_id', 20);
        if ($case === 'impersonation') session()->set(['is_impersonating' => true, 'impersonated_clinic_id' => 2]);
        $fresh = $case === 'fresh';
        $db->expects($fresh ? self::once() : self::never())->method('transCommit');
        $db->expects($fresh ? self::never() : self::once())->method('transRollback');
        if (!$fresh) $this->expectException(RecordChanged::class);
        $guard = new FinancialParentDeletionGuard($db);
        $operation = static function (array $row) use ($module, $review, $token, $fresh): bool {
            $review->check($module, $row, $token);
            self::assertTrue($fresh, 'Stale review reached the mutation.');
            return true;
        };
        self::assertTrue($patient ? $guard->deletePatient(2, 10, $operation) : $guard->deleteExamination(2, 10, $operation));
    }

    public function testDetailsWithholdRemovalReviewOnLinkedOrUnverifiableHistory(): void
    {
        $db = $this->createMockDb();
        $db->expects(self::never())->method('transBegin');
        $db->expects(self::exactly(4))->method('query')->willReturn(
            $this->createResultMock(null), false, $this->createResultMock(null), false
        );
        $review = new ParentRemovalReview($db);
        foreach (['patients', 'examinations'] as $module) {
            $row = ['clinic_id' => 2, 'id' => 10];
            self::assertNull($review->details($module, $row));
            self::assertNull($review->details($module, $row));
        }
    }

    public static function retainedLinks(): iterable
    {
        foreach (['appointments','appointment_contact_notes','clinical_charge_lines','clinical_procedures',
            'examinations','examination_note_signatures','treatments','prescriptions','odontograms',
            'patient_odontogram_snapshots','treatment_contracts','file_attachments','patient_whatsapp',
            'whatsapp_optouts','activity_logs','finance_checkout_requests','invoice_corrections',
            'invoice_correction_approvals','invoice_credit_applications','invoice_replacement_links',
            'provider_payouts'] as $table) {
            yield $table => [$table, false];
        }
        yield 'failed probe' => ['file_attachments', true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retainedLinks')]
    public function testRetainedHistoryStopsBeforeCallback(string $table, bool $failure): void
    {
        $db = $this->createMockDb();
        $db->method('query')->willReturnCallback(function ($sql, $binds) use ($table, $failure) {
            if (str_contains($sql, '`clinics`')) return $this->createResultMock(['id'=>2]);
            if (str_contains($sql, '`patients`')) return $this->createResultMock(['id'=>10,'clinic_id'=>2]);
            self::assertSame([2,10], $binds);
            if (!str_contains($sql, "`{$table}`")) return $this->createResultMock(null);
            self::assertStringNotContainsString('deleted_at', $sql);
            self::assertStringNotContainsString('finance_id', $sql);
            self::assertStringNotContainsString('status', $sql);
            return $failure ? false : $this->createResultMock(['id'=>42]);
        });
        $db->expects(self::once())->method('transRollback');
        $db->expects(self::never())->method('transCommit');
        $this->expectException($failure ? \RuntimeException::class : FinancialParentHasHistoryException::class);
        (new FinancialParentDeletionGuard($db))->deletePatient(2, 10, static fn() => self::fail('Deletion reached'));
    }
}
