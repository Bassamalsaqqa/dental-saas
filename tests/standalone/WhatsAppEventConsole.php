<?php
// Offline projection and full Studio view with synthetic event envelopes.
namespace App\Controllers { class BaseController {} }
namespace {
    if (PHP_SAPI !== 'cli') exit;
    define('APPPATH', __DIR__ . '/../../app/');
    require __DIR__ . '/../../app/Services/WhatsAppOptOutText.php';
    require APPPATH . 'Controllers/ControlPlane/WhatsApp.php';
    $class = new ReflectionClass(App\Controllers\ControlPlane\WhatsApp::class);
    $controller = $class->newInstanceWithoutConstructor();
    $rows = [];
    $expected = [];
    foreach ([
        ['message:text', ['message'=>['text'=>['body'=>' STOP ']]], 'VerifyStop'],
        ['message:inbound', ['text'=>['body'=>'unsubscribe']], 'VerifyStop'],
        ['message:text', ['message'=>['text'=>['body'=>'private_body']], 'text'=>['body'=>'STOP']], 'MessageEvent'],
        ['status:private_error', ['errors'=>[['title'=>'private_title']]], 'StatusEvent'],
        ['identity:user_id_update', ['user_id'=>'private_user'], 'IdentityEvent'],
        ['message:text', ['message'=>['text'=>['body'=>' إلغاء الاشتراك ']]], 'VerifyStop'],
        ['message:text', ['message'=>['text'=>['body'=>'توقف مؤقت']]], 'MessageEvent'],
        ['message:audio', ['message'=>['text'=>['body'=>'STOP']]], 'MessageEvent'],
        ['private_kind', [], 'OtherEvent'],
        ['message:inbound', ['message'=>['text'=>['body'=>['STOP']]]], 'MessageEvent'],
    ] as $i => [$type,$data,$kind]) {
        $time = $i ? 'private_time' : '2026-12-01 17:04:05';
        $sibling = ['messages'=>[['text'=>['body'=>'STOP'], 'from'=>'private_sibling']]];
        $rows[] = ['id'=>41+$i, 'event_type'=>$type, 'processed_at'=>$time, 'provider_event_id'=>'private_id',
            'payload_json'=>json_encode($data + ['entry'=>$sibling,'change'=>$sibling,'contacts'=>['private_contact']])];
        $expected[] = ['id'=>41+$i,'kind'=>$kind,'time'=>$i ? null : $time];
    }
    $result = $class->getMethod('buildWebhookConsole')->invoke($controller, $rows);
    if ($result !== ['rows'=>$expected]) throw new RuntimeException('Unsafe event projection');
    $routes = file_get_contents(APPPATH . 'Config/Routes.php');
    if (!str_contains($routes, "group('controlplane', ['filter' => 'controlplane']")
        || !str_contains($routes, "get('whatsapp', 'ControlPlane\\WhatsApp::index')")
        || !str_contains(file_get_contents(APPPATH . 'Filters/ControlPlaneFilter.php'), "get('global_mode') !== true")) {
        throw new RuntimeException('Global mode contract');
    }
    function helper($key) {}
    function session($key) {}
    function old($key, $default = null) { return $default; }
    function asset_version($key) { return 'fixture'; }
    function esc($value, $context = null) { return htmlspecialchars((string) $value, ENT_QUOTES); }
    function base_url($path) { return 'https://fixture.invalid/' . $path; }
    function csrf_field() { return ''; }
    function lang($key) { return $GLOBALS['strings'][substr($key,7)] ?? $key; }
    class FixtureView {
        function extend($layout) {}
        function section($section) {}
        function endSection() {}
        function render($recent_events) { require APPPATH . 'Views/control_plane/whatsapp.php'; }
    }
    foreach (['en','ar'] as $locale) {
        $strings = require APPPATH . "Language/$locale/Studio.php";
        ob_start();
        (new FixtureView())->render($result['rows']);
        $html = ob_get_clean();
        if (str_contains($html,'private_') || !str_contains($html,'WA-41')
            || substr_count($html,$strings['woVerifyReason']) !== 3) throw new RuntimeException('Rendered diagnostic');
        if (($argv[1] ?? '') === $locale) {
            $dir = $locale === 'ar' ? 'rtl' : 'ltr';
            echo "<!doctype html><html lang='$locale' dir='$dir'><meta charset='utf-8'><link rel='stylesheet' href='https://fixture.invalid/assets/css/studio.css'>", $html;
            exit;
        }
    }
    echo "WhatsApp event console passed\n";
}
