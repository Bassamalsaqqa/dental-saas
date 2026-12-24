<?php
/**
 * Manual frontend boundary/coverage gate. No application bootstrap, database or network.
 * php scripts/ci/frontend_rebuild_guard.php [--final] [--pr22|--pr33]
 */
declare(strict_types=1);
$root=dirname(__DIR__,2);
$failures=[];
$git=static function(array $args)use($root):array{
    $process=proc_open(array_merge(['git','-c','core.safecrlf=false'],$args),[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root,null,['bypass_shell'=>true]);
    if(!is_resource($process))throw new RuntimeException('Git could not start');
    fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return [proc_close($process),trim((string)$output),trim((string)$error)];
};
$lock=json_decode((string)file_get_contents($root.'/docs/UI_REBUILD_LOCK.json'),true,512,JSON_THROW_ON_ERROR);
$active=$lock['active_pr22_source_lock']??null;
$historical = in_array('--pr22', $argv, true);
$clinicDay = in_array('--pr33', $argv, true);
if (($historical && $clinicDay) || array_diff(array_slice($argv, 1), ['--pr22', '--pr33', '--final'])) {
    throw new InvalidArgumentException('Usage: frontend_rebuild_guard.php [--pr22|--pr33] [--final]');
}
$inventory = null;
$candidate = null;
if ($historical) {
    $base=$active['last_recorded_release_commit']??($lock['verified_remote_release']['commit']??'');
    if(!preg_match('/^[a-f0-9]{40}$/',$base))throw new RuntimeException('Invalid release pin');
    $protected=$active['protected_release_objects']??($lock['protected_baseline_git_objects']['objects']??[]);
    foreach($protected as $path=>$expected){
        [$code,$actual]=$git(['rev-parse',$base.':'.$path]);
        if($code!==0||$actual!==$expected)$failures[]='Protected release pin differs: '.$path;
    }
    if(!$protected)$failures[]='No protected source pins';
    [$code,$changed]=$git(array_merge(['diff','--name-only',$base,'--'],array_keys($protected)));
    if($code!==0)$failures[]='Protected source diff could not be read';
    $exceptions=$active['authorized_protected_deltas']??($lock['authorized_backend_exceptions']??[]);
    foreach($changed===''?[]:explode("\n",$changed) as $path){
        $exception=$exceptions[$path]??null;
        if(!$exception||empty($exception['authorization'])){
            $failures[]='Unauthorized protected source change: '.$path;continue;
        }
        [$baseCode,$baseBlob]=$git(['rev-parse',$base.':'.$path]);
        if($active&&($exception['baseline_git_blob']??null)===null){
            [$fileCode,$fileBlob]=$git(['hash-object','--',$path]);
            if($baseCode===0||$fileCode!==0||$fileBlob!==($exception['candidate_git_blob']??''))$failures[]='Exact authorized addition differs: '.$path;
            continue;
        }
        [$fileCode,$fileBlob]=$git(['hash-object','--',$path]);
        if($baseCode!==0||$fileCode!==0||$baseBlob!==($exception['baseline_git_blob']??'')||$fileBlob!==($exception[$active?'candidate_git_blob':'approved_git_blob']??'')){
            $failures[]='Exact authorized backend exception differs: '.$path;
        }
    }
    [$code,$newProtected]=$git(array_merge(['ls-files','--others','--exclude-standard','--'],array_keys($protected)));
    if($code!==0||$newProtected!=='')$failures[]='Untracked protected source: '.$newProtected;
    if($active){
        foreach($exceptions as $path=>$pin){
            [$code,$blob]=$git(['hash-object','--',$path]);
            if($code!==0||$blob!==($pin['candidate_git_blob']??''))$failures[]='Pinned authorized delta is missing or changed: '.$path;
        }
    }
} else {
    // Immutable Git snapshots. Never derive the expected source or inventory from HEAD.
    $base = $clinicDay ? 'd10afd1b2cef8c43ae1443edf703b31a16328044' : 'c2cd99065a58f6697001b4aace9f9a666c82e986';
    $candidate = $clinicDay ? 'a6fce016d2f89ef3acb83f2e4570307ee6044ab0' : 'aef70f34498b627146bb0f1a163abef66275cd9a';
    $fixed = [
        'system', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json',
        'LICENSE', 'THIRD_PARTY_NOTICES.md', 'public/assets/css/tailwind.css',
        'docs/UI_REBUILD_LOCK.json', 'docs/UI_REBUILD_COVERAGE.csv',
    ];
    $paths = array_merge($fixed, ['app', 'public/assets']);
    foreach ([[$base, $candidate], [$candidate, 'HEAD']] as [$from, $to]) {
        if ($git(['merge-base', '--is-ancestor', $from, $to])[0] !== 0) {
            $failures[] = "Missing release history or unrelated source: $from -> $to";
        }
    }
    // Separate comparisons catch a staged change even when the worktree cancels it out.
    $checks = [
        'Fixed release input changed' => ['diff', '--name-only', '--no-renames', $base, $candidate, '--', ...$fixed],
        'Committed source changed' => ['diff', '--name-only', '--no-renames', $candidate, 'HEAD', '--', ...$paths],
        'Staged source changed' => ['diff', '--cached', '--name-only', '--no-renames', $candidate, '--', ...$paths],
        'Working source changed' => ['diff', '--name-only', '--no-renames', $candidate, '--', ...$paths],
        'Untracked protected source' => ['ls-files', '--others', '--exclude-standard', '--', ...$paths],
    ];
    foreach ($checks as $reason => $command) {
        [$code, $list] = $git($command);
        if ($code !== 0) {
            $failures[] = "Could not check source: $reason";
        } elseif ($list !== '') {
            foreach (explode("\n", $list) as $path) {
                $failures[] = "$reason: $path";
            }
        }
    }
    [$code, $list] = $git(['ls-tree', '-r', '--name-only', $candidate, '--', 'app/Views']);
    if ($code !== 0 || $list === '') {
        throw new RuntimeException('Pinned view inventory unavailable. Fetch the release history.');
    }
    $inventory = array_fill_keys(explode("\n", $list), true);
}
$ledger = $historical ? 'docs/UI_REBUILD_COVERAGE.csv' : 'docs/UI_CLINIC_DAY_COVERAGE.csv';
if ($clinicDay) {
    // The prior ledger belongs to the release, even when the checkout has advanced.
    [$status, $prior] = $git(['show', "c2cd99065a58f6697001b4aace9f9a666c82e986:$ledger"]);
    $prior .= "\n";
    if ($status !== 0 || hash('sha256', $prior) !== '6e0f7cc8b279a7f775a2ac3721b208b0d0b346bfde6c194f12b6d13410b1a8e1') {
        throw new RuntimeException('Pinned PR 33 inventory unavailable or changed.');
    }
    $handle = fopen('php://memory', 'w+');
    fwrite($handle, $prior);
    rewind($handle);
} else {
    if (!$historical) {
        if (hash_file('sha256', "$root/$ledger") !== '879c895fca7e128a16603ffb9ab487f26a7464b280830fd204daf8444bcea6cc') {
            $failures[] = "Clinic day coverage differs: $ledger";
        }
        foreach (['HEAD' => ['diff', '--quiet', 'HEAD'], 'index' => ['diff', '--quiet']] as $stage => $command) {
            if ($git([...$command, '--', $ledger])[0] !== 0) {
                $failures[] = "Clinic day coverage differs from $stage: $ledger";
            }
        }
    }
    $handle = fopen("$root/$ledger", 'r');
}
$header = fgetcsv($handle, 0, ',', '"', '\\');
$rows = $statuses = $pending = [];
while (($line = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
    if (count($line) !== count($header)) {
        $failures[] = 'Malformed coverage row';
        continue;
    }
    $row = array_combine($header, $line);
    $path = $row['view_path'];
    if (isset($rows[$path])) {
        $failures[] = 'Duplicate coverage entry: '.$path;
    }
    if ($inventory !== null && !isset($inventory[$path])) {
        $failures[] = 'View outside pinned source: '.$path;
        continue;
    }
    $rows[$path] = $row;
    $state = $row['status'];
    $statuses[$state] = ($statuses[$state] ?? 0) + 1;
    if($state==='REMOVED_HISTORICAL_ADDITION'){
        if(file_exists($root.'/'.$path))$failures[]='Removed historical view is present: '.$path;
        continue;
    }
    if(!is_file($root.'/'.$path)){$failures[]='Tracked frontend view is missing: '.$path;continue;}
    if(!in_array($state,['OWNER_ACCEPTED_ANCHOR','IMPLEMENTED_VERIFIED','PRESERVE_EXPLICIT_EXCEPTION','VERIFIED_NONVISUAL_DEPENDENCY','VERIFIED_UNUSED'],true))$pending[]=$path;
    if(in_array($state,['OWNER_ACCEPTED_ANCHOR','IMPLEMENTED_VERIFIED','IMPLEMENTED_PENDING_ACCEPTANCE','VERIFIED_NONVISUAL_DEPENDENCY'],true)){
        $source=(string)file_get_contents($root.'/'.$path);
        if(preg_match('~assets/(?:css|js)/(?:v4-|warm-|tailwind(?:\\.css)?)~i',$source))$failures[]='Rejected visual asset import in converted view: '.$path;
        if(preg_match('~\$studioIcon\s*\(\s*[\x27\x22](?:arrow|chevron|down|logout)[\x27\x22]~',$source))$failures[]='Arrow icon call in converted view: '.$path;
        if(str_contains($source,"lang('V4."))$failures[]='Retired translation dependency: '.$path;
    }
}
fclose($handle);
if ($inventory !== null) {
    foreach (array_diff_key($inventory, $rows) as $path => $_) {
        $failures[] = 'Missing pinned coverage entry: '.$path;
    }
}
$views=0;
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Views',FilesystemIterator::SKIP_DOTS)) as $file){
    if(!$file->isFile())continue;$views++;
    $relative=str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
    if(!isset($rows[$relative]))$failures[]='Unregistered view: '.$relative;
}
$workflowDir=$root.'/.github/workflows';
if(is_dir($workflowDir)){
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workflowDir,FilesystemIterator::SKIP_DOTS)) as $file){
        if($file->isFile())$failures[]='GitHub Actions file present: '.$file->getFilename();
    }
}
$isFinal=in_array('--final',$argv,true);
if($isFinal){
    foreach($rows as $path=>$row){
        if(in_array($row['status'],['REMOVED_HISTORICAL_ADDITION','VERIFIED_NONVISUAL_DEPENDENCY','PRESERVE_EXPLICIT_EXCEPTION'],true))continue;
        if(!$row['acceptance_evidence']||str_contains($row['route_and_state_mapping'],'PENDING'))$failures[]='Missing final route/state evidence: '.$path;
    }
    if($pending)$failures[]='Frontend campaign has '.count($pending).' unfinished view entries';
}
ksort($statuses);
echo json_encode(['scope'=>$isFinal?'final_readiness':'source_boundaries_and_inventory','release'=>$base,'source_candidate'=>$candidate,'view_files_present'=>$views,'ledger_entries'=>count($rows),'statuses'=>$statuses,'unfinished_views'=>count($pending),'campaign_complete'=>!$pending&&!$failures,'failures'=>$failures],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($failures?1:0);
