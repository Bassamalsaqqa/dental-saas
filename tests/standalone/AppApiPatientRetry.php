<?php
// Pure in-memory check for AppApi\V1\Patients::store idempotency/retry behavior.
// No CI bootstrap, database connection, session files or network.
namespace CodeIgniter {
    class Controller { public $request, $response; }
}
namespace CodeIgniter\HTTP {
    interface ResponseInterface {}
}
namespace CodeIgniter\Database {
    class BaseConnection {
        public int $transDepth = 0;
        public bool $healthy = true;
        public bool $commitShouldFail = false;
        public bool $rollbackShouldFail = false;
        function transStatus(): bool { return $this->healthy; }
        function transBegin(): bool { $this->transDepth = 1; return true; }
        function transCommit(): bool {
            if ($this->commitShouldFail) {
                $this->healthy = false;
                return false;
            }
            $this->transDepth = 0;
            return true;
        }
        function transRollback(): bool {
            if ($this->rollbackShouldFail) {
                return false;
            }
            $this->transDepth = 0;
            $this->healthy = true;
            return true;
        }
    }
}
namespace App\Models {
    class PatientModel {
        public static array $rows = [];
        public static int $inserts = 0;
        public static bool $failInsert = false;
        public static \CodeIgniter\Database\BaseConnection $sharedDb;
        public \CodeIgniter\Database\BaseConnection $db;
        private array $where = [];
        function __construct() {
            $this->db = self::$sharedDb;
        }
        function skipValidation($v) { return $this; }
        function withoutTenantScope() { return $this; }
        function where($k, $v) { $this->where[$k] = $v; return $this; }
        function insert($data) {
            if (self::$failInsert) {
                return false;
            }
            $id = ++self::$inserts;
            self::$rows[$id] = $data + [
                'id' => $id,
                'patient_id' => 'PAT' . $id,
                'created_at' => '2026-12-22 10:00:00',
                'updated_at' => '2026-12-22 10:00:00',
            ];
            return $id;
        }
        function first() {
            $id = $this->where['id'] ?? null;
            $clinic = $this->where['clinic_id'] ?? null;
            $this->where = [];
            $row = self::$rows[$id] ?? null;
            return ($row && (int) $row['clinic_id'] === (int) $clinic) ? $row : null;
        }
        function emailExistsInClinic(?string $email, int $clinicId, ?int $excludePatientId = null): bool {
            foreach (self::$rows as $row) {
                if (
                    (int) $row['clinic_id'] === $clinicId
                    && ($row['email'] ?? null) === $email
                    && (int) $row['id'] !== (int) $excludePatientId
                ) {
                    return true;
                }
            }
            return false;
        }
    }
}
namespace App\Services {
    class ActivityLogger {
        public static int $logs = 0;
        function logPatientActivity($action, $patientId, $desc) { ++self::$logs; return true; }
    }
    class PermissionService {
        public static bool $allowView = true;
        public static bool $throwOnCheck = false;
        public static int $checks = 0;
        public static array $lastArgs = [];
        function hasPermission($userId, $module, $action): bool {
            ++self::$checks;
            self::$lastArgs = [$userId, $module, $action];
            if (self::$throwOnCheck) {
                throw new \RuntimeException('permission check unavailable');
            }
            return $module === 'patients' && $action === 'view' && self::$allowView;
        }
    }
    class PatientWriteUnconfirmed extends \RuntimeException {}
}
namespace {
    if (PHP_SAPI !== 'cli') exit(2);
    require __DIR__ . '/../../app/Libraries/StudioContext.php';
    require __DIR__ . '/../../app/Services/ClinicalWriteTransaction.php';
    require __DIR__ . '/../../app/Controllers/AppApi/V1/Patients.php';

    function check(bool $ok, string $label = ''): void {
        if (!$ok) throw new RuntimeException('Failed at line ' . debug_backtrace()[0]['line'] . ($label ? ": $label" : ''));
    }

    $GLOBALS['sess'] = new class {
        public array $data = [];
        function get($k) { return $this->data[$k] ?? null; }
        function set($k, $v = null) {
            if (is_array($k)) { foreach ($k as $a => $b) $this->data[$a] = $b; }
            else { $this->data[$k] = $v; }
        }
        function remove($ks) { foreach ((array) $ks as $k) unset($this->data[$k]); }
    };
    function session($key = null) { return $key === null ? $GLOBALS['sess'] : $GLOBALS['sess']->get($key); }
    function config($name) { return (object) ['headerName' => 'X-CSRF-TOKEN']; }
    function csrf_token() { return 'csrf_test_name'; }
    function csrf_hash() { return 'hash-fixture'; }
    function lang($key) { return $key; }
    function log_message($level, $message) {}

    App\Models\PatientModel::$sharedDb = new CodeIgniter\Database\BaseConnection();

    $call = static function (array $payload, array $headers = []): object {
        $controller = new App\Controllers\AppApi\V1\Patients();
        $controller->request = new class($payload, $headers) {
            function __construct(private array $payload, private array $headers) {}
            function hasHeader(string $name): bool { return array_key_exists($name, $this->headers); }
            function getHeaderLine(string $name): string { return (string) ($this->headers[$name] ?? ''); }
            function getJSON(bool $assoc = false): array { return $this->payload; }
            function getPost(): array { return []; }
            function getRawInput(): array { return []; }
            function getVar(): array { return []; }
        };
        $controller->response = new class implements CodeIgniter\HTTP\ResponseInterface {
            public int $code = 200;
            public array $body = [];
            function setStatusCode(int $c): self { $this->code = $c; return $this; }
            function setJSON(array $b): self { $this->body = $b; return $this; }
        };
        return $controller->store();
    };

    $base = [
        'first_name' => 'Nour',
        'last_name' => 'Ali',
        'phone' => '0591234567',
        'date_of_birth' => '1995-01-01',
        'gender' => 'female',
    ];
    $json = ['Content-Type' => 'application/json'];
    $key1 = '11111111-2222-3333-4444-555555555555';

    $GLOBALS['sess']->data = ['active_clinic_id' => 3, 'user_id' => 9];

    // 1. Legacy client without Idempotency-Key retains original behavior (no dedup by phone/name).
    $l1 = $call($base, $json);
    $l2 = $call($base, $json);
    check($l1->code === 201 && $l2->code === 201 && App\Models\PatientModel::$inserts === 2, 'legacy preserved');
    check(($l1->body['data']['patient']['id'] ?? 0) !== ($l2->body['data']['patient']['id'] ?? 0), 'legacy distinct');

    // 2. Malformed, empty, or multi-value Idempotency-Key fails closed with 422.
    foreach (['', '   ', 'short', 'bad key with spaces', $key1 . ', ' . $key1] as $badKey) {
        $bad = $call($base, $json + ['Idempotency-Key' => $badKey]);
        check($bad->code === 422 && ($bad->body['error']['code'] ?? '') === 'validation_failed', 'bad key rejected');
    }
    check(App\Models\PatientModel::$inserts === 2, 'no insert on bad key');

    // 3. Keyed request with email reconciles cleanly on retry (no duplicate, no false email 422, no extra audit).
    $withEmail = $base + ['email' => 'nour@example.test'];
    $k1 = $call($withEmail, $json + ['Idempotency-Key' => $key1]);
    check($k1->code === 201 && App\Models\PatientModel::$inserts === 3 && App\Services\ActivityLogger::$logs === 3, 'initial keyed insert');
    $reordered = array_reverse($withEmail, true);
    $k2 = $call($reordered, $json + ['Idempotency-Key' => $key1]);
    check($k2->code === 200 && ($k2->body['meta']['replayed'] ?? false) === true, 'replayed 200');
    check(($k2->body['data']['patient']['id'] ?? 0) === ($k1->body['data']['patient']['id'] ?? -1), 'same patient returned');
    check(App\Models\PatientModel::$inserts === 3 && App\Services\ActivityLogger::$logs === 3, 'no duplicate write or log');
    foreach ($GLOBALS['sess']->data['app_api_patient_registrations'] as $entry) {
        check(!array_key_exists('recorded_at', $entry), 'no unused recorded_at field');
    }

    // 3b. Invalid UTF-8 in fallback/non-JSON body with valid Idempotency-Key returns 422 instead of JsonException.
    $keyUtf8 = 'dddddddd-eeee-ffff-0000-111111111111';
    $utf8Controller = new App\Controllers\AppApi\V1\Patients();
    $utf8Controller->request = new class($keyUtf8, $base) {
        function __construct(private string $key, private array $base) {}
        function hasHeader(string $name): bool { return $name === 'Idempotency-Key'; }
        function getHeaderLine(string $name): string { return $name === 'Idempotency-Key' ? $this->key : ''; }
        function getPost(): array { return ['first_name' => "\xFF\xFE"] + $this->base; }
        function getRawInput(): array { return []; }
        function getVar(): array { return []; }
    };
    $utf8Controller->response = new class implements CodeIgniter\HTTP\ResponseInterface {
        public int $code = 200;
        public array $body = [];
        function setStatusCode(int $c): self { $this->code = $c; return $this; }
        function setJSON(array $b): self { $this->body = $b; return $this; }
    };
    $utf8Resp = $utf8Controller->store();
    check($utf8Resp->code === 422 && ($utf8Resp->body['error']['code'] ?? '') === 'validation_failed', 'invalid utf8 422');
    check(isset($utf8Resp->body['error']['details']['fields']['form']), 'invalid utf8 form field error');
    check(App\Models\PatientModel::$inserts === 3, 'no insert on invalid utf8');
    $utf8Reuse = $call($base, $json + ['Idempotency-Key' => $keyUtf8]);
    check($utf8Reuse->code === 201 && App\Models\PatientModel::$inserts === 4, 'key reusable after invalid utf8');
    App\Models\PatientModel::$inserts = 3;
    App\Services\ActivityLogger::$logs = 3;
    array_pop($GLOBALS['sess']->data['app_api_patient_registrations']);

    // 4. Same Idempotency-Key with different payload returns 409 conflict without leaking or writing.
    $conflict = $call(['first_name' => 'Rami'] + $withEmail, $json + ['Idempotency-Key' => $key1]);
    check($conflict->code === 409 && ($conflict->body['error']['code'] ?? '') === 'idempotency_conflict', 'payload conflict');
    check(!isset($conflict->body['data']) && App\Models\PatientModel::$inserts === 3, 'no leak on conflict');

    // 5. Validation error on an unused key does not burn the key.
    $key2 = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
    $invalid = $call(['email' => 'not-an-email'] + $base, $json + ['Idempotency-Key' => $key2]);
    check($invalid->code === 422, 'invalid payload 422');
    $fixed = $call($base, $json + ['Idempotency-Key' => $key2]);
    check($fixed->code === 201 && App\Models\PatientModel::$inserts === 4, 'key reusable after 422');

    // 6. Archived/inactive and deleted replayed patients fail closed with 409 instead of returning stale success.
    $archivedId = (int) $fixed->body['data']['patient']['id'];
    App\Models\PatientModel::$rows[$archivedId]['status'] = 'inactive';
    $archivedReplay = $call($base, $json + ['Idempotency-Key' => $key2]);
    check($archivedReplay->code === 409 && ($archivedReplay->body['error']['code'] ?? '') === 'conflict', 'inactive patient conflict');
    App\Models\PatientModel::$rows[$archivedId]['status'] = 'active';
    App\Models\PatientModel::$rows[$archivedId]['deleted_at'] = '2026-12-22 11:00:00';
    $deletedReplay = $call($base, $json + ['Idempotency-Key' => $key2]);
    check($deletedReplay->code === 409 && ($deletedReplay->body['error']['code'] ?? '') === 'conflict', 'deleted patient conflict');
    App\Services\PermissionService::$allowView = false;
    $deletedReplayNoView = $call($base, $json + ['Idempotency-Key' => $key2]);
    check($deletedReplayNoView->code === 409 && ($deletedReplayNoView->body['error']['code'] ?? '') === 'conflict', 'deleted patient conflict without view');
    check(!isset($deletedReplayNoView->body['data']), 'no data on deleted conflict');
    App\Services\PermissionService::$allowView = true;
    unset(App\Models\PatientModel::$rows[$archivedId]['deleted_at']);

    // 6b. Replay disclosure protection: creator without current patients:view gets minimal {id} only, never updated details.
    $k1Id = (int) $k1->body['data']['patient']['id'];
    $editedFields = [
        'first_name' => 'EditedFirst',
        'last_name' => 'EditedLast',
        'phone' => '0599999999',
        'email' => 'edited@example.test',
        'city' => 'EditedCity',
        'medical_history' => 'Secret medical history update',
        'allergies' => 'Severe penicillin allergy',
        'alert_has_allergies' => 1,
        'alert_allergies_details' => 'Anaphylaxis risk',
        'insurance_provider' => 'Private Insurer Co',
        'insurance_number' => 'INS-99887766',
        'notes' => 'Confidential staff note',
        'updated_at' => '2026-12-22 12:34:56',
    ];
    App\Models\PatientModel::$rows[$k1Id] = array_replace(App\Models\PatientModel::$rows[$k1Id], $editedFields);

    // With patients:view granted, replay returns full current detail.
    $permChecksBefore = App\Services\PermissionService::$checks;
    App\Services\PermissionService::$allowView = true;
    $replayWithView = $call($withEmail, $json + ['Idempotency-Key' => $key1]);
    check($replayWithView->code === 200 && ($replayWithView->body['meta']['replayed'] ?? false) === true, 'replay with view 200');
    check(App\Services\PermissionService::$checks === $permChecksBefore + 1, 'permission checked live on replay');
    check(App\Services\PermissionService::$lastArgs === [9, 'patients', 'view'], 'exact permission checked');
    check(($replayWithView->body['data']['patient']['medical']['medical_history'] ?? null) === 'Secret medical history update', 'view sees updated history');
    check(($replayWithView->body['data']['patient']['insurance']['number'] ?? null) === 'INS-99887766', 'view sees updated insurance');
    check(($replayWithView->body['data']['patient']['notes'] ?? null) === 'Confidential staff note', 'view sees updated notes');

    // With patients:view denied (create-only or revoked after creation), replay returns only id.
    App\Services\PermissionService::$allowView = false;
    $replayNoView = $call($withEmail, $json + ['Idempotency-Key' => $key1]);
    check($replayNoView->code === 200 && ($replayNoView->body['meta']['replayed'] ?? false) === true, 'replay without view 200');
    check(($replayNoView->body['data']['patient'] ?? null) === ['id' => $k1Id], 'minimal patient id only without view');
    check(isset($replayNoView->body['meta']['csrf']), 'csrf refreshed on minimal replay');
    $encodedNoView = json_encode($replayNoView->body);
    foreach (['EditedFirst', 'EditedLast', '0599999999', 'edited@example.test', 'EditedCity', 'Secret medical history update', 'Severe penicillin allergy', 'Anaphylaxis risk', 'Private Insurer Co', 'INS-99887766', 'Confidential staff note', '2026-12-22 12:34:56', 'PAT' . $k1Id, 'medical_history', 'insurance', 'notes', 'allergies', 'timestamps', 'patient_number', 'status'] as $forbidden) {
        check(!str_contains($encodedNoView, $forbidden), 'minimal replay leaked ' . $forbidden);
    }
    check(App\Models\PatientModel::$inserts === 4 && App\Services\ActivityLogger::$logs === 4, 'no insert or audit on minimal replay');

    // PermissionService failure fails closed to minimal id only.
    App\Services\PermissionService::$throwOnCheck = true;
    $replayPermError = $call($withEmail, $json + ['Idempotency-Key' => $key1]);
    App\Services\PermissionService::$throwOnCheck = false;
    check($replayPermError->code === 200 && ($replayPermError->body['data']['patient'] ?? null) === ['id' => $k1Id], 'permission error fails closed');

    // Mismatched original creator on the persisted row returns 409 idempotency_conflict without leaking details or status.
    App\Services\PermissionService::$allowView = true;
    App\Models\PatientModel::$rows[$k1Id]['created_by'] = 999;
    $wrongCreator = $call($withEmail, $json + ['Idempotency-Key' => $key1]);
    check($wrongCreator->code === 409 && ($wrongCreator->body['error']['code'] ?? '') === 'idempotency_conflict', 'wrong created_by conflict');
    check(!isset($wrongCreator->body['data']), 'no leak on wrong created_by');
    App\Models\PatientModel::$rows[$k1Id]['status'] = 'inactive';
    $wrongCreatorInactive = $call($withEmail, $json + ['Idempotency-Key' => $key1]);
    check($wrongCreatorInactive->code === 409 && ($wrongCreatorInactive->body['error']['code'] ?? '') === 'idempotency_conflict', 'wrong created_by checked before status');
    App\Models\PatientModel::$rows[$k1Id]['status'] = 'active';
    App\Models\PatientModel::$rows[$k1Id]['created_by'] = 9;

    // 7. Clinic, membership, actor, impersonation and mode isolation: same key returns 409 idempotency_conflict, never inserts or leaks.
    $insertsBeforeSwitch = App\Models\PatientModel::$inserts;
    $logsBeforeSwitch = App\Services\ActivityLogger::$logs;
    $contextSwitches = [
        'other clinic same payload' => [['active_clinic_id' => 4, 'user_id' => 9], $withEmail],
        'other clinic changed payload' => [['active_clinic_id' => 4, 'user_id' => 9], ['first_name' => 'Other'] + $withEmail],
        'membership changed' => [['active_clinic_id' => 3, 'user_id' => 9, 'active_clinic_membership_id' => 55], $withEmail],
        'other actor same payload' => [['active_clinic_id' => 3, 'user_id' => 10], $withEmail],
        'other actor changed payload' => [['active_clinic_id' => 3, 'user_id' => 10], ['email' => 'other@example.test'] + $base],
        'impersonation changed' => [['active_clinic_id' => 3, 'user_id' => 9, 'is_impersonating' => true, 'impersonated_clinic_id' => 3], $withEmail],
        'global mode changed' => [['active_clinic_id' => 3, 'user_id' => 9, 'global_mode' => true], $withEmail],
    ];
    foreach ($contextSwitches as $label => [$sessionState, $reqPayload]) {
        $GLOBALS['sess']->data = $sessionState + ['app_api_patient_registrations' => $GLOBALS['sess']->data['app_api_patient_registrations']];
        $switched = $call($reqPayload, $json + ['Idempotency-Key' => $key1]);
        check($switched->code === 409 && ($switched->body['error']['code'] ?? '') === 'idempotency_conflict', $label . ' 409');
        check(!isset($switched->body['data']), $label . ' no leak');
    }
    check(App\Models\PatientModel::$inserts === $insertsBeforeSwitch && App\Services\ActivityLogger::$logs === $logsBeforeSwitch, 'no insert or audit across context switches');

    // Switching back to the original clinic/actor/context replays safely without duplicating.
    $GLOBALS['sess']->data = ['active_clinic_id' => 3, 'user_id' => 9, 'app_api_patient_registrations' => $GLOBALS['sess']->data['app_api_patient_registrations']];
    $backHome = $call($withEmail, $json + ['Idempotency-Key' => $key1]);
    check($backHome->code === 200 && ($backHome->body['meta']['replayed'] ?? false) === true, 'return to original context replays');
    check(($backHome->body['data']['patient']['id'] ?? 0) === $k1Id, 'same patient replayed after switch back');
    check(App\Models\PatientModel::$inserts === $insertsBeforeSwitch && App\Services\ActivityLogger::$logs === $logsBeforeSwitch, 'no duplicate on switch back');

    // 7b. Shared phones with distinct keys create distinct patients; retrying each key preserves its own patient.
    $sharedKeyA = '1234567890123456'; // all-digit valid key also checks hash scoping avoids PHP int-key quirks
    $sharedKeyB = 'eeeeeeee-ffff-0000-1111-222222222222';
    $sharedA = $call($base, $json + ['Idempotency-Key' => $sharedKeyA]);
    $sharedB = $call($base, $json + ['Idempotency-Key' => $sharedKeyB]);
    check($sharedA->code === 201 && $sharedB->code === 201, 'shared phone distinct keys created');
    $sharedAId = (int) $sharedA->body['data']['patient']['id'];
    $sharedBId = (int) $sharedB->body['data']['patient']['id'];
    check($sharedAId !== $sharedBId, 'shared phone distinct keys not merged');
    $sharedAReplay = $call($base, $json + ['Idempotency-Key' => $sharedKeyA]);
    check($sharedAReplay->code === 200 && ($sharedAReplay->body['data']['patient']['id'] ?? 0) === $sharedAId, 'shared phone key A replays A');
    $sharedBConflict = $call(['first_name' => 'Sibling'] + $base, $json + ['Idempotency-Key' => $sharedKeyB]);
    check($sharedBConflict->code === 409 && ($sharedBConflict->body['error']['code'] ?? '') === 'idempotency_conflict', 'shared phone key B changed payload conflicts');

    // 7c. Keyless legacy request with same phone still creates a distinct patient.
    $keylessAfter = $call($base, $json);
    check($keylessAfter->code === 201 && (int) $keylessAfter->body['data']['patient']['id'] !== $sharedAId, 'keyless still creates distinct patient');

    // 8. Clean insert failure rolls back and does not burn the key.
    $key3 = 'bbbbbbbb-cccc-dddd-eeee-ffffffffffff';
    App\Models\PatientModel::$failInsert = true;
    $failed = $call($base, $json + ['Idempotency-Key' => $key3]);
    check($failed->code === 500, 'clean insert fail 500');
    App\Models\PatientModel::$failInsert = false;
    $recovered = $call($base, $json + ['Idempotency-Key' => $key3]);
    check($recovered->code === 201, 'key reusable after clean rollback');

    // 9. Uncertain commit keeps pending slot and blocks duplicate retry (and cross-clinic reuse) with 409.
    $key4 = 'cccccccc-dddd-eeee-ffff-000000000000';
    App\Models\PatientModel::$sharedDb->commitShouldFail = true;
    App\Models\PatientModel::$sharedDb->rollbackShouldFail = true;
    $insertsBefore = App\Models\PatientModel::$inserts;
    $uncertain = $call($base, $json + ['Idempotency-Key' => $key4]);
    check($uncertain->code === 409 && ($uncertain->body['error']['code'] ?? '') === 'request_unconfirmed', 'uncertain commit 409');
    App\Models\PatientModel::$sharedDb->commitShouldFail = false;
    App\Models\PatientModel::$sharedDb->rollbackShouldFail = false;
    App\Models\PatientModel::$sharedDb->transDepth = 0;
    App\Models\PatientModel::$sharedDb->healthy = true;
    $retryUncertain = $call($base, $json + ['Idempotency-Key' => $key4]);
    check($retryUncertain->code === 409 && ($retryUncertain->body['error']['code'] ?? '') === 'request_unconfirmed', 'pending blocks retry');
    $GLOBALS['sess']->data['active_clinic_id'] = 4;
    $retryUncertainOtherClinic = $call($base, $json + ['Idempotency-Key' => $key4]);
    check($retryUncertainOtherClinic->code === 409 && ($retryUncertainOtherClinic->body['error']['code'] ?? '') === 'idempotency_conflict', 'pending blocks cross-clinic reuse');
    check(!isset($retryUncertainOtherClinic->body['data']), 'no leak on cross-clinic pending conflict');
    $GLOBALS['sess']->data['active_clinic_id'] = 3;
    check(App\Models\PatientModel::$inserts === $insertsBefore + 1, 'no second insert after uncertain commit');

    // 10. Session replay map stays bounded to 64 entries shared FIFO across clinics/actors.
    // Documented limitation: once evicted, a client-supplied key is indistinguishable from a new key.
    $firstBoundedKey = '00000000-0000-0000-0000-000000000000';
    $firstBoundedId = null;
    for ($i = 0; $i < 75; $i++) {
        $k = sprintf('00000000-0000-0000-0000-%012d', $i);
        $r = $call($base, $json + ['Idempotency-Key' => $k]);
        check($r->code === 201, 'bounded insert ' . $i);
        if ($i === 0) {
            $firstBoundedId = (int) $r->body['data']['patient']['id'];
        }
    }
    check(count($GLOBALS['sess']->data['app_api_patient_registrations']) === 64, 'session bounded to 64');
    check(!array_key_exists(hash('sha256', $firstBoundedKey), $GLOBALS['sess']->data['app_api_patient_registrations']), 'oldest key evicted FIFO');
    $evictedRetry = $call($base, $json + ['Idempotency-Key' => $firstBoundedKey]);
    check($evictedRetry->code === 201 && (int) $evictedRetry->body['data']['patient']['id'] !== $firstBoundedId, 'documented limitation: evicted client key creates new row');

    echo "AppApi Patients::store idempotency, replay view gating, conflict, context isolation, shared phone, rollback, unconfirmed commit and bounding passed.\n";
}
