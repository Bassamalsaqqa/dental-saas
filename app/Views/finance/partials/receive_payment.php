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
<?php else: ?>
    <section class="record-panel receive-invoices">
        <header>
            <h2 tabindex="-1" autofocus><bdi><?= esc($account['name']) ?></bdi> · <bdi dir="ltr"><?= esc($account['code']) ?></bdi></h2>
            <a class="button secondary" href="<?= esc($url(['account' => '', 'q' => '']), 'attr') ?>"><?= esc(lang('Finance.receiveOtherPatient')) ?></a>
        </header>
        <?php if ($current_settlements): ?>
            <h3><?= esc(lang('Finance.receiveSelectInvoice')) ?></h3>
            <ul>
                <?php foreach ($statement['rows'] as $row): ?>
                    <?php
                    if (!isset($current_settlements[$row['id']])) continue;
                    $from = 'finance/statements?' . http_build_query(['kind' => 'patient', 'task' => 'receive',
                        'account' => $filters['account'], 'page' => $page]);
                    $invoice = workflow_context_url('finance/' . $row['finance_id'], $from);
                    ?>
                    <li>
                        <div id="receive-invoice-<?= (int) $row['id'] ?>">
                            <a href="<?= esc($invoice . '#finance-settlement', 'attr') ?>">
                                <bdi><?= esc($row['reference']) ?></bdi> · <bdi dir="ltr"><?= esc(formatDate($row['document_date'])) ?></bdi>
                            </a>
                            <div><?= esc(lang('Finance.remainingNow')) ?> <strong><bdi dir="ltr"><?= esc($current_settlements[$row['id']]) ?></bdi></strong></div>
                        </div>
                        <a class="button primary" href="<?= esc($invoice . '#record-payment', 'attr') ?>" aria-describedby="receive-invoice-<?= (int) $row['id'] ?>">
                            <?= esc(lang('Finance.receiveInvoicePayment')) ?>
                        </a>
                    </li>
                <?php endforeach ?>
            </ul>
        <?php else: ?>
            <p><?= esc(lang('Finance.receiveCheckPage')) ?></p>
        <?php endif ?>
    </section>
<?php endif ?>
