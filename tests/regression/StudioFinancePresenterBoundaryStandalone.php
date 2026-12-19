<?php
declare(strict_types=1);
$root=dirname(__DIR__,2);chdir($root);
$before=shell_exec('git show cde62b838f25abd9c1d09e253e3c14dda547c51e:app/Controllers/Finance.php');
if(!is_string($before)||$before==='')throw new RuntimeException('Pinned finance baseline unavailable');
function methods(string $source):array{
 $tokens=PhpToken::tokenize(str_replace("\r\n","\n",$source));$result=[];
 for($i=0,$n=count($tokens);$i<$n;$i++){
  if($tokens[$i]->id!==T_FUNCTION)continue;
  $start=$i;$name=null;
  while(++$i<$n&&$tokens[$i]->text!=='{')if($name===null&&$tokens[$i]->id===T_STRING)$name=$tokens[$i]->text;
  if($name===null)throw new RuntimeException('Unexpected anonymous controller method');
  $depth=1;
  while(++$i<$n&&$depth>0){$t=$tokens[$i];if($t->text==='{'||in_array($t->id,[T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES],true))$depth++;elseif($t->text==='}')$depth--;}
  $result[$name]=hash('sha256',implode('',array_map(static fn($t)=>$t->text,array_slice($tokens,$start,$i-$start))));
 }
 return $result;
}
// Evaluate the original transaction-only change at its actual review endpoint.
$settlement = shell_exec('git show c5e0a5a625f397681779081477da55ae0ef6790b:app/Controllers/Finance.php');
if (!is_string($settlement) || $settlement === '') {
    throw new RuntimeException('Settlement review endpoint unavailable');
}
$a=methods($before);$b=methods($settlement);
// Owner review5701870044 now authorizes transaction-envelope corrections.
// Preserve the monetary calculators and every unrelated controller method exactly.
$added=array_values(array_diff(array_keys($b),array_keys($a)));sort($added);
$expected=['settlementRequests','settlementInput','claimSettlement','replaySettlement','settlementConflict','settlementContext'];sort($expected);
if($added!==$expected||array_diff(array_keys($a),array_keys($b)))throw new RuntimeException('Unexpected controller method inventory');
$allowed=['update','updateExpense','addProviderPayoutPayment','markProviderPayoutPaid','markAsPaid','addInvoicePayment','refundInvoicePayment','voidInvoicePayment','closeInvoiceBalance','bulkMarkAsPaid'];$checked=0;
foreach($a as$name=>$hash){if(in_array($name,$allowed,true))continue;if($b[$name]!==$hash)throw new RuntimeException('Protected financial method changed: '.$name);$checked++;}
if ($checked !== 72) {
    throw new RuntimeException('Incomplete historical presenter comparison');
}

// The successor includes new settlement arithmetic, extracted aging reads,
// payout recovery and streamed exports. Pin the complete pre-CSV source,
// then verify the released CSV edits and the complete controller after date validation.
$successor = shell_exec('git show cb55959c261c6f7cfdd0a4ff2d50c7d36fdd083d:app/Controllers/Finance.php');
if (!is_string($successor) || sha1("blob " . strlen($successor) . "\0" . $successor) !== '17f1134cd6d2e49f7c7a4db2631684bb27f8eb21') {
    throw new RuntimeException('Finance successor source unavailable or changed');
}
$c = methods($successor);
$removed = array_diff_key($b, $c);
$introduced = array_diff_key($c, $b);
$changed = array_diff_assoc(array_intersect_key($b, $c), $c);
require __DIR__ . '/FinanceCsvBoundaryStandalone.php';
echo json_encode([
    'historical_protected_methods' => $checked,
    'settlement_to_pre_csv' => [
        'removed' => array_keys($removed),
        'added' => array_keys($introduced),
        'changed' => array_keys($changed),
    ],
    'scope' => 'Source identity only. Monetary behavior requires independent tests.',
], JSON_THROW_ON_ERROR), PHP_EOL;
