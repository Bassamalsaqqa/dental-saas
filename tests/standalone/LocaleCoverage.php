<?php
declare(strict_types=1);

// Read the effective PHP catalogues directly, before CI's English fallback.
function localeLeaves(array $entries, string $prefix): array
{
    $result = [];
    foreach ($entries as $key => $value) {
        $path = $prefix . '.' . $key;
        if (is_array($value)) {
            $result += localeLeaves($value, $path);
        } else {
            $result[$path] = $value;
        }
    }
    return $result;
}

function localeTokens(string $text): array
{
    // CI positional/named arguments may move. printf arguments have implicit positions.
    preg_match_all('/\{(?:\d+|[a-zA-Z_]\w*)\}|%%|%(?:(\d+)\$)?([sdfiu])/', $text, $matches, PREG_SET_ORDER);
    $tokens = [];
    $position = 0;
    foreach ($matches as $match) {
        if ($match[0] === '%%') continue;
        $tokens[] = isset($match[2])
            ? '%' . ($match[1] !== '' ? $match[1] : ++$position) . '$' . $match[2]
            : $match[0];
    }
    sort($tokens, SORT_STRING);
    return $tokens;
}

$root = dirname(__DIR__, 2) . '/app/Language/';
require_once dirname(__DIR__, 2) . '/app/Libraries/TreatmentCatalog.php';
$groups = $catalog = $errors = [];
foreach (['en', 'ar'] as $locale) {
    $catalog[$locale] = [];
    foreach (glob($root . $locale . '/*.php') as $file) {
        $group = basename($file, '.php');
        $groups[$group][$locale] = true;
        $entries = require $file;
        // displayName() falls back to canonical English for current and historical procedures.
        if ($group === 'Treatment' && $locale === 'en') {
            $entries['procedures'] += App\Libraries\TreatmentCatalog::all();
        }
        $catalog[$locale] += localeLeaves($entries, $group);
    }
}
if (!$groups) throw new RuntimeException('No language groups found');
foreach ($groups as $group => $locales) {
    if (count($locales) !== 2) $errors[] = "$group only in " . key($locales);
}

$keys = array_keys($catalog['en'] + $catalog['ar']);
sort($keys, SORT_STRING);
$equal = 0;
foreach ($keys as $key) {
    foreach (['en', 'ar'] as $locale) {
        if (!array_key_exists($key, $catalog[$locale])) {
            $errors[] = "$key missing $locale";
            continue 2;
        }
        $value = $catalog[$locale][$key];
        if ($value === '' && in_array($key, ['Studio.action', 'Inventory.search'], true)
            && ($catalog['en'][$key] ?? null) === ($catalog['ar'][$key] ?? null)) continue;
        if (!is_string($value) || trim($value) === '') {
            $errors[] = "$key invalid or empty $locale";
            continue 2;
        }
    }
    $en = $catalog['en'][$key];
    $ar = $catalog['ar'][$key];
    if ($en === $ar) ++$equal;
    if (localeTokens($en) !== localeTokens($ar)) {
        $errors[] = "$key tokens en=[" . implode(',', localeTokens($en)) . '] ar=[' . implode(',', localeTokens($ar)) . ']';
    }
}
foreach ($errors as $error) fwrite(STDERR, "$error\n");
printf("%d groups, %d keys, %d identical values (informational), %d errors\n", count($groups), count($keys), $equal, count($errors));
exit($errors ? 1 : 0);
