<?php
declare(strict_types=1);
// Reviewer-owned actual-service SQL harness. Run only through the guarded private M1 bootstrap.
if (PHP_SAPI !== 'cli') exit(2);
$bootstrap=($argv[1]??'')==='--bootstrap'?($argv[2]??''):'';
if($bootstrap==='')throw new RuntimeException('Explicit --bootstrap /canonical/private/bootstrap.php is required');
$privateExpected='/home/u556956644/.denta-stage-20261017';
if(!str_starts_with($bootstrap,$privateExpected.'/')||realpath($bootstrap)!==$bootstrap||is_link($bootstrap))throw new RuntimeException('Canonical private bootstrap required');
require $bootstrap;
if($private!==$privateExpected||realpath(HOMEPATH)!==$privateExpected.'/m1-20261020-base8499042'||$db->database!=='u556956644_dentstage1017'||$db->username!=='u556956644_dstage1017'||$db->hostname!=='127.0.0.1'||(int)$db->port!==3306||$db->getPrefix()!==''||(int)$db->transDepth!==0||!$db->transStatus())throw new RuntimeException('Private M1 synthetic connection rejected');
$identity=$db->query('SELECT guid,domain,synthetic_only FROM _denta_stage_identity WHERE id=1')->getRowArray();
if(($identity['guid']??'')!=='b60809432ec1d915b0b975aef8484e43'||($identity['domain']??'')!=='dentastaging.palsync.net'||(int)($identity['synthetic_only']??0)!==1)throw new RuntimeException('Synthetic identity rejected');
$db->query('SET SESSION innodb_lock_wait_timeout=5');
helper(['url','form']);
App\Libraries\ApiRuntimeContext::clear();session()->set(['user_id'=>1,'active_clinic_id'=>1,'global_mode'=>false]);
if((int)settings()->get('finance_auto_post_inventory_cogs',1)!==1)throw new RuntimeException('Existing synthetic automatic COGS must be ON; no settings changes permitted');

// Actual controller methods and shared model path, synthetic inventory owned by this run only.
// This is not a claim about HTTP filters: route authorization is unchanged and reviewed separately.
function callStockController(string $action,int $id,array $data,bool $post=false):array{
 $delete = $action === 'delete';
 $config=config('App');$request=new CodeIgniter\HTTP\IncomingRequest($config,new CodeIgniter\HTTP\SiteURI($config,'inventory/'.$id),($post || $delete)?null:json_encode($data,JSON_THROW_ON_ERROR),new CodeIgniter\HTTP\UserAgent());
 $request=$request->withMethod($delete ? 'DELETE' : 'POST');$request->setHeader('Accept','application/json');$request->setHeader('Content-Type',$post?'application/x-www-form-urlencoded':'application/json');
 if ($delete) {
  $request->setGlobal('post', []);
  $request->setHeader('X-Record-Revision', $data['record_revision']);
 }
 if($post){session()->remove(['error','errors','success']);$request->setGlobal('post',$data);$request->setGlobal('request',$data);$_POST=$data;$_REQUEST=$data;service('validation')->reset();}
 Config\Services::injectMock('request',$request);$response=new CodeIgniter\HTTP\Response($config);$controller=new App\Controllers\Inventory();$controller->initController($request,$response,service('logger'));$r=$controller->$action($id);
 if ($post) {
  parse_str((string) parse_url($r->getHeaderLine('Location'), PHP_URL_QUERY), $query);
  $retry = App\Libraries\FormRetry::take(session(), "inventory/$id/edit", $query['retry'] ?? null, false);
  return ['status'=>$r->getStatusCode(), 'success'=>session()->getFlashdata('success'), 'retry'=>$retry];
 }
 return json_decode($r->getBody(),true,512,JSON_THROW_ON_ERROR);
}
function reviewedStockForm($db, int $id): array
{
 $clinic = (int) session()->get('active_clinic_id');
 $item = (new App\Models\InventoryModel($db))->forReview($clinic, $id);
 if (!$item) throw new RuntimeException('Missing reviewed stock item');
 $links = (new App\Models\InventorySupplierLinkModel($db))->getByInventory($clinic, $id);
 $revision = App\Services\InventoryItemReview::revision($item, $links);
 $fields = array_intersect_key($item, array_flip(['item_name','category','quantity','min_quantity','unit_price',
  'unit','description','location','supplier','purchase_date','expiry_date','notes','status']));
 return ['record_revision'=>$revision, 'supplier_id'=>$item['supplier_id'] ?? ''] + $fields;
}
function stockState($db,int $id):array{$out=['item'=>$db->table('inventory')->where('id',$id)->get()->getRowArray()];foreach(['inventory_stock_movements','inventory_batches']as$t)$out[$t]=$db->table($t)->where('inventory_id',$id)->orderBy('id')->get()->getResultArray();return $out;}
$run='M1ADJ_'.bin2hex(random_bytes(6));$checks=[];$ids=[];
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);$checks[]=$label;};
try{
 foreach([1,2]as$clinic){$db->table('inventory')->insert(['clinic_id'=>$clinic,'item_name'=>$run.' clinic'.$clinic,'category'=>'consumables','quantity'=>5,'min_quantity'=>0,'unit_price'=>'2.75','unit'=>'pieces','status'=>'active','created_by'=>1,'notes'=>$run]);$ids[]=(int)$db->insertID();}
 [$id,$foreign]=$ids;
 $review = ['record_revision'=>reviewedStockForm($db, $id)['record_revision']];
 $r = callStockController('adjust', $id, ['adjustment'=>2,'type'=>'subtract','reason'=>$run] + $review);
 $state = stockState($db, $id);
 $m = $state['inventory_stock_movements'];
 $check(($r['success']??false) && (int)$state['item']['quantity']===3 && count($m)===1
  && (int)$m[0]['quantity_before']===5 && (int)$m[0]['quantity_after']===3,
  'Actual adjust controller serializes delta and reconciles exact movement');
 $review = ['record_revision'=>reviewedStockForm($db, $id)['record_revision']];
 foreach ([['adjustment'=>'1.5','type'=>'add'],['adjustment'=>1,'type'=>'unknown'],['adjustment'=>4,'type'=>'subtract']] as $bad) {
  $r = callStockController('adjust', $id, $bad + $review);
  $check($r['success']===false && $r['review_required']===false && stockState($db,$id)===$state,
   'Malformed or unavailable adjustment fails without stock/movement mutation');
 }
 $r = callStockController('receiveStock', $id, ['quantity'=>2,'unit_cost'=>'3.25','reason'=>$run,'lot_number'=>$run,
  'batch_expiry_date'=>date('Y-m-d',strtotime('+1 year')),'batch_currency'=>'ILS'] + $review);
 $state = stockState($db, $id);
 $b = $state['inventory_batches'];
 $m = $state['inventory_stock_movements'];
 $check(($r['success']??false) && (int)$state['item']['quantity']===5 && (float)$state['item']['unit_price']===3.25
  && count($b)===1 && count($m)===2 && (int)$m[1]['batch_id']===(int)$b[0]['id'] && (int)$b[0]['source_movement_id']===(int)$m[1]['id'],
  'Actual receipt commits current stock/cost, batch and reciprocal movement link together');
 $stale = reviewedStockForm($db, $id);
 $stale['expected_quantity'] = $stale['quantity'];
 $review = ['record_revision'=>$stale['record_revision']];
 $r = callStockController('receiveStock', $id, ['quantity'=>1,'unit_cost'=>'9.99','lot_number'=>str_repeat('x',101)] + $review);
 $check($r['success']===false && $r['review_required']===false && stockState($db,$id)===$state,
  'Actual batch validation failure cannot leave stock/cost or movement partially committed');
 // Submit the local review to a foreign ID. The clinic lookup must reject it before comparing revisions.
 $before = stockState($db, $foreign);
 foreach (['adjust'=>['adjustment'=>1,'type'=>'add'], 'receiveStock'=>['quantity'=>1]] as $action=>$input) {
  $r = callStockController($action, $foreign, $input + $review);
  $check($r['success']===false && $r['message']===lang('Inventory.stockItemMissing')
   && stockState($db,$foreign)===$before && stockState($db,$id)===$state,
   "Controller $action cannot mutate foreign-clinic inventory");
 }
 $before=stockState($db,$id);$check((new App\Models\InventoryModel())->adjustQuantity($id,1,'add')!==false,'Legacy public model adjustment delegates protected stock mutation');$after=stockState($db,$id);$check((int)$after['item']['quantity']===(int)$before['item']['quantity']+1&&count($after['inventory_stock_movements'])===count($before['inventory_stock_movements'])+1,'Legacy model adjustment includes movement history rather than an unlocked bypass');
 // Keep the original review across the model adjustment, even though quantity has changed.
 $r = callStockController('update', $id, $stale, true);
 $check(stockState($db,$id)===$after && ($r['retry']['reviewMessage']??null)==='Inventory.itemChanged'
  && $r['retry']['draft']===[], 'Stale metadata edit cannot restore the prior quantity or carry a stale draft');
 $data = reviewedStockForm($db, $id);
 $r = callStockController('update', $id, ['expected_quantity'=>$stale['quantity']] + $data, true);
 $check(($r['retry']['error']??null)===lang('Inventory.stockChangedRefresh') && stockState($db,$id)===$after,
  'A current review still rejects an outdated expected quantity');
 $data['description'] = $run.' legitimate metadata';
 $r = callStockController('update', $id, $data, true);
 $state = stockState($db, $id);
 $check(!empty($r['success']) && $r['retry']===null && (int)$state['item']['quantity']===(int)$after['item']['quantity']
  && $state['item']['description']===$data['description'], 'Reviewed metadata edit without expected quantity preserves stock');
 $data = reviewedStockForm($db, $id);
 $data['expected_quantity'] = $data['quantity'];
 $data['quantity'] = (int)$data['quantity']+1;
 $r = callStockController('update', $id, $data, true);
 $after = stockState($db, $id);
 $check(!empty($r['success']) && (int)$after['item']['quantity']===(int)$state['item']['quantity']+1
  && count($after['inventory_stock_movements'])===count($state['inventory_stock_movements'])+1,
  'Current edit token permits established quantity correction and records movement');
 $data = reviewedStockForm($db, $id);
 $data['quantity'] = (int)$data['quantity']+1;
 $r = callStockController('update', $id, $data, true);
 $check(($r['retry']['error']??null)===lang('Inventory.stockChangedRefresh') && stockState($db,$id)===$after,
  'Quantity correction without expected quantity cannot overwrite current stock');
 $r = callStockController('delete', $id, ['record_revision'=>App\Services\InventoryItemReview::deletion($after['item'])]);
 $check($r['success']===false && $r['message']===lang('Inventory.deleteHasStock') && stockState($db,$id)===$after,
  'Used stock item cannot lose movement/batch history through delete');
 $check((int)$db->transDepth===0&&$db->transStatus(),'Controller/model connection finishes healthy with no transaction leak');
 echo json_encode(['status'=>'PASS','run'=>$run,'checks'=>$checks,'retained_owned_inventory_ids'=>$ids,'limits'=>'Actual controller method/body/model SQL checks, not HTTP filter or browser workflow certification. No lot allocation policy assumed.'],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";
}catch(Throwable$e){if((int)$db->transDepth>0)$db->transRollback();echo json_encode(['status'=>'FAIL','run'=>$run,'error'=>$e->getMessage(),'checks'=>$checks,'retained_owned_inventory_ids'=>$ids],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),"\n";exit(1);}finally{App\Libraries\ApiRuntimeContext::clear();}
