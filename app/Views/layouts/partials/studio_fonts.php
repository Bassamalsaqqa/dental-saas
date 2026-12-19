<?php
$weights = $studioFontWeights ?? '400;500;600;700;800';
$fontSheet = 'https://fonts.googleapis.com/css2?family=Manrope:wght@' . $weights . '&family=Noto+Sans+Arabic:wght@400;500;600;700&display=swap';
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" id="studio-fonts" media="print" href="<?= esc($fontSheet, 'attr') ?>">
<noscript><link rel="stylesheet" href="<?= esc($fontSheet, 'attr') ?>"></noscript>
