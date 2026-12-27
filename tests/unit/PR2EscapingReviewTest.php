<?php

declare(strict_types=1);
namespace Tests\Unit;

use App\Services\AppointmentSchedulingService;
use App\Services\ProviderDirectoryService;
use Tests\Support\PhaseBFixture;

final class PR2EscapingReviewTest extends PhaseBFixture
{
    private function createVisit(): array
    {
        $this->db->table('clinic_rooms')->insert(['clinic_id'=>$this->clinic,'name'=>'Room A','is_active'=>1]);
        $input = $this->payload(['room_id'=>(int)$this->db->insertID()]);
        $created = (new AppointmentSchedulingService($this->db))->createForClinic($this->clinic,$input,$this->actor);
        self::assertTrue($created['success'], $created['code'] ?? '');
        return $created;
    }

    public function testPatientNamesAndPhoneRemainLiteralTextInEnglishArabicBookingSurfaces(): void
    {
        $created=$this->createVisit();
        $firstName = '<svg data-x="1" onload="bad()">';
        $lastName = '</option><script data-x="1">bad()</script>';
        $phone = '"><img src=x>';
        $this->db->table('patients')->where('id',$this->patient)->update([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'phone' => $phone,
        ]);
        foreach(['en','ar'] as $locale) {
            $this->login($locale);
            foreach(['/appointment/'.$created['id'].'/edit','/appointment/create?patient_id='.$this->patient] as $url) {
                $response=$this->withSession(session()->get())->withHeaders([])->get($url);$response->assertStatus(200);
                $html=$response->getBody();$doc=new \DOMDocument();@$doc->loadHTML('<?xml encoding="UTF-8">'.$html);$xpath=new \DOMXPath($doc);
                $this->assertSame(0, $this->countUnsafeInjectionNodes($xpath), "Unescaped injection detected on {$url} in {$locale}");
                $this->assertStringContainsString('&lt;svg', $html);
                $this->assertStringContainsString('&lt;/option&gt;&lt;script', $html);
                if (str_ends_with($url, '/edit')) {
                    $locked = $xpath->query('//input[@type="hidden" and @name="patient_id" and @value="'.$this->patient.'"]');
                    self::assertCount(1, $locked);
                    self::assertStringContainsString($firstName.' '.$lastName, $locked->item(0)->parentNode->textContent);
                    self::assertCount(0, $xpath->query('//select[@name="patient_id"]'));
                    continue;
                }
                $option=$xpath->query('//select[@name="patient_id"]/option[@value="'.$this->patient.'"]')->item(0);
                $this->assertNotNull($option);
                $this->assertStringContainsString($firstName . ' ' . $lastName, $option->textContent);
                $this->assertStringContainsString($phone, $option->textContent);
            }
        }
    }

    public function testEscapingDetectorCatchesUnescapedPatientInjectionIncludingSpoofedIconClass(): void
    {
        $cases = [
            '<main><select name="patient_id"><option value="1">A</option></select><svg data-x="1" onload="bad()"></svg></main>',
            '<main><svg class="si" viewBox="0 0 24 24" aria-hidden="true" data-x="spoof" onload="bad()"></svg></main>',
            '<main><select name="patient_id"><option value="1"></option></select><script data-x="1">bad()</script></main>',
            '<main><select name="patient_id"><option value="1"></option></select><img src="x" data-x="1" onerror="bad()"></main>',
        ];
        foreach ($cases as $unsafeHtml) {
            $doc = new \DOMDocument();
            @$doc->loadHTML('<?xml encoding="UTF-8">' . $unsafeHtml);
            $xpath = new \DOMXPath($doc);
            $this->assertGreaterThan(0, $this->countUnsafeInjectionNodes($xpath), 'Detector must catch unescaped injection: ' . $unsafeHtml);
        }
    }

    private function countUnsafeInjectionNodes(\DOMXPath $xpath): int
    {
        $query = implode('|', [
            '//select[@name="patient_id"]//svg',
            '//select[@name="patient_id"]//img',
            '//select[@name="patient_id"]//script',
            '//svg[@data-x or @onload or @onerror or @onclick or @onmouseover]',
            '//svg[not(@aria-hidden="true") or not(@viewbox="0 0 24 24") or not(contains(concat(" ",normalize-space(@class)," ")," si "))]',
            '//img[@src="x" or @data-x or @onerror]',
            '//script[@data-x or contains(text(),"bad()")]',
            '//*[@data-x]',
            '//main//*[@onload or @onerror or @onclick or @onmouseover]',
        ]);
        $nodes = $xpath->query($query);
        return $nodes === false ? 0 : $nodes->length;
    }

    public function testCaptureActualDuplicateDoctorControlsAndColumnsForMobileBrowserRegression(): void
    {
        helper(['form','url','settings','auth','navigation']);
        foreach($this->providers as $provider) $this->db->table('users')->where('id',$provider)->update(['first_name'=>str_repeat('A',50),'last_name'=>str_repeat('B',50)]);
        $created=$this->createVisit();
        foreach(['en','ar'] as $locale) {
            foreach($this->providers as $provider) $this->db->table('users')->where('id',$provider)->update(['first_name'=>str_repeat($locale==='ar'?"\u{0623}":'A',50),'last_name'=>str_repeat($locale==='ar'?"\u{0644}":'B',50)]);
            $this->login($locale);service('request')->setLocale($locale);
            $context=(new ProviderDirectoryService($this->db))->getBookingContext($this->clinic);
            $create=$this->withSession(session()->get())->withHeaders([])->get('/appointment/create');$create->assertStatus(200);
            $edit=$this->withSession(session()->get())->withHeaders([])->get('/appointment/'.$created['id'].'/edit');$edit->assertStatus(200);
            $this->resetRenderer();
            $shared=view('appointment/partials/form_fields',['booking_context'=>$context]);
            $this->resetRenderer();
            $quick=$this->withSession(session()->get())->withHeaders([])->get('/appointments')->getBody();
            $surfaces=['full-create'=>$create->getBody(),'edit'=>$edit->getBody(),'shared'=>$shared,'quick'=>$quick];$controls='';
            foreach($surfaces as $name=>$html) {
                $doc=new \DOMDocument();@$doc->loadHTML('<?xml encoding="UTF-8">'.$html);$xpath=new \DOMXPath($doc);
                $selector=($name==='quick'?'//dialog[@id="booking-create-dialog"]':'').'//select[@name="provider_user_id"]';
                $select=$xpath->query($selector)->item(0);$this->assertNotNull($select,$name);
                $texts=[];
                foreach($this->providers as $id) {
                    $option=$xpath->query($selector.'/option[@value="'.$id.'"]')->item(0);
                    $this->assertNotNull($option,$name);$this->assertStringContainsString('#'.$id,$option->textContent);$texts[]=$option->textContent;
                }
                $this->assertSame(4,count(array_unique($texts)),$name);
                $select->setAttribute('id','pr2-'.$name.'-provider');
                $controls.='<section data-booking-surface="'.$name.'"><label>'.$name.'</label>'.$doc->saveHTML($select).'</section>';
            }
            $this->resetRenderer();
            $board=view('appointment/partials/doctor_dayboard',['booking_context'=>$context,'appointments'=>[],'selected_date'=>'2026-11-09']);
            $dir=$locale==='ar'?'rtl':'ltr';$css='file:///'.str_replace('\\','/',ROOTPATH).'public/assets/css/tailwind.css';
            $html='<!doctype html><html lang="'.$locale.'" dir="'.$dir.'"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="'.$css.'"><link rel="stylesheet" href="pr2-select2-4.1.0-rc.0.min.css"><style>*{box-sizing:border-box}body{margin:0;padding:12px;font-family:Arial,sans-serif}section{width:100%;margin-block-end:12px}select{width:100%;max-width:100%}</style></head><body>'.$controls.$board.'<script src="pr2-jquery-3.7.1.min.js"></script><script src="pr2-select2-4.1.0-rc.0.min.js"></script></body></html>';
            $this->assertStringContainsString('data-booking-surface="full-create"',$html);
            $this->assertStringContainsString('doctor-dayboard-container',$html);
            $this->assertStringNotContainsString('DoctorScheduling.',$board);
        }
    }
}
