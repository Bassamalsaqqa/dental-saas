<?php
$feedback = session('period_result');
$label = static fn(string $key, string $date = '') => esc(lang('Finance.'.$key, [$date]));
?>
<details class="form-section" id="period" <?= $feedback ? 'open' : '' ?>>
    <summary><?= $label('periods') ?><?= $through ? ' · '.$label('periodThrough', $through) : '' ?></summary>
    <?php if ($feedback): ?>
        <p class="form-notice" role="status"><?= $label($feedback) ?></p>
    <?php endif ?>
    <?php foreach (['close','reopen'] as $change): ?>
        <?php $closing = $change === 'close';
        if ($closing ? $through >= $yesterday : !$reopen) continue; ?>
        <form method="post" action="<?= esc(site_url('finance/period'), 'attr') ?>" class="form-field">
            <?= csrf_field() ?><?= view('components/studio_context') ?>
            <input type="hidden" name="change" value="<?= $change ?>">
            <input type="hidden" name="period_id" value="<?= (int)$id ?>">
            <input type="hidden" name="last_close" value="<?= (int)$lastClose ?>">
            <?php if ($closing): ?>
                <label for="close-day"><?= $label('closeThrough') ?></label>
                <input id="close-day" type="date" name="through" required max="<?= esc($yesterday,'attr') ?>"
                    <?php if ($through): ?>min="<?= (new DateTimeImmutable($through))->modify('+1 day')->format('Y-m-d') ?>"<?php endif ?>>
            <?php else: ?>
                <p><?= $previous ? $label('keepClosed', $previous) : $label('openAll') ?></p>
                <label for="reopen-why"><?= $label('reopenWhy') ?></label>
                <input id="reopen-why" type="text" name="reason" maxlength="250" required>
            <?php endif ?>
            <label><input type="checkbox" name="confirmed" value="1" required> <?= $label($closing ? 'confirmPeriod' : 'confirmReopen') ?></label>
            <button type="submit" class="button secondary"><?= $label($closing ? 'closePeriod' : 'reopenPeriod') ?></button>
        </form>
    <?php endforeach ?>
</details>
