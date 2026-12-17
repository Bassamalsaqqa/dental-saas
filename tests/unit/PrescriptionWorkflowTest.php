<?php
declare(strict_types=1);
namespace Tests\Unit;

use Scripts\TestDatabasePreflight;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2).'/scripts/TestDatabasePreflight.php';

/** Requires the owned synthetic schema and scripts/safe_test_runner.php. */
final class PrescriptionWorkflowTest extends \Tests\Support\PhaseBFixture
{

    protected function setUp(): void
    {
        $config = config('Database');
        if ($config->defaultGroup !== 'tests' || TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default)) {
            throw new \RuntimeException('Isolated test configuration required.');
        }
        $db = \Config\Database::connect('tests');
        if (TestDatabasePreflight::validateLiveConnection($db) || !$db->tableExists('_test_db_marker')
            || !TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']) {
            throw new \RuntimeException('Isolated test ownership required.');
        }
        parent::setUp();
        foreach (['create','edit','view','print','delete'] as $action) {
            $id = $this->db->table('permissions')->where(['module'=>'prescriptions','action'=>$action])->get()->getRow('id');
            self::assertNotEmpty($id, $action);
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$id,'granted'=>1]);
        }
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}', 'limits_json'=>'{"exports":-1,"storage_gb":-1}',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            $files = $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->get()->getResultArray();
            foreach ($files as $file) {
                $path = WRITEPATH . 'uploads/clinic_' . $this->clinic . '/' . basename($file['file_name']);
                if (is_file($path)) unlink($path);
            }
            foreach (['file_attachments','prescriptions','plan_audits'] as $table) {
                $this->db->table($table)->where('clinic_id',$this->clinic)->delete();
            }
        }
        parent::tearDown();
    }

    private function submit(string $url, array $data)
    {
        service('validation')->reset();
        $hash = service('security')->getHash();
        $config = config('Security');
        return $this->withSession(session()->get())->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,
            'X-CSRF-TOKEN'=>$hash])->post($url, $data + [$config->tokenName=>$hash]);
    }

    public function testRejectedPatientChangeAndRetry(): void
    {
        $ids = [];
        foreach (['Chosen','Deleted','Foreign'] as $name) {
            $this->db->table('patients')->insert([
                'clinic_id'=>$name === 'Foreign' ? $this->otherClinic : $this->clinic,
                'patient_id'=>$this->prefix.$name, 'first_name'=>$name, 'last_name'=>'Example',
                'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor,
                'deleted_at'=>$name === 'Deleted' ? date('Y-m-d H:i:s') : null,
            ]);
            $ids[$name] = (string)$this->db->insertID();
        }
        $medicine = ['name'=>'One & ثان','dosage'=>'Dose & 1','frequency'=>'Daily','duration'=>'Week'];
        $data = ['patient_id'=>$ids['Chosen'], 'treating_user_id'=>(string)$this->providers[0],
            'original_treating_user_id'=>(string)$this->providers[0], 'status'=>'active',
            'prescribed_date'=>'2026-12-01','expiry_date'=>'2026-12-31','medicines'=>[3=>$medicine],'instructions'=>'A&B'];
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->get()->getRowArray();
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            foreach ([false,true] as $edit) {
                $before = $read();
                $path = $edit ? '/prescription/'.$before['id'] : '/prescription';
                $post = $path.($edit ? '/update' : '/store');
                $form = $path.($edit ? '/edit' : '/create?patient_id='.$this->patient);
                foreach (['Deleted','Foreign','Chosen'] as $name) {
                    $this->submit($post, ['patient_id'=>$ids[$name]] + $data)->assertRedirect();
                    self::assertSame($before, $read());
                    $html = $this->withSession($_SESSION)->get($form)->response()->getBody();
                    self::assertStringContainsString(lang('Prescription.instructions_min_length', ['param'=>10], $locale), $html);
                    self::assertStringContainsString('autofocus aria-invalid="true"', $html);
                    self::assertStringContainsString('>A&amp;B</textarea>', $html);
                    self::assertStringContainsString('value="'.esc($medicine['dosage'],'attr').'"', $html);
                    self::assertStringNotContainsString('Deleted Example', $html);
                    self::assertStringNotContainsString('Foreign Example', $html);
                    if ($name === 'Chosen') {
                        self::assertStringContainsString('value="'.$ids[$name].'" selected>Chosen Example', $html);
                    } else {
                        self::assertSame(1, preg_match('/<select [^>]*id="patientSelect"[^>]*>(.*?)<\/select>/s', $html, $picker));
                        self::assertStringNotContainsString(' selected', $picker[1]);
                    }
                }
                $this->submit($post, ['instructions'=>'Use after meals', 'patient_id'=>$edit ? $ids['Chosen'] : (string)$this->patient] + $data)->assertRedirect();
                self::assertNotNull($read(), (string)session()->getFlashdata("error").json_encode(session()->getFlashdata("errors")));
                self::assertSame($edit ? (int)$ids['Chosen'] : $this->patient, (int)$read()['patient_id']);
                self::assertSame([$medicine], json_decode($read()['medication_name'], true));
            }
            $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->delete();
        }
    }

    /** Read successful controls from the rejected form, including hidden attribution evidence. */
    private function controls(string $html, string $patient, string $name, bool $linked): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($doc);
        $form = $xpath->query('//form[@id="prescription-form"]')->item(0);
        self::assertNotNull($form);
        $label = $xpath->query($linked ? './/input[@name="patient_id"]/following-sibling::strong'
            : './/select[@name="patient_id"]/option[@selected]', $form);
        self::assertSame(1, $label->length);
        self::assertSame($name, explode(' · ', trim($label->item(0)->textContent))[0]);
        $pairs = [];
        foreach ($xpath->query('.//*[@name and not(@disabled) and (self::input or self::select or self::textarea)]', $form) as $node) {
            $key = $node->getAttribute('name');
            if ($key === config('Security')->tokenName) continue;
            $value = match ($node->tagName) {
                'textarea' => $node->textContent,
                'select' => ($xpath->query('./option[@selected]', $node)->item(0) ?? $node->getElementsByTagName('option')->item(0))->getAttribute('value'),
                default => $node->getAttribute('value'),
            };
            $pairs[] = urlencode($key).'='.urlencode($value);
        }
        parse_str(implode('&', $pairs), $values);
        self::assertSame($patient, $values['patient_id']);
        self::assertSame('', $values['expiry_date']);
        self::assertSame(1, $xpath->query('.//input[@name="expiry_date" and @required and @aria-invalid="true" and @autofocus]', $form)->length);
        return $values;
    }

    public function testBlankClinicFormatUsesDayFirstForExpiry(): void
    {
        $this->setting('date_format', '');
        \Config\Services::resetSingle('settings');
        $this->login();
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id', $this->clinic)->get()->getResultArray();
        $data = ['patient_id'=>$this->patient, 'treating_user_id'=>$this->providers[0],
            'prescribed_date'=>'2026-12-01', 'instructions'=>'Synthetic instructions',
            'medicines'=>[['name'=>'One','dosage'=>'Dose','frequency'=>'Once','duration'=>'One day']]];
        $this->submit('/prescription/store', $data)->assertRedirect();
        self::assertSame([], $read());
        $this->submit('/prescription/store', $data + ['expiry_date'=>'03/04/2028'])->assertRedirect();
        $rows = $read();
        self::assertCount(1, $rows);
        self::assertSame('2028-04-03', $rows[0]['expiry_date']);
        $url = '/prescription/'.$rows[0]['id'].'/update';
        $data += ['original_treating_user_id'=>$this->providers[0], 'status'=>'active'];
        $this->submit($url, $data + ['expiry_date'=>'29/02/2028'])->assertRedirect();
        self::assertSame('2028-02-29', $read()[0]['expiry_date']);
        $data['instructions'] = 'Changed without expiry';
        $this->submit($url, $data)->assertRedirect();
        $after = $read();
        self::assertCount(1, $after);
        self::assertSame($rows[0]['id'], $after[0]['id']);
        self::assertSame($data['instructions'], $after[0]['instructions']);
        self::assertSame('2028-02-29', $after[0]['expiry_date']);
    }

    public function testBlankExpiryRoundTrip(): void
    {
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->prefix.'b',
            'first_name'=>'Chosen','last_name'=>'Example','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $chosen = (string)$this->db->insertID();
        $this->db->table('appointments')->insert($this->payload() + ['clinic_id'=>$this->clinic,
            'appointment_id'=>'RX'.bin2hex(random_bytes(6)), 'created_by'=>$this->actor]);
        $visit = (string)$this->db->insertID();
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        $medicines = [
            ['name'=>'One & ثان','dosage'=>'Dose "1"','frequency'=>'F<1','duration'=>'Day 1'],
            ['name'=>'Two <Rx>','dosage'=>'جرعة 2','frequency'=>'F&2','duration'=>'Day 2'],
        ];
        foreach (['en','ar'] as $locale) {
            $this->setting('date_format', $locale === 'ar' ? 'd/m/Y' : 'm/d/Y');
            \Config\Services::resetSingle('settings');
            $this->login($locale);
            foreach (['general','changed','linked'] as $case) {
                $linked = $case === 'linked';
                $query = $case === 'general' ? '' : '?patient_id='.$this->patient.($linked ? '&appointment_id='.$visit : '');
                foreach ([false,true] as $edit) {
                    $before = $read();
                    $id = $edit ? end($before)['id'] : null;
                    $post = $edit ? "/prescription/$id/update" : '/prescription/store';
                    $url = $edit ? "/prescription/$id/edit" : '/prescription/create'.$query;
                    $posted = $edit && !$linked ? (string)$this->patient : $chosen;
                    $expected = $linked ? (string)$this->patient : $posted;
                    $rows = $edit ? array_reverse($medicines) : $medicines;
                    $data = ['patient_id'=>$posted, 'treating_user_id'=>(string)$this->providers[0],
                        'prescribed_date'=>'2026-12-01','expiry_date'=>'','medicines'=>[1=>$rows[0],3=>$rows[1]],
                        'instructions'=>'Use after meals & مساءً '.($edit ? 'updated' : 'original')];
                    if ($edit) $data += ['original_treating_user_id'=>$data['treating_user_id'],'status'=>'active'];
                    elseif ($linked) $data['appointment_id'] = $visit;
                    $this->submit($post,$data)->assertRedirect();
                    self::assertSame($before, $read());
                    $html = $this->withSession($_SESSION)->get($url)->response()->getBody();
                    self::assertStringContainsString(lang('Prescription.expiry_required', [], $locale), $html);
                    $retry = $this->controls($html, $expected, $expected === $chosen ? 'Chosen Example' : 'Synthetic Patient', $linked);
                    self::assertSame($rows, $retry['medicines']);
                    self::assertSame($data['instructions'], $retry['instructions']);
                    foreach (['tomorrow', '2026-02-30', '2027-02-29', '31/02/2026'] as $invalid) {
                        $retry['expiry_date'] = $invalid;
                        $this->submit($post, $retry)->assertRedirect();
                        self::assertSame($before, $read());
                        $html = $this->withSession($_SESSION)->get($url)->response()->getBody();
                        self::assertStringContainsString(lang('Prescription.expiry_invalid', [], $locale), $html);
                    }
                    $retry['expiry_date'] = $edit ? '2028-02-29' : ($locale === 'ar' ? '29/02/2028' : '02/29/2028');
                    $response = $this->submit($post,$retry);
                    $after = $read();
                    self::assertCount(count($before)+($edit ? 0 : 1), $after, (string)session('error'));
                    $saved = end($after);
                    if ($edit) self::assertSame($id, $saved['id']);
                    self::assertSame($expected, (string)$saved['patient_id']);
                    self::assertSame($linked ? $visit : '', (string)$saved['source_appointment_id']);
                    self::assertSame('2028-02-29', $saved['expiry_date']);
                    self::assertSame($rows, json_decode($saved['medication_name'],true));
                    self::assertSame($data['instructions'], $saved['instructions']);
                    $response->assertRedirectTo(base_url($edit ? 'prescription' : ($linked ? 'appointment/'.$visit : 'patient/'.$expected)));
                    if ($edit) {
                        unset($retry['expiry_date']);
                        $retry['instructions'] .= ' omitted date';
                        $this->submit($post,$retry)->assertRedirect();
                        $all = $read();
                        self::assertSame($retry['instructions'], end($all)['instructions']);
                        self::assertSame($saved['expiry_date'], end($all)['expiry_date']);
                    }
                }
            }
        }
    }

    public function testAttributedCreateEditAndPrint(): void
    {
        $one = ['name'=>'أول <Rx>', 'dosage'=>'Dose & 1', 'frequency'=>'F<1', 'duration'=>'D>1'];
        $two = ['name'=>'Second & ثان', 'dosage'=>'Dose <2>', 'frequency'=>'F&2', 'duration'=>'D<2'];
        $data = ['patient_id'=>(string)$this->patient, 'treating_user_id'=>(string)$this->providers[0],
            'instructions'=>'Take after meals for seven days', 'prescribed_date'=>'2026-12-01',
            'expiry_date'=>'2026-12-31', 'medicines'=>[1=>$one,3=>$two]];
        $this->db->table('patients')->insert(['clinic_id'=>$this->otherClinic,'patient_id'=>$this->prefix.'b',
            'first_name'=>'Other','last_name'=>'Patient','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $foreign = (string)$this->db->insertID();
        $this->submit('/prescription/store', ['patient_id'=>$foreign] + $data)->assertRedirect();
        self::assertSame('Selected patient does not belong to the active clinic.', session()->getFlashdata('error'));
        $create = $this->submit('/prescriptions/store', $data);
        $create->assertRedirect();
        self::assertSame('Prescription has been created successfully!', session()->getFlashdata('success'), (string)session()->getFlashdata('error'));
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->get()->getRowArray();
        $row = $read();
        self::assertSame(1, $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->countAllResults());
        self::assertSame($this->providers[0], (int)$row['treating_user_id']);
        self::assertNotEmpty($row['treating_name_snapshot']);
        self::assertSame([$one,$two], json_decode($row['medication_name'],true));
        $id = $row['id'];
        $data['instructions'] = 'Verified active clinic update instructions';
        $data['medicines'] = [3=>$two];
        $data['original_treating_user_id'] = $data['treating_user_id'];
        $data['status'] = 'active';
        $this->submit("/prescriptions/$id/update", ['patient_id'=>$foreign] + $data)->assertRedirect();
        self::assertSame('Selected patient does not belong to the active clinic.', session()->getFlashdata('error'));
        self::assertSame($row, $read());
        $this->submit("/prescription/$id/update", $data)->assertRedirect();
        self::assertSame('Prescription has been updated successfully!', session()->getFlashdata('success'), (string)session()->getFlashdata('error'));
        self::assertSame($data['instructions'], $read()['instructions']);
        self::assertSame($row['treating_name_snapshot'], $read()['treating_name_snapshot']);
        self::assertSame([$two], json_decode($read()['medication_name'],true));

        foreach (['en','ar'] as $locale) {
            foreach ([
                [[$two], [$two]],
                [[1=>$two], [$two]],
                [[7=>$two,4=>$one], [$two,$one]],
                [$one, [$one]],
                [$two['name'], [$two]],
            ] as [$form, $expected]) {
                $this->login($locale);
                $raw = is_string($form) ? $form : json_encode($form);
                $this->db->table('prescriptions')->where('id',$id)->update(['medication_name'=>$raw,
                    'dosage'=>$two['dosage'],'frequency'=>$two['frequency'],'duration'=>$two['duration']]);
                $live = $this->submit("/prescription/$id/print", ['print_request'=>bin2hex(random_bytes(16))]);
                $live->assertStatus(200);
                $html = $live->response()->getBody();
                foreach ([
                    'Prescription.patient_id' => $this->prefix,
                    'Studio.visit_resource' => $row['treating_name_snapshot'],
                    'Prescription.created_by' => 'Operator Doctor',
                ] as $label => $value) {
                    self::assertStringContainsString('<dt>'.esc(lang($label, [], $locale)).'</dt><dd><bdi>'.esc($value).'</bdi></dd>', $html);
                }
                self::assertStringContainsString('lang="'.$locale.'"', $html);
                self::assertSame(count($expected)+1, substr_count($html,'<section>'));
                $detail = $this->get("/prescription/$id")->response()->getBody();
                $edit = $this->get("/prescription/$id/edit")->response()->getBody();
                if (count($expected) === 1) {
                    $removed = $expected[0] === $one ? $two : $one;
                    self::assertStringNotContainsString(esc($removed['name']), $html);
                }
                $offset = 0;
                foreach ($expected as $medicine) {
                    foreach ($medicine as $field) {
                        $pos = strpos($html, esc($field), $offset);
                        self::assertNotFalse($pos, $field);
                        $offset = $pos + 1;
                        self::assertStringContainsString(esc($field), $detail);
                        self::assertStringContainsString(esc($field,'attr'), $edit);
                    }
                }
                $file = $this->db->table('file_attachments')->where(['clinic_id'=>$this->clinic,'entity_id'=>$id,
                    'purpose'=>'prescription_print'])->orderBy('id','DESC')->get()->getRowArray();
                self::assertNotEmpty($file);
                $archive = file_get_contents(WRITEPATH.'uploads/'.$file['file_path']);
                self::assertSame(str_replace('<script>window.print()</script>', '', $html), $archive);
                $download = $this->get('/file/download/'.$file['id'])->response();
                self::assertInstanceOf(\CodeIgniter\HTTP\DownloadResponse::class, $download);
                ob_start();
                $download->sendBody();
                self::assertSame($archive, ob_get_clean());
                self::assertSame($raw, $read()['medication_name']);
            }
        }
        $this->submit("/prescription/remove/$id", [])->assertRedirect();
        self::assertSame(0, $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->where('deleted_at',null)->countAllResults());
    }
}
