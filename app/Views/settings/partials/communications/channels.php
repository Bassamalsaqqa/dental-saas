<?php include APPPATH.'Views/layouts/partials/studio_icons.php'; ?>
<section class="form-section">

    <div class="settings-channel-list">
        <?php foreach (['whatsapp','email','sms'] as $type):
            $channel = $channels[$type] ?? [];
            $status = match (true) {
                $type === 'sms' => 'smsPreferenceOnly',
                empty($channel['enabled_by_superadmin']) => 'channelBlocked',
                $type === 'whatsapp' => 'channelReview',
                empty($channel['configured_by_clinic']) => 'channelNeedsSetup',
                default => 'channelSaved',
            };
        ?>
        <a class="settings-channel" href="<?= base_url('settings?tab=communications&subtab=' . $type) ?>">
            <span class="settings-channel-icon"><?= $studioIcon($type === 'sms' ? 'phone' : 'message') ?></span>
            <div>
                <h2><?= esc(lang('TenantMisc.' . $type)) ?></h2>
                <p><?= esc(lang('Studio.' . $status)) ?></p>
            </div>
            <span class="settings-channel-open"><?= esc(lang('UI.cpOpen')) ?></span>
        </a>
        <?php endforeach ?>
    </div>
</section>
