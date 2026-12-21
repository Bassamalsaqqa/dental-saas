<section id="pane-optouts" class="messaging-pane form-section">
<header>
<h2>
<?= $wm('Optouts') ?>
</h2>
</header>
<?php if(!$rows): ?>
<p>
<?= $wm('NoOptouts') ?>
</p>
<?php else: ?>
<table data-stack-records class="studio-grid" data-grid-widths="28,23,29,20" aria-label="<?= $wm('Optouts') ?>">
<thead>
<tr>
<?php foreach(['Clinic','Phone','Identity','Recorded'] as $label): ?>
<th scope="col">
<?= $wm($label) ?>
</th>
<?php endforeach; ?>
</tr>
</thead>
<tbody>
<?php foreach($rows as $optout): ?>
<tr>
<td>
<a href="<?= esc(base_url(\App\Libraries\WhatsAppNavigation::clinic((int) $optout['clinic_id'], ['from'=>'optouts'])), 'attr') ?>">
    <bdi><?= esc($optout['clinic_name'] ?? lang('Studio.woUnknownClinic')) ?></bdi>
    <bdi dir="ltr">#<?= (int) $optout['clinic_id'] ?></bdi>
</a>
</td>
<td dir="ltr">
<?= esc($optout['wa_number']??'—') ?>
</td>
<td>
<?= esc(trim((string)($optout['bsuid']??'').' '.(string)($optout['parent_bsuid']??''))?:'—') ?>
</td>
<td>
<?= esc($optout['created_at'] ?? '—') ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
</section>
