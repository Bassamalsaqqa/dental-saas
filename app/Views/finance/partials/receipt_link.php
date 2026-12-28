<?php
use App\Services\InvoiceCorrectionMoney as Money;
use App\Services\FinanceTreasuryService;

$t = static fn(string $key, array $args = []): string => esc(lang('ReceiptLink.' . $key, $args));
$tRaw = static fn(string $key): string => lang('ReceiptLink.' . $key);
$msgText = static function (string $key) use ($tRaw): string {
    $translated = $tRaw($key);
    return esc($translated !== 'ReceiptLink.' . $key ? $translated : $key);
};
$opHistoryKeys = [
    'apply' => 'applied',
    'move' => 'moved',
    'release' => 'released',
    'refund' => 'refunded',
    'void' => 'voided',
];

$recordId = (int) $record['id'];
$url = site_url('finance/' . $recordId);
$panelReturnTo = is_string($panel['return_to'] ?? null) && $panel['return_to'] !== '' ? $panel['return_to'] : null;
$linkUrl = static function (array $params = []) use ($url, $panelReturnTo): string {
    if ($panelReturnTo !== null) {
        $params['return_to'] = $panelReturnTo;
    }
    $query = http_build_query(array_filter($params, static fn($v): bool => $v !== null && $v !== ''));
    return $url . ($query !== '' ? '?' . $query : '') . '#receipt-links';
};
$action = esc($url . '/receipt-link', 'attr');
$clinic = (int) $record['clinic_id'];
$isInvoiceRecord = ($record['transaction_type'] ?? '') === 'invoice';
$review = $panel['review'] ?? null;
$choices = $panel['choices'] ?? null;
$unit = (string) ($panel['unit'] ?? ($record['currency'] ?? ''));
$renderAmountTemplate = static function (string $key, ?int $cents) use ($tRaw, $unit): string {
    $template = $tRaw($key);
    if ($cents === null) {
        return esc($template);
    }
    $formatted = '<bdi dir="ltr">' . esc(Money::decimal($cents) . ' ' . $unit) . '</bdi>';
    $parts = explode('{amount}', $template, 2);
    if (count($parts) === 2) {
        return esc($parts[0]) . $formatted . esc($parts[1]);
    }
    return esc($template) . ' (' . $formatted . ')';
};
$funds = $panel['funds'] ?? null;
$history = is_array($panel['history'] ?? null) ? $panel['history'] : [];

// Fail closed: require explicit authorization and activation before exposing any write control.
$canEdit = array_key_exists('can_edit', $panel)
    ? $panel['can_edit'] === true
    : (isset($can_edit) && $can_edit === true);

$financeCheckoutConfig = function_exists('config') ? config('FinanceCheckout') : null;
$writesEnabled = array_key_exists('writes_enabled', $panel)
    ? $panel['writes_enabled'] === true
    : (is_object($financeCheckoutConfig)
        && property_exists($financeCheckoutConfig, 'receiptLinksEnabled')
        && $financeCheckoutConfig->receiptLinksEnabled === true);

$allowedOps = array_values(array_intersect(
    array_keys($opHistoryKeys),
    is_array($panel['operations'] ?? null)
        ? $panel['operations']
        : (is_array($panel['allowed_operations'] ?? null) ? $panel['allowed_operations'] : [])
));
$supportsOp = static fn(string $op): bool => in_array($op, $allowedOps, true);

$receiptDate = (string) ($record['paid_date'] ?? ($record['transaction_date'] ?? ''));
$clinicToday = (string) ($panel['clinic_today'] ?? ($clinic_today ?? ''));
$crossDay = $clinicToday !== '' && ($receiptDate !== '' && $receiptDate !== $clinicToday
    || !empty($record['transaction_date']) && $record['transaction_date'] !== $clinicToday);

$totalCents = isset($panel['total']) ? (int) $panel['total'] : 0;
$linkedMap = is_array($funds['linked'] ?? null) ? array_filter($funds['linked'], static fn($v): bool => (int) $v > 0) : [];
$linkedTotal = array_sum(array_map('intval', $linkedMap));
$refundedCents = (int) ($funds['refunded'] ?? 0);
$hasRefundable = isset($funds['refundable']);
$refundableCents = $hasRefundable ? max(0, (int) $funds['refundable']) : 0;
$hasRefundableWithRelease = isset($funds['refundable_with_release']);
$refundableWithReleaseCents = $hasRefundableWithRelease ? max(0, (int) $funds['refundable_with_release']) : $refundableCents;
$freeCents = (int) ($funds['free'] ?? 0);
$hasMultipleRefundSources = (($refundableCents > 0 ? 1 : 0) + count($linkedMap)) > 1;
$recordedFreeCents = array_key_exists('recorded_remainder_cents', $panel) && $panel['recorded_remainder_cents'] !== null
    ? (int) $panel['recorded_remainder_cents']
    : (isset($funds['recorded_free']) ? (int) $funds['recorded_free'] : $freeCents);
$hasRecordedFree = isset($funds['recorded_free']) || (array_key_exists('recorded_remainder_cents', $panel) && $panel['recorded_remainder_cents'] !== null);
$usableNowCents = array_key_exists('usable_now_cents', $panel) ? $panel['usable_now_cents'] : null;
$classificationInfo = is_array($panel['classification'] ?? null) ? $panel['classification'] : [];
$classStatus = (string) ($classificationInfo['status'] ?? '');
$requiresClassification = !empty($classificationInfo['requires_classification']);
$classificationClosed = !empty($classificationInfo['closed']);
$canClassify = !$classificationClosed && !empty($classificationInfo['can_classify']);
$evidenceNeeded = (string) ($panel['evidence_needed'] ?? ($classificationInfo['evidence_needed'] ?? ''));
$reviewerRole = (string) ($panel['reviewer_role'] ?? ($classificationInfo['reviewer_role'] ?? ''));
$isVoid = !empty($funds['void']) || !empty($panel['void']);
$netBacked = max(0, $totalCents - ($isVoid ? $totalCents : $refundedCents));
$canApplyNow = $writesEnabled && $canEdit && $supportsOp('apply') && !$isVoid && $freeCents > 0
    && (!array_key_exists('usable_now_cents', $panel) || ($usableNowCents !== null && (int) $usableNowCents > 0));
$canRefundNow = $writesEnabled && $canEdit && $supportsOp('refund') && !$isVoid && !$requiresClassification;
$refundTask = $supportsOp('refund') && ($hasRefundableWithRelease ? $refundableWithReleaseCents > 0 : (!$hasRefundable || $refundableCents > 0));
$numbers = array_column($history, 'invoice_number', 'invoice_id');

$liquidityOptions = $panel['liquidity_account_options'] ?? ($liquidity_account_options ?? []);
$accountLabel = static function (string $key) use ($liquidityOptions): string {
    if (trim($key) === '') return lang('Finance.unknown');
    if (trim((string)($liquidityOptions[$key] ?? '')) !== '') return $liquidityOptions[$key];
    if (!in_array($key, FinanceTreasuryService::ACCOUNTS, true)) return $key;
    $label = lang('Finance.liquidityAccount.' . $key);
    return $label !== 'Finance.liquidityAccount.' . $key ? $label : $key;
};
if (!$liquidityOptions) {
    foreach (FinanceTreasuryService::ACCOUNTS as $key) $liquidityOptions[$key] = $accountLabel($key);
}

if (!$funds && !$review && !$history && empty($panel['restricted']) && empty($panel['restricted_reason']) && empty($panel['message'])) {
    return;
}

$reasonOptionsByOp = [
    'replace' => [$tRaw('incorrectDetails'), $tRaw('reasonOther')],
    'transfer' => [$tRaw('incorrectPatient'), $tRaw('reasonOther')],
    'apply' => [
        $tRaw('reasonSeparate'),
        $tRaw('reasonOther'),
    ],
    'move' => [
        $tRaw('reasonWrongInvoice'),
        $tRaw('reasonOther'),
    ],
    'release' => [
        $tRaw('reasonRelease'),
        $tRaw('reasonWrongInvoice'),
        $tRaw('reasonOther'),
    ],
    'refund' => [
        $tRaw('reasonRefundOverpaid'),
        $tRaw('reasonRefundCancelled'),
        $tRaw('reasonOther'),
    ],
    'void' => [
        $tRaw('reasonDuplicate'),
        $tRaw('reasonNotReceived'),
        $tRaw('reasonOther'),
    ],
    'classify' => [
        $tRaw('reasonClassifyAdvance'),
        $tRaw('reasonClassifyIncome'),
        $tRaw('reasonOther'),
    ],
];
$canShowClassify = $writesEnabled && $canEdit && $canClassify && !$isVoid && !$isInvoiceRecord && !$history;
$renderClassifyForm = static function (array $targetClasses, string $summaryKey, int $pageNum = 1, string $draftReason = '', bool $open = false) use ($action, $clinic, $unit, $t, $tRaw, $reasonOptionsByOp, $panelReturnTo): void {
    $hasDraftReason = $draftReason !== '';
    ?>
    <details class="rl-op" name="receipt-correction" data-rl-op="classify"<?= $open ? ' open' : '' ?>>
        <summary>
            <span><?= $t($summaryKey) ?></span>
            <small><?= $t('effect_classify') ?></small>
        </summary>
        <form method="post" action="<?= $action ?>" class="rl-form" data-rl-form="classify" data-rl-unit="<?= esc($unit, 'attr') ?>"
              <?php if ($hasDraftReason): ?>data-rl-has-draft="1"<?php endif ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="rendered_clinic_id" value="<?= $clinic ?>">
            <input type="hidden" name="rendered_context" value="<?= \App\Libraries\StudioContext::marker() ?>">
            <input type="hidden" name="key" value="<?= bin2hex(random_bytes(16)) ?>">
            <input type="hidden" name="page" value="<?= $pageNum ?>">
            <input type="hidden" name="operation" value="classify">
            <?php if ($panelReturnTo !== null): ?><input type="hidden" name="return_to" value="<?= esc($panelReturnTo, 'attr') ?>"><?php endif ?>

            <p class="rl-effect rl-effect--neutral">
                <strong><?= $t('noCashChanges') ?></strong>
            </p>
            <p class="rl-notice rl-notice--warning"><strong><?= $t('classifyIncomeWarning') ?></strong></p>

            <fieldset class="rl-field">
                <legend><?= $t('chooseClassification') ?></legend>
                <?php foreach ($targetClasses as $classVal):
                    $optionLabel = $classVal === 'separate_income' ? 'classifyOptionIncome' : 'classifyOptionAdvance';
                ?>
                    <label class="rl-check">
                        <input type="radio" name="classification" value="<?= esc($classVal, 'attr') ?>" required>
                        <span><?= $t($optionLabel) ?></span>
                    </label>
                <?php endforeach ?>
            </fieldset>

            <div class="rl-reason-block" data-rl-reason-container data-rl-op="classify">
                <div class="rl-field">
                    <label for="rl-classify-reason"><?= $t('reason') ?></label>
                    <input id="rl-classify-reason" name="reason" list="why-classify" required maxlength="240" dir="auto" data-rl-reason-input
                           <?php if ($hasDraftReason): ?>value="<?= esc($draftReason, 'attr') ?>"<?php endif ?>>
                    <datalist id="why-classify">
                        <?php foreach ($reasonOptionsByOp['classify'] ?? [] as $optionText):
                            if ($optionText === $tRaw('reasonOther')) continue; ?>
                            <option value="<?= esc($optionText, 'attr') ?>"></option>
                        <?php endforeach ?>
                    </datalist>
                </div>
            </div>

            <p class="rl-live-feedback" role="status" aria-live="polite" data-rl-feedback hidden></p>

            <div class="rl-actions">
                <button type="submit" class="button primary" data-rl-submit><?= $t('review') ?></button>
            </div>
        </form>
    </details>
<?php };

$jsConfig = [
    'unit' => $unit,
    'maxReasonLen' => 240,
    'labels' => [
        'chooseReason' => $tRaw('chooseReason'),
        'reasonLabel' => $tRaw('reason'),
        'reasonOther' => $tRaw('reasonOther'),
        'noteOptional' => $tRaw('noteOptional'),
        'savedReasonPreview' => $tRaw('savedReasonPreview'),
        'reasonCounter' => $tRaw('reasonCounter'),
        'reasonTooLong' => $tRaw('reasonTooLong'),
        'reasonRequired' => $tRaw('reasonRequired'),
        'invalidAmount' => $tRaw('invalidAmount'),
        'amountExceedsFree' => $tRaw('amountExceedsFree'),
        'amountExceedsLinked' => $tRaw('amountExceedsLinked'),
        'amountExceedsDue' => $tRaw('amountExceedsDue'),
        'splitExceedsDue' => $tRaw('splitExceedsDue'),
        'splitInvoiceRequired' => $tRaw('splitInvoiceRequired'),
        'splitAmountRequired' => $tRaw('splitAmountRequired'),
        'amountExceedsRefundable' => $tRaw('amountExceedsRefundable'),
        'refundAmountHelp' => $tRaw('refundAmountHelp'),
        'refundUnassignedLimitHelp' => $tRaw('refundUnassignedLimitHelp'),
        'refundChooseSourceHelp' => $tRaw('refundChooseSourceHelp'),
        'refundSelectedInvoiceLimitHelp' => $tRaw('refundSelectedInvoiceLimitHelp'),
        'refundFromRequired' => $tRaw('refundFromRequired'),
        'sameInvoiceError' => $tRaw('sameInvoiceError'),
        'destRestricted' => $tRaw('destRestricted'),
        'applyNextStep' => $tRaw('applyNextStep'),
        'discardDraftTitle' => $tRaw('discardDraftTitle'),
        'discardDraftMessage' => $tRaw('discardDraftMessage'),
        'discardPreviewMessage' => $tRaw('discardPreviewMessage'),
        'keepEditing' => $tRaw('keepEditing'),
        'discardAndContinue' => $tRaw('discardAndContinue'),
    ],
    'reasonOptions' => $reasonOptionsByOp,
];
?>
<section class="fr-panel receipt-links" id="receipt-links" tabindex="-1" aria-label="<?= $t('history') ?>"
         data-receipt-links data-receipt-id="<?= $recordId ?>" data-clinic-id="<?= $clinic ?>">
    <?php if (!empty($panel['message'])): ?>
        <div class="rl-notice rl-notice--status" role="status" tabindex="-1" autofocus>
            <strong><?= $msgText((string) $panel['message']) ?></strong>
            <?php if ($panel['message'] === 'saved' && $canApplyNow): ?>
                <a class="button secondary" href="<?= esc($linkUrl(['correct' => 1, 'receipt_action' => 'apply']), 'attr') ?>"><?= $t('continueApply') ?></a>
            <?php endif ?>
        </div>
    <?php endif ?>

    <?php if (!$writesEnabled && !$isInvoiceRecord): ?>
        <div class="rl-notice rl-notice--warning" role="status">
            <strong><?= $t('writesDisabled') ?></strong>
        </div>
    <?php endif ?>

    <?php if ($classificationClosed && $canEdit && !$review): ?>
        <p class="rl-notice rl-notice--warning"><?= $t('classificationClosed') ?></p>
    <?php endif ?>

    <?php if ($review):
        $preview = $review['preview'];
        [$file, $first, $last] = $preview['identity'];
        $operation = (string) ($preview['operation'] ?? '');
        $replacement = $preview['replacement'] ?? null;
        $titleKey = $replacement['kind'] ?? $operation;
        $knownOp = isset($opHistoryKeys[$operation]);
        $isClassifyOp = $operation === 'classify';
        $isDangerOp = in_array($operation, ['void', 'refund'], true);
        $canConfirm = $writesEnabled && $canEdit && ($knownOp || ($isClassifyOp && !$classificationClosed))
            && ($operation !== 'void' || ($supportsOp('void') && (!$replacement || !empty($panel['can_replace']))));
        $previewNote = is_string($preview['note'] ?? null) ? trim($preview['note']) : '';
        $previewDate = (string) ($preview['effective_date'] ?? ($preview['business_date'] ?? ($preview['date'] ?? '')));
        $previewReceiptDate = (string) ($preview['receipt_date'] ?? $receiptDate);
        $previewMethod = (string) ($preview['payment_method'] ?? ($review['input']['payment_method'] ?? ''));
        $previewAccount = (string) ($preview['liquidity_account'] ?? ($review['input']['liquidity_account'] ?? ''));
        $previewClass = (string) ($preview['classification'] ?? '');
        $previewPrevClass = (string) ($preview['previous_classification'] ?? '');
    ?>
        <div class="rl-preview">
            <h2 tabindex="-1" autofocus>
                <?php if ($isClassifyOp): ?>
                    <?= $t('classify') ?> · <?= $t($previewClass === 'separate_income' ? 'class_classified_income' : 'class_classified_advance') ?>
                <?php else: ?>
                    <?= $t($knownOp ? $titleKey : 'correct') ?> · <bdi dir="ltr"><?= esc($preview['amount'] . ' ' . $preview['unit']) ?></bdi>
                <?php endif ?>
            </h2>
            <?php if ($replacement): ?>
                <p><strong><?= $t('correctedPayment') ?> · <bdi><?= esc(implode(' ', array_slice($replacement['identity'], 1))) ?></bdi>
                    <bdi dir="ltr"><?= esc($replacement['identity'][0]) ?></bdi></strong>
                    · <bdi dir="ltr"><?= esc($replacement['amount'].' '.$preview['unit']) ?></bdi>
                    · <?= esc(lang('Finance.'.($replacement['method'] === 'bank_transfer' ? 'bankTransferShort' : $replacement['method']))) ?>
                    · <?= esc($accountLabel((string)($replacement['account'] ?? ''))) ?>
                    · <bdi dir="ltr"><?= esc($replacement['date']) ?></bdi></p>
                <p><?= $t('originalAccount') ?> <bdi><?= esc($accountLabel($previewAccount)) ?></bdi></p>
                <p><?= $t('replacementCredit') ?>
                    <strong><bdi dir="ltr"><?= esc(($replacement['available'] ?? $replacement['amount']).' '.$preview['unit']) ?></bdi></strong>
                </p>
            <?php elseif ($knownOp || $isClassifyOp): ?>
                <p class="rl-effect <?= $isDangerOp ? 'rl-effect--danger' : 'rl-effect--neutral' ?>">
                    <strong><?= $t($operation === 'void' ? 'noRefund' : ($operation === 'refund' ? 'cashChanges' : 'cash')) ?></strong>
                    <?php if ($operation !== 'void'): ?><span><?= $t('effect_' . $operation) ?></span><?php endif ?>
                </p>
            <?php endif ?>
            <dl class="rl-summary-grid">
                <div>
                    <dt><?= $t('patient') ?></dt>
                    <dd><bdi><?= esc(trim($first . ' ' . $last)) ?></bdi> · <bdi dir="ltr"><?= esc($file) ?></bdi></dd>
                </div>
                <div>
                    <dt><?= $t('receipt') ?></dt>
                    <dd><bdi dir="ltr"><?= esc($preview['number']) ?></bdi><?php if ($previewReceiptDate !== ''): ?> · <bdi dir="ltr"><?= esc($previewReceiptDate) ?></bdi><?php endif ?></dd>
                </div>
                <?php if ($previewDate !== ''): ?>
                <div>
                    <dt><?= $t('effectiveDate') ?></dt>
                    <dd><bdi dir="ltr"><?= esc($previewDate) ?></bdi></dd>
                </div>
                <?php endif ?>
                <?php if ($operation !== 'void'): ?>
                <div>
                    <dt><?= $t('moneyDirection') ?></dt>
                    <dd>
                        <?php if ($operation === 'refund'): ?>
                            <bdi dir="ltr">-<?= esc($preview['amount'] . ' ' . $preview['unit']) ?></bdi>
                            <?php if ($previewMethod !== ''): ?> · <?= esc(lang('Finance.' . ($previewMethod === 'bank_transfer' ? 'bankTransferShort' : $previewMethod))) ?><?php endif ?>
                            <?php if ($previewAccount !== ''): ?> · <?= esc($accountLabel($previewAccount)) ?><?php endif ?>
                        <?php else: ?>
                            <?= $t('noCashChanges') ?>
                        <?php endif ?>
                    </dd>
                </div>
                <?php endif ?>
                <div>
                    <dt><?= $t('reason') ?></dt>
                    <dd><bdi><?= esc($preview['reason']) ?></bdi></dd>
                </div>
                <?php if ($previewNote !== ''): ?>
                <div>
                    <dt><?= $t('noteLabel') ?></dt>
                    <dd><bdi><?= esc($previewNote) ?></bdi></dd>
                </div>
                <?php endif ?>
            </dl>
            <?php if ($isClassifyOp && $previewPrevClass !== ''): ?>
                <p class="rl-meta"><strong><?= $t('previousClassification') ?>:</strong> <?= $t($previewPrevClass === 'separate_income' ? 'class_classified_income' : 'class_classified_advance') ?></p>
            <?php endif ?>
            <?php if (!$isClassifyOp && !empty($preview['classification']) && $preview['classification'] === 'patient_advance'): ?>
                <p class="rl-meta"><strong><?= $t('class_classified_advance') ?></strong></p>
            <?php endif ?>
            <?php if (!empty($preview['released_links']) && is_array($preview['released_links'])): ?>
                <div class="rl-notice rl-notice--warning">
                    <strong><?= $t($replacement ? 'appliedBeforeAfter' : 'releasedLinksHeading') ?></strong>
                    <ul>
                        <?php foreach ($preview['released_links'] as $rel): ?>
                            <li>
                                <?= $t('invoice') ?> <bdi dir="ltr"><?= esc($rel['invoice_number'] ?? lang('Finance.unknown')) ?></bdi>
                                · <bdi dir="ltr"><?= esc((string) ($rel['amount'] ?? '') . ' ' . $preview['unit']) ?></bdi>
                                <?php if ($replacement): ?>
                                    · <?= $t('appliedAfter') ?> <bdi dir="ltr"><?= esc(Money::decimal($replacement['retained_cents'][$rel['invoice_id']] ?? 0).' '.$preview['unit']) ?></bdi>
                                <?php endif ?>
                            </li>
                        <?php endforeach ?>
                    </ul>
                </div>
            <?php endif ?>
            <?php if (!empty($preview['changes'])): ?>
                <div class="rl-changes" role="region" aria-label="<?= $t('before') ?> / <?= $t('after') ?>">
                    <?php foreach ($preview['changes'] as $invoiceId=>$change): ?>
                        <div class="rl-change-row">
                            <?php if (isset($panel['affected_invoices'][$invoiceId])): ?>
                                <p class="money-warning"><?= esc(lang('Finance.sourceReviewRequired')) ?></p>
                            <?php endif ?>
                            <span class="rl-change-doc"><?= $t('invoice') ?> <bdi dir="ltr"><?= esc($change['number']) ?></bdi></span>
                            <?php if (isset($change['credit_before'])): ?>
                                <span><?= esc(lang('InvoiceCorrections.patientCredit')) ?> <bdi dir="ltr"><?= esc($change['credit_before'].' '.$preview['unit']) ?></bdi></span>
                                <strong><?= $t('creditAfter') ?> <bdi dir="ltr"><?= esc($change['credit_after'].' '.$preview['unit']) ?></bdi></strong>
                            <?php else: ?>
                            <span><?= $t('before') ?> <bdi dir="ltr"><?= esc($change['before'] . ' ' . $preview['unit']) ?></bdi></span>
                            <strong><?= $t('after') ?> <bdi dir="ltr"><?= esc($change['after'] . ' ' . $preview['unit']) ?></bdi></strong>
                            <?php endif ?>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
            <?php if ($operation !== 'void' && isset($preview['available'])): ?>
                <p class="rl-meta"><?= $t('availableAfter') ?>: <strong><bdi dir="ltr"><?= esc($preview['available'] . ' ' . $preview['unit']) ?></bdi></strong></p>
            <?php endif ?>
            <?php if ($canConfirm): ?>
                <p class="rl-meta"><?= $t('staleBalanceHint') ?></p>
                <form method="post" action="<?= $action ?>" class="rl-confirm-form" data-rl-confirm-form>
                    <?= csrf_field() ?>
                    <input type="hidden" name="rendered_clinic_id" value="<?= $clinic ?>">
                    <input type="hidden" name="rendered_context" value="<?= \App\Libraries\StudioContext::marker() ?>">
                    <input type="hidden" name="key" value="<?= esc($review['input']['key'], 'attr') ?>">
                    <input type="hidden" name="confirm" value="1">
                    <?php if ($panelReturnTo !== null): ?><input type="hidden" name="return_to" value="<?= esc($panelReturnTo, 'attr') ?>"><?php endif ?>
                    <div class="rl-actions">
                        <button type="submit" class="button primary<?= $isDangerOp ? ' rl-button-danger' : '' ?>" data-rl-submit><?= $t('confirm_' . $titleKey) ?></button>
                        <?php $backPage = max(1, (int) ($review['page'] ?? ($panel['return_page'] ?? ($choices['page'] ?? 1)))); ?>
                        <a class="button secondary" data-rl-back-to-actions data-rl-preserves-draft="<?= !empty($panel['draft_preserved']) ? '1' : '0' ?>" href="<?= esc($linkUrl(['correct' => 1, 'page' => $backPage > 1 ? $backPage : null, 'draft' => (!empty($panel['draft_preserved']) && isset($review['draft_ref'])) ? $review['draft_ref'] : null]), 'attr') ?>"><?= $t('backToActions') ?></a>
                        <a class="button secondary" href="<?= esc($linkUrl(), 'attr') ?>"><?= $t('cancel') ?></a>
                    </div>
                </form>
            <?php else: ?>
                <div class="rl-notice rl-notice--warning" role="status">
                    <p><?= $t(match (true) {
                        !$writesEnabled => 'writesDisabled',
                        $isClassifyOp && $classificationClosed => 'classificationClosed',
                        !empty($panel['own_day_only']) => 'ownDayOnly',
                        default => 'restricted',
                    }) ?></p>
                </div>
                <div class="rl-actions">
                    <a class="button secondary" href="<?= esc($linkUrl(), 'attr') ?>"><?= $t('cancel') ?></a>
                </div>
            <?php endif ?>
        </div>
    <?php elseif (!empty($panel['restricted'])): ?>
        <?php if ($funds && !$isInvoiceRecord): ?>
            <dl class="rl-summary" aria-label="<?= $t('allocationSummary') ?>">
                <?php if ($receiptDate !== ''): ?>
                    <div>
                        <dt><?= $t('originalReceiptDate') ?></dt>
                        <dd><bdi dir="ltr"><?= esc($receiptDate) ?></bdi></dd>
                    </div>
                <?php endif ?>
                <div>
                    <dt><?= $t('recordedRemainder') ?></dt>
                    <dd><bdi dir="ltr"><?= esc(Money::decimal($recordedFreeCents) . ' ' . $unit) ?></bdi></dd>
                </div>
                <div>
                    <dt><?= $t('available') ?></dt>
                    <dd><?= $usableNowCents === null ? esc(lang('Finance.historicalBalanceUnavailable')) : '<bdi dir="ltr">' . esc(Money::decimal((int) $usableNowCents) . ' ' . $unit) . '</bdi>' ?></dd>
                </div>
            </dl>
        <?php endif ?>
        <div class="rl-notice <?= $requiresClassification ? 'rl-notice--warning' : 'rl-notice--restricted' ?>" role="status">
            <?php if (($panel['restricted_reason'] ?? '') === 'reasonCurrencyUnverified'): ?>
                <a class="button secondary" href="#currency-review"><?= $t('reviewEvidence') ?></a>
            <?php else: ?>
            <h2><?= $t($requiresClassification ? 'classifyTitle' : 'restrictedTitle') ?></h2>
            <?php if ($classStatus === 'classified_income'): ?>
                <p><strong><?= $t('class_classified_income') ?></strong></p>
            <?php elseif ($requiresClassification): ?>
                <p><?= $t('classifyWarning') ?></p>
                <p><strong><?= $t('classifyIncomeWarning') ?></strong></p>
            <?php else: ?>
                <p><?php if (!empty($panel['restricted_reason']) && is_string($panel['restricted_reason'])): ?><?= $msgText($panel['restricted_reason']) ?><?php else: ?><?= $t('restricted') ?><?php endif ?></p>
            <?php endif ?>
            <?php if (!in_array($evidenceNeeded, ['', 'none', 'manager_reconciliation'], true)): ?>
                <?php $evKey = 'evidence_' . $evidenceNeeded; ?>
                <?php if ($tRaw($evKey) !== 'ReceiptLink.' . $evKey): ?>
                    <p class="rl-meta"><?= $t($evKey) ?></p>
                <?php endif ?>
            <?php endif ?>
            <?php if (!$requiresClassification && !$canShowClassify && $classStatus !== 'classified_income' && ($panel['restricted_reason'] ?? '') !== 'reasonViewOnly'): ?>
                <p><?= $t('reconcileEvidence') ?></p>
            <?php endif ?>
            <?php if ($reviewerRole !== ''): ?>
                <?php $revKey = 'reviewer_' . $reviewerRole; ?>
                <?php if ($tRaw($revKey) !== 'ReceiptLink.' . $revKey): ?>
                    <p class="rl-meta"><?= $t($revKey) ?></p>
                <?php endif ?>
            <?php endif ?>
            <?php endif ?>
            <?php if ($refundedCents > 0): ?>
                <p class="rl-meta"><?= $t('restrictedNoRefund') ?></p>
            <?php endif ?>
            <?php if (!empty($panel['contract_url'])): ?>
                <a class="button secondary" href="<?= esc($panel['contract_url'], 'attr') ?>"><?= $t('openContract') ?></a>
            <?php elseif (!empty($panel['payout_link'])): ?>
                <a class="button secondary" href="#provider-payouts"><?= $t('openPayouts') ?></a>
            <?php elseif (!empty($panel['clinical_source_url']) && ($panel['restricted_reason'] ?? '') === 'reasonClinicalLink'): ?>
                <div class="rl-actions">
                    <a class="button secondary" href="<?= esc((string) $panel['clinical_source_url'], 'attr') ?>"><?= esc(lang('Finance.viewClinicalRecord')) ?></a>
                </div>
            <?php endif ?>
        </div>
        <?php if ($classStatus === 'classified_income' && $canShowClassify):
            $reclassDraft = is_array($panel['draft'] ?? null) ? $panel['draft'] : [];
            $reclassReason = (($reclassDraft['operation'] ?? '') === 'classify' && is_string($reclassDraft['reason'] ?? null) && mb_strlen(trim($reclassDraft['reason'])) <= 240)
                ? trim($reclassDraft['reason']) : '';
            $renderClassifyForm(['patient_advance'], 'reclassify', 1, $reclassReason, $reclassReason !== '');
        endif ?>
    <?php elseif ($funds && !$isInvoiceRecord): ?>
        <dl class="rl-summary" aria-label="<?= $t('allocationSummary') ?>">
            <?php if ($receiptDate !== ''): ?>
                <div>
                    <dt><?= $t('originalReceiptDate') ?></dt>
                    <dd><bdi dir="ltr"><?= esc($receiptDate) ?></bdi></dd>
                </div>
            <?php endif ?>
            <?php if ($totalCents > 0): ?>
                <div>
                    <dt><?= $t('netBacked') ?></dt>
                    <dd><bdi dir="ltr"><?= esc(Money::decimal($netBacked) . ' ' . $unit) ?></bdi></dd>
                </div>
            <?php endif ?>
            <?php if ($linkedTotal > 0): ?>
                <div>
                    <dt><?= $t('alreadyLinked') ?></dt>
                    <dd><bdi dir="ltr"><?= esc(Money::decimal($linkedTotal) . ' ' . $unit) ?></bdi></dd>
                </div>
            <?php endif ?>
            <?php if ($refundedCents > 0): ?>
                <div>
                    <dt><?= $t('alreadyRefunded') ?></dt>
                    <dd><bdi dir="ltr"><?= esc(Money::decimal($refundedCents) . ' ' . $unit) ?></bdi></dd>
                </div>
            <?php endif ?>
            <?php if ($hasRecordedFree && $recordedFreeCents !== $freeCents): ?>
                <div>
                    <dt><?= $t('recordedRemainder') ?></dt>
                    <dd><bdi dir="ltr"><?= esc(Money::decimal($recordedFreeCents) . ' ' . $unit) ?></bdi></dd>
                </div>
            <?php endif ?>
            <?php if (array_key_exists('usable_now_cents', $panel) && $usableNowCents === null): ?>
                <div>
                    <dt><?= $t('recordedRemainder') ?></dt>
                    <dd><bdi dir="ltr"><?= esc(Money::decimal($recordedFreeCents) . ' ' . $unit) ?></bdi></dd>
                </div>
                <div class="rl-summary-highlight">
                    <dt><?= $t('available') ?></dt>
                    <dd><?= esc(lang('Finance.historicalBalanceUnavailable')) ?></dd>
                </div>
            <?php else: ?>
                <div class="rl-summary-highlight">
                    <dt><?= $t($canApplyNow ? 'available' : 'recordedRemainder') ?></dt>
                    <dd><strong><bdi dir="ltr"><?= esc(Money::decimal($freeCents) . ' ' . $unit) ?></bdi></strong></dd>
                </div>
            <?php endif ?>
            <?php if ($canRefundNow && $hasRefundable): ?>
                <div>
                    <dt><?= $t('refundable') ?></dt>
                    <dd><bdi dir="ltr"><?= esc(Money::decimal($refundableCents) . ' ' . $unit) ?></bdi></dd>
                </div>
            <?php endif ?>
            <?php if ($canRefundNow && $hasRefundableWithRelease && $refundableWithReleaseCents > $refundableCents): ?>
                <div>
                    <dt><?= $t($hasMultipleRefundSources ? 'refundableTotalAcrossSources' : 'refundableWithRelease') ?></dt>
                    <dd><bdi dir="ltr"><?= esc(Money::decimal($refundableWithReleaseCents) . ' ' . $unit) ?></bdi></dd>
                </div>
            <?php endif ?>
        </dl>
        <?php if ($canRefundNow && $hasMultipleRefundSources && $hasRefundableWithRelease && $refundableWithReleaseCents > $refundableCents): ?>
            <p class="rl-meta"><?= $t('refundMultiSourceHint') ?></p>
        <?php endif ?>
        <?php if ($requiresClassification && $classStatus === 'unclassified_historical'): ?>
            <p class="rl-notice rl-notice--warning"><?= $t('classifyWarning') ?></p>
            <?php if ($canShowClassify && !$choices): ?>
                <?php $renderClassifyForm(['patient_advance', 'separate_income'], 'classify'); ?>
            <?php endif ?>
        <?php endif ?>
        <?php if ($classStatus === 'classified_advance' || (!$writesEnabled && in_array($classStatus, ['classified_income', 'unclassified_historical'], true))): ?>
            <p class="rl-meta"><strong><?= $t('class_' . $classStatus) ?></strong></p>
        <?php endif ?>
        <?php if ($crossDay): ?>
            <p class="rl-meta"><?= $t('crossDayHelp') ?></p>
        <?php endif ?>
        <?php if ($refundedCents > 0): ?>
            <p class="rl-meta"><?= $t('restrictedNoRefund') ?></p>
        <?php endif ?>

        <?php if (!empty($panel['own_day_only'])): ?><p class="rl-meta"><?= $t('ownDayOnly') ?></p><?php endif ?>
        <?php if ($isVoid && !empty($panel['replacement_id'])): ?>
            <a class="button secondary" href="<?= esc(site_url('finance/'.(int)$panel['replacement_id']), 'attr') ?>"><?= $t('correctedPayment') ?></a>
        <?php elseif ($isVoid && $history && ($classificationInfo['reason_code'] ?? '') === 'already_voided'
            && ($record['transaction_type'] ?? '') === 'payment' && $writesEnabled && $canEdit): ?>
            <?php
            $canFindPatient = ($panel['can_find_patient'] ?? false) === true;
            $canCreatePayment = $canFindPatient && ($panel['can_create_payment'] ?? false) === true;
            $replacementReturn = 'finance/' . $recordId;
            if ($canCreatePayment && $panelReturnTo !== null
                && \App\Libraries\PatientHistoryReturn::isDestination((int) ($record['patient_id'] ?? 0), $panelReturnTo)) {
                $ledger = (string) parse_url($panelReturnTo, PHP_URL_QUERY);
                if (str_starts_with($ledger, 'tab=finances')) $replacementReturn .= '?' . $ledger;
            }
            ?>
            <div class="rl-notice rl-notice--status">
                <strong><?= $t('voidDuplicate') ?></strong>
                <p><?= $t('voidDetails') ?></p>
                <p><?= $t('voidPatient') ?></p>
                <p><?= $t($canCreatePayment ? 'voidRecordOnce' : 'voidHandoff') ?></p>
                <?php if ($canFindPatient): ?>
                    <div class="rl-actions">
                        <a class="button secondary" href="<?= esc(site_url('patient'), 'attr') ?>"><?= $t('findPatient') ?></a>
                        <?php if ($canCreatePayment): ?>
                            <a class="button secondary" href="<?= esc(workflow_context_url('finance/create?transaction_type=payment', $replacementReturn), 'attr') ?>"><?= $t('recordVerifiedPayment') ?></a>
                        <?php endif ?>
                    </div>
                <?php endif ?>
            </div>
        <?php elseif (!$writesEnabled || !$canEdit || !$allowedOps): ?>
            <?php if ($writesEnabled && $canEdit && !$allowedOps && !$choices && !$canShowClassify): ?>
                <p class="rl-meta"><?= $t('noEligibleActions') ?></p>
            <?php endif ?>
        <?php elseif (!$choices): ?>
            <div class="rl-actions">
                <?php foreach (['apply'=>$canApplyNow, 'refund'=>$refundTask, 'void'=>$supportsOp('void')] as $op=>$enabled): ?>
                    <?php if ($enabled): ?>
                        <a class="button secondary" href="<?= esc($linkUrl(['correct'=>1, 'receipt_action'=>$op]), 'attr') ?>"><?= $t($op) ?></a>
                    <?php endif ?>
                <?php endforeach ?>
                <?php if (array_diff($allowedOps, ['apply','refund','void']) || !empty($panel['can_replace']) || $canShowClassify || (!$canApplyNow && !$refundTask && !$supportsOp('void'))): ?>
                    <a class="button secondary" href="<?= esc($linkUrl(['correct'=>1]), 'attr') ?>"><?= esc(lang('Finance.morePaymentActions')) ?></a>
                <?php endif ?>
            </div>
        <?php else:
            $onlySource = count($linkedMap) === 1 ? (int) array_key_first($linkedMap) : null;
            $choiceRows = is_array($choices['rows'] ?? null) ? $choices['rows'] : [];
            $choicePage = max(1, (int) ($choices['page'] ?? 1));
            $choicePages = max(1, (int) ($choices['pages'] ?? 1));
            $choiceCount = (int) ($choices['count'] ?? count($choiceRows));
            $isChoiceEligible = static fn(array $c): bool => ($c['eligible'] ?? null) === true;
            $eligibleChoiceRows = array_values(array_filter($choiceRows, $isChoiceEligible));
            $eligibleChoiceIds = array_map(static fn(array $c): int => (int) $c['id'], $eligibleChoiceRows);
            $ineligibleChoiceRows = array_values(array_filter($choiceRows, static fn(array $c): bool => !$isChoiceEligible($c)));
            $ineligibleChoiceIds = array_map(static fn(array $c): int => (int) $c['id'], $ineligibleChoiceRows);
            $choiceReasonText = static function (array $choice) use ($tRaw): string {
                $reasonKey = is_string($choice['ineligible_reason'] ?? null) && $choice['ineligible_reason'] !== ''
                    ? $choice['ineligible_reason']
                    : 'destRestricted';
                $translated = $tRaw($reasonKey);
                return $translated !== 'ReceiptLink.' . $reasonKey ? $translated : $tRaw('destRestricted');
            };

            $options = static function (?int $exclude = null, ?int $selectedId = null) use ($choiceRows, $unit, $isChoiceEligible, $choiceReasonText): void { ?>
                <option value="">—</option>
                <?php foreach ($choiceRows as $choice):
                    $choiceId = (int) $choice['id'];
                    if ($choiceId === $exclude) continue;
                    $dueDecimal = Money::decimal(Money::cents($choice['due']));
                    $eligible = $isChoiceEligible($choice);
                    $reasonText = $eligible ? '' : $choiceReasonText($choice);
                ?>
                    <option value="<?= $choiceId ?>" dir="ltr"
                            data-due="<?= esc($dueDecimal, 'attr') ?>"
                            data-due-cents="<?= Money::cents($choice['due']) ?>"
                            <?php if (!$eligible): ?>disabled data-rl-ineligible="1" data-rl-ineligible-reason="<?= esc($reasonText, 'attr') ?>"<?php endif ?>
                            <?= ($eligible && $selectedId === $choiceId) ? 'selected' : '' ?>>
                        <?= esc($choice['number'] . ' · ' . $choice['date'] . ' · ' . $dueDecimal . ' ' . $unit) ?><?php if (!empty($choice['source_review'])): ?> · <?= esc(lang('Finance.sourceReviewRequired')) ?><?php endif ?><?php if (!$eligible): ?> — <?= esc($reasonText) ?><?php endif ?>
                    </option>
                <?php endforeach ?>
            <?php };

            // Strictly driven by server-supplied $allowedOps plus eligible destination choices.
            $tasks = [];
            if ($supportsOp('apply') && $eligibleChoiceRows && $freeCents > 0) $tasks[] = 'apply';
            if ($supportsOp('move') && \App\Services\StandaloneReceiptProjection::canMove(array_keys($linkedMap), array_flip($eligibleChoiceIds))) $tasks[] = 'move';
            if ($supportsOp('release') && $linkedMap) $tasks[] = 'release';
            if ($refundTask) $tasks[] = 'refund';
            if ($supportsOp('void') && !$isVoid) {
                if (!empty($panel['can_replace'])) array_push($tasks, 'replace', 'transfer');
                $tasks[] = 'void';
            }

            // General correction is a choice. Only resume a permitted operation.
            $defaultOpen = !isset($requestedOperation) && count($tasks) === 1 ? $tasks[0] : null;
            if (in_array($requestedOperation ?? null, $tasks, true)) {
                $defaultOpen = $requestedOperation;
            }
            $draft = is_array($panel['draft'] ?? null) ? $panel['draft'] : [];
            $draftOp = is_string($draft['operation'] ?? null) && in_array($draft['operation'], $tasks, true) ? $draft['operation'] : '';
            if ($draftOp !== '') {
                $defaultOpen = $draftOp;
            }
            $showChoices = count($tasks) > 1 && !$defaultOpen && !$draft && empty($panel['message']);
            $draftTargetIneligible = false;
            if (is_string($draft['operation'] ?? null) && in_array($draft['operation'], ['apply', 'move'], true)) {
                foreach (['target', 'second'] as $draftField) {
                    if ($draftField === 'second' && $draft['operation'] !== 'apply') continue;
                    $rawDraftId = $draft[$draftField] ?? null;
                    $candDraftId = is_scalar($rawDraftId) && preg_match('/^[1-9][0-9]*$/D', (string) $rawDraftId) ? (int) $rawDraftId : 0;
                    if ($candDraftId > 0 && in_array($candDraftId, $ineligibleChoiceIds, true)) {
                        $draftTargetIneligible = true;
                        break;
                    }
                }
            }
            $choiceIds = $eligibleChoiceIds;
            $normalizeDraftAmount = static function (mixed $raw): string {
                if (is_int($raw) || is_float($raw)) {
                    $raw = number_format((float) $raw, 2, '.', '');
                }
                if (!is_string($raw)) {
                    return '';
                }
                $norm = strtr(trim($raw), array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫'), str_split('01234567890123456789.')));
                return preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D', $norm) && (float) $norm > 0 ? $norm : '';
            };
            $refundTreasury = new FinanceTreasuryService();
        ?>
            <h2 tabindex="-1" autofocus<?= $showChoices ? ' id="receipt-correction-heading"' : '' ?>>
                <?= $t($tasks === ['refund'] ? 'returnMoneyToPatient' : 'correct') ?>
                <?php if ($showChoices): ?>
                    <bdi dir="ltr"><?= isset($record['transaction_id']) ? '#'.esc($record['transaction_id']) : esc(lang('Finance.unknown')) ?></bdi>
                    <?php if ($totalCents > 0): ?>
                        <span><?= $t('netBacked') ?> <bdi dir="ltr"><?= esc(Money::decimal($netBacked) . ' ' . $unit) ?></bdi></span>
                    <?php endif ?>
                <?php endif ?>
            </h2>
            <p class="rl-meta"><?php if (empty($panel['can_replace']) && in_array('void', $tasks, true)): ?><?= $t('replacementHelp') ?><?php endif ?>
                <?= $t('oneActionHint') ?> <?= $t('staleBalanceHint') ?></p>

            <?php if (!empty($choices['uncertain']) || !empty($choices['incompatible'])): ?>
                <p class="rl-notice rl-notice--warning"><?= $t('partial') ?></p>
            <?php elseif (!$choiceRows): ?>
                <p class="rl-meta"><?= $t('none') ?></p>
            <?php endif ?>

            <?php if ($draftTargetIneligible): ?>
                <p class="rl-notice rl-notice--warning" role="status"><?= $t('destDraftIneligible') ?></p>
            <?php endif ?>
            <?php if ($ineligibleChoiceRows): ?>
                <p class="rl-notice rl-notice--warning" role="status">
                    <?= $t($eligibleChoiceRows ? 'destSomeUnavailable' : 'destPageUnavailable', ['count' => count($ineligibleChoiceRows)]) ?>
                </p>
                <?php if (!$eligibleChoiceRows || (!in_array('apply', $tasks, true) && !in_array('move', $tasks, true))): ?>
                    <ul class="rl-meta">
                        <?php foreach ($ineligibleChoiceRows as $blockedChoice): ?>
                            <li><bdi dir="ltr"><?= esc($blockedChoice['number'] . ' · ' . $blockedChoice['date'] . ' · ' . Money::decimal(Money::cents($blockedChoice['due'])) . ' ' . $unit) ?></bdi> — <?= esc($choiceReasonText($blockedChoice)) ?></li>
                        <?php endforeach ?>
                    </ul>
                <?php endif ?>
            <?php endif ?>

            <?php if ($choicePages > 1): ?>
                <nav class="rl-pager" aria-label="<?= $t('target') ?>">
                    <span class="rl-page-status"><?= $t('invoicePage', ['page' => $choicePage, 'pages' => $choicePages, 'count' => $choiceCount]) ?></span>
                    <div class="rl-actions">
                        <?php foreach (['previous' => -1, 'next' => 1] as $label => $step):
                            $page = $choicePage + $step;
                            if ($page < 1 || $page > $choicePages) continue; ?>
                            <a class="button secondary" data-rl-pager-link href="<?= esc($linkUrl([
                                'correct' => 1, 'page' => $page, 'receipt_action' => $defaultOpen,
                            ]), 'attr') ?>"><?= $t($label) ?></a>
                        <?php endforeach ?>
                    </div>
                    <p class="rl-meta"><?= $t('olderInvoiceHint') ?></p>
                </nav>
            <?php endif ?>

            <?php if (!$tasks): ?>
                <p class="rl-notice rl-notice--restricted"><?= $t('noEligibleActions') ?></p>
            <?php endif ?>

            <?php
            $secondary = array_values(array_intersect(['move', 'release', 'transfer'], $tasks));
            if (count($secondary) === count($tasks)) $secondary = [];
            $tasks = array_merge(array_diff($tasks, $secondary), $secondary);
            foreach ($tasks as $op):
                if ($op === ($secondary[0] ?? null)): ?>
                    <details <?= in_array($defaultOpen, $secondary, true) ? 'open' : '' ?>>
                        <summary><?= esc(lang('Finance.morePaymentActions')) ?></summary>
                <?php endif;
                $isDangerOp = in_array($op, ['void', 'refund'], true);
                $isDraftOp = $op === $draftOp;
                $draftHasValues = false;
                $staleWarnings = [];

                $selectedFrom = ($op !== 'refund' && $onlySource !== null) ? $onlySource : null;
                if ($isDraftOp && array_key_exists('from', $draft) && $draft['from'] !== '' && $draft['from'] !== null) {
                    $candFrom = is_scalar($draft['from']) && preg_match('/^[1-9][0-9]*$/D', (string) $draft['from']) ? (int) $draft['from'] : 0;
                    if ($candFrom > 0 && isset($linkedMap[$candFrom]) && (int) $linkedMap[$candFrom] > 0) {
                        $selectedFrom = $candFrom;
                        $draftHasValues = true;
                    } else {
                        $selectedFrom = null;
                        $staleWarnings[] = 'staleDraftFrom';
                    }
                }

                $selectedTarget = null;
                if ($isDraftOp && in_array($op, ['apply', 'move'], true) && array_key_exists('target', $draft) && $draft['target'] !== '' && $draft['target'] !== null) {
                    $candTarget = is_scalar($draft['target']) && preg_match('/^[1-9][0-9]*$/D', (string) $draft['target']) ? (int) $draft['target'] : 0;
                    if ($candTarget > 0 && in_array($candTarget, $choiceIds, true) && !($op === 'move' && $candTarget === $selectedFrom)) {
                        $selectedTarget = $candTarget;
                        $draftHasValues = true;
                    } else {
                        $selectedTarget = null;
                        $staleWarnings[] = in_array($candTarget, $ineligibleChoiceIds, true) ? 'destDraftIneligible' : 'staleDraftTarget';
                    }
                }

                $selectedSecond = null;
                if ($isDraftOp && $op === 'apply' && array_key_exists('second', $draft) && $draft['second'] !== '' && $draft['second'] !== null) {
                    $candSecond = is_scalar($draft['second']) && preg_match('/^[1-9][0-9]*$/D', (string) $draft['second']) ? (int) $draft['second'] : 0;
                    if ($candSecond > 0 && in_array($candSecond, $choiceIds, true) && $candSecond !== $selectedTarget) {
                        $selectedSecond = $candSecond;
                        $draftHasValues = true;
                    } else {
                        $staleWarnings[] = in_array($candSecond, $ineligibleChoiceIds, true) ? 'destDraftIneligible' : 'staleDraftTarget';
                    }
                }

                $draftAmount = ($isDraftOp && $op !== 'void') ? $normalizeDraftAmount($draft['amount'] ?? null) : '';
                $draftSplit = ($isDraftOp && $op === 'apply') ? $normalizeDraftAmount($draft['split'] ?? null) : '';
                if ($draftAmount !== '' || $draftSplit !== '') {
                    $draftHasValues = true;
                }

                // Suggestions use only the displayed, verified invoices. Never replace a retry.
                $suggested = $op === 'apply' && !$draft && empty($panel['message']) && $choicePage === 1
                    && !empty($eligibleChoiceRows[0]['date']);
                if ($suggested) {
                    $first = $eligibleChoiceRows[0];
                    $selectedTarget = (int) $first['id'];
                    $amount = min($freeCents, Money::nonNegative($first['due']));
                    $draftAmount = Money::decimal($amount);
                    $remaining = $freeCents - $amount;
                    if ($remaining > 0 && !empty($eligibleChoiceRows[1]['date'])) {
                        $second = $eligibleChoiceRows[1];
                        $selectedSecond = (int) $second['id'];
                        $draftSplit = Money::decimal(min($remaining, Money::nonNegative($second['due'])));
                    }
                }

                $draftMethod = '';
                $draftAccount = '';
                if ($isDraftOp && $op === 'refund') {
                    $candMethod = is_string($draft['payment_method'] ?? null) ? $draft['payment_method'] : '';
                    if (in_array($candMethod, ['cash', 'card', 'bank_transfer', 'check', 'other'], true)) {
                        $draftMethod = $candMethod;
                        $draftHasValues = true;
                    }
                    $candAccount = is_string($draft['liquidity_account'] ?? null) ? $draft['liquidity_account'] : '';
                    if ($candAccount !== '' && isset($liquidityOptions[$candAccount])
                        && ($draftMethod === '' || $refundTreasury->isCompatibleLiquidityAccount($draftMethod, 'out', $candAccount, 'refund'))) {
                        $draftAccount = $candAccount;
                        $draftHasValues = true;
                    }
                }

                $draftReason = '';
                if ($isDraftOp && is_string($draft['reason'] ?? null)) {
                    $candReason = trim($draft['reason']);
                    if ($candReason !== '' && mb_strlen($candReason) <= 240) {
                        $draftReason = $candReason;
                        $draftHasValues = true;
                    }
                }
                $staleWarnings = array_values(array_unique($staleWarnings));
            ?>
            <details class="rl-op<?= $isDangerOp ? ' rl-op--danger' : '' ?>" name="receipt-correction" data-rl-op="<?= $op ?>"<?= $op === $defaultOpen ? ' open' : '' ?>>
                <summary>
                    <span><?= $t($op) ?></span>
                    <small><?= $t('effect_' . $op) ?></small>
                </summary>
                <form method="post" action="<?= $action ?>" class="rl-form" data-rl-form="<?= $op ?>" data-rl-unit="<?= esc($unit, 'attr') ?>"
                      <?php if ($draftHasValues): ?>data-rl-has-draft="1"<?php endif ?>
                      <?php if ($op === 'apply'): ?>data-rl-free-cents="<?= $freeCents ?>"<?php endif ?>
                      <?php if ($op === 'refund' && $hasRefundable): ?>data-rl-refundable-cents="<?= $refundableCents ?>"<?php endif ?>
                      <?php if ($op === 'refund' && $hasRefundableWithRelease): ?>data-rl-refundable-with-release-cents="<?= $refundableWithReleaseCents ?>"<?php endif ?>>
                    <?= csrf_field() ?>
                    <input type="hidden" name="rendered_clinic_id" value="<?= $clinic ?>">
                    <input type="hidden" name="rendered_context" value="<?= \App\Libraries\StudioContext::marker() ?>">
                    <input type="hidden" name="key" value="<?= bin2hex(random_bytes(16)) ?>">
                    <input type="hidden" name="page" value="<?= $choicePage ?>">
                    <input type="hidden" name="operation" value="<?= $op ?>">
                    <?php if ($panelReturnTo !== null): ?><input type="hidden" name="return_to" value="<?= esc($panelReturnTo, 'attr') ?>"><?php endif ?>


                    <?php foreach ($staleWarnings as $staleKey): ?>
                        <p class="rl-notice rl-notice--warning" role="status"><?= $t($staleKey) ?></p>
                    <?php endforeach ?>

                    <?php if ($op === 'replace' && $linkedMap): ?>
                        <p class="rl-meta"><?= $t(count($linkedMap) === 1 ? 'retainSingle' : 'retainSplit') ?></p>
                    <?php elseif (in_array($op, ['void','transfer'], true) && $linkedMap): ?>
                        <div class="rl-notice rl-notice--warning">
                            <p><?= $t($op === 'transfer' ? 'transferWillRestore' : 'voidWillRestore') ?></p>
                            <ul>
                                <?php foreach ($linkedMap as $invId => $invCents): ?>
                                    <li>
                                        <?= $t('invoice') ?> <bdi dir="ltr"><?= esc($numbers[$invId] ?? lang('Finance.unknown')) ?></bdi>
                                        · <bdi dir="ltr"><?= esc(Money::decimal((int) $invCents) . ' ' . $unit) ?></bdi>
                                    </li>
                                <?php endforeach ?>
                            </ul>
                        </div>
                    <?php endif ?>

                    <?php if ($op === 'apply' && ($suggested || count($eligibleChoiceRows) > 1)): ?>
                        <p class="rl-meta"><?= $t($suggested ? 'suggestOldest' : 'applyOneHelp') ?></p>
                    <?php endif ?>

                    <?php if ($op === 'move' || $op === 'release' || ($op === 'refund' && $linkedMap)):
                        $fromRequired = $op !== 'refund' || ($hasRefundable && $refundableCents === 0 && $refundableWithReleaseCents > 0);
                    ?>
                        <div class="rl-field">
                            <label for="rl-<?= $op ?>-from"><?= $t($op === 'release' ? 'releaseFrom' : ($op === 'refund' ? ($fromRequired ? 'releaseFrom' : 'refundInvoiceOptional') : 'from')) ?></label>
                            <select id="rl-<?= $op ?>-from" name="from"<?= $fromRequired ? ' required' : '' ?>>
                                <option value="">—</option>
                                <?php foreach ($linkedMap as $id => $cents):
                                    $cents = (int) $cents;
                                    $selected = $selectedFrom === (int) $id;
                                ?>
                                    <option value="<?= (int) $id ?>" dir="ltr" data-linked-cents="<?= $cents ?>" <?= $selected ? 'selected' : '' ?>>
                                        <?= esc(($numbers[$id] ?? lang('Finance.unknown')) . ' · ' . Money::decimal($cents) . ' ' . $unit) ?>
                                    </option>
                                <?php endforeach ?>
                            </select>
                            <?php if ($op === 'refund' && $fromRequired): ?>
                                <small class="rl-meta"><?= $t('refundFromRequired') ?></small>
                            <?php endif ?>
                        </div>
                    <?php endif ?>

                    <?php if (in_array($op, ['apply', 'move'], true)): ?>
                        <div class="rl-field">
                            <label for="rl-<?= $op ?>-target"><?= $t('target') ?></label>
                            <select id="rl-<?= $op ?>-target" required name="target">
                                <?php $options($op === 'move' ? $selectedFrom : null, $selectedTarget); ?>
                            </select>
                        </div>
                    <?php endif ?>

                    <?php if ($op === 'replace'): ?>
                        <?php $values = ($isDraftOp ? $draft : []) + ['new_amount'=>$record['total_amount'], 'new_method'=>$record['payment_method'], 'new_date'=>$record['paid_date']]; ?>
                        <?= view('finance/partials/replacement_terms', ['values'=>$values, 'panel'=>$panel]) ?>
                    <?php elseif ($op === 'transfer'): ?>
                        <label for="replacementPatient"><?= $t('transfer') ?></label>
                        <?= view('finance/partials/destination_patient', ['isDraftOp'=>$isDraftOp, 'panel'=>$panel]) ?>
                    <?php elseif ($op !== 'void'):
                        $refundFromRequired = $op === 'refund' && $linkedMap && $hasRefundable && $refundableCents === 0 && $refundableWithReleaseCents > 0;
                        $refundHelpKey = 'refundAmountHelp';
                        $initialRefundCap = $refundableCents;
                        if ($op === 'refund') {
                            $selectedFromLinked = ($selectedFrom !== null && isset($linkedMap[$selectedFrom]))
                                ? (int) $linkedMap[$selectedFrom]
                                : null;
                            if ($selectedFromLinked !== null) {
                                $refundHelpKey = $hasMultipleRefundSources ? 'refundSelectedInvoiceLimitHelp' : 'refundAmountHelp';
                                $initialRefundCap = $selectedFromLinked;
                            } elseif ($refundFromRequired) {
                                if ($hasMultipleRefundSources) {
                                    $refundHelpKey = 'refundChooseSourceHelp';
                                    $initialRefundCap = null;
                                } else {
                                    $refundHelpKey = 'refundFromRequired';
                                    $initialRefundCap = $refundableWithReleaseCents;
                                }
                            } elseif ($hasMultipleRefundSources) {
                                $refundHelpKey = 'refundUnassignedLimitHelp';
                                $initialRefundCap = $refundableCents;
                            }
                        }
                    ?>
                        <div class="rl-field">
                            <label for="rl-<?= $op ?>-amount">
                                <?= $t($op === 'release' ? 'releaseAmount' : 'amount') ?>
                                <bdi><?= esc($unit) ?></bdi>
                            </label>
                            <input id="rl-<?= $op ?>-amount" inputmode="decimal" name="amount" dir="ltr" required autocomplete="off"
                                   <?php if ($draftAmount !== ''): ?>value="<?= esc($draftAmount, 'attr') ?>"<?php endif ?>
                                   <?php if ($op === 'refund' && ($hasRefundable || $hasRefundableWithRelease)): ?>aria-describedby="rl-refund-amount-help"<?php endif ?>>
                            <?php if ($op === 'refund' && ($hasRefundable || $hasRefundableWithRelease)): ?>
                                <small id="rl-refund-amount-help" class="rl-meta" data-rl-refund-help aria-live="polite">
                                    <?= $renderAmountTemplate($refundHelpKey, $initialRefundCap) ?>
                                </small>
                            <?php endif ?>
                        </div>
                    <?php endif ?>

                    <?php if ($op === 'refund'): ?>
                        <div class="rl-field-row">
                            <div class="rl-field">
                                <label for="rl-refund-method"><?= $t('refundMethod') ?></label>
                                <select id="rl-refund-method" name="payment_method" required data-rl-refund-method>
                                    <option value=""><?= $t('selectMethod') ?></option>
                                    <?php foreach (['cash', 'card', 'bank_transfer', 'check', 'other'] as $method):
                                        $accounts = array_filter($refundTreasury::ACCOUNTS, static fn(string $acc): bool =>
                                            $refundTreasury->isCompatibleLiquidityAccount($method, 'out', $acc, 'refund'));
                                    ?>
                                        <option value="<?= esc($method, 'attr') ?>" data-accounts="<?= esc(implode(' ', $accounts), 'attr') ?>"<?= $draftMethod === $method ? ' selected' : '' ?>>
                                            <?= esc(lang('Finance.' . ($method === 'bank_transfer' ? 'bankTransferShort' : $method))) ?>
                                        </option>
                                    <?php endforeach ?>
                                </select>
                            </div>
                            <div class="rl-field">
                                <label for="rl-refund-account"><?= $t('refundAccount') ?></label>
                                <select id="rl-refund-account" name="liquidity_account" required data-rl-refund-account>
                                    <option value="">— <?= $t('selectAccount') ?></option>
                                    <?php foreach ($liquidityOptions as $accKey => $accLabel): ?>
                                        <option value="<?= esc($accKey, 'attr') ?>"<?= $draftAccount === $accKey ? ' selected' : '' ?>><?= esc($accLabel) ?></option>
                                    <?php endforeach ?>
                                </select>
                            </div>
                        </div>
                        <div class="rl-field">
                            <span class="rl-label"><?= $t('refundDate') ?></span>
                            <input type="hidden" name="payment_date" value="<?= esc($clinicToday, 'attr') ?>">
                            <p class="rl-meta"><strong dir="ltr"><?= esc($clinicToday) ?></strong> · <?= $t('refundDateFixed', ['date' => $clinicToday]) ?></p>
                        </div>
                    <?php endif ?>

                    <?php if ($requiresClassification && $op !== 'void'): ?>
                        <div class="rl-notice rl-notice--warning">
                            <p><strong><?= $t('classifyIncomeWarning') ?></strong></p>
                            <label class="rl-check">
                                <input type="checkbox" name="classification" value="patient_advance" required>
                                <span><?= $t('classifyConfirm') ?></span>
                            </label>
                        </div>
                    <?php endif ?>

                    <?php if ($op === 'apply' && count($eligibleChoiceRows) > 1): ?>
                        <details class="rl-split-optional"<?= ($selectedSecond !== null || $draftSplit !== '') ? ' open' : '' ?>>
                            <summary><?= $t('split') ?></summary>
                            <div class="rl-field">
                                <label for="rl-apply-second"><?= $t('second') ?></label>
                                <select id="rl-apply-second" name="second"><?php $options(null, $selectedSecond); ?></select>
                            </div>
                            <div class="rl-field">
                                <label for="rl-apply-split"><?= $t('secondAmount') ?> <bdi><?= esc($unit) ?></bdi></label>
                                <input id="rl-apply-split" name="split" inputmode="decimal" dir="ltr" autocomplete="off"
                                       <?php if ($draftSplit !== ''): ?>value="<?= esc($draftSplit, 'attr') ?>"<?php endif ?>>
                            </div>
                        </details>
                    <?php endif ?>

                    <div class="rl-reason-block" data-rl-reason-container data-rl-op="<?= $op ?>">
                        <div class="rl-field">
                            <label for="rl-<?= $op ?>-reason"><?= $t('reason') ?></label>
                            <input id="rl-<?= $op ?>-reason" name="reason" list="why-<?= $op ?>" required maxlength="240" dir="auto" data-rl-reason-input
                                   <?php if ($draftReason !== ''): ?>value="<?= esc($draftReason, 'attr') ?>"<?php endif ?>>
                            <datalist id="why-<?= $op ?>">
                                <?php foreach ($reasonOptionsByOp[$op] ?? [] as $optionText):
                                    if ($optionText === $tRaw('reasonOther')) continue; ?>
                                    <option value="<?= esc($optionText, 'attr') ?>"></option>
                                <?php endforeach ?>
                            </datalist>
                        </div>
                    </div>

                    <p class="rl-live-feedback" role="status" aria-live="polite" data-rl-feedback hidden></p>

                    <div class="rl-actions">
                        <button type="submit" class="button primary<?= $isDangerOp ? ' rl-button-danger' : '' ?>" data-rl-submit><?= $t('review') ?></button>
                    </div>
                </form>
            </details>
            <?php endforeach ?>
            <?php if ($secondary): ?></details><?php endif ?>
            <?php if ($canShowClassify && in_array($classStatus, ['unclassified_historical', 'classified_advance'], true)):
                $classifyTargets = $classStatus === 'classified_advance' ? ['separate_income'] : ['patient_advance', 'separate_income'];
                $classifyLabel = $classStatus === 'classified_advance' ? 'reclassify' : 'classify';
                $classifyDraftReason = (($draft['operation'] ?? '') === 'classify' && is_string($draft['reason'] ?? null) && mb_strlen(trim($draft['reason'])) <= 240)
                    ? trim($draft['reason']) : '';
                $renderClassifyForm($classifyTargets, $classifyLabel, $choicePage, $classifyDraftReason, ($draft['operation'] ?? '') === 'classify');
            endif ?>
            <div class="rl-actions">
                <a class="button secondary" data-rl-cancel="edit" href="<?= esc($linkUrl(), 'attr') ?>"><?= $t('cancel') ?></a>
            </div>
        <?php endif ?>
    <?php endif ?>

    <?php if ($history): ?>
        <div class="rl-history-block">
            <h2><?= $t('history') ?></h2>
            <ol class="rl-history">
                <?php foreach (array_reverse($history) as $entry):
                    $opKey = (string) ($entry['operation'] ?? '');
                    $historyLabel = $opHistoryKeys[$opKey] ?? 'history';
                    $other = $entry[$isInvoiceRecord ? 'receipt_id' : 'invoice_id'] ?? null;
                    $otherNumber = $entry[$isInvoiceRecord ? 'receipt_number' : 'invoice_number'] ?? lang('Finance.unknown');
                    $entryNote = is_string($entry['note'] ?? null) ? trim($entry['note']) : '';
                    $entryActor = is_string($entry['actor_name'] ?? null) ? trim($entry['actor_name']) : '';
                    $entryCreatedAt = is_string($entry['created_at'] ?? null) ? trim($entry['created_at']) : '';
                ?>
                    <li class="rl-history-item rl-history-item--<?= esc($opKey, 'attr') ?>">
                        <div class="rl-history-main">
                            <bdi dir="ltr" class="rl-history-date"><?= esc((string) ($entry['business_date'] ?? '')) ?></bdi>
                            <strong class="rl-history-badge"><?= $t($historyLabel) ?></strong>
                            <bdi dir="ltr" class="rl-history-amount"><?= esc((string) ($entry['amount_base'] ?? '') . ' ' . (string) ($entry['currency'] ?? '')) ?></bdi>
                        </div>
                        <div class="rl-history-meta">
                            <?php if ($other):
                                $otherQuery = $panelReturnTo !== null ? '?return_to=' . rawurlencode($panelReturnTo) : '';
                                $otherCorrectQuery = '?correct=1' . ($panelReturnTo !== null ? '&return_to=' . rawurlencode($panelReturnTo) : '');
                            ?>
                                <a href="<?= esc(site_url('finance/' . (int) $other) . $otherQuery . '#receipt-links', 'attr') ?>">
                                    <?= $t($isInvoiceRecord ? 'receipt' : 'invoice') ?>
                                    <bdi dir="ltr"><?= esc($otherNumber) ?></bdi>
                                </a>
                                <?php if ($isInvoiceRecord && $canEdit && $writesEnabled): ?>
                                    · <a class="rl-correct-link" href="<?= esc(site_url('finance/' . (int) $other) . $otherCorrectQuery . '#receipt-links', 'attr') ?>"><?= $t('correct') ?></a>
                                <?php endif ?>
                            <?php endif ?>
                            <?php if (!empty($entry['reason'])): ?>
                                · <bdi><?= esc($entry['reason']) ?></bdi>
                            <?php endif ?>
                            <?php if ($entryNote !== ''): ?>
                                · <span class="rl-note"><?= $t('noteLabel') ?>: <bdi><?= esc($entryNote) ?></bdi></span>
                            <?php endif ?>
                            <?php if ($entryActor !== ''): ?>
                                · <span><?= $t('auditActor') ?>: <bdi><?= esc($entryActor) ?></bdi></span>
                            <?php endif ?>
                            <?php if ($entryCreatedAt !== ''): ?>
                                · <span><?= $t('recordedAt') ?>: <bdi dir="ltr"><?= esc($entryCreatedAt) ?></bdi></span>
                            <?php endif ?>
                        </div>
                    </li>
                <?php endforeach ?>
            </ol>
        </div>
    <?php endif ?>

    <script type="application/json" id="receipt-link-config"><?= json_encode($jsConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
</section>
