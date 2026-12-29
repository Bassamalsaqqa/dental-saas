<?php
declare(strict_types=1);
namespace Tests\unit;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__,2).'/scripts/TestDatabasePreflight.php';

/** Real registered web routes; run only via the isolated safe_test_runner. */
final class ReceiptAllocationTest extends \Tests\Support\PhaseBFixture
{
    private ?bool $originalReceiptLinksEnabled = null;

    protected function setUp(): void
    {
        if (getenv("DENTA_RECEIPT_TEST") !== "1") $this->markTestSkipped("Dedicated disposable copy required.");
        // These routed tests require the real settings service, even when a
        // preceding pure unit suite injected a settings mock in this process.
        \Config\Services::resetSingle('settings');
        $config = new \Config\Database();
        $errors = \Scripts\TestDatabasePreflight::validateConfigBeforeConnection($config->tests,$config->default);
        if ($errors || $config->defaultGroup!=='tests') throw new \RuntimeException('Isolated tests configuration required.');
        $db = \Config\Database::connect('tests');
        $liveErrors=\Scripts\TestDatabasePreflight::validateLiveConnection($db);
        if ($liveErrors) throw new \RuntimeException(implode('; ',$liveErrors).' [configured tests port '.(string)$config->tests['port'].']');
        $ownership=\Scripts\TestDatabasePreflight::verifyOwnershipForReset($db);
        if (!$db->tableExists('_test_db_marker') || !$ownership['allowed']) throw new \RuntimeException($ownership['reason']);
        require_once dirname(__DIR__).'/regression/provider-live/check.php';
        verifyProviderCopy();
        parent::setUp();
        $checkoutConfig = config('FinanceCheckout');
        if (property_exists($checkoutConfig, 'receiptLinksEnabled')) {
            $this->originalReceiptLinksEnabled = $checkoutConfig->receiptLinksEnabled;
            $checkoutConfig->receiptLinksEnabled = true;
        }
        foreach (['view','create','edit','reports'] as $action) {
            $permission=$this->db->table('permissions')->where(['module'=>'finance','action'=>$action])->get()->getRowArray();
            self::assertNotEmpty($permission);
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission['id'],'granted'=>1]);
        }
        $this->db->table('plans')->where('id', $this->plan)
            ->update(['features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":true}}']);
        $this->setting('currency','ILS');
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->setting('dynamic_doctor_scheduling_enabled',false);
        $this->login();
    }

    private function setReceiptLinksEnabled(bool $enabled): void
    {
        $checkoutConfig = config('FinanceCheckout');
        self::assertTrue(
            property_exists($checkoutConfig, 'receiptLinksEnabled'),
            'Config\\FinanceCheckout::$receiptLinksEnabled must exist and default to false.'
        );
        $checkoutConfig->receiptLinksEnabled = $enabled;
    }

    private function ensureLinkSchema(): void
    {
        if (!$this->db->tableExists(\App\Services\ReceiptAllocation::TABLE)) {
            require_once APPPATH.'Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php';
            (new \App\Database\Migrations\LinkStandaloneReceipts())->up();
            $this->db->resetDataCache();
        }
    }

    private function submitLink(int $id, array $post)
    {
        return $this->postFinance("/finance/$id/receipt-link", $post);
    }

    private function postFinance(string $path, array $post, array $headers = [])
    {
        $hash = service('security')->getHash();
        $config = config('Security');
        $this->withSession()->withHeaders($headers + ['Cookie'=>$config->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash]);
        return $this->postRenderedFields($path, $post +
            ['rendered_clinic_id'=>(string)$this->clinic, 'rendered_context'=>\App\Libraries\StudioContext::marker(), $config->tokenName=>$hash]);
    }

    private function record(int $amount, bool $payment = false, ?string $date = null, array $overrides = []): int
    {
        $today = $date ?? $this->day();
        $row = $overrides + [
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'created_by'=>$this->actor,
            'transaction_type'=>$payment ? 'payment' : 'invoice', 'transaction_id'=>bin2hex(random_bytes(8)),
            'currency'=>'ILS', 'exchange_rate'=>1, 'amount_original'=>$amount, 'total_amount'=>$amount,
            'amount'=>$amount, 'amount_paid'=>$payment ? $amount : 0, 'balance_due'=>$payment ? 0 : $amount,
            'payment_status'=>$payment ? 'paid' : 'pending', 'transaction_date'=>$today,
            'paid_date'=>$payment ? $today : null, 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash',
            'created_at'=>$date !== null ? $date.' 10:00:00' : date('Y-m-d H:i:s'),
        ];
        $this->db->table('finances')->insert($row);
        return (int)$this->db->insertID();
    }

    public function testCorroboratedLegacyZeroIsNeitherPaidNorCollectible(): void
    {
        $clinic = $this->clinic;
        $other = $this->record(20);
        $id = $this->record(100, overrides: ['discount_amount'=>10, 'tax_amount'=>9, 'total_amount'=>0,
            'amount_original'=>0, 'balance_due'=>99]);
        $read = new \App\Services\InvoiceCorrectionReadService($this->db);
        $projection = $read->datedReceivableProjection($clinic, '9999-12-31', [$id]);
        $row = $this->db->query($projection)->getRowArray();
        self::assertSame(1, (int)$row['invalid']);
        self::assertNull($row['remaining']);
        self::assertArrayNotHasKey($id, $read->replacementBalances($clinic, [$id]));
        $this->reject(fn() => $read->positions($clinic, [$id]));
        $picker = (new \App\Services\FinanceStatementReadService($this->db))->openInvoices($clinic, $this->patient, 'ILS');
        self::assertTrue($picker['uncertain']);
        self::assertNotContains($id, array_map('intval', array_column($picker['rows'], 'id')));
        foreach ([''=>'currentBalanceUnavailable', '/invoice'=>'historicalBalanceUnavailable'] as $suffix=>$label) {
            $page = $this->withSession()->get("/finance/$id$suffix");
            $page->assertStatus(200);
            $page->assertSee('99.00');
            $page->assertSee(lang('Finance.'.$label));
        }
        $writer = new \App\Services\FinanceSettlementService($this->db);
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $this->reject(fn() => $requests->issue($clinic, $this->actor, 'payment', [$id]));
        $wire = $requests->issue($clinic, $this->actor, 'bulk_settle', [$other, $id]);
        $this->reject(fn() => $writer->bulkSettle($clinic, [$other, $id], $this->actor, [], $wire));
        self::assertSame(0, $this->db->table('finance_payments')->whereIn('finance_id', [$other,$id])->countAllResults());
        self::assertTrue($this->db->transBegin());
        try {
            (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $id, true);
            self::fail('Accepted a correction on conflicting original terms');
        } catch (\DomainException $error) {
            self::assertSame(lang('Finance.settlementConflictHelp'), $error->getMessage());
        } finally {
            $this->db->transRollback();
        }
    }

    public function testLegacyConflictInApiAloneAndBesideAllocatedInvoice(): void
    {
        $id = $this->record(100, overrides:['amount_original'=>0, 'total_amount'=>0,
            'discount_amount'=>10, 'tax_amount'=>9, 'balance_due'=>99]);
        $token = (new \App\Models\ApiTokenModel())->generateToken($this->actor, 'invoice-list');
        $get = function (string $path) use ($token) {
            $page = $this->withHeaders(['Authorization'=>'Bearer '.$token,
                'X-Clinic-Id'=>(string)$this->clinic])->get('/api/v1/finances'.$path);
            $page->assertStatus(200);
            return json_decode($page->response()->getBody(), true, flags:JSON_THROW_ON_ERROR);
        };
        $solo = array_column($get(''), null, 'id')[$id];
        foreach ([$solo, $get("/$id")] as $row) {
            self::assertArrayHasKey('balance_due', $row);
            self::assertNull($row['balance_due']);
            self::assertSame('pending', $row['payment_status']);
            self::assertSame([], array_intersect(['amount_original','discount_amount','tax_amount','invoice_correction'], array_keys($row)));
        }
        $this->login();
        $other = $this->record(80);
        $this->previewAndConfirm(new \App\Services\ReceiptAllocation($this->db), $this->record(20, true),
            $this->linkRequest('apply', ['target'=>(string)$other,'amount'=>'20.00']));
        $mixed = array_column($get(''), null, 'id');
        self::assertSame($solo, $mixed[$id]);
        self::assertSame('60.00', $mixed[$other]['invoice_correction']['remaining_base']);
    }

    private function day(): string
    {
        return \App\Services\ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();
    }

    private function shiftDay(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            self::fail('Invalid operation accepted');
        } catch (\DomainException|\App\Services\FinanceSettlementConflict $expected) {
            self::assertSame(0, $this->db->transDepth);
        }
    }

    private function linkRequest(string $op, array $extra = []): array
    {
        return $extra + ['operation'=>$op, 'key'=>bin2hex(random_bytes(16)), 'reason'=>'Synthetic correction'];
    }

    private function previewAndConfirm(\App\Services\ReceiptAllocation $service, int $source, array $input): array
    {
        $preview = $service->execute($this->clinic, $this->actor, $source, $input);
        $result = $service->execute($this->clinic, $this->actor, $source, $input, $preview['current']);
        self::assertFalse($result['replayed']);
        $replay = $service->execute($this->clinic, $this->actor, $source, $input, $preview['current']);
        self::assertTrue($replay['replayed']);
        self::assertSame($result['id'], $replay['id']);
        if (!empty($result['replacement_id'])) self::assertSame($result['replacement_id'], $replay['replacement_id']);
        return [$preview, $result];
    }

    private function makeApiController(): \App\Controllers\Api\Finance
    {
        $controller = new \App\Controllers\Api\Finance();
        $request = \Config\Services::incomingrequest(null, false);
        $response = \Config\Services::response(null, false);
        $logger = \Config\Services::logger();
        $controller->initController($request, $response, $logger);
        return $controller;
    }

    private function createPatient(string $suffix, string $phone = '0599000111', ?int $clinic = null): int
    {
        $this->db->table('patients')->insert([
            'clinic_id'=>$clinic ?? $this->clinic,
            'patient_id'=>$this->prefix.$suffix,
            'first_name'=>'Synthetic',
            'last_name'=>ucfirst($suffix),
            'phone'=>$phone,
            'gender'=>'other',
            'status'=>'active',
            'created_by'=>$this->actor,
        ]);
        return (int)$this->db->insertID();
    }

    private function withFailureTrigger(string $name, string $table, string $condition, callable $action): void
    {
        $this->db->query("DROP TRIGGER IF EXISTS $name");
        $this->db->query("CREATE TRIGGER $name BEFORE INSERT ON $table FOR EACH ROW
            BEGIN IF $condition THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'; END IF; END");
        try {
            $action();
        } finally {
            $this->db->query("DROP TRIGGER IF EXISTS $name");
        }
    }

    private function confirmLinkOverWeb(int $source, array $terms, ?string $expectedAvailable, ?string $expectedAfterDue): array
    {
        $url = $this->submitLink($source, $terms)->getRedirectUrl();
        self::assertStringContainsString('?review_link='.$terms['key'], $url);
        $review = $this->withSession()->withHeaders([])->get("/finance/$source?review_link=".$terms['key']);
        $review->assertOK();
        $reviewHtml = $review->response()->getBody();
        if ($terms['operation'] === 'void') {
            self::assertStringContainsString(lang('ReceiptLink.noRefund'), $reviewHtml);
        } else {
            self::assertStringContainsString($expectedAfterDue.' ILS', $reviewHtml);
            self::assertStringContainsString($expectedAvailable.' ILS', $reviewHtml);
        }
        $confirm = ['confirm'=>'1', 'key'=>$terms['key']];
        $this->submitLink($source, $confirm)->assertRedirect();
        $this->submitLink($source, $confirm)->assertRedirect();
        return [$url, $reviewHtml];
    }

    public function testRefundActivationAndReplayOnDedicatedDonor(): void
    {
        // Run first on the dedicated pre-link donor. Never remove posted history to simulate absence.
        self::assertFalse($this->db->tableExists(\App\Services\ReceiptAllocation::TABLE));
        $receipt = $this->record(100, true, $this->shiftDay($this->day(), -1));
        $token = (new \App\Models\ApiTokenModel())->generateToken($this->actor, 'refund-activation');
        $payload = [
            'transaction_type'=>'refund', 'source_receipt_id'=>$receipt, 'patient_id'=>$this->patient,
            'amount_original'=>'20.00', 'notes'=>'Return unused advance', 'payment_method'=>'cash',
            'liquidity_account'=>'safe_cash', 'request_key'=>bin2hex(random_bytes(16)),
        ];
        $post = function (int $status, array $body, string $locale = 'en') use ($token): array {
            \Config\Services::resetSingle('negotiator');
            $response = $this->withHeaders([
                'Authorization'=>'Bearer '.$token, 'X-Clinic-Id'=>(string)$this->clinic,
                'Content-Type'=>'application/json', 'Accept-Language'=>$locale,
            ])->withBody(json_encode($body, JSON_THROW_ON_ERROR))->post('/api/v1/finances')->response();
            self::assertSame($status, $response->getStatusCode());
            return json_decode($response->getBody(), true, flags:JSON_THROW_ON_ERROR);
        };
        $todayReceipt = $this->record(50, true);
        $checkGuidance = function () use ($post, $receipt, $todayReceipt): void {
            foreach (['en', 'ar'] as $locale) {
                $message = lang('ReceiptLink.refundPaused', [], $locale);
                foreach ([[], ['source_receipt_id'=>$receipt]] as $proof) {
                    $response = $post(400, ['transaction_type'=>'refund'] + $proof, $locale);
                    self::assertSame($message, $response['error']['message']);
                    self::assertSame($message, $response['messages'][$proof ? 'receipt' : 'transaction_type']);
                }
            }
            $this->login();
            $page = $this->withBody('')->get('/finance');
            $page->assertOK();
            $html = $page->response()->getBody();
            self::assertStringContainsString(esc(lang('ReceiptLink.refundPaused')), $html);
            self::assertStringNotContainsString("finance/$todayReceipt?correct=1#receipt-links", $html);
        };
        $paused = function () use ($post, $payload, $checkGuidance): void {
            $this->setReceiptLinksEnabled(false);
            $checkGuidance();
            foreach (['en','ar'] as $locale) {
                $error = $post(403, ['request_key'=>bin2hex(random_bytes(16))] + $payload, $locale)['error'];
                self::assertSame('receipt_links_disabled', $error['code']);
                self::assertSame('RECEIPT_LINKS_DISABLED', $error['details']['reason']);
                self::assertSame(lang('ReceiptLink.writesDisabled', [], $locale), $error['message']);
            }
        };
        $paused();
        $this->setReceiptLinksEnabled(true);
        $checkGuidance();
        self::assertSame('receipt_links_schema_required', $post(503, $payload)['error']['code']);
        $this->ensureLinkSchema();
        $paused();
        $this->setReceiptLinksEnabled(true);
        self::assertSame('receipt_classification_required', $post(409, $payload)['error']['code']);
        $service = new \App\Services\ReceiptAllocation($this->db);
        $key = bin2hex(random_bytes(16));
        $terms = [$this->clinic, $this->actor, $receipt, 'patient_advance', 'Verified advance', $key];
        $preview = $service->classify(...$terms);
        $terms[] = $preview['current'];
        $service->classify(...$terms);
        $posted = $post(201, $payload);
        $paused();
        $changed = $post(409, ['amount_original'=>'21.00'] + $payload);
        self::assertSame('settlement_identity_conflict', $changed['error']['code']);
        $retry = $post(200, $payload);
        self::assertTrue($retry['request_replayed']);
        self::assertSame($posted['refund_payment_id'], $retry['refund_payment_id']);
        self::assertSame($posted['link_id'], $retry['link_id']);
        self::assertSame(1, $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,
            'finance_id'=>$receipt, 'type'=>'refund'])->countAllResults());
    }

    public function testPlatformVisitPostsAsRealOperatorWithoutClinicMembership(): void
    {
        $this->ensureLinkSchema();
        $admin = $this->platformOperator();
        $today = $this->day();
        $originalDay = $this->shiftDay($today, -3);
        $this->recordWebPayment($this->clinic, $originalDay);
        $old = (int) $this->db->table('finances')->where(['clinic_id'=>$this->clinic, 'patient_id'=>$this->patient,
            'transaction_type'=>'payment', 'paid_date'=>$originalDay])->get()->getRow('id');
        $oldInvoice = $this->record(75);
        $allocation = new \App\Services\ReceiptAllocation($this->db);
        $this->previewAndConfirm($allocation, $old, $this->linkRequest('apply',
            ['target'=>(string)$oldInvoice, 'amount'=>'75.00']));
        $edit = $this->linkRequest('replace', ['new_amount'=>'70.00', 'new_method'=>'cash', 'new_date'=>$today]);
        $this->reject(fn () => $allocation->execute($this->clinic, $this->actor, $old, $edit));
        $receipt = $this->record(50, true);
        $invoice = $this->record(100);
        try {
            $this->openPlatformVisit($admin);
            $this->withSession(session()->get())->withHeaders([])->get("patient/{$this->patient}?tab=finances")->assertOK();
            $unclassified = $this->record(10, true, $this->shiftDay($today, -40));
            $this->reject(fn () => $allocation->execute($this->clinic, $admin, $unclassified, $edit));
            self::assertSame('void', $allocation->execute($this->clinic, $admin, $unclassified, $this->linkRequest('void'))['operation']);
            $attested = $allocation->execute($this->clinic, $admin, $unclassified, ['classification'=>'patient_advance'] + $edit);
            self::assertSame('replace', $attested['replacement']['kind']);
            $review = $allocation->execute($this->clinic, $admin, $old, $edit);
            $posted = $allocation->execute($this->clinic, $admin, $old, $edit, $review['current']);
            $corrected = $this->db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$posted['replacement_id']])->get()->getRowArray();
            self::assertSame('0.00', $review['replacement']['available']);
            self::assertSame('5.00', $review['changes'][$oldInvoice]['after']);
            self::assertSame('5.00', $this->db->table('finances')->where('id',$oldInvoice)->get()->getRow('balance_due'));
            self::assertSame($admin, (int) $corrected['created_by']);
            self::assertSame($originalDay, $corrected['transaction_date']);
            self::assertSame($today, $corrected['paid_date']);
            $legs = $this->db->table('finance_receipt_links')->where(['clinic_id'=>$this->clinic,'request_key'=>$edit['key']])->get()->getResultArray();
            self::assertSame(['release'=>$today,'void'=>$originalDay], array_column($legs, 'business_date', 'operation'));
            $cash = new \App\Services\FinanceCashReadService($this->db);
            self::assertSame(0, $cash->dailyOwnerReceipts($this->clinic, $originalDay)['day']['totals']['net']);
            self::assertSame(12000, $cash->dailyOwnerReceipts($this->clinic, $today)['day']['totals']['net']);
            $terms = $this->linkRequest('apply', ['target' => (string) $invoice, 'amount' => '50.00']);
            $this->confirmLinkOverWeb($receipt, $terms, '0.00', '50.00');
            self::assertSame(1, $this->db->table('activity_logs')->where([
                'clinic_id' => $this->clinic, 'entity_id' => $receipt, 'user_id' => $admin, 'action' => 'receipt_apply',
            ])->countAllResults());
            $service = new \App\Services\ReceiptAllocation($this->db);
            $release = $this->linkRequest('release', ['from' => (string) $invoice, 'amount' => '50.00']);
            $preview = $service->execute($this->clinic, $admin, $receipt, $release);
            $this->db->table('user_roles')->where('user_id', $admin)->update(['is_active' => 0]);
            $this->rejectCode(fn() => $service->execute($this->clinic, $admin, $receipt, $release, $preview['current']), 'RECEIPT_UNAUTHORIZED');
            self::assertSame(5000, (new \App\Services\InvoiceCorrectionService($this->db))->position($this->clinic, $invoice)['outstanding_cents']);
        } finally {
            $this->db->table('control_plane_audits')->where('actor_user_id', $admin)->delete();
        }
    }

    private function recordWebPayment(int $clinic, string $paid, array $terms = [], bool $expectRetry = false): string
    {
        $hash = service('security')->getHash();
        $sec = config('Security');
        $this->withSession()->withHeaders(['Cookie'=>$sec->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash]);
        $normalPost = $this->postRenderedFields('/finance/store', $terms + [
            'patient_id'=>(string)$this->patient, 'transaction_type'=>'payment',
            'amount_original'=>'75.00', 'currency'=>'ILS', 'payment_method'=>'cash',
            'liquidity_account'=>'safe_cash', 'exchange_rate'=>'1', 'description'=>'Synthetic receipt',
            'rendered_clinic_id'=>(string)$clinic,
            'service_type'=>'other', 'paid_date'=>$paid, 'transaction_date'=>$paid,
            'rendered_context'=>\App\Libraries\StudioContext::marker(), $sec->tokenName=>$hash,
        ]);
        $normalPost->assertRedirect();
        if ($expectRetry) {
            self::assertStringContainsString('retry=', $normalPost->getRedirectUrl());
            return $normalPost->getRedirectUrl();
        }
        if (str_contains($normalPost->getRedirectUrl(), 'retry=')) {
            $retry = \App\Libraries\FormRetry::take(session(), 'finance/create', explode('retry=', $normalPost->getRedirectUrl())[1]);
            self::fail(json_encode([$retry['error'] ?? null, $retry['errors'] ?? []], JSON_UNESCAPED_UNICODE));
        }
        return $normalPost->getRedirectUrl();
    }

    private function completedExam(): int
    {
        $this->db->table('examinations')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'examination_id'=>$this->prefix,
            'examination_date'=>$this->day(), 'examination_type'=>'initial', 'status'=>'completed',
            'chief_complaint'=>'Synthetic', 'treating_name_snapshot'=>'Treating',
        ]);
        return (int)$this->db->insertID();
    }

    public function testReleasingBackToTheSameBalanceInvalidatesExamReview(): void
    {
        $this->ensureLinkSchema();
        $id = $this->completedExam();
        $invoice = $this->record(500, false, null, ['examination_id'=>$id]);
        $receipt = $this->record(200,true);
        $exam = $this->db->table('examinations')->where('id',$id)->get()->getRowArray();
        $notes = new \App\Services\ExaminationNoteGovernanceService($this->db);
        $tip = $notes->sign($this->clinic,$id,$this->actor,'Signer',$notes::revision($exam))['signature']['content_hash'];
        $review = fn() => \App\Services\ExaminationError::review($this->db,$this->clinic,$id,$tip)['revision'];
        $original = $review();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $this->previewAndConfirm($service,$receipt,$this->linkRequest('apply',['target'=>(string)$invoice,'amount'=>'50.00']));
        $this->previewAndConfirm($service,$receipt,$this->linkRequest('release',['from'=>(string)$invoice,'amount'=>'50.00']));
        $released = $review();
        self::assertNotSame($original,$released);
        self::assertTrue($this->db->table('provider_payouts')->insert([
            'clinic_id'=>$this->clinic, 'finance_id'=>$invoice, 'patient_id'=>$this->patient,
            'provider_user_id'=>$this->providers[0], 'provider_type'=>'user', 'split_value'=>40,
            'gross_amount'=>500, 'provider_share_amount'=>200, 'clinic_share_amount'=>300,
            'provider_paid_amount'=>200, 'provider_balance_due'=>0, 'status'=>'paid', 'currency'=>'ILS',
            'created_at'=>date('Y-m-d H:i:s'),
        ]));
        $payout = (int)$this->db->insertID();
        $allocated = $review();
        self::assertNotSame($released,$allocated);
        self::assertTrue($this->db->table('provider_payout_payments')->insert([
            'clinic_id'=>$this->clinic,'provider_payout_id'=>$payout,'amount'=>200,'payment_method'=>'cash',
            'liquidity_account'=>'safe_cash','paid_date'=>$this->day(),'created_by'=>$this->actor,'created_at'=>date('Y-m-d H:i:s'),
        ]));
        self::assertNotSame($allocated,$review());
        foreach ([$original,$released,$allocated] as $stale) {
            try {
                $notes->markEnteredInError($this->clinic,$id,$this->actor,'Signer',$stale);
                self::fail('Stale correction accepted');
            } catch (\App\Libraries\RecordChanged) {
                self::assertSame(0,$this->db->transDepth);
            }
        }
        $notes->markEnteredInError($this->clinic,$id,$this->actor,'Signer',$review());
        self::assertTrue(\App\Services\ExaminationError::blocked($this->db,$this->clinic,$id,false));
    }

    private function linkedPaymentRequests(int $invoice): array
    {
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $headers = ['X-Requested-With'=>'XMLHttpRequest','Accept'=>'application/json'];
        $post = fn(string $path, array $fields) => json_decode(
            $this->postFinance("finance/$invoice/payments".$path, $fields, $headers)->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        $pay = function (string $amount, ?string $date = null) use ($requests, $invoice, $post): int {
            $context = $requests->issue($this->clinic, $this->actor, 'payment', [$invoice]);
            $result = $post('', [
                'amount'=>$amount, 'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash',
                'liquidity_account'=>'safe_cash', 'payment_date'=>$date ?? $this->day(),
                'request_key'=>$context['request_key'], 'settlement_revision'=>$context['settlement_revision'],
            ]);
            self::assertTrue($result['success'], json_encode($result));
            return (int) $result['settlement_result']['receipts']['finance'][0]['id'];
        };
        return [$post, $pay, $requests];
    }

    public function testLinkedCorrectionPreservesOriginalDrawerAcrossEditAndTransfer(): void
    {
        $this->ensureLinkSchema();
        $invoice = $this->record(500);
        [$post,$pay] = $this->linkedPaymentRequests($invoice);
        $first = $pay('100.00');
        $collector = $this->actor;
        $this->actor = $this->newUser('Supervisor');
        $this->email = $this->db->table('users')->where('id',$this->actor)->get()->getRow('email');
        $this->membership($this->actor,$this->clinic,$this->role);
        $this->grantReceiptExtension();
        $this->login();
        $cash = new \App\Services\FinanceCashReadService($this->db);
        $drawer = fn(int $operator) => array_sum($cash->dailyOwnerReceipts($this->clinic,$this->day(),drawer:$operator)['day']['cash']);
        $correct = function (int $id, array $terms) use ($post): array {
            $path = "/$id/correct";
            $review = $post($path, ['stage'=>'review'] + $terms);
            self::assertTrue($review['success'], json_encode($review));
            self::assertArrayNotHasKey('collection_operator',$review['preview']);
            $saved = $post($path, ['stage'=>'confirm'] + $review['wire'] + $terms);
            self::assertTrue($saved['success'], json_encode($saved));
            return $saved['settlement_result']['outcome'];
        };
        self::assertSame(10000,$drawer($collector));
        $edit = $correct($first,['operation'=>'replace','new_date'=>$this->day(),'new_amount'=>'80.00',
            'new_method'=>'cash','notes'=>'Wrong amount']);
        self::assertSame(8000,$drawer($collector));
        self::assertSame(0,$drawer($this->actor));
        $move = $correct($edit['payment_id'],['operation'=>'transfer','destination_patient'=>(string)$this->createPatient('moved'),
            'notes'=>'Wrong patient']);
        self::assertSame(8000,$drawer($collector));
        self::assertSame(0,$drawer($this->actor));
        self::assertSame(8000,$drawer(0));
        $authors = $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'finance_id'=>$invoice])
            ->orderBy('id')->get()->getResultArray();
        self::assertSame([$collector,$this->actor,$this->actor,$this->actor],array_map('intval',array_column($authors,'created_by')));
        self::assertSame($this->actor,(int)$this->db->table('finances')->where(['clinic_id'=>$this->clinic,
            'id'=>$move['advance_id']])->get()->getRow('created_by'));
        $this->previewAndConfirm(new \App\Services\ReceiptAllocation($this->db),$move['advance_id'],$this->linkRequest('void'));
        self::assertSame(0,$drawer($collector));
        self::assertSame(0,$drawer($this->actor));
    }

    public function testLinkedCorrectionRejectsForeignPatientOtherCollectorAndRevokedCreation(): void
    {
        $this->ensureLinkSchema();
        $invoice = $this->record(500);
        [$post,$pay] = $this->linkedPaymentRequests($invoice);
        $payment = $pay('100.00');
        $path = "/$payment/correct";
        $foreign = $this->createPatient('foreign', '0599876101', $this->otherClinic);
        $move = ['stage'=>'review','operation'=>'transfer','notes'=>'Wrong patient'];
        foreach ([$foreign, $this->patient] as $denied) {
            $result = $post($path, $move + ['destination_patient'=>(string)$denied]);
            self::assertFalse($result['success']);
            self::assertArrayNotHasKey('preview',$result);
        }
        $scope = ['clinic_id'=>$this->clinic,'finance_id'=>$invoice,'id'=>$payment];
        $terms = $move + ['destination_patient'=>(string)$this->createPatient('eligible')];
        $this->db->table('finance_payments')->where($scope)->update(['created_by'=>$this->providers[0]]);
        self::assertFalse($post($path, $terms)['success']);
        $this->db->table('finance_payments')->where($scope)->update(['created_by'=>$this->actor]);
        $review = $post($path, $terms);
        self::assertTrue($review['success'], json_encode($review));
        $permission = $this->db->table('permissions')->where(['module'=>'finance','action'=>'create'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$permission])->delete();
        $denial = $post($path, ['stage'=>'confirm'] + $terms + $review['wire']);
        self::assertSame('RECEIPT_UNAUTHORIZED',$denial['error']);
        self::assertSame(1,$this->db->table('finance_payments')->where('clinic_id',$this->clinic)->countAllResults());
        self::assertSame(1,$this->db->table('finances')->where('clinic_id',$this->clinic)->countAllResults());
    }

    public function testLinkedCorrectionKeepsCashOnCollectionDatesAcrossMonths(): void
    {
        $this->ensureLinkSchema();
        $today = $this->day();
        $past = (new \DateTimeImmutable($today))->modify('last day of previous month')->format('Y-m-d');
        $invoice = $this->record(500, false, null, ['transaction_date'=>$past]);
        [$post,$pay] = $this->linkedPaymentRequests($invoice);
        $first = $pay('100.00', $past);
        $second = $pay('150.00', $past);
        $cash = new \App\Services\FinanceCashReadService($this->db);
        $months = fn() => $cash->monthlyReceipts($this->clinic,$past,$today);
        $previous = substr($past,0,7);
        $current = substr($today,0,7);
        $initial = $cash->closingBalances($this->clinic,$past);
        self::assertSame(250.0, $initial['safe_cash']);
        $move = ['operation'=>'transfer','destination_patient'=>(string)$this->createPatient('other'),'notes'=>'Wrong person'];
        $path = "/$first/correct";
        self::assertFalse($post($path, ['stage'=>'review'] + $move)['success']);
        $this->grantReceiptExtension();
        $review = $post($path, ['stage'=>'review'] + $move);
        self::assertTrue($review['success'], json_encode($review));
        $saved = $post($path, ['stage'=>'confirm'] + $review['wire'] + $move);
        self::assertTrue($saved['success'], json_encode($saved));
        self::assertSame($past,$saved['settlement_result']['receipts']['finance'][0]['payment_date']);
        self::assertSame($today,$saved['settlement_result']['outcome']['correction_date']);
        self::assertSame([$previous=>250.0], $months());
        self::assertSame($initial, $cash->closingBalances($this->clinic,$past));
        self::assertSame($initial, $cash->closingBalances($this->clinic,$today));
        $path = "/$second/correct";
        $edit = ['operation'=>'replace','new_date'=>$today,'new_amount'=>'120.01','new_method'=>'card','notes'=>'Wrong month'];
        $review = $post($path, ['stage'=>'review'] + $edit);
        self::assertTrue($review['success'], json_encode($review));
        $confirm = ['stage'=>'confirm'] + $review['wire'] + $edit;
        if ($this->db->tableExists('finance_periods')) {
            $this->db->table('finance_periods')->insert(['clinic_id'=>$this->clinic, 'through_day'=>$past]);
            $period = $this->db->insertID();
            try {
                self::assertFalse($post($path,$confirm)['success']);
                self::assertSame([$previous=>250.0], $months());
            } finally {
                $this->db->table('finance_periods')->where(['clinic_id'=>$this->clinic,'id'=>$period])->delete();
            }
        }
        self::assertTrue($post($path, $confirm)['success']);
        self::assertSame([$previous=>100.0,$current=>120.01], $months());
        self::assertSame(100.0, $cash->closingBalances($this->clinic,$past)['safe_cash']);
        $closing = $cash->closingBalances($this->clinic,$today);
        self::assertSame(100.0, $closing['safe_cash']);
        self::assertSame(120.01, $closing['bank']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, '240.00', '60.00'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, '0.00', '300.00'])]
    public function testLinkedCorrectionReviewsPaidCommissionWithoutChangingItsPayment(bool $transfer, string $earned, string $excess): void
    {
        $this->ensureLinkSchema();
        $db = $this->db;
        $difference = new \App\Services\ProviderDifference($db);
        if (!$difference->available()) self::markTestSkipped('Requires commission difference history.');
        $invoice = $this->record(1000);
        [$post,$pay] = $this->linkedPaymentRequests($invoice);
        $payment = $pay('1000.00');
        $path = "/$payment/correct";
        $terms = ['operation'=>'replace','new_date'=>$this->day(),'new_amount'=>'800.00','new_method'=>'cash','notes'=>'Wrong amount'];
        if ($transfer) $terms = ['operation'=>'transfer','destination_patient'=>(string)$this->createPatient('right'),'notes'=>'Wrong patient'];
        $review = fn() => $post($path,['stage'=>'review'] + $terms);
        $confirm = fn($proof) => $post($path,['stage'=>'confirm'] + $terms + $proof['wire']);
        $db->table('provider_payouts')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$invoice,
            'patient_id'=>$this->patient,'provider_user_id'=>$this->providers[0],'provider_type'=>'user',
            'split_mode'=>'percent','split_value'=>30,'gross_amount'=>1000,'provider_share_amount'=>300,
            'clinic_share_amount'=>700,'provider_paid_amount'=>0,'provider_balance_due'=>300,'status'=>'unpaid',
            'earning_basis'=>'collected','currency'=>'ILS','created_at'=>date('Y-m-d H:i:s')]);
        $id = (int)$db->insertID();
        $before = $review();
        self::assertTrue($before['success'], json_encode($before));
        $scope = ['clinic_id'=>$this->clinic,'id'=>$id];
        $db->table('provider_payouts')->where($scope)->update(['provider_paid_amount'=>300,'provider_balance_due'=>0,'status'=>'paid']);
        $history = ['clinic_id'=>$this->clinic,'provider_payout_id'=>$id];
        $db->table('provider_payout_payments')->insert($history + ['amount'=>300,'payment_method'=>'cash',
            'liquidity_account'=>'safe_cash','paid_date'=>$this->day(),'created_by'=>$this->actor,'created_at'=>date('Y-m-d H:i:s')]);
        $paid = fn() => $db->table('provider_payout_payments')->where($history)->get()->getResultArray();
        $original = $paid();
        self::assertSame('SETTLEMENT_STALE', $confirm($before)['error']);
        $role = ['id'=>$this->role,'clinic_id'=>$this->clinic];
        $reports = $db->table('permissions')->where(['module'=>'finance','action'=>'reports'])->get()->getRow('id');
        $grant = ['role_id'=>$this->role,'permission_id'=>$reports];
        $db->table('roles')->where($role)->update(['is_doctor'=>1]);
        $db->table('role_permissions')->where($grant)->update(['granted'=>0]);
        $private = $review();
        self::assertTrue($private['success'], json_encode($private));
        self::assertArrayNotHasKey('earnings',$private['preview']);
        self::assertStringNotContainsString('overpayment',json_encode($private));
        $db->table('roles')->where($role)->update(['is_doctor'=>0]);
        $db->table('role_permissions')->where($grant)->update(['granted'=>1]);
        self::assertSame('SETTLEMENT_STALE',$confirm($private)['error']);
        $ready = $review();
        $impact = $ready['preview']['earnings'][0];
        self::assertSame('300.00',$impact['earned']);
        self::assertSame('300.00',$impact['paid']);
        self::assertSame($earned,$impact['revised_share']);
        self::assertSame($excess,$impact['overpayment']);
        self::assertSame($difference::label($excess,'ILS'),$impact['warning']);
        self::assertTrue($confirm($ready)['success']);
        self::assertSame($original, $paid());
        $row = $db->table('provider_payouts')->where($scope)->get()->getRowArray();
        self::assertSame($earned,$row['provider_share_amount']);
        self::assertSame('300.00',$row['provider_paid_amount']);
        self::assertSame(0,(int)$row['offset_pending']);
        self::assertSame(0.0,(float)$row['absorbed_amount']);
        self::assertSame([], $difference->reviews($this->clinic,$this->actor));
        $manager = $this->platformOperator();
        try {
            $this->openPlatformVisit($manager);
            $unresolved = $difference->reviews($this->clinic,$manager,$id);
            self::assertSame($excess,$unresolved[$id]['amount']);
            self::assertFalse($unresolved[$id]['pending']);
        } finally {
            $db->table('control_plane_audits')->where('actor_user_id',$manager)->delete();
        }
    }

    public function testSecondIdenticalReceiptLostResponseReplaysOnce(): void
    {
        $this->ensureLinkSchema();
        $invoice = $this->record(500);
        [$post,$pay,$requests] = $this->linkedPaymentRequests($invoice);
        $first = $pay('120.00');
        $second = $pay('120.00');
        $rows = fn() => $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'finance_id'=>$invoice])
            ->orderBy('id')->get()->getResultArray();
        $originals = $rows();
        $path = "/$second/correct";
        $terms = ['operation'=>'replace','new_date'=>$this->day(),'new_amount'=>'80.00','new_method'=>'cash','notes'=>'Wrong amount'];
        $review = $post($path, ['stage'=>'review'] + $terms);
        self::assertSame('260.00', $review['preview']['due_before']);
        self::assertSame('300.00', $review['preview']['due_after']);
        $wire = ['stage'=>'confirm'] + $review['wire'] + $terms;
        $post($path, $wire); // Client lost the response.
        $retry = $post($path, $wire);
        self::assertTrue($retry['request_replayed']);
        self::assertFalse($post("/$first/correct", $wire)['success']);
        $saved = $rows();
        self::assertSame($originals, array_slice($saved, 0, 2));
        self::assertSame(['payment','payment','void','payment'], array_column($saved, 'type'));
        self::assertSame($second, (int)$saved[2]['related_payment_id']);
        self::assertSame('80.00', $saved[3]['amount']);
        self::assertCount(4, $requests->completedReceipts($this->clinic, $invoice, $saved));
        self::assertSame('300.00', (new \App\Services\InvoiceCorrectionService($this->db))->position($this->clinic, $invoice)['outstanding']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testHistoricalPaymentThroughAuthorizedClinicVisit(bool $platform): void
    {
        $this->ensureLinkSchema();
        $this->db->table('roles')->where('id',$this->role)->update(['slug'=>'clinic_admin']);
        $this->login($platform ? 'ar' : 'en');
        $source = $this->record(100, true, $this->shiftDay($this->day(), -40));
        $first = $this->record(150);
        $second = $this->record(150);
        if ($platform) $this->openPlatformVisit($this->platformOperator());
        $page = $this->withSession()->withHeaders([])->get("finance/$source?correct=1");
        self::assertStringContainsString('data-rl-op="classify"', $page->response()->getBody());
        $post = function (string $action, array $values) use ($source): void {
            $wire = $this->linkRequest($action, $values);
            $url = $this->submitLink($source, $wire)->getRedirectUrl();
            self::assertStringContainsString('?review_link='.$wire['key'], $url, $action);
            $this->withSession()->withHeaders([])->get("finance/$source?review_link=".$wire['key'])->assertOK();
            $this->submitLink($source, ['confirm'=>'1','key'=>$wire['key']])->assertRedirect();
        };
        $due = fn($id)=>(string)$this->db->table('finances')->where('id',$id)->get()->getRow('balance_due');
        $post('classify', ['classification'=>'patient_advance']);
        $post('apply', ['amount'=>'60','target'=>(string)$first,'second'=>(string)$second,'split'=>'40']);
        self::assertSame(['90.00','110.00'], [$due($first),$due($second)]);
        $post('move', ['amount'=>'20','from'=>(string)$first,'target'=>(string)$second]);
        self::assertSame(['110.00','90.00'], [$due($first),$due($second)]);
        $post('release', ['amount'=>'60','from'=>(string)$second]);
        self::assertSame(['110.00','150.00'], [$due($first),$due($second)]);
        $post('replace', ['new_amount'=>'75.00','new_method'=>'cash','new_date'=>$this->day()]);
        self::assertSame('100.00', $this->db->table('finances')->where('id',$source)->get()->getRow('amount'));
        self::assertSame(1, $this->db->table('finance_receipt_links')->where(['clinic_id'=>$this->clinic,
            'receipt_id'=>$source,'operation'=>'void'])->countAllResults());
    }

    private function expensePreview(string $route, array $input): array
    {
        $url = $this->postFinance($route,$input)->getRedirectUrl();
        self::assertSame(1,preg_match('/[?]expense_review=([a-f0-9]{32})#expense-correction$/D',$url,$token));
        $path = dirname($route).'?expense_review='.$token[1];
        $page = $this->withSession()->withHeaders([])->get($path);
        $page->assertOK();
        $html = (string)$page->response()->getBody();
        self::assertStringContainsString('name="cancel" value="1"', $html);
        self::assertStringContainsString('name="preview" value="'.$token[1].'"', $html);
        self::assertSame(1,preg_match('/name="confirm" value="([a-f0-9]{64})"/',$html,$matches));
        return [['preview'=>$token[1],'confirm'=>$matches[1]],$html,$path];
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false,'en'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false,'ar'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true,'en'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true,'ar'])]
    public function testExpenseCorrectionRoute(bool $platform, string $locale): void
    {
        $db=$this->db;
        $day=$this->day();
        $id=$this->record(100,true,$day,['transaction_type'=>'expense','patient_id'=>null,
            'liquidity_account'=>null,'expense_category'=>'miscellaneous']);
        $db->table('finance_payments')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$id,'created_by'=>$this->actor,
            'amount'=>100,'currency'=>'ILS','amount_original'=>100,'exchange_rate'=>1,'payment_method'=>'cash',
            'liquidity_account'=>'bank','type'=>'payment','payment_date'=>$day,'created_at'=>$day.' 10:30:00']);
        $receipt=(string)$db->insertID();
        $path="finance/$id";
        $route="$path/expense-correction";
        $data=['receipt'=>$receipt,'method'=>'card','account'=>'bank','operation'=>'replace',
            'amount'=>'75','day'=>$day,'reason'=>'Original slip checked'];
        self::assertFalse((new \App\Services\BookingEvidence($db))->authorized($this->clinic,$this->actor));
        $db->table('roles')->where('id',$this->role)->update(['slug'=>'practice_manager']);
        $this->login($locale);
        if ($platform) {
            $this->openPlatformVisit($this->platformOperator());
            session()->set('cp_ui_locale',$locale);
        }
        $label = fn($key)=>lang('ExpenseCorrection.'.$key,[],$locale);
        $show = fn()=>$this->withSession()->withHeaders(['Accept-Language'=>$locale])->get($path);
        $show()->assertSee($label('title'));
        [$cancel,, $oldPath]=$this->expensePreview($route,$data);
        [$confirm,$html,$confirmationPath]=$this->expensePreview($route,$data);
        self::assertStringContainsString($label('confirm'),$html);
        self::assertNotSame($cancel['preview'],$confirm['preview']);
        $submit = function ($fields) use ($route) {
            $response=$this->postFinance($route,$fields);
            $response->assertRedirect();
            // CI may reuse the response object. Capture each redirect before the next request.
            return $response->getRedirectUrl();
        };
        $follow = function (string $url) {
            return $this->withSession()->withHeaders([])->get(parse_url($url,PHP_URL_PATH).'?'.parse_url($url,PHP_URL_QUERY));
        };
        $follow($submit($cancel+['cancel'=>'1']))->assertSee($label('cancelled'));
        $this->withSession()->get($oldPath)->assertDontSee($label('confirm'));
        $follow($submit($cancel))->assertSee($label('cancelled'));
        [$expired]=$this->expensePreview($route,$data);
        $keys=array_filter(array_keys(session()->getTempdata()),fn($key)=>str_ends_with($key,$expired['preview']));
        self::assertCount(1,$keys);
        $key=reset($keys);
        session()->setTempdata($key,['expires'=>time()-1]+session($key),900);
        $follow($submit($expired))->assertSee($label('expired'));
        $follow($submit($expired+['cancel'=>'1']))->assertSee($label('expired'));
        self::assertSame(1,$db->table('finance_payments')->where('finance_id',$id)->countAllResults());
        $this->withSession()->get($confirmationPath)->assertSee($label('confirm'));
        [$otherTab]=$this->expensePreview($route,$data);
        $saved=$submit($confirm);
        $cancelled=$submit($otherTab+['cancel'=>'1']);
        self::assertStringContainsString($otherTab['preview'],$cancelled);
        self::assertStringContainsString($confirm['preview'],$saved);
        foreach ([$saved,$submit($confirm)] as $result) {
            $page=$follow($result);
            $page->assertSee($label('saved'));
            $page->assertSee($label('history'));
        }
        $follow($cancelled)->assertSee($label('cancelled'));
        $this->withSession()->get($confirmationPath)->assertDontSee($label('confirm'));
        $doc=$db->table('finances')->where('id',$id)->get()->getRowArray();
        self::assertSame('25.00',$doc['balance_due']);
        self::assertSame('card',$doc['payment_method']);
        $events=$db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'finance',
            'entity_id'=>$id,'description'=>'expense_correction'])->orderBy('id')->get()->getResultArray();
        self::assertSame(['void','payment'],array_column($events,'action'));
        foreach ($events as $event) {
            $proof=json_decode($event['metadata'],true,flags:JSON_THROW_ON_ERROR);
            self::assertSame($platform,!empty($proof['visit']));
            self::assertSame((int)session('user_id'),(int)$event['user_id']);
            self::assertSame($data['reason'],$proof['reason']);
        }
        $replacement=$db->table('finance_payments')->where('finance_id',$id)->orderBy('id','DESC')->get()->getRow('id');
        [$reverse,$preview]=$this->expensePreview($route,['operation'=>'reverse','receipt'=>(string)$replacement,'reason'=>'Duplicate payment']);
        self::assertStringContainsString($label('confirmReverse'),$preview);
        $follow($submit($reverse))->assertSee($label('reversed'));
        $page=$show();
        $page->assertSee($label('reversed'));
        $page->assertDontSee($label('removed'));
        $page->assertSee('Duplicate payment');
        $page->assertSee(lang('Finance.no_payment',[],$locale));
        $this->withSession()->get("$path/invoice")->assertSee(lang('Finance.no_payment',[],$locale));
        $page->assertSee($label('history'));
        $page->assertDontSee($label('confirmReverse'));
        $doc=$db->table('finances')->where('id',$id)->get()->getRowArray();
        self::assertSame(['100.00','0.00','pending'],[$doc['balance_due'],$doc['amount_paid'],$doc['payment_status']]);
    }

    public function testExpenseCorrectionPartialSupplierReversalAndRollback(): void
    {
        $db=$this->db;
        $clinic=$this->clinic;
        $db->table('roles')->where('id',$this->role)->update(['slug'=>'clinic_admin']);
        $this->login('en');
        $day=$this->day();
        $prior=$this->shiftDay($day,-1);
        $db->table('suppliers')->insert(['clinic_id'=>$clinic,'name'=>'Synthetic supplier']);
        $supplier=(int)$db->insertID();
        $db->table('inventory')->insert(['clinic_id'=>$clinic,'item_name'=>'Synthetic supplies',
            'category'=>'supplies','supplier_id'=>$supplier]);
        $item=(int)$db->insertID();
        $db->table('inventory_stock_movements')->insert(['clinic_id'=>$clinic,'inventory_id'=>$item,
            'movement_type'=>'receive_stock','reference_type'=>'inventory_receive','quantity_change'=>3,
            'quantity_before'=>0,'quantity_after'=>3,'unit_cost'=>50,'total_cost'=>150]);
        $movement=(int)$db->insertID();
        $stock=fn()=>[$db->table('inventory')->where('id',$item)->get()->getRowArray(),
            $db->table('inventory_stock_movements')->where('inventory_id',$item)->get()->getResultArray()];
        $originalStock=$stock();
        $id=$this->record(150,false,$prior,['transaction_type'=>'expense','patient_id'=>null,
            'source_entity_type'=>'inventory_receive','source_entity_id'=>$movement,
            'supplier_id'=>$supplier,'expense_category'=>'inventory_purchase','payment_status'=>'partial',
            'amount_paid'=>100,'balance_due'=>50,'liquidity_account'=>null]);
        foreach ([30,70] as $amount) {
            $db->table('finance_payments')->insert(['clinic_id'=>$clinic,'finance_id'=>$id,'created_by'=>$this->actor,
                'amount'=>$amount,'currency'=>'ILS','amount_original'=>$amount,'exchange_rate'=>1,'payment_method'=>'cash',
                'liquidity_account'=>'safe_cash','type'=>'payment','payment_date'=>$prior,'created_at'=>$prior.' 10:30:00']);
        }
        $rid=(string)$db->insertID();
        $read=fn($end)=>(new \App\Services\FinanceStatementReadService($db))->statement($clinic,'supplier',$supplier,$prior,$end,'ILS',true);
        $review=fn($input,$revision=null)=>(new \App\Services\ExpenseCorrection($db))->review($clinic,$this->actor,$id,$input,$revision);
        $input=['receipt'=>$rid,'method'=>'bank_transfer','account'=>'bank','operation'=>'replace',
            'amount'=>'80','day'=>$day,'reason'=>'Reviewed supplier payment'];
        $snapshot=fn()=>[$db->table('finances')->where('id',$id)->get()->getRowArray(),
            $db->table('finance_payments')->where('finance_id',$id)->orderBy('id')->get()->getResultArray(),
            $db->table('activity_logs')->where(['entity_type'=>'finance','entity_id'=>$id])->countAllResults()];
        $start=$snapshot();
        $sources=function () use ($db,$clinic,$snapshot) {
            $row=(new \App\Services\MoneyTrailService($db))->displayDocuments($clinic,[$snapshot()[0]])[0];
            return [$row['settlement_method'],$row['settlement_account']];
        };
        self::assertSame(['cash','safe_cash'],$sources());
        foreach ([['amount'=>'120.01'],['day'=>'2026-02-30'],['reason'=>' '],['account'=>'unknown']] as $invalid) {
            try {$review($invalid+$input);self::fail('Invalid correction accepted');} catch (\DomainException) {}
        }
        $plan=$review($input);
        $other=$review(['amount'=>'81']+$input);
        if ($db->tableExists('finance_periods')) {
            $db->table('finance_periods')->insert(['clinic_id'=>$clinic,'through_day'=>$prior]);
            $period=$db->insertID();
            try {$review($input,$plan['revision']);self::fail();} catch (\DomainException) {}
            finally {$db->table('finance_periods')->where(['clinic_id'=>$clinic,'id'=>$period])->delete();}
        }
        $fail=function($query) {
            if (preg_match('/^INSERT INTO .*activity_logs/i',trim((string)$query))) throw new \LogicException('audit unavailable');
        };
        \CodeIgniter\Events\Events::on('DBQuery',$fail);
        try {$review($input,$plan['revision']);self::fail();} catch (\LogicException $e) {self::assertSame('audit unavailable',$e->getMessage());}
        finally {\CodeIgniter\Events\Events::removeListener('DBQuery',$fail);}
        self::assertSame($start,$snapshot());
        $review($input,$plan['revision']);
        try {$review($other['input'],$other['revision']);self::fail('Competing review accepted');} catch (\DomainException) {}
        self::assertSame('40.00',$snapshot()[0]['balance_due']);
        self::assertSame(['multiple_methods','multiple_accounts'],$sources());
        $list=(new \App\Models\FinanceModel($db))->getFinancesByClinic($clinic);
        self::assertSame('multiple_methods',array_column($list,null,'id')[$id]['settlement_method']);
        foreach (["finance/$id","finance/$id/invoice","finance/$id/edit"] as $url) {
            $this->withSession()->get($url)->assertSee(lang('Finance.multiple_methods'));
        }
        self::assertSame(1,$read($prior)['events_count']);
        self::assertEquals(120,$read($prior)['totals']['ILS']['closing']);
        self::assertEquals(40,$read($day)['totals']['ILS']['closing']);
        $replacement=$snapshot()[1][3];
        $reverse=['receipt'=>(string)$replacement['id'],'operation'=>'reverse']+$input;
        $review($reverse,$review($reverse)['revision']);
        self::assertSame('120.00',$snapshot()[0]['balance_due']);
        self::assertSame(['cash','safe_cash'],$sources());
        self::assertSame(1,$read($day)['events_count']);
        self::assertEquals(120,$read($day)['totals']['ILS']['closing']);
        self::assertSame($start[1],array_slice($snapshot()[1],0,2));
        self::assertSame($originalStock,$stock());
        self::assertSame($movement,(int)$snapshot()[0]['source_entity_id']);
        self::assertSame($supplier,(int)$snapshot()[0]['supplier_id']);
        if ($db->tableExists('api_tokens')) {
            $token=(new \App\Models\ApiTokenModel())->generateToken($this->actor,'expense-read');
            foreach (['',"/$id"] as $suffix) {
                $page=$this->withHeaders(['Authorization'=>'Bearer '.$token,'X-Clinic-Id'=>(string)$clinic])
                    ->get('/api/v1/finances'.$suffix);
                $page->assertOK();
                $rows=json_decode($page->response()->getBody(),true,flags:JSON_THROW_ON_ERROR);
                $row=$suffix ? $rows : array_column($rows,null,'id')[$id];
                self::assertSame('cash',$row['settlement_method']);
                self::assertArrayNotHasKey('settlement_account',$row);
            }
        }
    }

    public function testExpenseCorrectionSeparatesIdenticalPaymentsByCashier(): void
    {
        $db=$this->db;
        $clinic=$this->clinic;
        $db->table('roles')->where('id',$this->role)->update(['slug'=>'clinic_admin']);
        $this->login();
        $day=$this->day();
        $id=$this->record(100,true,$day,['transaction_type'=>'expense','patient_id'=>null,
            'expense_category'=>'miscellaneous','liquidity_account'=>null]);
        $other=$this->newUser('SecondCashier');
        $this->membership($other,$clinic,$this->role);
        foreach ([$this->actor,$other] as $actor) {
            $db->table('finance_payments')->insert(['clinic_id'=>$clinic,'finance_id'=>$id,'created_by'=>$actor,
                'amount'=>50,'currency'=>'ILS','amount_original'=>50,'exchange_rate'=>1,'payment_method'=>'cash',
                'liquidity_account'=>'safe_cash','type'=>'payment','payment_date'=>$day,'created_at'=>$day.' 10:30:00']);
            $ids[$actor]=(string)$db->insertID();
        }
        $path="finance/$id";
        $page=$this->withSession()->get($path);
        foreach ($ids as $actor=>$pid) {
            self::assertStringContainsString("data-payment=\"$pid\" data-operator=\"$actor\"", $page->response()->getBody());
        }
        $pid=$ids[$other];
        [$confirm,$review]=$this->expensePreview("$path/expense-correction",['operation'=>'reverse','receipt'=>$pid,'reason'=>'Duplicate']);
        self::assertStringContainsString("data-payment=\"$pid\" data-operator=\"$other\"",$review);
        self::assertStringContainsString('SecondCashier',$review);
        $this->postFinance("$path/expense-correction",$confirm)->assertRedirect();
        $cash=new \App\Services\FinanceCashReadService($db);
        $drawer=fn($who)=>array_sum($cash->dailyOwnerReceipts($clinic,$day,drawer:$who)['day']['cash']);
        self::assertSame(-5000,$drawer($this->actor));
        self::assertSame(0,$drawer($other));
    }

    public function testExpenseCorrectionSalaryCustodyAndFullReversal(): void
    {
        $db=$this->db;
        $clinic=$this->clinic;
        $db->table('roles')->where('id',$this->role)->update(['slug'=>'clinic_admin']);
        $this->login('en');
        $day=$this->day();
        $id=$this->record(100,true,$day,['transaction_type'=>'expense','expense_category'=>'salaries',
            'patient_id'=>null,'counterparty_name'=>'Synthetic employee','liquidity_account'=>null]);
        $operator=$this->newUser('Cashier');
        $this->membership($operator,$clinic,$this->role);
        $db->table('finance_payments')->insert(['clinic_id'=>$clinic,'finance_id'=>$id,'created_by'=>$operator,
            'amount'=>100,'currency'=>'ILS','amount_original'=>100,'exchange_rate'=>1,'payment_method'=>'cash',
            'liquidity_account'=>'safe_cash','type'=>'payment','payment_date'=>$day,'created_at'=>$day.' 10:30:00']);
        $pid=(string)$db->insertID();
        $service=new \App\Services\ExpenseCorrection($db);
        $cash=new \App\Services\FinanceCashReadService($db);
        $drawer=fn($who)=>array_sum($cash->dailyOwnerReceipts($clinic,$day,drawer:$who)['day']['cash']);
        foreach ([90,85,0] as $amount) {
            $input=['receipt'=>$pid,'method'=>'cash','account'=>'safe_cash','operation'=>$amount?'replace':'reverse',
                'amount'=>(string)$amount,'day'=>$day,'reason'=>'Reviewed salary slip'];
            $plan=$service->review($clinic,$this->actor,$id,$input);
            $service->review($clinic,$this->actor,$id,$input,$plan['revision']);
            self::assertSame(-100*$amount,$drawer($operator));
            self::assertSame(0,$drawer($this->actor));
            self::assertSame(-100*$amount,$drawer(0));
            $pid=(string)$db->table('finance_payments')->where(['finance_id'=>$id,'type'=>'payment'])->orderBy('id','DESC')->get()->getRow('id');
        }
        $doc=$db->table('finances')->where('id',$id)->get()->getRowArray();
        self::assertSame('Synthetic employee',$doc['counterparty_name']);
        self::assertSame('pending',$doc['payment_status']);
        self::assertSame('100.00',$doc['balance_due']);
        self::assertNull($doc['paid_date']);
        self::assertSame(0,$cash->ledger($clinic,$day,$day)['summary']['count']);
        self::assertFalse($service->allowed($clinic,$this->actor,['source_entity_type'=>'inventory_usage']+$doc));
        self::assertFalse($service->allowed($this->otherClinic,$this->actor,$doc));
    }

    public function testExpenseCorrectionCompetingConfirmations(): void
    {
        require_once dirname(__DIR__).'/_support/ReceiptAllocationRace.php';
        $db=$this->db;
        $clinic=$this->clinic;
        $db->table('roles')->where('id',$this->role)->update(['slug'=>'clinic_admin']);
        $this->login();
        $day=$this->day();
        $id=$this->record(100,true,$day,['transaction_type'=>'expense','patient_id'=>null,
            'liquidity_account'=>null,'expense_category'=>'miscellaneous']);
        $source=['clinic_id'=>$clinic,'finance_id'=>$id];
        $db->table('finance_payments')->insert($source+['created_by'=>$this->actor,
            'amount'=>100,'currency'=>'ILS','amount_original'=>100,'exchange_rate'=>1,'payment_method'=>'cash',
            'liquidity_account'=>'safe_cash','type'=>'payment','payment_date'=>$day,'created_at'=>$day.' 10:30:00']);
        $receipt=(string)$db->insertID();
        $service=new \App\Services\ExpenseCorrection($db);
        $cash=new \App\Services\FinanceCashReadService($db);
        $before=$cash->closingBalances($clinic,$day);
        foreach (['75','90'] as $amount) {
            $input=['receipt'=>$receipt,'operation'=>'replace','amount'=>$amount,'method'=>'card',
                'account'=>'bank','day'=>$day,'reason'=>'Verify funding '.$amount];
            $requests[]=[$input,$service->review($clinic,$this->actor,$id,$input)['revision']];
        }
        $results=\Tests\Support\ReceiptAllocationRace::race($db,$clinic,$this->actor,$id,$requests);
        $winners=array_keys(array_filter($results,fn($r)=>isset($r['after'])));
        self::assertCount(1,$winners);
        [$winner]=$winners;
        self::assertSame(['rejected'=>true],$results[1-$winner]);
        [$input,$revision]=$requests[$winner];
        self::assertTrue($service->review($clinic,$this->actor,$id,$input,$revision)['replayed']);
        $rows=$db->table('finance_payments')->where($source)->orderBy('id')->get()->getResultArray();
        self::assertSame(['payment','void','payment'],array_column($rows,'type'));
        self::assertSame([$rows[2]],array_values($service::candidates($rows)));
        self::assertSame($input['amount'].'.00',$rows[2]['amount']);
        self::assertCount(1,$service->history($clinic,$id));
        $after=$cash->closingBalances($clinic,$day);
        self::assertEquals($before['safe_cash']+100,$after['safe_cash']);
        self::assertEquals($before['bank']-$input['amount'],$after['bank']);
        self::assertEquals($before['total_liquid_funds']+100-$input['amount'],$after['total_liquid_funds']);
        self::assertEquals(100-$input['amount'],$db->table('finances')->where('id',$id)->get()->getRow('balance_due'));
    }

    public function testExpenseCorrectionsPreserveGrossAndRejectStaleReview(): void
    {
        $db=$this->db;
        $clinic=$this->clinic;
        $db->table('roles')->where('id',$this->role)->update(['slug'=>'clinic_admin']);
        $this->login('en');
        $service=new \App\Services\ExpenseCorrection($db);
        $cash=new \App\Services\FinanceCashReadService($db);
        $day=$this->day();
        $collector=$this->newUser('Expense cashier');
        $this->membership($collector,$clinic,$this->role);
        $drawer=fn($who)=>array_sum($cash->dailyOwnerReceipts($clinic,$day,drawer:$who)['day']['cash']);
        foreach ([[2100,'cash','bank','safe_cash'],[2000,'check','undeposited_checks','bank']] as [$amount,$method,$from,$to]) {
            $id=$this->record($amount,true,$day,['transaction_type'=>'expense','patient_id'=>null,
                'payment_method'=>$method,'liquidity_account'=>null,'expense_category'=>'miscellaneous']);
            $db->table('finance_payments')->insert(['clinic_id'=>$clinic,'finance_id'=>$id,'created_by'=>$collector,
                'amount'=>$amount,'currency'=>'ILS','amount_original'=>$amount,'exchange_rate'=>1,'payment_method'=>$method,
                'liquidity_account'=>$from,'type'=>'payment','payment_date'=>$day,'created_at'=>$day.' 10:30:00']);
            $receipt=(string)$db->insertID();
            $original=fn()=>$db->table('finance_payments')->where('id',$receipt)->get()->getRowArray();
            $before=$original();
            $balances=$cash->closingBalances($clinic,$day);
            $stats=fn()=>(new \App\Models\FinanceModel($db))->getFinanceStatsByClinic($clinic,$day,$day);
            $previous=$stats();
            $data=['receipt'=>$receipt,'method'=>$method,'account'=>$to,'operation'=>'replace',
                'amount'=>(string)$amount,'day'=>$day,'reason'=>'Reviewed funding evidence'];
            $review=fn($data,$revision=null)=>$service->review($clinic,$this->actor,$id,$data,$revision);
            $plan=$review($data);
            $review($data,$plan['revision']);
            self::assertTrue($review($data,$plan['revision'])['replayed']);
            self::assertSame($before,$original());
            self::assertSame(-210000,$drawer($collector));
            self::assertSame(0,$drawer($this->actor));
            self::assertSame(-210000,$drawer(0));
            $now=$cash->closingBalances($clinic,$day);
            self::assertEquals($balances[$from]+$amount,$now[$from]);
            self::assertEquals($balances[$to]-$amount,$now[$to]);
            self::assertSame($balances['total_liquid_funds'],$now['total_liquid_funds']);
            foreach (['total_expenses','net_income'] as $key) self::assertSame($previous[$key],$stats()[$key]);
            $ledger=$cash->ledger($clinic,$day,$day);
            self::assertCount(1,array_filter($ledger['rows'],fn($r)=>$r['finance_id']==$id));
            self::assertSame(0.0,(float)$ledger['summary']['inflow_total']);
            try {$review(['reason'=>'Other']+$data,$plan['revision']);self::fail();}catch(\DomainException){}
        }
    }

    public function testExpenseReviewRequiresPinnedSnapshotAndPreservesSettlement(): void
    {
        $db = $this->db;
        $clinic = $this->clinic;
        $db->table('roles')->where('id',$this->role)->update(['slug'=>'clinic_admin']);
        $this->login('en');
        $id = $this->record(500, true, '2025-02-01', ['transaction_type'=>'expense',
            'patient_id'=>null, 'expense_category'=>'salaries']);
        $db->table('finance_payments')->insert(['clinic_id'=>$clinic,'finance_id'=>$id,'created_by'=>$this->actor,
            'amount'=>500,'currency'=>'ILS','amount_original'=>500,'exchange_rate'=>1,'payment_method'=>'cash',
            'type'=>'payment','payment_date'=>'2025-02-01','created_at'=>'2025-02-01 10:30:00']);
        $snapshot = fn()=>[$db->table('finances')->where('id',$id)->get()->getRowArray(),
            $db->table('finance_payments')->where('finance_id',$id)->get()->getResultArray(),
            $db->table('settings')->where(['clinic_id'=>$clinic,'setting_key'=>'currency'])->get()->getResultArray()];
        $before = $snapshot();
        $review = new \App\Services\BookingEvidence($db);
        $config = config('FinanceCheckout');
        $prior = $config->bookingHistory;
        try {
            $config->bookingHistory = [$clinic=>['stored_zone'=>'UTC','clinic_zone'=>'Asia/Hebron','ranges'=>[
                ['clinic_id'=>$clinic,'from'=>'2025-02-01','through'=>'2025-02-02','unit'=>'ILS','source'=>'Synthetic archive'],
            ]]];
            $preview = fn()=>$review->preview($clinic,$this->actor,$id);
            self::assertSame('readOnly',$preview()['decision']);
            $config->bookingHistory[$clinic]['documents'] = [$id=>str_repeat('0',64)];
            self::assertSame('readOnly',$preview()['decision']);
            $config->bookingHistory[$clinic]['documents'][$id] = $review::fingerprint(...[...$before, []]);
            $proposal = $preview();
            self::assertSame('inferable',$proposal['decision']);
            $page = $this->withSession()->withHeaders([])->get("finance/$id");
            $page->assertOK();
            $page->assertSee(lang('Finance.expenseSettlement'));
            $page->assertSee(lang('ReceiptLink.confirmEvidence'));
            $wire = ['revision'=>$proposal['revision'],'reason'=>'Verified archive'];
            $route = "finance/$id/booking-evidence";
            foreach ([1,2] as $attempt) {
                $this->postFinance($route,$wire)->assertRedirect();
                self::assertSame(2,$db->table('activity_logs')->where(['clinic_id'=>$clinic,'entity_type'=>'finance',
                    'entity_id'=>$id,'action'=>'currency_evidence'])->countAllResults());
                self::assertSame($before,$snapshot());
            }
        } finally {
            $config->bookingHistory = $prior;
        }
    }

    public function testHistoricalReviewBindsInvoiceAndReceiptAtomically(): void
    {
        $db = $this->db;
        $clinic = $this->clinic;
        $db->table('roles')->where('id',$this->role)->update(['slug'=>'clinic_admin']);
        $this->login('ar');
        $id = $this->record(800, false, '2025-02-01', ['amount_paid'=>200,'balance_due'=>600,'payment_status'=>'partial']);
        $db->table('finance_payments')->insert(['clinic_id'=>$clinic,'finance_id'=>$id,'created_by'=>$this->actor,
            'amount'=>200,'currency'=>'ILS','amount_original'=>200,'exchange_rate'=>1,'payment_method'=>'cash',
            'type'=>'payment','payment_date'=>'2025-02-01','created_at'=>'2025-02-01 23:30:00']);
        $receipt = (int)$db->insertID();
        $original = fn()=>[$db->table('finances')->where('id',$id)->get()->getRowArray(),
            $db->table('finance_payments')->where('id',$receipt)->get()->getRowArray()];
        $before = $original();
        $events = fn()=>$db->table('activity_logs')->where(['clinic_id'=>$clinic,'entity_type'=>'finance',
            'entity_id'=>$id,'action'=>'currency_evidence'])->countAllResults();
        $config = config('FinanceCheckout');
        $prior = $config->bookingHistory;
        $review = new \App\Services\BookingEvidence($db);
        $account = function () use ($db,$clinic) {
            $trail = new \App\Services\MoneyTrailService($db, false);
            return $trail->patientLedgerAccount($clinic,$this->patient,'ILS',$this->day(),
                $trail->forPatient($clinic,$this->patient,true))['patientAccount'];
        };
        $statement = fn() => (new \App\Services\FinanceStatementReadService($db))
            ->selectedStatement($clinic,'patient',$this->patient,null,'','9999-12-31',true,1,1,'ILS',null)['statement'];
        self::assertNull($account()['net_cents']);
        self::assertArrayNotHasKey('net',$statement()['patient_balance']);
        $config->bookingHistory = [$clinic=>['stored_zone'=>'UTC','clinic_zone'=>'Asia/Hebron','ranges'=>[
            ['clinic_id'=>$clinic,'from'=>'2025-02-01','through'=>'2025-02-02','unit'=>'ILS','source'=>'Synthetic archive'],
        ]]];
        try {
            $preview = $review->preview($clinic,$this->actor,$id);
            self::assertSame(['2025-02-01','2025-02-02'], array_column($preview['rows'],'booking_day'));
            self::assertSame('inferable',$preview['decision']);
            $page = $this->withSession()->withHeaders([])->get("finance/$id?correct_receipt=$receipt");
            $page->assertOK();
            $page->assertSee('Synthetic archive');
            $page->assertSee(lang('ReceiptLink.evidenceAfter'));
            $page->assertSee('800.00 ILS');
            $page->assertSee('200.00 ILS');
            $wire = ['revision'=>$preview['revision'],'reason'=>'Historical source checked','correct_receipt'=>(string)$receipt];
            $route = "finance/$id/booking-evidence";
            $inserts = 0;
            $fail = static function ($query) use (&$inserts) {
                $sql = str_replace('`','',(string)$query);
                if (stripos($sql,'INSERT INTO activity_logs') !== false && str_contains($sql,'currency_evidence')
                    && ++$inserts === 2) throw new \RuntimeException('Synthetic failure on second proof');
            };
            \CodeIgniter\Events\Events::on('DBQuery',$fail);
            try {
                $this->postFinance($route,$wire)->assertRedirect();
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery',$fail);
            }
            self::assertSame(2,$inserts);
            self::assertSame(0,$events());
            $db->table('finance_payments')->where('id',$receipt)->update(['payment_date'=>'2025-02-02']);
            $this->postFinance($route,$wire)->assertRedirect();
            self::assertSame(0,$events());
            $db->table('finance_payments')->where('id',$receipt)->update(['payment_date'=>'2025-02-01','updated_at'=>$before[1]['updated_at']]);
            $wire['revision'] = $review->preview($clinic,$this->actor,$id)['revision'];
            $result = $this->postFinance($route,$wire);
            self::assertStringEndsWith("#receipt-$receipt",$result->getRedirectUrl());
            self::assertSame(2,$events());
            $this->postFinance($route,$wire)->assertRedirect();
            self::assertSame(2,$events());
            self::assertSame('verified',$review->preview($clinic,$this->actor,$id)['decision']);
            self::assertSame($before,$original());
            self::assertSame('600.00',(new \App\Services\InvoiceCorrectionService($db))->position($clinic,$id)['outstanding']);
            self::assertSame(60000,$account()['net_cents']);
            $resolved = $statement();
            self::assertSame('600.00',$resolved['patient_balance']['net']);
            self::assertSame(600.0,(float)$resolved['totals']['ILS']['closing']);
            $daily = (new \App\Services\FinanceCashReadService($db))->dailyOwnerReceipts($clinic,'2025-02-01');
            self::assertSame(20000,$daily['day']['totals']['gross']);
            $return = $this->withSession()->withHeaders([])->get("finance/$id?correct_receipt=$receipt");
            $return->assertOK();
            self::assertStringContainsString('data-selected-receipt="1"', $return->getBody());
        } finally {
            $config->bookingHistory = $prior;
        }
    }

    public function testHistoricalReviewBindsActorVisitAndAllEntries(): void
    {
        $clinic = $this->clinic;
        $id = $this->record(800, true, '2025-02-01');
        $original = fn() => $this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$id])->get()->getRowArray();
        $before = $original();
        $review = new \App\Services\BookingEvidence($this->db);
        $events = fn() => $this->db->table('activity_logs')->where(['clinic_id'=>$clinic,'entity_type'=>'finance',
            'entity_id'=>$id,'action'=>'currency_evidence'])->get()->getResultArray();
        $route = "finance/$id/booking-evidence";
        $config = config('FinanceCheckout');
        $prior = $config->bookingHistory;
        try {
            $config->bookingHistory = [$clinic=>['stored_zone'=>'UTC','clinic_zone'=>'Asia/Hebron','ranges'=>[]]];
            self::assertFalse($review->authorized($clinic, $this->actor));
            $this->db->table('roles')->where('id', $this->role)->update(['slug'=>'clinic_admin']);
            $this->login();
            $read = fn() => $review->preview($clinic, $this->actor, $id);
            $history = $config->bookingHistory;
            $config->bookingHistory = [];
            $breakdown = $read();
            self::assertSame('readOnly', $breakdown['decision']);
            self::assertSame('document.payment', $breakdown['rows'][0]['kind']);
            self::assertSame('2025-02-01', $breakdown['rows'][0]['effective_day']);
            self::assertNull($breakdown['rows'][0]['booking_day']);
            self::assertArrayNotHasKey('revision', $breakdown);
            $config->bookingHistory = $history;
            self::assertSame('unresolved', $read()['decision']);
            $range = ['clinic_id'=>$clinic,'from'=>'2025-02-01','through'=>'2025-02-02','unit'=>'ILS','source'=>'Synthetic archive'];
            $config->bookingHistory[$clinic]['ranges'] = [$range];
            $proposal = $read();
            self::assertSame('inferable', $proposal['decision']);
            $wire = ['revision'=>$proposal['revision'],'reason'=>'Checked the dated archive'];
            try {
                $this->postFinance($route, ['rendered_context'=>'stale'] + $wire);
                self::fail('Stale visit accepted.');
            } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
                self::assertSame([], $events());
            }
            self::assertSame([], $events());
            $config->bookingHistory[$clinic]['ranges'][] = ['unit'=>'USD'] + $range;
            self::assertSame('contradictory', $read()['decision']);
            $this->postFinance($route, $wire);
            self::assertSame([], $events());
            $config->bookingHistory[$clinic]['ranges'] = [$range];
            $this->postFinance($route, $wire);
            self::assertCount(1, $events());
            $this->postFinance($route, $wire);
            self::assertCount(1, $events());
            self::assertSame($this->actor, (int)$events()[0]['user_id']);
            self::assertSame('verified', $read()['decision']);
            self::assertSame('ILS', (new \App\Services\FinanceBookedCurrency($this->db))->documentUnit($clinic, $id));
            self::assertSame($before, $original());
        } finally {
            $config->bookingHistory = $prior;
        }
    }

    public function testLinkedCorrectionReviewsReplaysRollsBackAndTransfersOnlyTheSelectedPayment(): void
    {
        $this->ensureLinkSchema();
        $invoice = $this->record(500);
        [$post,$pay,$requests] = $this->linkedPaymentRequests($invoice);
        $read = fn() => $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'finance_id'=>$invoice])
            ->orderBy('id')->get()->getResultArray();
        $due = fn() => (new \App\Services\InvoiceCorrectionService($this->db))->position($this->clinic, $invoice)['outstanding'];
        $id = $pay('200.00');
        $path = "/$id/correct";
        $terms = ['operation'=>'replace','new_date'=>$this->day(),'new_amount'=>'150.01','new_method'=>'card','notes'=>'Wrong amount'];
        $review = fn() => $post($path, ['stage'=>'review'] + $terms);
        $confirm = fn($wire) => ['stage'=>'confirm'] + $wire + $terms;
        $initial = $review();
        self::assertTrue($initial['success'], json_encode($initial));
        self::assertSame('349.99', $initial['preview']['due_after']);
        $pay('50.00');
        self::assertSame('SETTLEMENT_STALE', $post($path, $confirm($initial['wire']))['error']);
        $before = $read();
        $reviewed = $review();
        self::assertSame('250.00', $reviewed['preview']['due_before']);
        self::assertSame('299.99', $reviewed['preview']['due_after']);
        $save = $confirm($reviewed['wire']);
        self::assertFalse($post($path, ['new_amount'=>'101.00'] + $save)['success']);
        foreach (['450.01'=>'RECEIPT_DUE_EXCEEDED', '150.010'=>'RECEIPT_INVALID_AMOUNT',
            '0.00'=>'RECEIPT_INVALID_AMOUNT', '-1'=>'RECEIPT_INVALID_AMOUNT'] as $amount=>$code) {
            $result = $post($path, ['stage'=>'review','new_amount'=>(string)$amount] + $terms);
            self::assertFalse($result['success']);
            self::assertSame($code, $result['error']);
            self::assertSame($code === 'RECEIPT_DUE_EXCEEDED' ? lang('ReceiptLink.replacementMaximum', ['450.00 ILS']) : lang('ReceiptLink.invalidAmount'), $result['message']);
        }
        self::assertSame($before, $read());
        self::assertSame('250.00', $due());
        $this->setReceiptLinksEnabled(false);
        self::assertFalse($post($path, $save)['success']);
        $this->setReceiptLinksEnabled(true);
        $this->withFailureTrigger('fail_linked_payment', 'finance_payments', "NEW.type='payment' AND NEW.finance_id=$invoice",
            function () use ($post, $path, $save): void {
                self::assertFalse($post($path, $save)['success']);
                self::assertSame(0, $this->db->transDepth);
                $this->db->resetTransStatus();
            });
        self::assertSame($before, $read());
        self::assertSame('250.00', $due());
        self::assertSame(0, $this->db->table('finance_settlement_requests')->where('request_key',$save['request_key'])->countAllResults());
        $result = $post($path, $save);
        self::assertTrue($result['success'], json_encode($result));
        self::assertSame('299.99', $due());
        $replay = $post($path, $save);
        self::assertTrue($replay['request_replayed']);
        self::assertSame($result['settlement_result'], $replay['settlement_result']);
        self::assertSame('SETTLEMENT_IDENTITY_CONFLICT', $post($path, ['notes'=>'different'] + $save)['error']);
        $rows = $read();
        self::assertSame($before, array_slice($rows,0,2));
        self::assertSame(['payment','payment','void','payment'], array_column($rows,'type'));
        self::assertSame($id, (int)$rows[2]['related_payment_id']);
        self::assertSame('bank', $rows[3]['liquidity_account']);
        self::assertCount(4, $requests->completedReceipts($this->clinic,$invoice,$rows));
        $next = (int)$rows[3]['id'];
        $move = "/$next/correct";
        $target = $this->createPatient('destination');
        $transfer = ['operation'=>'transfer','destination_patient'=>(string)$target,'notes'=>'Wrong patient'];
        $preview = $post($move, ['stage'=>'review'] + $transfer);
        self::assertSame('450.00', $preview['preview']['due_after']);
        self::assertSame('150.01', $preview['preview']['new']['amount']);
        $save = ['stage'=>'confirm'] + $transfer + $preview['wire'];
        $this->db->table('patients')->where(['clinic_id'=>$this->clinic,'id'=>$target])->update(['last_name'=>'Changed']);
        self::assertSame('SETTLEMENT_STALE', $post($move, $save)['error']);
        self::assertSame($rows, $read());
        $save = ['stage'=>'confirm'] + $transfer + $post($move, ['stage'=>'review'] + $transfer)['wire'];
        $this->withFailureTrigger('fail_advance_audit', 'activity_logs', "NEW.action='create' AND NEW.clinic_id={$this->clinic}",
            function () use ($post, $move, $save): void {
                self::assertFalse($post($move, $save)['success']);
                self::assertSame(0, $this->db->transDepth);
                $this->db->resetTransStatus();
            });
        self::assertSame($rows, $read());
        self::assertSame('299.99', $due());
        self::assertSame(0, $this->db->table('finances')->where(['clinic_id'=>$this->clinic,'patient_id'=>$target])->countAllResults());
        $result = $post($move, $save);
        self::assertTrue($result['success'], json_encode($result));
        self::assertTrue($post($move, $save)['request_replayed']);
        self::assertSame('450.00', $due());
        $advance = $result['settlement_result']['outcome']['advance_id'];
        $credits = $this->db->table('finances')->where(['clinic_id'=>$this->clinic,'patient_id'=>$target])->get()->getResultArray();
        self::assertCount(1, $credits);
        self::assertSame($advance, (int)$credits[0]['id']);
        self::assertSame('150.01', $credits[0]['amount_paid']);
        self::assertSame('card', $credits[0]['payment_method']);
        self::assertCount(5, $requests->completedReceipts($this->clinic,$invoice,$read()));
    }

    public function testMethodCorrectionRetainsSplitAndRollsBackIfReapplicationFails(): void
    {
        $this->ensureLinkSchema();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $source = $this->record(800,true);
        $paid = $this->record(500);
        $partial = $this->record(300);
        $this->previewAndConfirm($service,$source,$this->linkRequest('apply',[
            'target'=>(string)$paid,'amount'=>'500.00','second'=>(string)$partial,'split'=>'200.00',
        ]));
        $read = fn() => $this->db->table('finances')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        $before = $read();
        $edit = $this->linkRequest('replace',['new_method'=>'card','new_date'=>$this->day(),'new_amount'=>'800.00']);
        $call = fn($terms,$revision=null) => $service->execute($this->clinic,$this->actor,$source,$terms,$revision);
        $edit['note'] = 'Retain invoice split';
        $short = ['new_amount'=>'699.99']+$edit;
        $this->rejectCode(fn() => $call($short), 'RECEIPT_REVIEW_SPLIT');
        $this->rejectCode(fn() => $call($short, str_repeat('0',64)), 'SETTLEMENT_STALE');
        $proof = $call($edit);
        self::assertSame('100.00',$proof['replacement']['available']);
        self::assertSame('0.00',$proof['changes'][$paid]['after']);
        self::assertSame('100.00',$proof['changes'][$partial]['after']);
        $this->withFailureTrigger('fail_retained_apply','finance_receipt_links',"NEW.operation='apply' AND NEW.leg=2",
            function () use ($call,$edit,$proof): void {
                $failed = false;
                try { $call($edit,$proof['current']); } catch (\Throwable) { $failed = true; }
                self::assertTrue($failed);
                self::assertSame(0,$this->db->transDepth);
                $this->db->resetTransStatus();
            });
        self::assertSame($before,$read());
        [, $posted] = $this->previewAndConfirm($service,$source,$edit);
        $after = $read();
        self::assertCount(count($before)+1,$after);
        foreach (['amount_paid','balance_due','payment_status'] as $field) {
            self::assertSame(array_column($before,$field,'id'),array_column(array_slice($after,0,count($before)),$field,'id'));
        }
        $links = $service::history($this->db,$this->clinic,$posted['replacement_id']);
        self::assertCount(2,$links);
        $logs = $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'finance',
            'entity_id'=>$posted['replacement_id'],'description'=>'receipt_replacement'])->get()->getResultArray();
        self::assertCount(1,$logs);
        $meta = json_decode($logs[0]['metadata'],true,512,JSON_THROW_ON_ERROR);
        self::assertSame($source,$meta['source_finance_id']);
        self::assertSame(array_map('intval',array_column($links,'id')),$meta['link_ids']);
        self::assertSame('100.00',$meta['available_after']);
        self::assertSame(['Retain invoice split','Retain invoice split'],
            array_column($service::displayHistory($this->db,$this->clinic,$posted['replacement_id']),'note'));
        $state = $service::funds(80000,$links);
        self::assertSame([$paid=>50000,$partial=>20000],$state['linked']);
        self::assertSame(10000,$state['free']);
        self::assertSame('bank',end($after)['liquidity_account']);
    }

    public function testPaymentReplacementBindsBothPatientsAndReversesOnlyOnce(): void
    {
        $this->ensureLinkSchema();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $clinic = $this->clinic;
        $actor = $this->actor;
        $source = $this->record(390, true, null, ['notes'=>'Private original']);
        $edit = $this->linkRequest('replace', ['new_method'=>'card', 'new_date'=>$this->day(), 'new_amount'=>'400.00']);
        $call = fn ($id, $terms, $revision = null) => $service->execute($clinic, $actor, $id, $terms, $revision);
        $this->reject(fn () => $call($source, ['new_amount'=>'-1'] + $edit));
        $this->reject(fn () => $service->execute($clinic, $actor, $source, $edit, null, true, 'api'));
        $proof = $call($source, $edit)['current'];
        $this->reject(fn () => $call($source, ['new_amount'=>'800'] + $edit, $proof));
        [, $result] = $this->previewAndConfirm($service, $source, $edit);
        $corrected = $result['replacement_id'];
        $original = $this->withSession()->get("/finance/$source");
        $original->assertSee(lang('ReceiptLink.correctedPayment'));
        $original->assertDontSee(lang('ReceiptLink.recordVerifiedPayment'));
        $row = fn ($id) => $this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$id])->get()->getRowArray();
        self::assertSame('390.00', $row($source)['total_amount']);
        self::assertSame('400.00', $row($corrected)['total_amount']);
        self::assertSame('bank', $row($corrected)['liquidity_account']);
        $invoice = $this->record(8600);
        $this->previewAndConfirm($service, $corrected, $this->linkRequest('apply', ['target'=>(string)$invoice,'amount'=>'400.00']));
        $patient = $this->createPatient('target');
        $move = $this->linkRequest('transfer', ['destination_patient'=>(string)$patient]);
        $this->reject(fn () => $call($corrected, ['destination_patient'=>(string)$this->patient] + $move));
        $preview = $call($corrected, $move);
        self::assertSame('8600.00', $preview['changes'][$invoice]['after']);
        $this->db->table('patients')->where(['clinic_id'=>$clinic, 'id'=>$patient])->update(['first_name'=>'Renamed']);
        $this->reject(fn () => $call($corrected, $move, $preview['current']));
        $proof = $call($corrected, $move)['current'];
        $this->withFailureTrigger('fail_replacement','activity_logs',"NEW.description='receipt_replacement'",
            function () use ($call,$corrected,$move,$proof): void {
                $failed = false;
                try { $call($corrected, $move, $proof); } catch (\Throwable $e) { $failed = true; }
                self::assertTrue($failed);
                self::assertSame(0, $this->db->transDepth);
                $this->db->resetTransStatus();
            });
        self::assertSame(0, $this->db->table('finances')->where(['clinic_id'=>$clinic,'patient_id'=>$patient])->countAllResults());
        self::assertSame('8200.00', $row($invoice)['balance_due']);
        [, $posted] = $this->previewAndConfirm($service, $corrected, $move);
        $moved = $row($posted['replacement_id']);
        self::assertSame([], $service::history($this->db,$clinic,$posted['replacement_id']));
        self::assertSame('400.00', $preview['replacement']['available']);
        self::assertSame($patient, (int) $moved['patient_id']);
        self::assertEmpty($moved['notes']);
        self::assertSame('8600.00', $row($invoice)['balance_due']);
        $this->withSession()->get("/patient/$patient?tab=finances")->assertSee('400.00 ILS');
        $stats = json_decode($this->withSession()->get('/finance/stats')->getJSON(), true, flags:JSON_THROW_ON_ERROR);
        self::assertEquals([400,0,400], [$stats['money_received'],$stats['money_paid'],$stats['recorded_funds']]);
    }

    public function testPaymentDistributionIsAtomicAndReplayBound(): void
    {
        $this->ensureLinkSchema();
        $today = $this->day();
        $second = $this->record(1000);
        $first = $this->record(500, false, $this->shiftDay($today, -1));
        $url = "/finance/statements?kind=patient&task=receive&lookup=invoices&distribute=1&account={$this->patient}";
        $lookup = $this->withSession()->withHeaders(['X-Studio-Context'=>\App\Libraries\StudioContext::marker(),
            'X-Requested-With'=>'XMLHttpRequest'])->get($url);
        $lookup->assertOK();
        $rows = json_decode($lookup->getJSON(), true, flags:JSON_THROW_ON_ERROR)['rows'];
        self::assertSame([$first, $second], array_column($rows, 'id'));
        self::assertSame([true, true], array_column($rows, 'eligible'));
        $terms = ['amount_original'=>'700.00', 'payment_preview'=>'1', 'request_key'=>bin2hex(random_bytes(24)), 'after_payment'=>'distribute',
            'distribution'=>['credit'=>'0.00', 'rows'=>[
                $first=>['due'=>'500.00', 'amount'=>'400.00'], $second=>['due'=>'1000.00', 'amount'=>'300.00'],
            ]]];
        $save = fn(array $post, bool $retry = true) => $this->recordWebPayment($this->clinic, $today, $post, $retry);
        $balances = fn() => array_column($this->db->table('finances')->where('clinic_id', $this->clinic)
            ->whereIn('id', [$first, $second])->orderBy('id')->get()->getResultArray(), 'balance_due');
        $count = fn(string $table) => $this->db->table($table)->where('clinic_id', $this->clinic)->countAllResults();
        $initial = $count('finances');
        $stale = $terms;
        $stale['distribution']['rows'][$second]['due'] = '1100.00';
        $save($stale);
        $invalid = $terms;
        $invalid['distribution']['rows'][$first]['amount'] = '400.001';
        $save($invalid);
        $save(['payment_preview'=>'1', 'request_key'=>$terms['request_key']]);
        $save(['request_key'=>''] + $terms);
        $save(['after_payment'=>'credit'] + $terms);
        $this->setReceiptLinksEnabled(false);
        $save($terms);
        $this->setReceiptLinksEnabled(true);
        $this->withFailureTrigger('fail_split', 'finance_receipt_links', 'NEW.leg=2', function () use ($save, $terms) {
            $save($terms);
            $this->db->resetTransStatus();
        });
        self::assertSame($initial, $count('finances'));
        self::assertSame(0, $count('finance_receipt_links'));
        self::assertSame(['1000.00','500.00'], $balances());
        $save($terms, false);
        $save($terms, false);
        $save($stale);
        self::assertSame($initial + 1, $count('finances'));
        self::assertSame(2, $count('finance_receipt_links'));
        self::assertSame(['700.00','100.00'], $balances());
        $this->withSession()->withHeaders([])->get("/patient/{$this->patient}?tab=finances")->assertSee('800.00 ILS');
        $save(['request_key'=>bin2hex(random_bytes(24))] + $terms);
        $credit = ['payment_preview'=>'1', 'after_payment'=>'credit', 'request_key'=>bin2hex(random_bytes(24))];
        $save($credit, false);
        $save($credit, false);
        self::assertSame(['700.00','100.00'], $balances());
        self::assertSame($initial + 2, $count('finances'));
    }

    public function testReviewingANewPaymentLeavesInvoicesUntouchedUntilConfirmation(): void
    {
        $this->ensureLinkSchema();
        $invoice = $this->record(8600);
        $origin = "patient/{$this->patient}?tab=finances";
        $destination = $this->recordWebPayment($this->clinic, $this->day(), ['after_payment'=>'allocate', 'return_to'=>$origin]);
        parse_str(parse_url($destination, PHP_URL_QUERY), $query);
        self::assertSame('apply', $query['receipt_action']);
        self::assertSame($origin, $query['return_to']);
        self::assertSame('receipt-links', parse_url($destination, PHP_URL_FRAGMENT));
        self::assertSame('8600.00', $this->db->table('finances')->where(['id'=>$invoice,'clinic_id'=>$this->clinic])->get()->getRow('balance_due'));
        $this->withSession()->get('/' . $origin)->assertSee('8,525.00 ILS');
    }

    public function testUnappliedWebPaymentRetainsItsCreditAcrossBusinessDays(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $today = $this->day();
        foreach ([$today, $this->shiftDay($today, -2)] as $paid) {
            $this->recordWebPayment($clinic, $paid);
            $payment = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'patient_id'=>$this->patient,
                'transaction_type'=>'payment', 'paid_date'=>$paid])->get()->getRowArray();
            self::assertNotNull($payment);
            $payment['booked_currency'] = (new \App\Services\FinanceBookedCurrency($this->db))
                ->documentUnit($clinic, (int) $payment['id']);
            self::assertSame('ILS', $payment['booked_currency']);
            $allocation = new \App\Services\ReceiptAllocation($this->db);
            foreach ([0, 1, 31, 366] as $offset) {
                $asOf = (new \DateTimeImmutable($today))->modify("+$offset days")->format('Y-m-d');
                $restrictions = $allocation->batchLedgerRestrictions($clinic, [$payment], $asOf);
                $credits = $allocation->patientCredits($clinic, [$payment], $asOf, $restrictions);
                self::assertSame([(int) $payment['id'] => 7500], $credits);
                $account = \App\Services\FinanceDocumentSummary::patientAccount([$payment], [], [], 'ILS', $asOf, $credits);
                self::assertSame(-7500, $account['net_cents']);
            }
        }
        $this->withSession()->get("/patient/{$this->patient}?tab=finances")->assertSee('150.00 ILS');
    }

    public function testPatientStatementTracksExistingCashThroughAllocationReleaseAndVoid(): void
    {
        $this->ensureLinkSchema();
        $access = new \App\Services\PermissionService($this->db);
        foreach (['view','edit'] as $action) self::assertTrue($access->hasPermission($this->actor, 'finance', $action));
        self::assertFalse(\App\Services\ReceiptReplacement::mayCorrectOthers($access, $this->actor));
        $invoice = $this->record(8600);
        $receipts = [800 => $this->record(800, true), 500 => $this->record(500, true), 390 => $this->record(390, true)];
        self::assertSame(3, $this->db->table('finances')->whereIn('id', array_values($receipts))->where([
            'clinic_id'=>$this->clinic, 'created_by'=>$this->actor, 'paid_date'=>$this->day(), 'transaction_date'=>$this->day(),
        ])->countAllResults());
        $assertStatement = function (int $owed, int $outstanding, int $credit, int $retained): void {
            $response = $this->withSession()->get("/patient/{$this->patient}?tab=finances");
            $response->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($response->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            $xpath = new \DOMXPath($doc);
            $root = '//*[@id="finances-content"]//section[@class="patient-finance-workspace"]';
            $money = static fn(int $amount) => number_format($amount, 2) . ' ILS';
            self::assertSame(lang('Finance.patientOwes'), $xpath->evaluate("normalize-space($root//h2[bdi]/text())"));
            self::assertSame($money($owed), $xpath->evaluate("string($root//h2/bdi)"));
            foreach (['invoiceOutstanding'=>$outstanding, 'unappliedMoney'=>$credit] as $label=>$expected) {
                $term = lang('Finance.'.$label);
                $value = "$root//dl[@class='patient-statement']//dt[normalize-space(.)='$term']/following-sibling::dd[1]/bdi";
                self::assertSame(1, $xpath->query($value)->length);
                self::assertSame($money($expected), $xpath->evaluate("string($value)"));
            }
            $cash = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($this->clinic, $this->day())['day']['totals'];
            self::assertSame(169000, $cash['gross']);
            $monthly = (new \App\Models\FinanceModel($this->db))->getMonthlyRevenueByClinic($this->clinic, substr($this->day(), 0, 4));
            self::assertSame([['month' => (int) substr($this->day(), 5, 2), 'total_amount' => (float) $retained]], $monthly);
            self::assertSame($retained * 100, $cash['net']);
            self::assertSame((1690 - $retained) * 100, $cash['corrections']);
            self::assertSame(0, $cash['refunds']);
        };

        $overview = $this->withSession()->get("/patient/{$this->patient}");
        $overview->assertOK();
        $html = $overview->response()->getBody();
        self::assertStringContainsString('data-deferred-ledger', $html);
        self::assertStringNotContainsString('class="patient-finance-workspace"', $html);
        self::assertStringContainsString('data-app-drawer-open="patientPaymentDrawer"', $html);
        self::assertStringContainsString('data-invoice-distribution', $html);
        $assertStatement(6910, 8600, 1690, 1690);
        $due = 8600;
        foreach ($receipts as $amount => $receipt) {
            $due -= $amount;
            $this->confirmLinkOverWeb($receipt, $this->linkRequest('apply', [
                'target' => (string) $invoice, 'amount' => (string) $amount,
            ]), '0.00', "$due.00");
        }
        $assertStatement(6910, 6910, 0, 1690);
        $this->confirmLinkOverWeb($receipts[500], $this->linkRequest('release', [
            'from' => (string) $invoice, 'amount' => '500',
        ]), '500.00', '7410.00');
        $assertStatement(6910, 7410, 500, 1690);
        $this->confirmLinkOverWeb($receipts[500], $this->linkRequest('void'), null, null);
        $assertStatement(7410, 7410, 0, 1190);
    }

    public function testMonthlyRevenuePreservesSparseYearsAndContinuousRanges(): void
    {
        $this->ensureLinkSchema();
        $this->db->table('settings')->where(['clinic_id'=>$this->clinic, 'setting_key'=>'currency'])
            ->update(['created_at'=>'2025-12-31 00:00:00', 'updated_at'=>'2025-12-31 00:00:00']);
        $this->record(125, true, '2025-12-31', ['transaction_date' => '2026-01-01']);
        $this->record(100, true, '2026-01-01', ['transaction_date' => '2025-12-30']);
        $this->record(25, true, '2026-01-02', ['transaction_type' => 'refund', 'transaction_date' => '2026-02-01']);
        $this->record(40, true, '2026-03-31');
        $this->record(90, true, '2026-04-01');
        $invoice = $this->record(500, false, '2026-01-15');
        foreach ([
            ['payment', '2026-01-31', '80.25'], ['refund', '2026-03-01', '10.50'],
            ['payment', '2026-03-30', '20.25'], ['void', '2026-04-01', '20.25'],
        ] as [$type, $date, $amount]) {
            $this->db->table('finance_payments')->insert([
                'clinic_id' => $this->clinic, 'finance_id' => $invoice, 'payment_date' => $date,
                'type' => $type, 'amount' => $amount, 'currency' => 'ILS', 'amount_original' => $amount,
                'exchange_rate' => 1, 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
                'created_by' => $this->actor, 'created_at' => "$date 12:00:00",
            ]);
        }
        $model = new \App\Models\FinanceModel($this->db);
        $expected = [
            ['month' => 1, 'total_amount' => 155.25],
            ['month' => 3, 'total_amount' => 49.75],
            ['month' => 4, 'total_amount' => 69.75],
        ];
        self::assertSame($expected, $model->getMonthlyRevenueByClinic($this->clinic, '2026'));
        $stats = $model->getFinanceStatsByClinic($this->clinic, '2026-01-01', '2026-01-31');
        self::assertSame(155.25, $stats['total_revenue']);
        self::assertSame(500.0, $stats['total_invoices']);
        $model->where('transaction_type', 'expense');
        self::assertSame($expected, $model->getMonthlyRevenue(2026));
        self::assertNull($model->getMonthlyRevenue(2026, $this->otherClinic));
        self::assertNull($model->getMonthlyRevenue(2026, 0));
        self::assertNull($model->getMonthlyRevenueByClinic($this->clinic, '2026-02'));
        self::assertNull($model->getMonthlyRevenueByClinic($this->otherClinic, 2026));
        self::assertNull($model->getMonthlyRevenueByClinicRange($this->otherClinic, '2026-01-01', '2026-03-31'));
        $range = $model->getMonthlyRevenueByClinicRange($this->clinic, '2025-12-31', '2026-04-01');
        self::assertSame(['2025-12','2026-01','2026-02','2026-03','2026-04'], array_column($range, 'month_key'));
        self::assertSame([125.0, 155.25, 0.0, 49.75, 69.75], array_column($range, 'total_amount'));
        $this->record(5, true, '2025-12-30');
        $range = $model->getMonthlyRevenueByClinicRange($this->clinic, '2025-12-30', '2026-01-31');
        self::assertSame([null, 155.25], array_column($range, 'total_amount'));
        self::assertNull($model->getFinanceStatsByClinic($this->clinic, '2025-12-30', '2026-01-31')['total_revenue']);
    }

    public function testFailedRevenueReadIsNotAnEmptyYear(): void
    {
        $model = new \App\Models\FinanceModel($this->db);
        $dashboard = (new \ReflectionClass(\App\Controllers\Dashboard::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($dashboard, 'financeModel'))->setValue($dashboard, $model);
        $chart = new \ReflectionMethod($dashboard, 'getMonthlyRevenueForChartByClinic');
        self::assertSame(array_fill(0, 12, 0), array_column($chart->invoke($dashboard, $this->clinic), 'total_amount'));
        // Shadow only this disposable connection's table and restore it even on assertion failure.
        $table = $this->db->escapeIdentifiers($this->db->prefixTable('finance_payments'));
        $this->db->query("CREATE TEMPORARY TABLE {$table} (id INT)");
        try {
            self::assertNull($chart->invoke($dashboard, $this->clinic));
            self::assertNull($model->getFinanceStatsByClinic($this->clinic)['total_revenue']);
            self::assertNull($model->getMonthlyRevenueByClinicRange($this->clinic, '2026-01-01', '2026-12-31'));
        } finally {
            $this->db->query("DROP TEMPORARY TABLE {$table}");
        }
        self::assertSame([], $model->getMonthlyRevenueByClinic($this->clinic));
    }

    public function testCashAndDebtAreConserved(): void
    {
        $clinic = $this->clinic;
        $actor = $this->actor;
        $source = $this->record(200, true);
        $invoice = $this->record(500);
        $service = new \App\Services\ReceiptAllocation($this->db);
        $request = fn($op) => ['operation'=>$op, 'key'=>bin2hex(random_bytes(16)), 'reason'=>'Synthetic correction'];
        $apply = $request('apply') + ['target'=>(string)$invoice, 'amount'=>'200'];
        if (!$this->db->tableExists(\App\Services\ReceiptAllocation::TABLE)) {
            $this->reject(fn() => $service->execute($clinic, $actor, $source, $apply));
            $this->ensureLinkSchema();
        }
        $cash = fn() => (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $this->day())['day']['totals'];
        $balance = fn($id) => (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $id)['outstanding_cents'];
        $post = function ($source, $input) use ($service, $clinic, $actor) {
            $preview = $service->execute($clinic, $actor, $source, $input);
            $result = $service->execute($clinic, $actor, $source, $input, $preview['current']);
            self::assertFalse($result['replayed']);
            self::assertSame($result['id'], $service->execute($clinic, $actor, $source, $input, $preview['current'])['id']);
            $this->reject(fn() => $service->execute($clinic, $actor, $source, ['reason'=>'Changed']+$input, $preview['current']));
            return $preview;
        };
        $this->reject(fn() => $service->execute($this->otherClinic, $actor, $source, $apply));
        $this->reject(fn() => $service->execute($clinic, $actor, $source, ['amount'=>'201']+$apply));
        $second = $request('apply') + $apply;
        $old = $service->execute($clinic, $actor, $source, $second);
        $this->reject(fn() => $service->execute($clinic, $actor, $source, ['amount'=>'10']+$second, $old['current']));
        $this->reject(fn() => $service->execute($clinic, $actor, $source, $apply, $old['current']));
        self::assertSame('0.00', $post($source, $apply)['available']);
        $this->reject(fn() => $service->execute($clinic, $actor, $source, $second, $old['current']));
        // R3 replaces linked-void refusal with a single atomic preview showing release + reversal;
        // preview only here to keep the conservation counts below unchanged.
        $linkedVoidPreview = $service->execute($clinic, $actor, $source, $request('void'));
        self::assertSame('void', $linkedVoidPreview['operation']);
        self::assertSame('0.00', $linkedVoidPreview['available']);
        self::assertSame('500.00', $linkedVoidPreview['changes'][$invoice]['after']);
        self::assertSame(30000, $balance($invoice));
        self::assertSame(20000, $cash()['net']);
        $wrong = $this->record(200, true);
        $post($wrong, $request('void'));
        self::assertSame(30000, $balance($invoice));
        self::assertSame(20000, $cash()['net']);
        self::assertSame(20000, $cash()['corrections']);
        self::assertSame(0, $cash()['refunds']);
        $a = (string)$this->record(250);
        $b = (string)$this->record(100);
        $split = $this->record(150, true);
        $preview = $post($split, $request('apply') + ['amount'=>'100','target'=>$a,'second'=>$b,'split'=>'50']);
        self::assertSame('150.00', $preview['amount']);
        self::assertSame([15000,5000], [$balance((int)$a),$balance((int)$b)]);
        $post($split, $request('move') + ['from'=>$a,'target'=>$b,'amount'=>'50']);
        self::assertSame([20000,0], [$balance((int)$a),$balance((int)$b)]);
        $dated = (new \App\Services\FinanceObligationReadService($this->db))->patientPositions(
            $clinic, $this->patient, [$invoice,$a,$b]);
        self::assertSame([300.0,200.0,0.0],array_map(fn($id)=>(float)$dated[$id]['remaining'],[$invoice,$a,$b]));
        self::assertEmpty(array_filter(array_column($dated,'history_unknown')));
        $display = (new \App\Services\InvoiceCorrectionReadService($this->db))->positions($clinic, [$invoice,$a,$b]);
        self::assertSame(20000,$display[$a]['remaining_base_cents']);
        $choices = (new \App\Services\FinanceStatementReadService($this->db))->openInvoices($clinic,$this->patient,'ILS');
        self::assertSame(2,$choices['count']);
        self::assertSame('500.00',$choices['total']);
        self::assertSame(35000, $cash()['net']);
        self::assertSame(6, $this->db->table('finance_receipt_links')->where('clinic_id',$clinic)->countAllResults());
        self::assertSame(4, $this->db->table('activity_logs')->where('clinic_id',$clinic)->whereIn('action',['receipt_apply','receipt_move','void'])->countAllResults());

        $lookup = $this->get("/finance/statements?task=receive&kind=patient&account={$this->patient}&lookup=invoices");
        $lookup->assertOK();
        self::assertSame(2, json_decode($lookup->getJSON(),true)['count']);
        $fresh = $this->record(42,true);
        foreach (['ar','en'] as $locale) {
            $this->login($locale);
            $response = $this->get("/finance/$fresh?correct=1");
            $response->assertOK();
            $html = $response->response()->getBody();
            self::assertStringContainsString('name="target"', $html);
            self::assertStringContainsString(lang('ReceiptLink.apply', [], $locale),$html);
            self::assertStringNotContainsString('ReceiptLink.', $html);
        }
        $terms = $request('apply') + ['target'=>$a,'amount'=>'42.00'];
        $url = $this->submitLink($fresh,$terms)->getRedirectUrl();
        self::assertStringContainsString('?review_link='.$terms['key'],$url);
        $review = $this->withSession()->withHeaders([])->get("/finance/$fresh?review_link=".$terms['key']);
        $review->assertOK();
        self::assertStringContainsString('158.00 ILS',$review->response()->getBody());
        self::assertSame(20000, $balance((int)$a));
        $confirm = ['confirm'=>'1','key'=>$terms['key']];
        $this->submitLink($fresh,$confirm)->assertRedirect();
        self::assertSame(15800, $balance((int)$a));
        $this->submitLink($fresh,$confirm)->assertRedirect();
        self::assertSame(15800, $balance((int)$a));
        self::assertSame(39200,$cash()['net']);

        $this->login('ar');
        $detail = $this->get("/finance/$wrong");
        $detail->assertOK();
        self::assertStringContainsString(lang('ReceiptLink.voided',[],'ar'), $detail->response()->getBody());
        $this->login();
        $patientScreen = $this->get("/patient/{$this->patient}?tab=finances");
        $patientScreen->assertOK();
        self::assertStringContainsString('392.00', $patientScreen->response()->getBody());
        $retry = $this->record(15,true);
        // One draft must survive reload and language change, but must expire on a changed invoice.
        $draftInvoice = $this->record(44);
        $hash = service('security')->getHash();
        $config = config('Security');
        $this->withSession()->withHeaders(['Cookie'=>$config->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash]);
        $handoff = $this->postRenderedFields('/finance/receipt-draft', [
            $config->tokenName=>$hash, 'rendered_context'=>\App\Libraries\StudioContext::marker(),
            'transaction_type'=>'payment', 'patient_id'=>(string)$this->patient, 'invoice_id'=>(string)$draftInvoice,
            'amount_original'=>'١٢٫٣٤', 'payment_method'=>'cash', 'currency'=>'ILS', 'base_currency'=>'ILS',
            'return_to'=>'finance', 'paid_date'=>$this->day(),
        ]);
        $handoff->assertOK();
        $token = json_decode($handoff->getJSON(), true, flags:JSON_THROW_ON_ERROR)['token'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $token);
        $url = "/finance/$draftInvoice?receipt_draft=$token";
        foreach (['ar','en'] as $locale) {
            $this->login($locale);
            $modal = $this->withSession()->withHeaders([])->get($url);
            $modal->assertOK();
            self::assertStringContainsString('value="12.34"', html_entity_decode($modal->response()->getBody()));
        }
        $this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$draftInvoice])->update(['notes'=>'Changed']);
        $expired = $this->withSession()->get($url);
        $expired->assertOK();
        self::assertStringNotContainsString('value="12.34"', html_entity_decode($expired->response()->getBody()));
        $this->withSession()->get("/finance/create?receipt_return=1&retry=$token")
            ->assertRedirectTo(site_url('finance/create?transaction_type=payment'));
        self::assertSame(4400, $balance($draftInvoice));
        $notEligible = $this->record(33, true);
        $this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$notEligible])->update(['discount_amount'=>1]);
        $closed = $this->get("/finance/$notEligible?correct=1")->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.reasonDiscountOrTax'), $closed);
        self::assertStringNotContainsString('name="target"', $closed);
        $this->reject(fn() => $service->execute($clinic, $actor, $notEligible, $request('void')));
        $terms = $request('apply')+['target'=>$a,'amount'=>'10','second'=>(string)$invoice,'split'=>'5'];
        $proof = $service->execute($clinic,$actor,$retry,$terms)['current'];
        $grants = $this->db->table('role_permissions')->where('role_id',$this->role);
        $edit = $this->db->table('permissions')->where(['module'=>'finance','action'=>'edit'])->get()->getRow('id');
        $grants->where('permission_id',$edit)->update(['granted'=>0]);
        $this->reject(fn() => $service->execute($clinic,$actor,$retry,$terms,$proof));
        $grants->where(['role_id'=>$this->role,'permission_id'=>$edit])->update(['granted'=>1]);

        // Fail the second leg and audit separately on this run's private schema.
        foreach (['finance_receipt_links'=>'NEW.leg=2','activity_logs'=>"NEW.action='receipt_apply'"] as $table=>$condition) {
            $this->withFailureTrigger("fail_$table", $table, $condition, function () use ($service, $clinic, $actor, $retry, $terms, $proof, $balance, $a, $invoice): void {
                try {
                    $service->execute($clinic,$actor,$retry,$terms,$proof);
                    self::fail('Injected failure committed');
                } catch (\RuntimeException $e) {
                    $this->db->resetTransStatus();
                }
                self::assertSame(0,$this->db->transDepth);
                self::assertSame([],\App\Services\ReceiptAllocation::history($this->db,$clinic,$retry));
                self::assertSame(15800,$balance((int)$a));
                self::assertSame(30000,$balance($invoice));
            });
        }

        require_once dirname(__DIR__).'/_support/ReceiptAllocationRace.php';
        \Tests\Support\ReceiptAllocationRace::exercise($this->db, $clinic, $actor,
            $this->record(200,true),$this->record(500));
        $this->login('en');
        $notEligible = $this->record(33, true);
        $this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$notEligible])->update(['discount_amount'=>1]);
        $closed = $this->get("/finance/$notEligible?correct=1")->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.reasonDiscountOrTax'), $closed);
        self::assertStringNotContainsString('name="target"', $closed);
        $this->reject(fn() => $service->execute($clinic, $actor, $notEligible, $request('void')));

        $this->db->table('patients')->insert(['clinic_id'=>$clinic, 'patient_id'=>$this->prefix.'other',
            'first_name'=>'Different','last_name'=>'Patient','gender'=>'other','status'=>'active','created_by'=>$actor]);
        $other = $this->db->insertID();
        $wrong = $this->record(250);
        $this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$wrong])->update(['patient_id'=>$other]);
        $this->reject(fn() => $service->execute($clinic,$actor,$retry,$request('apply') + ['target'=>(string)$wrong,'amount'=>'1']));
        $reader = new \App\Services\FinanceStatementReadService($this->db);
        $initial = $reader->openInvoices($clinic, $this->patient, 'ILS');
        self::assertNotContains($wrong, array_column($initial['rows'],'id'));
        for ($i=0; $i<$reader::PAGE_SIZE; $i++) $this->record(1);
        $second = $reader->openInvoices($clinic, $this->patient, 'ILS', 2);
        self::assertSame(2, $second['pages']);
        self::assertSame($initial['count']+$reader::PAGE_SIZE, $second['count']);
        self::assertSame($initial['rows'], $second['rows']);
        self::assertContains($invoice, array_column($second['rows'],'id'));
    }

    public function testR1PreservesFundsAcrossDaysAndRejectsInvalidDates(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $yesterday = $this->shiftDay($today, -1);
        $twoDaysAgo = $this->shiftDay($today, -2);
        $tomorrow = $this->shiftDay($today, 1);
        $service = new \App\Services\ReceiptAllocation($this->db);

        // Monday 500 advance explicitly classified as patient_advance; 300 applied Monday, 200 applied Tuesday.
        $advance = $this->record(500, true, $yesterday);
        $originalReceipt = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$advance])->get()->getRowArray();
        $invoice = $this->record(500, false, $yesterday);

        // Unclassified historical receipt MUST require explicit classification before spending.
        $unclassifiedState = $service->inspect($clinic, $originalReceipt, $today);
        self::assertFalse($unclassifiedState['eligible']);
        self::assertTrue($unclassifiedState['requires_classification']);
        self::assertSame('unclassified_historical', $unclassifiedState['classification']);
        self::assertSame('historical_unclassified', $unclassifiedState['reason_code']);
        self::assertSame(50000, $unclassifiedState['recorded_remainder_cents']);
        self::assertNull($unclassifiedState['usable_now_cents']);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $advance, $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'300'])),
            'RECEIPT_CLASSIFICATION_REQUIRED'
        );

        // Classify Monday advance explicitly via authorized workflow.
        $classKey = bin2hex(random_bytes(16));
        $classPreview = $service->classify($clinic, $actor, $advance, 'patient_advance', 'Confirmed patient advance', $classKey);
        $classResult = $service->classify($clinic, $actor, $advance, 'patient_advance', 'Confirmed patient advance', $classKey, $classPreview['current']);
        self::assertFalse($classResult['replayed']);
        self::assertSame('patient_advance', $classResult['classification']);
        self::assertTrue($service->canOffer($clinic, $originalReceipt, $today));

        // Seed Monday's already-posted 300 allocation so Monday's snapshot can be checked before Tuesday's write
        // without altering production time or adding test-only bypasses.
        $mondayKey = bin2hex(random_bytes(16));
        $mondayCreated = $yesterday.' 11:00:00';
        $this->db->table(\App\Services\ReceiptAllocation::TABLE)->insert([
            'clinic_id'=>$clinic, 'receipt_id'=>$advance, 'invoice_id'=>$invoice, 'void_payment_id'=>null,
            'actor_id'=>$actor, 'request_key'=>$mondayKey, 'input_hash'=>hash('sha256', 'monday-synthetic-300'),
            'leg'=>1, 'operation'=>'apply', 'amount_base'=>'300.00', 'currency'=>'ILS',
            'reason'=>'Monday partial application', 'business_date'=>$yesterday, 'created_at'=>$mondayCreated,
        ]);
        $mondayLinkId = (int)$this->db->insertID();
        $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$invoice])->update([
            'balance_due'=>'200.00', 'payment_status'=>'partial', 'updated_at'=>$mondayCreated,
        ]);
        $this->db->table('activity_logs')->insert([
            'clinic_id'=>$clinic, 'user_id'=>$actor, 'action'=>'receipt_apply', 'entity_type'=>'finance',
            'entity_id'=>$advance, 'description'=>'receipt_apply', 'created_at'=>$mondayCreated, 'updated_at'=>$mondayCreated,
            'metadata'=>json_encode([
                'booked_currency'=>'ILS', 'source_finance_id'=>$advance, 'link_id'=>$mondayLinkId,
                'amount'=>'300.00', 'business_date'=>$yesterday, 'reason'=>'Monday partial application',
            ], JSON_THROW_ON_ERROR),
        ]);
        $mondayLinkRow = $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where(['clinic_id'=>$clinic, 'id'=>$mondayLinkId])->get()->getRowArray();

        // Snapshot Monday BEFORE Tuesday's write: 200 due, 200 available, 500 cash on Monday.
        $cashService = new \App\Services\FinanceCashReadService($this->db);
        self::assertSame(20000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice, false, $yesterday)['outstanding_cents']);
        $mondayHistory = \App\Services\ReceiptAllocation::history($this->db, $clinic, $advance);
        self::assertSame(20000, \App\Services\ReceiptAllocation::funds(50000, $mondayHistory)['free']);
        $mondayProjected = \App\Services\StandaloneReceiptProjection::position($originalReceipt, $mondayHistory);
        self::assertSame('300.00', $mondayProjected['allocated_base']);
        self::assertSame('200.00', $mondayProjected['available_base']);
        $statements = new \App\Services\FinanceStatementReadService($this->db);
        $mondayStatement = $statements->statement($clinic, 'patient', $this->patient, $yesterday, $yesterday, 'ILS');
        self::assertSame(200.0, (float)$mondayStatement['totals']['ILS']['closing']);
        $mondayCashBefore = $cashService->dailyOwnerReceipts($clinic, $yesterday)['day']['totals'];
        self::assertSame(50000, $mondayCashBefore['gross']);
        self::assertSame(50000, $mondayCashBefore['net']);

        // Apply remaining 200 on Tuesday (today) through the real service.
        $tuesdayInput = $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'200']);
        [$previewTuesday, $postedTuesday] = $this->previewAndConfirm($service, $advance, $tuesdayInput);
        self::assertSame('0.00', $previewTuesday['available']);

        // Original receipt row and Monday's link row MUST remain completely unchanged.
        $afterTuesday = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$advance])->get()->getRowArray();
        foreach (['transaction_date','paid_date','payment_method','liquidity_account','total_amount','amount_paid','balance_due','exchange_rate','currency','transaction_id'] as $col) {
            self::assertSame($originalReceipt[$col], $afterTuesday[$col], "R1 must preserve original receipt field '$col'.");
        }
        self::assertSame($mondayLinkRow, $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where(['clinic_id'=>$clinic, 'id'=>$mondayLinkId])->get()->getRowArray());
        $tuesdayLink = $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where(['clinic_id'=>$clinic, 'id'=>$postedTuesday['id']])->get()->getRowArray();
        self::assertSame($today, $tuesdayLink['business_date']);
        self::assertNotEmpty($tuesdayLink['created_at']);

        // Recheck Monday unchanged: still 200 due as of Monday, still 500 cash Monday, zero cash Tuesday.
        self::assertSame(20000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice, false, $yesterday)['outstanding_cents']);
        $mondayCashAfter = $cashService->dailyOwnerReceipts($clinic, $yesterday)['day']['totals'];
        $tuesdayCash = $cashService->dailyOwnerReceipts($clinic, $today)['day']['totals'];
        self::assertSame($mondayStatement['totals'], $statements->statement($clinic, 'patient', $this->patient, $yesterday, $yesterday, 'ILS')['totals']);
        $tuesday = $statements->statement($clinic, 'patient', $this->patient, $today, $today, 'ILS');
        self::assertSame(200.0, (float)$tuesday['totals']['ILS']['opening']);
        self::assertNotNull($tuesday['totals']['ILS']['closing']);
        self::assertSame(0.0, (float)$tuesday['totals']['ILS']['closing']);
        self::assertSame(50000, $mondayCashAfter['gross']);
        self::assertSame(50000, $mondayCashAfter['net']);
        self::assertSame(0, $tuesdayCash['gross']);
        self::assertSame(0, $tuesdayCash['net']);

        // All current readers agree: invoice settled, zero available, openInvoices empty.
        self::assertSame(0, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice)['outstanding_cents']);
        self::assertSame(0.0, (float)(new \App\Services\FinanceObligationReadService($this->db))->patientPositions($clinic, $this->patient, [$invoice])[$invoice]['remaining']);
        self::assertSame(0, (new \App\Services\InvoiceCorrectionReadService($this->db))->positions($clinic, [$invoice])[$invoice]['remaining_base_cents']);
        $projected = (new \App\Services\StandaloneReceiptProjection($this->db))->withBalances([$afterTuesday], $clinic)[0]['standalone_receipt'];
        self::assertSame('500.00', $projected['net_base']);
        self::assertSame('500.00', $projected['allocated_base']);
        self::assertSame('0.00', $projected['available_base']);
        self::assertSame(0, (new \App\Services\FinanceStatementReadService($this->db))->openInvoices($clinic, $this->patient, 'ILS')['count']);

        // Separate income classification blocks spending and distinguishes recorded remainder from usable funds.
        $separate = $this->record(100, true, $yesterday);
        $targetInv = $this->record(100, false, $yesterday);
        $sepKey = bin2hex(random_bytes(16));
        $sepPreview = $service->classify($clinic, $actor, $separate, 'separate_income', 'Non-advance service income', $sepKey);
        $service->classify($clinic, $actor, $separate, 'separate_income', 'Non-advance service income', $sepKey, $sepPreview['current']);
        $sepRow = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$separate])->get()->getRowArray();
        $sepInspect = $service->inspect($clinic, $sepRow, $today);
        self::assertFalse($sepInspect['eligible']);
        self::assertSame('classified_income', $sepInspect['classification']);
        self::assertSame(0, $sepInspect['usable_now_cents']);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $separate, $this->linkRequest('apply', ['target'=>(string)$targetInv, 'amount'=>'50'])),
            'RECEIPT_CLASSIFIED_SEPARATE_INCOME'
        );

        // No formal closed-period lock table exists in the app; prove the enforced non-backdating rule
        // (clinic today only — cannot backdate into prior day or postdate into tomorrow).
        $datedReceipt = $this->record(100, true, $yesterday);
        foreach ([$yesterday, $twoDaysAgo, $tomorrow] as $badDate) {
            $this->rejectCode(
                fn() => $service->execute($clinic, $actor, $datedReceipt,
                    $this->linkRequest('apply', ['target'=>(string)$targetInv, 'amount'=>'50', 'business_date'=>$badDate, 'classification'=>'patient_advance'])),
                'RECEIPT_DATE_BACKDATE_FORBIDDEN'
            );
        }

        // Historical/ambiguous entries (foreign FX rate, source_entity_type) must prove no spendable credit.
        $foreignFx = $this->record(100, true, $yesterday, ['currency'=>'USD', 'exchange_rate'=>'3.700000', 'amount'=>370, 'total_amount'=>370, 'amount_paid'=>370]);
        $legacySource = $this->record(100, true, $yesterday, ['source_entity_type'=>'legacy_import']);
        foreach ([$foreignFx, $legacySource] as $restrictedId) {
            $row = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$restrictedId])->get()->getRowArray();
            self::assertFalse($service->canOffer($clinic, $row, $today));
            $this->rejectCode(
                fn() => $service->execute($clinic, $actor, $restrictedId, $this->linkRequest('apply', ['target'=>(string)$targetInv, 'amount'=>'10', 'classification'=>'patient_advance'])),
                'RECEIPT_RESTRICTED'
            );
        }

        // Cross-day receipt web view shows original receipt date in EN & AR.
        foreach (['ar','en'] as $locale) {
            $this->login($locale);
            $html = $this->get("/finance/$datedReceipt?correct=1")->response()->getBody();
            self::assertStringContainsString(lang('ReceiptLink.originalReceiptDate', [], $locale), $html);
            self::assertStringContainsString($yesterday, $html);
            self::assertStringNotContainsString('ReceiptLink.', $html);
        }
    }

    public function testR1WebPanelAllowsExplicitClassificationOfOlderReceipt(): void
    {
        // Red regression test for Finance.php buildReceiptPanel() returning restricted=true
        // with empty operations when can_classify=true and requires_classification=true.
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $yesterday = $this->shiftDay($today, -1);
        $service = new \App\Services\ReceiptAllocation($this->db);

        $olderReceipt = $this->record(300, true, $yesterday);
        $olderInvoice = $this->record(300, false, $yesterday);
        $separateReceipt = $this->record(100, true, $yesterday);
        $sepKey = bin2hex(random_bytes(16));
        $sepPreview = $service->classify($clinic, $actor, $separateReceipt, 'separate_income', 'Non-advance service income', $sepKey);
        $service->classify($clinic, $actor, $separateReceipt, 'separate_income', 'Non-advance service income', $sepKey, $sepPreview['current']);

        // 1. Real routed detail screen offers explicit classification + apply form (not a dead-end restricted panel).
        foreach (['ar', 'en'] as $locale) {
            $this->login($locale);
            $response = $this->get("/finance/$olderReceipt?correct=1");
            $response->assertOK();
            $html = $response->response()->getBody();
            self::assertStringContainsString('name="classification"', $html);
            self::assertStringContainsString('value="patient_advance"', $html);
            self::assertStringContainsString('name="target"', $html);
            self::assertStringContainsString(lang('ReceiptLink.classifyConfirm', [], $locale), $html);
            self::assertStringContainsString(lang('ReceiptLink.apply', [], $locale), $html);
            self::assertStringNotContainsString('ReceiptLink.', $html);
        }

        // 2. No implicit classification: omitting classification=patient_advance must not preview or mutate.
        $noClassTerms = $this->linkRequest('apply', ['target'=>(string)$olderInvoice, 'amount'=>'200.00', 'reason'=>'Attempt without classification']);
        $noClassUrl = $this->submitLink($olderReceipt, $noClassTerms)->getRedirectUrl();
        self::assertStringNotContainsString('?review_link=', $noClassUrl);
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $olderReceipt));
        self::assertSame(0, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$olderReceipt, 'action'=>'receipt_classify'])->countAllResults());
        self::assertSame(30000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $olderInvoice)['outstanding_cents']);

        // 3. Separate income stays denied for spending in both routed panel and direct POST,
        //    while offering explicit classify -> patient_advance (never pre-checked) before history exists.
        $sepHtml = $this->get("/finance/$separateReceipt?correct=1")->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.restrictedTitle'), $sepHtml);
        self::assertStringContainsString(lang('ReceiptLink.class_classified_income'), $sepHtml);
        self::assertStringContainsString('data-rl-op="classify"', $sepHtml);
        self::assertStringNotContainsString('name="target"', $sepHtml);
        $sepAttempt = $this->linkRequest('apply', ['target'=>(string)$olderInvoice, 'amount'=>'50.00', 'classification'=>'patient_advance', 'reason'=>'Denied separate income']);
        self::assertStringNotContainsString('?review_link=', $this->submitLink($separateReceipt, $sepAttempt)->getRedirectUrl());
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $separateReceipt));

        // 4. Explicit classification=patient_advance previews first (no commit yet), then confirms once.
        $cashService = new \App\Services\FinanceCashReadService($this->db);
        $mondayCashBefore = $cashService->dailyOwnerReceipts($clinic, $yesterday)['day']['totals'];
        $terms = $this->linkRequest('apply', [
            'target'=>(string)$olderInvoice, 'amount'=>'200.00',
            'classification'=>'patient_advance', 'reason'=>'Confirmed patient advance',
        ]);
        $reviewUrl = $this->submitLink($olderReceipt, $terms)->getRedirectUrl();
        self::assertStringContainsString('?review_link='.$terms['key'], $reviewUrl);
        $reviewHtml = $this->withSession()->withHeaders([])->get("/finance/$olderReceipt?review_link=".$terms['key'])->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.class_classified_advance'), $reviewHtml);
        self::assertStringContainsString('100.00 ILS', $reviewHtml);
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $olderReceipt));
        self::assertSame(0, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$olderReceipt, 'action'=>'receipt_classify'])->countAllResults());
        self::assertSame(30000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $olderInvoice)['outstanding_cents']);

        $this->submitLink($olderReceipt, ['confirm'=>'1', 'key'=>$terms['key']])->assertRedirect();
        self::assertSame(10000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $olderInvoice)['outstanding_cents']);
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$olderReceipt, 'action'=>'receipt_classify'])->countAllResults());
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$olderReceipt, 'action'=>'receipt_apply'])->countAllResults());
        $olderRow = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$olderReceipt])->get()->getRowArray();
        self::assertSame('100.00', (new \App\Services\StandaloneReceiptProjection($this->db))->withBalances([$olderRow], $clinic)[0]['standalone_receipt']['available_base']);

        // Earlier statements and Monday/Tuesday cash totals remain completely unaffected.
        self::assertSame(30000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $olderInvoice, false, $yesterday)['outstanding_cents']);
        self::assertSame($mondayCashBefore, $cashService->dailyOwnerReceipts($clinic, $yesterday)['day']['totals']);
        self::assertSame(0, $cashService->dailyOwnerReceipts($clinic, $today)['day']['totals']['net']);
    }

    public function testR1ClassifySeparateIncomeAndReversibleOnlyWithoutHistory(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $yesterday = $this->shiftDay($today, -1);
        $service = new \App\Services\ReceiptAllocation($this->db);

        $receipt = $this->record(250, true, $yesterday);
        $invoice = $this->record(250, false, $yesterday);

        // 1. Web UI offers classify (patient_advance / separate_income) in EN & AR with no pre-selected attestation.
        foreach (['ar', 'en'] as $locale) {
            $this->login($locale);
            $html = $this->get("/finance/$receipt?correct=1")->response()->getBody();
            self::assertStringContainsString('data-rl-op="classify"', $html);
            self::assertStringContainsString(lang('ReceiptLink.classify', [], $locale), $html);
            self::assertStringContainsString(lang('ReceiptLink.classifyOptionIncome', [], $locale), $html);
            self::assertStringContainsString(lang('ReceiptLink.classifyOptionAdvance', [], $locale), $html);
            self::assertStringNotContainsString('ReceiptLink.', $html);
        }

        // 2. Web flow: unclassified -> separate_income (preview -> confirm -> replay).
        $toIncomeKey = bin2hex(random_bytes(16));
        $toIncomeTerms = ['operation' => 'classify', 'key' => $toIncomeKey, 'classification' => 'separate_income', 'reason' => 'Confirmed separate clinic sale'];
        $reviewUrl = $this->submitLink($receipt, $toIncomeTerms)->getRedirectUrl();
        self::assertStringContainsString('?review_link=' . $toIncomeKey, $reviewUrl);
        $reviewHtml = $this->withSession()->withHeaders([])->get("/finance/$receipt?review_link=" . $toIncomeKey)->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.confirm_classify'), $reviewHtml);
        self::assertStringContainsString(lang('ReceiptLink.class_classified_income'), $reviewHtml);
        $this->submitLink($receipt, ['confirm' => '1', 'key' => $toIncomeKey])->assertRedirect();
        $this->submitLink($receipt, ['confirm' => '1', 'key' => $toIncomeKey])->assertRedirect();

        $incomeLogs = $this->db->table('activity_logs')
            ->where(['clinic_id' => $clinic, 'entity_id' => $receipt, 'action' => 'receipt_classify'])
            ->orderBy('id', 'ASC')->get()->getResultArray();
        self::assertCount(1, $incomeLogs);
        $incomeMeta = json_decode((string)$incomeLogs[0]['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('separate_income', $incomeMeta['classification']);
        self::assertNull($incomeMeta['previous_classification']);
        self::assertNull($incomeMeta['previous_classification_log_id']);

        // 3. Stale flip across tabs: Tab A previews separate_income -> patient_advance, Tab B writes first, Tab A confirm fails STALE.
        $tabAKey = bin2hex(random_bytes(16));
        $tabAPreview = $service->classify($clinic, $actor, $receipt, 'patient_advance', 'Tab A flip', $tabAKey);
        $tabBKey = bin2hex(random_bytes(16));
        $tabBPreview = $service->classify($clinic, $actor, $receipt, 'patient_advance', 'Tab B flip', $tabBKey);
        $tabBPosted = $service->classify($clinic, $actor, $receipt, 'patient_advance', 'Tab B flip', $tabBKey, $tabBPreview['current']);
        self::assertFalse($tabBPosted['replayed']);
        $this->rejectCode(
            fn() => $service->classify($clinic, $actor, $receipt, 'patient_advance', 'Tab A flip', $tabAKey, $tabAPreview['current']),
            'SETTLEMENT_STALE'
        );

        // Append-only history records previous_classification and previous_classification_log_id.
        $advanceLogs = $this->db->table('activity_logs')
            ->where(['clinic_id' => $clinic, 'entity_id' => $receipt, 'action' => 'receipt_classify'])
            ->orderBy('id', 'ASC')->get()->getResultArray();
        self::assertCount(2, $advanceLogs);
        $advanceMeta = json_decode((string)$advanceLogs[1]['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('patient_advance', $advanceMeta['classification']);
        self::assertSame('separate_income', $advanceMeta['previous_classification']);
        self::assertSame((int)$incomeLogs[0]['id'], (int)$advanceMeta['previous_classification_log_id']);

        // 4. Stale execute() apply across tabs: preview apply, then flip patient_advance -> separate_income, confirm fails.
        $applyTerms = $this->linkRequest('apply', ['target' => (string)$invoice, 'amount' => '100.00']);
        $applyPreview = $service->execute($clinic, $actor, $receipt, $applyTerms);
        $flipBackKey = bin2hex(random_bytes(16));
        $flipBackPreview = $service->classify($clinic, $actor, $receipt, 'separate_income', 'Actually separate income', $flipBackKey);
        $service->classify($clinic, $actor, $receipt, 'separate_income', 'Actually separate income', $flipBackKey, $flipBackPreview['current']);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $receipt, $applyTerms, $applyPreview['current']),
            'RECEIPT_CLASSIFIED_SEPARATE_INCOME'
        );

        // Flip back to patient_advance while history === [] via web flow, then apply -> locks classification.
        $reAdvanceKey = bin2hex(random_bytes(16));
        $this->submitLink($receipt, ['operation' => 'classify', 'key' => $reAdvanceKey, 'classification' => 'patient_advance', 'reason' => 'Verified patient advance'])->assertRedirect();
        $this->submitLink($receipt, ['confirm' => '1', 'key' => $reAdvanceKey])->assertRedirect();
        $this->previewAndConfirm($service, $receipt, $this->linkRequest('apply', ['target' => (string)$invoice, 'amount' => '100.00']));

        // 5. Once history !== [], classify() MUST refuse with RECEIPT_CLASSIFICATION_LOCKED and panel hides classify.
        $this->rejectCode(
            fn() => $service->classify($clinic, $actor, $receipt, 'separate_income', 'Too late', bin2hex(random_bytes(16))),
            'RECEIPT_CLASSIFICATION_LOCKED'
        );
        $lockedHtml = $this->get("/finance/$receipt?correct=1")->response()->getBody();
        self::assertStringNotContainsString('data-rl-op="classify"', $lockedHtml);
    }

    public function testP1ClassifiedReceiptOwnershipAndTermsProtectedAcrossWebApiAndDirectTamper(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $yesterday = $this->shiftDay($today, -1);
        $service = new \App\Services\ReceiptAllocation($this->db);

        $patientA = $this->patient;
        $patientB = $this->createPatient('reassignedb', '0599888777');
        $receipt = $this->record(200, true, $yesterday, ['patient_id' => $patientA, 'notes' => 'Initial note']);
        $invA = $this->record(300, false, $yesterday, ['patient_id' => $patientA]);
        $invB = $this->record(300, false, $yesterday, ['patient_id' => $patientB]);

        $token = (new \App\Models\ApiTokenModel())->generateToken($actor, 'p1-classify-guard');
        $apiHeaders = static fn(array $extra = []): array => $extra + [
            'Authorization' => 'Bearer ' . $token,
            'X-Clinic-Id' => (string) $clinic,
            'Content-Type' => 'application/json',
        ];
        $etagUnclassified = $this->withHeaders($apiHeaders())->get("/api/v1/finances/$receipt")->response()->getHeaderLine('ETag');
        self::assertNotEmpty($etagUnclassified);

        // Classify receipt as Patient A's unapplied patient_advance.
        $classKey = bin2hex(random_bytes(16));
        $classPreview = $service->classify($clinic, $actor, $receipt, 'patient_advance', 'Confirmed Patient A advance', $classKey);
        $service->classify($clinic, $actor, $receipt, 'patient_advance', 'Confirmed Patient A advance', $classKey, $classPreview['current']);

        // ETag must rotate once classified so stale If-Match API PUT fails closed with 412.
        $etagClassified = $this->withHeaders($apiHeaders())->get("/api/v1/finances/$receipt")->response()->getHeaderLine('ETag');
        self::assertNotSame($etagUnclassified, $etagClassified);
        $stalePut = $this->withHeaders($apiHeaders(['If-Match' => $etagUnclassified]))
            ->withBody(json_encode(['notes' => 'Stale note update'], JSON_THROW_ON_ERROR))
            ->put("/api/v1/finances/$receipt")->response();
        self::assertSame(412, $stalePut->getStatusCode());

        // Verify stored audit row binds patient_id, total_amount, and receipt_terms_hash.
        $classRow = $this->db->table('activity_logs')
            ->where(['clinic_id' => $clinic, 'entity_id' => $receipt, 'action' => 'receipt_classify'])
            ->orderBy('id', 'DESC')->limit(1)->get()->getRowArray();
        $classMeta = json_decode((string) $classRow['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($patientA, (int) $classMeta['patient_id']);
        self::assertSame('200.00', $classMeta['total_amount']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', (string) $classMeta['receipt_terms_hash']);

        // 1. Web edit guard: material changes rejected with ReceiptLink.classificationEditLocked; notes-only allowed.
        $getRow = fn(): array => $this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $receipt])->get()->getRowArray();
        $webEdit = function (array $overrides) use ($receipt, $getRow) {
            $row = $getRow();
            $hash = service('security')->getHash();
            $sec = config('Security');
            $this->withSession()->withHeaders(['Cookie' => $sec->cookieName . '=' . $hash, 'X-CSRF-TOKEN' => $hash]);
            return $this->postRenderedFields("/finance/$receipt/update", $overrides + [
                'service_type' => (string) ($row['service_type'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'notes' => (string) ($row['notes'] ?? ''),
                'parent_version' => \App\Services\FinanceSettlementRequestService::parentVersion($row),
                'rendered_context' => \App\Libraries\StudioContext::marker(),
                $sec->tokenName => $hash,
            ]);
        };
        foreach ([
            ['patient_id' => (string) $patientB],
            ['amount_original' => '210.00'],
            ['currency' => 'USD'],
            ['payment_method' => 'card'],
            ['paid_date' => $today],
            ['transaction_date' => $today],
        ] as $badWeb) {
            $res = $webEdit($badWeb);
            self::assertTrue($res->isRedirect());
            $after = $getRow();
            self::assertSame($patientA, (int) $after['patient_id']);
            self::assertSame('200.00', $after['total_amount']);
            self::assertSame('ILS', $after['currency']);
            self::assertSame('cash', $after['payment_method']);
            self::assertSame($yesterday, $after['paid_date']);
            self::assertSame($yesterday, $after['transaction_date']);
        }
        $webNoteRes = $webEdit(['notes' => 'Updated web note']);
        self::assertTrue($webNoteRes->isRedirect());
        self::assertSame('Updated web note', $getRow()['notes']);

        // 2. API PUT guard: material changes return 409 CONFLICT with classificationEditLocked; notes-only returns 200.
        foreach ([
            ['patient_id' => $patientB],
            ['amount' => '210.00'],
            ['amount_original' => '210.00'],
            ['payment_method' => 'card'],
            ['transaction_date' => $today],
        ] as $badApi) {
            $res = $this->withHeaders($apiHeaders())
                ->withBody(json_encode($badApi, JSON_THROW_ON_ERROR))
                ->put("/api/v1/finances/$receipt")->response();
            self::assertSame(409, $res->getStatusCode());
            self::assertStringContainsString(lang('ReceiptLink.classificationEditLocked'), $res->getBody());
            self::assertSame($patientA, (int) $getRow()['patient_id']);
        }
        $apiNoteRes = $this->withHeaders($apiHeaders())
            ->withBody(json_encode(['notes' => 'Updated API note'], JSON_THROW_ON_ERROR))
            ->put("/api/v1/finances/$receipt")->response();
        self::assertSame(200, $apiNoteRes->getStatusCode());
        self::assertSame('Updated API note', $getRow()['notes']);

        // 3. Defense-in-depth after direct DB tamper bypassing web/API guards:
        //    preview for Patient A -> tamper patient_id to Patient B -> confirm A fails STALE,
        //    and applying to Patient B without fresh classification fails RECEIPT_CLASSIFICATION_REQUIRED.
        $applyA = $this->linkRequest('apply', ['target' => (string) $invA, 'amount' => '100.00']);
        $previewA = $service->execute($clinic, $actor, $receipt, $applyA);
        $this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $receipt])->update(['patient_id' => $patientB]);
        $this->rejectCode(fn() => $service->execute($clinic, $actor, $receipt, $applyA, $previewA['current']), 'SETTLEMENT_STALE');
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $receipt, $this->linkRequest('apply', ['target' => (string) $invB, 'amount' => '100.00'])),
            'RECEIPT_CLASSIFICATION_REQUIRED'
        );
        $inspected = $service->inspect($clinic, $getRow(), $today);
        self::assertFalse($inspected['eligible']);
        self::assertTrue($inspected['requires_classification']);
        self::assertSame('classification_terms_changed', $inspected['reason_code']);
        self::assertNull($inspected['usable_now_cents']);

        // Safe recovery: fresh explicit classification under verified terms preserves original audit row.
        $recoverKey = bin2hex(random_bytes(16));
        $recoverPreview = $service->classify($clinic, $actor, $receipt, 'patient_advance', 'Re-verified ownership', $recoverKey);
        $service->classify($clinic, $actor, $receipt, 'patient_advance', 'Re-verified ownership', $recoverKey, $recoverPreview['current']);
        $logsAfter = $this->db->table('activity_logs')
            ->where(['clinic_id' => $clinic, 'entity_id' => $receipt, 'action' => 'receipt_classify'])
            ->orderBy('id', 'ASC')->get()->getResultArray();
        self::assertCount(2, $logsAfter);
        self::assertSame($classRow['metadata'], $logsAfter[0]['metadata']);
        self::assertTrue($service->inspect($clinic, $getRow(), $today)['eligible']);

        // 4. Legacy classification rows without a valid 64-hex receipt_terms_hash fail closed
        //    (even when partial legacy metadata fields match), while linked history stays readable.
        $legacyNoHash = $this->record(120, true, $yesterday, ['patient_id' => $patientA]);
        $legacyBadHash = $this->record(130, true, $yesterday, ['patient_id' => $patientA]);
        $legacyInv = $this->record(200, false, $yesterday, ['patient_id' => $patientA]);
        foreach ([
            [$legacyNoHash, ['classification' => 'patient_advance', 'booked_currency' => 'ILS', 'original_receipt_date' => $yesterday, 'original_transaction_date' => $yesterday, 'reason' => 'Legacy no hash']],
            [$legacyBadHash, ['classification' => 'patient_advance', 'patient_id' => $patientA, 'total_amount' => '130.00', 'booked_currency' => 'ILS', 'original_receipt_date' => $yesterday, 'original_transaction_date' => $yesterday, 'receipt_terms_hash' => 'invalid-hash', 'reason' => 'Legacy bad hash']],
        ] as [$legId, $meta]) {
            $this->db->table('activity_logs')->insert([
                'clinic_id' => $clinic, 'user_id' => $actor, 'action' => 'receipt_classify',
                'entity_type' => 'finance', 'entity_id' => $legId, 'description' => 'receipt_classify',
                'metadata' => json_encode($meta, JSON_THROW_ON_ERROR),
                'created_at' => $yesterday . ' 12:00:00', 'updated_at' => $yesterday . ' 12:00:00',
            ]);
            $legRow = $this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $legId])->get()->getRowArray();
            $legInspect = $service->inspect($clinic, $legRow, $today);
            self::assertFalse($legInspect['eligible']);
            self::assertTrue($legInspect['requires_classification']);
            self::assertSame('classification_terms_changed', $legInspect['reason_code']);
            self::assertNull($legInspect['usable_now_cents']);
            $this->rejectCode(
                fn() => $service->execute($clinic, $actor, $legId, $this->linkRequest('apply', ['target' => (string) $legacyInv, 'amount' => '20.00'])),
                'RECEIPT_CLASSIFICATION_REQUIRED'
            );
        }

        // Legacy linked history remains readable after applying a verified receipt.
        $linkedReceipt = $this->record(100, true, $yesterday, ['patient_id' => $patientA]);
        $this->previewAndConfirm($service, $linkedReceipt, $this->linkRequest('apply', [
            'target' => (string) $legacyInv, 'amount' => '40.00', 'classification' => 'patient_advance', 'reason' => 'Verified advance',
        ]));
        $this->db->table('activity_logs')
            ->where(['clinic_id' => $clinic, 'entity_id' => $linkedReceipt, 'action' => 'receipt_classify'])
            ->update(['metadata' => json_encode(['classification' => 'patient_advance', 'reason' => 'Legacy linked'], JSON_THROW_ON_ERROR)]);
        $linkedRow = $this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $linkedReceipt])->get()->getRowArray();
        self::assertTrue($service->inspect($clinic, $linkedRow, $today)['eligible']);
        self::assertCount(1, \App\Services\ReceiptAllocation::history($this->db, $clinic, $linkedReceipt));
    }

    public function testDailyReceiptsCrossPageEligibilityAndVoidStatusAcrossPages(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);

        // Seed 105 same-day direct receipts (>100 page size). Void an older receipt so its gross
        // row and void correction can land across separate pages.
        $ids = [];
        for ($i = 0; $i < 105; $i++) {
            $ids[] = $this->record(10, true, $today, ['created_at' => $today . sprintf(' 08:%02d:%02d', intdiv($i, 60), $i % 60)]);
        }
        $voidedId = $ids[0];
        $activeId = $ids[1];
        $this->previewAndConfirm($service, $voidedId, $this->linkRequest('void', ['reason' => 'Duplicate entry']));

        $page1 = $this->get('/finance?day_page=1');
        $page1->assertOK();
        $html1 = html_entity_decode($page1->response()->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $page2 = $this->get('/finance?day_page=2');
        $page2->assertOK();
        $html2 = html_entity_decode($page2->response()->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $combined = $html1 . "\n" . $html2;

        // Voided receipt MUST NEVER offer the daily "Correct payment" link on either page.
        self::assertDoesNotMatchRegularExpression('~href="[^"]*finance/' . $voidedId . '\?[^"]*correct=1#receipt-links"~', $combined);
        // Active unvoided direct receipt MUST offer "Correct payment" on the page where it appears.
        self::assertMatchesRegularExpression('~href="[^"]*finance/' . $activeId . '\?return_to=finance%3F[^"]+&correct=1#receipt-links"~', $combined);
        // Exactly 104 of the 105 direct receipts offer "Correct payment" across the two pages.
        self::assertSame(104, substr_count($combined, 'class="finance-day-correct"'));
        // Verify daily pagination actually spanned 2 pages (>100 rows).
        self::assertStringContainsString('1 / 2', $html1);
        self::assertStringContainsString('2 / 2', $html2);
        // Verify void correction and its gross row are present in the daily summary across pages.
        $daySummary = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day'];
        self::assertSame(106, $daySummary['count']);
        $totals = $daySummary['totals'];
        self::assertSame(105000, $totals['gross']);
        self::assertSame(1000, $totals['corrections']);
        self::assertSame(104000, $totals['net']);

        // EXPLAIN check on latestClassificationId query for reporting.
        $explainSql = $this->db->table('activity_logs')->select('id')
            ->where(['clinic_id' => $clinic, 'entity_type' => 'finance', 'entity_id' => $activeId, 'action' => 'receipt_classify'])
            ->orderBy('id', 'DESC')->limit(1)->getCompiledSelect();
        $plan = $this->db->query('EXPLAIN ' . $explainSql)->getResultArray();
        self::assertNotEmpty($plan);
        fwrite(STDERR, "\n[EXPLAIN latestClassificationId] " . json_encode($plan) . "\n");
    }

    public function testEmptyPatientStatementRequiresOneSupportedClinicCurrency(): void
    {
        $this->ensureLinkSchema();
        $service = new \App\Services\FinanceStatementReadService($this->db);
        $balance = fn() => $service->selectedStatement($this->clinic, 'patient', $this->patient, null,
            '', '9999-12-31', true, 1, 1, '', null)['statement']['patient_balance'];
        // Model legacy duplicates without changing the fixture's unique index or other connections.
        $this->db->query('CREATE TEMPORARY TABLE settings AS SELECT clinic_id, setting_key, setting_value, setting_type, created_at, updated_at FROM settings WHERE 1=0');
        try {
            $setting = ['setting_key'=>'currency', 'setting_type'=>'string', 'setting_value'=>'ILS'];
            $this->db->table('settings')->insert(['clinic_id'=>$this->clinic + 1] + $setting);
            foreach ([[], ['ZZZ'], ['ILS','ILS'], ['ILS']] as $values) {
                $this->db->table('settings')->where('clinic_id', $this->clinic)->delete();
                foreach ($values as $value) {
                    $this->db->table('settings')->insert(['clinic_id'=>$this->clinic, 'setting_value'=>$value] + $setting);
                }
                $result = $balance();
                if ($values === ['ILS']) {
                    self::assertSame(['ILS','0.00','0.00','0.00'],
                        [$result['unit'], $result['net'], $result['gross'], $result['credit']]);
                } else {
                    self::assertArrayHasKey('notice', $result);
                    self::assertArrayNotHasKey('net', $result);
                }
            }
        } finally {
            $this->db->query('DROP TEMPORARY TABLE settings');
        }
    }

    public function testNullableLegacyRefundRestrictsAccountAndStatementUnlessCancelled(): void
    {
        $this->ensureLinkSchema();
        // Shadow the synthetic fixture only on this connection to model legacy nullable status.
        $this->db->query('CREATE TEMPORARY TABLE legacy_template LIKE finances');
        try {
            $this->db->query('ALTER TABLE legacy_template MODIFY payment_status VARCHAR(30) NULL');
            $this->db->query('CREATE TEMPORARY TABLE finances LIKE legacy_template');
            $clinic = $this->clinic;
            $patient = $this->patient;
            $today = $this->day();
            $this->record(300, false, $today);
            $this->record(50, true, $this->shiftDay($today, -1), ['transaction_type'=>'refund', 'payment_status'=>null]);
            $id = $this->record(200, true, $today);
            $this->record(50, true, $today, ['transaction_type'=>'refund', 'clinic_id'=>$clinic + 1]);
            $this->record(50, true, $today, ['transaction_type'=>'refund', 'patient_id'=>$patient + 1, 'payment_status'=>null]);
            $receipt = $this->db->table('finances')->where('id', $id)->get()->getRowArray();
            $refund = $this->record(50, true, $today, ['transaction_type'=>'refund', 'payment_status'=>'cancelled']);
            $trail = new \App\Services\MoneyTrailService($this->db, false);
            $statements = new \App\Services\FinanceStatementReadService($this->db);
            $allocation = new \App\Services\ReceiptAllocation($this->db);
            foreach (['cancelled', null] as $status) {
                $this->db->table('finances')->where('id', $refund)->update(['payment_status'=>$status]);
                $account = $trail->patientLedgerAccount($clinic, $patient, 'ILS', $today,
                    $trail->forPatient($clinic, $patient, true))['patientAccount'];
                $balance = $statements->selectedStatement($clinic, 'patient', $patient, null, '', '9999-12-31',
                    true, 1, 1, 'ILS', null)['statement']['patient_balance'];
                self::assertSame($status === null ? [null, null, null, null, false] : [20000, 10000, '200.00', '100.00', true],
                    [$account['available_cents'], $account['net_cents'], $balance['credit'] ?? null, $balance['net'] ?? null,
                        $allocation->canOffer($clinic, $receipt, $today)]);
                self::assertEmpty($account['verified_receipts'] ?? []);
                self::assertEmpty($balance['verified_receipts'] ?? []);
            }
        } finally {
            $this->db->query('DROP TEMPORARY TABLE IF EXISTS finances, legacy_template');
        }
    }

    public function testR2RefundAttributionPerReceiptAndUnrelatedRefundDoesNotFreeze(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);

        // 1. Attributable, unrelated standalone refund (finances.transaction_type='refund') on an earlier receipt.
        $earlierReceipt = $this->record(150, true, $today);
        $this->record(50, false, $today, [
            'transaction_type'=>'refund', 'source_entity_type'=>'finance', 'source_entity_id'=>$earlierReceipt,
            'amount_paid'=>50, 'balance_due'=>0, 'payment_status'=>'paid', 'paid_date'=>$today,
        ]);

        // 2. Strictly prior unlinked standalone refund (lower id, earlier date and created_at).
        $priorDate = $this->shiftDay($today, -3);
        $this->record(25, false, $priorDate, [
            'transaction_type'=>'refund', 'amount_paid'=>25, 'balance_due'=>0, 'payment_status'=>'paid',
            'paid_date'=>$priorDate, 'created_at'=>$priorDate.' 08:00:00',
        ]);

        // 3. Invoice finance_payments refund on Invoice A.
        $invoiceA = $this->record(200, false, $today);
        $this->db->table('finance_payments')->insert([
            'clinic_id'=>$clinic, 'finance_id'=>$invoiceA, 'amount'=>'200.00', 'currency'=>'ILS',
            'amount_original'=>'200.00', 'exchange_rate'=>'1', 'type'=>'payment',
            'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today,
            'created_by'=>$actor, 'created_at'=>date('Y-m-d H:i:s'),
        ]);
        $this->db->table('finance_payments')->insert([
            'clinic_id'=>$clinic, 'finance_id'=>$invoiceA, 'amount'=>'50.00', 'currency'=>'ILS',
            'amount_original'=>'50.00', 'exchange_rate'=>'1', 'type'=>'refund',
            'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today,
            'notes'=>'Earlier unrelated invoice refund', 'created_by'=>$actor, 'created_at'=>date('Y-m-d H:i:s'),
        ]);
        $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$invoiceA])->update(['amount_paid'=>'150.00', 'balance_due'=>'50.00', 'payment_status'=>'partial']);

        // New proven standalone receipt (200) for the SAME patient MUST NOT be frozen by any unrelated refund above.
        $receipt = $this->record(200, true, $today);
        $receiptRow = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$receipt])->get()->getRowArray();
        self::assertTrue(
            $service->canOffer($clinic, $receiptRow, $today),
            'Attributable/prior unrelated standalone and invoice refunds must not freeze a proven receipt (R2).'
        );

        // Genuine 200 standalone receipt, return 50 -> at most 150 remains refundable and spendable.
        $refundInput = $this->linkRequest('refund', [
            'amount'=>'50.00', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today,
        ]);
        [$refundPreview, $refundResult] = $this->previewAndConfirm($service, $receipt, $refundInput);
        self::assertSame('50.00', $refundPreview['amount']);
        self::assertSame('150.00', $refundPreview['available']);

        // Cannot refund more than remaining 150, cannot void partially refunded receipt, cannot spend returned 50.
        $invoiceB = $this->record(300, false, $today);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $receipt, $this->linkRequest('refund', [
                'amount'=>'150.01', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today,
            ])),
            'RECEIPT_REFUND_EXCEEDED'
        );
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $receipt, $this->linkRequest('void')),
            'RECEIPT_PARTIALLY_REFUNDED'
        );
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $receipt, $this->linkRequest('apply', ['target'=>(string)$invoiceB, 'amount'=>'150.01'])),
            'RECEIPT_FUNDS_INSUFFICIENT'
        );

        // Spending exact remaining 150 succeeds and leaves 0 available.
        [$applyPreview] = $this->previewAndConfirm($service, $receipt, $this->linkRequest('apply', ['target'=>(string)$invoiceB, 'amount'=>'150.00']));
        self::assertSame('0.00', $applyPreview['available']);
        self::assertSame(15000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoiceB)['outstanding_cents']);

        $projected = (new \App\Services\StandaloneReceiptProjection($this->db))->withBalances([$receiptRow], $clinic)[0]['standalone_receipt'];
        self::assertSame('150.00', $projected['net_base']);
        self::assertSame('150.00', $projected['allocated_base']);
        self::assertSame('0.00', $projected['available_base']);
        self::assertSame('50.00', $projected['refund_base']);
        self::assertSame('0.00', $projected['refundable_base']);

        // Cash totals on today: earlierReceipt (150 in, 50 out) + InvoiceA (200 in, 50 out) + Receipt (200 in, 50 out) = 550 gross, 150 refunds, 400 net.
        $totals = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals'];
        self::assertSame(55000, $totals['gross']);
        self::assertSame(15000, $totals['refunds']);
        self::assertSame(40000, $totals['net']);

        // Shared phone number on another patient must never mix or freeze patient B's funds.
        $sharedPhone = '0599123456';
        $this->db->table('patients')->where(['clinic_id'=>$clinic, 'id'=>$this->patient])->update(['phone'=>$sharedPhone]);
        $patientB = $this->createPatient('sharedphone', $sharedPhone);
        $receiptB = $this->record(120, true, $today, ['patient_id'=>$patientB]);
        $invoiceForB = $this->record(120, false, $today, ['patient_id'=>$patientB]);
        $rowB = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$receiptB])->get()->getRowArray();
        self::assertTrue($service->canOffer($clinic, $rowB, $today));
        $this->reject(fn() => $service->execute($clinic, $actor, $receiptB, $this->linkRequest('apply', ['target'=>(string)$invoiceB, 'amount'=>'10'])));
        $this->previewAndConfirm($service, $receiptB, $this->linkRequest('apply', ['target'=>(string)$invoiceForB, 'amount'=>'120']));

        // Ambiguous legacy standalone refund (no source link, same date/amount) restricts only ambiguous legacy cases.
        $this->record(120, false, $today, ['patient_id'=>$patientB, 'transaction_type'=>'refund', 'amount_paid'=>120, 'balance_due'=>0, 'payment_status'=>'paid', 'paid_date'=>$today]);
        $legacyReceipt = $this->record(120, true, $this->shiftDay($today, -5), ['patient_id'=>$patientB]);
        $legacyRow = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$legacyReceipt])->get()->getRowArray();
        $legacyInspect = $service->inspect($clinic, $legacyRow, $today);
        self::assertFalse($legacyInspect['eligible']);
        self::assertSame('ambiguous_legacy_refund', $legacyInspect['reason_code']);
        self::assertFalse($service->canOffer($clinic, $legacyRow, $today));
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $legacyReceipt, $this->linkRequest('void')),
            'RECEIPT_AMBIGUOUS_REFUND'
        );
        // ReceiptAllocation logs 'refund' (not 'receipt_refund') so FinanceBookedCurrency proves booked_currency.
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$receipt, 'action'=>'refund'])->countAllResults());
        self::assertNotNull($refundResult['id']);
    }

    public function testR3CorrectPaymentReleaseVoidMoveRefundAndAudit(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $balance = fn(int $id) => (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $id)['outstanding_cents'];
        $cash = fn() => (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals'];

        // 1. 200 entered twice against 500, BOTH actively linked -> void duplicate in ONE confirmation: 300 due, 200 net, 0 refund.
        $inv500 = $this->record(500);
        $real200 = $this->record(200, true);
        $dup200 = $this->record(200, true);
        $this->previewAndConfirm($service, $real200, $this->linkRequest('apply', ['target'=>(string)$inv500, 'amount'=>'200']));
        $this->previewAndConfirm($service, $dup200, $this->linkRequest('apply', ['target'=>(string)$inv500, 'amount'=>'200']));
        self::assertSame(10000, $balance($inv500));
        [$dupVoidPreview] = $this->previewAndConfirm($service, $dup200, $this->linkRequest('void', ['reason'=>'Recorded twice by mistake']));
        self::assertSame('300.00', $dupVoidPreview['changes'][$inv500]['after']);
        self::assertSame(30000, $balance($inv500));
        self::assertSame(20000, $cash()['net']);
        self::assertSame(20000, $cash()['corrections']);
        self::assertSame(0, $cash()['refunds']);

        // 2. Partial release & full release restore invoice debt while retaining real cash.
        $this->previewAndConfirm($service, $real200, $this->linkRequest('release', ['from'=>(string)$inv500, 'amount'=>'75', 'reason'=>'Unlinking to adjust allocation']));
        self::assertSame(37500, $balance($inv500));
        self::assertSame(20000, $cash()['net']);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $real200, $this->linkRequest('release', ['from'=>(string)$inv500, 'amount'=>'125.01'])),
            'RECEIPT_LINKED_INSUFFICIENT'
        );
        $this->previewAndConfirm($service, $real200, $this->linkRequest('release', ['from'=>(string)$inv500, 'amount'=>'125']));
        self::assertSame(50000, $balance($inv500));
        self::assertSame(20000, $cash()['net']);
        self::assertSame(0, $cash()['refunds']);

        // 3. Actively linked fictional payment: inject failures BETWEEN release and reversal, then void in ONE confirmation.
        $fictional = $this->record(200, true);
        $this->previewAndConfirm($service, $fictional, $this->linkRequest('apply', ['target'=>(string)$inv500, 'amount'=>'200']));
        self::assertSame(30000, $balance($inv500));
        $linkedVoidTerms = $this->linkRequest('void', ['reason'=>'Payment was never received']);
        $linkedVoidProof = $service->execute($clinic, $actor, $fictional, $linkedVoidTerms)['current'];
        $cashBeforeFailures = $cash();
        foreach ([
            ['fail_void_link', \App\Services\ReceiptAllocation::TABLE, "NEW.operation='void'"],
            ['fail_void_pay', 'finance_payments', "NEW.type='void'"],
            ['fail_void_audit', 'activity_logs', "NEW.action='void'"],
        ] as [$trigger, $table, $cond]) {
            $this->withFailureTrigger($trigger, $table, $cond, function () use ($trigger, $service, $clinic, $actor, $fictional, $linkedVoidTerms, $linkedVoidProof, $balance, $inv500, $cash, $cashBeforeFailures): void {
                try {
                    $service->execute($clinic, $actor, $fictional, $linkedVoidTerms, $linkedVoidProof);
                    self::fail("Injected failure '$trigger' committed");
                } catch (\RuntimeException) {
                    $this->db->resetTransStatus();
                }
                self::assertSame(0, $this->db->transDepth);
                self::assertSame(30000, $balance($inv500));
                self::assertSame($cashBeforeFailures, $cash());
                self::assertCount(1, \App\Services\ReceiptAllocation::history($this->db, $clinic, $fictional));
                self::assertSame(0, $this->db->table('finance_payments')->where(['clinic_id'=>$clinic, 'finance_id'=>$fictional])->countAllResults());
                self::assertSame(0, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$fictional, 'action'=>'void'])->countAllResults());
            });
        }
        $this->previewAndConfirm($service, $fictional, $linkedVoidTerms);
        self::assertSame(50000, $balance($inv500));
        self::assertSame(20000, $cash()['net']);
        self::assertSame(0, $cash()['refunds']);

        // 4. Required reason validation, length limit, XSS escaping, impersonation & global_mode denial.
        foreach (['', '   ', str_repeat('a', 241)] as $badReason) {
            $this->rejectCode(
                fn() => $service->execute($clinic, $actor, $real200, ['reason'=>$badReason] + $this->linkRequest('apply', ['target'=>(string)$inv500, 'amount'=>'10'])),
                'RECEIPT_REASON_REQUIRED'
            );
        }
        $xssReason = '<script>alert(1)</script> wrong invoice';
        $this->previewAndConfirm($service, $real200, $this->linkRequest('apply', ['target'=>(string)$inv500, 'amount'=>'10', 'reason'=>$xssReason]));
        foreach (['ar','en'] as $locale) {
            $this->login($locale);
            $detail = $this->get("/finance/$real200?correct=1")->response()->getBody();
            self::assertStringContainsString(lang('ReceiptLink.correct', [], $locale), $detail);
            self::assertStringContainsString(lang('ReceiptLink.release', [], $locale), $detail);
            self::assertStringNotContainsString('<script>alert(1)</script>', $detail);
            self::assertStringNotContainsString('ReceiptLink.', $detail);
        }
        // Contextual entry links from patient history (preserves return_to), invoice history, and daily receipts (day_page=1).
        $ledger = html_entity_decode($this->get("/patient/{$this->patient}?tab=finances")->response()->getBody(), ENT_QUOTES | ENT_HTML5, "UTF-8");
        self::assertMatchesRegularExpression('~href="[^"]*finance/' . $real200 . '\?[^"]*return_to=[^"]*&correct=1&receipt_action=release#receipt-links"~', $ledger);
        self::assertStringNotContainsString('data-ledger-row="finance-'.$fictional.'"', $ledger);
        self::assertStringContainsString('class="patient-finance-trace ledger-removed"', $ledger);
        self::assertMatchesRegularExpression('~class="patient-finance-trace ledger-removed".*?finance/'.$fictional.'\?[^"]*#receipt-links~s', $ledger);
        self::assertStringContainsString("finance/$real200?correct=1#receipt-links", html_entity_decode($this->get("/finance/$inv500")->response()->getBody(), ENT_QUOTES | ENT_HTML5, "UTF-8"));
        self::assertMatchesRegularExpression('~href="[^"]*finance/' . $real200 . '\?return_to=finance%3F[^"]+&correct=1#receipt-links"~', html_entity_decode($this->get('/finance?day_page=1')->response()->getBody(), ENT_QUOTES | ENT_HTML5, "UTF-8"));
        // Receipt print copy includes released history without executing injected text.
        $printHtml = $this->get("/finance/$real200/invoice")->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.released'), $printHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $printHtml);

        // Audit metadata completeness.
        $auditRow = $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$real200, 'action'=>'receipt_release'])->get()->getRowArray();
        self::assertNotEmpty($auditRow);
        self::assertSame($actor, (int)$auditRow['user_id']);
        self::assertSame('finance', $auditRow['entity_type']);
        $meta = json_decode((string)$auditRow['metadata'], true, flags:JSON_THROW_ON_ERROR);
        self::assertSame('ILS', $meta['booked_currency']);
        self::assertSame($real200, (int)$meta['source_finance_id']);
        self::assertNotEmpty($meta['link_id']);
        self::assertNotEmpty($meta['reason']);
        self::assertArrayHasKey('balances', $meta);

        // Impersonation and global_mode must be rejected server-side even with finance.edit.
        session()->set('is_impersonating', true);
        try {
            $this->rejectCode(fn() => $service->execute($clinic, $actor, $real200, $this->linkRequest('release', ['from'=>(string)$inv500, 'amount'=>'10'])), 'RECEIPT_UNAUTHORIZED');
        } finally {
            session()->remove('is_impersonating');
        }
        session()->set('global_mode', true);
        try {
            $this->rejectCode(fn() => $service->execute($clinic, $actor, $real200, $this->linkRequest('release', ['from'=>(string)$inv500, 'amount'=>'10'])), 'RECEIPT_UNAUTHORIZED');
        } finally {
            session()->remove('global_mode');
        }

        // Inject failure during release link insert and audit insert -> full rollback with finally trigger cleanup.
        $terms = $this->linkRequest('release', ['from'=>(string)$inv500, 'amount'=>'10']);
        $proof = $service->execute($clinic, $actor, $real200, $terms)['current'];
        foreach ([\App\Services\ReceiptAllocation::TABLE=>"NEW.operation='release'", 'activity_logs'=>"NEW.action='receipt_release'"] as $table=>$condition) {
            $this->withFailureTrigger("fail_r3_$table", $table, $condition, function () use ($service, $clinic, $actor, $real200, $terms, $proof, $balance, $inv500): void {
                try {
                    $service->execute($clinic, $actor, $real200, $terms, $proof);
                    self::fail('Injected R3 failure committed');
                } catch (\RuntimeException) {
                    $this->db->resetTransStatus();
                }
                self::assertSame(0, $this->db->transDepth);
                self::assertSame(49000, $balance($inv500));
            });
        }
    }

    public function testPlainVoidNeedsOwnershipButNotCreate(): void
    {
        $this->ensureLinkSchema();
        $create = $this->db->table('permissions')->where(['module'=>'finance','action'=>'create'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$create])->delete();
        $access = new \App\Services\PermissionService($this->db);
        self::assertFalse($access->hasPermission($this->actor, 'finance', 'create'));
        self::assertFalse(\App\Services\ReceiptReplacement::mayCorrectOthers($access, $this->actor));
        $service = new \App\Services\ReceiptAllocation($this->db);
        $other = $this->record(40, true, null, ['created_by'=>$this->providers[0]]);
        $this->rejectCode(fn() => $service->execute($this->clinic, $this->actor, $other, $this->linkRequest('void')), 'RECEIPT_RESTRICTED');
        self::assertSame([], $service::history($this->db, $this->clinic, $other));
        $this->previewAndConfirm($service, $this->record(40, true), $this->linkRequest('void'));
        $this->grantReceiptExtension();
        $this->previewAndConfirm($service, $other, $this->linkRequest('void'));
    }

    public function testVoidRequiresBothOriginalDaysOpenEvenWithExtension(): void
    {
        if (!$this->db->tableExists('finance_periods')) self::markTestSkipped('Requires optional finance periods schema.');
        $this->ensureLinkSchema();
        $this->grantReceiptExtension();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $past = $this->shiftDay($this->day(), -1);
        $this->db->table('finance_periods')->insert(['clinic_id'=>$this->clinic, 'through_day'=>$past]);
        $period = $this->db->insertID();
        try {
            foreach (['transaction_date', 'paid_date'] as $field) {
                $source = $this->record(40, true, null, [$field=>$past]);
                try {
                    $service->execute($this->clinic, $this->actor, $source, $this->linkRequest('void'));
                    self::fail('Accepted closed original day.');
                } catch (\DomainException $error) {
                    self::assertSame(lang('Finance.periodClosed'), $error->getMessage());
                }
                self::assertSame([], $service::history($this->db, $this->clinic, $source));
            }
        } finally {
            $this->db->table('finance_periods')->where(['clinic_id'=>$this->clinic, 'id'=>$period])->delete();
        }
    }

    private function reviewedLinkedVoid(): array
    {
        $this->ensureLinkSchema();
        $this->grantReceiptExtension();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $past = $this->shiftDay($this->day(), -1);
        $receipt = $this->record(40, true, $past);
        $invoice = $this->record(100);
        $class = [$this->clinic, $this->actor, $receipt, 'patient_advance', 'Verified advance', bin2hex(random_bytes(16))];
        $class[] = $service->classify(...$class)['current'];
        $service->classify(...$class);
        $this->previewAndConfirm($service, $receipt, $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'40']));
        $void = $this->linkRequest('void');
        $execute = fn($revision = null) => $service->execute($this->clinic, $this->actor, $receipt, $void, $revision);
        $revision = $execute()['current'];
        $history = fn() => $service::history($this->db, $this->clinic, $invoice);
        return [$past, $execute, $revision, $history];
    }

    public function testLinkedVoidRechecksClosedDayAfterReview(): void
    {
        if (!$this->db->tableExists('finance_periods')) self::markTestSkipped('Requires optional finance periods schema.');
        [$past, $execute, $revision, $history] = $this->reviewedLinkedVoid();
        $before = $history();
        $this->db->table('finance_periods')->insert(['clinic_id'=>$this->clinic, 'through_day'=>$past]);
        $period = $this->db->insertID();
        try {
            $execute($revision);
            self::fail('Voided a linked receipt after closing its original day.');
        } catch (\DomainException $error) {
            self::assertSame(lang('Finance.periodClosed'), $error->getMessage());
        } finally {
            $this->db->table('finance_periods')->where(['clinic_id'=>$this->clinic,'id'=>$period])->delete();
        }
        self::assertSame($before, $history());
    }

    public function testLinkedVoidRechecksRevokedEditAfterReview(): void
    {
        [, $execute, $revision, $history] = $this->reviewedLinkedVoid();
        $before = $history();
        $permission = $this->db->table('permissions')->where(['module'=>'finance','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$permission])->delete();
        $this->rejectCode(fn() => $execute($revision), 'RECEIPT_UNAUTHORIZED');
        self::assertSame($before, $history());
    }

    public function testReleasedInvoiceNoLongerParticipatesInVoidAndRefundIsAtomic(): void
    {
        $this->ensureLinkSchema();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $clinic = $this->clinic;
        $actor = $this->actor;
        $receipt = $this->record(200, true);
        $released = $this->record(500);
        $active = $this->record(300);
        $this->previewAndConfirm($service, $receipt, $this->linkRequest('apply', [
            'target'=>$released, 'amount'=>'100', 'second'=>$active, 'split'=>'100',
        ]));
        $this->previewAndConfirm($service, $receipt, $this->linkRequest('release', ['from'=>$released, 'amount'=>'100']));
        $void = $this->linkRequest('void');
        $review = $service->execute($clinic, $actor, $receipt, $void);
        self::assertSame([$active], array_keys($review['changes']));
        // The released invoice acquires a paid share between preview and confirmation.
        $this->db->table('provider_payouts')->insert([
            'clinic_id'=>$clinic, 'finance_id'=>$released, 'patient_id'=>$this->patient,
            'provider_user_id'=>$this->providers[0], 'provider_type'=>'user', 'split_value'=>40,
            'gross_amount'=>500, 'provider_share_amount'=>200, 'clinic_share_amount'=>300,
            'provider_paid_amount'=>200, 'provider_balance_due'=>0, 'status'=>'paid', 'currency'=>'ILS',
            'created_at'=>date('Y-m-d H:i:s'),
        ]);
        $share = fn() => $this->db->table('provider_payouts')->where(['clinic_id'=>$clinic, 'finance_id'=>$released])->get()->getRowArray();
        $before = $share();
        self::assertNotEmpty($before);
        $posted = $service->execute($clinic, $actor, $receipt, $void, $review['current']);
        self::assertFalse($posted['replayed']);
        self::assertTrue($service->execute($clinic, $actor, $receipt, $void, $review['current'])['replayed']);
        self::assertSame($before, $share());
        $due = fn() => (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $active)['outstanding_cents'];
        self::assertSame(30000, $due());

        // A mistaken historical entry is never attested as an advance.
        $old = $this->record(40, true, $this->shiftDay($this->day(), -1));
        $oldVoid = $this->linkRequest('void');
        $this->rejectCode(fn() => $service->execute($clinic, $actor, $old, $oldVoid), 'RECEIPT_RESTRICTED');
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $old));
        $grant = $this->grantReceiptExtension();
        $proof = $service->execute($clinic, $actor, $old, $oldVoid)['current'];
        $this->db->table('role_permissions')->where($grant)->delete();
        $this->rejectCode(fn() => $service->execute($clinic, $actor, $old, $oldVoid, $proof), 'RECEIPT_RESTRICTED');
        $this->grantReceiptExtension();
        $url = $this->submitLink($old, $oldVoid)->getRedirectUrl();
        self::assertStringContainsString('?review_link='.$oldVoid['key'], $url);
        $this->submitLink($old, ['confirm'=>'1', 'key'=>$oldVoid['key']])->assertRedirect();
        self::assertSame(['void'], array_column(\App\Services\ReceiptAllocation::history($this->db, $clinic, $old), 'operation'));
        self::assertSame(0, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$old, 'action'=>'receipt_classify'])->countAllResults());

        $this->db->table('role_permissions')->where($grant)->delete();
        self::assertTrue($service->execute($clinic, $actor, $old, $oldVoid, $proof)['replayed']);
        $real = $this->record(150, true);
        $this->previewAndConfirm($service, $real, $this->linkRequest('apply', ['target'=>$active, 'amount'=>'150']));
        $refund = $this->linkRequest('refund', ['from'=>$active, 'amount'=>'50', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash']);
        $proof = $service->execute($clinic, $actor, $real, $refund)['current'];
        $history = fn() => \App\Services\ReceiptAllocation::history($this->db, $clinic, $real);
        $previous = $history();
        foreach (['finance_receipt_links'=>"NEW.operation='refund'", 'activity_logs'=>"NEW.action='refund'"] as $table=>$condition) {
            $this->withFailureTrigger('fail_linked_'.$table, $table, $condition, function () use ($service, $clinic, $actor, $real, $refund, $proof): void {
                try {
                    $service->execute($clinic, $actor, $real, $refund, $proof);
                    self::fail('Linked refund survived injected failure.');
                } catch (\RuntimeException) {
                    $this->db->resetTransStatus();
                }
            });
            self::assertSame(0, $this->db->transDepth);
            self::assertSame($previous, $history());
            self::assertSame(15000, $due());
            self::assertSame(0, $this->db->table('finance_payments')->where(['clinic_id'=>$clinic, 'finance_id'=>$real])->countAllResults());
        }
        $this->previewAndConfirm($service, $real, $refund);
        self::assertSame(['apply','release','refund'], array_column($history(), 'operation'));
        self::assertSame(20000, $due());
        $statement = (new \App\Services\FinanceStatementReadService($this->db))
            ->statement($clinic, 'patient', $this->patient, $this->day(), $this->day(), 'ILS');
        self::assertSame(700.0, (float)$statement['totals']['ILS']['closing']);
        self::assertSame(5, $statement['events_count']);
    }

    public function testDraftIsolationAndReceiptEvidence(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $source = $this->record(200, true);
        $invoice = $this->record(300);
        $other = $this->record(150, true);
        $ddl = $this->db->query('SHOW CREATE TABLE finance_receipt_links')->getRowArray()['Create Table'];
        self::assertTrue(\App\Services\ReceiptAllocation::compatibleDefinition($ddl));
        self::assertFalse(\App\Services\ReceiptAllocation::compatibleDefinition(str_replace("'release','refund',", '', $ddl)));
        $tabs = [];
        foreach (['First draft','Other draft'] as $label) {
            $terms = $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'35.00', 'reason'=>$label, 'page'=>'2']);
            $key = $terms['key'];
            $this->submitLink($source, $terms)->assertRedirect();
            $html = html_entity_decode($this->withSession()->withHeaders([])->get("/finance/$source?review_link=$key")->response()->getBody(), ENT_QUOTES | ENT_HTML5);
            self::assertSame(1, preg_match('/correct=1&page=2&draft=([a-f0-9]{32})/', $html, $m));
            self::assertNotSame($key, $m[1]);
            $tabs[$label] = $m[1];
        }
        foreach ($tabs as $label=>$ref) {
            $html = html_entity_decode($this->withSession()->withHeaders([])->get("/finance/$source?correct=1&draft=$ref")->response()->getBody(), ENT_QUOTES | ENT_HTML5);
            self::assertStringContainsString($label, $html);
            self::assertStringNotContainsString($key, $html);
        }
        foreach ([$other=>$ref, $source=>bin2hex(random_bytes(16))] as $id=>$unknown) {
            $html = $this->withSession()->withHeaders([])->get("/finance/$id?correct=1&draft=$unknown")->response()->getBody();
            self::assertStringNotContainsString('Other draft', $html);
            self::assertStringNotContainsString('name="confirm"', $html);
        }
        $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$invoice])->update(['notes'=>'Changed after preview']);
        $retry = $this->submitLink($source, ['confirm'=>'1','key'=>$key])->getRedirectUrl();
        self::assertStringContainsString('?correct=1&page=2&draft=', $retry);
        self::assertStringNotContainsString($key, $retry);
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $source));
        $service = new \App\Services\ReceiptAllocation($this->db);
        $this->previewAndConfirm($service, $source, $this->linkRequest('apply', ['target'=>$invoice,'amount'=>'40']));
        $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where(['clinic_id'=>$clinic,'receipt_id'=>$source])->update(['currency'=>'USD']);
        $this->reject(fn() => (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice));
        $this->reject(fn() => (new \App\Services\InvoiceCorrectionReadService($this->db))->positions($clinic, [$invoice]));
        $this->rejectCode(fn() => $service->execute($clinic, $this->actor, $source, $this->linkRequest('void')), 'RECEIPT_RESTRICTED');
    }

    public function testR3GrossThousandWithMistakenVoidAndSupplierReturn(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);

        // Fresh clinic fixture: exactly 1,000 gross patient receipts (800 + 200 mistaken), plus 100 supplier return.
        $this->record(800, true, $today);
        $mistaken200 = $this->record(200, true, $today);
        $this->previewAndConfirm($service, $mistaken200, $this->linkRequest('void', ['reason'=>'Recorded twice by mistake']));
        $expense = $this->record(100, false, $today, [
            'transaction_type'=>'expense', 'patient_id'=>null, 'expense_category'=>'supplies',
            'amount_paid'=>0, 'balance_due'=>100, 'payment_status'=>'pending',
        ]);
        foreach ([['payment', 'Supplier bill'], ['refund', 'Supplier return']] as [$type, $note]) {
            $this->db->table('finance_payments')->insert([
                'clinic_id'=>$clinic, 'finance_id'=>$expense, 'amount'=>'100.00', 'currency'=>'ILS',
                'amount_original'=>'100.00', 'exchange_rate'=>'1', 'type'=>$type,
                'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today,
                'notes'=>$note, 'created_by'=>$actor, 'created_at'=>date('Y-m-d H:i:s'),
            ]);
        }

        $totals = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals'];
        self::assertSame(100000, $totals['gross']);
        self::assertSame(20000, $totals['corrections']);
        self::assertSame(0, $totals['refunds']);
        self::assertSame(80000, $totals['net']);
        self::assertSame(10000, $totals['supplier']);
    }

    public function testR4ApiContractAndUnsupportedRefundHandling(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);

        // 1. Web /finance/store rejects unbacked standalone refund in EN & AR with recovery guidance and zero new rows.
        $beforeCount = $this->db->table('finances')->where('clinic_id', $clinic)->countAllResults();
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $legacy = $this->withSession()->withHeaders([])->get('/finance/create?transaction_type=refund');
            $legacy->assertRedirect();
            self::assertStringEndsWith('/finance#refund-source', $legacy->getRedirectUrl());
            $hash = service('security')->getHash();
            $sec = config('Security');
            $this->withSession()->withHeaders(['Cookie'=>$sec->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash]);
            $webRefund = $this->postRenderedFields('/finance/store', [
                'transaction_type'=>'refund', 'patient_id'=>(string)$this->patient,
                'amount_original'=>'50.00', 'currency'=>'ILS', 'payment_method'=>'cash',
                'service_type'=>'other', 'rendered_context'=>\App\Libraries\StudioContext::marker(),
                $sec->tokenName=>$hash,
            ]);
            self::assertTrue($webRefund->isRedirect(), 'Unbacked web refund must redirect back with validation guidance.');
            self::assertSame($legacy->getRedirectUrl(), $webRefund->getRedirectUrl());
            $retryPage = $this->withSession()->withHeaders([])->get('/finance');
            $retryPage->assertOK();
            self::assertStringContainsString(
                lang('ReceiptLink.linkRefund', [], $locale),
                html_entity_decode($retryPage->response()->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8')
            );
            self::assertSame($beforeCount, $this->db->table('finances')->where('clinic_id', $clinic)->countAllResults());
        }

        // 2. Stateless /api/v1/finances rejects unauthenticated/cookie-only requests with 401 JSON (no redirect/HTML).
        $unauth = $this->get('/api/v1/finances');
        self::assertSame(401, $unauth->response()->getStatusCode());
        self::assertFalse($unauth->isRedirect());

        $receipt = $this->record(200, true, $today);
        $invoice = $this->record(300, false, $today);
        $api = $this->makeApiController();
        $expectedFields = [
            'id', 'patient_id', 'examination_id', 'transaction_id', 'transaction_type',
            'amount', 'total_amount', 'currency', 'payment_method', 'payment_status',
            'amount_paid', 'balance_due', 'due_date', 'paid_date', 'expense_category',
            'counterparty_name', 'created_at',
        ];

        try {
            // Missing tenant context -> 403 TENANT_CONTEXT_REQUIRED.
            \App\Libraries\ApiRuntimeContext::clear();
            $missingClinic = $api->show($receipt);
            self::assertSame(403, $missingClinic->getStatusCode());

            \App\Libraries\ApiRuntimeContext::setUserId($actor);
            \App\Libraries\ApiRuntimeContext::setClinicId($clinic);

            // Unlinked receipt preserves existing fields and never fabricates standalone_receipt credit.
            $showBefore = $api->show($receipt);
            self::assertSame(200, $showBefore->getStatusCode());
            $bodyBefore = json_decode($showBefore->getBody(), true, flags:JSON_THROW_ON_ERROR);
            foreach ($expectedFields as $field) {
                self::assertArrayHasKey($field, $bodyBefore, "API finance response must retain field '$field'.");
            }
            self::assertArrayNotHasKey('standalone_receipt', $bodyBefore);
            $etagBefore = $showBefore->getHeaderLine('ETag');
            self::assertNotEmpty($etagBefore);

            // Apply 120 -> standalone_receipt projected without private fields, ETag rotates on receipt AND invoice.
            $invEtagBefore = $api->show($invoice)->getHeaderLine('ETag');
            $this->previewAndConfirm($service, $receipt, $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'120.00', 'reason'=>'private-reason']));
            $showApplied = $api->show($receipt);
            $bodyApplied = json_decode($showApplied->getBody(), true, flags:JSON_THROW_ON_ERROR);
            self::assertSame('120.00', $bodyApplied['standalone_receipt']['allocated_base']);
            self::assertSame('80.00', $bodyApplied['standalone_receipt']['available_base']);
            self::assertSame('200.00', $bodyApplied['standalone_receipt']['net_base']);
            foreach (['reason','input_hash','request_key','actor_id'] as $private) {
                self::assertArrayNotHasKey($private, $bodyApplied['standalone_receipt']);
            }
            self::assertNotSame($etagBefore, $showApplied->getHeaderLine('ETag'));
            self::assertNotSame($invEtagBefore, $api->show($invoice)->getHeaderLine('ETag'));

            // Backed refund via REAL API controller with replay -> 201 then 200, one finance_payments row, one link, one audit, exact cash delta.
            $etagApplied = $showApplied->getHeaderLine('ETag');
            $refundKey = bin2hex(random_bytes(16));
            $token = (new \App\Models\ApiTokenModel())->generateToken($actor, 'synthetic-receipt');
            $sendApiRefund = function (array $body) use ($token, $clinic, $actor) {
                \Config\Services::resetSingle('negotiator');
                $response = $this->withHeaders(['Authorization'=>'Bearer '.$token, 'X-Clinic-Id'=>(string)$clinic,
                    'Content-Type'=>'application/json', 'Accept-Language'=>session('ui_locale')])
                    ->withBody(json_encode($body, JSON_THROW_ON_ERROR))->post('/api/v1/finances')->response();
                // The route clears stateless context. Later direct controller checks need their own context.
                \App\Libraries\ApiRuntimeContext::setUserId($actor);
                \App\Libraries\ApiRuntimeContext::setClinicId($clinic);
                return $response;
            };
            $backedPayload = [
                'transaction_type'=>'refund', 'source_receipt_id'=>$receipt,
                'amount'=>'50.00', 'reason'=>'API backed refund', 'request_key'=>$refundKey,
                'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today,
            ];
            $backedPayload += ['patient_id'=>$this->patient, 'currency'=>'ILS', 'exchange_rate'=>'1.000000', 'amount_original'=>'50.00'];
            $old = $this->record(55, true, $this->shiftDay($today, -1));
            $inline = $sendApiRefund(['source_receipt_id'=>$old, 'classification'=>'patient_advance'] + $backedPayload);
            self::assertSame(409, $inline->getStatusCode());
            self::assertSame('receipt_classification_required', json_decode($inline->getBody(), true)['error']['code']);
            self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $old));
            $refundWriteRes = $sendApiRefund($backedPayload);
            self::assertSame(201, $refundWriteRes->getStatusCode());
            $refundWrite = json_decode($refundWriteRes->getBody(), true, flags:JSON_THROW_ON_ERROR);
            self::assertFalse($refundWrite['request_replayed']);
            foreach (['clinic_id','created_by','source_entity_type','deleted_at'] as $private) self::assertArrayNotHasKey($private, $refundWrite);
            foreach (['amount_original','exchange_rate','liquidity_account','transaction_date'] as $field) self::assertArrayHasKey($field, $refundWrite);
            $printed = \App\Services\ReceiptAllocation::printHistory($this->db, $clinic, $receipt);
            self::assertSame($refundWrite['refund_payment_id'], end($printed)['void_payment_id']);
            self::assertSame($receipt, (int)$refundWrite['source_receipt_id']);
            self::assertSame('refund', $refundWrite['operation']);

            foreach (['patient_id'=>$this->patient+1, 'currency'=>'USD', 'exchange_rate'=>'1.000001', 'rate'=>2, 'amount_original'=>'49.99'] as $field=>$wrong) {
                $denied = $sendApiRefund([$field=>$wrong] + $backedPayload);
                self::assertSame(409, $denied->getStatusCode());
                self::assertSame('receipt_evidence_mismatch', json_decode($denied->getBody(), true)['error']['code']);
            }
            foreach (['1.234', 50.011, true, ['50'], '5e1', '0'] as $badAmount) {
                $denied = $sendApiRefund(['amount'=>$badAmount] + $backedPayload);
                self::assertSame(400, $denied->getStatusCode());
                self::assertSame('receipt_invalid_amount', json_decode($denied->getBody(), true)['error']['code']);
            }
            foreach ([123, true, ['note'], (object)['a' => 1]] as $badNote) {
                $denied = $sendApiRefund(['note' => $badNote] + $backedPayload);
                self::assertSame(400, $denied->getStatusCode());
                self::assertSame('receipt_reason_required', json_decode($denied->getBody(), true)['error']['code']);
            }
            $refundReplayRes = $sendApiRefund($backedPayload);
            self::assertSame(200, $refundReplayRes->getStatusCode());
            $refundReplay = json_decode($refundReplayRes->getBody(), true, flags:JSON_THROW_ON_ERROR);
            self::assertTrue($refundReplay['request_replayed']);
            self::assertSame($refundWrite['link_id'], $refundReplay['link_id']);
            self::assertSame($refundWrite['refund_payment_id'], $refundReplay['refund_payment_id']);
            self::assertSame(1, $this->db->table('finance_payments')->where(['clinic_id'=>$clinic, 'finance_id'=>$receipt, 'type'=>'refund'])->countAllResults());
            self::assertSame(1, $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where(['clinic_id'=>$clinic, 'receipt_id'=>$receipt, 'operation'=>'refund'])->countAllResults());
            $refundAudit = $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$receipt, 'action'=>'refund'])->get()->getRowArray();
            self::assertSame('api', json_decode((string)$refundAudit['metadata'], true, flags:JSON_THROW_ON_ERROR)['audit_context']['channel'] ?? null);
            $totalsAfterRefund = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals'];
            self::assertSame(5000, $totalsAfterRefund['refunds']);
            self::assertSame(15000, $totalsAfterRefund['net']);

            $showRefunded = $api->show($receipt);
            $bodyRefunded = json_decode($showRefunded->getBody(), true, flags:JSON_THROW_ON_ERROR);
            self::assertSame('50.00', $bodyRefunded['standalone_receipt']['refund_base']);
            self::assertSame('150.00', $bodyRefunded['standalone_receipt']['net_base']);
            self::assertSame('30.00', $bodyRefunded['standalone_receipt']['available_base']);
            self::assertSame('30.00', $bodyRefunded['standalone_receipt']['refundable_base']);
            self::assertNotSame($etagApplied, $showRefunded->getHeaderLine('ETag'));

            // Direct API PUT mutation on linked receipt is refused (ReceiptLink.locked).
            $req = \Config\Services::incomingrequest(null, false);
            $req->setMethod('put');
            $req->setBody(json_encode(['notes'=>'Direct edit attempt'], JSON_THROW_ON_ERROR));
            $req->setHeader('Content-Type', 'application/json');
            $apiPut = new \App\Controllers\Api\Finance();
            $apiPut->initController($req, \Config\Services::response(null, false), \Config\Services::logger());
            self::assertGreaterThanOrEqual(400, $apiPut->update($receipt)->getStatusCode());

            // Unbacked & incomplete API POST refund return HTTP 400 with stable machine codes in EN & AR and insert no row.
            $postCount = $this->db->table('finances')->where('clinic_id', $clinic)->countAllResults();
            foreach (['en', 'ar'] as $locale) {
                $this->login($locale);
                $refundRes = $sendApiRefund([
                    'transaction_type'=>'refund', 'patient_id'=>$this->patient,
                    'amount_original'=>'50.00', 'currency'=>'ILS', 'payment_method'=>'cash',
                ]);
                self::assertSame(400, $refundRes->getStatusCode());
                $refundJson = json_decode($refundRes->getBody(), true, flags:JSON_THROW_ON_ERROR);
                self::assertSame('refund_receipt_required', $refundJson['error']['code'] ?? null);
                self::assertSame(lang('ReceiptLink.linkRefund', [], $locale), $refundJson['error']['message'] ?? null);
                self::assertSame('/finance#refund-source', $refundJson['error']['details']['web_path']);
                self::assertSame('open_original_receipt_or_invoice', $refundJson['error']['details']['next_step'] ?? null);
                self::assertSame(lang('ReceiptLink.linkRefund', [], $locale), $refundJson['messages']['transaction_type'] ?? null);

                $incompleteRes = $sendApiRefund([
                    'transaction_type'=>'refund', 'source_receipt_id'=>$receipt,
                    'amount'=>'10.00', 'payment_method'=>'cash',
                ]);
                self::assertSame(400, $incompleteRes->getStatusCode());
                $incompleteJson = json_decode($incompleteRes->getBody(), true, flags:JSON_THROW_ON_ERROR);
                self::assertSame('refund_proof_incomplete', $incompleteJson['error']['code'] ?? null);
                self::assertSame(lang('ReceiptLink.linkRefund', [], $locale), $incompleteJson['error']['message'] ?? null);
                self::assertSame('/finance#refund-source', $incompleteJson['error']['details']['web_path']);
                self::assertContains('patient_id', $incompleteJson['error']['details']['required_fields'] ?? []);
                self::assertSame($postCount, $this->db->table('finances')->where('clinic_id', $clinic)->countAllResults());
            }

            // Cross-clinic show returns 404.
            \App\Libraries\ApiRuntimeContext::setClinicId($this->otherClinic);
            self::assertSame(404, $api->show($receipt)->getStatusCode());
        } finally {
            \App\Libraries\ApiRuntimeContext::clear();
        }
    }

    public function testR4ReassignedReceiptRefundRequiresOwnershipOrRevisionProof(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);

        $patientA = $this->patient;
        $patientB = $this->createPatient('r4reassignb', '0599111222');
        $receipt = $this->record(200, true, $today, ['patient_id' => $patientA, 'notes' => 'Unclassified same-day A']);
        $receiptRev = $this->record(200, true, $today, ['patient_id' => $patientA, 'notes' => 'Revision path A']);
        $receiptMinimal = $this->record(120, true, $today, ['patient_id' => $patientA, 'notes' => 'Minimal proof test']);

        $token = (new \App\Models\ApiTokenModel())->generateToken($actor, 'r4-reassigned-refund');
        $apiHeaders = static function (string $locale = 'en') use ($token, $clinic): array {
            return [
                'Authorization' => 'Bearer ' . $token,
                'X-Clinic-Id' => (string) $clinic,
                'Content-Type' => 'application/json',
                'Accept-Language' => $locale,
            ];
        };
        $postRefund = function (array $body, string $locale = 'en') use ($apiHeaders, $clinic, $actor) {
            \Config\Services::resetSingle('negotiator');
            $res = $this->withHeaders($apiHeaders($locale))
                ->withBody(json_encode($body, JSON_THROW_ON_ERROR))
                ->post('/api/v1/finances')->response();
            \App\Libraries\ApiRuntimeContext::setUserId($actor);
            \App\Libraries\ApiRuntimeContext::setClinicId($clinic);
            return $res;
        };

        try {
            \App\Libraries\ApiRuntimeContext::setUserId($actor);
            \App\Libraries\ApiRuntimeContext::setClinicId($clinic);

            $baseKey = bin2hex(random_bytes(16));
            $revKey = bin2hex(random_bytes(16));
            $baseInput = [
                'operation' => 'refund',
                'key' => $revKey,
                'amount' => '50.00',
                'reason' => 'API refund after reassign',
                'note' => '',
                'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash',
                'payment_date' => $today,
            ];
            $staleRevision = $service->execute($clinic, $actor, $receiptRev, $baseInput, null, false, 'api')['current'];

            // Posted payments reject reassignment. Simulate legacy ownership changes only in the fixture.
            foreach ([$receipt, $receiptRev] as $targetReceipt) {
                $row = $this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $targetReceipt])->get()->getRowArray();
                $hash = service('security')->getHash();
                $sec = config('Security');
                $this->withSession()->withHeaders(['Cookie' => $sec->cookieName . '=' . $hash, 'X-CSRF-TOKEN' => $hash]);
                $webPut = $this->postRenderedFields("/finance/$targetReceipt/update", [
                    'patient_id' => (string) $patientB,
                    'examination_id' => (string) ($row['examination_id'] ?? ''),
                    'transaction_type' => (string) $row['transaction_type'],
                    'amount_original' => (string) $row['amount_original'],
                    'currency' => (string) $row['currency'],
                    'payment_method' => (string) $row['payment_method'],
                    'service_type' => (string) ($row['service_type'] ?? 'other'),
                    'discount_amount' => (string) ($row['discount_amount'] ?? '0'),
                    'tax_percentage' => (string) ($row['tax_percentage'] ?? '0'),
                    'paid_date' => (string) $row['paid_date'],
                    'transaction_date' => (string) $row['transaction_date'],
                    'description' => (string) ($row['description'] ?? ''),
                    'notes' => (string) ($row['notes'] ?? ''),
                    'parent_version' => \App\Services\FinanceSettlementRequestService::parentVersion($row),
                    'rendered_context' => \App\Libraries\StudioContext::marker(),
                    $sec->tokenName => $hash,
                ]);
                self::assertTrue($webPut->isRedirect());
                parse_str(parse_url($webPut->getRedirectUrl(), PHP_URL_QUERY), $redirect);
                $retry = \App\Libraries\FormRetry::take(session(), "finance/$targetReceipt/edit", $redirect['retry'] ?? null, false);
                self::assertSame('ReceiptLink.postedEditLocked', $retry['message'] ?? null);
                $identity = ['clinic_id' => $clinic, 'id' => $targetReceipt];
                self::assertSame($row, $this->db->table('finances')->where($identity)->get()->getRowArray());
                self::assertTrue($this->db->table('finances')->where($identity)->update(['patient_id' => $patientB]));
                self::assertSame($patientB, (int) $this->db->table('finances')->where(['clinic_id' => $clinic, 'id' => $targetReceipt])->get()->getRow('patient_id'));
            }
            \App\Libraries\ApiRuntimeContext::setUserId($actor);
            \App\Libraries\ApiRuntimeContext::setClinicId($clinic);

            $oldRequest = [
                'transaction_type' => 'refund',
                'source_receipt_id' => $receipt,
                'amount' => '50.00',
                'reason' => 'Old client refund without patient_id',
                'request_key' => $baseKey,
                'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash',
                'payment_date' => $today,
            ];

            // 1. Old request without patient_id or expected_revision is refused in EN & AR with zero writes.
            foreach (['en', 'ar'] as $locale) {
                $this->login($locale);
                $denied = $postRefund($oldRequest, $locale);
                self::assertSame(400, $denied->getStatusCode());
                $json = json_decode($denied->getBody(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('refund_proof_incomplete', $json['error']['code'] ?? null);
                self::assertSame('REFUND_PROOF_INCOMPLETE', $json['error']['details']['reason'] ?? null);
                self::assertSame(lang('ReceiptLink.refundPatientRequired', [], $locale), $json['error']['message'] ?? null);
                self::assertContains('patient_id', $json['error']['details']['required_fields'] ?? []);
                self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $receipt));
            }
            $this->login('en');

            // 2. Empty expected_revision without patient_id also returns 400 and still lists patient_id.
            $emptyRev = $postRefund(['expected_revision' => ''] + $oldRequest);
            self::assertSame(400, $emptyRev->getStatusCode());
            $emptyRevJson = json_decode($emptyRev->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('refund_proof_incomplete', $emptyRevJson['error']['code'] ?? null);
            self::assertContains('patient_id', $emptyRevJson['error']['details']['required_fields'] ?? []);

            // 3. Old request carrying stale Patient A ownership is rejected with 409 mismatch.
            $wrongPatient = $postRefund(['patient_id' => $patientA] + $oldRequest);
            self::assertSame(409, $wrongPatient->getStatusCode());
            self::assertSame('receipt_evidence_mismatch', json_decode($wrongPatient->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']['code'] ?? null);
            self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $receipt));

            // 4. Minimal unproven request on an unchanged same-day receipt also fails closed (400).
            $minimalUnproven = $postRefund([
                'transaction_type' => 'refund',
                'source_receipt_id' => $receiptMinimal,
                'amount' => '20.00',
                'reason' => 'Minimal unproven refund',
                'request_key' => bin2hex(random_bytes(16)),
                'payment_method' => 'cash',
            ]);
            self::assertSame(400, $minimalUnproven->getStatusCode());
            self::assertSame('refund_proof_incomplete', json_decode($minimalUnproven->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']['code'] ?? null);
            self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $receiptMinimal));

            // 5. Stale expected_revision from before A->B reassignment fails with 409 settlement_stale.
            $staleRes = $postRefund([
                'transaction_type' => 'refund',
                'source_receipt_id' => $receiptRev,
                'expected_revision' => $staleRevision,
                'amount' => '50.00',
                'reason' => 'API refund after reassign',
                'request_key' => $revKey,
                'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash',
                'payment_date' => $today,
            ]);
            self::assertSame(409, $staleRes->getStatusCode());
            self::assertSame('settlement_stale', json_decode($staleRes->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']['code'] ?? null);
            self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $receiptRev));

            // 6. Valid proof with authoritative Patient B succeeds (201) and exact replay returns 200.
            $validPatientPayload = ['patient_id' => $patientB] + $oldRequest;
            $okRes = $postRefund($validPatientPayload);
            self::assertSame(201, $okRes->getStatusCode());
            $okJson = json_decode($okRes->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertFalse($okJson['request_replayed']);
            self::assertSame($patientB, (int) $okJson['patient_id']);
            // Exact replay with patient_id OR legacy replay omitting patient_id returns 200 with no second write.
            foreach ([$validPatientPayload, $oldRequest] as $replayBody) {
                $replayRes = $postRefund($replayBody);
                self::assertSame(200, $replayRes->getStatusCode());
                $replayJson = json_decode($replayRes->getBody(), true, flags: JSON_THROW_ON_ERROR);
                self::assertTrue($replayJson['request_replayed']);
                self::assertSame($okJson['link_id'], $replayJson['link_id']);
                self::assertSame($okJson['refund_payment_id'], $replayJson['refund_payment_id']);
            }
            self::assertSame(1, $this->db->table('finance_payments')->where(['clinic_id' => $clinic, 'finance_id' => $receipt, 'type' => 'refund'])->countAllResults());
            self::assertSame(1, $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where(['clinic_id' => $clinic, 'receipt_id' => $receipt, 'operation' => 'refund'])->countAllResults());

            // 7. Valid proof with fresh expected_revision (omitting patient_id) succeeds (201) then replays (200).
            $freshRevision = $service->execute($clinic, $actor, $receiptRev, $baseInput, null, false, 'api')['current'];
            self::assertNotSame($staleRevision, $freshRevision);
            $revPayload = [
                'transaction_type' => 'refund',
                'source_receipt_id' => $receiptRev,
                'expected_revision' => $freshRevision,
                'amount' => '50.00',
                'reason' => 'API refund after reassign',
                'request_key' => $revKey,
                'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash',
                'payment_date' => $today,
            ];
            $revOk = $postRefund($revPayload);
            self::assertSame(201, $revOk->getStatusCode());
            $revJson = json_decode($revOk->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertFalse($revJson['request_replayed']);
            $revReplay = $postRefund($revPayload);
            self::assertSame(200, $revReplay->getStatusCode());
            self::assertTrue(json_decode($revReplay->getBody(), true, flags: JSON_THROW_ON_ERROR)['request_replayed']);
            self::assertSame(1, $this->db->table('finance_payments')->where(['clinic_id' => $clinic, 'finance_id' => $receiptRev, 'type' => 'refund'])->countAllResults());

            // 8. Route filter AND locked API write path require finance:create; web grants remain unchanged.
            $createPermId = $this->db->table('permissions')->where(['module' => 'finance', 'action' => 'create'])->get()->getRow('id');
            $this->db->table('role_permissions')->where(['role_id' => $this->role, 'permission_id' => $createPermId])->update(['granted' => 0]);
            try {
                $noCreate = $postRefund([
                    'transaction_type' => 'refund',
                    'source_receipt_id' => $receiptMinimal,
                    'patient_id' => $patientA,
                    'amount' => '20.00',
                    'reason' => 'Missing finance:create route permission',
                    'request_key' => bin2hex(random_bytes(16)),
                    'payment_method' => 'cash',
                ]);
                self::assertSame(403, $noCreate->getStatusCode());
                // Simulate role revoked after route admission: locked service check MUST reject API refund.
                $this->rejectCode(fn() => $service->execute($clinic, $actor, $receiptMinimal, [
                    'operation' => 'refund',
                    'key' => bin2hex(random_bytes(16)),
                    'amount' => '20.00',
                    'reason' => 'Revoked after route admission',
                    'note' => '',
                    'payment_method' => 'cash',
                    'liquidity_account' => 'safe_cash',
                    'payment_date' => $today,
                    'patient_id' => $patientA,
                ], null, true, 'api'), 'RECEIPT_UNAUTHORIZED');
                self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $receiptMinimal));

                // Web refund stays authorized with finance:view + finance:edit even without finance:create.
                \App\Libraries\ApiRuntimeContext::clear();
                $webRefundInput = [
                    'operation' => 'refund',
                    'key' => bin2hex(random_bytes(16)),
                    'amount' => '15.00',
                    'reason' => 'Web refund without finance:create',
                    'note' => '',
                    'payment_method' => 'cash',
                    'liquidity_account' => 'safe_cash',
                    'payment_date' => $today,
                ];
                $webPreview = $service->execute($clinic, $actor, $receiptMinimal, $webRefundInput, null, false, 'web');
                $webConfirmed = $service->execute($clinic, $actor, $receiptMinimal, $webRefundInput, $webPreview['current'], false, 'web');
                self::assertFalse($webConfirmed['replayed']);
                \App\Libraries\ApiRuntimeContext::setUserId($actor);
                \App\Libraries\ApiRuntimeContext::setClinicId($clinic);
            } finally {
                $this->db->table('role_permissions')->where(['role_id' => $this->role, 'permission_id' => $createPermId])->update(['granted' => 1]);
            }

            // 9. Unallocated refund amount MUST be bound in preview revision (legs remain empty).
            $receiptAmountBind = $this->record(200, true, $today, ['patient_id' => $patientA, 'notes' => 'Revision amount bind']);
            $bindKey = bin2hex(random_bytes(16));
            $refund50 = [
                'operation' => 'refund',
                'key' => $bindKey,
                'amount' => '50.00',
                'reason' => 'Unallocated partial refund',
                'note' => '',
                'payment_method' => 'cash',
                'liquidity_account' => 'safe_cash',
                'payment_date' => $today,
                'patient_id' => $patientA,
            ];
            $refund100 = ['amount' => '100.00'] + $refund50;
            $preview50 = $service->execute($clinic, $actor, $receiptAmountBind, $refund50, null, false, 'api');
            self::assertSame('50.00', $preview50['amount']);
            $this->rejectCode(
                fn() => $service->execute($clinic, $actor, $receiptAmountBind, $refund100, $preview50['current'], false, 'api'),
                'SETTLEMENT_STALE'
            );
            self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $receiptAmountBind));
            $confirm50 = $service->execute($clinic, $actor, $receiptAmountBind, $refund50, $preview50['current'], false, 'api');
            self::assertFalse($confirm50['replayed']);
            $replay50 = $service->execute($clinic, $actor, $receiptAmountBind, $refund50, $preview50['current'], false, 'api');
            self::assertTrue($replay50['replayed']);
            self::assertSame($confirm50['id'], $replay50['id']);
            self::assertSame($confirm50['payment_id'], $replay50['payment_id']);
            self::assertSame('50.00', $this->db->table('finance_payments')->where(['clinic_id' => $clinic, 'id' => $confirm50['payment_id']])->get()->getRow('amount'));
            self::assertSame(1, $this->db->table('finance_payments')->where(['clinic_id' => $clinic, 'finance_id' => $receiptAmountBind, 'type' => 'refund'])->countAllResults());
        } finally {
            \App\Libraries\ApiRuntimeContext::clear();
        }
    }

    public function testR5RecoverySwitchAndMigrationSafety(): void
    {
        $this->ensureLinkSchema();
        // Default config must stay false even when table is present (R5).
        self::assertFalse((new \Config\FinanceCheckout())->receiptLinksEnabled);

        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);

        // Post one allocation while enabled, and keep a pending preview revision.
        $receipt = $this->record(200, true, $today);
        $invoice = $this->record(500, false, $today);
        $committedInput = $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'100.00']);
        $committedPreview = $service->execute($clinic, $actor, $receipt, $committedInput);
        $posted = $service->execute($clinic, $actor, $receipt, $committedInput, $committedPreview['current']);
        self::assertFalse($posted['replayed']);
        $pending = $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'50.00']);
        $pendingPreview = $service->execute($clinic, $actor, $receipt, $pending);
        $linksBefore = $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray();
        $auditBefore = $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$receipt, 'action'=>'receipt_apply'])->countAllResults();

        // Disable writes — server MUST reject direct execute() (even with valid preview!), direct POST (HTTP 403), and suppress offer.
        $this->setReceiptLinksEnabled(false);
        $receiptRow = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$receipt])->get()->getRowArray();
        self::assertFalse($service->canOffer($clinic, $receiptRow, $today));
        self::assertSame('receipt_links_disabled', $service->inspect($clinic, $receiptRow, $today)['reason_code']);
        foreach ([
            $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'50.00']),
            $this->linkRequest('move', ['from'=>(string)$invoice, 'target'=>(string)$this->record(100), 'amount'=>'10.00']),
            $this->linkRequest('release', ['from'=>(string)$invoice, 'amount'=>'10.00']),
            $this->linkRequest('refund', ['amount'=>'10.00', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today]),
            $this->linkRequest('void'),
        ] as $blockedOp) {
            $this->rejectCode(fn() => $service->execute($clinic, $actor, $receipt, $blockedOp), 'RECEIPT_LINKS_DISABLED');
        }
        $this->rejectCode(fn() => $service->execute($clinic, $actor, $receipt, $pending, $pendingPreview['current']), 'RECEIPT_LINKS_DISABLED');
        // Exact read-only replay of an already-committed key still returns replayed: true with zero writes.
        $disabledReplay = $service->execute($clinic, $actor, $receipt, $committedInput, $committedPreview['current']);
        self::assertTrue($disabledReplay['replayed']);
        self::assertSame($posted['id'], $disabledReplay['id']);
        $directDisabled = $this->submitLink($receipt, $pending);
        self::assertSame(403, $directDisabled->response()->getStatusCode());
        self::assertStringContainsString(esc(lang('ReceiptLink.writesDisabled')), $directDisabled->response()->getBody());
        self::assertSame($linksBefore, $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray());

        // Readers MUST continue honoring posted history when new writes are disabled.
        self::assertSame(40000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice)['outstanding_cents']);
        self::assertSame(40000, (new \App\Services\InvoiceCorrectionReadService($this->db))->positions($clinic, [$invoice])[$invoice]['remaining_base_cents']);
        self::assertSame(400.0, (float)(new \App\Services\FinanceObligationReadService($this->db))->patientPositions($clinic, $this->patient, [$invoice])[$invoice]['remaining']);
        $projected = (new \App\Services\StandaloneReceiptProjection($this->db))->withBalances([$receiptRow], $clinic)[0]['standalone_receipt'];
        self::assertSame('100.00', $projected['allocated_base']);
        self::assertSame('100.00', $projected['available_base']);
        $model = new \App\Models\FinanceModel($this->db);
        self::assertTrue($model->hasInvoiceCorrections($clinic));
        $unrelated = $this->record(85);
        self::assertFalse($model->hasInvoiceCorrections($clinic, [$unrelated]));
        self::assertTrue($model->hasInvoiceCorrections($clinic, [$invoice]));
        $rows = $model->withInvoiceCorrectionBalances([['id'=>$unrelated],['id'=>$invoice]],$clinic);
        self::assertArrayNotHasKey('correction_position',$rows[0]);
        self::assertSame('400.00',$rows[1]['balance_due']);

        // Detail page stays readable with history + writesDisabled banner.
        $html = $this->get("/finance/$receipt")->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.writesDisabled'), $html);
        self::assertStringContainsString(lang('ReceiptLink.applied'), $html);

        // Post a later ₪75 receipt through the NORMAL web creation workflow while receiptLinksEnabled=false.
        $countBeforeNormal = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'transaction_type'=>'payment'])->countAllResults();
        $this->recordWebPayment($clinic, $today);
        self::assertSame($countBeforeNormal + 1, $this->db->table('finances')->where(['clinic_id'=>$clinic, 'transaction_type'=>'payment'])->countAllResults());
        $laterNormal = $this->db->table('finances')->where(['clinic_id'=>$clinic, 'transaction_type'=>'payment'])->orderBy('id', 'DESC')->limit(1)->get()->getRowArray();
        self::assertSame('75.00', $laterNormal['total_amount']);
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, (int)$laterNormal['id']));
        self::assertSame(27500, (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals']['net']);

        // Migration down() refuses to drop populated evidence, preserving rows, references, cash, debt and audit.
        require_once APPPATH.'Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php';
        $migration = new \App\Database\Migrations\LinkStandaloneReceipts();
        try {
            $migration->down();
            self::fail('LinkStandaloneReceipts::down() must refuse to drop evidence.');
        } catch (\LogicException) {
            self::assertTrue($this->db->tableExists(\App\Services\ReceiptAllocation::TABLE));
            self::assertSame($linksBefore, $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where('clinic_id', $clinic)->orderBy('id')->get()->getResultArray());
            self::assertSame($auditBefore, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$receipt, 'action'=>'receipt_apply'])->countAllResults());
            self::assertSame(27500, (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals']['net']);
            self::assertSame(40000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice)['outstanding_cents']);
            self::assertSame('100.00', (new \App\Services\StandaloneReceiptProjection($this->db))->withBalances([$receiptRow], $clinic)[0]['standalone_receipt']['available_base']);
        }

        // Re-enable writes and prove recovery continues cleanly from the remaining 100.00 without double cash.
        $this->setReceiptLinksEnabled(true);
        self::assertTrue($service->inspect($clinic, $receiptRow, $today)['eligible']);
        [$recoveryPreview] = $this->previewAndConfirm($service, $receipt, $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'100.00']));
        self::assertSame('0.00', $recoveryPreview['available']);
        self::assertSame(30000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice)['outstanding_cents']);
        self::assertSame(27500, (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals']['net']);
        self::assertNotNull($posted['id']);
    }

    public function testR6ThreeIndependentInvoicesOverHundredAndStaleSelection(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $reader = new \App\Services\FinanceStatementReadService($this->db);
        $pos = fn(int $id) => (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $id)['outstanding_cents'];

        // Older outstanding invoice lands on page 2; two newer invoices land on page 1; 122 fillers make 125 (>100).
        $olderInv = $this->record(100, false, $this->shiftDay($today, -60));
        for ($i = 0; $i < 122; $i++) {
            $this->record(1, false, $this->shiftDay($today, -15));
        }
        $midInv = $this->record(150, false, $this->shiftDay($today, -5));
        $newInv = $this->record(200, false, $today);

        $page1 = $reader->openInvoices($clinic, $this->patient, 'ILS', 1);
        $page2 = $reader->openInvoices($clinic, $this->patient, 'ILS', 2);
        self::assertSame(125, $page1['count']);
        self::assertSame(2, $page1['pages']);
        self::assertCount(100, $page1['rows']);
        self::assertCount(25, $page2['rows']);
        self::assertContains($newInv, array_column($page1['rows'], 'id'));
        self::assertContains($midInv, array_column($page1['rows'], 'id'));
        self::assertContains($olderInv, array_column($page2['rows'], 'id'));

        // Allocate across three independent invoices spanning different pages via the REAL web selection & confirmation flow.
        $receipt = $this->record(450, true, $today);
        $p2Html = $this->get("/finance/$receipt?correct=1&page=2")->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.previous'), $p2Html);
        self::assertStringContainsString('value="'.$newInv.'"', $p2Html);
        $p1Html = $this->get("/finance/$receipt?correct=1&page=1")->response()->getBody();
        self::assertStringContainsString('value="'.$olderInv.'"', $p1Html);

        $this->confirmLinkOverWeb($receipt, $this->linkRequest('apply', ['target'=>(string)$olderInv, 'amount'=>'100.00']), '350.00', '0.00');
        self::assertSame('350.00', (new \App\Services\StandaloneReceiptProjection($this->db))->withBalances([['id'=>$receipt,'clinic_id'=>$clinic,'patient_id'=>$this->patient,'transaction_type'=>'payment','total_amount'=>'450.00','currency'=>'ILS']], $clinic)[0]['standalone_receipt']['available_base']);

        $this->confirmLinkOverWeb($receipt, $this->linkRequest('apply', ['target'=>(string)$midInv, 'amount'=>'150.00']), '200.00', '0.00');
        self::assertSame('200.00', (new \App\Services\StandaloneReceiptProjection($this->db))->withBalances([['id'=>$receipt,'clinic_id'=>$clinic,'patient_id'=>$this->patient,'transaction_type'=>'payment','total_amount'=>'450.00','currency'=>'ILS']], $clinic)[0]['standalone_receipt']['available_base']);

        $this->confirmLinkOverWeb($receipt, $this->linkRequest('apply', ['target'=>(string)$newInv, 'amount'=>'200.00']), '0.00', '0.00');
        self::assertSame('0.00', (new \App\Services\StandaloneReceiptProjection($this->db))->withBalances([['id'=>$receipt,'clinic_id'=>$clinic,'patient_id'=>$this->patient,'transaction_type'=>'payment','total_amount'=>'450.00','currency'=>'ILS']], $clinic)[0]['standalone_receipt']['available_base']);

        self::assertSame([0, 0, 0], [$pos($olderInv), $pos($midInv), $pos($newInv)]);
        $afterOpen = $reader->openInvoices($clinic, $this->patient, 'ILS', 1);
        self::assertSame(122, $afterOpen['count']);
        self::assertSame('122.00', $afterOpen['total']);
        self::assertSame(45000, (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals']['net']);

        // 200 due and 250 offered: refuse excess before saving; explicit 200 apply leaves 50 eligible advance.
        $inv200 = $this->record(200, false, $today);
        $paid250 = $this->record(250, true, $today);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $paid250, $this->linkRequest('apply', ['target'=>(string)$inv200, 'amount'=>'250.00'])),
            'RECEIPT_DUE_EXCEEDED'
        );
        [$excessPreview] = $this->previewAndConfirm($service, $paid250, $this->linkRequest('apply', ['target'=>(string)$inv200, 'amount'=>'200.00']));
        self::assertSame('50.00', $excessPreview['available']);

        // Stale selected balance: preview 100 due, another payment settles 40, confirmation MUST fail leaving receipt/history/cash untouched.
        $staleInv = $this->record(100, false, $today);
        $staleReceipt = $this->record(100, true, $today);
        $staleInput = $this->linkRequest('apply', ['target'=>(string)$staleInv, 'amount'=>'100.00']);
        $stalePreview = $service->execute($clinic, $actor, $staleReceipt, $staleInput);
        $this->db->table('finance_payments')->insert([
            'clinic_id'=>$clinic, 'finance_id'=>$staleInv, 'amount'=>'40.00', 'currency'=>'ILS',
            'amount_original'=>'40.00', 'exchange_rate'=>'1', 'type'=>'payment',
            'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today,
            'created_by'=>$actor, 'created_at'=>date('Y-m-d H:i:s'),
        ]);
        $this->db->table('finances')->where(['clinic_id'=>$clinic, 'id'=>$staleInv])->update(['amount_paid'=>'40.00', 'balance_due'=>'60.00', 'payment_status'=>'partial']);
        $cashBeforeStale = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals'];
        $this->rejectCode(fn() => $service->execute($clinic, $actor, $staleReceipt, $staleInput, $stalePreview['current']), 'SETTLEMENT_STALE');
        self::assertSame(6000, $pos($staleInv));
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $staleReceipt));
        self::assertSame(0, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$staleReceipt, 'action'=>'receipt_apply'])->countAllResults());
        self::assertSame($cashBeforeStale, (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals']);
    }

    private function creditInput(int $invoice, array $amounts): array
    {
        $splits = [];
        foreach ($amounts as $receipt=>$amount) $splits[] = ['receipt'=>$receipt, 'amount'=>(string)$amount];
        return $this->linkRequest('account_apply', compact('invoice', 'splits') + ['unit'=>'ILS']);
    }

    public function testInvoiceCheckoutAppliesReviewedCreditOnceWithoutPostingCash(): void
    {
        $this->ensureLinkSchema();
        $config = config('FinanceCheckout');
        $previous = $config->enabled;
        $config->enabled = true;
        try {
            $a = $this->record(60, true);
            $b = $this->record(80, true);
            $rows = fn($table) => $this->db->table($table)->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
            $snapshot = fn() => array_map($rows, ['finances','finance_payments','finance_receipt_links','finance_checkout_requests','clinical_charge_lines']);
            $cash = fn() => (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($this->clinic,$this->day())['day']['totals']['net'];
            foreach (['70.00'=>'30.00', '40.00'=>'0.00'] as $used=>$due) {
                $full = $due === '0.00';
                $this->db->table('clinical_charge_lines')->insert([
                    'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'procedure_name'=>'Synthetic treatment',
                    'unit_price'=>$full ? 40 : 100, 'gross_amount'=>$full ? 40 : 100, 'net_production_amount'=>$full ? 40 : 100,
                    'currency'=>'ILS', 'charge_date'=>$this->day(), 'status'=>'completed',
                ]);
                $offers = $this->withSession()->get('/finance/checkout-credit/'.$this->patient);
                $offers->assertStatus(200);
                $sources = array_column(json_decode($offers->getJSON(), true, flags:JSON_THROW_ON_ERROR)['rows'], 'revision', 'id');
                $credit = ['unit'=>'ILS', 'total'=>$full ? '40.00' : '100.00', 'used'=>$used, 'confirm'=>'1', 'rows'=>[
                    $a=>['amount'=>'20.00','revision'=>$sources[$a]],
                    $b=>['amount'=>$full ? '20.00' : '50.00','revision'=>$sources[$b]],
                ]];
                $before = $snapshot();
                $terms = ['patient_id'=>(string)$this->patient, 'transaction_type'=>'invoice', 'currency'=>'ILS', 'exchange_rate'=>'1',
                    'clinical_charge_line_ids'=>[(string)end($before[4])['id']], 'service_type'=>'treatment', 'payment_method'=>'cash',
                    'transaction_date'=>$this->day(), 'initial_credit'=>$credit, 'checkout_request_key'=>bin2hex(random_bytes(24))];
                foreach (['confirm'=>'0', 'total'=>'41.00', 'used'=>'41.00', 'unit'=>'USD',
                    'rows'=>[$a=>['revision'=>str_repeat('0',64)] + $credit['rows'][$a]] + $credit['rows']] as $key=>$value) {
                    $this->postFinance('/finance/store', ['initial_credit'=>[$key=>$value] + $credit] + $terms)->assertRedirect();
                    self::assertSame($before, $snapshot());
                }
                $this->setReceiptLinksEnabled(false);
                $this->postFinance('/finance/store', $terms)->assertStatus(403);
                $this->setReceiptLinksEnabled(true);
                $config->enabled = false;
                $this->postFinance('/finance/store', $terms)->assertStatus(403);
                $config->enabled = true;
                $this->postFinance('/finance/store', ['initial_receipt'=>'1','initial_payment_amount'=>'10.00'] + $terms)->assertRedirect();
                self::assertSame($before, $snapshot());
                $this->postFinance('/finance/store', $terms)->assertRedirect();
                $saved = $snapshot();
                self::assertCount(count($before[0])+1, $saved[0]);
                $invoice = end($saved[0]);
                self::assertSame([$full ? 'paid' : 'partial', '0.00', $due], [$invoice['payment_status'],$invoice['amount_paid'],$invoice['balance_due']]);
                self::assertSame($invoice['id'], end($saved[4])['finance_id']);
                self::assertSame([], $saved[1]);
                self::assertCount(count($before[2])+2, $saved[2]);
                self::assertNull(end($saved[3])['payment_id']);
                self::assertSame(14000, $cash());
                $this->postFinance('/finance/store', $terms)->assertRedirect();
                self::assertSame(lang('ReceiptLink.creditReplayed'), session()->getFlashdata('success'));
                $terms['initial_credit']['rows'][$a]['amount'] = '19.99';
                $this->postFinance('/finance/store', $terms)->assertRedirect();
                self::assertSame($saved, $snapshot());
            }
        } finally {
            $config->enabled = $previous;
            foreach (['finance_checkout_requests','clinical_charge_lines'] as $table) {
                if ($this->db->tableExists($table)) $this->db->table($table)->where('clinic_id',$this->clinic)->delete();
            }
        }
    }

    public function testTargetedCreditUsesOldestReceiptsAndNeverPostsTheSuggestion(): void
    {
        $this->ensureLinkSchema();
        $first = $this->record(200);
        for ($i = 1; $i < \App\Services\FinanceStatementReadService::PAGE_SIZE; ++$i) $this->record(200);
        $invoice = $this->record(100);
        $a = $this->record(40, true);
        $path = "/patient/{$this->patient}/credit";
        $target = $path.'?invoice='.$invoice;
        $partial = $this->withSession()->get($target)->getBody();
        self::assertStringContainsString('value="'.$invoice.'" selected', $partial);
        self::assertStringContainsString('60.00 ILS', $partial);
        $b = $this->record(90, true);
        $full = $this->withSession()->get($target)->getBody();
        self::assertStringContainsString('130.00 ILS', $full);
        self::assertStringContainsString('30.00 ILS', $full);
        self::assertStringContainsString('name="amounts['.$a.']" value="40.00"', $full);
        self::assertStringContainsString('name="amounts['.$b.']" value="60.00"', $full);
        self::assertSame(1, preg_match('/name="key" value="([a-f0-9]{32})"/', $full, $key));
        $fields = ['key'=>$key[1], 'invoice'=>(string)$invoice, 'reason'=>lang('ReceiptLink.creditReason'),
            'note'=>'', 'amounts'=>[$a=>'10.00',$b=>'90.00'], 'confirm'=>'1'];
        $edited = $this->postFinance($path, $fields)->getBody();
        self::assertStringContainsString('name="amounts['.$a.']" value="10.00"', $edited);
        self::assertStringContainsString('value="'.$invoice.'" selected', $edited);
        $this->withSession()->get($path.'?invoice='.$a)->assertRedirect();
        foreach ([$a,$b,$first,$invoice] as $id) {
            self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $this->clinic, $id));
        }
        $record = $this->withSession()->get('/finance/'.$invoice)->getBody();
        self::assertStringContainsString('/credit?invoice='.$invoice, $record);
        self::assertStringContainsString(lang('ReceiptLink.receiveNewPayment'), $record);
    }

    public function testPatientCreditReviewRequiresConfirmationOfEditedAmounts(): void
    {
        $this->ensureLinkSchema();
        $invoice = $this->record(8600);
        $a = $this->record(800, true);
        $b = $this->record(500, true);
        $c = $this->record(390, true);
        $path = "/patient/{$this->patient}/credit";
        $return = "patient/{$this->patient}?tab=finances&ledger_sort=0&ledger_dir=asc&ledger_page=2";
        $key = static function (string $html): string {
            self::assertMatchesRegularExpression('/data-credit-preview>/', $html);
            self::assertSame(1, preg_match('/name="key" value="([a-f0-9]{32})"/', $html, $matches));
            return $matches[1];
        };
        $due = fn() => (new \App\Services\InvoiceCorrectionService($this->db))->position($this->clinic, $invoice)['outstanding_cents'];
        foreach (['ar', 'en'] as $locale) {
            $this->login($locale);
            $ledger = $this->withSession()->get('/patient/'.$this->patient.'?tab=finances')->response()->getBody();
            self::assertStringContainsString('class="button primary" data-ledger-action="credit"', $ledger);
            self::assertStringContainsString('class="button secondary" data-ledger-action="collect"', $ledger);
            self::assertStringContainsString(lang('ReceiptLink.receiveNewPayment'), $ledger);
            self::assertStringContainsString(lang('ReceiptLink.separatePayment'), $ledger);
            $back = "patient/{$this->patient}?tab=finances";
            foreach ([
                'credit'=>site_url(ltrim($path, '/')).'?'.http_build_query(['invoice'=>$invoice, 'return_to'=>$back]),
                'collect'=>workflow_context_url("finance/$invoice", $back).'#record-payment',
            ] as $action=>$expected) {
                self::assertSame(1, preg_match('/data-ledger-action="'.$action.'"[^>]*href="([^"]+)"/', $ledger, $link));
                self::assertSame(esc($expected, 'attr'), $link[1]);
                self::assertSame($expected, html_entity_decode($link[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            self::assertStringContainsString('data-app-drawer-open="patientPaymentDrawer"', $ledger);
            $html = $this->withSession()->get($path.'?return_to='.rawurlencode($return))->response()->getBody();
            $token = $key($html);
            self::assertStringContainsString(lang('ReceiptLink.applyCredit'), $html);
            self::assertStringContainsString('1,690.00 ILS', $html);
            self::assertStringContainsString('6,910.00 ILS', $html);
            self::assertSame(860000, $due());
        }
        $fields = ['invoice'=>(string)$invoice, 'amounts'=>[$a=>'800.00',$b=>'500.00',$c=>'390.00'],
            'reason'=>lang('ReceiptLink.creditReason'), 'note'=>'', 'confirm'=>'1', 'key'=>$token];
        $edited = $fields;
        $edited['amounts'][$a] = '799.99';
        $second = $this->postFinance($path, $edited);
        $second->assertOK();
        $edited['key'] = $key($second->getBody());
        self::assertNotSame($token, $edited['key']);
        self::assertSame(1, substr_count($second->response()->getBody(), lang('ReceiptLink.creditLeft')));
        self::assertStringContainsString('6,910.01 ILS', $second->getBody());
        self::assertStringContainsString('0.01 ILS', $second->getBody());
        self::assertStringContainsString('799.99', $second->getBody());
        self::assertSame(860000, $due());
        // Independent money cannot invalidate a preview limited to the selected receipts and invoice.
        $other = $this->record(500, true);
        $saved = $this->postFinance($path, $edited);
        $saved->assertRedirect();
        self::assertStringContainsString($return, $saved->getRedirectUrl());
        self::assertSame(691001, $due());
        $service = new \App\Services\ReceiptAllocation($this->db);
        self::assertSame([], $service::history($this->db, $this->clinic, $other));
        // Original acknowledgement lost. A later release and void must survive exact replay.
        $this->previewAndConfirm($service, $b, $this->linkRequest('release', ['from'=>$invoice,'amount'=>'500']));
        $this->previewAndConfirm($service, $b, $this->linkRequest('void'));
        $this->postFinance($path, $edited)->assertRedirect();
        $account = $this->withSession()->get('/patient/'.$this->patient.'?tab=finances')->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.creditReplayed'), $account);
        self::assertSame(741001, $due());
    }

    public function testCreditConfirmationKeepsEditableDraftAfterPeriodOrCurrencyRollback(): void
    {
        $this->ensureLinkSchema();
        if (!$this->db->tableExists('finance_periods')) self::markTestSkipped('Requires optional finance periods schema.');
        $invoice = $this->record(100);
        $receipt = $this->record(50, true);
        $path = "/patient/{$this->patient}/credit";
        $html = $this->withSession()->get($path)->getBody();
        self::assertSame(1, preg_match('/name="key" value="([a-f0-9]{32})"/', $html, $matches));
        $fields = ['invoice'=>(string)$invoice, 'amounts'=>[$receipt=>'50.00'], 'reason'=>lang('ReceiptLink.creditReason'),
            'note'=>'', 'confirm'=>'1', 'key'=>$matches[1]];
        $this->db->table('finance_periods')->insert(['clinic_id'=>$this->clinic, 'through_day'=>$this->day()]);
        $period = $this->db->insertID();
        try {
            $blocked = $this->postFinance($path, $fields)->getBody();
            self::assertStringContainsString(lang('ReceiptLink.creditPeriodClosed'), $blocked);
            self::assertStringContainsString('name="amounts['.$receipt.']" value="50.00"', $blocked);
            self::assertStringNotContainsString('name="confirm" value="1"', $blocked);
            self::assertStringNotContainsString('value="50.00" readonly', $blocked);
        } finally {
            $this->db->table('finance_periods')->where(['clinic_id'=>$this->clinic,'id'=>$period])->delete();
        }
        $preview = $this->postFinance($path, $fields)->getBody();
        self::assertSame(1, preg_match('/name="key" value="([a-f0-9]{32})"/', $preview, $matches));
        $fields['key'] = $matches[1];
        $this->setting('currency', 'USD');
        $blocked = $this->postFinance($path, $fields)->getBody();
        self::assertStringContainsString(lang('ReceiptLink.creditReviewRequired'), $blocked);
        self::assertStringNotContainsString('name="confirm" value="1"', $blocked);
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $this->clinic, $invoice));
    }

    public function testInterruptedCreditLookupPermitsOnlyExactRecovery(): void
    {
        $this->ensureLinkSchema();
        $invoice = $this->record(100);
        $receipt = $this->record(50, true);
        $path = "/patient/{$this->patient}/credit";
        $started = time();
        $html = $this->withSession()->get($path)->getBody();
        self::assertSame(1, preg_match('/name="key" value="([a-f0-9]{32})"/', $html, $matches));
        $rendered = time();
        $fields = ['invoice'=>(string)$invoice, 'amounts'=>[$receipt=>'50.00'], 'reason'=>lang('ReceiptLink.creditReason'),
            'note'=>'', 'confirm'=>'1', 'key'=>$matches[1]];
        $this->postFinance($path, $fields)->assertRedirect();
        $scope = "credit_{$this->clinic}_{$this->actor}_{$this->patient}_" . \App\Libraries\StudioContext::marker() . '_';
        $slot = $scope.$fields['key'];
        $issued = session()->getTempdata($slot)['expires'];
        self::assertGreaterThanOrEqual($started + 600, $issued);
        self::assertLessThanOrEqual($rendered + 600, $issued);
        // Simulate elapsed review time so even immediate retries would expose renewal.
        $deadline = $issued - 510;
        session()->set($slot, ['expires'=>$deadline] + session()->getTempdata($slot));
        // Lose the acknowledgement and interrupt the first attempt to look up the prior result.
        $interrupt = static function ($query) use ($fields) {
            if (str_contains((string)$query, $fields['key']) && str_contains((string)$query, 'FOR UPDATE')) {
                throw new \RuntimeException('Prior outcome unavailable');
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery', $interrupt);
        try {
            for ($attempt = 0; $attempt < 2; ++$attempt) {
                $retry = $this->postFinance($path, $fields)->response()->getBody();
                self::assertSame($deadline, session()->getTempdata($slot)['expires']);
            }
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $interrupt);
        }
        self::assertStringContainsString(lang('ReceiptLink.creditUncertain'), $retry);
        $changed = ['amounts'=>[$receipt=>'49.00']] + $fields;
        $denied = $this->postFinance($path, $changed)->getBody();
        self::assertStringContainsString('value="50.00" readonly', $denied);
        self::assertStringContainsString('name="key" value="'.$fields['key'].'"', $denied);
        $this->postFinance($path, $fields)->assertRedirect();
        self::assertSame('creditReplayed', session()->getFlashdata($scope.'message'));
        $held = session()->getTempdata($slot);
        unset($held['expires']);
        session()->set($slot, $held);
        $this->postFinance($path, $fields)->assertRedirect();
        self::assertSame('staleReview', session()->getFlashdata($scope.'message'));
        session()->set($slot, ['expires'=>time(), 'retry'=>true] + $held);
        $this->postFinance($path, $fields)->assertRedirect();
        self::assertSame('staleReview', session()->getFlashdata($scope.'message'));
        self::assertCount(1, \App\Services\ReceiptAllocation::history($this->db, $this->clinic, $invoice));
    }

    public function testCreditCannotCrossClinicDayOrActor(): void
    {
        $this->ensureLinkSchema();
        $this->setting('timezone', 'Pacific/Pago_Pago');
        $invoice = $this->record(100);
        $receipt = $this->record(50, true);
        $service = new \App\Services\ReceiptAllocation($this->db);
        $input = $this->creditInput($invoice, [$receipt=>50]);
        $apply = fn($actor, $revision=null) => $service->applyCredit($this->clinic, $actor, $this->patient, $input, $revision);
        $revision = $apply($this->actor)['current'];
        $this->rejectCode(fn() => $apply($this->providers[0], $revision), 'RECEIPT_UNAUTHORIZED');
        $before = $this->day();
        $this->setting('timezone', 'Pacific/Kiritimati');
        self::assertNotSame($before, $this->day());
        $this->reject(fn() => $apply($this->actor, $revision));
        self::assertSame([], $service::history($this->db, $this->clinic, $invoice));
    }

    public function testClassifiedCreditPostsTodayAfterOriginalDayClosed(): void
    {
        $this->ensureLinkSchema();
        if (!$this->db->tableExists('finance_periods')) self::markTestSkipped('Requires optional finance periods schema.');
        $this->grantReceiptExtension();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $past = $this->shiftDay($this->day(), -1);
        $receipt = $this->record(40, true, $past);
        $invoice = $this->record(100);
        $class = [$this->clinic, $this->actor, $receipt, 'patient_advance', 'Verified advance', bin2hex(random_bytes(16))];
        $class[] = $service->classify(...$class)['current'];
        $service->classify(...$class);
        $input = $this->creditInput($invoice, [$receipt=>40]);
        $apply = fn($revision = null) => $service->applyCredit($this->clinic, $this->actor, $this->patient, $input, $revision);
        $this->db->table('finance_periods')->insert(['clinic_id'=>$this->clinic, 'through_day'=>$past]);
        $period = $this->db->insertID();
        try {
            $preview = $apply();
            self::assertSame($past, $preview['sources'][$receipt]['original_receipt_date']);
            self::assertFalse($apply($preview['current'])['replayed']);
            self::assertSame([$this->day()], array_column($service::history($this->db, $this->clinic, $invoice), 'business_date'));
            self::assertSame(0, $this->db->table('finance_payments')->where('clinic_id',$this->clinic)->countAllResults());
        } finally {
            $this->db->table('finance_periods')->where(['clinic_id'=>$this->clinic,'id'=>$period])->delete();
        }
    }

    public function testApplyExistingCreditOnceWithIndependentReleaseAndVoid(): void
    {
        $this->ensureLinkSchema();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $invoice = $this->record(8600);
        $a = $this->record(800, true);
        $b = $this->record(500, true);
        $c = $this->record(390, true);
        $input = $this->creditInput($invoice, [$c=>390,$b=>500,$a=>800]);
        $apply = fn($data, $revision=null) => $service->applyCredit($this->clinic, $this->actor, $this->patient, $data, $revision);
        $due = fn() => (new \App\Services\InvoiceCorrectionService($this->db))->position($this->clinic, $invoice)['outstanding_cents'];
        $cash = fn() => (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($this->clinic,$this->day())['day']['totals']['net'];
        $preview = $apply($input);
        self::assertSame(['8600.00','6910.00'], [$preview['change']['before'], $preview['change']['after']]);
        self::assertSame([860000,169000], [$due(),$cash()]);
        $revision = $preview['current'];
        $changed = $input;
        $changed['splits'][0]['amount'] = '389.99';
        $this->rejectCode(fn() => $apply($changed, $revision), 'SETTLEMENT_STALE');
        self::assertFalse($apply($input, $revision)['replayed']);
        self::assertTrue($apply($input, $revision)['replayed']);
        $this->rejectCode(fn() => $apply($changed, $revision), 'SETTLEMENT_IDENTITY_CONFLICT');
        $links = $service::history($this->db, $this->clinic, $invoice);
        self::assertSame([$a,$b,$c], array_map('intval', array_column($links,'receipt_id')));
        self::assertSame([1,2,3], array_map('intval', array_column($links,'leg')));
        self::assertSame([691000,169000], [$due(),$cash()]);
        self::assertSame(0, $this->db->table('finance_payments')->where('clinic_id',$this->clinic)->countAllResults());
        self::assertSame(3, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'action'=>'receipt_apply'])->countAllResults());
        $this->previewAndConfirm($service, $b, $this->linkRequest('release', ['from'=>$invoice,'amount'=>'500']));
        $this->previewAndConfirm($service, $b, $this->linkRequest('void'));
        $this->setReceiptLinksEnabled(false);
        self::assertTrue($apply($input, $revision)['replayed']);
        self::assertSame([741000,119000], [$due(),$cash()]);
        $this->db->table($service::TABLE)->where(['clinic_id'=>$this->clinic, 'request_key'=>$input['key'], 'leg'=>2])
            ->update(['amount_base'=>'499.99']);
        $this->rejectCode(fn() => $apply($input, $revision), 'SETTLEMENT_IDENTITY_CONFLICT');
    }

    public function testCreditReviewRejectsMixedDuplicateStaleAndRevokedSelections(): void
    {
        $this->ensureLinkSchema();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $invoice = $this->record(100);
        $a = $this->record(80, true);
        $b = $this->record(60, true);
        $other = $this->record(50, true, null, ['patient_id'=>$this->createPatient('mixed')]);
        $foreign = $this->record(50, true, null, ['currency'=>'USD']);
        $apply = fn($data, $revision=null) => $service->applyCredit($this->clinic, $this->actor, $this->patient, $data, $revision);
        $terms = $this->creditInput($invoice, [$a=>40,$b=>30]);
        $duplicate = $terms;
        $duplicate['splits'][] = ['receipt'=>(string)$a,'amount'=>'1'];
        $this->rejectCode(fn() => $apply($duplicate), 'RECEIPT_INVALID_AMOUNT');
        $this->rejectCode(fn() => $apply($this->creditInput($invoice, [$a=>80,$b=>60])), 'RECEIPT_DUE_EXCEEDED');
        foreach ([$other, $foreign] as $source) {
            $this->reject(fn() => $apply($this->creditInput($invoice, [$a=>10,$source=>20])));
        }
        $revision = $apply($terms)['current'];
        $this->db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$invoice])->update(['description'=>'Changed invoice']);
        $this->rejectCode(fn() => $apply($terms, $revision), 'SETTLEMENT_STALE');
        $revision = $apply($terms)['current'];
        $this->db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$b])->update(['description'=>'Changed source']);
        $this->rejectCode(fn() => $apply($terms, $revision), 'SETTLEMENT_STALE');
        $revision = $apply($terms)['current'];
        $class = [$this->clinic, $this->actor, $b, 'patient_advance', 'Verified advance', bin2hex(random_bytes(16))];
        $class[] = $service->classify(...$class)['current'];
        $service->classify(...$class);
        $this->rejectCode(fn() => $apply($terms, $revision), 'SETTLEMENT_STALE');
        $revision = $apply($terms)['current'];
        $permission = $this->db->table('permissions')->where(['module'=>'finance','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$permission])->delete();
        $this->rejectCode(fn() => $apply($terms, $revision), 'RECEIPT_UNAUTHORIZED');
        self::assertSame([], $service::history($this->db, $this->clinic, $invoice));
    }

    public function testCreditRollsBackSecondLinkAuditAndPayoutFailures(): void
    {
        $this->ensureLinkSchema();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $invoice = $this->record(500);
        $a = $this->record(100, true);
        $b = $this->record(100, true);
        $input = $this->creditInput($invoice, [$a=>75,$b=>25]);
        $apply = fn($revision=null) => $service->applyCredit($this->clinic, $this->actor, $this->patient, $input, $revision);
        $points = ['INSERT INTO finance_receipt_links'=>2,'INSERT INTO activity_logs'=>2];
        if ((new \App\Services\ProviderEarnings($this->db))->enabled()) {
            $this->db->table('provider_payouts')->insert(['clinic_id'=>$this->clinic, 'finance_id'=>$invoice,
                'patient_id'=>$this->patient, 'provider_user_id'=>$this->providers[0], 'provider_type'=>'user',
                'split_mode'=>'percent', 'split_value'=>30, 'gross_amount'=>500, 'provider_share_amount'=>0,
                'clinic_share_amount'=>500, 'provider_paid_amount'=>0, 'provider_balance_due'=>0, 'status'=>'unpaid',
                'earning_basis'=>'collected', 'currency'=>'ILS', 'created_at'=>date('Y-m-d H:i:s')]);
            $points['UPDATE provider_payouts'] = 1;
        }
        $revision = $apply()['current'];
        foreach ($points as $statement=>$nth) {
            $seen = 0;
            $fail = static function ($query) use (&$seen, $statement, $nth) {
                if (stripos(str_replace(chr(96), '', (string)$query), $statement) !== false && ++$seen === $nth) {
                    throw new \RuntimeException('Synthetic batch failure');
                }
            };
            \CodeIgniter\Events\Events::on('DBQuery', $fail);
            try {
                $apply($revision);
                self::fail('Expected rollback at '.$statement);
            } catch (\App\Services\FinanceSettlementConflict $error) {
                self::assertSame('CREDIT_ROLLED_BACK', $error->reason);
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery', $fail);
            }
            self::assertSame($nth, $seen);
            self::assertSame([], $service::history($this->db, $this->clinic, $invoice));
            self::assertSame(0, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'action'=>'receipt_apply'])->countAllResults());
            self::assertSame($revision, $apply()['current']);
        }
        self::assertFalse($apply($revision)['replayed']);
    }

    public function testConcurrentAccountCreditHasOneCompleteWinner(): void
    {
        $this->ensureLinkSchema();
        require_once dirname(__DIR__).'/_support/ReceiptAllocationRace.php';
        $service = new \App\Services\ReceiptAllocation($this->db);
        $cash = fn() => (new \App\Services\FinanceCashReadService($this->db))
            ->dailyOwnerReceipts($this->clinic, $this->day())['day']['totals'];
        foreach ([true,false] as $same) {
            // Both requests fit even after one wins. A different key must fail on the stale review.
            $invoice = $this->record(500);
            $a = $this->record(150, true);
            $b = $this->record(150, true);
            $before = $cash();
            $due = fn() => (new \App\Services\InvoiceCorrectionService($this->db))->position($this->clinic, $invoice)['outstanding_cents'];
            self::assertSame(50000, $due());
            $prepare = function () use ($service, $invoice, $a, $b) {
                $input = $this->creditInput($invoice, [$a=>50,$b=>50]);
                return [$input, $service->applyCredit($this->clinic, $this->actor, $this->patient, $input)['current']];
            };
            $first = $prepare();
            $requests = [$first, $same ? $first : $prepare()];
            self::assertSame($same, $requests[0][0]['key'] === $requests[1][0]['key']);
            $results = \Tests\Support\ReceiptAllocationRace::race($this->db, $this->clinic, $this->actor, $a, $requests);
            $writers = array_keys(array_filter($results, static fn($row) => $row === ['replayed'=>false]));
            self::assertCount(1, $writers);
            $winner = $writers[0];
            self::assertSame($same ? ['replayed'=>true] : ['rejected'=>true, 'reason'=>'SETTLEMENT_STALE'], $results[1 - $winner]);
            $key = $requests[$winner][0]['key'];
            $links = $service::history($this->db, $this->clinic, $invoice);
            self::assertSame([$a,$b], array_map('intval', array_column($links, 'receipt_id')));
            self::assertSame([$key,$key], array_column($links, 'request_key'));
            self::assertSame(['50.00','50.00'], array_column($links, 'amount_base'));
            foreach ([$a,$b] as $source) {
                self::assertSame(10000, $service::funds(15000, $service::history($this->db, $this->clinic, $source))['free']);
                $audits = $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic, 'entity_type'=>'finance',
                    'entity_id'=>$source, 'action'=>'receipt_apply'])->get()->getResultArray();
                self::assertCount(1, $audits);
                self::assertSame($key, json_decode($audits[0]['metadata'], true, flags: JSON_THROW_ON_ERROR)['request_key']);
            }
            self::assertSame(40000, $due());
            self::assertSame($before, $cash());
        }
    }

    public function testR2CompetingRefundAndAllocationRace(): void
    {
        $this->ensureLinkSchema();
        require_once dirname(__DIR__).'/_support/ReceiptAllocationRace.php';
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);

        // Race A: competing apply 150 vs refund 100 on the same 200 receipt. Exactly one wins.
        $receipt = $this->record(200, true, $today);
        $invoice = $this->record(500, false, $today);
        $applyInput = $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'150.00']);
        $refundInput = $this->linkRequest('refund', ['amount'=>'100.00', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today]);
        $applyRev = $service->execute($clinic, $actor, $receipt, $applyInput)['current'];
        $refundRev = $service->execute($clinic, $actor, $receipt, $refundInput)['current'];
        $resultsA = \Tests\Support\ReceiptAllocationRace::race($this->db, $clinic, $actor, $receipt, [[$applyInput, $applyRev], [$refundInput, $refundRev]]);
        self::assertCount(1, array_filter($resultsA, static fn($r) => ($r['replayed'] ?? null) === false));
        self::assertCount(1, array_filter($resultsA, static fn($r) => ($r['rejected'] ?? null) === true));
        $historyA = \App\Services\ReceiptAllocation::history($this->db, $clinic, $receipt);
        self::assertCount(1, $historyA);
        self::assertSame([$historyA[0]['operation'] === 'apply' ? 'RECEIPT_REFUND_EXCEEDED' : 'RECEIPT_FUNDS_INSUFFICIENT'], array_column($resultsA, 'reason'));
        $totalsA = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals'];
        if ($historyA[0]['operation'] === 'apply') {
            self::assertSame(35000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice)['outstanding_cents']);
            self::assertSame(20000, $totalsA['net']);
        } else {
            self::assertSame(50000, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoice)['outstanding_cents']);
            self::assertSame(10000, $totalsA['net']);
        }

        // Race B: double-tap refund 50 with the SAME idempotency key. One writes, one replays, one refund/audit, exact cash delta.
        $receiptB = $this->record(200, true, $today);
        $cashBeforeB = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals'];
        $sameRefund = $this->linkRequest('refund', ['amount'=>'50.00', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>$today]);
        $sameRev = $service->execute($clinic, $actor, $receiptB, $sameRefund)['current'];
        $resultsB = \Tests\Support\ReceiptAllocationRace::race($this->db, $clinic, $actor, $receiptB, [[$sameRefund, $sameRev], [$sameRefund, $sameRev]]);
        $writersB = array_values(array_filter($resultsB, static fn($r) => ($r['replayed'] ?? null) === false));
        $replaysB = array_values(array_filter($resultsB, static fn($r) => ($r['replayed'] ?? null) === true));
        self::assertCount(1, $writersB);
        self::assertCount(1, $replaysB);
        self::assertSame($writersB[0]['id'], $replaysB[0]['id']);
        self::assertSame($writersB[0]['payment_id'], $replaysB[0]['payment_id']);
        self::assertSame(1, $this->db->table('finance_payments')->where(['clinic_id'=>$clinic, 'finance_id'=>$receiptB, 'type'=>'refund'])->countAllResults());
        self::assertSame(1, $this->db->table(\App\Services\ReceiptAllocation::TABLE)->where(['clinic_id'=>$clinic, 'receipt_id'=>$receiptB, 'operation'=>'refund'])->countAllResults());
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id'=>$clinic, 'entity_id'=>$receiptB, 'action'=>'refund'])->countAllResults());
        $cashAfterB = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($clinic, $today)['day']['totals'];
        self::assertSame($cashBeforeB['refunds'] + 5000, $cashAfterB['refunds']);
        self::assertSame($cashBeforeB['net'] - 5000, $cashAfterB['net']);

        // Race C: two competing releases of 125 from a 200-linked invoice. Exactly one succeeds.
        $receiptC = $this->record(200, true, $today);
        $invoiceC = $this->record(500, false, $today);
        $this->previewAndConfirm($service, $receiptC, $this->linkRequest('apply', ['target'=>(string)$invoiceC, 'amount'=>'200.00']));
        $rel1 = $this->linkRequest('release', ['from'=>(string)$invoiceC, 'amount'=>'125.00']);
        $rel2 = $this->linkRequest('release', ['from'=>(string)$invoiceC, 'amount'=>'125.00']);
        $rev1 = $service->execute($clinic, $actor, $receiptC, $rel1)['current'];
        $rev2 = $service->execute($clinic, $actor, $receiptC, $rel2)['current'];
        $resultsC = \Tests\Support\ReceiptAllocationRace::race($this->db, $clinic, $actor, $receiptC, [[$rel1, $rev1], [$rel2, $rev2]]);
        self::assertCount(1, array_filter($resultsC, static fn($r) => ($r['replayed'] ?? null) === false));
        self::assertCount(1, array_filter($resultsC, static fn($r) => ($r['rejected'] ?? null) === true));
        self::assertSame(['RECEIPT_LINKED_INSUFFICIENT'], array_column($resultsC, 'reason'));
        self::assertSame(42500, (new \App\Services\InvoiceCorrectionService($this->db))->position($clinic, $invoiceC)['outstanding_cents']);
    }

    public function testSplitApplyAndMoveNotesAppearOnBothInvoicesOnlyInStaffHistoryAndDisabledReplayWorks(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);

        $invA = $this->record(250, false, $today);
        $invB = $this->record(150, false, $today);
        $receipt = $this->record(150, true, $today);

        $splitInput = $this->linkRequest('apply', [
            'target' => (string) $invA,
            'amount' => '100.00',
            'second' => (string) $invB,
            'split' => '50.00',
            'reason' => 'Split across two visits',
            'note' => 'Staff-only split note',
        ]);
        [$splitPreview, $splitResult] = $this->previewAndConfirm($service, $receipt, $splitInput);
        $applyLog = $this->db->table('activity_logs')
            ->where(['clinic_id' => $clinic, 'entity_id' => $receipt, 'action' => 'receipt_apply'])
            ->get()->getRowArray();
        $applyMeta = json_decode((string) $applyLog['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $applyMeta['link_ids'] ?? []);
        self::assertSame($splitResult['id'], $applyMeta['link_id']);
        self::assertContains($splitResult['id'], $applyMeta['link_ids']);

        $moveInput = $this->linkRequest('move', [
            'from' => (string) $invA,
            'target' => (string) $invB,
            'amount' => '25.00',
            'reason' => 'Rebalance visits',
            'note' => 'Staff-only move note',
        ]);
        [, $moveResult] = $this->previewAndConfirm($service, $receipt, $moveInput);
        $moveLog = $this->db->table('activity_logs')
            ->where(['clinic_id' => $clinic, 'entity_id' => $receipt, 'action' => 'receipt_move'])
            ->get()->getRowArray();
        $moveMeta = json_decode((string) $moveLog['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $moveMeta['link_ids'] ?? []);
        self::assertSame($moveResult['id'], $moveMeta['link_id']);

        foreach ([$invA, $invB] as $invId) {
            $staffNotes = array_column(\App\Services\ReceiptAllocation::displayHistory($this->db, $clinic, $invId), 'note');
            self::assertContains('Staff-only split note', $staffNotes);
            self::assertContains('Staff-only move note', $staffNotes);
            $printed = \App\Services\ReceiptAllocation::printHistory($this->db, $clinic, $invId);
            foreach ($printed as $row) {
                self::assertArrayNotHasKey('note', $row);
                self::assertArrayNotHasKey('reason', $row);
            }
            $printHtml = $this->get("/finance/$invId/invoice")->response()->getBody();
            self::assertStringNotContainsString('Staff-only split note', $printHtml);
            self::assertStringNotContainsString('Staff-only move note', $printHtml);
        }

        // Preserve exact replay when receiptLinksEnabled is turned off.
        $this->setReceiptLinksEnabled(false);
        $replayed = $service->execute($clinic, $actor, $receipt, $splitInput, $splitPreview['current']);
        self::assertTrue($replayed['replayed']);
        self::assertSame($splitResult['id'], $replayed['id']);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $receipt, $this->linkRequest('release', ['from' => (string) $invA, 'amount' => '10.00'])),
            'RECEIPT_LINKS_DISABLED'
        );
    }

    public function testFlashErrorPreservedWhenDraftMessageIsNull(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $receipt = $this->record(100, true);
        $scope = "receipt_review_{$clinic}_{$actor}_{$receipt}_" . \App\Libraries\StudioContext::marker() . '_';
        $draftRef = bin2hex(random_bytes(16));
        session()->setTempdata($scope . 'draft_' . $draftRef, [
            'draft' => ['operation' => 'apply', 'amount' => '10.00'],
            'page' => 1,
            'message' => null,
        ], 600);
        session()->setFlashdata($scope . 'message', 'schemaRequired');

        $html = $this->withSession()->get("/finance/$receipt?correct=1&draft=$draftRef")->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.schemaRequired'), $html);
    }

    public function testR12PayoutLinkedDestinationsAcrossPagesAndPayoutAfterPreview(): void
    {
        $this->ensureLinkSchema();
        $clinic = $this->clinic;
        $actor = $this->actor;
        $today = $this->day();
        $service = new \App\Services\ReceiptAllocation($this->db);
        $reader = new \App\Services\FinanceStatementReadService($this->db);

        // Older payout-linked invoice on page 2, newer eligible and payout-linked invoices on page 1 (103 > 100).
        $oldPayoutInv = $this->record(100, false, $this->shiftDay($today, -60));
        for ($i = 0; $i < 100; $i++) {
            $this->record(10, false, $this->shiftDay($today, -15));
        }
        $page1PayoutInv = $this->record(120, false, $this->shiftDay($today, -2));
        $page1EligibleInv = $this->record(150, false, $today);

        foreach ([$oldPayoutInv, $page1PayoutInv] as $invId) {
            $this->db->table('provider_payouts')->insert([
                'clinic_id' => $clinic, 'finance_id' => $invId, 'patient_id' => $this->patient,
                'provider_user_id' => $this->providers[0], 'provider_type' => 'user', 'split_value' => 40,
                'gross_amount' => 100, 'provider_share_amount' => 40, 'clinic_share_amount' => 60,
                'provider_paid_amount' => 0, 'provider_balance_due' => 40, 'status' => 'pending', 'currency' => 'ILS',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $page1 = $service->annotateChoices($clinic, $this->patient, 'ILS', $today, $reader->openInvoices($clinic, $this->patient, 'ILS', 1));
        $page2 = $service->annotateChoices($clinic, $this->patient, 'ILS', $today, $reader->openInvoices($clinic, $this->patient, 'ILS', 2));
        self::assertSame(103, $page1['count'], 'Valid debt remains visible across pages.');
        self::assertSame(2, $page1['pages']);

        $p1ById = array_column($page1['rows'], null, 'id');
        $p2ById = array_column($page2['rows'], null, 'id');
        self::assertTrue($p1ById[$page1EligibleInv]['eligible']);
        self::assertFalse($p1ById[$page1PayoutInv]['eligible']);
        self::assertSame('destHasProviderPayout', $p1ById[$page1PayoutInv]['ineligible_reason']);
        self::assertFalse($p2ById[$oldPayoutInv]['eligible']);
        self::assertSame('destHasProviderPayout', $p2ById[$oldPayoutInv]['ineligible_reason']);

        // Writer still rejects payout-linked invoice even if submitted directly.
        $receipt = $this->record(150, true, $today);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $receipt, $this->linkRequest('apply', ['target' => (string) $page1PayoutInv, 'amount' => '120.00'])),
            'RECEIPT_RESTRICTED'
        );

        // Payout created AFTER preview must still fail under the write lock on confirmation.
        $applyInput = $this->linkRequest('apply', ['target' => (string) $page1EligibleInv, 'amount' => '150.00']);
        $preview = $service->execute($clinic, $actor, $receipt, $applyInput);
        $this->db->table('provider_payouts')->insert([
            'clinic_id' => $clinic, 'finance_id' => $page1EligibleInv, 'patient_id' => $this->patient,
            'provider_user_id' => $this->providers[0], 'provider_type' => 'user', 'split_value' => 40,
            'gross_amount' => 150, 'provider_share_amount' => 60, 'clinic_share_amount' => 90,
            'provider_paid_amount' => 0, 'provider_balance_due' => 60, 'status' => 'pending', 'currency' => 'ILS',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->rejectCode(
            fn() => $service->execute($clinic, $actor, $receipt, $applyInput, $preview['current']),
            'SETTLEMENT_STALE'
        );
        self::assertSame([], \App\Services\ReceiptAllocation::history($this->db, $clinic, $receipt));
    }

    private function rejectCode(callable $write, string $expectedCode): void
    {
        try {
            $write();
            self::fail("Expected FinanceSettlementConflict($expectedCode)");
        } catch (\App\Services\FinanceSettlementConflict $e) {
            self::assertSame(0, $this->db->transDepth);
            self::assertSame($expectedCode, $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        // The disposable target guard can skip before the parent fixture exists.
        if (!isset($this->db)) return;
        \App\Libraries\ApiRuntimeContext::clear();
        if ($this->originalReceiptLinksEnabled !== null) {
            config('FinanceCheckout')->receiptLinksEnabled = $this->originalReceiptLinksEnabled;
            $this->originalReceiptLinksEnabled = null;
        }
        if (isset($this->clinic)) {
            foreach (['finance_receipt_links','finance_payments','provider_payout_payments','provider_payouts','finances','examination_note_addenda','examination_note_signatures','examinations'] as $table) {
                if ($this->db->tableExists($table)) $this->db->table($table)->where('clinic_id',$this->clinic)->delete();
            }
        }
        parent::tearDown();
    }

    private function prepareCorrections(): void
    {
        $this->ensureLinkSchema();
        if (!$this->db->tableExists('invoice_corrections')) {
            require_once APPPATH.'Database/Migrations/2026-10-21-190000_CreateInvoiceCorrectionLedger.php';
            (new \App\Database\Migrations\CreateInvoiceCorrectionLedger())->up();
            $this->db->resetDataCache();
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([0])]
    #[\PHPUnit\Framework\Attributes\TestWith([20])]
    public function testIssuedLinePriceFollowsSignedHistoryAndPreservesCare(int $discount): void
    {
        $this->prepareCorrections();
        $invoice = $this->record(1000, false, null, [
            'amount'=>1000+$discount, 'amount_original'=>1000+$discount, 'discount_amount'=>$discount,
        ]);
        $path = "/finance/$invoice/corrections";
        $lines = $this->db->table('clinical_charge_lines');
        foreach (['Exam'=>400+$discount,'Filling'=>600] as $name=>$price) {
            $lines->insert([
                'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'procedure_name'=>$name,
                'unit_price'=>$price, 'gross_amount'=>$price, 'net_production_amount'=>$price,
                'currency'=>'ILS', 'charge_date'=>$this->day(), 'status'=>'invoiced', 'finance_id'=>$invoice,
            ]);
        }
        $id = (int)$this->db->insertID();
        $care = fn()=>$lines->where('finance_id',$invoice)->orderBy('id')->get()->getResultArray();
        $before = $care();
        $original = config('InvoiceCorrections');
        $fixture = clone $original;
        $fixture->enabled = true;
        \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $fixture);
        try {
            $service = new \App\Services\InvoiceCorrectionService($this->db);
            foreach ([['1000.00','600.00','550.25','49.75','950.25',''],['950.25','550.25','700.00','149.75','1100.00','1']] as [$total,$from,$to,$delta,$expected,$increase]) {
                $this->withSession()->get($path)->assertSee("Filling · $from ILS");
                $input = ['reason'=>'Revised price','idempotency_key'=>bin2hex(random_bytes(16)), 'price_line'=>"$id:$from"];
                $request = $input + ['new_total'=>$to,'reviewed_total'=>$total];
                $this->postFinance("$path/preview", ['price_line'=>"$id:0.01"] + $request)->assertRedirect();
                $preview = $this->postFinance("$path/preview", $request);
                $preview->assertOK();
                $preview->assertSee("$from → $to ILS");
                $preview->assertSee("$expected ILS");
                self::assertSame(1, preg_match('/name="source_hash" value="([a-f0-9]{64})"/', $preview->response()->getBody(), $match));
                $issue = $input + ['increase'=>$increase,'confirm'=>'1','source_hash'=>$match[1],'amount_original'=>$delta];
                $this->postFinance("$path/issue", ['price_line'=>''] + $issue)->assertRedirect();
                self::assertSame($total, $service->position($this->clinic, $invoice)['corrected_charge']);
                $this->postFinance("$path/issue",$issue)->assertRedirect();
                $this->postFinance("$path/issue",$issue)->assertRedirect();
                self::assertSame($expected,$service->position($this->clinic,$invoice)['corrected_charge']);
                $this->postFinance("$path/preview",$request)->assertRedirect();
            }
            self::assertSame($before,$care());
            foreach (["/finance/$invoice","/finance/$invoice/invoice"] as $url) {
                $document = $this->withSession()->get($url);
                $document->assertOK();
                $document->assertSee(lang('Finance.originalTreatmentPrices'));
                $document->assertSee('1,100.00 ILS');
            }
            $position = $service->position($this->clinic,$invoice);
            $repeated = $before;
            $repeated[0]['procedure_name'] = 'Filling';
            $options = \App\Services\InvoiceLinePrices::current($position,$repeated,'ILS');
            self::assertCount(2,array_unique(array_column($options,'name')));
            self::assertSame('700.00',$options["$id:700.00"]['price']);
            $position['corrections'][0]['snapshot_json'] = '{"line_price":{"id":[]}}';
            self::assertSame([],\App\Services\InvoiceLinePrices::current($position,$before,'ILS'));
            $posted = $this->db->table('invoice_correction_lines')->where(['clinic_id'=>$this->clinic,'clinical_charge_line_id'=>$id])->orderBy('id')->get()->getResultArray();
            self::assertSame(['49.75','-149.75'],array_column($posted,'amount_base'));
        } finally {
            \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $original);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testIssuedIncreaseCanBeCollectedAndReversedWithoutChangingOriginal(bool $linked): void
    {
        $this->prepareCorrections();
        $invoice = $this->record(1000, false, null, $linked ? [] : ['amount_paid'=>1000,'balance_due'=>0,'payment_status'=>'paid']);
        if ($linked) {
            $source = $this->record(1000, true);
            $links = new \App\Services\ReceiptAllocation($this->db);
            $this->previewAndConfirm($links, $source, $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>'1000']));
        } else {
            $this->db->table('finance_payments')->insert([
                'clinic_id'=>$this->clinic,'finance_id'=>$invoice,'amount'=>1000,'currency'=>'ILS','amount_original'=>1000,
                'exchange_rate'=>1,'type'=>'payment','payment_method'=>'cash','liquidity_account'=>'safe_cash',
                'payment_date'=>$this->day(),'created_by'=>$this->actor,'created_at'=>date('Y-m-d H:i:s'),
            ]);
        }
        $original = config('InvoiceCorrections');
        $fixture = clone $original;
        $fixture->enabled = true;
        \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $fixture);
        try {
            $path = "/finance/$invoice/corrections";
            $service = new \App\Services\InvoiceCorrectionService($this->db);
            $read = new \App\Services\InvoiceCorrectionReadService($this->db);
            $change = function (string $from, string $to, bool $increase) use ($path, $invoice, $service, $read) {
                $input = ['reason'=>'Synthetic price correction','idempotency_key'=>bin2hex(random_bytes(16))];
                $preview = $this->postFinance("$path/preview", $input + ['reviewed_total'=>$from,'new_total'=>$to]);
                $preview->assertOK();
                $html = $preview->response()->getBody();
                self::assertSame(1, preg_match('/name="source_hash" value="([a-f0-9]{64})"/', $html, $match));
                self::assertSame($increase, str_contains($html, 'name="increase" value="1"'));
                $post = $input + ['confirm'=>'1','source_hash'=>$match[1],'amount_original'=>'200.00'];
                $this->postFinance("$path/issue", $post + ['increase'=>$increase ? '' : '1'])->assertRedirect();
                self::assertSame($from, $service->position($this->clinic, $invoice)['corrected_charge']);
                if ($increase) $post['increase'] = '1';
                for ($i=0; $i<2; ++$i) $this->postFinance("$path/issue", $post)->assertRedirect();
                $saved = $service->position($this->clinic, $invoice);
                self::assertSame('1000.00', $saved['original']['total_amount']);
                self::assertSame($to, $saved['corrected_charge']);
                $projection = $read->positions($this->clinic, [$invoice])[$invoice];
                foreach (['corrected_charge','outstanding','patient_credit'] as $key) self::assertSame($saved[$key], $projection[$key]);
                $stats = (new \App\Models\FinanceModel($this->db))->getFinanceStatsByClinic($this->clinic);
                self::assertSame($to, number_format($stats['net_invoice_total'],2,'.',''));
                $report = (new \App\Services\FinanceObligationReadService($this->db))
                    ->summary($this->clinic, $this->day(), true, $this->day());
                self::assertSame((float)$to, $report['billed']);
                return $saved;
            };
            $raised = $change('1000.00','1200.00',true);
            $audit = $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic, 'entity_type'=>'finance',
                'action'=>'invoice_correction_issued','entity_id'=>$invoice])->get()->getRowArray();
            $details = \App\Libraries\ActivityPresentation::present($audit,false,true)['details'];
            self::assertSame('1000.00 ILS', $details[lang('ActivityLog.before')]);
            self::assertSame('1200.00 ILS', $details[lang('ActivityLog.after')]);
            self::assertSame('200.00',$raised['outstanding']);
            $this->withSession()->get("/patient/{$this->patient}?tab=finances")->assertSee('1,200.00 ILS');
            $this->withSession()->get("/finance/$invoice/invoice")->assertSee('1,200.00 ILS');
            $document = $raised['corrections'][0];
            $page = $this->withSession()->get('/finance/corrections/'.$document['id']);
            $page->assertSee(lang('InvoiceCorrections.increase'));
            self::assertStringNotContainsString('id="ic-apply-amount"', $page->response()->getBody());
            $line = $this->db->table('invoice_correction_lines')->where(['clinic_id'=>$this->clinic,
                'correction_id'=>$document['id']])->get()->getRowArray();
            self::assertSame('-200.00',$line['amount_base']);
            $trail = (new \App\Services\MoneyTrailService($this->db))->forPatient($this->clinic,$this->patient);
            self::assertSame(1200.0,(float)$trail['summary']['net_charged']);
            self::assertSame('200.00',number_format((float)$read->summary($this->clinic)['pending_amount'],2,'.',''));
            $headers = ['X-Requested-With'=>'XMLHttpRequest','Accept'=>'application/json','X-Studio-Settlement'=>'document'];
            $response = $this->withSession()->withHeaders($headers)->get("finance/settlement-context?operation=payment&targets=$invoice");
            $context = json_decode($response->getJSON(),true,512,JSON_THROW_ON_ERROR)['context'];
            $result = $this->postFinance("finance/$invoice/payments", [
                'amount'=>'200.00','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash',
                'liquidity_account'=>'safe_cash','payment_date'=>$this->day(),
                'request_key'=>$context['request_key'],'settlement_revision'=>$context['settlement_revision'],
            ], $headers);
            self::assertTrue(json_decode($result->getJSON(),true,512,JSON_THROW_ON_ERROR)['success']);
            self::assertSame('0.00', $service->position($this->clinic,$invoice)['outstanding']);
            $lowered = $change('1200.00','1000.00',false);
            self::assertSame('200.00', $lowered['patient_credit']);
            $response = $this->withSession()->withHeaders($headers)->get("finance/settlement-context?operation=refund&targets=$invoice");
            $facts = json_decode($response->getJSON(),true,512,JSON_THROW_ON_ERROR)['context']['facts'];
            self::assertSame('1000.00',$facts['total']);
            self::assertSame('1200.00',$facts['paid']);
            self::assertCount(2, $lowered['corrections']);
            self::assertSame('1200.00', $lowered['effective_settlement']);
        } finally {
            \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $original);
        }
    }

    public function testPatientMovePreservesHistoricalReceivablesAndBilling(): void
    {
        $this->prepareCorrections();
        $this->grantReceiptExtension();
        $target = $this->createPatient('target');
        $id = $this->record(100, false, '2026-01-04');
        $read = new \App\Services\FinanceObligationReadService($this->db);
        $totals = function (string $from, string $end) use ($read): array {
            $row = $read->summary($this->clinic, $end, true, $from);
            return [$row['total_balance_due'], $row['billed'], $row['invoice_count'], $row['unknown_count']];
        };
        $once = [100.0, 100.0, 1, 0];
        $january = $totals('2026-01-01', '2026-01-31');
        self::assertSame($once, $january);
        $original = config('InvoiceCorrections');
        self::assertFalse($original->enabled);
        $fixture = clone $original;
        $fixture->enabled = true;
        \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $fixture);
        try {
            $path = "/finance/$id/corrections";
            $input = ['reason'=>'Wrong patient', 'idempotency_key'=>bin2hex(random_bytes(16)),
                'destination_patient'=>(string)$target, 'amount_original'=>'100.00'];
            $preview = $this->postFinance("$path/preview", $input);
            $preview->assertOK();
            self::assertSame(1, preg_match('/name="source_hash" value="([a-f0-9]{64})"/', $preview->response()->getBody(), $match));
            $wire = $input + ['source_hash'=>$match[1], 'confirm'=>'1'];
            $targets = fn() => $this->db->table('finances')->where(['clinic_id'=>$this->clinic, 'patient_id'=>$target])->get()->getResultArray();
            $documents = fn() => $this->db->table('invoice_corrections')->where(['clinic_id'=>$this->clinic, 'finance_id'=>$id])->get()->getResultArray();
            $this->withFailureTrigger('fail_move_audit', 'activity_logs', "NEW.action='invoice_correction_issued'",
                function () use ($path, $wire): void {
                    $this->postFinance("$path/issue", $wire)->assertRedirect();
                    $this->db->resetTransStatus();
                    self::assertSame(0, $this->db->transDepth);
                });
            self::assertSame([], $targets());
            self::assertSame([], $documents());
            self::assertSame($january, $totals('2026-01-01', '2026-01-31'));

            // The controller constructs its own service. Pin only the successful write to the clinic day.
            $service = new \App\Services\InvoiceCorrectionService($this->db);
            $service->clock = static fn() => new \DateTimeImmutable('2026-02-02 09:00:00 UTC');
            $service->issue($this->clinic, $id, $this->actor, $wire);
            $rows = $targets();
            $docs = $documents();
            self::assertCount(1, $rows);
            self::assertCount(1, $docs);
            self::assertSame('2026-02-02', $rows[0]['transaction_date']);
            self::assertSame('2026-02-02', substr($docs[0]['issued_at'], 0, 10));
            $snapshot = json_decode($docs[0]['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame((int)$rows[0]['id'], $snapshot['replacement_finance_id']);
            $this->postFinance("$path/issue", $wire)->assertRedirectTo(site_url('finance/'.$rows[0]['id']));
            self::assertSame($rows, $targets());
            self::assertSame($docs, $documents());
            $carry = [100.0, 0.0, 1, 0];
            self::assertSame([
                'original day'=>$once, 'January'=>$january, 'day before'=>$carry,
                'through move'=>$once, 'move day'=>$once, 'day after'=>$carry,
            ], [
                'original day'=>$totals('2026-01-04', '2026-01-04'),
                'January'=>$totals('2026-01-01', '2026-01-31'),
                'day before'=>$totals('2026-02-01', '2026-02-01'),
                'through move'=>$totals('2026-01-01', '2026-02-02'),
                'move day'=>$totals('2026-02-02', '2026-02-02'),
                'day after'=>$totals('2026-02-03', '2026-02-03'),
            ]);

            // Reproduce the stored date from the old writer in this synthetic fixture only.
            $replacement = (int)$rows[0]['id'];
            $this->db->table('finances')->where(['clinic_id'=>$this->clinic, 'id'=>$replacement])
                ->update(['transaction_date'=>'2026-01-04']);
            self::assertSame($january, $totals('2026-01-01', '2026-01-31'));
            self::assertSame($once, $totals('2026-02-02', '2026-02-02'));
            $day = $read->billedInvoices($this->clinic, '2026-02-02', '2026-02-02', 100, 0);
            self::assertCount(1, $day);
            self::assertSame($replacement, (int)$day[0]['id']);
            self::assertSame('2026-02-02', $day[0]['issued_on']);
            $sql = (new \App\Services\InvoiceCorrectionReadService($this->db))
                ->datedReceivableProjection($this->clinic, '2026-01-31', [$replacement], $target);
            self::assertSame([], $this->db->query($sql)->getResultArray());
            self::assertSame('2026-01-04', $targets()[0]['transaction_date']);

            $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic, 'entity_type'=>'finance',
                'entity_id'=>$id, 'action'=>'invoice_correction_issued'])->update(['metadata'=>'{}']);
            $unknown = $read->summary($this->clinic, '2026-02-02', true, '2026-01-01');
            self::assertNull($unknown['billed']);
            self::assertNull($unknown['total_balance_due']);
            self::assertSame(1, $unknown['unknown_count']);

            $this->db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$id])
                ->update(['total_amount'=>0,'amount_original'=>0]);
            $replay = $service->issue($this->clinic, $id, $this->actor, $wire);
            self::assertTrue($replay['idempotent'] && $replay['review_required']);
            self::assertSame($snapshot['position_after']['outstanding'], $replay['position']['remaining_base']);
            self::assertSame($replacement, $replay['replacement_finance_id']);
            self::assertSame($docs, $documents());
            self::assertCount(1, $targets());
            $this->db->table('invoice_corrections')->where(['clinic_id'=>$this->clinic,'finance_id'=>$id])
                ->update(['snapshot_json'=>'{}']);
            $this->reject(fn() => $service->issue($this->clinic, $id, $this->actor, $wire));
        } finally {
            \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $original);
        }
    }

    public function testInvoiceTransferRetainsCashAndRejectsChangedPatients(): void
    {
        $this->prepareCorrections();
        $target = $this->createPatient('target');
        $id = $this->record(8600, false, null, ['notes'=>'Source only']);
        $this->previewAndConfirm(new \App\Services\ReceiptAllocation($this->db), $this->record(800,true),
            $this->linkRequest('apply', ['target'=>(string)$id, 'amount'=>'800.00']));
        $original = config('InvoiceCorrections');
        self::assertFalse($original->enabled);
        $fixture = clone $original;
        $fixture->enabled = true;
        \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $fixture);
        try {
            $path = "/finance/$id/corrections";
            self::assertStringContainsString('name="destination_patient"', $this->withSession()->get($path)->response()->getBody());
            $input = ['reason'=>'Wrong patient','idempotency_key'=>bin2hex(random_bytes(16)),
                'destination_patient'=>(string)$target, 'amount_original'=>'8600.00'];
            foreach (['destination_patient'=>(string)$this->patient, 'amount_original'=>'800.00'] as $field=>$value) {
                $this->postFinance("$path/preview", [$field=>$value]+$input)->assertRedirect();
            }
            $preview = $this->postFinance("$path/preview", $input);
            $preview->assertOK();
            $preview->assertSee('800.00 ILS');
            self::assertSame(1,preg_match('/name="source_hash" value="([a-f0-9]{64})"/', $preview->response()->getBody(), $match));
            $wire = $input + ['source_hash'=>$match[1], 'confirm'=>'1'];
            $targetRows = fn() => $this->db->table('finances')->where(['clinic_id'=>$this->clinic, 'patient_id'=>$target])->get()->getResultArray();
            $change = fn($status) => $this->db->table('patients')->where(['clinic_id'=>$this->clinic,'id'=>$target])->update(['status'=>$status]);
            $change('inactive');
            $this->postFinance("$path/issue", $wire)->assertRedirect();
            self::assertSame([], $targetRows());
            $change('active');
            $this->withFailureTrigger('fail_transfer_audit', 'activity_logs', "NEW.action='invoice_correction_issued'",
                function () use ($path, $wire, $targetRows, $id): void {
                    $this->postFinance("$path/issue", $wire)->assertRedirect();
                    $this->db->resetTransStatus();
                    self::assertSame(0,$this->db->transDepth);
                    self::assertSame([], $targetRows());
                    self::assertSame(0,$this->db->table('invoice_corrections')->where('finance_id',$id)->countAllResults());
                });
            $this->postFinance("$path/issue", $wire)->assertRedirect();
            $rows = $targetRows();
            self::assertCount(1,$rows);
            $next = $rows[0];
            self::assertSame('8600.00', $next['balance_due']);
            self::assertSame('0.00', $next['amount_paid']);
            self::assertEmpty($next['notes']);
            $this->postFinance("$path/issue", $wire)->assertRedirectTo(site_url('finance/'.$next['id']));
            self::assertSame($rows, $targetRows());
            $service = new \App\Services\InvoiceCorrectionService($this->db);
            $position = $service->position($this->clinic, $id);
            self::assertSame('0.00',$position['corrected_charge']);
            self::assertSame('800.00',$position['patient_credit']);
            $document = $this->withSession()->get('/finance/corrections/'.$position['corrections'][0]['id']);
            $document->assertOK();
            self::assertStringContainsString('href="'.site_url('finance/'.$next['id']).'"', html_entity_decode($document->response()->getBody()));
            self::assertSame($this->patient,(int)$position['original']['patient_id']);
            self::assertSame('ILS',(new \App\Services\FinanceBookedCurrency($this->db))->documentUnit($this->clinic,(int)$next['id']));
            $clinical = $this->record(300, false, null, ['source_entity_type'=>'treatment','source_entity_id'=>5]);
            $this->postFinance("/finance/$clinical/corrections/preview", ['amount_original'=>'300.00'] + $input)->assertRedirect();
        } finally {
            \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $original);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testPaidPriceCorrectionPreservesReceiptsAndShowsExcessOnce(bool $linked): void
    {
        $this->prepareCorrections();
        $exam = $this->completedExam();
        $revision = fn() => \App\Services\ExaminationError::review($this->db,$this->clinic,$exam,'')['revision'];
        $invoice = $this->record(8600, false, null, ['examination_id'=>$exam] +
            ($linked ? [] : ['amount_paid'=>1690, 'balance_due'=>6910, 'payment_status'=>'partial']));
        $links = new \App\Services\ReceiptAllocation($this->db);
        foreach ([800, 500, 390] as $amount) {
            if ($linked) {
                $source = $this->record($amount, true);
                $this->previewAndConfirm($links, $source, $this->linkRequest('apply', ['target'=>(string)$invoice, 'amount'=>(string)$amount]));
                continue;
            }
            $this->db->table('finance_payments')->insert([
                'clinic_id'=>$this->clinic, 'finance_id'=>$invoice, 'amount'=>$amount, 'currency'=>'ILS',
                'amount_original'=>$amount, 'exchange_rate'=>1, 'type'=>'payment', 'payment_method'=>'cash',
                'liquidity_account'=>'safe_cash', 'payment_date'=>$this->day(), 'created_by'=>$this->actor,
                'created_at'=>date('Y-m-d H:i:s'),
            ]);
        }
        $path = "/finance/$invoice/corrections";
        $original = config('InvoiceCorrections');
        self::assertFalse($original->enabled);
        try {
            $this->withSession()->get($path)->assertStatus(404);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $disabled) {
            self::assertSame(404, $disabled->getCode());
        }
        // PHPUnit-only capability double. No environment or release configuration changes.
        $fixture = clone $original;
        $fixture->enabled = true;
        \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $fixture);
        try {
            self::assertStringContainsString('name="new_total"', $this->withSession()->get($path)->response()->getBody());
            $input = ['reason'=>'Synthetic price change', 'idempotency_key'=>bin2hex(random_bytes(16))];
            $preview = $this->postFinance("$path/preview", $input + ['new_total'=>'١٥٠٠٫٠٠', 'reviewed_total'=>'8600.00']);
            $preview->assertOK();
            $preview->assertSee('190.00 ILS');
            self::assertSame(1, preg_match('/name="source_hash" value="([a-f0-9]{64})"/', $preview->response()->getBody(), $match));
            $post = $input + ['confirm'=>'1','source_hash'=>$match[1], 'amount_original'=>'7100.00'];
            $this->postFinance("$path/issue", ['amount_original'=>'7000.00'] + $post)->assertRedirect();
            $rows = fn() => $this->db->table('invoice_corrections')->where(['clinic_id'=>$this->clinic,'finance_id'=>$invoice])->get()->getResultArray();
            self::assertSame([], $rows());
            $beforeIssue = $revision();
            $this->postFinance("$path/issue", $post)->assertRedirect();
            self::assertNotSame($beforeIssue,$revision());
            self::assertCount(1, $rows());
            $this->postFinance("$path/issue", $post)->assertRedirect();
            self::assertCount(1, $rows());
            $position = (new \App\Services\InvoiceCorrectionService($this->db))->position($this->clinic, $invoice);
            self::assertSame('8600.00', $position['gross']);
            self::assertSame('1500.00', $position['corrected_charge']);
            self::assertSame('1690.00', $position['effective_settlement']);
            self::assertSame('190.00', $position['patient_credit']);
            self::assertCount($linked ? 0 : 3, $position['payments']);
            $account = $this->withSession()->get("/patient/{$this->patient}?tab=finances");
            $account->assertSee(lang('Finance.patientHasCredit'), 'h2');
            $account->assertSee('190.00 ILS', 'h2');
            self::assertStringContainsString('data-ledger-action="invoice-corrections"', $account->response()->getBody());
            $account->assertSee('1,500.00 ILS');
            if ($linked) {
                $from = ['from'=>(string)$invoice];
                $this->reject(fn() => $links->execute($this->clinic, $this->actor, $source,
                    $this->linkRequest('release', $from + ['amount'=>'190.01'])));
                $this->confirmLinkOverWeb($source, $this->linkRequest('refund',
                    $from + ['amount'=>'90', 'payment_method'=>'cash','liquidity_account'=>'safe_cash']), '0.00', '100.00');
                $this->previewAndConfirm($links, $source, $this->linkRequest('release', $from + ['amount'=>'100']));
                $this->withSession()->get("/patient/{$this->patient}?tab=finances")->assertSee('100.00 ILS', 'h2');
                $target = $this->record(100);
                $this->previewAndConfirm($links, $source, $this->linkRequest('apply', ['target'=>(string)$target,'amount'=>'100']));
                $this->withSession()->get("/patient/{$this->patient}?tab=finances")->assertSee('0.00 ILS', 'h2');
            } else {
                $payment = (string) $position['payments'][2]['id'];
                $headers = ['X-Requested-With'=>'XMLHttpRequest', 'Accept'=>'application/json', 'X-Studio-Settlement'=>'document'];
                $response = $this->withSession()->withHeaders($headers + ['X-Studio-Target-Receipt'=>$payment])
                    ->get("finance/settlement-context?operation=refund&targets=$invoice");
                $context = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
                $refund = ['amount'=>'90.00', 'payment_date'=>$this->day(), 'notes'=>'Excess returned',
                    'request_key'=>$context['request_key'], 'settlement_revision'=>$context['settlement_revision'],
                    'expected_receipt_id'=>$payment, 'related_payment_id'=>$payment, 'payment_method'=>'cash','liquidity_account'=>'safe_cash'];
                $result = $this->postFinance("finance/$invoice/payments/refund", $refund, $headers);
                self::assertTrue(json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR)['success']);
                $target = $this->record(100, overrides: ['transaction_id'=>'INV-REPLACEMENT', 'balance_due'=>0]);
                $this->record(25, overrides: ['transaction_id'=>'INV-UNPROVEN','payment_status'=>'partial','amount_paid'=>5]);
                $service = new \App\Services\InvoiceCorrectionService($this->db);
                $correction = (int) $rows()[0]['id'];
                $detail = "/finance/corrections/$correction";
                $paid = $this->record(20, overrides: ['transaction_id'=>'INV-CLOSED','payment_status'=>'paid',
                    'amount_paid'=>20, 'balance_due'=>20]);
                $options = $this->withSession()->get($detail);
                $options->assertSee('INV-REPLACEMENT');
                $options->assertDontSee('INV-CLOSED');
                $options->assertDontSee('INV-UNPROVEN');
                $options->assertSee(lang('InvoiceCorrections.incompleteTargets'));
                $options->assertSee(lang('InvoiceCorrections.creditLimit'));
                $rejected = $this->postFinance("$path/link-replacement", ['target_finance_id'=>(string)$paid,
                    'resume_credit'=>(string)$correction, 'confirm'=>'1']);
                $rejected->assertRedirect();
                $location = $rejected->getRedirectUrl();
                self::assertSame(site_url(ltrim($detail, '/')), explode('?', $location)[0]);
                self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', parse_url($location, PHP_URL_QUERY));
                $retry = $this->withSession()->get($detail.'?'.parse_url($location, PHP_URL_QUERY));
                $retry->assertSee(lang('InvoiceCorrections.creditRetry'));
                $rotated = static function ($page) use ($detail): string {
                    self::assertSame(1, preg_match('/data-transfer-retry="([a-f0-9]{32})"/', $page->getBody(), $match));
                    return "$detail?retry=$match[1]";
                };
                $assertExpired = function (string $url): void {
                    try {
                        $this->withSession()->get($url)->assertStatus(404);
                    } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                        self::assertSame(404, $error->getCode());
                    }
                };
                $oldLink = $rotated($retry);
                $otherPath = "finance/corrections/".($correction+1);
                $otherToken = \App\Libraries\FormRetry::issue(session(), $otherPath, ['draft'=>['reason'=>'unrelated']]);
                self::assertSame(0, $this->db->table('invoice_replacement_links')
                    ->where(['clinic_id'=>$this->clinic, 'target_finance_id'=>$paid])->countAllResults());
                $options->assertDontSee('id="ic-apply-amount"');
                $options->assertSee('name="resume_credit"');
                $this->postFinance("$path/link-replacement", ['target_finance_id'=>(string)$target,
                    'resume_credit'=>(string)$correction, 'confirm'=>'1'])->assertRedirectTo(site_url(ltrim($detail, '/')));
                $assertExpired($oldLink);
                $allocation = $this->withSession()->get($detail)->response()->getBody();
                self::assertStringContainsString('id="ic-apply-amount" value="100.00"', $allocation);
                self::assertStringContainsString('INV-REPLACEMENT', $allocation);
                self::assertStringNotContainsString('name="resume_credit"', $allocation);
                // A language switch rotates a rejected draft. Back must not revive it after a partial success.
                $partial = ['amount_original'=>'30.00', 'target_finance_id'=>(string)$target,
                    'idempotency_key'=>bin2hex(random_bytes(24)),
                    'source_hash'=>$service->getDocument($this->clinic, $correction)['source_hash']];
                $rejectAndRead = function (string $route, array $data) use ($detail, $rotated): string {
                    $redirect = $this->postFinance($route, $data)->getRedirectUrl();
                    $page = $this->withSession()->get($detail.'?'.parse_url($redirect, PHP_URL_QUERY));
                    $page->assertSee(lang('InvoiceCorrections.creditRetry'));
                    return $rotated($page);
                };
                $stale = $rejectAndRead("$detail/allocate", $partial);
                $this->postFinance("$detail/allocate", $partial + ['confirm'=>'1'])->assertRedirectTo(site_url(ltrim($detail, '/')));
                $assertExpired($stale);
                $after = $service->getDocument($this->clinic, $correction);
                self::assertCount(1, $after['applications']);
                self::assertSame('70.00', $after['position']['patient_credit']);
                self::assertSame('70.00', $service->position($this->clinic, $target)['outstanding']);
                $undo = "$detail/applications/".$after['applications'][0]['id'].'/return';
                $reason = ['reason'=>'Synthetic partial credit return', 'idempotency_key'=>bin2hex(random_bytes(24))];
                $oldReturn = $rejectAndRead($undo, $reason);
                $this->postFinance($undo, $reason + ['confirm'=>'1'])->assertRedirectTo(site_url(ltrim($detail, '/')));
                $assertExpired($oldReturn);
                self::assertSame('unrelated', \App\Libraries\FormRetry::take(session(), $otherPath, $otherToken, false)['draft']['reason']);
                $document = $service->getDocument($this->clinic, $correction);
                $terms = ['amount_original'=>'100.00', 'target_finance_id'=>$target,
                    'idempotency_key'=>bin2hex(random_bytes(16)), 'source_hash'=>$document['source_hash']];
                $apply = fn() => $service->allocate($this->clinic, $correction, $this->actor, $terms);
                $beforeCredit = $revision();
                $applied = $apply();
                self::assertNotSame($beforeCredit,$revision());
                self::assertSame('0.00', $applied['position']['patient_credit']);
                self::assertSame('0.00', $applied['target_position']['outstanding']);
                $saved = $this->withSession()->get($detail);
                $saved->assertSee('INV-REPLACEMENT');
                $saved->assertSee(lang('InvoiceCorrections.atIssue'));
                $saved->assertSee(lang('InvoiceCorrections.invoiceNow'));
                $saved->assertDontSee('id="ic-apply-amount"');
                $model = new \App\Models\FinanceModel($this->db);
                self::assertTrue($model->hasInvoiceCorrections($this->clinic,[$target]));
                self::assertSame('0.00',$model->withInvoiceCorrectionBalances([['id'=>$target]],$this->clinic)[0]['balance_due']);
                self::assertTrue($apply()['idempotent']);
            }
            $cash = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($this->clinic, $this->day())['day']['totals'];
            self::assertSame([169000, 9000, 160000], [$cash['gross'], $cash['refunds'], $cash['net']]);
        } finally {
            \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $original);
        }
    }
}
