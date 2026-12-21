<?php
// Delivered only by the explicit review step. Keep the reviewed text and its revision together.
$planId = (int) $plan['id'];
$terms = ['cost_details'=>'CostDetails', 'terms_conditions'=>'TermsConditions', 'payment_terms'=>'PaymentTerms',
    'duration_plan'=>'Duration', 'notes'=>'Notes'];
?>
<dialog id="kioskContractModal" class="kiosk-modal" aria-labelledby="kioskContractTitle">
    <header>
        <h2 id="kioskContractTitle" tabindex="-1" autofocus><?= esc(lang('Kiosk.treatmentPlan')) ?> <bdi dir="ltr">#<?= $planId ?></bdi></h2>
        <form method="dialog"><button type="submit" class="kiosk-button secondary"><?= esc(lang('Studio.kkClose')) ?></button></form>
    </header>
    <p class="kiosk-identity">
        <strong><bdi><?= esc($display_name ?? '') ?></bdi></strong>
        <span><?= esc(lang('Kiosk.total')) ?> <bdi dir="ltr"><?= esc($plan['currency']) ?> <?= number_format((float) $plan['total_cost'], 2) ?></bdi></span>
    </p>
    <h3><?= esc(lang('Kiosk.snapshot')) ?></h3>
    <?php if (!empty($plan['snapshot_svg'])): ?>
        <img class="kiosk-snapshot" alt="<?= esc(lang('Kiosk.snapshot'), 'attr') ?>"
             src="data:image/svg+xml;base64,<?= base64_encode($plan['snapshot_svg']) ?>">
    <?php elseif (!empty($plan['conditions'])): ?>
        <?php $conditions = \App\Services\ChartEvidence::labels();
        foreach ($plan['conditions'] as $finding):
            $condition = $conditions[str_replace(' ', '_', $finding['condition'])] ?? $finding['condition']; ?>
            <p><bdi><?= esc($finding['tooth']) ?></bdi> · <bdi><?= esc($condition) ?></bdi> · <bdi><?= esc($finding['notes']) ?></bdi></p>
        <?php endforeach ?>
    <?php endif ?>
    <?php $chartMessage = \App\Services\ContractPresentation::message($plan['chart_state']
        ?? (!empty($plan['snapshot_svg']) ? 'image' : (!empty($plan['conditions']) ? 'recorded' : 'missing'))); ?>
    <?php if ($chartMessage !== null): ?><p><?= esc($chartMessage) ?></p><?php endif ?>
    <h3><?= esc(lang('Kiosk.planItems')) ?></h3>
    <?php foreach ($plan['items'] ?? [] as $item): ?>
        <div class="kiosk-plan-item">
            <strong><bdi><?= esc(implode(' · ', array_filter([$item['procedure_code'] ?? '', $item['description'] ?? ''], 'strlen')) ?: '—') ?></bdi></strong>
            <span><?= esc(lang('Kiosk.tooth')) ?> <bdi><?= esc($item['tooth_no'] ?? '—') ?></bdi></span>
            <span><?= esc(lang('Kiosk.qty')) ?> <bdi><?= esc($item['qty'] ?? '—') ?></bdi></span>
            <span><?= esc(lang('Kiosk.price')) ?> <bdi dir="ltr"><?= esc($plan['currency']) ?> <?= esc($item['price'] ?? '—') ?></bdi></span>
        </div>
    <?php endforeach ?>
    <?php if (empty($plan['items'])): ?><p><?= esc(lang('Kiosk.noItems')) ?></p><?php endif ?>
    <?php foreach ($terms as $field=>$label): if (isset($plan[$field]) && $plan[$field] !== ''): ?>
        <h3><?= esc(lang('Studio.cr' . $label)) ?></h3>
        <p dir="auto"><?= nl2br(esc($plan[$field])) ?></p>
    <?php endif; endforeach ?>
    <form class="kiosk-form" id="kioskContractForm" action="<?= base_url($base . 'sign-contract') ?>" autocomplete="off" method="post">
        <?php $patientFields(); ?>
        <input type="hidden" name="revision" value="<?= esc($plan['revision'], 'attr') ?>">
        <input type="hidden" name="contract_id" value="<?= $planId ?>">
        <input type="hidden" name="signature_data" id="kioskSignatureData">
        <label for="kioskSignerName"><?= esc(lang('Kiosk.typedName')) ?></label>
        <input type="text" name="signer_name" id="kioskSignerName" required dir="auto">
        <p id="kioskSignatureLabel"><?= esc(lang('Kiosk.drawSignature')) ?></p>
        <canvas id="kioskSignatureCanvas" aria-labelledby="kioskSignatureLabel" aria-describedby="signMessage"
                tabindex="0" width="300" height="160"></canvas>
        <p><?= esc(lang('Kiosk.acceptance')) ?></p>
        <p role="status" tabindex="-1" id="signMessage"></p>
        <div class="kiosk-modal-actions">
            <button class="kiosk-button secondary" type="button" id="kioskClearSignature"><?= esc(lang('Kiosk.clearSignature')) ?></button>
            <button class="kiosk-button" type="submit"><?= esc(lang('Kiosk.signPlan')) ?></button>
        </div>
    </form>
</dialog>
