<?php
helper('asset');
$tr = static fn(string $key, array $args = []): string => lang('Finance.' . $key, $args);
$tt = static fn(string $key, array $args = []): string => lang('FinanceTransfer.' . $key, $args);
$transfers = is_array($transfers ?? null) ? $transfers : [];
$fields = is_array($financeRetry['draft'] ?? null) ? $financeRetry['draft'] : [];
$transferCount = count($transfers);
$transferTypes = [
    'cash_deposit_to_bank' => 'cashDepositToBank',
    'bank_withdrawal_to_safe' => 'bankWithdrawalToSafe',
    'check_deposit_to_bank' => 'checkDepositToBank',
    'internal_transfer' => 'internalTransfer',
];
$supportedUnits = \App\Services\FinanceTransferService::SUPPORTED_CURRENCIES;
$clinicToday = is_string($clinic_today ?? null) && $clinic_today !== '' ? $clinic_today : date('Y-m-d');
$requestKey = is_string($transfer_request_key ?? null) && preg_match('/^[a-f0-9]{32}$/D', $transfer_request_key)
    ? $transfer_request_key
    : bin2hex(random_bytes(16));
$reversalMap = is_array($reversal_map ?? null) ? $reversal_map : ['available' => false, 'reversed_by' => [], 'reverses' => []];
$reversedBy = is_array($reversalMap['reversed_by'] ?? null) ? $reversalMap['reversed_by'] : [];
$reverses = is_array($reversalMap['reverses'] ?? null) ? $reversalMap['reverses'] : [];
$canShowDrawer = !empty($can_view_drawer) && !session('global_mode');
$canReverse = !empty($can_reverse_transfer) && !empty($reversalMap['available']) && !session('global_mode');
$review = is_array($transfer_review ?? null) ? $transfer_review : null;
$closing = $canShowDrawer && is_array($treasury_closing ?? null) ? $treasury_closing : null;
$drawer = $canShowDrawer && is_array($drawer_day ?? null) ? $drawer_day : null;
$drawerLimit = $canShowDrawer && !empty($drawer_day_limit);
$unit = is_string($reporting_currency ?? null) && in_array($reporting_currency, $supportedUnits, true) ? $reporting_currency : '';
if (!empty($financeRetry)) {
    $retryErrors = is_array($financeRetry['errors'] ?? null) ? $financeRetry['errors'] : [];
    $amountError = $retryErrors['amount'] ?? '';
    $unitMismatch = ($fields['expected_currency'] ?? null) !== $unit;
    if ($unit === '') {
        if ($unitMismatch || isset($retryErrors['request_key']) || $amountError === 'FinanceTransfer.currencyChanged') {
            unset($fields['amount']);
            $retryErrors['amount'] = 'FinanceTransfer.createCurrencyUnavailable';
        }
    } elseif ($unitMismatch || isset($retryErrors['request_key']) || $amountError === 'FinanceTransfer.currencyChanged') {
        unset($fields['amount']);
        $retryErrors['amount'] = 'FinanceTransfer.currencyChanged';
    }
    foreach ($retryErrors as $field => $message) {
        if (is_string($message) && str_starts_with($message, 'FinanceTransfer.')) {
            $retryErrors[$field] = lang($message);
        }
    }
    $financeRetry['errors'] = $retryErrors;
}
$formatCents = static function (int $cents): string {
    $abs = abs($cents);
    return ($cents < 0 ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
};
$toCents = static function ($value): ?int {
    if ($value === null || is_bool($value) || (!is_string($value) && !is_int($value) && !is_float($value))) {
        return null;
    }
    try {
        return \App\Services\InvoiceCorrectionMoney::cents($value);
    } catch (\DomainException) {
        return null;
    }
};
$fmtBalance = static function ($value) use ($unit, $tt, $toCents, $formatCents): string {
    if ($unit === '') {
        return $tt('balanceUnavailable');
    }
    $cents = $toCents($value);
    return $cents === null ? $tt('balanceUnavailable') : ($formatCents($cents) . ' ' . $unit);
};
$fmtCents = static function ($cents) use ($unit, $tt, $formatCents): string {
    if (!is_int($cents) || $unit === '') {
        return $tt('balanceUnavailable');
    }
    return $formatCents($cents) . ' ' . $unit;
};
$activeTotalCents = (!empty($reversalMap['available']) && $unit !== '') ? 0 : null;
$reversedPairRows = 0;
$unverifiedActiveUnits = false;
foreach ($transfers as $row) {
    $rowId = (int) ($row['id'] ?? 0);
    if (isset($reversedBy[$rowId]) || isset($reverses[$rowId])) {
        $reversedPairRows++;
        continue;
    }
    $rawRowUnit = $row['booked_currency'] ?? null;
    $rowUnit = is_string($rawRowUnit) && in_array($rawRowUnit, $supportedUnits, true) ? $rawRowUnit : '';
    if ($rowUnit === '' || $unit === '' || $rowUnit !== $unit) {
        $activeTotalCents = null;
        $unverifiedActiveUnits = true;
        continue;
    }
    if ($activeTotalCents === null) {
        continue;
    }
    $rowCents = $toCents($row['amount'] ?? null);
    if ($rowCents === null || $rowCents < 0) {
        $activeTotalCents = null;
        continue;
    }
    try {
        $activeTotalCents = \App\Services\InvoiceCorrectionMoney::sum($activeTotalCents, $rowCents);
    } catch (\DomainException) {
        $activeTotalCents = null;
    }
}
$accountLabel = static fn(?string $acc): string => (string) ($liquidity_account_options[$acc ?? ''] ?? ($acc ?? '—'));
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-reports.css') ?>?v=<?= esc(asset_version('assets/css/studio-reports.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="record-workspace">
<header class="record-heading"><div><h1><?= esc($tr('treasuryTransfers')) ?></h1></div><nav><a class="button secondary" data-form-cancel href="<?= esc(workflow_cancel('finance', $return_to ?? null), 'attr') ?>"><?= esc($tr('finance')) ?></a><?php if (!empty($can_access_finance_reports)): ?><a class="button secondary" href="<?= base_url('finance/reports') ?>"><?= esc($tr('backToReports')) ?></a><?php endif; ?></nav></header>
<?= view('components/studio_workflow_navigation', ['teamEarnings'=>!empty($teamEarnings),'workflowArea' => 'money', 'can_access_finance_reports' => $can_access_finance_reports ?? false]) ?>
<?php if (session('error')): ?><p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p><?php endif; ?>

<?php if ($canShowDrawer && ($closing !== null || $drawer !== null || $drawerLimit)): ?>
<section class="record-panel" aria-label="<?= esc($tt('drawerSummary')) ?>">
<header><h2><?= esc($tt('drawerSummary')) ?></h2></header>
<p class="report-empty"><?= esc($tt('externalNeutral')) ?></p>
<?php if ($closing !== null): ?>
<p><strong><?= esc($tt('closingBalances', ['date' => $clinicToday])) ?></strong></p>
<dl class="workspace-counts">
<div><dt><?= esc($tt('safeCash')) ?></dt><dd><bdi dir="ltr"><?= esc($fmtBalance($closing['safe_cash'] ?? null)) ?></bdi></dd></div>
<div><dt><?= esc($tt('bank')) ?></dt><dd><bdi dir="ltr"><?= esc($fmtBalance($closing['bank'] ?? null)) ?></bdi></dd></div>
<div><dt><?= esc($tt('undepositedChecks')) ?></dt><dd><bdi dir="ltr"><?= esc($fmtBalance($closing['undeposited_checks'] ?? null)) ?></bdi></dd></div>
<div><dt><?= esc($tt('totalLiquidFunds')) ?></dt><dd><strong><bdi dir="ltr"><?= esc($fmtBalance($closing['total_liquid_funds'] ?? null)) ?></bdi></strong></dd></div>
</dl>
<?php endif; ?>
<p><strong><?= esc($tt('drawerChangeToday', ['date' => $clinicToday])) ?></strong></p>
<?php if ($unit !== '' && $drawer !== null && is_array($drawer['cash'] ?? null) && !$drawerLimit): ?>
<?php $cash = $drawer['cash']; ?>
<dl class="workspace-counts">
<div><dt><?= esc($tt('cashIn')) ?></dt><dd><bdi dir="ltr"><?= esc($fmtCents($cash['cashIn'] ?? null)) ?></bdi></dd></div>
<div><dt><?= esc($tt('cashOut')) ?></dt><dd><bdi dir="ltr"><?= esc($fmtCents($cash['cashOut'] ?? null)) ?></bdi></dd></div>
<div><dt><?= esc($tt('cashTransfers')) ?></dt><dd><bdi dir="ltr"><?= esc($fmtCents($cash['cashTransfers'] ?? null)) ?></bdi></dd></div>
<div><dt><?= esc($tt('cashCorrections')) ?></dt><dd><bdi dir="ltr"><?= esc($fmtCents($cash['cashCorrections'] ?? null)) ?></bdi></dd></div>
</dl>
<?php else: ?>
<p class="form-notice form-notice--error" role="status"><?= esc($tt('cashGap')) ?></p>
<?php endif; ?>
</section>
<?php endif; ?>

<?php if ($review && is_array($review['preview'] ?? null) && is_array($review['input'] ?? null)):
    $pv = $review['preview'];
    $origId = (int) ($pv['original_transfer_id'] ?? 0);
    $pvUnit = is_string($pv['currency'] ?? null) && in_array($pv['currency'], $supportedUnits, true) ? $pv['currency'] : '';
    $pvAmountCents = $toCents($pv['amount'] ?? null);
    $pvAmount = ($pvUnit === '' || $pvAmountCents === null) ? $tt('balanceUnavailable') : ($formatCents($pvAmountCents) . ' ' . $pvUnit);
    $pvDeltas = [];
    if (is_array($pv['deltas'] ?? null)) {
        foreach ($pv['deltas'] as $acc => $deltaVal) {
            if (is_string($acc) && $acc !== '') {
                $pvDeltas[$acc] = $deltaVal;
            }
        }
    } elseif ($pvAmountCents !== null && !empty($pv['from_account']) && !empty($pv['to_account'])) {
        $pvDeltas[(string) $pv['from_account']] = $formatCents(-$pvAmountCents);
        $pvDeltas[(string) $pv['to_account']] = $formatCents($pvAmountCents);
    }
    $pvUnitMatches = $pvUnit !== '' && $unit !== '' && $pvUnit === $unit;
?>
<section class="record-panel" id="transfer-review" tabindex="-1" aria-label="<?= esc($tt('reverseTitle')) ?>">
<header><h2><?= esc($tt('reverseTitle')) ?> · <bdi dir="ltr">TRF-<?= $origId ?></bdi></h2></header>
<p class="form-notice" role="status"><?= esc($tt('noMoneyChanged')) ?></p>
<dl class="workspace-counts">
<div><dt><?= esc($tt('originalTransfer')) ?></dt><dd><bdi dir="ltr">TRF-<?= $origId ?> · <?= esc($pvAmount) ?></bdi> · <?= esc($accountLabel($pv['original_from_account'] ?? null)) ?> <?= esc($tt('toAccountConnector')) ?> <?= esc($accountLabel($pv['original_to_account'] ?? null)) ?></dd></div>
<div><dt><?= esc($tt('compensatingLegs')) ?></dt><dd><bdi dir="ltr"><?= esc($pvAmount) ?></bdi> · <?= esc($accountLabel($pv['from_account'] ?? null)) ?> <?= esc($tt('toAccountConnector')) ?> <?= esc($accountLabel($pv['to_account'] ?? null)) ?></dd></div>
<div><dt><?= esc($tt('originalDate')) ?></dt><dd><bdi dir="ltr"><?= esc((string) ($pv['original_transfer_date'] ?? '—')) ?></bdi></dd></div>
<div><dt><?= esc($tt('effectiveDate')) ?></dt><dd><bdi dir="ltr"><?= esc((string) ($pv['effective_date'] ?? $clinicToday)) ?></bdi></dd></div>
<div><dt><?= esc($tt('reason')) ?></dt><dd><bdi><?= esc((string) ($pv['reason'] ?? '')) ?></bdi></dd></div>
</dl>
<?php if ($pvDeltas && $pvUnitMatches): ?>
<table class="studio-grid">
<thead><tr><th scope="col"><?= esc($tr('fromAccount')) ?> / <?= esc($tr('toAccount')) ?></th><th scope="col"><?= esc($tt('deltaChange')) ?></th></tr></thead>
<tbody>
<?php foreach ($pvDeltas as $acc => $deltaVal): ?>
<tr><td><?= esc($accountLabel($acc)) ?></td><td><bdi dir="ltr"><?= esc(($deltaCents = $toCents($deltaVal)) !== null ? (($deltaCents > 0 ? '+' : '') . $formatCents($deltaCents) . ' ' . $pvUnit) : $tt('balanceUnavailable')) ?></bdi></td></tr>
<?php endforeach; ?>
</tbody>
</table>
<?php elseif (($pv['original_transfer_date'] ?? '') > ($pv['effective_date'] ?? $clinicToday)): ?>
<p class="report-empty"><?= esc($tt('futureDateBlocked')) ?></p>
<?php endif; ?>
<?php if ($canReverse && ($pv['original_transfer_date'] ?? '') <= ($pv['effective_date'] ?? $clinicToday) && $pvUnitMatches): ?>
<form method="post" action="<?= base_url('finance/transfers/' . $origId . '/reverse') ?>" class="studio-form">
<?= csrf_field() ?>
<?= view('components/studio_context') ?>
<input type="hidden" name="key" value="<?= esc((string) ($review['input']['key'] ?? ''), 'attr') ?>">
<input type="hidden" name="confirm" value="1">
<?php if (!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc((string) $return_to, 'attr') ?>"><?php endif ?>
<footer class="reports-filter-actions">
<button type="submit" class="button primary"><?= esc($tt('confirmReverse')) ?></button>
<a class="button secondary" href="<?= esc(base_url('finance/transfers' . (!empty($return_to) ? '?return_to=' . rawurlencode((string) $return_to) : '')), 'attr') ?>"><?= esc($tt('cancel')) ?></a>
</footer>
</form>
<?php else: ?>
<p class="form-notice form-notice--error" role="alert"><?= esc(($pv['original_transfer_date'] ?? '') > ($pv['effective_date'] ?? $clinicToday) ? $tt('futureDateBlocked') : (!$pvUnitMatches ? $tt('currencyUnavailable') : $tt('unauthorized'))) ?></p>
<a class="button secondary" href="<?= base_url('finance/transfers') ?>"><?= esc($tt('back')) ?></a>
<?php endif; ?>
</section>
<?php endif; ?>

<div class="treasury-transfer-layout"><section class="form-section"><header><h2><?= esc($tr('recordTransfer')) ?></h2></header>
<?php if (!empty($financeRetry)): ?>
    <?= view('finance/partials/creation_errors', ['rejection' => $financeRetry, 'focusSummary' => true]) ?>
<?php endif ?>
<form method="post" action="<?= base_url('finance/transfers/store') ?>" class="studio-form" data-unsaved-form<?= $fields ? ' data-recovered' : '' ?>><?= csrf_field() ?>
<?= view('components/studio_context') ?>
<input type="hidden" name="request_key" value="<?= esc($requestKey, 'attr') ?>">
<input type="hidden" name="expected_currency" value="<?= esc($unit, 'attr') ?>">
<?php if ($unit === ''): ?><p class="form-notice form-notice--error" role="alert"><?= esc($tt('createCurrencyUnavailable')) ?></p><?php endif ?>
<div class="form-grid">
<?php foreach (['from_account' => 'fromAccount', 'to_account' => 'toAccount'] as $name => $label): ?><div class="form-field"><label for="transfer-<?= $name ?>"><?= esc($tr($label)) ?></label><select id="transfer-<?= $name ?>" name="<?= $name ?>" required><option value=""><?= esc($tr('selectAccount')) ?></option><?php foreach ($liquidity_account_options ?? [] as $key => $value): ?><option value="<?= esc($key, 'attr') ?>" <?= ($fields[$name] ?? '') === $key ? 'selected' : '' ?>><?= esc($value) ?></option><?php endforeach; ?></select></div><?php endforeach; ?>
<div class="form-field form-field--wide"><label for="transfer-type"><?= esc($tr('transferType')) ?></label><select id="transfer-type" name="transfer_type" required><?php foreach ($transferTypes as $value => $label): ?><option value="<?= esc($value, 'attr') ?>" <?= ($fields['transfer_type'] ?? '') === $value ? 'selected' : '' ?>><?= esc($tr($label)) ?></option><?php endforeach; ?></select></div>
<div class="form-field"><label for="transfer-amount"><?= esc($tr('amount')) ?><?php if ($unit !== ''): ?> <bdi dir="ltr"><?= esc($unit) ?></bdi><?php endif ?></label><input type="number" step="0.01" min="0.01" name="amount" id="transfer-amount" value="<?= esc(($fields['amount'] ?? ''), 'attr') ?>" required></div><div class="form-field"><label for="transfer-date"><?= esc($tr('date')) ?></label><input type="date" name="transfer_date" id="transfer-date" dir="ltr" value="<?= esc($fields['transfer_date'] ?? $clinicToday, 'attr') ?>" required></div>
<div class="form-field form-field--wide"><label for="transfer-notes"><?= esc($tr('notes')) ?></label><textarea name="notes" id="transfer-notes" rows="3"><?= esc($fields['notes'] ?? '') ?></textarea></div></div>
<p class="report-empty"><?= esc($tt('retryIdHint')) ?></p>
<footer class="reports-filter-actions"><button type="submit" class="button primary" <?= $unit !== '' && has_permission('finance', 'create') ? '' : 'disabled' ?>><?= esc($tr('recordTransfer')) ?></button></footer></form></section>
<aside class="record-panel treasury-transfer-context"><h2><?= esc($tr('ownerSummaryTitle')) ?></h2><dl class="workspace-counts"><div><dt><?= esc($tt('loadedTransfers')) ?></dt><dd><?= number_format($transferCount) ?></dd></div><div><dt><?= esc($tt('activeTotal')) ?></dt><dd><bdi dir="ltr"><?= esc($fmtCents($activeTotalCents)) ?></bdi></dd></div></dl><p class="report-empty"><?= esc(lang('Studio.transferLoadedWindow', ['count' => $transferCount])) ?></p><?php if ($unverifiedActiveUnits): ?><p class="form-notice form-notice--error" role="status"><?= esc($tt('mixedUnitsNotice')) ?></p><?php endif; ?><?php if ($reversedPairRows > 0): ?><p class="report-empty"><?= esc($tt('reversedExcludedNote')) ?></p><?php endif; ?><p class="report-empty"><?= esc($tt('limitNote')) ?></p></aside></div>

<section class="record-panel"><header><h2><?= esc($tr('recentTransfers')) ?></h2></header>
<table data-stack-records class="studio-grid treasury-transfers-table" data-grid-widths="11,17,13,13,11,12,11,12"><thead><tr>
<?php foreach (['date', 'transferType', 'fromAccount', 'toAccount', 'amount', 'notes'] as $label): ?><th scope="col"><?= esc($tr($label)) ?></th><?php endforeach; ?>
<th scope="col"><?= esc($tt('status')) ?></th>
<th scope="col"><?= esc($tt('actions')) ?></th>
</tr></thead><tbody>
<?php foreach ($transfers as $transfer):
    $tid = (int) ($transfer['id'] ?? 0);
    $transferDate = (string) ($transfer['transfer_date'] ?? '');
    $isFuture = $transferDate !== '' && $transferDate > $clinicToday;
    $reversedInfo = $reversedBy[$tid] ?? null;
    $reversesInfo = $reverses[$tid] ?? null;
    $isFinanceLinked = !empty($transfer['related_finance_id']);
    $rawRowUnit = $transfer['booked_currency'] ?? null;
    $rowUnit = is_string($rawRowUnit) && in_array($rawRowUnit, $supportedUnits, true) ? $rawRowUnit : '';
    $rowCurrencyCompatible = $rowUnit !== '' && $unit !== '' && $rowUnit === $unit;
    $rowCents = $toCents($transfer['amount'] ?? null);
    $rowAmount = $rowCents === null
        ? $tt('balanceUnavailable')
        : ($formatCents($rowCents) . ' ' . ($rowUnit !== '' ? $rowUnit : $tt('unitUnknown')));
    $eligibleForReverse = $canReverse && $tid > 0 && !$reversedInfo && !$reversesInfo && !$isFinanceLinked && !$isFuture && $rowCurrencyCompatible;
?>
<tr>
<td><bdi dir="ltr"><?= esc($transferDate !== '' ? $transferDate : '—') ?></bdi></td>
<td><?= esc(isset($transferTypes[$transfer['transfer_type'] ?? '']) ? $tr($transferTypes[$transfer['transfer_type']]) : ($transfer['transfer_type'] ?? '—')) ?></td>
<td><?= esc($accountLabel($transfer['from_account'] ?? null)) ?></td>
<td><?= esc($accountLabel($transfer['to_account'] ?? null)) ?></td>
<td><bdi dir="ltr"><?= esc($rowAmount) ?></bdi></td>
<td><bdi><?= esc($transfer['notes'] ?? '—') ?></bdi></td>
<td>
<?php if ($reversedInfo): ?>
    <span><?= esc($tt('reversedBadge', ['id' => (int) $reversedInfo['compensating_id']])) ?></span>
<?php elseif ($reversesInfo): ?>
    <span><?= esc($tt('reversalOfBadge', ['id' => (int) $reversesInfo['original_id']])) ?></span>
<?php elseif ($isFinanceLinked): ?>
    <span><?= esc($tt('reviewNeeded')) ?></span>
<?php else: ?>
    <span><?= esc($tt('activeStatus')) ?></span>
<?php endif; ?>
</td>
<td>
<?php if ($eligibleForReverse): ?>
    <details class="transfer-reverse-disclosure">
        <summary><?= esc($tt('reverse')) ?></summary>
        <form method="post" action="<?= base_url('finance/transfers/' . $tid . '/reverse') ?>" class="studio-form transfer-reverse-form">
            <?= csrf_field() ?>
            <?= view('components/studio_context') ?>
            <input type="hidden" name="key" value="<?= esc(bin2hex(random_bytes(16)), 'attr') ?>">
            <?php if (!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc((string) $return_to, 'attr') ?>"><?php endif ?>
            <div class="transfer-reverse-field">
                <label for="reverse-reason-<?= $tid ?>"><?= esc($tt('reason')) ?></label>
                <input id="reverse-reason-<?= $tid ?>" data-reason-choices="<?= esc(json_encode([$tt('wrongAccount'), $tt('wrongAmount'), $tt('duplicateTransfer')]), 'attr') ?>"
                data-required-message="<?= esc($tt('reasonRequired'), 'attr') ?>" type="text" name="reason" dir="auto" maxlength="240" required>
            </div>
            <div class="transfer-reverse-actions">
                <button type="submit" class="button secondary"><?= esc($tt('reviewReverse')) ?></button>
            </div>
        </form>
    </details>
<?php elseif ($isFinanceLinked): ?>
    <small><?= esc($tt('financeLinkedReview')) ?></small>
<?php elseif ($isFuture && !$reversedInfo && !$reversesInfo): ?>
    <small><?= esc($tt('futureDateBlocked')) ?></small>
<?php elseif (!$rowCurrencyCompatible && !$reversedInfo && !$reversesInfo): ?>
    <small><?= esc($tt('currencyUnavailable')) ?></small>
<?php else: ?>
    <span>—</span>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
<?php if (!$transfers): ?><tr><td colspan="8"><?= esc($tr('noTransfersRecorded')) ?></td></tr><?php endif; ?>
</tbody></table></section></div>
<?php include APPPATH . 'Views/layouts/partials/studio_icons.php'; ?>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/studio-forms.js') ?>?v=<?= esc(asset_version('assets/js/studio-forms.js')) ?>" defer></script>
<?= $this->endSection() ?>
