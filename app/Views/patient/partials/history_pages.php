<?php
$workspaceHistoryPages = []; $historyNavigation = [];
if (isset($workspace_history)) {
    $historyFilter = $workspace_history['query'];
    $workspaceContext = get_defined_vars();
    $historyTabs = ['timeline' => 'UI.patientTabTimeline', 'examinations' => 'UI.patientTabExams',
        'appointments' => 'UI.patientTabAppts', 'treatments' => 'UI.patientTreatments'];
    foreach ($historyTabs as $section => $label) {
        $parameters = ['tab' => $section];
        if ($canViewFinance && $ledgerCount > 100) {
            $parameters += ['ledger_page' => $ledger_page ?? 1, 'ledger_sort' => $ledger_sort ?? 0, 'ledger_dir' => $ledger_dir ?? 'desc'];
        }
        if (!empty($return_to)) { $parameters['return_to'] = $return_to; }
        if (!empty($workspace_history['resumed'])) {
            // Latest and older links must not replay the record's saved cursor.
            $parameters['history_ref'] = $workspace_history['filter_ref'];
        } else {
            foreach (['q' => 'history_q', 'start' => 'history_start', 'end' => 'history_end'] as $key => $parameter) {
                if ($historyFilter[$key] !== null && $historyFilter[$key] !== '') { $parameters[$parameter] = $historyFilter[$key]; }
            }
        }
        $historyNavigation[$section] = ['latest' => base_url('patient/' . (int) $patient['id']) . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986), 'next' => null];
        if (!isset($workspace_history['pages'][$section])) { continue; }
        $activeHistoryPage = $section === ($historyFilter['tab'] ?? '');
        $ref = $workspace_history[$activeHistoryPage ? 'page_ref' : 'filter_ref'] ?? null;
        $historyNavigation[$section]['ref'] = $ref;
        $historyNavigation[$section]['return'] = $patientContextReturnTo . '?tab=' . $section . ($ref ? '&history_ref=' . $ref : '');
        $historyNavigation[$section]['expired'] = !empty($workspace_history['expired']) && $activeHistoryPage;
        $candidatePage = $workspace_history['pages'][$section];
        $context = array_replace($workspaceContext, $workspace_history['rows'][$section]);
        $context['patientContextReturnTo'] = $historyNavigation[$section]['return'];
        $workspaceHistoryPages[$section] = \App\Services\PatientWorkspaceTimelinePresenter::page(
            $context, $candidatePage['items'], $candidatePage['next'],
            $historyFilter['q'], $historyFilter['start'], $historyFilter['end'], $workspace_history['limit'], $section !== 'timeline'
        );
        $workspaceHistoryPages[$section]['limit'] = $workspace_history['limit'];
        if ($workspaceHistoryPages[$section]['next'] !== null) {
            $parameters['history_before'] = rtrim(strtr(base64_encode(json_encode($workspaceHistoryPages[$section]['next'], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
            $historyNavigation[$section]['next'] = base_url('patient/' . (int) $patient['id']) . '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        }
    }
    foreach (['examinations', 'appointments', 'treatments'] as $section) {
        if (!isset($workspaceHistoryPages[$section])) { continue; }
        $byId = array_column($$section, null, 'id'); $visible = [];
        foreach ($workspaceHistoryPages[$section]['matched_keys'] as $key) { if (isset($byId[$key['id']])) { $visible[] = $byId[$key['id']]; } }
        $$section = $visible;
    }
}
