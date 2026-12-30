<?php

declare(strict_types=1);
namespace Tests\Unit;

use Tests\Support\PhaseBFixture;
use Tests\Support\MobileRender;

/** Actual view rendering; fixtures contain synthetic data only and need no remote assets. */
final class ScheduleImpactUiRenderingTest extends PhaseBFixture
{
    private const AFFECTED = 505; // 1,010 traditional action/reason inputs exceed max_input_vars=1000.
    private ?string $privateTempDir = null;
    private array $tempFiles = [];

    protected function setUp(): void
    {
        MobileRender::checkTarget();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_string($file) && is_file($file) && !is_link($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        if ($this->privateTempDir !== null && is_dir($this->privateTempDir) && !is_link($this->privateTempDir)) {
            @rmdir($this->privateTempDir);
        }
        $this->privateTempDir = null;
        parent::tearDown();
    }

    public function testActualPreviewHasOneReasonPerVisitAndExplicitAcknowledgmentInBothLocales(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $data = $this->viewData($locale);
            $this->resetRenderer();
            $html = view('settings/schedule_impact_preview', $data);
            [$doc, $xpath] = $this->parse($html);
            $proposal = $xpath->query('//form[@id="schedule-impact-apply"]//input[@name="proposed_dto_json"]');
            self::assertSame(1, $proposal->length);
            $submitted = json_decode($proposal->item(0)->getAttribute('value'), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($data['current_dto'], (new \App\Services\ScheduleImpactService($this->db))
                ->validateProposedHoursDto($submitted, $this->clinic));
            $fields = $xpath->query('//form[@id="schedule-impact-apply"]//textarea[starts-with(@name,"dispositions[")]');
            $ids = [];
            foreach ($fields as $field) {
                if (preg_match('/^dispositions\[([0-9]+)\]\[reason\]$/D', $field->getAttribute('name'), $match) !== 1) {
                    $this->fail('Malformed disposition reason identity.');
                }
                $ids[] = (int) $match[1];
            }
            $this->assertSame($data['report']['affected_appointment_ids'], $ids);
            $this->assertSame(count($ids), count(array_unique($ids)), 'A visit must not have duplicate desktop/mobile controls.');
            $ack = $xpath->query('//form[@id="schedule-impact-apply"]//input[@name="acknowledged"]');
            $this->assertSame(1, $ack->length);
            $this->assertSame('checkbox', $ack->item(0)->getAttribute('type'));
            $this->assertTrue($ack->item(0)->hasAttribute('required'));
            $this->assertFalse($ack->item(0)->hasAttribute('checked'), 'Acknowledgment must be an explicit operator action.');
            $this->assertLiteralEvidence($xpath, $data, $html);
            $refresh = $xpath->query('//form[@id="schedule-impact-apply"]//button[@name="refresh_preview"]');
            $this->assertSame(1, $refresh->length);
            $this->assertTrue($refresh->item(0)->hasAttribute('formnovalidate'));
            $this->writeBrowserFixture($doc, $html, $data, 'preview', $locale);
        }
    }

    public function testActualRecheckShowsEscapedRetainedEvidenceAndExplicitReviewAction(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $data = $this->viewData($locale);
            $data['report']['items'] = [$data['report']['items'][0], end($data['report']['items'])];
            $data['report']['affected_appointment_ids'] = [700001];
            $data['report']['total_future_visits'] = 2;
            $data['report']['after_conflicts_count'] = 1;
            $this->resetRenderer();
            $html = view('settings/schedule_impact_report', $data);
            [$doc, $xpath] = $this->parse($html);
            $this->assertSame(0, $xpath->query('//textarea[starts-with(@name,"dispositions[")]')->length);
            $this->assertSame(0, $this->countUnsafeInjectionNodes($xpath), "Unsafe injection detected on recheck in {$locale}");
            $this->assertStringContainsString('&lt;svg', $html);
            $this->assertStringContainsString($data['retained_exceptions'][700001]['reason'], $xpath->query('//main')->item(0)->textContent);
            $this->assertStringContainsString('#'.$this->providers[0], $xpath->query('//main')->item(0)->textContent);
            $review = $xpath->query('//main//form[.//input[@name="refresh_preview"]]');
            $this->assertSame(1, $review->length);
            $this->assertSame('post', strtolower($review->item(0)->getAttribute('method')));
            $this->assertSame(1, $xpath->query('//main//input[@name="proposed_dto_json"]')->length);
            $this->writeBrowserFixture($doc, $html, $data, 'recheck', $locale);
        }
    }

    public function testMalformedHoursProposalIsRejected(): void
    {
        $proposal = json_decode($this->viewData('en')['proposed_dto_json'], true, 512, JSON_THROW_ON_ERROR);
        $proposal['working_days'] = ['monday', 'invalid'];
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('invalidInput');
        (new \App\Services\ScheduleImpactService($this->db))->validateProposedHoursDto($proposal, $this->clinic);
    }

    private function viewData(string $locale): array
    {
        $this->login($locale);
        helper(['form', 'url', 'settings', 'auth', 'navigation', 'html']);
        service('request')->setLocale($locale);
        $clinicRow = $this->db->table('clinics')->where('id', $this->clinic)->get()->getRowArray();
        $clinic = array_replace(settings()->getClinicInfo(), $clinicRow);
        $clinic['tagline'] = $clinic['tagline'] ?? 'Synthetic schedule review';
        $clinic['logo_path'] = ''; // Keep fixture rendering independent of stored or remote image assets.
        $user = $this->db->table('users')->where('id', $this->actor)->get()->getRowArray();
        $arabic = "\u{0627}\u{0644}\u{0639}\u{0631}\u{0628}\u{064a}\u{0629}";
        $hostile = 'Doctor </div><svg data-xss="impact-svg" onload="impactBad()"> \" '. $arabic;
        $before = 'Before <img src="impact-hostile" data-xss="impact-img" onerror="impactBad()"> '. $arabic;
        $after = 'After </textarea><script data-xss="impact-script">impactBad()</script> '. $arabic;
        $items = [];
        for ($i = 0; $i <= self::AFFECTED; $i++) {
            $affected = $i < self::AFFECTED;
            $items[] = ['appointment_id'=>700001+$i, 'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient,
                'appointment_date'=>'2030-01-07', 'appointment_time'=>'10:00', 'duration'=>30, 'end_time'=>'10:30',
                'status'=>$i === 0 ? 'confirmed' : 'scheduled', 'provider_user_id'=>$this->providers[$i % 4],
                'provider_name'=>$i === 0 ? $hostile : 'Duplicate Doctor', 'chair_name'=>'Preserved historical snapshot',
                'before_outcome'=>['compliant'=>$i !== 0, 'code'=>$i === 0 ? 'PREEXISTING' : 'COMPLIANT', 'reason'=>$i === 0 ? $before : 'Before compliant'],
                'after_outcome'=>['compliant'=>!$affected, 'code'=>$affected ? 'OUTSIDE_PROVIDER_HOURS' : 'COMPLIANT', 'reason'=>$i === 0 ? $after : 'After synthetic interval'],
                'is_affected'=>$affected, 'is_new_conflict'=>$affected && $i !== 0, 'is_resolved'=>false,
                'reschedulable'=>true, 'edit_url'=>$i === 0 ? base_url('appointment/700001/edit') : null];
        }
        $dto = (new \App\Services\ScheduleImpactService($this->db))->validateProposedHoursDto(['working_hours_start'=>'11:00','working_hours_end'=>'17:00','working_days'=>['monday'],
            'appointment_duration'=>'30'], $this->clinic);
        self::assertSame(['monday'], $dto['working_days']);
        return ['title'=>'Synthetic impact regression', 'clinic'=>$clinic, 'current_clinic'=>$clinic,
            'user'=>(object)$user, 'user_clinics'=>[$clinic], 'active_clinic_id'=>$this->clinic,
            'is_rtl'=>$locale === 'ar', 'target_label'=>$hostile, 'target_type'=>'clinic_hours', 'target_id'=>null,
            'proof_token'=>str_repeat('a',64), 'proposed_dto_json'=>json_encode($dto,JSON_THROW_ON_ERROR), 'current_dto'=>$dto,
            'latest_audit'=>['applied_at'=>'2030-01-01 12:00:00','target_type'=>'clinic_hours','affected_count'=>1,
                'state_digest'=>str_repeat('b',64),'actor_user_id'=>$this->actor],
            'retained_exceptions'=>[700001=>['reason'=>'Retain <svg data-xss="impact-retain-svg" onload="impactBad()"> '. $arabic,'actor_id'=>$this->actor]],
            'report'=>['clinic_id'=>$this->clinic,'target_type'=>'clinic_hours','target_id'=>null,
                'total_future_visits'=>count($items),'before_conflicts_count'=>1,'after_conflicts_count'=>self::AFFECTED,
                'newly_conflicted_count'=>self::AFFECTED-1,'resolved_conflicts_count'=>0,
                'affected_appointment_ids'=>range(700001,700000+self::AFFECTED),'state_digest'=>str_repeat('b',64),'items'=>$items]];
    }

    private function parse(string $html): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$html);
        return [$doc, new \DOMXPath($doc)];
    }

    public function testInjectionDetectorCatchesUnescapedImpactPayloadsIncludingSpoofedIconClass(): void
    {
        $cases = [
            '<main><div class="impact-workspace"><svg data-xss="impact-svg" onload="impactBad()"></svg></div></main>',
            '<main><div class="impact-workspace"><svg class="si" viewBox="0 0 24 24" aria-hidden="true" data-xss="impact-spoof" onload="impactBad()"></svg></div></main>',
            '<main><div class="impact-workspace"><img src="impact-hostile" data-xss="impact-img" onerror="impactBad()"></div></main>',
            '<main><div class="impact-workspace"><script data-xss="impact-script">impactBad()</script></div></main>',
        ];
        foreach ($cases as $unsafeHtml) {
            [, $xpath] = $this->parse($unsafeHtml);
            $this->assertGreaterThan(0, $this->countUnsafeInjectionNodes($xpath), 'Detector must flag unescaped impact injection: ' . $unsafeHtml);
        }
    }

    private function countUnsafeInjectionNodes(\DOMXPath $xpath): int
    {
        // The brand uses a different viewBox. Accept only the exact shared artwork
        // in the toolbar and keep every workspace and event-attribute check below.
        $brand = $xpath->query('//header[@class="toolbar"]//*[@class="brand"]/svg');
        if ($brand->length > 0) {
            self::assertSame(1, $brand->length);
            [, $expected] = $this->parse(file_get_contents(APPPATH . 'Views/layouts/partials/studio_mark.php'));
            self::assertSame($expected->query('//svg')->item(0)->C14N(), $brand->item(0)->C14N());
        }
        $query = implode('|', [
            '//div[contains(concat(" ",normalize-space(@class)," ")," impact-workspace ")]//svg',
            '//div[contains(concat(" ",normalize-space(@class)," ")," impact-workspace ")]//img',
            '//div[contains(concat(" ",normalize-space(@class)," ")," impact-workspace ")]//script',
            '//div[contains(concat(" ",normalize-space(@class)," ")," impact-workspace ")]//*[@onload or @onerror or @onclick or @onmouseover or @data-xss]',
            '//svg[@data-xss or @onload or @onerror or @onclick or @onmouseover]',
            '//svg[not(parent::*[@class="brand" and ancestor::header[@class="toolbar"]])][not(@aria-hidden="true") or not(@viewbox="0 0 24 24") or not(contains(concat(" ",normalize-space(@class)," ")," si "))]',
            '//img[@src="impact-hostile" or @data-xss or @onerror]',
            '//script[@data-xss or contains(text(),"impactBad()")]',
            '//*[@data-xss]',
            '//main//*[@onload or @onerror or @onclick or @onmouseover]',
        ]);
        $nodes = $xpath->query($query);
        return $nodes === false ? 0 : $nodes->length;
    }

    private function assertLiteralEvidence(\DOMXPath $xpath, array $data, string $rawHtml): void
    {
        $this->assertSame(0, $this->countUnsafeInjectionNodes($xpath));
        $this->assertStringContainsString('&lt;svg', $rawHtml);
        $this->assertStringContainsString('&lt;img', $rawHtml);
        $this->assertStringContainsString('&lt;/textarea&gt;&lt;script', $rawHtml);
        $text = $xpath->query('//main')->item(0)->textContent;
        foreach (['provider_name', 'before_outcome', 'after_outcome'] as $key) {
            $value = $data['report']['items'][0][$key];
            $this->assertStringContainsString(is_array($value) ? $value['reason'] : $value, $text);
        }
        $this->assertStringContainsString('#'.$this->providers[0], $text);
        $this->assertStringNotContainsString('DoctorScheduleSettings.', $text);
    }

    private function writeBrowserFixture(\DOMDocument $doc, string $render, array $data, string $surface, string $locale): void
    {
        $xpath = new \DOMXPath($doc);
        $main = $xpath->query('//main')->item(0);
        $this->assertNotNull($main);
        $content = '';
        foreach ($main->childNodes as $node) $content .= $doc->saveHTML($node);
        $metadata = ['surface'=>$surface,'locale'=>$locale,'affected_ids'=>$data['report']['affected_appointment_ids'],
            'provider_id'=>$this->providers[0],'hostile_provider'=>$data['report']['items'][0]['provider_name'],
            'before_reason'=>$data['report']['items'][0]['before_outcome']['reason'],
            'after_reason'=>$data['report']['items'][0]['after_outcome']['reason'],
            'retain_reason'=>$data['retained_exceptions'][700001]['reason']];
        MobileRender::save($surface, $locale, $render, $metadata + ['proposal'=>$data['proposed_dto_json']]);
        $json = json_encode($metadata,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        $css = 'file:///'.str_replace('\\','/',ROOTPATH).'public/assets/css/tailwind.css';
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';
        $html = '<!doctype html><html lang="'.$locale.'" dir="'.$dir.'"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="'.$css.'"><style>body{margin:0;font-family:Arial,sans-serif}</style></head><body>'.$content.'<script id="impact-fixture-data" type="application/json">'.$json.'</script></body></html>';
        $name = $surface === 'preview' ? 'mobile' : 'recheck';
        if ($this->privateTempDir === null) {
            $candidate = rtrim(sys_get_temp_dir(), '/\\') . '/dental_saas_impact_ui_' . getmypid() . '_' . bin2hex(random_bytes(4));
            $this->assertFalse(file_exists($candidate) || is_link($candidate));
            $this->assertTrue(mkdir($candidate, 0700, true));
            $this->assertTrue(is_dir($candidate) && !is_link($candidate));
            $this->privateTempDir = $candidate;
        }
        $targetPath = $this->privateTempDir . '/schedule-impact-' . $name . '-' . $locale . '.html';
        $this->assertFalse(is_link($targetPath));
        $written = file_put_contents($targetPath, $html);
        $this->assertIsInt($written);
        $this->assertGreaterThan(0, $written);
        $this->tempFiles[] = $targetPath;
        $this->assertStringContainsString('impact-fixture-data', (string) file_get_contents($targetPath));
    }
}
