<?php
include APPPATH . 'Views/layouts/partials/studio_platform_context.php';
if ($studioPlatformAdmin && !$studioImpersonating && session('global_mode') !== true):
    $entry = 'controlplane' . (session('cp_ui_locale') ? '' : '?lang=' . service('request')->getLocale());
?>
    <a class="access-button secondary" href="<?= esc(base_url($entry), 'attr') ?>"><?= esc(lang('Studio.openControlPlane')) ?></a>
<?php endif ?>
