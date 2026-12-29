<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\Api\V1\Search as V1Search;
use App\Libraries\PatientHistoryReturn;
use App\Libraries\StudioContext;
use App\Services\SettingsService;

/**
 * First-Party Session Search Controller
 *
 * Provides session-authenticated search endpoints for first-party UI controls
 * (such as Select2 dropdowns) by narrowly reusing Api\V1\Search queries.
 */
class Search extends V1Search
{
    public function patients()
    {
        $operation = $this->request->getGet('studio');
        if (!in_array($operation, ['browse', 'picker', 'verify', 'resume'], true)) {
            return parent::patients();
        }
        // All reads, including a delayed response check, go through the same
        // membership and patients.view route filters. Never cache patient lists.
        $this->response->noCache();
        if (!$this->request->hasHeader('X-Studio-Context') || StudioContext::stale($this->request)) {
            return $this->response->setStatusCode(403)->setJSON(['error'=>['code'=>'tenant_context_changed']]);
        }
        if ($operation === 'verify') {
            return $this->response->setJSON(['current'=>true]);
        }
        if ($operation === 'resume') {
            $term = PatientHistoryReturn::toolbarSearch(session(), $this->request->getGet('ref'));
            return $this->response->setJSON(['term'=>$term]);
        }
        // Keep the original text for Back. Only the lookup needs Latin digits.
        $query = $this->request->getGet('q');
        $response = $this->searchPatients(is_string($query) ? SettingsService::normalizeToLatinDigits(trim($query)) : $query);
        if ($response->getStatusCode() === 200) {
            $response->setHeader('X-Studio-Search', 'current');
            if ($operation === 'browse' && is_string($query)) {
                $ref = PatientHistoryReturn::rememberToolbarSearch(session(), $query);
                if ($ref) $response->setHeader('X-Studio-Search-Ref', $ref);
            }
        }
        return $response;
    }

    protected function patientResult(array $patient): array
    {
        return parent::patientResult($patient) + ['patient_code' => (string) ($patient['patient_id'] ?? '')];
    }

    /**
     * Resolve session clinic ID for first-party search.
     */
    protected function getClinicIdOrError()
    {
        $session = service('session');
        $clinicId = (int) ($session ? ($session->get('active_clinic_id') ?? 0) : 0);
        if ($clinicId <= 0) {
            return [null, $this->response->setStatusCode(403)->setJSON([
                'error' => [
                    'code' => 'tenant_context_forbidden',
                    'message' => 'Tenant context required.',
                ],
            ])];
        }

        return [$clinicId, null];
    }
}
