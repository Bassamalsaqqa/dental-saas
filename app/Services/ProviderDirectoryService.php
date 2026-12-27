<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;


class ProviderDirectoryService
{
    protected BaseConnection $db;

    public static function isDoctorRole(string $slug, int $doctorFlag): bool
    {
        return in_array($slug, ['doctor', 'senior_doctor'], true) || $doctorFlag === 1;
    }

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function isSchemaReady(): bool
    {
        return $this->db->tableExists('clinic_provider_profiles')
            && $this->db->fieldExists('provider_user_id', 'appointments');
    }

    public function bookingSchemaReady(): bool
    {
        return $this->isSchemaReady() && (new ClinicRoomSchema($this->db))->isReady();
    }

    /**
     * List all eligible providers for a clinic.
     * Exclude super_admin/foreign/inactive roles, inactive memberships/clinics.
     * Canonical doctors auto-eligible without profile.
     */
    public function listForClinic(int $clinicId, bool $forUpdate = false, ?int $onlyUserId = null): array
    {
        if ($clinicId <= 0) {
            return [];
        }

        $schemaReady = $this->isSchemaReady();

        if (!$schemaReady) {
            throw new \RuntimeException('DYNAMIC_SCHEDULING_SCHEMA_NOT_READY: Dynamic doctor scheduling is enabled but database schema is missing.');
        }

        return $this->fetchProvidersForClinic($clinicId, $schemaReady, $forUpdate, $onlyUserId);
    }

    public function bookableStaffIds(int $clinicId, array $ids): array
    {
        if (!$ids || $clinicId <= 0 || !$this->isSchemaReady()) {
            return [];
        }
        return array_column($this->fetchProvidersForClinic($clinicId, true, false, $ids), 'user_id');
    }

    /** Check the same provider criteria before restoring an inactive membership. */
    public function qualifiesForReturn(int $clinicId, int $userId, bool $forUpdate): bool
    {
        return $clinicId > 0 && $userId > 0 && $this->isSchemaReady()
            && $this->fetchProvidersForClinic($clinicId, true, $forUpdate, $userId, 'inactive') !== [];
    }

    /** The account and membership are already locked. Avoid upgrading a shared actor role. */
    public function bookableForAccountChange(int $clinicId, int $userId): bool
    {
        return $this->isSchemaReady()
            && $this->fetchProvidersForClinic($clinicId, true, true, $userId, shared: true) !== [];
    }

    private function fetchProvidersForClinic(int $clinicId, bool $schemaReady, bool $forUpdate = false, int|array|null $onlyUserId = null, string $membershipStatus = 'active', bool $shared = false): array
    {
        // A locking lookup keeps the existing lock set and order. Ordinary reads check standing in the roster query.
        if ($forUpdate && !$this->db->table('clinics')->select('id')->where('id', $clinicId)
            ->where('status', 'active')->get()->getRowArray()) {
            return [];
        }

        $builder = $this->db->table('clinic_users')
            ->select('
                users.id as user_id,
                users.first_name,
                users.last_name,
                users.email,
                clinic_users.role_id,
                roles.name as role_name,
                roles.slug as role_slug,
                roles.is_doctor,
                roles.is_medical,
                roles.is_active as role_is_active,
                roles.clinic_id as role_clinic_id
            ')
            ->join('users', 'users.id = clinic_users.user_id', 'inner')
            ->join('roles', 'roles.id = clinic_users.role_id', 'inner')
            ->where('clinic_users.clinic_id', $clinicId)
            ->where('clinic_users.status', $membershipStatus)
            ->where('roles.is_active', 1)
            ->where('roles.slug !=', 'super_admin')
            ->groupStart()
                ->where('roles.clinic_id IS NULL', null, false)
                ->orWhere('roles.clinic_id', $clinicId)
            ->groupEnd();

        if (!$forUpdate) {
            $builder->join('clinics', 'clinics.id = clinic_users.clinic_id', 'inner')->where('clinics.status', 'active');
        }

        if ($schemaReady) {
            $builder->select('
                cpp.id as profile_id,
                cpp.is_clinician
            ');
            $builder->join('clinic_provider_profiles cpp', "cpp.clinic_id = {$clinicId} AND cpp.user_id = users.id", 'left');
        }

        if ($onlyUserId !== null) {
            $builder->whereIn('users.id', (array) $onlyUserId);
        }

        $builder->orderBy('users.first_name', 'ASC')
            ->orderBy('users.last_name', 'ASC')
            ->orderBy('users.id', 'ASC');

        $rows = $forUpdate ? $this->db->query($builder->getCompiledSelect() . ($shared ? ' LOCK IN SHARE MODE' : ' FOR UPDATE'))->getResultArray() : $builder->get()->getResultArray();
        $providers = [];

        foreach ($rows as $row) {
            $roleSlug = (string) ($row['role_slug'] ?? '');
            $hasExplicitClinician = $schemaReady && !empty($row['is_clinician']) && (int) $row['is_clinician'] === 1;

            // Reject assistant just because is_medical=1. Eligibility requires doctor/senior_doctor slug,
            // is_doctor=1, or explicit is_clinician profile.
            if (!self::isDoctorRole($roleSlug, (int) ($row['is_doctor'] ?? 0)) && !$hasExplicitClinician) {
                continue;
            }

            $firstName = trim((string) ($row['first_name'] ?? ''));
            $lastName = trim((string) ($row['last_name'] ?? ''));
            $name = trim($firstName . ' ' . $lastName);
            if ($name === '') {
                $name = trim((string) ($row['email'] ?? '')) ?: ('Doctor #' . $row['user_id']);
            }

            $hasProfile = $schemaReady && !empty($row['profile_id']);
            $providers[] = [
                'user_id'       => (int) $row['user_id'],
                'name'          => $name,
                'first_name'    => $firstName,
                'last_name'     => $lastName,
                'email'         => (string) ($row['email'] ?? ''),
                'role_id'       => (int) $row['role_id'],
                'role_name'     => (string) ($row['role_name'] ?? ''),
                'role_slug'     => $roleSlug,
                'is_bookable'   => true,
                'is_clinician'  => $hasExplicitClinician,
                'has_profile'   => $hasProfile,
                'weekly_hours'  => null,
                'exceptions'    => null,
            ];
        }

        return $providers;
    }

    /**
     * Find an eligible and bookable provider in a clinic.
     */
    public function findBookable(int $clinicId, int $userId, bool $forUpdate = false): ?array
    {
        if ($clinicId <= 0 || $userId <= 0) {
            return null;
        }

        $providers = $this->listForClinic($clinicId, $forUpdate, $userId);
        foreach ($providers as $provider) {
            if ($provider['user_id'] === $userId) {
                return $provider['is_bookable'] ? $provider : null;
            }
        }

        return null;
    }

    /**
     * Get booking context for views and controllers.
     */
    public function getBookingContext(int $clinicId): array
    {
        return $this->resolveBookingContext($clinicId);
    }

    /**
     * Resolve booking context for presentation without a second settings read.
     * Preserves an already-resolved mode on downstream failure and fails closed
     * unavailable (never legacy) if initial mode resolution fails.
     */
    public function getBookingContextForPresentation(int $clinicId): array
    {
        $resolvedMode = null;

        try {
            return $this->resolveBookingContext($clinicId, $resolvedMode);
        } catch (\Throwable $e) {
            return self::unavailableBookingContext($resolvedMode, get_class($e));
        }
    }

    public static function bookingContextForView(int $clinicId): array
    {
        try {
            return (new self())->getBookingContextForPresentation($clinicId);
        } catch (\Throwable $e) {
            return self::unavailableBookingContext(null, get_class($e));
        }
    }

    private static function unavailableBookingContext(?string $resolvedMode, string $errorType): array
    {
        return [
            'enabled'       => $resolvedMode !== null,
            'mode'          => $resolvedMode,
            'unavailable'   => true,
            'rooms'         => [],
            'schema_ready'  => false,
            'providers'     => [],
            'chair_options' => [],
            'error'         => $errorType,
        ];
    }

    private function resolveBookingContext(int $clinicId, ?string &$resolvedMode = null): array
    {
        $settings = new ClinicSchedulingSettings($this->db);
        $mode = $settings->mode($clinicId);
        $resolvedMode = $mode;
        $schemaReady = $this->isSchemaReady();
        $rooms = [];
        if ($schemaReady) {
            try {
                $rooms = (new ClinicRoomDirectoryService($this->db))->listActive($clinicId);
            } catch (\DomainException $e) {
                if ($e->getMessage() !== 'ROOM_SCHEMA_NOT_READY') {
                    throw $e;
                }
                $schemaReady = false;
            }
        }
        $providers = $schemaReady ? $this->fetchProvidersForClinic($clinicId, true) : [];
        if ($providers && $rooms) {
            try {
                $preferences = $settings->get($clinicId, 'doctor_room_preferences', []);
                $active = array_column($rooms, 'name', 'id');
                foreach ($providers as $index => $doctor) {
                    $preferred = $preferences[$doctor['user_id']] ?? null;
                    if (is_int($preferred) && isset($active[$preferred])) {
                        $providers[$index]['preferred_room_id'] = $preferred;
                    }
                }
            } catch (\DomainException) {
                log_message('warning', 'Invalid room preferences ignored.');
            }
        }

        return [
            'enabled'       => true,
            'mode'          => $mode,
            'unavailable'   => false,
            'rooms'         => $rooms,
            'schema_ready'  => $schemaReady,
            'queue_ready'   => $schemaReady && (new AppointmentEffectiveSchedule($this->db))->supportsQueue(),
            'providers'     => $providers,
            'chair_options' => [],
        ];
    }
}
