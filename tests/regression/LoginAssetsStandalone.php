<?php
declare(strict_types=1);
$root=__DIR__.'/../../';$n=0;function ck(bool$v,string$m):void{global$n;if(!$v)throw new RuntimeException($m);$n++;}
$original=$root.'public/assets/images/login-background.jpg';ck(hash_file('sha256',$original)==='85f2b414988cffee716f43086a846425a5d18baf2b629b1a83c2dd4a8d4ef5ce','Original JPEG byte-for-byte preserved');
foreach([960=>[960,640],1920=>[1920,1280]]as$width=>$dimensions){$path=$root.'public/assets/images/login-background-'.$width.'.webp';$size=getimagesize($path);ck([$size[0],$size[1]]===$dimensions,'Derivative dimensions '.$width);ck($size['mime']==='image/webp','Derivative format '.$width);ck(filesize($path)<filesize($original)/20,'Derivative transfer reduction '.$width);}
$view = file_get_contents($root . 'app/Views/auth/login.php');
$layout = file_get_contents($root . 'app/Views/layouts/studio_access.php');
$password = file_get_contents($root . 'app/Views/components/studio_password_controls.php');
ck(str_contains($view, "extend('layouts/studio_access')"), 'Active login layout');
ck(str_contains($layout, "helper(['asset','form'])"), 'Asset helper loaded');
ck(str_contains($layout, "view('components/studio_password_controls')"), 'Password controls included');
$source = $view . $layout . $password;
ck(!str_contains($source, 'time()'), 'No per-request cache busting');
ck(!str_contains($source, 'login-background'), 'No legacy background downloads');
foreach (['css/studio-theme.css','css/studio-access.css','css/studio-scale.css','js/studio-access.js'] as $asset) {
    $consumer = str_ends_with($asset, '.js') ? $password : $layout;
    ck(str_contains($consumer, "base_url('assets/$asset') ?>?v=<?= esc(asset_version('assets/$asset')) ?>"), "Versioned $asset");
    ck(is_readable($root . 'public/assets/' . $asset), "Readable $asset");
}
echo json_encode(['status'=>'PASS','checks'=>$n,'original_bytes'=>filesize($original),'desktop_webp_bytes'=>filesize($root.'public/assets/images/login-background-1920.webp'),'mobile_webp_bytes'=>filesize($root.'public/assets/images/login-background-960.webp'),'source_preserved'=>true],JSON_PRETTY_PRINT),PHP_EOL;
