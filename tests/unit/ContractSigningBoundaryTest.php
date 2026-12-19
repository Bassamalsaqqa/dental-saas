<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\ActivityLogModel;
use App\Services\ContractSigningService;
use App\Services\ContractDocumentJournal;
use CodeIgniter\Database\{BaseConnection, BaseResult};
use CodeIgniter\Test\CIUnitTestCase;

/** Database-free orchestration/validation checks. SQL race acceptance is a separate gate. */
final class ContractSigningBoundaryTest extends CIUnitTestCase
{
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAD0lEQVR4nGNgAAJBCfX/AAHiAVDDH9pGAAAAAElFTkSuQmCC';

    private function rowsResult(array $rows): BaseResult
    {
        $result = $this->createMock(BaseResult::class);
        $result->method('getResultArray')->willReturn($rows);
        $result->method('getRowArray')->willReturn($rows[0] ?? null);
        return $result;
    }

    private function bareService(BaseConnection $db): ContractSigningService
    {
        $service = (new \ReflectionClass(ContractSigningService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($service, 'db'))->setValue($service, $db);
        return $service;
    }

    public function testSigningAuditRequiresOneConsistentActorAndBothIdentities(): void
    {
        $contract = ['clinic_id' => 1, 'patient_id' => 2];
        foreach ([null, 17] as $user) {
            $meta = ['source_fingerprint' => str_repeat('c', 64), 'signature_id' => 9, 'operation' => str_repeat('a', 32),
                'actor_type' => $user === null ? 'kiosk' : 'staff', 'staff_user_id' => $user];
            $row = ['user_id' => $user, 'metadata' => json_encode($meta)];
            $matches = function (array $rows, ?array $claim = null) use ($contract, $meta, $user): bool {
                $db = $this->createMock(BaseConnection::class);
                $db->method('query')->willReturn($this->rowsResult($rows));
                return $this->bareService($db)->hasSigningAudit($contract, $claim ?? $meta, ['created_by' => $user]);
            };
            $this->assertTrue($matches([$row]));
            $missing = $meta;
            unset($missing['source_fingerprint']);
            $incomplete = ['metadata' => json_encode($missing)] + $row;
            self::assertFalse($matches([$incomplete]));
            self::assertFalse($matches([$incomplete], $missing));
            self::assertFalse($matches([['metadata' => json_encode(['source_fingerprint' => str_repeat('d', 64)] + $meta)] + $row]));
            $this->assertFalse($matches([]));
            $this->assertFalse($matches([$row, $row]));
            $this->assertFalse($matches([['user_id' => 99] + $row]));
            foreach (['actor_type' => 'unknown', 'staff_user_id' => 99, 'signature_id' => 10,
                'operation' => str_repeat('b', 32)] as $key => $wrong) {
                $conflict = ['metadata' => json_encode([$key => $wrong] + $meta)] + $row;
                $this->assertFalse($matches([$conflict]));
                $this->assertFalse($matches([$row, $conflict]));
            }
        }
    }

    public function testJournalRecoveryRequiresSourceAndConsistentCommittedIds(): void
    {
        $source = str_repeat('a', 64);
        $published = ['state' => 'published', 'metadata' => ['source_fingerprint' => $source]];
        $committed = ['state' => 'committed', 'signature_id' => 7, 'attachment_id' => 11] + $published;
        self::assertTrue(ContractDocumentJournal::matchesCommit($published, 7, 11, $source));
        self::assertTrue(ContractDocumentJournal::matchesCommit($committed, 7, 11, $source));
        self::assertFalse(ContractDocumentJournal::matchesCommit($committed, 8, 11, $source));
        self::assertFalse(ContractDocumentJournal::matchesCommit($committed, 7, 12, $source));
        self::assertFalse(ContractDocumentJournal::matchesCommit($published + ['signature_id' => 8], 7, 11, $source));
        self::assertFalse(ContractDocumentJournal::matchesCommit($published, 7, 11, str_repeat('b', 64)));
        self::assertFalse(ContractDocumentJournal::matchesCommit(['state' => 'published'], 7, 11, null));
        foreach ([null, '', 'invalid', str_repeat('g', 64), []] as $invalid) {
            $entry = ['metadata' => ['source_fingerprint' => $invalid]] + $committed;
            self::assertFalse(ContractDocumentJournal::matchesCommit($entry, 7, 11, $invalid));
        }
    }

    public function testWaitingCaptureReadsCommittedWinnerAfterClinicLock(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $locked = false;
        $db->method('query')->willReturnCallback(function (string $sql, array $args) use (&$locked) {
            if (str_contains($sql, 'FROM clinics')) {
                self::assertSame([7], $args);
                $locked = true; // Simulate waiting for and then acquiring the winner's clinic lock.
                return $this->rowsResult([['id' => 7]]);
            }
            self::assertTrue($locked, 'No consistent read may precede the canonical lock.');
            if (str_contains($sql, 'FROM treatment_contracts')) {
                self::assertSame([7, 11], $args);
                return $this->rowsResult([['patient_id' => 13, 'examination_id' => null, 'created_by' => 17,
                    'status' => 'signed']]);
            }
            if (str_contains($sql, 'FROM patients')) {
                self::assertSame([7, 13], $args);
                return $this->rowsResult([['id' => 13]]);
            }
            if (str_contains($sql, 'FROM treatment_contract_odontogram_snapshots')) {
                return $this->rowsResult([['id' => 19]]);
            }
            return $this->rowsResult([]);
        });
        $capture = (new \ReflectionMethod(ContractSigningService::class, 'capture'))
            ->invoke($this->bareService($db), 7, 11, 13, null);
        self::assertSame('signed', $capture['contract']['status']);
    }

    public function testReviewedConsentRejectsChangedTermsItemsAndFrozenChart(): void
    {
        $service = $this->bareService($this->createMock(BaseConnection::class));
        $check = new \ReflectionMethod($service, 'checkRevision');
        $capture = ['contract' => ['id' => 7, 'payment_terms' => 'original'],
            'items' => [['id' => 1, 'price' => '5.00']], 'snapshot' => ['svg_snapshot' => 'frozen']];
        $revision = $service->immutableConsentFingerprint(...array_values($capture));
        $signed = $capture;
        $signed['contract']['status'] = 'signed';
        $signed['contract']['signed_attachment_id'] = 12;
        $check->invoke($service, $signed, $revision);
        foreach (['contract' => ['payment_terms' => 'changed'], 'items' => [['id' => 1, 'price' => '6.00']],
            'snapshot' => ['svg_snapshot' => 'changed']] as $field => $change) {
            $changed = array_replace_recursive($capture, [$field => $change]);
            try {
                $check->invoke($service, $changed, $revision);
                self::fail('Accepted changed ' . $field);
            } catch (\RuntimeException $e) {
                self::assertStringStartsWith('SIGN_ERR_STALE:', $e->getMessage());
            }
        }
    }

    public function testMissingClinicNeverReadsContractIdentity(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->expects(self::once())->method('query')->with('SELECT * FROM clinics WHERE id=? FOR UPDATE', [7])
            ->willReturn($this->rowsResult([]));
        $this->expectExceptionMessage('SIGN_ERR_NOT_FOUND');
        (new \ReflectionMethod(ContractSigningService::class, 'capture'))->invoke($this->bareService($db), 7, 11, 13, null);
    }

    public function testOldSchemaBlocksKioskBeforeRenderOrTransaction(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->expects(self::never())->method('transBegin');
        $service = $this->bareService($db);
        $audit = $this->createMock(ActivityLogModel::class);
        $audit->expects(self::once())->method('supportsKioskContractSigning')->willReturn(false);
        (new \ReflectionProperty($service, 'audit'))->setValue($service, $audit);
        $service->phaseFn = static function () { self::fail('No render, publication or write phase allowed.'); };
        $this->expectExceptionMessage('SIGN_ERR_SCHEMA');
        $service->sign(7, 11, 13, 'Signer', self::PNG, 'kiosk', null, '', '', static fn () => 'unused');
    }

    public function testInvalidStaffAndKioskStaffAttributionAreRejectedBeforeDatabaseAccess(): void
    {
        $db = $this->createMock(BaseConnection::class);
        $db->expects(self::never())->method('query');
        foreach ([['staff', null], ['staff', 0], ['staff', -1], ['kiosk', 17]] as [$actor, $user]) {
            try {
                $this->bareService($db)->sign(7, 11, 13, 'Signer', self::PNG, $actor, $user, '', '', static fn () => 'unused');
                self::fail('Invalid actor accepted.');
            } catch (\RuntimeException $e) {
                self::assertStringStartsWith('SIGN_ERR_INVALID_ACTOR:', $e->getMessage());
            }
        }
    }

    public function testReadinessAcceptsCapturedNoKeyAndCanonicalLocalForeignKey(): void
    {
        foreach ([['NO', 'int(11) unsigned', 'users', 1, false], ['YES', 'int(11)', 'users', 1, false],
            ['YES', 'int(11) unsigned', 'other', 1, false], ['YES', 'int unsigned', 'users', 2, false],
            ['YES', 'int unsigned', 'users', 1, true], ['YES', 'int(10) unsigned', null, 0, true],
            ['YES', 'int unsigned', 'foreign_users', 1, false]] as [$nullable, $type, $target, $keyColumns, $expected]) {
            $db = $this->createMock(BaseConnection::class);
            $db->method('__get')->willReturnCallback(static fn ($key) => $key === 'DBDriver' ? 'MySQLi' : null);
            $db->method('prefixTable')->willReturnArgument(0);
            $db->method('getDatabase')->willReturn('synthetic');
            $db->method('query')->willReturnCallback(fn (string $sql) => $this->rowsResult(str_contains($sql, 'COLUMNS')
                ? [['COLUMN_TYPE' => $type, 'IS_NULLABLE' => $nullable]]
                : ($target === null ? [] : [['REFERENCED_TABLE_SCHEMA' => 'synthetic', 'REFERENCED_TABLE_NAME' => $target, 'REFERENCED_COLUMN_NAME' => 'id', 'key_columns' => $keyColumns]])));
            self::assertSame($expected, (new ActivityLogModel($db))->supportsKioskContractSigning());
        }
    }

    private function auditModel(): ActivityLogModel
    {
        return new class($this->createMock(BaseConnection::class)) extends ActivityLogModel {
            public bool $fail = false;
            public function supportsKioskContractSigning(): bool { return true; }
            public function insert($row = null, bool $returnID = true) {
                if ($this->fail) { throw new \RuntimeException('Injected insert failure'); }
                return $this->validate($row) ? 23 : false;
            }
        };
    }

    private function kioskAudit(): array
    {
        return ['clinic_id' => 7, 'user_id' => null, 'action' => 'contract_sign', 'entity_type' => 'patient',
            'entity_id' => 13, 'description' => 'Treatment contract #11 contract_sign',
            'metadata' => json_encode(['actor_type' => 'kiosk', 'staff_user_id' => null])];
    }

    public function testOnlyConstrainedKioskInsertAllowsNullAndRestoresNormalRules(): void
    {
        $model = $this->auditModel();
        $data = $this->kioskAudit();
        self::assertFalse($model->validate($data));
        self::assertFalse($model->validate(array_replace($data, ['user_id' => 0])));
        self::assertTrue($model->validate(array_replace($data, ['user_id' => 17])));
        $rules = $model->getValidationRules();
        self::assertSame(23, $model->insertKioskContractSigning($data));
        self::assertSame($rules, $model->getValidationRules());
        self::assertFalse($model->validate($data));
        $model->fail = true;
        try { $model->insertKioskContractSigning($data); self::fail(); }
        catch (\RuntimeException $e) { self::assertSame('Injected insert failure', $e->getMessage()); }
        self::assertSame($rules, $model->getValidationRules());
    }

    public function testNullableActorCannotBeUsedForOtherActionsOrStaff(): void
    {
        foreach ([['user_id' => 0], ['action' => 'contract_delete'], ['clinic_id' => 0], ['entity_type' => 'finance'],
            ['metadata' => '{invalid'], ['metadata' => json_encode(['actor_type' => 'staff', 'staff_user_id' => 17])]] as $change) {
            try { $this->auditModel()->insertKioskContractSigning(array_replace($this->kioskAudit(), $change)); self::fail(); }
            catch (\RuntimeException $e) { self::assertStringStartsWith('SIGN_ERR_AUDIT:', $e->getMessage()); }
        }
    }

    public function testAuditHookCannotReplaceMandatoryStaffOrKioskAudit(): void
    {
        foreach ([17, null] as $userId) {
            $db = $this->createMock(BaseConnection::class);
            $db->method('transStatus')->willReturn(true);
            $service = $this->bareService($db);
            $audit = $this->createMock(ActivityLogModel::class);
            $method = $userId === null ? 'insertKioskContractSigning' : 'insert';
            $other = $userId === null ? 'insert' : 'insertKioskContractSigning';
            $audit->expects(self::once())->method($method)->with(self::callback(static function ($data) use ($userId) {
                self::assertSame($userId, $data['user_id']);
                self::assertSame(7, $data['clinic_id']);
                self::assertSame(13, $data['entity_id']);
                self::assertSame('contract_sign', $data['action']);
                return true;
            }))->willReturn(23);
            $audit->expects(self::never())->method($other);
            (new \ReflectionProperty($service, 'audit'))->setValue($service, $audit);
            $service->auditFn = static fn () => true;
            (new \ReflectionMethod($service, 'writeAudit'))->invoke($service, 7, $userId, 'contract_sign', 13, 11,
                ['actor_type' => $userId === null ? 'kiosk' : 'staff', 'staff_user_id' => $userId]);
        }
    }
}
