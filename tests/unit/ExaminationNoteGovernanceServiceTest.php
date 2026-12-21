<?php

namespace Tests\Unit;

use App\Libraries\RecordChanged;
use App\Models\ExaminationModel;
use App\Services\ExaminationNoteGovernanceService;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use DomainException;

final class ExaminationNoteGovernanceServiceTest extends CIUnitTestCase
{
    protected $db;
    private array $clinicIds = [];
    private array $patientIds = [];
    private array $examinationIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = Database::connect();
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            $this->deleteRows('examination_note_addenda', 'examination_id', $this->examinationIds);
            $this->deleteRows('examination_note_signatures', 'examination_id', $this->examinationIds);
            $this->deleteRows('examinations', 'id', $this->examinationIds);
            $this->deleteRows('patients', 'id', $this->patientIds);
            $this->deleteRows('clinics', 'id', $this->clinicIds);
        }
        parent::tearDown();
    }

    private function review(int $clinic, int $id): string
    {
        $row = $this->db->table('examinations')->where(['clinic_id'=>$clinic, 'id'=>$id])->get()->getRowArray();
        return ExaminationNoteGovernanceService::revision($row);
    }

    public function testUnreviewedChangesCannotReachWriterOrSignatureEvenWithinOneSecond(): void
    {
        [$clinic, $id] = $this->fixture('completed');
        $service = new ExaminationNoteGovernanceService($this->db);
        $scope = ['clinic_id'=>$clinic, 'id'=>$id];
        $read = fn() => $this->db->table('examinations')->where($scope)->get()->getRowArray();
        $before = $read();
        $reviewed = $service::revision($before + ['patient_number'=>'Joined', 'creator_first_name'=>'Display']);
        self::assertSame($this->review($clinic, $id), $reviewed);
        self::assertTrue($this->db->table('examinations')->where($scope)->update([
            'diagnosis'=>'Revised after review', 'updated_at'=>$before['updated_at'],
        ]));
        $latest = $read();
        self::assertSame($before['updated_at'], $latest['updated_at']);
        $current = $service::revision($latest);
        self::assertNotSame($reviewed, $current);

        foreach ([$reviewed, null, '', [$current]] as $revision) {
            try {
                $service->updateUnsignedWithLock($clinic, $id, (int) $before['patient_id'], $revision,
                    static fn() => self::fail('Unreviewed edit reached the clinical writer.'));
                self::fail('Unreviewed edit was accepted.');
            } catch (RecordChanged) {
                self::assertSame(0, $this->db->transDepth);
            }
            try {
                $service->sign($clinic, $id, 901, 'Signer', $revision);
                self::fail('Unreviewed signature was accepted.');
            } catch (RecordChanged) {
                self::assertSame(0, $this->db->transDepth);
            }
            self::assertFalse($service->isSigned($clinic, $id));
            self::assertSame($latest, $read());
        }

        $signed = $service->sign($clinic, $id, 901, 'Signer', $current);
        [$snapshot, $signature] = $service->printableNote($clinic, $latest);
        self::assertSame('Revised after review', $snapshot['diagnosis']);
        self::assertSame($signed['signature'], $signature);
    }

    public function testCompletedExaminationCanBeSignedOnceWithImmutableSnapshot(): void
    {
        [$clinicId, $examinationId] = $this->fixture('completed');
        $service = new ExaminationNoteGovernanceService($this->db);

        $state = $service->sign($clinicId, $examinationId, 901, 'Test Dentist', $this->review($clinicId, $examinationId));
        $this->assertTrue($state['signed']);
        $this->assertSame('Test Dentist', $state['signature']['signed_by_name']);
        $this->assertSame(64, strlen($state['signature']['content_hash']));
        $snapshot = json_decode($state['signature']['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Completed clinical note', $snapshot['clinical_findings']);
        $this->assertSame(902, (int) $snapshot['treating_user_id']);
        $this->assertSame('Treating Dentist', $snapshot['treating_name_snapshot']);
        $this->assertSame(1, (int) $snapshot['health_update_current_symptoms']);
        $this->assertSame('Localized swelling reported.', $snapshot['health_update_details']);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('already signed');
        $service->sign($clinicId, $examinationId, 901, 'Test Dentist', $this->review($clinicId, $examinationId));
    }

    public function testPendingExaminationCannotBeSigned(): void
    {
        [$clinicId, $examinationId] = $this->fixture('pending');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Complete the examination');
        (new ExaminationNoteGovernanceService($this->db))->sign($clinicId, $examinationId, 901, 'Test Dentist', $this->review($clinicId, $examinationId));
    }

    public function testSignatureLookupIsTenantScoped(): void
    {
        [$clinicId, $examinationId] = $this->fixture('completed');
        [$otherClinicId] = $this->fixture('completed');
        $service = new ExaminationNoteGovernanceService($this->db);
        $service->sign($clinicId, $examinationId, 901, 'Test Dentist', $this->review($clinicId, $examinationId));

        $this->assertFalse($service->isSigned($otherClinicId, $examinationId));
        $this->assertFalse($service->state($otherClinicId, $examinationId)['signed']);
    }

    public function testAddendaAreAppendOnlyAndHashChained(): void
    {
        [$clinicId, $examinationId] = $this->fixture('completed');
        $service = new ExaminationNoteGovernanceService($this->db);
        $signed = $service->sign($clinicId, $examinationId, 901, 'Test Dentist', $this->review($clinicId, $examinationId));
        $first = $service->addAddendum($clinicId, $examinationId, 902, 'Reviewing Dentist', 'Correction', 'Corrected the tooth reference to tooth 16.');
        $second = $service->addAddendum($clinicId, $examinationId, 902, 'Reviewing Dentist', 'Clarification', 'No change to the diagnosis or treatment plan.');

        $this->assertCount(2, $second['addenda']);
        $this->assertSame($signed['signature']['content_hash'], $first['addenda'][0]['previous_hash']);
        $this->assertSame($second['addenda'][0]['content_hash'], $second['addenda'][1]['previous_hash']);
        $this->assertNotSame($second['addenda'][0]['content_hash'], $second['addenda'][1]['content_hash']);
    }

    public function testSignedExaminationCannotBeMutatedThroughModel(): void
    {
        [$clinicId, $examinationId] = $this->fixture('completed');
        (new ExaminationNoteGovernanceService($this->db))->sign($clinicId, $examinationId, 901, 'Test Dentist', $this->review($clinicId, $examinationId));
        session()->set('active_clinic_id', $clinicId);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('immutable');
        (new ExaminationModel())->update($examinationId, ['status' => 'pending']);
    }

    public function testAppendClockAndSameSecondOrder(): void
    {
        [$clinic, $id] = $this->fixture('completed');
        $service = new class($this->db) extends ExaminationNoteGovernanceService {
            public string $time;
            protected function appendTimestamp(): string { return $this->time; }
        };
        $initial = $service->sign($clinic, $id, 901, 'Signer', $this->review($clinic, $id));
        $service->time = '2000-01-01 00:00:00';
        try {
            $service->addAddendum($clinic, $id, 902, 'First', 'Review', 'Early');
            self::fail('Clock regression accepted');
        } catch (DomainException $error) {
            self::assertStringContainsString('precedes', $error->getMessage());
        }
        self::assertSame($initial, $service->state($clinic, $id));
        $service->time = '2099-01-01 00:00:00';
        $first = $service->addAddendum($clinic, $id, 902, 'First', 'Review', 'First body');
        $rows = $service->addAddendum($clinic, $id, 903, 'Second', 'Review', 'Second body')['addenda'];
        self::assertSame($first['addenda'][0], $rows[0]);
        self::assertSame([$service->time, $service->time], array_column($rows, 'created_at'));
        self::assertGreaterThan((int) $rows[0]['id'], (int) $rows[1]['id']);
        self::assertSame($rows[0]['content_hash'], $rows[1]['previous_hash']);
        $service->time = $initial['signature']['signed_at'];
        $this->expectExceptionMessage('precedes');
        $service->addAddendum($clinic, $id, 904, 'Third', 'Review', 'Out of order');
    }

    public static function appendCases(): array
    {
        return [[false, false], [false, true], [true, false], [true, true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('appendCases')]
    public function testContendedAppend(bool $existing, bool $rollback): void
    {
        [$clinic, $exam] = $this->fixture('completed');
        $service = new ExaminationNoteGovernanceService($this->db);
        $signature = $service->sign($clinic, $exam, 901, 'Signer', $this->review($clinic, $exam))['signature'];
        if ($existing) {
            $service->addAddendum($clinic, $exam, 901, 'Signer', 'Review', 'Original body');
        }
        $before = $service->state($clinic, $exam)['addenda'];
        self::assertSame(hash('sha256', implode('|', [$clinic, $exam, 901, $signature['signed_at'],
            $signature['snapshot_json']])), $signature['content_hash']);
        $ready = tempnam(WRITEPATH, 'append');
        $worker = null;
        $blocked = false;
        $listener = function ($query) use (&$worker, &$blocked, $ready, $clinic, $exam, $rollback) {
            if ($worker || !preg_match('/^INSERT INTO .?examination_note_addenda/i', (string) $query)) {
                return;
            }
            $worker = proc_open([PHP_BINARY, ROOTPATH . 'tests/_support/addendum_worker.php',
                (string) $clinic, (string) $exam, $ready], [], $pipes, ROOTPATH);
            if (!is_resource($worker)) {
                throw new DomainException('Worker unavailable');
            }
            $expected = "SELECT id, content_hash, signed_at FROM examination_note_signatures WHERE clinic_id=$clinic AND examination_id=$exam FOR UPDATE";
            $deadline = microtime(true) + 5;
            $matches = 0;
            do {
                usleep(20000);
                $live = array_column($this->db->query('SHOW FULL PROCESSLIST')->getResultArray(), 'Info', 'Id');
                $matches = ($live[(int) file_get_contents($ready)] ?? '') === $expected ? $matches + 1 : 0;
                if ($matches === 1) {
                    $probe = Database::connect('tests', false);
                    $probe->transBegin();
                    try {
                        $probe->connID->query($expected . ' NOWAIT');
                        self::assertSame(1205, $probe->connID->errno);
                    } catch (\mysqli_sql_exception $error) {
                        self::assertSame(1205, $error->getCode());
                    } finally {
                        $probe->transRollback();
                        $probe->close();
                    }
                }
                if ($matches >= 2) {
                    $blocked = true;
                    if ($rollback) {
                        throw new DomainException('Injected rollback');
                    }
                    return;
                }
            } while (microtime(true) < $deadline);
            throw new DomainException('Signature contention missing');
        };
        \CodeIgniter\Events\Events::on('DBQuery', $listener);
        try {
            $service->addAddendum($clinic, $exam, 902, 'First', 'Review', 'First body');
            self::assertFalse($rollback);
        } catch (DomainException $e) {
            self::assertSame('Injected rollback', $e->getMessage());
            self::assertTrue($rollback);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
            $exit = is_resource($worker) ? proc_close($worker) : -1;
            unlink($ready);
        }
        self::assertTrue($blocked);
        self::assertSame(0, $exit);
        $state = $service->state($clinic, $exam);
        self::assertSame($before, array_slice($state['addenda'], 0, count($before)));
        self::assertSame($signature, $state['signature']);
        self::assertSame(array_merge($existing ? [901] : [], $rollback ? [] : [902], [903]),
            array_map('intval', array_column($state['addenda'], 'added_by_user_id')));
        $hash = $signature['content_hash'];
        foreach ($state['addenda'] as $row) {
            self::assertSame($hash, $row['previous_hash']);
            $hash = hash('sha256', implode('|', [$hash, $clinic, $exam, $row['added_by_user_id'],
                $row['created_at'], $row['reason'], $row['body']]));
            self::assertSame($hash, $row['content_hash']);
        }
    }

    private function fixture(string $status): array
    {
        $token = str_replace('.', '', uniqid('note', true));
        $this->db->table('clinics')->insert([
            'name' => 'Note Clinic ' . $token,
            'slug' => 'note-' . strtolower($token),
            'uuid' => $this->uuid(),
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $clinicId = (int) $this->db->insertID();
        $this->clinicIds[] = $clinicId;

        $this->db->table('patients')->insert([
            'clinic_id' => $clinicId,
            'patient_id' => 'NTP' . substr($token, -8),
            'first_name' => 'Clinical',
            'last_name' => 'Patient',
            'phone' => (string) random_int(100000000, 999999999),
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $patientId = (int) $this->db->insertID();
        $this->patientIds[] = $patientId;

        $this->db->table('examinations')->insert([
            'clinic_id' => $clinicId,
            'patient_id' => $patientId,
            'examination_id' => 'NTX' . substr($token, -8),
            'examination_date' => '2026-08-02',
            'examination_type' => 'initial',
            'chief_complaint' => 'Clinical note governance test',
            'clinical_findings' => 'Completed clinical note',
            'treating_user_id' => 902, 'treating_name_snapshot' => 'Treating Dentist',
            'diagnosis' => 'Test diagnosis',
            'health_update_current_symptoms' => 1,
            'health_update_details' => 'Localized swelling reported.',
            'status' => $status,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $examinationId = (int) $this->db->insertID();
        $this->examinationIds[] = $examinationId;
        return [$clinicId, $examinationId];
    }

    private function deleteRows(string $table, string $field, array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids !== [] && $this->db->tableExists($table)) {
            $this->db->table($table)->whereIn($field, $ids)->delete();
        }
    }

    private function uuid(): string
    {
        return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0x0fff) | 0x4000, random_int(0, 0x3fff) | 0x8000, random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff));
    }
}
