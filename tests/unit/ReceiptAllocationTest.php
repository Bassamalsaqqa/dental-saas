<?php
declare(strict_types=1);
namespace Tests\unit;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__,2).'/scripts/TestDatabasePreflight.php';

/** Real registered web routes; run only via the isolated safe_test_runner. */
final class ReceiptAllocationTest extends \Tests\Support\PhaseBFixture
{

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
        foreach (['view','create','edit','reports'] as $action) {
            $permission=$this->db->table('permissions')->where(['module'=>'finance','action'=>$action])->get()->getRowArray();
            self::assertNotEmpty($permission);
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission['id'],'granted'=>1]);
        }
        $this->setting('currency','ILS');
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->setting('dynamic_doctor_scheduling_enabled',false);
        $this->login();
    }

    private function submitLink(int $id, array $post)
    {
        $hash = service('security')->getHash();
        $config = config('Security');
        $this->withSession()->withHeaders(['Cookie'=>$config->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash]);
        return $this->postRenderedFields("/finance/$id/receipt-link", $post +
            ['rendered_clinic_id'=>(string)$this->clinic, $config->tokenName=>$hash]);
    }

    private function record(int $amount, bool $payment = false): int
    {
        $today = $this->day();
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'created_by'=>$this->actor,
            'transaction_type'=>$payment ? 'payment' : 'invoice', 'transaction_id'=>bin2hex(random_bytes(8)),
            'currency'=>'ILS', 'exchange_rate'=>1, 'amount_original'=>$amount, 'total_amount'=>$amount,
            'amount'=>$amount, 'amount_paid'=>$payment ? $amount : 0, 'balance_due'=>$payment ? 0 : $amount,
            'payment_status'=>$payment ? 'paid' : 'pending', 'transaction_date'=>$today,
            'paid_date'=>$payment ? $today : null, 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash',
            'created_at'=>date('Y-m-d H:i:s'),
        ]);
        return (int)$this->db->insertID();
    }

    private function day(): string
    {
        return \App\Services\ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();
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

    public function testCashAndDebtAreConserved(): void
    {
        $clinic = $this->clinic;
        $actor = $this->actor;
        $source = $this->record(200, true);
        $invoice = $this->record(500);
        $service = new \App\Services\ReceiptAllocation($this->db);
        $request = fn($op) => ['operation'=>$op, 'key'=>bin2hex(random_bytes(16)), 'reason'=>'Synthetic correction'];
        $apply = $request('apply') + ['target'=>(string)$invoice, 'amount'=>'200'];
        $this->reject(fn() => $service->execute($clinic, $actor, $source, $apply));
        require_once APPPATH.'Database/Migrations/2026-12-22-000001_LinkStandaloneReceipts.php';
        (new \App\Database\Migrations\LinkStandaloneReceipts())->up();
        $this->db->resetDataCache();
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
        $this->reject(fn() => $service->execute($clinic, $actor, $source, $request('void')));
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
        self::assertStringContainsString(lang('ReceiptLink.restricted'), $closed);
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
            $this->db->query("CREATE TRIGGER fail_$table BEFORE INSERT ON $table FOR EACH ROW
                BEGIN IF $condition THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'; END IF; END");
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
            $this->db->query("DROP TRIGGER fail_$table");
        }

        require_once dirname(__DIR__).'/_support/ReceiptAllocationRace.php';
        \Tests\Support\ReceiptAllocationRace::exercise($this->db, $clinic, $actor,
            $this->record(200,true),$this->record(500));
        $this->login('en');
        $notEligible = $this->record(33, true);
        $this->db->table('finances')->where(['clinic_id'=>$clinic,'id'=>$notEligible])->update(['discount_amount'=>1]);
        $closed = $this->get("/finance/$notEligible?correct=1")->response()->getBody();
        self::assertStringContainsString(lang('ReceiptLink.restricted'), $closed);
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

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            foreach (['finance_receipt_links','finance_payments','finances'] as $table) {
                if ($this->db->tableExists($table)) $this->db->table($table)->where('clinic_id',$this->clinic)->delete();
            }
        }
        parent::tearDown();
    }
}
