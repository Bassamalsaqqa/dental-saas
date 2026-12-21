<?php
declare(strict_types=1);

// Render the shipped view without booting CI, sessions or persistence.
use App\Services\StudioThemeCatalog as Catalog;
$root = dirname(__DIR__, 2);
require $root.'/app/Services/StudioThemeCatalog.php';
require $root.'/app/Libraries/StudioContext.php';
function view(string $name): string {
    check($name === 'components/studio_context', 'Unexpected view');
    ob_start();
    require dirname(__DIR__, 2).'/app/Views/components/studio_context.php';
    return ob_get_clean();
}
function helper($name) {}
function esc($value, $context = '') { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function config($name) { return (object)['CSPEnabled'=>false]; }
function base_url($path) { return '/'.$path; }
function asset_version($path) { return 'fixture'; }
function csrf_field() { return '<input type="hidden" name="csrf" value="fixture">'; }
function session($key) { return $key === 'theme_contrast_errors' ? [['message'=>'STALE']] : null; }
function old($key) { return ['preset'=>'high-contrast','colors'=>['ink'=>'#123456'],'density'=>'compact','version'=>'99','platform_version'=>'98','reason'=>'STALE'][$key] ?? null; }
function lang($key) { global $messages; return str_starts_with($key,'Themes.') ? $messages[substr($key,7)] : $key; }
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }

final class AppearanceFixture
{
    public function extend($layout) {}
    public function section($name) {}
    public function endSection() {}
    public function render(bool $canPublish, bool $platformEditor): string
    {
        global $root;
        $themeState = ['theme'=>Catalog::normalize(['preset'=>'slate-sage']), 'version'=>3,
            'platform_version'=>7, 'invalid_override'=>!$platformEditor, 'inherited'=>false];
        $themeHistory = [['version'=>2,'actor_id'=>4,'reason'=>'History evidence','created_at'=>'2026-12-18']];
        $themePresets = [];
        foreach (Catalog::presets() as $id=>$_) $themePresets[$id] = Catalog::normalize(['preset'=>$id]);
        $themeCatalog = ['version'=>1,'policy'=>Catalog::normalizePolicy([])];
        $catalogHistory = [];
        $themeClinicSearch = '';
        $themeClinics = ['rows'=>[['id'=>12,'name'=>'Synthetic','version'=>3,'invalid_override'=>true,
            'inherited'=>false,'preset'=>null]],'has_more'=>false,'page'=>1];
        $saveUrl = '/settings/appearance';
        ob_start();
        require $root.'/app/Views/settings/appearance.php';
        return ob_get_clean();
    }
}

foreach (['en','ar'] as $locale) {
    $messages = require $root.'/app/Language/'.$locale.'/Themes.php';
    foreach (['editor','reader','platform'] as $mode) {
        $html = (new AppearanceFixture())->render($mode !== 'reader', $mode === 'platform');
        check(str_contains($html, esc($messages['invalidOverride'])), 'Invalid customization label');
        check(str_contains($html, 'History evidence'), 'History retained');
        check(substr_count($html, 'name="rendered_context"') === (int) ($mode === 'editor'), 'Tenant editor marker');
        if ($mode === 'platform') {
            check(str_contains($html,'value="publish"') && str_contains($html,'value="revert"'), 'Platform controls retained');
        } else {
            check(str_contains($html, esc($messages['invalidOverrideHelp'])) && str_contains($html,'role="alert"'), 'Recovery guidance');
            check(!str_contains($html,'STALE') && !str_contains($html,'#123456'), 'Ignore stale input');
            check(str_contains($html,'name="version" value="3"') && str_contains($html,'name="platform_version" value="7"'), 'Actual versions');
            check(str_contains($html, '"initial":'.json_encode(Catalog::normalize(['preset'=>'slate-sage']))), 'Platform preview');
            foreach (['value="publish"','value="revert"','id="theme-preview"','name="preset"'] as $control) {
                check(!str_contains($html,$control), 'Unavailable control '.$control);
            }
            foreach (['value="inherit"','name="reason"'] as $control) {
                check(str_contains($html,$control) === ($mode === 'editor'), 'Permission '.$control);
            }
        }
        if (($argv[1] ?? '') === $locale.'-'.$mode) { echo $html; exit; }
    }
}
echo "Appearance recovery rendering passed\n";
