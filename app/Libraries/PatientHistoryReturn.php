<?php

namespace App\Libraries;

/** A reference to applied history filters, never a destination or a copy of a record. */
final class PatientHistoryReturn
{
    private const PREFIX = 'patient_history_';
    private const DIRECTORY = 'patient_directory_';
    private const FINANCE = 'finance_directory_';
    private const CLINICAL = 'clinical_directory_';
    private const VISITS = 'appointment_search_';
    private const TOOLBAR = 'toolbar_search_';
    private const LIMIT = 16;
    private const TTL = 600;

    /** Accept only this patient's workspace links. Search terms stay behind opaque references. */
    public static function isDestination(int $patientId, string $path): bool
    {
        if ($patientId <= 0) {
            return false;
        }
        $tabs = '(?:timeline|appointments|examinations|treatments)(?:&history_ref=[a-f0-9]{32})?'
            . '|details|prescriptions|attachments|contracts'
            . '|finances(?:&ledger_sort=[0-6]&ledger_dir=(?:asc|desc))?(?:&history_ref=[a-f0-9]{32})?(?:&ledger_page=[1-9][0-9]{0,8})?'
            . '(?:&ledger_draft=(?:[a-f0-9]{32}|clear))?';
        return preg_match('#^patients?/' . $patientId . '(?:\?tab=(?:' . $tabs . '))?$#D', $path) === 1;
    }

    private static function scope(object $session, ?int $patientId): ?array
    {
        $actor = (int) $session->get('user_id');
        $clinic = (int) $session->get('active_clinic_id');
        $acting = $session->get('is_impersonating') === true;
        if ($actor <= 0 || $clinic <= 0 || ($patientId !== null && $patientId <= 0) || $session->get('global_mode')
            || (int) $session->get('impersonated_clinic_id') !== ($acting ? $clinic : 0)) {
            return null;
        }
        return [$actor, $clinic, $patientId, $acting];
    }

    /** Store only validated filters and, for a workspace page, its validated continuation. */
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
        $refs = self::store($session, self::PREFIX, $scope, $wanted) + $refs;
        $refs['page_ref'] ??= $refs['filter_ref'];
        return $refs;
    }

    /** Directory terms can be patient names or phone numbers. Only the opaque
     * reference travels in navigation URLs. Always re-read results on return. */
    public static function rememberDirectory(object $session, string $search, int $start, int $length, string $sort): ?string
    {
        return self::rememberList($session, self::DIRECTORY, $search, $start, $length, $sort);
    }

    public static function restoreDirectory(object $session, mixed $ref): ?array
    {
        return self::read($session, self::DIRECTORY, null, $ref);
    }

    public static function rememberFinance(object $session, string $search, int $start, int $length, string $sort): ?string
    {
        return self::rememberList($session, self::FINANCE, $search, $start, $length, $sort);
    }

    private static function rememberList(object $session, string $prefix, string $search, int $start, int $length, string $sort): ?string
    {
        $scope = self::scope($session, null);
        if (!$scope || strlen($search) > 1024) return null;
        return self::store($session, $prefix, $scope, [
            'list' => compact('search', 'start', 'length', 'sort'),
        ])['list'];
    }

    public static function restoreFinance(object $session, mixed $ref): ?array
    {
        return self::read($session, self::FINANCE, null, $ref);
    }

    /** Only the Studio registry POST opts in. Existing feeds retain their response shape. */
    public static function clinicalPage(object $request, string $kind, string $search, int $start, int $length, string $sort, mixed $filter): array
    {
        if ($request->getPost('registry_return') !== '1' || !StudioContext::matchesSubmission($request)) {
            return [];
        }
        $session = session();
        $scope = self::scope($session, null);
        $exam = $kind === 'examination';
        $filters = $exam ? ['', 'ready_to_sign', 'overdue_draft', 'signed'] : ['', 'active', 'completed', 'cancelled', 'on_hold'];
        $sorts = $exam ? ['0:desc', '0:asc', '1:asc'] : ['3:desc', '3:asc', '0:asc'];
        if (!$scope || !in_array($kind, ['examination', 'treatment'], true)
            || !in_array($filter, $filters, true) || !in_array($sort, $sorts, true)
            || !in_array($length, [10, 25, 50, 100], true) || $start < 0 || $start % $length !== 0
            || strlen($search) > 1024 || !mb_check_encoding($search, 'UTF-8')) {
            return [];
        }
        $context = StudioContext::marker($session);
        return self::store($session, self::CLINICAL, $scope, [
            'list_ref' => compact('context', 'kind', 'search', 'start', 'length', 'sort', 'filter'),
        ]);
    }

    public static function clinicalSelection(object $request, string $kind): array
    {
        $ref = $request->getGet('list_ref');
        if ($ref === null) return [];
        $session = session();
        $saved = self::read($session, self::CLINICAL, null, $ref);
        if (!$saved || $saved['kind'] !== $kind || $saved['context'] !== StudioContext::marker($session)) {
            return ['registry_expired' => true];
        }
        unset($saved['kind'], $saved['context']);
        $saved['row'] = filter_var($request->getGet('row'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        return ['registry_selection' => $saved];
    }

    /** Keep the term server-side. A new visit to the same clinic cannot resume it. */
    public static function rememberToolbarSearch(object $session, string $query): ?string
    {
        $scope = self::scope($session, null);
        if (!$scope || strlen($query) > 1024) return null;
        $selection = ['search' => $query, 'context' => StudioContext::marker($session)];
        return self::store($session, self::TOOLBAR, $scope, ['term' => $selection])['term'];
    }

    public static function toolbarSearch(object $session, mixed $ref): ?string
    {
        $saved = self::read($session, self::TOOLBAR, null, $ref);
        return $saved && $saved['context'] === StudioContext::marker($session) ? $saved['search'] : null;
    }

    /** The schedule and calendar share a search term, never their permitted results. */
    public static function rememberVisitSearch(object $session, string $search): ?string
    {
        $scope = self::scope($session, null);
        if (!$scope || $search === '' || strlen($search) > 1024) return null;
        return self::store($session, self::VISITS, $scope, ['term' => ['search' => $search]])['term'];
    }

    public static function visitSearch(object $session, mixed $ref): ?string
    {
        return self::read($session, self::VISITS, null, $ref)['search'] ?? null;
    }

    private static function store(object $session, string $prefix, array $scope, array $wanted): array
    {
        $refs = array_fill_keys(array_keys($wanted), null);
        // Keep both selections on the rendered page usable even when the session is full.
        $older = [];
        $latest = 0;
        foreach ($session->getTempKeys() as $key) {
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            $saved = $session->getTempdata($key);
            $used = $saved['used'] ?? 0;
            $latest = max($latest, $used);
            $name = ($saved['scope'] ?? null) === $scope ? array_search($saved['filters'], $wanted, true) : false;
            if ($name !== false) {
                $refs[$name] = substr($key, strlen($prefix));
            } else {
                $older[$key] = $used;
            }
        }
        // A page can reuse the oldest applied filter just before saving a separate draft.
        // Equal ranks (including legacy entries) keep their original insertion order.
        if ($prefix === self::PREFIX) asort($older, SORT_NUMERIC);
        foreach (array_slice(array_keys($older), 0, count($wanted) - self::LIMIT) as $key) {
            $session->removeTempdata($key);
        }
        foreach ($wanted as $name => $selection) {
            $entry = ['scope' => $scope, 'filters' => $selection];
            if ($prefix === self::PREFIX) $entry['used'] = $latest + 1;
            if ($refs[$name] === null) {
                $refs[$name] = bin2hex(random_bytes(16));
                $session->setTempdata($prefix . $refs[$name], $entry, self::TTL);
            } elseif ($prefix === self::PREFIX) {
                // Session::set changes the value without renewing the existing tempdata expiry.
                $session->set($prefix . $refs[$name], $entry);
            }
        }
        return $refs;
    }

    public static function restore(object $session, int $patientId, mixed $ref): ?array
    {
        return self::read($session, self::PREFIX, $patientId, $ref);
    }

    /** The pending controls are independent of the filters and cursor that selected the visible rows. */
    public static function restoreLedgerDraft(object $session, int $patientId, mixed $ref): ?array
    {
        $empty = ['q' => '', 'start' => '', 'end' => ''];
        if ($ref === 'clear') {
            return self::scope($session, $patientId) === null ? null : $empty;
        }
        $saved = self::restore($session, $patientId, $ref);
        return $saved && !array_diff_key($saved, $empty) ? $saved + $empty : null;
    }

    private static function read(object $session, string $prefix, ?int $patientId, mixed $ref): ?array
    {
        if (!is_string($ref) || !preg_match('/^[a-f0-9]{32}$/D', $ref)) {
            return null;
        }
        $scope = self::scope($session, $patientId);
        $saved = $session->getTempdata($prefix . $ref);
        return $scope !== null && ($saved['scope'] ?? null) === $scope ? $saved['filters'] : null;
    }
}
