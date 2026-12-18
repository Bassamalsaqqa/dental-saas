<?php helper('asset'); ?>
<script defer src="<?= esc(base_url('assets/js/studio-access.js').'?v='.asset_version('assets/js/studio-access.js'), 'attr') ?>"></script>
<style>
.print-download button{font:inherit;background:#23684e;color:white;padding:.6rem 1.6rem;border:0;border-radius:.5rem;cursor:pointer}
.print-download button:focus-visible{outline:3px solid #153f36;outline-offset:4px}
</style>
<div class="print-download">
    <?= view('components/clinical_print', ['printAction' => $printAction]) ?>
</div>
