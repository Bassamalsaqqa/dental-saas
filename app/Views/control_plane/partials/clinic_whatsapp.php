<?php
use App\Services\WhatsAppPolicyEditor;
use App\Services\WhatsAppWorkflowService;

$id = (int) $clinic['id'];
$waPolicy = $wa_policy ?? [];
$origin = $wa_origin ?? [];
$paused = !empty($waPolicy['suspended']);
$readable = !empty($wa_editor['readable']);
$policyContext = static function () use ($id, $origin, $wa_editor): void {
    foreach (['clinic_id'=>$id, 'policy_revision'=>$wa_editor['revision'] ?? ''] + $origin as $key=>$value): ?>
        <input type="hidden" name="<?= esc($key, 'attr') ?>" value="<?= esc((string) $value, 'attr') ?>">
    <?php endforeach;
};
$back = \App\Libraries\WhatsAppNavigation::back($id, $origin);
$backLabel = ($origin['from'] ?? 'policies') === 'policies' ? 'psAllPolicies' : 'psWaOperations';
$limits = ['daily_limit'=>'Daily', 'monthly_limit'=>'Monthly', 'per_hour_limit'=>'Hourly',
    'per_patient_daily_limit'=>'PerPatient', 'reminder_lead_time_minutes'=>'LeadTime'];
?>
<section id="clinic-whatsapp" class="form-section" tabindex="-1">
    <header>
        <div>
            <h2><?= $cl('WhatsApp') ?></h2>
            <strong><bdi><?= esc($clinic['name']) ?></bdi> <bdi dir="ltr">#<?= $id ?></bdi></strong>
        </div>
        <a class="button secondary" href="<?= esc(base_url($back), 'attr') ?>"><?= esc(lang('Studio.' . $backLabel)) ?></a>
    </header>
    <?php if (($platformOutcome['section'] ?? null) === 'whatsapp'): ?>
        <p class="form-notice<?= $platformOutcome['saved'] ? '' : ' form-notice--error' ?>" tabindex="-1" autofocus
           role="<?= $platformOutcome['saved'] ? 'status' : 'alert' ?>"><?= esc($platformOutcome['message']) ?></p>
    <?php endif ?>
    <div class="clinic-policy-state">
        <span><?= $cl(!empty($wa_editor['entitled']) ? 'PlanEnabled' : 'PlanDisabled') ?></span>
        <span><?= esc(lang('Studio.' . (!$waPolicy ? 'psPolicyMissing' : (!empty($waPolicy['suspended']) ? 'psPaused' : 'psPolicyAllowed')))) ?></span>
        <span><?= esc(lang('Studio.' . (!empty($wa_verified) ? 'psCheckedLimits' : 'psQuotaUnverified'))) ?></span>
    </div>
    <?php if ($paused && $readable): ?>
        <?php $clinicForm('controlplane/whatsapp/emergency-pause', $cl('RemovePause')); $policyContext(); ?>
        <input type="hidden" name="suspend" value="0">
        <?php if (!empty($waPolicy['suspended_reason'])): ?>
            <p dir="auto"><?= esc($waPolicy['suspended_reason']) ?></p>
        <?php endif ?>
        <p class="clinic-note"><?= $cl('RemovePauseHelp') ?></p>
        <?php $clinicEnd($cl('RemovePause')); ?>
    <?php endif ?>
    <?php if ($paused): ?><details class="clinic-sender"><summary><?= $cl('UpdateReason') ?></summary><?php endif ?>
    <?php $pauseTitle = $cl($paused ? 'UpdateReason' : 'EmergencyPause'); ?>
    <?php $clinicForm('controlplane/whatsapp/emergency-pause', $pauseTitle); $policyContext(); ?>
    <input type="hidden" name="suspend" value="1">
    <div class="form-field">
        <label for="clinic-pause-reason"><?= $cl('PauseReason') ?></label>
        <input id="clinic-pause-reason" name="suspended_reason" maxlength="255" dir="auto" value="<?= esc($waPolicy['suspended_reason'] ?? '', 'attr') ?>">
    </div>
    <?php $clinicEnd($pauseTitle); ?>
    <?php if ($paused): ?></details><?php endif ?>

    <details class="clinic-sender">
        <summary><?= $cl('SenderDetails') ?></summary>
        <div class="clinic-contact-facts">
            <?php foreach (['clinic_name'=>'SenderName', 'clinic_phone'=>'Phone', 'clinic_address'=>'Address'] as $field=>$label): ?>
                <div>
                    <strong><?= $cl($label) ?></strong>
                    <bdi<?= $field === 'clinic_phone' ? ' dir="ltr"' : '' ?>><?= esc(trim($clinic_settings_snapshot[$field] ?? '') !== ''
                        ? $clinic_settings_snapshot[$field] : ($field === 'clinic_name' ? $clinic['name'] : '—')) ?></bdi>
                </div>
            <?php endforeach ?>
        </div>
    </details>
    <?php if (!$readable): ?>
        <p class="form-notice form-notice--error"><?= esc(lang('Studio.psPolicyUnreadable')) ?></p>
    <?php else: ?>
        <?php $clinicForm('controlplane/whatsapp/policy', $cl('ClinicPolicy')); $policyContext(); ?>
        <div class="clinic-policy-limits">
            <?php foreach ($limits as $field=>$label):
                $lead = $field === 'reminder_lead_time_minutes';
                $saved = (int) ($waPolicy[$field] ?? WhatsAppPolicyEditor::LIMITS[$field]);
                $value = $lead ? WhatsAppWorkflowService::reminderMinutes($saved) : $saved;
            ?>
                <div class="form-field">
                    <label for="policy-<?= $field ?>"><?= $cl($label) ?></label>
                    <input id="policy-<?= $field ?>" type="number" name="<?= $field ?>" required value="<?= $value ?>"
                           min="<?= $lead ? WhatsAppWorkflowService::MIN_REMINDER_MINUTES : 1 ?>"
                           max="<?= $lead ? WhatsAppWorkflowService::MAX_REMINDER_MINUTES : 4294967295 ?>"
                           <?= $lead ? 'aria-describedby="reminder-range"' : '' ?>>
                    <?php if ($lead): ?>
                        <small id="reminder-range"><?= $cl('ReminderRange') ?>
                            <?php if ($saved !== $value): ?><?= esc(lang('Studio.pcLegacyLead', [$saved, $value])) ?><?php endif ?>
                        </small>
                    <?php endif ?>
                </div>
            <?php endforeach ?>
        </div>
        <p class="clinic-note"><?= $cl('LockedSwitches') ?></p>
        <div class="clinic-trigger-list">
            <?php foreach ($wa_editor['choices'] as $key=>$choice):
                $name = trim($wa_templates[$key]['name'] ?? '');
                $label = esc(lang('Studio.psTrigger_' . $key));
            ?>
                <label>
                    <?php if ($choice['editable']): ?>
                        <input type="hidden" name="trigger_toggles[<?= esc($key) ?>]" value="0">
                    <?php endif ?>
                    <input type="checkbox" role="switch" class="studio-switch-input" data-review-label="<?= $label ?>"
                           name="trigger_toggles[<?= esc($key) ?>]" value="1" <?= $choice['selected'] ? 'checked' : '' ?> <?= $choice['editable'] ? '' : 'disabled' ?>>
                    <span>
                        <strong><?= $label ?></strong>
                        <small><?= $cl($choice['enabled'] ? 'PlatformEnabled' : 'PlatformDisabled') ?> ·
                            <?= $name !== '' ? '<bdi dir="ltr">' . esc($name) . '</bdi>' : $cl('NoTemplate') ?>
                        </small>
                    </span>
                </label>
            <?php endforeach ?>
        </div>
        <a class="button secondary" href="<?= base_url('controlplane/settings?tab=whatsapp-templates&wa_tab=templates') ?>"><?= $cl('SharedTemplates') ?></a>
        <?php $clinicEnd($cl('SavePolicy')); ?>
    <?php endif ?>
</section>
