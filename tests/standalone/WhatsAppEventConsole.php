<?php
// Offline projection and full Studio view with synthetic event envelopes.
namespace App\Controllers { class BaseController {} }
namespace {
    if (PHP_SAPI !== 'cli') exit;
    define('APPPATH', __DIR__ . '/../../app/');
    require __DIR__ . '/../../app/Services/WhatsAppOptOutText.php';
    require APPPATH . 'Controllers/ControlPlane/WhatsApp.php';
    require APPPATH . 'Services/WhatsAppCallQuota.php';
    require APPPATH . 'Services/PlatformWhatsAppActivity.php';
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
        ['message:text', ['withdrawal_requested'=>true], 'VerifyStop'],
        ['message:text', ['withdrawal_requested'=>'false'], 'MessageEvent'],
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
    function session($key = null) {
        if ($key !== null) return $GLOBALS['state'][$key] ?? null;
        return new class {
            public function set($key, $data) { $GLOBALS['state'][$key] = $data; }
        };
    }
    $take = $class->getMethod('takeReview');
    $one = ['user'=>14, 'revision'=>str_repeat('a', 64)];
    $state = ['user_id'=>14, 'platform_whatsapp_reviews'=>[
        'first'=>$one, 'second'=>$one, 'other'=>['user'=>15]+$one, 'bad'=>['user'=>14],
    ]];
    if ($take->invoke($controller, 'first') !== $one
        || $take->invoke($controller, 'first') !== null
        || $take->invoke($controller, 'expired') !== null
        || $take->invoke($controller, 'other') !== null
        || $take->invoke($controller, 'bad') !== null
        || $take->invoke($controller, ['second']) !== null
        || $take->invoke($controller, 'second') !== $one) {
        throw new RuntimeException('Signing off, editing and changing language must consume a review once.');
    }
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
        function render($rows) { $active_tab = 'webhooks'; require APPPATH . 'Views/control_plane/whatsapp.php'; }
    }
    foreach (['en','ar'] as $locale) {
        $strings = require APPPATH . "Language/$locale/Studio.php";
        $same = ['clinic_id'=>12, 'notification_id'=>1, 'notification_status'=>'delivered', 'payload_json'=>'{}'];
        $summary = \App\Services\PlatformWhatsAppActivity::summarize([
            ['id'=>3,'status'=>'delivered','error_code'=>'131047'] + $same,
            ['id'=>2,'status'=>'failed','error_code'=>'131047'] + $same,
            ['id'=>1,'status'=>'failed_permanent','error_code'=>'WA_CLINIC_QUOTA_EXCEEDED', 'notification_status'=>'blocked'] + $same,
        ]);
        if ($summary['counts'] !== ['delivered'=>1,'failed'=>1,'failed_permanent'=>1]
            || $summary['rows'][0]['failure'] !== '' || $summary['rows'][0]['code'] !== '131047'
            || array_column($summary['issues'], 'failure') !== ['Outside','Quota']
            || $summary['rows'][1]['current'] !== 'delivered' || $summary['rows'][1]['status'] !== 'failed'
            || $summary['rows'][2]['current'] !== 'blocked'
            || \App\Services\PlatformWhatsAppActivity::summarize([])['counts'] !== []) {
            throw new RuntimeException('Attempt and parent evidence mixed');
        }
        ob_start();
        (new FixtureView())->render($result['rows']);
        $html = ob_get_clean();
        if (str_contains($html,'private_') || !str_contains($html,'WA-41')
            || substr_count($html,$strings['woVerifyReason']) !== 4) throw new RuntimeException('Rendered diagnostic');
        if (($argv[1] ?? '') === $locale) {
            $dir = $locale === 'ar' ? 'rtl' : 'ltr';
            echo "<!doctype html><html lang='$locale' dir='$dir'><meta charset='utf-8'><link rel='stylesheet' href='https://fixture.invalid/assets/css/studio.css'>", $html;
            exit;
        }
    }
    echo "WhatsApp event console passed\n";
}
