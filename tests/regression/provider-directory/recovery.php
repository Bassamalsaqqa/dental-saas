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
namespace App\Services {
    class PermissionService {
        public function maySeeTeamEarnings(int $actor, string $action = 'view'): bool {
            check($actor === 19 && $action === 'view' && has_permission('finance', 'view'));
            return $GLOBALS['teamAllowed'];
        }
    }
}
namespace App\Models {
    class SupplierModel {
        private function result($value) {
            if ($GLOBALS['fail']) throw new \RuntimeException('private diagnostic');
            return $value;
        }
        public function getDirectoryDataByClinic($clinic, $search, $finance) {
            check($clinic === 7 && has_permission('inventory', 'view'));
            check($finance === (has_permission('finance', 'view') && $GLOBALS['teamAllowed']));
            $extra = $finance ? ['bill_count'=>2, 'open_balance'=>null] : [];
            return $this->result($GLOBALS['populated'] ? [['id'=>1,'name'=>'Stock','item_count'=>1] + $extra] : []);
        }
        public function getDirectoryStatsByClinic($clinic) {
            check($clinic === 7 && has_permission('inventory', 'view'));
            $count = (int)$GLOBALS['populated'];
            return $this->result(['total'=>$count,'active'=>$count]);
        }
    }
    class TenantAwareModel {}
    class UserModel {
        public function join($table, $condition) {
            check(has_permission('users','view') && $table === 'clinic_users' && $condition === 'clinic_users.user_id = users.id');
            return $this;
        }
        public function where($column, $clinic) {
            check($column === 'clinic_users.clinic_id' && $clinic === 7);
            return $this;
        }
        public function whereIn($column, $ids) {
            check($column === 'users.id' && $ids === [1, 2]);
            return $this;
        }
        public function findColumn($column) {
            check($column === 'user_id');
            return [1]; // Staff 2 has historical shares but no membership in clinic 7.
        }
    }
}
namespace App\Controllers {
    class BaseController {
        public $request, $response;
        public function getPost($key) { return $GLOBALS['input'][$key] ?? null; }
    }
}
namespace {
    if (PHP_SAPI !== 'cli') exit(1);
    $app = dirname(__DIR__, 3) . '/app';
    require $app . '/Controllers/Providers.php';
    require $app . '/Services/ProviderCurrencySummary.php';
    require $app . '/Libraries/PersonNameSearch.php';
    require $app . '/Models/ProviderPayoutModel.php';
    function has_permission($module, $action) {
        return $GLOBALS['allowed'] && $action === 'view' && in_array($module, $GLOBALS['modules'], true);
    }
    function session($key = null) {
        if ($key === 'user_id') return 19;
        check($key === null);
        return new class { public function get($key) { check($key === 'active_clinic_id'); return 7; } };
    }
    function log_message($level, $message) { check(in_array($message,['PROVIDER_LIST_FAILED','PROVIDER_STATS_FAILED'],true)); }
    function lang($key, $args = []) {
        [$group,$name] = explode('.', $key, 2);
        $value = $GLOBALS['strings'][$group][$name] ?? $key;
        foreach ($args as $field=>$arg) $value = str_replace('{'.$field.'}', (string)$arg, $value);
        return $value;
    }
    function view($name, $data) { check($name === 'components/clinical_print'); return ''; }
    function base_url($path) { return '/' . $path; }
    function check($ok) {
        if (!$ok) throw new RuntimeException('Provider contract failed at '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
    }
    function testDirectoryVisibility() {
        global $modules, $populated, $input, $teamAllowed;
        $directory = new class extends App\Controllers\Providers {
            public function __construct() {
                $this->request = $this;
                $this->supplierModel = new App\Models\SupplierModel();
                $this->providerPayoutModel = new class extends App\Models\ProviderPayoutModel {
                    public function getDirectoryAllocationGroups(int $clinicId): array {
                        check($clinicId === 7 && has_permission('finance','view') && $GLOBALS['teamAllowed']);
                        if (!$GLOBALS['populated']) return [];
                        $base = ['provider_type'=>'user','first_name'=>'','last_name'=>'','phone'=>'','email'=>'',
                            'created_at'=>'2026-01-01','currency'=>'ILS','provider_balance_due'=>12];
                        $local = ['provider_user_id'=>1,'provider_name_snapshot'=>'A'];
                        return [
                            'user:1'=>[$local + ['finance_id'=>1] + $base,
                                $local + ['finance_id'=>2,'currency'=>'USD','provider_balance_due'=>4] + $base],
                            'user:2'=>[['provider_user_id'=>2,'provider_name_snapshot'=>'B','currency'=>null,'finance_id'=>3] + $base],
                            'guest:c'=>[['provider_type'=>'guest','provider_name_snapshot'=>'C','provider_user_id'=>1,
                                'phone'=>'hidden','first_name'=>'hidden','finance_id'=>4,'status'=>'void'] + $base],
                        ];
                    }
                    public function getDirectoryProviderStats(int $clinicId): array {
                        $groups = $this->getDirectoryAllocationGroups($clinicId);
                        return App\Services\ProviderCurrencySummary::summarize(array_merge(...array_values($groups)))
                            + ['total'=>count($groups)];
                    }
                };
            }
            public function read($action, $params = [], $status = 200) {
                $GLOBALS['input'] = $params;
                $this->response = new CodeIgniter\HTTP\Response();
                $result = $this->$action();
                check($result->status === $status);
                return $result->body;
            }
        };
        $populated = true;
        $modules = ['finance'];
        $teamAllowed = false;
        $directory->read('getData', [], 403);
        $directory->read('getStatistics', [], 403);
        foreach ([
            [['inventory'], true], [['finance'], true], [['finance','users'], true],
            [['inventory','finance','users'], false], [['inventory','finance','users'], true],
        ] as [$modules, $teamAllowed]) {
            $stock = in_array('inventory',$modules,true);
            $money = in_array('finance',$modules,true) && $teamAllowed;
            $profiles = in_array('users',$modules,true);
            $count = (int)$stock + (int)$money * 3;
            $stats = $directory->read('getStatistics');
            $page = $directory->read('getData');
            check($stats['total_combined'] === $count && $page['recordsTotal'] === $count
                && $page['recordsFiltered'] === $count && count($page['data']) === $count);
            $suppliers = $directory->read('getData', ['type'=>'supplier']);
            $providers = $directory->read('getData', ['type'=>'clinical_provider']);
            check($suppliers['recordsTotal'] === (int)$stock && $providers['recordsTotal'] === (int)$money * 3);
            if ($stock) {
                $row = $suppliers['data'][0];
                check($row['activity_count'] === ($money ? 3 : 1) && $row['outstanding'] === null);
                check($row['outstanding_label'] === ($money ? lang('Finance.historicalBalanceUnavailable') : '—'));
            }
            if (!$money) {
                check($stats['currency_buckets'] === [] && $stats['outstanding_label'] === '');
                continue;
            }
            [$local, $former, $guest] = $providers['data'];
            check($local['link'] === ($profiles ? '/users/1' : null) && $local['show_link'] === $profiles);
            check($local['activity_count'] === 2 && $local['outstanding'] === null
                && $local['outstanding_label'] === '12.00 ILS / 4.00 USD');
            check(!$former['show_link'] && $former['link'] === null && $former['name'] === 'B'
                && $former['outstanding_label'] === '12.00 '.lang('Finance.providerCurrencyUnknown'));
            check($guest['id'] === 0 && $guest['name'] === 'C' && $guest['contact'] === ''
                && $guest['link'] === '/finance/payouts' && $guest['status'] === 'settled');
            check(array_keys($stats['currency_buckets']) === ['ILS','UNKNOWN','USD'] && $stats['outstanding_balance'] === null);
            check($directory->read('getData', ['type'=>'clinical_provider','search'=>['value'=>'hidden']])['recordsFiltered'] === 0);
        }
        $directory->read('getData', ['type'=>['supplier']], 422);
        $populated = false;
        check($directory->read('getStatistics')['outstanding_label'] === lang('Provider.noPayouts'));
        $modules = ['inventory'];
        $input = [];
    }
    $modules = ['inventory'];
    $populated = false;
    $controller = new App\Controllers\Providers();
    $controller->request = $controller;
    foreach (['en','ar'] as $locale) {
        foreach (['Studio','Finance','Provider','Inventory','ActivityLog'] as $group) $strings[$group] = require "$app/Language/$locale/$group.php";
        $labels = $strings['Studio'];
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
        testDirectoryVisibility();
        foreach (['partners','ledger','payables','payouts'] as $moneyMode) {
            $teamEarnings = $moneyMode === 'ledger';
            $modules = $teamEarnings ? ['finance'] : ['inventory'];
            $reviewScope = 'scope';
            ob_start();
            require "$app/Views/components/studio_money_config.php";
            preg_match('~<script[^>]*>(.*?)</script>~s', ob_get_clean(), $match);
            $configs[$locale][$moneyMode] = json_decode($match[1],true,512,JSON_THROW_ON_ERROR);
        }
    }
    echo json_encode($configs,JSON_THROW_ON_ERROR);
}
