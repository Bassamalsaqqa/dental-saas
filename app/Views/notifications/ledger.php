<?php
helper('asset');
include APPPATH . 'Views/layouts/partials/studio_icons.php';
$nl = static fn($key) => esc(lang('Studio.nl' . $key));
$ledgerStatus = (string) ($filters['status'] ?? '');
$ledgerChannel = (string) ($filters['channel'] ?? '');
$canRetry = has_permission('settings', 'edit');
$maskAddress = static function ($value): string {
    $address = (string) $value;
    if (str_contains($address, '@')) {
        [$name, $domain] = explode('@', $address, 2);
        return mb_substr($name, 0, 2) . '***@' . $domain;
    }
    return strlen($address) > 4 ? '***' . substr($address, -4) : '';
};
$currentPage = $pager->getCurrentPage();
$pageCount = max(1, $pager->getPageCount());
$records = [];
foreach ($notifications as $note) {
    $status = (string) $note['status'];
    $check = !empty($note['check_delivery']);
    $statusKey = $check ? 'Studio.nlCheckDelivery' : 'Studio.nl' . ucfirst($status);
    $recipient = match ($note['recipient_type']) {
        'patient' => lang('Studio.nlPatient'),
        'user' => lang('Studio.nlStaff'),
        'external' => lang('Studio.nlExternal'),
        default => $note['recipient_type'],
    };
    $channelName = match ($note['channel_type']) {
        'whatsapp' => lang('Studio.deskWhatsApp'),
        'email' => lang('Studio.nlEmail'),
        'sms' => lang('Studio.nlSms'),
        default => $note['channel_type'],
    };
    $records[(int) $note['id']] = [
        'channel' => $channelName,
        'recipient' => $recipient,
        'address' => $maskAddress($note['recipient_address'] ?? ''),
        'label' => lang($statusKey) === $statusKey ? $status : lang($statusKey),
        'tone' => !$check && in_array($status, ['sent', 'pending'], true) ? $status : 'attention',
        'note' => $note,
    ];
}
?>
<?= $this->extend('layouts/studio') ?>
<?= $this->section('styles') ?><link rel="stylesheet" href="<?= base_url('assets/css/studio-forms.css') ?>?v=<?= esc(asset_version('assets/css/studio-forms.css')) ?>"><link rel="stylesheet" href="<?= base_url('assets/css/studio-notifications.css') ?>?v=<?= esc(asset_version('assets/css/studio-notifications.css')) ?>"><?= $this->endSection() ?>
<?= $this->section('content') ?>
<div class="delivery-workspace"><header class="delivery-heading"><div><h1><?= $nl('Title') ?></h1><p><?= $nl('Help') ?></p></div><a class="button secondary" href="<?= base_url('settings?tab=communications') ?>"><?= $nl('Settings') ?></a></header>
<section class="delivery-records" aria-labelledby="delivery-list-title"><header><h2 id="delivery-list-title"><?= $nl('Records') ?></h2><dl><div><dt><?= $nl('Matching') ?></dt><dd><?= (int)$pager->getTotal() ?></dd></div><div><dt><?= $nl('Page') ?></dt><dd><?= (int)$currentPage ?> / <?= (int)$pageCount ?></dd></div></dl></header>
<form method="get" class="delivery-filters"><div class="form-field"><label for="delivery-status"><?= $nl('Status') ?></label><select id="delivery-status" name="status"><option value=""><?= $nl('AllStatuses') ?></option><?php foreach(['sent','delivered','read','failed','blocked','pending','processing'] as $status): ?><option value="<?= $status ?>" <?= $ledgerStatus===$status?'selected':'' ?>><?= $nl(ucfirst($status)) ?></option><?php endforeach; ?></select></div><div class="form-field"><label for="delivery-channel"><?= $nl('Channel') ?></label><select id="delivery-channel" name="channel"><option value=""><?= $nl('AllChannels') ?></option><?php foreach(['email','sms','whatsapp'] as $channel): ?><option value="<?= $channel ?>" <?= $ledgerChannel===$channel?'selected':'' ?>><?= $channel === 'whatsapp' ? esc(lang('Studio.deskWhatsApp')) : $nl(ucfirst($channel)) ?></option><?php endforeach; ?></select></div><button class="button primary" type="submit"><?= $nl('Filter') ?></button><?php if($ledgerStatus!==''||$ledgerChannel!==''): ?><a class="button secondary" href="<?= base_url('notifications/ledger') ?>"><?= $nl('Reset') ?></a><?php endif; ?></form>
<?php if(empty($notifications)): ?><div class="delivery-empty"><span class="delivery-empty-icon"><?= $studioIcon('message') ?></span><h3><?= $nl('Empty') ?></h3><p><?= $nl('EmptyHelp') ?></p></div><?php else: ?>
<table class="studio-grid delivery-table" data-grid-widths="17,11,22,12,27,11" aria-label="<?= $nl('Records') ?>"><thead><tr><?php foreach(['Date','Channel','Recipient','Status','Reason','Details'] as $key): ?><th scope="col"><?= $nl($key) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($records as $noteId => $record): $note = $record['note']; ?>
<tr data-delivery-record="delivery-record-<?= $noteId ?>" tabindex="0" aria-label="<?= esc(lang('Studio.nlDetails').' #'.$noteId,'attr') ?>">
    <td><?= esc($note['created_at']) ?></td>
    <td><?= esc($record['channel']) ?></td>
    <td><strong><?= esc($record['recipient']) ?></strong><small dir="ltr"><?= esc($record['address']) ?></small></td>
    <td><span class="delivery-status delivery-status--<?= $record['tone'] ?>"><?= esc($record['label']) ?></span></td>
    <td><?= esc($note['failure_reason'] ?? '') ?></td>
    <td><button type="button" class="button secondary" data-delivery-open="delivery-record-<?= $noteId ?>"><?= $nl('Details') ?></button></td>
</tr>
<?php endforeach; ?></tbody></table><?php endif; ?>
<footer class="delivery-pagination"><p><?= $nl('PageHelp') ?></p><nav aria-label="<?= $nl('Pages') ?>"><?php if($currentPage>1): ?><a class="button secondary" href="<?= esc($pager->getPreviousPageURI(),'attr') ?>"><?= esc(lang('Studio.previous')) ?></a><?php endif; ?><?php if($currentPage<$pageCount): ?><a class="button secondary" href="<?= esc($pager->getNextPageURI(),'attr') ?>"><?= esc(lang('Studio.next')) ?></a><?php endif; ?></nav></footer></section>
<?php foreach ($records as $noteId => $record): $note = $record['note']; ?>
<dialog id="delivery-record-<?= $noteId ?>" class="delivery-dialog" aria-labelledby="delivery-title-<?= $noteId ?>"><header><h2 id="delivery-title-<?= $noteId ?>"><?= $nl('Details') ?> #<?= $noteId ?></h2><button type="button" class="icon-button" data-delivery-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><div class="delivery-dialog-body">
<dl>
    <?php foreach ([
        'Date' => $note['created_at'],
        'Channel' => $record['channel'],
        'Recipient' => trim($record['recipient'] . ' ' . $record['address']),
        'Status' => $record['label'],
        'Reason' => $note['failure_reason'] ?? '',
    ] as $label => $value): ?>
        <div><dt><?= $nl($label) ?></dt><dd><bdi><?= esc($value) ?></bdi></dd></div>
    <?php endforeach ?>
</dl>
<?php if (!empty($note['check_delivery'])): ?>
    <p role="status"><?= $nl('CheckDeliveryHelp') ?></p>
<?php elseif($canRetry&&!isset($retried[$noteId])&&in_array($note['status'],['failed','blocked'],true)&&\App\Services\NotificationService::supportsTenantRetry($note)): ?><div class="delivery-retry"><p><?= $nl('RetryHelp') ?></p><button type="button" class="button primary" data-delivery-retry="<?= $noteId ?>"><?= $nl('Retry') ?></button></div><?php endif; ?><p class="delivery-feedback" role="status" hidden></p></div></dialog><?php endforeach; ?>
<dialog id="delivery-confirm" class="delivery-dialog" aria-labelledby="delivery-confirm-title"><header><h2 id="delivery-confirm-title"><?= $nl('ConfirmTitle') ?></h2><button type="button" class="icon-button" data-delivery-close aria-label="<?= esc(lang('Studio.close'),'attr') ?>"><?= $studioIcon('close') ?></button></header><form method="dialog" class="delivery-dialog-body"><p><?= $nl('ConfirmHelp') ?></p><footer><button class="button secondary" value="cancel"><?= esc(lang('Studio.cancel')) ?></button><button class="button primary" value="retry"><?= $nl('Retry') ?></button></footer></form></dialog>
<script type="application/json" id="delivery-config"><?= json_encode(['retryUrl'=>base_url('notifications/ledger/retry/'),
    'failed'=>lang('Studio.nlFailedRequest'),
    'working'=>lang('Studio.nlWorking'),
    'unconfirmed'=>lang('Studio.platformActionUnconfirmed'),
    'context'=>lang('Studio.contextChanged'),
],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) ?></script>
</div><?= $this->endSection() ?>
<?= $this->section('scripts') ?><script src="<?= base_url('assets/js/studio-notifications.js') ?>?v=<?= esc(asset_version('assets/js/studio-notifications.js')) ?>" defer></script><?= $this->endSection() ?>
