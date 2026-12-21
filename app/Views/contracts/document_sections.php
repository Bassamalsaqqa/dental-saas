<?php
use App\Services\ChartEvidence;
use App\Services\ContractPresentation;

$chart = ContractPresentation::fromSnapshot($snapshot ?? null);
$chartMessage = ContractPresentation::message($chart['chart_state']);
$terms = ['terms_conditions'=>'TermsConditions', 'payment_terms'=>'PaymentTerms', 'duration_plan'=>'Duration', 'notes'=>'Notes'];
$terms = array_filter($terms, static fn($name) => ($contract[$name] ?? '') !== '', ARRAY_FILTER_USE_KEY);
$creatorName = trim(($contract['creator_first_name'] ?? '') . ' ' . ($contract['creator_last_name'] ?? ''));
?>
<section class="form-section">
    <header><h2><?= $ct('Chart') ?></h2></header>
    <div class="contract-native-snapshot">
        <?php if ($chart['snapshot_svg'] !== null): ?>
            <img src="data:image/svg+xml;base64,<?= base64_encode($chart['snapshot_svg']) ?>" alt="<?= $ct('Chart') ?>">
        <?php elseif ($chart['conditions']): ?>
            <?php $conditions = ChartEvidence::labels(); ?>
            <table class="studio-grid" data-stack-records data-grid-widths="16,30,54" aria-label="<?= $ct('RecordedConditions') ?>">
                <thead><tr>
                    <?php foreach (['Tooth','Condition','Notes'] as $key): ?><th scope="col"><?= $ct($key) ?></th><?php endforeach ?>
                </tr></thead>
                <tbody>
                <?php foreach ($chart['conditions'] as $finding):
                    $condition = $conditions[str_replace(' ', '_', $finding['condition'])] ?? $finding['condition']; ?>
                    <tr>
                        <td><bdi><?= esc($finding['tooth']) ?></bdi></td>
                        <td><bdi><?= esc($condition) ?></bdi></td>
                        <td><bdi><?= nl2br(esc($finding['notes'])) ?></bdi></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
        <?php if ($chartMessage !== null): ?><p><?= esc($chartMessage) ?></p><?php endif ?>
    </div>
</section>
<section class="form-section">
    <header><h2><?= $ct('Items') ?></h2></header>
    <?php if ($items ?? []): ?>
    <table class="studio-grid" data-stack-records data-grid-widths="18,11,42,11,18" aria-label="<?= $ct('Items') ?>">
        <thead><tr>
            <?php foreach (['Code','Tooth','Description','Quantity','Price'] as $key): ?><th scope="col"><?= $ct($key) ?></th><?php endforeach ?>
        </tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <tr>
                <?php foreach (['procedure_code','tooth_no','description','qty'] as $field): ?>
                    <td><bdi><?= nl2br(esc($item[$field] ?? '—')) ?></bdi></td>
                <?php endforeach ?>
                <td><bdi dir="ltr"><?= is_numeric($item['price'] ?? null) ? number_format((float) $item['price'], 2) : '—' ?></bdi></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <?php else: ?><p><?= $ct('NoItems') ?></p><?php endif ?>
    <?php if (($contract['cost_details'] ?? '') !== ''): ?>
        <div class="contract-terms">
            <h3><?= $ct('CostDetails') ?></h3>
            <p><bdi><?= nl2br(esc($contract['cost_details'])) ?></bdi></p>
        </div>
    <?php endif ?>
    <div class="contract-total"><strong><?= $ct('Total') ?></strong><bdi dir="ltr"><?= esc($agreementTotal) ?></bdi></div>
</section>
<section class="form-section">
    <header><h2><?= $ct('Terms') ?></h2></header>
    <?php foreach ($terms as $field=>$key): ?>
        <div class="contract-terms">
            <h3><?= $ct($key) ?></h3>
            <p><bdi><?= nl2br(esc($contract[$field])) ?></bdi></p>
        </div>
    <?php endforeach ?>
    <?php if (!$terms): ?><p><?= $ct('NoTerms') ?></p><?php endif ?>
    <dl class="contract-origin">
        <dt><?= $ct('CreatedBy') ?></dt>
        <dd><bdi><?= $creatorName !== '' ? esc($creatorName) : $ct('Unknown') ?></bdi></dd>
    </dl>
</section>
