<?php
use App\Models\ClinicSubscriptionModel;

$standing = $subscription['status'] ?? '';
$retryOperation = $platformOutcome['retryOperation'] ?? null;
$editable = !empty($subscription['id']) && in_array($standing, ['active', 'paused'], true);
$dates = [];
foreach (['start_at'=>'Start', 'end_at'=>'End'] as $field=>$label) {
    $dates[$field] = empty($subscription[$field]) ? ''
        : ClinicSubscriptionModel::formatDisplay($subscription[$field], 'Y-m-d\TH:i:s', 'UTC');
}
$expected = static function (array $keys) use ($subscription): void { ?>
    <input type="hidden" name="expected_subscription_id" value="<?= (int) $subscription['id'] ?>">
    <?php foreach ($keys as $key): ?>
        <input type="hidden" name="expected_<?= $key ?>" value="<?= esc($subscription[$key] ?? '__NULL__', 'attr') ?>">
    <?php endforeach ?>
<?php };
?>
<section id="clinic-subscription" class="form-section" tabindex="-1">
    <header>
        <h2><?= $cl('Subscription') ?></h2>
        <span class="clinic-state"><?= $subscription ? $clinicState($standing) : $cl('MissingSubscription') ?></span>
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
                        <?php if ($dates[$field] !== '' && $dates[$field] !== '--'): ?>
                            <bdi dir="ltr"><?= esc(str_replace('T', ' ', $dates[$field])) ?> UTC</bdi>
                        <?php elseif ($field === 'end_at' && ($subscription[$field] ?? null) === null): ?>
                            <?= $cl('NoEnd') ?>
                        <?php else: ?>—<?php endif ?>
                    </dd>
                </div>
            <?php endforeach ?>
        </dl>
    <?php endif ?>
    <?php if ($editable && $standing === 'active'): ?>
        <details class="clinic-advanced" <?= $retryOperation === 'extend' ? 'open' : '' ?>>
            <summary><?= $cl('Extend') ?></summary>
            <?php $clinicForm($clinicRoute . '/subscription/extend', $cl('Extend')); ?>
            <?php $expected(['end_at', 'updated_at']) ?>
            <?php if (!isset($subscription['end_at'])): ?>
                <p class="form-notice" data-review-note><?= $cl('UnboundedNote') ?></p>
            <?php endif ?>
            <div class="form-field">
                <label for="clinic-duration"><?= $cl('Duration') ?></label>
                <select id="clinic-duration" name="duration" required>
                    <option value=""><?= $cl('ChooseTerm') ?></option>
                    <option value="monthly"><?= $cl('Month') ?></option>
                    <option value="yearly"><?= $cl('Year') ?></option>
                </select>
            </div>
            <?php $clinicEnd($cl('Extend')); ?>
        </details>
    <?php endif ?>
    <details class="clinic-advanced" <?= !$editable || $retryOperation === 'start' ? 'open' : '' ?>>
        <summary><?= $cl('ShortStart') ?></summary>
        <?php if (empty($plans)): ?>
            <p><?= $cl('NoPlans') ?></p>
            <a class="button secondary" href="<?= base_url('controlplane/plans') ?>"><?= esc(lang('UI.cpPlans')) ?></a>
        <?php else: ?>
            <?php $replacements = $subscription_review['replacements']; ?>
            <?php $clinicForm($clinicRoute . '/subscription/start', $cl($replacements ? 'ChangePlan' : 'StartSubscription')); ?>
            <input type="hidden" name="expected_subscription_review" value="<?= esc($subscription_review['revision'], 'attr') ?>">
            <div data-review-note>
                <?php if ($replacements): ?>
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
    </details>
    <?php if ($editable): ?>
        <details class="clinic-advanced" <?= in_array($retryOperation, ['dates', 'cancel'], true) ? 'open' : '' ?>>
            <summary><?= $cl('AdvancedSubscription') ?></summary>
            <?php $clinicForm($clinicRoute . '/subscription/update-dates', $cl('ChangeDates')); ?>
            <?php $expected(['start_at', 'end_at', 'updated_at']); ?>
            <input name="time_basis" type="hidden" value="UTC">
            <p class="clinic-note" id="subscription-time-help"><?= $cl('DateUTC') ?></p>
            <?php foreach (['start_at'=>'Start', 'end_at'=>'End'] as $field=>$label): ?>
                <div class="form-field">
                    <label for="clinic-<?= $field ?>"><?= $cl($label) ?> · UTC</label>
                    <input id="clinic-<?= $field ?>" type="datetime-local" step="1" name="<?= $field ?>" dir="ltr"
                           value="<?= esc($dates[$field] === '--' ? '' : $dates[$field], 'attr') ?>" aria-describedby="subscription-time-help">
                </div>
            <?php endforeach ?>
            <?php $clinicEnd($cl('ChangeDates')); ?>
            <?php $clinicForm($clinicRoute . '/subscription/cancel', $cl('CancelSubscription')); ?>
            <?php $expected(['updated_at']); ?>
            <input type="hidden" name="canceled_reason" value="manual_cancel">
            <?php $clinicEnd($cl('CancelSubscription')); ?>
        </details>
    <?php endif ?>
</section>
