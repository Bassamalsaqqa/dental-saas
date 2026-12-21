<?php
use App\Services\ProviderCurrencySummary;

$details = site_url('finance/reports') . '?' . http_build_query([
    'start_date' => $day, 'end_date' => $day, 'event_direction' => 'in',
]) . '#analysis-events';
$amounts = ['receivedTodayAll' => $receipts['total'] ?? null, 'receivedTodayCash' => $receipts['cash'] ?? null]
    + ($receipts['methods'] ?? []);
?>
<section class="money-receipts" aria-labelledby="money-receipts-title">
    <header>
        <h2 id="money-receipts-title"><?= esc(lang('Finance.receivedTodayQuestion')) ?></h2>
        <time datetime="<?= esc($day, 'attr') ?>" dir="ltr"><?= esc(formatDate($day)) ?></time>
    </header>
    <dl>
        <?php foreach ($amounts as $label => $amount): ?>
            <div>
                <dt><?= esc(lang('Finance.' . $label)) ?></dt>
                <dd><bdi><?= esc($amount === null ? lang('Finance.receivedTodayUnavailable')
                    : ProviderCurrencySummary::native($amount, $receipts['currency'])) ?></bdi></dd>
            </div>
        <?php endforeach ?>
    </dl>
    <footer>
        <p><?= esc(lang(in_array(null, $amounts, true) ? 'Finance.receivedTodayReview' : 'Finance.receivedTodayScope')) ?></p>
        <a class="button secondary" href="<?= esc($details, 'attr') ?>">
            <?= esc(lang('Finance.receivedTodayRows')) ?>
            <?php if (isset($receipts['count'])): ?><bdi>(<?= (int) $receipts['count'] ?>)</bdi><?php endif ?>
        </a>
    </footer>
</section>
