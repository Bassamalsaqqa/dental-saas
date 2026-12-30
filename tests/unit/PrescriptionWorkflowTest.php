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
        return $this->withSession()->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,
            'X-CSRF-TOKEN'=>$hash])->post($url, $data + [$config->tokenName=>$hash]);
    }

    private function prescriptionRevision(int|string $id): string
    {
        $page = $this->withSession()->withHeaders([])->get("/prescription/$id/edit");
        $page->assertOK();
        self::assertSame(1, preg_match('/name="record_revision" value="([a-f0-9]{64})"/', $page->getBody(), $match));
        return $match[1];
    }

    private function retryHtml(string $location, string $path, string $extraQuery = ''): string
    {
        self::assertMatchesRegularExpression('#^'.preg_quote(base_url($path), '#').'\?retry=[a-f0-9]{32}$#D', $location);
        $page = $this->withSession()->get(parse_url($location, PHP_URL_PATH).'?'.parse_url($location, PHP_URL_QUERY).$extraQuery);
        $page->assertStatus(200);
        return $page->response()->getBody();
    }

    public function testQuickPrescriptionValidationRetainsOnlyAnAuthorizedPatient(): void
    {
        $this->db->table('patients')->insert(['clinic_id'=>$this->otherClinic,
            'patient_id'=>$this->prefix.'Foreign', 'first_name'=>'Foreign', 'last_name'=>'Sentinel',
            'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $foreign = $this->db->insertID();
        $form = [
            'source_modal'=>'studio_prescription_create', 'prescribed_date'=>'2026-12-02',
            'expiry_date'=>'2026-12-31', 'instructions'=>'A&B', 'treating_user_id'=>(string)$this->providers[0],
            'medicines'=>[['name'=>'A & B', 'dosage'=>'Dose', 'frequency'=>'Once', 'duration'=>'Week']],
        ];
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            foreach ([$this->patient, $foreign] as $patient) {
                // A page in another tab must not become the target of the quick form.
                session()->set('_ci_previous_url', base_url('patient/' . $this->patient));
                $response = $this->submit('/prescription/store', $form + ['patient_id'=>(string)$patient]);
                $html = $this->retryHtml($response->getRedirectUrl(), 'prescriptions');
                self::assertStringContainsString('data-open-on-load="true"', $html);
                self::assertStringContainsString('>A&amp;B</textarea>', $html);
                self::assertStringContainsString('value="'.esc('A & B', 'attr').'"', $html);
                self::assertStringNotContainsString('Foreign Sentinel', $html);
                $dom = new \DOMDocument();
                $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
                $selected = (new \DOMXPath($dom))->evaluate('string(//dialog[@id="prescription-create-dialog"]//select[@name="patient_id"]/option[@selected]/@value)');
                self::assertSame($patient === $this->patient ? (string)$this->patient : '', $selected);
                self::assertSame(0, $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->countAllResults());
            }
        }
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
                $form = $path.($edit ? '/edit' : '/create');
                $evidence = $edit ? ['record_revision'=>$this->prescriptionRevision($before['id']), 'original_patient_id'=>(string)$before['patient_id']] : [];
                foreach (['Deleted','Foreign','Chosen'] as $name) {
                    $failure = $this->submit($post, ['patient_id'=>$ids[$name]] + $evidence + $data);
                    self::assertSame($before, $read());
                    $html = $this->retryHtml($failure->getRedirectUrl(), $form, '&patient_id='.$this->patient);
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
                $this->submit($post, ['instructions'=>'Use after meals',
                    'patient_id'=>$edit ? $ids['Chosen'] : (string)$this->patient] + $evidence + $data)->assertRedirect();
                self::assertNotNull($read(), (string)session()->getFlashdata("error").json_encode(session()->getFlashdata("errors")));
                self::assertSame($edit ? (int)$ids['Chosen'] : $this->patient, (int)$read()['patient_id']);
                self::assertSame([$medicine], json_decode($read()['medication_name'], true));
            }
            $record = $read();
            $path = '/prescription/'.$record['id'];
            $editData = ['record_revision'=>$this->prescriptionRevision($record['id']), 'original_patient_id'=>(string)$record['patient_id']] + $data;
            $first = $this->submit($path.'/update', $editData);
            $opened = $this->retryHtml($first->getRedirectUrl(), $path.'/edit');
            $doc = new \DOMDocument();
            $doc->loadHTML($opened, LIBXML_NONET | LIBXML_NOERROR);
            $original = (new \DOMXPath($doc))->evaluate('string(//form[@id="prescription-form"]//input[@name="original_patient_id"]/@value)');
            $rejected = $this->submit($path.'/update', $editData);
            $rejected->assertRedirect();
            $location = $rejected->getRedirectUrl();
            self::assertSame($path.'/edit', parse_url($location, PHP_URL_PATH));
            // An authorized reassignment in another tab invalidates this edit, even without a visit.
            $this->submit($path.'/update', ['instructions'=>'Different patient instructions',
                'patient_id'=>(string)$this->patient] + $editData)->assertRedirect();
            self::assertSame($this->patient, (int)$read()['patient_id']);
            $moved = $read();
            try {
                $this->withSession()->get($path.'/edit?'.parse_url($location, PHP_URL_QUERY));
                self::fail('The reassigned prescription accepted a retry for the previous patient');
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
                self::assertSame(404, $e->getCode());
                self::assertSame('Prescription not found', $e->getMessage());
            }
            // Neither an earlier tab nor an invalid pre-release form may obtain a retry for the new owner.
            self::assertSame((string)$record['patient_id'], $original);
            $writer = new \App\Models\PrescriptionModel($this->db);
            foreach ([['original_patient_id'=>$original, 'instructions'=>'Must never commit'], []] as $prior) {
                $keys = session()->getTempKeys();
                try {
                    $this->submit($path.'/update', $prior + $data);
                    self::fail('A stale prescription submission was accepted');
                } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
                    self::assertSame(404, $e->getCode());
                }
                self::assertSame($keys, session()->getTempKeys());
                // Exercise the locked writer independently of the controller's pre-validation check.
                try {
                    $writer->updateForPatient($this->clinic, (int)$record['id'], [
                        'patient_id'=>$record['patient_id'], 'instructions'=>'Must roll back',
                    ], $prior + $data);
                    self::fail('The locked writer accepted a stale patient');
                } catch (\App\Libraries\RecordChanged) {
                    // Even a direct writer may not save without the reviewed prescription.
                }
                self::assertSame(0, $this->db->transDepth);
                self::assertSame($moved, $read());
            }
            $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->delete();
        }
    }

    public function testPrescriptionEditRejectsStaleMedicinesAndDoesNotRebindValidationDraft(): void
    {
        $this->login();
        $form = ['patient_id'=>(string)$this->patient, 'treating_user_id'=>(string)$this->providers[0],
            'prescribed_date'=>'2026-12-01', 'expiry_date'=>'2026-12-31', 'instructions'=>'Original instructions',
            'medicines'=>[['name'=>'Original','dosage'=>'Dose','frequency'=>'Once','duration'=>'One day']]];
        $this->submit('/prescription/store', $form)->assertRedirect();
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id', $this->clinic)->get()->getRowArray();
        $before = $read();
        $id = (int)$before['id'];
        $path = "/prescription/$id";
        $reviewed = $this->prescriptionRevision($id);
        $form += ['status'=>'active', 'original_patient_id'=>$form['patient_id'],
            'original_treating_user_id'=>$form['treating_user_id']];
        $returnTo = "patient/$this->patient?tab=prescriptions";
        $retry = $this->submit("$path/update", [
            'instructions'=>'Short', 'record_revision'=>$reviewed, 'return_to'=>$returnTo,
            'treating_user_id'=>(string)$this->providers[1],
        ] + $form);
        $medicines = $form['medicines'];
        $medicines[0]['name'] = 'Replacement';
        $this->db->table('prescriptions')->where(['id'=>$id, 'clinic_id'=>$this->clinic])->update([
            'medication_name'=>json_encode($medicines), 'updated_at'=>$before['updated_at'],
        ]);
        $changed = $read();
        self::assertSame($before['updated_at'], $changed['updated_at']);
        $location = $retry->getRedirectUrl();
        service('superglobals')->setGlobalArray('post', []);
        $html = $this->retryHtml($location, "$path/edit");
        self::assertStringContainsString(lang('Studio.recordNeedsReview'), $html);
        self::assertStringContainsString('tabindex="-1" autofocus', $html);
        self::assertStringContainsString('value="Replacement"', $html);
        self::assertStringNotContainsString('>Short</textarea>', $html);

        // The first GET consumed its token. Switching languages must open a fresh review.
        $doc = new \DOMDocument();
        $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
        $switch = (new \DOMXPath($doc))->evaluate('string(//a[@class="language-switch"]/@href)');
        self::assertSame('/language/switch/ar', parse_url($switch, PHP_URL_PATH));
        $redirect = $this->withSession()->withHeaders([])->get('language/switch/ar?'.parse_url($switch, PHP_URL_QUERY));
        $redirect->assertRedirect();
        self::assertNotSame($location, $redirect->getRedirectUrl());
        $arabic = $this->retryHtml($redirect->getRedirectUrl(), "$path/edit");
        self::assertStringContainsString('lang="ar" dir="rtl"', $arabic);
        self::assertStringContainsString(lang('Studio.recordNeedsReview', [], 'ar'), $arabic);
        self::assertStringContainsString('tabindex="-1" autofocus', $arabic);
        $current = $this->controls($arabic, $form['patient_id'], 'Synthetic Patient', false, $form['expiry_date']);
        self::assertSame($form['patient_id'], $current['original_patient_id']);
        self::assertSame($form['treating_user_id'], $current['original_treating_user_id']);
        self::assertSame($form['treating_user_id'], $current['treating_user_id']);
        self::assertSame($form['instructions'], $current['instructions']);
        self::assertSame($medicines, $current['medicines']);
        self::assertSame($returnTo, $current['return_to']);
        self::assertSame(\App\Models\PrescriptionModel::editRevision($changed), $current['record_revision']);
        self::assertSame($changed, $read());

        foreach ([[], ['record_revision'=>[$reviewed]], ['record_revision'=>$reviewed]] as $evidence) {
            $this->submit("$path/update", $evidence + $form)->assertRedirectTo(base_url("$path/edit"));
            self::assertSame(lang('Studio.recordNeedsReview'), session()->getFlashdata('error'));
            self::assertSame($changed, $read());
        }

        // Simulate another edit after controller validation but before the model acquired its lock.
        $reviewed = $this->prescriptionRevision($id);
        $this->db->table('prescriptions')->where(['id'=>$id, 'clinic_id'=>$this->clinic])->update([
            'instructions'=>'Newer instructions', 'updated_at'=>$changed['updated_at'],
        ]);
        $latest = $read();
        try {
            (new \App\Models\PrescriptionModel($this->db))->updateForPatient($this->clinic, $id,
                ['patient_id'=>$this->patient, 'instructions'=>'Stale instructions'], ['record_revision'=>$reviewed] + $form,
                static fn() => self::fail('Stale edit reached audit'));
            self::fail('Stale instructions were saved');
        } catch (\App\Libraries\RecordChanged) {
            self::assertSame(0, $this->db->transDepth);
            self::assertSame($latest, $read());
        }
    }

    public function testUnmatchedPrescriptionKeepsCorrectionPickerWithoutDisclosingPatient(): void
    {
        $this->login();
        $this->db->table('patients')->insert(['clinic_id'=>$this->otherClinic, 'patient_id'=>$this->prefix.'foreign',
            'first_name'=>'Foreign','last_name'=>'Sentinel','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $foreign = (string)$this->db->insertID();
        $data = ['patient_id'=>(string)$this->patient, 'treating_user_id'=>(string)$this->providers[0],
            'prescribed_date'=>'2026-12-01', 'expiry_date'=>'2026-12-31', 'instructions'=>'Original instructions',
            'medicines'=>[['name'=>'One','dosage'=>'Dose','frequency'=>'Once','duration'=>'One day']]];
        $this->submit('/prescription/store', $data)->assertRedirect();
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->get()->getRowArray();
        $id = $read()['id'];
        $this->db->table('prescriptions')->where(['clinic_id'=>$this->clinic,'id'=>$id])->update(['patient_id'=>$foreign]);
        $before = $read();
        self::assertSame($foreign, (string)$before['patient_id']);
        $path = "/prescription/$id";
        $evidence = static function (string $html) use ($foreign): string {
            $doc = new \DOMDocument();
            $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
            $xpath = new \DOMXPath($doc);
            $form = '//form[@id="prescription-form"]';
            self::assertStringNotContainsString('Foreign Sentinel', $html);
            self::assertSame(0, $xpath->query($form.'//input[@name="record_revision"]')->length);
            self::assertSame(0, $xpath->query($form.'//input[@name="original_patient_id" or @name="patient_id"]')->length);
            self::assertSame(1, $xpath->query($form.'//select[@name="patient_id" and @required]')->length);
            self::assertSame(0, $xpath->query($form.'//select[@name="patient_id"]/option[@value="'.$foreign.'"]')->length);
            $token = $xpath->evaluate('string('.$form.'//input[@name="unmatched_patient"]/@value)');
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $token);
            return $token;
        };
        $edit = $this->withSession()->get($path.'/edit');
        $edit->assertOK();
        $token = $evidence($edit->getBody());
        $data += ['status'=>'active', 'original_treating_user_id'=>$data['treating_user_id']];
        try {
            $this->submit($path.'/update', ['original_patient_id'=>$foreign, 'instructions'=>'Short'] + $data);
            self::fail('A guessed foreign patient ID was accepted as evidence');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
        }
        $invalid = $this->submit($path.'/update', ['unmatched_patient'=>$token, 'instructions'=>'Short'] + $data);
        $html = $this->retryHtml($invalid->getRedirectUrl(), $path.'/edit');
        self::assertStringContainsString('value="'.$this->patient.'" selected>Synthetic Patient', $html);
        $next = $evidence($html);
        self::assertNotSame($token, $next);

        // A local selection cannot waive the writer's existing lock on both patients.
        $blocked = $this->submit($path.'/update', ['unmatched_patient'=>$next] + $data);
        $html = $this->retryHtml($blocked->getRedirectUrl(), $path.'/edit');
        self::assertStringContainsString(lang('DoctorScheduleSettings.clinicalFailure'), $html);
        $stale = $evidence($html);
        self::assertSame($before, $read());
        $this->db->table('prescriptions')->where(['id'=>$id, 'clinic_id'=>$this->clinic])
            ->update(['instructions'=>'Changed while unmatched']);
        $this->submit($path.'/update', ['unmatched_patient'=>$stale] + $data)->assertRedirectTo(base_url($path.'/edit'));
        self::assertSame(lang('Studio.recordNeedsReview'), session()->getFlashdata('error'));
        $evidence($this->withSession()->get($path.'/edit')->getBody());
        self::assertSame('Changed while unmatched', $read()['instructions']);
    }

    /** Read successful controls from the rejected form, including hidden attribution evidence. */
    private function controls(string $html, string $patient, string $name, bool $linked, string $expiry = ''): array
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
        self::assertSame($expiry, $values['expiry_date']);
        self::assertSame($expiry === '' ? 1 : 0, $xpath->query('.//input[@name="expiry_date" and @required and @aria-invalid="true" and @autofocus]', $form)->length);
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
        $data['record_revision'] = $this->prescriptionRevision($rows[0]['id']);
        $this->submit($url, $data + ['expiry_date'=>'29/02/2028'])->assertRedirect();
        self::assertSame('2028-02-29', $read()[0]['expiry_date']);
        $data['instructions'] = 'Changed without expiry';
        $data['record_revision'] = $this->prescriptionRevision($rows[0]['id']);
        $this->submit($url, $data)->assertRedirect();
        $after = $read();
        self::assertCount(1, $after);
        self::assertSame($rows[0]['id'], $after[0]['id']);
        self::assertSame($data['instructions'], $after[0]['instructions']);
        self::assertSame('2028-02-29', $after[0]['expiry_date']);
    }

    public function testInterleavedPrescriptionRetriesKeepPatientVisitAndMedicinesTogether(): void
    {
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic, 'patient_id'=>$this->prefix.'b',
            'first_name'=>'Second', 'last_name'=>'Patient', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $second = (int) $this->db->insertID();
        $forms = [];
        foreach ([$this->patient, $second] as $index => $patient) {
            $booked = $this->providers[$index];
            $this->db->table('appointments')->insert($this->payload([
                'patient_id'=>$patient, 'provider_user_id'=>$booked,
            ]) + ['clinic_id'=>$this->clinic, 'appointment_id'=>'RX'.bin2hex(random_bytes(6)), 'created_by'=>$this->actor]);
            $visit = (string) $this->db->insertID();
            $forms[] = [
                'patient_id'=>(string) $patient, 'appointment_id'=>$visit, 'return_to'=>'appointment/'.$visit,
                'source_provider_user_id'=>(string) $booked, 'source_schedule_revision'=>'0',
                'treating_user_id'=>(string) $this->providers[2 + $index],
                'prescribed_date'=>'2026-12-01', 'expiry_date'=>'', 'instructions'=>"Instructions for case $index",
                'medicines'=>[['name'=>"SyntheticRx$index", 'dosage'=>'A & B', 'frequency'=>'Daily', 'duration'=>'Week']],
            ];
            $url = "prescription/create?patient_id=$patient&appointment_id=$visit";
            $this->withSession()->get($url)->assertOK();
        }
        [$a, $b] = $forms;
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        session()->set('_ci_previous_url', base_url($url));
        $rejectedA = $this->submit('/prescription/store', $a)->getRedirectUrl();
        $other = $this->withSession()->get($url)->response()->getBody();
        self::assertStringContainsString('Second Patient', $other);
        self::assertStringNotContainsString('SyntheticRx0', $other);
        self::assertStringNotContainsString(lang('Prescription.expiry_required'), $other);

        // B's stale booking failure and an unrelated form's flash are both pending when A follows its redirect.
        $rejectedB = $this->submit('/prescription/store', ['expiry_date'=>'2027-01-01','source_schedule_revision'=>'1'] + $b)
            ->getRedirectUrl();
        self::assertSame([], $read());
        $unrelated = ['post'=>['source_modal'=>'studio_prescription_create', 'instructions'=>'Unrelated text',
            'patient_id'=>$second, 'treating_user_id'=>$b['treating_user_id'], 'medicines'=>$b['medicines']]];
        session()->set(['_ci_old_input'=>$unrelated, 'errors'=>['expiry_date'=>'Unrelated validation'], 'error'=>'Unrelated failure']);
        $html = $this->retryHtml($rejectedA, 'prescription/create');
        self::assertStringNotContainsString('Unrelated', $html);
        self::assertStringNotContainsString('SyntheticRx1', $html);
        self::assertStringNotContainsString(lang('DoctorScheduleSettings.changedVisit'), $html);
        self::assertSame($unrelated, session('_ci_old_input'));
        self::assertSame('Unrelated failure', session('error'));
        $retry = $this->controls($html, $a['patient_id'], 'Synthetic Patient', true);
        foreach ($a as $key => $value) self::assertSame($value, $retry[$key], $key);
        $retry['expiry_date'] = '2027-01-02';
        $this->submit('/prescription/store', $retry)->assertRedirectTo(base_url($a['return_to']));
        $saved = $read();
        self::assertCount(1, $saved);
        self::assertSame($a['patient_id'], (string) $saved[0]['patient_id']);
        self::assertSame($a['appointment_id'], (string) $saved[0]['source_appointment_id']);
        self::assertSame($a['treating_user_id'], (string) $saved[0]['treating_user_id']);
        self::assertSame('0', (string) $saved[0]['source_schedule_revision']);
        self::assertSame($a['medicines'], json_decode($saved[0]['medication_name'], true));
        self::assertSame($a['instructions'], $saved[0]['instructions']);

        $html = $this->retryHtml($rejectedB, 'prescription/create');
        self::assertStringContainsString(lang('DoctorScheduleSettings.changedVisit'), $html);
        self::assertStringNotContainsString('Unrelated', $html);
        $review = $this->controls($html, $b['patient_id'], 'Second Patient', true, '2027-01-01');
        self::assertSame($b['appointment_id'], $review['appointment_id']);
        self::assertSame($b['source_provider_user_id'], $review['treating_user_id']);
        self::assertSame('0', $review['source_schedule_revision']);
        self::assertSame($b['medicines'], $review['medicines']);

        // A submitted patient/visit mismatch must never reappear under the appointment's patient.
        $mismatch = $this->submit('/prescription/store', ['patient_id'=>$b['patient_id']] + $a)->getRedirectUrl();
        self::assertSame($saved, $read());
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->retryHtml($mismatch, 'prescription/create');
    }

    public function testPrescriptionSaveCannotReturnToThePreviouslySelectedPatient(): void
    {
        $this->login('en');
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic, 'patient_id'=>$this->prefix.'b',
            'first_name'=>'Selected', 'last_name'=>'Patient', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor]);
        $patient = (string) $this->db->insertID();
        $original = "patient/$this->patient?tab=prescriptions";
        $page = $this->withSession()->get('/prescription/create?patient_id='.$this->patient.'&return_to='.rawurlencode($original));
        $page->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $target = (new \DOMXPath($doc))->evaluate('string(//form[@id="prescription-form"]//input[@name="return_to"]/@value)');
        self::assertSame($original, $target);
        $input = ['patient_id'=>$patient, 'treating_user_id'=>(string) $this->providers[2], 'return_to'=>$target,
            'prescribed_date'=>'2026-12-01', 'expiry_date'=>'2027-01-03', 'instructions'=>'Synthetic instructions',
            'medicines'=>[['name'=>'Example', 'dosage'=>'Dose', 'frequency'=>'Daily', 'duration'=>'Week']]];
        $response = $this->submit('/prescription/store', $input);
        $rows = $this->db->table('prescriptions')->where('clinic_id', $this->clinic)->get()->getResultArray();
        self::assertCount(1, $rows);
        self::assertSame($patient, (string) $rows[0]['patient_id']);
        $response->assertRedirectTo(base_url('prescription'));
        $post = '/prescription/'.$rows[0]['id'].'/update';
        $input += ['original_patient_id'=>$patient, 'original_treating_user_id'=>$input['treating_user_id'], 'status'=>'active'];
        $input['instructions'] = 'Updated synthetic instructions';
        $input['record_revision'] = $this->prescriptionRevision($rows[0]['id']);
        $this->submit($post, $input)->assertRedirectTo(base_url('prescription'));
        $input['return_to'] = "patients/$this->patient?tab=prescriptions";
        $input['instructions'] = 'Updated synthetic prescription';
        $input['record_revision'] = $this->prescriptionRevision($rows[0]['id']);
        $this->submit($post, $input)->assertRedirectTo(base_url('prescription'));
        $input['return_to'] = "patients/$patient?tab=prescriptions";
        $input['instructions'] = 'Current synthetic instructions';
        $input['record_revision'] = $this->prescriptionRevision($rows[0]['id']);
        $this->submit($post, $input)->assertRedirectTo(base_url($input['return_to']));
        self::assertSame($input['instructions'], $this->db->table('prescriptions')
            ->where(['clinic_id'=>$this->clinic,'patient_id'=>$patient])->get()->getRow('instructions'));
    }

    public function testVisitFreeRetryCannotAcquireAnAppointmentFromTheUrl(): void
    {
        $this->db->table('appointments')->insert($this->payload() + ['clinic_id'=>$this->clinic,
            'appointment_id'=>'RX'.bin2hex(random_bytes(6)), 'created_by'=>$this->actor]);
        $visit = (string) $this->db->insertID();
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->get()->getResultArray();
        $unlinked = [
            'patient_id'=>(string) $this->patient, 'treating_user_id'=>(string) $this->providers[2],
            'return_to'=>"patient/$this->patient?tab=prescriptions", 'prescribed_date'=>'2026-12-01', 'expiry_date'=>'2027-01-03',
            'instructions'=>'Unlinked instructions',
            'medicines'=>[['name'=>'UnlinkedRx', 'dosage'=>'Dose', 'frequency'=>'Daily', 'duration'=>'Week']],
        ];
        session()->set('_ci_previous_url', base_url("prescription/create?patient_id=$this->patient&appointment_id=$visit"));
        $failure = $this->submit('/prescription/store', ['treating_user_id'=>(string) $this->actor] + $unlinked);
        self::assertSame([], $read());
        $html = $this->retryHtml($failure->getRedirectUrl(), 'prescription/create', "&patient_id=$this->patient&appointment_id=$visit");
        self::assertStringContainsString(lang('DoctorScheduleSettings.invalidDoctor'), $html);
        $retry = $this->controls($html, $unlinked['patient_id'], 'Synthetic Patient', false, $unlinked['expiry_date']);
        self::assertSame('', $retry['treating_user_id']);
        $retry['treating_user_id'] = $unlinked['treating_user_id'];
        self::assertEquals($unlinked + ['rendered_context'=>\App\Libraries\StudioContext::marker()], $retry);
        $this->submit('/prescription/store', $retry)->assertRedirectTo(base_url($unlinked['return_to']));
        $saved = $read();
        self::assertCount(1, $saved);
        self::assertSame($unlinked['patient_id'], (string) $saved[0]['patient_id']);
        self::assertNull($saved[0]['source_appointment_id']);
        self::assertNull($saved[0]['source_schedule_revision']);
        self::assertSame($unlinked['treating_user_id'], (string) $saved[0]['treating_user_id']);
        self::assertSame($unlinked['medicines'], json_decode($saved[0]['medication_name'], true));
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
                    $url = $edit ? "/prescription/$id/edit" : '/prescription/create';
                    session()->set('_ci_previous_url', base_url($url.($edit ? '' : $query)));
                    $expected = $linked || $edit ? (string)$this->patient : $chosen;
                    $rows = $edit ? array_reverse($medicines) : $medicines;
                    $data = ['patient_id'=>$expected, 'treating_user_id'=>(string)$this->providers[0],
                        'prescribed_date'=>'2026-12-01','expiry_date'=>'','medicines'=>[1=>$rows[0],3=>$rows[1]],
                        'instructions'=>'Use after meals & مساءً '.($edit ? 'updated' : 'original')];
                    if ($edit) $data += ['record_revision'=>$this->prescriptionRevision($id), 'original_patient_id'=>(string)end($before)['patient_id'],
                        'original_treating_user_id'=>$data['treating_user_id'],'status'=>'active'];
                    elseif ($linked) $data += ['appointment_id'=>$visit, 'source_schedule_revision'=>'0',
                        'source_provider_user_id'=>$data['treating_user_id']];
                    $failure = $this->submit($post,$data);
                    self::assertSame($before, $read());
                    $html = $this->retryHtml($failure->getRedirectUrl(), $url);
                    self::assertStringContainsString(lang('Prescription.expiry_required', [], $locale), $html);
                    $retry = $this->controls($html, $expected, $expected === $chosen ? 'Chosen Example' : 'Synthetic Patient', $linked);
                    self::assertSame($rows, $retry['medicines']);
                    self::assertSame($data['instructions'], $retry['instructions']);
                    foreach (['tomorrow', '2026-02-30', '2027-02-29', '31/02/2026'] as $invalid) {
                        $retry['expiry_date'] = $invalid;
                        $failure = $this->submit($post, $retry);
                        self::assertSame($before, $read());
                        $html = $this->retryHtml($failure->getRedirectUrl(), $url);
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
                        // A subsequent edit starts with the just-saved patient, including after reassignment.
                        $reopen = $this->withSession()->get($url);
                        $reopen->assertOK();
                        $doc = new \DOMDocument();
                        $doc->loadHTML($reopen->getBody(), LIBXML_NONET | LIBXML_NOERROR);
                        $retry['record_revision'] = (new \DOMXPath($doc))->evaluate('string(//form[@id="prescription-form"]//input[@name="record_revision"]/@value)');
                        $retry['original_patient_id'] = (new \DOMXPath($doc))->evaluate('string(//form[@id="prescription-form"]//input[@name="original_patient_id"]/@value)');
                        self::assertSame($expected, $retry['original_patient_id']);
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

    public function testExpiredClinicCanPrintButCannotChangePrescription(): void
    {
        $data = ['patient_id'=>(string)$this->patient, 'treating_user_id'=>(string)$this->providers[0],
            'instructions'=>'Synthetic instructions', 'prescribed_date'=>'2026-12-01', 'expiry_date'=>'2026-12-31',
            'medicines'=>[['name'=>'Test item', 'dosage'=>'Test dose', 'frequency'=>'Test frequency', 'duration'=>'Test duration']]];
        $this->submit('/prescriptions/store', $data)->assertRedirect();
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->get()->getRowArray();
        $row = $read();
        self::assertNotEmpty($row);
        $path = '/prescription/'.$row['id'];
        $this->withSession()->get("$path/edit")->assertOK();
        $this->expireClinic();
        $page = $this->withSession()->get($path);
        $page->assertOK();
        $page->assertSee(lang('UI.subscriptionReadOnly'));
        $page->assertDontSee("$path/edit");
        $key = ['print_request'=>bin2hex(random_bytes(16))];
        $this->submit("$path/print", $key)->assertSee('Test item');
        $this->submit("$path/print", $key)->assertOK();
        $files = $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->get()->getResultArray();
        self::assertCount(1, $files);
        $this->assertArchivedDownload($files[0]);
        try {
            $this->submit("$path/update", $data)->assertStatus(404);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
        }
        self::assertSame($row, $read());
    }

    public function testAttributedCreateEditAndPrint(): void
    {
        $directory = function (): array {
            $page = $this->submit('/prescription/get-prescriptions', ['draw'=>'1','start'=>'0','length'=>'10']);
            $page->assertStatus(200);
            $data = json_decode($page->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('error', $data);
            return $data['data'];
        };
        self::assertSame([], $directory());
        $one = ['name'=>'أول <Rx>', 'dosage'=>'Dose & 1', 'frequency'=>'F<1', 'duration'=>'D>1'];
        $two = ['name'=>'Second & ثان', 'dosage'=>'Dose <2>', 'frequency'=>'F&2', 'duration'=>'D<2'];
        $data = ['patient_id'=>(string)$this->patient, 'treating_user_id'=>(string)$this->providers[0],
            'instructions'=>'Take after meals for seven days', 'prescribed_date'=>'2026-12-01',
            'expiry_date'=>'2026-12-31', 'medicines'=>[1=>$one,3=>$two]];
        $this->db->table('patients')->insert(['clinic_id'=>$this->otherClinic,'patient_id'=>$this->prefix.'b',
            'first_name'=>'Other','last_name'=>'Patient','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $foreign = (string)$this->db->insertID();
        $rejected = $this->submit('/prescription/store', ['patient_id'=>$foreign] + $data);
        self::assertStringContainsString('Selected patient does not belong to the active clinic.', $this->retryHtml($rejected->getRedirectUrl(), 'prescription/create'));
        $originalData = $data;
        $create = $this->submit('/prescriptions/store', $data);
        $create->assertRedirect();
        self::assertSame('Prescription has been created successfully!', session()->getFlashdata('success'), (string)session()->getFlashdata('error'));
        $read = fn() => $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->get()->getRowArray();
        $row = $read();
        self::assertSame(1, $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->countAllResults());
        self::assertSame($this->providers[0], (int)$row['treating_user_id']);
        self::assertNotEmpty($row['treating_name_snapshot']);
        self::assertSame([$one,$two], json_decode($row['medication_name'],true));
        self::assertCount(1, $directory());
        $id = $row['id'];
        $data['instructions'] = 'Verified active clinic update instructions';
        $data['medicines'] = [3=>$two];
        $data['original_treating_user_id'] = $data['treating_user_id'];
        $data['original_patient_id'] = (string)$row['patient_id'];
        $data['record_revision'] = $this->prescriptionRevision($id);
        $data['status'] = 'active';
        $data['return_to'] = "prescription/$id";
        $hidden = 'name="return_to" value="'.$data['return_to'].'"';
        $page = $this->withSession()->get("/prescription/$id/edit?return_to=prescription%2F$id");
        $page->assertOK();
        self::assertStringContainsString($hidden, html_entity_decode($page->getBody()));
        $rejected = $this->submit("/prescriptions/$id/update", ['patient_id'=>$foreign] + $data);
        $retry = $this->retryHtml($rejected->getRedirectUrl(), "prescription/$id/edit");
        self::assertStringContainsString('Selected patient does not belong to the active clinic.', $retry);
        self::assertStringContainsString($hidden, html_entity_decode($retry));
        self::assertSame($row, $read());
        if ($this->db->tableExists('clinical_versions')) {
            $versions = fn() => $this->db->table('clinical_versions')->where([
                'clinic_id'=>$this->clinic,'record_kind'=>'prescription','record_id'=>$id,
            ])->countAllResults();
            self::assertSame(0,$versions());
            try {
                (new \App\Models\PrescriptionModel($this->db))->updateForPatient($this->clinic, (int)$id,
                    ['patient_id'=>$this->patient,'instructions'=>'Rollback this version'], $data,
                    static function () use ($versions) {
                        self::assertSame(1,$versions());
                        return false;
                    });
                self::fail('Failed audit committed');
            } catch (\DomainException) {
                self::assertSame(0,$versions());
                self::assertSame($row,$read());
            }
        }
        $this->submit("/prescription/$id/update", $data)->assertRedirectTo(base_url($data['return_to']));
        self::assertSame('Prescription has been updated successfully!', session()->getFlashdata('success'), (string)session()->getFlashdata('error'));
        self::assertSame($data['instructions'], $read()['instructions']);
        if ($this->db->tableExists('clinical_versions')) {
            $page = $this->withSession()->get("/prescription/$id?versions=1");
            $page->assertOK();
            $html = $page->response()->getBody();
            self::assertStringContainsString('Take after meals for seven days', $html);
            self::assertStringContainsString('أول &lt;Rx&gt;', $html);
            self::assertStringNotContainsString('أول <Rx>', $html);
            self::assertStringNotContainsString('Take after meals for seven days',
                $this->withSession()->get("/prescription/$id")->response()->getBody());
        }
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
        // Printing has attached evidence. Only an unprinted record may be removed.
        self::assertStringNotContainsString('id="rx-delete"', $this->get("/prescription/$id")->response()->getBody());
        $printed = $read();
        $this->submit('/prescriptions/store', $originalData)->assertRedirect();
        $id = (int) $this->db->table('prescriptions')->where('clinic_id', $this->clinic)
            ->where('id !=', $printed['id'])->get()->getRow('id');
        self::assertGreaterThan(0, $id);
        $read = fn() => $this->db->table('prescriptions')->where(['clinic_id'=>$this->clinic,'id'=>$id])->get()->getRowArray();
        $path = "/prescription/$id";
        $revision = $this->reviewedRevision($path, 'rx-delete');
        $probe = \Config\Database::connect('tests', false);
        $probe->table('patients')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->prefix.'Second',
            'first_name'=>'Second', 'last_name'=>'Example', 'gender'=>'other', 'status'=>'active', 'created_by'=>$this->actor,
        ]);
        $second = (int) $probe->insertID();
        $scope = ['clinic_id'=>$this->clinic,'id'=>$id];
        self::assertNotSame($second, (int) $read()['patient_id']);
        $probe->table('prescriptions')->where($scope)->update(['patient_id'=>$second]);
        $moved = $read();
        $deletions = fn() => $probe->table('activity_logs')->where([
            'clinic_id'=>$this->clinic, 'entity_type'=>'prescription', 'entity_id'=>$id, 'action'=>'delete',
        ])->countAllResults();
        foreach (['', $revision] as $submitted) {
            $rejected = $this->deleteReviewed($path, $submitted);
            $rejected->assertStatus(409);
            $rejected->assertJSONFragment(['requires_review'=>true, 'success'=>false]);
            self::assertSame($moved, $read());
            self::assertSame(0, $deletions());
        }
        $this->submit("/prescription/remove/$id", ['record_revision'=>$revision])->assertRedirectTo(base_url("prescription/$id"));
        self::assertSame($moved, $read());
        $current = $this->reviewedRevision($path, 'rx-delete');
        self::assertNotSame($revision, $current);
        $this->submit("/prescription/remove/$id", ['record_revision'=>$current])->assertRedirect();
        self::assertSame(1, $deletions());
        self::assertSame([$printed], $this->db->table('prescriptions')->where('clinic_id',$this->clinic)->where('deleted_at',null)->get()->getResultArray());
    }
}
