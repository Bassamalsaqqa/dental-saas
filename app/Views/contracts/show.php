<?php helper('asset');$ct=static fn($key)=>esc(lang('Studio.cr'.$key)); ?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?>
<link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>">
<link rel="stylesheet" href="<?= base_url('assets/css/studio-contract-review.css') ?>?v=<?= esc(asset_version('assets/css/studio-contract-review.css')) ?>">
<?= $this->endSection() ?>
<?= $this->section('content') ?>
<?php $return_to = $return_to ?? null; ?>
<?php
include APPPATH . 'Views/layouts/partials/view_permissions.php';
$canEditDraft = empty($reviewRequired) && ($contract['status'] ?? null) === 'draft' && empty($signature)
    && empty($contract['signed_attachment_id']) && empty($contract['signed_at'])
    && empty($contract['signature_hash']) && empty($contract['signature_meta_json'])
    && $v4Can('patients', 'edit');
$removing = $canEditDraft && !empty($reviewRemoval);
$agreementTotal = \App\Services\ContractPresentation::total($contract);
?>

<header class="page-title-row">
<h1>
<?= $ct('Title') ?> #<?= (int)$contract['id'] ?>
</h1>
<div class="contract-top-actions">
<a class="button secondary" href="<?= esc(workflow_back('patient/'.$patient['id'],$return_to??null)) ?>">
<?= $ct('Back') ?>
</a>
<a class="button secondary" href="<?= esc(workflow_context_url('patient/'.$patient['id'],$return_to??null)) ?>">
<?= $ct('Patient') ?>
</a>
</div>
</header>
<?php if (session('error')): ?>
<p class="form-notice form-notice--error" role="alert"><?= esc(session('error')) ?></p>
<?php endif ?>
<div class="contract-context">
    <a href="<?= esc(workflow_context_url('patient/'.$patient['id'], $return_to)) ?>">
        <strong><bdi><?= esc(trim($patient['first_name'].' '.$patient['last_name'])) ?></bdi></strong>
        <bdi dir="ltr"><?= esc($patient['patient_id'] ?? $patient['id']) ?></bdi>
    </a>
    <span><?= esc(\App\Services\ContractPresentation::status($contract)) ?></span>
    <span><bdi dir="ltr"><?= esc($agreementTotal) ?></bdi></span>
</div>
<?php if (!empty($reviewRequired)): ?><p class="form-notice form-notice--error" role="alert"><?= esc(lang('Studio.cbIncompleteRecord')) ?></p><?php endif ?>
<?php if ($removing): ?>
    <section class="form-section contract-remove" aria-labelledby="contract-removal-title">
        <h2 id="contract-removal-title"><?= esc(lang('Studio.reviewRemoval')) ?></h2>
        <p><?= esc(lang('UI.agreementRemoveDraft', [
            (int) $contract['id'],
            trim($patient['first_name'].' '.$patient['last_name'].' '.($patient['patient_id'] ?? '')),
        ])) ?></p>
        <form method="post" action="<?= base_url('contracts/'.(int) $contract['id'].'/delete') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="rendered_context" value="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>">
            <input type="hidden" name="record_revision" value="<?= esc($revision, 'attr') ?>">
            <a class="button secondary" autofocus href="<?= esc(workflow_back('patient/'.$patient['id'].'?tab=contracts', $return_to), 'attr') ?>">
                <?= esc(lang('Studio.cancel')) ?>
            </a>
            <button class="button destructive" type="submit"><?= esc(lang('Studio.removeDraft')) ?></button>
        </form>
    </section>
<?php else: ?>
<section class="form-section contract-actions">
<h2>
<?= $ct('Actions') ?>
</h2>
<?php if ($canEditDraft): ?>
<a class="button primary" href="<?= esc(workflow_context_url('contracts/'.$contract['id'].'/edit',$return_to??null)) ?>">
<?= $ct('EditDraft') ?>
</a>
<?php endif; ?>
<a class="button secondary" href="<?= base_url('contracts/'.$contract['id'].'/print') ?>">
<?= !empty($contract['signed_attachment_id']) ? esc(lang('Kiosk.copy')) : $ct('Print') ?>
</a>
<?php if(!empty($contract['signed_attachment_id'])): ?>
<a class="button secondary" href="<?= base_url('file/download/'.$contract['signed_attachment_id']) ?>">
<?= esc(lang('Kiosk.original')) ?>
</a>
<?php endif; ?>
</section>
<?php endif ?>
<div class="contract-review-layout<?= $removing ? ' contract-remove-layout' : '' ?>">
    <div class="contract-review-main">
        <?php include APPPATH . 'Views/contracts/document_sections.php'; ?>
    </div>
    <?php if (!$removing): ?>
    <aside class="contract-review-side">
<section class="form-section" id="signatureSection">
<h2>
<?= $ct('Signature') ?>
</h2>
<?php if(!empty($signature)): ?>
<dl class="contract-origin">
<dt>
<?= $ct('SignedBy') ?>
</dt>
<dd>
<?= esc($signature['signer_name']??lang('Studio.crUnknown')) ?>
</dd>
<dt>
<?= $ct('SignedAt') ?>
</dt>
<dd>
<?= esc($signature['signed_at']??'') ?>
</dd>
</dl>
<?php if(!empty($signature['signature_data'])): ?>
<img class="contract-signed-evidence" src="<?= esc($signature['signature_data']) ?>" alt="<?= $ct('Signature') ?>">
<?php endif; ?>
<?php elseif ($canEditDraft && ($signature_enabled ?? false) === true):
    $signAction = base_url('contracts/' . $contract['id'] . '/sign');
    if (!empty($return_to)) {
        $signAction .= '?return=' . urlencode($return_to);
    }
    $defaultSignerName = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
?>
<form class="studio-form" action="<?= esc($signAction, 'attr') ?>" method="post" id="signatureForm">
<?= csrf_field() ?>
<input type="hidden" name="revision" value="<?= esc($revision??'','attr') ?>">
<input type="hidden" name="signature_data" id="signatureData">
<?php if(!empty($return_to)): ?>
<input type="hidden" name="return" value="<?= esc($return_to) ?>">
<?php endif; ?>
<div class="form-field">
<label for="contract-signer">
<?= $ct('TypedName') ?>
</label>
<input id="contract-signer" name="signer_name" type="text" required value="<?= esc($defaultSignerName,'attr') ?>">
</div>
<div class="form-field">
<label id="signatureLabel">
<?= $ct('Draw') ?>
</label>
<canvas id="signatureCanvas" aria-labelledby="signatureLabel" aria-describedby="signatureError" tabindex="-1" height="150" style="touch-action:none;-ms-touch-action:none">
</canvas>
<span id="signatureError" class="field-error" role="alert"
      data-required="<?= esc(lang('Kiosk.msgSignatureRequired'), 'attr') ?>"
      data-unreadable="<?= esc(lang('Studio.crSignatureUnreadable'), 'attr') ?>"></span>
</div>
<div class="contract-signing-actions">
<button class="button secondary" type="button" id="clearSignatureBtn">
<?= $ct('Clear') ?>
</button>
<button class="button primary" type="submit">
<?= $ct('Sign') ?>
</button>
</div>
</form>
<?php else: ?>
<p class="form-notice">
<?= $ct('SignatureUnavailable') ?>
</p>
<?php endif; ?>
</section>
</aside>
    <?php endif ?>
</div>
<script>
    document.querySelector('.contract-remove form')?.addEventListener('submit', event => {
        const button = event.currentTarget.querySelector('[type=submit]');
        if (button.disabled) event.preventDefault();
        else button.disabled = true;
    });
    const canvas = document.getElementById('signatureCanvas');
    if (canvas) {
        const ctx = canvas.getContext('2d');
        const data = document.getElementById('signatureData');
        const error = document.getElementById('signatureError');
        let drawing = false;
        canvas.style.touchAction = 'none';

        const getScale = () => {
            const rect = canvas.getBoundingClientRect();
            const scaleX = canvas.width / rect.width;
            const scaleY = canvas.height / rect.height;
            return { rect, scaleX, scaleY };
        };

        const startDraw = (e) => {
            if (e.cancelable) e.preventDefault();
            if (!ctx) return;
            drawing = true;
            ctx.beginPath();
            ctx.moveTo(getX(e), getY(e));
        };
        const endDraw = (e) => {
            if (e && e.cancelable) e.preventDefault();
            drawing = false;
        };
        const draw = (e) => {
            if (e.cancelable) e.preventDefault();
            if (!drawing) return;
            ctx.lineWidth = 2;
            ctx.lineCap = 'round';
            ctx.strokeStyle = '#111827';
            ctx.lineTo(getX(e), getY(e));
            ctx.stroke();
            data.value = '';
            error.textContent = '';
        };
        const getX = (e) => {
            const point = e.touches ? e.touches[0] : e;
            const { rect, scaleX } = getScale();
            return (point.clientX - rect.left) * scaleX;
        };
        const getY = (e) => {
            const point = e.touches ? e.touches[0] : e;
            const { rect, scaleY } = getScale();
            return (point.clientY - rect.top) * scaleY;
        };

        canvas.addEventListener('mousedown', startDraw);
        canvas.addEventListener('mouseup', endDraw);
        canvas.addEventListener('mouseleave', endDraw);
        canvas.addEventListener('mousemove', draw);
        canvas.addEventListener('touchstart', startDraw, { passive: false });
        canvas.addEventListener('touchend', endDraw, { passive: false });
        canvas.addEventListener('touchcancel', endDraw, { passive: false });
        canvas.addEventListener('touchmove', draw, { passive: false });

        document.getElementById('clearSignatureBtn')?.addEventListener('click', () => {
            drawing = false;
            ctx?.clearRect(0, 0, canvas.width, canvas.height);
            data.value = '';
            error.textContent = '';
        });

        document.getElementById('signatureForm').addEventListener('submit', (event) => {
            data.value = '';
            try {
                const pixels = ctx.getImageData(0, 0, canvas.width, canvas.height).data;
                const hasInk = pixels.some((alpha, i) => i % 4 === 3 && alpha > 0
                    && Math.min(pixels[i - 3], pixels[i - 2], pixels[i - 1]) < 255);
                const png = hasInk ? canvas.toDataURL('image/png') : '';
                if (png.startsWith('data:image/png;base64,')) {
                    data.value = png;
                    error.textContent = '';
                    return;
                }
                error.textContent = hasInk ? error.dataset.unreadable : error.dataset.required;
            } catch {
                error.textContent = error.dataset.unreadable;
            }
            event.preventDefault();
            canvas.focus();
        });
    }
</script>
<?= $this->endSection() ?>