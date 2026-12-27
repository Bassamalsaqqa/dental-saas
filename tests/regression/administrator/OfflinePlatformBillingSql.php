<?php

declare(strict_types=1);

use App\Models\ControlPlaneInvoiceModel;
use App\Models\ControlPlaneInvoicePaymentModel;
use App\Services\ControlPlaneAuditService;
use App\Services\PermissionService;
use App\Services\PlatformInvoiceOverview as Overview;
use App\Services\PlatformInvoiceWriter as Writer;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;

// The runner retires this entire private copy. Never run workers against an application database.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--billing-worker'
        || getenv('PERF_WORKLOAD') !== 'administrator' || getcwd() !== dirname(__DIR__, 3)) exit(2);
    pcntl_alarm(25);
    require __DIR__ . '/bootstrap.php';
    [$actor,$id,$review,$payment] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $connection = Database::connect();
    if (!$connection->table('users')->where('id', $actor)->like('username','bill-fixture-', 'after')->countAllResults()
        || !$connection->table('control_plane_invoices')->where(['id'=>$id, 'created_by'=>$actor])->countAllResults()) exit(2);
    Config\Services::createRequest(config('App'));
    session()->set(['global_mode'=>true, 'user_id'=>$actor]);
    $connection->query('SET SESSION innodb_lock_wait_timeout = 15');
    echo $connection->query('SELECT CONNECTION_ID() id')->getRow('id'), PHP_EOL;
    fflush(STDOUT);
    if ($payment === 'deactivate') {
        $result = ['disabled'=>$connection->table('users')->where('id',$actor)->update(['active'=>0])];
    } else {
        $result = (new Writer(new ControlPlaneAuditService()))->receive($id, $review, $payment);
    }
    if ($connection->transDepth !== 0 || !$connection->transStatus()) exit(3);
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

final class OfflinePlatformBillingSql extends CIUnitTestCase
{
    use FeatureTestTrait;

    private BaseConnection $connection;
    private int $actor;
    private int $clinic;
    private Writer $writer;
    private const ROOT = '/controlplane/invoices';
    private const DATE = '2026-12-20';

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('administrator', getenv('PERF_WORKLOAD'));
        verifyProviderCopy();
        $db = $this->connection = Database::connect();
        $this->clinic = (int) $db->table('clinics')->orderBy('id')->get(1)->getRow('id');
        self::assertGreaterThan(0, $this->clinic);
        $operator = $this->createOperator();
        $this->actor = $operator['user_id'];
        session()->set($operator);
        $this->writer = new Writer(new ControlPlaneAuditService());
    }

    private function createOperator(): array
    {
        $db = $this->connection;
        $name = 'bill-fixture-' . bin2hex(random_bytes(6));
        self::assertTrue($db->table('users')->insert([
            'ip_address'=>'127.0.0.1', 'username'=>$name, 'email'=>$name . '@example.test',
            'password'=>'unused-synthetic-hash', 'first_name'=>'Synthetic', 'last_name'=>'Billing',
            'active'=>1, 'created_on'=>time(),
        ]));
        $actor = (int) $db->insertID();
        self::assertTrue($db->table('user_roles')->insert([
            'user_id'=>$actor, 'role_id'=>(new PermissionService())->getSuperAdminRoleId(),
            'assigned_by'=>$actor, 'assigned_at'=>gmdate('Y-m-d H:i:s'), 'is_active'=>1,
        ]));
        self::assertTrue((new PermissionService())->isSuperAdmin($actor));
        return [
            'global_mode'=>true, 'user_id'=>$actor, 'identity'=>$name . '@example.test',
            'email'=>$name . '@example.test', 'last_check'=>time(), 'logged_in'=>true,
        ];
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            self::assertSame(0, $this->connection->transDepth);
            self::assertTrue($this->connection->transStatus());
        }
        session()->destroy();
        parent::tearDown();
    }

    private function terms(): array
    {
        return ['clinic_id'=>(string) $this->clinic, 'currency'=>'ILS', 'issue_date'=>self::DATE, 'due_date'=>self::DATE,
            'line_items_json'=>'[{"description":"Sample اشتراك","quantity":1,"unit_price":"100.00"}]', 'tax_percentage'=>'0'];
    }

    private function issue(): int
    {
        $result = $this->writer->issue(bin2hex(random_bytes(16)), $this->terms(), self::DATE, self::DATE);
        self::assertSame('Created', $result['result'] ?? $result);
        return $result['invoice_id'];
    }

    private function payment(string $amount = '60'): array
    {
        return ['payment_request'=>bin2hex(random_bytes(16)), 'payment_amount'=>$amount,
            'payment_method'=>'cash', 'payment_notes'=>'Sample', 'transaction_reference'=>'Reference'];
    }

    private function read(int $id): array
    {
        $invoice = (new ControlPlaneInvoiceModel())->find($id);
        $payments = (new ControlPlaneInvoicePaymentModel())->getPaymentsForInvoice($id);
        $events = $this->connection->table('control_plane_audits')
            ->where('route', self::ROOT . "/$id/mark-paid")->orderBy('id')->get()->getResultArray();
        return [$invoice, $payments, $events, Overview::revision($invoice, $payments, $this->actor)];
    }

    private function screen(string $path): DOMXPath
    {
        $result = $this->withSession()->withHeaders([])->get($path);
        $result->assertStatus(200);
        $doc = new DOMDocument();
        self::assertTrue($doc->loadHTML($result->response()->getBody(), LIBXML_NONET | LIBXML_NOERROR));
        return new DOMXPath($doc);
    }

    private function submit(string $path, array $input): string
    {
        $token = service('security')->getHash();
        $response = $this->withSession()->withHeaders([
            'Cookie'=>config('Security')->cookieName . '=' . $token, 'X-CSRF-TOKEN'=>$token,
        ])->post($path, [config('Security')->tokenName=>$token] + $input);
        $response->assertStatus(302);
        return $response->response()->getHeaderLine('Location');
    }

    public function testSubscriptionInvoiceReceipts(): void
    {
        $selection = "string(//select[@id='clinic_id']/option[@selected]/@value)";
        foreach (['', '?clinic_id=1x', '?clinic_id=2147483647'] as $query) {
            self::assertSame('', $this->screen(self::ROOT . '/create' . $query)->evaluate($selection));
        }
        $new = $this->screen(self::ROOT . '/create?clinic_id=' . $this->clinic);
        self::assertSame((string) $this->clinic, $new->evaluate($selection));
        self::assertStringEndsWith(self::ROOT . '?clinic_id=' . $this->clinic, $new->evaluate('string(//a[@data-form-cancel]/@href)'));
        $form = $new->evaluate("string(//*[@name='invoice_form_key']/@value)");
        self::assertSame(32, strlen($form));
        $body = ['invoice_form_key'=>$form] + $this->terms();
        $location = $this->submit(self::ROOT, $body);
        $id = (int) basename(parse_url($location, PHP_URL_PATH));
        self::assertGreaterThan(0, $id);
        self::assertSame(self::ROOT, parse_url($this->submit(self::ROOT, $body), PHP_URL_PATH));
        self::assertSame(1, $this->connection->table('control_plane_invoices')->where('created_by', $this->actor)->countAllResults());

        $path = self::ROOT . '/' . $id;
        $screen = $this->follow($location);
        $filtered = '?clinic_id=' . $this->clinic;
        $paymentAction = $screen->evaluate('string(//form[@data-billing-payment]/@action)');
        self::assertStringEndsWith($path . '/mark-paid' . $filtered, $paymentAction);
        $data = ['invoice_review'=>$screen->evaluate("string(//*[@name='invoice_review']/@value)"),
            'payment_request'=>$screen->evaluate("string(//*[@name='payment_request']/@value)")] + $this->payment('٦٠٫٠٠');
        self::assertSame(32, strlen($data['payment_request']));
        $receipt = $this->submit(parse_url($paymentAction, PHP_URL_PATH) . '?' . parse_url($paymentAction, PHP_URL_QUERY), $data);
        [$invoice, $payments, $events, $next] = $this->read($id);
        self::assertCount(1, $payments);
        self::assertStringEndsWith('#platform-payment-' . $payments[0]['id'], $receipt);
        self::assertSame(['sent', null, '60.00', 4000], [
            $invoice['status'], $invoice['paid_at'], $payments[0]['amount'], Overview::position($invoice, $payments)['due'],
        ]);
        self::assertSame(['invoice_payment'], array_column($events,'event_type'));
        self::assertSame(4000, json_decode($events[0]['metadata_json'],true)['remaining_cents']);
        $again = $this->submit($path . '/mark-paid', $data);
        self::assertNotSame($receipt, $again);
        self::assertSame(parse_url($receipt, PHP_URL_FRAGMENT), parse_url($again, PHP_URL_FRAGMENT));
        $this->assertResult($again, 'AlreadyRecorded');
        $paidPage = $this->assertResult($receipt, 'PartRecorded');
        $back = $paidPage->evaluate('string(//nav[@class="platform-billing-actions"]/a[1]/@href)');
        self::assertStringEndsWith(self::ROOT . $filtered, $back);
        foreach (['payment_request'=>bin2hex(random_bytes(16)), 'payment_amount'=>'30', 'payment_method'=>'card',
                  'transaction_reference'=>'Changed', 'payment_notes'=>'Other'] as $key=>$value) {
            $url = $this->submit($path . '/mark-paid', [$key=>$value] + $data);
            self::assertStringEndsWith('#invoice-payments', $url);
            $this->assertResult($url, 'Stale', 'alert');
        }
        self::assertSame([$invoice,$payments,$events,$next], $this->read($id));
        $report = $this->screen(parse_url($back, PHP_URL_PATH) . '?' . parse_url($back, PHP_URL_QUERY));
        self::assertSame((string) $this->clinic, $report->evaluate($selection));
        $line = $report->evaluate("string(//tr[@data-billing-record][contains(.,'{$invoice['invoice_number']}')])");
        self::assertStringContainsString('ILS 60.00', $line);
        self::assertStringContainsString('ILS 40.00', $line);

        $final = ['invoice_review'=>$next,'payment_method'=>'card'] + $this->payment('40.00');
        self::assertStringContainsString('#platform-payment-', $this->submit($path . '/mark-paid', $final));
        [$closed, $two, $events] = $this->read($id);
        self::assertSame(['paid',0], [$closed['status'], Overview::position($closed, $two)['due']]);
        self::assertNotEmpty($closed['paid_at']);
        self::assertSame(['40.00','60.00'], array_column($two,'amount'));
        self::assertSame(['invoice_payment','invoice_paid'], array_column($events,'event_type'));
        self::assertSame(0, $this->screen($path)->query('//*[@data-billing-payment]')->length);
        $this->assertResult($this->submit($path . '/mark-paid', $data), 'AlreadyRecorded');
        self::assertCount(2, $this->read($id)[1]);
    }

    private function follow(string $location): DOMXPath
    {
        parse_str(parse_url($location, PHP_URL_QUERY) ?? '', $query);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $query['result']);
        return $this->screen(parse_url($location, PHP_URL_PATH) . '?' . http_build_query($query));
    }

    private function assertResult(string $location, string $message, string $role = 'status'): DOMXPath
    {
        $page = $this->follow($location);
        $node = $role === 'status' ? "//*[@id='".parse_url($location, PHP_URL_FRAGMENT)."']//*[@role='status']"
            : "//*[@role='alert']";
        self::assertStringContainsString(lang('Studio.platform'.$message), $page->evaluate('string('.$node.')'));
        return $page;
    }

    public function testSubscriptionInvoiceTabIsolation(): void
    {
        $tabs = [];
        foreach (['One'=>'111.11','Two'=>'222.22'] as $name=>$amount) {
            $id = $this->issue();
            $path = self::ROOT . '/' . $id;
            [,,, $review] = $this->read($id);
            $url = $this->submit($path . '/mark-paid', ['invoice_review'=>$review, 'payment_notes'=>$name] + $this->payment($amount));
            self::assertStringEndsWith('#payment-errors', $url);
            self::assertStringNotContainsString($name, $url);
            self::assertStringNotContainsString($amount, $url);
            $tabs[] = [$name,$amount,$id,$url,$review];
        }
        foreach (array_reverse($tabs) as [$name,$amount,$id,$url,$review]) {
            $result = $this->follow($url);
            self::assertSame($name, $result->evaluate("string(//*[@id='payment-notes'])"));
            self::assertSame($amount, $result->evaluate("string(//*[@id='payment-amount']/@value)"));
            self::assertSame($review, $result->evaluate("string(//*[@name='invoice_review']/@value)"));
            self::assertSame([], $this->read($id)[1]);
        }
        $receiptUrls = [];
        foreach ($tabs as $i=>[,, $id,, $review]) {
            $receiptUrls[] = $this->submit(self::ROOT . '/' . $id . '/mark-paid',
                ['invoice_review'=>$review] + $this->payment($i ? '100' : '60'));
            [$invoice,$payments] = $this->read($id);
            self::assertEquals([$invoice,$payments], (new ControlPlaneInvoiceModel())->document($id));
        }
        $this->assertResult($receiptUrls[1], 'Paid');
        $this->assertResult($receiptUrls[0], 'PartRecorded');
        $this->assertResult($receiptUrls[0], 'ResultGone', 'alert');

        $this->assertDeferredReceiptAfterSettlement();
    }

    private function assertDeferredReceiptAfterSettlement(): void
    {
        $id = $this->issue();
        [,,, $review] = $this->read($id);
        $path = self::ROOT . "/$id/mark-paid";
        $first = $this->submit($path, ['invoice_review'=>$review] + $this->payment('60'));
        [$invoice, $payments] = $this->read($id);
        self::assertSame(4000, Overview::position($invoice, $payments)['due']);
        $anchor = 'platform-payment-' . $payments[0]['id'];
        self::assertSame($anchor, parse_url($first, PHP_URL_FRAGMENT));

        // The first operator has not followed the redirect when another operator settles the balance.
        $original = session()->get();
        $other = $this->createOperator();
        session()->set($other);
        try {
            $this->assertResult($first, 'ResultGone', 'alert');
            $review = Overview::revision($invoice, $payments, $other['user_id']);
            $last = $this->submit($path, ['invoice_review'=>$review] + $this->payment('40'));
            $this->assertResult($last, 'Paid');
        } finally {
            session()->set(['cp_ui_locale'=>'en'] + $original);
        }

        [$closed, $receipts, $events] = $this->read($id);
        self::assertSame(['paid', 0], [$closed['status'], Overview::position($closed, $receipts)['due']]);
        self::assertSame(['40.00','60.00'], array_column($receipts, 'amount'));
        self::assertSame([$other['user_id'], $this->actor], array_map('intval', array_column($receipts, 'created_by')));
        self::assertSame(4000, json_decode($events[0]['metadata_json'], true)['remaining_cents']);

        $page = $this->follow($first);
        foreach (['en'=>'ltr', 'ar'=>'rtl'] as $locale=>$direction) {
            if ($locale === 'ar') $page = $this->follow($page->evaluate('string(//a[@data-retry-language]/@href)'));
            self::assertSame($direction, $page->evaluate('string(/html/@dir)'));
            $row = "//li[@id='$anchor']";
            self::assertSame(1, $page->query("//*[@id='invoice-payments']//*[@role='status']")->length);
            self::assertSame(lang('Studio.platformPartRecordedNowPaid', [], $locale), $page->evaluate("string($row/*[@role='status'])"));
            self::assertSame('ILS 60.00', $page->evaluate("string($row//strong/bdi)"));
            self::assertStringContainsString(lang('Studio.platformBalanceNow', [], $locale).' ILS 0.00',
                $page->evaluate("normalize-space($row)"));
            self::assertSame(0, $page->query('//*[@data-billing-payment]')->length);
        }
        $this->assertResult($first, 'ResultGone', 'alert');
        self::assertSame([$closed, $receipts, $events], array_slice($this->read($id), 0, 3));
    }

    public function testSubscriptionInvoiceLimitsAndEvidence(): void
    {
        $id = $this->issue();
        $before = $this->read($id);
        $review = $before[3];
        foreach (['0','0.000','-1','100.005','1e2','1,20','',null,[]] as $bad) {
            $post = ['payment_amount'=>$bad] + $this->payment();
            self::assertSame('Fields', $this->writer->receive($id, $review, $post)['error']);
        }
        foreach (['payment_notes'=>[], 'payment_request'=>'', 'payment_method'=>'wire', 'transaction_reference'=>str_repeat('A',81)] as $key=>$value) {
            self::assertArrayHasKey('error', $this->writer->receive($id, $review, [$key=>$value] + $this->payment()));
        }
        self::assertSame('Over', $this->writer->receive($id, $review, $this->payment('100.01'))['error']);
        foreach (['global_mode'=>false, 'active_clinic_id'=>$this->clinic, 'is_impersonating'=>true, 'active_clinic_role_id'=>5] as $key=>$value) {
            session()->set($key, $value);
            self::assertSame('Failed', $this->writer->receive($id, $review, $this->payment())['error']);
            session()->remove($key);
            session()->set('global_mode', true);
        }
        self::assertSame($before, $this->read($id));
        $db = $this->connection;
        $row = static fn() => $db->table('control_plane_invoices')->where('id',$id);
        foreach (['total_amount'=>'110.00','currency'=>'EUR','status'=>'overdue'] as $key=>$change) {
            self::assertTrue($row()->update([$key=>$change]));
            self::assertSame('Stale', $this->writer->receive($id, $review, $this->payment())['error']);
            self::assertTrue($row()->update([$key=>$before[0][$key]]));
        }
        foreach (['void','cancelled','paid'] as $status) {
            self::assertTrue($row()->update(['status'=>$status]));
            self::assertSame('Stale', $this->writer->receive($id, $this->read($id)[3], $this->payment())['error']);
        }
        self::assertTrue($row()->update(['status'=>'draft']));
        $draft = $this->read($id)[3];
        self::assertSame('PartRecorded', $this->writer->receive($id, $draft, $this->payment())['result']);
        self::assertSame('Stale', $this->writer->remove($id, $draft)['error']);
        self::assertSame('Stale', $this->writer->remove($id, $this->read($id)[3])['error']);
        self::assertSame('Over', $this->writer->receive($id, $this->read($id)[3], $this->payment('40.01'))['error']);
        self::assertTrue($row()->update(['status'=>'paid','paid_at'=>self::DATE . ' 12:00:00']));
        [$legacy,$receipts,$events,$fresh] = $this->read($id);
        self::assertTrue(Overview::position($legacy,$receipts)['review']);
        self::assertSame('Stale', $this->writer->receive($id, $fresh, $this->payment('40'))['error']);
        self::assertSame([$legacy,$receipts,$events,$fresh], $this->read($id));
    }

    public function testSubscriptionInvoiceAtomicFailures(): void
    {
        $id = $this->issue();
        $before = $this->read($id);
        $review = $before[3];
        $payment = $this->payment('100');
        $audit = new ControlPlaneAuditService();
        $failAudit = new class extends ControlPlaneAuditService {
            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool { return false; }
        };
        $throwAudit = new class extends ControlPlaneAuditService {
            public function logEvent(string $eventType, array $context = [], bool $failClosed = false): bool {
                throw new RuntimeException('synthetic audit failure');
            }
        };
        $failInsert = new class extends ControlPlaneInvoicePaymentModel {
            public function insert($row = null, bool $returnID = true) { return false; }
        };
        $notUpdated = new class extends ControlPlaneInvoiceModel {
            public function update($id = null, $row = null): bool {
                // Report an accepted query which did not touch the reviewed invoice.
                return $this->db->table('control_plane_invoices')->where('id',0)->update($row);
            }
        };
        foreach ([new Writer($failAudit), new Writer($throwAudit), new Writer($audit,null,$failInsert),
                  new Writer($audit, $notUpdated)] as $writer) {
            self::assertSame('Failed', $writer->receive($id,$review,$payment)['error']);
            self::assertSame($before, $this->read($id));
        }
        self::assertTrue($this->connection->transBegin());
        try {
            self::assertSame('Failed', $this->writer->receive($id,$review,$payment)['error']);
            self::assertSame(1, $this->connection->transDepth);
        } finally {
            self::assertTrue($this->connection->transRollback());
        }
        $lost = new class($audit) extends Writer {
            protected function commit(): bool {
                parent::commit();
                throw new RuntimeException('Lost response after commit');
            }
        };
        self::assertSame('Unconfirmed', $lost->receive($id,$review,$payment)['error']);
        self::assertSame('AlreadyRecorded',$this->writer->receive($id,$review,$payment)['result']);
        self::assertSame('Stale',$this->writer->receive($id,$review,$this->payment('100'))['error']);
        self::assertSame('Stale',$this->writer->receive($id,$review,['payment_amount'=>'15'] + $payment)['error']);
        [$invoice,$receipts,$events] = $this->read($id);
        self::assertSame('paid',$invoice['status']);
        self::assertCount(1,$receipts);
        self::assertCount(1,$events);
    }

    public function testSubscriptionInvoiceNumberingAndRetries(): void
    {
        $key = bin2hex(random_bytes(16));
        $terms = $this->terms();
        foreach (['[]','[{"description":"","quantity":0,"unit_price":100}]','[{"description":"","quantity":1,"unit_price":0}]','[{"description":"x","quantity":3,"unit_price":"1.111"}]',
                  '[{"description":"overflow","quantity":2000,"unit_price":"9999999999.99"}]'] as $json) {
            $result = $this->writer->issue($key,['line_items_json'=>$json] + $terms,self::DATE,self::DATE);
            self::assertSame('Fields', $result['error']);
        }
        $lost = new class(new ControlPlaneAuditService()) extends Writer {
            protected function commit(): bool { parent::commit(); return false; }
        };
        self::assertSame('Unconfirmed',$lost->issue($key,$terms,self::DATE,self::DATE)['error']);
        foreach ([$terms,['currency'=>'EUR'] + $terms] as $retry) {
            self::assertSame('CheckList',$this->writer->issue($key,$retry,self::DATE,self::DATE)['error']);
        }
        $db = $this->connection;
        self::assertSame(1,$db->table('control_plane_invoices')->where('created_by',$this->actor)->countAllResults());
        self::assertSame(1,$db->table('control_plane_audits')->where(['actor_user_id'=>$this->actor,'event_type'=>'invoice_create'])->countAllResults());
        $draft = $this->issue();
        self::assertTrue($db->table('control_plane_invoices')->where('id',$draft)->update(['status'=>'draft']));
        [$invoice,,,$revision] = $this->read($draft);
        self::assertSame('Deleted', $this->writer->remove($draft,$revision)['result']);
        $dead = $this->submit(self::ROOT . "/$draft/mark-paid", ['invoice_review'=>$revision] + $this->payment());
        self::assertSame(self::ROOT, parse_url($dead, PHP_URL_PATH));
        $this->assertResult($dead, 'InvoiceMissing', 'alert');
        self::assertSame([], (new ControlPlaneInvoicePaymentModel())->getPaymentsForInvoice($draft));
        $next = $this->read($this->issue())[0];
        self::assertNotSame($invoice['invoice_number'], $next['invoice_number']);
        self::assertSame((int) substr($invoice['invoice_number'],10) + 1, (int) substr($next['invoice_number'],10));
    }

    public function testSubscriptionInvoiceRaces(): void
    {
        $db = $this->connection;
        foreach (['retry','separate','changed'] as $case) {
            $id = $this->issue();
            $revision = $this->read($id)[3];
            $payment = $this->payment('30');
            $other = match ($case) {
                'retry'=>$payment,
                'separate'=>$this->payment('30'),
                'changed'=>$this->payment('20'),
            };
            self::assertTrue($db->transBegin());
            $db->query('SELECT id FROM clinics WHERE id = ? FOR UPDATE', [$this->clinic]);
            $results = $this->contend($id,$revision,[$payment,$other],static fn() => $db->transCommit());
            $codes = array_map(static fn($result) => $result['result'] ?? $result['error'], $results);
            self::assertEqualsCanonicalizing(['PartRecorded',$case === 'retry' ? 'AlreadyRecorded' : 'Stale'], $codes);
            [, $payments, $events] = $this->read($id);
            self::assertCount(1, $payments);
            self::assertCount(1, $events);
            if ($case === 'retry') self::assertSame($results[0]['payment_id'], $results[1]['payment_id']);
        }

        // A revocation wins the lock. When payment wakes it must reread active authority.
        $id = $this->issue();
        $revision = $this->read($id)[3];
        self::assertTrue($db->transBegin());
        self::assertTrue($db->table('users')->where('id',$this->actor)->update(['active'=>0]));
        $results = $this->contend($id, $revision, [$this->payment()], static fn() => $db->transCommit());
        self::assertSame([['error'=>'Failed']], $results);
        self::assertCount(0,$this->read($id)[1]);

        // Conversely, a revocation cannot slip in between the authority check and the commit.
        self::assertTrue($db->table('users')->where('id',$this->actor)->update(['active'=>1]));
        $writer = new class(new ControlPlaneAuditService()) extends Writer {
            protected function commit(): bool {
                return Fiber::suspend('before-commit') && parent::commit();
            }
        };
        $first = new Fiber(fn() => $writer->receive($id, $revision, $this->payment()));
        self::assertSame('before-commit', $first->start());
        $results = $this->contend($id,$revision,['deactivate'],static function () use ($first) {
            $first->resume(true);
            return $first->isTerminated();
        });
        self::assertSame('PartRecorded', $first->getReturn()['result']);
        self::assertSame([['disabled'=>true]], $results);
        self::assertCount(1,$this->read($id)[1]);
    }

    /** Observe real InnoDB lock waits before releasing the leading transaction. */
    private function contend(int $id, string $revision, array $inputs, callable $release): array
    {
        $observer = Database::connect('tests',false);
        $workers = $pipes = $waiting = $results = [];
        try {
            self::assertSame([], \Scripts\TestDatabasePreflight::validateLiveConnection($observer));
            $blocker = (int) $this->connection->query('SELECT CONNECTION_ID() id')->getRow('id');
            foreach ($inputs as $i=>$payment) {
                $workers[$i] = proc_open([PHP_BINARY,__FILE__,'--billing-worker'],
                    [['pipe','r'], ['pipe','w'], STDERR], $pipes[$i], ROOTPATH);
                self::assertIsResource($workers[$i]);
                fwrite($pipes[$i][0], json_encode([$this->actor,$id,$revision,$payment],JSON_THROW_ON_ERROR) . PHP_EOL);
                fclose($pipes[$i][0]);
                stream_set_timeout($pipes[$i][1],8);
                $waiting[] = (int) fgets($pipes[$i][1]);
            }
            self::assertGreaterThan(0,min($waiting));
            self::assertCount(count($inputs),array_unique($waiting));
            $deadline = hrtime(true) + 5_000_000_000;
            do {
                $count = $observer->query('SELECT COUNT(DISTINCT r.trx_mysql_thread_id) AS n
                    FROM information_schema.INNODB_LOCK_WAITS w
                    JOIN information_schema.INNODB_TRX r ON r.trx_id = w.requesting_trx_id
                    JOIN information_schema.INNODB_TRX b ON b.trx_id = w.blocking_trx_id
                    WHERE r.trx_mysql_thread_id IN ? AND b.trx_mysql_thread_id = ?', [$waiting, $blocker])->getRow('n');
                if ((int) $count === count($waiting)) break;
                usleep(150000);
            } while (hrtime(true) < $deadline);
            self::assertSame(count($waiting),(int) $count,'Each writer must wait on the leading transaction');
            self::assertTrue($release());
            foreach ($workers as $i=>$worker) {
                $json = fgets($pipes[$i][1]);
                fclose($pipes[$i][1]);
                $status = proc_close($worker);
                unset($workers[$i]);
                self::assertSame(0,$status);
                $results[] = json_decode($json,true,flags: JSON_THROW_ON_ERROR);
            }
            return $results;
        } finally {
            foreach ($workers as $worker) {
                if (is_resource($worker)) {
                    proc_terminate($worker);
                    proc_close($worker);
                }
            }
            if ($this->connection->transDepth) $this->connection->transRollback();
            $observer->close();
        }
    }
}
