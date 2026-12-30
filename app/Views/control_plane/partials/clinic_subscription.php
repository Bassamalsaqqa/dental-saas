<?php
use App\Models\ClinicSubscriptionModel;

$expected = static function (array $keys) use ($subscription): void { ?>
    <input type="hidden" name="expected_subscription_id" value="<?= (int) $subscription['id'] ?>">
    <?php foreach ($keys as $key): ?>
        <input type="hidden" name="expected_<?= $key ?>" value="<?= esc($subscription[$key] ?? '__NULL__', 'attr') ?>">
    <?php endforeach ?>
<?php };
?>
<section id="clinic-subscription" data-retry="<?= esc($platformOutcome['retryOperation'] ?? '', 'attr') ?>" class="form-section" tabindex="-1">
    <header>
        <h2><?= $cl('Subscription') ?></h2>
        <span class="clinic-state<?= $grace ? ' needs-attention' : '' ?>"><?= $termStatus ?></span>
    </header>
    <?php if (($platformOutcome['section'] ?? null) === 'subscription'): ?>
        <p class="form-notice<?= $platformOutcome['saved'] ? '' : ' form-notice--error' ?>" tabindex="-1" autofocus
           role="<?= $platformOutcome['saved'] ? 'status' : 'alert' ?>"><?= esc($platformOutcome['message']) ?></p>
    <?php endif ?>
    <?php if ($subscription): ?>
        <dl class="clinic-subscription-facts">
            <div>
                <dt><?= $cl('Plan') ?></dt>
                <dd><bdi><?= esc($plan_name ?? '—') ?></bdi></dd>
            </div>
            <?php foreach (['start_at'=>'Start', 'end_at'=>'End'] as $field=>$label): ?>
                <div>
                    <dt><?= $cl($label) ?></dt>
                    <dd>
                        <?php $displayDate($field) ?>
                    </dd>
                </div>
            <?php endforeach ?>
        </dl>
        <?php if (isset($term['until'])): ?>
            <p class="form-notice"><?= esc(lang('UI.subscriptionGrace', [gmdate('Y-m-d H:i', $term['until'])])) ?></p>
        <?php endif ?>
    <?php endif ?>
    <?php if ($editable || $renew): ?>
        <?php $currentTerm = static function () use ($subscription, $plan_name, $displayDate, $cl) { ?>
            <strong><?= esc(lang('SettingsReview.current')) ?></strong>
            <bdi><?= esc($plan_name ?? '—') ?></bdi> · <bdi dir="ltr">#<?= (int) $subscription['id'] ?></bdi>
            <?php foreach (['start_at'=>'Start', 'end_at'=>'End'] as $field=>$label): ?>
                · <?= $cl($label) ?>
                <?php $displayDate($field) ?>
            <?php endforeach ?>
        <?php }; ?>
    <?php endif ?>
    <?php if ($activeTerm && !empty($subscription['id'])): ?>
        <div class="clinic-advanced">
            <h3><?= $extendLabel ?></h3>
            <?php $clinicForm($clinicRoute . '/subscription/extend', null); ?>
            <?php if ($renew): ?><input type="hidden" name="renew_today" value="1"><?php endif ?>
            <?php $expected(['end_at', 'updated_at']) ?>
            <div hidden data-term-review="<?= $extendLabel ?>">
                <span data-term-label="<?= $cl('Plan') ?>"><bdi><?= esc($plan_name ?? '—') ?></bdi> · <bdi dir="ltr">#<?= (int)$subscription['id'] ?></bdi></span>
                <?php foreach (['start_at'=>'Start', 'end_at'=>'End'] as $field=>$label): ?>
                    <span data-term-label="<?= $cl($label) ?>"><?php $displayDate($field) ?></span>
                <?php endforeach ?>
            </div>
            <?php if (!isset($subscription['end_at'])): ?><p class="clinic-note" data-review-note><?= $cl('UnboundedNote') ?></p><?php endif ?>
            <div class="form-field">
                <label for="clinic-duration"><?= $cl($renew ? 'NewTerm' : 'Duration') ?></label>
                <select id="clinic-duration" name="duration" required>
                    <option value=""><?= $cl('ChooseTerm') ?></option>
                    <?php foreach (['monthly'=>'Month', 'yearly'=>'Year'] as $period=>$label):
                        // Only an existing finite end is an exact base. Renewals start at commit time.
                        $end = !$renew && isset($subscription['end_at'])
                            ? ClinicSubscriptionModel::resolveEndAt($period, $subscription['end_at']) : null;
                    ?>
                        <option value="<?= $period ?>" data-term-end="<?= esc(is_string($end) ? $end : '', 'attr') ?>"><?= $cl($label) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <p class="clinic-note" role="status" data-term-projection data-term-label="<?= $cl('NextEnd') ?>"
               data-local-label="<?= $cl('DeviceDate') ?>" data-relative="<?= $cl('TermOnSave') ?>" hidden></p>
            <?php $clinicEnd($extendLabel); ?>
        </div>
        <?php if (isset($subscription['grace_days'], $subscription['end_at'])): ?>
        <div class="clinic-advanced">
            <h3><?= esc(lang('UI.graceDays')) ?> · <?= (int) $subscription['grace_days'] ?></h3>
            <?php $clinicForm($clinicRoute . '/subscription/grace', esc(lang('UI.graceDays'))); ?>
            <?php $expected(['end_at', 'updated_at', 'grace_days']) ?>
            <p class="clinic-note" data-review-note><?php $currentTerm() ?></p>
            <div class="form-field">
                <label for="clinic-grace"><?= esc(lang('UI.graceDays')) ?></label>
                <input id="clinic-grace" name="grace_days" type="number" min="0" max="65535" required value="<?= (int) $subscription['grace_days'] ?>">
            </div>
            <?php $clinicEnd(esc(lang('UI.settingsSave'))); ?>
        </div>
        <?php endif ?>
    <?php endif ?>
    <div class="clinic-advanced">
        <h3><?= $cl('ShortStart') ?></h3>
        <?php if (empty($plans)): ?>
            <p><?= $cl('NoPlans') ?></p>
            <a class="button secondary" href="<?= base_url('controlplane/plans') ?>"><?= esc(lang('UI.cpPlans')) ?></a>
        <?php else: ?>
            <?php $replacements = $subscription_review['replacements']; ?>
            <?php $clinicForm($clinicRoute . '/subscription/start', $cl($replacements ? 'ChangePlan' : 'StartSubscription')); ?>
            <input type="hidden" name="expected_subscription_review" value="<?= esc($subscription_review['revision'], 'attr') ?>">
            <div data-review-note>
                <?php if ($replacements): ?>
                    <p class="clinic-note"><?= esc(lang('SettingsReview.allocation')) ?></p>
                    <strong><?= esc(lang('SubscriptionReview.replaced')) ?></strong>
                    <?php foreach ($replacements as $term): ?>
                        <p>
                            <?= $cl('Subscription') ?> <bdi dir="ltr">#<?= (int) $term['id'] ?></bdi> ·
                            <bdi><?= esc($subscription_plan_names[$term['plan_id']] ?? lang('Studio.pcPlan')) ?></bdi>
                            <bdi dir="ltr">#<?= (int) $term['plan_id'] ?></bdi> · <?= $clinicState($term['status']) ?> ·
                            <?php if ($term['end_at'] === null): ?>
                                <?= $cl('NoEnd') ?>
                            <?php else: ?>
                                <?= $cl('End') ?> <bdi dir="ltr"><?= esc(ClinicSubscriptionModel::formatDisplay($term['end_at'], 'Y-m-d H:i:s', 'UTC')) ?> UTC</bdi>
                            <?php endif ?>
                        </p>
                    <?php endforeach ?>
                <?php else: ?>
                    <p><?= esc(lang('SubscriptionReview.none')) ?></p>
                <?php endif ?>
            </div>
            <div class="form-field">
                <label for="clinic-plan"><?= $cl('Plan') ?></label>
                <select id="clinic-plan" name="plan_id" required>
                    <option value=""><?= $cl('SelectPlan') ?></option>
                    <?php foreach ($plans as $plan): ?>
                        <option value="<?= (int) $plan['id'] ?>"><?= esc($plan['name']) ?> · #<?= (int) $plan['id'] ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-field">
                <label for="clinic-start-duration"><?= $cl('NewTerm') ?></label>
                <select id="clinic-start-duration" name="duration" required>
                    <option value=""><?= $cl('ChooseTerm') ?></option>
                    <option value="monthly"><?= $cl('Month') ?></option>
                    <option value="yearly"><?= $cl('Year') ?></option>
                    <option value="lifetime"><?= $cl('Lifetime') ?></option>
                </select>
            </div>
            <label class="clinic-pause">
                <input type="checkbox" required>
                <span><?= $replacements ? $cl('ConfirmReplacement') : esc(lang('SubscriptionReview.confirm')) ?></span>
            </label>
            <?php $clinicEnd($cl('StartSubscription')); ?>
        <?php endif ?>
    </div>
    <?php if ($editable): ?>
        <div class="clinic-advanced">
            <h3><?= $cl('AdvancedSubscription') ?></h3>
            <?php $clinicForm($clinicRoute . '/subscription/update-dates', $cl('ChangeDates')); ?>
            <?php $expected(['start_at', 'end_at', 'updated_at']); ?>
            <input name="time_basis" type="hidden" value="UTC">
            <p class="clinic-note" id="subscription-time-help" data-review-note><?php $currentTerm() ?> <?= $cl('DateUTC') ?></p>
            <?php foreach (['start_at'=>'Start', 'end_at'=>'End'] as $field=>$label): ?>
                <div class="form-field">
                    <label for="clinic-<?= $field ?>"><?= $cl($label) ?> · UTC</label>
                    <input id="clinic-<?= $field ?>" type="datetime-local" step="1" name="<?= $field ?>" dir="ltr"
                           value="<?= esc($platformOutcome['dateDraft'][$field] ?? ($dates[$field] === '--' ? '' : $dates[$field]), 'attr') ?>" aria-describedby="subscription-time-help">
                </div>
            <?php endforeach ?>
            <?php $clinicEnd($cl('ChangeDates')); ?>
            <?php $clinicForm($clinicRoute . '/subscription/cancel', $cl('CancelSubscription')); ?>
            <?php $expected(['updated_at']); ?>
            <p class="clinic-note" data-review-note><?php $currentTerm() ?> <?= esc(lang('SettingsReview.cancel')) ?></p>
            <input type="hidden" name="canceled_reason" value="manual_cancel">
            <?php $clinicEnd($cl('CancelSubscription')); ?>
        </div>
    <?php endif ?>
</section>
