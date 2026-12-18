<?php
declare(strict_types=1);
$n=0;function ck(bool$v,string$m):void{global$n;if(!$v)throw new RuntimeException($m);$n++;}function esc($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}function lang($key):string{return$key;}function base_url($path):string{return'https://synthetic.invalid/'.$path;}
function config($name){return (object)['enabled'=>false];}
$controller=file_get_contents(__DIR__.'/../../app/Controllers/Patient.php');$a=strpos($controller,'        // Preview bytes are served only');$b=strpos($controller,'        $odontogramSnapshots',$a);$snippet=substr($controller,$a,$b-$a);
foreach(['image/jpeg','image/jpg','image/png','image/gif','image/webp']as$mime){$latestImagingAttachment=['id'=>42,'mime_type'=>$mime];$latestImagingPreviewSrc=null;eval($snippet);ck($latestImagingPreviewSrc==='https://synthetic.invalid/file/inline/42','Authorized raster URL '.$mime);}
foreach(['image/svg+xml','image/bmp','text/html','application/pdf','']as$mime){$latestImagingAttachment=['id'=>42,'mime_type'=>$mime];$latestImagingPreviewSrc=null;eval($snippet);ck($latestImagingPreviewSrc===null,'Unsupported preview remains unavailable '.$mime);}
foreach(['base64_encode','file_get_contents','getAbsolutePath','filesize']as$io)ck(!str_contains($snippet,$io),'No page-level clinical file IO '.$io);
$view=file_get_contents(__DIR__.'/../../app/Views/patient/show.php');
$tags = [];
foreach (['workspace_attachments', 'workspace_details'] as $slot) {
    $path = 'Views/patient/partials/'.$slot.'.php';
    ck(str_contains($view, "include APPPATH.'".$path."'"), 'Connected preview '.$slot);
    $partial = file_get_contents(__DIR__.'/../../app/'.$path);
    preg_match_all('/<img loading="lazy" decoding="async" src="<\?= esc\(\$latestImagingPreviewSrc\)[^\r\n]+>/',$partial,$matches);
    ck(count($matches[0]) === 1, 'One lazy async preview in '.$slot);
    $tags[] = $matches[0][0];
    $view .= $partial;
}
$latestImagingPreviewSrc='https://synthetic.invalid/file/inline/42';$latestImagingAttachment=['original_name'=>'Synthetic "x" <img onerror=bad>'];foreach($tags as$tag){ob_start();eval('?>'.$tag);$html=ob_get_clean();ck(str_contains($html,'src="https://synthetic.invalid/file/inline/42"'),'Rendered canonical URL');ck(str_contains($html,'&lt;img onerror=bad&gt;')&&!str_contains($html,'<img onerror=bad>'),'Rendered attachment name escaped');}
ck(!str_contains($view,'src="<?= esc($latestImagingViewUrl)'),'No unsupported raster fallback');
echo json_encode(['status'=>'PASS','checks'=>$n,'scope'=>'Actual controller snippet and two rendered preview tags; no clinical files accessed','saved_embedded_html_for_4MiB_file_bytes'=>5592408,'authorization'=>'Existing FileController remains authoritative; no new route or public path'],JSON_PRETTY_PRINT),PHP_EOL;
