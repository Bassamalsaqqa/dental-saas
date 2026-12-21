<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ContractDocumentJournal;
use App\Services\ContractSigningService;
use CodeIgniter\CLI\CLI;
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\Test\Mock\MockInputOutput;
use CodeIgniter\Test\TestResponse;
use Tests\Support\PhaseBFixture;

require_once dirname(__DIR__) . '/_support/PhaseBFixture.php';

/** J18. Only the administrator supervisor's private synthetic database and empty signing store. */
final class ContractConsentWorkflowTest extends PhaseBFixture
{
    private const SIGNER = 'Synthetic Signer موافقة';
    private const TERMS = 'Synthetic consent شروط تجريبية';
    private const ITEM = 'Synthetic procedure إجراء تجريبي';
    private const CHART = '<svg xmlns="http://www.w3.org/2000/svg" width="60" height="30"><text x="2" y="20">J18</text></svg>';

    private int $contract;
    private ContractDocumentJournal $journal;

    protected function setUp(): void
    {
        // PhaseBFixture inserts committed records, so all isolation checks must precede it.
        self::assertContains(dirname(__DIR__) . '/regression/administrator/bootstrap.php', get_included_files());
        self::assertSame('administrator', getenv('PERF_WORKLOAD'));
        self::assertSame(getenv('DENTA_LIVE') . '/runtime/', WRITEPATH);
        \verifyProviderCopy();
        self::assertSame(0700, fileperms(WRITEPATH) & 0777);
        self::assertSame(WRITEPATH . 'uploads', realpath(WRITEPATH . 'uploads'));
        self::assertFalse(is_link(WRITEPATH . 'contract-signing') || file_exists(WRITEPATH . 'contract-signing'));
        self::assertTrue(function_exists('imagecreatefrompng'), 'Signing requires GD with PNG support.');

        parent::setUp();
        $this->journal = new ContractDocumentJournal();
    }

    protected function tearDown(): void
    {
        if (!isset($this->journal)) {
            return;
        }
        try {
            while ($this->db->transDepth > 0) {
                self::assertTrue($this->db->transRollback());
            }
            foreach (['treatment_contract_signatures', 'treatment_contract_items',
                'treatment_contract_odontogram_snapshots', 'treatment_contracts'] as $table) {
                $this->db->table($table)->where('clinic_id', $this->clinic)->delete();
            }
            $this->db->table('file_attachments')->where(['clinic_id' => $this->clinic,
                'entity_type' => 'contract', 'purpose' => 'contract_pdf'])->delete();
        } finally {
            try {
                if (isset($this->contract)) {
                    $this->removeOwnedArtifacts();
                }
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testStaffConsentPreservesReviewedContentAndExactRetry(): void
    {
        [$draft, $input] = $this->presentDraft();
        $url = "/contracts/$this->contract";
        $this->assertViewerDenied($input);
        self::assertSame($draft, $this->evidence());
        self::assertSame([], $this->journal->entries());

        session()->set('_ci_previous_url', base_url('patient/'.($this->patient+1)));
        $blank = $this->submit("$url/sign", ['signature_data' => $this->canvas(false)] + $input);
        $blank->assertRedirectTo(base_url("contracts/$this->contract"));
        $blank->assertSessionHas('error', lang('Kiosk.msgSignatureRequired'));
        self::assertSame($draft, $this->evidence());
        self::assertSame([], $this->journal->entries());

        $this->submit("$url/sign", ['return'=>'examination/9999'] + $input)
            ->assertRedirectTo(base_url("contracts/$this->contract"));
        $signed = $this->evidence();
        $this->assertSigned($signed, $input);
        self::assertSame($draft['items'], $signed['items']);
        self::assertSame($draft['snapshots'], $signed['snapshots']);
        $entries = $this->ownedEntries();
        self::assertCount(1, $entries);
        $entry = reset($entries);
        $this->assertCommitted($entry, $signed);
        $attachment = $signed['attachments'][0];
        $original = file_get_contents($entry['file_path']);
        self::assertSame($attachment['file_hash'], hash('sha256', $original));
        self::assertSame((int) $attachment['file_size'], strlen($original));
        self::assertStringContainsString('Status: Signed', $original);

        $this->login();
        $reopened = $this->page($url);
        self::assertStringNotContainsString('id="signatureForm"', $reopened);
        self::assertStringContainsString('file/download/' . $attachment['id'], $reopened);
        foreach ([$reopened, $this->page("$url/print"), $original] as $document) {
            $this->assertReviewedContent($document);
            foreach ([self::SIGNER, $input['signature_data'], $signed['contract']['signed_at']] as $value) {
                self::assertStringContainsString($value, html_entity_decode($document, ENT_QUOTES|ENT_HTML5, 'UTF-8'));
            }
        }

        $retry = $this->submit("$url/sign", $input);
        $retry->assertRedirectTo(base_url("contracts/$this->contract"));
        $retry->assertSessionHas('success', 'Contract signed successfully.');
        self::assertSame($signed, $this->evidence());
        self::assertSame($entries, $this->ownedEntries());
        $this->submit("$url/sign", ['signer_name' => 'Different signer'] + $input)->assertSessionHas('error');
        self::assertSame($signed, $this->evidence());
        self::assertSame($entries, $this->ownedEntries());

        $download = $this->withHeaders([])->get('/file/download/' . $attachment['id']);
        $download->assertStatus(200);
        self::assertInstanceOf(DownloadResponse::class, $download->response());
        ob_start();
        try {
            $download->response()->sendBody();
            self::assertSame($original, ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public function testJournalRecoveryDistinguishesRollbackFromCommittedSignature(): void
    {
        [$draft, $input] = $this->presentDraft();
        $service = new ContractSigningService($this->db, $this->journal);
        $service->auditFn = function (): bool {
            // Reject the mandatory audit only after the signature, attachment and link were written.
            self::assertSame(1, $this->db->transDepth);
            $pending = $this->evidence();
            self::assertSame('signed', $pending['contract']['status']);
            self::assertCount(1, $pending['signatures']);
            self::assertCount(1, $pending['attachments']);
            return false;
        };
        $this->expectSigningFailure($service, $input, 'SIGN_ERR_AUDIT');
        self::assertSame($draft, $this->evidence());
        $unlinked = $this->ownedEntries();
        self::assertCount(1, $unlinked);
        self::assertSame('published', reset($unlinked)['state']);
        self::assertStringContainsString("contract=$this->contract unreferenced", $this->recovery(false));
        self::assertSame($unlinked, $this->ownedEntries());

        // Retry the very same reviewed draft. Only journal finalization fails this time.
        $interrupted = new class extends ContractDocumentJournal {
            public function markCommitted(array $artifact, int $signatureId, int $attachmentId): void
            {
                throw new \RuntimeException('Synthetic interruption after commit');
            }
        };
        $this->expectSigningFailure(new ContractSigningService($this->db, $interrupted), $input, 'SIGN_ERR_RECONCILIATION');
        $signed = $this->evidence();
        $this->assertSigned($signed, $input);
        $published = $this->ownedEntries();
        self::assertCount(2, $published);
        $operation = json_decode($signed['contract']['signature_meta_json'], true, 512, JSON_THROW_ON_ERROR)['operation'];
        self::assertSame('published', $published[$operation]['state']);
        $scope = "clinic=$this->clinic contract=$this->contract";
        self::assertStringContainsString("$operation $scope committed" . PHP_EOL, $this->recovery(false));
        self::assertSame($published, $this->ownedEntries());

        $report = $this->recovery(true);
        self::assertStringContainsString("$operation $scope committed-journal-reconciled", $report);
        self::assertStringContainsString(array_key_first($unlinked) . " $scope ambiguous-unreferenced", $report);
        $recovered = $this->ownedEntries();
        $this->assertCommitted($recovered[$operation], $signed);
        self::assertSame($unlinked, array_diff_key($recovered, [$operation => true]));
        self::assertSame($signed, $this->evidence());
    }

    private function presentDraft(): array
    {
        $tenant = WRITEPATH . "uploads/clinic_$this->clinic";
        self::assertFalse(is_link($tenant) || file_exists($tenant));
        $this->grant($this->role, 'edit');
        self::assertTrue($this->db->table('plans')->where('id', $this->plan)->update([
            'features_json' => '{"contracts":{"enabled":true,"signature":{"enabled":true}}}',
            'limits_json' => '{"storage_gb":1}',
        ]));
        session()->set('_ci_previous_url', base_url('patient/'.($this->patient+1)));
        $rejected = $this->submit("/contracts/create/$this->patient", [
            'draft_complete' => '1',
            'return_to' => 'patient/'.($this->patient+1),
            'notes' => 'Never transfer this draft',
            'odontogram_svg' => '<svg>'.str_repeat(' ', 250001).'</svg>',
        ]);
        $path = "/contracts/create/$this->patient";
        $rejected->assertRedirect();
        self::assertSame($path, parse_url($rejected->getRedirectUrl(), PHP_URL_PATH));
        $query = (string) parse_url($rejected->getRedirectUrl(), PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', $query);
        self::assertNull(session()->get('_ci_old_input')['post']['notes'] ?? null);
        $other = $this->withSession()->withHeaders([])->get($path);
        $other->assertOK();
        self::assertStringNotContainsString(esc(lang('DoctorScheduleSettings.clinicalFailure')), $other->getBody());
        $reopen = $this->withSession()->withHeaders([])->get($path.'?'.$query);
        $reopen->assertOK();
        $html = $reopen->response()->getBody();
        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString(esc(lang('DoctorScheduleSettings.clinicalFailure')), $html);
        self::assertStringNotContainsString('Never transfer this draft', $html);
        self::assertSame(0, $this->db->table('treatment_contracts')->where('clinic_id', $this->clinic)->countAllResults());
        $created = $this->submit("/contracts/create/$this->patient", [
            'draft_complete' => '1',
            'return_to' => 'patients/'.($this->patient+1).'?tab=contracts',
            'currency' => 'ILS', 'terms_conditions' => self::TERMS, 'notes' => $this->prefix,
            'items' => [['description' => self::ITEM, 'qty' => 2, 'price' => '6.25', 'tooth' => '11']],
            'odontogram_json' => '[]', 'odontogram_svg' => self::CHART,
        ]);
        $rows = $this->db->table('treatment_contracts')->where(['clinic_id' => $this->clinic,
            'patient_id' => $this->patient])->get()->getResultArray();
        self::assertCount(1, $rows);
        $this->contract = (int) $rows[0]['id'];
        self::assertSame('draft', $rows[0]['status']);
        self::assertSame($this->actor, (int) $rows[0]['created_by']);
        $draft = $this->evidence();
        self::assertCount(1, $draft['items']);
        self::assertCount(1, $draft['snapshots']);
        self::assertSame([], $draft['signatures']);
        self::assertSame([], $draft['attachments']);
        self::assertSame([], $draft['audits']);
        $created->assertRedirectTo(base_url("patient/$this->patient"));
        $workspace = $this->page("/patient/$this->patient");
        $doc = new \DOMDocument();
        $doc->loadHTML($workspace, LIBXML_NONET | LIBXML_NOERROR);
        $target = (new \DOMXPath($doc))->evaluate('string(//div[@id="contracts-content"]//a[contains(@href,"/contracts/'.$this->contract.'")]/@href)');
        self::assertSame("/contracts/$this->contract", parse_url($target, PHP_URL_PATH));
        $html = $this->page(substr($target, strlen(rtrim(base_url(), '/'))));
        $this->assertReviewedContent($html);
        self::assertStringContainsString('id="signatureForm"', $html);
        self::assertSame(1, preg_match('/name="revision" value="([a-f0-9]{64})"/', $html, $match));
        return [$draft, ['revision' => $match[1], 'signer_name' => self::SIGNER, 'signature_data' => $this->canvas(true)]];
    }

    private function assertReviewedContent(string $html): void
    {
        foreach (['Synthetic Patient', $this->prefix, self::TERMS, self::ITEM, 'data:image/svg+xml;base64,' . base64_encode(self::CHART), 'ILS 12.50'] as $value) {
            self::assertStringContainsString($value, $html);
        }
    }

    private function grant(int $role, string $action): void
    {
        $permission = $this->db->table('permissions')->where(['module' => 'patients', 'action' => $action])->get()->getRow('id');
        self::assertGreaterThan(0, (int) $permission);
        self::assertTrue($this->db->table('role_permissions')->insert([
            'role_id' => $role, 'permission_id' => $permission, 'granted' => 1,
        ]));
    }

    private function assertViewerDenied(array $input): void
    {
        $viewer = $this->newUser('Viewer');
        $slug = $this->prefix . '_viewer';
        self::assertTrue($this->db->table('roles')->insert(['clinic_id' => $this->clinic, 'slug' => $slug,
            'name' => $slug, 'is_active' => 1, 'is_system' => 0, 'created_by' => $this->actor]));
        $role = (int) $this->db->insertID();
        try {
            $this->grant($role, 'view');
            $this->membership($viewer, $this->clinic, $role);
            $_SESSION = [];
            $this->login();
            session()->set(['user_id' => $viewer,
                'identity' => $this->db->table('users')->where('id', $viewer)->get()->getRow('email')]);
            $html = $this->page("/contracts/$this->contract");
            self::assertStringContainsString(self::TERMS, $html);
            self::assertStringNotContainsString('id="signatureForm"', $html);
            $denied = $this->submit("/contracts/$this->contract/sign", $input);
            $denied->assertRedirect();
            $denied->assertSessionHas('error', 'You do not have permission to access this resource.');
        } finally {
            $_SESSION = [];
            $this->login();
            $this->db->table('clinic_users')->where(['clinic_id' => $this->clinic, 'user_id' => $viewer])->delete();
            $this->db->table('role_permissions')->where('role_id', $role)->delete();
            $this->db->table('roles')->where(['clinic_id' => $this->clinic, 'id' => $role])->delete();
        }
    }

    private function page(string $url): string
    {
        $response = $this->withSession(session()->get())->withHeaders([])->get($url);
        $response->assertOK();
        return $response->response()->getBody();
    }

    private function submit(string $url, array $data): TestResponse
    {
        session()->remove(['success', 'error']);
        $config = config('Security');
        $hash = service('security')->getHash();
        return $this->withSession(session()->get())->withHeaders([
            'Cookie' => $config->cookieName . '=' . $hash, 'X-CSRF-TOKEN' => $hash,
        ])->post($url, $data + [$config->tokenName => $hash]);
    }

    private function canvas(bool $draw): string
    {
        $image = imagecreatetruecolor(96, 32);
        imagefill($image, 0, 0, 0xffffff);
        if ($draw) {
            imageline($image, 10, 14, 30, 26, 0x111827);
            imageline($image, 30, 26, 84, 5, 0x111827);
        }
        ob_start();
        try {
            self::assertTrue(imagepng($image));
            return 'data:image/png;base64,' . base64_encode(ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    private function evidence(): array
    {
        $rows = fn (string $table, array $where) => $this->db->table($table)
            ->where(['clinic_id' => $this->clinic] + $where)->orderBy('id')->get()->getResultArray();
        $key = ['contract_id' => $this->contract];
        return [
            'contract' => $rows('treatment_contracts', ['id' => $this->contract])[0],
            'items' => $rows('treatment_contract_items', $key),
            'snapshots' => $rows('treatment_contract_odontogram_snapshots', $key),
            'signatures' => $rows('treatment_contract_signatures', $key),
            'attachments' => $rows('file_attachments', ['entity_type' => 'contract', 'entity_id' => $this->contract]),
            'audits' => $rows('activity_logs', ['action' => 'contract_sign']),
        ];
    }

    private function assertSigned(array $state, array $input): void
    {
        $contract = $state['contract'];
        self::assertSame('signed', $contract['status']);
        self::assertSame($this->patient, (int) $contract['patient_id']);
        self::assertCount(1, $state['signatures']);
        self::assertCount(1, $state['attachments']);
        self::assertCount(1, $state['audits']);
        [$signature, $file, $audit] = [$state['signatures'][0], $state['attachments'][0], $state['audits'][0]];
        self::assertSame('patient', $signature['signer_role']);
        self::assertSame(self::SIGNER, $signature['signer_name']);
        self::assertSame($input['signature_data'], $signature['signature_data']);
        self::assertNotEmpty($contract['signed_at']);
        self::assertSame($contract['signed_at'], $signature['signed_at']);
        self::assertSame('contract_pdf', $file['purpose']);
        self::assertSame('text/html', $file['mime_type']);
        self::assertSame((int) $file['id'], (int) $contract['signed_attachment_id']);
        self::assertSame($this->actor, (int) $file['created_by']);
        self::assertSame($this->actor, (int) $audit['user_id']);
        self::assertSame('patient', $audit['entity_type']);
        self::assertSame($this->patient, (int) $audit['entity_id']);
        $meta = json_decode($contract['signature_meta_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($meta, json_decode($audit['metadata'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('staff', $meta['actor_type']);
        self::assertSame($this->actor, $meta['staff_user_id']);
        self::assertSame((int) $signature['id'], $meta['signature_id']);
        self::assertSame($input['revision'], $meta['consent_fingerprint']);
        self::assertSame($file['file_hash'], $meta['artifact_sha256']);
    }

    private function assertCommitted(array $entry, array $signed): void
    {
        self::assertSame('committed', $entry['state']);
        self::assertSame((int) $signed['signatures'][0]['id'], $entry['signature_id']);
        self::assertSame((int) $signed['attachments'][0]['id'], $entry['attachment_id']);
        self::assertSame($signed['attachments'][0]['file_path'], $entry['relative_path']);
        self::assertSame($signed['attachments'][0]['file_hash'], $entry['hash']);
    }

    private function expectSigningFailure(ContractSigningService $service, array $input, string $code): void
    {
        $this->resetRenderer();
        try {
            $service->sign($this->clinic, $this->contract, $this->patient, $input['signer_name'], $input['signature_data'],
                ContractSigningService::ACTOR_STAFF, $this->actor, '127.0.0.1', 'Synthetic J18',
                static fn (array $data): string => view('contracts/print', $data), null, $input['revision']);
            self::fail("Expected $code");
        } catch (\RuntimeException $error) {
            self::assertStringStartsWith($code . ':', $error->getMessage());
        }
        self::assertSame(0, $this->db->transDepth);
        self::assertTrue($this->db->transStatus());
    }

    private function ownedEntries(): array
    {
        $entries = $this->journal->entries();
        foreach ($entries as $entry) {
            self::assertSame($this->clinic, $entry['clinic_id']);
            self::assertSame($this->contract, $entry['contract_id']);
            self::assertTrue($this->journal->verify($entry));
        }
        return array_column($entries, null, 'operation');
    }

    private function recovery(bool $reconcile): string
    {
        // The command scans the whole store. Verify every operation before letting it run.
        self::assertNotEmpty($this->ownedEntries());
        $options = CLI::getOptions();
        $io = self::getPrivateProperty(CLI::class, 'io');
        $lastWrite = self::getPrivateProperty(CLI::class, 'lastWrite');
        $output = new MockInputOutput();
        try {
            CLI::setInputOutput($output);
            self::setPrivateProperty(CLI::class, 'options', $reconcile ? ['reconcile' => null] : []);
            service('commands')->run('contracts:signing-recovery', []);
            return $output->getOutput();
        } finally {
            self::setPrivateProperty(CLI::class, 'options', $options);
            self::setPrivateProperty(CLI::class, 'lastWrite', $lastWrite);
            CLI::setInputOutput($io);
        }
    }

    private function removeOwnedArtifacts(): void
    {
        foreach ($this->ownedEntries() as $operation => $entry) {
            $dir = $this->journal->getJournalDir();
            foreach ([$entry['file_path'], "$dir/$operation.json", "$dir/.$operation.lock"] as $path) {
                self::assertSame($path, realpath($path));
                self::assertTrue(unlink($path));
            }
        }
        foreach (["uploads/clinic_$this->clinic", 'contract-signing/staging',
            'contract-signing/operations', 'contract-signing'] as $relative) {
            $path = WRITEPATH . $relative;
            if (is_dir($path)) {
                self::assertSame($path, realpath($path));
                self::assertTrue(rmdir($path));
            }
        }
    }
}
