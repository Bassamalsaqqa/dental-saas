<?php
$accessErrors = array_intersect_key($accessErrors ?? [], array_flip(['identity','password','old','new','new_confirm']));
$accessMessage = $message ?? session()->getFlashdata('message');
$accessSuccess = session()->getFlashdata('success');
// AuthFilter uses a separate flash key. Never echo arbitrary exception text from it.
$accessError = session()->getFlashdata('error');
if (!$accessMessage && !$accessSuccess && $accessError) {
    $accessMessage = match ($accessError) {
        'Your account has been deactivated.', lang('Studio.commandAccountDisabled') => lang('Studio.commandAccountDisabled'),
        lang('Auth.platform_admin_required') => lang('Auth.platform_admin_required'),
        default => lang('CredentialForm.accessFailed'),
    };
}
$plainMessage = static function ($value): string {
    $text = str_replace(['</p>', '</li>', '<br>', '<br />'], "\n", (string) $value);
    return trim(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));
};
$accessField = static fn(string $name): array => ['required' => true] + (isset($accessErrors[$name])
    ? ['aria-invalid' => 'true', 'aria-describedby' => 'access-error-'.$name] : []);
?>
<?php if ($accessErrors || $accessMessage): ?>
    <div class="access-message" role="alert" tabindex="-1" autofocus>
        <?php if ($accessErrors): ?>
            <?php foreach ($accessErrors as $field => $error): ?>
                <a id="access-error-<?= esc($field, 'attr') ?>" href="#<?= esc($field, 'attr') ?>"><?= esc($error) ?></a>
            <?php endforeach ?>
        <?php else: ?>
            <?= esc($plainMessage($accessMessage)) ?>
        <?php endif ?>
    </div>
<?php elseif ($accessSuccess): ?>
    <div class="access-message success" role="status"><?= esc($plainMessage($accessSuccess)) ?></div>
<?php endif ?>
