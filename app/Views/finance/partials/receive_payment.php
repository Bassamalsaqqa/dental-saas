<?php // One task on top of the statement's existing account, access checks and current settlement amounts. ?>
<?php if (!$account): ?>
    <form class="analysis-period receive-patient" data-receive-payment method="get" action="<?= site_url('finance/statements') ?>">
        <input type="hidden" name="task" value="receive">
        <input type="hidden" name="kind" value="patient">
        <div class="form-field">
            <label for="statement-account"><?= esc(lang('Finance.patient')) ?></label>
            <select id="statement-account" name="account"
                <?php if ($patient_search): ?>
                    data-studio-patient-picker data-show-patient-code data-url="<?= site_url('api/search/patients') ?>"
                    data-no-phone="<?= esc(lang('UI.patientNoPhone'), 'attr') ?>"
                <?php else: ?>
                    data-studio-remote-picker data-picker-fields="kind" data-url="<?= site_url('finance/statements?lookup=accounts') ?>"
                <?php endif ?>
                data-placeholder="<?= esc(lang($patient_search ? 'Finance.receivePatientPrompt' : 'Finance.receiveByName'), 'attr') ?>"
                data-clear-label="<?= esc(lang('Studio.clear'), 'attr') ?>"
                data-search-loading="<?= esc(lang('Studio.loadingList'), 'attr') ?>"
                data-search-empty="<?= esc(lang('Finance.statementNoAccounts'), 'attr') ?>"
                data-search-failed="<?= esc(lang('Studio.listFailed'), 'attr') ?>">
                <option value=""><?= esc(lang('Finance.statementChooseAccount')) ?></option>
            </select>
            <p class="money-context-note"><?= esc(lang('Finance.receiveChooseFile')) ?></p>
            <noscript>
                <label for="statement-q"><?= esc(lang('Finance.receiveByName')) ?></label>
                <input id="statement-q" name="q" type="search" maxlength="100" value="<?= esc($q, 'attr') ?>">
                <button class="button primary" type="submit"><?= esc(lang('Finance.filter')) ?></button>
            </noscript>
        </div>
    </form>
<?php else:
    $open = $statement['open_invoices'];
    $single = $open['count'] === 1;
?>
    <section class="record-panel receive-invoices">
        <header>
            <h2 id="receive-patient" tabindex="-1" <?= !$open['count'] ? 'autofocus' : '' ?>><bdi><?= esc($account['name']) ?></bdi> · <bdi dir="ltr"><?= esc($account['code']) ?></bdi></h2>
            <a class="button secondary" href="<?= esc($url(['account' => '', 'q' => '', 'page' => null]), 'attr') ?>"><?= esc(lang('Finance.receiveOtherPatient')) ?></a>
        </header>
        <?php if ($open['uncertain']): ?><p class="money-warning"><?= esc(lang('ReceiptHandoff.uncertain')) ?></p><?php endif ?>
        <?php if ($open['incompatible']): ?><p class="money-warning"><?= esc(lang('ReceiptHandoff.incompatible')) ?></p><?php endif ?>
        <?php if ($open['count']): ?>
            <h3 tabindex="-1" <?= $single ? '' : 'autofocus' ?> aria-describedby="receive-patient"><?= esc(lang('Finance.receiveSelectInvoice')) ?></h3>
            <p><?= esc(lang('ReceiptHandoff.summary', ['count' => $open['count'],
                'total' => "\u{2066}" . $open['total'] . ' ' . $open['currency'] . "\u{2069}"])) ?></p>
            <ul>
                <?php foreach ($open['rows'] as $row): ?>
                    <?php
                    $from = 'finance/statements?' . http_build_query(['kind' => 'patient', 'task' => 'receive',
                        'account' => $filters['account'], 'page' => $page]);
                    $offerHere = in_array((int)$row['id'], $creditOffer['targets'] ?? [], true);
                    $canApplyHere = $offerHere && !empty($creditOffer['canApply']);
                    $invoice = workflow_context_url('finance/' . $row['id'], $from);
                    ?>
                    <li>
                        <div id="receive-invoice-<?= (int) $row['id'] ?>">
                            <a href="<?= esc($invoice . '#finance-settlement', 'attr') ?>">
                                <bdi><?= esc($row['number']) ?></bdi> · <bdi dir="ltr"><?= esc(formatDate($row['date'])) ?></bdi>
                            </a>
                            <?php if (!empty($row['source_review'])): ?><p class="money-warning"><?= esc(lang('Finance.sourceReviewRequired')) ?></p><?php endif ?>
                            <div><?= esc(lang('Finance.remainingNow')) ?> <strong><bdi dir="ltr"><?= esc($row['due'] . ' ' . $open['currency']) ?></bdi></strong></div>
                        </div>
                        <?php if ($offerHere): ?>
                            <?= view('finance/partials/credit_offer', ['offer'=>$creditOffer + ['target'=>$row['id'], 'describeInvoice'=>true, 'focus'=>$single]]) ?>
                        <?php endif ?>
                        <a class="button <?= $canApplyHere ? 'secondary' : 'primary' ?>" href="<?= esc($invoice . '#record-payment', 'attr') ?>" <?= $single && !$canApplyHere ? 'autofocus' : '' ?> aria-describedby="receive-patient receive-invoice-<?= (int) $row['id'] ?>">
                            <?= esc(lang($offerHere ? 'ReceiptLink.receiveNewPayment' : 'Finance.receiveInvoicePayment')) ?>
                        </a>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php elseif (!$open['uncertain'] && !$open['incompatible']): ?>
            <p><?= esc(lang('ReceiptHandoff.none')) ?></p>
        <?php endif ?>
    </section>
<?php endif ?>
