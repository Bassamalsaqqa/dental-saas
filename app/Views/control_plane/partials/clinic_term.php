<?php
use App\Models\ClinicSubscriptionModel;

$standing = $subscription['status'] ?? '';
$retryOperation = $platformOutcome['retryOperation'] ?? null;
$editable = !empty($subscription['id']) && in_array($standing, ['active', 'paused'], true);
$activeTerm = ($subscription['stored_status'] ?? $standing) === 'active';
$term = $activeTerm ? ClinicSubscriptionModel::evaluateStanding(['status'=>'active'] + $subscription) : null;
$grace = ($term['reason'] ?? '') === 'GRACE';
$renew = in_array($term['reason'] ?? null, ['EXPIRED','GRACE'], true);
$extendLabel = $renew ? esc(lang('UI.renewToday')) : $cl('Extend');
$dates = [];
foreach (['start_at'=>'Start', 'end_at'=>'End'] as $field=>$label) {
    $dates[$field] = empty($subscription[$field]) ? ''
        : ClinicSubscriptionModel::formatDisplay($subscription[$field], 'Y-m-d\TH:i:s', 'UTC');
}
$displayDate = static function (string $field) use ($dates, $subscription, $cl): void { ?>
    <?php if ($dates[$field] !== '' && $dates[$field] !== '--'): ?>
        <bdi dir="ltr"><?= esc(str_replace('T', ' ', $dates[$field])) ?> UTC</bdi>
    <?php elseif ($field === 'end_at' && ($subscription[$field] ?? null) === null): ?>
        <?= $cl('NoEnd') ?>
    <?php else: ?>—<?php endif ?>
<?php };
$termStatus = $grace ? esc(lang('UI.inGracePeriod')) : ($subscription ? $clinicState($standing) : $cl('MissingSubscription'));
