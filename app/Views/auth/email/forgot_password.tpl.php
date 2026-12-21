<?php
$language = ($resetLocale ?? service('request')->getLocale()) === 'ar' ? 'ar' : 'en';
$link = base_url('auth/reset-password/'.rawurlencode((string) $forgottenPasswordCode).'?lang='.$language);
?>
<!doctype html>
<html lang="<?= $language ?>" dir="<?= $language === 'ar' ? 'rtl' : 'ltr' ?>">
<body>
    <h1><?= sprintf(esc(lang('IonAuth.emailForgotPassword_heading')), '<bdi>'.esc($identity).'</bdi>') ?></h1>
    <p><?= sprintf(esc(lang('IonAuth.emailForgotPassword_subheading')), anchor($link, esc(lang('IonAuth.emailForgotPassword_link')))) ?></p>
</body>
</html>
