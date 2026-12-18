<?php
declare(strict_types=1);
require dirname(__DIR__, 2).'/app/Services/StudioThemeContrastException.php';
require dirname(__DIR__, 2).'/app/Services/StudioThemeCatalog.php';
use App\Services\StudioThemeCatalog as Catalog;

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function rejects(array $payload, string $message): void {
    try { Catalog::normalize($payload); } catch (DomainException $e) { check(true, $message); return; }
    throw new RuntimeException($message);
}
check(count(Catalog::presets()) === 5, 'Five curated presets');
$grouped=array_merge(...array_values(Catalog::roleGroups()));
check(count(array_unique($grouped))===count($grouped), 'No duplicated editor roles');
check(array_diff(Catalog::roles(),$grouped)===[] && array_diff($grouped,Catalog::roles())===[], 'All semantic roles grouped exactly once');
foreach (Catalog::presets() as $id => $_) {
    $theme = Catalog::normalize(['preset'=>$id]);
    check($theme === Catalog::normalize($theme), 'Canonical roundtrip '.$id);
    check(count($theme['colors']) === count(Catalog::roles()), 'Complete semantic roles '.$id);
    foreach (Catalog::contrastPairs() as $pair => [$fg,$bg,$minimum]) {
        check(Catalog::contrast($theme['colors'][$fg], $theme['colors'][$bg]) >= $minimum, 'Real pair '.$id.' '.$pair);
    }
    $old = $theme;
    unset($old['colors']['action-secondary'], $old['colors']['action-secondary-hover']);
    check(Catalog::normalize($old) === $theme, 'Legacy preset inherits missing secondary colors '.$id);
    $css = Catalog::css($theme);
    check(!str_contains($css, '<') && !str_contains($css, 'url(') && substr_count($css, '{') === 1, 'Safe declaration map '.$id);
}
$legacy = Catalog::normalize(['density'=>'compact', 'scale'=>'comfortable']);
unset($legacy['colors']['action-secondary'], $legacy['colors']['action-secondary-hover']);
$legacy['colors']['ink'] = '#454545';
$hoverConflict = Catalog::normalize($legacy);
check($hoverConflict['colors']['action-secondary-hover'] === $legacy['colors']['surface-active']
    && $hoverConflict['colors']['action-secondary'] === $legacy['colors']['surface-strong'], 'Compatible pair for hover-only conflict');
$legacy['colors']['ink'] = '#555555';
$restored = Catalog::normalize($legacy);
check(array_diff_assoc($legacy['colors'], $restored['colors']) === [], 'Preserve all old custom colors');
check($restored === Catalog::normalize($restored) && $restored['density'] === 'compact'
    && $restored['scale'] === 'comfortable', 'Legacy layout and compatible fills roundtrip');
$custom = Catalog::normalize(['colors'=>['action-secondary'=>'#eeeeee','action-secondary-hover'=>'#cccccc']]);
check($custom === Catalog::normalize($custom), 'Custom secondary pair roundtrip');
foreach (['action-secondary'=>'#eeeeee','action-secondary-hover'=>'#cccccc'] as $role => $color) {
    check(Catalog::contrastPairs()['ink/'.$role] === ['ink',$role,4.5], 'Ink contrast minimum '.$role);
    check(str_contains(Catalog::css($custom), '--color-'.$role.':'.$color), 'Emit custom '.$role);
    rejects(['colors'=>[$role=>'#102e27']], 'Reject unreadable '.$role);
    foreach (['en','ar'] as $locale) {
        $labels = require dirname(__DIR__, 2).'/app/Language/'.$locale.'/Themes.php';
        check(!empty($labels['role_'.$role]), 'Editor label '.$locale.' '.$role);
    }
}
check(abs(Catalog::contrast('#000000','#ffffff')-21.0)<0.000001, 'Reference black-white ratio');
check(Catalog::contrast('#445566','#445566') === 1.0, 'Identical color reference');
check(Catalog::normalize(['colors'=>['ink'=>'#102E27']])['colors']['ink']==='#102e27', 'Canonical HEX');
foreach (['red','#fff','#ffffff00',' #102e27','#102e27 ','#102e27;display:none','url(https://example.invalid)','</style><script>bad</script>',[],123,null] as $value) {
    rejects(['colors'=>['ink'=>$value]], 'Reject non-HEX input');
}
foreach ([['colors'=>['--evil'=>'#123456']],['colors'=>['ink;display:none'=>'#123456']],['colors'=>'#123456'],['css'=>'body{}'],['preset'=>'unknown'],['preset'=>[]],['schema'=>2],['schema'=>'1'],['density'=>'tiny'],['text_size'=>'9px']] as $payload) {
    rejects($payload, 'Reject unknown property or enum');
}
rejects(['colors'=>['ink'=>'#f3f7ef']], 'Block unreadable body');
rejects(['colors'=>['on-frame'=>'#153f36']], 'Block unreadable navigation');
rejects(['colors'=>['focus'=>'#f3f7ef']], 'Block invisible focus');
rejects(['colors'=>['danger'=>'#edd0c5']], 'Block unreadable clinical warning');
rejects(['colors'=>['control-border'=>'#e1ebdb']], 'Block invisible control boundary');
rejects(['colors'=>['surface-heading'=>'#a0bba6','ink-muted'=>'#102e27']], 'Block retained hover navigation label missed by former body-pair checks');
rejects(['colors'=>['action'=>'#39794f']], 'Block retained action-link contrast even if action button text has a separately valid role');
$large = Catalog::normalize(['density'=>'compact','text_size'=>'large']);
check(str_contains(Catalog::css(Catalog::normalize(['density'=>'compact'])), '--grid-row-height:80px'), 'Bounded density');
check(str_contains(Catalog::css($large), '--text-body:1.25rem'), 'Bounded readable scale');
$compact=Catalog::normalize([]);
check($compact['scale']==='compact', 'Owner accepted compact fallback');
check(str_contains(Catalog::css($compact),'--studio-font-18:1.0625rem'), 'Compact body-sized text uses 17px equivalent');
$comfortable=Catalog::normalize(['scale'=>'comfortable']);
check(str_contains(Catalog::css($comfortable),'--studio-font-18:1.125rem'), 'Comfortable typography remains selectable');
check(str_contains(Catalog::layoutCss($comfortable),'--ui-toolbar:80px'), 'Comfortable toolbar dimensions');
check(!str_contains(Catalog::layoutCss($comfortable),'--color-'), 'Platform layout-only CSS cannot inherit tenant colors');
check(str_contains(Catalog::css($large),'--grid-row-height:104px'), 'Large text expands fixed rows instead of clipping');
check(str_contains(Catalog::css($large),'--studio-font-14:1rem'), 'Large text raises caption floor');
rejects(['scale'=>'url(evil)'], 'Only enumerated interface scales');
$shared=file_get_contents(dirname(__DIR__,2).'/public/assets/css/studio-scale.css');
check(str_contains($shared,Catalog::layoutCss([])), 'Shipped fallback layout equals canonical catalog output');
check(str_contains($shared,'@media screen'), 'Scale does not override print evidence');
// Existing semantic fallback is still authoritative. Additional new roles do not change it implicitly.
$source = file_get_contents(dirname(__DIR__,2).'/public/assets/css/studio-theme.css');
preg_match_all('/--color-([a-z-]+):\s*(#[a-fA-F0-9]{6});/', $source, $matches, PREG_SET_ORDER);
foreach ($matches as $match) check(Catalog::palette('studio-forest')[$match[1]] === strtolower($match[2]), 'No fallback drift '.$match[1]);
echo json_encode(['passed'=>$checks,'presets'=>5,'pairs_per_preset'=>count(Catalog::contrastPairs()),'scope'=>'Pure palette/input/contrast contract; not browser or persistence acceptance']), PHP_EOL;
