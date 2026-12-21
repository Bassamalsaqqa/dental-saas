<?php
declare(strict_types=1);

// Render the console with synthetic controller data only. No application bootstrap or delivery.
if (PHP_SAPI !== 'cli') exit(2);
define('APPPATH', dirname(__DIR__, 2) . '/app/');
require APPPATH . 'Libraries/WhatsAppNavigation.php';

function helper($name) {}
function base_url($path) { return '/' . $path; }
function asset_version($path) { return 'test'; }
function csrf_field() { return '<input type="hidden" name="csrf">'; }
function esc($value, $context = null) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function lang($key) { return $GLOBALS['strings'][substr($key, 7)] ?? throw new RuntimeException($key); }
function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($GLOBALS['locale'] . ' ' . $message);
}

$view = new class {
    public function extend($name) {}
    public function section($name) {}
    public function endSection() {}
    public function render(?array $selected_clinic, array $test_send_clinics, array $input = []): DOMXPath
    {
        $active_tab = 'send';
        $trigger_catalog = [];
        $templates = ['fallback_template'=>['name'=>''], 'trigger_templates'=>[]];
        ob_start();
        require APPPATH . 'Views/control_plane/whatsapp.php';
        $document = new DOMDocument();
        $document->loadHTML('<meta charset="utf-8">' . ob_get_clean(), LIBXML_NOERROR | LIBXML_NONET);
        return new DOMXPath($document);
    }
};

$clinic = ['id'=>17, 'name'=>'عيادة <A>'];
$other = ['clinic_id'=>'71', 'clinic_name'=>'Other clinic'];
$matching = ['clinic_id'=>'17', 'clinic_name'=>$clinic['name']];
$draft = ['clinic_id'=>17, 'target_number'=>'00012', 'message'=>'نص <draft>'];
foreach (['en', 'ar'] as $locale) {
    $strings = require APPPATH . "Language/$locale/Studio.php";
    foreach ([[], [$other]] as $eligible) {
        $page = $view->render($clinic, $eligible, $draft);
        check(!$page->evaluate('boolean(//form | //input | //select | //textarea | //dialog)'), 'unavailable clinic exposes an editor');
        check($page->evaluate('string(//*[@id="message-clinic_id"][@tabindex="-1"])') === lang('Studio.woClinicTestUnavailable'), 'missing explanation');
        check($page->evaluate('string(//*[@id="pane-send"]//a[@href="/controlplane/clinics/17?from=send#clinic-whatsapp"])') === lang('Studio.woViewClinicPolicy'), 'wrong policy link');
        check($page->evaluate('string(//a[@href="/controlplane/whatsapp?tab=send"])') === lang('Studio.woAllClinics'), 'missing scope exit');
    }

    $page = $view->render($clinic, [$other, $matching], $draft);
    check($page->evaluate('count(//form//*[@name="clinic_id"])') === 1.0, 'ambiguous clinic field');
    check($page->evaluate('string(//form//input[@type="hidden" and @name="clinic_id"]/@value)') === '17', 'wrong clinic');
    check($page->evaluate('string(//form//*[@id="message-clinic_id"]//bdi[1])') === $clinic['name'], 'clinic name not preserved');
    check($page->evaluate('string(//form//bdi[@dir="ltr"])') === '#17', 'missing isolated clinic ID');
    check($page->evaluate('string(//form[@data-recovered]//textarea[@name="message"])') === $draft['message'], 'lost recovered text');
    check($page->evaluate('string(//form//input[@name="target_number"]/@value)') === '00012', 'lost recipient');
    check($page->evaluate('string(//form//a/@href)') === '/controlplane/whatsapp?tab=send&clinic_id=17', 'reset changed scope');
    check($page->evaluate('string(//form/p)') === lang('Studio.woSendWarning'), 'missing warning');
    check($page->evaluate('boolean(//form[@action="/controlplane/whatsapp/review-test"][@data-unsaved-form]/input[@name="csrf"])'), 'review contract');

    $page = $view->render(null, [$other]);
    $select = '//select[@name="clinic_id"][@required]';
    check($page->evaluate("string($select/option[1])") === lang('Studio.woSelectClinic'), 'missing prompt');
    check(!$page->evaluate("boolean($select/option[@selected])"), 'implicit clinic choice');
    check($page->evaluate("string($select/option[2]/@value)") === '71', 'missing eligible clinic');
    $page = $view->render(null, []);
    check(!$page->evaluate('boolean(//form)') && $page->evaluate('string(//*[@role="status"][not(@hidden)])') === lang('Studio.woNoEligibleClinic'), 'empty state');
}
echo "WhatsApp test message scope passed (EN/AR)\n";
