<section id="clinic-overview" tabindex="-1" aria-label="<?= $cl('Overview') ?>">
    <div class="clinic-summary">
        <section class="form-section">
            <header>
                <h2><?= $cl('Identity') ?></h2>
                <a href="#clinic-access" class="button"><?= $studioIcon('user') ?><?= $cl('JumpAdmin') ?></a>
            </header>
            <dl>
                <div><dt><?= $studioIcon('user') ?><?= $cl('JumpAdmin') ?></dt><dd><bdi><?= esc($adminName) ?></bdi></dd></div>
                <div><dt><?= $studioIcon('people') ?><?= $cl('ActiveTeam') ?></dt><dd><?= isset($staffCount) ? (int) $staffCount : '—' ?></dd></div>
                <div><dt><?= $studioIcon('tooth') ?><?= $cl('Doctors') ?></dt><dd><?= isset($doctorCount) ? (int) $doctorCount : '—' ?></dd></div>
            </dl>
        </section>
        <div class="clinic-shortcuts">
            <a href="#clinic-billing">
                <strong><?= $studioIcon('report') ?><?= $cl('RemainingInvoices') ?></strong>
                <span>
                <?php if (!($invoice_data_available ?? true)): ?>
                    <?= esc(lang('UI.billingDataUnavailable')) ?>
                <?php elseif (empty($invoices) && empty($invoiceStats['remaining']) && empty($invoiceStats['unknown_currency']) && empty($invoiceStats['review'])): ?>
                    <?= $cl('NoInvoices') ?>
                <?php else: ?>
                    <?php foreach ($invoiceStats['remaining'] ?? [] as $unit => $cents): ?>
                        <bdi dir="ltr"><?= esc($unit) ?> <?= esc(\App\Services\PlatformInvoiceOverview::amount($cents)) ?></bdi>
                    <?php endforeach ?>
                    <?php if (!empty($invoiceStats['unknown_currency'])): ?>
                        <?= $cl('UnclassifiedInvoices') ?> · <?= (int) $invoiceStats['unknown_currency'] ?>
                    <?php endif ?>
                    <?php if (!empty($invoiceStats['review'])): ?>
                        <?= $cl('InvoiceReviewCount') ?> · <?= (int) $invoiceStats['review'] ?>
                    <?php endif ?>
                    <?php if (empty($invoiceStats['remaining']) && empty($invoiceStats['unknown_currency']) && empty($invoiceStats['review'])): ?>—<?php endif ?>
                <?php endif ?>
                </span>
            </a>
            <a href="#clinic-whatsapp">
                <strong><?= $studioIcon('message') ?><?= $cl('WhatsApp') ?></strong>
                <span><?= esc(lang('Studio.' . (empty($wa_editor['readable']) ? 'psPolicyUnreadable'
                    : (empty($wa_policy) ? 'psPolicyMissing' : (!empty($wa_policy['suspended']) ? 'psPaused' : 'psPolicyAllowed'))))) ?>
                    <?php if (!empty($wa_editor['readable'])): ?>
                        <span><?= $cl(!empty($wa_editor['entitled']) ? 'PlanEnabled' : 'PlanDisabled') ?></span>
                        <span><?= esc(lang('Studio.' . (!empty($wa_verified) ? 'psCheckedLimits' : 'psQuotaUnverified'))) ?></span>
                    <?php endif ?>
                </span>
            </a>
        </div>
    </div>
    <section class="clinic-plan">
        <div class="studio-contour">
            <?= $cl('Subscription') ?>
            <h2><bdi><?= esc($plan_name ?? '—') ?></bdi></h2>
            <span><?= $termStatus ?></span>
        </div>
        <?php if ($subscription): ?>
            <div><strong><?= $studioIcon('calendar') ?><?= $cl('End') ?></strong> <?php $displayDate('end_at') ?></div>
        <?php endif ?>
        <a class="button primary" href="#clinic-subscription"><?= $studioIcon('calendar') ?><?= $activeTerm && !empty($subscription['id']) ? $extendLabel : $cl('Subscription') ?></a>
    </section>
</section>
