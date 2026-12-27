<?php
if (defined('APPPATH') && function_exists('session') && isset($this) && method_exists($this, 'getData')) {
    include APPPATH . 'Views/layouts/partials/view_permissions.php';
} elseif (!is_callable($v4Can ?? null)) {
    $v4Can = static fn(string $module, string $action): bool => (bool) has_permission($module, $action);
}
$ledgerReturnTo = $patientContextReturnTo . '?tab=finances';
$historyRef = $workspace_history['filter_ref'] ?? null;
if ($historyRef) $ledgerReturnTo .= '&history_ref=' . $historyRef;
if (count($financialLedgerRows) > 100) {
    $ledgerReturnTo = $patientContextReturnTo . '?' . http_build_query(['tab'=>'finances', 'ledger_sort'=>$ledger_sort ?? 0,
        'ledger_dir'=>$ledger_dir ?? 'desc', 'history_ref'=>$historyRef, 'ledger_page'=>max(1, $ledger_page ?? 1)]);
}
?>
<div data-history-ref="<?= esc($workspace_history['filter_ref'] ?? '', 'attr') ?>" id="finances-content"
     <?php if (isset($workspace_history['ledger_draft'])): ?>
     data-ledger-draft="<?= esc(json_encode($workspace_history['ledger_draft']), 'attr') ?>"
     <?php endif ?>
     data-history-url="<?= esc(base_url($patientContextReturnTo), 'attr') ?>"
     data-history-reference="<?= esc(base_url($patientContextReturnTo . '/history-reference'), 'attr') ?>"
     data-filter-failed="<?= esc(lang('PatientHistory.filterSaveFailed'), 'attr') ?>"
     data-filter-continue="<?= esc(lang('PatientHistory.openWithoutFilters'), 'attr') ?>"
     class="tab-content hidden" role="tabpanel" aria-labelledby="finances-tab" hidden>
<section class="patient-finance-workspace"><div class="patient-form-stack">
    <p id="ledger-pending" class="form-notice" role="status" hidden><?= esc(lang('PatientHistory.filtersPending')) ?></p>
    <?php if (!empty($finances) && !empty($patient_account['amounts'])):
        $net = $patient_account['net_cents'] ?? null;
        $unit = $patient_account['unit'] ?? null;
        $amounts = $patient_account['amounts'];
        $money = static fn(int $cents): string => \App\Services\ProviderCurrencySummary::native(
            \App\Services\InvoiceCorrectionMoney::decimal($cents), $unit
        );
    ?>
        <?php if ($net !== null): ?>
            <h2><?= esc(\App\Services\PatientLedgerActions::balanceLabel($net)) ?>
                <bdi dir="ltr"><?= esc($money(abs($net))) ?></bdi></h2>
            <?php unset($amounts['Finance.balanceDue']); ?>
        <?php else: ?>
            <p class="form-notice"><?= esc(lang('Finance.reviewAccount')) ?></p>
            <?php foreach ($patient_account['verified_receipts'] ?? [] as $currency => $subtotal): ?>
                <p><?= esc(lang('Finance.verifiedReceiptCredit')) ?> <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($subtotal, $currency)) ?></bdi></p>
            <?php endforeach ?>
        <?php endif ?>
        <?php if ($net !== null && $patient_account['available_cents'] > 0 && $net + $patient_account['available_cents'] > 0): ?>
        <dl class="patient-statement">
            <div><dt><?= esc(lang('Finance.invoiceOutstanding')) ?></dt>
                <dd><bdi dir="ltr"><?= esc($money($net + $patient_account['available_cents'])) ?></bdi></dd></div>
            <div><dt><?= esc(lang('Finance.unappliedMoney')) ?></dt>
                <dd><bdi dir="ltr"><?= esc($money($patient_account['available_cents'])) ?></bdi></dd></div>
        </dl>
        <?php elseif ($net !== null): ?>
            <?php $amounts = [
                'Finance.invoiceOutstanding'=>$money($net + $patient_account['available_cents']),
                'Finance.unappliedMoney'=>$money($patient_account['available_cents']),
            ] + $amounts; ?>
        <?php endif ?>
        <details<?= $net === null ? ' open' : '' ?>>
            <summary><?= esc(lang('Finance.accountBreakdown')) ?></summary>
            <dl class="patient-statement">
                <?php foreach ($amounts as $label => $value): ?>
                    <div><dt><?= esc(lang($label === 'Finance.moneyReceived' ? 'Finance.grossCollections' : $label)) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
                <?php endforeach ?>
            </dl>
        </details>
    <?php endif ?>
    <?php $offerCredit = !empty($patient_account['credit_offer']['canApply']) && isset($ledgerActions) && $ledgerActions->canAllocate(); ?>
    <?php $settled = isset($net, $patient_account['available_cents']) && $net + $patient_account['available_cents'] === 0; ?>
    <?php if (!empty($credit_message)): ?>
        <?php if ($settled && $credit_message === 'creditSaved') $credit_message = 'creditSettled'; ?>
        <p class="form-notice" role="status" tabindex="-1" id="credit-status"><?= esc(lang('ReceiptLink.'.$credit_message)) ?></p>
    <?php endif ?>
    <div class="management-actions" id="account-credit" tabindex="-1">
        <?php if ($offerCredit): ?>
            <?= view('finance/partials/credit_offer', ['offer'=>$patient_account['credit_offer'] + ['return'=>$ledgerReturnTo]]) ?>
        <?php endif ?>
        <?php
        $direct = !empty($singleInvoice);
        $receive = lang($offerCredit ? 'ReceiptLink.receiveNewPayment' : 'Finance.receiveInvoicePayment');
        $canReceive = $v4Can('finance', 'create');
        if (empty($coveredCredit) && ($direct || (!$canReceive && !empty($patientPaymentUrl)))):
            $destination = $direct ? workflow_context_url('finance/'.$openInvoiceId, $ledgerReturnTo).'#record-payment' : $patientPaymentUrl; ?>
            <a class="button <?= $offerCredit ? 'secondary' : 'primary' ?>" data-ledger-action="collect" href="<?= esc($destination, 'attr') ?>"><?= esc($receive) ?></a>
        <?php endif ?>
        <?php if ($canReceive): ?>
            <button class="button <?= $offerCredit || $direct || $settled ? 'secondary' : 'primary' ?>" type="button" data-app-drawer-open="patientPaymentDrawer"><?= esc($direct || $settled || !empty($coveredCredit) ? lang('ReceiptLink.separatePayment') : $receive) ?></button>
        <?php endif ?>
        <?php if (!empty($patient['id']) && $v4Can('finance', 'view')): ?>
            <a class="button secondary" href="<?= esc(site_url('finance/statements?kind=patient&account=' . (int) $patient['id']), 'attr') ?>"><?= esc(lang('Finance.accountStatements')) ?></a>
        <?php endif ?>
        <?php if ($v4Can('finance', 'create')): ?>
            <button class="button secondary" type="button" data-app-drawer-open="patientChargeDrawer" >
                <?= esc(lang('UI.patientCreateInvoice')) ?>
            </button>
        <?php endif; ?>
    </div>

<?php
$largeLedger = count($financialLedgerRows) > 100;
$showSources = false;
foreach ($financialLedgerRows as $entry) {
    if (!empty($entry['clinical_sources']) || !empty($entry['provider_payouts'])) {
        $showSources = true;
        break;
    }
}
if ($largeLedger) {
    $query = $workspace_history['query'] ?? [];
    $column = $ledger_sort ?? 0;
    $direction = $ledger_dir ?? 'desc';
    $term = trim($query['q'] ?? '');
    // Only type and source require a composed label. Keep native numeric sort keys.
    $sortField = $term === '' ? ([0=>'timestamp', 2=>'reference', 4=>'amount', 5=>'method_label', 6=>'status_label'][$column] ?? null) : null;
    $keys = [];
    foreach ($financialLedgerRows as $index => $row) {
        $date = $row['document_date_iso'];
        if ($date && ((!empty($query['start']) && $date < $query['start']) || (!empty($query['end']) && $date > $query['end']))) {
            continue;
        }
        if ($sortField !== null) {
            $keys[$index] = $row[$sortField];
            continue;
        }
        $sources = array_column($row['clinical_sources'], 'label');
        foreach ($row['provider_payouts'] as $share) {
            $sources[] = lang('UI.patientProviderCompensation') . ' ' . $share['provider_name'] . ' ' . $share['share_text'];
        }
        $number = ($row['row_kind'] ?? '') === 'settlement' && ($row['payment_id'] ?? 0) > 0 ? ' #' . (int) $row['payment_id'] : '';
        $cells = [$date, $row['record_label'] . $number . ' ' . $row['record_note'], $row['reference'],
            implode(' ', $sources), $row['amount'], $row['method_label'], $row['status_label']];
        if ($term !== '' && mb_stripos(implode(' ', $cells) . ' ' . \App\Services\ProviderCurrencySummary::native(abs($row['amount']), $row['booked_unit'] ?? null)
            . ' ' . ($date ? formatDate($row['document_date']) : ''), $term) === false) {
            continue;
        }
        $keys[$index] = $column === 0 ? $row['timestamp'] : $cells[$column];
    }
    if ($direction === 'asc') asort($keys, SORT_REGULAR);
    else arsort($keys, SORT_REGULAR);
    $total = count($keys);
    $page = max(1, min($ledger_page ?? 1, (int) ceil($total / 100)));
    $offset = ($page - 1) * 100;
    $financialLedgerRows = array_map(static fn($key) => $financialLedgerRows[$key],
        array_slice(array_keys($keys), $offset, 100));
    $filters = ['tab' => 'finances', 'ledger_sort' => $column, 'ledger_dir' => $direction, 'history_ref' => $historyRef];
    $ledgerReturnTo = $patientContextReturnTo . '?' . http_build_query($filters + ['ledger_page' => $page]);
    $ledgerUrl = static fn(int $number) => site_url('patient/' . (int) $patient['id']) . '?'
        . http_build_query($filters + ['ledger_page' => $number]) . '#finances-tab';
?>
    <nav class="management-actions" id="ledger-pages" data-ledger-return="<?= esc($ledgerReturnTo, 'attr') ?>" aria-label="<?= esc(lang('UI.patientTabFinancials'), 'attr') ?>">
        <?php if ($page > 1): ?><a class="button secondary" href="<?= esc($ledgerUrl($page - 1), 'attr') ?>"><?= esc(lang('Studio.previous')) ?></a><?php endif ?>
        <output dir="ltr"><?= $total ? ($offset + 1) . '–' . min($offset + 100, $total) . ' / ' . $total : '0' ?></output>
        <?php if ($offset + 100 < $total): ?><a class="button secondary" href="<?= esc($ledgerUrl($page + 1), 'attr') ?>"><?= esc(lang('Studio.next')) ?></a><?php endif ?>
    </nav>
<?php } ?>
<?php if (!empty($financialLedgerRows)): ?>
        <div >
            <div >
                <table class="patient-record-table studio-grid" data-record-type="finances" data-grid-widths="<?= $showSources ? '11,16,13,13,12,9,10,16' : '12,14,12,13,10,10,29' ?>"<?= $showSources ? '' : ' data-without-source' ?> dir="<?= $isRtl ? 'rtl' : 'ltr' ?>">
                    <thead >
                        <tr>
                            <th ><?= esc(lang('UI.patientDate')) ?></th>
                            <th ><?= esc(lang('UI.patientType')) ?></th>
                            <th ><?= esc(lang('Finance.detailsReference')) ?></th>
                            <?php if ($showSources): ?><th><?= esc(lang('UI.patientClinicalSource')) ?></th><?php endif ?>
                            <th ><?= esc(lang('Finance.amount')) ?></th>
                            <th ><?= esc(lang('Finance.method')) ?></th>
                            <th ><?= esc(lang('UI.patientStatus')) ?></th>
                            <th ><?= esc(lang('UI.patientActions')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php include APPPATH.'Views/patient/partials/ledger_rows.php'; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php else: ?>
    <div class="patient-empty" data-ledger-empty role="status"<?= !empty($removedReceipts) ? ' hidden' : '' ?>>
        <p><?= esc(lang($largeLedger || !empty($removedReceipts) ? 'Studio.noMatchingRecords' : 'UI.patientNoFinancialRecords')) ?></p>
    </div>
    <?php endif; ?>
    <?php if (!empty($removedReceipts)): ?>
        <details class="patient-finance-trace ledger-removed">
            <summary class="patient-table-action"><?= esc(lang('Finance.removedPayments')) ?> (<span data-removed-count><?= count($removedReceipts) ?></span>)</summary>
            <?php foreach ($removedReceipts as $removed):
                $historyUrl = workflow_context_url('finance/'.$removed['finance_id'], $ledgerReturnTo)
                    . ($removed['payment_id'] ? '#receipt-'.$removed['payment_id'] : '#receipt-links'); ?>
                <a class="patient-table-action" data-removed-row="<?= esc($removed['row_id'], 'attr') ?>" data-date="<?= esc($removed['document_date_iso'], 'attr') ?>" href="<?= esc($historyUrl, 'attr') ?>">
                    <bdi><?= esc($removed['reference']) ?></bdi>
                    <bdi><?= esc($removed['method_label'] ?? '') ?></bdi>
                    <?= esc($removed['status_label']) ?>
                    <bdi><?= esc($removed['document_date'] ? formatDate($removed['document_date']) : '') ?></bdi>
                    <bdi dir="ltr"><?= esc(\App\Services\ProviderCurrencySummary::native($removed['amount'], $removed['booked_unit'])) ?></bdi>
                </a>
            <?php endforeach ?>
        </details>
    <?php endif ?>
    <?php if (!empty($money_trail['has_records'])): ?>
        <div class="patient-finance-trace">
            <?= view('components/money_trail_panel', [
                'money_trail' => $money_trail,
                'invoice_positions' => $patient_account['invoices'] ?? [],
                'is_rtl' => $isRtl,
                'return_to' => $patientContextReturnTo,
            ]) ?>
        </div>
    <?php endif ?>
</div></section>
                        </div>
