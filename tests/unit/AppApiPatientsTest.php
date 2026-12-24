<?php

namespace Tests\Unit;

use App\Models\IonAuthModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

final class AppApiPatientsTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected $db;
    private array $createdUsers = [];
    private array $createdClinics = [];
    private array $createdMemberships = [];
    private array $createdPlans = [];
    private array $createdSubscriptions = [];
    private array $createdRoles = [];
    private array $createdPermissions = [];
    private array $createdRolePermissions = [];
    private array $createdPatients = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = \Config\Database::connect();
        $this->withGuestSession();
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            if ($this->createdUsers !== []) {
                $this->db->table('activity_logs')->whereIn('user_id', $this->createdUsers)->delete();
            }
            $this->deleteRows('patients', $this->createdPatients);
            $this->deleteRows('clinic_subscriptions', $this->createdSubscriptions);
            $this->deleteRows('clinic_users', $this->createdMemberships);
            $this->deleteRows('role_permissions', $this->createdRolePermissions);
            $this->deleteRows('plans', $this->createdPlans);
            $this->deleteRows('clinics', $this->createdClinics);
            $this->deleteRows('users', $this->createdUsers);
            $this->deleteRows('roles', $this->createdRoles);
            $this->deleteRows('permissions', $this->createdPermissions);
        }

        $this->withGuestSession();
        parent::tearDown();
    }

    public function testPatientsListUnauthenticatedReturns401Json(): void
    {
        $response = $this->get('/app-api/v1/patients');

        $response->assertStatus(401);
        $this->assertSame('unauthenticated', $this->decode($response)['error']['code'] ?? null);
        $this->assertFalse($response->isRedirect());
    }

    public function testPatientsListWithoutActiveClinicReturns422Json(): void
    {
        [$user] = $this->createTenantFixture();

        $response = $this->withLoggedInSession($user)->get('/app-api/v1/patients');

        $response->assertStatus(422);
        $this->assertSame('tenant_context_missing', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientsListWithGlobalModeReturns403Json(): void
    {
        [$user, $clinic] = $this->createTenantFixture();

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic, 'global_mode' => true])
            ->get('/app-api/v1/patients');

        $response->assertStatus(403);
        $this->assertSame('tenant_plane_required', $this->decode($response)['error']['code'] ?? null);
    }

    public function testClinicSwitchCannotReplaceGlobalModeOrAnImpersonationVisit(): void
    {
        [$user, $clinic] = $this->createTenantFixture(false);
        $visited = $this->createClinic('active');
        foreach ([
            ['tenant_plane_required', ['global_mode' => true]],
            ['tenant_context_forbidden', ['is_impersonating' => true, 'impersonated_clinic_id' => $visited,
                'active_clinic_id' => $visited, 'impersonation_visit' => ['id' => str_repeat('a', 32)]]],
            ['tenant_context_forbidden', ['is_impersonating' => true]],
            ['tenant_context_forbidden', ['impersonated_clinic_id' => $visited]],
        ] as [$code, $state]) {
            $state += ['global_mode' => false, 'controlplane_return_clinic_id' => $clinic, 'user_permissions' => ['fixture']];
            $response = $this->withLoggedInSession($user, $state)
                ->postWithCsrf('/app-api/v1/clinic/switch', ['clinic_id' => $clinic]);
            $response->assertStatus(403);
            $this->assertFalse($response->isRedirect());
            $this->assertSame($code, $this->decode($response)['error']['code'] ?? null);
            foreach ($state + ['active_clinic_id' => null, 'active_clinic_membership_id' => null] as $key => $expected) {
                $this->assertSame($expected, session($key), $key);
            }
        }
    }

    public function testPatientsListWithoutPermissionReturns403Json(): void
    {
        [$user, $clinic] = $this->createTenantFixture(false);

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients');

        $response->assertStatus(403);
        $this->assertSame('forbidden', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientsListWithInactiveSubscriptionReturns403Json(): void
    {
        [$user, $clinic] = $this->createTenantFixture(true, 'paused');

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients');

        $response->assertStatus(403);
        $this->assertSame('subscription_inactive', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientsListReturnsOnlyActiveClinicPatients(): void
    {
        [$user, $clinic] = $this->createTenantFixture();
        $otherClinic = $this->createClinic('active');
        $visible = $this->createPatient($clinic, 'Visible', 'Patient');
        $this->createPatient($otherClinic, 'Hidden', 'Patient');

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients');

        $response->assertStatus(200);
        $json = $this->decode($response);
        $this->assertCount(1, $json['data']['patients']);
        $this->assertSame($visible, (int) $json['data']['patients'][0]['id']);
        $this->assertSame(1, (int) $json['meta']['pagination']['total']);
        $this->assertArrayHasKey('request_id', $json['meta']);
    }

    public function testPatientsListSupportsPaginationEnvelope(): void
    {
        [$user, $clinic] = $this->createTenantFixture();
        $this->createPatient($clinic, 'One', 'Patient');
        $this->createPatient($clinic, 'Two', 'Patient');

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients?per_page=1&page=2&sort=first_name&direction=asc');

        $response->assertStatus(200);
        $json = $this->decode($response);
        $this->assertCount(1, $json['data']['patients']);
        $this->assertSame(2, (int) $json['meta']['pagination']['page']);
        $this->assertSame(1, (int) $json['meta']['pagination']['per_page']);
        $this->assertSame(2, (int) $json['meta']['pagination']['total']);
        $this->assertSame('first_name', $json['meta']['sort']['field']);
    }

    public function testPatientsListRejectsUnsupportedSort(): void
    {
        [$user, $clinic] = $this->createTenantFixture();

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients?sort=clinic_id');

        $response->assertStatus(422);
        $this->assertSame('validation_failed', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientsListRejectsUnsupportedFilter(): void
    {
        [$user, $clinic] = $this->createTenantFixture();

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients?filter[clinic_id]=1');

        $response->assertStatus(422);
        $this->assertSame('validation_failed', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientDetailReturnsActiveClinicPatient(): void
    {
        [$user, $clinic] = $this->createTenantFixture();
        $patientId = $this->createPatient($clinic, 'Detail', 'Patient', [
            'alert_has_allergies' => 1,
            'alert_allergies_details' => 'Penicillin',
        ]);

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients/' . $patientId);

        $response->assertStatus(200);
        $json = $this->decode($response);
        $this->assertSame($patientId, (int) $json['data']['patient']['id']);
        $this->assertSame('Detail Patient', $json['data']['patient']['display_name']);
        $this->assertSame('allergies', $json['data']['patient']['medical']['alerts'][0]['code'] ?? null);
    }

    public function testPatientDetailCrossTenantReturns404(): void
    {
        [$user, $clinic] = $this->createTenantFixture();
        $otherClinic = $this->createClinic('active');
        $patientId = $this->createPatient($otherClinic, 'Other', 'Patient');

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients/' . $patientId);

        $response->assertStatus(404);
        $this->assertSame('not_found', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientDetailDoesNotLeakPrivateFields(): void
    {
        [$user, $clinic] = $this->createTenantFixture();
        $patientId = $this->createPatient($clinic, 'Safe', 'Patient');

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/app-api/v1/patients/' . $patientId);

        $response->assertStatus(200);
        $body = (string) $response->getJSON();
        $this->assertStringNotContainsString('clinic_id', $body);
        $this->assertStringNotContainsString('active_clinic_id', $body);
        $this->assertStringNotContainsString('file_path', $body);
        $this->assertStringNotContainsString('password', $body);
        $this->assertStringNotContainsString('writable/uploads', $body);
        $this->assertStringNotContainsString('public/uploads', $body);
    }

    public function testApiV1PatientsBehaviorRemainsStateless(): void
    {
        [$user, $clinic] = $this->createTenantFixture();

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->get('/api/v1/patients');

        $response->assertStatus(401);
        $this->assertSame('unauthenticated', $this->decode($response)['error']['code'] ?? null);
    }

    public function testWebPatientRouteStillRedirectsForGuest(): void
    {
        $response = $this->get('/patients');

        $this->assertTrue($response->isRedirect());
    }

    public function testPatientCreateWithoutCsrfReturns419Json(): void
    {
        $response = $this->post('/app-api/v1/patients', [
            'first_name' => 'No',
            'last_name' => 'Csrf',
        ]);

        $response->assertStatus(419);
        $this->assertSame('csrf_failed', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientCreateUnauthenticatedWithValidCsrfReturns401Json(): void
    {
        $response = $this->postWithCsrf('/app-api/v1/patients', [
            'first_name' => 'Guest',
            'last_name' => 'Patient',
        ]);

        $response->assertStatus(401);
        $this->assertSame('unauthenticated', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientCreateWithoutActiveClinicReturns422Json(): void
    {
        [$user] = $this->createTenantFixture(['view', 'create']);

        $response = $this
            ->withLoggedInSession($user)
            ->postWithCsrf('/app-api/v1/patients', $this->validPatientPayload());

        $response->assertStatus(422);
        $this->assertSame('tenant_context_missing', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientCreateWithoutCreatePermissionReturns403Json(): void
    {
        [$user, $clinic] = $this->createTenantFixture(['view']);
        $before = (int) $this->db->table('patients')->where('clinic_id', $clinic)->countAllResults();

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->postWithCsrf('/app-api/v1/patients', $this->validPatientPayload());

        $response->assertStatus(403);
        $this->assertSame('forbidden', $this->decode($response)['error']['code'] ?? null);
        $after = (int) $this->db->table('patients')->where('clinic_id', $clinic)->countAllResults();
        $this->assertSame($before, $after);
    }

    public function testPatientCreateValidationFailureReturns422WithFieldErrors(): void
    {
        [$user, $clinic] = $this->createTenantFixture(['view', 'create']);

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->postWithCsrf('/app-api/v1/patients', [
                'first_name' => 'A',
                'email' => 'not-an-email',
            ]);

        $response->assertStatus(422);
        $json = $this->decode($response);
        $this->assertSame('validation_failed', $json['error']['code'] ?? null);
        $this->assertArrayHasKey('first_name', $json['error']['details']['fields'] ?? []);
        $this->assertArrayHasKey('last_name', $json['error']['details']['fields'] ?? []);
        $this->assertArrayHasKey('email', $json['error']['details']['fields'] ?? []);
    }

    public function testPatientCreateForcesActiveClinicAndIgnoresProtectedFields(): void
    {
        [$user, $clinic] = $this->createTenantFixture(['view', 'create']);
        $otherClinic = $this->createClinic('active');
        $payload = $this->validPatientPayload([
            'clinic_id' => $otherClinic,
            'patient_id' => 'CLIENT-SHOULD-NOT-WIN',
            'created_by' => 999999,
            'file_path' => 'writable/uploads/private.pdf',
        ]);

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->postWithCsrf('/app-api/v1/patients', $payload);

        $response->assertStatus(201);
        $json = $this->decode($response);
        $id = (int) ($json['data']['patient']['id'] ?? 0);
        $this->assertGreaterThan(0, $id);
        $this->createdPatients[] = $id;
        $this->assertArrayHasKey('csrf', $json['meta']);

        $row = $this->db->table('patients')->where('id', $id)->get()->getRowArray();
        $this->assertSame($clinic, (int) $row['clinic_id']);
        $this->assertNotSame('CLIENT-SHOULD-NOT-WIN', $row['patient_id']);
        $this->assertSame((int) $user['id'], (int) $row['created_by']);
        $this->assertSame('active', $row['status']);

        $body = (string) $response->getJSON();
        $this->assertStringNotContainsString('clinic_id', $body);
        $this->assertStringNotContainsString('file_path', $body);
        $this->assertStringNotContainsString('password', $body);
        $this->assertStringNotContainsString('writable/uploads', $body);
    }

    public function testPatientCreateIdempotentReplayWithholdsDetailsAfterPermissionRevocation(): void
    {
        [$user, $clinic, $role] = $this->createTenantFixture(['view', 'create']);
        $viewPermissionId = $this->permissionId('patients', 'view');

        $selected = $this
            ->withLoggedInSession($user)
            ->postWithCsrf('/app-api/v1/clinic/switch', ['clinic_id' => $clinic]);
        $selected->assertStatus(200);
        $this->assertSame($clinic, (int) ($this->decode($selected)['data']['active_clinic']['id'] ?? 0));

        $key = 'idemp-revoke-' . bin2hex(random_bytes(8));
        $headers = ['Idempotency-Key' => $key];
        $payload = $this->validPatientPayload();
        $countPatients = fn (): int => (int) $this->db->table('patients')->where('clinic_id', $clinic)->countAllResults();
        $countAudits = fn (): int => (int) $this->db->table('activity_logs')
            ->where('clinic_id', $clinic)
            ->where('user_id', $user['id'])
            ->countAllResults();

        $this->assertSame(0, $countPatients());

        $created = $this
            ->withSession(session()->get())
            ->postWithCsrf('/app-api/v1/patients', $payload, $headers);
        $created->assertStatus(201);
        $createdJson = $this->decode($created);
        $patientId = (int) ($createdJson['data']['patient']['id'] ?? 0);
        $this->assertGreaterThan(0, $patientId);
        $this->createdPatients[] = $patientId;
        $this->assertSame(1, $countPatients());
        $auditsAfterCreate = $countAudits();

        $editedEmail = 'edited-' . bin2hex(random_bytes(3)) . '@example.test';
        $editedFields = [
            'first_name' => 'EditedFirst',
            'last_name' => 'EditedLast',
            'phone' => '0599999999',
            'email' => $editedEmail,
            'city' => 'EditedCity',
            'medical_history' => 'Private medical history update',
            'allergies' => 'Severe penicillin allergy',
            'alert_has_allergies' => 1,
            'alert_allergies_details' => 'Anaphylaxis risk',
            'insurance_provider' => 'Private Insurer Co',
            'insurance_number' => 'INS-99887766',
            'notes' => 'Confidential staff note',
        ];
        $this->assertTrue($this->db->table('patients')->where('id', $patientId)->where('clinic_id', $clinic)->update($editedFields));
        $row = $this->db->table('patients')->where('id', $patientId)->get()->getRowArray();
        $this->assertSame((int) $user['id'], (int) ($row['created_by'] ?? 0));

        // Duplicate replay while patients:view is still granted returns updated details without creating a second row or audit.
        $replayWithView = $this
            ->withSession(session()->get())
            ->postWithCsrf('/app-api/v1/patients', $payload, $headers);
        $replayWithView->assertStatus(200);
        $replayWithViewJson = $this->decode($replayWithView);
        $this->assertTrue($replayWithViewJson['meta']['replayed'] ?? false);
        $this->assertArrayHasKey('csrf', $replayWithViewJson['meta']);
        $this->assertSame($patientId, (int) ($replayWithViewJson['data']['patient']['id'] ?? 0));
        $this->assertSame('Private medical history update', $replayWithViewJson['data']['patient']['medical']['medical_history'] ?? null);
        $this->assertSame('INS-99887766', $replayWithViewJson['data']['patient']['insurance']['number'] ?? null);
        $this->assertSame('Confidential staff note', $replayWithViewJson['data']['patient']['notes'] ?? null);
        $this->assertSame(1, $countPatients());
        $this->assertSame($auditsAfterCreate, $countAudits());

        // Revoke patients:view in DB while keeping patients:create, and confirm the read route denies access.
        $this->db->table('role_permissions')
            ->where('role_id', $role)
            ->where('permission_id', $viewPermissionId)
            ->delete();

        $deniedShow = $this
            ->withSession(session()->get())
            ->withHeaders(['Accept' => 'application/json'])
            ->get('/app-api/v1/patients/' . $patientId);
        $deniedShow->assertStatus(403);
        $this->assertSame('forbidden', $this->decode($deniedShow)['error']['code'] ?? null);

        // Duplicate replay after revocation returns minimal {id} recovery and withholds all private/updated fields.
        $replayWithoutView = $this
            ->withSession(session()->get())
            ->postWithCsrf('/app-api/v1/patients', $payload, $headers);
        $replayWithoutView->assertStatus(200);
        $replayWithoutViewJson = $this->decode($replayWithoutView);
        $this->assertTrue($replayWithoutViewJson['meta']['replayed'] ?? false);
        $this->assertArrayHasKey('csrf', $replayWithoutViewJson['meta']);
        $this->assertSame(['id' => $patientId], $replayWithoutViewJson['data']['patient'] ?? null);

        $body = (string) $replayWithoutView->getJSON();
        foreach ([
            'EditedFirst',
            'EditedLast',
            '0599999999',
            $editedEmail,
            'EditedCity',
            'Private medical history update',
            'Severe penicillin allergy',
            'Anaphylaxis risk',
            'Private Insurer Co',
            'INS-99887766',
            'Confidential staff note',
            (string) $row['patient_id'],
            'medical_history',
            'insurance',
            'notes',
            'allergies',
            'timestamps',
            'patient_number',
            'status',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body);
        }

        $this->assertSame(1, $countPatients());
        $this->assertSame($auditsAfterCreate, $countAudits());
    }

    public function testPatientCreateIdempotentReplayBlocksClinicSwitchAndPreservesOriginalClinic(): void
    {
        [$user, $clinicA, $role] = $this->createTenantFixture(['view', 'create']);
        $clinicB = $this->createClinic('active');
        $planB = $this->createPlan();
        $this->createMembership($user['id'], $clinicB, $role);
        $this->createSubscription($clinicB, $planB, 'active');

        $countPatients = fn (int $clinicId): int => (int) $this->db->table('patients')->where('clinic_id', $clinicId)->countAllResults();
        $countAudits = fn (int $clinicId): int => (int) $this->db->table('activity_logs')
            ->where('clinic_id', $clinicId)
            ->where('user_id', $user['id'])
            ->countAllResults();

        $selectA = $this
            ->withLoggedInSession($user)
            ->postWithCsrf('/app-api/v1/clinic/switch', ['clinic_id' => $clinicA]);
        $selectA->assertStatus(200);
        $this->assertSame($clinicA, (int) ($this->decode($selectA)['data']['active_clinic']['id'] ?? 0));

        $key = 'idemp-switch-' . bin2hex(random_bytes(8));
        $headers = ['Idempotency-Key' => $key];
        $payload = $this->validPatientPayload();

        $created = $this
            ->withSession(session()->get())
            ->postWithCsrf('/app-api/v1/patients', $payload, $headers);
        $created->assertStatus(201);
        $patientId = (int) ($this->decode($created)['data']['patient']['id'] ?? 0);
        $this->assertGreaterThan(0, $patientId);
        $this->createdPatients[] = $patientId;
        $row = $this->db->table('patients')->where('id', $patientId)->get()->getRowArray();
        $this->assertSame(1, $countPatients($clinicA));
        $this->assertSame(0, $countPatients($clinicB));
        $auditsInA = $countAudits($clinicA);
        $this->assertSame(0, $countAudits($clinicB));

        // Switch to a second authorized clinic through the real switch route and retry the same key.
        $switchToB = $this
            ->withSession(session()->get())
            ->postWithCsrf('/app-api/v1/clinic/switch', ['clinic_id' => $clinicB]);
        $switchToB->assertStatus(200);
        $this->assertSame($clinicB, (int) ($this->decode($switchToB)['data']['active_clinic']['id'] ?? 0));

        $conflict = $this
            ->withSession(session()->get())
            ->postWithCsrf('/app-api/v1/patients', $payload, $headers);
        $conflict->assertStatus(409);
        $conflictJson = $this->decode($conflict);
        $this->assertSame('idempotency_conflict', $conflictJson['error']['code'] ?? null);
        $this->assertArrayNotHasKey('data', $conflictJson);
        $conflictBody = (string) $conflict->getJSON();
        foreach ([
            (string) $row['patient_id'],
            (string) $payload['email'],
            (string) $payload['phone'],
            (string) $payload['insurance_number'],
            (string) $payload['notes'],
        ] as $leaked) {
            $this->assertStringNotContainsString($leaked, $conflictBody);
        }
        $this->assertSame(1, $countPatients($clinicA));
        $this->assertSame(0, $countPatients($clinicB));
        $this->assertSame($auditsInA, $countAudits($clinicA));
        $this->assertSame(0, $countAudits($clinicB));

        // Switching back to the original clinic/membership/actor context replays the original record safely.
        $switchBackA = $this
            ->withSession(session()->get())
            ->postWithCsrf('/app-api/v1/clinic/switch', ['clinic_id' => $clinicA]);
        $switchBackA->assertStatus(200);
        $this->assertSame($clinicA, (int) ($this->decode($switchBackA)['data']['active_clinic']['id'] ?? 0));

        $replayed = $this
            ->withSession(session()->get())
            ->postWithCsrf('/app-api/v1/patients', $payload, $headers);
        $replayed->assertStatus(200);
        $replayedJson = $this->decode($replayed);
        $this->assertTrue($replayedJson['meta']['replayed'] ?? false);
        $this->assertSame($patientId, (int) ($replayedJson['data']['patient']['id'] ?? 0));
        $this->assertSame(1, $countPatients($clinicA));
        $this->assertSame(0, $countPatients($clinicB));
        $this->assertSame($auditsInA, $countAudits($clinicA));
        $this->assertSame(0, $countAudits($clinicB));
    }

    public function testPatientPatchWithoutCsrfReturns419Json(): void
    {
        $response = $this->patch('/app-api/v1/patients/1', [
            'first_name' => 'No',
        ]);

        $response->assertStatus(419);
        $this->assertSame('csrf_failed', $this->decode($response)['error']['code'] ?? null);
    }

    public function testPatientPatchWithoutEditPermissionReturns403Json(): void
    {
        [$user, $clinic] = $this->createTenantFixture(['view']);
        $patientId = $this->createPatient($clinic, 'Readonly', 'Patient');
        $before = $this->db->table('patients')->where('id', $patientId)->get()->getRowArray();

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->patchWithCsrf('/app-api/v1/patients/' . $patientId, [
                'first_name' => 'Blocked',
            ]);

        $response->assertStatus(403);
        $this->assertSame('forbidden', $this->decode($response)['error']['code'] ?? null);
        $after = $this->db->table('patients')->where('id', $patientId)->get()->getRowArray();
        $this->assertSame($before['first_name'], $after['first_name']);
    }

    public function testPatientPatchUpdatesOnlyAllowlistedFields(): void
    {
        [$user, $clinic] = $this->createTenantFixture(['view', 'edit']);
        $otherClinic = $this->createClinic('active');
        $code = 'PT' . bin2hex(random_bytes(4));
        $patientId = $this->createPatient($clinic, 'Before', 'Patient', [
            'patient_id' => $code,
            'created_by' => 321,
        ]);

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->patchWithCsrf('/app-api/v1/patients/' . $patientId, [
                'first_name' => 'After',
                'medical_history' => 'App history',
                'allergies' => 'App allergy',
                'city' => 'Hebron',
                'clinic_id' => $otherClinic,
                'patient_id' => 'CLIENT-SHOULD-NOT-WIN',
                'created_by' => 999999,
                'file_path' => 'writable/uploads/private.pdf',
            ]);

        $response->assertStatus(200);
        $json = $this->decode($response);
        $this->assertSame('After', $json['data']['patient']['first_name'] ?? null);
        $this->assertSame('Hebron', $json['data']['patient']['city'] ?? null);
        $this->assertArrayHasKey('csrf', $json['meta']);

        $row = $this->db->table('patients')->where('id', $patientId)->get()->getRowArray();
        $this->assertSame($clinic, (int) $row['clinic_id']);
        $this->assertSame($code, $row['patient_id']);
        $this->assertSame(321, (int) $row['created_by']);
        $this->assertSame('After', $row['first_name']);
        $this->assertSame('App history', $row['medical_history']);
        $this->assertSame('App allergy', $row['allergies']);
    }

    public function testPatientPatchChecksReviewedRowAndKeepsLegacyWrites(): void
    {
        [$user, $clinic] = $this->createTenantFixture(['view', 'edit']);
        $id = $this->createPatient($clinic, 'Before', 'Patient');
        $path = '/app-api/v1/patients/' . $id;
        $client = fn () => $this->withLoggedInSession($user, ['active_clinic_id' => $clinic]);
        $detail = $client()->get($path);
        $detail->assertStatus(200);
        $tag = $detail->response()->getHeaderLine('ETag');
        self::assertMatchesRegularExpression('/^"[a-f0-9]{64}"$/D', $tag);

        $client()->patchWithCsrf($path, ['medical_history' => 'Current'], $tag)->assertStatus(200);
        $failed = $client()->patchWithCsrf($path, ['medical_history' => 'Stale'], $tag);
        $failed->assertStatus(412);
        self::assertSame('precondition_failed', $this->decode($failed)['error']['code']);
        self::assertArrayNotHasKey('data', $this->decode($failed));
        $legacy = $client()->patchWithCsrf($path, ['first_name' => 'After']);
        $legacy->assertStatus(200);
        self::assertSame('Current', $this->decode($legacy)['data']['patient']['medical']['medical_history']);
    }

    public function testBearerDetailValidatorsProtectPutAndFinanceDelete(): void
    {
        [$user, $clinic, $role] = $this->createTenantFixture(false);
        foreach (['appointments', 'finance'] as $module) {
            foreach (['view', 'edit', 'delete'] as $action) {
                $this->assignPermission($role, $this->permissionId($module, $action));
            }
        }
        $patient = $this->createPatient($clinic, 'Review', 'Patient');
        $token = (new \App\Models\ApiTokenModel())->generateToken($user['id'], 'conditional-writes');
        $headers = ['Authorization' => 'Bearer ' . $token, 'X-Clinic-Id' => (string) $clinic, 'Content-Type' => 'application/json'];
        $suffix = bin2hex(random_bytes(5));
        $rows = [
            'appointments' => [
                'appointment_id' => 'APT' . $suffix, 'patient_id' => $patient, 'status' => 'completed',
                'appointment_date' => '2026-01-05', 'appointment_time' => '10:00:00', 'duration' => 30,
                'appointment_type' => 'consultation', 'chair_name' => 'Test',
            ],
            'finances' => [
                'transaction_id' => 'EXP' . $suffix, 'transaction_type' => 'expense',
                'amount' => '10.00', 'total_amount' => '10.00', 'balance_due' => '10.00',
                'amount_paid' => '0.00', 'payment_status' => 'pending', 'payment_method' => 'cash',
                'currency' => 'ILS', 'transaction_date' => '2026-01-05', 'description' => 'Test expense',
            ],
        ];
        try {
            foreach ($rows as $table => $row) {
                self::assertTrue($this->db->table($table)->insert($row + ['clinic_id' => $clinic, 'created_by' => $user['id']]));
                $id = (int) $this->db->insertID();
                $path = '/api/v1/' . $table . '/' . $id;
                $read = $this->withHeaders($headers)->withBody('')->get($path);
                $read->assertStatus(200);
                self::assertArrayNotHasKey('clinic_id', $this->decode($read));
                $tag = $read->response()->getHeaderLine('ETag');
                self::assertMatchesRegularExpression('/^"[a-f0-9]{64}"$/D', $tag);
                $conditional = $headers + ['If-Match' => $tag];
                $this->withHeaders($conditional)->withBody('{"notes":"Current"}')->put($path)->assertStatus(200);
                $audits = fn () => $this->db->table('activity_logs')->where('clinic_id', $clinic)
                    ->where('user_id', $user['id'])->where('action', 'update')->countAllResults();
                $before = $audits();
                $failed = $this->withHeaders($conditional)->withBody('{"notes":"Stale"}')->put($path);
                $failed->assertStatus(412);
                self::assertSame('PRECONDITION_FAILED', $this->decode($failed)['error']);
                self::assertSame($before, $audits());
                self::assertSame('Current', $this->db->table($table)->where('id', $id)->get()->getRowArray()['notes']);
                $this->withHeaders($headers)->withBody('{"notes":"Legacy"}')->put($path)->assertStatus(200);
                $this->withHeaders($conditional)->withBody('')->delete($path)->assertStatus($table === 'finances' ? 412 : 405);
                $fresh = $this->withHeaders($headers)->get($path);
                $fresh->assertStatus(200);
                self::assertSame('Legacy', $this->decode($fresh)['notes']);
                if ($table === 'finances') {
                    $current = $fresh->response()->getHeaderLine('ETag');
                    // A new link alone must invalidate the reviewed draft, before deletion policy runs.
                    $link = ['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $id];
                    self::assertTrue($this->db->table('file_attachments')->insert($link + [
                        'purpose' => 'attachment', 'file_name' => 'proof.png', 'original_name' => 'proof.png',
                        'file_path' => "clinic_$clinic/proof.png", 'mime_type' => 'image/png',
                        'file_size' => 1, 'file_hash' => md5('x'), 'created_by' => $user['id'],
                    ]));
                    $fileId = $this->db->insertID();
                    try {
                        $this->withHeaders($headers + ['If-Match' => $current])->delete($path)->assertStatus(412);
                        $this->withHeaders($headers)->delete($path)->assertStatus(400);
                    } finally {
                        $this->db->table('file_attachments')->where($link)->where('id', $fileId)->delete();
                    }
                    $this->withHeaders($headers + ['If-Match' => $current])->delete($path)->assertStatus(200);
                    $this->withHeaders($conditional)->delete($path)->assertStatus(404);
                }
            }
        } finally {
            foreach (array_keys($rows) as $table) {
                $this->db->table($table)->where('clinic_id', $clinic)->where('created_by', $user['id'])->delete();
            }
            $this->db->table('api_tokens')->where('user_id', $user['id'])->delete();
        }
    }

    public function testPatientPatchCrossTenantReturns404(): void
    {
        [$user, $clinic] = $this->createTenantFixture(['view', 'edit']);
        $otherClinic = $this->createClinic('active');
        $patientId = $this->createPatient($otherClinic, 'Other', 'Patient');
        $before = $this->db->table('patients')->where('id', $patientId)->get()->getRowArray();

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->patchWithCsrf('/app-api/v1/patients/' . $patientId, [
                'first_name' => 'Blocked',
            ]);

        $response->assertStatus(404);
        $this->assertSame('not_found', $this->decode($response)['error']['code'] ?? null);
        $after = $this->db->table('patients')->where('id', $patientId)->get()->getRowArray();
        $this->assertSame($before['first_name'], $after['first_name']);
        $this->assertSame($otherClinic, (int) $after['clinic_id']);
    }

    public function testPatientPatchValidationFailureReturns422(): void
    {
        [$user, $clinic] = $this->createTenantFixture(['view', 'edit']);
        $patientId = $this->createPatient($clinic, 'Valid', 'Patient');

        $response = $this
            ->withLoggedInSession($user, ['active_clinic_id' => $clinic])
            ->patchWithCsrf('/app-api/v1/patients/' . $patientId, [
                'email' => 'bad-email',
                'gender' => 'robot',
            ]);

        $response->assertStatus(422);
        $json = $this->decode($response);
        $this->assertSame('validation_failed', $json['error']['code'] ?? null);
        $this->assertArrayHasKey('email', $json['error']['details']['fields'] ?? []);
        $this->assertArrayHasKey('gender', $json['error']['details']['fields'] ?? []);
    }

    private function createTenantFixture($permissions = true, string $subscriptionStatus = 'active'): array
    {
        $user = $this->createUser();
        $clinic = $this->createClinic('active');
        $plan = $this->createPlan();
        $role = $this->createRole();

        $actions = [];
        if ($permissions === true) {
            $actions = ['view'];
        } elseif (is_array($permissions)) {
            $actions = $permissions;
        }

        foreach ($actions as $action) {
            $this->assignPermission($role, $this->permissionId('patients', (string) $action));
        }

        $this->createMembership($user['id'], $clinic, $role);
        $this->createSubscription($clinic, $plan, $subscriptionStatus);

        return [$user, $clinic, $role];
    }

    private function validPatientPayload(array $extra = []): array
    {
        $suffix = bin2hex(random_bytes(3));

        return array_merge([
            'first_name' => 'Create',
            'last_name' => 'Patient',
            'email' => 'create-' . $suffix . '@example.test',
            'phone' => '059' . random_int(1000000, 9999999),
            'date_of_birth' => '1985-05-10',
            'gender' => 'female',
            'city' => 'Ramallah',
            'alert_has_allergies' => true,
            'alert_allergies_details' => 'Penicillin',
            'insurance_provider' => 'Clinic Plan',
            'insurance_number' => 'INS-' . strtoupper($suffix),
            'notes' => 'Created through App API test',
        ], $extra);
    }

    private function createUser(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $email = 'app-api-patient-' . $suffix . '@example.test';
        $password = (new IonAuthModel())->hashPassword('secret123', $email);

        $this->db->table('users')->insert([
            'ip_address' => '127.0.0.1',
            'username' => $email,
            'password' => $password,
            'email' => $email,
            'active' => 1,
            'first_name' => 'Patient',
            'last_name' => 'Tester',
            'created_on' => time(),
            'last_login' => time(),
        ]);

        $id = (int) $this->db->insertID();
        $this->createdUsers[] = $id;

        return ['id' => $id, 'email' => $email];
    }

    private function createClinic(string $status): int
    {
        $suffix = bin2hex(random_bytes(5));
        $now = date('Y-m-d H:i:s');

        $this->db->table('clinics')->insert([
            'name' => 'App API Patients Clinic ' . $suffix,
            'slug' => 'app-api-patients-' . $suffix,
            'uuid' => $suffix . '-patients-test',
            'status' => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdClinics[] = $id;

        return $id;
    }

    private function createRole(): int
    {
        $now = date('Y-m-d H:i:s');
        $slug = 'app-api-patient-role-' . bin2hex(random_bytes(5));
        $this->db->table('roles')->insert([
            'name' => $slug,
            'slug' => $slug,
            'description' => 'App API patients test role',
            'is_active' => 1,
            'is_system' => 0,
            'is_doctor' => 0,
            'created_by' => 1,
            'created_at' => $now,
            'updated_at' => $now,
            'is_medical' => 0,
            'clinic_id' => null,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdRoles[] = $id;

        return $id;
    }

    private function createMembership(int $userId, int $clinicId, int $roleId): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clinic_users')->insert([
            'clinic_id' => $clinicId,
            'user_id' => $userId,
            'role_id' => $roleId,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdMemberships[] = $id;

        return $id;
    }

    private function createPlan(): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('plans')->insert([
            'name' => 'App API Patients Plan ' . bin2hex(random_bytes(4)),
            'status' => 'active',
            'features_json' => json_encode([]),
            'limits_json' => json_encode([]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdPlans[] = $id;

        return $id;
    }

    private function createSubscription(int $clinicId, int $planId, string $status): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->table('clinic_subscriptions')->insert([
            'clinic_id' => $clinicId,
            'plan_id' => $planId,
            'status' => $status,
            'start_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'end_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdSubscriptions[] = $id;

        return $id;
    }

    private function createPatient(int $clinicId, string $firstName, string $lastName, array $extra = []): int
    {
        $now = date('Y-m-d H:i:s');
        $suffix = bin2hex(random_bytes(3));
        $data = array_merge([
            'clinic_id' => $clinicId,
            'patient_id' => 'PATTEST' . strtoupper($suffix),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => strtolower($firstName) . '-' . $suffix . '@example.test',
            'phone' => '059' . random_int(1000000, 9999999),
            'date_of_birth' => '1990-01-01',
            'gender' => 'other',
            'city' => 'Ramallah',
            'status' => 'active',
            'medical_history' => null,
            'allergies' => null,
            'notes' => null,
            'created_by' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], $extra);

        $this->db->table('patients')->insert($data);

        $id = (int) $this->db->insertID();
        $this->createdPatients[] = $id;

        return $id;
    }

    private function permissionId(string $module, string $action): int
    {
        $row = $this->db->table('permissions')
            ->select('id')
            ->where('module', $module)
            ->where('action', $action)
            ->get()
            ->getRowArray();

        if ($row) {
            return (int) $row['id'];
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('permissions')->insert([
            'module' => $module,
            'action' => $action,
            'name' => $module . ':' . $action,
            'description' => 'Test permission',
            'category' => $module,
            'is_system' => 0,
            'sort_order' => 999,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdPermissions[] = $id;

        return $id;
    }

    private function assignPermission(int $roleId, int $permissionId): int
    {
        $this->db->table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'granted' => 1,
        ]);

        $id = (int) $this->db->insertID();
        $this->createdRolePermissions[] = $id;

        return $id;
    }

    private function withLoggedInSession(array $user, array $extra = []): self
    {
        $values = array_merge([
            'identity' => $user['email'],
            'email' => $user['email'],
            'user_id' => $user['id'],
            'last_check' => time(),
            'global_mode' => false,
        ], $extra);

        $_SESSION = $values;
        session()->set($values);

        return $this->withSession($values);
    }

    private function withGuestSession(): self
    {
        $_SESSION = [];
        session()->remove([
            'identity',
            'email',
            'user_id',
            'last_check',
            'global_mode',
            'active_clinic_id',
            'active_clinic_role_id',
            'active_clinic_membership_id',
            'user_permissions',
        ]);

        return $this->withSession([]);
    }

    private function postWithCsrf(string $path, array $data, array $extraHeaders = [])
    {
        $security = service('security');
        $securityConfig = config('Security');
        $tokenName = (string) $securityConfig->tokenName;
        $tokenHash = (string) $security->getHash();
        $cookieName = (string) $securityConfig->cookieName;

        return $this
            ->withHeaders(array_merge([
                'Accept' => 'application/json',
                'Cookie' => $cookieName . '=' . $tokenHash,
                'X-CSRF-TOKEN' => $tokenHash,
            ], $extraHeaders))
            ->post($path, array_merge($data, [$tokenName => $tokenHash]));
    }

    private function patchWithCsrf(string $path, array $data, ?string $tag = null)
    {
        $security = service('security');
        $securityConfig = config('Security');
        $tokenName = (string) $securityConfig->tokenName;
        $tokenHash = (string) $security->getHash();
        $cookieName = (string) $securityConfig->cookieName;

        return $this
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Cookie' => $cookieName . '=' . $tokenHash,
                'X-CSRF-TOKEN' => $tokenHash,
            ] + ($tag === null ? [] : ['If-Match' => $tag]))
            ->withBody(json_encode($data))
            ->patch($path, [$tokenName => $tokenHash]);
    }

    private function decode($response): array
    {
        $json = json_decode((string) $response->getJSON(), true);
        $this->assertIsArray($json);

        return $json;
    }

    private function deleteRows(string $table, array $ids): void
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
        if ($ids === []) {
            return;
        }

        $this->db->table($table)->whereIn('id', $ids)->delete();
    }
}
