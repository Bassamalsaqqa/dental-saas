<?php

namespace App\Libraries;

/** A reference to applied history filters, never a destination or a copy of a record. */
final class PatientHistoryReturn
{
    private const PREFIX = 'patient_history_';
    private const LIMIT = 16;
    private const TTL = 600;

    /** Accept only workspace tabs for this patient. Only paged clinical history uses references. */
    public static function isDestination(int $patientId, string $path): bool
    {
        if ($patientId <= 0) {
            return false;
        }
        $tabs = '(?:timeline|appointments|examinations|treatments)(?:&history_ref=[a-f0-9]{32})?'
            . '|details|prescriptions|attachments|contracts|finances';
        return preg_match('#^patients?/' . $patientId . '(?:\?tab=(?:' . $tabs . '))?$#D', $path) === 1;
    }

    private static function scope(object $session, int $patientId): ?array
    {
        $actor = (int) $session->get('user_id');
        $clinic = (int) $session->get('active_clinic_id');
        $acting = $session->get('is_impersonating') === true;
        if ($actor <= 0 || $clinic <= 0 || $patientId <= 0 || $session->get('global_mode')
            || (int) $session->get('impersonated_clinic_id') !== ($acting ? $clinic : 0)) {
            return null;
        }
        return [$actor, $clinic, $patientId, $acting];
    }

    /** Called only after Patient::show and the history reader have validated the selection. */
    public static function remember(object $session, int $patientId, array $query): array
    {
        $refs = ['filter_ref' => null, 'page_ref' => null];
        $filters = array_filter(['q' => $query['q'], 'start' => $query['start'], 'end' => $query['end']],
            static fn($value) => $value !== '' && $value !== null);
        $wanted = $filters ? ['filter_ref' => $filters] : [];
        if ($query['before'] !== null) {
            $wanted['page_ref'] = $filters + ['tab' => $query['tab'], 'before' => $query['before']];
        }
        if (!$wanted || ($scope = self::scope($session, $patientId)) === null) {
            return $refs;
        }
        // Keep both selections on the rendered page usable even when the session is full.
        $older = [];
        foreach ($session->getTempKeys() as $key) {
            if (!str_starts_with($key, self::PREFIX)) {
                continue;
            }
            $saved = $session->getTempdata($key);
            $name = ($saved['scope'] ?? null) === $scope ? array_search($saved['filters'], $wanted, true) : false;
            if ($name !== false) {
                $refs[$name] = substr($key, strlen(self::PREFIX));
            } else {
                $older[] = $key;
            }
        }
        foreach (array_slice($older, 0, count($wanted) - self::LIMIT) as $key) {
            $session->removeTempdata($key);
        }
        foreach ($wanted as $name => $selection) {
            if ($refs[$name] === null) {
                $refs[$name] = bin2hex(random_bytes(16));
                $session->setTempdata(self::PREFIX . $refs[$name], ['scope' => $scope, 'filters' => $selection], self::TTL);
            }
        }
        $refs['page_ref'] ??= $refs['filter_ref'];
        return $refs;
    }

    public static function restore(object $session, int $patientId, mixed $ref): ?array
    {
        if (!is_string($ref) || !preg_match('/^[a-f0-9]{32}$/D', $ref)) {
            return null;
        }
        $scope = self::scope($session, $patientId);
        $saved = $session->getTempdata(self::PREFIX . $ref);
        return $scope !== null && ($saved['scope'] ?? null) === $scope ? $saved['filters'] : null;
    }
}
