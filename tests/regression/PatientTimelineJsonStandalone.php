<?php
declare(strict_types=1);
// Timeline records are rendered once as HTML. They must not also appear in the script.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', __DIR__.'/../../app/');
require APPPATH.'Services/ChartEvidence.php';
require APPPATH.'Services/PrescriptionMedicines.php';
$v4Can = static fn($module, $action) => true;
require APPPATH.'Services/PatientWorkspaceTimelinePresenter.php';
function esc($value, $context = null) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function lang($key) { return $key; }
function formatDate($date) { return $date; }
function view($name, $data) { return ''; }
function session($key) { return null; }
$payload = '</script><img src=x onerror="window.timelineInjected=1"><script>window.timelineInjected=2</script>';
$item = array_fill_keys(['title','description','status_label','doctor'], $payload);
$item += ['type'=>'examination','date'=>'2026-12-18','id'=>1,'url'=>'examination/1?q='.$payload,
    'meta'=>[['text'=>'History'], ['text'=>$payload], ['text'=>'12.00 ILS'], ['text'=>'Extra fact']]];
$workspaceHistoryPages = ['timeline'=>['items'=>[$item]]];
ob_start();
require APPPATH.'Views/patient/partials/workspace_timeline.php';
$html = ob_get_clean();
ob_start();
require APPPATH.'Views/patient/partials/history_runtime.php';
$runtime = ob_get_clean();
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
};
$check(!str_contains($runtime,'timelineInjected'), 'Unexpected second copy of timeline in script');
$check(!str_contains($runtime,'allTimelineData'), 'Unexpected timeline serialization');
$doc = new DOMDocument();
$doc->loadHTML('<meta charset="utf-8">'.$html, LIBXML_NONET | LIBXML_NOERROR);
$xpath = new DOMXPath($doc);
$check($xpath->query('//img|//script')->length === 0, 'Unexpected HTML in record');
$check($xpath->evaluate('string(//a/@href)') === $item['url'], 'Link text escaped incorrectly');
foreach (['title','description','status-label'] as $field) {
    $text = $xpath->evaluate('string(//*[@class="patient-timeline-'.$field.'"])');
    $check(trim($text) === $payload, 'Incorrect '.$field);
}
$check(substr_count($doc->textContent,$payload) === 5, 'Metadata and doctor text must survive');
$check(str_contains($doc->textContent,'12.00 ILS') && str_contains($doc->textContent,'+1'), 'Doctor must stay visible outside the preview limit');
$output = ['status'=>'PASS','checks'=>$checks,'scope'=>'Actual timeline markup and absence of duplicate script data'];
if (in_array('--browser-fixture', $argv, true)) {
    $output['html'] = '<!doctype html><meta charset="utf-8">'.$html;
    $output['payload'] = $payload;
}
echo json_encode($output, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
