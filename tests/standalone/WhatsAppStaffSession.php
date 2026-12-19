<?php

declare(strict_types=1);

namespace App\Libraries {
    final class IonAuth
    {
        public bool $authenticated = true;
        public mixed $actor = '42';
        public function loggedIn(): bool { return $this->authenticated; }
        public function getUserId(): mixed { return $this->actor; }
    }
}

namespace CodeIgniter\Session {
    interface SessionInterface
    {
        public function get(string $key): mixed;
    }
}

namespace App\Models {
    final class ClinicUserModel
    {
        public ?array $row = ['id' => '51', 'user_id' => '42', 'clinic_id' => '7', 'role_id' => '19', 'status' => 'active'];
        public function getMembership(int $actor, int $clinic): ?array
        {
            return $this->row;
        }
    }
}

namespace {
    use App\Services\WhatsAppStaffAssistant;
    use App\Services\WhatsAppStaffSession;
    use App\Services\WhatsAppStaffStore;

    if (PHP_SAPI !== 'cli') exit;
    require __DIR__ . '/../_support/fixtures/WhatsAppStaffConnection.php';
    require __DIR__ . '/../../app/Services/WhatsAppOptOutText.php';
    require __DIR__ . '/../../app/Services/WhatsAppStaffText.php';
    require __DIR__ . '/../../app/Services/WhatsAppStaffStore.php';
    require __DIR__ . '/../../app/Services/WhatsAppStaffAssistant.php';
    require __DIR__ . '/../../app/Services/WhatsAppStaffSession.php';

    function check(bool $ok, string $label): void
    {
        if (!$ok) throw new RuntimeException($label);
    }

    $session = new class implements CodeIgniter\Session\SessionInterface {
        public array $data = ['global_mode' => false, 'active_clinic_id' => '7',
            'active_clinic_membership_id' => '51', 'active_clinic_role_id' => 19];
        public function get(string $key): mixed { return $this->data[$key] ?? null; }
    };
    $auth = new App\Libraries\IonAuth();
    $members = new App\Models\ClinicUserModel();
    $permissions = new App\Services\PermissionService();
    $adapter = new WhatsAppStaffSession($auth, $session, $members, $permissions);
    $selection = $adapter->confirm(7);
    check($selection() === ['verified' => true, 'actor' => 42, 'clinic' => 7], 'minimal selection');
    check(!$adapter->confirm(8)() && !$adapter->confirm(0)(), 'explicit clinic');
    $db = new CodeIgniter\Database\BaseConnection();
    $now = new DateTimeImmutable('2026-12-18T12:00:00Z');
    $number = '009876';
    $signed = false;
    $owners = [];
    $assistant = new WhatsAppStaffAssistant(new WhatsAppStaffStore($db), $permissions,
        new App\Models\RoleModel(), new App\Services\PlanGuard(), str_repeat('k', 32), $selection,
        function (array $row) use (&$signed, $number) {
            return ['signed' => $signed, 'clinic' => 7, 'sender' => $number, 'staffOnly' => true];
        },
        function () use (&$owners) { return $owners; }, fn () => $now, 60, 300, 10, 5, 3);
    check(!$assistant->begin($number), 'directory required');
    $owners[] = ['actor' => 42, 'clinic' => 7, 'clinicNow' => $now, 'patientMatches' => 0,
        'sender_digest' => $assistant->senderDigest($number), 'uniqueStaff' => true, 'clinicSelected' => true,
        'activeMember' => true, 'entitled' => true, 'enabled' => true, 'canReceive' => false];
    check(!$assistant->begin($number), 'consent required');
    $owners[0]['canReceive'] = true;
    $auth->authenticated = false;
    $invalid = $adapter->confirm(7);
    check(!$assistant->begin($number), 'logged out');
    $auth->authenticated = true;
    check(!$invalid(), 'failed confirmation stays invalid');
    $proof = $assistant->begin($number);
    check(is_string($proof), 'authenticated begin');
    $db->journal[1] = ['id' => 1, 'event_type' => 'message:text', 'provider_event_id' => 'fixture',
        'payload_json' => json_encode(['message' => ['id' => 'fixture', 'from' => $number,
            'type' => 'text', 'text' => ['body' => $proof]]], JSON_THROW_ON_ERROR)];
    check($assistant->inbound(1) === 'silent', 'unsigned');
    $signed = true;
    check($assistant->inbound(1) === 'linked', 'synthetic signed evidence');
    $initial = $session->data;
    $row = $members->row;
    $links = $db->links;
    foreach (['global_mode' => true, 'is_impersonating' => true, 'impersonated_clinic_id' => 7,
        'active_clinic_id' => '7x', 'active_clinic_role_id' => 20, 'active_clinic_membership_id' => null] as $key => $value) {
        $session->data[$key] = $value;
        check(!$assistant->disconnect($number), $key);
        $session->data = $initial;
    }
    foreach (['status' => 'inactive', 'role_id' => 20, 'clinic_id' => 8, 'user_id' => 43, 'id' => 52] as $key => $value) {
        $members->row[$key] = $value;
        check(!$assistant->disconnect($number), "membership $key");
        $members->row = $row;
    }
    $session->data['active_clinic_role_id'] = $members->row['role_id'] = 20;
    check(!$adapter->confirm(7)(), 'stale role disagrees with canonical permission service');
    $session->data = $initial;
    $members->row = $row;
    $permissions->active = false;
    check(!$assistant->disconnect($number), 'authority revoked');
    $permissions->active = true;
    $auth->actor = $members->row['user_id'] = 43;
    $session->data['active_clinic_membership_id'] = $members->row['id'] = 52;
    check(!$selection() && $adapter->confirm(7)()['actor'] === 43, 'reconfirm switched actor');
    $auth->actor = 42;
    $members->row = $row;
    $session->data = $initial;
    $session->data['active_clinic_id'] = 8;
    check(!$selection() && !$assistant->disconnect($number), 'clinic switch');
    check($db->links === $links, 'denials preserve link');
    $session->data = $initial;
    check($assistant->disconnect($number) && !$assistant->disconnect($number), 'disconnect once');
    echo "WhatsApp staff session passed\n";
}
