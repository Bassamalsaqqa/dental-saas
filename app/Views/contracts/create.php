<?php
use App\Services\ChartEvidence;
use App\Services\TreatmentContractDraft as Draft;

helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
include APPPATH . 'Views/layouts/partials/view_permissions.php';

$cb = static fn(string $key) => esc(lang('Studio.cb' . $key));
$editing = ($mode ?? 'create') === 'edit';
$mayView = $v4Can('patients', 'view');
$path = $editing ? 'contracts/' . (int) $contract['id'] : 'contracts/create/' . (int) $patient['id'];
$patientPath = 'patient/' . (int) $patient['id'];
$back = workflow_back($mayView ? $patientPath : 'profile', $return_to ?? null);
$chart = $editing ? Draft::chart($snapshot ?? null)
    : (ChartEvidence::valid($odontogram ?? [])
        ? ['state'=>'new', 'rows'=>Draft::editableRows($odontogram ?? [])]
        : ['state'=>'unavailable', 'rows'=>[]]);
$chartHelp = [
    'saved'=>'cbSavedChart', 'new'=>'cbSeedChart', 'empty'=>'cbEmptyChart', 'image'=>'cbImageChart',
    'unreadable'=>'cbUnreadableChart', 'missing'=>'crNoSnapshot', 'unavailable'=>'cbUnavailableChart',
];
$chartEditable = !in_array($chart['state'], ['unreadable','unavailable'], true);
$conditions = ChartEvidence::labels();
$statuses = [];
foreach (['pending','in_progress','completed','needs_attention'] as $status) {
    $statuses[$status] = ChartEvidence::attention($status);
}
$fdi = [];
for ($i = 1; $i <= 32; ++$i) $fdi[$i] = ChartEvidence::secondary($i);
$terms = ['terms_conditions'=>'TermsConditions', 'payment_terms'=>'PaymentTerms', 'duration_plan'=>'Duration', 'notes'=>'Notes'];
$termsSet = array_filter(array_keys($terms), static fn($name) => ($contract[$name] ?? '') !== '');
$selectedCurrency = $contract['currency'] ?? $base_currency;
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<?php foreach (['studio-forms', 'studio-contract-builder'] as $style): ?>
<link rel="stylesheet" href="<?= base_url("assets/css/$style.css") ?>?v=<?= esc(asset_version("assets/css/$style.css")) ?>">
<?php endforeach ?>
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<header class="page-title-row">
    <h1><?= $cb($editing ? 'EditTitle' : 'CreateTitle') ?></h1>
    <a class="button secondary" <?= empty($reviewRequired) ? 'data-form-cancel' : '' ?> href="<?= esc($back, 'attr') ?>"><?= $cb('Back') ?></a>
</header>
<div class="contract-build-context">
    <strong><bdi><?= esc(trim($patient['first_name'] . ' ' . $patient['last_name'])) ?></bdi></strong>
    <bdi dir="ltr"><?= esc($patient['patient_id'] ?? $patient['id']) ?></bdi>
    <span><?= $cb('Draft') ?> <?= $editing ? '<bdi dir="ltr">#' . (int) $contract['id'] . '</bdi>' : '' ?></span>
</div>
<?php if (!empty($createError)): ?><p class="form-notice form-notice--error" role="alert"><?= esc($createError) ?></p><?php endif ?>
<?php if (!empty($reviewRequired)): ?>
<section class="form-section" role="alert">
    <p><?= $cb('IncompleteRecord') ?></p>
    <?php if ($mayView): ?><a class="button secondary" target="_blank" rel="noopener" href="<?= base_url($path) ?>"><?= $cb('ReviewSaved') ?></a><?php endif ?>
</section>
<?php else: ?>
<form class="studio-form contract-build" id="contractForm" action="<?= base_url($path . ($editing ? '/update' : '')) ?>"
      method="post" data-unsaved-form>
    <?= csrf_field() ?>
    <?= view('components/studio_context') ?>
    <?php if ($editing): ?>
        <input type="hidden" name="draft_revision" value="<?= esc($draft_revision ?? '', 'attr') ?>">
    <?php endif ?>
    <div id="contractRemovedItems" hidden></div>
    <input type="hidden" name="<?= $editing ? 'changed_teeth' : 'odontogram_json' ?>" id="odontogramJson" data-track-edits>
    <?php if (!empty($return_to)): ?><input type="hidden" name="return_to" value="<?= esc($return_to, 'attr') ?>"><?php endif ?>
    <?php if (!empty($examination_id)): ?><input type="hidden" name="examination_id" value="<?= (int) $examination_id ?>"><?php endif ?>

    <section class="form-section">
        <header><h2><?= $cb('Chart') ?></h2>
            <?php if ($editing && $mayView): ?>
                <a class="button secondary" target="_blank" rel="noopener" href="<?= base_url($path) ?>"><?= $cb('ReviewSaved') ?></a>
            <?php endif ?>
        </header>
        <p class="<?= $chartEditable ? 'contract-help' : 'form-notice form-notice--error' ?>"><?= esc(lang('Studio.' . $chartHelp[$chart['state']])) ?></p>
        <?php if ($chartEditable): ?>
        <div class="contract-chart-tools">
            <label for="contract-tooth-choice"><?= $cb('ChooseTooth') ?></label>
            <select id="contract-tooth-choice" dir="ltr">
                <?php foreach ($fdi as $key=>$number): ?>
                    <option value="<?= $key ?>"><?= $key ?> · FDI <?= $number ?></option>
                <?php endforeach ?>
            </select>
            <button class="button secondary" type="button" id="contract-tooth-open"><?= $cb('OpenTooth') ?></button>
            <button class="button secondary" id="batchModeToggleBtn" type="button" aria-pressed="false" aria-controls="batchTopControls"><?= $cb('BatchSelect') ?></button>
        </div>
        <div id="batchTopControls" class="contract-chart-tools" hidden>
            <span id="batchTopCount" role="status"></span>
            <button class="button secondary" type="button" id="batchClearBtn"><?= $cb('Clear') ?></button>
            <button class="button secondary" type="button" id="batchExitBtn"><?= $cb('Exit') ?></button>
            <button class="button primary" type="button" id="batchApplyBtn" disabled><?= $cb('Apply') ?></button>
        </div>
        <div class="contract-chart-layout">
            <div>
                <div id="odontogramSvgWrapper" dir="ltr"><?= ChartEvidence::template() ?></div>
                <details class="contract-legend">
                    <summary><?= $cb('ShowLegend') ?></summary>
                    <div class="contract-condition-legend">
                    <?php foreach ($conditions as $key=>$label): ?>
                        <span><i aria-hidden="true" style="background-color:<?= ChartEvidence::COLORS[$key] ?>"></i><?= esc($label) ?></span>
                    <?php endforeach ?>
                    </div>
                </details>
            </div>
            <section class="contract-findings" aria-labelledby="contract-findings-title">
                <h3 id="contract-findings-title"><?= $cb('Conditions') ?> <span id="conditionsSummary" role="status"></span></h3>
                <ul id="teethTableBody"></ul>
            </section>
        </div>
        <?php if ($editing && !empty($snapshot['svg_snapshot'])): ?>
        <label id="contract-drawing" class="form-notice" hidden>
            <input type="checkbox" name="replace_drawing" value="1">
            <?= $cb('Drawing') ?>
        </label>
        <?php endif ?>
        <?php endif ?>
    </section>

    <section class="form-section">
        <header>
            <h2><?= $cb('Items') ?></h2>
            <button type="button" class="button secondary" id="addItemBtn"><?= $cb('AddItem') ?></button>
        </header>
        <div id="itemsBody"></div>
    </section>
    <section class="form-section">
        <h2><?= $cb('FinancialTerms') ?></h2>
        <div class="contract-build-money">
            <div class="form-field">
                <label for="contract-currency"><?= $cb('Currency') ?></label>
                <select id="contract-currency" name="currency" dir="ltr">
                    <?php foreach (array_unique([$selectedCurrency, ...$currency_options]) as $option): ?>
                        <option value="<?= esc($option, 'attr') ?>" <?= $selectedCurrency === $option ? 'selected' : '' ?>><?= esc($option) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div class="form-field">
                <label for="contractTotalInput"><?= $cb('Total') ?></label>
                <input type="number" inputmode="decimal" step="0.01" min="0" max="99999999.99" dir="ltr" required
                    name="total_cost" id="contractTotalInput" value="<?= esc($contract['total_cost'] ?? '0.00', 'attr') ?>">
            </div>
            <div class="contract-item-sum">
                <span><?= $cb('Sum') ?> <bdi id="itemTotal" dir="ltr"></bdi></span>
                <button class="button secondary" id="useItemTotal" type="button" hidden><?= $cb('UseSum') ?></button>
            </div>
        </div>
        <p class="contract-help" id="contract-override" hidden><?= $cb('Override') ?></p>
        <div class="form-field">
            <label for="contract-cost_details"><?= esc(lang('Studio.crCostDetails')) ?></label>
            <textarea id="contract-cost_details" name="cost_details" rows="2" dir="auto">
<?= esc($contract['cost_details'] ?? '') ?></textarea>
        </div>
    </section>
    <details class="form-section" <?= $termsSet ? 'open' : '' ?>>
        <summary><?= $cb('Terms') ?></summary>
        <div class="contract-build-terms">
            <?php foreach ($terms as $name=>$key): ?>
            <div class="form-field">
                <label for="contract-<?= $name ?>"><?= $cb($key) ?></label>
                <?php // HTML strips a single leading newline from textareas. Keep the one in the original value. ?>
                <textarea id="contract-<?= $name ?>" name="<?= $name ?>" dir="auto"
                    <?= $name === 'duration_plan' ? 'rows="1" maxlength="100"' : 'rows="3"' ?>>
<?= esc($contract[$name] ?? '') ?></textarea>
            </div>
            <?php endforeach ?>
        </div>
    </details>
    <div id="draft-problem" tabindex="-1" class="form-notice form-notice--error" role="alert"
        data-context-changed="<?= esc(lang('Studio.submissionChanged'), 'attr') ?>" hidden>
        <p></p>
        <a class="button secondary" data-check-clinic href="<?= base_url('clinic/select') ?>" hidden><?= esc(lang('Studio.chooseClinic')) ?></a>
        <a class="button secondary" data-correct-line hidden><?= $cb('CorrectField') ?></a>
        <?php if ($mayView): ?>
        <a class="button secondary" data-reconcile-draft href="<?= base_url($editing ? $path : $patientPath . '?tab=contracts') ?>" target="_blank" rel="noopener"><?= $cb($editing ? 'OpenAgain' : 'ReviewPatient') ?></a>
        <?php endif ?>
    </div>
    <noscript><p class="form-notice form-notice--error"><?= $cb('EditorRequired') ?></p></noscript>
    <footer class="task-actions form-actions">
        <button class="button primary" id="save-contract" type="submit" disabled><?= $cb($editing ? 'SaveChanges' : 'SaveDraft') ?></button>
        <a class="button secondary" href="<?= esc($back, 'attr') ?>" data-form-cancel><?= $cb('Cancel') ?></a>
    </footer>
    <?php // Keep last. PHP drops later fields when a long draft exceeds the input limit. ?>
    <input type="hidden" name="draft_complete" value="1">
</form>
<?php require APPPATH . 'Views/components/form_discard_dialog.php'; ?>
<?php if ($chartEditable): ?>
<?php foreach (['tooth'=>'', 'batch'=>'batch_'] as $scope=>$prefix): ?>
<dialog id="<?= $scope ?>Modal" class="contract-build-modal" aria-labelledby="<?= $scope ?>ModalTitle">
    <header>
        <h2 id="<?= $scope ?>ModalTitle">
            <?= $cb($prefix ? 'BatchTitle' : 'Tooth') ?>
            <bdi id="<?= $scope ?>-selection" dir="ltr"></bdi>
        </h2>
        <button class="icon-button" type="button" data-close aria-label="<?= $cb('Close') ?>"><?= $studioIcon('close') ?></button>
    </header>
    <?php if ($prefix): ?><p class="contract-help"><?= $cb('BatchHint') ?></p><?php endif ?>
    <form class="studio-form" id="<?= $scope ?>Form">
        <div class="form-field">
            <label for="<?= $prefix ?>condition_type"><?= $cb('Condition') ?></label>
            <select id="<?= $prefix ?>condition_type" name="condition_type" required autofocus>
                <option value=""><?= $cb('SelectCondition') ?></option>
                <?php foreach ($conditions as $key=>$label): ?>
                    <option value="<?= esc($key, 'attr') ?>"><?= esc($label) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <?php foreach (['condition_description'=>'Description', 'treatment_notes'=>'TreatmentNotes'] as $key=>$label): ?>
        <div class="form-field">
            <label for="<?= $prefix . $key ?>"><?= $cb($label) ?></label>
            <textarea id="<?= $prefix . $key ?>" name="<?= $key ?>" rows="2" dir="auto"></textarea>
        </div>
        <?php endforeach ?>
        <div class="form-field">
            <label for="<?= $prefix ?>treatment_status"><?= $cb('StatusLabel') ?></label>
            <select id="<?= $prefix ?>treatment_status" name="treatment_status" required>
                <option value=""><?= $cb('StatusChoice') ?></option>
                <?php foreach ($statuses as $value=>$label): ?>
                    <option value="<?= $value ?>"><?= esc($label) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <footer>
            <button class="button primary" type="submit"><?= $cb('Apply') ?></button>
            <button class="button secondary" type="button" data-close><?= $cb('Cancel') ?></button>
            <button class="button secondary" type="button" data-healthy><?= $cb('MarkHealthy') ?></button>
        </footer>
    </form>
</dialog>
<?php endforeach ?>
<?php endif ?>
<?php endif ?>
<?= $this->endSection() ?>
<?= $this->section('scripts') ?>
<?php if (empty($reviewRequired)):

$ui = [];
foreach (['BatchOn','BatchSelect','Selected','NoConditions','NoItems','Remove','Edit','Tooth','Code','Item','Description',
    'Quantity','Price','KeepStatus','PickTooth','OpenTooth','TreatmentNotes','MarkConfirm','PendingSave','CreateUnconfirmed'] as $key) {
    $ui[lcfirst($key)] = lang('Studio.cb' . $key);
}
$ui['unknown'] = lang('Studio.crUnknown');
$ui['saving'] = lang('Studio.psSaving');
$contractConfig = [
    'ui'=>$ui, 'conditions'=>$conditions, 'colors'=>ChartEvidence::COLORS, 'fdi'=>$fdi,
    'shapes'=>ChartEvidence::SHAPES, 'statuses'=>$statuses,
    'positions'=>array_map(static fn($part) => lang('Studio.chartPosition' . $part),
        ['UpperRight','UpperLeft','LowerLeft','LowerRight']),
    'editing'=>$editing, 'chart'=>$chart, 'items'=>$items ?? [],
];
?>
<script type="application/json" id="contract-builder-config"><?= json_encode($contractConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<?php foreach (['studio-contract-builder','studio-forms'] as $script): ?>
<script src="<?= base_url("assets/js/$script.js") ?>?v=<?= esc(asset_version("assets/js/$script.js")) ?>" defer></script>
<?php endforeach ?>
<?php endif ?>
<?= $this->endSection() ?>
