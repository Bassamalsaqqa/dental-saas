<?php
$language = service('request')->getLocale() === 'ar' ? 'ar' : 'en';
$link = base_url('auth/activate/'.(int) $id.'/'.rawurlencode((string) $activation).'?lang='.$language);
?>
<!doctype html>
<html lang="<?= $language ?>" dir="<?= $language === 'ar' ? 'rtl' : 'ltr' ?>">
<body>
    <h1><?= sprintf(esc(lang('IonAuth.emailActivate_heading')), '<bdi>'.esc($identity).'</bdi>') ?></h1>
    <p><?= sprintf(esc(lang('IonAuth.emailActivate_subheading')), anchor($link, esc(lang('IonAuth.emailActivate_link')))) ?></p>
</body>
</html>
