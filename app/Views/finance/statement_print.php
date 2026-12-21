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
        @media screen {
            body { margin-inline: min(4vw, 1.5rem); overflow-wrap: anywhere; }
            main { container-type: inline-size; }
            /* Measure the space in text units so enlarged previews reflow too. */
            @container (max-width: 52rem) {
                table, caption, tbody, tbody th, tbody td { display: block; }
                thead {
                    position: absolute;
                    inline-size: 1px;
                    block-size: 1px;
                    overflow: hidden;
                    clip-path: inset(50%);
                }
                tbody tr {
                    display: grid;
                    grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
                    margin-block-end: 1rem;
                    border-block-start: 2px solid;
                }
                tbody th { grid-column: 1 / -1; }
                [data-field-label]::before {
                    display: block;
                    content: attr(data-field-label);
                    content: attr(data-field-label) / "";
                    font-weight: 600;
                }
            }
        }
        @media print { body { margin: 0; } }
    </style>
</head>
<body>
    <main>
        <h1><?= esc($title) ?></h1>
        <?php require __DIR__ . '/partials/statement_results.php'; ?>
    </main>
</body>
</html>
