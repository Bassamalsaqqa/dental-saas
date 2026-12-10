<!doctype html>
<html lang="<?= esc(service('request')->getLocale(), 'attr') ?>" dir="<?= service('request')->getLocale() === 'ar' ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title) ?></title>
    <style>
        body { font: 1rem/1.5 system-ui, sans-serif; margin: 1.5rem; }
        table { width: 100%; border-collapse: collapse; margin-block: 1rem; }
        caption, th, td { text-align: start; padding: .35rem; overflow-wrap: anywhere; }
        caption { font-weight: bold; }
        th, td { border-block-end: 1px solid #aaa; }
        tr { break-inside: avoid; }
        @media print { body { margin: 0; } }
    </style>
</head>
<body>
    <main>
        <h1><?= esc($title) ?></h1>
        <?= view('finance/partials/statement_results', array_merge($this->getData(), ['rows' => $statement['rows'], 'events' => $statement['events'], 'interactive' => false])) ?>
    </main>
</body>
</html>
