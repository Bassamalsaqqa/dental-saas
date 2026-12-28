<?php
use App\Services\FinanceDocumentSummary;
use App\Services\FinanceTreasuryService;
use App\Services\ProviderCurrencySummary;

$dates = ['start_date' => $day, 'end_date' => $day];
$report = static fn(bool $incoming): string => site_url('finance/reports') . '?'
    . http_build_query($dates + ($incoming ? ['event_direction' => 'in'] : [])) . '#analysis-events';
$mine = !empty($receipts['day']['drawer']);
$dayFilters = ($period ?? []) + ($mine ? ['drawer'=>'mine'] : []);
$pageUrl = static fn(int $page): string => site_url('finance') . '?'
    . http_build_query(['day_page' => $page] + $dayFilters) . '#finance-day-rows';
$amounts = ['receivedTodayAll' => $receipts['total'] ?? null, 'receivedTodayCash' => $receipts['cash'] ?? null]
    + ($receipts['methods'] ?? []);
$summary = $receipts['day'] ?? null;
$unit = $receipts['currency'] ?? null;
$label = static fn(string $key): string => esc(lang('FinanceDay.' . $key));
$money = static fn(?int $cents): string => esc($cents === null ? lang('Finance.receivedTodayUnavailable')
    : ProviderCurrencySummary::native($cents / 100, $unit));
$figures = static function (array $values) use ($label, $money): void { ?>
    <dl>
        <?php foreach ($values as $key => $amount): ?>
            <div><dt><?= $label($key) ?></dt><dd><bdi dir="ltr"><?= $money($amount) ?></bdi></dd></div>
        <?php endforeach ?>
    </dl>
<?php };
?>
<section class="money-receipts finance-day" aria-labelledby="money-receipts-title">
    <header>
        <h2 id="money-receipts-title"><?= $label('net') ?></h2>
        <time datetime="<?= esc($day, 'attr') ?>" dir="ltr"><?= esc(formatDate($day)) ?></time>
    </header>
    <?php if ($summary === null): ?>
        <p class="money-warning"><?= $label(!empty($receipts['day_limit']) ? 'limit' : 'missing') ?></p>
        <a class="button secondary" href="<?= esc($report(false), 'attr') ?>"><?= $label('dayReport') ?></a>
    <?php else: ?>
        <?php $totals = $summary['totals']; ?>
        <strong class="finance-day-net"><bdi dir="ltr"><?= $money($totals['net']) ?></bdi></strong>
        <p><?= $label('allMethods') ?></p>
        <?php $figures(array_intersect_key($totals, array_flip(['gross', 'corrections', 'refunds']))); ?>
        <?php if ($summary['earlier']): ?>
            <p class="money-warning"><?= $label('priorHelp') ?></p>
        <?php endif ?>
        <?php if ($summary['excluded']): ?>
            <p class="money-warning"><?= esc(lang('FinanceDay.excluded', [$summary['excluded']])) ?></p>
        <?php endif ?>
        <?php if ($summary['undated']): ?><p class="money-warning"><?= $label('undated') ?></p><?php endif ?>
        <?php foreach (array_diff_key($totals, array_flip(['gross', 'corrections', 'refunds', 'net'])) as $key => $value): ?>
            <?php if ($value !== 0): ?>
                <p><?= $label($key) ?> · <strong><bdi dir="ltr"><?= $money($value) ?></bdi></strong></p>
            <?php endif ?>
        <?php endforeach ?>
        <?php if (!$summary['count']): ?>
            <p><?= $label('empty') ?></p>
        <?php else: ?>
            <section id="finance-day-rows" aria-labelledby="day-rows-heading">
                <h3 id="day-rows-heading"><?= $label('rows') ?> <bdi>(<?= (int) $summary['count'] ?>)</bdi></h3>
                <ul>
                    <?php
                    $voidedFinanceIds = is_array($summary['voided_finance_ids'] ?? null) ? $summary['voided_finance_ids'] : [];
                    $receiptStatuses = is_array($summary['receipt_statuses'] ?? null) ? $summary['receipt_statuses'] : [];
                    foreach ($summary['rows'] as $candidate) {
                        if (($candidate['group'] ?? '') === 'corrections') {
                            if (!empty($candidate['finance_id'])) $voidedFinanceIds[(int) $candidate['finance_id']] = true;
                            if (($candidate['event_source'] ?? '') === 'direct_transaction' && !empty($candidate['original_id'])) {
                                $voidedFinanceIds[(int) $candidate['original_id']] = true;
                            }
                        }
                    }
                    $dayPage = (int) ($summary['page'] ?? 1);
                    $dayReturnTo = 'finance?' . http_build_query($dayFilters + ($dayPage > 1 ? ['day_page' => $dayPage] : []));
                    foreach ($summary['rows'] as $row):
                        $transfer = $row['event_source'] === 'liquidity_transfer';
                        $url = $transfer ? 'finance/transfers' : ($row['finance_id'] ? 'finance/' . (int) $row['finance_id'] : 'finance/payouts');
                        $recordTargetUrl = $transfer || $row['finance_id'] ? workflow_context_url($url, $dayReturnTo) : site_url($url);
                        if ($row['finance_id']) {
                            $recordTargetUrl .= match ($row['event_source']) {
                                'provider_payout_payment' => !empty($row['provider_payout_id']) ? '#provider-allocation-' . (int) $row['provider_payout_id'] : '',
                                'invoice_settlement', 'expense_settlement' => !empty($row['id']) ? '#receipt-' . (int) $row['id'] : '',
                                'direct_transaction' => !empty($row['original_id']) ? '#receipt-links' : '',
                                default => '',
                            };
                        }
                        $correctTargetUrl = '';
                        $correctLabel = lang('ReceiptLink.editCorrect');
                        $reason = null;
                        if ($row['group'] === 'gross' && !empty($row['finance_id'])) {
                            if ($row['event_source'] === 'invoice_settlement' && !empty($row['id'])) {
                                $paymentId = (int) $row['id'];
                                $eligibility = $summary['invoice_receipts'][$paymentId] ?? [];
                                if (($canCorrectInvoice ?? false) === true && ($eligibility['can_correct'] ?? false) === true) {
                                    if (empty($eligibility['can_void'])) $correctLabel = lang('ReceiptLink.returnMoneyToPatient');
                                    $correctTargetUrl = workflow_context_url($url . '?correct_receipt=' . $paymentId, $dayReturnTo)
                                        . '#receipt-' . $paymentId;
                                } else {
                                    $reason = ($canCorrectInvoice ?? false) ? ($eligibility['reason'] ?? null) : 'ReceiptLink.reasonViewOnly';
                                }
                            } elseif (($canCorrect ?? false) === true && $row['event_source'] === 'direct_transaction'
                                && empty($row['voided']) && empty($voidedFinanceIds[(int) $row['finance_id']])) {
                                $correctTargetUrl = $recordTargetUrl . (str_contains($recordTargetUrl, '?') ? '&' : '?') . 'correct=1#receipt-links';
                            }
                        }
                        $method = $row['payment_method'];
                        $account = $row['liquidity_account'];
                        $rowReceiptStatus = ($row['event_source'] === 'direct_transaction' && $row['group'] === 'gross' && !empty($row['finance_id']))
                            ? ($receiptStatuses[(int) $row['finance_id']] ?? null)
                            : null;
                    ?>
                        <li>
                            <span><?= $label($row['group']) ?>
                                <?php if (!empty($row['patient_label'])): ?> · <bdi><?= esc($row['patient_label']) ?></bdi><?php endif ?>
                                <?php if (is_array($rowReceiptStatus) && !empty($rowReceiptStatus['effective'])): ?>
                                    <small><?= esc(lang($rowReceiptStatus['label_key'])) ?></small>
                                <?php endif ?>
                                <?php if (!empty($row['original_id'])): ?>
                                    <small><?= $label('original') ?> <bdi dir="ltr">#<?= (int) $row['original_id'] ?> · <?= esc($row['original_date']) ?></bdi></small>
                                <?php endif ?>
                            </span>
                            <div class="finance-day-ref">
                                <?php if ($row['event_source'] === 'invoice_settlement' && !empty($row['id'])): ?>
                                    <bdi dir="ltr">#<?= (int)$row['id'] ?></bdi>
                                <?php endif ?>
                                <a href="<?= esc($recordTargetUrl, 'attr') ?>"><bdi dir="ltr"><?= esc($row['reference']) ?></bdi></a>
                                <?php if ($correctTargetUrl !== ''): ?>
                                    <a class="finance-day-correct" href="<?= esc($correctTargetUrl, 'attr') ?>" aria-label="<?= esc($correctLabel . ' · ' . $row['reference'], 'attr') ?>"><?= esc($correctLabel) ?></a>
                                <?php elseif ($reason): ?>
                                    <small><?= esc(lang($reason)) ?></small>
                                <?php endif ?>
                            </div>
                            <span>
                                <?php if (!$transfer): ?><?= esc(FinanceDocumentSummary::method($method)) ?><?php endif ?>
                                <?php if (in_array($account, FinanceTreasuryService::ACCOUNTS, true)): ?>
                                    <small><?= esc(lang('Finance.liquidityAccount.' . $account)) ?></small>
                                <?php endif ?>
                            </span>
                            <strong><bdi dir="ltr"><?= $money($row['amount']) ?></bdi>
                                <?php if (is_array($rowReceiptStatus) && !empty($rowReceiptStatus['effective']) && empty($rowReceiptStatus['unknown'])): ?>
                                    <?php if ($rowReceiptStatus['refund_base'] !== '0.00'): ?>
                                        <small><?= esc(lang('Finance.linkedRefund')) ?> <bdi dir="ltr"><?= esc(ProviderCurrencySummary::native($rowReceiptStatus['refund_base'], $rowReceiptStatus['currency'])) ?></bdi></small>
                                    <?php endif ?>
                                    <small><?= esc(lang('ReceiptLink.netBacked')) ?> <bdi dir="ltr"><?= esc(ProviderCurrencySummary::native($rowReceiptStatus['net_base'], $rowReceiptStatus['currency'])) ?></bdi></small>
                                <?php endif ?>
                                <?php if ($row['movement'] === 0 && in_array($row['group'], ['earlier', 'supplierEarlier'], true)): ?>
                                    <small><?= $label('drawer') ?> <bdi dir="ltr"><?= $money($row['movement']) ?></bdi></small>
                                <?php endif ?>
                                <?php if ($row['review'] && $row['amount'] !== null): ?>
                                    <small><?= esc(lang('Finance.receivedTodayUnavailable')) ?></small>
                                <?php endif ?>
                                <?php if ($row['currency'] !== $unit && $row['amount_original'] !== null): ?>
                                    <small><bdi dir="ltr"><?= esc(ProviderCurrencySummary::native($row['amount_original'], $row['currency'])) ?></bdi></small>
                                <?php endif ?>
                            </strong>
                        </li>
                    <?php endforeach ?>
                </ul>
                <?php if ($summary['pages'] > 1): ?>
                    <footer>
                        <?php if ($summary['page'] > 1): ?>
                            <a class="button secondary" href="<?= esc($pageUrl($summary['page'] - 1), 'attr') ?>"><?= esc(lang('Finance.previous')) ?></a>
                        <?php endif ?>
                        <bdi dir="ltr"><?= (int) $summary['page'] ?> / <?= (int) $summary['pages'] ?></bdi>
                        <?php if ($summary['page'] < $summary['pages']): ?>
                            <a class="button secondary" href="<?= esc($pageUrl($summary['page'] + 1), 'attr') ?>"><?= esc(lang('Finance.next')) ?></a>
                        <?php endif ?>
                    </footer>
                <?php endif ?>
            </section>
        <?php endif ?>
        <section id="cash-count">
            <?php $toggle = http_build_query(($period ?? []) + ($mine ? [] : ['drawer'=>'mine'])); ?>
            <h3><?= $label('count') ?> · <?= $label($mine ? 'mine' : 'shared') ?></h3>
            <a class="button secondary" href="<?= esc(site_url('finance') . ($toggle ? '?' . $toggle : '') . '#cash-count', 'attr') ?>"><?= $label($mine ? 'useShared' : 'useMine') ?></a>
            <?php if ($mine): ?><p><?= $label('personalScope') ?></p><?php endif ?>
            <?php if (!empty($drawerMessage)): ?>
                <p role="status"><?= $label($drawerMessage) ?></p>
            <?php endif ?>
            <?php $saveCount = !empty($canCount) && isset($receipts['last_count']);
            if ($last = $receipts['last_count'] ?? []): ?>
                <p><?= $label('lastCount') ?> · <bdi><?= esc(trim($last['first_name'].' '.$last['last_name']) ?: lang('ActivityLog.unknownActor')) ?></bdi>
                    <bdi dir="ltr"><?= esc($last['time'] ?? '') ?></bdi></p>
                <?php foreach (['opening','expected','counted','difference'] as $key): ?>
                    <div><?= $label($key) ?> · <strong><bdi dir="ltr"><?= esc(ProviderCurrencySummary::native($last[$key], $last['currency'])) ?></bdi></strong></div>
                <?php endforeach ?>
            <?php endif ?>
            <?php if ($summary['cash'] === null): ?>
                <p class="money-warning"><?= $label('cashGap') ?></p>
            <?php else: ?>
                <h4><?= $label($last ? 'recount' : 'startCount') ?></h4>
                <?php $figures(array_filter($summary['cash'], static fn ($amount) => $amount !== 0)); ?>
                <noscript><?= $label('javascript') ?></noscript>
                <?php if ($saveCount): ?>
                    <form action="<?= esc(site_url('finance/cash-count'), 'attr') ?>" method="post" id="save-cash-count">
                        <?= csrf_field() ?><?= view('components/studio_context') ?>
                        <input type="hidden" name="key" value="<?= bin2hex(random_bytes(16)) ?>">
                        <?php if ($mine): ?><input type="hidden" name="drawer" value="mine"><?php endif ?>
                        <input type="hidden" name="revision" value="<?= \App\Services\CashCount::revision($day, $receipts, $last) ?>">
                    </form>
                <?php endif ?>
                <div class="finance-day-count" hidden data-day-count="<?= (int) array_sum($summary['cash']) ?>"
                     data-unit="<?= esc($unit, 'attr') ?>" data-pending="<?= esc(lang('FinanceDay.pending'), 'attr') ?>"
                     data-verify="<?= esc(lang('FinanceDay.verify'), 'attr') ?>">
                    <?php foreach (['opening', 'counted'] as $field): ?>
                        <div class="form-field">
                            <label for="day-<?= esc($field) ?>"><?= $label($field) ?> <bdi><?= esc($unit) ?></bdi></label>
                            <input id="day-<?= esc($field) ?>" <?php if ($saveCount): ?>form="save-cash-count" name="<?= esc($field) ?>" required<?php endif ?> inputmode="decimal" autocomplete="off" dir="ltr"
                                   aria-describedby="day-<?= esc($field) ?>-error">
                            <small id="day-<?= esc($field) ?>-error" hidden><?= $label('invalid') ?></small>
                        </div>
                    <?php endforeach ?>
                    <label><input type="checkbox" id="day-confirm" <?php if ($saveCount): ?>form="save-cash-count" name="confirmed" value="1" required<?php endif ?> autocomplete="off"> <?= $label('confirm') ?></label>
                    <dl aria-live="polite" aria-atomic="true">
                        <div><dt><?= $label('expected') ?></dt><dd><bdi id="day-expected"></bdi></dd></div>
                        <div><dt><?= $label('difference') ?></dt><dd><bdi id="day-difference"></bdi></dd></div>
                    </dl>
                    <?php if ($saveCount): ?>
                        <button form="save-cash-count" class="button primary" type="submit" disabled><?= $label('save') ?></button>
                    <?php endif ?>
                </div>
            <?php endif ?>
        </section>
    <?php endif ?>
    <h3><?= $label('grossReport') ?></h3>
    <p><?= $label('scope') ?></p>
    <dl>
        <?php foreach ($amounts as $key => $amount): ?>
            <div>
                <dt><?= esc(lang('Finance.' . $key)) ?></dt>
                <dd><bdi><?= esc($amount === null ? lang('Finance.receivedTodayUnavailable')
                    : ProviderCurrencySummary::native($amount, $unit)) ?></bdi></dd>
            </div>
        <?php endforeach ?>
    </dl>
    <footer>
        <?php if (in_array(null, $amounts, true)): ?><p><?= esc(lang('Finance.receivedTodayReview')) ?></p><?php endif ?>
        <a class="button secondary" href="<?= esc($report(true), 'attr') ?>">
            <?= esc(lang('Finance.receivedTodayRows')) ?>
            <?php if (isset($receipts['count'])): ?><bdi>(<?= (int) $receipts['count'] ?>)</bdi><?php endif ?>
        </a>
    </footer>
</section>
