<?php
// CLI-only synthetic presenter: real shared views/assets; no app or DB bootstrap.
if(PHP_SAPI!=='cli')exit(2);
define('APPPATH',dirname(__DIR__,3).'/app/');
require_once APPPATH.'Libraries/StudioContext.php';
require_once APPPATH.'Helpers/navigation_helper.php';
$locale=($argv[1]??'en')==='ar'?'ar':'en';
$reviewMode=$argv[2]??'payouts';
if(!in_array($reviewMode,['payouts','payables','expense','expense-pending'],true))exit(2);
$retry = $reviewMode === 'expense-pending' ? [
    'draft' => ['payment_status'=>'pending', 'payment_method'=>'bank_transfer'],
    'errors' => ['amount_original'=>'Synthetic validation error'],
] : null;
$translations=[];
foreach(['Finance','Studio','UI','Provider','ActivityLog'] as $group)$translations[$group]=require APPPATH.'Language/'.$locale.'/'.$group.'.php';
function helper($name) {}
function esc($value,$context=null){return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function lang($key,$args=[]){[$group,$name]=explode('.',$key,2);$value=$GLOBALS['translations'][$group][$name]??$key;foreach($args as $k=>$v)$value=str_replace('{'.$k.'}',(string)$v,$value);return $value;}
function base_url($path=''){return 'http://127.0.0.1:57526/'.ltrim($path,'/');}
function site_url($path=""){return base_url($path);}
function asset_version($path){return 'synthetic-review';}
function workflow_context_url($path,$return=null){return base_url($path);}
function workflow_cancel($path,$return=null){return base_url($path);}
function old($key,$fallback=''){return $fallback;}
function session($key=null){return null;}
function formatCurrency($amount){return 'ILS '.number_format((float)$amount,2);}
function has_permission($module,$action){return true;}
function csrf_field(){return '<input type="hidden" name="csrf_test_name" value="synthetic">';}
function csrf_hash(){return 'synthetic';}
function csrf_token(){return 'csrf_test_name';}
function csrf_header(){return 'X-CSRF-TOKEN';}
class FinanceReviewView {
    private array $data=[];
    public function getData(){return $this->data;}
    public function extend($layout){return '';}
    private string $sectionName='';
    public function section($name){$this->sectionName=$name;ob_start();return '';}
    public function endSection(){$content=ob_get_clean();if($this->sectionName==='scripts'){$GLOBALS['reviewScripts']=($GLOBALS['reviewScripts']??'').$content;return '';}return $content;}
    public function render($path,$data){$this->data=$data;extract($data);ob_start();include APPPATH.'Views/'.$path.'.php';return ob_get_clean();}
}
function view($path,$data=[]){return (new FinanceReviewView())->render($path,$data);}
function service($name){return new class {public function getGet($k=null){return null;} public function getUri(){return new class {public function getPath(){return 'finance/'.($GLOBALS['reviewMode']??'payouts');}};}};}
require APPPATH.'Services/ProviderCurrencySummary.php';
require APPPATH.'Services/FinanceWebMoney.php';
$stats=\App\Services\ProviderCurrencySummary::summarize([
 ['id'=>1,'finance_id'=>101,'currency'=>'ILS','gross_amount'=>1000,'provider_share_amount'=>400,'provider_paid_amount'=>0,'provider_balance_due'=>400,'status'=>'unpaid'],
 ['id'=>2,'finance_id'=>102,'currency'=>'USD','gross_amount'=>500,'provider_share_amount'=>250,'provider_paid_amount'=>100,'provider_balance_due'=>150,'status'=>'partial']
]);
function config($name) { return (object)['enabled' => false, 'cookieName' => 'csrf_cookie_name', 'headerName' => 'X-CSRF-TOKEN', 'tokenName' => 'csrf_test_name']; }
function settings() {
    return new class {
        public function get($key, $default = null) {
            return ['currency' => 'ILS', 'timezone' => 'Asia/Hebron'][$key] ?? $default;
        }
    };
}
?><!doctype html><html lang="<?= $locale ?>" dir="<?= $locale==='ar'?'rtl':'ltr' ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="studio-context" content="<?= esc(\App\Libraries\StudioContext::marker(), 'attr') ?>"><meta name="csrf-name" content="csrf_test_name"><meta name="csrf-token" content="synthetic"><meta name="csrf-header" content="X-CSRF-TOKEN"><?php
$styles = ['studio','studio-theme','studio-workspace','studio-scale'];
// The list views already emit their form and money styles.
if (str_starts_with($reviewMode, 'expense')) {
    array_push($styles, 'studio-forms', 'studio-money', 'studio-finance-entry');
}
foreach ($styles as $css): ?><link rel="stylesheet" href="/assets/css/<?= $css ?>.css"><?php endforeach; ?></head><body class="studio"><main style="padding:24px"><?= $reviewMode==='payables'?view('finance/payables',['rows'=>[
 ['id'=>901,'transaction_id'=>'SAL-SYN','expense_category'=>'salaries','counterparty_name'=>'Synthetic staff','total_amount'=>1000,'balance_due'=>600,'amount_paid'=>400,'payment_status'=>'partial','transaction_date'=>'2026-11-06'],
 ['id'=>902,'transaction_id'=>'RENT-SYN','expense_category'=>'rent','counterparty_name'=>'Synthetic landlord','total_amount'=>500,'balance_due'=>500,'amount_paid'=>0,'payment_status'=>'pending','transaction_date'=>'2026-11-06'],
 ['id'=>903,'transaction_id'=>'OTHER-SYN','expense_category'=>'legacy <b>category</b>','counterparty_name'=>'Synthetic legacy payee','total_amount'=>10,'balance_due'=>10,'amount_paid'=>0,'payment_status'=>'pending','transaction_date'=>'2026-11-06'],
 ]]):(str_starts_with($reviewMode,'expense')?view('finance/partials/studio_transaction_form',['financeRetry'=>$retry,'studioExpense'=>true,'studioInDialog'=>true,'base_currency'=>'ILS','expense_category_options'=>['salaries'=>$translations['Finance']['expenseCategory.salaries']??'Salaries','rent'=>'Rent'],'supplier_directory'=>[['id'=>1,'name'=>'Synthetic Vendor']],'currency_options'=>['ILS'],'liquidity_account_options'=>['safe_cash'=>'Safe Cash','bank'=>'Bank']]):view('finance/payouts',['stats'=>$stats,'canEditTeamFinance'=>true])) ?><?= view('components/studio_settlement_assets') ?></main><script src="/assets/js/studio.js" defer></script><script src="/assets/js/studio-loading.js" defer></script><script src="/assets/js/studio-grid.js" defer></script><?php if(str_starts_with($reviewMode,'expense')): ?><script src="/assets/js/finance-calc.js" defer></script><script src="/assets/js/studio-finance-entry.js" defer></script><?php endif; ?><?= $GLOBALS['reviewScripts']??'' ?></body></html>
