<?php

declare(strict_types=1);

namespace Tests\Unit;

require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2) . '/scripts/TestDatabasePreflight.php';

use App\Controllers\Appointment;
use App\Libraries\BookingDraft;
use App\Models\AppointmentModel;
use App\Models\ActivityLogModel;
use App\Services\ActivityLogger;
use App\Services\AppointmentCheckoutService;
use App\Services\AppointmentVisitStageService;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\PhaseBFixture;

/**
 * Real registered web routes and SQL concurrency test suite for Appointment::transition.
 * Executed only against the isolated synthetic target on port 3307 via safe_test_runner.php.
 */
final class AppointmentTransitionRoutingHttpTest extends PhaseBFixture
{
    private const VISIT_DAY = '2030-01-07';

    protected function setUp(): void
    {
        \Config\Services::resetSingle('settings');
        $config = new \Config\Database();
        $errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default);
        if ($errors || $config->defaultGroup !== 'tests') {
            throw new \RuntimeException('Isolated tests configuration required.');
        }
        $db = \Config\Database::connect('tests');
        $liveErrors = \Scripts\TestDatabasePreflight::validateLiveConnection($db);
        if ($liveErrors) {
            throw new \RuntimeException(implode('; ', $liveErrors) . ' [configured tests port ' . (string) $config->tests['port'] . ']');
        }
        $ownership = \Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
        if (!$db->tableExists('_test_db_marker') || !$ownership['allowed']) {
            throw new \RuntimeException($ownership['reason']);
        }

        parent::setUp();
        $this->setting('currency', 'ILS');
        $this->login();
    }

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            foreach (['activity_logs', 'appointment_status_history', 'finance_payments', 'clinical_charge_lines',
                'finances', 'treatments', 'examinations', 'appointments'] as $table) {
                if ($this->db->tableExists($table) && $this->db->fieldExists('clinic_id', $table)) {
                    $this->db->table($table)->whereIn('clinic_id', [$this->clinic, $this->otherClinic])->delete();
                }
            }
        }
        parent::tearDown();
    }

    private function createAppointment(string $status = 'scheduled', ?int $clinicId = null): int
    {
        $targetClinic = $clinicId ?? $this->clinic;
        $apptCode = 'APT-' . bin2hex(random_bytes(4));
        $data = [
            'clinic_id' => $targetClinic,
            'patient_id' => $this->patient,
            'provider_user_id' => $this->providers[0],
            'appointment_id' => $apptCode,
            'appointment_date' => date('Y-m-d'),
            'appointment_time' => '10:00:00',
            'status' => $status,
            'appointment_type' => 'consultation',
            'duration' => 30,
            'notes' => 'Synthetic test appointment',
            'created_by' => $this->actor,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $this->db->table('appointments')->insert($data);
        return (int) $this->db->insertID();
    }

    public function testBookingSetupBelongsToOneAuthorizedSupportVisit(): void
    {
        $operator = $this->platformOperator();
        try {
            $this->openPlatformVisit($operator);
            $members = new \App\Services\ClinicMembershipService();
            self::assertTrue($members->authorizeActor($this->clinic, $operator, 'create')['authorized']);
            $token = BookingDraft::issue(['step' => 'doctor'], $operator);
            self::assertNotNull(BookingDraft::pendingKey($token, $operator, 'doctor'));
            self::assertNull(BookingDraft::pendingKey($token, $this->actor));
            \App\Libraries\ApiRuntimeContext::setClinicId($this->clinic);
            try { self::assertNull(BookingDraft::pendingKey($token, $operator)); }
            finally { \App\Libraries\ApiRuntimeContext::clear(); }
            $visit = session('impersonation_visit');
            session()->set('impersonation_visit', ['id' => bin2hex(random_bytes(16))] + $visit);
            self::assertNull(BookingDraft::pendingKey($token, $operator));
            session()->remove('impersonation_visit');
            self::assertFalse($members->authorizeActor($this->clinic, $operator, 'create')['authorized']);
            self::assertNull(BookingDraft::issue(['step' => 'doctor'], $operator));
            session()->set('impersonation_visit', $visit);
            $this->db->table('user_roles')->where('user_id', $operator)->update(['is_active' => 0]);
            self::assertNull(BookingDraft::pendingKey($token, $operator));
        } finally {
            $this->db->table('control_plane_audits')->where('actor_user_id', $operator)->delete();
        }
    }

    public function testStaleAppointmentRemovalRequiresFreshConfirmation(): void
    {
        $this->login('ar');
        $id = $this->createAppointment();
        $path = "/appointment/$id";
        $revision = $this->reviewedRevision($path, 'visit-delete');
        $scope = ['clinic_id'=>$this->clinic, 'id'=>$id];
        $probe = \Config\Database::connect('tests', false);
        $read = fn() => $probe->table('appointments')->where($scope)->get()->getRowArray();
        $probe->table('appointments')->where($scope)->update(['appointment_time'=>'11:30:00']);
        $rescheduled = $read();
        foreach (['', $revision] as $submitted) {
            $response = $this->deleteReviewed($path, $submitted);
            $response->assertStatus(409);
            $response->assertJSONFragment(['requires_review'=>true, 'success'=>false]);
            self::assertSame($rescheduled, $read());
        }
        $fresh = $this->reviewedRevision($path, 'visit-delete');
        $audits = fn() => $probe->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_type'=>'appointment', 'entity_id'=>$id, 'action'=>'delete'])->countAllResults();
        $fail = static function ($query) {
            if (preg_match('/^INSERT INTO activity_logs /i', str_replace(chr(96), '', (string) $query))) {
                throw new \RuntimeException('Synthetic audit failure');
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery', $fail);
        try {
            $this->deleteReviewed($path, $fresh)->assertStatus(422);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $fail);
        }
        self::assertSame($rescheduled, $read(), 'An audit failure must roll back removal');
        self::assertSame(0, $audits());
        $this->deleteReviewed($path, $fresh)->assertJSONFragment(['success'=>true]);
        self::assertNull($read());
        self::assertSame(1, $audits());
        $gone = $this->deleteReviewed($path, $fresh);
        $gone->assertStatus(404);
        $gone->assertJSONFragment(['requires_review'=>true, 'unavailable'=>true]);
        self::assertSame(1, $audits());
    }

    public function testAppointmentRemovalLostAcknowledgementRequiresReview(): void
    {
        $this->login();
        $id = $this->createAppointment();
        $revision = $this->reviewedRevision("/appointment/$id", 'visit-delete');
        $db = $this->db;
        $proxy = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $proxy->connID = $db->connID;
        $proxy->method('__get')->willReturnCallback(fn($name) => $db->$name);
        foreach (['transBegin','transStatus','transRollback','query','table','affectedRows','tableExists',
            'getDatabase','prefixTable','escapeIdentifiers'] as $method) {
            $proxy->method($method)->willReturnCallback(fn(...$args) => $db->$method(...$args));
        }
        $proxy->expects(self::once())->method('transCommit')->willReturnCallback(static function () use ($db) {
            self::assertTrue($db->transCommit());
            return false;
        });
        $controller = new Appointment();
        $request = service('request');
        $request->setHeader('X-Record-Revision', $revision);
        $request->setHeader('X-Requested-With', 'XMLHttpRequest');
        $controller->initController($request, service('response', null, false), service('logger'));
        $model = (new \ReflectionProperty($controller,'appointmentModel'))->getValue($controller);
        (new \ReflectionProperty($model,'db'))->setValue($model,$proxy);
        try {
            $reply = $controller->delete($id);
        } finally {
            $request->removeHeader('X-Record-Revision')->removeHeader('X-Requested-With');
        }
        self::assertSame(503, $reply->getStatusCode());
        $data = json_decode($reply->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($data['requires_review'] && $data['unconfirmed']);
        $probe = \Config\Database::connect('tests', false);
        self::assertNull($probe->table('appointments')->where(['id'=>$id, 'clinic_id'=>$this->clinic])->get()->getRowArray());
        self::assertSame(1, $probe->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_type'=>'appointment', 'entity_id'=>$id, 'action'=>'delete'])->countAllResults());
    }

    private function stageRevision(int $id, ?\DOMXPath $dom = null): string
    {
        $dom ??= $this->receptionPage("appointment/$id");
        $action = base_url("appointment/$id/transition");
        $forms = $dom->query("//form[@action='$action']");
        self::assertGreaterThan(0, $forms->length);
        $revision = null;
        foreach ($forms as $form) {
            $inputs = $dom->query("./input[@type='hidden' and @name='record_revision']", $form);
            self::assertCount(1, $inputs);
            $value = $inputs->item(0)->getAttribute('value');
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $value);
            $revision ??= $value;
            self::assertSame($revision, $value);
        }
        return $revision;
    }

    #[TestWith(['missing'])]
    #[TestWith(['time'])]
    #[TestWith(['doctor'])]
    #[TestWith(['patient'])]
    public function testStageRequiresTheReviewedBookingEvenWhenStatusIsUnchanged(string $change): void
    {
        $id = $this->createAppointment();
        $input = ['status' => 'confirmed', 'expected_status' => 'scheduled'];
        $revision = $this->stageRevision($id);
        $scope = ['clinic_id' => $this->clinic, 'id' => $id];
        $other = \Config\Database::connect('tests', false);
        $read = fn() => $other->table('appointments')->where($scope)->get()->getRowArray();
        if ($change !== 'missing') {
            $input['record_revision'] = $revision;
            if ($change === 'patient') {
                $other->table('patients')->insert(['clinic_id' => $this->clinic, 'patient_id' => 'P-' . bin2hex(random_bytes(6)),
                    'first_name' => 'Synthetic', 'last_name' => 'Patient', 'gender' => 'other',
                    'status' => 'active', 'created_by' => $this->actor]);
                $patient = (int) $other->insertID();
            }
            // Keep status, labels and timestamp unchanged, including for a same-name reassignment.
            $other->table('appointments')->where($scope)->update(match ($change) {
                'time' => ['appointment_time' => '11:30:00'],
                'doctor' => ['provider_user_id' => $this->providers[1]],
                'patient' => ['patient_id' => $patient],
            });
        }
        $before = $read();
        self::assertSame('scheduled', $before['status']);
        $denied = $this->postTransition($id, $input);
        $denied->assertStatus(409);
        $body = json_decode($denied->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($body['success']);
        self::assertSame('APPOINTMENT_REVIEW_CHANGED', $body['error']);
        self::assertSame('scheduled', $body['current_status']);
        self::assertTrue($body['requires_review']);
        self::assertSame([], $body['allowed_statuses']);
        self::assertArrayNotHasKey('record_revision', $body);
        self::assertSame($before, $read());
        self::assertSame([], $this->statusAudits($id));

        $fresh = $this->stageRevision($id);
        if ($change !== 'missing') self::assertNotSame($revision, $fresh);
        $saved = $this->postTransition($id, ['record_revision' => $fresh] + $input);
        $saved->assertStatus(200);
        self::assertSame('confirmed', $read()['status']);
        $next = json_decode($saved->getJSON(), true, 512, JSON_THROW_ON_ERROR)['record_revision'];
        self::assertSame($this->stageRevision($id), $next);
        self::assertCount(1, $this->statusAudits($id));
    }

    private function postTransition(int $appointmentId, array $data, ?array $sessionData = null)
    {
        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();
        $activeSession = $sessionData ?? session()->get();

        return $this->withSession($activeSession)
            ->withHeaders([
                'Cookie' => $config->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash,
                'X-Requested-With' => 'XMLHttpRequest',
            ])
            ->post('appointment/' . $appointmentId . '/transition', $data + [$config->tokenName => $hash]);
    }

    /**
     * Direct Model SQL test: verifies row locking (FOR UPDATE) and conditional update atomicity via AppointmentModel.
     * Connection 1 holds the exclusive lock via AppointmentModel::findForUpdateByClinic while Connection 2 attempts
     * findForUpdateByClinic with a short timeout; physical lock contention in InnoDB triggers error 1205.
     * Connection 1 then completes its conditional update via AppointmentModel::conditionalStatusUpdate and audit
     * write atomically.
     */
    public function testDirectModelSqlRowLockingAndContentionEvidence(): void
    {
        $appointmentId = $this->createAppointment('scheduled');

        // Connect two independent unshared connections using the validated 'tests' configuration
        $db1 = \Config\Database::connect('tests', false);
        $db2 = \Config\Database::connect('tests', false);

        $model1 = new AppointmentModel($db1);
        $model2 = new AppointmentModel($db2);

        // 1. Connection 1 begins transaction and acquires exclusive row lock via AppointmentModel
        $db1->transBegin();
        $res1 = $model1->findForUpdateByClinic((int) $this->clinic, $appointmentId);
        self::assertNotNull($res1);
        self::assertSame('scheduled', $res1['status']);

        // 2. Connection 2 sets a 1-second lock wait timeout and attempts FOR UPDATE on the same row via AppointmentModel.
        // Because Connection 1 holds the row lock, Connection 2 will experience real InnoDB lock contention and timeout.
        $db2->query("SET innodb_lock_wait_timeout = 1");
        $db2->transException(true);
        $db2->transBegin();

        $lockWaitTimeoutOccurred = false;
        try {
            $model2->findForUpdateByClinic((int) $this->clinic, $appointmentId);
        } catch (\Throwable $e) {
            $dbErr = $db2->error();
            $isDriver1205 = ($dbErr['code'] ?? 0) === 1205
                || (stripos($dbErr['message'] ?? '', '1205') !== false || stripos($dbErr['message'] ?? '', 'Lock wait timeout') !== false);
            $isWrapped1205 = str_contains($e->getMessage(), '1205')
                || stripos($e->getMessage(), 'Lock wait timeout') !== false;

            if ($isDriver1205 || $isWrapped1205) {
                $lockWaitTimeoutOccurred = true;
            }
        }
        self::assertTrue($lockWaitTimeoutOccurred, 'Connection 2 must experience real InnoDB lock wait timeout while Connection 1 holds FOR UPDATE lock via AppointmentModel');

        // Roll back Connection 2's failed transaction
        $db2->transRollback();

        // 3. Connection 1 updates status conditionally via AppointmentModel from 'scheduled' to 'arrived'
        $updated = $model1->conditionalStatusUpdate((int) $this->clinic, $appointmentId, 'scheduled', 'arrived');
        self::assertTrue($updated, 'Connection 1 conditionalStatusUpdate must succeed');

        // Insert audit log in Connection 1's transaction
        $now = date('Y-m-d H:i:s');
        $desc = "Appointment visit stage changed from scheduled to arrived";
        $db1->table('activity_logs')->insert([
            'user_id' => $this->actor,
            'action' => 'status',
            'entity_type' => 'appointment',
            'entity_id' => $appointmentId,
            'description' => $desc,
            'created_at' => $now,
        ]);

        // Commit Connection 1
        $db1->transCommit();

        // 4. Connection 2 now reads the row with FOR UPDATE in a new transaction via AppointmentModel
        $db2->transBegin();
        $res2 = $model2->findForUpdateByClinic((int) $this->clinic, $appointmentId);
        self::assertNotNull($res2);
        self::assertSame('arrived', $res2['status'], 'Connection 2 must see updated committed status via AppointmentModel');

        // Roll back Connection 2 read transaction
        $db2->transRollback();

        // Close unshared connections
        $db1->close();
        $db2->close();

        // Verify database state: status is 'arrived' and exactly 1 audit log exists
        $finalAppt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
        self::assertSame('arrived', $finalAppt['status']);

        $auditCount = $this->db->table('activity_logs')
            ->where('entity_type', 'appointment')
            ->where('entity_id', $appointmentId)
            ->where('action', 'status')
            ->countAllResults();
        self::assertSame(1, $auditCount, 'Exactly 1 audit log record must exist');
    }

    /**
     * Bounded multi-worker concurrency verification: simultaneous production-controller transition attempts.
     * Note: These workers invoke Appointment::transition directly in separate CLI processes under
     * isolated MariaDB transaction isolation; this verifies production-controller SQL concurrency and
     * transactional row-level conflict detection, NOT routed HTTP auth/CSRF filter execution.
     * (Separate routed HTTP cases through PhaseBFixture test routes, filters, RBAC, and CSRF).
     *
     * Two independent worker processes invoke transition with identical expected_status='scheduled'.
     * Exactly one worker must yield HTTP 200 and the other HTTP 409 Conflict with canonical allowed_statuses.
     */
    public function testTwoConcurrentWorkersYieldOne200AndOne409(): void
    {
        $appointmentId = $this->createAppointment('scheduled');

        $revision = $this->stageRevision($appointmentId);
        $repoRoot = dirname(__DIR__, 2);
        $workerDir = sys_get_temp_dir() . '/dental_concurrency_' . bin2hex(random_bytes(8));
        if (!mkdir($workerDir, 0700, true)) {
            throw new \RuntimeException('Failed to create private worker directory');
        }
        if (fileowner($workerDir) !== getmyuid() || is_link($workerDir)) {
            throw new \RuntimeException('Insecure worker directory detected');
        }
        chmod($workerDir, 0700);

        $writableDir = $workerDir . '/writable';
        mkdir($writableDir . '/cache', 0700, true);
        mkdir($writableDir . '/logs', 0700, true);
        mkdir($writableDir . '/session', 0700, true);

        $workerScript = $workerDir . '/worker.php';
        $scriptContent = <<<'PHP'
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repoRoot = $argv[1] ?? '';
$payloadPath = $argv[2] ?? '';

if ($repoRoot === '' || $payloadPath === '' || !file_exists($payloadPath)) {
    fwrite(STDERR, "Invalid worker invocation\n");
    exit(1);
}

if (fileowner($payloadPath) !== getmyuid() || is_link($payloadPath)) {
    fwrite(STDERR, "Insecure payload file\n");
    exit(1);
}

$payload = json_decode((string) file_get_contents($payloadPath), true, 512, JSON_THROW_ON_ERROR);
@unlink($payloadPath);

$appointmentId = (int) ($payload['appointment_id'] ?? 0);
$sessionData = (array) ($payload['session'] ?? []);
$readyFile = (string) ($payload['ready_file'] ?? '');
$barrierFile = (string) ($payload['barrier_file'] ?? '');
$resultFile = (string) ($payload['result_file'] ?? '');

if ($appointmentId <= 0 || empty($sessionData) || $readyFile === '' || $barrierFile === '' || $resultFile === '') {
    fwrite(STDERR, "Invalid payload contents\n");
    exit(1);
}

require_once $repoRoot . '/system/Test/bootstrap.php';
require_once $repoRoot . '/scripts/TestRunnerConnectionBootstrap.php';

session()->set($sessionData);

$_POST = [
    'status' => 'arrived',
    'expected_status' => 'scheduled',
    'record_revision' => $payload['record_revision'],
    'return_to' => 'dashboard',
];

$request = \Config\Services::request();
$request->setMethod('POST');
$request->setHeader('X-Requested-With', 'XMLHttpRequest');
$request->setGlobal('post', $_POST);

$response = \Config\Services::response();

$controller = new \App\Controllers\Appointment();
$controller->initController($request, $response, \Config\Services::logger());

// Signal worker ready
file_put_contents($readyFile, (string) getmypid());
chmod($readyFile, 0600);

// Wait for synchronization barrier (bounded 5.0s timeout)
$waitStart = microtime(true);
while (!file_exists($barrierFile)) {
    if ((microtime(true) - $waitStart) > 5.0) {
        fwrite(STDERR, "Worker timeout waiting for barrier\n");
        exit(2);
    }
    usleep(200);
}

try {
    $res = $controller->transition($appointmentId);
    $statusCode = $res->getStatusCode();
    $body = json_decode((string) $res->getBody(), true);
    file_put_contents($resultFile, json_encode([
        'status_code' => $statusCode,
        'body' => $body,
        'pid' => getmypid(),
    ], JSON_THROW_ON_ERROR));
    chmod($resultFile, 0600);
} catch (\Throwable $e) {
    file_put_contents($resultFile, json_encode([
        'status_code' => 500,
        'error' => $e->getMessage(),
        'pid' => getmypid(),
    ], JSON_THROW_ON_ERROR));
    chmod($resultFile, 0600);
}
exit(0);
PHP;

        file_put_contents($workerScript, $scriptContent);
        chmod($workerScript, 0700);

        $readyFile1 = $workerDir . '/worker1.ready';
        $readyFile2 = $workerDir . '/worker2.ready';
        $barrierFile = $workerDir . '/barrier.flag';
        $resultFile1 = $workerDir . '/result1.json';
        $resultFile2 = $workerDir . '/result2.json';
        $payloadFile1 = $workerDir . '/payload1.json';
        $payloadFile2 = $workerDir . '/payload2.json';

        $sessionData = session()->get();
        file_put_contents($payloadFile1, json_encode([
            'appointment_id' => $appointmentId,
            'record_revision' => $revision,
            'session' => $sessionData,
            'ready_file' => $readyFile1,
            'barrier_file' => $barrierFile,
            'result_file' => $resultFile1,
        ], JSON_THROW_ON_ERROR));
        chmod($payloadFile1, 0600);

        file_put_contents($payloadFile2, json_encode([
            'appointment_id' => $appointmentId,
            'record_revision' => $revision,
            'session' => $sessionData,
            'ready_file' => $readyFile2,
            'barrier_file' => $barrierFile,
            'result_file' => $resultFile2,
        ], JSON_THROW_ON_ERROR));
        chmod($payloadFile2, 0600);

        $testsConfig = (new \Config\Database())->tests;
        $connectionKeys = ['hostname','port','database','username','password','DBDriver','DBPrefix'];
        $connectionPayload = json_encode(array_intersect_key($testsConfig, array_flip($connectionKeys)), JSON_THROW_ON_ERROR);

        $childEnv = array_merge(getenv(), [
            'WRITEPATH' => $writableDir . DIRECTORY_SEPARATOR,
            'DENTA_VERIFIED_TEST_CONNECTION' => $connectionPayload,
        ]);

        $cmd1 = [PHP_BINARY, $workerScript, $repoRoot, $payloadFile1];
        $cmd2 = [PHP_BINARY, $workerScript, $repoRoot, $payloadFile2];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc1 = null;
        $proc2 = null;
        $pipes1 = [];
        $pipes2 = [];

        try {
            $proc1 = proc_open($cmd1, $descriptors, $pipes1, $repoRoot, $childEnv);
            $proc2 = proc_open($cmd2, $descriptors, $pipes2, $repoRoot, $childEnv);

            self::assertIsResource($proc1, 'Failed to launch worker 1');
            self::assertIsResource($proc2, 'Failed to launch worker 2');

            // Wait for checked two-worker ready acknowledgments with bounded timeout
            $readyStart = microtime(true);
            $bothReady = false;
            while ((microtime(true) - $readyStart) < 5.0) {
                if (file_exists($readyFile1) && file_exists($readyFile2)) {
                    $bothReady = true;
                    break;
                }
                usleep(1000); // 1ms
            }
            self::assertTrue($bothReady, 'Both concurrency workers must acknowledge ready within 5.0s timeout');

            // Release barrier simultaneously
            touch($barrierFile);

            // Drain stdout and stderr concurrently without blocking
            stream_set_blocking($pipes1[1], false);
            stream_set_blocking($pipes1[2], false);
            stream_set_blocking($pipes2[1], false);
            stream_set_blocking($pipes2[2], false);

            $stdout1 = '';
            $stderr1 = '';
            $stdout2 = '';
            $stderr2 = '';

            $drainStart = microtime(true);
            while ((microtime(true) - $drainStart) < 10.0) {
                $allClosed = true;
                foreach ([$pipes1[1], $pipes1[2], $pipes2[1], $pipes2[2]] as $pipe) {
                    if (is_resource($pipe) && !feof($pipe)) {
                        $allClosed = false;
                        break;
                    }
                }
                if ($allClosed) {
                    break;
                }

                $read = array_values(array_filter([$pipes1[1], $pipes1[2], $pipes2[1], $pipes2[2]], static fn($p) => is_resource($p) && !feof($p)));
                if (empty($read)) {
                    break;
                }
                $write = null;
                $except = null;
                $numChanged = @stream_select($read, $write, $except, 0, 50000);
                if ($numChanged > 0) {
                    foreach ($read as $r) {
                        $chunk = fread($r, 8192);
                        if ($chunk !== false && $chunk !== '') {
                            if ($r === $pipes1[1]) $stdout1 .= $chunk;
                            elseif ($r === $pipes1[2]) $stderr1 .= $chunk;
                            elseif ($r === $pipes2[1]) $stdout2 .= $chunk;
                            elseif ($r === $pipes2[2]) $stderr2 .= $chunk;
                        }
                    }
                }
            }

            // Close all pipes before calling proc_close
            foreach ([$pipes1, $pipes2] as $pipeSet) {
                foreach ($pipeSet as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
            }

            $exitCode1 = proc_close($proc1);
            $proc1 = null;
            $exitCode2 = proc_close($proc2);
            $proc2 = null;

            self::assertSame(0, $exitCode1, 'Worker 1 must exit with code 0. Stderr: ' . $stderr1);
            self::assertSame(0, $exitCode2, 'Worker 2 must exit with code 0. Stderr: ' . $stderr2);

            self::assertFileExists($resultFile1, 'Result file 1 missing');
            self::assertFileExists($resultFile2, 'Result file 2 missing');

            $out1 = json_decode((string) file_get_contents($resultFile1), true, 512, JSON_THROW_ON_ERROR);
            $out2 = json_decode((string) file_get_contents($resultFile2), true, 512, JSON_THROW_ON_ERROR);

            $statusCodes = [$out1['status_code'], $out2['status_code']];
            sort($statusCodes);

            self::assertSame([200, 409], $statusCodes, 'Concurrent execution must yield exactly one 200 and one 409');

            $conflictResponse = ($out1['status_code'] === 409) ? $out1['body'] : $out2['body'];
            self::assertSame('CONFLICT', $conflictResponse['error']);
            self::assertSame('arrived', $conflictResponse['current_status']);
            self::assertSame(['ready', 'in_chair', 'cancelled'], $conflictResponse['allowed_statuses'], 'Allowed statuses from arrived must match canonical stage transitions');

            // Verify DB final state and single audit log
            $finalAppt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
            self::assertSame('arrived', $finalAppt['status']);

            $auditCount = $this->db->table('activity_logs')
                ->where('entity_type', 'appointment')
                ->where('entity_id', $appointmentId)
                ->where('action', 'status')
                ->countAllResults();
            self::assertSame(1, $auditCount, 'Exactly 1 audit log must be committed across both workers');
        } finally {
            if (is_resource($proc1)) {
                proc_terminate($proc1, 9);
                proc_close($proc1);
            }
            if (is_resource($proc2)) {
                proc_terminate($proc2, 9);
                proc_close($proc2);
            }
            if (is_dir($workerDir)) {
                $it = new \RecursiveDirectoryIterator($workerDir, \FilesystemIterator::SKIP_DOTS);
                $files = new \RecursiveIteratorIterator($it, \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($files as $file) {
                    if ($file->isDir()) {
                        @rmdir($file->getRealPath());
                    } else {
                        @unlink($file->getRealPath());
                    }
                }
                @rmdir($workerDir);
            }
        }
    }

    /**
     * JS-disabled fallback: standard non-AJAX POST returns HTTP 302 redirect to return_to dashboard.
     */
    public function testNonAjaxTransitionRedirectsToDashboard(): void
    {
        $appointmentId = $this->createAppointment('scheduled');
        $revision = $this->stageRevision($appointmentId);

        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();

        $res = $this->withSession(session()->get())
            ->withHeaders([
                'Cookie' => $config->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash,
            ])
            ->post('appointment/' . $appointmentId . '/transition', [
                'status' => 'arrived',
                'record_revision' => $revision,
                'expected_status' => 'scheduled',
                'return_to' => 'dashboard',
                $config->tokenName => $hash,
            ]);

        $res->assertStatus(302);
        $res->assertRedirectTo(base_url('dashboard'));

        $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
        self::assertSame('arrived', $appt['status']);

        $auditCount = $this->db->table('activity_logs')
            ->where('entity_type', 'appointment')
            ->where('entity_id', $appointmentId)
            ->where('action', 'status')
            ->countAllResults();
        self::assertSame(1, $auditCount);
    }

    /**
     * Independent session replay test:
     * After status has transitioned to 'arrived', a subsequent/replay request with expected_status='scheduled'
     * returns HTTP 409 Conflict without writing duplicate audit records.
     */
    public function testIndependentSessionReplayReturns409(): void
    {
        $appointmentId = $this->createAppointment('scheduled');
        $revision = $this->stageRevision($appointmentId);

        // First transition -> 200
        $res1 = $this->postTransition($appointmentId, [
            'status' => 'arrived',
            'record_revision' => $revision,
            'expected_status' => 'scheduled',
            'return_to' => 'dashboard',
        ]);
        $res1->assertStatus(200);
        $res1->assertJSONFragment(['success' => true, 'status' => 'arrived']);
        $next = json_decode($res1->getJSON(), true, 512, JSON_THROW_ON_ERROR)['record_revision'];
        self::assertNotSame($revision, $next);

        // Replay request from an independent session with stale expected_status -> 409
        $independentSession = [
            'user_id' => $this->actor,
            'identity' => $this->email,
            'active_clinic_id' => $this->clinic,
            'global_mode' => false,
            'ui_locale' => 'en',
            'is_impersonating' => false,
        ];
        $res2 = $this->postTransition($appointmentId, [
            'status' => 'arrived',
            'record_revision' => $revision,
            'expected_status' => 'scheduled',
            'return_to' => 'dashboard',
        ], $independentSession);

        $res2->assertStatus(409);
        self::assertSame($next, json_decode($res2->getJSON(), true, 512, JSON_THROW_ON_ERROR)['record_revision']);
        $res2->assertJSONFragment([
            'success' => false,
            'error' => 'CONFLICT',
            'current_status' => 'arrived',
        ]);

        $auditCount = $this->db->table('activity_logs')
            ->where('entity_type', 'appointment')
            ->where('entity_id', $appointmentId)
            ->where('action', 'status')
            ->countAllResults();
        self::assertSame(1, $auditCount, 'Replay must not create duplicate audit record');
    }

    /**
     * Invalid transition: scheduled directly to ready (skipping arrived) returns HTTP 422.
     */
    public function testInvalidTransitionReturns422(): void
    {
        $appointmentId = $this->createAppointment('scheduled');
        $revision = $this->stageRevision($appointmentId);

        $res = $this->postTransition($appointmentId, [
            'status' => 'ready',
            'record_revision' => $revision,
            'expected_status' => 'scheduled',
            'return_to' => 'dashboard',
        ]);

        $res->assertStatus(422);
        $res->assertJSONFragment([
            'success' => false,
            'message' => 'This visit stage change is not allowed.',
            'current_status' => 'scheduled',
        ]);

        $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
        self::assertSame('scheduled', $appt['status']);

        $auditCount = $this->db->table('activity_logs')
            ->where('entity_type', 'appointment')
            ->where('entity_id', $appointmentId)
            ->countAllResults();
        self::assertSame(0, $auditCount, 'Invalid transition must write 0 audit logs');
    }

    /**
     * Missing tenant context:
     * - Direct controller call without active clinic returns 403 TENANT_CONTEXT_REQUIRED.
     * - Routed HTTP call without active clinic returns 422 tenant_context_missing via filter.
     * Both fail-closed without writing any records.
     */
    public function testTenantMissingContextReturnsDenial(): void
    {
        $appointmentId = $this->createAppointment('scheduled');

        // 1. Direct controller method verification: returns 403 TENANT_CONTEXT_REQUIRED
        session()->remove('active_clinic_id');
        $req = \Config\Services::request();
        $req->setMethod('POST');
        $req->setHeader('X-Requested-With', 'XMLHttpRequest');
        $req->setGlobal('post', ['status' => 'arrived', 'expected_status' => 'scheduled']);
        $resp = \Config\Services::response();

        $controller = new Appointment();
        $controller->initController($req, $resp, \Config\Services::logger());
        $directRes = $controller->transition($appointmentId);
        self::assertSame(403, $directRes->getStatusCode());
        $body = json_decode((string) $directRes->getBody(), true);
        self::assertSame('TENANT_CONTEXT_REQUIRED', $body['error'] ?? null);

        // 2. Routed HTTP verification: filter rejects with 422
        $security = service('security');
        $config = config('Security');
        $hash = $security->getHash();
        $res = $this->withSession(session()->get())
            ->withHeaders([
                'Cookie' => $config->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash,
                'X-Requested-With' => 'XMLHttpRequest',
            ])
            ->post('appointment/' . $appointmentId . '/transition', [
                'status' => 'arrived',
                'expected_status' => 'scheduled',
                $config->tokenName => $hash,
            ]);
        self::assertSame(422, $res->response()->getStatusCode());

        $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
        self::assertSame('scheduled', $appt['status']);
    }

    /**
     * Foreign appointment: appointment in another clinic returns HTTP 404.
     */
    public function testForeignAppointmentReturns404(): void
    {
        $foreignId = $this->createAppointment('scheduled', $this->otherClinic);

        $res = $this->postTransition($foreignId, [
            'status' => 'arrived',
            'expected_status' => 'scheduled',
        ]);

        $res->assertStatus(404);
        $res->assertJSONFragment(['message' => 'Appointment not found']);

        $foreignAppt = $this->db->table('appointments')->where('id', $foreignId)->get()->getRowArray();
        self::assertSame('scheduled', $foreignAppt['status']);
    }

    /**
     * Malformed target or expected arrays return HTTP 422 without writing.
     */
    public function testMalformedTargetAndExpectedArraysReturn422(): void
    {
        $appointmentId = $this->createAppointment('scheduled');

        // Array target status
        $res1 = $this->postTransition($appointmentId, [
            'status' => ['arrived'],
            'expected_status' => 'scheduled',
        ]);
        $res1->assertStatus(422);

        // Array expected status
        $res2 = $this->postTransition($appointmentId, [
            'status' => 'arrived',
            'expected_status' => ['scheduled'],
        ]);
        $res2->assertStatus(422);

        $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
        self::assertSame('scheduled', $appt['status']);
    }

    /**
     * Valid legacy caller: omitting expected_status succeeds with HTTP 200 and audit write.
     */
    public function testValidLegacyCallerWithoutExpectedStatus(): void
    {
        $appointmentId = $this->createAppointment('scheduled');
        $revision = $this->stageRevision($appointmentId);

        $res = $this->postTransition($appointmentId, [
            'status' => 'arrived',
            'record_revision' => $revision,
            'return_to' => 'dashboard',
        ]);

        $res->assertStatus(200);
        $res->assertJSONFragment(['success' => true, 'status' => 'arrived']);

        $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
        self::assertSame('arrived', $appt['status']);

        $auditCount = $this->db->table('activity_logs')
            ->where('entity_type', 'appointment')
            ->where('entity_id', $appointmentId)
            ->where('action', 'status')
            ->countAllResults();
        self::assertSame(1, $auditCount);
    }

    /**
     * CSRF rejection and no-write: missing or invalid CSRF token rejected with SecurityException, 0 writes.
     */
    public function testCsrfRejectionAndNoWrite(): void
    {
        $appointmentId = $this->createAppointment('scheduled');

        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        try {
            $this->withSession(session()->get())
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->post('appointment/' . $appointmentId . '/transition', [
                    'status' => 'arrived',
                    'expected_status' => 'scheduled',
                    'csrf_test_name' => 'invalid-token-123',
                ]);
        } finally {
            $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
            self::assertSame('scheduled', $appt['status']);

            $auditCount = $this->db->table('activity_logs')
                ->where('entity_type', 'appointment')
                ->where('entity_id', $appointmentId)
                ->countAllResults();
            self::assertSame(0, $auditCount);
        }
    }

    /** The fixture operator can manage visits but cannot open examinations or see Finance. */
    private function reopenVisit(int $id, string $locale, string $stage, ?string $next, bool $review = false): \DOMXPath
    {
        $this->login($locale);
        $page = $this->get("appointment/$id");
        $page->assertOK();
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        $dom = new \DOMXPath($doc);
        self::assertSame($locale, $dom->evaluate('string(/html/@lang)'));
        self::assertSame('Synthetic Patient', $dom->evaluate('normalize-space(//header[@class="record-heading"]/div/h1)'));
        self::assertCount(0, $dom->query('//a[contains(@href,"examination/create") or contains(@href,"tab=finances")]'));
        self::assertCount(0, $dom->query('//dl[@class="record-money-summary"]'));
        self::assertStringNotContainsString(lang('UI.checkoutIssueBalanceDue', [], $locale), $doc->textContent);

        $action = base_url("appointment/$id/transition");
        $forms = "//form[@action='$action']";
        if ($next === null) {
            self::assertCount(0, $dom->query($forms));
            self::assertStringContainsString(lang('UI.appointmentStageCompleted', [], $locale),
                $dom->evaluate('string(//header[@class="record-heading"]/div/p)'));
            self::assertStringContainsString(lang('UI.appointmentVisitClosed', [], $locale), $doc->textContent);
        } else {
            $form = $forms . "[.//input[@name='status' and @value='$next']]";
            self::assertCount(1, $dom->query($form));
            // Even a test that chooses a missed-visit outcome should see Arrival as the direct next step.
            $exception = in_array($next, ['cancelled', 'no_show'], true);
            $routine = $exception ? 'arrived' : $next;
            $primary = $forms . "[input[@name='status' and @value='$routine'] and not(ancestor::details)]";
            self::assertCount(1, $dom->query("{$primary}/button[contains(@class, 'primary')]"));
            if ($exception) {
                self::assertCount(1, $dom->query("{$form}[ancestor::details]/button[contains(@class, 'destructive')]"));
            }
            self::assertCount(0, $dom->query("{$forms}//input[@name='status' and @value='ready']"));
            if ($stage === 'in_chair' && !$review) {
                self::assertCount(0, $dom->query("{$forms}//input[@name='status' and @value='checkout']"));
            }
            self::assertCount(0, $dom->query("{$forms}[ancestor::details]//*[@required]"));
            self::assertSame($stage, $dom->evaluate("string($form//input[@name='expected_status']/@value)"));
            self::assertSame("appointment/$id", $dom->evaluate("string($form//input[@name='return_to']/@value)"));
            self::assertCount($review ? 1 : 0, $dom->query("$form//input[@name='checkout_override' and @required]"));
            self::assertCount($review ? 1 : 0, $dom->query("$form//textarea[@name='checkout_override_reason' and @required]"));
        }
        return $dom;
    }

    private function statusAudits(int $id): array
    {
        return $this->db->table('activity_logs')->where([
            'clinic_id' => $this->clinic, 'entity_type' => 'appointment', 'entity_id' => $id, 'action' => 'status',
        ])->orderBy('id')->get()->getResultArray();
    }

    private function prepareReception(string $locale): int
    {
        \CodeIgniter\I18n\Time::setTestNow(self::VISIT_DAY . ' 10:45:00', 'Asia/Hebron');
        $this->login($locale);
        $this->db->table('clinic_rooms')->insert(['clinic_id' => $this->clinic, 'name' => 'Room A', 'is_active' => 1]);
        return (int) $this->db->insertID();
    }

    private function receptionPage(string $path): \DOMXPath
    {
        $page = $this->withSession()->withHeaders([])->get($path);
        $page->assertStatus(200);
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        $dom = new \DOMXPath($doc);
        self::assertSame(session('ui_locale'), $dom->evaluate('string(/html/@lang)'));
        return $dom;
    }

    private function availableTimes(int $room): array
    {
        $slots = $this->withSession()->withHeaders([])->get('appointment/available-time-slots?' . http_build_query([
            'date' => self::VISIT_DAY, 'duration' => 30, 'provider_user_id' => $this->providers[0], 'room_id' => $room,
        ]));
        $slots->assertStatus(200);
        return array_column(json_decode($slots->getJSON(), true, 512, JSON_THROW_ON_ERROR), 'value');
    }

    private function bookFromPatientLink(string $href, string $returnTo, int $room, string $time, ?int $sourceId = null): void
    {
        self::assertStringStartsWith(base_url('appointment/create') . '?', $href);
        $dom = $this->receptionPage('appointment/create?' . parse_url($href, PHP_URL_QUERY));
        $form = '//form[@method="post" and @action="' . base_url('appointment/store') . '"]';
        $fields = [];
        foreach ($dom->query("$form//*[@name and not(@disabled)]") as $node) {
            $fields[$node->getAttribute('name')] = match ($node->tagName) {
                'select' => $dom->evaluate('string(option[@selected]/@value)', $node),
                'textarea' => $node->textContent,
                default => $node->getAttribute('value'),
            };
        }
        self::assertNotEmpty($fields[csrf_token()]);
        if ($sourceId !== null) {
            foreach (['patient_id', 'rebook_from', 'rebook_revision'] as $key) {
                self::assertCount(1, $dom->query("$form//input[@type='hidden' and @name='$key' and not(@disabled)]"));
            }
            self::assertSame((string) $sourceId, $fields['rebook_from']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $fields['rebook_revision']);
            self::assertCount(0, $dom->query("$form//select[@name='patient_id']"));
        } else {
            self::assertArrayNotHasKey('rebook_from', $fields);
            self::assertArrayNotHasKey('rebook_revision', $fields);
        }
        self::assertSame([(string) $this->patient, $returnTo, self::VISIT_DAY, '30', $sourceId ? (string) $room : ''],
            [$fields['patient_id'], $fields['return_to'], $fields['appointment_date'], $fields['duration'], $fields['room_id']]);
        foreach (['provider_user_id' => $this->providers[0], 'appointment_type' => 'consultation', 'room_id'=>$room] as $key => $choice) {
            $fields[$key] = $dom->evaluate("string($form//select[@name='$key' and not(@disabled)]/option[@value='$choice']/@value)");
            self::assertSame((string) $choice, $fields[$key]);
        }
        self::assertArrayHasKey('appointment_time', $fields);
        $config = json_decode($dom->evaluate("string($form//script[@id='booking-config'])"), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(base_url('appointment/available-time-slots'), $config['url']);
        self::assertSame($sourceId !== null, $config['requiresUpcoming']);
        self::assertContains($time, $this->availableTimes($room));
        $fields['appointment_time'] = $time;

        $submit = function (array $headers) use ($fields) {
            $hash = csrf_hash();
            return $this->withSession()->withHeaders($headers + ['Cookie' => config('Security')->cookieName . '=' . $hash,
                'X-CSRF-TOKEN' => $hash])->post('appointment/store', [csrf_token() => $hash] + $fields);
        };
        $submit([])->assertRedirectTo(base_url($returnTo));
        $duplicate = $submit(['X-Requested-With' => 'XMLHttpRequest']);
        if ($sourceId !== null) {
            $duplicate->assertStatus(409);
            $duplicate->assertJSONFragment([
                'success' => false, 'code' => 'REBOOK_ALREADY_BOOKED',
                'replacement_id' => (int) $this->receptionVisits()[1]['id'],
            ]);
        } else {
            $duplicate->assertStatus(422);
            $duplicate->assertJSONFragment(['success' => false, 'code' => 'SLOT_UNAVAILABLE']);
        }
        self::assertNotContains($time, $this->availableTimes($room));
    }

    private function receptionVisits(): array
    {
        return $this->db->table('appointments')->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
    }

    private function assertBookingWithoutEncounter(array $visit, int $room, string $time): void
    {
        self::assertSame([$this->patient, $this->actor, $this->providers[0], $room, 'Room A', self::VISIT_DAY, $time, 30, 'scheduled'],
            [(int) $visit['patient_id'], (int) $visit['created_by'], (int) $visit['provider_user_id'], (int) $visit['room_id'],
                $visit['room_name_snapshot'], $visit['appointment_date'], $visit['appointment_time'], (int) $visit['duration'], $visit['status']]);
        self::assertSame(1, $this->db->table('patients')->where('clinic_id', $this->clinic)->countAllResults());
        self::assertSame(0, $this->db->table('examinations')->where('appointment_id', $visit['id'])->countAllResults());
        foreach (['treatments', 'clinical_charge_lines', 'finances', 'finance_payments'] as $table) {
            self::assertSame(0, $this->db->table($table)->where('clinic_id', $this->clinic)->countAllResults(), $table);
        }
    }

    #[TestWith(['en', 'cancelled'])]
    #[TestWith(['ar', 'cancelled'])]
    #[TestWith(['en', 'no_show'])]
    #[TestWith(['ar', 'no_show'])]
    public function testMissedVisitRecoveryRebooksSamePatientOnce(string $locale, string $stage): void
    {
        $room = $this->prepareReception($locale);
        $id = $this->createAppointment();
        $this->db->table('appointments')->where(['clinic_id' => $this->clinic, 'id' => $id])->update([
            'appointment_date' => self::VISIT_DAY, 'chair_name' => 'Duplicate Doctor', 'room_id' => $room, 'room_name_snapshot' => 'Room A',
        ]);
        $original = $this->receptionVisits()[0];
        self::assertNotContains('10:00', $this->availableTimes($room));
        $visit = $this->reopenVisit($id, $locale, 'scheduled', $stage);
        $form = "//form[.//input[@name='status' and @value='$stage']]";
        $change = [];
        foreach (['status', 'expected_status', 'record_revision', 'return_to'] as $key) {
            $change[$key] = $visit->evaluate("string($form//input[@name='$key']/@value)");
        }
        $saved = $this->postTransition($id, $change);
        $saved->assertStatus(200);
        $saved->assertJSONFragment(['success' => true, 'current_status' => $stage]);
        $stale = $this->postTransition($id, $change);
        $stale->assertStatus(409);
        $stale->assertJSONFragment(['error' => 'CONFLICT', 'current_status' => $stage]);
        self::assertContains('10:00', $this->availableTimes($room));

        $desk = $this->receptionPage('appointments');
        $queue = $desk->evaluate('string(//nav[@class="visit-views"]/a[contains(@href,"status=recent_missed")]/@href)');
        self::assertStringStartsWith(base_url('appointments') . '?', $queue);
        $path = 'appointments?' . parse_url($queue, PHP_URL_QUERY);
        $list = $this->receptionPage($path);
        $row = "//tr[.//*[@id='visit-patient-$id']]";
        self::assertSame('Synthetic Patient', $list->evaluate("normalize-space($row//*[@id='visit-patient-$id'])"));
        self::assertSame(lang($stage === 'cancelled' ? 'UI.appointmentStageCancelled' : 'UI.appointmentStageNoShow', [], $locale),
            $list->evaluate("normalize-space($row//*[@id='visit-stage-$id'])"));
        self::assertCount(0, $list->query("$row//*[@id='visit-next-$id']"));
        $link = "$row//a[contains(@class,'visit-rebook')]";
        self::assertCount(1, $list->query($link));
        self::assertStringContainsString(lang('AppointmentRebooking.title', [], $locale), $list->evaluate("string($link)"));
        $href = $list->evaluate("string($link/@href)");
        parse_str(parse_url($href, PHP_URL_QUERY), $query);
        self::assertSame(['rebook_from' => (string) $id, 'return_to' => $path], $query);
        $this->bookFromPatientLink($href, $path, $room, '11:30', $id);
        $returned = $this->receptionPage($path);
        self::assertStringContainsString(lang('Studio.bookAnother', [], $locale), $returned->evaluate("string($link)"));
        parse_str(parse_url($returned->evaluate("string($link/@href)"), PHP_URL_QUERY), $another);
        self::assertSame(['patient_id' => (string) $this->patient, 'return_to' => $path], $another);
        self::assertSame(formatDate(self::VISIT_DAY) . ' · ' . formatTime('11:30:00'),
            $returned->evaluate("string($row//*[@id='visit-next-$id']/bdi)"));

        $visits = $this->receptionVisits();
        self::assertCount(2, $visits);
        self::assertSame(array_replace($original, ['status' => $stage, 'updated_at' => $visits[0]['updated_at']]), $visits[0]);
        self::assertNotSame($original['appointment_id'], $visits[1]['appointment_id']);
        $replacement = 'appointment/' . $visits[1]['id'];
        $this->withSession()->withHeaders([])->get('appointment/create?' . parse_url($href, PHP_URL_QUERY))
            ->assertRedirectTo(base_url($replacement . '?' . http_build_query(['return_to' => $path])));
        $detail = $this->receptionPage("appointment/$id");
        $review = "//a[@aria-describedby='replacement-visit']";
        self::assertCount(0, $detail->query("//a[contains(@href,'rebook_from=')]"));
        self::assertSame(lang('AppointmentRebooking.review', [], $locale), $detail->evaluate("normalize-space($review)"));
        self::assertSame(base_url($replacement . '?' . http_build_query(['return_to' => "appointment/$id"])),
            $detail->evaluate("string($review/@href)"));
        $audit = $this->statusAudits($id);
        self::assertSame(["Appointment visit stage changed from scheduled to $stage"], array_column($audit, 'description'));
        self::assertSame($this->actor, (int) $audit[0]['user_id']);
        $this->assertBookingWithoutEncounter($visits[1], $room, '11:30:00');
    }

    #[TestWith(['en', 'directory'])]
    #[TestWith(['ar', 'directory'])]
    #[TestWith(['en', 'intake'])]
    #[TestWith(['ar', 'intake'])]
    #[TestWith(['en', 'revoked'])]
    #[TestWith(['ar', 'freshSession'])]
    #[TestWith(['en', 'differentActor'])]
    #[TestWith(['ar', 'differentVisit'])]
    #[TestWith(['en', 'expired'])]
    public function testBookingIntakeSelection(string $locale, string $scenario): void
    {
        $room = $this->prepareReception($locale);
        $this->db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{"patients_active_max":10}']);
        $permission = fn(string $module, string $action) => $this->db->table('permissions')
            ->where(compact('module', 'action'))->get()->getRow('id');
        $create = $permission('patients', 'create');
        $temporary = !$create;
        try {
            if ($temporary) {
                self::assertTrue($this->db->table('permissions')->insert([
                    'module'=>'patients', 'action'=>'create', 'name'=>'Create patients',
                ]));
                $create = $this->db->insertID();
            }
            $grant = ['role_id'=>$this->role, 'permission_id'=>$create];
            self::assertTrue($this->db->table('role_permissions')->insert($grant + ['granted'=>1]));
            if ($scenario !== 'directory') {
                $this->db->table('role_permissions')->where([
                    'role_id'=>$this->role, 'permission_id'=>$permission('patients', 'view'),
                ])->delete();
                self::assertSame(1, $this->db->affectedRows());
            }
            // The fixture already contains a different patient created by this same actor.
            $scope = ['clinic_id'=>$this->clinic];
            $this->db->table('patients')->where($scope + ['id'=>$this->patient])->update([
                'first_name'=>'OtherIntake', 'phone'=>'0598001234',
            ]);
            $hash = csrf_hash();
            $save = $this->withSession()->withHeaders([
                'Cookie'=>config('Security')->cookieName . '=' . $hash, 'X-CSRF-TOKEN'=>$hash,
            ])->post('patient/store', [
                csrf_token()=>$hash, 'rendered_context'=>\App\Libraries\StudioContext::marker(),
                'first_name'=>'CurrentIntake', 'last_name'=>'Example', 'phone'=>'0598001235',
                'date_of_birth'=>'1988-10-20', 'gender'=>'female', 'post_submit_action'=>'save_and_book',
            ]);
            $save->assertStatus(302);
            $url = (string) $save->getRedirectUrl();
            self::assertStringStartsWith(base_url('appointment/create') . '?', $url);
            $path = 'appointment/create?' . parse_url($url, PHP_URL_QUERY);
            $new = (int) $this->db->table('patients')->where($scope + ['first_name'=>'CurrentIntake'])->get()->getRow('id');
            self::assertGreaterThan(0, $new);
            self::assertSame(2, $this->db->table('patients')->where($scope)->countAllResults());
            $selected = 'string(//select[@name="patient_id"]/option[@selected]/@value)';
            $unrelated = "appointment/create?patient_id=$this->patient&return_to=dashboard";
            if ($scenario === 'directory' || $scenario === 'intake') {
                $page = $this->receptionPage($path);
                self::assertSame((string) $new, $page->evaluate($selected));
                self::assertCount($scenario === 'directory' ? 1 : 0, $page->query('//select[@data-studio-patient-picker]'));
                if ($scenario === 'intake') {
                    self::assertStringNotContainsString('0598001235', $page->document->textContent);
                }
            }
            if ($scenario === 'directory') {
                self::assertSame((string) $this->patient, $this->receptionPage($unrelated)->evaluate($selected));
                return;
            }
            if ($scenario === 'revoked') {
                $this->db->table('role_permissions')->where($grant)->delete();
                self::assertSame(1, $this->db->affectedRows());
            } elseif ($scenario === 'differentActor') {
                $operator = $this->newUser('Second');
                $this->membership($operator, $this->clinic, $this->role);
                $email = $this->db->table('users')->where('id', $operator)->get()->getRow('email');
                session()->remove(['active_clinic_membership_id', 'active_clinic_role_id', 'user_permissions']);
                session()->set(['user_id'=>$operator, 'identity'=>$email]);
            } elseif ($scenario === 'freshSession') {
                $_SESSION = [];
                $this->login($locale);
            } elseif ($scenario === 'differentVisit') {
                session()->set('clinic_visit_id', 'other-visit');
            } elseif ($scenario === 'expired') {
                session()->removeTempdata('booking_registered_' . $new);
            }
            // Losing the intake handoff must leave appointment creation itself available.
            $this->receptionPage('appointment/create');
            $other = $scenario === 'intake';
            try {
                $response = $this->withSession()->withHeaders([])->get($other ? $unrelated : $path);
                $status = $response->response()->getStatusCode();
                self::assertContains($status, [200, 403, 404]);
                $body = (string) $response->getBody();
                self::assertFalse(str_contains($body, $other ? 'OtherIntake' : 'CurrentIntake'), 'Unapproved patient name rendered');
                self::assertFalse(str_contains($body, $other ? '0598001234' : '0598001235'), 'Unapproved patient phone rendered');
                if ($status === 200) {
                    $doc = new \DOMDocument();
                    self::assertTrue($doc->loadHTML($body, LIBXML_NONET | LIBXML_NOERROR));
                    $dom = new \DOMXPath($doc);
                    self::assertSame('', $dom->evaluate($selected));
                    self::assertSame('', $dom->evaluate('string(//input[@name="patient_id"]/@value)'));
                }
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
            $submit = function (int $id, array $origin = []) use ($room) {
                $hash = csrf_hash();
                return $this->withSession()->withHeaders([
                    'Cookie'=>config('Security')->cookieName . '=' . $hash, 'X-CSRF-TOKEN'=>$hash,
                ])->post('appointment/store', $origin + [
                    csrf_token()=>$hash, 'rendered_context'=>\App\Libraries\StudioContext::marker(),
                    'patient_id'=>(string) $id, 'provider_user_id'=>(string) $this->providers[0], 'room_id'=>(string) $room,
                    'appointment_date'=>self::VISIT_DAY, 'appointment_time'=>'11:30', 'duration'=>'30',
                    'appointment_type'=>'consultation', 'return_to'=>'dashboard',
                ]);
            };
            try {
                $submit($other ? $this->patient : $new)->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
            self::assertSame([], $this->receptionVisits());
            if ($other) {
                $submit($new)->assertRedirectTo(base_url('dashboard'));
                $visits = $this->receptionVisits();
                self::assertCount(1, $visits);
                self::assertSame($new, (int) $visits[0]['patient_id']);
                session()->removeTempdata('booking_registered_' . $new);
                try {
                    $submit($this->patient, ['follow_up_visit'=>$visits[0]['id']])->assertStatus(404);
                } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                    self::assertSame(404, $error->getCode());
                }
                self::assertCount(1, $this->receptionVisits());
                $followUp = 'follow_up_visit=' . $visits[0]['id'];
                $next = $this->receptionPage("appointment/create?patient_id=$new&$followUp");
                self::assertSame((string) $visits[0]['id'], $next->evaluate('string(//input[@name="follow_up_visit"]/@value)'));
                self::assertSame((string) $new, $next->evaluate($selected));
            }
        } finally {
            if ($temporary && $create) {
                $this->db->table('role_permissions')->where(['role_id'=>$this->role, 'permission_id'=>$create])->delete();
                $this->db->table('permissions')->where('id', $create)->delete();
            }
        }
    }

    #[TestWith(['en'])]
    #[TestWith(['ar'])]
    public function testBookingDialogBelongsOnlyToTheActiveSurface(string $locale): void
    {
        $room = $this->prepareReception($locale);
        $this->db->table('clinic_rooms')->insert(['clinic_id' => $this->clinic, 'name' => 'Room B', 'is_active' => 1]);
        $selectedRoom = 'string(//select[@data-appointment-room]/option[@selected]/@value)';
        self::assertSame((string) $room, $this->receptionPage('appointment/create?room_id=' . $room)->evaluate($selectedRoom));
        self::assertSame('', $this->receptionPage('appointment/create?room_id=999999999')->evaluate($selectedRoom));
        // A bare synthetic database may lack this optional permission. Keep it local to the test role.
        $key = ['module'=>'appointments', 'action'=>'calendar'];
        $calendar = $this->db->table('permissions')->where($key)->get()->getRow('id');
        $created = !$calendar;
        try {
            if ($created) {
                self::assertTrue($this->db->table('permissions')->insert($key + ['name'=>'Appointment calendar']));
                $calendar = $this->db->insertID();
            }
            self::assertTrue($this->db->table('role_permissions')->insert([
                'role_id'=>$this->role, 'permission_id'=>$calendar, 'granted'=>1,
            ]));
            foreach (['appointments'=>1, 'appointment/calendar'=>1, 'appointments/calendar'=>1, 'appointment/create'=>0] as $path=>$count) {
                $dom = $this->receptionPage($path);
                self::assertSame($locale === 'ar' ? 'rtl' : 'ltr', $dom->evaluate('string(/html/@dir)'));
                self::assertCount($count, $dom->query('//dialog[@id="booking-create-dialog"]'), $path);
                self::assertCount(0, $dom->query('//*[@id="newAppointmentModal"]'), $path);
            }
        } finally {
            if ($created && $calendar) {
                $this->db->table('role_permissions')->where(['role_id'=>$this->role, 'permission_id'=>$calendar])->delete();
                $this->db->table('permissions')->where($key + ['id'=>$calendar])->delete();
            }
        }
    }

    #[TestWith(['en'])]
    #[TestWith(['ar'])]
    public function testWalkInJoinsTheQueueOnceAtClinicTime(string $locale): void
    {
        $room = $this->prepareReception($locale);
        \CodeIgniter\I18n\Time::setTestNow(self::VISIT_DAY . ' 10:07:15', 'Asia/Hebron');
        $queue = (new \App\Services\AppointmentEffectiveSchedule($this->db))->supportsQueue();
        if ($queue) {
            $busy = $this->createAppointment();
            $this->db->table('appointments')->where(['clinic_id'=>$this->clinic, 'id'=>$busy])
                ->update(['room_id'=>$room, 'appointment_date'=>self::VISIT_DAY]);
            $before = $this->availableTimes($room);
        }
        $page = $this->receptionPage("appointment/create?patient_id=$this->patient");
        self::assertCount(1, $page->query('//input[@name="walk_in"]'));
        $post = function (array $extra = []) use ($room) {
            $hash = csrf_hash();
            return $this->withSession()->withHeaders(['Cookie'=>config('Security')->cookieName . '=' . $hash,
                'X-CSRF-TOKEN'=>$hash, 'X-Requested-With'=>'XMLHttpRequest'])->post('appointment/store', $extra + [
                csrf_token()=>$hash, 'walk_in'=>'1', 'patient_id'=>$this->patient, 'duration'=>30,
                'appointment_type'=>'consultation', 'provider_user_id'=>$this->providers[0], 'room_id'=>$room,
            ]);
        };
        $saved = $post($queue ? ['provider_user_id'=>null, 'room_id'=>null] : []);
        $saved->assertOK();
        $saved->assertJSONFragment(['success'=>true]);
        self::assertSame('arrived', json_decode($saved->getJSON(),true)['appointment']['status']);
        $repeat = $post(['appointment_date'=>'2031-01-01','appointment_time'=>'13:00']);
        $repeat->assertStatus(422);
        $repeat->assertJSONFragment(['code'=>'ALREADY_WAITING']);
        $visits = $this->receptionVisits();
        if ($queue) {
            self::assertSame($before, $this->availableTimes($room));
            self::assertSame($busy, (int)array_shift($visits)['id']);
            self::assertNull($visits[0]['provider_user_id']);
            self::assertNull($visits[0]['room_id']);
            self::assertSame(self::VISIT_DAY . ' 10:07:00', $visits[0]['walk_in_arrived_at']);
        }
        self::assertCount(1, $visits);
        self::assertSame([self::VISIT_DAY,'10:07:00','arrived'], array_map(fn($key) => $visits[0][$key],
            ['appointment_date','appointment_time','status']));
        $audit = $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'appointment',
            'entity_id'=>$visits[0]['id'],'action'=>'create'])->get()->getRow('metadata');
        self::assertSame('walk_in', json_decode($audit,true)['origin']);
        $visit = ['clinic_id'=>$this->clinic, 'id'=>$visits[0]['id']];
        $this->db->table('appointments')->where($visit)->update(['status'=>'checkout']);
        $post()->assertJSONFragment(['code'=>'ALREADY_WAITING']);
        $this->db->table('appointments')->where($visit)->update(['status'=>'arrived']);
        foreach (['examinations','finances','treatments'] as $table) {
            self::assertSame(0, $this->db->table($table)->where('clinic_id',$this->clinic)->countAllResults());
        }
        $id = (int) $visits[0]['id'];
        $start = ['record_revision'=>$this->stageRevision($id), 'expected_status'=>'arrived',
            'status'=>'in_chair', 'return_to'=>"appointment/$id"];
        if ($queue) {
            foreach (['08:00'=>'walkInClosed', '16:50'=>'walkInShort'] as $time=>$message) {
                \CodeIgniter\I18n\Time::setTestNow(self::VISIT_DAY . " $time:00", 'Asia/Hebron');
                $review = $this->receptionPage("appointment/$id");
                self::assertStringContainsString(lang('Studio.'.$message, [], $locale), $review->evaluate("string(//fieldset[@id='assign-chair'])"));
                self::assertCount(0, $review->query("//fieldset[@id='assign-chair']//select"));
                self::assertCount(1, $review->query("//form[fieldset[@id='assign-chair']]/button[@disabled]"));
            }
            \CodeIgniter\I18n\Time::setTestNow(self::VISIT_DAY . ' 10:07:15', 'Asia/Hebron');
            $review = $this->receptionPage("appointment/$id");
            $busyOption = $review->query("//select[@name='room_id']/option[@value='$room' and @disabled]");
            self::assertCount(1, $busyOption);
            self::assertStringContainsString(lang('Studio.busyNow'), $busyOption->item(0)->textContent);
            foreach (['provider_user_id','room_id'] as $field) {
                self::assertCount(1, $review->query("//fieldset[@id='assign-chair']//select[@name='$field' and @required]/option[1][@value='']"));
            }
            $this->postTransition($id, $start)->assertStatus(422);
            $start['assign_walk_in'] = '1';
            $this->postTransition($id, $start)->assertJSONFragment(['code'=>'PROVIDER_REQUIRED']);
            $start['provider_user_id'] = $this->providers[0];
            $this->postTransition($id, $start)->assertJSONFragment(['code'=>'ROOM_REQUIRED']);
            $start['room_id'] = $room;
            $this->postTransition($id, $start)->assertJSONFragment(['code'=>'WALK_IN_BUSY']);
            self::assertSame('arrived', $this->db->table('appointments')->where($visit)->get()->getRow('status'));
            try {
                (new \App\Services\ClinicalAppointmentContextService($this->db))->resolve($this->clinic, $this->patient, $id);
                self::fail('An unassigned arrival cannot start clinical work');
            } catch (\DomainException) {
            }
            \CodeIgniter\I18n\Time::setTestNow(self::VISIT_DAY . ' 10:31:00', 'Asia/Hebron');
            // The browser lost the room selection. Only the explicitly reviewed doctor may be restored.
            $hash = csrf_hash();
            $retry = $this->withSession(session()->get())->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash,
                'X-CSRF-TOKEN'=>$hash])->post("appointment/$id/transition", [csrf_token()=>$hash, 'room_id'=>''] + $start);
            $retry->assertStatus(302);
            $query = parse_url($retry->response()->getHeaderLine('Location'), PHP_URL_QUERY);
            self::assertStringStartsWith('retry=', $query);
            $review = $this->receptionPage("appointment/$id?$query");
            self::assertSame((string)$this->providers[0], $review->evaluate("string(//select[@name='provider_user_id']/option[@selected]/@value)"));
            self::assertCount(0, $review->query("//select[@name='room_id']/option[@selected]"));
            self::assertSame('arrived', $this->db->table('appointments')->where($visit)->get()->getRow('status'));
        }
        $this->postTransition($id, $start)->assertJSONFragment(['current_status'=>'in_chair']);
        if ($queue) {
            $assigned = $this->db->table('appointments')->where($visit)->get()->getRowArray();
            self::assertSame('10:31:00', $assigned['appointment_time']);
            self::assertSame(self::VISIT_DAY . ' 10:07:00', $assigned['walk_in_arrived_at']);
            self::assertSame($room, (int)$assigned['room_id']);
            self::assertSame($this->providers[0], (int)$assigned['provider_user_id']);
            $this->postTransition($id, $start)->assertStatus(409);
        }
        $this->saveExam($id);
        self::assertSame(1, $this->db->table('examinations')->where('appointment_id', $id)->countAllResults());
    }

    #[TestWith(['en'])]
    #[TestWith(['ar'])]
    public function testSameDayBookingFromPatient(string $locale): void
    {
        $room = $this->prepareReception($locale);
        $path = "patient/$this->patient";
        $patient = $this->receptionPage($path);
        $href = $patient->evaluate('string(//*[@id="patientAppointmentDrawer"]//a[@data-patient-context-link]/@href)');
        $this->bookFromPatientLink($href, $path, $room, '10:45');
        $visits = $this->receptionVisits();
        self::assertCount(1, $visits);
        $this->assertBookingWithoutEncounter($visits[0], $room, '10:45:00');
    }

    #[TestWith(['en'])]
    #[TestWith(['ar'])]
    public function testReceptionHandoffThroughNoChargeCheckout(string $locale): void
    {
        self::assertFalse(config('FinanceCheckout')->enabled);
        $id = $this->createAppointment();
        $this->db->table('clinic_rooms')->insert(['clinic_id' => $this->clinic, 'name' => 'Room A', 'is_active' => 1]);
        $room = (int) $this->db->insertID();
        $this->db->table('appointments')->where(['clinic_id' => $this->clinic, 'id' => $id])->update([
            'chair_name' => 'Duplicate Doctor', 'room_id' => $room, 'room_name_snapshot' => 'Room A',
        ]);
        $visit = fn () => $this->db->table('appointments')
            ->select('id, appointment_id, patient_id, provider_user_id, chair_name, room_id, room_name_snapshot, appointment_date, appointment_time, duration, status')
            ->where('clinic_id', $this->clinic)->get()->getResultArray();
        $expected = $visit();
        self::assertCount(1, $expected);
        $audit = [];
        foreach (['scheduled' => 'arrived', 'arrived' => 'in_chair',
            'in_chair' => 'completed'] as $from => $to) {
            $dom = $this->reopenVisit($id, $locale, $from, $to);
            $context = $dom->evaluate('string(//dl[@class="record-visit-context"])');
            self::assertStringContainsString('Duplicate Doctor - #' . $this->providers[0], $context);
            self::assertStringContainsString("#$room - Room A", $context);
            $input = ['record_revision' => $this->stageRevision($id, $dom), 'expected_status' => $from, 'status' => $to, 'return_to' => "appointment/$id"];
            $response = $this->postTransition($id, $input);
            $response->assertOK();
            $response->assertJSONFragment(['success' => true, 'current_status' => $to]);
            if (in_array($to, ['in_chair', 'completed'], true)) {
                $retry = $this->postTransition($id, $input);
                $retry->assertStatus(409);
                $retry->assertJSONFragment(['error' => 'CONFLICT', 'current_status' => $to]);
            }
            if ($to === 'in_chair') {
                $cancelled = $this->saveExam($id);
                $deleted = $this->saveExam($id);
                $this->db->table('examinations')->where('id', $cancelled)->update(['status' => 'cancelled']);
                $this->db->table('examinations')->where('id', $deleted)->update(['deleted_at' => date('Y-m-d H:i:s')]);
                $model = new \App\Models\ExaminationModel($this->db);
                self::assertSame([], $model->getAssociatedByAppointmentIdsForClinic($this->clinic, [$id])[$id]);
                $checkout = (new \App\Services\AppointmentCheckoutService($this->db))->review($this->clinic, $id);
                self::assertSame([], $checkout['examinations']);
                $missing = $this->receptionPage("appointment/$id");
                self::assertCount(0, $missing->query("//input[@name='status' and @value='completed']"));
                $this->saveExam($id);
            }
            $expected[0]['status'] = $to;
            self::assertSame($expected, $visit());
            $audit[] = "Appointment visit stage changed from $from to $to";
            $rows = $this->statusAudits($id);
            self::assertSame($audit, array_column($rows, 'description'));
            self::assertSame($this->actor, (int) end($rows)['user_id']);
        }
        $this->reopenVisit($id, $locale, 'completed', null);
        self::assertSame(3, $this->db->table('examinations')->where('appointment_id', $id)->countAllResults());
        foreach (['treatments', 'clinical_charge_lines', 'finances', 'finance_payments'] as $table) {
            self::assertSame(0, $this->db->table($table)->where('clinic_id', $this->clinic)->countAllResults(), $table);
        }
        self::assertFalse(config('FinanceCheckout')->enabled);
    }

    #[TestWith(['en', false])]
    #[TestWith(['ar', false])]
    #[TestWith(['en', true])]
    #[TestWith(['ar', true])]
    public function testCheckoutPreservesLinkedInvoiceAndReceipt(string $locale, bool $paid): void
    {
        self::assertFalse(config('FinanceCheckout')->enabled);
        $id = $this->createAppointment($paid ? 'checkout' : 'in_chair');
        $this->saveExam($id);
        $now = date('Y-m-d H:i:s');
        $today = substr($now, 0, 10);
        $amount = '85.25';
        // Provide authoritative booked-currency provenance dated prior to the inserted invoice/receipt rows.
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])->delete();
        self::assertTrue($this->db->table('settings')->insert([
            'clinic_id' => $this->clinic, 'setting_key' => 'currency', 'setting_value' => 'ILS',
            'setting_type' => 'string', 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00',
        ]));
        // Invoice and receipt posting have their own route tests. Completing a visit must preserve both.
        $money = ['clinic_id' => $this->clinic, 'currency' => 'ILS', 'exchange_rate' => 1, 'amount' => $amount,
            'amount_original' => $amount, 'payment_method' => 'cash', 'created_by' => $this->actor,
            'created_at' => $now, 'updated_at' => $now];
        self::assertTrue($this->db->table('finances')->insert($money + [
            'patient_id' => $this->patient, 'transaction_id' => 'INV-' . bin2hex(random_bytes(6)),
            'transaction_type' => 'invoice', 'transaction_date' => $today, 'total_amount' => $amount,
            'payment_status' => $paid ? 'paid' : 'pending', 'paid_date' => $paid ? $today : null,
            'balance_due' => $paid ? 0 : $amount, 'amount_paid' => $paid ? $amount : 0,
        ]));
        $invoice = (int) $this->db->insertID();
        self::assertTrue($this->db->table('clinical_charge_lines')->insert([
            'clinic_id' => $this->clinic, 'patient_id' => $this->patient, 'appointment_id' => $id, 'finance_id' => $invoice,
            'source_entity_type' => 'manual', 'procedure_name' => 'Synthetic visit', 'status' => 'invoiced',
            'charge_date' => $today, 'currency' => 'ILS', 'quantity' => 1, 'unit_price' => $amount,
            'gross_amount' => $amount, 'net_production_amount' => $amount, 'created_by' => $this->actor,
        ]));
        if ($paid) {
            self::assertTrue($this->db->table('finance_payments')->insert($money + [
                'finance_id' => $invoice, 'type' => 'payment', 'payment_date' => $today, 'liquidity_account' => 'safe_cash',
            ]));
        }
        $ledger = fn () => array_map(fn ($table) => $this->db->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['clinical_charge_lines', 'finances', 'finance_payments']);
        $before = $ledger();
        $review = (new AppointmentCheckoutService($this->db))->review($this->clinic, $id);
        self::assertSame($paid ? 'settled' : 'balance_due', $review['settlement_state']);
        self::assertSame($paid ? (float) $amount : 0.0, $review['summary']['paid']);
        self::assertSame($paid ? 0.0 : (float) $amount, $review['summary']['balance_due']);
        $status = fn () => $this->db->table('appointments')->where(['clinic_id' => $this->clinic, 'id' => $id])
            ->get()->getRow('status');
        if (!$paid) {
            $finish = ['record_revision'=>$this->stageRevision($id), 'expected_status'=>'in_chair',
                'status'=>'checkout', 'finish_if_clear'=>'1', 'return_to'=>'dashboard'];
            $this->postTransition($id,$finish)->assertJSONFragment(['success'=>true,'current_status'=>'checkout']);
        }
        $handoff = $this->statusAudits($id);
        self::assertSame($paid ? [] : ['Appointment visit stage changed from in_chair to checkout'], array_column($handoff,'description'));
        $dom = $this->reopenVisit($id, $locale, 'checkout', 'completed', !$paid);
        $input = ['record_revision' => $this->stageRevision($id, $dom), 'expected_status' => 'checkout', 'status' => 'completed', 'return_to' => "appointment/$id"];
        if (!$paid) {
            $reason = ['checkout_override_reason' => 'Follow-up agreed with reception.'];
            $acknowledgement = ['checkout_override' => '1'];
            foreach ([$reason, $acknowledgement, $acknowledgement + ['checkout_override_reason' => 'Too short']] as $attempt) {
                $denied = $this->postTransition($id, $input + $attempt);
                $denied->assertStatus(422);
                $body = json_decode($denied->getJSON(), true, 512, JSON_THROW_ON_ERROR);
                self::assertTrue($body['requires_override']);
                self::assertSame([], $body['checkout_issues']);
                self::assertSame(lang('UI.checkoutReviewRequired', [], $locale), $body['message']);
                self::assertSame('checkout', $status());
                self::assertSame($handoff, $this->statusAudits($id));
                self::assertSame($before, $ledger());
            }
            $input += $acknowledgement + $reason;
        }
        $completed = $this->postTransition($id, $input);
        $completed->assertStatus(200);
        $completed->assertJSONFragment(['success' => true, 'current_status' => 'completed']);
        $this->postTransition($id, $input)->assertStatus(409);
        $this->reopenVisit($id, $locale, 'completed', null);
        self::assertSame('completed', $status());
        self::assertSame($before, $ledger());
        self::assertFalse(config('FinanceCheckout')->enabled);
        $audit = array_slice($this->statusAudits($id), count($handoff));
        self::assertCount(1, $audit);
        self::assertSame($this->actor, (int) $audit[0]['user_id']);
        if ($paid) {
            self::assertNull($audit[0]['metadata']);
        } else {
            $meta = json_decode($audit[0]['metadata'], true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($meta['checkout_override']);
            self::assertSame(['balance_due'], $meta['issue_codes']);
            self::assertSame($input['checkout_override_reason'], $meta['reason']);
        }
    }

    /**
     * Completion guard: outstanding checkout issues require explicit checkout_override.
     */
    private function saveExam(int $appointmentId): int
    {
        $this->db->table('examinations')->insert([
            'clinic_id' => $this->clinic,
            'patient_id' => $this->patient,
            'appointment_id' => $appointmentId,
            'examination_id' => 'EX-' . bin2hex(random_bytes(4)),
            'examination_date' => date('Y-m-d'),
            'examination_type' => 'initial',
            'chief_complaint' => 'Synthetic visit assessment',
            'status' => 'pending',
            'created_by' => $this->actor,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return (int) $this->db->insertID();
    }

    public function testFinishCareRequiresExamAndSkipsOnlyAnEmptyHandoff(): void
    {
        $id = $this->createAppointment('in_chair');
        $row = $this->db->table('appointments')->where('id',$id)->get()->getRowArray();
        $input = ['record_revision'=>\App\Services\AppointmentStageReview::revision($row), 'expected_status'=>'in_chair',
            'status'=>'checkout','finish_if_clear'=>'1','return_to'=>'dashboard'];
        $this->postTransition($id,$input)->assertStatus(422);
        self::assertSame([], $this->statusAudits($id));
        $exam = $this->saveExam($id);
        $other = \Config\Database::connect('tests', false);
        $other->transException(true);
        $blocked = false;
        $probe = function ($query) use ($other,$exam,&$blocked) {
            if (!preg_match('/^UPDATE appointments\s/i',str_replace(chr(96),'',(string)$query))) return;
            $other->transBegin();
            try {
                $other->query('SELECT id FROM examinations WHERE clinic_id=? AND id=? FOR UPDATE NOWAIT', [$this->clinic,$exam]);
            } catch (\Throwable $e) {
                $blocked = (int)$e->getCode() === 1205 || (int)$other->error()['code'] === 1205;
            } finally {
                $other->transRollback();
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery',$probe);
        try {
            $this->postTransition($id,$input)->assertJSONFragment(['success'=>true,'current_status'=>'completed']);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery',$probe);
            $other->close();
        }
        self::assertTrue($blocked, 'The reviewed examination must remain locked through the visit write.');
        $this->postTransition($id,$input)->assertStatus(409);
        self::assertSame(['Appointment visit stage changed from in_chair to completed'],array_column($this->statusAudits($id),'description'));
    }

    public function testCompletionGuardRequiresCheckoutOverride(): void
    {
        $appointmentId = $this->createAppointment('checkout');
        $examId = $this->saveExam($appointmentId);
        $revision = $this->stageRevision($appointmentId);
        $this->db->table('treatments')->insert([
            'clinic_id' => $this->clinic,
            'patient_id' => $this->patient,
            'examination_id' => $examId,
            'treatment_id' => 'TR-' . bin2hex(random_bytes(4)),
            'treatment_name' => 'Root canal',
            'treatment_type' => 'endodontic',
            'status' => 'active',
            'cost' => '150.00',
            'created_by' => $this->actor,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $res = $this->postTransition($appointmentId, [
            'status' => 'completed',
            'record_revision' => $revision,
            'expected_status' => 'checkout',
            'return_to' => 'dashboard',
        ]);

        $res->assertStatus(422);
        $res->assertJSONFragment([
            'success' => false,
            'requires_override' => true,
        ]);

        $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
        self::assertSame('checkout', $appt['status']);

        $auditCount = $this->db->table('activity_logs')
            ->where('entity_type', 'appointment')
            ->where('entity_id', $appointmentId)
            ->countAllResults();
        self::assertSame(0, $auditCount);
    }

    /**
     * Completion guard and long override metadata preservation without shortening loss:
     * Overriding checkout with long reason preserves description (<=255) and full metadata JSON.
     */
    public function testCompletionWithLongOverrideMetadataPreservation(): void
    {
        $appointmentId = $this->createAppointment('checkout');
        $examId = $this->saveExam($appointmentId);
        $revision = $this->stageRevision($appointmentId);
        $this->db->table('treatments')->insert([
            'clinic_id' => $this->clinic,
            'patient_id' => $this->patient,
            'examination_id' => $examId,
            'treatment_id' => 'TR-' . bin2hex(random_bytes(4)),
            'treatment_name' => 'Root canal',
            'treatment_type' => 'endodontic',
            'status' => 'active',
            'cost' => '150.00',
            'created_by' => $this->actor,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $longReason = str_repeat('Clinical authorization confirmed under supervisor protocol #99824. ', 4);
        self::assertGreaterThan(255, mb_strlen($longReason));
        self::assertLessThanOrEqual(500, mb_strlen($longReason));

        $res = $this->postTransition($appointmentId, [
            'status' => 'completed',
            'record_revision' => $revision,
            'expected_status' => 'checkout',
            'checkout_override' => '1',
            'checkout_override_reason' => $longReason,
            'return_to' => 'dashboard',
        ]);

        $res->assertStatus(200);
        $res->assertJSONFragment(['success' => true, 'status' => 'completed']);

        $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
        self::assertSame('completed', $appt['status']);

        $audit = $this->db->table('activity_logs')
            ->where('entity_type', 'appointment')
            ->where('entity_id', $appointmentId)
            ->where('action', 'status')
            ->get()
            ->getRowArray();

        self::assertNotNull($audit);
        self::assertLessThanOrEqual(255, mb_strlen($audit['description']));
        self::assertStringEndsWith('...', $audit['description']);

        self::assertNotEmpty($audit['metadata']);
        $meta = json_decode($audit['metadata'], true);
        self::assertIsArray($meta);
        self::assertTrue($meta['checkout_override']);
        self::assertSame(trim($longReason), $meta['reason'], 'Full long reason must be preserved without loss in metadata JSON');
    }

    /**
     * Actual audit failure rollback:
     * When activity_logs insert fails, the active database transaction must roll back completely,
     * ensuring the appointment status is NOT updated and zero partial state persists.
     */
    public function testActualAuditFailureRollsBackAppointmentUpdate(): void
    {
        $appointmentId = $this->createAppointment('scheduled');
        $revision = $this->stageRevision($appointmentId);

        $triggerName = 'trg_test_audit_failure_' . bin2hex(random_bytes(4));
        $this->db->query("CREATE TRIGGER {$triggerName} BEFORE INSERT ON activity_logs FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SYNTHETIC_AUDIT_LOG_FAILURE'; END;");

        try {
            $res = $this->postTransition($appointmentId, [
                'status' => 'arrived',
                'record_revision' => $revision,
                'expected_status' => 'scheduled',
                'return_to' => 'dashboard',
            ]);

            $res->assertStatus(500);
            $res->assertJSONFragment([
                'success' => false,
                'message' => 'Failed to record audit log for visit stage update.',
            ]);

            // Verify database state: status remains 'scheduled' (rolled back)
            $appt = $this->db->table('appointments')->where('id', $appointmentId)->get()->getRowArray();
            self::assertSame('scheduled', $appt['status'], 'Appointment status must remain scheduled after audit rollback');

            $auditCount = $this->db->table('activity_logs')
                ->where('entity_type', 'appointment')
                ->where('entity_id', $appointmentId)
                ->countAllResults();
            self::assertSame(0, $auditCount, '0 audit logs must exist');
        } finally {
            $this->db->query("DROP TRIGGER IF EXISTS {$triggerName}");
        }
    }
}
