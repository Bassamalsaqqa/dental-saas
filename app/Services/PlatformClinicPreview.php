<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ImpersonationVisit;
use App\Models\ClinicModel;
use App\Models\ClinicSubscriptionModel;
use CodeIgniter\Exceptions\PageNotFoundException;

/** Display only, after platform authorization. The switch POST rechecks its own destination. */
final class PlatformClinicPreview
{
    private const UNCONFIRMED = ['message' => 'Studio.platformClinicUnconfirmed'];

    /** @return array{id:int,name:string}|array{message:string}|null */
    public static function forSession(?string $visitId = null): ?array
    {
        $session = session();
        $global = $session->get('global_mode');
        $visiting = $session->get('is_impersonating') ?? false;
        if ($visiting === true) {
            if ($global !== false || !ImpersonationVisit::matches($visitId)) {
                throw PageNotFoundException::forPageNotFound();
            }
        } elseif ($visiting !== false || $session->get('impersonated_clinic_id') !== null) {
            return self::UNCONFIRMED;
        }

        $returnId = $session->get('controlplane_return_clinic_id');
        $candidate = $global === true ? $returnId : $session->get('active_clinic_id');
        if ($candidate === null && !$returnId) {
            return null;
        }
        $id = ControlPlaneSubscriptionService::positiveId($candidate);
        $actor = ControlPlaneSubscriptionService::positiveId($session->get('user_id'));
        if (!$id || !$actor || !is_bool($global)) {
            return self::UNCONFIRMED;
        }
        if ($visiting && $id !== ControlPlaneSubscriptionService::positiveId($session->get('impersonated_clinic_id'))) {
            return null;
        }

        try {
            return $visiting ? self::visitedClinic($id) : self::memberClinic($actor, $id);
        } catch (PageNotFoundException $denied) {
            throw $denied;
        } catch (\Throwable $failure) {
            // With DBDebug off, a failed query can return false and cause a row accessor Error.
            log_message('warning', 'Could not verify the platform switch destination ({type}).', ['type' => $failure::class]);
            return self::UNCONFIRMED;
        }
    }

    private static function memberClinic(int $actor, int $id): ?array
    {
        $member = (new ClinicService())->getMembership($actor, $id);
        if (!$member) {
            return null;
        }
        // Exit restores existing memberships even when the dashboard would deny access.
        if ((int) ($member['clinic_id'] ?? 0) !== $id || (int) ($member['user_id'] ?? 0) !== $actor
            || ($member['status'] ?? null) !== 'active'
            || (service('permission') ?? new PermissionService())->getTenantRoleId($actor, $id) !== (int) ($member['role_id'] ?? 0)
            || !self::inStanding($id)) {
            return ['message' => 'Studio.platformClinicUnavailable'];
        }
        return ['id' => $id, 'name' => $member['clinic_name']];
    }

    private static function visitedClinic(int $id): ?array
    {
        $clinic = (new ClinicModel())->find($id);
        if (($clinic['status'] ?? null) !== 'active' || (int) $clinic['id'] !== $id || !self::inStanding($id)) {
            return null;
        }
        return ['id' => $id, 'name' => $clinic['name']];
    }

    private static function inStanding(int $id): bool
    {
        $subscription = (new ClinicSubscriptionModel())->withoutTenantScope()->getCurrentSubscription($id);
        return (int) ($subscription['clinic_id'] ?? 0) === $id
            && ClinicSubscriptionModel::evaluateStanding($subscription)['is_valid'];
    }
}
