<?= $this->extend('layouts/kiosk') ?>
<?= $this->section('content') ?>
<?php helper('asset'); $localeCode=$locale??'ar';$isArabic=str_starts_with($localeCode,'ar');$kk=static fn($key)=>esc(lang('Studio.kk'.$key));$hasAppointments=!empty($appointments);$hasPatients=!empty($patients);$hasContracts=!empty($has_draft);$hasConfirmable=false;foreach($appointments??[] as $appointment){if(!empty($appointment['can_confirm'])){$hasConfirmable=true;break;}}$primaryAction=$hasConfirmable?'checkin':($hasPatients?'details':($hasContracts?'contracts':'checkin'));$completionState=$completion??null;$logoPath=$settings['clinic_logo_path']??'';$logoSrc=$logoPath!==''?((str_starts_with($logoPath,'http://')||str_starts_with($logoPath,'https://'))?$logoPath:base_url(ltrim($logoPath,'/'))):''; ?>
<div id="kioskSessionRoot" data-remaining-ms="<?= isset($deadline) ? max(0, (int)(($deadline-microtime(true))*1000)) : '' ?>" data-pin-verified="<?= !empty($pin_verified)?'1':'0' ?>" data-reset-url="<?= esc(base_url('kiosk/'.$clinic['uuid'].'/check-in/reset')) ?>" data-timeout-ms="<?= \App\Controllers\Kiosk::PATIENT_IDLE_SECONDS * 1000 ?>" data-activity-url="<?= esc(base_url('kiosk/'.$clinic['uuid'].'/activity'),'attr') ?>" data-activity-key="<?= esc($activity_key??'','attr') ?>">
<header class="kiosk-header">
<div class="kiosk-clinic-brand">
<?php if($logoSrc): ?>
<img src="<?= esc($logoSrc,'attr') ?>" alt="<?= esc($settings['clinic_name']??$clinic['name'],'attr') ?>">
<?php else: ?>
<span class="kiosk-brand-mark">denta+</span>
<?php endif; ?>
<span>
<?= esc($settings['clinic_name']??$clinic['name']) ?>
</span>
</div>
<?php if(!empty($pin_verified)): ?><a class="kiosk-button secondary" href="<?= base_url('kiosk/'.$clinic['uuid'].'/check-in/reset') ?>"><?= esc(lang('Kiosk.notYouReenter')) ?></a><?php endif; ?><a class="kiosk-button secondary" href="<?= base_url('kiosk/'.$clinic['uuid'].'/check-in?lang='.($isArabic?'en':'ar')) ?>" lang="<?= $isArabic?'en':'ar' ?>">
<?= $isArabic?'English':'العربية' ?>
</a>
</header>
<main class="kiosk-main" id="main">
<div class="kiosk-welcome">
<h1>
<?= esc(lang('Kiosk.title')) ?>
</h1>
<p>
<?= $kk('Welcome') ?>
</p>
</div>
<?php foreach(['success','error'] as $kind):if(session($kind)): ?>
<p class="kiosk-note <?= $kind==='error'?'is-error':'' ?>" role="status">
<?= esc(session($kind)) ?>
</p>
<?php endif;endforeach; ?>
<?php if(!($pin_verified??false)): ?>
<section class="kiosk-unlock kiosk-panel">
<div>
<h2>
<?= esc(lang('Kiosk.enterClinicPin')) ?>
</h2>
<p>
<?= esc(lang('Kiosk.kioskProtected')) ?>
</p>
<p class="kiosk-help">
<?= $kk('ReceptionHelp') ?>
</p>
</div>
<form class="kiosk-form" action="<?= base_url('kiosk/'.$clinic['uuid'].'/unlock') ?>" method="POST">
<?= csrf_field() ?>
<label for="kiosk-pin">
<?= esc(lang('Kiosk.clinicPin')) ?>
</label>
<input id="kiosk-pin" type="password" name="kiosk_pin" inputmode="numeric" placeholder="<?= esc(lang('Kiosk.enterPin'),'attr') ?>" required autocomplete="off">
<button class="kiosk-button" type="submit">
<?= esc(lang('Kiosk.unlockKiosk')) ?>
</button>
</form>
</section>
<?php elseif(!empty($completionState)): ?>
<section class="kiosk-panel kiosk-completed">
<h2>
<?= esc(lang('Kiosk.completionTitle')) ?>
</h2>
<p>
<?= esc($completionState['message']??lang('Kiosk.msgAppointmentConfirmed')) ?>
</p>
<p>
<?= esc(lang('Kiosk.completionNextStepHelp')) ?>
</p>
<a class="kiosk-button" href="<?= base_url('kiosk/'.$clinic['uuid'].'/check-in/reset') ?>">
<?= esc(lang('Kiosk.notYouReenter')) ?>
</a>
</section>
<?php elseif(!empty($choices)): ?>
<section class="kiosk-panel">
<form class="kiosk-form" method="post" action="<?= base_url('kiosk/'.$clinic['uuid'].'/lookup') ?>" autocomplete="off">
<?= csrf_field() ?>
<input type="hidden" name="activity_key" value="<?= esc($activity_key??'','attr') ?>">
<label for="kioskPatientSelect"><?= esc(lang('Kiosk.selectPatient')) ?></label>
<select name="patient_id" id="kioskPatientSelect" required autofocus>
<option value=""><?= esc(lang('Kiosk.selectPatient')) ?></option>
<?php foreach ($choices as $choice): ?>
<option value="<?= (int)$choice['id'] ?>"><?= esc($choice['name']) ?></option>
<?php endforeach; ?>
</select>
<button class="kiosk-button" name="step" value="select"><?= esc(lang('Kiosk.findRecord')) ?></button>
<?php foreach (['previous'=>$previous,'next'=>$next] as $step=>$available): if ($available): ?>
<button class="kiosk-button secondary" formnovalidate name="step" value="<?= $step ?>"><?= esc(lang('Kiosk.'.$step)) ?></button>
<?php endif; endforeach; ?>
</form>
</section>
<?php else: ?>
<div class="kiosk-find-layout">
<?php if (!$hasPatients): ?>
<section class="kiosk-panel">
<h2>
<?= esc(lang('Kiosk.checkIn')) ?>
</h2>
<p>
<?= esc(lang('Kiosk.checkInHint')) ?>
</p>
<form class="kiosk-form" id="kioskLookupForm" action="<?= base_url('kiosk/'.$clinic['uuid'].'/lookup') ?>" method="POST" data-csrf-name="<?= csrf_token() ?>" data-csrf-token="<?= csrf_hash() ?>">
<?= csrf_field() ?>
<input type="hidden" name="start" value="<?= esc($start??'','attr') ?>">
<label for="kioskPhoneInput">
<?= esc(lang('Kiosk.mobileNumber')) ?>
</label>
<input id="kioskPhoneInput" type="tel" name="phone" inputmode="numeric" placeholder="<?= esc(lang('Kiosk.mobilePlaceholder'),'attr') ?>" required autocomplete="off">
<div class="kiosk-keypad" aria-label="<?= $kk('Keypad') ?>">
<?php foreach(['1','2','3','4','5','6','7','8','9','clear','0','back'] as $key): ?>
<button class="kiosk-key" type="button" data-key="<?= $key ?>">
<?= esc($key==='clear'?lang('Kiosk.clear'):($key==='back'?lang('Kiosk.back'):$key)) ?>
</button>
<?php endforeach; ?>
</div>
<button class="kiosk-button" type="submit">
<?= esc(lang('Kiosk.findRecord')) ?>
</button>
</form>
</section>
<?php endif; ?>
<aside class="kiosk-panel kiosk-task-panel">
<h2>
<?= $kk('AvailableTasks') ?>
</h2>
<nav id="kioskActionBar" data-has-appointments="<?= $hasAppointments?'1':'0' ?>" data-has-patients="<?= $hasPatients?'1':'0' ?>" data-has-contracts="<?= $hasContracts?'1':'0' ?>" data-has-confirmable="<?= $hasConfirmable?'1':'0' ?>" data-primary-action="<?= esc($primaryAction) ?>">
<?php foreach(['checkin'=>'actionConfirmVisit','details'=>'actionUpdateDetails','contracts'=>'actionReviewSign'] as $action=>$key): ?>
<button type="button" class="kiosk-task" data-kiosk-action-btn data-action="<?= $action ?>">
<?= esc(lang('Kiosk.'.$key)) ?>
</button>
<?php endforeach; ?>
</nav>
<p class="kiosk-help">
<?= $hasPatients ? esc($display_name??'') : $kk('TasksHelp') ?>
</p>
<div class="kiosk-current-record">
<span>
<?= esc(lang('Kiosk.mobileNumber')) ?>
</span>
<strong id="kioskLookupPhonePreview">
<?= esc($lookup_phone??'—') ?>
</strong>
</div>
</aside>
</div>
<?php if ($hasPatients): ?>
<div id="kioskResults" class="kiosk-results <?= $hasAppointments||$hasPatients||$hasContracts||!empty($info_message)?'':'hidden' ?>">
<header>
<h2 id="kioskResultsTitle">
<?= esc(lang('Kiosk.resultsFor')) ?> <?= esc($lookup_phone??'') ?>
</h2>
<a class="kiosk-button secondary" href="<?= base_url('kiosk/'.$clinic['uuid'].'/check-in/reset') ?>">
<?= esc(lang('Kiosk.notYouReenter')) ?>
</a>
</header>
<section id="kioskResultsList" class="kiosk-panel">
<h3>
<?= esc(lang('Kiosk.actionConfirmVisit')) ?>
</h3>
<p>
<?= esc(lang('Kiosk.confirmAvailableOnDay')) ?>
</p>
<div id="kioskAppointmentRows">
<?php foreach($appointments??[] as $appointment): ?>
<article class="kiosk-record">
<div class="kiosk-record-copy">
<strong dir="auto" style="unicode-bidi:plaintext">
<?= esc($appointment['patient_display']??'') ?>
</strong>
<p>
<?= esc($appointment['appointment_date']??'') ?> · <?= esc($appointment['appointment_time']??'') ?> · <?= esc($appointment['appointment_type']??'') ?>
<?php if(!empty($appointment['status'])): ?> · <?= esc($appointment['status_label']??$appointment['status']) ?>
<?php endif; ?>
</p>
</div>
<?php if(!empty($appointment['can_confirm'])): ?>
<form action="<?= base_url('kiosk/'.$clinic['uuid'].'/confirm') ?>" method="POST">
<?= csrf_field() ?>
<input type="hidden" name="activity_key" value="<?= esc($activity_key??'','attr') ?>">
<input type="hidden" name="patient_id" value="<?= (int)($patients[0]??0) ?>">
<input type="hidden" name="appointment_id" value="<?= (int)($appointment['id']??0) ?>">
<button class="kiosk-button" type="submit">
<?= esc(lang('Kiosk.confirmToday')) ?>
</button>
</form>
<?php else: ?>
<span class="kiosk-muted">
<?= esc(lang('Kiosk.confirmAvailableOnDay')) ?>
</span>
<?php endif; ?>
</article>
<?php endforeach; ?>
<?php if(empty($appointments)): ?>
<p class="kiosk-note">
<?= esc(lang('Kiosk.todayOnly')) ?>
</p>
<?php endif; ?>
</div>
</section>
<section id="kioskPatientDetails" class="kiosk-panel <?= !$hasPatients?'hidden':'' ?>">
<h3>
<?= esc(lang('Kiosk.updateYourDetails')) ?>
</h3>
<p>
<?= esc(lang('Kiosk.detailsHint')) ?>
</p>
<form class="kiosk-form" autocomplete="off" id="kioskDetailsForm" action="<?= base_url('kiosk/'.$clinic['uuid'].'/update-details') ?>" method="POST" data-csrf-name="<?= csrf_token() ?>" data-csrf-token="<?= csrf_hash() ?>">
<?= csrf_field() ?>
<input type="hidden" name="activity_key" value="<?= esc($activity_key??'','attr') ?>">
<input type="hidden" name="patient_id" value="<?= (int)($patients[0]??0) ?>">
<div class="kiosk-detail-fields">
<div>
<label for="kioskPhoneUpdate">
<?= esc(lang('Kiosk.mobileNumber')) ?>
</label>
<input type="tel" name="phone" id="kioskPhoneUpdate" inputmode="numeric">
</div>
<div>
<label for="kioskEmailUpdate">
<?= esc(lang('Kiosk.email')) ?>
</label>
<input type="email" name="email" id="kioskEmailUpdate">
</div>
</div>
<button class="kiosk-button" type="submit">
<?= esc(lang('Kiosk.updateDetailsButton')) ?>
</button>
<div role="alert" aria-atomic="true" id="detailsMessage"></div>
</form>
</section>
<section id="kioskContracts" class="kiosk-panel <?= !$hasContracts?'hidden':'' ?>">
<h3>
<?= esc(lang('Kiosk.treatmentPlan')) ?>
</h3>
<p>
<?= esc(lang('Kiosk.treatmentPlanHint')) ?>
</p>
<div id="kioskContractList">
<?php if ($hasContracts && empty($contracts)): ?>
<form method="post" action="<?= base_url('kiosk/'.$clinic['uuid'].'/lookup') ?>">
<?= csrf_field() ?>
<input type="hidden" name="activity_key" value="<?= esc($activity_key??'','attr') ?>">
<input type="hidden" name="patient_id" value="<?= (int)($patients[0]??0) ?>">
<button class="kiosk-button" name="step" value="review"><?= esc(lang('Kiosk.reviewAndSign')) ?></button>
</form>
<?php endif; ?>
<?php foreach($contracts??[] as $contract): ?>
<article class="kiosk-record">
<div>
<strong>
<?= esc(lang('Kiosk.planPrefix')) ?>
<?= (int)$contract['id'] ?>
</strong>
<p>
<?= esc(lang('Kiosk.total')) ?>: <?= esc($contract['currency']) ?> <?= number_format((float)$contract['total_cost'],2) ?>
</p>
</div>
<button type="button" class="kiosk-sign-btn kiosk-button" data-contract='<?= esc(json_encode($contract),'attr') ?>'>
<?= esc(lang('Kiosk.reviewAndSign')) ?>
</button>
</article>
<?php endforeach; ?>
</div>
</section>
</div>
<?php endif; ?>
<?php endif; ?>
<footer class="kiosk-footer">
<p>
<?= $kk('Privacy') ?>
</p>
<p>
<?= $kk('ReceptionHelp') ?>
</p>
</footer>
</main>
<div id="kioskContractModal" class="kiosk-modal hidden" role="dialog" aria-modal="true" aria-labelledby="kioskContractTitle">
<div class="kiosk-modal-panel">
<header>
<div>
<h2 id="kioskContractTitle">
<?= esc(lang('Kiosk.treatmentPlan')) ?>
</h2>
<p id="kioskContractMeta">
</p>
</div>
<button type="button" class="kiosk-button secondary" id="kioskCloseContract">
<?= $kk('Close') ?>
</button>
</header>
<div id="kioskContractSnapshot" class="kiosk-snapshot">
</div>
<h3>
<?= esc(lang('Kiosk.planItems')) ?>
</h3>
<div class="kiosk-contract-table" tabindex="0" role="region" aria-label="<?= esc(lang('Kiosk.planItems'),'attr') ?>">
<table>
<thead>
<tr>
<?php foreach(['tooth','description','qty','price'] as $key): ?>
<th scope="col">
<?= esc(lang('Kiosk.'.$key)) ?>
</th>
<?php endforeach; ?>
</tr>
</thead>
<tbody id="kioskContractItems">
</tbody>
</table>
</div>
<p><?= esc(lang('Kiosk.acceptance')) ?></p>
<?php foreach (['cost_details'=>'CostDetails','terms_conditions'=>'TermsConditions','payment_terms'=>'PaymentTerms','duration_plan'=>'Duration','notes'=>'Notes'] as $field=>$label):
$value=$contracts[0][$field]??'';
if ($value!==''): ?>
<h3><?= esc(lang('Studio.cr'.$label)) ?></h3>
<p dir="auto"><?= nl2br(esc($value)) ?></p>
<?php endif; endforeach; ?>
<form class="kiosk-form" id="kioskContractForm" action="<?= base_url('kiosk/'.$clinic['uuid'].'/sign-contract') ?>" method="POST" data-csrf-name="<?= csrf_token() ?>" data-csrf-token="<?= csrf_hash() ?>">
<?= csrf_field() ?>
<input type="hidden" name="activity_key" value="<?= esc($activity_key??'','attr') ?>">
<input type="hidden" name="revision" value="<?= esc($contracts[0]['revision']??'','attr') ?>">
<div role="alert" aria-atomic="true" id="signMessage"></div>
<input type="hidden" name="contract_id" id="kioskContractId">
<input type="hidden" name="patient_id" id="kioskContractPatientId">
<input type="hidden" name="signature_data" id="kioskSignatureData">
<label for="kioskSignerName">
<?= esc(lang('Kiosk.typedName')) ?>
</label>
<input type="text" name="signer_name" id="kioskSignerName" required>
<p>
<?= esc(lang('Kiosk.signHint')) ?>
</p>
<label id="kioskSignatureLabel">
<?= esc(lang('Kiosk.drawSignature')) ?>
</label>
<canvas id="kioskSignatureCanvas" aria-labelledby="kioskSignatureLabel" aria-describedby="signMessage" tabindex="-1" height="160" style="touch-action:none;-ms-touch-action:none">
</canvas>
<div class="kiosk-modal-actions">
<button class="kiosk-button secondary" type="button" id="kioskClearSignature">
<?= esc(lang('Kiosk.clearSignature')) ?>
</button>
<button class="kiosk-button" type="submit">
<?= esc(lang('Kiosk.signPlan')) ?>
</button>
</div>
</form>
</div>
</div>
</div>
<script>
const kioskI18n = <?= json_encode([
    'noSnapshot' => lang('Kiosk.noSnapshot'),
    'noItems' => lang('Kiosk.noItems'),
    'unableUpdateDetails' => lang('Kiosk.unableUpdateDetails'),
    'unableUpdateDetailsNow' => lang('Kiosk.unableUpdateDetailsNow'),
    'signed' => lang('Kiosk.signed'),
    'unableSignPlan' => lang('Kiosk.unableSignPlan'),
    'unableSignPlanNow' => lang('Kiosk.unableSignPlanNow'),
    'planPrefix' => lang('Kiosk.planPrefix'),
    'required' => lang('Kiosk.msgSignatureRequired'),
    'unreadable' => lang('Studio.crSignatureUnreadable'),
], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?>;
const kioskActionBar = document.getElementById('kioskActionBar');
const kioskActionButtons = Array.from(document.querySelectorAll('[data-kiosk-action-btn]'));
const kioskActionTargets = {
    checkin: 'kioskResultsList',
    details: 'kioskPatientDetails',
    contracts: 'kioskContracts',
};
const setActionButtonState = (button, active, enabled) => {if(!button)return;button.disabled=!enabled;button.classList.toggle('is-current',active&&enabled);button.setAttribute('aria-pressed',String(active&&enabled));};
const choosePrimaryAction = (state) => {
    if (state.hasConfirmable) return 'checkin';
    if (state.hasPatients) return 'details';
    if (state.hasContracts) return 'contracts';
    return 'checkin';
};

const refreshKioskActionBar = (state) => {
    if (!kioskActionBar || !kioskActionButtons.length) return;

    const availability = {
        checkin: !!state.hasAppointments,
        details: !!state.hasPatients,
        contracts: !!state.hasContracts,
    };
    const primary = choosePrimaryAction(state);

    kioskActionBar.dataset.primaryAction = primary;
    kioskActionButtons.forEach((button) => {
        const action = button.dataset.action || '';
        const enabled = !!availability[action];
        const active = enabled && action === primary;
        setActionButtonState(button, active, enabled);
    });
};

kioskActionButtons.forEach((button) => {
    button.addEventListener('click', () => {
        if (button.disabled) return;
        const action = button.dataset.action || '';
        const targetId = kioskActionTargets[action];
        const target = targetId ? document.getElementById(targetId) : null;
        if (target) {
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        kioskActionButtons.forEach((btn) => {
            const btnAction = btn.dataset.action || '';
            setActionButtonState(btn, btnAction === action, !btn.disabled);
        });
    });
});

document.addEventListener('DOMContentLoaded', function () {
    if (kioskActionBar) {
        refreshKioskActionBar({
            hasAppointments: kioskActionBar.dataset.hasAppointments === '1',
            hasPatients: kioskActionBar.dataset.hasPatients === '1',
            hasContracts: kioskActionBar.dataset.hasContracts === '1',
            hasConfirmable: kioskActionBar.dataset.hasConfirmable === '1',
        });
    }

    const input = document.getElementById('kioskPhoneInput');
    const keys = document.querySelectorAll('.kiosk-key');
    if (!input || !keys.length) return;
    const applyKey = (value) => {
        if (value === 'clear') {
            input.value = '';
            return;
        }
        if (value === 'back') {
            input.value = input.value.slice(0, -1);
            return;
        }
        input.value += value;
    };

    keys.forEach((btn) => {
        btn.addEventListener('click', () => {
            applyKey(btn.dataset.key || '');
            input.focus();
        });
    });
});

const kioskSessionRoot = document.getElementById('kioskSessionRoot');
if (kioskSessionRoot?.dataset.pinVerified === '1') {
    const resetUrl = kioskSessionRoot.dataset.resetUrl || '';
    const timeoutMs = Number(kioskSessionRoot.dataset.timeoutMs);
    const remaining = kioskSessionRoot.dataset.remainingMs;
    // Subtract navigation time and renewal latency so local activity cannot extend a grant.
    const started = Date.now();
    let deadline = remaining ? started + Number(remaining) - performance.now() : started + timeoutMs;
    let timer;
    let pending = false;
    let lastRefresh = started;
    const reset = () => {
        kioskSessionRoot.hidden = true;
        window.location.replace(resetUrl);
    };
    const arm = () => {
        clearTimeout(timer);
        const delay = deadline - Date.now();
        if (!(delay > 0)) return reset();
        timer = setTimeout(reset, delay);
    };
    window.addEventListener('pagehide', () => { kioskSessionRoot.hidden = true; });
    window.addEventListener('pageshow', event => { if (event.persisted) reset(); });
    document.addEventListener('visibilitychange', arm);
    const refresh = async () => {
        const now = Date.now();
        if (now >= deadline) return reset();
        const key = kioskSessionRoot.dataset.activityKey;
        if (!key || pending || now - lastRefresh < timeoutMs / 3) return;
        pending = true;
        lastRefresh = now;
        const body = new FormData();
        body.set('activity_key', key);
        body.set(document.querySelector('meta[name="csrf-name"]').content,
            document.querySelector('meta[name="csrf-token"]').content);
        try {
            const response = await fetch(kioskSessionRoot.dataset.activityUrl, {
                method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await response.json();
            if (key !== kioskSessionRoot.dataset.activityKey) return;
            const duration = (data.deadline - data.server_time) * 1000;
            if (!response.ok || !data.success || !(duration > 0) || Date.now() >= deadline) return reset();
            deadline = now + Math.min(duration, timeoutMs);
            arm();
        } catch {
            if (key === kioskSessionRoot.dataset.activityKey) reset();
        } finally {
            pending = false;
        }
    };
    ['pointerdown', 'keydown', 'scroll', 'touchstart', 'input'].forEach(name => {
        window.addEventListener(name, refresh, { passive: true });
    });
    arm();
}

const detailsForm = document.getElementById('kioskDetailsForm');
if (detailsForm) {
    detailsForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        try {
            const formData = new FormData(detailsForm);
            const csrfName = detailsForm.dataset.csrfName || '';
            const csrfToken = detailsForm.dataset.csrfToken || '';
            if (csrfName && csrfToken) {
                formData.set(csrfName, csrfToken);
            }

            const response = await fetch(detailsForm.action, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            });

            const data = await response.json().catch(() => null);
            if (data?.csrf_name && data?.csrf_token) {
                detailsForm.dataset.csrfName = data.csrf_name;
                detailsForm.dataset.csrfToken = data.csrf_token;
            }

            const message = document.getElementById('detailsMessage');
            message.textContent = data?.message || kioskI18n.unableUpdateDetails;
            if (response.ok && data?.success) detailsForm.reset();
        } catch {
            document.getElementById('detailsMessage').textContent = kioskI18n.unableUpdateDetailsNow;
        }
    });
}

const kioskModal = document.getElementById('kioskContractModal');
const kioskClose = document.getElementById('kioskCloseContract');
const kioskMeta = document.getElementById('kioskContractMeta');
const kioskSnapshot = document.getElementById('kioskContractSnapshot');
const kioskItems = document.getElementById('kioskContractItems');
const kioskForm = document.getElementById('kioskContractForm');
const kioskContractId = document.getElementById('kioskContractId');
const kioskPatientId = document.getElementById('kioskContractPatientId');
const kioskSignerName = document.getElementById('kioskSignerName');
const kioskSignatureCanvas = document.getElementById('kioskSignatureCanvas');
const kioskSignatureData = document.getElementById('kioskSignatureData');
const kioskClearSignature = document.getElementById('kioskClearSignature');

const signMessage = document.getElementById('signMessage');
const signatureContext = kioskSignatureCanvas?.getContext('2d');
let drawing = false;
const signatureChanged = () => {
    kioskSignatureData.value = '';
    if (signMessage.textContent === kioskI18n.required || signMessage.textContent === kioskI18n.unreadable) {
        signMessage.textContent = '';
    }
};
const clearSignature = () => {
    drawing = false;
    signatureContext?.clearRect(0, 0, kioskSignatureCanvas.width, kioskSignatureCanvas.height);
    signatureChanged();
};
const openContractModal = (contract) => {
    if (!kioskModal) return;
    kioskContractId.value = contract.id;
    kioskPatientId.value = contract.patient_id;
    kioskMeta.textContent = `${kioskI18n.planPrefix}${contract.id} - ${contract.currency} ${Number(contract.total_cost).toFixed(2)}`;
    while (kioskSnapshot.firstChild) {
        kioskSnapshot.removeChild(kioskSnapshot.firstChild);
    }
    if (contract.snapshot_svg) {
        const image = document.createElement('img');
        image.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(contract.snapshot_svg);
        image.alt = kioskI18n.planItems;
        image.style.maxWidth = '100%';
        kioskSnapshot.appendChild(image);
    } else if (contract.conditions?.length) {
        for (const row of contract.conditions) {
            const line = document.createElement('p');
            line.textContent = [row.tooth, row.condition, row.notes].join(' · ');
            kioskSnapshot.appendChild(line);
        }
    } else {
        const emptySnapshot = document.createElement('p');
        emptySnapshot.className = 'text-sm text-gray-500';
        emptySnapshot.textContent = kioskI18n.noSnapshot;
        kioskSnapshot.appendChild(emptySnapshot);
    }
    while (kioskItems.firstChild) {
        kioskItems.removeChild(kioskItems.firstChild);
    }
    (contract.items || []).forEach((item) => {
        const row = document.createElement('tr');
        const toothCell = document.createElement('td');
        toothCell.className = 'px-3 py-3';
        toothCell.textContent = item.tooth_no || '-';
        const descCell = document.createElement('td');
        descCell.className = 'px-3 py-3';
        descCell.textContent = [item.procedure_code, item.description].filter(Boolean).join(' · ') || '-';
        const qtyCell = document.createElement('td');
        qtyCell.className = 'px-3 py-3';
        qtyCell.textContent = item.qty || 1;
        const priceCell = document.createElement('td');
        priceCell.className = 'px-3 py-3';
        priceCell.textContent = Number(item.price || 0).toFixed(2);
        row.appendChild(toothCell);
        row.appendChild(descCell);
        row.appendChild(qtyCell);
        row.appendChild(priceCell);
        kioskItems.appendChild(row);
    });
    if (!kioskItems.children.length) {
        const empty = document.createElement('tr');
        const emptyCell = document.createElement('td');
        emptyCell.colSpan = 4;
        emptyCell.className = 'py-3 text-center text-gray-500';
        emptyCell.textContent = kioskI18n.noItems;
        empty.appendChild(emptyCell);
        kioskItems.appendChild(empty);
    }
    clearSignature();
    signMessage.textContent = '';
    if (kioskSignerName) {
        kioskSignerName.value = contract.patient_name || '';
    }
    kioskModal.classList.remove('hidden');
};

document.querySelectorAll('.kiosk-sign-btn').forEach((btn) => {
    btn.addEventListener('click', () => {
        const payload = btn.getAttribute('data-contract');
        if (!payload) return;
        openContractModal(JSON.parse(payload));
    });
});
window.addEventListener('DOMContentLoaded', () => document.querySelector('.kiosk-sign-btn')?.click());

kioskClose?.addEventListener('click', () => {
    kioskModal?.classList.add('hidden');
});

kioskModal?.addEventListener('click', (event) => {
    if (event.target === kioskModal) {
        kioskModal.classList.add('hidden');
    }
});

if (signatureContext) {
    const ctx = signatureContext;
    kioskSignatureCanvas.style.touchAction = 'none';
    const getPos = (e) => {
        const rect = kioskSignatureCanvas.getBoundingClientRect();
        const point = e.touches ? e.touches[0] : e;
        const scaleX = kioskSignatureCanvas.width / rect.width;
        const scaleY = kioskSignatureCanvas.height / rect.height;
        return {
            x: (point.clientX - rect.left) * scaleX,
            y: (point.clientY - rect.top) * scaleY,
        };
    };
    const start = (e) => {
        if (e.cancelable) e.preventDefault();
        drawing = true;
        const pos = getPos(e);
        ctx.beginPath();
        ctx.moveTo(pos.x, pos.y);
    };
    const draw = (e) => {
        if (e.cancelable) e.preventDefault();
        if (!drawing) return;
        const pos = getPos(e);
        ctx.lineWidth = 2;
        ctx.lineCap = 'round';
        ctx.strokeStyle = '#111827';
        ctx.lineTo(pos.x, pos.y);
        ctx.stroke();
        signatureChanged();
    };
    const end = (e) => {
        if (e && e.cancelable) e.preventDefault();
        drawing = false;
    };

    kioskSignatureCanvas.addEventListener('mousedown', start);
    kioskSignatureCanvas.addEventListener('mousemove', draw);
    kioskSignatureCanvas.addEventListener('mouseup', end);
    kioskSignatureCanvas.addEventListener('mouseleave', end);
    kioskSignatureCanvas.addEventListener('touchstart', start, { passive: false });
    kioskSignatureCanvas.addEventListener('touchmove', draw, { passive: false });
    kioskSignatureCanvas.addEventListener('touchend', end, { passive: false });
    kioskSignatureCanvas.addEventListener('touchcancel', end, { passive: false });

    kioskClearSignature?.addEventListener('click', clearSignature);
}

if (kioskForm) {
    kioskForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const message = signMessage;
        kioskSignatureData.value = '';
        try {
            const pixels = signatureContext.getImageData(0, 0, kioskSignatureCanvas.width, kioskSignatureCanvas.height).data;
            const hasInk = pixels.some((alpha, i) => i % 4 === 3 && alpha > 0
                && Math.min(pixels[i - 3], pixels[i - 2], pixels[i - 1]) < 255);
            const png = hasInk ? kioskSignatureCanvas.toDataURL('image/png') : '';
            if (!png.startsWith('data:image/png;base64,')) {
                message.textContent = hasInk ? kioskI18n.unreadable : kioskI18n.required;
                kioskSignatureCanvas.focus();
                message.scrollIntoView({block: 'nearest'});
                return;
            }
            kioskSignatureData.value = png;
        } catch {
            message.textContent = kioskI18n.unreadable;
            message.scrollIntoView({block: 'nearest'});
            return;
        }
        try {
            const formData = new FormData(kioskForm);
            const csrfName = kioskForm.dataset.csrfName || '';
            const csrfToken = kioskForm.dataset.csrfToken || '';
            if (csrfName && csrfToken) {
                formData.set(csrfName, csrfToken);
            }
            const response = await fetch(kioskForm.action, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            });

            const data = await response.json().catch(() => null);
            if (data?.csrf_name && data?.csrf_token) {
                kioskForm.dataset.csrfName = data.csrf_name;
                kioskForm.dataset.csrfToken = data.csrf_token;
            }
            if (response.ok && data?.success) {
                kioskModal.classList.add('hidden');
                document.getElementById('kioskContractList').textContent = data.message || kioskI18n.signed;
                window.showToast?.('success', kioskI18n.signed, data.message);
            } else {
                message.textContent = data?.message || kioskI18n.unableSignPlan;
                message.scrollIntoView({block: 'nearest'});
            }
        } catch {
            message.textContent = kioskI18n.unableSignPlanNow;
            message.scrollIntoView({block: 'nearest'});
        }
    });
}
</script>
<script src="<?= base_url('assets/js/studio-kiosk-access.js') ?>?v=<?= esc(asset_version('assets/js/studio-kiosk-access.js'), 'attr') ?>" defer>
</script>
<?= $this->endSection() ?>
