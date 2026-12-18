<?php
// Offline controller and view probe. No framework bootstrap, connections or credentials.
namespace CodeIgniter\HTTP {
    class Response {
        public int $status = 200;
        public array $body;
        public function setStatusCode($status) { $this->status = $status; return $this; }
        public function setJSON($body) { $this->body = $body; return $this; }
    }
}
namespace App\Models {
    class SupplierModel {
        private function result($value) {
            if ($GLOBALS['fail']) throw new \RuntimeException('private diagnostic');
            return $value;
        }
        public function getDirectoryDataByClinic() { return $this->result([]); }
        public function getDirectoryStatsByClinic() { return $this->result(['total'=>0,'active'=>0]); }
    }
    class ProviderPayoutModel {}
}
namespace App\Controllers {
    class BaseController {
        public $request, $response;
        public function getPost($key) { return null; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(1);
    $app = dirname(__DIR__, 3) . '/app';
    require $app . '/Controllers/Providers.php';
    function has_permission($module, $action) { return $GLOBALS['allowed'] && $module === 'inventory'; }
    function session() { return new class { public function get($key) { return 7; } }; }
    function log_message($level, $message) { check(in_array($message,['PROVIDER_LIST_FAILED','PROVIDER_STATS_FAILED'],true)); }
    function lang($key, $args = []) { return $GLOBALS['labels'][substr($key,7)] ?? $key; }
    function base_url($path) { return '/' . $path; }
    function check($ok) { if (!$ok) throw new RuntimeException('Provider contract failed'); }
    $controller = new App\Controllers\Providers();
    $controller->request = $controller;
    foreach (['en','ar'] as $locale) {
        $labels = require "$app/Language/$locale/Studio.php";
        foreach (['getData'=>'listFailed','getStatistics'=>'partnerStatsFailed'] as $method=>$key) {
            foreach ([[false,false,403],[true,true,500],[true,false,200]] as [$allowed,$fail,$status]) {
                $controller->response = new CodeIgniter\HTTP\Response();
                $response = $controller->$method();
                check($response->status === $status);
                if ($fail) check($response->body === ['success'=>false,'error'=>$labels[$key]]);
                if ($status === 200) check($method === 'getData' ? $response->body['data'] === []
                    && $response->body['recordsFiltered'] === 0 : $response->body['total_combined'] === 0);
            }
        }
        foreach (['partners','ledger','payables','payouts'] as $moneyMode) {
            $reviewScope = 'scope';
            ob_start();
            require "$app/Views/components/studio_money_config.php";
            preg_match('~<script[^>]*>(.*?)</script>~s', ob_get_clean(), $match);
            $configs[$locale][$moneyMode] = json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
        }
    }
    echo json_encode($configs,JSON_THROW_ON_ERROR);
}
