<?php
declare(strict_types=1);
namespace Tests\unit;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__,2).'/scripts/TestDatabasePreflight.php';

/** Real registered web routes; run only via the isolated safe_test_runner. */
final class FinanceSalaryWorkflowHttpTest extends \Tests\Support\PhaseBFixture
{
    private array $visitRoles = [];

    protected function setUp(): void
    {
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
        if (getenv('DENTA_LIVE')) {
            require_once dirname(__DIR__).'/regression/provider-live/check.php';
            verifyProviderCopy();
        }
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

    protected function tearDown(): void
    {
        if (isset($this->clinic)) {
            foreach ($this->db->table('file_attachments')->where('clinic_id', $this->clinic)->get()->getResultArray() as $file) {
                $path = WRITEPATH . 'uploads/clinic_' . $this->clinic . '/' . basename($file['file_name']);
                if (is_file($path)) unlink($path);
            }
            foreach (['examination_note_addenda','examination_note_signatures','treatment_earning_terms','file_attachments','invoice_credit_application_reversals','invoice_credit_applications',
                'invoice_replacement_links','invoice_correction_lines','finance_employee_payees','clinic_doctor_employees','clinic_employees','finance_settlement_requests','provider_payout_payments','provider_payouts','finance_liquidity_transfers','invoice_corrections','finance_payments','clinical_procedure_status_history','clinical_procedures','clinical_charge_lines','finances','inventory_batches','inventory_stock_movements','inventory_usage','inventory','suppliers','plan_audits','plan_usage'] as $table) {
                if ($this->db->tableExists($table) && $this->db->fieldExists('clinic_id',$table)) $this->db->table($table)->whereIn('clinic_id',[$this->clinic,$this->otherClinic])->delete();
            }
            foreach ($this->visitRoles as $role) {
                $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic, 'role_id'=>$role])->delete();
                $this->db->table('role_permissions')->where('role_id', $role)->delete();
                $this->db->table('roles')->where(['clinic_id'=>$this->clinic, 'id'=>$role])->delete();
            }
        }
        parent::tearDown();
    }

    private function postFinance(string $url,array $data)
    {
        $security=service('security');$config=config('Security');$hash=$security->getHash();
        return $this->withSession()->withHeaders(['Cookie'=>$config->cookieName.'='.$hash,'X-CSRF-TOKEN'=>$hash,'X-Requested-With'=>'XMLHttpRequest'])->post($url,$data+[$config->tokenName=>$hash]);
    }

    public static function clinicalExchangeRates(): iterable
    {
        yield ['3.60', 432.0];
        yield ['1.00', 120.0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('clinicalExchangeRates')]
    public function testClinicalCurrencyMustMatchBeforeReceiptAndClaim(string $rate, float $base): void
    {
        $config = config('FinanceCheckout');
        $previous = $config->enabled;
        $config->enabled = true;
        try {
            $this->db->table('clinical_charge_lines')->insert([
                'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'procedure_name'=>'Synthetic charge',
                'unit_price'=>120, 'gross_amount'=>120, 'net_production_amount'=>120,
                'currency'=>'USD', 'charge_date'=>date('Y-m-d'), 'status'=>'completed',
            ]);
            $line = (int) $this->db->insertID();
            $terms = [
                'patient_id'=>$this->patient, 'transaction_type'=>'invoice','currency'=>'USD','exchange_rate'=>$rate,
                'clinical_charge_line_ids'=>[$line], 'service_type'=>'treatment', 'payment_method'=>'cash',
                'transaction_date'=>date('Y-m-d'), 'initial_receipt'=>'1', 'initial_payment_amount'=>'120.00',
                'checkout_request_key'=>bin2hex(random_bytes(24)), 'liquidity_account'=>'safe_cash',
            ];
            $rows = fn($table) => $this->db->table($table)->where('clinic_id', $this->clinic)->get()->getResultArray();
            $snapshot = fn() => array_map($rows, ['finances','finance_payments','finance_checkout_requests','activity_logs','clinical_charge_lines']);
            $before = $snapshot();
            foreach (['ILS', ''] as $wrong) {
                $response = $this->postFinance('/finance/store', ['currency'=>$wrong, 'exchange_rate'=>'1.00'] + $terms);
                $retry = $this->creationRejection($response, '/finance/create');
                self::assertSame(lang('Finance.chargeCurrencyMismatch'), $retry['error']);
                self::assertSame($terms['checkout_request_key'], $retry['draft']['checkout_request_key']);
                self::assertSame($before, $snapshot());
            }
            $this->postFinance('/finance/store', $terms)->assertRedirect();
            $saved = $snapshot();
            self::assertCount(1, $saved[0], (string) session()->getFlashdata('error'));
            self::assertCount(1, $saved[1]);
            self::assertCount(1, $saved[2]);
            self::assertSame($base, (float) $saved[0][0]['total_amount']);
            self::assertSame($base, (float) $saved[1][0]['amount']);
            self::assertSame($saved[0][0]['id'], $saved[4][0]['finance_id']);
            $this->postFinance('/finance/store', $terms)->assertRedirect();
            self::assertSame($saved, $snapshot());
        } finally {
            $config->enabled = $previous;
            $this->db->table('finance_checkout_requests')->where('clinic_id', $this->clinic)->delete();
        }
    }

    public function testInvoiceSellingPricesPreserveClinicalAmountsAndClaimOnce(): void
    {
        $db = $this->db;
        if (!$db->fieldExists('invoice_price','clinical_charge_lines')) self::markTestSkipped('Optional line price schema');
        $ids = $prices = [];
        foreach (['50.25','80.75'] as $price) {
            $db->table('clinical_charge_lines')->insert([
                'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'procedure_name'=>'Care '.$price,
                'unit_price'=>60, 'gross_amount'=>60, 'net_production_amount'=>60, 'currency'=>'ILS',
                'charge_date'=>gmdate('Y-m-d'), 'status'=>'completed',
            ]);
            $ids[] = $id = (int)$db->insertID();
            $prices[$id] = ['original'=>'60.00', 'amount'=>$price];
        }
        $terms = ['patient_id'=>$this->patient, 'transaction_type'=>'invoice', 'currency'=>'ILS','exchange_rate'=>'1',
            'clinical_charge_line_ids'=>$ids, 'line_prices'=>$prices, 'service_type'=>'treatment', 'payment_method'=>'cash',
            'transaction_date'=>gmdate('Y-m-d'), 'discount_mode'=>'percent','discount_amount'=>'10',
            'request_key'=>bin2hex(random_bytes(24))];
        $lines = fn() => $db->table('clinical_charge_lines')->whereIn('id',$ids)->orderBy('id')->get()->getResultArray();
        $before = $lines();
        foreach ([['original'=>'61.00'],['amount'=>'0.005'],['amount'=>'-1']] as $invalid) {
            $bad = $terms;
            $bad['line_prices'][$id] = $invalid + $prices[$id];
            $this->postFinance('/finance/store', $bad)->assertRedirect();
            self::assertSame($before, $lines());
        }
        $response = $this->postFinance('/finance/store', $terms);
        $response->assertRedirect();
        $issued = $lines();
        if (!$issued[0]['finance_id']) self::fail($this->creationRejection($response, '/finance/create')['error'] ?? 'Rejected sale');
        self::assertSame(['50.25','80.75'], array_column($issued,'invoice_price'));
        self::assertSame(array_column($before,'net_production_amount'), array_column($issued,'net_production_amount'));
        $invoice = (int)$issued[0]['finance_id'];
        self::assertGreaterThan(0, $invoice);
        self::assertSame($invoice, (int)$issued[1]['finance_id']);
        $this->postFinance('/finance/store', $terms)->assertRedirect();
        $documents = $db->table('finances')->where('clinic_id',$this->clinic)->get()->getResultArray();
        self::assertCount(1,$documents);
        self::assertSame('117.90', $documents[0]['total_amount']);
        self::assertSame('13.10', $documents[0]['discount_amount']);
        $trail = (new \App\Services\MoneyTrailService($db))->forChargeLines($this->clinic, $ids);
        self::assertSame(131.0, (float)$trail['summary']['captured_charges']);
        $audit = $db->table('activity_logs')->where(['clinic_id'=>$this->clinic, 'entity_type'=>'finance',
            'entity_id'=>$invoice, 'action'=>'create'])->get()->getRowArray();
        self::assertNotNull($audit);
        $details = \App\Libraries\ActivityPresentation::present($audit, false, true)['details'];
        foreach ($prices as $line => $price) {
            $change = $details[lang('Finance.invoicePrice').' #'.$line];
            self::assertStringContainsString('60.00 ILS', $change);
            self::assertStringContainsString($price['amount'].' ILS', $change);
        }
        foreach (['','/invoice'] as $path) {
            $page = $this->withSession(session()->get())->get("/finance/$invoice$path");
            $page->assertOK();
            foreach (['50.25','80.75','117.90'] as $amount) $page->assertSee($amount);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([true,true])]
    public function testCrossVisitCheckoutPreservesBothSourcesAndOnlyOnePayment(bool $collect, bool $full = false): void
    {
        $config = config('FinanceCheckout');
        $previous = $config->enabled;
        $config->enabled = true;
        try {
            $ids = $exams = [];
            foreach ([1,0] as $days) {
                $date = date('Y-m-d', strtotime("-$days day"));
                $this->db->table('examinations')->insert([
                    'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'created_by'=>$this->actor,
                    'examination_id'=>'EX-'.bin2hex(random_bytes(4)),'examination_date'=>$date,
                    'examination_type'=>'follow_up','chief_complaint'=>'Visit '.$days,'status'=>'completed',
                ]);
                $exams[] = $exam = (int)$this->db->insertID();
                $treatment = $this->legacyTreatment();
                $this->db->table('treatments')->where('id',$treatment)->update([
                    'status'=>'completed','examination_id'=>$exam,'start_date'=>$date,'end_date'=>$date,
                ]);
                $this->db->table('clinical_charge_lines')->insert([
                    'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'examination_id'=>$exam,
                    'treatment_id'=>$treatment,'source_entity_type'=>'treatment','source_entity_id'=>$treatment,
                    'procedure_name'=>'Visit '.$days,'currency'=>'ILS','unit_price'=>100,'gross_amount'=>100,
                    'net_production_amount'=>100,'charge_date'=>$date,'status'=>'completed',
                ]);
                $ids[] = (int)$this->db->insertID();
            }
            $terms = [
                'patient_id'=>$this->patient,'transaction_type'=>'invoice','currency'=>'ILS','exchange_rate'=>'1',
                'examination_id'=>$exam,'clinical_charge_line_ids'=>$ids,'service_type'=>'treatment',
                'payment_method'=>'cash','transaction_date'=>date('Y-m-d'),'initial_receipt'=>'1',
                'initial_payment_amount'=>'75.00','checkout_request_key'=>bin2hex(random_bytes(24)),
                'liquidity_account'=>'safe_cash',
            ];
            $rows = fn($table) => $this->db->table($table)->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
            if ($full) {
                $terms['paid_date'] = $terms['transaction_date'] = date('Y-m-d', strtotime('-1 day'));
                $terms['initial_payment_amount'] = '200.00';
                $this->postFinance('/finance/store',['paid_date'=>'2026-02-31']+$terms)->assertRedirect();
                self::assertSame([], $rows('finances'));
                self::assertSame([], $rows('finance_payments'));
            }
            $key = $collect ? 'checkout_request_key' : 'request_key';
            if (!$collect) {
                unset($terms['initial_receipt'], $terms['initial_payment_amount'], $terms['checkout_request_key']);
                $terms += ['creation_identity'=>'1','request_key'=>bin2hex(random_bytes(24))];
            }
            foreach ([$terms, $terms, [$key=>bin2hex(random_bytes(24))]+$terms] as $attempt=>$input) {
                $result = $this->postFinance('/finance/store', $input);
                $result->assertRedirect();
                if ($attempt === 0 && $collect) {
                    self::assertSame(lang('Finance.collectedAtIssue',['200.00 ILS',$terms['initial_payment_amount'].' ILS',$full ? '0.00 ILS' : '125.00 ILS']),session()->getFlashdata('success'));
                }
                if ($attempt === 1) {
                    self::assertSame(lang($collect ? 'Finance.checkoutAlreadyRecorded' : 'Finance.settlementReplay'),session()->getFlashdata('success'));
                }
                $invoices = $rows('finances');
                self::assertCount(1,$invoices);
                self::assertNull($invoices[0]['examination_id']);
                self::assertSame($full ? '0.00' : ($collect ? '125.00' : '200.00'),$invoices[0]['balance_due']);
                self::assertSame($collect ? [$terms['initial_payment_amount']] : [],array_column($rows('finance_payments'),'amount'));
                if ($full) {
                    self::assertSame($terms['paid_date'], $invoices[0]['paid_date']);
                    self::assertSame([$terms['paid_date']], array_column($rows('finance_payments'),'payment_date'));
                }
                $lines = $rows('clinical_charge_lines');
                self::assertSame($exams,array_map('intval',array_column($lines,'examination_id')));
                self::assertSame([$invoices[0]['id'],$invoices[0]['id']],array_column($lines,'finance_id'));
            }
        } finally {
            $config->enabled = $previous;
            $this->db->table('finance_checkout_requests')->where('clinic_id',$this->clinic)->delete();
        }
    }

    private function salary(string $name,string $status,string $paid): array
    {
        $response=$this->postFinance('/finance/expenses/store',['counterparty_name'=>$name,'expense_category'=>'salaries','amount_original'=>'1000.00','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash','payment_status'=>$status,'amount_paid'=>$paid,'transaction_date'=>'2026-11-01','paid_date'=>'2026-11-02','due_date'=>date('Y-m-d', strtotime('+1 day'))]);
        $response->assertRedirect();
        $row=$this->db->table('finances')->where('clinic_id', $this->clinic)
            ->where('BINARY counterparty_name = BINARY ' . $this->db->escape($name), null, false)->get()->getRowArray();
        self::assertNotEmpty($row, 'Registered expense writer must persist the synthetic salary. '
            . json_encode([session()->getFlashdata('error'), session()->getFlashdata('errors')]));
        return $row;
    }

    public static function initialSalaryStates(): iterable
    {
        yield 'unpaid' => ['pending', '0.00', 1000.0, 0];
        yield 'partial' => ['partial', '400.00', 600.0, 1];
        yield 'paid' => ['paid', '1000.00', 0.0, 1];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('initialSalaryStates')]
    public function testSalaryInitialStatesPersistWithDatedReceipts(string $status, string $paid, float $due, int $count): void
    {
        $row = $this->salary('Synthetic ' . $status, $status, $paid);
        self::assertSame($status, $row['payment_status']);
        self::assertSame($due, (float) $row['balance_due']);
        if ($status === 'paid') {
            self::assertNull($row['due_date']);
        }
        $payments = $this->db->table('finance_payments')
            ->where(['clinic_id' => $this->clinic, 'finance_id' => $row['id']])->get()->getResultArray();
        self::assertCount($count, $payments);
        if ($count) {
            self::assertSame((float) $paid, (float) $payments[0]['amount']);
            self::assertSame('2026-11-02', $payments[0]['payment_date']);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['4.11','1.14','4.10','-0.01'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['4.13','1.15','4.14','0.01'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['3.60','1.00','3.60','0.00'])]
    public function testInitialExpenseConversionEvidence(string $entered, string $derived, string $back, string $delta): void
    {
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','finance_payments','activity_logs','finance_settlement_requests']);
        foreach (['create','update'] as $action) {
            $base = ['counterparty_name'=>"Synthetic $action",'expense_category'=>'salaries','currency'=>'USD',
                'exchange_rate'=>'3.60','amount_original'=>'100','payment_method'=>'cash','transaction_date'=>'2026-11-01'];
            $url = '/finance/expenses/store';
            $post = ['amount_paid'=>$entered,'payment_status'=>'partial','paid_date'=>'2026-11-03'] + $base;
            if ($action === 'update') {
                $this->postFinance($url, $base)->assertRedirect();
                $id = (int)$reader->table('finances')->where(['clinic_id'=>$this->clinic,
                    'counterparty_name'=>$base['counterparty_name']])->get()->getRow('id');
                $wire = (new \App\Services\FinanceSettlementRequestService($this->db))
                    ->issue($this->clinic, $this->actor, 'update', [$id]);
                $post += array_intersect_key($wire, array_flip(['request_key','settlement_revision']));
                $url = "/finance/$id/update";
            }
            $before = $snapshot();
            $hit = false;
            $fail = function ($query) use (&$hit) {
                $sql = str_replace('`', '', (string)$query);
                if (stripos($sql, 'INSERT INTO activity_logs') !== false && str_contains($sql, 'initial_expense_payment')) {
                    $hit = $this->db->transDepth === 1;
                    throw new \RuntimeException('Synthetic audit failure');
                }
            };
            \CodeIgniter\Events\Events::on('DBQuery', $fail);
            try {
                $this->postFinance($url, $post)->assertRedirect();
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery', $fail);
            }
            self::assertTrue($hit);
            self::assertSame($before, $snapshot());
            $this->postFinance($url, $post)->assertRedirect();
            $after = $snapshot();
            self::assertCount(count($before[1])+1, $after[1]);
            $payment = end($after[1]);
            $bill = end($after[0]);
            self::assertSame($entered, $payment['amount']);
            self::assertSame($derived, $payment['amount_original']);
            self::assertSame($entered, $bill['amount_paid']);
            self::assertSame(number_format(360 - (float)$entered, 2, '.', ''), $bill['balance_due']);
            $event = $reader->table('activity_logs')->where(['clinic_id'=>$this->clinic,'action'=>$action,
                'entity_type'=>'finance','entity_id'=>$bill['id']])->get()->getRowArray();
            $proof = json_decode($event['metadata'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame((int)$payment['id'], $proof['receipt_id']);
            self::assertSame('ILS', $proof['booked_currency']);
            self::assertSame(['entered_base_amount'=>$entered,'base_currency'=>'ILS','derived_original_amount'=>$derived,
                'original_currency'=>'USD','exchange_rate'=>'3.600000','reconverted_base_amount'=>$back,
                'reconverted_minus_entered_base'=>$delta], $proof['initial_expense_payment']);
            if ($action === 'update') {
                $this->postFinance($url, $post)->assertRedirect();
                self::assertSame($after, $snapshot());
            }
        }
        $reader->close();
    }

    public function testPaidQuickRentProtectsDescriptionAndSavesNotesOnce(): void
    {
        $terms = ['transaction_type'=>'expense', 'expense_category'=>'rent', 'amount_original'=>'41.25',
            'currency'=>'ILS', 'payment_method'=>'cash', 'transaction_date'=>'2026-11-01',
            'counterparty_name'=>'', 'description'=>''];
        $this->postFinance('/finance/expenses/store', $terms + [
            'source_modal'=>'studio_finance_expense', 'quick_expense'=>'1', 'payment_status'=>'paid',
            'request_key'=>bin2hex(random_bytes(24)),
        ])->assertRedirect();
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','finance_payments','activity_logs','finance_settlement_requests']);
        $before = $snapshot();
        self::assertCount(1, $before[0]);
        self::assertCount(1, $before[1]);
        $bill = $before[0][0];
        self::assertSame(['paid','41.25','0.00'], [$bill['payment_status'],$bill['amount_paid'],$bill['balance_due']]);
        $id = (int)$bill['id'];
        $issue = fn () => array_intersect_key(
            (new \App\Services\FinanceSettlementRequestService($this->db))->issue($this->clinic,$this->actor,'update',[$id]),
            array_flip(['request_key','settlement_revision']));
        $page = $this->retryPage("/finance/$id/edit");
        self::assertStringContainsString(lang('Finance.expenseHistoryHelp'), $page);
        self::assertStringContainsString('name="expense_notes_only" value="1"', $page);
        self::assertStringNotContainsString('name="description"', $page);
        $url = "/finance/$id/update";
        $post = ['expense_notes_only'=>'1', 'notes'=>'Office rent'] + $issue();
        $stale = $issue() + $post;
        foreach (['description'=>'Rewrite', 'service_details'=>'Rewrite', 'amount_original'=>'51.25'] as $field=>$value) {
            $this->postFinance($url, [$field=>$value] + $post)->assertRedirect();
            self::assertSame($before, $snapshot());
        }
        $this->postFinance($url, $post)->assertRedirect();
        $after = $snapshot();
        self::assertSame('Office rent', $after[0][0]['notes']);
        self::assertSame($before[1], $after[1]);
        foreach (array_diff_key($bill, array_flip(['updated_at','notes'])) as $key=>$value) {
            self::assertSame($value, $after[0][0][$key], $key);
        }
        self::assertCount(count($before[2])+1, $after[2]);
        $audit = end($after[2]);
        self::assertSame(['update','finance',$id], [$audit['action'],$audit['entity_type'],(int)$audit['entity_id']]);
        $proof = json_decode($audit['metadata'],true,flags:JSON_THROW_ON_ERROR);
        foreach (['total_amount','amount_paid','payment_status','paid_date','expense_category'] as $field) {
            self::assertSame($bill[$field], $proof['finance_before'][$field]);
            self::assertSame($bill[$field], $proof['finance_after'][$field]);
        }
        $this->postFinance($url, $post)->assertRedirect();
        self::assertSame(lang('Finance.settlementReplay'), session()->getFlashdata('success'));
        self::assertSame($after, $snapshot());
        $this->postFinance($url, ['notes'=>'Old tab'] + $stale)->assertStatus(409);
        self::assertSame($after, $snapshot());
        self::assertStringContainsString('Office rent', $this->retryPage("/finance/$id/edit"));
    }

    public function testPendingRentAllowsDescriptionUntilPayment(): void
    {
        $base = ['counterparty_name'=>'Synthetic landlord', 'expense_category'=>'rent', 'currency'=>'ILS',
            'amount_original'=>'41.25', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'transaction_date'=>'2026-11-01'];
        $this->postFinance('/finance/expenses/store', $base)->assertRedirect();
        $find = fn () => $this->db->table('finances')->where('clinic_id', $this->clinic)->get()->getRowArray();
        $id = (int)$find()['id'];
        $edit = function (array $fields) use ($base,$id) {
            $wire = (new \App\Services\FinanceSettlementRequestService($this->db))->issue($this->clinic,$this->actor,'update',[$id]);
            $this->postFinance("/finance/$id/update", $fields + $base
                + array_intersect_key($wire,array_flip(['request_key','settlement_revision'])))->assertRedirect();
        };
        $edit(['description'=>'Office rent']);
        $open = $find();
        self::assertSame(['Office rent','pending','0.00','41.25'],
            [$open['description'],$open['payment_status'],$open['amount_paid'],$open['balance_due']]);
        self::assertSame(0, $this->db->table('finance_payments')->where('finance_id',$id)->countAllResults());
        $edit(['description'=>'Office rent','payment_status'=>'paid','amount_paid'=>'41.25','paid_date'=>'2026-11-02']);
        $paid = $find();
        self::assertSame('paid', $paid['payment_status']);
        $edit(['description'=>'Rewritten']);
        self::assertSame($paid, $find());
        $page = $this->retryPage("/finance/$id/edit");
        self::assertStringContainsString('Office rent', $page);
        self::assertStringNotContainsString('name="description"', $page);
    }

    public function testHistoricalRateFirstExpensePaymentOnEditAndReplay(): void
    {
        $base = ['counterparty_name'=>'Historical first receipt','expense_category'=>'salaries',
            'currency'=>'USD','amount_original'=>'100.00','payment_method'=>'cash','transaction_date'=>'2026-11-01'];
        $this->postFinance('/finance/expenses/store', $base + ['exchange_rate'=>'3.46'])->assertRedirect();
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','finance_payments','activity_logs','finance_settlement_requests']);
        $id = (int)$snapshot()[0][0]['id'];
        $this->db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$id])->update([
            'exchange_rate'=>'3.456789','amount'=>'345.68','total_amount'=>'345.68','balance_due'=>'345.68']);
        $wire = (new \App\Services\FinanceSettlementRequestService($this->db))->issue($this->clinic,$this->actor,'update',[$id]);
        $post = $base + ['exchange_rate'=>'','amount_paid'=>'4.13','payment_status'=>'partial','paid_date'=>'2026-11-03']
            + array_intersect_key($wire,array_flip(['request_key','settlement_revision']));
        $before = $snapshot();
        self::assertSame([], $before[1]);
        self::assertSame('0.00', $before[0][0]['amount_paid']);
        $this->postFinance("/finance/$id/update", $post)->assertRedirect();
        $after = $snapshot();
        self::assertCount(1, $after[1]);
        $bill = $after[0][0];
        $receipt = $after[1][0];
        self::assertSame('USD', $bill['currency']);
        self::assertSame('USD', $receipt['currency']);
        self::assertSame(['3.456789','345.68','4.13','341.55'],
            [$bill['exchange_rate'],$bill['total_amount'],$bill['amount_paid'],$bill['balance_due']]);
        self::assertSame([$id,'3.456789','4.13','1.19'],
            [(int)$receipt['finance_id'],$receipt['exchange_rate'],$receipt['amount'],$receipt['amount_original']]);
        // Integer cents and millionths, independent of the application's floating-point conversion.
        $original = intdiv(413 * 1000000 + intdiv(3456789, 2), 3456789);
        $back = intdiv($original * 3456789 + 500000, 1000000);
        self::assertSame([119,411,-2], [$original,$back,$back-413]);
        self::assertCount(count($before[2])+1, $after[2]);
        $audit = end($after[2]);
        self::assertSame(['update','finance',$id], [$audit['action'],$audit['entity_type'],(int)$audit['entity_id']]);
        $proof = json_decode($audit['metadata'],true,flags:JSON_THROW_ON_ERROR);
        self::assertSame((int)$receipt['id'], $proof['receipt_id']);
        self::assertSame(['entered_base_amount'=>'4.13','base_currency'=>'ILS','derived_original_amount'=>'1.19',
            'original_currency'=>'USD','exchange_rate'=>'3.456789','reconverted_base_amount'=>'4.11',
            'reconverted_minus_entered_base'=>'-0.02'], $proof['initial_expense_payment']);
        $this->postFinance("/finance/$id/update", $post)->assertRedirect();
        self::assertSame(lang('Finance.settlementReplay'), session()->getFlashdata('success'));
        self::assertSame($after, $snapshot());
        $reader->close();
    }

    public function testConvertedExpenseAndItsInitialReceiptUseThePostedTaxBasis(): void
    {
        $this->postFinance('/finance/expenses/store', [
            'counterparty_name' => 'Synthetic converted salary', 'expense_category' => 'salaries',
            'amount_original' => '1.04', 'currency' => 'USD', 'exchange_rate' => '3.60',
            'tax_percentage' => '10', 'payment_method' => 'cash', 'payment_status' => 'paid',
            'amount_paid' => '4.11', 'transaction_date' => '2026-11-01', 'paid_date' => '2026-11-02',
        ])->assertRedirect();

        $bill = $this->db->table('finances')->where('clinic_id', $this->clinic)->get()->getRowArray();
        self::assertNotEmpty($bill);
        // 104 cents × 3.60 rounds to 374 cents. Tax rounds separately to 37 cents.
        self::assertSame('3.74', $bill['amount']);
        self::assertSame('0.37', $bill['tax_amount']);
        self::assertSame('4.11', $bill['total_amount']);
        self::assertSame('0.00', $bill['balance_due']);
        $payments = $this->db->table('finance_payments')
            ->where(['clinic_id' => $this->clinic, 'finance_id' => $bill['id']])->get()->getResultArray();
        self::assertCount(1, $payments);
        self::assertSame('4.11', $payments[0]['amount']);
        self::assertSame('4.11', $bill['amount_paid']);
        self::assertSame('USD', $payments[0]['currency']);
        self::assertSame('1.14', $payments[0]['amount_original']);
        self::assertSame('3.600000', $payments[0]['exchange_rate']);
        // The derived foreign cents do not reconstruct the booked cash. The audit records this difference.
        self::assertSame(4.10, \App\Models\FinanceModel::convertedAmount(
            (float) $payments[0]['amount_original'], (float) $payments[0]['exchange_rate']
        ));
    }

    public function testSalaryStatementSelectionSurvivesModalRefreshButCannotPayRenamedBill(): void
    {
        $bill = $this->salary('Selection A', 'pending', '0.00');
        $id = (int) $bill['id'];
        $this->login();
        $tag = fn(string $name) => \App\Services\FinanceStatementReadService::salaryTag($this->clinic, $name);
        $original = $tag('Selection A');
        $this->withSession(session()->get())->get('/finance/'.$id.'?salary_group='.$original)
            ->assertSeeInField('salary_group', $original);
        $issue = function () use ($id): array {
            $response = $this->withSession(session()->get())->get('/finance/settlement-context?operation=payment&targets='.$id);
            $response->assertOK();
            return array_intersect_key(json_decode($response->getJSON(), true, flags: JSON_THROW_ON_ERROR)['context'],
                array_flip(['request_key', 'settlement_revision']));
        };
        $opened = $issue();
        $writer = \Config\Database::connect('tests', false);
        try {
            self::assertTrue($writer->table('finances')->where(['clinic_id'=>$this->clinic, 'id'=>$id])
                ->update(['counterparty_name'=>'Selection B']));
        } finally {
            $writer->close();
        }
        $refreshed = $issue();
        $terms = ['amount'=>'1000.00','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash',
            'liquidity_account'=>'safe_cash','payment_date'=>'2026-11-03'];
        $post = fn(array $context, string $selection) => $this->postFinance('/finance/'.$id.'/payments',
            $terms + $context + ['salary_group'=>$selection]);
        $snapshot = fn() => array_map(fn($table) => $this->db->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','finance_payments','finance_settlement_requests','activity_logs']);
        $before = $snapshot();
        foreach ([$opened, $refreshed] as $context) {
            $response = $post($context, $original);
            $response->assertStatus(409);
            self::assertSame('SETTLEMENT_STALE', json_decode($response->getJSON(), true)['error']);
            self::assertSame($before, $snapshot());
        }
        $expired = $tag('Selection B');
        session()->remove('statement_salary_secret');
        $post($refreshed, $expired)->assertStatus(409);
        self::assertSame($before, $snapshot());
        $fresh = $tag('Selection B');
        self::assertTrue(json_decode($post($refreshed, $fresh)->getJSON(), true)['success']);
        $paid = $snapshot();
        self::assertCount(count($before[1]) + 1, $paid[1]);
        self::assertSame(0.0, (float) $this->db->table('finances')->where('id', $id)->get()->getRow('balance_due'));
        session()->remove('statement_salary_secret');
        self::assertTrue(json_decode($post($refreshed, $fresh)->getJSON(), true)['request_replayed']);
        self::assertSame($paid, $snapshot());
    }

    public function testSalaryRemainingPaymentAndReplayUseRegisteredRoutes(): void
    {
        $row=$this->salary('Synthetic partial settlement','partial','400.00');$id=(int)$row['id'];
        $this->login();
        $context=$this->withSession(session()->get())->get('/finance/settlement-context?operation=payment&targets='.$id);
        $context->assertOK();$wire=json_decode($context->getJSON(),true,512,JSON_THROW_ON_ERROR)['context'];
        $terms=['amount'=>'600.00','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash','liquidity_account'=>'safe_cash','payment_date'=>'2026-11-03','notes'=>'Synthetic salary final']+array_intersect_key($wire,array_flip(['request_key','settlement_revision']));
        $first=$this->postFinance('/finance/'.$id.'/payments',$terms);
        self::assertTrue(json_decode($first->getJSON(),true)['success']??false);
        $this->changeBaseToUsd();
        $retry=$this->postFinance('/finance/'.$id.'/payments',$terms);
        self::assertTrue(json_decode($retry->getJSON(),true)['request_replayed']??false);
        $paid=$this->db->table('finances')->where('id',$id)->get()->getRowArray();
        self::assertSame('paid',$paid['payment_status']);self::assertSame(0.0,(float)$paid['balance_due']);
        $payments=$this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'finance_id'=>$id])->get()->getResultArray();
        self::assertCount(2,$payments);self::assertSame(1000.0,array_sum(array_map('floatval',array_column($payments,'amount'))));
    }

    private function changeBaseToUsd(): void
    {
        $change = (new \App\Services\ClinicSchedulingConfigurationService($this->db))->configureSystem(
            $this->clinic, ['timezone' => 'Asia/Hebron', 'currency' => 'USD'], $this->actor
        );
        self::assertTrue($change['success'], json_encode($change));
        \Config\Services::resetSingle('settings');
        $this->login();
    }

    public function testLinkedRefundVoidAndClosePreserveBookedReceiptProofAndReplay(): void
    {
        $this->db->table('finances')->insert([
            'clinic_id' => $this->clinic, 'patient_id' => $this->patient,
            'transaction_id' => 'REV' . bin2hex(random_bytes(7)), 'transaction_type' => 'invoice',
            'amount' => 1, 'total_amount' => 1, 'amount_original' => 1, 'currency' => 'ILS', 'exchange_rate' => 1,
            'amount_paid' => 0, 'balance_due' => 1, 'payment_status' => 'pending', 'payment_method' => 'cash',
            'transaction_date' => '2026-11-01', 'created_at' => '2026-11-01 10:00:00', 'created_by' => $this->actor,
        ]);
        $id = (int) $this->db->insertID();
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $url = '/finance/' . $id;
        $terms = ['currency' => 'ILS', 'exchange_rate' => '1', 'payment_method' => 'cash',
            'liquidity_account' => 'safe_cash', 'payment_date' => '2026-11-03'];
        $history = [];
        $post = function ($operation, $suffix, $fields, $amount) use ($id, $requests, $url, &$history) {
            $wire = $requests->issue($this->clinic, $this->actor, $operation, [$id]);
            if ($operation === 'refund') {
                \App\Libraries\SettlementReview::rememberNonDocumentRefund($id, (string) $wire['request_key']);
            }
            $input = $fields + array_intersect_key($wire, array_flip(['request_key', 'settlement_revision']));
            if ($operation !== 'payment') {
                $reasonKey = $operation === 'close_balance' ? 'reason' : 'notes';
                foreach (['', " 	 ", "\u{200B}", ['invalid']] as $emptyReason) {
                    $this->postFinance($url . $suffix, [$reasonKey => $emptyReason] + $input)
                        ->assertJSONFragment(['success'=>false, 'message'=>lang('Finance.correctionReasonRequired')]);
                    self::assertSame(0, $this->db->table('finance_settlement_requests')
                        ->where('request_key', $wire['request_key'])->countAllResults());
                }
            }
            if (in_array($operation, ['payment', 'refund'], true)) {
                $snapshot = fn () => [
                    $this->db->table('finances')->where('id', $id)->get()->getRowArray(),
                    $this->db->table('finance_payments')->where('finance_id', $id)->orderBy('id')->get()->getResultArray(),
                    $this->db->table('finance_settlement_requests')->where([
                        'clinic_id' => $this->clinic, 'request_key' => $wire['request_key'],
                    ])->countAllResults(),
                ];
                $before = $snapshot();
                self::assertSame(0, $before[2]);
                foreach (['31/02/2026', '2026-02-31', 'tomorrow', ''] as $badDate) {
                    $bad = ['payment_date' => $badDate] + $input;
                    $rejected = json_decode($this->postFinance($url . $suffix, $bad)->getJSON(), true);
                    self::assertFalse($rejected['success']);
                    self::assertSame(lang('Finance.invalidSettlementDate'), $rejected['message']);
                    self::assertSame($before, $snapshot(), 'Invalid date must leave the same request available for correction.');
                }
            }
            $json = json_decode($this->postFinance($url . $suffix, $input)->getJSON(), true);
            self::assertTrue($json['success'] ?? false, json_encode($json));
            $history[] = [$suffix, $input, $json['settlement_result']];
            $receipt = $json['settlement_result']['receipts']['finance'][0];
            self::assertSame($amount, (float) $receipt['amount']);
            $audit = $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'finance',
                'entity_id' => $id, 'action' => $operation === 'close_balance' ? 'write_off' : $operation])->get()->getRowArray();
            $proof = json_decode($audit['metadata'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('ILS', $proof['booked_currency']);
            self::assertSame((int) $receipt['id'], $proof['receipt_id']);
            $stored = $this->db->table('finance_payments')->where(['finance_id' => $id, 'id' => $receipt['id']])->get()->getRowArray();
            self::assertSame($amount, (float) $stored['amount_original']);
            self::assertSame($amount, (float) $stored['amount']);
            self::assertSame('ILS', $stored['currency']);
            self::assertSame(1.0, (float) $stored['exchange_rate']);
            if ($operation !== 'payment') {
                self::assertSame('web', $proof['audit_context']['channel']);
                self::assertSame($input[$reasonKey], $proof['reason']);
                self::assertSame($proof['reason'], $stored['notes']);
                self::assertSame($stored['payment_date'], $proof['payment_date']);
                self::assertSame($wire['facts']['due'], $proof['due_before']);
                self::assertSame(['refund'=>'0.80', 'void'=>'1.00', 'close_balance'=>'0.00'][$operation], $proof['due_after']);
                self::assertGreaterThan(0, $proof['settlement_request_id']);
            }
            if (in_array($operation, ['refund', 'void'], true)) {
                self::assertSame((int) $stored['related_payment_id'], $proof['related_payment_id']);
                self::assertSame((int) $history[0][2]['receipts']['finance'][0]['id'], (int) $stored['related_payment_id']);
            }
            if ($operation !== 'close_balance') {
                $parent = $this->db->table('finances')->where('id', $id)->get()->getRowArray();
                $due = ['payment' => 70, 'refund' => 80, 'void' => 100][$operation];
                self::assertSame($due, (int) round(100 * $parent['balance_due']));
                self::assertSame(100 - $due, (int) round(100 * $parent['amount_paid']));
            }
            self::assertNotNull($this->db->table('finance_settlement_requests')->where('request_key', $wire['request_key'])->get()->getRow('completed_at'));
            return (int) $receipt['id'];
        };
        $payment = $post('payment', '/payments', ['amount' => '0.30'] + $terms, 0.30);
        $refund = $post('refund', '/payments/refund', ['related_payment_id' => $payment, 'amount' => '0.10', 'notes' => 'Money returned'] + $terms, 0.10);
        $preview = fn () => $requests->issue($this->clinic, $this->actor, 'void', [$id])['reversible'];
        self::assertSame([], $preview());
        $denied = $requests->issue($this->clinic, $this->actor, 'void', [$id]);
        $this->postFinance("$url/payments/$payment/void", ['notes'=>'Old receipt']
            + array_intersect_key($denied, array_flip(['request_key','settlement_revision'])))->assertJSONFragment(['success'=>false]);
        self::assertSame(0, $this->db->table('finance_payments')->where(['finance_id'=>$id,'type'=>'void'])->countAllResults());
        $this->grantReceiptExtension();
        self::assertSame([$payment => ['amount'=>'0.20', 'date'=>'2026-11-03', 'method'=>lang('Finance.cash')]], $preview());
        $today = static fn () => (new \DateTimeImmutable('now', new \DateTimeZone(settings()->get('timezone', 'Asia/Hebron'))))->format('Y-m-d');
        $day = $today();
        $void = $post('void', '/payments/' . $payment . '/void', ['notes' => 'Entered twice'], 0.20);
        $voidDate = $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'id'=>$void])
            ->get()->getRow('payment_date');
        self::assertContains($voidDate, [$day, $today()]);
        $posting = fn() => (new \App\Services\FinanceCashReadService($this->db))
            ->ledger($this->clinic, null, '2099-12-31');
        $ledger = $posting();
        self::assertCount(3, $ledger['rows']);
        $events = array_column($ledger['rows'], null, 'id');
        foreach ([
            $payment => ['payment', '2026-11-03', 30],
            $refund => ['refund', '2026-11-03', -10],
            $void => ['void', $voidDate, -20],
        ] as $receiptId => [$type, $date, $cents]) {
            self::assertArrayHasKey($receiptId, $events);
            $event = $events[$receiptId];
            self::assertSame([$id, 'invoice_settlement', $type, $date, 'cash', 'safe_cash', 'ILS', 'ILS', $cents],
                [$event['finance_id'], $event['event_source'], $event['event_type'], $event['report_date'],
                    $event['payment_method'], $event['liquidity_account'], $event['currency'], $event['base_currency'],
                    (int) round($event['signed_amount_base'] * 100)]);
        }
        foreach (['inflow_total'=>30,'outflow_total'=>30,'net_total'=>0] as $key=>$expected) {
            self::assertIsNumeric($ledger['summary'][$key]);
            self::assertSame($expected, (int) round(100 * $ledger['summary'][$key]));
        }
        foreach ([1 => ['amount'=>'0.11'], 2 => ['notes'=>'Changed void terms']] as $index=>$change) {
            [$suffix,$input] = $history[$index];
            $conflict = $this->postFinance($url . $suffix, $change + $input);
            $conflict->assertStatus(409);
            $conflict->assertJSONFragment(['success'=>false, 'error'=>'SETTLEMENT_IDENTITY_CONFLICT']);
            self::assertSame($ledger['rows'], $posting()['rows']);
        }
        // Reconcile from a new GET without relying on a client acknowledgement.
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $page = $this->withSession($_SESSION)->get($url.'?review=payments');
            $page->assertStatus(200);
            $html = $page->response()->getBody();
            self::assertStringContainsString('id="payment-history" tabindex="-1" autofocus', $html);
            self::assertStringContainsString('?review=payments#payment-history', html_entity_decode($html));
            self::assertStringContainsString(lang('Studio.financeCheckHistory', [], $locale), $html);
            self::assertSame(1, substr_count($html, 'id="receipt-'.$void.'"'));
            self::assertStringNotContainsString('data-finance-void-payment="'.$payment.'"', $html);
        }
        self::assertSame(1, $this->db->table('finance_payments')->where([
            'clinic_id'=>$this->clinic, 'finance_id'=>$id, 'related_payment_id'=>$payment, 'type'=>'void',
        ])->countAllResults());
        self::assertSame([], $preview());
        $beforeClose = $ledger['summary'];
        $type = $this->db->query("SHOW COLUMNS FROM finance_payments LIKE 'type'")->getRow('Type');
        if (str_starts_with($type, 'enum(') && !str_contains($type, "'adjustment'")) {
            $wire = $requests->issue($this->clinic, $this->actor, 'close_balance', [$id]);
            $this->postFinance($url . '/close-balance', array_intersect_key($wire, array_flip(['request_key', 'settlement_revision'])))
                ->assertJSONFragment(['success'=>false, 'message'=>lang('Finance.correctionReasonRequired')]);
            $response = $this->postFinance($url . '/close-balance', ['reason' => 'Synthetic'] +
                array_intersect_key($wire, array_flip(['request_key', 'settlement_revision'])));
            self::assertFalse(json_decode($response->getJSON(), true)['success']);
            self::assertSame(0, $this->db->table('finance_settlement_requests')->where('request_key', $wire['request_key'])->countAllResults());
            self::assertSame(1.0, (float) $this->db->table('finances')->where('id', $id)->get()->getRow('balance_due'));
        } else {
            $post('close_balance', '/close-balance', ['reason' => 'Synthetic'], 1.0);
        }
        $afterClose = $posting()['summary'];
        foreach (['inflow_total', 'outflow_total', 'net_total'] as $field) {
            self::assertSame($beforeClose[$field], $afterClose[$field]);
        }
        $this->changeBaseToUsd();
        foreach ($history as [$suffix, $input, $original]) {
            $retry = json_decode($this->postFinance($url . $suffix, $input)->getJSON(), true);
            self::assertTrue($retry['request_replayed'] ?? false);
            self::assertSame($original, $retry['settlement_result']);
        }
        self::assertSame(count($history), $this->db->table('finance_payments')->where('finance_id', $id)->countAllResults());
        $closed = count($history) === 4;
        self::assertSame((int) $closed, $this->db->table('finance_payments')
            ->where(['finance_id' => $id, 'type' => 'adjustment', 'liquidity_account' => null])->countAllResults());
        self::assertSame((int) $closed, $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic,
            'entity_type' => 'finance', 'entity_id' => $id, 'action' => 'write_off'])->countAllResults());
        self::assertSame($closed ? 0.0 : 1.0, (float) $this->db->table('finances')->where('id', $id)->get()->getRow('balance_due'));

        // ILS 1.01 books as USD 0.25. Inverting that rounded booking would lose one agora.
        $this->postFinance('/finance/store', [
            'patient_id'=>$this->patient, 'transaction_type'=>'invoice', 'service_type'=>'consultation',
            'transaction_date'=>'2026-11-01', 'description'=>'Synthetic FX void', 'payment_method'=>'cash',
            'amount_original'=>'1.00', 'currency'=>'USD', 'exchange_rate'=>'1.00',
        ])->assertRedirect();
        $fxId = (int) $this->db->table('finances')->where(['clinic_id'=>$this->clinic,
            'transaction_type'=>'invoice', 'currency'=>'USD'])->get()->getRow('id');
        self::assertGreaterThan(0, $fxId);
        $fxPost = function (string $operation, string $suffix, array $fields = []) use ($requests, $fxId): array {
            $wire = $requests->issue($this->clinic, $this->actor, $operation, [$fxId]);
            $input = $fields + array_intersect_key($wire, array_flip(['request_key', 'settlement_revision']));
            if ($operation !== 'payment') $input['notes'] = 'Synthetic ' . $operation;
            if ($operation === 'refund') {
                \App\Libraries\SettlementReview::rememberNonDocumentRefund($fxId, $wire['request_key']);
            }
            $path = "/finance/$fxId/payments" . $suffix;
            $result = json_decode($this->postFinance($path, $input)->getJSON(), true);
            self::assertTrue($result['success'] ?? false, json_encode($result));
            if ($operation === 'void') {
                $retry = json_decode($this->postFinance($path, $input)->getJSON(), true);
                self::assertTrue($retry['request_replayed'] ?? false);
                self::assertSame($result['settlement_result'], $retry['settlement_result']);
            }
            return $result['settlement_result']['receipts']['finance'][0];
        };
        $fxTerms = ['amount_original'=>'1.01', 'exchange_rate'=>'0.25'] + $terms;
        $paid = $fxPost('payment', '', $fxTerms);
        $reversed = $fxPost('void', "/{$paid['id']}/void");
        self::assertSame((int) $paid['id'], (int) $reversed['related_payment_id']);
        $rows = $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic, 'finance_id'=>$fxId])
            ->orderBy('id')->get()->getResultArray();
        self::assertSame(['payment', 'void'], array_column($rows, 'type'));
        foreach ($rows as $row) {
            self::assertSame(['ILS', '1.01', '0.250000', '0.25'],
                [$row['currency'], $row['amount_original'], $row['exchange_rate'], $row['amount']]);
        }
        $fxEvents = array_column($posting()['rows'], null, 'id');
        $in = $fxEvents[$paid['id']];
        $out = $fxEvents[$reversed['id']];
        self::assertSame(['USD', 'USD'], [$in['base_currency'], $out['base_currency']]);
        self::assertSame(0.0, $in['signed_amount_base'] + $out['signed_amount_base']);
        self::assertSame(0.0, $in['amount_original'] - $out['amount_original']);

        // New cash cannot make the fully reversed receipt eligible again.
        $second = $fxPost('payment', '', $fxTerms);
        $wire = $requests->issue($this->clinic, $this->actor, 'void', [$fxId]);
        $this->postFinance("/finance/$fxId/payments/{$paid['id']}/void",
            ['notes'=>'Already reversed'] + array_intersect_key($wire, array_flip(['request_key', 'settlement_revision'])))
            ->assertJSONFragment(['success'=>false, 'message'=>lang('Finance.nothingToReverse')]);
        self::assertSame(0, $this->db->table('finance_settlement_requests')->where('request_key', $wire['request_key'])->countAllResults());

        // Explicitly select the remaining receipt even when only one is eligible.
        $returned = $fxPost('refund', '/refund', ['related_payment_id'=>$second['id'], 'amount_original'=>'0.40'] + $fxTerms);
        self::assertSame((int) $second['id'], (int) $returned['related_payment_id']);
        $partial = $fxPost('void', "/{$second['id']}/void");
        self::assertSame(['0.15', '0.60'], [$partial['amount'], $partial['amount_original']]);
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $copy = $this->get("/finance/$fxId/invoice?receipt={$paid['id']}");
            $copy->assertOK();
            $html = $copy->response()->getBody();
            self::assertStringContainsString(lang('Finance.receiptVoided'), $html);
            self::assertStringContainsString('#' . $reversed['id'] . ' · ', $html);
            self::assertStringContainsString('1.01 ILS', $html);
            self::assertStringContainsString('0.75 USD', $html);
            self::assertStringNotContainsString('#' . $partial['id'] . ' ·', $html);
            $other = $this->get("/finance/$fxId/invoice?receipt={$second['id']}")->response()->getBody();
            self::assertStringNotContainsString(lang('Finance.receiptVoided'), $other);
            self::assertStringContainsString(lang('Finance.linkedRefund'), $other);
            self::assertStringContainsString('#' . $returned['id'] . ' · 0.10 USD', $other);
            self::assertStringContainsString(lang('Finance.linkedVoid'), $other);
            self::assertStringContainsString('#' . $partial['id'] . ' · 0.15 USD', $other);
        }
    }

    public function testAdjustmentSchemaAndPersistence(): void
    {
        if (getenv('ADJUSTMENT_FIXTURE') !== 'migration-47' || getenv('PERF_WORKLOAD') !== 'administrator') {
            self::markTestSkipped('Requires administrator/run.py --adjustment on a disposable copy.');
        }
        verifyProviderCopy();
        $db = $this->db;
        $type = fn() => $db->query("SHOW COLUMNS FROM finance_payments LIKE 'type'")->getRow('Type');
        self::assertSame("enum('payment','refund','void')", $type());
        require_once APPPATH . 'Database/Migrations/2026-02-08-000001_UpdateFinancePaymentsTypes.php';
        require_once APPPATH . 'Database/Migrations/2026-02-16-000002_AddAdjustmentTypeToFinancePayments.php';
        // Reproduce a same-connection migration batch without changing the copy's real table.
        $batch = \Config\Database::connect('tests', false);
        $batch->query('CREATE TEMPORARY TABLE finance_payments (id INT PRIMARY KEY) DEFAULT CHARSET=utf8mb4');
        (new \App\Database\Migrations\UpdateFinancePaymentsTypes(\Config\Database::forge($batch)))->up();
        $upgrade = new \App\Database\Migrations\AddAdjustmentTypeToFinancePayments(\Config\Database::forge($batch));
        $upgrade->up();
        $actual = fn() => $batch->query("SHOW COLUMNS FROM finance_payments LIKE 'type'")->getRow('Type');
        self::assertFalse($batch->fieldExists('type', 'finance_payments'));
        self::assertSame($type(), $actual());
        $batch->resetDataCache();
        $upgrade->up();
        self::assertSame("enum('payment','refund','void','adjustment')", $actual());
        $batch->close();
        self::assertSame('2026-02-16-000002', $db->table('migrations')->where('id', 47)->get()->getRow('version'));
        $day = \App\Services\ClinicWorkflowFormatter::forClinic($db, $this->clinic)->currentDate();
        $db->table('finances')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient,
            'transaction_id'=>'ADJ'.bin2hex(random_bytes(7)), 'transaction_type'=>'invoice',
            'amount'=>300, 'total_amount'=>300, 'amount_original'=>300, 'currency'=>'ILS', 'exchange_rate'=>1,
            'amount_paid'=>0, 'balance_due'=>300, 'payment_status'=>'pending', 'payment_method'=>'cash',
            'transaction_date'=>$day, 'created_at'=>$day.' 00:00:00', 'created_by'=>$this->actor,
        ]);
        $id = (int)$db->insertID();
        $requests = new \App\Services\FinanceSettlementRequestService($db);
        $issue = fn(string $op) => array_intersect_key($requests->issue($this->clinic, $this->actor, $op, [$id]),
            array_flip(['request_key','settlement_revision']));
        $url = "/finance/$id";
        helper(['navigation', 'settings']);
        // Recreate the historical diagnostic only inside a rolled-back fixture transaction.
        $db->query("SET SESSION sql_mode = ''");
        self::assertTrue($db->transBegin());
        try {
            $db->table('finance_payments')->insert([
                'clinic_id'=>$this->clinic, 'finance_id'=>$id, 'amount'=>100, 'type'=>'adjustment',
                'currency'=>'ILS', 'amount_original'=>100, 'exchange_rate'=>1,
                'payment_method'=>'cash', 'payment_date'=>$day, 'created_by'=>$this->actor, 'created_at'=>$day.' 00:00:00',
            ]);
            self::assertSame('', $db->table('finance_payments')->where('finance_id', $id)->get()->getRow('type'));
            $db->table('finances')->where('id', $id)->update(['amount_paid'=>100, 'balance_due'=>200, 'payment_status'=>'partial']);
            foreach (['en','ar'] as $locale) {
                service('language')->setLocale($locale);
                $trail = (new \App\Services\MoneyTrailService($db))->forPatient($this->clinic, $this->patient);
                $html = view('components/studio_money_trail', ['money_trail'=>$trail, 'is_rtl'=>$locale === 'ar', 'patient_id'=>0]);
                self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), $html);
                self::assertStringNotContainsString(lang('Finance.providerCurrencyUnavailable'), $html);
                self::assertStringNotContainsString('200.00 ILS', $html);
            }
        } finally {
            $db->transRollback();
            service('language')->setLocale('en');
        }
        // Close-balance always waives the entire remainder. Void the initial payment afterwards.
        $response = $this->postFinance("$url/payments", [
            'amount'=>'200.00', 'currency'=>'ILS', 'payment_method'=>'cash', 'payment_date'=>$day,
        ] + $issue('payment'));
        $response->assertJSONFragment(['success'=>true]);
        $payment = json_decode($response->getJSON(),true)['settlement_result']['receipts']['finance'][0]['id'];
        $close = ['reason'=>'Synthetic write-off'] + $issue('close_balance');
        $snapshot = function () {
            $reader = \Config\Database::connect('tests', false);
            $rows = [];
            foreach (['finances','finance_payments','finance_settlement_requests','activity_logs'] as $table) {
                $rows[$table] = $reader->table($table)->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
            }
            $reader->close();
            return $rows;
        };
        $before = $snapshot();
        foreach (['', 'STRICT_ALL_TABLES'] as $mode) {
            $db->query('SET SESSION sql_mode = ?', [$mode]);
            self::assertSame($mode, $db->query('SELECT @@SESSION.sql_mode AS mode')->getRow('mode'));
            $this->postFinance("$url/close-balance", $close)->assertJSONFragment(['success'=>false]);
            self::assertSame(0, $db->transDepth);
            self::assertSame($before, $snapshot());
            $db->resetTransStatus();
        }
        verifyProviderCopy();
        $db->resetDataCache();
        (new \App\Database\Migrations\AddAdjustmentTypeToFinancePayments(\Config\Database::forge($db)))->up();
        self::assertSame("enum('payment','refund','void','adjustment')", $type());
        self::assertSame('STRICT_ALL_TABLES', $db->query('SELECT @@SESSION.sql_mode AS mode')->getRow('mode'));
        $this->postFinance("$url/close-balance", $close)->assertJSONFragment(['success'=>true,'request_replayed'=>false]);
        $closed = $snapshot();
        self::assertSame('paid', $closed['finances'][0]['payment_status']);
        self::assertSame('0.00', $closed['finances'][0]['balance_due']);
        self::assertSame('300.00', $closed['finances'][0]['amount_paid']);
        self::assertSame(['payment','adjustment'], array_column($closed['finance_payments'], 'type'));
        $cashAtClose = (new \App\Services\FinanceCashReadService($db))->dailyOwnerReceipts($this->clinic,$day)['day']['totals'];
        self::assertSame([20000,0,20000], [$cashAtClose['gross'],$cashAtClose['corrections'],$cashAtClose['net']]);
        $this->postFinance("$url/close-balance", $close)->assertJSONFragment(['request_replayed'=>true]);
        self::assertSame($closed, $snapshot());
        $this->postFinance("$url/payments/$payment/void", ['notes'=>'Synthetic reversal'] + $issue('void'))
            ->assertJSONFragment(['success'=>true]);
        $after = $snapshot();
        self::assertSame(['payment','adjustment','void'], array_column($after['finance_payments'], 'type'));
        $adjustment = $after['finance_payments'][1];
        self::assertSame($closed['finance_payments'][1], $adjustment);
        self::assertSame('100.00', $adjustment['amount']);
        self::assertSame('ILS', $adjustment['currency']);
        self::assertSame((int)$this->actor, (int)$adjustment['created_by']);
        self::assertNull($adjustment['liquidity_account']);
        self::assertSame($close['reason'], $adjustment['notes']);
        self::assertSame('partial', $after['finances'][0]['payment_status']);
        self::assertSame('100.00', $after['finances'][0]['amount_paid']);
        self::assertSame('200.00', $after['finances'][0]['balance_due']);
        $logs = array_values(array_filter($after['activity_logs'], fn($row) => $row['action'] === 'write_off'));
        self::assertCount(1, $logs);
        $audit = json_decode($logs[0]['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame((int)$adjustment['id'], $audit['receipt_id']);
        self::assertSame($close['reason'], $audit['reason']);
        self::assertSame('ILS', $audit['booked_currency']);
        self::assertSame('100.00', $audit['amount_base']);
        self::assertSame((int)$closed['finance_settlement_requests'][1]['id'], $audit['settlement_request_id']);
        self::assertSame('100.00', $audit['due_before']);
        self::assertSame('0.00', $audit['due_after']);
        $reader = \Config\Database::connect('tests', false);
        $cash = (new \App\Services\FinanceCashReadService($reader))->dailyOwnerReceipts($this->clinic,$day)['day']['totals'];
        self::assertSame([20000,20000,0], [$cash['gross'],$cash['corrections'],$cash['net']]);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            service('request')->setLocale($locale);
            service('language')->setLocale($locale);
            $trail = (new \App\Services\MoneyTrailService($reader))->forPatient($this->clinic, $this->patient);
            self::assertSame(100.0, $trail['summary']['net_settled']);
            self::assertSame(200.0, $trail['summary']['balance_due']);
            $html = view('components/studio_money_trail', ['money_trail'=>$trail, 'is_rtl'=>$locale === 'ar', 'patient_id'=>0]);
            $print = $this->withSession(session()->get())->get("$url/invoice");
            $print->assertStatus(200);
            foreach (['netCashReceived'=>0, 'noncashWriteOff'=>100, 'totalSettled'=>100, 'balanceDueLabel'=>200] as $key=>$amount) {
                self::assertStringContainsString('<dt>' . lang('Finance.' . $key) . '</dt><dd><bdi>' . $amount . '.00 ILS</bdi></dd>',
                    $print->response()->getBody());
            }
            foreach (['Finance.noncashWriteOff'=>100, 'Finance.totalSettled'=>100, 'UI.moneyTrailBalanceDue'=>200] as $key=>$amount) {
                self::assertStringContainsString('<dt>' . lang($key) . '</dt><dd><bdi dir="ltr">' . $amount . '.00 ILS</bdi></dd>', $html);
            }
        }
        $reader->close();
    }

    public function testVoidDuplicateRestoresInvoiceAndBlocksUnsupportedExcess(): void
    {
        $day = \App\Services\ClinicWorkflowFormatter::forClinic($this->db, $this->clinic)->currentDate();
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient,
            'transaction_id'=>'DUE'.bin2hex(random_bytes(7)), 'transaction_type'=>'invoice',
            'amount'=>500, 'total_amount'=>500, 'amount_original'=>500, 'currency'=>'ILS', 'exchange_rate'=>1,
            'amount_paid'=>0, 'balance_due'=>500, 'payment_status'=>'pending', 'payment_method'=>'cash',
            'transaction_date'=>$day, 'created_at'=>$day.' 00:00:00', 'created_by'=>$this->actor,
        ]);
        $id = (int)$this->db->insertID();
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $issue = fn(string $op) => array_intersect_key($requests->issue($this->clinic, $this->actor, $op, [$id]),
            array_flip(['request_key','settlement_revision']));
        $due = fn() => (new \App\Services\InvoiceCorrectionService($this->db))->position($this->clinic, $id)['outstanding_cents'];
        $url = "/finance/$id/payments";
        $terms = ['currency'=>'ILS','payment_method'=>'cash','payment_date'=>$day];
        $response = $this->postFinance($url, ['amount'=>'200.00'] + $terms + $issue('payment'));
        $response->assertJSONFragment(['success'=>true]);
        $payment = json_decode($response->getJSON(),true)['settlement_result']['receipts']['finance'][0]['id'];
        self::assertSame(30000, $due());
        $source = ['clinic_id'=>$this->clinic,'finance_id'=>$id,'id'=>$payment];
        $this->db->table('finance_payments')->where($source)->update(['created_by'=>$this->providers[0]]);
        $context = $requests->issue($this->clinic, $this->actor, 'void', [$id]);
        self::assertSame([], $context['reversible']);
        self::assertSame([(int)$payment], $context['ownership_excluded']);
        self::assertArrayHasKey($payment, $requests->issue($this->clinic, $this->actor, 'refund', [$id])['reversible']);
        $page = $this->withSession(session()->get())->get("/finance/$id?correct_receipt=$payment")->getBody();
        self::assertStringContainsString(lang('ReceiptLink.ownDayOnly'), $page);
        self::assertStringNotContainsString('data-finance-void-payment="'.$payment.'"', $page);
        $this->postFinance("$url/$payment/void", ['notes'=>'Other collector'] + $issue('void'))
            ->assertJSONFragment(['success'=>false, 'message'=>lang('ReceiptLink.ownDayOnly')]);
        self::assertSame(30000, $due());
        $this->db->table('finance_payments')->where($source)->update(['created_by'=>$this->actor]);
        $void = ['notes'=>'Entered twice'] + $issue('void');
        $view = $this->db->table('permissions')->where(['module'=>'finance','action'=>'view'])->get()->getRow('id');
        $grant = ['role_id'=>$this->role,'permission_id'=>$view];
        $this->db->table('role_permissions')->where($grant)->delete();
        try {
            $this->withSession(session()->get())->get("/finance/settlement-context?operation=void&targets=$id")->assertStatus(403);
        } finally {
            $this->db->table('role_permissions')->insert($grant + ['granted'=>1]);
        }
        foreach (['role', 'view', 'subscription'] as $loss) {
            // Simulate losing authority after route admission. The denial rolls back this test edit too.
            $locked = false;
            $revoke = function ($query) use (&$locked, $loss, $view) {
                if (!$locked && $this->db->transDepth === 1
                    && str_contains((string)$query, 'SELECT id, permission_id FROM role_permissions WHERE role_id = ')) {
                    $locked = true;
                    if ($loss === 'view') {
                        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$view])->delete();
                    } elseif ($loss === 'subscription') {
                        $this->db->table('clinic_subscriptions')->where('clinic_id',$this->clinic)->update(['status'=>'expired']);
                    } else {
                        $this->db->table('roles')->where(['clinic_id'=>$this->clinic,'id'=>$this->role])->update(['is_active'=>0]);
                    }
                }
            };
            \CodeIgniter\Events\Events::on('DBQuery', $revoke);
            try {
                $this->postFinance("$url/$payment/void", $void)->assertStatus(403);
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery', $revoke);
            }
            self::assertTrue($locked);
            self::assertSame(30000, $due());
        }
        $this->postFinance("$url/$payment/void", $void)->assertJSONFragment(['success'=>true]);
        $this->postFinance("$url/$payment/void", $void)->assertJSONFragment(['request_replayed'=>true]);
        self::assertSame(50000, $due());
        $rows = fn() => $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'finance_id'=>$id])
            ->orderBy('id')->get()->getResultArray();
        self::assertSame(['payment','void'], array_column($rows(), 'type'));
        self::assertSame((int)$payment, (int)$rows()[1]['related_payment_id']);
        $totals = (new \App\Services\FinanceCashReadService($this->db))->dailyOwnerReceipts($this->clinic,$day)['day']['totals'];
        self::assertSame([20000,20000,0,0], [$totals['gross'],$totals['corrections'],$totals['refunds'],$totals['net']]);
        $this->postFinance($url, ['amount'=>'300.00'] + $terms + $issue('payment'))->assertJSONFragment(['success'=>true]);
        self::assertSame(20000, $due());
        $before = $rows();
        $this->postFinance($url, ['amount'=>'250.00'] + $terms + $issue('payment'))->assertJSONFragment(['success'=>false]);
        self::assertSame($before, $rows());
        self::assertSame(20000, $due());
    }

    public function testRefundRequiresAnExactReceiptAndCompatibleOutgoingAccountAfterReplay(): void
    {
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient,
            'transaction_id'=>'REF'.bin2hex(random_bytes(7)), 'transaction_type'=>'invoice',
            'amount'=>500, 'total_amount'=>500, 'amount_original'=>500, 'currency'=>'ILS', 'exchange_rate'=>1,
            'amount_paid'=>0, 'balance_due'=>500, 'payment_status'=>'pending', 'payment_method'=>'cash',
            'transaction_date'=>'2026-11-01', 'created_at'=>'2026-11-01 10:00:00', 'created_by'=>$this->actor,
        ]);
        $id = (int) $this->db->insertID();
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $issue = function ($operation) use ($requests, $id) {
            $wire = array_intersect_key($requests->issue($this->clinic, $this->actor, $operation, [$id]),
                array_flip(['request_key', 'settlement_revision']));
            if ($operation === 'refund') {
                \App\Libraries\SettlementReview::rememberNonDocumentRefund($id, (string) $wire['request_key']);
            }
            return $wire;
        };
        $url = "/finance/$id/payments";
        $terms = ['currency'=>'ILS', 'payment_method'=>'cash', 'payment_date'=>'2026-11-03'];
        $payments = [];
        foreach (['200.00', '50.00'] as $amount) {
            $response = $this->postFinance($url, ['amount'=>$amount] + $terms + $issue('payment'));
            $payments[] = (int) json_decode($response->getJSON(), true)['settlement_result']['receipts']['finance'][0]['id'];
        }

        // Simulate a completed legacy request whose input had neither a reason nor an explicit receipt.
        $wire = $issue('refund');
        $legacy = ['amount'=>'10.00'] + $terms;
        $this->db->transBegin();
        $claim = $requests->claim($this->clinic, $this->actor, 'refund', [$id], $wire, $legacy);
        $result = $requests->complete($claim);
        self::assertTrue($this->db->transCommit());
        $retry = json_decode($this->postFinance($url.'/refund', $legacy + $wire)->getJSON(), true);
        self::assertTrue($retry['request_replayed']);
        self::assertSame($result, $retry['settlement_result']);

        $wire = $issue('refund');
        $fields = ['amount'=>'50.00', 'payment_method'=>'card', 'notes'=>'ردّ المبلغ للمريض'] + $terms + $wire;
        foreach ([[], ['related_payment_id'=>'0'], ['related_payment_id'=>$payments[0].'x'],
            ['related_payment_id'=>[$payments[0]]], ['related_payment_id'=>$payments[1], 'amount'=>'50.01'],
            ['related_payment_id'=>$payments[0], 'liquidity_account'=>'safe_cash'],
            ['related_payment_id'=>$payments[0], 'payment_method'=>'check']] as $invalid) {
            $this->postFinance($url.'/refund', $invalid + $fields)->assertJSONFragment(['success'=>false]);
            self::assertSame(0, $this->db->table('finance_settlement_requests')->where('request_key', $wire['request_key'])->countAllResults());
            self::assertSame(2, $this->db->table('finance_payments')->where('finance_id', $id)->countAllResults());
        }
        $stale = $issue('refund');
        $valid = ['related_payment_id'=>$payments[0], 'liquidity_account'=>'bank'] + $fields;
        $this->postFinance($url.'/refund', $valid)->assertJSONFragment(['success'=>true]);
        $this->postFinance($url.'/refund', $valid)->assertJSONFragment(['request_replayed'=>true]);
        $this->postFinance($url.'/refund', $stale + $valid)->assertJSONFragment(['error'=>'SETTLEMENT_STALE']);
        $row = $this->db->table('finance_payments')->where(['finance_id'=>$id, 'type'=>'refund'])->get()->getRowArray();
        self::assertSame([$payments[0], 'card', 'bank'], [(int) $row['related_payment_id'], $row['payment_method'], $row['liquidity_account']]);
        $context = $requests->issue($this->clinic, $this->actor, 'refund', [$id]);
        self::assertSame('300.00', $context['facts']['due']);
        self::assertSame('150.00', $context['reversible'][$payments[0]]['amount']);
        self::assertSame('50.00', $context['reversible'][$payments[1]]['amount']);
        self::assertSame(1, $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
            'entity_type'=>'finance', 'entity_id'=>$id, 'action'=>'refund'])->countAllResults());
    }

    private function renderedExport(string $html): array
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $forms = $xpath->query('//form[@method="post" and @action="'.base_url('finance/export').'"]');
        self::assertCount(1, $forms);
        $fields = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $forms->item(0)) as $input) {
            $key = $input->getAttribute('name');
            self::assertArrayNotHasKey($key, $fields);
            $fields[$key] = $input->getAttribute('value');
        }
        self::assertNotEmpty($fields[csrf_token()]);
        self::assertSame(\App\Libraries\StudioContext::marker(), $fields['rendered_context']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $fields['export_request']);
        return $fields;
    }

    private function submitExport(array $fields, string $suffix = '')
    {
        // CI randomizes each hidden token. Its underlying cookie stays stable for this session.
        $cookie = (new \ReflectionProperty(service('security'), 'cookie'))->getValue(service('security'));
        try {
            return $this->withSession(session()->get())->withHeaders([
                'Cookie'=>$cookie->getName().'='.$cookie->getValue(),
                'Content-Type'=>'application/x-www-form-urlencoded',
            ])->withBody(http_build_query($fields).$suffix)->postRenderedFields('/finance/export', $fields);
        } finally {
            $this->withBody('')->withHeaders([]);
        }
    }

    public function testFinanceDocumentCsvBatchesAndCleanup(): void
    {
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":true}}',
            'limits_json'=>'{"exports":5,"storage_gb":1}',
        ]);
        $permission = $this->db->table('permissions')->where(['module'=>'finance','action'=>'export'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->login();
        $prefix = bin2hex(random_bytes(5));
        $rows = [];
        for ($i = 0; $i < 1601; ++$i) {
            $rows[] = ['clinic_id'=>$this->clinic,'transaction_id'=>$prefix.$i,'transaction_type'=>'expense',
                'amount'=>100,'total_amount'=>100,'balance_due'=>100,'payment_status'=>'pending',
                'transaction_date'=>'2026-11-01','created_at'=>'2025-01-01 09:00:00','payment_method'=>'cash',
                'created_by'=>$this->actor];
        }
        $this->db->table('finances')->insertBatch($rows);
        unset($rows);
        $this->db->query("UPDATE finances SET description=CONCAT(' =',REPEAT('x',8192)) WHERE clinic_id=?", [$this->clinic]);
        $expected = array_column($this->db->table('finances')->select('id')->where('clinic_id',$this->clinic)
            ->orderBy('id','DESC')->get()->getResultArray(), 'id');
        self::assertCount(1601, $expected);
        $fields = ['rendered_context'=>\App\Libraries\StudioContext::marker(),
            'include_all_events'=>'0','all_history'=>'1','export_request'=>bin2hex(random_bytes(16)),csrf_token()=>csrf_hash()];
        gc_collect_cycles();
        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        $this->submitExport($fields)->assertRedirect();
        $peak = memory_get_peak_usage() - $baseline;
        $file = $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->get()->getRowArray();
        self::assertSame('finance_export', $file['purpose']);
        self::assertSame(0, (int) $file['entity_id']);
        $path = WRITEPATH.'uploads/'.$file['file_path'];
        self::assertSame((int) $file['file_size'], filesize($path));
        self::assertSame($file['file_hash'], md5_file($path));
        fwrite(STDERR, sprintf("Finance CSV bytes %d, incremental PHP peak %d\n", filesize($path), $peak));
        self::assertLessThan(filesize($path), $peak);
        $stream = fopen($path,'rb');
        self::assertSame("\xEF\xBB\xBF", fread($stream, 3));
        $ids = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            if (!isset($headers)) {
                if ($row[0] === 'ID') $headers = $row;
                continue;
            }
            $values = array_combine($headers, $row);
            $ids[] = $values['ID'];
            self::assertSame("' =".str_repeat('x',8192), $values['Description']);
            self::assertSame('UNKNOWN', $values['Booked Currency']);
        }
        fclose($stream);
        self::assertSame(array_map('strval',$expected), $ids);

        $interrupted = static function (): \Generator {
            yield 'partial';
            throw new \RuntimeException('Interrupted');
        };
        $storage = new \App\Services\StorageService();
        try {
            $storage->storeFinanceCsv($interrupted(), $file['original_name'], $this->clinic, 'finance_export');
            self::fail('Incomplete export published');
        } catch (\RuntimeException $error) {
            self::assertSame('Interrupted', $error->getMessage());
        }
        self::assertSame(0, $this->db->transDepth);
        self::assertSame([$path], glob(dirname($path).'/*'));
        self::assertSame($file['file_hash'], md5_file($path));
        self::assertSame(1, $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->countAllResults());
        $this->db->table('finances')->insert(['clinic_id'=>$this->otherClinic,'transaction_id'=>$prefix.'foreign',
            'transaction_type'=>'expense','payment_method'=>'cash','payment_status'=>'pending','amount'=>1,
            'transaction_date'=>'2026-11-01','created_by'=>$this->actor]);
        $foreign = $this->db->insertID();
        $chosen = array_slice($ids,0,601);
        $this->db->table('finances')->where('id',$ids[601])->update(['payment_status'=>'paid']);
        $this->db->table('finances')->where('id',$ids[602])->update(['transaction_date'=>'2026-11-02']);
        $raw = array_merge(array_reverse($chosen),range($foreign,$foreign+9000),$chosen,[$ids[601],$ids[602],PHP_INT_MAX]);
        $selected = ['rendered_context'=>\App\Libraries\StudioContext::marker(),
            'ids'=>implode(',', $raw),'export_request'=>bin2hex(random_bytes(16)),
            'start_date'=>'2026-11-01','end_date'=>'2026-11-01','status'=>'pending','include_all_events'=>'0',csrf_token()=>csrf_hash()];
        foreach (['0','01','1,','1,,2','-1','1x',PHP_INT_MAX.'0'] as $bad) {
            $this->submitExport(['ids'=>$bad]+$selected)->assertStatus(400);
        }
        $this->submitExport($selected)->assertRedirect();
        $this->submitExport($selected)->assertRedirect();
        $this->submitExport(['ids'=>implode(',',array_reverse($raw))]+$selected)->assertRedirect();
        $files = $this->db->table('file_attachments')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        self::assertCount(3,$files);
        $stream = fopen(WRITEPATH.'uploads/'.$files[1]['file_path'],'rb');
        $actual = [];
        while (($line = fgetcsv($stream,0,',','"','')) !== false) {
            if (ctype_digit($line[0] ?? '')) $actual[] = $line[0];
        }
        fclose($stream);
        self::assertSame($chosen,$actual);

    }

    public function testFinanceCsvNativeDenialReplay(): void
    {
        $limits = function (int $monthly, float $gb): void {
            $this->db->table('plans')->where('id',$this->plan)->update([
                'features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":true}}',
                'limits_json'=>json_encode(['exports'=>$monthly,'storage_gb'=>$gb]),
            ]);
        };
        $limits(5, 1);
        $permission = $this->db->table('permissions')->where(['module'=>'finance','action'=>'export'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->login('ar');
        $query = ['start_date'=>'2026-11-01','end_date'=>'2026-11-02','event_q'=>'A+B & "س" <x> = %20','event_direction'=>'out'];
        $form = function () use ($query): array {
            $page = $this->withSession(session()->get())->get('/finance/reports?'.http_build_query($query));
            $page->assertOK();
            $fields = $this->renderedExport($page->response()->getBody());
            foreach ($query as $key=>$value) self::assertSame($value, $fields[$key]);
            return $fields;
        };
        $usage = fn() => (int) $this->db->table('plan_usage')->where([
            'clinic_id'=>$this->clinic,'metric_key'=>'exports',
        ])->get()->getRow('metric_value');
        $blocked = $form();
        $path = WRITEPATH.'uploads/clinic_'.$this->clinic;
        self::assertFileDoesNotExist($path);
        $sentinel = fopen($path, 'xb');
        self::assertIsResource($sentinel);
        fclose($sentinel);
        try {
            $this->submitExport($blocked)->assertStatus(409);
        } finally {
            unlink($path);
        }
        self::assertSame(0, $usage());
        $failed = $this->invoiceSnapshot();
        $this->submitExport($blocked)->assertStatus(409);
        self::assertSame($failed, $this->invoiceSnapshot());
        $first = $form();
        $this->submitExport($first)->assertRedirect();
        $saved = $this->invoiceSnapshot();
        self::assertCount(1, $saved['file_attachments']);
        $this->submitExport($first)->assertRedirectTo(base_url('file/download/'.$saved['file_attachments'][0]['id']));
        self::assertSame($saved, $this->invoiceSnapshot());
        $this->submitExport($form())->assertRedirect();
        $prior = $this->invoiceSnapshot();
        self::assertCount(2, $prior['files']);
        self::assertSame(2, $usage());
        foreach ([[5,1/1073741824],[3,1]] as [$monthly,$gb]) {
            $limits($monthly, $gb);
            $fields = $form();
            foreach ([1,2] as $attempt) {
                try {
                    $this->submitExport($fields)->assertStatus(404);
                } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                    self::assertSame(404, $error->getCode());
                }
                self::assertSame(3, $usage());
                $state = $this->invoiceSnapshot();
                self::assertSame($prior['files'], $state['files']);
                self::assertSame($prior['file_attachments'], $state['file_attachments']);
                if ($attempt === 1) $denied = $state;
                else self::assertSame($denied, $state);
            }
        }
    }

    public function testFinanceCsvRoutesMatchEveryAnalysisPageAndReplay(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":true}}',
            'limits_json'=>'{"exports":10,"storage_gb":1}',
        ]);
        $permission = $this->db->table('permissions')->where(['module'=>'finance','action'=>'export'])->get()->getRowArray();
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission['id'],'granted'=>1]);
        $date = '2026-11-01';
        $filter = ['include_all_events'=>'1','start_date'=>$date,'end_date'=>$date,'event_q'=>'MATCH'];
        $url = '/finance/export';
        $expected = ['in'=>[], 'out'=>[]];
        foreach (['invoice','expense'] as $kind) {
            $ref = 'MATCH'.bin2hex(random_bytes(4));
            $this->db->table('finances')->insert([
                'clinic_id'=>$this->clinic,'transaction_id'=>$ref,'transaction_type'=>$kind,
                'amount'=>100,'total_amount'=>100,'balance_due'=>100,'payment_status'=>'pending',
                'transaction_date'=>$date,'created_at'=>'2025-01-01 09:00:00','payment_method'=>'cash',
                'description'=>" \t=private",'created_by'=>$this->actor,
            ]);
            $id = $this->db->insertID();
            foreach (array_merge(array_fill(0,26,'payment'), ['refund','void']) as $type) {
                $this->db->table('finance_payments')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$id,
                    'amount'=>2,'type'=>$type,'payment_method'=>'cash','payment_date'=>$date,
                    'created_at'=>'2025-01-01 09:00:00','created_by'=>$this->actor,'notes'=>" \t+SUM(1,2)"]);
                $receipt = $this->db->insertID();
                // A void reduces its original side. Only an actual refund changes direction.
                $direction = ($kind === 'invoice') === ($type !== 'refund') ? 'in' : 'out';
                array_unshift($expected[$direction], $ref.($kind === 'invoice' ? ' / PMT-' : ' / EXP-').$receipt);
            }
        }
        $this->login();
        $before = $this->invoiceSnapshot();
        foreach (['GET','HEAD'] as $method) {
            try {
                $this->withSession(session()->get())->call($method, $url)->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
                self::assertSame(404, $e->getCode());
            }
        }
        $token = ['export_request'=>bin2hex(random_bytes(16))];
        try {
            $this->submitExport($filter+$token)->assertStatus(403);
        } catch (\CodeIgniter\Security\Exceptions\SecurityException $e) {
            self::assertSame(403, $e->getCode());
        }
        $token[csrf_token()] = csrf_hash();
        foreach ([[], ['rendered_context'=>str_repeat('0', 64)]] as $stale) {
            $denied = $this->submitExport($filter + $token + $stale);
            $denied->assertStatus(303);
            self::assertSame('/clinic/select', parse_url($denied->getRedirectUrl(), PHP_URL_PATH));
            self::assertSame($before, $this->invoiceSnapshot());
        }
        $token['rendered_context'] = \App\Libraries\StudioContext::marker();
        $this->submitExport($filter+$token, '&event_q=other')->assertStatus(400);
        $docs = ['include_all_events'=>'0']+$token;
        foreach ([[],['start_date'=>$date],['ids'=>'1,,2','all_history'=>'1'],['status'=>'invalid','all_history'=>'1'],
            ['event_direction'=>'in','all_history'=>'1'],['all_history'=>'1','end_date'=>$date]] as $bad) {
            $this->submitExport($bad+$docs)->assertStatus(400);
        }
        foreach ([['end_date'=>''],['start_date'=>'2026-02-30'],['end_date'=>'2026-10-31'],['status'=>'paid'],
            ['event_direction'=>'both'],['event_q'=>[]],['include_all_events'=>'bad'],['ids'=>'1,2'],['all_history'=>'1']] as $bad) {
            $this->submitExport($bad+$filter+$token)->assertStatus(400);
        }
        self::assertSame($before, $this->invoiceSnapshot());
        $read = function ($file): array {
            $stream = fopen(WRITEPATH.'uploads/'.$file['file_path'], 'rb');
            self::assertSame("\xEF\xBB\xBF", fread($stream, 3));
            $rows = [];
            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                if (isset($headers)) $rows[] = array_combine($headers, $row);
                if (in_array($row[0], ['Report Date','ID'], true)) $headers = $row;
            }
            fclose($stream);
            return $rows;
        };
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            foreach ($expected as $direction=>$references) {
                $params = ['event_direction'=>$direction]+$filter;
                $seen = [];
                foreach ([1,2] as $page) {
                    $result = $this->withSession(session()->get())->get('/finance/reports?'.http_build_query(
                        ['event_size'=>25,'event_page'=>$page]+$params));
                    $result->assertOK();
                    $html = html_entity_decode($result->response()->getBody());
                    $rendered = $this->renderedExport($result->response()->getBody());
                    preg_match_all('~>(MATCH[a-f0-9]+ / (?:PMT|EXP)-[0-9]+)</a>~', $html, $matches);
                    array_push($seen, ...$matches[1]);
                }
                self::assertSame($references, $seen);
                $params = $rendered;
                self::assertSame($direction, $params['event_direction']);
                $response = $this->submitExport($params);
                $after = $this->invoiceSnapshot();
                $file = end($after['file_attachments']);
                self::assertIsArray($file);
                $response->assertRedirectTo(base_url('file/download/'.$file['id']));
                self::assertSame('finance_ledger_export', $file['purpose']);
                self::assertSame(0, (int) $file['entity_id']);
                $rows = $read($file);
                self::assertSame($references, array_column($rows, 'Reference'));
                foreach ($rows as $row) {
                    self::assertSame('', $row['Signed Base Amount']);
                    self::assertSame("' \t+SUM(1,2)", $row['Notes']);
                }
                $this->submitExport($params)->assertRedirectTo(base_url('file/download/'.$file['id']));
                self::assertSame($after, $this->invoiceSnapshot());
            }
        }
        $this->withSession(session()->get())->get('/file/download/'.$file['id'])->assertStatus(200);
        $fresh = array_replace($params, ['export_request'=>bin2hex(random_bytes(16))]);
        $this->submitExport($fresh)->assertRedirect();
        $next = $this->invoiceSnapshot();
        $new = end($next['file_attachments']);
        $ledgerUrl = '/file/download/'.$new['id'];
        self::assertNotSame($file['file_path'], $new['file_path']);
        self::assertSame($read($file), $read($new));
        self::assertSame($after['files'], array_intersect_key($next['files'], $after['files']));
        $document = ['include_all_events'=>'0','all_history'=>'1','ids'=>(string)$id,'status'=>'pending']+$token;
        $this->submitExport($document)->assertRedirect();
        $this->submitExport(['start_date'=>$date,'end_date'=>$date,'status'=>'pending']+$docs)->assertRedirect();
        $ranged = $this->invoiceSnapshot();
        $datedFile = end($ranged['file_attachments']);
        self::assertCount(2, $read($datedFile));
        $this->submitExport($document)->assertRedirect();
        $after = $this->invoiceSnapshot();
        self::assertSame($ranged, $after);
        $file = $after['file_attachments'][count($after['file_attachments'])-2];
        self::assertSame('finance_export', $file['purpose']);
        $documentUrl = '/file/download/'.$file['id'];
        $rows = $read($file);
        self::assertSame([(string)$id], array_column($rows, 'ID'));
        self::assertSame("' \t=private", $rows[0]['Description']);
        $this->db->table('plans')->where('id',$this->plan)->update(['features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":false}}']);
        // Each refused request must append exactly one denial and preserve all earlier evidence.
        foreach ([
            fn() => $this->submitExport($document),
            fn() => $this->withSession(session()->get())->get($ledgerUrl),
            fn() => $this->withSession(session()->get())->get($documentUrl),
        ] as $request) {
            try {
                $request()->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
            $denied = $this->invoiceSnapshot();
            $audit = end($denied['plan_audits']);
            self::assertSame('feature_check', $audit['action_key']);
            self::assertSame('PLAN_FEATURE_DISABLED', $audit['reason_code']);
            self::assertSame(['feature'=>'exports.enabled'], json_decode($audit['meta_json'], true, flags: JSON_THROW_ON_ERROR));
            $after['plan_audits'][] = $audit;
            self::assertSame($after, $denied);
        }
        $this->db->table('plans')->where('id',$this->plan)->update(['features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":true}}']);
        foreach ([$ledgerUrl, $documentUrl] as $download) {
            $this->withSession(session()->get())->get($download)->assertStatus(200);
        }
        self::assertSame($after, $this->invoiceSnapshot());
        // Report access alone must not confer export access.
        $this->db->table('role_permissions')->where([
            'role_id' => $this->role, 'permission_id' => $permission['id'],
        ])->delete();
        $this->login();
        $this->withSession(session()->get())->get('/finance/reports')->assertOK();
        $this->submitExport($document)->assertRedirectTo(base_url('/'));
        self::assertSame($after, $this->invoiceSnapshot());

        $this->db->table('role_permissions')->where('role_id', $this->role)->delete();
        $this->login();
        $this->submitExport($document)->assertRedirectTo(base_url('/'));
        self::assertSame($after, $this->invoiceSnapshot());
    }

    public function testClinicCsvKeepsSignedAndUnknownCashAndBookedTotals(): void
    {
        $controller = (new \ReflectionClass(\App\Controllers\Finance::class))->newInstanceWithoutConstructor();
        $document = (new \ReflectionMethod($controller, 'generateCSVContent'))->invoke($controller, [[
            'id'=>1, 'transaction_type'=>'invoice', 'amount_original'=>100, 'currency'=>'USD',
            'exchange_rate'=>'3.456789', 'total_amount'=>'345.68', 'payment_method'=>'cash',
            'payment_status'=>'pending', 'service_type'=>'other', 'description'=>'Synthetic', 'created_at'=>'2026-12-01',
        ]]);
        $document = implode('', iterator_to_array($document));
        self::assertStringContainsString(',100.00,USD,3.46,345.68,', $document);
        $ledger = (new \ReflectionMethod($controller, 'generateLedgerCSVContent'))->invoke($controller, [
            ['event_type'=>'refund', 'currency'=>'USD', 'exchange_rate'=>'3.60',
                'amount_original'=>10, 'amount_base'=>36, 'signed_amount_base'=>-36],
            ['event_type'=>'provider_payout_payment', 'currency'=>'EUR', 'amount_original'=>5],
        ], '', '', false);
        $ledger = implode('', iterator_to_array($ledger));
        self::assertStringNotContainsString(lang('Finance.undatedExpenseCash'), $ledger);
        self::assertStringContainsString(",USD,3.60,10.00,36.00,-36.00,UNKNOWN\n", $ledger);
        self::assertStringContainsString(",EUR,,5.00,,,UNKNOWN\n", $ledger);
    }

    public function testSupplierExpensePrintAndSharedAppointmentArchive(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}','limits_json'=>'{"exports":5,"storage_gb":1}',
        ]);
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic,'transaction_type'=>'expense','transaction_id'=>'EXP'.bin2hex(random_bytes(6)),
            'counterparty_name'=>'Synthetic supplier','amount'=>100,'total_amount'=>100,'amount_paid'=>40,
            'balance_due'=>60,'payment_status'=>'partial','transaction_date'=>'2026-11-01','payment_method'=>'cash',
            'created_at'=>'2026-11-01 10:00:00','created_by'=>$this->actor,'currency'=>'ILS',
        ]);
        $bill = $this->db->insertID();
        $url = "/finance/$bill/invoice";
        $legacy = $this->get($url)->response()->getBody();
        self::assertStringContainsString(lang('Finance.unknown'), $legacy);
        self::assertStringNotContainsString(lang('Finance.paymentHistory'), $legacy);
        $payment = ['clinic_id'=>$this->clinic,'finance_id'=>$bill,'payment_method'=>'cash','created_by'=>$this->actor,
            'created_at'=>'2026-11-04 10:00:00'];
        $this->db->table('finance_payments')->insert($payment+['amount'=>40,'type'=>'payment','payment_date'=>'2026-11-03']);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $html = $this->get($url)->response()->getBody();
            foreach (['100.00 ILS','40.00 ILS','60.00 ILS','-40.00 ILS',formatDate('2026-11-03'),
                lang('Finance.expenseSettlement'),lang('Finance.balanceDueLabel')] as $value) {
                self::assertStringContainsString($value, $html);
            }
        }
        $this->db->table('finance_payments')->insert($payment+['amount'=>5,'type'=>'refund','payment_date'=>'2026-11-04']);
        $this->db->table('finances')->where('id',$bill)->update(['amount_paid'=>35,'balance_due'=>65]);
        $this->login();
        $html = $this->get($url)->response()->getBody();
        self::assertStringContainsString('+5.00 ILS', $html);
        self::assertStringContainsString(lang('Finance.vendorRefund'), $html);
        self::assertStringContainsString('65.00 ILS', $html);
        $this->db->table('appointments')->insert($this->payload()+[
            'clinic_id'=>$this->clinic,'appointment_id'=>'APT'.bin2hex(random_bytes(5)),'created_by'=>$this->actor,
        ]);
        $appointment = $this->db->insertID();
        $path = "/appointments/$appointment/print";
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $before = $this->invoiceSnapshot();
            $this->get($path)->assertStatus(200);
            self::assertSame($before, $this->invoiceSnapshot());
            $claim = ['print_request'=>bin2hex(random_bytes(16))];
            $this->postFinance($path,$claim)->assertStatus(200);
            $saved = $this->invoiceSnapshot();
            self::assertCount(count($before['file_attachments'])+1, $saved['file_attachments']);
            $file = end($saved['file_attachments']);
            self::assertSame('appointment_print', $file['purpose']);
            self::assertSame((int)$appointment, (int)$file['entity_id']);
            self::assertStringNotContainsString('<script', file_get_contents(WRITEPATH.'uploads/'.$file['file_path']));
            $this->postFinance($path,$claim)->assertStatus(200);
            self::assertSame($saved, $this->invoiceSnapshot());
        }
    }

    public function testExpenseAttachmentVisibility(): void
    {
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic,'transaction_id'=>bin2hex(random_bytes(6)),'transaction_type'=>'expense',
            'amount'=>100,'total_amount'=>100,'payment_status'=>'pending','payment_method'=>'cash',
            'transaction_date'=>'2026-11-01','created_by'=>$this->actor,
        ]);
        $id = $this->db->insertID();
        foreach (['old.png','active.png'] as $name) {
            (new \App\Models\FileAttachmentModel())->supersedePrevious($this->clinic,'finance',$id,'attachment');
            $this->db->table('file_attachments')->insert([
                'clinic_id'=>$this->clinic,'entity_type'=>'finance','entity_id'=>$id,'purpose'=>'attachment',
                'file_name'=>$name,'original_name'=>$name,'file_path'=>"clinic_$this->clinic/$name",
                'mime_type'=>'image/png','file_size'=>1,'file_hash'=>md5('x'),'created_by'=>$this->actor,
            ]);
        }
        $file = $this->db->insertID();
        $plan = $this->db->table('plans')->where('id',$this->plan);
        $plan->update(['features_json'=>'{"attachments":{"enabled":false}}']);
        $this->login();
        foreach (['/finance', '/finance/expenses/create', "/finance/$id/edit"] as $url) {
            $disabled = $this->get($url);
            $disabled->assertOK();
            self::assertStringNotContainsString('name="attachment"', $disabled->response()->getBody(), $url);
        }
        $plan->where('id',$this->plan)->update(['features_json'=>'{"attachments":{"enabled":true}}']);
        $check = function (bool $visible, bool $editOnly = false) use ($file,$id): void {
            foreach ($editOnly ? ['/edit'] : ['', '/edit'] as $suffix) {
                $this->login();
                $result = $this->get("/finance/$id$suffix");
                $result->assertOK();
                $html = html_entity_decode($result->response()->getBody());
                self::assertStringNotContainsString('old.png',$html);
                self::assertSame($visible,str_contains($html,'active.png'));
                self::assertSame($visible,str_contains($html,"file/download/$file"));
                if ($suffix) self::assertStringContainsString('name="attachment"',$html);
            }
        };
        $check(true);
        $this->db->table('finances')->where('id',$id)->update(['patient_id'=>$this->patient]);
        $check(true);
        $this->db->table('patients')->where('id',$this->patient)->update(['clinic_id'=>$this->otherClinic]);
        $check(false);
        $this->db->table('patients')->where('id',$this->patient)->update(['clinic_id'=>$this->clinic,'deleted_at'=>'2026-11-20 12:00:00']);
        $check(false);
        $this->db->table('finances')->where('id',$id)->update(['patient_id'=>null,'deleted_at'=>'2026-11-20 12:00:00']);
        $check(false);
        $this->db->table('finances')->where('id',$id)->update(['deleted_at'=>null]);
        $view = $this->db->table('permissions')->where(['module'=>'finance','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$view])->delete();
        $check(false,true);
    }

    public function testLegacyExpenseAndSupplierPaymentDate(): void
    {
        $permission = $this->db->table('permissions')->where(['module'=>'inventory','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->db->table('suppliers')->insert(['clinic_id'=>$this->clinic,'name'=>'Synthetic legacy','is_active'=>1]);
        $supplier = $this->db->insertID();
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic,'transaction_type'=>'expense','transaction_id'=>'EXP'.bin2hex(random_bytes(6)),
            'supplier_id'=>$supplier,'amount'=>120,'total_amount'=>120,'balance_due'=>120,'currency'=>'ILS',
            'payment_status'=>'unpaid','transaction_date'=>'2026-11-01','payment_method'=>'cash',
            'created_at'=>'2026-11-01 10:00:00','created_by'=>$this->actor,
        ]);
        $bill = $this->db->insertID();
        $this->db->table('settings')->where(['clinic_id'=>$this->clinic,'setting_key'=>'currency'])
            ->update(['setting_value'=>'USD','updated_at'=>'2099-01-01 00:00:00']);
        foreach (['—','2026-11-02'] as $date) {
            foreach (['en','ar'] as $locale) {
                $this->login($locale);
                $row = json_decode($this->get('/finance/getFinancesData')->getJSON(),true,512,JSON_THROW_ON_ERROR)['data'][0];
                self::assertSame('-120.00 '.lang('Finance.providerCurrencyUnknown'),$row['amount_formatted']);
                self::assertNull($row['amount_original_formatted']);
                $detail = $this->get('/finance/'.$bill);
                $detail->assertStatus(200);
                self::assertDoesNotMatchRegularExpression('/0\.00 ILS\s+@/',$detail->getBody());
                $page = $this->get('/inventory/suppliers/'.$supplier);
                self::assertStringContainsString(lang('Inventory.lastPaymentDate').': '.$date,html_entity_decode($page->getBody()));
            }
            if ($date === '—') {
                foreach (['payment'=>'2026-11-02','refund'=>'2026-11-03'] as $type=>$day) {
                    $this->db->table('finance_payments')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$bill,
                        'amount'=>$type==='payment'?25:5,'type'=>$type,'payment_method'=>'cash','payment_date'=>$day,
                        'created_at'=>$day.' 10:00:00','created_by'=>$this->actor]);
                }
            }
        }
        $this->db->table('finances')->where('id',$bill)->update(['amount'=>0,'total_amount'=>0,'balance_due'=>0]);
        $row = json_decode($this->get('/finance/getFinancesData')->getJSON(),true,512,JSON_THROW_ON_ERROR)['data'][0];
        self::assertSame('0.00 ILS',$row['amount_original_formatted']);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $detail = $this->get('/finance/'.$bill)->getBody();
            self::assertMatchesRegularExpression('/0\.00 ILS<\/bdi>\s+· '.preg_quote(lang('Finance.recordedRate'),'/').' <bdi dir="ltr">1\.00<\/bdi>/u',html_entity_decode($detail));
        }
    }

    public function testLedgerAndSupplierUseIndependentBookedUnits(): void
    {
        $permission = $this->db->table('permissions')->where(['module'=>'inventory','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->postFinance('/finance/expenses/store', [
            'counterparty_name'=>'Synthetic converted bill','expense_category'=>'salaries',
            'amount_original'=>'30.00','currency'=>'USD','exchange_rate'=>'4',
            'payment_status'=>'partial','payment_method'=>'cash','amount_paid'=>'25',
            'transaction_date'=>'2026-11-01','paid_date'=>'2026-11-02',
        ])->assertRedirect();
        $bill = $this->db->table('finances')->where('clinic_id',$this->clinic)->get()->getRowArray();
        self::assertSame('120.00',$bill['total_amount']);
        $this->db->table('suppliers')->insert(['clinic_id'=>$this->clinic,'name'=>'Synthetic supplier','is_active'=>1]);
        $supplier = $this->db->insertID();
        $this->db->table('finances')->where('id',$bill['id'])->update(['supplier_id'=>$supplier,'payment_status'=>'cancelled']);
        $this->db->table('settings')->where(['clinic_id'=>$this->clinic,'setting_key'=>'currency'])
            ->update(['setting_value'=>'USD','updated_at'=>'2099-01-01 00:00:00']);
        foreach (['payment'=>12,'refund'=>7] as $type=>$amount) {
            $this->db->table('finance_payments')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$bill['id'],
                'amount'=>$amount,'type'=>$type,'payment_method'=>'cash','payment_date'=>'2026-11-03',
                'created_at'=>'2099-01-01 00:00:00','created_by'=>$this->actor]);
        }
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $ledger = $this->get('/finance/getFinancesData');
            $row = json_decode($ledger->getJSON(),true,512,JSON_THROW_ON_ERROR)['data'][0];
            self::assertSame('-120.00 ILS',$row['amount_formatted']);
            self::assertSame('30.00 USD',$row['amount_original_formatted']);
            self::assertMatchesRegularExpression('/30\.00 USD\s+@ 4\.00/',$this->get('/finance/'.$bill['id'])->getBody());
            self::assertSame(4.0,(float)$row['exchange_rate']);
            self::assertFalse($row['can_record_payment']);
            $page = $this->get('/inventory/suppliers/'.$supplier);
            $page->assertOK();
            $cards = explode('class="supplier-payments">',$page->getBody())[1];
            self::assertStringContainsString('<bdi dir="ltr">25.00 ILS</bdi>',$cards);
            self::assertStringContainsString('<bdi dir="ltr">12.00 '.lang('Finance.providerCurrencyUnknown').'</bdi>',html_entity_decode($cards));
            self::assertSame(2,substr_count($cards,'<article>'));
        }
    }

    public function testHistoricalRateDisplay(): void
    {
        $this->postFinance('/finance/expenses/store', [
            'counterparty_name'=>'Synthetic converted bill','expense_category'=>'salaries',
            'amount_original'=>'30.00','currency'=>'USD','exchange_rate'=>'4','transaction_date'=>'2026-11-01',
        ])->assertRedirect();
        $id = $this->db->table('finances')->where('clinic_id',$this->clinic)->get()->getRow('id');
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            foreach ([null, 0, -1, '4.123456', '0.000001'] as $rate) {
                $this->db->table('finances')->where('id',$id)->update(['exchange_rate'=>$rate]);
                $row = json_decode($this->get('/finance/getFinancesData')->getJSON(),true,512,JSON_THROW_ON_ERROR)['data'][0];
                $expected = $rate > 1 ? '4.12' : lang($rate > 0 ? 'Finance.rateBelowCent' : 'Finance.unknown');
                self::assertSame($expected, $row['rate_display']);
                self::assertStringContainsString('@ '.$expected, html_entity_decode($this->get('/finance/'.$id)->getBody()));
                self::assertSame($rate === null ? null : number_format((float) $rate,6,'.',''),
                    $this->db->table('finances')->where('id',$id)->get()->getRow('exchange_rate'));
            }
        }
    }

    public function testPaymentActionsRequireCurrentCompatibleBooking(): void
    {
        $this->postFinance('/finance/expenses/store', [
            'counterparty_name'=>'Synthetic unit', 'expense_category'=>'salaries', 'amount_original'=>'120.00',
            'currency'=>'ILS', 'exchange_rate'=>'1', 'transaction_date'=>'2026-11-22',
        ])->assertRedirect();
        $id = $this->db->table('finances')->where('clinic_id',$this->clinic)->get()->getRow('id');
        $check = function (bool $allowed, bool $unknown = false) use ($id) {
            foreach (['en','ar'] as $locale) {
                $this->login($locale);
                $ledger = $this->get('/finance/getFinancesData');
                $ledger->assertOK();
                $rows = json_decode($ledger->getJSON(),true,512,JSON_THROW_ON_ERROR)['data'];
                self::assertSame($allowed,array_column($rows,'can_record_payment','id')[$id]);
                self::assertSame('-120.00 '.($unknown ? lang('Finance.providerCurrencyUnknown') : 'ILS'),$rows[0]['amount_formatted']);
                self::assertSame($unknown,$rows[0]['has_original_currency_delta']);
                $page = $this->get("/finance/$id");
                $page->assertOK();
                foreach (['record-payment','paymentModal'] as $control) {
                    self::assertSame($allowed,str_contains($page->getBody(),'id="'.$control.'"'));
                }
                self::assertStringContainsString('120.00',$page->getBody());
            }
        };
        $check(true);
        $setting = fn() => $this->db->table('settings')->where(['clinic_id'=>$this->clinic,'setting_key'=>'currency']);
        $setting()->update(['setting_value'=>'USD','updated_at'=>'2099-01-01 00:00:00']);
        $check(false);
        $setting()->update(['setting_value'=>'ILS']);
        $check(true);
        $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'finance','entity_id'=>$id,'action'=>'create'])
            ->update(['metadata'=>'{}']);
        $check(false,true);
    }

    public function testExpenseEvidenceOnDetailAndPrint(): void
    {
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic, 'transaction_id'=>'EXP'.bin2hex(random_bytes(6)), 'transaction_type'=>'expense',
            'amount'=>100,'total_amount'=>100,'payment_status'=>'pending','currency'=>'ILS','exchange_rate'=>1,
            'payment_method'=>'cash','transaction_date'=>'2026-11-01','created_at'=>'2026-11-01 10:00:00','created_by'=>$this->actor,
        ]);
        $id = $this->db->insertID();
        $verify = function (array $expected, array $absent = []) use ($id): void {
            $before = $this->invoiceSnapshot();
            foreach (['en','ar'] as $locale) {
                $this->login($locale);
                foreach (["/finance/$id", "/finance/$id/invoice"] as $url) {
                    $result = $this->withSession(session()->get())->get($url);
                    $result->assertOK();
                    $html = $result->response()->getBody();
                    foreach ($expected as $text) {
                        self::assertStringContainsString(str_starts_with($text, 'Finance.') ? lang($text) : $text, $html, $url);
                    }
                    foreach ($absent as $text) {
                        self::assertStringNotContainsString($text, $html);
                    }
                }
            }
            self::assertSame($before, $this->invoiceSnapshot());
        };
        foreach (['pending','overdue','paid','partial'] as $status) {
            $this->db->table('finances')->where('id',$id)->update(['payment_status'=>$status,'amount_paid'=>0,'balance_due'=>0]);
            if (in_array($status, ['pending','overdue'], true)) {
                $verify(['>0.00 ILS<','>100.00 ILS<']);
            } else {
                $verify(['Finance.unknown'], ['>0.00 ILS<']);
            }
        }
        $this->db->table('finances')->where('id',$id)->update(['amount_paid'=>40,'balance_due'=>60]);
        $verify(['40.00 ILS','60.00 ILS','Finance.unknown']);
        $actions = new \App\Services\FinanceObligationReadService($this->db);
        foreach ([null,'2026-11-01'] as $date) {
            $this->db->table('finances')->where('id',$id)->update(['paid_date'=>$date]);
            self::assertFalse($actions->payableActions($this->clinic,[$id])[$id]);
            foreach (['en','ar'] as $locale) {
                $this->login($locale);
                $body = $this->get("/finance/$id")->response()->getBody();
                self::assertStringContainsString(lang('Finance.reconcileExpense'),$body);
                self::assertStringNotContainsString('id="record-payment"',$body);
                self::assertStringNotContainsString('id="paymentModal"',$body);
            }
        }
        foreach (['payment'=>40,'refund'=>5] as $type=>$amount) {
            $this->db->table('finance_payments')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$id,
                'amount'=>$amount,'type'=>$type,'payment_method'=>'cash','payment_date'=>'2026-11-02',
                'created_at'=>'2026-11-02 09:00:00','created_by'=>$this->actor]);
            if ($type === 'refund') {
                self::assertTrue($actions->payableActions($this->clinic,[$id])[$id]);
                self::assertStringContainsString('id="record-payment"',$this->get("/finance/$id")->response()->getBody());
                $verify(['-40.00 ILS','+5.00 ILS','Finance.vendorRefund','35.00 ILS','65.00 ILS'], ['60.00 ILS']);
            }
        }
        // The disposable profile predates the adjustment enum. Render without changing its schema.
        $finance = $this->db->table('finances')->where('id',$id)->get()->getRowArray();
        $payments = $this->db->table('finance_payments')->where('finance_id',$id)->get()->getResultArray();
        $payments[] = ['id'=>999,'type'=>'adjustment','amount'=>10,'payment_date'=>null,'notes'=>''];
        foreach ($payments as &$entry) $entry['booked_unit'] = 'ILS';
        unset($entry);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            foreach (['show','invoice'] as $view) {
                $this->resetRenderer();
                $html = view('finance/'.$view, compact('finance','payments') + [
                    'clinic'=>settings()->getClinicInfo(),'patient'=>null,'examination'=>null,'supplier'=>null,
                    'booked_unit'=>'ILS','base_currency'=>'USD',
                ]);
                foreach (['45.00 ILS','55.00 ILS',lang('Finance.noncashWriteOff')] as $value) {
                    self::assertStringContainsString($value, $html);
                }
                self::assertStringNotContainsString('+10.00 ILS', $html);
            }
        }
        $this->db->table('finances')->where('id',$id)->update(['source_entity_type'=>'inventory_usage']);
        $verify(['Finance.inventoryNoncash'], ['35.00 ILS','65.00 ILS','id="record-payment"','id="payment-history"']);
    }

    public function testExpensePrintAndFinanceViewDenial(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}', 'limits_json'=>'{"exports":3,"storage_gb":1}',
        ]);
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic, 'transaction_id'=>'EXP'.bin2hex(random_bytes(6)), 'transaction_type'=>'expense',
            'amount'=>12,'amount_original'=>12,'total_amount'=>12,'balance_due'=>12,'payment_status'=>'pending',
            'counterparty_name'=>'Synthetic <Vendor>', 'currency'=>'ILS','exchange_rate'=>1,'payment_method'=>'cash',
            'transaction_date'=>'2026-11-01','created_at'=>'2026-11-01 10:00:00','created_by'=>$this->actor,
        ]);
        $id = $this->db->insertID();
        $url = "/finance/$id/invoice";
        $before = $this->invoiceSnapshot();
        $preview = $this->get($url);
        $preview->assertStatus(200);
        self::assertStringContainsString('Synthetic &lt;Vendor&gt;', $preview->response()->getBody());
        self::assertSame($before, $this->invoiceSnapshot());
        $this->postFinance($url.'/print', ['print_request'=>bin2hex(random_bytes(16))])->assertStatus(200);
        $saved = $this->invoiceSnapshot();
        self::assertCount(1, $saved['file_attachments']);
        $this->db->table('role_permissions')->where('role_id', $this->role)->delete();
        $this->login();
        $this->get($url)->assertRedirect();
        $this->postFinance($url.'/print', ['print_request'=>bin2hex(random_bytes(16))])->assertStatus(403);
        self::assertSame($saved, $this->invoiceSnapshot());
    }

    private function invoiceSnapshot(): array
    {
        $state = [];
        foreach (['finances','finance_payments','invoice_corrections','invoice_correction_lines','invoice_replacement_links',
            'invoice_credit_applications','invoice_credit_application_reversals','file_attachments','plan_usage','plan_audits','activity_logs'] as $table) {
            $state[$table] = $this->db->table($table)->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
        }
        foreach (glob(WRITEPATH . 'uploads/clinic_' . $this->clinic . '/*') ?: [] as $path) {
            $state['files'][$path] = hash_file('sha256', $path);
        }
        return $state;
    }

    public function testFinancePrintKindsAndActiveScan(): void
    {
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}', 'limits_json'=>'{"exports":1,"storage_gb":1}',
        ]);
        foreach (['expense','payment','refund','adjustment','invoice'] as $kind) {
            $expense = $kind === 'expense';
            $this->db->table('finances')->insert([
                'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'created_by'=>$this->actor,
                'transaction_id'=>'D'.bin2hex(random_bytes(6)), 'transaction_type'=>$kind,
                'amount'=>12.34, 'total_amount'=>12.34, 'currency'=>'ILS', 'exchange_rate'=>1,
                'transaction_date'=>'2026-11-01', 'created_at'=>'2026-11-02 10:00:00', 'due_date'=>'2026-11-15',
                'payment_method'=>'check', 'payment_status'=>'pending', 'description'=>'',
                'notes'=>'Note <safe>', 'service_details'=>'Details & evidence',
                'counterparty_name'=>$expense ? 'Inventory Usage - Treatment #9' : 'Party <A>',
                'expense_category'=>$expense ? 'inventory_cogs' : null,
                'source_entity_type'=>$expense ? 'inventory_usage' : null,
            ]);
            $id = $this->db->insertID();
            $url = "/finance/$id/invoice";
            $before = $this->invoiceSnapshot();
            foreach (['en','ar'] as $locale) {
                $this->login($locale);
                $result = $this->get($url);
                $result->assertStatus(200);
                $html = $result->response()->getBody();
                foreach (['<h1>'.lang('Finance.'.$kind).' ', lang('Finance.patientId'), '12.34 ILS',
                    formatDate('2026-11-01'), formatDateTime('2026-11-02 10:00:00'), formatDate('2026-11-15'),
                    'Note &lt;safe&gt;', 'Details &amp; evidence', $expense ? 'Inventory Usage - Treatment #9' : 'Party &lt;A&gt;',
                    lang($expense ? 'Finance.source' : 'Finance.printCounterparty')] as $expected) {
                    self::assertStringContainsString($expected, $html);
                }
                if ($expense) {
                    self::assertStringContainsString(lang('Finance.expenseCategory.inventory_cogs'), $html);
                    self::assertStringContainsString(lang('Finance.inventoryNoncash'), $html);
                    self::assertStringNotContainsString(lang('Finance.balanceDueLabel'), $html);
                }
                self::assertSame($kind === 'invoice', str_contains($html, lang('Finance.billTo')));
                foreach (['defaultDentalServiceDescription','invoicePaymentInstruction1','invoicePaymentInstruction2'] as $key) {
                    self::assertStringNotContainsString(lang('Finance.'.$key), $html);
                }
                $this->withSession(session()->get())->call('HEAD', $url)->assertStatus(200);
            }
            self::assertSame($before, $this->invoiceSnapshot());
        }

        $scan = function () use ($id): int {
            $name = bin2hex(random_bytes(8)).'.pdf';
            $path = "clinic_$this->clinic/$name";
            if (!is_dir(dirname(WRITEPATH.'uploads/'.$path))) {
                mkdir(dirname(WRITEPATH.'uploads/'.$path), 0700, true);
            }
            file_put_contents(WRITEPATH.'uploads/'.$path, 'SCAN-CONTENT');
            $this->db->table('file_attachments')->insert([
                'clinic_id'=>$this->clinic, 'entity_type'=>'finance', 'entity_id'=>$id, 'purpose'=>'check_scan',
                'file_name'=>$name, 'original_name'=>$name, 'file_path'=>$path, 'mime_type'=>'application/pdf',
                'file_size'=>12, 'file_hash'=>md5('SCAN-CONTENT'), 'created_by'=>$this->actor,
            ]);
            return (int) $this->db->insertID();
        };
        $old = $scan();
        $model = new \App\Models\FileAttachmentModel();
        $model->supersedePrevious($this->clinic, 'finance', $id, 'check_scan');
        $active = $scan();
        $before = $this->invoiceSnapshot();
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $html = $this->get($url)->response()->getBody();
            self::assertStringContainsString("/file/download/$active", html_entity_decode($html));
            self::assertStringNotContainsString("/file/download/$old", html_entity_decode($html));
            $edit = $this->withSession(session()->get())->get("/finance/$id/edit");
            $edit->assertOK();
            self::assertStringContainsString("/file/download/$active", html_entity_decode($edit->response()->getBody()));
            $this->withSession(session()->get())->call('HEAD', $url)->assertStatus(200);
        }
        self::assertSame($before, $this->invoiceSnapshot());
        $download = $this->withSession(session()->get())->get('/file/download/'.$active);
        $download->assertStatus(200);
        ob_start();
        $download->response()->sendBody();
        self::assertSame('SCAN-CONTENT', ob_get_clean());
        $before = $this->invoiceSnapshot();
        $key = ['print_request'=>bin2hex(random_bytes(16))];
        try {
            $this->withHeaders(['X-Requested-With'=>'XMLHttpRequest'])->post($url.'/print', $key);
            self::fail('Missing CSRF token accepted');
        } catch (\CodeIgniter\Security\Exceptions\SecurityException $expected) {
            self::assertSame($before, $this->invoiceSnapshot());
        }
        $this->login('ar');
        foreach ([$key, $key, ['print_request'=>bin2hex(random_bytes(16))]] as $i=>$body) {
            $live = $this->postFinance($url.'/print', $body);
            $live->assertStatus(200);
            self::assertStringContainsString("/file/download/$active", html_entity_decode($live->response()->getBody()));
            $after = $this->invoiceSnapshot();
            self::assertSame($before['finances'], $after['finances']);
            self::assertCount(3, $after['file_attachments']);
            if ($i === 0) {
                $saved = $after;
                $file = end($after['file_attachments']);
                $archive = file_get_contents(WRITEPATH.'uploads/'.$file['file_path']);
                self::assertStringContainsString('#'.$active, $archive);
                self::assertDoesNotMatchRegularExpression('~<a |file/download|SCAN-CONTENT|<script|csrf|print_request|<form~i', $archive);
            } elseif ($i === 1) {
                self::assertSame($saved, $after);
            } else {
                self::assertGreaterThan(count($saved['plan_audits']), count($after['plan_audits']));
                $saved['plan_audits'] = $after['plan_audits'];
                self::assertSame($saved, $after);
            }
        }
        $this->db->table('patients')->where('id', $this->patient)->update(['deleted_at'=>'2026-11-20 12:00:00']);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            self::assertStringNotContainsString('file/download', html_entity_decode($this->get($url)->response()->getBody()));
        }
        try {
            $this->withSession(session()->get())->get('/file/download/'.$active)->assertStatus(404);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
        }
        $this->db->table('patients')->where('id', $this->patient)->update(['deleted_at'=>null]);
        $doctor = $this->db->table('roles')->where('slug','doctor')->get()->getRow('id');
        $this->membership($this->actor, $this->otherClinic, (int) $doctor);
        session()->set('active_clinic_id', $this->otherClinic);
        try {
            $this->withSession(session()->get())->withHeaders(['Accept'=>'application/json'])->get('/file/download/'.$active)->assertStatus(404);
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
        }
        $this->login();
        $view = $this->db->table('permissions')->where(['module'=>'finance','action'=>'view'])->get()->getRow('id');
        $grant = ['role_id'=>$this->role,'permission_id'=>$view];
        $this->db->table('role_permissions')->where($grant)->delete();
        $this->withSession(session()->get())->withHeaders(['Accept'=>'application/json'])->get('/file/download/'.$active)->assertStatus(403);
        $name = $this->db->table('file_attachments')->where('id',$active)->get()->getRow('original_name');
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $edit = $this->get("/finance/$id/edit");
            $edit->assertOK();
            $html = html_entity_decode($edit->response()->getBody());
            self::assertStringNotContainsString("/file/download/$active", $html);
            self::assertStringNotContainsString($name, $html);
        }
        $this->db->table('role_permissions')->insert($grant+['granted'=>1]);
        $model->delete($active);
        $this->login();
        self::assertStringNotContainsString('file/download', html_entity_decode($this->get($url)->response()->getBody()));
        foreach ([$old,$active] as $denied) {
            try {
                $this->withSession(session()->get())->get('/file/download/'.$denied)->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $expected) {
                self::assertSame(404, $expected->getCode());
            }
        }
    }

    public function testHistoricalCreditRoutesAndDeliberateInvoicePrint(): void
    {
        self::assertFalse(config('InvoiceCorrections')->enabled);
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"exports":{"enabled":true}}', 'limits_json'=>'{"exports":3,"storage_gb":1}',
        ]);
        $insert = function (string $table, array $row): int {
            $this->db->table($table)->insert(['clinic_id'=>$this->clinic] + $row);
            return (int) $this->db->insertID();
        };
        $actor = ['created_by'=>$this->actor, 'created_at'=>'2026-11-02 10:00:00'];
        $owner = ['patient_id'=>$this->patient, 'currency'=>'ILS'] + $actor;
        $invoice = fn (int $amount, bool $paid) => $insert('finances', [
            'transaction_id'=>'DOC'.bin2hex(random_bytes(6)), 'transaction_type'=>'invoice',
            'amount'=>$amount, 'amount_original'=>$amount, 'exchange_rate'=>1, 'total_amount'=>$amount,
            'amount_paid'=>$paid ? $amount : 0, 'balance_due'=>$paid ? 0 : $amount,
            'payment_status'=>$paid ? 'paid' : 'pending', 'payment_method'=>'cash',
            'description'=>'Evidence <script>bad()</script>', 'transaction_date'=>'2026-11-02',
        ] + $owner);
        $source = $invoice(100, true);
        $target = $invoice(80, false);
        $legacy = $invoice(100, true);
        $insert('finance_payments', ['finance_id'=>$source, 'type'=>'payment','amount'=>100,
            'amount_original'=>100,'currency'=>'ILS','exchange_rate'=>1,'payment_method'=>'cash','payment_date'=>'2026-11-02'] + $actor);
        $request = static fn () => ['idempotency_key'=>bin2hex(random_bytes(16)), 'request_hash'=>bin2hex(random_bytes(32))];
        $correction = $insert('invoice_corrections', [
            'finance_id'=>$source,'document_number'=>'C-'.$this->prefix,'amount_base'=>40,'amount_original'=>40,
            'exchange_rate'=>1,'reason'=>'Synthetic credit','source_hash'=>str_repeat('b',64),'snapshot_json'=>'{}',
            'document_mode'=>'internal','issued_at'=>$actor['created_at'],
        ] + $request() + $owner);
        $insert('invoice_correction_lines', ['correction_id'=>$correction,'description'=>'Synthetic line',
            'amount_base'=>40,'amount_original'=>40,'created_at'=>$actor['created_at']]);
        $link = ['source_finance_id'=>$source, 'target_finance_id'=>$target] + $owner;
        $insert('invoice_replacement_links', $link);
        $application = $insert('invoice_credit_applications', ['correction_id'=>$correction,
            'amount_base'=>30,'amount_original'=>30,'exchange_rate'=>1] + $request() + $link);
        $reader = new \App\Services\InvoiceCorrectionReadService($this->db);
        foreach ([30, 0] as $applied) {
            if (!$applied) {
                $insert('invoice_credit_application_reversals', ['application_id'=>$application,
                    'reason'=>'Synthetic return','created_at'=>'2026-11-03 10:00:00'] + $request() + $actor);
            }
            $before = $this->invoiceSnapshot();
            $positions = $reader->positions($this->clinic, [$source,$target,$legacy]);
            self::assertArrayNotHasKey($legacy, $positions);
            self::assertSame((80-$applied)*100, $positions[$target]['remaining_base_cents']);
            self::assertSame((40-$applied)*100, $positions[$source]['patient_credit_base_cents']);
            foreach (['en','ar'] as $locale) {
                $this->login($locale);
                foreach ([$source,$target,$legacy] as $id) {
                    foreach (['','/invoice'] as $suffix) {
                        $url = "/finance/$id$suffix";
                        $result = $this->withSession(session()->get())->get($url);
                        $result->assertStatus(200);
                        $html = $result->response()->getBody();
                        self::assertStringContainsString('lang="'.$locale.'"', substr($html,0,500));
                        self::assertStringNotContainsString("/$id/corrections", $html);
                        $text = preg_replace('/\s+/u',' ',strip_tags($html));
                        $expected = [
                            'netCashReceived'=>$id === $legacy ? null : ($id === $source ? 100 : 0),
                            'totalSettled'=>$id === $target ? 0 : 100,
                            ($suffix ? 'balanceDueLabel' : 'balanceDue')=>$id === $target ? 80-$applied : 0,
                        ];
                        if ($id === $legacy) {
                            self::assertStringContainsString(lang('Finance.recordedInvoice'), $text);
                            self::assertDoesNotMatchRegularExpression('~<[^>]+data-finance-open="paymentModal"~', $html);
                            if (!$suffix) self::assertStringContainsString(lang('Finance.currentBalanceUnavailable'), $text);
                        } else {
                            $expected += ['invoiceCredits'=>$id === $source ? 40 : 0,
                                'correctedCharge'=>$id === $source ? 60 : 80,
                                'creditAppliedHere'=>$id === $target ? $applied : 0,
                                'creditAppliedElsewhere'=>$id === $source ? $applied : 0,
                                'settledAfterTransfers'=>$id === $source ? 100-$applied : $applied,
                                'remainingPatientCredit'=>$id === $source ? 40-$applied : 0];
                        }
                        foreach ($expected as $key=>$amount) {
                            $value = $amount === null ? lang('Finance.unknown') : "$amount.00 ILS";
                            self::assertTrue((bool) preg_match('~'.preg_quote(lang('Finance.'.$key),'~').':?\s*'.preg_quote($value,'~').'~u',$text), "$locale $url $key $value");
                        }
                        if ($suffix) {
                            self::assertDoesNotMatchRegularExpression('/<script|csrf|print_request|<form/i', $html);
                            self::assertStringContainsString('no-store', $result->response()->getHeaderLine('Cache-Control'));
                            $this->withSession(session()->get())->call('HEAD',$url)->assertStatus(200);
                        } else {
                            self::assertStringContainsString('data-clinical-print', $html);
                        }
                    }
                }
            }
            self::assertSame($before, $this->invoiceSnapshot());
        }

        $url = "/finance/$source/invoice/print";
        $this->postFinance($url, ['print_request'=>'bad'])->assertStatus(400);
        self::assertSame($before, $this->invoiceSnapshot());
        foreach (['en','en','ar'] as $index=>$locale) {
            $this->login($locale);
            $body = ['print_request'=>bin2hex(random_bytes(16))];
            $live = $this->postFinance($url, $body);
            $live->assertStatus(200);
            $saved = $this->invoiceSnapshot();
            self::assertSame($index+1, (int) $saved['plan_usage'][0]['metric_value']);
            $file = end($saved['file_attachments']);
            self::assertSame('finance', $file['entity_type']);
            self::assertSame($source, (int) $file['entity_id']);
            self::assertSame('invoice_print', $file['purpose']);
            $archive = file_get_contents(WRITEPATH.'uploads/'.$file['file_path']);
            self::assertNull($file['deleted_at']);
            if ($index === 0) {
                $firstPath = WRITEPATH.'uploads/'.$file['file_path'];
                $firstHash = hash_file('sha256', $firstPath);
            } else {
                self::assertNotSame($firstPath, WRITEPATH.'uploads/'.$file['file_path']);
                self::assertSame($firstHash, hash_file('sha256', $firstPath));
                self::assertNotNull($saved['file_attachments'][0]['deleted_at']);
                if ($index === 1) {
                    self::assertSame($firstHash, hash('sha256', $archive));
                }
            }
            self::assertDoesNotMatchRegularExpression('/<script|csrf|print_request|<form/i', $archive);
            self::assertStringContainsString('lang="'.$locale.'"', $archive);
            self::assertStringContainsString('&lt;script&gt;', $archive);
            self::assertSame(str_replace('</body>', '<script>window.print()</script></body>', $archive), $live->response()->getBody());
            $this->postFinance($url, $body)->assertStatus(200);
            $this->withSession(session()->get())->get("/finance/$source/invoice")->assertStatus(200);
            $this->withSession(session()->get())->call('HEAD',"/finance/$source/invoice")->assertStatus(200);
            self::assertSame($saved, $this->invoiceSnapshot());
        }
        $blocked = $this->postFinance($url, ['print_request'=>bin2hex(random_bytes(16))]);
        self::assertStringContainsString('window.print()', $blocked->response()->getBody());
        $after = $this->invoiceSnapshot();
        self::assertGreaterThan(count($saved['plan_audits']), count($after['plan_audits']));
        $saved['plan_audits'] = $after['plan_audits'];
        self::assertSame($saved, $after);
        self::assertFalse(config('InvoiceCorrections')->enabled);
    }

    public function testCorrectedInvoiceDocumentsWithWritesOff(): void
    {
        self::assertFalse(config('InvoiceCorrections')->enabled);
        helper(['form', 'url', 'settings', 'auth', 'navigation', 'html']);
        $patient = $this->db->table('patients')->where('id',$this->patient)->get()->getRowArray();
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            service('request')->setLocale($locale);
            \Config\Services::language()->setLocale($locale);
            // Active allocations only. A returned allocation leaves neither a transfer nor new cash.
            foreach ([
                [100,20,60,0,0,20,0,'ILS'],
                [80,0,0,0,25,55,0,'ILS'],
                [80,0,0,0,80,0,0,'ILS'],
                [100,40,100,30,0,0,10,'ILS'],
                [100,40,100,0,0,0,40,'ILS'],
                [80,0,0,0,0,80,0,'ILS'],
                [100,20,60,0,0,20,0,null],
                [100,20,null,0,0,0,0,'ILS'],
                [100,null,null,0,0,0,0,'ILS'],
                [100,null,0,0,0,100,0,'ILS'],
            ] as [$gross,$credits,$cash,$out,$in,$due,$credit,$unit]) {
                // Null cash models a fully settled historical invoice with no receipt evidence.
                $ledger = $cash ?? $gross;
                $finance = ['id'=>987,'transaction_type'=>'invoice','transaction_id'=>'DOC-987',
                    'transaction_date'=>'2026-11-01','created_at'=>'2026-11-01 10:00:00',
                    'service_type'=>'other','payment_method'=>'cash','description'=>'Synthetic',
                    'service_details'=>'','notes'=>'','due_date'=>null,'amount'=>$gross,'total_amount'=>$gross,
                    'discount_amount'=>0,'tax_amount'=>0,'amount_paid'=>$ledger,'balance_due'=>$gross-$ledger,
                    'payment_status'=>$due ? 'pending' : 'paid'];
                $payments = $cash ? [['id'=>1,'type'=>'payment','payment_date'=>'2026-12-01',
                    'payment_method'=>'cash','amount'=>$cash,'booked_unit'=>$unit,'notes'=>'']] : [];
                if ($credits !== null) {
                    $position = \App\Services\InvoiceCorrectionPosition::calculate(
                        $gross*100, $credits*100, ($cash ?? 0)*100, $cash === null ? $gross*100 : 0, $out*100, $in*100
                    );
                    $finance['correction_position'] = $position + [
                        'credited_base'=>$position['credits'], 'incoming_base'=>$position['incoming_allocations'],
                        'outgoing_base'=>$position['outgoing_allocations'], 'ledger_settled'=>(string)$ledger,
                        'remaining_base'=>$position['outstanding'], 'patient_credit_base'=>$position['patient_credit'],
                    ];
                }
                foreach (['show','invoice'] as $view) {
                    $this->resetRenderer();
                    $html = view('finance/'.$view, compact('finance','payments','patient') + [
                        'clinic'=>settings()->getClinicInfo(),'examination'=>null,'supplier'=>null,
                        'booked_unit'=>$unit,'base_currency'=>'USD','net_cash'=>$cash ?? 0,'paid_total'=>$cash ?? 0,
                    ]);
                    self::assertStringNotContainsString('/987/corrections', $html);
                    $text = preg_replace('/\s+/u',' ',strip_tags($html));
                    $currency = $unit ?? lang('Finance.providerCurrencyUnknown');
                    $expected = [($view === 'show' ? 'totalAmount' : 'totalAmountUpper')=>$gross,
                        'totalSettled'=>$ledger, ($view === 'show' ? 'balanceDue' : 'balanceDueLabel')=>$due];
                    if ($credits !== null) {
                        $expected += ['invoiceCredits'=>$credits,'correctedCharge'=>$gross-$credits,
                            'creditAppliedHere'=>$in,'creditAppliedElsewhere'=>$out,
                            'settledAfterTransfers'=>$ledger-$out+$in,'remainingPatientCredit'=>$credit];
                    } else {
                        self::assertStringNotContainsString(lang('Finance.correctedCharge'), $text);
                    }
                    $expected['netCashReceived'] = $unit ? $cash : null;
                    foreach ($expected as $key=>$amount) {
                        $value = $amount === null ? lang('Finance.unknown') : "$amount.00 $currency";
                        self::assertMatchesRegularExpression('~'.preg_quote(lang('Finance.'.$key),'~').':?\s*'.preg_quote($value,'~').'~u', $text, "$locale $view $key");
                    }
                }
            }
        }
    }

    public function testDiscountedInvoiceMixedMethodPartialReceiptsAndPrint(): void
    {
        $this->postFinance('/finance/store', [
            'patient_id'=>$this->patient, 'transaction_type'=>'invoice', 'service_type'=>'consultation',
            'transaction_date'=>'2026-11-01', 'description'=>'Synthetic discounted consultation',
            'amount_original'=>'123.45', 'discount_amount'=>'6.78', 'tax_percentage'=>'0.00',
            'currency'=>'ILS', 'exchange_rate'=>'1.00', 'payment_method'=>'card',
        ])->assertRedirect();
        $invoices = $this->db->table('finances')->where(['clinic_id'=>$this->clinic, 'transaction_type'=>'invoice'])
            ->get()->getResultArray();
        self::assertCount(1, $invoices, (string) session()->getFlashdata('error'));
        $invoice = $invoices[0];
        $id = (int) $invoice['id'];
        $url = "/finance/$id";
        $payments = fn () => $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic, 'finance_id'=>$id])
            ->orderBy('id')->get()->getResultArray();
        self::assertSame($this->patient, (int) $invoice['patient_id']);
        self::assertSame('card', $invoice['payment_method']);
        self::assertSame('ILS', $invoice['currency']);
        self::assertSame('1.000000', $invoice['exchange_rate']);
        self::assertSame('123.45', $invoice['amount_original']);
        self::assertSame('123.45', $invoice['amount']);
        self::assertSame('6.78', $invoice['discount_amount']);
        self::assertSame('116.67', $invoice['total_amount']);
        self::assertSame('pending', $invoice['payment_status']);
        self::assertSame('0.00', $invoice['amount_paid']);
        self::assertSame('116.67', $invoice['balance_due']);
        self::assertNull($invoice['liquidity_account']);
        self::assertSame([], $payments());

        // 12345 - 678 = 11667 cents. Both receipts leave a balance.
        $receipts = [];
        foreach ([
            ['2026-11-02', 'cash', 'safe_cash', '37.89', '37.89', '78.78'],
            ['2026-11-03', 'bank_transfer', 'bank', '54.32', '92.21', '24.46'],
        ] as [$date, $method, $account, $amount, $paid, $due]) {
            $this->login('en');
            $contextUrl = "/finance/settlement-context?operation=payment&targets=$id";
            $open = fn () => $this->withSession(session()->get())->withHeaders(['X-Studio-Settlement'=>'document'])->get($contextUrl);
            $context = $open();
            $context->assertOK();
            $wire = json_decode($context->getJSON(), true, flags: JSON_THROW_ON_ERROR)['context'];
            // Simulate an interrupted submission that never reached the writer.
            $review = $this->withSession(session()->get())->withHeaders([])->get($url . '?review=payments');
            $review->assertOK();
            self::assertStringContainsString(lang('Finance.receiptUnmatched'), $review->response()->getBody());
            $resumed = json_decode($open()->getJSON(), true, flags: JSON_THROW_ON_ERROR)['context'];
            self::assertSame($wire['request_key'], $resumed['request_key']);
            self::assertSame($wire['settlement_revision'], $resumed['settlement_revision']);
            self::assertSame('ILS', $wire['currency']);
            self::assertSame(['paid'=>$invoice['amount_paid'], 'due'=>$invoice['balance_due'], 'total'=>'116.67'], $wire['facts']);
            $terms = [
                'request_key'=>$wire['request_key'], 'settlement_revision'=>$wire['settlement_revision'],
                'payment_date'=>$date, 'amount_original'=>$amount, 'currency'=>'ILS', 'exchange_rate'=>'1.00',
                'payment_method'=>$method, 'liquidity_account'=>$account,
            ];
            $response = $this->postFinance("$url/payments", $terms);
            $response->assertOK();
            $result = json_decode($response->getJSON(), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($result['success'], $result['message'] ?? '');
            self::assertFalse($result['request_replayed']);
            $new = $result['settlement_result']['receipts']['finance'];
            self::assertCount(1, $new);
            $receipt = $new[0];
            self::assertSame('payment', $receipt['type']);
            self::assertSame($date, $receipt['payment_date']);
            self::assertSame($method, $receipt['payment_method']);
            self::assertSame($account, $receipt['liquidity_account']);
            self::assertSame('ILS', $receipt['currency']);
            self::assertSame('1.000000', $receipt['exchange_rate']);
            self::assertSame($amount, $receipt['amount_original']);
            self::assertSame($amount, $receipt['amount']);
            $receipts[] = $receipt;
            self::assertSame($receipts, $payments(), 'Each confirmation must add one receipt and preserve all previous rows.');
            $invoice = $this->db->table('finances')->where(['clinic_id'=>$this->clinic, 'id'=>$id])->get()->getRowArray();
            self::assertSame('card', $invoice['payment_method']);
            self::assertSame('partial', $invoice['payment_status']);
            self::assertSame($paid, $invoice['amount_paid']);
            self::assertSame($due, $invoice['balance_due']);

            foreach (['en'=>'ltr', 'ar'=>'rtl'] as $locale=>$direction) {
                if ($locale === 'ar') {
                    $this->login($locale);
                }
                $detail = $this->withSession($_SESSION)->withHeaders([])->get($url);
                $detail->assertOK();
                $html = $detail->response()->getBody();
                if ($locale === 'en') {
                    self::assertStringContainsString(lang('Finance.paymentRecordedNotice'), $html);
                    self::assertStringContainsString('href="#receipt-'.$receipt['id'].'"', $html);
                    // Losing this GET after the server has rendered it must not issue a new payment key.
                    self::assertSame(1, preg_match('/data-settlement-review="([a-f0-9]{64})"/', $html, $reviewed));
                    $open()->assertStatus(409);
                    $again = $this->withSession(session()->get())->withHeaders([])->get($url . '?review=payments');
                    $again->assertOK();
                    self::assertStringContainsString('data-settlement-review="' . $reviewed[1] . '"', $again->response()->getBody());
                    $open()->assertStatus(409);
                    $next = $this->withSession(session()->get())->withHeaders([
                        'X-Studio-Settlement'=>'document', 'X-Studio-Review'=>$reviewed[1],
                    ])->get($contextUrl);
                    $next->assertOK();
                    $newContext = json_decode($next->getJSON(), true, flags: JSON_THROW_ON_ERROR)['context'];
                    self::assertNotSame($wire['request_key'], $newContext['request_key']);
                    self::assertSame($due, $newContext['facts']['due']);
                    self::assertSame($receipts, $payments());
                }
                $print = $this->postFinance("$url/invoice/print", ['print_request'=>bin2hex(random_bytes(16))]);
                $print->assertOK();
                self::assertStringContainsString('window.print()', $print->response()->getBody());
                foreach (['detail'=>$html, 'print'=>$print->response()->getBody()] as $view=>$body) {
                    self::assertStringContainsString('lang="'.$locale.'" dir="'.$direction.'"', $body);
                    self::assertStringContainsString($invoice['transaction_id'], $body);
                    $this->assertPartialInvoiceDocument($body, $view === 'print', $receipts, $paid, $due);
                }
            }
        }
        foreach (['en'=>'ltr', 'ar'=>'rtl'] as $locale=>$direction) {
            $this->login($locale);
            $copy = $this->get("$url/invoice?receipt=" . $receipts[0]['id']);
            $copy->assertOK();
            $html = $copy->response()->getBody();
            self::assertStringContainsString('lang="'.$locale.'" dir="'.$direction.'"', $html);
            self::assertStringNotContainsString(lang('Finance.receiptNumber'), $html);
            self::assertStringContainsString($invoice['transaction_id'], $html);
            self::assertStringContainsString('37.89 ILS', $html);
            self::assertStringContainsString('78.78 ILS', $html);
            self::assertStringNotContainsString('54.32 ILS', $html);
            self::assertStringNotContainsString('24.46 ILS', $html);
            self::assertStringNotContainsString('request_key', $html);
            try {
                $this->get("$url/invoice?receipt=999999999")->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
        }
        // An old cached balance cannot contradict the patient account or manufacture a historical due.
        $this->db->table('finances')->where(['clinic_id'=>$this->clinic, 'id'=>$id])
            ->update(['balance_due'=>'0.00','payment_status'=>'paid']);
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $detail = $this->get($url);
            $detail->assertOK();
            $html = $detail->response()->getBody();
            self::assertStringContainsString('id="record-payment"', $html);
            $this->assertPartialInvoiceDocument($html, false, $receipts, '92.21', '24.46');
            $copy = $this->get("$url/invoice?receipt=" . $receipts[0]['id']);
            $copy->assertOK();
            self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), $copy->response()->getBody());
        }
        self::assertSame($receipts, $payments());
    }

    private function assertPartialInvoiceDocument(string $html, bool $print, array $receipts, string $paid, string $due): void
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        $fields = [];
        foreach ($xpath->query('//div[dt and dd] | //dl[dt and dd] | //div[@class="fr-breakdown"]//div[span]') as $pair) {
            $label = $xpath->evaluate('normalize-space(dt | span[1])', $pair);
            $fields[$label] = $xpath->evaluate('normalize-space(dd | span[2])', $pair);
        }
        foreach ([
            'invoicePaymentMethod'=>lang('Finance.card'), 'status'=>lang('Finance.partial'),
            ($print ? 'serviceAmountLabel' : 'subtotal')=>'123.45 ILS',
            ($print ? 'discountLabel' : 'discount')=>'-6.78 ILS',
            ($print ? 'totalAmountUpper' : 'totalAmount')=>'116.67 ILS',
            'netCashReceived'=>"$paid ILS", 'totalSettled'=>"$paid ILS",
            ($print ? 'balanceDueLabel' : 'balanceDue')=>"$due ILS",
        ] as $key=>$value) {
            self::assertSame($value, $fields[lang('Finance.'.$key)] ?? null, $key);
        }
        $rows = $print ? '//section[h2="'.lang('Finance.paymentHistory').'"]' : '//tr[starts-with(@id,"receipt-")]';
        self::assertCount(count($receipts), $xpath->query($rows));
        foreach ($receipts as $receipt) {
            $amount = '+'.$receipt['amount'].' ILS';
            $match = $print ? '[.//dd/bdi="'.$amount.'"]' : '[@id="receipt-'.$receipt['id'].'"]';
            $row = $xpath->query($rows.$match);
            self::assertCount(1, $row);
            $method = lang('Finance.'.$receipt['payment_method']);
            $date = formatDate($receipt['payment_date']);
            if ($print) {
                foreach (['date'=>$date, 'method'=>$method, 'amount'=>$amount] as $key=>$value) {
                    $path = 'normalize-space(.//div[dt="'.lang('Finance.'.$key).'"]/dd)';
                    self::assertSame($value, $xpath->evaluate($path, $row->item(0)), $key);
                }
            } else {
                $account = lang('Finance.liquidityAccount.'.$receipt['liquidity_account']);
                foreach (['td[1]/bdi[1]'=>$date, 'td[3]'=>$method, 'td[4]'=>$account, 'td[6]'=>$amount, 'td[7]'=>$amount] as $path=>$value) {
                    self::assertSame($value, $xpath->evaluate("normalize-space($path)", $row->item(0)), $path);
                }
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    public function testCashierSeesOnlyFinancialWarningOnMixedPartialInvoice(string $locale): void
    {
        $db = $this->db;
        $scope = ['clinic_id'=>$this->clinic,'patient_id'=>$this->patient];
        $insert = static function (string $table, array $fields) use ($db): int {
            self::assertTrue($db->table($table)->insert($fields));
            return (int)$db->insertID();
        };
        $exam = $insert('examinations',$scope + [
            'examination_id'=>$this->prefix,'examination_date'=>'2026-01-01','examination_type'=>'initial',
            'chief_complaint'=>'Private finding 73','status'=>'completed','created_by'=>$this->actor,
        ]);
        $treatment = $insert('treatments',$scope + [
            'examination_id'=>$exam,'treatment_id'=>$this->prefix,'treatment_type'=>'filling',
            'treatment_name'=>'Private treatment 73','status'=>'completed','created_by'=>$this->actor,
        ]);
        $invoice = $insert('finances',$scope + [
            'transaction_id'=>$this->prefix,'transaction_type'=>'invoice','transaction_date'=>'2026-01-01',
            'payment_status'=>'partial','service_type'=>'treatment','amount'=>55,'amount_original'=>55,
            'currency'=>'ILS','exchange_rate'=>1,'payment_method'=>'cash','total_amount'=>55,'amount_paid'=>20,'balance_due'=>35,
            'created_by'=>$this->actor,'created_at'=>'2026-01-01 10:00:00',
        ]);
        $insert('finance_payments',[
            'clinic_id'=>$this->clinic,'finance_id'=>$invoice,'type'=>'payment','amount'=>20,'amount_original'=>20,
            'currency'=>'ILS','exchange_rate'=>1,'payment_method'=>'cash','payment_date'=>'2026-01-01',
            'created_at'=>'2026-01-01 10:01:00','created_by'=>$this->actor,
        ]);
        $line = $scope + ['finance_id'=>$invoice,'charge_date'=>'2026-01-01','currency'=>'ILS','status'=>'invoiced'];
        $valid = $insert('clinical_charge_lines',$line + [
            'procedure_name'=>'Unaffected service','net_production_amount'=>15,
        ]);
        $affected = $insert('clinical_charge_lines',$line + [
            'treatment_id'=>$treatment,'procedure_name'=>'Private procedure 73','tooth_numbers'=>'21,22',
            'net_production_amount'=>40,
        ]);
        $actor = $this->visitStaff('Cashier',['finance'=>['view']]);
        $read = function () use ($db,$invoice,$actor,$locale): string {
            $this->login($locale);
            session()->set(['user_id'=>$actor,'identity'=>$db->table('users')->where('id',$actor)->get()->getRow('email')]);
            $page = $this->withSession(session()->get())->get("/finance/$invoice");
            $page->assertOK();
            return html_entity_decode($page->getBody());
        };
        $before = $read();
        $warning = lang('Finance.sourceReviewRequired');
        self::assertNotEmpty($warning);
        self::assertNotSame('Finance.sourceReviewRequired',$warning);
        self::assertStringNotContainsString($warning,$before);
        $this->login($locale);
        $trail = new \App\Services\MoneyTrailService($db);
        $document = ['id'=>$invoice] + $scope;
        self::assertSame(['direct'=>false,'charges'=>[]], $trail->correctionReview($document));
        $this->markVisitAndCheckOriginals($exam,$this->actor);
        $db->transBegin();
        try {
            $review = $trail->correctionReview($document, true);
            self::assertFalse($review['direct']);
            self::assertSame([$affected], $review['charges']);
            self::assertArrayHasKey('revision', $review);
        } finally {
            $db->transRollback();
        }
        self::assertSame([$invoice=>true], $trail->affectedIds($this->clinic, [$invoice]));
        $html = $read();
        self::assertStringContainsString($warning,strip_tags($html));
        self::assertStringContainsString('href="#payment-history"', $html);
        self::assertStringContainsString('Unaffected service', $html);
        foreach (['15.00','40.00','35.00','20.00'] as $amount) self::assertStringContainsString($amount,strip_tags($html));
        foreach (['Private finding 73','Private treatment 73','Private procedure 73','21,22',
            "href=\"".site_url("examination/$exam"),"href=\"".site_url("treatment/$treatment"),
            \App\Services\ExaminationError::REASON,\App\Services\ExaminationError::BODY] as $private) {
            self::assertStringNotContainsString($private,$html);
        }
        $lines = (new \App\Services\MoneyTrailService($db))->invoiceLines($this->clinic,$invoice);
        self::assertCount(2,$lines);
        $flags = array_column($lines,'entered_in_error','id');
        self::assertCount(2,$flags);
        self::assertSame(0,(int)$flags[$valid]);
        self::assertSame(1,(int)$flags[$affected]);

        $trail = new \App\Services\MoneyTrailService($db, false);
        $ledger = new \App\Services\PatientLedgerActions(false, false, false, false);
        $copy = $db->table('finances')->where('id',$invoice)->get()->getRowArray();
        unset($copy['id']);
        foreach ([
            ['examination_id'=>$exam],
            ['source_entity_type'=>'examination','source_entity_id'=>$exam],
            ['source_entity_type'=>'treatment','source_entity_id'=>$treatment],
            ['source_entity_type'=>'manual','source_entity_id'=>$exam],
        ] as $index=>$source) {
            $id = $insert('finances', $source + ['transaction_id'=>'LEG'.bin2hex(random_bytes(6)),
                'description'=>'Copied finding 73'] + $copy);
            $documents = $trail->forPatient($this->clinic,$this->patient,true)['finance_rows'];
            $document = array_column($documents,null,'id')[$id];
            [$rows] = $ledger->rows([$document],[],[],[],[],[],[]);
            if ($index === 3) {
                self::assertStringContainsString('Copied finding 73',$rows[0]['record_note']);
            } else {
                self::assertSame($warning,$rows[0]['record_note']);
                self::assertStringNotContainsString('Copied finding 73',json_encode($rows,JSON_THROW_ON_ERROR));
                self::assertSame([], $trail->correctionSources($document,true,true));
            }
            self::assertSame('Copied finding 73',$db->table('finances')->where('id',$id)->get()->getRow('description'));
        }
        $this->login($locale);
        $second = $insert('examinations',$scope + [
            'examination_id'=>'E'.bin2hex(random_bytes(5)), 'examination_date'=>'2026-01-02',
            'examination_type'=>'initial','chief_complaint'=>'Second assessment','status'=>'completed','created_by'=>$this->actor,
        ]);
        $legacy = $insert('finances', ['transaction_id'=>'LEG'.bin2hex(random_bytes(6)), 'examination_id'=>$second,
            'source_entity_type'=>'treatment','source_entity_id'=>$treatment] + $copy);
        $mixed = ['id'=>$legacy] + $scope;
        $before = $trail->correctionReview($mixed);
        self::assertTrue($before['direct']);
        $this->markVisitAndCheckOriginals($second,$this->actor);
        $after = $trail->correctionReview($mixed);
        self::assertTrue($after['direct']);
        self::assertNotSame($before['revision'], $after['revision']);
    }

    private function markVisitAndCheckOriginals(int $id, int $signer): void
    {
        $db = $this->db;
        $exam = $db->table('examinations')->where(['clinic_id'=>$this->clinic,'id'=>$id])->get()->getRowArray();
        $notes = new \App\Services\ExaminationNoteGovernanceService($db);
        $signed = $notes->sign($this->clinic,$id,$signer,'Signer',$notes::revision($exam));
        $review = \App\Services\ExaminationError::review($db,$this->clinic,$id,$signed['signature']['content_hash']);
        self::assertSame(1,$review['documents']);
        $snapshot = fn() => array_map(fn($table) => $db->table($table)->where('clinic_id',$this->clinic)
            ->orderBy('id')->get()->getResultArray(), [
                'examinations','examination_note_signatures','treatments','clinical_procedures','appointments',
                'clinical_charge_lines','finances','finance_payments','inventory','inventory_usage',
                'inventory_stock_movements','provider_payouts','provider_payout_payments',
            ]);
        $before = $snapshot();
        $after = $notes->markEnteredInError($this->clinic,$id,$signer,'Signer',$review['revision']);
        self::assertTrue(\App\Services\ExaminationError::marked($after['addenda']));
        self::assertSame($before,$snapshot());
    }

    public function testInvoiceEvidenceInBothLanguagesAndPrint(): void
    {
        $db = $this->db;
        $owner = ['clinic_id'=>$this->clinic, 'patient_id'=>$this->patient];
        $db->table('finances')->insert($owner + [
            'transaction_id'=>'DOC'.bin2hex(random_bytes(6)), 'transaction_type'=>'invoice',
            'amount'=>100,'amount_original'=>100,'currency'=>'ILS','exchange_rate'=>1,
            'amount_paid'=>0,'balance_due'=>100,'payment_status'=>'pending','payment_method'=>'cash',
            'transaction_date'=>'2026-11-01','created_at'=>'2026-11-01 10:00:00','created_by'=>$this->actor,
        ]);
        $id = $db->insertID();
        $finance = $db->table('finances')->where('id',$id)->get()->getRowArray();
        $db->table('treatments')->insert($owner + ['treatment_id'=>'TX'.bin2hex(random_bytes(5)),
            'treatment_type'=>'other','treatment_name'=>'Synthetic treatment']);
        $treatment = $db->insertID();
        $db->table('clinical_charge_lines')->insert($owner + ['treatment_id'=>$treatment,
            'procedure_name'=>'Synthetic charge','currency'=>'ILS','net_production_amount'=>100,
            'finance_id'=>$id,'charge_date'=>'2026-11-01']);
        $usage = ['clinic_id'=>$this->clinic,'treatment_id'=>$treatment,'total_cost'=>16,
            'usage_date'=>'2026-11-01','items_used'=>'[]','recorded_by'=>$this->actor];
        $db->table('inventory_usage')->insert($usage);
        $usageId = $db->insertID();
        $detail = fn () => $this->withSession(session()->get())->get('/finance/'.$id)->response()->getBody();
        $initial = $detail();
        self::assertStringContainsString('16.00 '.lang('Finance.providerCurrencyUnknown'), $initial);
        (new \App\Services\FinanceLedgerService())->upsertInventoryUsageCogsExpense(
            $this->clinic,$usageId,$usage,$this->patient,$this->actor
        );
        $this->changeBaseToUsd();
        $screen = $detail();
        self::assertStringContainsString('16.00 ILS',$screen);
        self::assertStringContainsString('100.00 ILS',$screen);
        self::assertStringNotContainsString('16.00 USD',$screen);

        // Render synthetic adjustment rows even on profiles whose payment enum predates write-offs.
        $patient = $this->db->table('patients')->where('id',$this->patient)->get()->getRowArray();
        $lines = [];
        foreach ([['ILS',12],['EUR',30],['ILS',8],[null,7],[null,9]] as $i=>[$unit,$net]) {
            $lines[] = ['id'=>$i+1,'treatment_id'=>1,'procedure_name'=>'Example <A>',
                'currency'=>$unit,'net_production_amount'=>$net];
        }
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            service('request')->setLocale($locale);
            $document = ['patient'=>$patient, 'clinic'=>settings()->getClinicInfo(), 'examination'=>null,
                'supplier'=>null, 'currentInvoice'=>['status'=>'unknown', 'due'=>null, 'eligible'=>false]];
            foreach (['show','invoice'] as $view) {
                $this->resetRenderer();
                $mixed = view('finance/'.$view, $document + [
                    'finance'=>['amount_paid'=>60, 'balance_due'=>40, 'payment_status'=>'partial'] + $finance,
                    'booked_unit'=>'ILS', 'net_cash'=>60, 'paid_total'=>60,
                    'payments'=>[['id'=>1, 'type'=>'payment', 'payment_date'=>'2026-12-01',
                        'payment_method'=>'cash', 'amount'=>60, 'booked_unit'=>'USD', 'notes'=>'']],
                ]);
                foreach (['netCashReceived','totalSettled'] as $key) {
                    self::assertMatchesRegularExpression('~'.preg_quote(lang('Finance.'.$key),'~').'\s*'
                        .preg_quote(lang('Finance.unknown'),'~').'~u', strip_tags($mixed), "$locale $view $key");
                }
                self::assertStringContainsString('+60.00 USD', $mixed);
                self::assertStringNotContainsString('60.00 ILS', $mixed);

                $this->resetRenderer();
                $unknown = lang('Finance.providerCurrencyUnknown');
                $legacy = view('finance/'.$view, $document + [
                    // Both total and original defaulted to zero on this older positive line.
                    'finance'=>['amount_original'=>'0.00', 'total_amount'=>'0.00', 'exchange_rate'=>'1.000000', 'amount_paid'=>0,
                        'balance_due'=>100, 'payment_status'=>'pending'] + $finance,
                    'booked_unit'=>$unknown, 'payments'=>[], 'paid_total'=>0, 'net_cash'=>0,
                ]);
                self::assertStringContainsString("100.00 $unknown", strip_tags($legacy));
                self::assertStringNotContainsString('0.00 ILS', $legacy);
                self::assertStringNotContainsString('<dt>'.lang('Finance.exchangeRate').'</dt>', $legacy);
            }
            $payments = [];
            foreach ([
                [null,0,null,100,0], ['payment',60,60,60,40], ['adjustment',40,60,100,0],
                ['refund',15,45,85,15], ['void',45,0,40,60],
            ] as [$type,$amount,$cash,$settled,$due]) {
                if ($type) {
                    $payments[] = ['id'=>count($payments)+1,'type'=>$type,'payment_date'=>'2026-12-01',
                        'payment_method'=>'cash','amount'=>$amount,'booked_unit'=>'ILS','notes'=>''];
                }
                // A stale cache must not replace the posted receipt in the payment dialog.
                $finance['amount_paid'] = $type === 'payment' ? 10 : $settled;
                $finance['balance_due'] = $due;
                $finance['payment_status'] = $due ? 'partial' : 'paid';
                foreach (['show','invoice'] as $view) {
                    $this->resetRenderer();
                    $html = view('finance/'.$view, compact('finance','payments','patient') + [
                        'clinic'=>settings()->getClinicInfo(),'examination'=>null,'supplier'=>null,
                        'booked_unit'=>'ILS','base_currency'=>'USD','net_cash'=>$cash ?? 0,
                        'paid_total'=>$payments ? $settled : 0,'billed_clinical_charge_lines'=>$lines,
                        'billed_inventory_usage_rows'=>[['treatment_id'=>1,'total_cost'=>6]],
                    ]);
                    $text = preg_replace('/\s+/u',' ',strip_tags($html));
                    $expected = ['netCashReceived'=>$cash === null ? lang('Finance.unknown') : "$cash.00 ILS",
                        'totalSettled'=>"$settled.00 ILS", ($view === 'show' ? 'balanceDue' : 'balanceDueLabel')=>"$due.00 ILS"];
                    if ($view === 'show' && $type === 'payment') {
                        self::assertStringContainsString('data-settlement-fact="paid">60.00 ILS<', $html);
                    }
                    if (count($payments) >= 2) $expected['noncashWriteOff'] = '40.00 ILS';
                    foreach ($expected as $key=>$value) {
                        self::assertTrue((bool) preg_match('~'.preg_quote(lang('Finance.'.$key),'~').':?\s*'.preg_quote($value,'~').'~u',$text), "$locale $view $key $value");
                    }
                    $unknown = lang('Finance.providerCurrencyUnknown');
                    self::assertStringContainsString("20.00 ILS · 30.00 EUR · 7.00 $unknown · 9.00 $unknown",$text);
                    if ($view === 'show') self::assertStringContainsString("6.00 $unknown",$text);
                    self::assertStringNotContainsString('66.00 USD',$text);
                }
            }
        }
    }

    public function testPaymentRecoveryMessagesAndHistory(): void
    {
        $id = (int) $this->salary('Recovery', 'pending', '0.00')['id'];
        $url = '/finance/' . $id;
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $issue = fn () => array_intersect_key($requests->issue($this->clinic, $this->actor, 'payment', [$id]),
            array_flip(['request_key', 'settlement_revision']));
        $terms = ['currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'bank_transfer',
            'liquidity_account'=>'bank', 'payment_date'=>'2026-11-03'];
        $submit = fn ($wire, $amount) => $this->postFinance($url.'/payments', $wire + $terms + ['amount'=>$amount]);
        $show = fn () => $this->withSession($_SESSION)->get($url)->response()->getBody();
        $wire = $issue();
        $stale = $issue();
        foreach (['en', 'ar'] as $locale) {
            $this->login($locale);
            $result = json_decode($submit($wire, '1000.01')->getJSON(), true);
            self::assertSame(lang('Finance.invalidPaymentAmount', [], $locale), $result['message']);
        }
        $result = json_decode($submit($wire, '1000.00')->getJSON(), true);
        self::assertTrue($result['success'], json_encode($result));
        $receipt = $result['settlement_result']['receipts']['finance'][0]['id'];
        $html = $show();
        self::assertStringContainsString(lang('Finance.paymentRecordedNotice'), $html);
        self::assertStringContainsString('href="#receipt-'.$receipt.'"', $html);
        self::assertStringContainsString(lang('Finance.bankTransfer'), $html);
        self::assertTrue(json_decode($submit($wire, '1000.00')->getJSON(), true)['request_replayed']);
        self::assertStringContainsString(lang('Finance.replayNotice'), $show());
        self::assertSame('SETTLEMENT_STALE', json_decode($submit($stale, '1.00')->getJSON(), true)['error']);
        self::assertTrue(json_decode($submit($issue(), '1.00')->getJSON(), true)['settlement_result']['outcome']['already_paid']);
        self::assertStringContainsString(lang('Finance.alreadyPaidNotice'), $show());
        self::assertSame(1, $this->db->table('finance_payments')->where('finance_id', $id)->countAllResults());
        $this->changeBaseToUsd();
        self::assertTrue($requests->issue($this->clinic, $this->actor, 'payment', [$id])['booking_conflict']);
        self::assertTrue(json_decode($submit($wire, '1000.00')->getJSON(), true)['request_replayed']);
        self::assertStringContainsString('0.00 ILS', $show());
    }

    public function testWebPrecisionIsCheckedAfterExactPaymentReplay(): void
    {
        $id = (int) $this->salary('Precision replay', 'pending', '0.00')['id'];
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $issue = fn () => array_intersect_key($requests->issue($this->clinic, $this->actor, 'payment', [$id]),
            array_flip(['request_key', 'settlement_revision']));
        $terms = ['amount_original'=>'100.00', 'currency'=>'USD', 'exchange_rate'=>'3.456789',
            'payment_method'=>'cash', 'liquidity_account'=>'safe_cash', 'payment_date'=>'2026-11-03'];
        $wire = $issue();
        $this->db->transBegin();
        $claim = $requests->claim($this->clinic, $this->actor, 'payment', [$id], $wire, $terms);
        $receipt = $requests->complete($claim);
        self::assertTrue($this->db->transCommit());
        $path = '/finance/'.$id.'/payments';
        $retry = json_decode($this->postFinance($path, $terms + $wire)->getJSON(), true);
        self::assertTrue($retry['request_replayed']);
        self::assertSame($receipt, $retry['settlement_result']);
        $this->postFinance($path, ['exchange_rate'=>'3.46'] + $terms + $wire)->assertStatus(409);
        foreach ([$terms, ['amount_original'=>'100.001', 'exchange_rate'=>'3.46'] + $terms] as $invalid) {
            $response = json_decode($this->postFinance($path, $invalid + $issue())->getJSON(), true);
            self::assertFalse($response['success']);
        }
        self::assertSame(0, $this->db->table('finance_payments')->where('finance_id', $id)->countAllResults());
        $paid = json_decode($this->postFinance($path, ['exchange_rate'=>'3.46'] + $terms + $issue())->getJSON(), true);
        self::assertTrue($paid['success']);
        self::assertSame('346.00', $this->db->table('finance_payments')->where('finance_id', $id)->get()->getRow('amount'));
    }

    public function testExpenseValidationRetryKeepsOriginalReviewAndRejectsStaleTabs(): void
    {
        $bill = $this->salary('Review payee', 'pending', '0.00');
        $id = (int) $bill['id'];
        $edit = "/finance/$id/edit";
        $url = "/finance/$id/update";
        $wire = static function (string $html): array {
            $fields = [];
            foreach (['request_key', 'settlement_revision'] as $name) {
                self::assertSame(1, preg_match_all('/name="'.$name.'" value="([^"]+)"/', $html, $matches), $name);
                $fields[$name] = $matches[1][0];
            }
            return $fields;
        };
        $post = function (array $fields) use ($url) {
            // A native form follows redirects and keeps the other tab's temporary retry token.
            $hash = csrf_hash();
            return $this->withSession()->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash])
                ->post($url, $fields + [config('Security')->tokenName=>$hash]);
        };
        $base = ['counterparty_name'=>$bill['counterparty_name'], 'expense_category'=>'salaries',
            'currency'=>'ILS', 'exchange_rate'=>'1', 'amount_original'=>'1000.00'];
        $first = $wire($this->retryPage($edit));
        $second = $wire($this->retryPage($edit));
        self::assertNotSame($first['request_key'], $second['request_key']);
        self::assertSame($first['settlement_revision'], $second['settlement_revision']);
        $bad = ['amount_original'=>'0', 'notes'=>'First draft & details'];
        $retry = $this->retryLocation($post($bad + $first + $base), $edit);
        $delayed = $this->retryLocation($post(['notes'=>'Second draft'] + $bad + $second + $base), $edit);
        session()->set('_ci_old_input', ['post'=>['notes'=>'Unrelated draft']]);
        $html = $this->retryPage($retry);
        self::assertStringContainsString('First draft & details', $html);
        self::assertStringNotContainsString('Second draft', $html);
        self::assertStringNotContainsString('Unrelated draft', $html);
        self::assertSame($first, $wire($html));
        $post(['notes'=>'Saved correction', 'expense_category'=>'rent'] + $wire($html) + $base)->assertRedirect();
        $snapshot = fn() => array_map(fn($table) => $this->db->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','finance_payments','finance_settlement_requests','activity_logs']);
        $saved = $snapshot();
        self::assertSame('Saved correction', $saved[0][0]['notes']);
        self::assertSame('rent', $saved[0][0]['expense_category']);
        self::assertCount(1, $saved[2]);
        self::assertSame($first['request_key'], $saved[2][0]['request_key']);

        // The competing save can land before the validation redirect, or after the form is displayed.
        $latest = $this->retryPage($delayed);
        self::assertStringContainsString(lang('Studio.recordNeedsReview'), $latest);
        self::assertStringNotContainsString('Second draft', $latest);
        self::assertStringContainsString('Saved correction', $latest);
        self::assertNotSame($second['settlement_revision'], $wire($latest)['settlement_revision']);
        $conflict = $post(['notes'=>'Unseen overwrite'] + $second + $base);
        $review = $this->retryPage($this->retryLocation($conflict, $edit));
        self::assertStringContainsString(lang('Finance.settlementConflictHelp'), $review);
        self::assertStringNotContainsString('Unseen overwrite', $review);
        self::assertStringContainsString('Saved correction', $review);
        self::assertSame($saved, $snapshot());
    }

    public function testExpenseRetryAfterBaseChangeReturnsOriginalReceiptAndRejectsChangedTerms(): void
    {
        $id = (int) $this->salary('Expense replay', 'pending', '0.00')['id'];
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $issue = fn () => array_intersect_key($requests->issue($this->clinic, $this->actor, 'update', [$id]),
            array_flip(['request_key', 'settlement_revision']));
        $terms = ['counterparty_name' => 'Expense replay', 'expense_category' => 'salaries', 'currency' => 'USD',
            'exchange_rate' => '3.60', 'amount_original' => '100', 'payment_status' => 'partial', 'payment_method' => 'cash',
            'amount_paid' => '40', 'paid_date' => '2026-11-03', 'transaction_date' => '2026-11-01'];
        $wire = $issue();
        $url = '/finance/' . $id . '/update';
        $this->postFinance($url, $terms + $wire)->assertRedirect();
        $receipts = fn () => $this->db->table('finance_payments')->where('finance_id', $id)->get()->getResultArray();
        $before = $receipts();
        self::assertCount(1, $before);
        $audit = $this->db->table('activity_logs')->where(['entity_type' => 'finance', 'entity_id' => $id,
            'clinic_id' => $this->clinic, 'action' => 'update'])->get()->getRowArray();
        $proof = json_decode($audit['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ILS', $proof['booked_currency']);
        self::assertSame((int) $before[0]['id'], $proof['receipt_id']);
        $this->changeBaseToUsd();
        $this->postFinance($url, $terms + $wire)->assertRedirectTo(base_url('finance/' . $id));
        $this->postFinance($url, ['amount_original' => '120'] + $terms + $wire)->assertStatus(409);
        $this->postFinance($url, ['notes' => 'Metadata only'] + $terms + $issue())->assertRedirect();
        self::assertSame('Metadata only', $this->db->table('finances')->where('id', $id)->get()->getRow('notes'));
        self::assertSame($before, $receipts());
    }

    public function testApiFinanceUnexpectedFailuresLogOnlyFixedEventsAndRollBack(): void
    {
        $id = (int) $this->salary('Synthetic private marker', 'pending', '0.00')['id'];
        $before = $this->invoiceSnapshot();
        try {
            \App\Libraries\ApiRuntimeContext::setClinicId($this->clinic);
            \App\Libraries\ApiRuntimeContext::setUserId($this->actor);
            foreach (['create','update','delete'] as $operation) {
                $request = clone service('request');
                $request->setBody(json_encode($operation === 'create' ? [
                    'transaction_type'=>'invoice','patient_id'=>$this->patient,'transaction_date'=>'2026-11-01',
                    'amount'=>100,'currency'=>'ILS',
                ] : ['notes'=>'Synthetic change'], JSON_THROW_ON_ERROR));
                $controller = new \App\Controllers\Api\Finance();
                $controller->initController($request, service('response', null, false), service('logger'));
                $fail = static function ($query) use ($operation): void {
                    $sql = str_replace('`', '', (string) $query);
                    $pattern = match ($operation) {
                        'create'=>'/INSERT INTO finances/i',
                        'update'=>'/UPDATE finances/i',
                        'delete'=>'/FROM finances.*FOR UPDATE/is',
                    };
                    if (preg_match($pattern, $sql)) {
                        throw new \RuntimeException('SYNTHETIC_PRIVATE_FINANCE_DETAIL');
                    }
                };
                \CodeIgniter\Events\Events::on('DBQuery', $fail);
                try {
                    $response = $operation === 'create' ? $controller->create() : $controller->$operation($id);
                } finally {
                    \CodeIgniter\Events\Events::removeListener('DBQuery', $fail);
                }
                self::assertSame(500, $response->getStatusCode(), $operation);
                $this->assertLogged('error', 'API_FINANCE_'.strtoupper($operation).'_FAILED');
                self::assertFalse(\CodeIgniter\Test\TestLogger::didLog('error', 'SYNTHETIC_PRIVATE_FINANCE_DETAIL', false));
                self::assertStringNotContainsString('SYNTHETIC_PRIVATE_FINANCE_DETAIL', $response->getBody());
                self::assertSame(0, $this->db->transDepth);
                self::assertSame($before, $this->invoiceSnapshot());
            }
        } finally {
            \App\Libraries\ApiRuntimeContext::clear();
        }
    }

    public function testApiCreateUsesClinicCurrencyInsteadOfSessionAndAuditsTheStoredAmounts(): void
    {
        $this->changeBaseToUsd();
        $create = function (array $money) {
            $request = clone service('request');
            $request->setBody(json_encode($money + [
                'transaction_type' => 'invoice', 'patient_id' => $this->patient, 'transaction_date' => '2026-11-01',
            ], JSON_THROW_ON_ERROR));
            $controller = new \App\Controllers\Api\Finance();
            $controller->initController($request, service('response', null, false), service('logger'));
            return $controller->create();
        };
        try {
            \App\Libraries\ApiRuntimeContext::setClinicId($this->clinic);
            \App\Libraries\ApiRuntimeContext::setUserId($this->actor);
            foreach ([
                ['amount_original' => '10000000000', 'currency' => 'ILS', 'exchange_rate' => '0.000001'],
                ['amount_original' => '1', 'currency' => 'ILS', 'exchange_rate' => '1000000'],
                ['amount' => 90000000, 'currency' => 'USD', 'tax_percentage' => 20],
                ['amount' => 10, 'currency' => 'USD', 'exchange_rate' => 2],
                ['amount' => 10, 'currency' => 'ILS'],
                ['amount' => 10, 'amount_original' => 5, 'currency' => 'ILS', 'exchange_rate' => 3],
            ] as $invalid) {
                self::assertSame(400, $create($invalid)->getStatusCode());
            }
            self::assertSame(0, $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
            $response = $create(['currency' => 'ILS', 'amount_original' => '1.04', 'exchange_rate' => '3.6']);
            self::assertSame(201, $response->getStatusCode(), $response->getBody());
            $row = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(3.74, (float) $row['amount']);
            self::assertSame(3.74, (float) $row['balance_due']);
            $firstReference = $row['transaction_id'];
            self::assertMatchesRegularExpression('/^INV[A-F0-9]{16}$/D', $firstReference);
            $audit = $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'finance',
                'entity_id' => $row['id'], 'action' => 'create'])->get()->getRowArray();
            self::assertSame('USD', json_decode($audit['metadata'], true, flags: JSON_THROW_ON_ERROR)['booked_currency']);
            $converted = $create(['currency' => 'ILS', 'amount_original' => '5000', 'exchange_rate' => '3.000031', 'tax_percentage' => 10]);
            self::assertSame(201, $converted->getStatusCode(), $converted->getBody());
            $row = json_decode($converted->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertNotSame($firstReference, $row['transaction_id']);
            self::assertSame(15000.16, (float) $row['amount']);
            self::assertSame(16500.18, (float) $row['balance_due']);
        } finally {
            \App\Libraries\ApiRuntimeContext::clear();
        }
    }

    public function testApiPartialEditUsesLockedBookingAndDeniesWrongTenant(): void
    {
        $id = (int) $this->salary('API evidence', 'pending', '0.00')['id'];
        $service = new \App\Services\FinanceApiMutationService($this->db);
        $setContext = function (int $clinic): void {
            \App\Libraries\ApiRuntimeContext::setClinicId($clinic);
            \App\Libraries\ApiRuntimeContext::setUserId($this->actor);
        };
        try {
            $setContext($this->clinic);
            $row = $service->updateFinance($this->clinic, $id, ['currency' => 'USD', 'amount_original' => '20', 'exchange_rate' => '3.6']);
            self::assertSame(72.0, (float) $row['amount']);
            $row = $service->updateFinance($this->clinic, $id, ['amount_original' => '30']);
            self::assertSame(108.0, (float) $row['amount']);
            \App\Libraries\ApiRuntimeContext::clear();
            $this->changeBaseToUsd();
            $setContext($this->clinic);
            try {
                $service->updateFinance($this->clinic, $id, ['amount_original' => '40']);
                self::fail('A historical document was repriced.');
            } catch (\DomainException $e) {
                self::assertSame(lang('Finance.settlementConflictHelp'), $e->getMessage());
            }
            $row = $service->updateFinance($this->clinic, $id, ['notes' => 'Preserve unit']);
            self::assertSame(108.0, (float) $row['amount']);
            self::assertSame('Preserve unit', $row['notes']);
            $setContext($this->otherClinic);
            $this->expectException(\App\Services\FinanceNotFoundException::class);
            $service->updateFinance($this->otherClinic, $id, ['amount' => '10']);
        } finally {
            \App\Libraries\ApiRuntimeContext::clear();
        }
    }

    public function testBulkReplaySurvivesCurrencyChangeButFreshRequestsFailClosed(): void
    {
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $service = new \App\Services\FinanceSettlementService($this->db);
        $paid = (int) $this->salary('Bulk paid', 'pending', '0.00')['id'];
        $open = (int) $this->salary('Bulk open', 'pending', '0.00')['id'];
        $issue = fn ($id) => $requests->issue($this->clinic, $this->actor, 'mark_paid', [$id]);
        $settle = fn ($id, $wire, $terms = []) => $service->bulkSettle($this->clinic, [$id], $this->actor, $terms, $wire, 'mark_paid');
        $wire = $issue($paid);
        $stale = $issue($open);
        try {
            $settle($paid, $wire, ['currency'=>'USD', 'exchange_rate'=>'3.123456']);
            self::fail('Overprecision in fresh bulk rate');
        } catch (\DomainException $error) {
            self::assertSame(lang('Finance.invalidDocumentRate'), $error->getMessage());
        }
        $first = $settle($paid, $wire);
        $payment = $first['settlement_result']['receipts']['finance'][0];
        $audit = $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'finance',
            'entity_id' => $paid, 'action' => 'payment'])->get()->getRowArray();
        $meta = json_decode($audit['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ILS', $meta['booked_currency']);
        self::assertSame((int) $payment['id'], $meta['receipt_id']);
        // The same write runs on legacy receipts and on the full exchange schema.
        $stored = $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,
            'finance_id'=>$paid,'id'=>$payment['id']])->get()->getRowArray();
        self::assertSame(1, $first['settled_count']);
        self::assertSame('payment', $stored['type']);
        self::assertSame('cash', $stored['payment_method']);
        self::assertSame('safe_cash', $stored['liquidity_account']);
        self::assertSame('safe_cash', $meta['liquidity_account']);
        self::assertSame('ILS', $meta['currency']);
        self::assertSame(1000.0, (float)$meta['amount_original']);
        self::assertSame(1.0, (float)$meta['exchange_rate']);
        if ($service->supportsFinancePaymentExchangeFields()) {
            self::assertSame('ILS', $stored['currency']);
            self::assertSame(1000.0, (float)$stored['amount_original']);
            self::assertSame(1.0, (float)$stored['exchange_rate']);
        } else {
            foreach (['amount_original','currency','exchange_rate'] as $column) self::assertNull($stored[$column] ?? null);
        }
        $this->changeBaseToUsd();
        $retry = $settle($paid, $wire);
        self::assertTrue($retry['request_replayed']);
        self::assertEquals($first['settlement_result'], $retry['settlement_result']);
        self::assertSame(1, $settle($paid, $issue($paid))['skipped_count']);
        foreach ([[$paid, $wire, ['notes' => 'changed'], 'SETTLEMENT_IDENTITY_CONFLICT'],
                  [$open, $stale, [], 'SETTLEMENT_STALE'], [$open, $issue($open), [], lang('Finance.settlementConflictHelp')]] as [$id, $context, $terms, $error]) {
            try {
                $settle($id, $context, $terms);
                self::fail('Rejected settlement was accepted.');
            } catch (\DomainException $e) {
                self::assertSame($error, $e->getMessage());
            }
        }
        self::assertSame(0, $this->db->table('finance_payments')->where('finance_id', $open)->countAllResults());
    }

    public function testMixedBulkRollsBackAndReceiptEvidenceCannotCrossDocumentsOrClinics(): void
    {
        $first = (int) $this->salary('Valid first', 'pending', '0.00')['id'];
        $second = (int) $this->salary('Missing evidence', 'partial', '40.00')['id'];
        $where = ['clinic_id' => $this->clinic, 'entity_id' => $second, 'entity_type' => 'finance', 'action' => 'create'];
        $log = $this->db->table('activity_logs')->where($where)->get()->getRowArray();
        $original = json_decode($log['metadata'], true, flags: JSON_THROW_ON_ERROR);
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['updated_at' => '2030-01-01 00:00:00']);
        $this->db->table('activity_logs')->insert(array_replace($where, ['clinic_id' => $this->otherClinic,
            'user_id' => $this->actor, 'metadata' => $log['metadata'], 'description' => 'Foreign evidence']));
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $service = new \App\Services\FinanceSettlementService($this->db);
        foreach ([[], ['booked_currency' => 'ILS', 'receipt_id' => $original['receipt_id'] + 1], $original] as $metadata) {
            $this->db->table('activity_logs')->where('id', $log['id'])->update(['metadata' => json_encode($metadata)]);
            if ($metadata === $original) {
                $this->db->table('activity_logs')->insert(array_replace($where, ['action' => 'payment', 'user_id' => $this->actor,
                    'metadata' => json_encode(['booked_currency' => 'USD', 'receipt_id' => $original['receipt_id']]), 'description' => 'Conflicting receipt']));
            }
            $wire = $requests->issue($this->clinic, $this->actor, 'bulk_settle', [$first, $second]);
            try {
                $service->bulkSettle($this->clinic, [$first, $second], $this->actor, [], $wire);
                self::fail('Unproved currency was accepted.');
            } catch (\DomainException $e) {
                self::assertSame(lang('Finance.settlementConflictHelp'), $e->getMessage());
            }
            self::assertSame('pending', $this->db->table('finances')->where('id', $first)->get()->getRow('payment_status'));
            self::assertSame(0, $this->db->table('finance_payments')->where('finance_id', $first)->countAllResults());
            self::assertSame(0, $this->db->table('finance_settlement_requests')->where('request_key', $wire['request_key'])->countAllResults());
        }
    }

    public function testFinanceViewOnlyOverviewWithReportsDisabledKeepsOtherAuthoritiesDenied(): void
    {
        $bill = $this->salary('Synthetic overview salary', 'partial', '400.00');
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic, 'patient_id'=>$this->patient,
            'transaction_id'=>'OV'.bin2hex(random_bytes(7)), 'transaction_type'=>'invoice',
            'amount'=>500, 'total_amount'=>500, 'amount_original'=>500, 'currency'=>'ILS', 'exchange_rate'=>1,
            'amount_paid'=>200, 'balance_due'=>300, 'payment_status'=>'partial', 'payment_method'=>'cash',
            'transaction_date'=>'2026-11-01', 'created_at'=>'2026-11-01 10:00:00', 'created_by'=>$this->actor,
        ]);
        $invoice = (int) $this->db->insertID();
        $this->db->table('finance_payments')->insert([
            'clinic_id'=>$this->clinic, 'finance_id'=>$invoice, 'amount'=>200, 'type'=>'payment', 'currency'=>'ILS',
            'liquidity_account'=>'safe_cash', 'created_at'=>'2026-11-02 10:00:00',
            'payment_method'=>'cash', 'payment_date'=>'2026-11-02', 'created_by'=>$this->actor,
        ]);
        $this->db->table('provider_payouts')->insert([
            'clinic_id'=>$this->clinic, 'finance_id'=>$invoice, 'patient_id'=>$this->patient,
            'provider_user_id'=>$this->providers[0], 'currency'=>'ILS', 'split_mode'=>'fixed', 'split_value'=>50,
            'gross_amount'=>500, 'provider_share_amount'=>50, 'clinic_share_amount'=>450,
            'provider_paid_amount'=>0, 'provider_balance_due'=>50, 'status'=>'unpaid',
            'created_at'=>'2026-11-01 10:00:00',
        ]);
        $foreign = array_diff_key($bill, ['id'=>true]);
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->otherClinic, 'transaction_id'=>'FO'.bin2hex(random_bytes(7)),
            'amount'=>9999, 'total_amount'=>9999, 'amount_original'=>9999,
            'amount_paid'=>0, 'balance_due'=>9999, 'payment_status'=>'pending', 'paid_date'=>null,
        ] + $foreign);
        $foreignId = (int) $this->db->insertID();

        $view = $this->db->table('permissions')->where(['module'=>'finance', 'action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->where('role_id', $this->role)->delete();
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>$view, 'granted'=>1]);
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"finance_reports":{"enabled":false},"reports":false,"exports":{"enabled":true}}',
        ]);
        $this->login();
        $period = '?start_date=2026-11-01&end_date=2026-11-30';
        $page = $this->withSession(session()->get())->get('/finance'.$period);
        $page->assertOK();
        $stats = $this->withSession(session()->get())->get('/finance/stats'.$period);
        $stats->assertOK();
        $values = json_decode($stats->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('2026-11-01', $values['start_date']);
        self::assertSame('2026-11-30', $values['end_date']);
        foreach (['money_received'=>200.0, 'money_paid'=>400.0, 'recorded_funds'=>-200.0,
            'patients_owe'=>300.0, 'clinic_owes'=>650.0] as $key=>$expected) {
            self::assertSame($expected, (float) $values[$key], $key.' must use only the authorized clinic.');
            self::assertStringContainsString('data-money-stat="'.$key.'_formatted"', (string) $page->getBody());
        }
        self::assertSame(['ILS'=>650], $values['clinic_owes_by_currency']);
        // A supplied clinic selector cannot replace the server-owned active clinic.
        $scoped = $this->withSession(session()->get())->get('/finance/stats'.$period.'&clinic_id='.$this->otherClinic);
        $scoped->assertOK();
        $scopedValues = json_decode($scoped->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        unset($values['csrf_token'], $scopedValues['csrf_token']);
        self::assertSame($values, $scopedValues);

        foreach (['/finance/reports', '/reports', '/reports/chart-data', '/reports/detail-data',
            '/finance/statements/export?kind=salary&account='.$bill['id'], '/reports/export',
            '/finance/settlement-context?operation=payment&targets='.$bill['id']] as $route) {
            $this->withSession(session()->get())->withHeaders(['Accept'=>'application/json'])->get($route)->assertStatus(403);
        }
        $this->postFinance('/finance/'.$bill['id'].'/payments', ['amount'=>'600.00', 'payment_date'=>'2026-11-03'])->assertStatus(403);
        $this->postFinance('/finance/expenses/store', ['counterparty_name'=>'Forbidden overview writer', 'amount_original'=>'25.00'])->assertStatus(403);
        self::assertSame($bill, $this->db->table('finances')->where('id', $bill['id'])->get()->getRowArray());
        self::assertSame(1, $this->db->table('finance_payments')->where('finance_id', $bill['id'])->countAllResults());
        self::assertSame(2, $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->withSession(session()->get())->withHeaders(['Accept'=>'application/json'])->get('/finance/'.$foreignId);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['en',true,false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar',false,true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar',true,true])]
    public function testDashboardShowsTheSameReportAuthorityInLinksStatsAndCharts(string $locale, bool $role, bool $plan): void
    {
        $permissions = $this->db->table('permissions');
        $dashboard = ['module'=>'dashboard','action'=>'view'];
        if (!$permissions->where($dashboard)->countAllResults()) $permissions->insert($dashboard+['name'=>'View dashboard']);
        $grants = $this->db->table('role_permissions');
        $grants->insert(['role_id'=>$this->role,'permission_id'=>$permissions->where($dashboard)->get()->getRow('id'),'granted'=>1]);
        $ids = $permissions->select('id')->where('module','appointments')->get()->getResultArray();
        if (!$role) $ids[] = $permissions->where(['module'=>'finance','action'=>'reports'])->get()->getRowArray();
        $grants->where('role_id',$this->role)->whereIn('permission_id',array_column($ids,'id'))->delete();
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>json_encode(['finance_reports'=>['enabled'=>$plan]],JSON_THROW_ON_ERROR),
        ]);
        $this->login($locale);
        $get = fn($path)=>$this->withSession(session()->get())->get('/dashboard'.$path);
        $home = $get('');
        $home->assertOK();
        $allowed = $plan && $role;
        self::assertSame($allowed, str_contains(html_entity_decode($home->response()->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'href="'.base_url('finance/reports').'"'));
        $stats = json_decode($get('/stats')->getJSON(),true,512,JSON_THROW_ON_ERROR);
        self::assertNull($stats['today_appointments']);
        self::assertSame(1,(int)$stats['total_patients']);
        self::assertSame($allowed, $stats['total_revenue'] !== null);
        $charts = json_decode($get('/chart-data')->getJSON(),true,512,JSON_THROW_ON_ERROR);
        self::assertSame([], $charts['treatment_types']);
        self::assertCount($allowed ? 12 : 0,$charts['monthly_revenue']);
    }

    public function testDetailedFinanceReportPermissionDoesNotOverrideDisabledPlan(): void
    {
        // setUp grants finance:reports: this denial must come from the plan guard.
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json'=>'{"finance_reports":{"enabled":false},"reports":false}',
        ]);
        $this->login();
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->withSession(session()->get())->get('/finance/reports');
    }

    public function testSalaryCreationRejectsMissingPermissionWithoutWriting(): void
    {
        $permission=$this->db->table('permissions')->where(['module'=>'finance','action'=>'create'])->get()->getRowArray();
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$permission['id']])->delete();
        $this->login();
        $response=$this->postFinance('/finance/expenses/store',['counterparty_name'=>'Forbidden salary','expense_category'=>'salaries','amount_original'=>'1000.00','currency'=>'ILS','payment_method'=>'cash']);
        $response->assertStatus(403);
        self::assertSame(0,$this->db->table('finances')->where('clinic_id',$this->clinic)->countAllResults());
    }

    public function testUnexpectedExpenseFailureKeepsDiagnosticsOutOfOperatorMessage(): void
    {
        $trigger=$this->prefix.'_expense_failure';
        $safeName=$this->db->escapeIdentifiers($trigger);
        $this->db->query('CREATE TRIGGER '.$safeName.' BEFORE INSERT ON finances FOR EACH ROW BEGIN IF NEW.clinic_id = '.(int)$this->clinic." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SYNTHETIC_RESTRICTED_DATABASE_DETAIL'; END IF; END");
        try {
            $result=$this->postFinance('/finance/expenses/store',['counterparty_name'=>'Synthetic failure payee','expense_category'=>'salaries','amount_original'=>'1000.00','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash','payment_status'=>'pending']);
            $result->assertRedirect();
            self::assertSame(lang('Finance.expenseSaveFailed'), $this->creationRejection($result, '/finance/expenses/create')['error']);
            self::assertStringNotContainsString('SYNTHETIC_RESTRICTED_DATABASE_DETAIL',(string)$result->getBody());
            self::assertSame(0,$this->db->table('finances')->where('clinic_id',$this->clinic)->countAllResults());
        } finally {
            $this->db->query('DROP TRIGGER '.$safeName);
        }
    }

    public function testSalaryCreationRejectsInvalidCsrfWithoutWriting(): void
    {
        $config=config('Security');
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        try {
            $this->withSession(session()->get())->withHeaders(['X-Requested-With'=>'XMLHttpRequest','X-CSRF-TOKEN'=>'invalid-synthetic-token'])->post('/finance/expenses/store',[$config->tokenName=>'invalid-synthetic-token','counterparty_name'=>'Invalid CSRF salary','expense_category'=>'salaries','amount_original'=>'1000.00','currency'=>'ILS','payment_method'=>'cash']);
        } finally {
            self::assertSame(0,$this->db->table('finances')->where('clinic_id',$this->clinic)->countAllResults());
        }
    }

    public function testZeroPartialSalaryCannotCreateAnObligationOrReceipt(): void
    {
        $this->login();
        $response = $this->postFinance('/finance/expenses/store', [
            'counterparty_name'=>'Zero partial', 'expense_category'=>'salaries',
            'amount_original'=>'100.00', 'currency'=>'ILS', 'payment_method'=>'cash',
            'payment_status'=>'partial', 'amount_paid'=>'0.00',
            'transaction_date'=>date('Y-m-d'), 'paid_date'=>date('Y-m-d'),
        ]);
        self::assertSame(lang('Finance.billPaymentDetailsRequired'), $this->creationRejection($response, '/finance/expenses/create')['error']);
        foreach (['finances','finance_payments'] as $table) {
            self::assertSame(0, $this->db->table($table)->where('clinic_id', $this->clinic)->countAllResults());
        }
    }

    public function testInvalidSalarySubmissionPreservesOldInputAndInsertsZeroPayments(): void
    {
        $this->login();
        $response=$this->postFinance('/finance/expenses/store',[
            'counterparty_name'=>'Synthetic invalid payee',
            'expense_category'=>'salaries',
            'amount_original'=>'',
            'currency'=>'ILS',
            'payment_method'=>'bank_transfer',
            'payment_status'=>'pending',
            'amount_paid'=>'0.00',
            'transaction_date'=>'2026-11-01',
        ]);
        $response->assertRedirect();
        $location = $this->retryLocation($response, '/finance/expenses/create');
        self::assertNull(session('errors'));
        self::assertNull(session('_ci_old_input'));
        self::assertSame(0,$this->db->table('finances')->where(['clinic_id'=>$this->clinic,'counterparty_name'=>'Synthetic invalid payee'])->countAllResults());
        self::assertSame(0,$this->db->table('finance_payments')->where('clinic_id',$this->clinic)->countAllResults());
        $page=$this->withSession($_SESSION)->get($location);
        $page->assertOK();
        $body=(string)$page->getBody();
        self::assertStringContainsString('value="Synthetic invalid payee"',$body);
        self::assertStringContainsString('value="salaries" selected',$body);
        self::assertStringContainsString('value="bank_transfer" selected',$body);
        self::assertStringContainsString('value="pending" selected',$body);
        self::assertStringContainsString(esc(lang('Finance.expensePendingMethodHelp')),$body);
    }

    private function postCreationTab(string $path, array $draft)
    {
        // Preserve both tabs' tempdata, which session()->get() excludes.
        $hash = csrf_hash();
        return $this->withSession()->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash])
            ->post($path, $draft + [config('Security')->tokenName=>$hash]);
    }

    public function testFinanceCreationRetriesSeparateTabsAndDialogTemplates(): void
    {
        $draft = ['amount_original'=>'', 'description'=>'First & second', 'currency'=>'USD', 'exchange_rate'=>'3.45',
            'source_modal'=>'studio_finance_transaction', 'patient_id'=>(string) $this->patient,
            'transaction_type'=>'payment', 'return_to'=>'https://example.invalid', 'arbitrary'=>'Never keep me'];
        $income = $this->postCreationTab('/finance/store', $draft);
        $location = $this->retryLocation($income, '/finance');
        $fields = $this->creationRejection($income, '/finance')['draft'];
        foreach (['arbitrary', 'return_to', 'rendered_context', config('Security')->tokenName] as $key) {
            self::assertArrayNotHasKey($key, $fields);
        }
        $expense = $this->retryLocation($this->postCreationTab('/finance/expenses/store', [
            'source_modal'=>'studio_finance_expense', 'notes'=>'Separate expense', 'description'=>['invalid'],
            'expense_category'=>'rent', 'payment_status'=>'pending', 'counterparty_name'=>'Synthetic rent',
        ]), '/finance');
        self::assertNotSame($location, $expense);
        session()->set('_ci_old_input', ['post'=>['source_modal'=>'studio_finance_expense', 'notes'=>'Unrelated form']]);
        session()->set('errors', ['amount_original'=>'Unrelated validation']);
        foreach ([$expense=>['expense', 'Separate expense', 'First & second'],
                  $location=>['transaction', 'First & second', 'Separate expense']] as $url=>[$mode, $own, $other]) {
            $html = $this->retryPage($url);
            self::assertStringContainsString('data-reopen-mode="'.$mode.'"', $html);
            self::assertSame(1, substr_count($html, $own));
            self::assertSame(1, substr_count($html, 'data-native-errors'));
            self::assertStringNotContainsString($other, $html);
            self::assertStringNotContainsString('Unrelated', $html);
            if ($mode === 'transaction') {
                self::assertStringContainsString('value="3.45"', $html);
                self::assertStringNotContainsString('example.invalid', $html);
            }
        }
        self::assertSame('Unrelated form', session('_ci_old_input')['post']['notes']);
        self::assertSame(0, $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
    }

    public function testFinanceTransferAndIncomeRetriesUseTheirOwnRoutes(): void
    {
        $transfer = $this->retryLocation($this->postCreationTab('/finance/transfers/store', [
            'expected_currency'=>'ILS', 'transfer_date'=>'2026-12-01', 'transfer_type'=>'internal_transfer',
            'from_account'=>'bank', 'to_account'=>'bank', 'amount'=>'20.00', 'notes'=>'Transfer & details',
        ]), '/finance/transfers');
        $income = $this->retryLocation($this->postCreationTab('/finance/store?origin=income', [
            'transaction_type'=>'invoice', 'patient_id'=>(string) $this->patient,
            'source_modal'=>'finance_create', 'notes'=>'Invoice & details', 'return_to'=>'patient/'.$this->patient,
        ]), '/finance/income/create');
        $html = $this->retryPage($transfer);
        self::assertStringContainsString('Transfer & details', $html);
        self::assertStringContainsString('href="#transfer-to_account"', $html);
        self::assertStringNotContainsString('Invoice & details', $html);
        $html = $this->retryPage($income);
        self::assertStringContainsString('Invoice & details', $html);
        self::assertStringContainsString('name="return_to" value="patient/'.$this->patient.'"', $html);
        self::assertStringNotContainsString('Transfer & details', $html);
        self::assertSame(0, $this->db->table('finance_liquidity_transfers')->where('clinic_id', $this->clinic)->countAllResults());
    }

    public function testSettlementContextConcealsAnotherClinicsSalary(): void
    {
        $row=$this->salary('Synthetic owned salary','pending','0.00');
        unset($row['id']);$row['clinic_id']=$this->otherClinic;$row['transaction_id']='FOREIGN-'.bin2hex(random_bytes(4));
        $this->db->table('finances')->insert($row);$foreignId=(int)$this->db->insertID();
        $this->login();
        $result=$this->withSession(session()->get())->withHeaders(['X-Requested-With'=>'XMLHttpRequest'])->get('/finance/settlement-context?operation=payment&targets='.$foreignId);
        $result->assertStatus(404);
        self::assertSame(0,$this->db->table('finance_payments')->where('finance_id',$foreignId)->countAllResults());
    }

    private function invoiceSettlement(int $id): \Closure
    {
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        return function ($op,$amount,$extra=[]) use ($requests,$id) {
            $wire = $requests->issue($this->clinic,$this->actor,$op,[$id]);
            if ($op === 'refund') \App\Libraries\SettlementReview::rememberNonDocumentRefund($id,$wire['request_key']);
            $terms = $extra + ['amount'=>$amount, 'payment_date'=>'2026-11-04','currency'=>'ILS','exchange_rate'=>'1',
                'payment_method'=>'cash','liquidity_account'=>'safe_cash'] + array_intersect_key($wire,array_flip(['request_key','settlement_revision']));
            $path = '/finance/'.$id.'/payments'.($op==='refund' ? '/refund' : '');
            $this->postFinance($path,$terms)->assertJSONFragment(['success'=>true]);
            $this->postFinance($path,$terms)->assertJSONFragment(['request_replayed'=>true]);
        };
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['cash'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['bank_transfer'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['absorb'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['deduct'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['bank_transfer', true])]
    public function testManagerResolvesCommissionDifferenceOnce(string $choice, bool $platform = false): void
    {
        $db = $this->db;
        $differences = new \App\Services\ProviderDifference($db);
        if (!$differences->available()) self::markTestSkipped('Requires commission difference history.');
        $day = \App\Services\ClinicWorkflowFormatter::forClinic($db,$this->clinic)->currentDate();
        $invoice = function () use ($db) {
            $this->postFinance('/finance/store',[
                'patient_id'=>$this->patient,'transaction_type'=>'invoice','amount_original'=>'1000.00',
                'transaction_date'=>'2026-11-01','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash',
                'service_type'=>'treatment','provider_split_enabled'=>'1','provider_type'=>['user'],
                'provider_user_id'=>[$this->providers[0]],'provider_split_mode'=>['percent'],
                'provider_split_value'=>['30'],'provider_mark_paid_now'=>['0'],'provider_earning_basis'=>['collected'],
            ])->assertRedirect();
            $row = $db->table('provider_payouts')->where('clinic_id',$this->clinic)->orderBy('id','desc')->get()->getRowArray();
            self::assertNotEmpty($row);
            $post = $this->invoiceSettlement((int)$row['finance_id']);
            $post('payment','1000.00');
            return [$row,$post];
        };
        [$row,$post] = $invoice();
        $id = (int)$row['id'];
        $wire = (new \App\Services\FinanceSettlementRequestService($db))->issue($this->clinic,$this->actor,'provider_payment',[$id]);
        $terms = ['amount'=>'300.00','payment_method'=>'cash','liquidity_account'=>'safe_cash','paid_date'=>'2026-11-04']
            + array_intersect_key($wire,array_flip(['request_key','settlement_revision']));
        $this->postFinance('/finance/payouts/'.$id.'/payments',$terms)->assertJSONFragment(['success'=>true]);
        $paidHistory = fn() => $db->table('provider_payout_payments')->where(['clinic_id'=>$this->clinic,
            'provider_payout_id'=>$id])->orderBy('id')->get()->getResultArray();
        $original = $paidHistory();
        self::assertCount(1, $original);
        self::assertSame('2026-11-04', $original[0]['paid_date']);
        self::assertSame('300.00', $original[0]['amount']);
        $receipt = $db->table('finance_payments')->where('finance_id',$row['finance_id'])->get()->getRow('id');
        $post('refund','200.00',['related_payment_id'=>$receipt,'notes'=>'Partial return']);
        self::assertSame($original, $paidHistory());
        self::assertSame([], $differences->reviews($this->clinic,$this->actor));
        $manager = $platform ? $this->platformOperator() : $this->actor;
        $previousIp = service('superglobals')->getServerArray()['REMOTE_ADDR'] ?? null;
        service('superglobals')->setServer('REMOTE_ADDR','192.0.2.37');
        $review = fn() => $differences->reviews($this->clinic,$manager);
        $grants = [];
        try {
            if ($platform) {
                $this->openPlatformVisit($manager);
            } else {
                $this->financeManager($grants);
                $membership = $db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$this->actor])->get()->getRow('id');
                session()->set('active_clinic_membership_id',$membership);
            }
            $change = function ($choice,$state) use ($id) {
                $token = csrf_hash();
                return $this->withSession(session()->get())->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$token])
                    ->postRenderedFields('/finance/payouts/'.$id.'/difference', ['choice'=>$choice,'confirmed'=>'1',
                        'revision'=>$state['revision'], csrf_token()=>$token, 'rendered_context'=>\App\Libraries\StudioContext::marker()]);
            };
            $state = $review()[$id];
            self::assertSame('60.00',$state['amount']);
            $this->withSession(session()->get())->get('/finance/payouts')->assertSee('60.00');
            if ($choice === 'deduct') {
                $change('defer',$state)->assertRedirect();
                self::assertTrue($review()[$id]['pending']);
                [$next] = $invoice();
                $state = $review()[$id];
                self::assertSame((int)$next['id'],(int)$state['next']);
                $trigger = 'commission_offset_' . bin2hex(random_bytes(5));
                $db->query("CREATE TRIGGER $trigger BEFORE INSERT ON provider_payout_payments FOR EACH ROW BEGIN
                    IF NEW.clinic_id = {$this->clinic} AND NEW.commission_action = 'offset' THEN
                    SET @offset_failed = 1; SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Synthetic offset failure'; END IF; END");
                try {
                    $change('deduct',$state)->assertRedirect();
                    $db->resetTransStatus();
                    self::assertSame(1, (int)$db->query('SELECT @offset_failed AS failed')->getRow('failed'));
                    self::assertSame($state, $review()[$id]);
                } finally {
                    $db->query("DROP TRIGGER $trigger");
                }
            }
            if (in_array($choice, ['cash','absorb'], true)) {
                // Two desks choose incompatible resolutions for the same reviewed difference.
                $competing = $choice === 'cash' ? 'absorb' : 'cash';
                $other = \Config\Database::connect('tests', false);
                $other->query('SET innodb_lock_wait_timeout=1');
                $other->transException(true);
                $blocked = false;
                $locked = false;
                $race = function ($query) use ($id,$state,$competing,$other,&$locked,&$blocked): void {
                    if (!preg_match('/^UPDATE provider_payouts\s/i', str_replace(chr(96),'',(string)$query))) return;
                    $other->transBegin();
                    try {
                        $other->query('SELECT id FROM provider_payouts WHERE clinic_id=? AND id=? FOR UPDATE NOWAIT',[$this->clinic,$id]);
                    } catch (\Throwable $error) {
                        $locked = (int)$error->getCode() === 1205 || (int)$other->error()['code'] === 1205;
                    } finally {
                        $other->transRollback();
                        $other->resetTransStatus();
                    }
                    try {
                        (new \App\Services\ProviderDifference($other))->resolve($this->clinic,$this->actor,$id,[
                            'choice'=>$competing,'confirmed'=>'1','revision'=>$state['revision'],
                        ]);
                    } catch (\Throwable $error) {
                        $blocked = (int)$error->getCode() === 1205 || (int)$other->error()['code'] === 1205;
                    }
                };
                \CodeIgniter\Events\Events::on('DBQuery',$race);
                try {
                    $change($choice,$state)->assertRedirect();
                } finally {
                    \CodeIgniter\Events\Events::removeListener('DBQuery',$race);
                    $other->close();
                }
                self::assertTrue($locked, 'The payout row must remain locked.');
                self::assertTrue($blocked, 'The competing resolution must wait.');
                $change($competing,$state)->assertRedirect();
            } else {
                $change($choice,$state)->assertRedirect();
            }
            self::assertSame([],$review());
            $change($choice,$state)->assertRedirect();
            $entries = $db->table('provider_payout_payments')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
            self::assertSame(match ($choice) {
                'absorb' => ['300.00'],
                'deduct' => ['300.00','-60.00','60.00'],
                default => ['300.00','-60.00'],
            }, array_column($entries,'amount'));
            self::assertSame($original[0], $entries[0]);
            foreach (array_slice($entries, 1) as $correction) self::assertSame($day, $correction['paid_date']);
            $audits = $db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'action'=>'commission_difference'])
                ->orderBy('id')->get()->getResultArray();
            self::assertCount($choice === 'deduct' ? 3 : 1, $audits);
            foreach ($audits as $audit) {
                self::assertSame($manager,(int)$audit['user_id']);
                self::assertSame('192.0.2.37',$audit['ip_address']);
                $entry = \App\Libraries\ActivityPresentation::present($audit,false,true);
                self::assertSame('60.00 ILS',$entry['details'][lang('ActivityLog.differenceBefore')]);
                $deferred = json_decode($audit['metadata'],true)['choice'] === 'defer';
                self::assertSame($deferred ? '60.00 ILS':'0.00 ILS',$entry['details'][lang('ActivityLog.differenceAfter')]);
                if (!$deferred && $choice === 'deduct') {
                    self::assertSame('300.00 ILS',$entry['details'][lang('ActivityLog.earningsBefore')]);
                    self::assertSame('240.00 ILS',$entry['details'][lang('ActivityLog.earningsAfter')]);
                }
                self::assertSame([], \App\Libraries\ActivityPresentation::present($audit,false,false)['details']);
            }
            if ($platform) {
                $history = $this->withSession(session()->get())->withHeaders([])->get('/activity-log/api?action=commission_difference');
                $history->assertOK();
                $record = json_decode($history->getJSON(),true,512,JSON_THROW_ON_ERROR)['activities'][0];
                self::assertSame((int)$audit['id'],(int)$record['id']);
                self::assertStringContainsString('Platform',$record['user_name']);
                self::assertSame($entry['details'],$record['details']);
                self::assertSame('192.0.2.37',$record['ip_address']);
            }
            if (isset($next)) {
                self::assertEqualsCanonicalizing([$row['finance_id'],$next['finance_id']], array_column(array_slice($audits,1),'entity_id'));
                self::assertSame((int)$next['id'], (int)json_decode($audits[2]['metadata'],true)['target_allocation']);
            }
            if ($choice === 'absorb') {
                $position = fn() => $db->table('provider_payouts')->where('id',$id)->get()->getRowArray();
                self::assertSame('60.00', $position()['absorbed_amount']);
                $post('payment','200.00');
                self::assertSame('300.00', $position()['provider_share_amount']);
                self::assertSame('300.00', $position()['provider_paid_amount']);
                self::assertSame('0.00', $position()['provider_balance_due']);
                self::assertSame('0.00', $position()['absorbed_amount']);
            }
            if (isset($next)) self::assertSame('240.00',$db->table('provider_payouts')->where('id',$next['id'])->get()->getRow('provider_balance_due'));
            $cash = (new \App\Services\FinanceCashReadService($db))->ledger($this->clinic,$day,$day);
            $money = in_array($choice,['cash','bank_transfer'],true);
            self::assertCount($money ? 1 : 0,$cash['rows']);
            if ($money) {
                self::assertSame('in',$cash['rows'][0]['external_direction']);
                self::assertSame(60.0,$cash['rows'][0]['signed_amount_base']);
                self::assertSame($choice === 'cash' ? 'safe_cash':'bank',$cash['rows'][0]['liquidity_account']);
                $count = \App\Services\FinanceDaySummary::project($cash,$day,1);
                self::assertSame(6000, $count['totals']['providerReturns']);
                self::assertSame(0, $count['totals']['gross']);
                self::assertSame(0, $count['totals']['other']);
                self::assertSame($choice === 'cash' ? 6000 : 0,$count['rows'][0]['movement']);
            }
        } finally {
            if ($previousIp === null) service('superglobals')->unsetServer('REMOTE_ADDR');
            else service('superglobals')->setServer('REMOTE_ADDR',$previousIp);
            if ($platform) $db->table('control_plane_audits')->where('actor_user_id',$manager)->delete();
            if ($grants) $db->table('role_permissions')->whereIn('id',$grants)->delete();
        }
    }

    public function testProviderEarningBasisTracksCollectionsAndFreezesTheAgreement(): void
    {
        $db = $this->db;
        if (!(new \App\Services\ProviderEarnings($db))->enabled()) self::markTestSkipped('Requires commission snapshots.');
        $doctor = $this->providers[0];
        $member = $db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$doctor])->get()->getRowArray();
        self::assertSame('collected',$member['earning_basis']);
        $fields = ['patient_id'=>$this->patient,'transaction_type'=>'invoice','amount_original'=>'1000.00',
            'transaction_date'=>'2026-11-01','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash','service_type'=>'treatment',
            'provider_split_enabled'=>'1','provider_type'=>['user','guest'],'provider_user_id'=>[$doctor,''],
            'provider_name_snapshot'=>['','Guest'],'provider_split_mode'=>['percent','fixed'],
            'provider_split_value'=>['30','100'],'provider_mark_paid_now'=>['0','0']];
        $create = fn($basis) => $this->postFinance('/finance/store', $fields+['provider_earning_basis'=>[$basis,'']]);
        $rows = fn() => $db->table('provider_payouts')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        $shares = fn() => array_column($rows(),'provider_share_amount');
        $invoiceCount = fn() => $db->table('finances')->where(['clinic_id'=>$this->clinic,'transaction_type'=>'invoice'])->countAllResults();
        foreach ([['commission_review'=>'1'], ['provider_earning_basis'=>[1=>'']], ['provider_earning_basis'=>['completed','']]] as $invalid) {
            $this->creationRejection($this->postFinance('/finance/store', $fields + $invalid), '/finance/create');
            self::assertSame(0, $invoiceCount());
        }
        self::assertSame([], $rows());
        $create('collected');
        self::assertSame(['0.00','100.00'],$shares());
        $id = (int)$rows()[0]['finance_id'];
        $configure = function ($previous,$basis) use ($member,$doctor) {
            $token = csrf_hash();
            return $this->withSession(session()->get())->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$token])
                ->postRenderedFields('/users/'.$doctor.'/commission', ['membership'=>(string)$member['id'],
                    'previous'=>$previous,'basis'=>$basis,csrf_token()=>$token,'rendered_context'=>\App\Libraries\StudioContext::marker()]);
        };
        $grants = [];
        try {
            $grant = $this->financeManager($grants);
            $grant('view','users');
            $grant('edit','users');
            $configure('collected','completed')->assertRedirect();
            $configure('collected','collected')->assertRedirect();
            self::assertSame('completed',$db->table('clinic_users')->where('id',$member['id'])->get()->getRow('earning_basis'));
            self::assertSame(1,$db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'action'=>'commission_basis','entity_id'=>$doctor])->countAllResults());
        } finally {
            if ($grants) $db->table('role_permissions')->whereIn('id',$grants)->delete();
            $db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$this->actor])->update(['role_id'=>$this->role]);
            $this->login();
        }
        $rejected = $this->creationRejection($create('completed'), '/finance/create');
        self::assertSame(lang('Finance.reviewCommissionWork'), $rejected['error']);
        self::assertSame(1, $invoiceCount());
        $manual = $this->postFinance('/finance/store', array_filter($fields,
            fn($key) => !str_starts_with($key, 'provider_'), ARRAY_FILTER_USE_KEY));
        $manual->assertRedirect();
        self::assertSame(2, $db->table('finances')->where(['clinic_id'=>$this->clinic,'transaction_type'=>'invoice'])->countAllResults());
        self::assertSame(['collected',null],array_column($rows(),'earning_basis'));
        self::assertSame(['0.00','100.00'],$shares());
        $post = $this->invoiceSettlement($id);
        $post('payment','400.00');
        self::assertSame(['120.00','100.00'],$shares());
        $payment = $db->table('finance_payments')->where('finance_id',$id)->get()->getRow('id');
        $post('refund','100.00',['related_payment_id'=>$payment,'notes'=>'Partial return']);
        self::assertSame(['90.00','100.00'],$shares());
        self::assertSame('90.00',$rows()[0]['provider_balance_due']);
        $model = new \App\Models\ProviderPayoutModel($db);
        $view = $model->datedBalanceProjection($this->clinic, '2026-11-04', $doctor);
        $position = $db->query("SELECT * FROM ($view) x WHERE finance_id=?",[$id])->getRowArray();
        self::assertSame(0,(int)$position['unknown']);
        self::assertSame(90.0,(float)$position['remaining']);
        $this->postFinance('/finance/store',[
            'patient_id'=>$this->patient,'transaction_type'=>'payment','amount_original'=>'200.00','currency'=>'ILS',
            'exchange_rate'=>'1','payment_method'=>'cash','service_type'=>'treatment','liquidity_account'=>'safe_cash',
        ])->assertRedirect();
        $source = (int)$db->table('finances')->where(['clinic_id'=>$this->clinic,'transaction_type'=>'payment'])->get()->getRow('id');
        self::assertGreaterThan(0,$source);
        $links = new \App\Services\ReceiptAllocation($db);
        $fixed = $rows()[1]['updated_at'];
        $checkout = config('FinanceCheckout');
        $previousLinks = $checkout->receiptLinksEnabled;
        try {
            $checkout->receiptLinksEnabled = true;
            foreach (['apply'=>'150.00','release'=>'90.00'] as $operation=>$expected) {
                $terms = ['operation'=>$operation,'key'=>bin2hex(random_bytes(16)),'reason'=>'Synthetic allocation',
                    'amount'=>'200.00',($operation==='apply' ? 'target':'from')=>$id];
                $preview = $links->execute($this->clinic,$this->actor,$source,$terms);
                $links->execute($this->clinic,$this->actor,$source,$terms,$preview['current']);
                self::assertSame([$expected,'100.00'],$shares());
                self::assertSame($fixed,$rows()[1]['updated_at']);
            }
        } finally {
            $checkout->receiptLinksEnabled = $previousLinks;
        }
        $this->postFinance('/finance/store', ['provider_split_mode'=>['fixed','fixed'], 'commission_review'=>'1'] + $fields)->assertRedirect();
        self::assertSame(3, $invoiceCount());
        self::assertSame(['90.00','100.00','30.00','100.00'], $shares());
        self::assertNull($rows()[2]['earning_basis']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['completed','collected',false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['collected','completed',true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['completed','collected',true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['collected','completed',false])]
    public function testCompletionTermsSurviveDelayedBilling(string $atCompletion, string $now, bool $lateCharge): void
    {
        $db = $this->db;
        if (!(new \App\Services\ProviderEarnings($db))->enabled()) self::markTestSkipped('Requires commission snapshots.');
        $doctor = $this->providers[0];
        $configure = fn($basis) => $db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$doctor])
            ->update(['earning_basis'=>$basis]);
        $configure($atCompletion);
        $id = $this->legacyTreatment();
        $scope = ['clinic_id'=>$this->clinic,'id'=>$id];
        $db->table('treatments')->where($scope)->update(['treating_user_id'=>$doctor,'start_date'=>date('Y-m-d')]);
        $service = new \App\Services\ClinicalChargeLineService(new \App\Models\ClinicalChargeLineModel($db));
        $read = fn() => $db->table('treatments')->where($scope)->get()->getRowArray();
        $charge = fn() => $service->syncTreatmentChargeLine($this->clinic, $read(), [
            'charge_enabled'=>'1','charge_unit_price'=>'1000.00','charge_quantity'=>'1',
            'charge_currency'=>'ILS','charge_provider_type'=>'user','charge_provider_user_id'=>$doctor,
        ], $this->actor);
        if (!$lateCharge) self::assertTrue($charge()['success']);
        $this->allowTreatmentActions(['view','edit']);
        $path = "/treatment/$id";
        $this->postFinance($path.'/complete', ['record_revision'=>$this->reviewedRevision($path, 'treatment-complete')])
            ->assertJSONFragment(['success'=>true]);
        self::assertSame('completed', $read()['status']);
        $configure($now);
        if ($lateCharge) self::assertTrue($charge()['success']);
        $line = $service->getActiveForTreatment($this->clinic, $id);
        $terms = ['patient_id'=>$this->patient,'transaction_type'=>'invoice','currency'=>'ILS','exchange_rate'=>'1',
            'transaction_date'=>date('Y-m-d'),'payment_method'=>'cash','service_type'=>'treatment',
            'clinical_charge_line_ids'=>[$line['id']], 'provider_split_enabled'=>'1','provider_type'=>['user'],
            'provider_user_id'=>[$doctor],'provider_split_mode'=>['percent'],'provider_split_value'=>['30'],
            'provider_mark_paid_now'=>['0'],'provider_earning_basis'=>[$atCompletion]];
        $save = fn($changes) => $this->postFinance('/finance/store', $changes + $terms);
        $payouts = fn() => $db->table('provider_payouts')->where('clinic_id',$this->clinic)->get()->getResultArray();
        self::assertFalse($service->prepareInvoiceSelection($this->otherClinic, $this->patient, [$line['id']])['success']);
        $db->table('clinical_charge_lines')->where(['clinic_id'=>$this->clinic,'id'=>$line['id']])->update(['status'=>'voided']);
        $this->creationRejection($save([]), '/finance/create');
        $db->table('clinical_charge_lines')->where(['clinic_id'=>$this->clinic,'id'=>$line['id']])->update(['status'=>'completed']);
        $this->creationRejection($save(['provider_earning_basis'=>[$now]]), '/finance/create');
        $this->creationRejection($save(['provider_user_id'=>[$this->providers[1]]]), '/finance/create');
        self::assertSame([], $payouts());
        self::assertNull($service->getActiveForTreatment($this->clinic, $id)['finance_id']);
        if (!$db->tableExists('treatment_earning_terms')) {
            $this->creationRejection($save([]), '/finance/create');
            $save(['provider_split_mode'=>['fixed']])->assertRedirect();
            self::assertNull($payouts()[0]['earning_basis']);
            return;
        }
        self::assertSame($atCompletion, $db->table('treatment_earning_terms')
            ->where(['clinic_id'=>$this->clinic,'treatment_id'=>$id])->get()->getRow('earning_basis'));
        $save([])->assertRedirect();
        self::assertCount(1, $payouts());
        self::assertSame($atCompletion, $payouts()[0]['earning_basis']);
        self::assertSame($atCompletion === 'collected' ? '0.00' : '300.00', $payouts()[0]['provider_share_amount']);
        $save([])->assertRedirect();
        self::assertCount(1, $payouts());
        $invoice=(int)$payouts()[0]['finance_id'];
        ($this->invoiceSettlement($invoice))('payment','400.00',['payment_date'=>date('Y-m-d')]);
        self::assertSame($atCompletion==='collected'?'120.00':'300.00',$payouts()[0]['provider_share_amount']);
        self::assertSame(['400.00'],array_column($db->table('finance_payments')->where('finance_id',$invoice)->get()->getResultArray(),'amount'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testHistoricalChargePreservesLegacyPercentageOrFixedSplitAfterBasisMigration(bool $withSplit): void
    {
        $db = $this->db;
        $enabled = $db->fieldExists('earning_basis', 'clinic_users');
        $hasSnapshots = $db->fieldExists('earning_basis', 'provider_payouts');
        $hasTerms = $db->tableExists('treatment_earning_terms');
        self::assertTrue(!$enabled || $hasSnapshots, 'Payout snapshots must precede member defaults.');
        self::assertTrue(!$hasTerms || $enabled, 'Completion terms require member defaults.');
        self::assertSame($enabled, (new \App\Services\ProviderEarnings($db))->enabled());
        [$id,$line] = $this->completedChargeFixture();
        $doctor = $this->providers[0];
        $db->table('treatments')->where('id',$id)->update(['treating_user_id'=>$doctor]);
        $db->table('clinical_charge_lines')->where('id',$line)->update(['net_production_amount'=>1000,'unit_price'=>1000]);
        $base = ['patient_id'=>$this->patient,'transaction_type'=>'invoice','currency'=>'ILS','exchange_rate'=>'1',
            'transaction_date'=>date('Y-m-d'),'payment_method'=>'cash','service_type'=>'treatment','clinical_charge_line_ids'=>[$line]];
        $split = ['provider_split_enabled'=>'1','provider_type'=>['user'],'provider_user_id'=>[$doctor],
            'provider_split_mode'=>['percent'],'provider_split_value'=>['30'],'provider_mark_paid_now'=>['0']];
        $save = fn($data) => $this->postFinance('/finance/store',$base+$data);
        $rows = fn() => $db->table('provider_payouts')->where('clinic_id',$this->clinic)->get()->getResultArray();
        $claim = fn() => $db->table('clinical_charge_lines')->where('id',$line)->get()->getRow('finance_id');
        if ($enabled) {
            $this->creationRejection($save($split+['provider_earning_basis'=>['collected']]),'/finance/create');
            self::assertNull($claim());
            self::assertSame([], $rows());
        }
        $agreement = $enabled ? ['provider_split_mode'=>['fixed']] + $split : $split;
        $save($withSplit ? $agreement : [])->assertRedirect();
        self::assertGreaterThan(0, (int) $claim());
        $expected = $enabled ? '30.00' : '300.00';
        self::assertSame($withSplit ? [$expected] : [], array_column($rows(), 'provider_share_amount'));
        $before=$rows();
        ($this->invoiceSettlement((int)$claim()))('payment','400.00',['payment_date'=>date('Y-m-d')]);
        self::assertSame($before,$rows());
        if ($hasTerms) self::assertSame(0,$db->table('treatment_earning_terms')->where('clinic_id',$this->clinic)->countAllResults());
    }

    public function testFullSchemaRejectsMixedCompletionBasesAndSettlesSeparateInvoices(): void
    {
        $db = $this->db;
        self::assertTrue($db->fieldExists('earning_basis', 'provider_payouts'));
        self::assertTrue($db->fieldExists('earning_basis', 'clinic_users'));
        self::assertTrue($db->tableExists('treatment_earning_terms'));
        $doctor = $this->providers[0];
        $this->allowTreatmentActions(['view','edit']);
        $service=new \App\Services\ClinicalChargeLineService(new \App\Models\ClinicalChargeLineModel($db));
        $ids=[];
        foreach (['collected','completed'] as $basis) {
            $db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$doctor])->update(['earning_basis'=>$basis]);
            $id=$this->legacyTreatment();
            $scope=['clinic_id'=>$this->clinic,'id'=>$id];
            $db->table('treatments')->where($scope)->update(['treating_user_id'=>$doctor,'start_date'=>date('Y-m-d')]);
            $path="/treatment/$id";
            $this->postFinance($path.'/complete',['record_revision'=>$this->reviewedRevision($path,'treatment-complete')])
                ->assertJSONFragment(['success'=>true]);
            $read=$db->table('treatments')->where($scope)->get()->getRowArray();
            self::assertTrue($service->syncTreatmentChargeLine($this->clinic,$read,[
                'charge_enabled'=>'1','charge_unit_price'=>'1000.00','charge_quantity'=>'1',
                'charge_currency'=>'ILS','charge_provider_type'=>'user','charge_provider_user_id'=>$doctor,
            ],$this->actor)['success']);
            $ids[]=$service->getActiveForTreatment($this->clinic,$id)['id'];
        }
        $save=fn($lines,$basis)=>$this->postFinance('/finance/store',[
            'patient_id'=>$this->patient,'transaction_type'=>'invoice','currency'=>'ILS','exchange_rate'=>'1',
            'transaction_date'=>date('Y-m-d'),'payment_method'=>'cash','service_type'=>'treatment',
            'clinical_charge_line_ids'=>$lines,'provider_split_enabled'=>'1','provider_type'=>['user'],
            'provider_user_id'=>[$doctor],'provider_split_mode'=>['percent'],'provider_split_value'=>['30'],
            'provider_mark_paid_now'=>['0'],'provider_earning_basis'=>[$basis]]);
        $rows=fn()=>$db->table('provider_payouts')->where('clinic_id',$this->clinic)->orderBy('id')->get()->getResultArray();
        self::assertSame(lang('Finance.reviewCommissionWork'),$this->creationRejection($save($ids,'collected'),'/finance/create')['error']);
        self::assertSame(lang('Finance.basisChanged'),$this->creationRejection($save([$ids[0]],'completed'),'/finance/create')['error']);
        self::assertSame([], $rows());
        self::assertSame(0,$db->table('finances')->where('clinic_id',$this->clinic)->countAllResults());
        self::assertSame([null,null],array_column($db->table('clinical_charge_lines')->whereIn('id',$ids)->get()->getResultArray(),'finance_id'));
        $save([$ids[0]],'collected')->assertRedirect();
        ($this->invoiceSettlement((int)$rows()[0]['finance_id']))('payment','400.00',['payment_date'=>date('Y-m-d')]);
        $prior=$rows()[0];
        $save([$ids[1]],'completed')->assertRedirect();
        self::assertSame($prior,$rows()[0]);
        self::assertSame(['120.00','300.00'],array_column($rows(),'provider_share_amount'));
    }

    public function testUnledgeredPaymentIsNotProofOfDatedSettlement(): void
    {
        [, $rows] = $this->siblingPayouts();
        $db = $this->db;
        $id = (int)$rows[0]['id'];
        $db->table('provider_payouts')->where(['clinic_id'=>$this->clinic,'id'=>$id])->update([
            'provider_paid_amount'=>'50.00','provider_balance_due'=>'150.00','status'=>'partial']);
        $view = (new \App\Models\ProviderPayoutModel($db))->datedBalanceProjection($this->clinic, date('Y-m-d'));
        self::assertSame(1,(int)$db->query("SELECT x.* FROM ($view) x WHERE id=?",[$id])->getRow('unknown'));
    }

    private function siblingPayouts(): array
    {
        $response=$this->postFinance('/finance/store',[
            'patient_id'=>$this->patient,'transaction_type'=>'invoice','amount_original'=>'1000.00','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash','service_type'=>'treatment','transaction_date'=>'2026-11-01','description'=>'Synthetic provider invoice',
            'provider_split_enabled'=>'1','provider_type'=>['user','guest'],'provider_user_id'=>[$this->providers[0],''],'provider_name_snapshot'=>['','Synthetic outside provider'],'provider_split_mode'=>['fixed','fixed'],'provider_split_value'=>['200','100'],'provider_mark_paid_now'=>['0','0']
        ]);
        $response->assertRedirect();
        $finance=$this->db->table('finances')->where(['clinic_id'=>$this->clinic,'description'=>'Synthetic provider invoice'])->get()->getRowArray();
        self::assertNotEmpty($finance);
        $payouts=$this->db->table('provider_payouts')->where(['clinic_id'=>$this->clinic,'finance_id'=>$finance['id']])->orderBy('id')->get()->getResultArray();
        self::assertCount(2,$payouts);self::assertSame(200.0,(float)$payouts[0]['provider_share_amount']);self::assertSame(100.0,(float)$payouts[1]['provider_share_amount']);
        return [$finance, $payouts];
    }

    private function payoutPage(): array
    {
        $result = $this->withSession(session()->get())->get('/finance/payouts');
        $result->assertOK();
        self::assertSame(1, preg_match('~<script[^>]*id="money-workspace-config"[^>]*>(.*?)</script>~s', $result->getBody(), $m));
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function testReceiptCorrectionExtensionDoesNotGrantManagerAuthority(): void
    {
        $db = $this->db;
        $id = $db->table('permissions')->where(['module'=>'finance','action'=>'correct_receipts'])->get()->getRow('id');
        if (!$id) self::markTestSkipped('Requires scoped financial permissions.');
        $access = new \App\Services\PermissionService($db);
        $extension = fn() => \App\Services\ReceiptReplacement::mayCorrectOthers($access, $this->actor);
        self::assertFalse($extension());
        $grant = ['role_id'=>$this->role, 'permission_id'=>$id];
        $db->table('role_permissions')->insert($grant + ['granted'=>1]);
        self::assertTrue($extension());
        $earlier = ['created_by'=>$this->providers[0], 'paid_date'=>'2026-11-01', 'transaction_date'=>'2026-11-01'];
        self::assertTrue(\App\Services\ReceiptReplacement::permitted($earlier,$this->actor,'2026-11-02',$extension()));
        self::assertFalse(\App\Services\ReceiptReplacement::manager($access,$this->actor));
        self::assertNull((new \App\Services\FinancePeriod($db))->controls($this->clinic,$this->actor));
        $db->table('role_permissions')->where($grant)->update(['granted'=>0]);
        self::assertFalse($extension());
    }

    public function testReportOnlyDoctorKeepsReportsWithoutReceivingLedgerOrPayrollWrites(): void
    {
        $db = $this->db;
        $db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":true}}',
            'limits_json'=>'{"exports":5,"storage_gb":1}',
        ]);
        $db->table('roles')->where('id',$this->role)->update(['is_doctor'=>1]);
        $ids = array_column($db->table('permissions')->where('module','finance')->whereIn('action',['view','create','edit'])->get()->getResultArray(),'id');
        $db->table('role_permissions')->where('role_id',$this->role)->whereIn('permission_id',$ids)->delete();
        $export = $db->table('permissions')->where(['module'=>'finance','action'=>'export'])->get()->getRow('id');
        $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$export,'granted'=>1]);
        $this->login();
        $check = function () use ($db) {
            $permissions = new \App\Services\PermissionService($db);
            self::assertTrue($permissions->hasPermission($this->actor,'finance','reports'));
            foreach (['view','create','edit'] as $action) {
                self::assertFalse($permissions->hasPermission($this->actor,'finance',$action));
            }
            $page = $this->withSession()->get('/finance/reports?start_date=2026-11-01&end_date=2026-11-30');
            $page->assertOK();
            $before = $db->table('file_attachments')->where('clinic_id',$this->clinic)->countAllResults();
            $this->submitExport($this->renderedExport($page->getBody()))->assertRedirect();
            $files = $db->table('file_attachments')->where('clinic_id',$this->clinic)->orderBy('id','DESC')->get()->getResultArray();
            self::assertCount($before + 1, $files);
            $this->assertArchivedDownload($files[0]);
        };
        $check();
        require_once APPPATH.'Database/Migrations/2026-12-27-070000_AddClinicMembershipRoles.php';
        (new \App\Database\Migrations\AddClinicMembershipRoles(\Config\Database::forge($db)))->up();
        $db->resetDataCache();
        $check();
    }

    public function testSupplementalCashierCannotSettleTeamBalancesOrLinkPayroll(): void
    {
        [$invoice, $payouts] = $this->siblingPayouts();
        $salary = $this->salary('Protected Payroll', 'pending', '0.00');
        $doctor = $this->providers[0];
        $db = $this->db;
        foreach (['view','edit'] as $action) {
            $permission = $db->table('permissions')->where(['module'=>'users','action'=>$action])->get()->getRow('id');
            $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        }
        require_once APPPATH.'Database/Migrations/2026-12-27-070000_AddClinicMembershipRoles.php';
        (new \App\Database\Migrations\AddClinicMembershipRoles(\Config\Database::forge($db)))->up();
        $db->resetDataCache();
        $get = function ($url) {
            $page = $this->withSession(session()->get())->withHeaders([])->get($url);
            $page->assertOK();
            return $page->getBody();
        };
        $this->login();
        $profile = '/users/'.$doctor.'?tab=finance';
        self::assertStringContainsString('record-provider-payment-', $get('/finance/'.$invoice['id']));
        self::assertStringContainsString('data-staff-payout-form', $get($profile));
        $membership = $db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$this->actor])->get()->getRow('id');
        session()->set('active_clinic_membership_id', $membership);
        $editor = $this->payoutPage();
        self::assertTrue($editor['permissions']['edit']);
        $db->table('roles')->insert(['clinic_id'=>$this->clinic,'slug'=>$this->prefix.'-cashier',
            'name'=>'Cashier','is_active'=>1,'is_system'=>0,'created_by'=>$this->actor]);
        $cashier = $this->visitRoles[] = (int)$db->insertID();
        $permissions = array_column($db->table('permissions')->where('module','finance')->get()->getResultArray(), 'id', 'action');
        foreach (['view','create','edit'] as $action) {
            $db->table('role_permissions')->insert(['role_id'=>$cashier,'permission_id'=>$permissions[$action],'granted'=>1]);
        }
        $db->table('role_permissions')->where('role_id',$this->role)->whereIn('permission_id',
            [$permissions['create'],$permissions['edit'],$permissions['reports']])->delete();
        $link = ['membership_id'=>$membership,'role_id'=>$cashier];
        $db->table('clinic_membership_roles')->insert($link);
        $ops = config('ClinicOperations');
        $priorPayees = $ops->employeeSalaryPayees;
        $ops->employeeSalaryPayees = true;
        try {
            $viewer = $this->payoutPage();
            self::assertFalse($viewer['permissions']['edit']);
            self::assertNotEmpty($viewer['reviewScope']);
            self::assertNotSame($editor['reviewScope'], $viewer['reviewScope']);
            self::assertStringNotContainsString('money-payout-form', $get('/finance/payouts'));
            $scope = ['scope'=>$viewer['reviewScope']];
            $this->postFinance('/finance/payouts/data', $scope)->assertOK();
            $this->postFinance('/finance/payouts/'.$payouts[0]['id'].'/prepare', $scope)->assertStatus(404);
            $this->postFinance('/finance/payouts/'.$payouts[0]['id'].'/payments', [])->assertStatus(403);
            self::assertStringNotContainsString('category=salaries', $get('/finance'));
            $ledger = $this->withSession(session()->get())->withHeaders([])->get('/finance/getFinancesData');
            $ledger->assertOK();
            $rows = json_decode($ledger->getJSON(), true, 512, JSON_THROW_ON_ERROR)['data'];
            $bill = array_column($rows, null, 'id')[$salary['id']];
            self::assertFalse($bill['can_record_payment']);
            self::assertSame('locked', $bill['edit_mode']);
            self::assertSame(1, preg_match('~<script[^>]*id="money-workspace-config"[^>]*>(.*?)</script>~s', $get('/finance/payables'), $m));
            $bills = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR)['localRows'];
            self::assertFalse(array_column($bills, 'can_record_payment', 'id')[$salary['id']]);
            $page = $get('/finance/'.$invoice['id']);
            self::assertStringContainsString('Synthetic outside provider',$page);
            self::assertStringNotContainsString('record-provider-payment-', $page);
            self::assertStringNotContainsString('providerPayoutModal', $page);
            $staff = $get($profile);
            self::assertStringNotContainsString('data-staff-payout', $staff);
            self::assertStringNotContainsString('name="create_employee"', $staff);
            self::assertFalse((new \App\Services\DoctorWorkspace($db))->linkEmployee($this->clinic,$doctor,null,$this->actor));
            self::assertStringNotContainsString('/finance/'.$salary['id'].'/edit', $get('/finance/'.$salary['id']));
            $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permissions['edit'],'granted'=>1]);
            self::assertTrue((new \App\Services\DoctorWorkspace($db))->linkEmployee($this->clinic,$doctor,null,$this->actor));
            self::assertStringNotContainsString('category=salaries', $get($profile));
            $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permissions['create'],'granted'=>1]);
            self::assertStringContainsString('category=salaries', $get($profile));
        } finally {
            $ops->employeeSalaryPayees = $priorPayees;
            $db->table('clinic_membership_roles')->where($link)->delete();
        }
    }

    public function testSupplierLinkedSalaryIsExcludedBeforeSummingOrPrintingForRestrictedDoctor(): void
    {
        $db = $this->db;
        $salary = $this->salary('Restricted payroll', 'partial', '400.00');
        $bill = $this->salary('Ordinary vendor', 'pending', '0.00');
        $db->table('suppliers')->insert(['clinic_id'=>$this->clinic,'name'=>'Mixed vendor','is_active'=>1]);
        $supplier = (int)$db->insertID();
        $db->table('finances')->where('clinic_id',$this->clinic)->where('id',$salary['id'])->update(['supplier_id'=>$supplier]);
        $db->table('finances')->where('clinic_id',$this->clinic)->where('id',$bill['id'])
            ->update(['supplier_id'=>$supplier,'expense_category'=>'laboratory']);
        $permission = $db->table('permissions')->where(['module'=>'inventory','action'=>'view'])->get()->getRow('id');
        $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $history = function () use ($supplier) {
            $this->login();
            $page = $this->withSession(session()->get())->get('/inventory/suppliers/'.$supplier);
            $page->assertOK();
            return $page->getBody();
        };
        self::assertStringContainsString($salary['transaction_id'], $history());
        $db->table('roles')->where('id',$this->role)->update(['is_doctor'=>1]);
        $reports = $db->table('permissions')->where(['module'=>'finance','action'=>'reports'])->get()->getRow('id');
        $db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$reports])->delete();
        $restricted = $history();
        self::assertStringContainsString('data-supplier-pay="'.$bill['id'].'"', $restricted);
        [$screen,$print,$csv] = $this->assertStatementFormats('kind=supplier&account='.$supplier,
            ['ILS','0.00','1,000.00','1,000.00']);
        self::assertStringContainsString('/finance/statements/export?', $screen);
        $export = $db->table('permissions')->where(['module'=>'finance','action'=>'export'])->get()->getRow('id');
        $db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$export])->delete();
        $query = '?kind=supplier&account='.$supplier;
        $denied = $this->withSession()->get('/finance/statements/export'.$query);
        $denied->assertStatus(302);
        $denied->assertRedirectTo(base_url('/'));
        $denied->assertSessionHas('error', 'You do not have permission to access this resource.');
        $page = $this->withSession()->get('/finance/statements'.$query);
        $page->assertOK();
        self::assertStringNotContainsString('/finance/statements/export?', $page->getBody());
        $this->withSession()->withHeaders(['Accept'=>'application/json'])->get('/finance/statements/export'.$query)->assertStatus(403);
        foreach ([$restricted,$screen,$page->getBody(),$print,json_encode($csv, JSON_THROW_ON_ERROR)] as $output) {
            self::assertStringContainsString($bill['transaction_id'], $output);
            self::assertStringNotContainsString($salary['transaction_id'], $output);
        }
    }

    public function testDentistCashierCanReadInvoicesWithoutPayrollOrEarlierTeamExports(): void
    {
        [$invoice] = $this->siblingPayouts();
        $salary = $this->salary('Protected Payroll', 'pending', '0.00');
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":true}}',
            'limits_json'=>'{"exports":5,"storage_gb":1}',
        ]);
        $permissions = array_column($this->db->table('permissions')->where('module','finance')
            ->get()->getResultArray(), 'id', 'action');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permissions['export'],'granted'=>1]);
        $form = $this->withSession()->get('/finance/reports?start_date=2026-11-01&end_date=2026-11-30');
        $this->submitExport($this->renderedExport($form->getBody()))->assertRedirect();
        $this->submitExport(['rendered_context'=>\App\Libraries\StudioContext::marker(),
            'include_all_events'=>'0','all_history'=>'1','export_request'=>bin2hex(random_bytes(16)),csrf_token()=>csrf_hash()])->assertRedirect();
        $files = array_column($this->db->table('file_attachments')->where('clinic_id',$this->clinic)->get()->getResultArray(), null, 'purpose');
        self::assertArrayHasKey('finance_ledger_export', $files);
        self::assertStringContainsString('Protected Payroll', file_get_contents(WRITEPATH.'uploads/'.$files['finance_export']['file_path']));
        foreach ($files as $file) $this->assertArchivedDownload($file);

        $this->db->table('roles')->where('id',$this->role)->update(['is_doctor'=>1]);
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$permissions['reports']])->delete();
        $this->login();
        foreach ($files as $file) $this->withSession()->get('/file/download/'.$file['id'])->assertStatus(403);
        foreach (['provider','salary','employee'] as $kind) {
            try {
                $this->withSession()->get('/finance/statements/export?kind='.$kind.'&account='.$salary['id'])->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
        }
        $this->db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$salary['id']])
            ->update(['expense_category'=>' SaLaRiEs ']);
        $token = (new \App\Models\ApiTokenModel())->generateToken($this->actor, 'synthetic cashier');
        $read = function (string $suffix) use ($token) {
            $response = $this->withHeaders(['Authorization'=>'Bearer '.$token,
                'X-Clinic-Id'=>(string)$this->clinic,'Accept'=>'application/json'])->get('/api/v1/finances'.$suffix);
            self::assertNull(\App\Libraries\ApiRuntimeContext::getUserId());
            self::assertNull(\App\Libraries\ApiRuntimeContext::getClinicId());
            return $response;
        };
        $list = $read('');
        $list->assertStatus(200);
        $ids = array_column(json_decode($list->getJSON(), true, 512, JSON_THROW_ON_ERROR), 'id');
        self::assertContains((int)$invoice['id'], array_map('intval', $ids));
        self::assertNotContains((int)$salary['id'], array_map('intval', $ids));
        $read('/'.$salary['id'])->assertStatus(404);
        $detail = $read('/'.$invoice['id']);
        $detail->assertStatus(200);
        self::assertStringNotContainsString('Synthetic outside provider', $detail->getJSON());
        $this->db->table('role_permissions')->where('role_id',$this->role)
            ->whereIn('permission_id', [$permissions['create'],$permissions['edit']])->delete();
        $denied = $read('');
        $denied->assertStatus(403);
        $denied->assertJSONFragment(['error'=>['code'=>'forbidden']]);

        require_once APPPATH.'Database/Migrations/2026-12-27-070000_AddClinicMembershipRoles.php';
        (new \App\Database\Migrations\AddClinicMembershipRoles(\Config\Database::forge($this->db)))->up();
        $this->db->resetDataCache();
        $membership = $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$this->actor])
            ->get()->getRow('id');
        $this->db->table('roles')->insert(['clinic_id'=>$this->clinic,'slug'=>$this->prefix.'-cashier',
            'name'=>$this->prefix.' cashier','is_active'=>1,'is_system'=>0,'created_by'=>$this->actor]);
        $cashier = $this->visitRoles[] = (int)$this->db->insertID();
        foreach (['view','create','edit'] as $action) {
            $this->db->table('role_permissions')->insert(['role_id'=>$cashier,'permission_id'=>$permissions[$action],'granted'=>1]);
        }
        $link = ['membership_id'=>$membership,'role_id'=>$cashier];
        $this->db->table('clinic_membership_roles')->insert($link);
        try {
            foreach ([true,false] as $doctor) {
                if (!$doctor) {
                    $this->db->table('roles')->where('id',$this->role)->update(['is_doctor'=>0]);
                    $this->db->table('role_permissions')->where('role_id',$this->role)->whereIn('permission_id',
                        [$permissions['view'],$permissions['export']])->delete();
                }
                $read('/'.$invoice['id'])->assertStatus(200);
                $read('/'.$salary['id'])->assertStatus(404);
                $list = $read('');
                $list->assertStatus(200);
                self::assertStringNotContainsString('Protected Payroll', $list->getJSON());
                self::assertNotContains((int)$salary['id'],array_map('intval',array_column(json_decode($list->getJSON(),true),'id')));
            }
        } finally {
            $this->db->table('clinic_membership_roles')->where($link)->delete();
        }
        $read('')->assertStatus(403);
    }

    public function testExpiredProfileOnlyAllowsOwnEarningsUntilRenewal(): void
    {
        [, $rows] = $this->siblingPayouts();
        $this->db->table('provider_payouts')->where('id',$rows[1]['id'])->update([
            'provider_type'=>'user','provider_user_id'=>$this->actor,'provider_name_snapshot'=>null,
        ]);
        $this->db->table('roles')->where('id',$this->role)->update(['is_doctor'=>1]);
        $grace = $this->db->fieldExists('grace_days', 'clinic_subscriptions');
        $term = fn(int $offset) => $this->db->table('clinic_subscriptions')->where('clinic_id',$this->clinic)
            ->update(['end_at'=>gmdate('Y-m-d H:i:s',time()+$offset)] + ($grace ? ['grace_days'=>0] : []));
        $denied = static function (callable $request): void {
            try {
                $request()->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
                self::assertSame(404,$e->getCode());
            }
        };
        $term(-86400);
        $user = fn() => $this->db->table('users')->where('id',$this->actor)->get()->getRowArray();
        $before = $user();
        foreach (['en'=>'ltr','ar'=>'rtl'] as $locale=>$direction) {
            $this->login($locale);
            $read = fn() => $this->withSession(session()->get())->get('/profile?doctor='.$this->providers[0]);
            if (!$grace) {
                $denied($read);
                continue;
            }
            $result = $read();
            $result->assertOK();
            $body = $result->getBody();
            foreach (['dir="'.$direction.'"','id="my-earnings"','100.00 ILS'] as $visible) {
                self::assertStringContainsString($visible,$body);
            }
            foreach (['200.00 ILS','700.00 ILS','profile/update','profile/change-password','name="current_password"'] as $hidden) {
                self::assertStringNotContainsString($hidden,$body);
            }
        }
        foreach (['update','change-password'] as $action) {
            $denied(fn() => $this->postFinance('/profile/'.$action, ['first_name'=>'Rejected']));
        }
        self::assertSame($before,$user());
        $this->db->table('roles')->where('id',$this->role)->update(['is_doctor'=>0]);
        $this->login();
        $denied($read);
        $term(86400);
        $this->login();
        $renewed = $read();
        $renewed->assertOK();
        self::assertStringContainsString('profile/update',$renewed->getBody());
        self::assertStringContainsString('profile/change-password',$renewed->getBody());
        self::assertStringNotContainsString('id="my-earnings"',$renewed->getBody());
    }

    public function testDentistProfileOnlyShowsPersonalEarningsInTheActiveClinic(): void
    {
        [$invoice, $rows] = $this->siblingPayouts();
        $this->db->table('provider_payouts')->where('id', $rows[0]['id'])->update(['provider_user_id'=>$this->actor]);
        $this->db->table('roles')->where('id',$this->role)->update(['is_doctor'=>1]);
        $this->login('ar');
        $result = $this->withSession(session()->get())->get('/profile?doctor='.$this->providers[0]);
        $result->assertOK();
        $body = $result->getBody();
        self::assertStringContainsString('id="my-earnings"', $body);
        self::assertStringContainsString('200.00 ILS', $body);
        foreach (['100.00 ILS','700.00 ILS','Synthetic outside provider'] as $hidden) {
            self::assertStringNotContainsString($hidden,$body);
        }
        $salary = $this->salary('Protected Payroll', 'pending', '0.00');
        $reports = $this->db->table('permissions')->where(['module'=>'finance','action'=>'reports'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$reports])->delete();
        $this->login();
        $this->postFinance('/finance/export', ['include_all_events'=>'1'])->assertStatus(403);
        $this->postFinance('/finance/expenses/store', ['expense_category'=>'salaries'])->assertStatus(403);
        $landing = $this->withSession(session()->get())->get('/finance');
        $landing->assertOK();
        self::assertStringContainsString('task=receive', $landing->getBody());
        foreach (['money-overview-title', 'finance/stats', 'finance/payables', 'category=salaries'] as $restricted) {
            self::assertStringNotContainsString($restricted, stripslashes($landing->getBody()));
        }
        $directory = $this->postFinance('/finance/getFinancesData', ['search'=>['value'=>'Protected Payroll']]);
        $directory->assertOK();
        $page = json_decode($directory->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(0, $page['recordsTotal']);
        self::assertSame(0, $page['recordsFiltered']);
        self::assertSame([], $page['data']);
        $this->withSession(session()->get())->get('/finance/settlement-context?operation=payment&targets='.$salary['id'])->assertStatus(404);
        foreach (['/finance/employees','/finance/payables','/finance/'.$salary['id'],'/finance/'.$salary['id'].'/invoice','/finance/stats','/finance/monthly-revenue','/finance/payouts','/finance/statements?kind=provider'] as $route) {
            try {
                $result = $this->withSession(session()->get())->get($route);
                self::assertContains($result->response()->getStatusCode(),[302,403,404], $route);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
                self::assertStringStartsWith('/finance/', $route);
            }
        }
        foreach (['/finance/'.$invoice['id'], '/patient/'.$this->patient.'?tab=finances'] as $route) {
            $result = $this->withSession(session()->get())->get($route);
            $result->assertOK();
            self::assertStringNotContainsString('Synthetic outside provider', $result->getBody());
            self::assertStringNotContainsString('provider-allocation-'.$rows[1]['id'], $result->getBody());
        }
        $finance = $this->db->table('permissions')->where('module','finance')->where('action !=','view')->get()->getResultArray();
        $this->db->table('role_permissions')->where('role_id',$this->role)->whereIn('permission_id',array_column($finance,'id'))->delete();
        $this->login();
        $access = new \App\Services\PermissionService($this->db);
        self::assertFalse($access->hasPermission($this->actor,'finance','view'));
        self::assertTrue($access->hasPermission($this->actor,'finance','patient_balance'));
        foreach (['/finance/payouts','/finance/'.$invoice['id'],'/finance/monthly-revenue','/finance/statements?kind=provider'] as $path) {
            $response = $this->withSession(session()->get())->get($path);
            self::assertContains($response->response()->getStatusCode(),[302,403,404],$path);
        }
        $patient = $this->withSession(session()->get())->get('/patient/'.$this->patient.'?balance=1');
        $patient->assertOK();
        $body = $patient->getBody();
        self::assertStringContainsString('id="patient-balance"', $body);
        self::assertStringContainsString('1,000.00 ILS', $body);
        foreach (['Synthetic outside provider','Synthetic provider invoice','id="finances-tab"','200.00 ILS'] as $hidden) {
            self::assertStringNotContainsString($hidden,$body);
        }
        $this->db->table('roles')->where('id',$this->role)->update(['is_doctor'=>0]);
        $this->login();
        self::assertStringNotContainsString('id="my-earnings"', $this->withSession(session()->get())->get('/profile')->getBody());
    }

    public function testPayoutReaderScopeFollowsLiveMembership(): void
    {
        [, $rows] = $this->siblingPayouts();
        $this->db->table('roles')->where('id',$this->role)->update(['clinic_id'=>null]);
        $this->membership($this->actor,$this->otherClinic,$this->role);
        $select = function ($clinic) {
            $membership = $this->db->table('clinic_users')->where(['clinic_id'=>$clinic,'user_id'=>$this->actor])->get()->getRow('id');
            session()->set(['active_clinic_id'=>$clinic,'active_clinic_membership_id'=>$membership]);
        };
        $select($this->clinic);
        $editor = $this->payoutPage()['reviewScope'];
        $permission = $this->db->table('permissions')->where(['module'=>'finance','action'=>'edit'])->get()->getRow('id');
        $this->db->table('role_permissions')->where(['role_id'=>$this->role,'permission_id'=>$permission])->delete();
        $this->login();
        $select($this->clinic);
        $page = $this->payoutPage();
        self::assertFalse($page['permissions']['edit']);
        self::assertNotEmpty($page['reviewScope']);
        $scope = ['scope'=>$page['reviewScope']];
        $check = '/finance/payouts/review-scope';
        $data = '/finance/payouts/data';
        $this->postFinance($check,['scope'=>$editor])->assertStatus(404);
        $this->postFinance($check,$scope)->assertOK();
        $this->postFinance($data,[])->assertStatus(403);
        self::assertCount(2,json_decode($this->postFinance($data,$scope)->getJSON(),true)['data']);
        foreach (['prepare','verify','reviewed','mark-paid','payments'] as $action) {
            $this->postFinance('/finance/payouts/'.$rows[0]['id'].'/'.$action,$scope)->assertStatus(403);
        }
        $select($this->otherClinic);
        $this->postFinance($check,$scope)->assertStatus(404);
        $this->postFinance($data,$scope+['search'=>['value'=>'Synthetic']])->assertStatus(403);
        $other = ['scope'=>$this->payoutPage()['reviewScope']];
        self::assertNotSame($scope,$other);
        self::assertSame([],json_decode($this->postFinance($data,$other)->getJSON(),true)['data']);
    }

    public function testPayoutReviewAuthorityAndSettlement(): void
    {
        [, $rows] = $this->siblingPayouts();
        $id = $rows[0]['id'];
        $path = "/finance/payouts/$id/";
        $other = '/finance/payouts/'.$rows[1]['id'].'/';
        $check = '/finance/payouts/review-scope';
        $membership = $this->db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$this->actor])->get()->getRow('id');
        session()->set('active_clinic_membership_id', $membership);
        $ordinary = ['scope'=>$this->payoutPage()['reviewScope']];
        $session = session()->get();
        session()->remove('payout_review_seed');
        self::assertNotSame($ordinary['scope'], $this->payoutPage()['reviewScope']);
        $this->postFinance($check, $ordinary)->assertStatus(404);
        session()->set($session);
        $this->postFinance($check, $ordinary)->assertOK();
        $permissions = new \App\Services\PermissionService($this->db);
        $this->db->table('user_roles')->insert(['role_id'=>$permissions->getSuperAdminRoleId(),'user_id'=>$this->actor,
            'assigned_by'=>$this->actor,'assigned_at'=>date('Y-m-d H:i:s'),'is_active'=>1]);
        session()->set(['is_impersonating'=>true,'impersonated_clinic_id'=>$this->clinic,
            'impersonation_visit'=>\App\Libraries\ImpersonationVisit::create($this->actor, $this->clinic)]);
        $scope = ['scope'=>$this->payoutPage()['reviewScope']];
        self::assertNotEmpty($scope['scope']);
        $this->postFinance($check, $ordinary)->assertStatus(404);
        $response = $this->postFinance($check, $scope);
        self::assertSame(['success'=>true], array_diff_key(json_decode($response->getJSON(), true), ['csrf_token'=>true]));
        self::assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));
        foreach ([$path,$other] as $url) {
            $this->postFinance($url.'prepare', $scope)->assertOK();
        }
        $reviews = $this->payoutPage()['reviews'];
        self::assertCount(2, $reviews);
        $fields = $scope + ['attempt'=>$reviews[0]['attempt']];
        $context = $this->withSession(session()->get())->get('/finance/settlement-context?operation=provider_mark_paid&targets='.$id);
        $fields += ['payment_method'=>'cash'] + array_intersect_key(json_decode($context->getJSON(),true)['context'],array_flip(['request_key','settlement_revision']));
        $this->postFinance($other.'mark-paid', $fields)->assertStatus(404);
        $this->postFinance($path.'mark-paid', ['attempt'=>'wrong']+$fields)->assertStatus(404);
        $saved = session()->get();
        session()->set(['impersonation_visit'=>\App\Libraries\ImpersonationVisit::create($this->actor, $this->clinic)]);
        $this->postFinance($check, $scope)->assertStatus(404);
        session()->set(['active_clinic_id'=>$this->otherClinic,'impersonated_clinic_id'=>$this->otherClinic,
            'impersonation_visit'=>\App\Libraries\ImpersonationVisit::create($this->actor, $this->otherClinic)]);
        self::assertSame([], $this->payoutPage()['reviews']);
        $this->postFinance($check, $scope)->assertStatus(404);
        session()->set($saved);
        self::assertSame($reviews, $this->payoutPage()['reviews']);
        $this->db->table('clinics')->where('id',$this->clinic)->update(['status'=>'suspended']);
        $this->postFinance($check, $scope)->assertStatus(403);
        $this->db->table('clinics')->where('id',$this->clinic)->update(['status'=>'active']);
        session()->set($saved);
        $roles = fn() => $this->db->table('user_roles')->where('user_id',$this->actor);
        $roles()->update(['expires_at'=>'2020-01-01 00:00:00']);
        self::assertTrue($permissions->hasPermission($this->actor,'finance','edit'));
        $this->withSession(session()->get())->get('/finance/payouts')->assertStatus(403);
        $this->withSession(session()->get())->get('/finance/settlement-context?operation=provider_mark_paid&targets='.$id)->assertStatus(403);
        $this->postFinance($path.'mark-paid', $fields)->assertStatus(403);
        foreach ([$check,$path.'prepare',$path.'verify',$path.'reviewed'] as $url) {
            $this->postFinance($url, $fields)->assertStatus(404);
        }
        $payments = fn() => $this->db->table('provider_payout_payments')->where('clinic_id',$this->clinic)->countAllResults();
        self::assertSame(0, $payments());
        $roles()->update(['expires_at'=>null]);
        $this->postFinance($path.'verify', $fields)->assertOK();
        self::assertTrue(json_decode($this->postFinance($path.'mark-paid',$fields)->getJSON(),true)['success']);
        self::assertSame($reviews, $this->payoutPage()['reviews']);
        $this->postFinance($path.'reviewed', $fields)->assertOK();
        self::assertSame([$reviews[1]], $this->payoutPage()['reviews']);
        self::assertSame(1, $payments());
        $entries = session('payout_reviews');
        while (count($entries)<64) $entries[bin2hex(random_bytes(16))] = reset($entries);
        session()->set('payout_reviews',$entries);
        $this->postFinance($path.'prepare',$scope)->assertStatus(409);
        self::assertSame($entries, session('payout_reviews'));
    }

    public function testPayoutReviewsAreScopedAndNeverSettle(): void
    {
        [$finance, $payouts] = $this->siblingPayouts();
        $membership = $this->db->table('clinic_users')->where([
            'clinic_id' => $this->clinic, 'user_id' => $this->actor,
        ])->get()->getRow('id');
        session()->set('active_clinic_membership_id', $membership);
        $fields = ['scope' => $this->payoutPage()['reviewScope']];
        self::assertNotEmpty($fields['scope']);
        $paths = [];
        foreach ($payouts as $row) {
            $path = '/finance/payouts/' . $row['id'] . '/';
            $paths[] = $path;
            $record = json_decode($this->postFinance($path.'prepare', $fields + ['finance_id'=>-1])->getJSON(), true);
            self::assertSame((int) $finance['id'], $record['finance']);
            $this->postFinance($path.'verify', $fields + ['attempt'=>$record['attempt']])->assertOK();
        }
        $reviews = $this->payoutPage()['reviews'];
        self::assertCount(2, $reviews);
        $ack = $fields + ['attempt' => $reviews[0]['attempt']];
        $this->postFinance($paths[1].'reviewed', $ack)->assertStatus(404);
        session()->set('active_clinic_membership_id', (int) $membership + 1);
        $this->withSession(session()->get())->get('/finance/payouts')->assertStatus(403);
        $this->postFinance($paths[0].'reviewed', $ack)->assertStatus(404);
        session()->set('active_clinic_membership_id', $membership);
        $this->postFinance($paths[0].'reviewed', $ack)->assertOK();
        self::assertSame([$reviews[1]], $this->payoutPage()['reviews']);
        self::assertSame(0, $this->db->table('provider_payout_payments')->where('clinic_id', $this->clinic)->countAllResults());
    }

    private function staffFinanceTotals(int $doctor): array
    {
        $page = $this->withSession(session()->get())->withHeaders([])->get('/users/'.$doctor.'?tab=finance');
        $page->assertOK();
        $xpath = $this->htmlXPath((string) $page->getBody());
        $totals = [];
        foreach ($xpath->query('//section[@class="staff-provider-section"]//dl[@class="account-facts"]/div
            | //div[@class="staff-provider-totals"]/div') as $pair) {
            $label = $xpath->evaluate('normalize-space(dt | span)', $pair);
            $totals[$label][] = $xpath->evaluate('normalize-space(dd | strong)', $pair);
        }
        return $totals;
    }

    public function testProviderCutsPaymentAndHistoryUseRegisteredWriters(): void
    {
        [$finance, $payouts] = $this->siblingPayouts();
        $id=(int)$payouts[0]['id'];$this->login();
        $context=$this->withSession(session()->get())->get('/finance/settlement-context?operation=provider_payment&targets='.$id);
        $context->assertOK();$wire=json_decode($context->getJSON(),true)['context'];self::assertSame('ILS',$wire['currency']);
        $terms=['amount'=>'100.00','payment_method'=>'cash','liquidity_account'=>'safe_cash','paid_date'=>'2026-11-03','notes'=>'Synthetic provider partial']+array_intersect_key($wire,array_flip(['request_key','settlement_revision']));
        $legacy = ['paid_date' => '2026-11-03 00:00:00'] + $terms;
        foreach (['31/02/2026', '2026-02-31', 'tomorrow', '', $legacy['paid_date']] as $badDate) {
            $rejected = $this->postFinance('/finance/payouts/'.$id.'/payments', ['paid_date'=>$badDate] + $terms);
            $body = json_decode($rejected->getJSON(), true);
            self::assertFalse($body['success']);
            self::assertSame(lang('Finance.invalidSettlementDate'), $body['message']);
            self::assertSame(0, $this->db->table('provider_payout_payments')->where('provider_payout_id', $id)->countAllResults());
            self::assertSame(0, $this->db->table('finance_settlement_requests')->where('request_key', $wire['request_key'])->countAllResults());
        }
        $path = '/finance/payouts/'.$id.'/payments';
        $previousIp = service('superglobals')->getServerArray()['REMOTE_ADDR'] ?? null;
        service('superglobals')->setServer('REMOTE_ADDR','192.0.2.38');
        try {
            $trigger = 'payout_failure_' . bin2hex(random_bytes(5));
            $this->db->query("CREATE TRIGGER $trigger BEFORE INSERT ON activity_logs FOR EACH ROW BEGIN
                IF NEW.clinic_id = {$this->clinic} AND NEW.action = 'payment' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Synthetic payout audit failure'; END IF; END");
            try {
                $uncertain = $this->postFinance($path, $terms);
                $uncertain->assertStatus(503);
                $uncertain->assertJSONFragment(['success'=>false,'message'=>lang('Studio.financeUnconfirmed')]);
                $this->db->resetTransStatus();
                self::assertSame(0, $this->db->table('provider_payout_payments')->where('provider_payout_id', $id)->countAllResults());
                self::assertSame(0, $this->db->table('finance_settlement_requests')->where('request_key', $wire['request_key'])->countAllResults());
            } finally {
                $this->db->query("DROP TRIGGER $trigger");
            }
            $paid = json_decode($this->postFinance($path, $terms)->getJSON(), true);
            self::assertTrue($paid['success']);
            self::assertSame(lang('Finance.providerPayoutPaymentRecorded'), $paid['message']);
            $audit = $this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
                'entity_type'=>'finance','action'=>'payment','entity_id'=>$finance['id']])->orderBy('id','DESC')->get()->getRowArray();
            self::assertSame('192.0.2.38', $audit['ip_address']);
            self::assertSame($this->actor, (int)$audit['user_id']);
        } finally {
            if ($previousIp === null) service('superglobals')->unsetServer('REMOTE_ADDR');
            else service('superglobals')->setServer('REMOTE_ADDR', $previousIp);
        }
        foreach (['', 'tomorrow', '2026-11-03 +0 days', '2026-11-03 24:00:00', '31/02/2026'] as $badDate) {
            $this->postFinance($path, ['paid_date'=>$badDate] + $terms)
                ->assertJSONFragment(['success'=>false,'message'=>lang('Finance.invalidSettlementDate')]);
        }
        foreach ([$terms, $legacy] as $repeat) {
            $again = json_decode($this->postFinance($path, $repeat)->getJSON(), true);
            self::assertTrue($again['success']);
            self::assertTrue($again['request_replayed']);
            self::assertSame($paid['settlement_result'], $again['settlement_result']);
        }
        self::assertSame(['2026-11-03'], array_column($this->db->table('provider_payout_payments')
            ->where('provider_payout_id', $id)->get()->getResultArray(), 'paid_date'));
        $context=$this->withSession(session()->get())->get('/finance/settlement-context?operation=provider_mark_paid&targets='.$id);
        $wire=json_decode($context->getJSON(),true)['context'];
        $terms=['payment_method'=>'cash','liquidity_account'=>'safe_cash']+array_intersect_key($wire,array_flip(['request_key','settlement_revision']));
        self::assertTrue(json_decode($this->postFinance('/finance/payouts/'.$id.'/mark-paid',$terms)->getJSON(),true)['success']??false);
        $paid=$this->db->table('provider_payouts')->where('id',$id)->get()->getRowArray();self::assertSame('paid',$paid['status']);self::assertSame(0.0,(float)$paid['provider_balance_due']);
        self::assertSame(2,$this->db->table('provider_payout_payments')->where('provider_payout_id',$id)->countAllResults());
        $financeId=(int)$finance['id'];
        foreach ([['payment','500.00','2026-11-03','/payments'],['refund','100.00','2026-11-04','/payments/refund']] as [$operation,$amount,$date,$suffix]) {
            $context=$this->withSession(session()->get())->get('/finance/settlement-context?operation='.$operation.'&targets='.$financeId);
            $context->assertOK();$wire=json_decode($context->getJSON(),true)['context'];
            $terms=['amount'=>$amount,'currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash','liquidity_account'=>'safe_cash','payment_date'=>$date,'notes'=>'Synthetic invoice '.$operation]+array_intersect_key($wire,array_flip(['request_key','settlement_revision']));
            $result=json_decode($this->postFinance('/finance/'.$financeId.$suffix,$terms)->getJSON(),true);
            self::assertTrue($result['success']??false);
        }
        self::assertSame($paid,$this->db->table('provider_payouts')->where('id',$id)->get()->getRowArray(),'Receiving/refunding invoice cash does not rewrite existing provider obligations or payments.');
        $this->postFinance('/finance/transfers/store',['expected_currency'=>'ILS','from_account'=>'safe_cash','to_account'=>'bank','amount'=>'50.00','transfer_date'=>'2026-11-05','transfer_type'=>'cash_deposit_to_bank','notes'=>'Synthetic transfer'])->assertRedirect();
        self::assertSame(1,$this->db->table('finance_liquidity_transfers')->where('clinic_id',$this->clinic)->countAllResults());
        $controller=(new \ReflectionClass(\App\Controllers\Finance::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\App\Controllers\Finance::class,'db'))->setValue($controller,$this->db);
        $ledger=(new \ReflectionMethod(\App\Controllers\Finance::class,'buildFinancialLedger'))->invoke($controller,$this->clinic,'2026-11-01','2026-11-30');
        $markedPaidInNovember = date('Y-m-d') >= '2026-11-01' && date('Y-m-d') <= '2026-11-30';
        $expectedOutflow = $markedPaidInNovember ? 300.0 : 200.0;
        self::assertSame(500.0, (float) $ledger['summary']['inflow_total']);
        self::assertSame($expectedOutflow, (float) $ledger['summary']['outflow_total']);
        self::assertSame(500.0 - $expectedOutflow, (float) $ledger['summary']['net_total'], 'Refund/provider outflows count once; internal transfer is neutral.');
        $this->login();$history=$this->withSession(session()->get())->get('/finance/'.$finance['id']);$history->assertOK();
        self::assertStringContainsString('id="provider-payouts"',(string)$history->getBody());
        self::assertStringContainsString('Synthetic outside provider',(string)$history->getBody());
        $directory = new \App\Services\FinanceStatementReadService($this->db);
        self::assertSame([], $directory->accounts($this->clinic, 'provider', 'Synthetic outside provider'), 'A guest name must not become a guessed user identity.');
        $providerStatements = $this->withSession(session()->get())->get('/finance/statements?kind=provider');
        $providerStatements->assertOK();
        self::assertStringContainsString(lang('Finance.providerStatementScope'), (string) $providerStatements->getBody());
        self::assertStringContainsString('/finance/payouts', (string) $providerStatements->getBody());

        $permission = $this->db->table('permissions')->where(['module'=>'users','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->login();
        $staff = $this->staffFinanceTotals($this->providers[0]);
        self::assertSame([
            lang('Finance.providerShare')=>['200.00 ILS'], lang('Finance.paidToProvider')=>['200.00 ILS'],
            lang('Finance.providerPayable')=>['0.00 ILS'], lang('Finance.providerPayoutCount')=>['1'],
        ], $staff, 'The unpaid 100 ILS guest allocation must stay off the staff account.');
    }

    public function testBillRetryAfterLostConfirmationPostsOnePayment(): void
    {
        $terms = [
            'creation_identity'=>'1', 'request_key'=>bin2hex(random_bytes(24)),
            'counterparty_name'=>'Synthetic supplier', 'expense_category'=>'supplies',
            'currency'=>'ILS', 'exchange_rate'=>'1', 'transaction_date'=>'2026-12-02',
            'payment_status'=>'partial', 'amount_original'=>'1000.00', 'amount_paid'=>'400.00',
            'paid_date'=>'2026-12-02', 'payment_method'=>'cash', 'liquidity_account'=>'safe_cash',
        ];
        $this->db->table('suppliers')->insert(['clinic_id'=>$this->clinic, 'name'=>'Synthetic supplier', 'is_active'=>0]);
        $supplier = (int) $this->db->insertID();
        $terms['supplier_id'] = (string) $supplier;
        $this->postFinance('/finance/expenses/store', $terms)->assertRedirect();
        self::assertSame(0, $this->db->table('finances')->where('clinic_id', $this->clinic)->countAllResults());
        $this->db->table('suppliers')->where('id', $supplier)->update(['is_active'=>1]);
        $this->withRoutes([['post', 'finance/expenses/store', '\\' . FinalizedExpenseCommitFault::class . '::storeExpense',
            ['filter'=>['auth', 'tenant', 'subscription', 'permission:finance,create']]]]);
        try {
            $saved = $this->postFinance('/finance/expenses/store', $terms);
            $retry = $this->creationRejection($saved, '/finance/expenses/create');
            self::assertSame(lang('Finance.saveUnconfirmed'), $retry['error']);
            self::assertSame($terms['request_key'], $retry['draft']['request_key']);
        } finally {
            $this->withRoutes(null);
        }
        $this->postFinance('/finance/expenses/store', $terms)->assertRedirect();
        self::assertSame(lang('Finance.settlementReplay'), session()->getFlashdata('success'));
        $this->postFinance('/finance/expenses/store', ['amount_paid'=>'450.00'] + $terms)->assertStatus(409);
        $bills = $this->db->table('finances')->where('clinic_id', $this->clinic)->get()->getResultArray();
        self::assertCount(1, $bills);
        self::assertSame(600.0, (float) $bills[0]['balance_due']);
        self::assertSame($supplier, (int) $bills[0]['supplier_id']);
        $payments = $this->db->table('finance_payments')->where('clinic_id', $this->clinic)->get()->getResultArray();
        self::assertCount(1, $payments);
        self::assertSame(400.0, (float) $payments[0]['amount']);
        self::assertSame($bills[0]['id'], $payments[0]['finance_id']);
    }

    public function testRecordingBillWithoutPaymentDetailsKeepsItOpen(): void
    {
        $terms = [
            'counterparty_name' => 'Synthetic open bill',
            'expense_category' => 'salaries',
            'amount_original' => '120.00',
            'currency' => 'ILS',
            'exchange_rate' => '1',
            'transaction_date' => '2026-11-22',
        ];
        $this->postFinance('/finance/expenses/store', $terms)->assertRedirect();
        $bill = $this->db->table('finances')->where([
            'clinic_id' => $this->clinic, 'counterparty_name' => $terms['counterparty_name'],
        ])->get()->getRowArray();
        self::assertSame('pending', $bill['payment_status']);
        self::assertSame(120.0, (float) $bill['balance_due']);
        self::assertNull($bill['paid_date']);
        self::assertSame(0, $this->db->table('finance_payments')->where('clinic_id', $this->clinic)->countAllResults());

        $terms['counterparty_name'] = 'Synthetic incomplete payment';
        $this->postFinance('/finance/expenses/store', $terms + ['payment_status' => 'paid', 'payment_method' => 'cash'])
            ->assertRedirect();
        self::assertSame(0, $this->db->table('finances')->where([
            'clinic_id' => $this->clinic, 'counterparty_name' => $terms['counterparty_name'],
        ])->countAllResults());
    }

    public function testHistoricalBalancesAgainstIndependentExpectedDocumentsAndEvents(): void
    {
        $db = $this->db;
        $asOf = '2026-11-30';
        $insert = function (array $row): int {
            $this->db->table('finances')->insert($row + [
                'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'transaction_id'=>'H'.bin2hex(random_bytes(8)),
                'transaction_type'=>'invoice','amount'=>10,'total_amount'=>10,'balance_due'=>10,'currency'=>'ILS',
                'amount_original'=>10,'payment_method'=>'cash','payment_status'=>'pending','service_type'=>'other',
                'transaction_date'=>'2026-11-25','created_at'=>'2026-11-25 10:00:00','due_date'=>'2026-11-29','created_by'=>$this->actor,
            ]);
            return (int) $this->db->insertID();
        };
        for ($i=0;$i<101;$i++) $insert([]);
        $finance = new \App\Models\FinanceModel($db);
        $isolated = $finance->getAccountsReceivableAgingSummaryByClinic($this->clinic, $asOf);
        $this->assertSame(1010.0, $isolated['total_balance_due']);
        $this->assertSame(101, $isolated['invoice_count']);
        $this->assertCount(100,$finance->getAccountsReceivableAgingDetailByClinic($this->clinic,$asOf,100));
        $this->assertCount(1,$finance->getAccountsReceivableAgingDetailByClinic($this->clinic,$asOf,100,100));
        $this->assertSame(0.0,$finance->getAccountsReceivableAgingSummaryByClinic($this->otherClinic,$asOf)['total_balance_due']);
        $lateRecorded = $insert(['created_at'=>'2026-12-03 10:00:00']);
        $futureDocument = $insert(['transaction_date'=>'2026-12-03']);
        $historicalAR = $finance->getAccountsReceivableAgingDetailByClinic($this->clinic, $asOf, 200);
        $arIds = array_map('intval', array_column($historicalAR,'id'));
        $this->assertSame(1020.0, $finance->getAccountsReceivableAgingSummaryByClinic($this->clinic, $asOf)['total_balance_due']);
        $priorBill = $insert(['patient_id'=>null,'transaction_type'=>'expense','transaction_date'=>'2026-11-28','amount'=>300,'total_amount'=>300,'amount_paid'=>300,'balance_due'=>0,'payment_status'=>'paid','paid_date'=>'2026-12-05']);
        $laterBill = $insert(['patient_id'=>null,'transaction_type'=>'expense','transaction_date'=>'2026-12-03','created_at'=>'2026-12-03 10:00:00','amount'=>200,'total_amount'=>200,'balance_due'=>200]);
        $db->table('finance_payments')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$priorBill,'amount'=>300,'currency'=>'ILS','payment_method'=>'cash','payment_date'=>'2026-12-05','created_by'=>$this->actor,'created_at'=>'2026-12-05 10:00:00','updated_at'=>'2026-12-05 10:00:00']);
        $actualAP = (new \App\Models\FinanceModel($db))->getAccountsPayableAgingDetailByClinic($this->clinic,$asOf);
        $apIds = array_map('intval',array_column($actualAP,'id'));
        $parent = $insert(['transaction_date'=>$asOf,'amount'=>1000,'total_amount'=>1000,'balance_due'=>1000]);
        $db->table('provider_payouts')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$parent,'patient_id'=>$this->patient,'provider_user_id'=>$this->providers[0],'provider_type'=>'user','split_value'=>40,'gross_amount'=>1000,'provider_share_amount'=>400,'clinic_share_amount'=>600,'provider_paid_amount'=>400,'provider_balance_due'=>0,'status'=>'paid','currency'=>'ILS','created_at'=>'2026-11-30 10:00:00']);
        $payout = $db->insertID();
        $db->table('provider_payout_payments')->insert(['clinic_id'=>$this->clinic,'provider_payout_id'=>$payout,'amount'=>400,'payment_method'=>'cash','paid_date'=>'2026-12-05']);
        $payouts = new \App\Models\ProviderPayoutModel($db);
        $stats = $payouts->getClosingBalancesByClinic($this->clinic,$asOf);
        $fullAR = $db->query("SELECT COUNT(*) AS n, SUM(total_amount) AS amount FROM finances WHERE clinic_id=? AND transaction_type='invoice' AND transaction_date<=? AND id<>?",[$this->clinic,$asOf,$parent])->getRowArray();
        $expectedAP = $db->query("SELECT SUM(f.total_amount - COALESCE((SELECT SUM(amount) FROM finance_payments WHERE clinic_id=f.clinic_id AND finance_id=f.id AND payment_date<=?),0)) AS due FROM finances f WHERE clinic_id=? AND transaction_type='expense' AND transaction_date<=?",[$asOf,$this->clinic,$asOf])->getRow('due');
        $expectedProvider = $db->query("SELECT pp.provider_share_amount - COALESCE((SELECT SUM(amount) FROM provider_payout_payments WHERE clinic_id=pp.clinic_id AND provider_payout_id=pp.id AND paid_date<=?),0) AS due FROM provider_payouts pp JOIN finances f ON f.clinic_id=pp.clinic_id AND f.id=pp.finance_id WHERE pp.clinic_id=? AND f.transaction_date<=?",[$asOf,$this->clinic,$asOf])->getRow('due');
        $this->assertSame(1020.0,(float)$fullAR['amount']);
        $this->assertContains($lateRecorded,$arIds);
        $this->assertNotContains($futureDocument,$arIds);
        $this->assertContains($priorBill,$apIds);
        $this->assertNotContains($laterBill,$apIds);
        $this->assertSame(300.0,(float)$expectedAP);
        $this->assertSame(300.0,$finance->getAccountsPayableAgingSummaryByClinic($this->clinic,$asOf)['total_balance_due']);
        $this->assertSame(400.0,(float)$expectedProvider);
        $this->assertSame(400.0,$stats['total_provider_balance']);
        $this->assertSame(0.0,$payouts->getClosingBalancesByClinic($this->clinic,'2026-12-05')['total_provider_balance']);
        $this->assertSame(200.0,$finance->getAccountsPayableAgingSummaryByClinic($this->clinic,'2026-12-05')['total_balance_due']);
        $db->table('provider_payouts')->where('id',$payout)->update(['status'=>'void','updated_at'=>'2026-12-07 10:00:00']);
        $this->assertNull($payouts->getClosingBalancesByClinic($this->clinic,$asOf)['total_provider_balance']);
        $this->assertSame(0.0,$payouts->getClosingBalancesByClinic($this->clinic,'2026-12-07')['total_provider_balance']);
        $db->table('provider_payouts')->where('id', $payout)->update(['status' => 'paid', 'updated_at' => null]);
        $db->table('provider_payouts')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $parent, 'patient_id' => $this->patient,
            'provider_type' => 'guest', 'provider_name_snapshot' => 'Synthetic dollar provider',
            'split_mode' => 'fixed', 'split_value' => 20, 'gross_amount' => 100,
            'provider_share_amount' => 20, 'clinic_share_amount' => 80,
            'provider_paid_amount' => 0, 'provider_balance_due' => 20, 'status' => 'unpaid',
            'currency' => 'USD', 'created_at' => '2026-11-30 11:00:00',
        ]);
        $mixed = $payouts->getClosingBalancesByClinic($this->clinic, $asOf);
        self::assertNull($mixed['total_provider_balance']);
        self::assertSame(400.0, $mixed['currency_buckets']['ILS']['total_provider_balance']);
        self::assertSame(20.0, $mixed['currency_buckets']['USD']['total_provider_balance']);

        $usd = (int) $db->table('provider_payouts')->where(['clinic_id'=>$this->clinic, 'currency'=>'USD'])->get()->getRow('id');
        $db->table('provider_payouts')->where('id', $usd)->update([
            'provider_type'=>'user', 'provider_user_id'=>$this->providers[0], 'provider_paid_amount'=>5,
            'provider_balance_due'=>15, 'status'=>'partial', 'currency'=>"\tUSD",
        ]);
        $db->table('provider_payout_payments')->insert(['clinic_id'=>$this->clinic, 'provider_payout_id'=>$usd,
            'amount'=>5, 'payment_method'=>'cash', 'paid_date'=>'2026-12-05']);
        $read = new \App\Services\FinanceStatementReadService($db);
        $args = [$this->clinic, 'provider', $this->providers[0], '', '9999-12-31', 'ILS'];
        $filtered = $read->statement(...$args, withSettlements: true, page: 1, currency: 'USD');
        self::assertSame(['ILS', 'USD'], $filtered['currencies']);
        self::assertSame(['USD'], array_keys($filtered['totals']));
        self::assertSame(15.0, $filtered['totals']['USD']['closing']);
        self::assertSame([$usd], array_column($filtered['rows'], 'id'));
        self::assertSame([$usd], array_column($filtered['events'], 'provider_payout_id'));
        self::assertSame('USD', $filtered['events'][0]['currency']);
        self::assertSame(5.0, $filtered['events'][0]['amount_original']);
        self::assertNull($filtered['events'][0]['amount_base']);
        self::assertSame($filtered['events'], \App\Services\FinanceCashReadService::filterEvents($filtered['events'], '', 'out'));
        self::assertSame([], \App\Services\FinanceCashReadService::filterEvents($filtered['events'], '', 'in'));
        self::assertSame([$usd], array_keys($filtered['current_settlements']));
        $query = 'kind=provider&account='.$this->providers[0];
        $csv = $this->statementCsv($query.'&currency=USD');
        self::assertSame(['USD', '0.00', '15.00', '15.00'], $csv[2]);
        self::assertSame(lang('Finance.historicalBalanceUnavailable'), $csv[8][3]);
        self::assertSame(['5.00', 'USD', lang('Finance.cash')], array_slice($csv[8], 5));
        [, , $dated] = $this->assertStatementFormats($query.'&currency=USD&start_date=2026-12-01&end_date=2026-12-05',
            ['USD', '20.00', '-5.00', '15.00']);
        self::assertSame(['2026-12-01', '2026-12-05', 'USD'], array_slice($dated[0], 2));
        self::assertCount(9, $dated);
        self::assertSame($csv[8], $dated[8]);
        $db->table('provider_payouts')->where('id', $usd)->update(['currency' => 'U S']);
        $unknown = $read->statement(...$args, page: 1, currency: 'UNKNOWN');
        self::assertNull($unknown['totals']['UNKNOWN']['closing']);
        self::assertSame('UNKNOWN', $unknown['events'][0]['currency']);
        $unavailable = lang('Finance.historicalBalanceUnavailable');
        $this->assertStatementFormats($query.'&currency=UNKNOWN',
            [lang('Finance.providerCurrencyUnknown'), $unavailable, $unavailable, $unavailable]);
    }

    public function testSupplierDirectoryAndDetailUseTheSamePostedBalancesAsStatements(): void
    {
        $this->db->table('suppliers')->insert(['clinic_id'=>$this->clinic, 'name'=>'Directory balances', 'is_active'=>1]);
        $supplier = (int) $this->db->insertID();
        foreach ([[20, 0, 'pending'], [0, 10, 'pending'], [0, 0, 'cancelled']] as [$discount, $tax, $status]) {
            $this->db->table('finances')->insert([
                'transaction_id'=>'SB0'.bin2hex(random_bytes(6)), 'clinic_id'=>$this->clinic,
                'transaction_type'=>'expense', 'supplier_id'=>$supplier, 'service_type'=>'other',
                'amount'=>100, 'amount_original'=>100, 'discount_amount'=>$discount, 'tax_amount'=>$tax,
                'total_amount'=>100-$discount+$tax, 'currency'=>'ILS', 'exchange_rate'=>1,
                'payment_method'=>'cash', 'payment_status'=>$status, 'amount_paid'=>0,
                'transaction_date'=>'2026-10-25', 'created_at'=>'2026-10-25 10:00:00',
                'updated_at'=>'2026-10-25 10:00:00', 'created_by'=>$this->actor,
            ]);
        }
        $model = new \App\Models\SupplierModel($this->db);
        $inventory = $model->getDirectoryDataByClinic($this->clinic, 'Directory balances')[0];
        self::assertSame(['id', 'name', 'whatsapp', 'phone', 'email', 'is_active', 'created_at', 'item_count'],
            array_keys($inventory));
        self::assertArrayNotHasKey('open_balance', $inventory);
        self::assertArrayNotHasKey('bill_count', $inventory);
        $directory = $model->getDirectoryDataByClinic($this->clinic, 'Directory balances', true)[0];
        self::assertSame(190.0, (float) $directory['open_balance']);
        self::assertSame(2, (int) $directory['bill_count']);
        $bills = $model->billsForClinic($this->clinic, $supplier);
        self::assertSame([0.0,110.0,80.0], array_map('floatval', array_column($bills, 'open_balance')));
        self::assertSame([], $model->billsForClinic($this->otherClinic, $supplier));
        $statement = (new \App\Services\FinanceStatementReadService($this->db))->statement(
            $this->clinic, 'supplier', $supplier, '2026-10-01', '2026-10-31', 'ILS'
        );
        self::assertSame(190.0, $statement['totals']['ILS']['closing']);
        $permission = $this->db->table('permissions')->where(['module'=>'inventory','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->login();
        $legacy = $bills[1]['id'];
        $open = $bills[2]['id'];
        $this->db->table('finances')->where('id',$legacy)->update([
            'payment_status'=>'partial','amount_paid'=>40,'balance_due'=>70,'paid_date'=>'2026-10-26',
        ]);
        $this->db->table('finances')->where('id',$open)->update(['balance_due'=>0]);
        $check = function (bool $eligible) use ($legacy,$open,$supplier) {
            $ledger = $this->get('/finance/getFinancesData');
            $ledger->assertOK();
            $rows = json_decode($ledger->getJSON(),true,512,JSON_THROW_ON_ERROR)['data'];
            $actions = array_column($rows,'can_record_payment','id');
            self::assertSame($eligible,$actions[$legacy]);
            self::assertTrue($actions[$open]);
            $page = $this->get('/inventory/suppliers/'.$supplier);
            $page->assertOK();
            foreach (['data-supplier-pay','data-supplier-paid'] as $action) {
                self::assertSame($eligible,str_contains($page->getBody(),$action.'="'.$legacy.'"'));
                self::assertStringContainsString($action.'="'.$open.'"',$page->getBody());
            }
            foreach (['2026-10-31','9999-12-31'] as $end) {
                $statement = (new \App\Services\FinanceStatementReadService($this->db))->statement(
                    $this->clinic,'supplier',$supplier,'2026-10-01',$end,'ILS',true
                );
                self::assertSame(150.0,$statement['totals']['ILS']['closing']);
                self::assertSame($eligible,isset($statement['current_settlements'][$legacy]));
                self::assertArrayHasKey($open,$statement['current_settlements']);
            }
        };
        $check(false);
        $this->db->table('finances')->where('id',$open)->update(['payment_status'=>'cancelled']);
        $page = $this->get('/inventory/suppliers/'.$supplier);
        $page->assertOK();
        self::assertStringNotContainsString('id="supplierPaymentModal"',$page->getBody());
        $this->db->table('finances')->where('id',$open)->update(['payment_status'=>'pending']);
        $this->db->table('finances')->where('id',$legacy)->update(['payment_status'=>'paid','amount_paid'=>110,'balance_due'=>0]);
        $this->db->table('finance_payments')->insert(['clinic_id'=>$this->clinic,'finance_id'=>$legacy,
            'amount'=>40,'type'=>'payment','payment_method'=>'cash','payment_date'=>'2026-10-26',
            'created_at'=>'2026-10-26 09:00:00','created_by'=>$this->actor]);
        $check(true);

        // The three bills now have distinct statuses. Only a real search needs a second count.
        foreach ([['', 3, 1], ['   ', 3, 1], [' 0 ', 3, 2], [' pending ', 1, 2], ['no-such-bill', 0, 2]] as [$term, $matches, $expectedCounts]) {
            $counts = 0;
            $listener = static function ($query) use (&$counts): void {
                if (preg_match('/^SELECT COUNT\(\*\).*?\bFROM\s+`?finances`?\b/is', $query->getQuery())) {
                    ++$counts;
                }
            };
            \CodeIgniter\Events\Events::on('DBQuery', $listener);
            try {
                $ledger = $this->postFinance('/finance/getFinancesData', ['search' => ['value' => $term]]);
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
            }
            $ledger->assertOK();
            $page = json_decode($ledger->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(3, $page['recordsTotal']);
            self::assertSame($matches, $page['recordsFiltered']);
            self::assertCount($matches, $page['data']);
            self::assertSame($expectedCounts, $counts, $term);
        }
    }

    public function testStatementPickerBrowsesAndFindsFullNamesBeyondTheFirstHundred(): void
    {
        $rows = [];
        for ($i = 0; $i < 102; $i++) {
            $rows[] = ['clinic_id' => $this->clinic, 'patient_id' => 'QA' . $this->clinic . '-' . $i,
                'first_name' => 'Browse', 'last_name' => "Patient $i", 'gender' => 'other', 'created_by' => $this->actor];
        }
        $this->db->table('patients')->insertBatch($rows);
        foreach ([$this->clinic, $this->otherClinic] as $clinic) {
            $this->db->table('patients')->insert(['clinic_id' => $clinic, 'patient_id' => 'QA' . $clinic . '-AR',
                'first_name' => 'ياسمين', 'last_name' => 'القدس', 'gender' => 'other', 'created_by' => $this->actor]);
            if ($clinic === $this->clinic) $expected = (int) $this->db->insertID();
        }
        $lookup = function (array $params): array {
            $result = $this->withSession(session()->get())->get('/finance/statements?lookup=accounts&kind=patient&' . http_build_query($params));
            $result->assertOK();
            return json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        };
        $first = $lookup(['q' => '']);
        self::assertCount(5, $first['results']);
        self::assertTrue($first['pagination']['more']);
        self::assertSame([], array_intersect(array_column($first['results'], 'id'), array_column($lookup(['page' => 2])['results'], 'id')));
        self::assertSame([$expected], array_column($lookup(['q' => 'ياسمين القدس'])['results'], 'id'));
        self::assertSame([$this->patient], array_column($lookup(['q' => 'Synthetic Patient'])['results'], 'id'));
    }

    private function statementBody($result): string
    {
        $response = $result->response();
        if (!$response instanceof \CodeIgniter\HTTP\DownloadResponse) {
            return (string) $result->getBody();
        }
        self::assertStringStartsWith('inline', $response->getHeaderLine('Content-Disposition'));
        self::assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
        ob_start();
        try {
            $response->sendBody();
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function statementCsv(string $query): array
    {
        $db = $this->db;
        $permission = $db->table('permissions')->where(['module'=>'finance', 'action'=>'export'])->get()->getRow('id');
        $grant = ['role_id'=>$this->role, 'permission_id'=>$permission, 'granted'=>1];
        if (!$db->table('role_permissions')->where($grant)->countAllResults()) {
            $db->table('role_permissions')->insert($grant);
        }
        $db->table('plans')->where('id', $this->plan)->update(['features_json'=>'{"exports":{"enabled":true}}']);
        $this->login();
        $download = $this->withSession(session()->get())->get('/finance/statements/export?'.$query);
        $download->assertStatus(200);
        ob_start();
        try {
            $download->response()->sendBody();
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame("\xEF\xBB\xBF", substr($bytes, 0, 3));
        $file = fopen('php://memory', 'w+');
        fwrite($file, substr($bytes, 3));
        rewind($file);
        $csv = [];
        while (($line = fgetcsv($file, escape: '')) !== false) {
            $csv[] = $line;
        }
        fclose($file);
        return $csv;
    }

    private function htmlXPath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return new \DOMXPath($dom);
    }

    private function assertStatementFormats(string $query, array $expected): array
    {
        $csv = $this->statementCsv($query);
        self::assertSame(str_replace(',', '', $expected), $csv[2]);
        $html = [];
        foreach (['', '/print'] as $suffix) {
            $result = $this->withSession(session()->get())->get('/finance/statements'.$suffix.'?'.$query);
            $result->assertStatus(200);
            $html[$suffix] = $this->statementBody($result);
            $xpath = $this->htmlXPath($html[$suffix]);
            $cells = $xpath->query('//table[caption="'.lang('Finance.statementTotals').'"]/tbody/tr/*');
            self::assertSame($expected, array_map(static fn($cell) => trim($cell->textContent), iterator_to_array($cells)), $suffix ?: 'screen');
        }
        return [$html[''], $html['/print'], $csv];
    }

    public function testStatementPagesAndBatchesRetainFullScope(): void
    {
        $db = $this->db;
        $db->table('suppliers')->insert(['clinic_id'=>$this->clinic, 'name'=>'Synthetic Paging Supplier', 'is_active'=>1]);
        $supplier = (int) $db->insertID();
        $documents = $payments = [];
        for ($i = 0; $i < 502; $i++) {
            $documents[] = [
                'transaction_id'=>'=ST'.bin2hex(random_bytes(6)), 'clinic_id'=>$this->clinic,
                'transaction_type'=>'expense', 'supplier_id'=>$supplier, 'amount'=>10, 'total_amount'=>10,
                'amount_original'=>10, 'currency'=>'ILS', 'exchange_rate'=>1, 'payment_method'=>'cash',
                'payment_status'=>'partial', 'amount_paid'=>3, 'balance_due'=>7, 'service_type'=>'other',
                'transaction_date'=>'2026-11-01', 'paid_date'=>'2026-11-02',
                'created_at'=>'2026-11-01 09:00:00', 'created_by'=>$this->actor,
            ];
        }
        // Give the direct transaction and the first receipt the same numeric ID.
        $collision = 1 + max((int) $db->table('finances')->selectMax('id')->get()->getRow('id'),
            (int) $db->table('finance_payments')->selectMax('id')->get()->getRow('id'));
        $db->table('finances')->insert(['id' => $collision] + array_shift($documents));
        $db->table('finances')->insertBatch($documents);
        $ids = array_map('intval', array_column($db->table('finances')->where('clinic_id', $this->clinic)
            ->where('supplier_id', $supplier)->orderBy('id', 'DESC')->get()->getResultArray(), 'id'));
        $direct = array_pop($ids);
        foreach ($ids as $id) {
            $payments[] = [
                'clinic_id'=>$this->clinic, 'finance_id'=>$id, 'type'=>'payment', 'amount'=>3,
                'payment_method'=>'cash', 'currency'=>'ILS', 'amount_original'=>3, 'exchange_rate'=>1,
                'payment_date'=>'2026-11-02', 'created_at'=>'2026-11-02 09:00:00', 'created_by'=>$this->actor,
            ];
        }
        $db->table('finance_payments')->insert(['id' => $collision] + array_shift($payments));
        $db->table('finance_payments')->insertBatch($payments);
        $read = new \App\Services\FinanceStatementReadService($db);
        $args = [$this->clinic, 'supplier', $supplier, '', '9999-12-31', 'ILS'];
        $full = $read->statement(...$args);
        self::assertSame([...$ids, $direct], array_column($full['rows'], 'id'));
        self::assertSame([$direct, ...array_reverse($ids)], array_column($full['events'], 'finance_id'));
        self::assertSame(3514.0, $full['totals']['ILS']['closing']);
        foreach ([[1, 2], [2, 1], [999, 999]] as [$page, $eventPage]) {
            $part = $read->statement(...$args, withSettlements: true, page: $page, eventPage: $eventPage);
            self::assertSame($full['totals'], $part['totals']);
            self::assertSame(array_slice($full['rows'], (min($page, 6) - 1) * 100, 100), $part['rows']);
            self::assertSame(array_slice($full['events'], (min($eventPage, 6) - 1) * 100, 100), $part['events']);
            // The direct partial bill stays in statement history but has no supporting receipt.
            $eligible = array_intersect(array_column($part['rows'], 'id'), $ids);
            self::assertArrayNotHasKey($direct, $part['current_settlements']);
            self::assertEqualsCanonicalizing($eligible, array_keys($part['current_settlements']));
        }
        $mode = $db->resultMode;
        foreach (['rows', 'events'] as $failAt) {
            try {
                $read->statement(...$args, emit: static function ($section) use ($failAt): void {
                    if ($section === $failAt) {
                        throw new \RuntimeException('Synthetic write failure');
                    }
                });
                self::fail('Partial export accepted');
            } catch (\RuntimeException $error) {
                self::assertSame('Synthetic write failure', $error->getMessage());
            }
            self::assertSame(0, $db->transDepth);
            self::assertSame($mode, $db->resultMode);
            self::assertTrue($db->transStatus());
            self::assertSame($full['totals'], $read->statement(...$args, page: 1)['totals']);
        }
        $export = [];
        $summary = $read->statement(...$args, emit: static function ($section, $batch) use (&$export): void {
            $export[$section] = array_merge($export[$section] ?? [], $batch);
        });
        self::assertSame($full['totals'], $summary['totals']);
        self::assertSame($full['rows'], $export['rows']);
        self::assertSame($full['events'], $export['events']);

        [$screen, $html, $csv] = $this->assertStatementFormats('kind=supplier&account='.$supplier.'&page=2&event_page=3',
            ['ILS', '0.00', '3,514.00', '3,514.00']);
        preg_match_all('~=ST[a-f0-9]{12}(?: / EXP-\d+)?~', $screen, $references);
        self::assertSame([...array_slice(array_column($full['rows'], 'reference'), 100, 100),
            ...array_slice(array_column($full['events'], 'reference'), 200, 100)], $references[0]);
        preg_match_all('~=ST[a-f0-9]{12}(?: / EXP-\d+)?~', $html, $references);
        self::assertSame([...array_column($full['rows'], 'reference'), ...array_column($full['events'], 'reference')], $references[0]);

        self::assertCount(1011, $csv);
        foreach ($full['rows'] as $index => $row) {
            self::assertSame(["'" . $row['reference'], '2026-11-01', 'ILS', '0.00', '7.00', '7.00'], $csv[5 + $index]);
        }
        foreach ($full['events'] as $index => $row) {
            self::assertSame("'" . $row['reference'], $csv[509 + $index][0]);
            self::assertSame(['-3.00', 'ILS'], array_slice($csv[509 + $index], 3, 2));
        }

        // Only the oldest document has USD proof. It falls outside the first page.
        $db->table('activity_logs')->insert(['clinic_id'=>$this->clinic, 'user_id'=>$this->actor,
            'entity_type'=>'finance', 'entity_id'=>$direct, 'action'=>'create', 'created_at'=>'2026-11-01 09:00:00',
            'metadata'=>'{"booked_currency":"USD"}']);
        $mixed = $read->statement(...$args, page: 1);
        self::assertSame(['ILS'], array_unique(array_column($mixed['rows'], 'currency')));
        self::assertSame(3507.0, $mixed['totals']['ILS']['closing']);
        self::assertSame(7.0, $mixed['totals']['USD']['closing']);
    }

    public function testStatementsShareUnpaginatedDatedPositionsAndCurrencyEvidence(): void
    {
        $db = $this->db;
        $db->table('suppliers')->insert(['clinic_id'=>$this->clinic,'name'=>'Synthetic Statement Supplier','is_active'=>1]);
        $supplier = (int) $db->insertID();
        $base = [
            'clinic_id'=>$this->clinic,'transaction_type'=>'expense','supplier_id'=>$supplier,
            'amount'=>300,'total_amount'=>300,'amount_original'=>100,'currency'=>'USD','exchange_rate'=>3,
            'payment_method'=>'cash','payment_status'=>'paid','amount_paid'=>300,'balance_due'=>0,
            'service_type'=>'other','transaction_date'=>'2026-10-25','created_at'=>'2026-10-25 09:00:00','created_by'=>$this->actor,
        ];
        $db->table('finances')->insert(['transaction_id'=>'ST'.bin2hex(random_bytes(6)), 'paid_date'=>'2026-11-09'] + $base);
        $bill = (int) $db->insertID();
        $nullable = $db->query("SHOW COLUMNS FROM finances WHERE Field = 'payment_status'")->getRow('Null');
        self::assertContains($nullable, ['YES', 'NO']);
        $db->table('finances')->insert([
            'transaction_id'=>'ST'.bin2hex(random_bytes(6)), 'transaction_date'=>'2026-12-01',
            'amount'=>50,'total_amount'=>50,'amount_original'=>50,'exchange_rate'=>1,'currency'=>'ILS',
            'payment_status'=>$nullable === 'YES' ? null : 'pending','amount_paid'=>0,'balance_due'=>50,
        ] + $base);
        self::assertSame(50.0, (new \App\Models\FinanceModel($db))->getAccountsPayableAgingSummaryByClinic($this->clinic, '2026-12-01')['total_balance_due']);
        $first = new \App\Services\FinanceStatementReadService($db);
        self::assertSame($supplier, (int) $first->accounts($this->clinic, 'supplier', 'Statement')[0]['id']);
        self::assertSame([], $first->accounts($this->otherClinic, 'supplier', '', $supplier));
        self::assertSame($this->patient, (int) $first->accounts($this->clinic, 'patient', 'Synthetic Patient')[0]['id']);
        $statement = $first->statement($this->clinic, 'supplier', $supplier, '2026-11-01', '2026-11-30', 'ILS');
        self::assertSame(['opening'=>300.0,'movement'=>-300.0,'closing'=>0.0], $statement['totals']['ILS']);
        self::assertSame([$bill], array_column($statement['rows'], 'finance_id'));
        self::assertCount(1, $statement['events']);
        self::assertSame(-300.0, $statement['events'][0]['signed_amount_base']);
        self::assertSame(100.0, $statement['events'][0]['amount_original']);
        self::assertSame('USD', $statement['events'][0]['currency']);
        $history = $first->statement($this->clinic, 'supplier', $supplier, '', '9999-12-31', 'ILS');
        self::assertSame(['opening'=>0.0,'movement'=>50.0,'closing'=>50.0], $history['totals']['ILS']);
        self::assertCount(2, $history['rows']);
        self::assertCount(1, $history['events']);
        foreach (['', '/print'] as $format) {
            $all = $this->withSession(session()->get())->get('/finance/statements'.$format.'?kind=supplier&account='.$supplier);
            $all->assertStatus(200);
            self::assertStringContainsString('300.00', $this->statementBody($all));
            self::assertStringContainsString('50.00', $this->statementBody($all));
        }
        $path = '?kind=supplier&account='.$supplier.'&start_date=2026-11-01&end_date=2026-11-30';
        $screen = $this->withSession(session()->get())->get('/finance/statements'.$path);
        $screen->assertOK();
        self::assertStringContainsString('300.00', (string) $screen->getBody());
        self::assertStringNotContainsString('#record-payment', (string) $screen->getBody(), 'The legacy bill is fully settled now.');
        $open = $this->withSession(session()->get())->get('/finance/statements?kind=supplier&account='.$supplier.'&start_date=2026-12-01&end_date=2026-12-10');
        $open->assertOK();
        self::assertStringContainsString('#record-payment', (string) $open->getBody(), 'An open legacy balance remains payable.');
        $print = $this->withSession(session()->get())->get('/finance/statements/print'.$path);
        $print->assertStatus(200);
        self::assertStringContainsString('-300.00', $this->statementBody($print));
        self::assertStringNotContainsString('Prepare supplier bill', $this->statementBody($print));

        $db->table('activity_logs')->insert([
            'clinic_id'=>$this->clinic,'user_id'=>$this->actor,'entity_type'=>'finance','entity_id'=>$bill,
            'action'=>'update','description'=>'Synthetic legacy bill edited after cutoff','created_at'=>'2026-12-03 09:00:00',
        ]);
        $changed = $first->statement($this->clinic, 'supplier', $supplier, '2026-11-01', '2026-11-30', 'ILS');
        self::assertSame(['opening'=>null,'movement'=>null,'closing'=>null], $changed['totals']['ILS']);
        $unavailable = lang('Finance.historicalBalanceUnavailable');
        $this->assertStatementFormats(ltrim($path, '?'), ['ILS', $unavailable, $unavailable, $unavailable]);
        $deleted = $base;
        $deleted['id'] = 999999;
        $db->table('activity_logs')->insert([
            'clinic_id'=>$this->clinic, 'user_id'=>$this->actor, 'entity_type'=>'finance',
            'entity_id'=>$deleted['id'], 'action'=>'delete', 'created_at'=>'2026-12-05 09:00:00',
            'description'=>'Synthetic deleted bill', 'metadata'=>json_encode(['finance_before'=>$deleted]),
        ]);
        $obligations = new \App\Services\FinanceObligationReadService($db);
        self::assertSame(2, $obligations->missingPayableHistory($this->clinic, '2026-12-01', 'supplier', $supplier));
        self::assertSame(1, $obligations->missingPayableHistory($this->clinic, '2026-12-01', 'supplier', $supplier + 1));
        self::assertNull($obligations->summary($this->clinic, '2026-12-01', false)['total_balance_due']);
    }

    public function testRenewalGraceStatementPrintExportAndWriteDenial(): void
    {
        if (!$this->db->fieldExists('grace_days', 'clinic_subscriptions')) {
            $this->markTestSkipped('Requires subscription grace schema');
        }
        $bill = $this->salary('Synthetic archive', 'partial', '400.00');
        $id = (int)$bill['id'];
        $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinic)
            ->update(['end_at'=>gmdate('Y-m-d H:i:s', time()-86400), 'grace_days'=>0]);
        $query = "kind=salary&account=$id&start_date=2026-11-02&end_date=2026-11-30";
        [$screen] = $this->assertStatementFormats($query, ['ILS','1,000.00','-400.00','600.00']);
        self::assertStringContainsString(lang('UI.subscriptionReadOnly'), $screen);
        $this->withSession(session()->get())->get("/finance/$id/invoice")->assertStatus(200);
        $this->postFinance('/finance/getFinancesData', ['start'=>0, 'length'=>10])->assertStatus(200);
        $this->db->table('plans')->where('id',$this->plan)->update([
            'features_json'=>'{"finance_reports":{"enabled":true},"exports":{"enabled":true}}',
            'limits_json'=>'{"exports":5,"storage_gb":1}',
        ]);
        $this->login();
        $export = $this->submitExport(['rendered_context'=>\App\Libraries\StudioContext::marker(),
            'include_all_events'=>'0','all_history'=>'1','export_request'=>bin2hex(random_bytes(16)),csrf_token()=>csrf_hash()]);
        $file = $this->db->table('file_attachments')->where(['clinic_id'=>$this->clinic, 'purpose'=>'finance_export'])->get()->getRowArray();
        self::assertNotEmpty($file);
        $path = '/file/download/'.$file['id'];
        $export->assertRedirectTo($path);
        $this->withSession(session()->get())->withHeaders([])->get($path)->assertStatus(200);
        try {
            $this->postFinance('/finance/expenses/store', ['expense_category'=>'salaries','amount_original'=>'100',
                'currency'=>'ILS','payment_status'=>'paid','payment_method'=>'cash','transaction_date'=>date('Y-m-d')]);
            self::fail('Expired clinic must not post expenses.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
        }
        self::assertSame([$bill], $this->db->table('finances')->where('clinic_id', $this->clinic)->get()->getResultArray());
        $this->db->table('clinic_subscriptions')->where('clinic_id', $this->clinic)->update(['status'=>'paused']);
        try {
            $this->withSession(session()->get())->get('/finance/statements/export?'.$query);
            self::fail('A paused subscription must never grant archive access.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
        }
    }

    public function testUnlinkedSalaryStatementUsesExactPayeeTextAndTenant(): void
    {
        $bill = $this->salary('Synthetic Payee', 'partial', '400.00');
        $other = $this->salary('synthetic payee', 'pending', '0.00');
        $service = new \App\Services\FinanceStatementReadService($this->db);
        $accounts = $service->accounts($this->clinic, 'salary', 'Synthetic');
        self::assertCount(2, $accounts);
        self::assertSame([], $service->accounts($this->otherClinic, 'salary', '', (int) $bill['id']));
        $statement = $service->statement($this->clinic, 'salary', 'Synthetic Payee', '2026-11-02', '2026-11-30', 'ILS');
        self::assertSame(['opening' => 1000.0, 'movement' => -400.0, 'closing' => 600.0], $statement['totals']['ILS']);
        self::assertSame([(int) $bill['id']], array_column($statement['rows'], 'finance_id'));
        self::assertSame([(int) $bill['id']], array_column($statement['events'], 'finance_id'));
        $raw = array_diff_key($other, ['id' => true]);
        foreach (["Synthetic Payee ", "Synthetic Payée", "Synthetic Paye\u{0301}e"] as $index => $legacyName) {
            $this->db->table('finances')->insert([
                'transaction_id' => 'L' . bin2hex(random_bytes(7)),
                'counterparty_name' => $legacyName, 'amount' => 75 + $index, 'total_amount' => 75 + $index,
                'amount_original' => 75 + $index, 'balance_due' => 75 + $index,
            ] + $raw);
            $legacy = $service->statement($this->clinic, 'salary', $legacyName, '2026-11-01', '2026-11-30', 'ILS');
            self::assertSame(75.0 + $index, $legacy['totals']['ILS']['closing']);
        }
        self::assertCount(5, $service->accounts($this->clinic, 'salary', 'Synthetic', asOf: '2026-11-30'));
        $path = '?kind=salary&account=' . $bill['id'] . '&start_date=2026-11-02&end_date=2026-11-30';
        foreach (['/finance/statements', '/finance/statements/print'] as $route) {
            $response = $this->withSession(session()->get())->get($route . $path);
            $response->assertStatus(200);
            self::assertStringContainsString(lang('Finance.statementSalaryHistory'), $this->statementBody($response));
            self::assertStringNotContainsString('/finance/' . $other['id'] . '?', $this->statementBody($response));
        }
    }

    public function testInternalNoteLeavesReceivableAndUnrelatedProviderBalancesIntact(): void
    {
        $db = $this->db;
        $insertInvoice = function (string $suffix): int {
            $this->db->table('finances')->insert([
                'clinic_id' => $this->clinic, 'patient_id' => $this->patient,
                'transaction_id' => 'NT' . bin2hex(random_bytes(5)) . $suffix, 'transaction_type' => 'invoice',
                'transaction_date' => '2026-11-03', 'created_at' => '2026-11-03 10:00:00',
                'amount' => 100, 'amount_original' => 100, 'exchange_rate' => 1, 'currency' => 'ILS',
                'total_amount' => 100, 'amount_paid' => 0, 'balance_due' => 100, 'payment_status' => 'pending',
            ]);
            return (int) $this->db->insertID();
        };
        $invoice = $insertInvoice('A');
        $other = $insertInvoice('B');
        foreach ([[$invoice, 30, $this->providers[0]], [$other, 45, $this->providers[1]]] as [$id, $share, $provider]) {
            $db->table('provider_payouts')->insert([
                'clinic_id' => $this->clinic, 'finance_id' => $id, 'patient_id' => $this->patient,
                'provider_user_id' => $provider, 'currency' => 'ILS', 'created_at' => '2026-11-03 10:00:00',
                'updated_at' => '2026-11-03 10:00:00', 'split_mode' => 'fixed', 'split_value' => $share,
                'gross_amount' => 100, 'provider_share_amount' => $share, 'clinic_share_amount' => 100 - $share,
                'provider_paid_amount' => 0, 'provider_balance_due' => $share, 'status' => 'unpaid',
            ]);
        }
        (new \App\Services\FinanceApiMutationService($db))->updateFinance(
            $this->clinic, $invoice, ['internal_note' => 'Synthetic note entered after the report period'], $this->actor, true
        );
        $reader = new \App\Services\FinanceStatementReadService($db);
        foreach ([['patient', $this->patient, 200.0], ['provider', $this->providers[0], 30.0],
            ['provider', $this->providers[1], 45.0]] as [$kind, $account, $expected]) {
            $result = $reader->statement($this->clinic, $kind, $account, '2026-11-01', '2026-11-30', 'ILS');
            self::assertSame($expected, $result['totals']['ILS']['closing']);
        }
    }

    public function testHistoricalPaidExpenseWithoutReceiptsSurvivesNotesEdit(): void
    {
        $base = ['counterparty_name' => 'Legacy', 'expense_category' => 'salaries', 'currency' => 'ILS',
            'exchange_rate' => '1', 'amount_original' => '100', 'payment_method' => 'cash',
            'transaction_date' => '2026-11-01'];
        $this->postFinance('/finance/expenses/store', $base)->assertRedirect();
        $find = fn () => $this->db->table('finances')->where('clinic_id', $this->clinic)->get()->getRowArray();
        $id = (int) $find()['id'];
        $legacy = ['amount_paid' => '40.00', 'balance_due' => '60.00', 'payment_status' => 'partial', 'paid_date' => '2026-11-02'];
        $this->db->table('finances')->where(['clinic_id' => $this->clinic, 'id' => $id])->update($legacy);
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        try {
            $requests->issue($this->clinic, $this->actor, 'payment', [$id]);
            self::fail('Unledgered partial payment must not authorize a settlement.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('unledgered', $error->getMessage());
        }
        $wire = $requests->issue($this->clinic, $this->actor, 'update', [$id]);
        $this->postFinance('/finance/' . $id . '/update', $base + ['notes' => 'Retained']
            + array_intersect_key($wire, array_flip(['request_key', 'settlement_revision'])))->assertRedirect();
        $after = $find();
        self::assertSame('Retained', $after['notes'], (string) session()->getFlashdata('error'));
        foreach ($legacy as $key => $value) {
            self::assertSame($value, $after[$key]);
        }
        self::assertSame(0, $this->db->table('finance_payments')->where('finance_id', $id)->countAllResults());
    }

    public function testPreciseBookedRatesSurviveNotesAndFreshWebAmountsRejectExcessDigits(): void
    {
        $base = ['counterparty_name'=>'Historical FX', 'expense_category'=>'salaries', 'currency'=>'USD',
            'amount_original'=>'100.00', 'exchange_rate'=>'3.46', 'payment_method'=>'cash', 'transaction_date'=>'2026-11-01'];
        $find = fn () => $this->db->table('finances')->where('clinic_id', $this->clinic)->get()->getRowArray();
        foreach ([['exchange_rate'=>'3.456789'], ['amount_original'=>'100.001'], ['discount_amount'=>'1.001'],
            ['amount_paid'=>'1.001', 'payment_status'=>'partial', 'paid_date'=>'2026-11-03']] as $invalid) {
            $this->postFinance('/finance/expenses/store', $invalid + $base)->assertRedirect();
            self::assertNull($find());
        }
        $this->postFinance('/finance/expenses/store', $base)->assertRedirect();
        self::assertSame('346.00', $find()['total_amount']);
        $id = (int) $find()['id'];
        foreach (['3.456789'=>'345.68', '3.123456'=>'312.35', '0.004999'=>'0.50'] as $rate=>$amount) {
            $fields = ['exchange_rate'=>$rate, 'amount'=>$amount, 'total_amount'=>$amount, 'amount_paid'=>$amount,
                'payment_status'=>'paid', 'balance_due'=>'0.00', 'paid_date'=>'2026-11-03', 'due_date'=>'2026-12-01'];
            $this->db->table('finances')->where(['clinic_id'=>$this->clinic, 'id'=>$id])->update($fields);
            $page = $this->withSession(session()->get())->get('/finance/'.$id.'/edit');
            $page->assertOK();
            self::assertStringNotContainsString('value="'.$rate.'"', (string) $page->getBody());
            $wire = (new \App\Services\FinanceSettlementRequestService($this->db))->issue($this->clinic, $this->actor, 'update', [$id]);
            $notes = 'Preserved '.$amount;
            $this->postFinance('/finance/'.$id.'/update', ['exchange_rate'=>'', 'notes'=>$notes] + $base
                + array_intersect_key($wire, array_flip(['request_key', 'settlement_revision'])))->assertRedirect();
            $after = $find();
            self::assertSame($notes, $after['notes'], (string) session()->getFlashdata('error'));
            foreach ($fields as $key=>$value) {
                self::assertSame($value, $after[$key]);
            }
        }
    }

    private function directEditVersions(int $id): array
    {
        $page = $this->withSession(session()->get())->get('/finance/'.$id.'/edit');
        $page->assertOK();
        self::assertSame(1, preg_match('/name="parent_version" value="([a-f0-9]{64})"/', $page->getBody(), $match));
        self::assertDoesNotMatchRegularExpression('/name="(provider_split_version|amount_original|exchange_rate|patient_id)"/', $page->getBody());
        return ['parent_version' => $match[1]];
    }

    // Older clients still send the allocation snapshot. They cannot use it to change posted terms.
    private function legacyPaymentVersions(int $id): array
    {
        $rows = (new \App\Models\ProviderPayoutModel($this->db))->getRowsByFinanceId($this->clinic, $id);
        return $this->directEditVersions($id) + [
            'provider_split_version' => \App\Services\FinanceMutationService::allocationVersion($rows),
        ];
    }

    private function postedPaymentSnapshot(): array
    {
        $snapshot = [];
        foreach (['finances', 'finance_payments', 'provider_payouts', 'provider_payout_payments', 'activity_logs'] as $table) {
            $snapshot[$table] = $this->db->table($table)->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
        }
        return $snapshot;
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testProviderCreateRecoveryRequiresIntentionalPayment(): void
    {
        $post = ['patient_id'=>(string) $this->patient, 'transaction_type'=>'payment', 'source_modal'=>'finance_create',
            'amount_original'=>'100', 'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'service_type'=>'treatment',
            'provider_split_enabled'=>'1', 'provider_type'=>['guest'], 'provider_name_snapshot'=>['First'],
            'provider_split_mode'=>['fixed'], 'provider_split_value'=>['12'], 'provider_mark_paid_now'=>['1'],
            'provider_paid_amount'=>['4'], 'provider_paid_method'=>['card']];
        $this->setting('date_format', 'd/m/Y');
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','provider_payouts','provider_payout_payments','activity_logs']);
        $before = $snapshot();
        foreach ([['provider_paid_amount'=>['']], ['provider_paid_date'=>['']], ['provider_paid_date'=>['2026-02-29']],
            ['provider_paid_date'=>['31/04/2026']], ['provider_paid_date'=>['today']]] as $invalid) {
            $response = $this->postFinance('/finance/store', $invalid + $post);
            self::assertSame($before, $snapshot());
            $retry = $this->creationRejection($response, '/finance/create');
            self::assertSame($invalid, array_intersect_key($retry['providers']['fields'], $invalid));
        }
        foreach ([['provider_paid_date'=>['29/2/2028']], ['provider_paid_date'=>['2028-02-29']], []] as $valid) {
            $this->postFinance('/finance/store', $valid + $post)->assertRedirect();
            $after = $snapshot();
            self::assertCount(count($before[2])+1, $after[2], (string) session('error'));
            self::assertSame($valid ? '2028-02-29' : date('Y-m-d'), end($after[2])['paid_date']);
            self::assertSame(end($after[1])['updated_at'], end($after[2])['created_at']);
            self::assertSame('8.00', end($after[1])['provider_balance_due']);
            $before = $after;
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testProviderCreateRecoveryRejectsInterruptedRows(): void
    {
        $post = ['patient_id'=>(string) $this->patient, 'transaction_type'=>'payment', 'source_modal'=>'finance_create',
            'amount_original'=>'', 'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'service_type'=>'treatment',
            'provider_split_enabled'=>'1', 'provider_type'=>['guest','guest'], 'provider_name_snapshot'=>['First','Second'],
            'provider_split_mode'=>['fixed','fixed'], 'provider_split_value'=>['12','9'], 'provider_mark_paid_now'=>['1','0'],
            'provider_paid_amount'=>['4',''], 'provider_paid_method'=>['card','cash'], 'provider_paid_date'=>['2026-02-01','']];
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','provider_payouts','provider_payout_payments','activity_logs']);
        $before = $snapshot();
        $location = $this->retryLocation($this->postFinance('/finance/store', $post), '/finance/create');
        $page = $this->withSession($_SESSION)->get($location);
        $page->assertOK();
        $dom = new \DOMDocument();
        $dom->loadHTML($page->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new \DOMXPath($dom);
        $token = $xpath->evaluate('string(//input[@name="provider_recovery_pending" and not(ancestor::fieldset[@disabled])]/@value)');
        self::assertNotEmpty($token);
        self::assertCount(1, $xpath->query('//fieldset[@disabled and @data-provider-recovery="2"]'));
        // Simulate expiry of the first redirect's flash keys before the next POST.
        session()->remove(['_ci_old_input', 'finance_create_providers']);
        $state = $_SESSION;
        $partial = ['amount_original'=>'100', 'provider_recovery_pending'=>$token] +
            array_map(static fn ($value) => is_array($value) ? [$value[0]] : $value, $post);
        foreach ([['provider_recovery_pending'=>[$token]], ['provider_recovery_pending'=>''],
            ['source_modal'=>'studio_finance_transaction'], ['transaction_type'=>'refund'], ['patient_id'=>'0'], []] as $change) {
            $security = service('security');
            $hash = $security->getHash();
            $response = $this->withSession($state)->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash, 'X-CSRF-TOKEN'=>$hash])
                ->post('/finance/store', $change + $partial + [config('Security')->tokenName=>$hash]);
            $rejection = $this->creationRejection($response, isset($change['source_modal']) ? '/finance' : '/finance/create');
            self::assertSame($before, $snapshot());
            if ($change) {
                self::assertSame([], $rejection['providers']);
                self::assertNull(session('_ci_old_input'));
                continue;
            }
            self::assertSame(['First','Second'], $rejection['draft']['provider_name_snapshot']);
            self::assertSame(['4',''], $rejection['providers']['fields']['provider_paid_amount']);
            $retry = $this->withSession($_SESSION)->get($this->retryLocation($response, '/finance/create'));
            $retry->assertOK();
            self::assertStringContainsString('data-provider-recovery="2"', $retry->getBody());
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\TestWith(['patientPaymentDrawer', 'payment'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['patientChargeDrawer_reselect', 'invoice'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['finance_create', 'payment'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['finance_create_reselect', 'invoice'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['studio_finance_transaction', 'payment'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['studio_finance_transaction_reselect', 'invoice'])]
    public function testProviderCreateRecoveryIsScopedToPickerAndSession(string $source, string $type): void
    {
        $fields = ['patient_id'=>(string) $this->patient, 'amount_original'=>'', 'provider_split_enabled'=>'1',
            'provider_type'=>['guest'], 'provider_name_snapshot'=>['Private Provider'], 'provider_split_mode'=>['fixed'],
            'provider_split_value'=>['12'], 'provider_split_notes'=>['Private terms'], 'provider_mark_paid_now'=>['1'],
            'provider_paid_amount'=>['4'], 'provider_paid_method'=>['card'], 'provider_paid_date'=>['2026-02-01']];
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','provider_payouts','provider_payout_payments']);
        $before = $snapshot();
        if (str_starts_with($source, 'patient')) {
            $initial = $this->withSession(session()->get())->get("/patient/$this->patient");
            $initial->assertOK();
            self::assertStringNotContainsString('Private terms', $initial->getBody());
        }
        $post = ['source_modal'=>$source, 'transaction_type'=>$type] + $fields;
        $targetPath = str_starts_with($source, 'patient') ? "/patient/$this->patient"
            : (str_starts_with($source, 'studio') ? '/finance' : '/finance/create');
        $response = $this->postFinance('/finance/store', $post);
        $location = $this->retryLocation($response, $targetPath);
        $rejection = $this->creationRejection($response, $targetPath);
        $state = $_SESSION;
        foreach (['user_id','active_clinic_id'] as $key) {
            session()->set($key, $state[$key]+1);
            self::assertSame([], \App\Services\ProviderAllocationInput::restoredCreateDraft(['restore'=>true], $rejection));
            session()->set($key, $state[$key]);
        }
        $other = \App\Services\InvoicePickerState::resolve(str_replace('_reselect','',$source),
            $this->patient+1, $type, [], [], $post);
        self::assertSame([], \App\Services\ProviderAllocationInput::restoredCreateDraft($other, $rejection));
        foreach (['patient'=>"/patient/$this->patient", 'finance_create'=>'/finance/create',
            'studio_finance_transaction'=>'/finance'] as $target=>$url) {
            if ($url === $targetPath) $url = $location;
            $page = $this->withSession($state)->get($url);
            $page->assertOK();
            $dom = new \DOMDocument();
            $dom->loadHTML($page->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
            $xpath = new \DOMXPath($dom);
            $nodes = $xpath->query('//*[@data-context-split-rows or @data-provider-rows]');
            self::assertCount($target === 'patient' ? 2 : 1, $nodes, $url);
            foreach ($nodes as $node) {
                $form = $target === 'patient' ? substr($xpath->evaluate('string(ancestor::form/@id)', $node), 0, -4) : $target;
                $restore = $form === str_replace('_reselect','',$source);
                $rows = json_decode($node->getAttribute('data-context-split-rows') ?: $node->getAttribute('data-provider-rows'), true);
                self::assertSame($restore, (bool) $xpath->evaluate('boolean(.//input[@name="provider_split_enabled"]/@checked)', $node));
                self::assertSame($restore ? 'Private Provider' : '', $rows[0]['provider_name_snapshot']);
                self::assertSame($restore ? 'Private terms' : '', $rows[0]['notes']);
                self::assertSame($restore, $rows[0]['mark_paid_now']);
                self::assertSame($restore ? '4' : '', $rows[0]['provider_paid_amount']);
            }
        }
        self::assertSame($before, $snapshot());
        $reader->close();
    }

    public function testInvoiceNoteRetryStaysOnItsDocumentAcrossLanguageSwitch(): void
    {
        $this->login('en');
        foreach (['First invoice', 'Second invoice'] as $description) {
            $this->postFinance('/finance/store', [
                'patient_id'=>$this->patient, 'transaction_type'=>'invoice', 'amount_original'=>'100',
                'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'service_type'=>'treatment', 'description'=>$description,
            ])->assertRedirect();
        }
        $before = $this->invoiceSnapshot();
        self::assertCount(2, $before['finances']);
        [$first, $second] = array_column($before['finances'], 'id');
        $path = "/finance/$first/edit";
        $return = "patient/{$this->patient}?tab=finances";
        $this->retryPage("/finance/$second/edit");
        $response = $this->postCreationTab("/finance/$first/update", [
            'internal_note'=>'First <note> & review', 'description'=>'Forged text', 'arbitrary'=>'Other input',
            'return_to'=>$return,
        ]);
        $retry = $this->retryLocation($response, $path);
        self::assertSame(['internal_note'=>'First <note> & review'], $this->creationRejection($response, $path)['draft']);
        self::assertArrayNotHasKey('_ci_old_input', session()->getFlashdata());
        session()->set('_ci_old_input', ['post'=>['internal_note'=>'Unrelated note', 'description'=>'Wrong invoice']]);
        $other = $this->retryPage("/finance/$second/edit");
        self::assertStringContainsString('Second invoice', $other);
        self::assertStringNotContainsString('First <note>', $other);
        self::assertStringNotContainsString('Unrelated note', $other);
        self::assertStringNotContainsString('Wrong invoice', $other);
        $page = $this->retryPage($retry);
        foreach (['en', 'ar'] as $locale) {
            self::assertStringContainsString(lang('Finance.invoiceChangeRejected', [], $locale), $page);
            self::assertStringContainsString('First <note> & review</textarea>', $page);
            self::assertStringContainsString('First invoice', $page);
            self::assertStringNotContainsString('Forged text', $page);
            self::assertStringContainsString('name="return_to" value="'.$return.'"', $page);
            self::assertStringContainsString('data-recovered', $page);
            if ($locale === 'en') {
                self::assertSame(1, preg_match('~href="[^"]*/language/switch/ar\?([^"]+)"~', $page, $switch));
                $redirect = $this->withSession()->withHeaders([])->get('language/switch/ar?' . $switch[1]);
                $rotated = $this->retryLocation($redirect, $path);
                self::assertNotSame($retry, $rotated);
                $page = $this->retryPage($rotated);
            }
        }
        self::assertSame($before, $this->invoiceSnapshot());
        $this->postFinance("/finance/$first/update", ['internal_note'=>'Corrected note', 'return_to'=>$return])->assertRedirect();
        $after = $this->invoiceSnapshot();
        self::assertSame($before['finances'], $after['finances']);
        self::assertCount(count($before['activity_logs']) + 1, $after['activity_logs']);
        $audit = end($after['activity_logs']);
        self::assertSame((int) $first, (int) $audit['entity_id']);
        self::assertStringContainsString('Corrected note', $audit['description']);
    }

    public function testDirectPaymentRetrySeparatesTabsAndReturnsToPatient(): void
    {
        $base = ['patient_id'=>(string) $this->patient, 'transaction_type'=>'payment', 'amount_original'=>'100',
            'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'service_type'=>'treatment'];
        $this->postFinance('/finance/store', $base)->assertRedirect();
        $before = $this->postedPaymentSnapshot();
        $id = (int) $before['finances'][0]['id'];
        $edit = "/finance/$id/edit";
        $post = "/finance/$id/update";
        $return = "patient/{$this->patient}?tab=finances";
        $draft = ['amount_original'=>'', 'return_to'=>$return, 'notes'=>'First draft', 'internal_note'=>'Wrong form',
            'arbitrary'=>'Private', 'request_key'=>'Ignored'] + $base + $this->directEditVersions($id);
        $one = $this->postCreationTab($post, $draft);
        $first = $this->retryLocation($one, $edit);
        $fields = $this->creationRejection($one, $edit)['draft'];
        foreach (['arbitrary','internal_note','request_key','return_to','rendered_context',config('Security')->tokenName] as $name) {
            self::assertArrayNotHasKey($name, $fields);
        }
        $second = $this->retryLocation($this->postCreationTab($post, ['notes'=>'Second draft'] + $draft), $edit);
        session()->set('errors', ['notes'=>'Unrelated validation']);
        foreach ([$second=>['Second draft','First draft'], $first=>['First draft','Second draft']] as $url=>[$own,$other]) {
            $html = $this->retryPage($url);
            self::assertStringContainsString($own, $html);
            self::assertStringNotContainsString($other, $html);
            self::assertStringNotContainsString('Unrelated validation', $html);
            self::assertStringContainsString('data-form-cancel href="'.base_url($return).'"', $html);
            self::assertStringNotContainsString('name="amount_original"', $html);
        }
        self::assertSame($before, $this->postedPaymentSnapshot());
    }

    public function testDirectPaymentDraftVersionsSurviveOnlyTheirOwnEdit(): void
    {
        $base = ['patient_id'=>$this->patient, 'transaction_type'=>'payment', 'amount_original'=>'100',
            'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'service_type'=>'treatment'];
        foreach (['First', 'Second'] as $name) {
            $this->postFinance('/finance/store', $base + ['description'=>$name])->assertRedirect();
        }
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','provider_payouts','provider_payout_payments','activity_logs']);
        $initial = $snapshot();
        [$first, $second] = array_column($initial[0], 'id');
        $url = "/finance/$first/update";
        $versions = $this->legacyPaymentVersions((int) $first);
        $invalid = ['amount_original'=>'', 'notes'=>'Private draft', 'provider_split_enabled'=>'1',
            'provider_type'=>[2=>'guest'], 'provider_name_snapshot'=>[2=>'Guest & partner'],
            'provider_split_mode'=>[2=>'fixed'], 'provider_split_value'=>[2=>'15']] + $base + $versions;
        foreach (['parent_version','provider_split_version'] as $field) {
            foreach ([null, [], 'broken', str_repeat('a', 64)] as $bad) {
                $attempt = $invalid;
                if ($bad === null) {
                    unset($attempt[$field]);
                } else {
                    $attempt[$field] = $bad;
                }
                $rejected = $this->postFinance($url, $attempt);
                $location = $this->retryLocation($rejected, "/finance/$first/edit");
                self::assertArrayNotHasKey('_ci_old_input', session()->getFlashdata());
                $page = $this->retryPage($location);
                self::assertStringContainsString(lang('Finance.settlementConflictHelp'), $page);
                self::assertStringNotContainsString('Private draft', $page);
                self::assertSame($initial, $snapshot());
            }
        }
        $location = $this->retryLocation($this->postFinance($url, $invalid), "/finance/$first/edit");
        $state = $_SESSION;
        $state['_ci_old_input'] = ['post'=>['parent_version'=>'wrong', 'notes'=>'Unrelated']];
        $other = $this->withSession($state)->get("/finance/$second/edit");
        self::assertStringNotContainsString('Private draft', (string) $other->getBody());
        self::assertStringNotContainsString('Unrelated', (string) $other->getBody());
        $html = (string) $this->withSession($state)->get($location)->getBody();
        self::assertStringContainsString('Private draft', $html);
        self::assertStringNotContainsString('name="amount_original"', $html);
        self::assertStringNotContainsString('Unrelated', $html);
        self::assertStringNotContainsString('data-provider-rows', $html);
        self::assertStringNotContainsString('Guest &amp; partner', $html);
        self::assertStringContainsString($versions['parent_version'], $html);
        $delayed = $this->retryLocation($this->postFinance($url, $invalid), "/finance/$first/edit");
        $reader->table('finances')->where('id', $first)->update(['notes'=>'Concurrent note',
            'updated_at'=>$initial[0][0]['updated_at']]);
        $latest = $snapshot();
        $review = $this->retryPage($delayed);
        self::assertStringContainsString(lang('Studio.recordNeedsReview'), $review);
        self::assertStringContainsString('Concurrent note', $review);
        self::assertStringNotContainsString('Private draft', $review);
        self::assertStringNotContainsString('data-recovered', $review);
        self::assertStringNotContainsString($versions['parent_version'], $review);
        $this->postFinance($url, $base + $invalid)->assertRedirect();
        self::assertSame($latest, $snapshot());
        $reader->close();
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    public function testDirectPaymentHistoricalStaffRecovery(string $locale): void
    {
        $staff = $this->providers[0];
        $base = ['patient_id'=>$this->patient, 'transaction_type'=>'payment', 'amount_original'=>'100',
            'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'service_type'=>'treatment',
            'provider_split_enabled'=>'1', 'provider_type'=>['guest','user'], 'provider_name_snapshot'=>['Guest'],
            'provider_user_id'=>[1=>$staff], 'provider_split_mode'=>['fixed','percent'], 'provider_split_value'=>['15','20']];
        $this->postFinance('/finance/store', $base)->assertRedirect();
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','provider_payouts','provider_payout_payments']);
        $initial = $snapshot();
        self::assertCount(2, $initial[1]);
        $id = $initial[0][0]['id'];
        $url = "/finance/$id/update";
        $reader->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$staff])->update(['status'=>'inactive']);
        $edit = $base + ['provider_payout_id'=>array_column($initial[1], 'id')] + $this->legacyPaymentVersions((int) $id);
        $this->postFinance($url, ['provider_split_value'=>['15','21']] + $edit)->assertRedirect();
        self::assertSame($initial, $snapshot());
        $this->changeBaseToUsd();
        $this->login($locale);
        service('language')->setLocale($locale);
        $failure = $this->postFinance($url, ['amount_original'=>'', 'provider_user_id'=>[1=>$this->providers[1]]] + $edit);
        $page = $this->withSession()->get($this->retryLocation($failure, "/finance/$id/edit"));
        self::assertStringNotContainsString('historicalLabel', $page->getBody());
        $failure = $this->postFinance($url, ['amount_original'=>''] + $edit);
        $page = $this->withSession()->get($this->retryLocation($failure, "/finance/$id/edit"));
        self::assertStringNotContainsString('data-provider-rows', $page->getBody());
        self::assertStringNotContainsString('name="provider_split_version"', $page->getBody());
        self::assertSame($initial, $snapshot());
        $this->postFinance($url, ['notes'=>'Parent only'] + $this->directEditVersions((int) $id))->assertRedirect();
        $after = $snapshot();
        self::assertSame('Parent only', $after[0][0]['notes']);
        self::assertSame($initial[1], $after[1]);
        self::assertSame($initial[2], $after[2]);
        $reader->close();
    }

    public function testDirectPaymentMixedPayoutAuthorityAndUnits(): void
    {
        $base = ['patient_id'=>$this->patient, 'transaction_type'=>'payment', 'amount_original'=>'100',
            'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'service_type'=>'treatment'];
        $split = ['provider_split_enabled'=>'1', 'provider_type'=>[1=>'guest',3=>'user'],
            'provider_name_snapshot'=>[1=>'Guest'], 'provider_user_id'=>[3=>$this->providers[0]],
            'provider_split_mode'=>[1=>'fixed',3=>'percent'], 'provider_split_value'=>[1=>'15',3=>'20']];
        $permissions = new \App\Services\PermissionService($this->db);
        $this->db->table('user_roles')->insert(['role_id'=>$permissions->getSuperAdminRoleId(),'user_id'=>$this->actor,
            'assigned_by'=>$this->actor,'assigned_at'=>date('Y-m-d H:i:s'),'is_active'=>1]);
        session()->set(['is_impersonating'=>true,'impersonated_clinic_id'=>$this->clinic,
            'impersonation_visit'=>\App\Libraries\ImpersonationVisit::create($this->actor, $this->clinic)]);
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->whereIn('clinic_id', [$this->clinic, $this->otherClinic])
            ->orderBy('id')->get()->getResultArray(), ['finances','provider_payouts','provider_payout_payments','activity_logs']);
        $this->postFinance('/finance/store', $base + $split)->assertRedirect();
        $initial = $snapshot();
        self::assertCount(2, $initial[1]);
        $id = (int) $initial[0][0]['id'];
        $url = "/finance/$id/update";
        $versions = $this->legacyPaymentVersions($id);
        $ids = array_combine([1,3], array_column($initial[1], 'id'));
        $edit = $base + $split + ['provider_payout_id'=>$ids];
        $pay = ['provider_mark_paid_now'=>[1=>'0',3=>'1'], 'provider_paid_amount'=>[3=>'3.25']];
        $deny = function ($url, $attempt) use ($snapshot) {
            $before = $snapshot();
            $this->postFinance($url, $attempt);
            self::assertSame($before, $snapshot());
        };
        foreach ([[], ['provider_payout_id'=>[1=>$ids[1]]], ['provider_payout_id'=>[0=>$ids[1],3=>$ids[3]]]] as $column) {
            foreach (['100', ''] as $amount) {
                $before = $snapshot();
                $failure = $this->postFinance($url, ['amount_original'=>$amount, 'notes'=>'Malformed draft'] + $column + $base + $split + $versions);
                self::assertArrayNotHasKey('draft', $this->creationRejection($failure, "/finance/$id/edit"));
                self::assertSame($before, $snapshot());
            }
        }
        foreach (['mismatch','expired'] as $reason) {
            session()->set('impersonated_clinic_id', $reason === 'mismatch' ? $this->otherClinic : $this->clinic);
            if ($reason === 'expired') {
                $reader->table('user_roles')->where('user_id',$this->actor)->update(['expires_at'=>'2020-01-01 00:00:00']);
                self::assertTrue($permissions->hasPermission($this->actor,'finance','edit'));
            }
            $deny('/finance/store', $base + $split);
            $deny($url, $edit + $pay + $versions);
            $deny($url, $base + $versions);
        }
        session()->set(['is_impersonating'=>false,'impersonated_clinic_id'=>null]);
        $foreign = $initial[0][0];
        unset($foreign['id']);
        $foreign['clinic_id'] = $this->otherClinic;
        $foreign['transaction_id'] = 'FOREIGN-'.bin2hex(random_bytes(4));
        $reader->table('finances')->insert($foreign);
        $foreignPayout = $initial[1][0];
        unset($foreignPayout['id']);
        $foreignPayout['clinic_id'] = $this->otherClinic;
        $foreignPayout['finance_id'] = $reader->insertID();
        $reader->table('provider_payouts')->insert($foreignPayout);
        $foreignIds = ['provider_payout_id'=>[1=>$reader->insertID(),3=>$ids[3]]];
        foreach ([
            $foreignIds, ['provider_user_id'=>[0=>$this->providers[0]]], ['provider_type'=>[1=>['guest'],3=>'user']],
            ['provider_mark_paid_now'=>[3=>'yes']], ['provider_payout_id'=>[1=>$ids[1],3=>$ids[1]]],
            ['provider_payout_id'=>[1=>$ids[1].'x',3=>$ids[3]]], ['provider_payout_id'=>[1=>$ids[1],3=>'2147483647']],
        ] as $bad) {
            $deny($url, $bad + $edit + $versions);
        }
        $row = fn () => $reader->table('provider_payouts')->where('id', $ids[1]);
        $failure = $this->postFinance($url, ['amount_original'=>'', 'notes'=>'Stale split'] + $edit + $versions);
        $row()->update(['currency'=>'USD','updated_at'=>$initial[1][0]['updated_at']]);
        $retry = $this->retryPage($this->retryLocation($failure, "/finance/$id/edit"));
        self::assertStringNotContainsString('data-provider-rows', $retry);
        self::assertStringNotContainsString($versions['provider_split_version'], $retry);
        $deny($url, $edit + $pay + $versions);
        $deny($url, $edit + $pay + $this->legacyPaymentVersions($id));
        $row()->update(['currency'=>'ILS']);
        $deny($url, $edit + $pay + $this->legacyPaymentVersions($id));
        self::assertSame([], $snapshot()[2]);
        $this->changeBaseToUsd();
        $row()->update(['clinic_share_amount'=>'64.99','created_by'=>$this->providers[0]]);
        $history = $snapshot();
        $this->postFinance($url, ['notes'=>'Parent only'] + $this->directEditVersions($id))->assertRedirect();
        $after = $snapshot();
        self::assertSame('Parent only', $after[0][0]['notes']);
        self::assertSame($history[1], $after[1]);
        self::assertSame($history[2], $after[2]);
        $versions = $this->legacyPaymentVersions($id);
        foreach ([$pay, ['provider_split_notes'=>[1=>'Change']], ['provider_split_value'=>[1=>'16',3=>'20']],
            ['provider_name_snapshot'=>[1=>'Other']], ['provider_split_mode'=>[1=>'percent',3=>'percent']]] as $change) {
            $deny($url, $change + $edit + $versions);
        }
        $reader->close();
    }


    public function testDirectPaymentProviderRoutesKeepCreateAndEditSeparate(): void
    {
        $base = ['patient_id'=>$this->patient, 'transaction_type'=>'payment', 'amount_original'=>'100',
            'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash', 'service_type'=>'treatment'];
        $split = ['provider_split_enabled'=>'1', 'provider_type'=>['guest'], 'provider_name_snapshot'=>['Guest'],
            'provider_split_mode'=>['fixed'], 'provider_split_value'=>['10']];
        $grant = fn ($action) => ['role_id'=>$this->role, 'permission_id'=>$this->db->table('permissions')
            ->where(['module'=>'finance','action'=>$action])->get()->getRow('id')];
        $this->db->table('role_permissions')->where($grant('edit'))->delete();
        $this->postFinance('/finance/store', $base + $split)->assertRedirect();
        $reader = \Config\Database::connect('tests', false);
        $payouts = fn () => $reader->table('provider_payouts')->where('clinic_id', $this->clinic)->get()->getResultArray();
        $rows = $payouts();
        self::assertCount(1, $rows);
        $id = (int) $rows[0]['finance_id'];
        $url = "/finance/$id/update";
        $this->postFinance($url, $base)->assertStatus(403);
        self::assertSame($rows, $payouts());
        $this->db->table('role_permissions')->insert($grant('edit') + ['granted'=>1]);
        $this->db->table('role_permissions')->where($grant('create'))->delete();
        $this->postFinance('/finance/store', $base + $split)->assertStatus(403);
        self::assertSame($rows, $payouts());
        $this->postFinance($url, $base + $this->directEditVersions($id))->assertRedirect();
        self::assertSame($rows, $payouts());
        $this->postFinance($url, $base + $split + $this->legacyPaymentVersions($id))->assertRedirect();
        self::assertSame($rows, $payouts());
        $mixed = ['provider_split_enabled'=>'1', 'provider_type'=>[2=>'guest',5=>'user'],
            'provider_name_snapshot'=>[2=>'Guest'], 'provider_user_id'=>[5=>$this->providers[0]],
            'provider_split_mode'=>[2=>'fixed',5=>'percent'], 'provider_split_value'=>[2=>'10',5=>'20'],
            'provider_payout_id'=>[2=>$rows[0]['id'],5=>'']];
        $this->postFinance($url, $base + $mixed + $this->legacyPaymentVersions($id))->assertRedirect();
        self::assertSame($rows, $payouts());
        $this->postFinance($url, $base + $split + ['provider_payout_id'=>[$rows[0]['id']]]
            + $this->directEditVersions($id))->assertRedirect();
        self::assertSame($rows, $payouts());
        $reader->close();
    }

    public function testDirectPaymentLocksRenderedBookingAndAllocations(): void
    {
        $base = ['patient_id'=>$this->patient, 'transaction_type'=>'payment', 'amount_original'=>'100.00',
            'currency'=>'USD', 'payment_method'=>'cash', 'service_type'=>'treatment', 'transaction_date'=>'2026-11-01'];
        $this->postFinance('/finance/store', $base + ['paid_date'=>'2026-11-02', 'exchange_rate'=>'3.46',
            'provider_split_enabled'=>'1', 'provider_type'=>['guest'], 'provider_name_snapshot'=>['Synthetic guest'],
            'provider_split_mode'=>['fixed'], 'provider_split_value'=>['10']])->assertRedirect();
        $scope = ['clinic_id'=>$this->clinic];
        $find = fn () => $this->db->table('finances')->where($scope)->get()->getRowArray();
        self::assertNotEmpty($find());
        $id = (int) $find()['id'];
        $url = '/finance/'.$id.'/update';
        $rows = fn ($table) => $this->db->table($table)->where($scope)->orderBy('id')->get()->getResultArray();
        $snapshot = fn () => [$find(), $rows('provider_payouts'), $rows('provider_payout_payments'),
            $this->db->table('activity_logs')->where($scope + ['entity_type'=>'finance','entity_id'=>$id,'action'=>'update'])
                ->orderBy('id')->get()->getResultArray()];
        self::assertCount(1, $snapshot()[1]);
        $this->db->table('finances')->where($scope + ['id'=>$id])->update(['exchange_rate'=>'3.459999']);
        $original = $snapshot();
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            $render = $this->withSession(session()->get())->get('/finance/'.$id.'/edit');
            $render->assertOK();
            self::assertStringNotContainsString('name="exchange_rate"', $render->getBody());
            self::assertStringNotContainsString('value="3.459999"', (string) $render->getBody());
        }
        $versions = $this->legacyPaymentVersions($id);
        $input = ['notes'=>'Fresh note'];
        $other = \Config\Database::connect('tests', false);
        $changed = false;
        $intervene = function ($query) use ($other, $id, $scope, &$changed, $original) {
            if (!$changed && !$this->db->transDepth && preg_match('/SELECT .*FROM .?finances.?\s/is', (string) $query)) {
                $changed = true;
                $other->transBegin();
                $other->table('finances')->where($scope + ['id'=>$id])->update([
                    'exchange_rate'=>'3.459998', 'updated_at'=>$original[0]['updated_at'],
                ]);
                $other->transCommit();
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery', $intervene);
        try {
            $this->postFinance($url, $input + $versions)->assertRedirect();
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $intervene);
            $other->close();
        }
        self::assertTrue($changed);
        $original[0]['exchange_rate'] = '3.459998';
        self::assertSame($original, $snapshot());
        $this->postFinance($url, $input + $versions)->assertRedirect();
        self::assertSame($original, $snapshot());
        $this->postFinance($url, $input)->assertRedirect();
        self::assertSame($original, $snapshot());
        $versions = $this->legacyPaymentVersions($id);
        $this->db->table('provider_payouts')->where($scope + ['finance_id'=>$id])->update(['notes'=>'New allocation']);
        $latest = $snapshot();
        $this->postFinance($url, $input + $versions)->assertRedirect();
        self::assertSame($latest, $snapshot());
        $this->postFinance($url, $input + ['parent_version'=>$versions['parent_version']])->assertRedirect();
        $saved = $snapshot();
        self::assertSame('Fresh note', $saved[0]['notes'], (string) session()->getFlashdata('error'));
        self::assertSame('3.459998', $saved[0]['exchange_rate']);
        self::assertSame($latest[1], $saved[1]);
        self::assertCount(1, $saved[3]);
        foreach ([
            ['exchange_rate'=>'3.50'],
            ['provider_split_enabled'=>'1','provider_type'=>['guest'],'provider_name_snapshot'=>['Synthetic guest'],
                'provider_split_mode'=>['fixed'],'provider_split_value'=>['10'],
                'provider_mark_paid_now'=>['1'],'provider_paid_amount'=>['5']],
        ] as $change) {
            $this->postFinance($url, $change + $base + $this->legacyPaymentVersions($id))->assertRedirect();
            self::assertSame($saved, $snapshot());
        }
        $this->changeBaseToUsd();
        $failure = $this->postFinance($url, ['exchange_rate'=>'1.00'] + $base + $this->directEditVersions($id));
        self::assertSame('ReceiptLink.postedEditLocked', $this->creationRejection($failure, "/finance/$id/edit")['message']);
        self::assertSame($saved, $snapshot());
    }

    public function testDirectPaymentEditPreservesHistoricalTaxAndDate(): void
    {
        $base = ['patient_id' => $this->patient, 'transaction_type' => 'payment', 'amount_original' => '17.15',
            'currency' => 'ILS', 'exchange_rate' => '1', 'tax_percentage' => '10', 'payment_method' => 'cash',
            'service_type' => 'treatment', 'transaction_date' => '2026-11-01'];
        $this->postFinance('/finance/store', $base + ['paid_date' => '2026-11-02'])->assertRedirect();
        $find = fn () => $this->db->table('finances')->where('clinic_id', $this->clinic)->get()->getRowArray();
        self::assertSame('18.87', $find()['total_amount']);
        $id = (int) $find()['id'];
        $this->db->table('finances')->where(['clinic_id' => $this->clinic, 'id' => $id])
            ->update(['tax_amount' => '1.71', 'total_amount' => '18.86', 'amount_paid' => '18.86']);
        $this->postFinance('/finance/' . $id . '/update', ['notes' => 'Historical'] + $this->directEditVersions($id))->assertRedirect();
        $after = $find();
        self::assertSame('Historical', $after['notes'], (string) session()->getFlashdata('error'));
        self::assertSame('2026-11-02', $after['paid_date']);
        self::assertSame('2026-11-01', $after['transaction_date']);
        self::assertSame('18.86', $after['total_amount']);
        self::assertSame('1.71', $after['tax_amount']);
        self::assertSame('18.86', $after['amount_paid']);
    }

    public function testSettledExpenseRetainsDueDateThroughNotesAndReplay(): void
    {
        $bill = $this->salary('Retained due date', 'pending', '0.00');
        $id = (int) $bill['id'];
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $wire = fn ($operation) => array_intersect_key($requests->issue($this->clinic, $this->actor, $operation, [$id]),
            array_flip(['request_key','settlement_revision']));
        $terms = ['amount'=>'1000.00', 'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash',
            'liquidity_account'=>'safe_cash', 'payment_date'=>'2026-11-03'] + $wire('payment');
        $payment = $this->postFinance('/finance/'.$id.'/payments', $terms);
        self::assertTrue(json_decode($payment->getJSON(), true)['success'] ?? false);
        $snapshot = function () use ($id) {
            $scope = ['clinic_id'=>$this->clinic];
            return [
                $this->db->table('finances')->where($scope + ['id'=>$id])->get()->getRowArray(),
                $this->db->table('finance_payments')->where($scope + ['finance_id'=>$id])->get()->getResultArray(),
                $this->db->table('activity_logs')->where($scope + ['entity_type'=>'finance','entity_id'=>$id,'action'=>'update'])
                    ->orderBy('id')->get()->getResultArray(),
                $this->db->table('finance_settlement_requests')->where($scope)->orderBy('id')->get()->getResultArray(),
            ];
        };
        $before = $snapshot();
        self::assertSame('paid', $before[0]['payment_status']);
        self::assertNotEmpty($bill['due_date']);
        self::assertSame($bill['due_date'], $before[0]['due_date']);
        self::assertCount(1, $before[1]);
        $url = '/finance/'.$id.'/update';
        $base = ['counterparty_name'=>$bill['counterparty_name'], 'expense_category'=>'salaries',
            'amount_original'=>'1000.00', 'currency'=>'ILS', 'exchange_rate'=>'1', 'notes'=>'Reviewed receipt'];
        $input = $base + $wire('update');
        $this->postFinance($url, $input)->assertRedirect();
        $saved = $snapshot();
        self::assertSame('Reviewed receipt', $saved[0]['notes'], (string) session()->getFlashdata('error'));
        foreach (['due_date','paid_date','payment_status','amount_paid','total_amount','balance_due'] as $key) {
            self::assertSame($before[0][$key], $saved[0][$key]);
        }
        self::assertSame($before[1], $saved[1]);
        self::assertCount(count($before[2])+1, $saved[2]);
        self::assertCount(count($before[3])+1, $saved[3]);
        $this->postFinance($url, $input)->assertRedirect();
        self::assertSame(lang('Finance.settlementReplay'), session()->getFlashdata('success'));
        self::assertSame($saved, $snapshot());
        foreach (['', '2035-01-01'] as $date) {
            $this->postFinance($url, ['due_date'=>$date] + $base + $wire('update'))->assertRedirect();
            self::assertSame($saved, $snapshot());
        }
        $unauthorized = ['notes'=>'Unauthorized'] + $base + $wire('update');
        foreach (['user_id'=>$this->providers[0], 'active_clinic_id'=>$this->otherClinic] as $key=>$value) {
            session()->set($key, $value);
            $denied = $this->postFinance($url, $unauthorized);
            self::assertContains($denied->response()->getStatusCode(), [302, 303, 401, 403, 404, 409]);
            $this->login();
            self::assertSame($saved, $snapshot());
        }
    }

    public function testExpenseEditPreservesBookingAndRequiresExplicitRepresentablePayments(): void
    {
        $base = ['counterparty_name' => 'FX edit', 'expense_category' => 'salaries', 'currency' => 'USD',
            'exchange_rate' => '3.60', 'amount_original' => '100', 'payment_method' => 'cash',
            'transaction_date' => '2026-11-01', 'due_date' => '2030-12-01'];
        $partial = ['payment_status' => 'partial', 'amount_paid' => '0.01', 'paid_date' => '2026-11-03'];
        $find = fn () => $this->db->table('finances')->where(['clinic_id' => $this->clinic, 'counterparty_name' => 'FX edit'])->get()->getRowArray();
        foreach ([$partial, ['amount_original' => '10000000000', 'exchange_rate' => '0.000001'],
            ['amount_original' => '1', 'exchange_rate' => '1000000']] as $invalid) {
            $this->postFinance('/finance/expenses/store', $invalid + $base)->assertRedirect();
            self::assertNull($find());
        }
        $this->postFinance('/finance/expenses/store', $base)->assertRedirect();
        $id = (int) $find()['id'];
        $requests = new \App\Services\FinanceSettlementRequestService($this->db);
        $edit = function (array $fields, bool $success) use ($requests, $base, $id) {
            $wire = $requests->issue($this->clinic, $this->actor, 'update', [$id]);
            $input = $fields + $base + array_intersect_key($wire, array_flip(['request_key', 'settlement_revision']));
            $this->postFinance('/finance/' . $id . '/update', $input)->assertRedirect();
            $claim = $this->db->table('finance_settlement_requests')->where('request_key', $wire['request_key'])->get()->getRowArray();
            if ($success) {
                self::assertNotEmpty($claim['completed_at'], (string) session()->getFlashdata('error'));
            } else {
                self::assertNull($claim);
            }
            return $input;
        };
        $receipts = fn () => $this->db->table('finance_payments')->where('finance_id', $id)->get()->getResultArray();
        $audits = fn () => $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_type' => 'finance',
            'entity_id' => $id, 'action' => 'update'])->orderBy('id')->get()->getResultArray();
        $edit(['notes' => 'Still open'], true);
        $open = $find();
        self::assertSame('pending', $open['payment_status']);
        self::assertSame(0.0, (float) $open['amount_paid']);
        self::assertSame(360.0, (float) $open['balance_due']);
        self::assertNull($open['paid_date']);
        foreach ([$partial, ['payment_status' => 'pending', 'amount_paid' => '25'], ['payment_status' => 'paid'],
            ['payment_status' => 'partial', 'amount_paid' => '40']] as $invalid) {
            $edit($invalid, false);
            self::assertSame($open, $find());
            self::assertSame([], $receipts());
            self::assertCount(1, $audits());
        }
        $retry = $edit(['amount_paid' => '40'] + $partial, true);
        $paid = $find();
        self::assertSame(100.0, (float) $paid['amount_original']);
        self::assertSame(3.6, (float) $paid['exchange_rate']);
        self::assertSame(40.0, (float) $paid['amount_paid']);
        self::assertSame(320.0, (float) $paid['balance_due']);
        self::assertSame('2026-11-01', $paid['transaction_date']);
        self::assertSame('2026-11-03', $paid['paid_date']);
        $proof = $receipts();
        self::assertCount(1, $proof);
        self::assertSame(11.11, (float) $proof[0]['amount_original']);
        self::assertSame('USD', $proof[0]['currency']);
        self::assertSame(40.0, (float) $proof[0]['amount']);
        self::assertSame('2026-11-03', $proof[0]['payment_date']);
        $audit = json_decode($audits()[1]['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame((int) $proof[0]['id'], $audit['receipt_id']);
        self::assertSame('ILS', $audit['booked_currency']);
        $edit(['payment_status' => 'pending', 'amount_paid' => '0'], false);
        $this->changeBaseToUsd();
        $replay = $this->postFinance('/finance/' . $id . '/update', $retry);
        $replay->assertRedirect();
        $replay->assertSessionHas('success', lang('Finance.settlementReplay'));
        $edit(['amount_original' => '110', 'exchange_rate' => '1'], false);
        self::assertSame($paid, $find());
        $edit(['notes' => 'Historical'], true);
        self::assertSame('Historical', $find()['notes']);
        self::assertSame(320.0, (float) $find()['balance_due']);
        self::assertSame($proof, $receipts());
        self::assertCount(3, $audits());
    }

    public function testAuditedBillDateAndPayeeEditPreservesHistoricalCutoff(): void
    {
        $bill = $this->salary('Payee before', 'pending', '0.00');
        $id = (int) $bill['id'];
        $context = $this->withSession(session()->get())->get('/finance/settlement-context?operation=update&targets=' . $id);
        $context->assertOK();
        $wire = json_decode($context->getJSON(), true, flags: JSON_THROW_ON_ERROR)['context'];
        $response = $this->postFinance('/finance/' . $id . '/update', [
            'counterparty_name' => 'Payee after', 'expense_category' => 'salaries', 'currency' => 'ILS',
            'exchange_rate' => '1', 'payment_method' => 'cash', 'payment_status' => 'pending',
            'amount_original' => '800.00', 'transaction_date' => '2026-12-03', 'amount_paid' => '0',
        ] + array_intersect_key($wire, array_flip(['request_key', 'settlement_revision'])));
        $response->assertRedirect();
        $this->assertSame('2026-12-03', $this->db->table('finances')->where('id', $id)->get()->getRow('transaction_date'));
        $entry = $this->db->table('activity_logs')->where(['clinic_id' => $this->clinic, 'entity_id' => $id, 'entity_type' => 'finance', 'action' => 'update'])->get()->getRowArray();
        $audit = json_decode($entry['metadata'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Payee before', $audit['finance_before']['counterparty_name']);
        self::assertSame('Payee after', $audit['finance_after']['counterparty_name']);
        $read = new \App\Services\FinanceStatementReadService($this->db);
        $old = $read->statement($this->clinic, 'salary', 'Payee before', '2026-11-01', '2026-11-30', 'ILS');
        self::assertSame(1000.0, $old['totals']['ILS']['closing']);
        $later = $read->statement($this->clinic, 'salary', 'Payee after', '2026-12-01', '2026-12-31', 'ILS');
        self::assertSame(800.0, $later['totals']['ILS']['closing']);
        self::assertSame('Payee before', $read->accounts($this->clinic, 'salary', '', $id, '2026-11-30')[0]['name']);

        $period = '?kind=salary&start_date=2026-12-01&end_date=2026-12-31';
        $lookup = $this->withSession(session()->get())->get('/finance/statements'.$period.'&lookup=accounts&q=Payee');
        $entries = json_decode($lookup->getJSON(), true, flags: JSON_THROW_ON_ERROR)['results'];
        $legacy = 'salary-2026-11-30-'.$id;
        $key = $entries[1]['id'];
        self::assertMatchesRegularExpression('/^salary-2026-12-31-'.$id.'-[a-f0-9]{64}$/D', $entries[0]['id']);
        self::assertMatchesRegularExpression('/^'.$legacy.'-[a-f0-9]{64}$/D', $key);
        $oldLink = $this->withSession(session()->get())->get('/finance/statements?kind=salary&account='.$legacy);
        self::assertStringContainsString('selected value="'.$key.'"', $oldLink->getBody());
        $numeric = $this->withSession(session()->get())->get('/finance/statements?kind=salary&account='.$id.'&end_date=2026-11-30');
        self::assertStringContainsString('selected value="'.$key.'"', $numeric->getBody());
        self::assertStringNotContainsString('#record-payment', $numeric->getBody());
        $extended = $this->withSession(session()->get())->get('/finance/statements?kind=salary&account='.$key);
        self::assertStringContainsString('Payee before', $extended->getBody());
        self::assertStringNotContainsString('Payee after', $extended->getBody());
        self::assertStringNotContainsString('#record-payment', $extended->getBody());
        $opening = $read->statement($this->clinic, 'salary', 'Payee before', '2026-12-01', '2026-12-31', 'ILS');
        self::assertSame(['opening'=>1000.0, 'movement'=>-1000.0, 'closing'=>0.0], $opening['totals']['ILS']);
        foreach (['', '/print'] as $suffix) {
            $result = $this->withSession(session()->get())->get('/finance/statements'.$suffix.$period.'&account='.$key);
            $result->assertStatus(200);
            self::assertStringContainsString('Payee before', $this->statementBody($result));
            self::assertStringContainsString('-1,000.00', $this->statementBody($result));
            self::assertStringNotContainsString('#record-payment', $this->statementBody($result));
        }
        $csv = $this->statementCsv('kind=salary&start_date=2026-12-01&end_date=2026-12-31&account='.$key);
        self::assertSame(['ILS', '1000.00', '-1000.00', '0.00'], $csv[2]);

        $this->db->table('suppliers')->insert(['clinic_id' => $this->clinic, 'name' => 'Supplier before', 'is_active' => 1]);
        $supplier = (int) $this->db->insertID();
        $this->postFinance('/finance/expenses/store', [
            'counterparty_name' => 'Supplier before', 'supplier_id' => (string) $supplier,
            'expense_category' => 'supplies', 'currency' => 'ILS', 'exchange_rate' => '1', 'payment_status' => 'pending',
            'amount_original' => '125.00', 'transaction_date' => '2026-11-20',
        ])->assertRedirect();
        $supplierBill = (int) $this->db->table('finances')->where(['clinic_id' => $this->clinic, 'supplier_id' => $supplier])->get()->getRow('id');
        $wire = json_decode($this->withSession(session()->get())->get('/finance/settlement-context?operation=update&targets=' . $supplierBill)
            ->getJSON(), true, flags: JSON_THROW_ON_ERROR)['context'];
        $this->postFinance('/finance/' . $supplierBill . '/update', [
            'counterparty_name' => 'Salary after supplier', 'expense_category' => 'salaries', 'currency' => 'ILS',
            'exchange_rate' => '1', 'payment_method' => 'cash', 'payment_status' => 'pending',
            'amount_original' => '125.00', 'transaction_date' => '2026-12-03', 'amount_paid' => '0',
        ] + array_intersect_key($wire, array_flip(['request_key', 'settlement_revision'])))->assertRedirect();
        self::assertSame(125.0, $read->statement($this->clinic, 'supplier', $supplier, '2026-11-01', '2026-11-30', 'ILS')['totals']['ILS']['closing']);
        self::assertSame(125.0, $read->statement($this->clinic, 'salary', 'Salary after supplier', '2026-12-01', '2026-12-31', 'ILS')['totals']['ILS']['closing']);
    }

    private function employeeStatusFields(string $html, int $id): array
    {
        $doc = new \DOMDocument();
        $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($doc);
        $form = "//form[contains(@action,'/finance/employees/$id/status')]";
        self::assertSame(1, $xpath->query("$form//button[@aria-labelledby='employee-action-$id employee-$id']")->length);
        $fields = [];
        foreach ($xpath->query("$form//input[@name]") as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $fields['record_revision']);
        self::assertSame(\App\Libraries\StudioContext::marker(), $fields['rendered_context']);
        unset($fields[config('Security')->tokenName]);
        return $fields;
    }

    public function testEmployeeDirectoryPagesPrivateSearchAndReviewedStatus(): void
    {
        $employees = new \App\Services\FinanceEmployeePayees($this->db);
        if (!$employees->ready()) {
            self::markTestSkipped('This case requires the separately staged employee schema.');
        }
        $ops = config('ClinicOperations');
        $prior = $ops->employeeSalaryPayees;
        $ops->employeeSalaryPayees = true;
        try {
            $name = 'Synthetic سمير';
            $base = ['display_name'=>$name, 'created_by'=>$this->actor, 'created_at'=>'2026-11-01 09:00:00'];
            $rows = [];
            foreach (range(1, 101) as $i) {
                $rows[] = ['clinic_id'=>$this->clinic, 'reference_code'=>sprintf('STAFF%03d', $i)] + $base;
            }
            $this->db->table('clinic_employees')->insertBatch($rows);
            $this->db->table('clinic_employees')->insert(['clinic_id'=>$this->otherClinic, 'reference_code'=>'FOREIGN101'] + $base);
            $foreign = (int) $this->db->insertID();
            $ids = array_map('intval', array_column($employees->directory($this->clinic)->orderBy('employee_id')->get()->getResultArray(), 'employee_id'));
            $id = $ids[100];
            $path = '/finance/employees';
            $search = function (string $term) use ($path): string {
                $result = $this->postCreationTab($path, ['intent'=>'search', 'search'=>$term]);
                $result->assertRedirect();
                $location = $result->getRedirectUrl();
                self::assertSame($path, parse_url($location, PHP_URL_PATH));
                self::assertMatchesRegularExpression('/^search_ref=[a-f0-9]{32}$/D', parse_url($location, PHP_URL_QUERY));
                return $path . '?' . parse_url($location, PHP_URL_QUERY);
            };
            $browse = $this->retryPage($path);
            self::assertSame(100, substr_count($browse, 'name="record_revision"'));
            self::assertStringContainsString('STAFF100', $browse);
            self::assertStringNotContainsString('STAFF101', $browse);
            $filtered = $search('سمير');
            $first = $this->retryPage($filtered);
            self::assertSame(100, substr_count($first, 'name="record_revision"'));
            self::assertStringContainsString($filtered . '&page=2', $first);
            $second = $filtered . '&page=2';
            $html = $this->retryPage($second);
            self::assertSame(1, substr_count($html, 'name="record_revision"'));
            self::assertStringContainsString('STAFF101', $html);
            self::assertStringNotContainsString('FOREIGN101', $html);
            $fields = $this->employeeStatusFields($html, $id);
            self::assertSame('0', $fields['is_active']);
            $return = site_url('finance/employees') . '?' . parse_url($second, PHP_URL_QUERY);
            $filters = array_intersect_key($fields, array_flip(['search_ref', 'page']));
            $invalid = $this->postCreationTab($path, ['display_name'=>''] + $filters);
            $retry = $this->retryPage($this->retryLocation($invalid, $path));
            self::assertSame($filters, array_intersect_key($this->employeeStatusFields($retry, $id), $filters));
            $expired = $this->retryPage($path . '?search_ref=' . str_repeat('0', 32));
            self::assertStringContainsString(lang('Finance.employeeSearchExpired'), $expired);
            self::assertStringNotContainsString('name="record_revision"', $expired);
            $action = "$path/$id/status";
            $this->postCreationTab($action, ['rendered_context'=>'stale'] + $fields)->assertSessionHas('error', lang('Studio.submissionChanged'));
            $this->postCreationTab($action, array_diff_key($fields, ['record_revision'=>1]))->assertSessionHas('error', lang('Finance.employeeChanged'));
            $this->postCreationTab("$path/{$ids[0]}/status", $fields)->assertSessionHas('error', lang('Finance.employeeChanged'));
            self::assertSame(101, $employees->directory($this->clinic, true)->countAllResults());
            $saved = $this->postCreationTab($action, $fields);
            $saved->assertRedirectTo($return);
            $saved->assertSessionHas('success', lang('Finance.employeeSaved'));
            self::assertSame(100, $employees->directory($this->clinic, true)->countAllResults());
            $stale = $this->postCreationTab($action, $fields);
            $stale->assertRedirectTo($return);
            $stale->assertSessionHas('error', lang('Finance.employeeChanged'));
            $single = $this->retryPage($search('STAFF101'));
            self::assertSame(1, substr_count($single, 'name="record_revision"'));
            $reactivate = $this->employeeStatusFields($single, $id);
            self::assertSame('1', $reactivate['is_active']);
            $employees->directory($this->clinic)->where('employee_id', $id)->update(['display_name'=>'Corrected name']);
            $this->postCreationTab($action, $reactivate)->assertSessionHas('error', lang('Finance.employeeChanged'));
            self::assertSame(100, $employees->directory($this->clinic, true)->countAllResults());
            $fresh = $this->employeeStatusFields($this->retryPage($search('STAFF101')), $id);
            $this->postCreationTab($action, $fresh)->assertSessionHas('success', lang('Finance.employeeSaved'));
            self::assertSame(101, $employees->directory($this->clinic, true)->countAllResults());
            $this->postCreationTab($path, ['display_name'=>'Another employee'] + $filters)->assertRedirectTo($return);
            self::assertSame(102, $employees->directory($this->clinic, true)->countAllResults());
            try {
                $this->postCreationTab("$path/$foreign/status", $fields)->assertStatus(404);
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
            self::assertSame(1, $employees->directory($this->otherClinic, true)->countAllResults());
        } finally {
            $ops->employeeSalaryPayees = $prior;
        }
    }

    public function testEmployeeSelectionIsExplicitAndSurvivesDeactivation(): void
    {
        $employees = new \App\Services\FinanceEmployeePayees($this->db);
        if (!$employees->ready()) {
            self::markTestSkipped('This case requires the separately staged employee schema.');
        }
        config('ClinicOperations')->employeeSalaryPayees = true;
        try {
            foreach ([$this->clinic, $this->clinic, $this->otherClinic] as $clinic) {
                self::assertTrue($employees->create($clinic, $this->actor, 'Same synthetic name'));
                $ids[] = (int) $this->db->insertID();
            }
            [$employee, $sameName, $foreign] = $ids;
            $invalidName = str_repeat('Test & ', 23);
            $rejected = $this->postCreationTab('/finance/employees', ['display_name'=>$invalidName, 'notes'=>'Not an employee field']);
            $page = $this->retryPage($this->retryLocation($rejected, '/finance/employees'));
            self::assertStringContainsString('value="'.$invalidName.'"', $page);
            self::assertStringContainsString('aria-describedby="employee-name-error" autofocus', $page);
            self::assertStringNotContainsString('Not an employee field', $page);
            $terms = [
                'employee_id' => (string) $employee, 'employee_request_key' => str_repeat('a', 32),
                'expense_category' => 'salaries', 'currency' => 'ILS', 'exchange_rate' => '1',
                'amount_original' => '100.00', 'payment_status' => 'partial', 'payment_method' => 'cash',
                'amount_paid' => '40.00', 'paid_date' => '2026-11-03', 'transaction_date' => '2026-11-01',
            ];
            $invalid = $this->postCreationTab('/finance/expenses/store', ['amount_original'=>''] + $terms);
            $salary = $this->retryPage($this->retryLocation($invalid, '/finance/expenses/create'));
            self::assertStringContainsString('name="employee_request_key" value="'.$terms['employee_request_key'].'"', $salary);
            self::assertStringContainsString('value="'.$employee.'" selected', $salary);
            $this->postFinance('/finance/expenses/store', $terms)->assertRedirect();
            $this->postFinance('/finance/expenses/store', $terms)->assertRedirect();
            $this->postFinance('/finance/expenses/store', ['employee_id' => (string) $foreign, 'employee_request_key' => str_repeat('b', 32)] + $terms)->assertRedirect();
            $this->postFinance('/finance/expenses/store', ['employee_id' => (string) $sameName, 'employee_request_key' => str_repeat('c', 32), 'amount_original' => '180.00'] + $terms)->assertRedirect();
            $assoc = $this->db->table('finance_employee_payees')->where('clinic_id', $this->clinic)->orderBy('finance_id')->get()->getResultArray();
            self::assertSame([$employee, $sameName], array_map('intval', array_column($assoc, 'employee_id')));
            $status = $this->employeeStatusFields($page, $employee);
            $this->postCreationTab('/finance/employees/' . $employee . '/status', $status)->assertRedirect();
            self::assertSame(0, (int) $employees->directory($this->clinic)->where('employee_id', $employee)->get()->getRow('is_active'));
            $this->postFinance('/finance/expenses/store', ['employee_request_key' => str_repeat('d', 32)] + $terms)->assertRedirect();
            $this->postFinance('/finance/expenses/store', $terms)->assertRedirect();
            self::assertSame(2, $this->db->table('finance_employee_payees')->where('clinic_id', $this->clinic)->countAllResults());
            self::assertSame(2, $this->db->table('finance_payments')->where('clinic_id', $this->clinic)->countAllResults());
            $service = new \App\Services\FinanceStatementReadService($this->db);
            $this->salary('Same synthetic name', 'pending', '0.00');
            $linked = $service->statement($this->clinic, 'employee', $employee, '2026-11-01', '2026-11-30', 'ILS');
            self::assertSame(60.0, $linked['totals']['ILS']['closing']);
            $summary = $employees->salarySummary($this->clinic, $employee);
            self::assertCount(1, $summary);
            self::assertSame('ILS', $summary[0]['currency']);
            self::assertSame(40.0, (float) $summary[0]['paid']);
            self::assertSame(60.0, (float) $summary[0]['outstanding']);
            self::assertSame([40.0], array_column($linked['events'], 'amount_base'));
            self::assertSame(140.0, $service->statement($this->clinic, 'employee', $sameName, '2026-11-01', '2026-11-30', 'ILS')['totals']['ILS']['closing']);
            self::assertSame(1000.0, $service->statement($this->clinic, 'salary', 'Same synthetic name', '2026-11-01', '2026-11-30', 'ILS')['totals']['ILS']['closing']);
            $fx = ['employee_id' => (string) $sameName, 'employee_request_key' => str_repeat('e', 32),
                'currency' => 'USD', 'exchange_rate' => '3.60'] + $terms;
            $this->postFinance('/finance/expenses/store', $fx)->assertRedirect();
            $fxId = $this->db->table('finance_employee_payees')->where(['clinic_id' => $this->clinic,
                'request_key' => $fx['employee_request_key']])->get()->getRow('finance_id');
            self::assertNotEmpty($fxId);
            $this->changeBaseToUsd();
            $this->postFinance('/finance/expenses/store', $fx)->assertRedirectTo(site_url('finance/' . $fxId));
            $this->postFinance('/finance/expenses/store', ['amount_original' => '200'] + $fx)->assertStatus(409);
            self::assertSame(1, $this->db->table('finance_payments')->where('finance_id', $fxId)->countAllResults());
            $path = '?kind=employee&account=' . $employee . '&start_date=2026-11-01&end_date=2026-11-30';
            $this->withSession(session()->get())->get('/finance/statements' . $path)->assertOK();
            $this->withSession(session()->get())->get('/finance/statements/export' . $path)->assertStatus(403);
            $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
            $this->withSession(session()->get())->get('/finance/statements?kind=employee&account=' . $foreign);
        } finally {
            config('ClinicOperations')->employeeSalaryPayees = false;
        }
    }

    public function testSalaryFallbackPagesOnlyWhenHistoricalSearchIsEmpty(): void
    {
        $bill = $this->salary('Later 0', 'pending', '0.00');
        unset($bill['id']);
        for ($i = 1; $i <= 5; ++$i) {
            $this->db->table('finances')->insert(['transaction_id'=>'L'.bin2hex(random_bytes(7)),
                'counterparty_name'=>'Later '.$i, 'transaction_date'=>'2026-12-01'] + $bill);
        }
        $lookup = function (string $end, int $page): array {
            $result = $this->withSession(session()->get())->get('/finance/statements?kind=salary&lookup=accounts&q=Later&end_date='.$end.'&page='.$page);
            return json_decode($result->getJSON(), true, flags: JSON_THROW_ON_ERROR);
        };
        $first = $lookup('2026-10-01', 1);
        $last = $lookup('2026-10-01', 2);
        self::assertTrue($first['pagination']['more']);
        self::assertFalse($last['pagination']['more']);
        self::assertCount(6, array_unique(array_column([...$first['results'], ...$last['results']], 'id')));
        self::assertCount(1, $lookup('2026-11-30', 1)['results']);
        self::assertSame([], $lookup('2026-11-30', 2)['results']);
    }

    public function testStatementHeadingAndEligibilityShareAccountSnapshot(): void
    {
        $bill = $this->salary('Snapshot A', 'pending', '0.00');
        $writer = \Config\Database::connect('tests', false);
        $wrote = false;
        $rename = function ($query) use ($writer, $bill, &$wrote): void {
            if ($wrote || !str_contains((string) $query, 'groups_by_name')) {
                return;
            }
            $wrote = true;
            self::assertTrue($writer->table('finances')->where(['clinic_id'=>$this->clinic, 'id'=>$bill['id']])
                ->update(['counterparty_name'=>'Snapshot B']));
        };
        \CodeIgniter\Events\Events::on('DBQuery', $rename);
        try {
            $read = new \App\Services\FinanceStatementReadService($this->db);
            $args = [$this->clinic, 'salary', (int) $bill['id'], null, '', '9999-12-31', true, 1, 1, '', null];
            $frozen = $read->selectedStatement(...$args);
            self::assertTrue($wrote);
            self::assertSame('Snapshot A', $frozen['account']['name']);
            self::assertSame(1000.0, $frozen['statement']['totals']['ILS']['closing']);
            self::assertSame([(int) $bill['id']], array_keys($frozen['statement']['current_settlements']));
            $key = $frozen['account']['key'];
            self::assertStringNotContainsString('Snapshot', $key);
            $tag = substr($key, -64);
            self::assertSame([], $read->selectedStatement(...[...$args, $tag]));
            self::assertSame('Snapshot B', $read->selectedStatement(...$args)['account']['name']);
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>
                $this->db->table('permissions')->where(['module'=>'finance','action'=>'export'])->get()->getRow('id'), 'granted'=>1]);
            $this->db->table('plans')->where('id', $this->plan)->update(['features_json'=>'{"exports":{"enabled":true}}']);
            $this->login();
            foreach (['', '/print', '/export'] as $suffix) {
                $response = $this->withSession(session()->get())->get('/finance/statements'.$suffix.'?kind=salary&account='.$key.'&start_date=2026-01-01');
                $response->assertRedirectTo('finance/statements?kind=salary');
                self::assertSame(lang('Finance.statementSalaryReselect'), session()->getFlashdata('salary_reselect'));
            }
            $this->withSession(session()->get())->get('/finance/'.$bill['id'].'?salary_group='.$tag)
                ->assertRedirectTo('finance/statements?kind=salary');
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $rename);
            $writer->close();
        }
    }

    public function testStatementUsesOneSnapshotWhileAnotherConnectionPostsCash(): void
    {
        $bill = $this->salary('Snapshot test payee', 'pending', '0.00');
        $writer = \Config\Database::connect('tests', false);
        $wrote = false;
        $callback = function ($query) use ($writer, $bill, &$wrote): void {
            if ($wrote || !str_contains((string) $query, 'positions WHERE')) {
                return;
            }
            $wrote = true;
            self::assertTrue($writer->table('finance_payments')->insert([
                'clinic_id' => $this->clinic, 'finance_id' => $bill['id'], 'type' => 'payment',
                'amount' => '25.00', 'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
                'currency' => 'ILS', 'amount_original' => '25.00', 'exchange_rate' => 1,
                'payment_date' => '2026-11-14', 'created_at' => '2026-12-01 14:00:00', 'created_by' => $this->actor,
            ]));
        };
        \CodeIgniter\Events\Events::on('DBQuery', $callback);
        try {
            $read = new \App\Services\FinanceStatementReadService($this->db);
            $frozen = $read->statement($this->clinic, 'salary', 'Snapshot test payee', '2026-11-01', '2026-11-30', 'ILS');
            self::assertTrue($wrote);
            self::assertSame([], $frozen['events']);
            self::assertSame(1000.0, $frozen['totals']['ILS']['closing']);
            $live = $read->statement($this->clinic, 'salary', 'Snapshot test payee', '2026-11-01', '2026-11-30', 'ILS');
            self::assertSame(975.0, $live['totals']['ILS']['closing']);
            self::assertSame([-25.0], array_column($live['events'], 'signed_amount_base'));
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $callback);
            $writer->close();
        }
    }

    public function testPreferenceChangeDoesNotRelabelRecordedBookingCurrency(): void
    {
        $bill = $this->salary('Currency evidence payee', 'pending', '0.00');
        $read = new \App\Services\FinanceStatementReadService($this->db);
        $change = (new \App\Services\ClinicSchedulingConfigurationService($this->db))->configureSystem(
            $this->clinic, ['timezone' => 'Asia/Hebron', 'currency' => 'USD'], $this->actor
        );
        self::assertTrue($change['success'], json_encode($change));
        $screen = $this->withSession(session()->get())->get('/finance/statements?kind=salary&account='.$bill['id']);
        self::assertStringContainsString(lang('Finance.statementBaseUnits'), $screen->getBody());
        self::assertStringContainsString('>ILS<', $screen->getBody());
        $after = $read->statement($this->clinic, 'salary', 'Currency evidence payee', '2026-11-01', '2026-11-30', 'USD');
        self::assertArrayNotHasKey('USD', $after['totals']);
        self::assertSame(1000.0, $after['totals']['ILS']['closing']);
        self::assertSame((int) $bill['id'], $after['rows'][0]['finance_id']);
        $this->db->table('settings')->where(['clinic_id' => $this->clinic, 'setting_key' => 'currency'])
            ->update(['updated_at' => '2026-12-01 00:00:00']);
        $this->db->table('finance_payments')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $bill['id'], 'type' => 'payment',
            'amount' => 20, 'currency' => null, 'amount_original' => null, 'exchange_rate' => null,
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'payment_date' => '2026-12-02', 'created_at' => '2026-12-02 12:00:00', 'created_by' => $this->actor,
        ]);
        $mixed = $read->statement($this->clinic, 'salary', 'Currency evidence payee', '2026-12-01', '2026-12-31', 'USD');
        // A dated USD sibling contradicts the audited ILS bill. All readers must
        // quarantine this group, including the opening, even across the report cutoff.
        self::assertSame(['UNKNOWN'=>['opening'=>null,'movement'=>null,'closing'=>null]], $mixed['totals']);
        self::assertCount(1,$mixed['events']);
        self::assertSame('UNKNOWN', $mixed['events'][0]['base_currency']);
        self::assertNull($mixed['events'][0]['amount_base']);
        self::assertNull($mixed['events'][0]['amount_original']);
        $priorPeriod = $read->statement($this->clinic, 'salary', 'Currency evidence payee', '2026-11-01', '2026-11-30', 'USD');
        self::assertArrayNotHasKey('USD',$priorPeriod['totals']);
        self::assertNull($priorPeriod['totals']['UNKNOWN']['closing']);
        self::assertSame('UNKNOWN', $mixed['events'][0]['currency']);
        self::assertNull($mixed['events'][0]['exchange_rate']);
    }

    private function grantClinicalEdit(): void
    {
        foreach (['treatments','inventory'] as $module) {
            $permission = $this->db->table('permissions')->where(['module'=>$module,'action'=>'edit'])->get()->getRow('id');
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        }
        $this->login();
    }

    private function legacyTreatment(): int
    {
        $this->db->table('treatments')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->patient,
            'treatment_id'=>'TX'.bin2hex(random_bytes(5)), 'treatment_type'=>'comprehensive_oral_evaluation',
            'treatment_name'=>'Synthetic treatment','status'=>'active','created_by'=>$this->actor]);
        return (int) $this->db->insertID();
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['en', 1366])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar', 390])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar', 1366])]
    #[\PHPUnit\Framework\Attributes\TestWith(['en', 390])]
    public function testLiveProviderRecovery(string $locale, int $width): void
    {
        if (!getenv('DENTA_LIVE')) self::markTestSkipped('Requires provider-live/run.py');
        $this->setting('date_format', 'd/m/Y');
        $this->setting('ui_language', $locale);
        [, $line, $manual] = $this->completedChargeFixture();
        $password = bin2hex(random_bytes(18));
        $this->db->table('users')->where('id',$this->actor)->update(['password'=>password_hash($password,PASSWORD_BCRYPT)]);
        $this->db->table('patients')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->prefix.'C',
            'first_name'=>'Synthetic','last_name'=>'Alternate','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $alternate = $this->db->insertID();
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','provider_payouts','provider_payout_payments',
                'activity_logs','clinical_charge_lines','finance_payments','finance_settlement_requests']);
        require_once dirname(__DIR__).'/regression/provider-live/Bridge.php';
        $steps = ['start',
            'reject','reject','interrupt', 'reject','reject','studioInterrupt',
            'reject','reject','drawerMethod','reject', 'reject','reject','date',
            'reject','paymentOff', 'reject','splitOff', 'reject','reject','studioMethod',
            'reject','reject', 'reject','reject'];
        $before = [];
        try {
            ProviderBridge::run(['node','tests/regression/provider-live/browser.cjs'], ROOTPATH,
                compact('locale','width','password','line','manual','alternate') + [
                    'patient'=>$this->patient,'email'=>$this->email,'csrf'=>config('Security')->tokenName,
                    'csrfCookie'=>config('Security')->cookieName,
                ], $steps, function (string $step) use ($snapshot, &$before, $line, $manual): array {
                $reply = [];
                $after = $snapshot();
                if ($step === 'start') {
                    $before = $after;
                } elseif ($step === 'reject') {
                    self::assertSame($before, $after);
                } else {
                    self::assertCount(count($before[0])+1, $after[0], $step);
                    foreach ([0,1,2,3,6] as $index) {
                        self::assertSame($before[$index],array_slice($after[$index],0,count($before[$index])));
                    }
                    $bill = end($after[0]);
                    $rows = array_slice($after[1], count($before[1]));
                    $reply = ['bill'=>$bill['id'],'ids'=>array_map('strval',array_column($rows,'id'))];
                    $paid = !in_array($step, ['paymentOff','splitOff'], true);
                    self::assertSame('100.00', $bill['total_amount']);
                    self::assertSame((string)$this->patient, (string)$bill['patient_id']);
                    $selected = ['interrupt'=>$line,'studioInterrupt'=>$manual][$step] ?? null;
                    self::assertSame($selected ? 'invoice' : 'payment', $bill['transaction_type']);
                    foreach ($before[4] as $index=>$charge) {
                        if ((int)$charge['id'] === $selected) {
                            self::assertSame([$bill['id'],'invoiced'],[$after[4][$index]['finance_id'],$after[4][$index]['status']]);
                        } else {
                            self::assertSame($charge,$after[4][$index]);
                        }
                    }
                    self::assertCount(count($before[2])+(int)$paid, $after[2]);
                    if ($step === 'splitOff') self::assertSame([], $rows);
                    else {
                        self::assertSame(['First','Second'], array_column($rows,'provider_name_snapshot'));
                        self::assertSame([$bill['id'],$bill['id']], array_column($rows,'finance_id'));
                        self::assertSame(['12.00','9.00'], array_column($rows,'provider_share_amount'));
                        self::assertSame(['12.00',$paid?'3.75':'9.00'], array_column($rows,'provider_balance_due'));
                    }
                    if ($paid) {
                        $payment = end($after[2]);
                        self::assertSame([$rows[1]['id'],'5.25','card','2026-04-30'],
                            [$payment['provider_payout_id'],$payment['amount'],$payment['payment_method'],$payment['paid_date']]);
                    }
                    $logs = array_slice($after[3], count($before[3]));
                    // A direct patient receipt is classified before the creation audit.
                    self::assertSame($selected ? ['create'] : ['receipt_classify', 'create'], array_column($logs, 'action'));
                    if (!$selected) {
                        $purpose = array_shift($logs);
                        $meta = json_decode($purpose['metadata'], true, flags: JSON_THROW_ON_ERROR);
                        self::assertSame(['finance', (int) $bill['id'], $this->actor],
                            [$purpose['entity_type'], (int) $purpose['entity_id'], (int) $purpose['user_id']]);
                        self::assertSame(['creation', 'patient_advance', (int) $bill['id'], (int) $bill['patient_id'], '100.00', 'ILS'],
                            [$meta['origin'], $meta['classification'], $meta['source_finance_id'], $meta['patient_id'],
                                $meta['total_amount'], $meta['booked_currency']]);
                        self::assertSame(\App\Services\ReceiptAllocation::classificationTermsHash($bill), $meta['receipt_terms_hash']);
                    }
                    self::assertSame(['create','finance',(int)$bill['id'],$this->actor,'ILS'],
                        [$logs[0]['action'],$logs[0]['entity_type'],(int)$logs[0]['entity_id'],(int)$logs[0]['user_id'],
                            json_decode($logs[0]['metadata'],true,flags:JSON_THROW_ON_ERROR)['booked_currency']]);
                    self::assertSame($before[5], $after[5]);
                    // A recovered save owns one completed creation request, never a second settlement.
                    self::assertCount(count($before[6]) + 1, $after[6]);
                    $claim = end($after[6]);
                    self::assertSame([$this->clinic, $this->actor, 'finance_create'],
                        [(int) $claim['clinic_id'], (int) $claim['actor_id'], $claim['operation']]);
                    self::assertNotEmpty($claim['completed_at']);
                    self::assertMatchesRegularExpression('/^v1\.finance_create\.[a-f0-9]{64}$/D', $claim['request_key']);
                    self::assertSame(hash('sha256', $claim['result_json']), $claim['terms_hash']);
                    $result = ['finance_id' => (int) $bill['id']];
                    if ($selected) $result['billed_exam'] = (int) $bill['examination_id'];
                    self::assertSame($result, json_decode($claim['result_json'], true, flags: JSON_THROW_ON_ERROR));
                    $before = $after;
                }
                return $reply;
            });
        } finally {
            $reader->close();
        }
    }

    public static function recoveryBrowsers(): iterable
    {
        if (!getenv('DENTA_CHARGE_BROWSER')) {
            yield 'offline bridge unavailable' => ['', 0, ''];
            return;
        }
        foreach (['en', 'ar'] as $locale) {
            foreach ([390, 820, 1366] as $width) {
                foreach (['studioMethod','drawerMethod','interrupt','date','paymentOff','splitOff'] as $scenario) {
                    yield "$locale-$width-$scenario" => [$locale, $width, $scenario];
                }
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('recoveryBrowsers')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testProviderRecoveryBrowser(string $locale, int $width, string $scenario): void
    {
        if (!$width) self::markTestSkipped('Requires the offline DENTA_CHARGE_BROWSER bridge');
        if (getenv('DENTA_CHARGE_BROWSER') === 'local-assets') {
            // Keep absolute asset and form URLs on the offline fixture origin in this isolated process.
            config(\Config\App::class)->baseURL = 'https://127.0.0.1:57591/';
        }
        self::assertFalse(config('FinanceCheckout')->enabled);
        $this->setting('date_format', 'd/m/Y');
        $this->login($locale);
        service('language')->setLocale($locale);
        $clinical = $scenario === 'interrupt';
        $method = str_ends_with($scenario, 'Method');
        $studio = $clinical || $scenario === 'studioMethod';
        if ($clinical) [, $line] = $this->completedChargeFixture();
        $source = $studio ? 'finance_create' : 'patientPaymentDrawer';
        $path = $studio ? '/finance/create' : "/patient/$this->patient";
        $post = ['patient_id'=>(string)$this->patient,'transaction_type'=>$clinical ? 'invoice' : 'payment',
            'rendered_context'=>\App\Libraries\StudioContext::marker(),
            'source_modal'=>$source,'amount_original'=>'','currency'=>'ILS','exchange_rate'=>'1',
            'payment_method'=>'cash','service_type'=>'treatment','provider_split_enabled'=>'1',
            'provider_type'=>['guest','guest'],'provider_name_snapshot'=>['First','Second'],
            'provider_split_mode'=>['fixed','fixed'],'provider_split_value'=>['12','9'],
            'provider_mark_paid_now'=>['0',$method ? '0' : '1'],'provider_paid_amount'=>['','5.25'],
            'provider_paid_method'=>['cash',$method ? 'car' : 'card'],'provider_paid_date'=>['','2026-04-30']];
        $reader = \Config\Database::connect('tests', false);
        $snapshot = fn () => array_map(fn ($table) => $reader->table($table)->where('clinic_id', $this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','provider_payouts','provider_payout_payments',
                'activity_logs','clinical_charge_lines','finance_payments','finance_settlement_requests']);
        $before = $snapshot();
        $send = function (array $data) {
            $hash = service('security')->getHash();
            $response = $this->withSession($_SESSION)->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash,
                'X-CSRF-TOKEN'=>$hash])->post('/finance/store', $data + [config('Security')->tokenName=>$hash]);
            $response->assertRedirect();
            return $response;
        };
        $browser = function (string $step, $response) use ($locale, $width, $path, $post) {
            $url = $this->retryLocation($response, $path);
            service('superglobals')->setGlobalArray('post', []);
            $page = $this->withSession($_SESSION)->withHeaders([])->get($url);
            $page->assertOK();
            $dom = new \DOMDocument();
            $dom->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($dom);
            $selector = '//input[@name="provider_recovery_pending"]';
            self::assertCount(1, $xpath->query($selector), 'Server must retain the complete provider draft');
            self::assertCount(1, $xpath->query('//fieldset[@data-provider-recovery="2" and @disabled]'));
            $action = $xpath->evaluate('string('.$selector.'/ancestor::form/@action)');
            self::assertSame('/finance/store', parse_url($action, PHP_URL_PATH));
            if (getenv('DENTA_CHARGE_BROWSER') === 'local-assets') {
                self::assertSame('https://127.0.0.1:57591/finance/store', $action);
            }
            $data = $this->serializedTreatment($page->getBody(), $locale, "provider:$step:$width:$path", []);
            // Check successful controls before PhaseBFixture can supply an absent marker.
            self::assertSame(\App\Libraries\StudioContext::marker(), $data['rendered_context']);
            self::assertSame($post['patient_id'], $data['patient_id']);
            self::assertSame($post['transaction_type'], $data['transaction_type']);
            self::assertSame($post['source_modal'] . ($step === 'retry' ? '_reselect' : ''), $data['source_modal']);
            return $data;
        };
        $data = $browser($scenario, $send($post));
        self::assertSame($before, $snapshot());
        if ($clinical) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{48}$/D', $data['provider_recovery_pending']);
            self::assertArrayNotHasKey('provider_type', $data);
            self::assertSame([(string)$line], $data['clinical_charge_line_ids']);
            session()->remove(['_ci_old_input','finance_create_providers']);
            $rejected = $send($data);
            self::assertSame($before, $snapshot());
            $data = $browser('retry', $rejected);
            self::assertSame([(string)$line], $data['clinical_charge_line_ids']);
        }
        self::assertArrayNotHasKey('provider_recovery_pending', $data);
        self::assertSame(['First','Second'], $data['provider_name_snapshot']);
        self::assertSame(['12','9'], $data['provider_split_value']);
        self::assertSame(['',''], $data['provider_payout_id']);
        self::assertSame('5.25', $data['provider_paid_amount'][1]);
        self::assertSame('card', $data['provider_paid_method'][1]);
        $paid = !in_array($scenario, ['paymentOff','splitOff'], true);
        self::assertSame(['0',$paid ? '1' : '0'], $data['provider_mark_paid_now']);
        if (!$studio) self::assertSame($paid ? [1=>'2026-04-30'] : [], $data['provider_paid_date'] ?? []);
        if ($method) {
            $invalid = $data;
            $invalid['provider_paid_method'][1] = 'car';
            $this->creationRejection($send($invalid), $path);
            self::assertSame($before, $snapshot());
        }
        $send($data);
        $after = $snapshot();
        self::assertCount(count($before[0])+1, $after[0], (string)session('error'));
        self::assertCount(count($before[1])+($scenario === 'splitOff' ? 0 : 2), $after[1]);
        self::assertCount(count($before[2])+(int)$paid, $after[2]);
        if ($paid) {
            $payment = end($after[2]);
            self::assertSame('card', $payment['payment_method']);
            self::assertSame('5.25', $payment['amount']);
            self::assertSame('2026-04-30', $payment['paid_date']);
            self::assertSame(end($after[1])['id'], $payment['provider_payout_id']);
        }
        if ($clinical) self::assertSame(end($after[0])['id'], array_column($after[4], 'finance_id', 'id')[$line]);
        $reader->close();
    }

    private function creationRejection(\CodeIgniter\Test\TestResponse $response, string $path): array
    {
        $response->assertRedirect();
        $location = $response->response()->getHeaderLine('Location');
        self::assertSame($path, parse_url($location, PHP_URL_PATH));
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $query['retry'] ?? '');
        $retry = session()->getTempdata('form_retry_' . \App\Libraries\StudioContext::marker() . '_' . $query['retry']);
        self::assertIsArray($retry);
        return $retry;
    }

    private function retryLocation(\CodeIgniter\Test\TestResponse $response, string $path): string
    {
        $response->assertRedirect();
        $location = $response->response()->getHeaderLine('Location');
        self::assertSame($path, parse_url($location, PHP_URL_PATH));
        $query = (string) parse_url($location, PHP_URL_QUERY);
        self::assertMatchesRegularExpression('/^retry=[a-f0-9]{32}$/D', $query);
        return "$path?$query";
    }

    private function retryPage(string $location): string
    {
        service('superglobals')->setGlobalArray('post', []);
        $page = $this->withSession()->withHeaders([])->get($location);
        $page->assertOK();
        return html_entity_decode((string) $page->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function serializedTreatment(string $html, string $locale, string $mode, array $fallback): array
    {
        $treatment = !str_starts_with($mode, 'provider:') && !in_array($mode, ['drawer','picker'], true);
        if ($treatment) {
            self::assertSame(1, preg_match('/name="record_revision" value="([a-f0-9]{64})"/', $html, $match));
            $fallback['record_revision'] = $match[1];
        }
        if (!getenv('DENTA_CHARGE_BROWSER')) {
            return $fallback;
        }
        $local = getenv('DENTA_CHARGE_BROWSER') === 'local-assets';
        if ($local) {
            self::assertStringStartsWith('provider:', $mode);
            self::assertNotEmpty(getenv('CHROMIUM'), 'Local provider recovery requires CHROMIUM');
        }
        $process = proc_open(['node', 'tests/regression/InvoicedTreatmentBrowser.cjs', $locale, $mode],
            [['pipe','r'], ['pipe','w'], STDERR], $pipes, ROOTPATH, [
                'HOME'=>getenv('HOME'), 'PATH'=>getenv('PATH'), 'NODE_PATH'=>getenv('NODE_PATH'),
                'TMPDIR'=>sys_get_temp_dir(),
                'DENTA_CHARGE_BROWSER'=>getenv('DENTA_CHARGE_BROWSER'),
                ...($local ? ['CHROMIUM'=>getenv('CHROMIUM')] : []),
            ]);
        fwrite($pipes[0], $html);
        fclose($pipes[0]);
        parse_str(stream_get_contents($pipes[1]), $post);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));
        unset($post[config('Security')->tokenName]);
        if (!$treatment) {
            return $post;
        }
        self::assertSame($fallback['record_revision'], $post['record_revision']);
        self::assertSame("Unrelated description $locale", $post['description']);
        return $post;
    }

    public static function billedStates(): iterable
    {
        foreach ([['completed',true],['invoiced',true],['invoiced',false],['voided',true],['mixed',true]] as [$status,$finance]) {
            foreach ([false,true] as $linked) {
                yield [$status,$finance,$linked];
            }
        }
    }

    private function completedChargeFixture(): array
    {
        [$id,$line,$manual] = $this->chargeFixture('completed', null, false);
        $this->db->table('treatments')->where('id',$id)->update([
            'status'=>'completed', 'completion_date'=>date('Y-m-d H:i:s'), 'end_date'=>date('Y-m-d'),
        ]);
        $this->db->table('clinical_charge_lines')->where('id',$manual)->update(['status'=>'completed']);
        return [$id,$line,$manual];
    }

    private function chargeFixture(string $status, ?int $invoice, bool $linked): array
    {
        $db = $this->db;
        $id = $this->legacyTreatment();
        $db->table('treatments')->where('id',$id)->update(['start_date'=>date('Y-m-d'),'estimated_duration'=>30]);
        $treatment = $db->table('treatments')->where('id',$id)->get()->getRowArray();
        $base = ['clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'treatment_id'=>$id,
            'procedure_name'=>'Synthetic charge','currency'=>'ILS','net_production_amount'=>100,'unit_price'=>100,
            'charge_date'=>date('Y-m-d'),'source_entity_type'=>'treatment','source_entity_id'=>$id];
        $insert = function (array $fields) use ($db,$base): int {
            self::assertTrue($db->table('clinical_charge_lines')->insert($fields + $base));
            return (int) $db->insertID();
        };
        $insert(['status'=>'voided']);
        $line = $insert(['status'=>$status,'finance_id'=>$invoice]);
        $manual = $insert(['source_entity_type'=>'manual','source_entity_id'=>null,'status'=>'accepted']);
        $sibling = $this->legacyTreatment();
        $insert(['treatment_id'=>$sibling,'source_entity_id'=>$sibling,'status'=>'planned']);
        $db->table('patients')->insert(['clinic_id'=>$this->otherClinic,'patient_id'=>$this->prefix.'B',
            'first_name'=>'Synthetic','last_name'=>'Foreign','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $insert(['clinic_id'=>$this->otherClinic,'patient_id'=>$db->insertID(),'treatment_id'=>null,
            'source_entity_type'=>'manual','source_entity_id'=>null,'status'=>'completed']);
        (new \App\Services\TreatmentProcedureIntegrationService($db))->createForTreatment(
            $this->clinic,$treatment,'planned',$this->actor,$linked ? ['id'=>$line] : null);
        return [$id,$line,$manual];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('billedStates')]
    public function testInvoicedTreatmentEditKeepsChargeReadOnly(string $status, bool $finance, bool $linked): void
    {
        $this->grantClinicalEdit();
        $permission = $this->db->table('permissions')->where(['module'=>'treatments','action'=>'view'])->get()->getRow('id');
        $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $probe = \Config\Database::connect('tests',false);
        [$invoice] = $this->siblingPayouts();
        $mixed = $status === 'mixed';
        $history = $mixed || $status === 'voided';
        [$id,$line] = $this->chargeFixture($mixed ? 'accepted' : $status,$finance && !$mixed ? (int) $invoice['id'] : null,$linked);
        if ($mixed) {
            $this->db->table('clinical_charge_lines')->where(['treatment_id'=>$id,'status'=>'voided'])
                ->update(['finance_id'=>$invoice['id']]);
        }
        $service = new \App\Services\ClinicalChargeLineService();
        self::assertSame(false,in_array($line,array_map('intval',array_column($service->getInvoiceableForPatient($this->clinic,$this->patient),'id')),true));
        self::assertSame($status === 'voided' ? 0 : $line, (int) ($service->getActiveForTreatment($this->clinic,$id)['id'] ?? 0));
        self::assertSame(false,$service->prepareInvoiceSelection($this->clinic,$this->patient,[$line])['success']);
        $before = $this->stockEvidence($probe);
        self::assertSame($linked ? $line : 0,(int) $before['clinical_procedures'][0]['clinical_charge_line_id']);
        self::assertNotEmpty($before['clinical_procedure_status_history']);
        foreach (['en','ar'] as $locale) {
            $this->login($locale);
            service('language')->setLocale($locale);
            $show = $this->withSession(session()->get())->get("/treatment/$id");
            $show->assertOK();
            self::assertStringContainsString(lang($history ? 'Treatment.charge_history_locked' : 'Treatment.already_billed',[],$locale),html_entity_decode($show->getBody()));
            self::assertStringNotContainsString(lang('Treatment.create_invoice_from_treatment',[],$locale),html_entity_decode($show->getBody()));
            $result = $this->withSession(session()->get())->get("/treatment/$id/edit");
            $result->assertOK();
            $html = $result->getBody();
            self::assertStringContainsString(lang($history ? 'Treatment.charge_history_locked' : 'Treatment.invoiced_charge',[],$locale),html_entity_decode($html));
            if (!$history) self::assertStringContainsString('Synthetic charge',$html);
            self::assertStringNotContainsString('name="charge_', $html);
            $post = ['description'=>"Unrelated description $locale",'patient_id'=>$this->patient,
                'treatment_type'=>'comprehensive_oral_evaluation','start_date'=>date('Y-m-d'),'estimated_duration'=>30];
            $post = $this->serializedTreatment($html,$locale,$history ? 'history' : 'billed',$post);
            self::assertArrayNotHasKey('charge_enabled',$post);
            foreach ([$post,['charge_enabled'=>'0','description'=>"Disabled $locale"] + $post] as $index=>$fields) {
                if ($index > 0) $fields = $this->reviewedForm("treatment/$id") + $fields;
                $this->postFinance("/treatment/$id/update",$fields)->assertRedirect();
                $saved = $this->stockEvidence($probe);
                self::assertSame($fields['description'],$saved['treatments'][0]['treatment_description'],(string) session()->getFlashdata('error'));
                $expected = $before;
                $expected['treatments'][0] = $saved['treatments'][0];
                // Normal treatment sync refreshes the catalog label and modification metadata.
                self::assertSame($saved['treatments'][0]['treatment_name'],$saved['clinical_procedures'][0]['procedure_name']);
                self::assertSame($this->actor,(int) $saved['clinical_procedures'][0]['updated_by']);
                foreach (['procedure_name','tooth_numbers','updated_by','updated_at'] as $field) {
                    $expected['clinical_procedures'][0][$field] = $saved['clinical_procedures'][0][$field];
                }
                self::assertSame($expected,$saved);
            }
            $forged = ['description'=>'Must roll back','charge_enabled'=>'1','charge_quantity'=>'1',
                'charge_unit_price'=>'20','charge_currency'=>'ILS'] + $post;
            $rejected = $this->postFinance("/treatment/$id/update", $this->reviewedForm("treatment/$id") + $forged);
            self::assertStringContainsString(lang('Treatment.chargeInvoiced'), $this->retryPage($this->retryLocation($rejected, "/treatment/$id/edit")));
            self::assertSame($saved,$this->stockEvidence($probe));
        }
        $probe->close();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testTreatmentChargeHistoryOrdinaryVoid(bool $linked): void
    {
        $this->grantClinicalEdit();
        $probe = \Config\Database::connect('tests',false);
        $this->login();
        [$id] = $this->chargeFixture('voided',null,$linked);
        $before = $this->stockEvidence($probe);
        $post = ['description'=>'Recapture charge','patient_id'=>$this->patient,
            'treatment_type'=>'comprehensive_oral_evaluation','start_date'=>date('Y-m-d'),'estimated_duration'=>30,
            'charge_enabled'=>'1','charge_quantity'=>'1','charge_unit_price'=>'42','charge_currency'=>'ILS'];
        $response = $this->postFinance("/treatment/$id/update", $this->reviewedForm("treatment/$id") + $post);
        $response->assertRedirect();
        $saved = $this->stockEvidence($probe);
        if ($linked) {
            self::assertStringContainsString(lang('Treatment.chargeLinked'), $this->retryPage($this->retryLocation($response, "/treatment/$id/edit")));
            self::assertSame($before,$saved);
        } else {
            $new = array_pop($saved['clinical_charge_lines']);
            self::assertSame($before['clinical_charge_lines'],$saved['clinical_charge_lines']);
            self::assertSame('42.00',$new['net_production_amount']);
            self::assertSame($new['id'],$saved['clinical_procedures'][0]['clinical_charge_line_id']);
        }
        $probe->close();
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['100.00','91.00'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['105.00','96.00'])]
    public function testTreatmentChargePricing(string $gross, string $net): void
    {
        $this->grantClinicalEdit();
        [$id,$line] = $this->chargeFixture('planned',null,true);
        $this->db->table('clinical_charge_lines')->where('id',$line)->update([
            'provider_type'=>'none','quantity'=>2,'unit_price'=>50,'discount_amount'=>5,'adjustment_amount'=>7,'tax_amount'=>3,
            'gross_amount'=>$gross,'net_production_amount'=>$net,'charge_date'=>'2024-02-29',
        ]);
        $probe = \Config\Database::connect('tests',false);
        $before = $this->stockEvidence($probe);
        foreach ([['en','unchanged',50,$gross,$net],['ar','unchanged',50,$gross,$net],
            ['en','price',60,'120.00','111.00'],['ar','floor',1,'2.00','0.00']] as [$locale,$mode,$price,$expectedGross,$expectedNet]) {
            $this->login($locale);
            service('language')->setLocale($locale);
            $html = $this->withSession(session()->get())->get("/treatment/$id/edit")->getBody();
            $post = $this->serializedTreatment($html,$locale,$mode,[
                'description'=>"Unrelated description $locale",'patient_id'=>$this->patient,
                'treatment_type'=>'comprehensive_oral_evaluation','start_date'=>date('Y-m-d'),'estimated_duration'=>30,
                'charge_enabled'=>'1','charge_quantity'=>'2','charge_status'=>'completed','charge_unit_price'=>(string)$price,
                'charge_discount_amount'=>'5','charge_tax_amount'=>'3','charge_currency'=>'ILS','charge_procedure_name'=>'Synthetic charge',
            ]);
            $post = ['charge_adjustment_amount'=>'0','charge_date'=>'2030-01-01','charge_gross_amount'=>'900',
                'charge_net_production_amount'=>'800','charge_notes'=>"Notes $locale $mode"] + $post;
            $this->postFinance("/treatment/$id/update",$post)->assertRedirect();
            $saved = $this->stockEvidence($probe);
            $current = $saved['clinical_charge_lines'][1];
            self::assertSame($post['charge_notes'],$current['notes'],(string) session()->getFlashdata('error'));
            $expected = &$before['clinical_charge_lines'][1];
            $expected['gross_amount'] = $expectedGross;
            $expected['net_production_amount'] = $expectedNet;
            $expected['unit_price'] = $price.'.00';
            foreach (['updated_at','notes','service_date','tooth_numbers'] as $key) {
                $expected[$key] = $current[$key];
            }
            unset($expected);
            $before['treatments'][0] = $saved['treatments'][0];
            foreach (['procedure_name','tooth_numbers','updated_by','updated_at'] as $key) {
                $before['clinical_procedures'][0][$key] = $saved['clinical_procedures'][0][$key];
            }
            self::assertSame($before,$saved);
        }
        $probe->close();
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    public function testWorkspaceChargeEligibilityAndOrdering(string $locale): void
    {
        [$invoice] = $this->siblingPayouts();
        [$id,$linked] = $this->chargeFixture('completed',(int)$invoice['id'],false);
        $today = date('Y-m-d');
        $db = $this->db;
        $base = $db->table('clinical_charge_lines')->where('id',$linked)->get()->getRowArray();
        unset($base['id']);
        $charge = function (string $status, ?int $finance, int $amount, ?int $target = null) use ($base,$db,$today): array {
            $target ??= $this->legacyTreatment();
            $db->table('treatments')->where('id',$target)->update(['start_date'=>$today]);
            self::assertTrue($db->table('clinical_charge_lines')->insert([
                'status'=>$status,'finance_id'=>$finance,'treatment_id'=>$target,'source_entity_id'=>$target,
                'net_production_amount'=>$amount,
            ] + $base));
            return [$target,(int)$db->insertID()];
        };
        $charge('invoiced',null,20);
        $charge('completed',null,0);
        $charge('invoiced',(int)$invoice['id'],40);
        [$mixed,$open] = $charge('accepted',null,30,$id);
        [$other,$second] = $charge('completed',null,10);
        $db->table('treatments')->where('id', $other)->update(['status'=>'completed','end_date'=>$today,'completion_date'=>$today.' 10:00:00']);
        $charge('voided',(int)$invoice['id'],90,$mixed);
        [$reverse] = $charge('planned',null,70);
        $charge('completed',(int)$invoice['id'],60,$reverse);
        $probe = \Config\Database::connect('tests',false);
        $before = $this->stockEvidence($probe);
        $history = new \App\Services\PatientWorkspaceHistoryService($probe,true);
        $billing = $history->summary($this->clinic,$this->patient,$today)['clinical_billing'];
        self::assertSame(1,$billing['open_count']);
        self::assertSame(10.0,$billing['open_amount']);
        self::assertSame(1,$billing['paid_count'] + $billing['unpaid_count']);
        self::assertSame(160.0,$history->sameDay($this->clinic,$this->patient,[$today])[$today]['captured_amount']);
        $keys = $history->keys($this->clinic,$this->patient,100,null,false,false,[],'treatment')['items'];
        $positions = array_flip(array_column($keys,'id'));
        self::assertLessThan($positions[$mixed],$positions[$other]);
        $restricted = new \App\Services\PatientWorkspaceHistoryService($probe,false);
        self::assertSame(0,$restricted->summary($this->clinic,$this->patient,$today)['clinical_billing']['open_count']);
        self::assertArrayNotHasKey('clinical_charge_line_id',$restricted->clinicalRows($this->clinic,$this->patient,$keys)['treatments'][0]);
        $this->login($locale);
        service('language')->setLocale($locale);
        $response = $this->withSession(session()->get())->get('/patient/'.$this->patient);
        $response->assertOK();
        $html = html_entity_decode($response->getBody());
        preg_match_all('/data-patient-charge-line-open data-charge-line-id="(\d+)"/',$html,$matches);
        self::assertCount(1,$matches[1]);
        self::assertNotContains((string)$open,$matches[1]);
        self::assertContains((string)$second,$matches[1]);
        self::assertStringContainsString($invoice['transaction_id'],$html);
        $ready = lang('UI.patientReadyToBill',[],$locale);
        self::assertSame(1,substr_count($html,"<small>$ready</small>"));
        self::assertSame($before,$this->stockEvidence($probe));
        $probe->close();
    }

    public function testStrictClinicalSelectionsBeforeInvoiceFallback(): void
    {
        [, $line] = $this->completedChargeFixture();
        $service = new \App\Services\ClinicalChargeLineService();
        $probe = \Config\Database::connect('tests',false);
        $snapshot = fn() => array_map(fn($table) => $probe->table($table)->where('clinic_id',$this->clinic)
            ->orderBy('id')->get()->getResultArray(), ['finances','finance_payments','finance_checkout_requests','activity_logs','clinical_charge_lines']);
        $before = $snapshot();
        $terms = ['patient_id'=>$this->patient,'transaction_type'=>'invoice','currency'=>'ILS','exchange_rate'=>'1',
            'amount_original'=>'18','service_type'=>'treatment','payment_method'=>'cash','transaction_date'=>date('Y-m-d')];
        foreach ([(string)$line, [], [$line.'junk'], ['0'.$line], ['2147483648'], [$line,'42junk'], [[$line]], ['key'=>$line], [true], [1.5]] as $bad) {
            $this->postFinance('/finance/store',['clinical_charge_line_ids'=>$bad]+$terms)->assertStatus(422);
            if (is_array($bad) && $bad) {
                self::assertFalse($service->prepareInvoiceSelection($this->clinic,$this->patient,$bad)['success']);
            }
            self::assertSame($before,$snapshot());
        }
        self::assertSame([42,2147483647],$service::selectionIds([42,'42','2147483647']));
        self::assertNull($service::selectionIds(['042']));
        self::assertTrue($service->prepareInvoiceSelection($this->clinic,$this->patient,[])['success']);
        $this->withSession(session()->get())->get('/finance/create?clinical_charge_line_ids%5B%5D=42junk')->assertStatus(422);
        $post = ['clinical_charge_line_ids'=>[$line,(string)$line]]+$terms;
        $this->postFinance('/finance/store',$post)->assertRedirect();
        $after = $snapshot();
        self::assertCount(1,$after[0],(string)session()->getFlashdata('error'));
        self::assertSame(100.0,(float)$after[0][0]['total_amount']);
        self::assertSame($after[0][0]['id'],$after[4][1]['finance_id']);
        $this->postFinance('/finance/store',$post)->assertRedirect();
        self::assertSame($after,$snapshot());
        $this->postFinance('/finance/store',$terms)->assertRedirect();
        self::assertCount(2,$snapshot()[0]);
        $probe->close();
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    public function testNativeChargeGroupsAndPickers(string $locale): void
    {
        [$invoice] = $this->siblingPayouts();
        $today = date('Y-m-d');
        $probe = \Config\Database::connect('tests',false);
        $history = new \App\Services\PatientWorkspaceHistoryService($probe,true);
        $ids = [];
        foreach ([['ILS',100],['USD',30],['USD',10],['CAD',7],['',4],['',6],['ILS',25],['USD',-5]] as $i=>[$unit,$amount]) {
            $id = $this->legacyTreatment();
            $this->db->table('treatments')->where('id',$id)->update(['start_date'=>$today,'status'=>'completed','end_date'=>$today,'completion_date'=>$today.' 10:00:00']);
            $this->db->table('clinical_charge_lines')->insert([
                'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'treatment_id'=>$id,
                'procedure_name'=>"Synthetic $i",'currency'=>$unit,'net_production_amount'=>$amount,'unit_price'=>100,
                'charge_date'=>$today,'source_entity_type'=>'treatment','source_entity_id'=>$id,
                'finance_id'=>$i>=6 ? $invoice['id'] : null,'status'=>$i>=6 ? 'invoiced' : 'completed',
            ]);
            $ids[] = (int)$this->db->insertID();
        }
        $before = $this->stockEvidence($probe);
        $this->login($locale);
        service('language')->setLocale($locale);
        $billing = $history->summary($this->clinic,$this->patient,$today)['clinical_billing'];
        self::assertSame(6,$billing['open_count']);
        self::assertSame(2,$billing['paid_count']+$billing['unpaid_count']);
        self::assertNull($billing['open_amount']);
        $day = $history->sameDay($this->clinic,$this->patient,[$today])[$today];
        self::assertSame(8,$day['treatment_count']);
        self::assertSame($id,$day['treatments'][0]['id']);
        self::assertCount(1,$day['treatments']);
        self::assertNull($day['captured_amount']);
        $trail = (new \App\Services\MoneyTrailService($probe))->forChargeLines($this->clinic,$ids)['summary'];
        self::assertNull($trail['captured_charges']);
        self::assertNull($trail['open_charge_amount']);
        $unknown = lang('Finance.providerCurrencyUnknown');
        foreach ([$billing['open_display'],$trail['open_charge_amount_display']] as $display) {
            self::assertEqualsCanonicalizing(['100.00 ILS','40.00 USD','7.00 CAD',"4.00 $unknown","6.00 $unknown"],explode(' · ',$display));
        }
        foreach ([$day['captured_display'],$trail['captured_charges_display']] as $display) {
            self::assertEqualsCanonicalizing(['125.00 ILS','35.00 USD','7.00 CAD',"4.00 $unknown","6.00 $unknown"],explode(' · ',$display));
        }
        foreach (['drawer'=>"/patient/{$this->patient}?tab=treatments",
            'picker'=>"/finance/create?patient_id={$this->patient}&transaction_type=invoice"] as $mode=>$url) {
            $response = $this->withSession(session()->get())->get($url);
            $response->assertOK();
            $html = $response->getBody();
            self::assertStringContainsString('7.00 CAD',$html);
            if ($mode==='drawer') self::assertStringContainsString('40.00 USD',$html);
            if (getenv('DENTA_CHARGE_BROWSER')) {
                $post = $this->serializedTreatment($html,$locale,$mode,[]);
                self::assertSame('USD',$post['currency']);
                self::assertSame([(string)$ids[1],(string)$ids[2]],$post['clinical_charge_line_ids']);
            }
        }
        self::assertSame($before,$this->stockEvidence($probe));
        $probe->close();
    }

    public function testHistoricalChargeCurrencyIsReadOnly(): void
    {
        $this->grantClinicalEdit();
        [$id,$line] = $this->chargeFixture('completed',null,true);
        $probe = \Config\Database::connect('tests',false);
        foreach (['en'=>'CAD','ar'=>''] as $locale=>$unit) {
            $this->login($locale);
            service('language')->setLocale($locale);
            $this->db->table('clinical_charge_lines')->where('id',$line)->update([
                'currency'=>$unit,'adjustment_amount'=>7,'charge_date'=>'2024-02-29','net_production_amount'=>83,
            ]);
            $before = $this->stockEvidence($probe);
            $html = $this->withSession(session()->get())->get("/treatment/$id/edit")->getBody();
            self::assertStringNotContainsString('name="charge_', $html);
            self::assertStringContainsString('83.00', $html);
            $post = $this->serializedTreatment($html,$locale,'billed',[
                'description'=>"Unrelated description $locale",'patient_id'=>$this->patient,
                'treatment_type'=>'comprehensive_oral_evaluation','start_date'=>date('Y-m-d'),'estimated_duration'=>30,
            ]);
            foreach ([$post, ['charge_enabled'=>'0'] + $post,
                ['charge_enabled'=>'1','charge_currency'=>'USD','charge_quantity'=>'1','charge_unit_price'=>'1'] + $post] as $index=>$fields) {
                if ($index > 0) $fields = $this->reviewedForm("treatment/$id") + $fields;
                $this->postFinance("/treatment/$id/update",$fields)->assertRedirect();
                $saved = $this->stockEvidence($probe);
                self::assertSame($post['description'],$probe->table('treatments')->where('id',$id)->get()->getRowArray()['treatment_description']);
                $before['clinical_charge_lines'][1]['service_date'] = $post['start_date'];
                $before['clinical_charge_lines'][1]['updated_at'] = $saved['clinical_charge_lines'][1]['updated_at'];
                self::assertSame($before['clinical_charge_lines'],$saved['clinical_charge_lines']);
            }
        }
        $probe->close();
    }

    public function testSavingCompletedChargeDoesNotAdoptAmendedClinicalFields(): void
    {
        [$id,$line] = $this->chargeFixture('completed',null,true);
        $db = $this->db;
        $db->table('clinical_charge_lines')->where('id',$line)->update(['tooth_numbers'=>'11,12']);
        $db->table('treatments')->where('id',$id)->update([
            'status'=>'completed','treatment_name'=>'Corrected clinical procedure','tooth_number'=>'21',
        ]);
        $record = $db->table('treatments')->where('id',$id)->get()->getRowArray();
        $save = (new \App\Services\ClinicalChargeLineService())->syncTreatmentChargeLine($this->clinic,$record,[
            'charge_enabled'=>'1','charge_quantity'=>'1','charge_unit_price'=>'98.50','charge_currency'=>'ILS',
            'charge_provider_type'=>'none','charge_status'=>'completed','charge_procedure_name'=>'',
        ],$this->actor);
        self::assertTrue($save['success'], $save['message'] ?? '');
        $saved = $db->table('clinical_charge_lines')->where('id',$line)->get()->getRowArray();
        self::assertSame(['Synthetic charge','11,12','98.50'],[$saved['procedure_name'],$saved['tooth_numbers'],$saved['unit_price']]);
    }

    public function testOpenTreatmentChargeEditRepeatAndVoid(): void
    {
        $this->grantClinicalEdit();
        [$id,$line] = $this->chargeFixture('completed',null,true);
        $probe = \Config\Database::connect('tests',false);
        $before = $this->stockEvidence($probe);
        foreach (['en'=>'edit','ar'=>'repeat','en-void'=>'void'] as $language=>$mode) {
            $locale = substr($language,0,2);
            $this->login($locale);
            service('language')->setLocale($locale);
            $html = $this->withSession(session()->get())->get("/treatment/$id/edit")->getBody();
            self::assertStringContainsString('name="charge_enabled"', $html);
            $post = $this->serializedTreatment($html,$locale,$mode,[
                'description'=>"Unrelated description $locale",'patient_id'=>$this->patient,
                'treatment_type'=>'comprehensive_oral_evaluation','start_date'=>date('Y-m-d'),'estimated_duration'=>30,
                'charge_enabled'=>$mode === 'void' ? '0' : '1','charge_quantity'=>'1','charge_status'=>'completed',
                'charge_unit_price'=>'42','charge_currency'=>'ILS','charge_procedure_name'=>'Synthetic charge',
            ]);
            $this->postFinance("/treatment/$id/update",$post)->assertRedirect();
            $saved = $this->stockEvidence($probe);
            self::assertSame($post['description'],$saved['treatments'][0]['treatment_description'],(string) session()->getFlashdata('error'));
            if ($mode === 'repeat' && $this->db->tableExists('clinical_versions')) {
                $this->withSession(session()->get())->get("/treatment/$id?versions=1")->assertStatus(403);
                $this->allowTreatmentActions(['view']);
                $this->login($locale);
                $versions = $this->withSession(session()->get())->get("/treatment/$id?versions=1");
                $versions->assertOK();
                self::assertStringContainsString('Unrelated description en', $versions->response()->getBody());
            }
            $current = $saved['clinical_charge_lines'][1];
            self::assertSame($line,(int) $current['id']);
            self::assertNull($current['finance_id']);
            self::assertSame('42.00',$current['net_production_amount']);
            self::assertSame($mode === 'void' ? 'voided' : 'planned',$current['status']);
            if ($mode !== 'edit') {
                $allowed = array_flip(['updated_at','status','voided_by','voided_at']);
                self::assertSame(array_diff_key($previous,$allowed),array_diff_key($current,$allowed));
            }
            $previous = $current;
            $before['clinical_charge_lines'][1] = $current;
            $before['treatments'][0] = $saved['treatments'][0];
            self::assertSame($line,(int) $saved['clinical_procedures'][0]['clinical_charge_line_id']);
            foreach (['procedure_name','tooth_numbers','updated_by','updated_at'] as $field) {
                $before['clinical_procedures'][0][$field] = $saved['clinical_procedures'][0][$field];
            }
            self::assertSame($before,$saved);
        }
        $probe->close();
    }

    public function testTreatmentChargeIdentityAndReadbackRollback(): void
    {
        $this->grantClinicalEdit();
        [$id,$line] = $this->chargeFixture('completed',null,false);
        $db = $this->db;
        $probe = \Config\Database::connect('tests',false);
        $post = ['description'=>'Must roll back','patient_id'=>$this->patient,
            'treatment_type'=>'comprehensive_oral_evaluation','start_date'=>date('Y-m-d'),'estimated_duration'=>30,
            'charge_quantity'=>'1','charge_unit_price'=>'42','charge_currency'=>'ILS'];
        foreach (['before'=>null,'source_entity_id'=>null,'gross_amount'=>801,'net_production_amount'=>802,
            'charge_date'=>'2024-02-29','adjustment_amount'=>7] as $when=>$fault) {
            $db->table('clinical_charge_lines')->where('id',$line)->update(['source_entity_id'=>$when === 'before' ? null : $id]);
            $before = $this->stockEvidence($probe);
            $review = $this->reviewedForm("treatment/$id");
            foreach (in_array($when,['before','source_entity_id'],true) ? ['0','1'] : ['1'] as $enabled) {
                $hit = false;
                $listener = static function ($query) use (&$hit,$db,$line,$when,$fault) {
                    if ($when !== 'before' && !$hit && preg_match('/^UPDATE .?clinical_charge_lines/i',(string) $query)) {
                        $hit = true;
                        $db->table('clinical_charge_lines')->where('id',$line)->update([$when=>$fault]);
                    }
                };
                \CodeIgniter\Events\Events::on('DBQuery',$listener);
                try {
                    $this->postFinance("/treatment/$id/update",['charge_enabled'=>$enabled] + $review + $post)->assertRedirect();
                } finally {
                    \CodeIgniter\Events\Events::removeListener('DBQuery',$listener);
                }
                self::assertSame($when !== 'before',$hit);
                self::assertSame($before,$this->stockEvidence($probe));
            }
        }
        $probe->close();
    }

    public function testTreatmentChargeClaimBarriers(): void
    {
        $this->grantClinicalEdit();
        [$invoice] = $this->siblingPayouts();
        [$id,$line,$manual] = $this->completedChargeFixture();
        $db = $this->db;
        $probe = \Config\Database::connect('tests',false);
        $billing = \Config\Database::connect('tests',false);
        $service = new \App\Services\ClinicalChargeLineService(new \App\Models\ClinicalChargeLineModel($billing));
        $selection = fn() => $service->prepareInvoiceSelection($this->clinic,$this->patient,[$manual,$line])['rows'];
        $claim = fn($rows) => $service->markInvoiced($this->clinic,[$manual,$line],(int) $invoice['id'],$rows);
        $stale = $selection();
        self::assertCount(2,$stale);
        $before = $this->stockEvidence($probe);
        self::assertNotSame($db->connID,$billing->connID);
        self::assertNotSame($probe->connID,$billing->connID);
        $post = ['description'=>'Changed after preparation','patient_id'=>$this->patient,
            'treatment_type'=>'comprehensive_oral_evaluation','start_date'=>date('Y-m-d'),'estimated_duration'=>30,
            'charge_enabled'=>'1','charge_quantity'=>'1','charge_unit_price'=>'42','charge_currency'=>'ILS'];
        $editor = new \App\Services\ClinicalChargeLineService(new \App\Models\ClinicalChargeLineModel($db));
        $treatment = $db->table('treatments')->where('id',$id)->get()->getRowArray();
        $update = fn() => $editor->syncTreatmentChargeLine($this->clinic, $treatment, $post, $this->actor);

        // Both writers lock the clinic before the charge. Bound the two real session waits.
        $wait = (int)$db->query('SELECT @@innodb_lock_wait_timeout AS n')->getRow('n');
        $billing->query('SET SESSION innodb_lock_wait_timeout = 1');
        $db->query('SET SESSION innodb_lock_wait_timeout = 1');
        self::assertTrue($billing->transBegin());
        try {
            self::assertTrue($claim($stale));
            try {
                $update();
                self::fail('Charge changed under a billing lock');
            } catch (\App\Services\FinanceCreationTransactionException $error) {
                self::assertSame(1205, $error->getCode());
            }
            self::assertSame($before,$this->stockEvidence($probe));
        } finally {
            $db->query("SET SESSION innodb_lock_wait_timeout = $wait");
            $billing->transRollback();
            $db->resetTransStatus();
        }
        self::assertSame($before,$this->stockEvidence($probe));

        // Pause the edit immediately after its charge lock, before the update.
        $blocked = null;
        $listener = static function ($query) use (&$blocked,$billing,$claim,$stale) {
            if ($blocked !== null || !preg_match('/SELECT .* FROM .?clinical_charge_lines.? WHERE .*treatment_id.*ORDER BY id DESC FOR UPDATE NOWAIT/is',(string) $query)) {
                return;
            }
            $blocked = false;
            $billing->transBegin();
            try {
                $claim($stale);
            } catch (\App\Services\FinanceCreationTransactionException $error) {
                $blocked = $error->getCode() === 1205;
            } finally {
                $billing->transRollback();
                $billing->resetTransStatus();
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery',$listener);
        try {
            self::assertTrue($update()['success']);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery',$listener);
        }
        self::assertTrue($blocked);
        $edited = $this->stockEvidence($probe);
        self::assertSame('42.00',$edited['clinical_charge_lines'][1]['unit_price']);
        self::assertSame($before['clinical_procedures'], $edited['clinical_procedures']);
        self::assertTrue($billing->transBegin());
        self::assertFalse($claim($stale));
        self::assertTrue($billing->transRollback());
        self::assertSame($edited,$this->stockEvidence($probe));
        // Establish a pre-claim consistent read on the treatment connection.
        self::assertTrue($db->transBegin());
        $treatment = $db->table('treatments')->where('id',$id)->get()->getRowArray();
        $editor = new \App\Services\ClinicalChargeLineService(new \App\Models\ClinicalChargeLineModel($db));
        self::assertNull($editor->getActiveForTreatment($this->clinic,$id)['finance_id']);
        $fresh = $selection();
        self::assertTrue($billing->transBegin());
        self::assertTrue($claim($fresh));
        self::assertTrue($billing->transCommit());
        $billed = $this->stockEvidence($probe);
        try {
            self::assertSame(['success'=>true,'line'=>null],
                $editor->syncTreatmentChargeLine($this->clinic,$treatment,[],$this->actor));
        } catch (\RuntimeException $e) {
            // MariaDB can reject a locking read after a consistent read with ER_CHECKREAD.
            self::assertSame(1020,(int) $db->error()['code']);
            self::assertSame('Could not lock treatment charge.',$e->getMessage());
        } finally {
            $db->transRollback();
            $db->resetTransStatus();
        }
        self::assertSame($billed,$this->stockEvidence($probe));
        self::assertSame(['success'=>true,'line'=>null],
            $editor->syncTreatmentChargeLine($this->clinic,$treatment,[],$this->actor));
        $result = $editor->syncTreatmentChargeLine($this->clinic,$treatment,$post,$this->actor);
        self::assertFalse($result['success']);
        self::assertStringContainsString(lang('Treatment.chargeInvoiced'),$result['message']);
        foreach ([1,2] as $index) {
            $row = $billed['clinical_charge_lines'][$index];
            self::assertSame($invoice['id'],$row['finance_id']);
            self::assertSame('invoiced',$row['status']);
            foreach (['finance_id','status','updated_at'] as $key) {
                $edited['clinical_charge_lines'][$index][$key] = $row[$key];
            }
        }
        self::assertSame($edited,$billed);
        self::assertTrue($billing->transBegin());
        self::assertFalse($claim($fresh));
        self::assertTrue($billing->transRollback());
        $this->postFinance("/treatment/$id/update", ['description'=>'Must roll back'] + $post)->assertStatus(409);
        self::assertSame($billed,$this->stockEvidence($probe));
        $billing->close();
        $probe->close();
    }

    public function testLegacyTreatmentPatientFollowsBilledAndUsageEvidence(): void
    {
        $this->grantClinicalEdit();
        $probe = \Config\Database::connect('tests', false);
        $db = $this->db;
        $db->table('patients')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->prefix.'2','first_name'=>'Second',
            'last_name'=>'Patient','gender'=>'other','status'=>'active','created_by'=>$this->actor]);
        $second = (int) $db->insertID();
        $post = ['patient_id'=>$second,'original_patient_id'=>(string) $this->patient,'treatment_type'=>'comprehensive_oral_evaluation',
            'description'=>'Synthetic reassignment','start_date'=>date('Y-m-d'),'estimated_duration'=>30];
        [$invoice] = $this->siblingPayouts();
        $billed = $this->legacyTreatment();
        $db->table('clinical_charge_lines')->insert(['clinic_id'=>$this->clinic,'patient_id'=>$this->patient,
            'treatment_id'=>$billed,'procedure_name'=>'Synthetic charge','currency'=>'ILS','net_production_amount'=>100,
            'finance_id'=>$invoice['id'],'charge_date'=>date('Y-m-d'),'status'=>'invoiced','source_entity_type'=>'treatment']);
        $protected = [$billed];
        $this->setting('finance_auto_post_inventory_cogs',1);
        foreach (['0.00','12.00'] as $cost) {
            $id = $this->legacyTreatment();
            $protected[] = $id;
            $db->table('inventory')->insert(['clinic_id'=>$this->clinic,'item_name'=>'Synthetic stock','category'=>'supplies',
                'quantity'=>5,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>$cost,'status'=>'active','created_by'=>$this->actor]);
            $result = (new \App\Services\InventoryUsageService())->record($this->clinic, ['treatment_id'=>$id,
                'usage_date'=>date('Y-m-d'),'items'=>[['item_id'=>$db->insertID(),'quantity'=>1]]], $this->actor);
            self::assertTrue($result['success'], $result['message']);
        }
        $before = $this->stockEvidence($probe);
        self::assertCount(2, $before['inventory_usage']);
        self::assertCount(2, $before['finances']);
        foreach ($protected as $id) {
            foreach ([[],['charge_enabled'=>'0'],['charge_enabled'=>'1','charge_quantity'=>'1','charge_unit_price'=>'20','charge_currency'=>'ILS']] as $controls) {
                $rejected = $this->postFinance("/treatment/$id/update", $this->reviewedForm("treatment/$id") + $post + $controls);
                $retry = $this->retryPage($this->retryLocation($rejected, "/treatment/$id/edit"));
                self::assertStringContainsString(lang('Treatment.patientLinked'), $retry);
                self::assertSame($before, $this->stockEvidence($probe));
            }
        }
        $this->postFinance("/treatment/$billed/update", $this->reviewedForm("treatment/$billed") + ['patient_id'=>$this->patient]+$post)->assertRedirect();
        $after = $this->stockEvidence($probe);
        self::assertSame($post['description'], $after['treatments'][0]['treatment_description']);
        self::assertSame($before['clinical_charge_lines'], $after['clinical_charge_lines']);
        // Commit a competing reassignment between the initial read and lock acquisition.
        $race = $this->legacyTreatment();
        $review = $this->reviewedForm("treatment/$race");
        $moved = false;
        $listener = function ($query) use ($probe, $race, $second, &$moved) {
            if (!$moved && !$this->db->transDepth && preg_match('/^SELECT .*FROM treatments\s/is', str_replace(chr(96), '', (string) $query))) {
                $moved = true;
                $probe->table('treatments')->where(['clinic_id'=>$this->clinic,'id'=>$race])->update(['patient_id'=>$second]);
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery', $listener);
        try {
            $this->postFinance("/treatment/$race/update", $review + ['patient_id'=>$this->patient]+$post)->assertStatus(409);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
        }
        self::assertTrue($moved);
        $winner = $probe->table('treatments')->where('id',$race)->get()->getRowArray();
        self::assertSame($second, (int) $winner['patient_id']);
        self::assertNotSame($post['description'], $winner['treatment_description']);
        $clean = $this->legacyTreatment();
        $this->postFinance("/treatment/$clean/update", $this->reviewedForm("treatment/$clean") + $post)->assertRedirect();
        self::assertSame($second, (int) $probe->table('treatments')->where('id',$clean)->get()->getRow('patient_id'));
    }

    private function allowTreatmentActions(array $actions): void
    {
        foreach ($actions as $action) {
            $permission = $this->db->table('permissions')->where(['module'=>'treatments','action'=>$action])->get()->getRow('id');
            self::assertNotEmpty($permission);
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>$permission, 'granted'=>1]);
        }
        $this->login();
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['charge'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['usage'])]
    public function testTreatmentEditRejectsUnseenChargeOrUsage(string $change): void
    {
        $this->grantClinicalEdit();
        $id = $this->legacyTreatment();
        $path = "/treatment/$id";
        $post = $this->reviewedForm($path) + ['patient_id'=>$this->patient,
            'treatment_type'=>'comprehensive_oral_evaluation', 'description'=>'Edit from the original form',
            'start_date'=>date('Y-m-d'), 'estimated_duration'=>30, 'charge_enabled'=>'0'];
        $probe = \Config\Database::connect('tests', false);
        $before = $this->stockEvidence($probe);
        if ($change === 'charge') {
            $result = (new \App\Services\ClinicalChargeLineService())->syncTreatmentChargeLine(
                $this->clinic, $before['treatments'][0], ['charge_enabled'=>'1', 'charge_quantity'=>'1',
                    'charge_unit_price'=>'42', 'charge_currency'=>'ILS', 'charge_status'=>'accepted'], $this->actor);
        } else {
            $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic,'item_name'=>'Later material','category'=>'supplies',
                'quantity'=>5,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>'0.00','status'=>'active','created_by'=>$this->actor]);
            $result = (new \App\Services\InventoryUsageService())->record($this->clinic, ['treatment_id'=>$id,
                'usage_date'=>date('Y-m-d'),'items'=>[['item_id'=>$this->db->insertID(),'quantity'=>1]]], $this->actor);
        }
        self::assertTrue($result['success'], $result['message'] ?? '');
        $changed = $this->stockEvidence($probe);
        self::assertSame($before['treatments'], $changed['treatments']);
        self::assertCount(1, $changed[$change === 'charge' ? 'clinical_charge_lines' : 'inventory_usage']);
        self::assertNotSame($post['record_revision'], $this->reviewedForm($path)['record_revision']);
        $rejected = $this->postFinance("$path/update", $post);
        $rejected->assertStatus(409);
        $rejected->assertJSONFragment(['success'=>false, 'requires_review'=>true]);
        self::assertSame($changed, $this->stockEvidence($probe));
        $probe->close();
    }

    public function testStaleTreatmentRemovalRequiresFreshConfirmation(): void
    {
        $this->allowTreatmentActions(['view','edit','delete']);
        $probe = \Config\Database::connect('tests', false);
        $id = $this->legacyTreatment();
        $path = "/treatment/$id";
        $revision = $this->reviewedRevision($path, 'treatment-delete');
        $scope = ['clinic_id'=>$this->clinic, 'id'=>$id];
        $probe->table('treatments')->where($scope)->update(['treatment_description'=>'علاج آخر']);
        $updated = $this->stockEvidence($probe);
        foreach (['', $revision] as $submitted) {
            $response = $this->deleteReviewed($path, $submitted);
            $response->assertStatus(409);
            $response->assertJSONFragment(['success'=>false, 'requires_review'=>true]);
            self::assertSame($updated, $this->stockEvidence($probe));
        }
        $current = $this->reviewedRevision($path, 'treatment-delete');
        $this->postFinance($path.'/complete', ['record_revision'=>$revision])->assertStatus(409);
        self::assertSame($updated, $this->stockEvidence($probe));
        $linked = $this->legacyTreatment();
        $linkedPath = "/treatment/$linked";
        $beforeUsage = $this->reviewedRevision($linkedPath, 'treatment-delete');
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic,'item_name'=>'New material','category'=>'supplies',
            'quantity'=>5,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>'0.00','status'=>'active','created_by'=>$this->actor]);
        $result = (new \App\Services\InventoryUsageService())->record($this->clinic, ['treatment_id'=>$linked,
            'usage_date'=>date('Y-m-d'),'items'=>[['item_id'=>$this->db->insertID(),'quantity'=>1]]], $this->actor);
        self::assertTrue($result['success'], $result['message']);
        $used = $this->stockEvidence($probe);
        $this->deleteReviewed($linkedPath, $beforeUsage)->assertStatus(409);
        $this->postFinance($linkedPath.'/complete', ['record_revision'=>$beforeUsage])->assertStatus(409);
        self::assertSame($used, $this->stockEvidence($probe));
        // Editing a separate treatment does not invalidate the reviewed one.
        $this->deleteReviewed($path, $current)->assertJSONFragment(['success'=>true]);
        self::assertNull($probe->table('treatments')->where($scope)->get()->getRowArray());
        self::assertSame(1, $probe->table('activity_logs')->where([
            'clinic_id'=>$this->clinic, 'entity_type'=>'treatment', 'entity_id'=>$id, 'action'=>'delete',
        ])->countAllResults());
    }

    private function financeManager(array &$grants): \Closure
    {
        $db = $this->db;
        $manager = $db->table('roles')->where(['slug'=>'practice_manager','is_system'=>1])->get()->getRow('id');
        self::assertNotEmpty($manager);

        $grant = function ($action, $module = 'finance') use ($db, $manager, &$grants) {
            $permission = $db->table('permissions')->where(['module'=>$module,'action'=>$action])->get()->getRow('id');
            self::assertNotEmpty($permission);
            $scope = ['role_id'=>$manager,'permission_id'=>$permission];
            if (!$db->table('role_permissions')->where($scope)->countAllResults()) {
                $db->table('role_permissions')->insert($scope + ['granted'=>1]);
                $grants[] = $db->insertID();
            }
        };
        foreach (['view','edit','create'] as $action) $grant($action);
        $db->table('clinic_users')->where(['clinic_id'=>$this->clinic,'user_id'=>$this->actor])->update(['role_id'=>$manager]);
        $this->login();
        return $grant;
    }

    public function testFinancialPeriodClosesBackdatedWritesAndReopensOnlyWithAuthority(): void
    {
        $db = $this->db;
        $installed = $db->tableExists('finance_periods');
        $day = \App\Services\ClinicWorkflowFormatter::forClinic($db, $this->clinic)->currentDate();
        $past = static fn($days) => (new \DateTimeImmutable($day))->modify("-$days days")->format('Y-m-d');
        $period = new \App\Services\FinancePeriod($db);
        $change = function (array $data) {
            $token = csrf_hash();
            return $this->withSession(session()->get())->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$token])
                ->postRenderedFields('/finance/period', $data + [csrf_token()=>$token,
                    'rendered_context'=>\App\Libraries\StudioContext::marker(), 'confirmed'=>'1']);
        };
        $close = ['change'=>'close','through'=>$past(2),'period_id'=>'0','last_close'=>'0'];
        $change($close)->assertStatus(403);
        self::assertNull($period->controls($this->clinic, $this->actor));
        $grants = [];
        try {
            $grant = $this->financeManager($grants);
            if (!$installed) {
                $reopen = ['change'=>'reopen','reason'=>'Correct recorded date','period_id'=>'1','last_close'=>'1'];
                foreach (['en','ar'] as $locale) {
                    $this->login($locale);
                    service('language')->setLocale($locale);
                    foreach ([[$close,503],[$reopen,403]] as [$request,$status]) {
                        $denied = $change($request);
                        $denied->assertStatus($status);
                        self::assertSame(esc(lang('Finance.periodUnavailable', [], $locale)), $denied->response()->getBody());
                        self::assertSame(0, $db->transDepth);
                    }
                }
                return;
            }
            $state = fn() => $period->controls($this->clinic, $this->actor);
            $this->postFinance('/finance/expenses/store', [
                'expense_category'=>'salaries', 'counterparty_name'=>'Prior expense', 'currency'=>'ILS',
                'exchange_rate'=>'1','amount_original'=>'1000.00','payment_method'=>'cash','payment_status'=>'partial',
                'amount_paid'=>'400.00','transaction_date'=>$past(4),'paid_date'=>$past(3),
            ])->assertRedirect();
            $id = (int)$db->table('finances')->where('clinic_id',$this->clinic)->get()->getRow('id');
            self::assertGreaterThan(0, $id);
            // A posting transaction already owns the clinic, even before its first period exists.
            $poster = \Config\Database::connect('tests', false);
            $timeout = (int)$db->query('SELECT @@session.innodb_lock_wait_timeout AS seconds')->getRow('seconds');
            self::assertTrue($poster->transBegin());
            try {
                (new \App\Services\FinanceCreationGuard($poster))->lockParents($this->clinic);
                \App\Services\FinancePeriod::requireOpen($poster, $this->clinic, $past(4));
                $db->query('SET SESSION innodb_lock_wait_timeout = 1');
                $change($close)->assertRedirect();
                self::assertSame(0, $db->transDepth);
                self::assertSame(0, $poster->table('finance_periods')->where('clinic_id',$this->clinic)->countAllResults());
            } finally {
                $poster->transRollback();
                $poster->close();
                $db->resetTransStatus();
                $db->query('SET SESSION innodb_lock_wait_timeout = '.$timeout);
            }
            $change($close)->assertRedirect();
            $first = $state();
            self::assertSame($past(2), $first['through']);
            self::assertFalse($first['reopen']);
            $this->withSession(session()->get())->get('/finance')->assertSee('close-day');
            $snapshot = fn() => ['period_id'=>(string)$state()['id'], 'last_close'=>(string)$state()['lastClose']];
            $current = $snapshot();
            $change($current + ['change'=>'close','through'=>$day])->assertRedirect();
            self::assertSame($first, $state());
            $change($current + ['change'=>'close','through'=>$past(1)])->assertRedirect();
            self::assertSame($past(1), $state()['through']);
            $expense = function ($date) {
                $this->login();
                return $this->postFinance('/finance/expenses/store', ['expense_category'=>'salaries','counterparty_name'=>'Period test',
                    'currency'=>'ILS','exchange_rate'=>'1','amount_original'=>'110.00','payment_method'=>'cash',
                    'payment_status'=>'paid','amount_paid'=>'110.00','transaction_date'=>$date,'paid_date'=>$date]);
            };
            $count = fn($table) => $db->table($table)->where('clinic_id',$this->clinic)->countAllResults();
            $expense($past(1));
            self::assertSame(1, $count('finances'));
            self::assertSame(1, $count('finance_payments'));
            $context = $this->withSession(session()->get())->get('/finance/settlement-context?operation=payment&targets='.$id);
            $context->assertOK();
            $wire = json_decode($context->getJSON(),true,512,JSON_THROW_ON_ERROR)['context'];
            $terms = ['amount'=>'600.00','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash',
                'liquidity_account'=>'safe_cash'] + array_intersect_key($wire,array_flip(['request_key','settlement_revision']));
            $pay = fn($date) => $this->postFinance('/finance/'.$id.'/payments', ['payment_date'=>$date]+$terms);
            $pay($past(1));
            self::assertSame(1, $count('finance_payments'));
            self::assertTrue(json_decode($pay($day)->getJSON(),true)['success'] ?? false);
            self::assertTrue(json_decode($pay($day)->getJSON(),true)['request_replayed'] ?? false);
            self::assertSame(2, $count('finance_payments'));
            self::assertSame('paid',$db->table('finances')->where('id',$id)->get()->getRow('payment_status'));
            $expense($day);
            self::assertSame(2, $count('finances'));
            $reopen = $snapshot() + ['change'=>'reopen','reason'=>'Correct recorded date'];
            $change($reopen)->assertStatus(403);
            $grant('reopen_period');
            $this->login();
            $change(['reason'=>''] + $reopen)->assertRedirect();
            self::assertSame($past(1), $state()['through']);
            $change($reopen)->assertRedirect();
            self::assertSame($past(2), $state()['through']);
            $change($current + ['change'=>'close','through'=>$past(1)])->assertRedirect();
            self::assertSame($past(2), $state()['through']);
            $expense($past(1));
            self::assertSame(3, $count('finances'));
            $logs = $db->table('activity_logs')->where(['entity_type'=>'finance_period','clinic_id'=>$this->clinic])
                ->orderBy('id')->get()->getResultArray();
            self::assertSame(['close','close','reopen'], array_column($logs,'action'));
            self::assertSame('Correct recorded date', json_decode($logs[2]['metadata'],true)['reason']);
        } finally {
            if ($grants) $db->table('role_permissions')->whereIn('id',$grants)->delete();
            if ($installed) $db->table('finance_periods')->where('clinic_id',$this->clinic)->delete();
        }
    }

    public function testCompletionMaterialDefaultsAreOptionalAndAtomic(): void
    {
        $this->allowTreatmentActions(['view','edit']);
        $this->setting('finance_auto_post_inventory_cogs', 1);
        $db = $this->db;
        $db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Synthetic material', 'category'=>'supplies',
            'expiry_date'=>'2025-02-28', 'quantity'=>3, 'unit'=>'pieces', 'min_quantity'=>1, 'unit_price'=>'8.12', 'status'=>'active', 'created_by'=>$this->actor]);
        $item = (int)$db->insertID();
        $count = fn() => (int)$db->table('inventory')->where('id', $item)->get()->getRow('quantity');
        $review = function (int $id, string $expected = '') {
            $page = $this->withSession(session()->get())->get("/treatment/$id");
            $page->assertOK();
            $dom = $this->htmlXPath($page->response()->getBody());
            if ($expected !== '' && $dom->evaluate('string(//*[@id="usage-item-0"]/option[@selected]/@data-quantity)') > 0) {
                self::assertStringContainsString('2025-02-28',$dom->evaluate('string(//*[@data-stock-warning])'));
            }
            self::assertSame($expected, $dom->evaluate('string(//*[@id="usage-quantity-0"]/@value)'));
            self::assertSame(0, $dom->query('//*[@id="usageEnabled" and @checked]')->length);
            $token = $dom->evaluate('string(//input[@name="materials_revision"]/@value)');
            self::assertSame(64, strlen($token));
            return ['record_revision'=>$this->reviewedRevision("/treatment/$id", 'treatment-complete'), 'materials_revision'=>$token];
        };
        $fields = fn($n) => ['usage_enabled'=>'1', 'usage_items'=>[['item_id'=>$item,'quantity'=>$n]]];
        $first = $this->legacyTreatment();
        $second = $this->legacyTreatment();
        $stale = $review($second);
        $path = "/treatment/$first/complete";
        $post = $review($first) + $fields(2) + ['remember_materials'=>'1'];
        $completed = $this->postFinance($path, $post);
        $completed->assertOK();
        self::assertStringContainsString('2025-02-28',$completed->getJSON());
        self::assertSame(1, $count());
        $this->postFinance($path, $post)->assertStatus(409);
        self::assertSame(1, $count());
        $path = "/treatment/$second/complete";
        $this->postFinance($path, $stale + $fields(4) + ['remember_materials'=>'1'])->assertStatus(409);
        self::assertSame(1, $count());
        self::assertSame('active', $db->table('treatments')->where('id',$second)->get()->getRow('status'));
        $this->postFinance($path, $review($second, '2') + $fields(3))->assertOK();
        self::assertSame(-2, $count());
        $third = $this->legacyTreatment();
        $this->postFinance("/treatment/$third/complete", $review($third, '2'))->assertOK();
        self::assertSame(-2, $count());
        self::assertSame(2, $db->table('inventory_usage')->where('clinic_id', $this->clinic)->countAllResults());
        $fourth = $this->legacyTreatment();
        $record = (new \App\Services\InventoryUsageService($db))->record($this->clinic, [
            'treatment_id'=>$fourth, 'usage_date'=>date('Y-m-d'), 'items'=>[['item_id'=>$item, 'quantity'=>1]],
        ], $this->actor);
        self::assertTrue($record['success']);
        $page = $this->withSession(session()->get())->get("/treatment/$fourth");
        $page->assertSee(lang('Treatment.additionalMaterials'));
        $page->assertDontSee('remember_materials');
        $revision = $this->reviewedRevision("/treatment/$fourth", 'treatment-complete');
        $this->postFinance("/treatment/$fourth/complete", ['record_revision'=>$revision, 'remember_materials'=>'1',
            'materials_revision'=>$review($this->legacyTreatment(), '2')['materials_revision']] + $fields(1))->assertStatus(409);
        self::assertSame(-3, $count());
        $this->postFinance("/treatment/$fourth/complete", ['record_revision'=>$revision] + $fields(1))->assertOK();
        self::assertSame(-4, $count());
        $review($this->legacyTreatment(), '2');
    }

    public function testCompletionOwnsTransitionsAndActivity(): void
    {
        $db = $this->db;
        $probe = \Config\Database::connect('tests',false);
        $activity = fn() => $probe->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'treatment','action'=>'complete'])->countAllResults();
        $create = function () use ($db) {
            $id = $this->legacyTreatment();
            $row = $db->table('treatments')->where('id',$id)->get()->getRowArray();
            (new \App\Services\TreatmentProcedureIntegrationService($db))->createForTreatment($this->clinic,$row,'planned',$this->actor);
            return $id;
        };
        $id = $create();
        $path = "/treatment/$id/complete";
        $before = $this->stockEvidence($probe);
        $this->postFinance($path, [])->assertStatus(403);
        self::assertSame($before, $this->stockEvidence($probe));
        $this->allowTreatmentActions(['view','edit']);
        $this->postFinance($path, [])->assertStatus(409);
        self::assertSame($before, $this->stockEvidence($probe));
        // Another user changes only the linked procedure, leaving the treatment and its timestamp untouched.
        $prior = $this->reviewedRevision("/treatment/$id", 'treatment-complete');
        $procedureScope = ['clinic_id'=>$this->clinic, 'treatment_id'=>$id];
        $probe->table('clinical_procedures')->where($procedureScope)->update(['procedure_name'=>'Updated plan']);
        $before = $this->stockEvidence($probe);
        $this->postFinance($path, ['record_revision'=>$prior])->assertStatus(409);
        self::assertSame($before, $this->stockEvidence($probe));
        self::assertSame(0, $activity());
        $review = ['record_revision'=>$this->reviewedRevision("/treatment/$id", 'treatment-complete')];
        $this->withSession()->get("/treatment/$id")->assertSee('Updated plan');
        self::assertNotSame($prior, $review['record_revision']);
        // Already completed records have no Complete button. Exercise the underlying no-op with current evidence.
        $current = fn(int $id) => ['record_revision'=>\App\Services\ClinicalActionRevision::forRecord('treatment',
            $db->table('treatments')->where(['clinic_id'=>$this->clinic, 'id'=>$id])->get()->getRowArray(),
            (new \App\Services\TreatmentProcedureIntegrationService($db))->getForTreatment($this->clinic, $id))];
        $fault = function (int $id, bool $begin) use ($db, $current) {
            $proxy = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
            $proxy->method('__get')->willReturnCallback(fn($key) => $db->$key);
            foreach (['transStatus','transRollback','query','escapeIdentifiers','prefixTable'] as $method) {
                $proxy->method($method)->willReturnCallback(fn(...$args) => $db->$method(...$args));
            }
            $proxy->expects(self::once())->method('transBegin')->willReturnCallback(fn() => $begin && $db->transBegin());
            $proxy->expects($begin ? self::once() : self::never())->method('transCommit')->willReturnCallback(function () use ($db) {
                self::assertTrue($db->transCommit());
                return false;
            });
            $controller = new \App\Controllers\Treatment();
            $controller->initController(service('request'),service('response',null,false),service('logger'));
            (new \ReflectionProperty($controller,'db'))->setValue($controller,$proxy);
            service('request')->setHeader('X-Record-Revision', $current($id)['record_revision']);
            try {
                return $controller->complete($id);
            } finally {
                service('request')->removeHeader('X-Record-Revision');
            }
        };
        self::assertSame(422,$fault($id,false)->getStatusCode());
        self::assertSame($before,$this->stockEvidence($probe));
        $hit = false;
        $listener = static function ($query) use (&$hit) {
            if (preg_match('/^INSERT INTO activity_logs /i',str_replace(chr(96),'',(string)$query))) {
                $hit = true;
                throw new \RuntimeException('Late activity fault');
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery',$listener);
        try {
            $this->postFinance($path, $review)->assertStatus(422);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery',$listener);
        }
        self::assertTrue($hit);
        self::assertSame(0,$activity());
        self::assertSame($before,$this->stockEvidence($probe));
        $this->postFinance($path, $review)->assertOK();
        $saved = $this->stockEvidence($probe);
        self::assertSame('completed',$saved['treatments'][0]['status']);
        self::assertSame('completed',$saved['clinical_procedures'][0]['status']);
        self::assertCount(4,$saved['clinical_procedure_status_history']);
        self::assertSame(1,$activity());
        $evidence = fn() => [$this->stockEvidence($probe),$probe->table('activity_logs')
            ->where(['clinic_id'=>$this->clinic,'entity_type'=>'treatment','action'=>'complete'])->orderBy('id')->get()->getResultArray()];
        $db->table('treatments')->where('id',$id)->update(['completion_date'=>'2026-01-02 10:30:00','end_date'=>'2026-01-02']);
        $earlier = $evidence();
        $this->postFinance($path, $review)->assertStatus(409);
        self::assertSame($earlier,$evidence());
        $this->postFinance($path, $current($id))->assertOK();
        self::assertSame($earlier,$evidence());
        $conflict = $create();
        $db->table('treatments')->where('id',$conflict)->update(['status'=>'completed',
            'completion_date'=>'2026-01-02 10:30:00','end_date'=>'2026-01-02']);
        $inconsistent = $evidence();
        $this->postFinance("/treatment/$conflict/complete", $current($conflict))->assertStatus(422);
        self::assertSame($inconsistent,$evidence());
        foreach (['en','ar'] as $index=>$locale) {
            $id = $create();
            $this->login($locale);
            service('language')->setLocale($locale);
            $submitted = $current($id);
            $response = $fault($id,true);
            self::assertSame(503,$response->getStatusCode());
            $body = json_decode($response->getBody(),true);
            self::assertTrue($body['unconfirmed']);
            self::assertSame(lang('Treatment.completionUnconfirmed', [], $locale),$body['message']);
            self::assertSame($index+2,$activity());
            $saved = $this->stockEvidence($probe);
            self::assertSame('completed',$saved['treatments'][$index+2]['status']);
            self::assertCount(4*($index+2)+1,$saved['clinical_procedure_status_history']);
            $committed = $evidence();
            $this->postFinance("/treatment/$id/complete", $submitted)->assertStatus(409);
            self::assertSame($committed,$evidence());
            $this->postFinance("/treatment/$id/complete", $current($id))->assertOK();
            self::assertSame($committed,$evidence());
        }
    }

    private function rejectedStockUsage(\CodeIgniter\Test\TestResponse $result): array
    {
        $result->assertRedirect();
        self::assertSame('/inventory/usage', parse_url($result->getRedirectUrl(), PHP_URL_PATH));
        parse_str(parse_url($result->getRedirectUrl(), PHP_URL_QUERY), $query);
        self::assertArrayHasKey('retry', $query);
        return \App\Libraries\FormRetry::take(session(), 'inventory/usage', $query['retry'], false);
    }

    public function testStandaloneUsageAuditFailureRollsBackAllEvidence(): void
    {
        $this->grantClinicalEdit();
        $this->setting('finance_auto_post_inventory_cogs',1);
        $probe = \Config\Database::connect('tests',false);
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic,'item_name'=>'Synthetic stock','category'=>'supplies',
            'quantity'=>5,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>'12.00','status'=>'active','created_by'=>$this->actor]);
        $post = ['usage_date'=>date('Y-m-d'),'items'=>[['item_id'=>$this->db->insertID(),'quantity'=>1]]];
        $path = '/inventory/record-usage';
        $audit = fn() => $probe->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'inventory','action'=>'usage'])
            ->orderBy('id')->get()->getResultArray();
        foreach (['en','ar'] as $index=>$locale) {
            $this->login($locale);
            service('language')->setLocale($locale);
            $post['request_key'] = '00000000'.bin2hex(random_bytes(20));
            $before = $this->stockEvidence($probe);
            $logs = $audit();
            $hit = false;
            $listener = function ($query) use (&$hit) {
                if (preg_match('/^INSERT INTO activity_logs /i',str_replace(chr(96),'',(string)$query))) {
                    $hit = $this->db->transDepth === 1;
                    throw new \RuntimeException('Activity acknowledgement lost');
                }
            };
            \CodeIgniter\Events\Events::on('DBQuery',$listener);
            try {
                $rejected = $this->postFinance($path, $post);
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery',$listener);
            }
            self::assertTrue($hit);
            $retry = $this->rejectedStockUsage($rejected);
            self::assertSame(lang('Inventory.stockOperationFailed', [], $locale), $retry['error']);
            self::assertSame($post['items'], $retry['draft']['items']);
            self::assertSame($before,$this->stockEvidence($probe));
            self::assertSame($logs,$audit());
            $this->postFinance($path,$post)->assertRedirect();
            self::assertSame(lang('Studio.noticeUsageSaved',[],$locale),session()->getFlashdata('success'));
            $saved = $this->stockEvidence($probe);
            self::assertSame(4-$index,(int)$saved['inventory'][0]['quantity']);
            foreach (['inventory_usage','inventory_stock_movements','finances'] as $table) {
                self::assertCount(1+$index,$saved[$table]);
            }
            self::assertCount(1+$index,$audit());
            self::assertSame($saved['inventory_usage'][$index]['id'],$audit()[$index]['entity_id']);
            self::assertSame($post['request_key'],$retry['draft']['request_key']);
            $this->postFinance($path,$post)->assertRedirect();
            self::assertSame(lang('Inventory.usageAlreadySaved',[],$locale),session()->getFlashdata('success'));
            $this->postFinance($path,['notes'=>'Changed'] + $post)->assertRedirect();
            self::assertSame(lang('Inventory.usageConflict',[],$locale),session()->getFlashdata('error'));
            self::assertSame($saved,$this->stockEvidence($probe));
            self::assertCount(1+$index,$audit());
        }
    }

    private function stockEvidence($probe): array
    {
        $evidence = [];
        foreach (['inventory','inventory_stock_movements','inventory_usage','treatments','finances',
            'clinical_charge_lines','clinical_procedures','clinical_procedure_status_history'] as $table) {
            $evidence[$table] = $probe->table($table)->whereIn('clinic_id', [$this->clinic, $this->otherClinic])
                ->orderBy('id')->get()->getResultArray();
        }
        return $evidence;
    }

    public function testMovementContractsAndTransactionOwnership(): void
    {
        $db = $this->db;
        $probe = \Config\Database::connect('tests', false);
        foreach ([$this->otherClinic,$this->clinic,$this->clinic] as $clinic) {
            $db->table('inventory')->insert(['clinic_id'=>$clinic,'item_name'=>'Synthetic','category'=>'supplies',
                'quantity'=>3,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>0,'status'=>'active','created_by'=>$this->actor]);
            $items[] = (int) $db->insertID();
        }
        [$foreign,$item,$another] = $items;
        foreach ([$this->otherClinic,$this->clinic] as $clinic) {
            $db->table('inventory_usage')->insert(['clinic_id'=>$clinic,'usage_date'=>date('Y-m-d'),
                'items_used'=>json_encode([['item_id'=>$item,'quantity_used'=>1]]),'total_cost'=>0,'recorded_by'=>$this->actor]);
            $usages[] = (int) $db->insertID();
        }
        [$otherUsage,$usage] = $usages;
        $service = new \App\Services\InventoryMovementService($db);
        $record = fn($type,$delta,$ref,$id,$stock=null,$scope=null) => $service->record($scope??$this->clinic,
            $stock??$item,$type,$delta,3-$delta,3,0,$ref,$id,null,$this->actor);
        $before = $this->stockEvidence($probe);
        $reject = function () use ($record,$item) {
            try {
                $record('initial_stock',3,'inventory_item',$item);
                self::fail('Bad transaction accepted');
            } catch (\RuntimeException $e) {
                self::assertSame('Invalid inventory movement transaction.', $e->getMessage());
            }
        };
        $reject();
        $unhealthy = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $unhealthy->method('__get')->willReturn(1);
        $unhealthy->method('transStatus')->willReturn(false);
        $unhealthy->expects(self::never())->method('query');
        try {
            (new \App\Services\InventoryMovementService($unhealthy))->record($this->clinic,$item,
                'initial_stock',3,0,3,0,'inventory_item',$item,null,$this->actor);
            self::fail('Unhealthy transaction accepted');
        } catch (\RuntimeException $e) {
            self::assertSame('Invalid inventory movement transaction.', $e->getMessage());
        }
        self::assertTrue($db->transBegin());
        try {
            $db->transBegin();
            $reject();
            $db->transRollback();
            $model = new \ReflectionProperty($service,'movementModel');
            $original = $model->getValue($service);
            $probe->transBegin();
            $model->setValue($service,new \App\Models\InventoryStockMovementModel($probe));
            $reject();
            $probe->transRollback();
            $model->setValue($service,$original);
            $usageService = new \App\Services\InventoryUsageService($db);
            (new \ReflectionProperty($usageService,'movementService'))->setValue($usageService,
                new \App\Services\InventoryMovementService($probe));
            $result = $usageService->record($this->clinic,['usage_date'=>date('Y-m-d'),
                'items'=>[['item_id'=>$item,'quantity'=>1]]],$this->actor);
            self::assertFalse($result['success']);
            self::assertSame(1,$db->transDepth);
            self::assertSame($before,$this->stockEvidence($db));
            $invalid = [
                ['unknown',1,'inventory_item',$item], ['initial_stock',1,'inventory_item',$item],
                ['usage_consume',-1,'inventory_usage',$otherUsage], ['usage_consume',-2,'inventory_usage',$usage],
                ['usage_consume',-1,'inventory_usage',2147483647],
                ['usage_consume',-1,'inventory_usage',$usage,$another],
                ['initial_stock',3,'inventory_item',$foreign,$foreign],
                ['initial_stock',3,'inventory_item',$foreign,$foreign,$this->otherClinic],
            ];
            foreach ([['initial_stock',3,'inventory_item'],['receive_stock',1,'inventory_receive'],
                ['manual_adjust_in',1,'inventory_item'],['manual_adjust_out',-1,'inventory_item'],
                ['manual_adjust_in',1,'inventory_adjustment'],['manual_adjust_out',-1,'inventory_adjustment'],
                ['usage_consume',-1,'inventory_usage']] as [$type,$delta,$ref]) {
                $id = $type==='usage_consume' ? $usage : $item;
                $invalid[] = [$type,-$delta,$ref,$id];
                $invalid[] = [$type,0,$ref,$id];
                $invalid[] = [$type,$delta,null,$id];
                $invalid[] = [$type,$delta,$ref==='inventory_receive'?'inventory_item':'inventory_receive',$id];
                foreach ([null,0,-1,$type==='usage_consume'?$otherUsage:$foreign] as $bad) {
                    $invalid[] = [$type,$delta,$ref,$bad];
                }
            }
            foreach ($invalid as $args) {
                try {
                    $record(...$args);
                    self::fail('Invalid movement accepted '.json_encode($args));
                } catch (\DomainException) {
                    self::assertSame(1,$db->transDepth);
                }
            }
            self::assertSame(0,$db->table('inventory_stock_movements')->where('clinic_id',$this->clinic)->countAllResults());
            self::assertGreaterThan(0,$record('initial_stock',3,'inventory_item',$item));
            self::assertSame(1,$db->transDepth);
        } finally {
            if ($db->transDepth) $db->transRollback();
            if ($probe->transDepth) $probe->transRollback();
        }
        self::assertSame($before,$this->stockEvidence($probe));
    }

    public function testRoutedStockMovementEvidence(): void
    {
        foreach (['view', 'create'] as $action) {
            $permission = $this->db->table('permissions')->where(['module'=>'inventory','action'=>$action])->get()->getRow('id');
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        }
        $this->grantClinicalEdit();
        $probe = \Config\Database::connect('tests',false);
        $snapshot = fn() => $this->stockEvidence($probe);
        $form = ['category'=>'supplies','min_quantity'=>'1','unit_price'=>'0.00','status'=>'active','unit'=>'pieces'];
        self::assertSame([], $snapshot()['inventory_stock_movements']);
        foreach ([0,5] as $qty) {
            $this->postFinance('/inventory/store',['quantity'=>(string)$qty,'item_name'=>"Synthetic $qty"]+$form)->assertRedirect();
            $saved = $snapshot();
            self::assertCount($qty ? 1 : 0,$saved['inventory_stock_movements']);
            self::assertSame($qty,(int)end($saved['inventory'])['quantity']);
        }
        [$first,$item] = array_map('intval',array_column($saved['inventory'],'id'));
        foreach ([[5,5],[5,6],[6,4]] as [$old,$qty]) {
            $review = $this->reviewedForm("/inventory/$item");
            $this->postFinance("/inventory/$item/update",['expected_quantity'=>(string)$old,'quantity'=>(string)$qty,
                'item_name'=>'Edited']+$form+$review)->assertRedirect();
            $edited = $snapshot()['inventory'][1];
            self::assertSame('Edited', $edited['item_name']);
            self::assertSame($qty,(int)$edited['quantity']);
        }
        $json = function ($path,$data,$success=true) {
            try {
                $response = $this->withBody(json_encode($data))->withSession(session()->get())
                    ->withHeaders(['X-Requested-With'=>'XMLHttpRequest','X-CSRF-TOKEN'=>service('security')->getHash()])
                    ->post($path);
                $response->assertOK();
                self::assertSame($success,json_decode($response->getJSON(),true)['success']);
            } finally {
                $this->withBody('')->withHeaders([]);
            }
        };
        $json("/inventory/$first/adjust",['type'=>'add','adjustment'=>4] + $this->reviewedForm("/inventory/$first", 'adjust'));
        $json("/inventory/$first/adjust",['type'=>'subtract','adjustment'=>1] + $this->reviewedForm("/inventory/$first", 'adjust'));
        $batches = fn() => $probe->table('inventory_batches')->where('clinic_id',$this->clinic)->get()->getResultArray();
        $prior = [$snapshot(),$batches()];
        $linked = false;
        $listener = static function ($query) use (&$linked) {
            if (preg_match('/^UPDATE inventory_stock_movements\s+SET .*batch_id/is',str_replace(chr(96),'',(string)$query))) {
                $linked = true;
                throw new \RuntimeException('Fault after receipt link');
            }
        };
        $delivery = ['quantity'=>2,'lot_number'=>'Synthetic','unit_cost'=>0] + $this->reviewedForm("/inventory/$item", 'receive');
        \CodeIgniter\Events\Events::on('DBQuery',$listener);
        try {
            $json("/inventory/$item/receive",$delivery,false);
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery',$listener);
        }
        self::assertTrue($linked);
        self::assertSame($prior,[$snapshot(),$batches()]);
        $json("/inventory/$item/receive",$delivery);
        $before = $snapshot();
        $receipt = end($before['inventory_stock_movements']);
        $batch = $probe->table('inventory_batches')->where(['clinic_id'=>$this->clinic,'id'=>$receipt['batch_id']])->get()->getRowArray();
        self::assertSame($receipt['id'],$batch['source_movement_id']);
        self::assertSame([3,6],array_map('intval',array_column($before['inventory'],'quantity')));
        $this->postFinance('/inventory/record-usage',['request_key'=>'00000000'.bin2hex(random_bytes(20)),'usage_date'=>date('Y-m-d'),
            'items'=>[['item_id'=>$item,'quantity'=>2],['item_id'=>$first,'quantity'=>1]]])->assertRedirect();
        $after = $snapshot();
        self::assertSame([2,4],array_map('intval',array_column($after['inventory'],'quantity')));
        $moves = $after['inventory_stock_movements'];
        self::assertSame(['initial_stock','manual_adjust_in','manual_adjust_out','manual_adjust_in','manual_adjust_out',
            'receive_stock','usage_consume','usage_consume'],array_column($moves,'movement_type'));
        self::assertSame([5,1,-2,4,-1,2,-1,-2],array_map('intval',array_column($moves,'quantity_change')));
        self::assertSame($before['inventory_stock_movements'],array_slice($moves,0,6));
        $balances = [$first=>0, $item=>0];
        foreach ($moves as $move) {
            $id = (int) $move['inventory_id'];
            self::assertArrayHasKey($id, $balances);
            self::assertSame($balances[$id], (int) $move['quantity_before']);
            $balances[$id] += (int) $move['quantity_change'];
            self::assertSame($balances[$id], (int) $move['quantity_after']);
        }
        self::assertSame(array_map('intval', array_column($after['inventory'], 'quantity', 'id')), $balances);
        $usage = (int)$after['inventory_usage'][0]['id'];
        self::assertSame([$item,$item,$item,$first,$first,$item,$usage,$usage],array_map('intval',array_column($moves,'reference_id')));
        self::assertSame([], $after['finances']);

        // Record actual use even when the second item runs out. No invented lot for the deficit.
        $withdrawal = ['request_key'=>'00000000'.bin2hex(random_bytes(20)),'usage_date'=>date('Y-m-d'),
            'items'=>[['item_id'=>$first, 'quantity'=>1], ['item_id'=>$item, 'quantity'=>6]]];
        $this->postFinance('/inventory/record-usage', $withdrawal)->assertRedirect();
        $notice = session()->getFlashdata('success');
        self::assertStringContainsString(lang('Inventory.usageShortage'), $notice);
        self::assertStringContainsString('4 − 6 → -2', $notice);
        $history = $this->withSession(['success'=>$notice] + session()->get())->get('/inventory/usage-history');
        $history->assertOK();
        self::assertStringContainsString(lang('Inventory.usageShortage'), $history->getBody());
        $saved = $snapshot();
        self::assertSame([1, -2], array_map('intval', array_column($saved['inventory'], 'quantity')));
        self::assertNull(end($saved['inventory_stock_movements'])['batch_id']);
        self::assertSame(0, (int) $batches()[0]['remaining_qty']);
        $json("/inventory/$item/adjust", ['type'=>'subtract','adjustment'=>1] + $this->reviewedForm("/inventory/$item", 'adjust'), false);
        self::assertSame($saved, $snapshot());
        foreach ([[1, -1, 0], [4, 3, 3]] as [$received, $balance, $remaining]) {
            $json("/inventory/$item/receive", ['quantity'=>$received,'lot_number'=>"New $received",'unit_cost'=>0]
                + $this->reviewedForm("/inventory/$item", 'receive'));
            self::assertSame($balance, (int) $snapshot()['inventory'][1]['quantity']);
            $lots = array_column($batches(), null, 'lot_number');
            self::assertSame($remaining, (int) $lots["New $received"]['remaining_qty']);
            $shown = (new \App\Models\InventoryBatchModel($probe))->getByInventory($this->clinic, $item);
            self::assertSame((string) $remaining, (string) array_column($shown, 'balance_qty', 'lot_number')["New $received"]);
        }
        $replenished = $snapshot();
        $this->postFinance('/inventory/record-usage', $withdrawal)->assertRedirect();
        self::assertStringContainsString('4 − 6 → -2', session()->getFlashdata('success'));
        self::assertSame($replenished, $snapshot());
        self::assertSame(0, $this->db->transDepth);
    }

    public function testStockCostsAndUnconfirmedCommit(): void
    {
        $db = $this->db;
        $probe = \Config\Database::connect('tests', false);
        $this->setting('finance_auto_post_inventory_cogs', 1);
        \Config\Services::resetSingle('settings');
        $db->table('inventory')->insert(['clinic_id'=>$this->clinic,'item_name'=>'Cost boundary','category'=>'supplies',
            'quantity'=>3,'unit'=>'pieces','min_quantity'=>1,'unit_price'=>0,'status'=>'active','created_by'=>$this->actor]);
        $item = (int) $db->insertID();
        $payload = ['usage_date'=>date('Y-m-d'), 'items'=>[['item_id'=>$item,'quantity'=>1]]];
        $usage = new \App\Services\InventoryUsageService($db);
        self::assertTrue($usage->record($this->clinic, $payload, $this->actor)['success']);
        $this->setting('finance_auto_post_inventory_cogs', 0);
        \Config\Services::resetSingle('settings');
        $db->table('inventory')->where('id', $item)->update(['unit_price'=>'9.99']);
        self::assertTrue($usage->record($this->clinic, $payload, $this->actor)['success']);
        $before = $this->stockEvidence($probe);
        self::assertSame(['0.00','9.99'], array_column($before['inventory_usage'], 'total_cost'));
        self::assertSame([], $before['finances']);
        $db->transBegin();
        foreach ([
            [1,0,1,null,'Invalid inventory unit cost.'],
            [1,0,2,0,'Invalid inventory movement.'],
            [-1,0,-1,1,'Invalid inventory movement.'],
            [1,0,1,INF,'Invalid inventory unit cost.'],
            [101,0,101,99999999.99,'Inventory movement cost exceeds the supported range.'],
        ] as [$delta,$from,$to,$cost,$expected]) {
            try {
                (new \App\Services\InventoryMovementService())->record($this->clinic, $item, 'manual_adjust_in',
                    $delta, $from, $to, $cost, 'inventory_adjustment', $item, 'Invalid', $this->actor);
                self::fail('Invalid movement accepted');
            } catch (\DomainException $e) {
                self::assertSame($expected,$e->getMessage());
                self::assertSame($before, $this->stockEvidence($probe));
            }
        }
        $db->transRollback();
        $proxy = $this->createMock(\CodeIgniter\Database\BaseConnection::class);
        $proxy->method('__get')->willReturnCallback(fn($key) => $db->$key);
        foreach (['transBegin','transStatus'] as $method) {
            $proxy->method($method)->willReturnCallback(fn() => $db->$method());
        }
        $proxy->expects(self::once())->method('transCommit')->willReturnCallback(function () use ($db) {
            self::assertTrue($db->transCommit());
            return false;
        });
        try {
            \App\Services\ClinicalWriteTransaction::run($proxy, function () use ($usage, $payload) {
                self::assertTrue($usage->record($this->clinic, $payload, $this->actor)['success']);
            });
            self::fail('Missing commit acknowledgement accepted');
        } catch (\App\Services\PatientWriteUnconfirmed $e) {
            self::assertSame(lang('Inventory.saveUnconfirmed'), $e->getMessage());
        }
        self::assertSame(0, $db->transDepth);
        self::assertCount(3, $this->stockEvidence($probe)['inventory_usage']);
    }

    public function testClinicalStockRollbackAtRealWriteBoundaries(): void
    {
        $db = $this->db;
        $probe = \Config\Database::connect('tests', false);
        $probe->initialize();
        self::assertNotSame($db->connID, $probe->connID);
        foreach (['create','edit'] as $action) {
            $permission = $db->table('permissions')->where(['module'=>'treatments','action'=>$action])->get()->getRow('id');
            $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        }
        $permission = $db->table('permissions')->where(['module'=>'inventory','action'=>'edit'])->get()->getRow('id');
        $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
        $this->setting('finance_auto_post_inventory_cogs', 1);
        $this->login();
        $items = [];
        foreach (['A','B'] as $name) {
            $db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Synthetic '.$name, 'category'=>'supplies',
                'quantity'=>5, 'unit'=>'pieces', 'min_quantity'=>1, 'unit_price'=>'8.12', 'status'=>'active', 'created_by'=>$this->actor]);
            $items[] = ['item_id'=>(int) $db->insertID(), 'quantity'=>2];
        }
        $post = [
            'patient_id'=>$this->patient, 'treating_user_id'=>$this->providers[0], 'treatment_type'=>'comprehensive_oral_evaluation',
            'description'=>'Synthetic clinical workflow', 'start_date'=>date('Y-m-d'), 'estimated_duration'=>30,
            'procedure_intent'=>'start_now', 'usage_enabled'=>1, 'usage_date'=>date('Y-m-d'),
            'usage_items'=>$items, 'charge_enabled'=>1, 'charge_quantity'=>'1',
            'charge_unit_price'=>'100', 'charge_currency'=>'ILS', 'charge_status'=>'accepted','charge_provider_type'=>'none',
        ];
        $path = '/treatment/store';
        $fail = function (string $sql, int $occurrence = 1) use ($db, $probe, &$path, &$post) {
            $before = $this->stockEvidence($probe);
            $listener = static function ($query) use ($sql, &$occurrence) {
                $statement = preg_replace('/\s+/', ' ', str_replace(chr(96), '', (string) $query));
                if (preg_match($sql, $statement) && --$occurrence === 0) {
                    throw new \RuntimeException('Injected after SQL');
                }
            };
            \CodeIgniter\Events\Events::on('DBQuery', $listener);
            try {
                $this->postFinance($path, $post)->assertRedirect();
            } finally {
                \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);
            }
            self::assertSame(0, $occurrence, $sql.' '.session()->getFlashdata('error'));
            self::assertSame(0, $db->transDepth);
            self::assertSame($before, $this->stockEvidence($probe));
        };
        $fail('/^INSERT INTO inventory_stock_movements /i');
        $fail('/^INSERT INTO finances /i');
        $fail('/^INSERT INTO clinical_procedures /i');
        $fail('/^INSERT INTO clinical_procedure_status_history /i', 3);
        $this->postFinance($path, $post)->assertRedirect();
        $saved = $this->stockEvidence($probe);
        self::assertCount(2, $saved['inventory_stock_movements']);
        self::assertCount(3, $saved['clinical_procedure_status_history']);
        self::assertSame('32.48', $saved['finances'][0]['amount']);
        $id = $saved['treatments'][0]['id'];
        $path = '/treatment/'.$id.'/update';
        $post += $this->reviewedForm("treatment/$id");
        unset($post['treating_user_id']);
        $post['charge_enabled'] = '0';
        $post['description'] = 'Changed clinical workflow';
        $fail('/^UPDATE clinical_charge_lines /i');
        // Target the post-void readback, independent of earlier review and billing reads.
        $fail('/^SELECT \* FROM clinical_charge_lines WHERE clinic_id = .* AND id = .* FOR UPDATE NOWAIT/i');
        $fail('/^UPDATE clinical_procedures /i');

        $service = new \App\Services\InventoryUsageService();
        $payload = ['usage_date'=>date('Y-m-d'), 'items'=>$items];
        $record = fn(array $extra) => $service->record($this->clinic, $extra + $payload, $this->actor);
        $this->postFinance('/inventory/record-usage', ['request_key'=>'00000000'.bin2hex(random_bytes(20)),'treatment_id'=>'0'] + $payload)->assertRedirect();
        self::assertSame($saved, $this->stockEvidence($probe));
        foreach ([0, '0', -1, 'abc'] as $invalid) {
            self::assertFalse($record(['treatment_id'=>$invalid])['success']);
        }
        self::assertFalse($service->record($this->clinic, $payload, $this->actor + 1)['success']);
        foreach (['patients'=>$this->patient, 'treatments'=>$id] as $table=>$key) {
            self::assertTrue($db->transBegin());
            try {
                $db->table($table)->where('id', $key)->update(['deleted_at'=>date('Y-m-d H:i:s')]);
                self::assertFalse($record(['treatment_id'=>$id])['success']);
                self::assertSame(1, $db->transDepth);
            } finally {
                $db->transRollback();
            }
        }
        foreach (['patients'=>$this->patient, 'treatments'=>$id, 'inventory'=>$items[1]['item_id']] as $table=>$key) {
            $probe->transBegin();
            try {
                $probe->query("SELECT id FROM $table WHERE id = ? FOR UPDATE", [$key]);
                self::assertFalse($record(['treatment_id'=>$id])['success']);
                self::assertSame(0, $db->transDepth);
            } finally {
                $probe->transRollback();
                $db->resetTransStatus();
            }
        }
        self::assertSame($saved, $this->stockEvidence($probe));
        self::assertTrue($db->transBegin());
        self::assertTrue($record(['treatment_id'=>$id])['success']);
        self::assertSame(1, $db->transDepth);
        self::assertTrue($db->transRollback());
        self::assertSame($saved, $this->stockEvidence($probe));
        // Hold the successful usage open until a second connection queues on the clinic.
        self::assertTrue($db->transBegin());
        $this->postFinance('/inventory/record-usage', ['request_key'=>'00000000'.bin2hex(random_bytes(20)),'treatment_id'=>''] + $payload)->assertRedirect();
        self::assertSame(1, $db->transDepth);
        self::assertSame(2, $db->table('inventory_usage')->where('clinic_id', $this->clinic)->countAllResults());
        $worker = proc_open([PHP_BINARY, dirname(__DIR__).'/_support/inventory_waiting_writer.php',
            (string) $this->clinic, (string) $this->actor, (string) $items[0]['item_id']], [1=>['pipe','w']], $pipes);
        try {
            stream_set_timeout($pipes[1], 5);
            $thread = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $thread);
            $deadline = microtime(true) + 5;
            do {
                $sql = $probe->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = ?', [$thread])->getRow('INFO');
                if (preg_match('/FROM .?clinics.? WHERE id = .* FOR UPDATE/i', (string) $sql)) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertMatchesRegularExpression('/FROM .?clinics.? WHERE id = .* FOR UPDATE/i', (string) $sql);
            self::assertTrue($db->transCommit());
        } finally {
            if ($db->transDepth) $db->transRollback();
            fclose($pipes[1]);
            $exit = proc_close($worker);
        }
        self::assertSame(0, $exit);
        $winner = $this->stockEvidence($probe);
        self::assertSame([-1,1], array_map('intval', array_column($winner['inventory'], 'quantity')));
        self::assertCount(3, $winner['inventory_usage']);
        self::assertCount(5, $winner['inventory_stock_movements']);
        self::assertCount(3, $winner['finances']);
        $source = $winner['inventory_usage'][1];
        $ledger = new \App\Services\FinanceLedgerService($db);
        self::assertSame((int) $winner['finances'][1]['id'], $ledger->upsertInventoryUsageCogsExpense(
            $this->clinic, (int) $source['id'], $source, null, $this->actor
        ));
        $source['total_cost'] = '31.00';
        try {
            $ledger->upsertInventoryUsageCogsExpense($this->clinic, (int) $source['id'], $source, null, $this->actor);
            self::fail('Changed COGS reused');
        } catch (\DomainException) {
            self::assertSame(0, $db->transDepth);
        }
        self::assertFalse($record(['items'=>[['item_id'=>$items[0]['item_id'], 'quantity'=>0]]])['success']);
        self::assertSame($winner, $this->stockEvidence($probe));
    }

    public function testStagedRegistrationSurvivesBookingRollbackAndLostConfirmation(): void
    {
        $db = $this->db;
        $clinic = $this->clinic;
        $create = $db->table('permissions')->where(['module'=>'patients','action'=>'create'])->get()->getRow('id');
        $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$create,'granted'=>1]);
        $db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{"patients_active_max":10}']);
        $this->login('en');
        $db->table('clinic_rooms')->insert(['clinic_id'=>$clinic, 'name'=>'A', 'is_active'=>1,
            'created_at'=>'2026-01-01 09:00:00', 'updated_at'=>'2026-01-01 09:00:00']);
        $slot = $this->payload(['room_id'=>(int) $db->insertID()]);
        $counts = static fn() => array_map(static fn($table) => $db->table($table)->where('clinic_id',$clinic)->countAllResults(),
            ['patients','appointments']);
        $before = $counts();
        $response = $this->postFinance('/patient/store', [
            'rendered_context'=>\App\Libraries\StudioContext::marker(), 'registration_contract'=>'issued',
            'registration_key'=>\App\Libraries\PatientRegistrationKey::issue(), 'booking_only'=>'1',
            'first_name'=>'Synthetic', 'last_name'=>'Staged', 'no_phone'=>'1', 'short_intake'=>'1',
        ]);
        $response->assertOK();
        $staged = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('patient_id', $staged);
        $ref = $slot['patient_id'] = $staged['pending_patient'];
        self::assertMatchesRegularExpression('/^new-[a-f0-9]{32}$/D', $ref);
        self::assertSame($before, $counts());
        $trigger = 'booking_attempt_' . bin2hex(random_bytes(5));
        $db->query('SET @booking_failure_reached = 0');
        $db->query("CREATE TRIGGER $trigger BEFORE INSERT ON activity_logs FOR EACH ROW BEGIN
            IF NEW.clinic_id=$clinic AND NEW.entity_type='appointment' AND NEW.action='create' THEN
            SET @booking_failure_reached=1; SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic booking audit failure'; END IF; END");
        try {
            $failure = $this->postFinance('/appointment/store', $slot);
            $db->resetTransStatus();
            self::assertSame(1, (int) $db->query('SELECT @booking_failure_reached AS reached')->getRow('reached'));
            $failure->assertStatus(500);
            $failure->assertJSONFragment(['code'=>'EXECUTION_ERROR']);
            self::assertSame($before, $counts());
            self::assertNotNull(\App\Libraries\BookingPatient::fromSession($ref));
        } finally {
            $db->query("DROP TRIGGER $trigger");
        }
        $session = $_SESSION;
        $this->postFinance('/appointment/store', $slot)->assertJSONFragment(['success'=>true]);
        self::assertNull(\App\Libraries\BookingPatient::fromSession($ref));
        self::assertSame([$before[0]+1, $before[1]+1], $counts());
        $log = $db->table('activity_logs')->where(['clinic_id'=>$clinic,'entity_type'=>'appointment','action'=>'create'])
            ->get()->getRowArray();
        self::assertSame(hash('sha256', $ref), json_decode($log['metadata'], true)['intake_reference']);
        $_SESSION = $session;
        self::assertNotNull(\App\Libraries\BookingPatient::fromSession($ref));
        $retry = $this->postFinance('/appointment/store', ['appointment_time'=>'11:00'] + $slot);
        $retry->assertStatus(422);
        $retry->assertJSONFragment(['code'=>'PATIENT_REVIEW']);
        self::assertSame([$before[0]+1, $before[1]+1], $counts());
    }

    private function visitStaff(string $name, array $grants, bool $isDoctor = false): int
    {
        $user = $this->newUser($name);
        $slug = $this->prefix . '_' . strtolower($name);
        self::assertTrue($this->db->table('roles')->insert(['name'=>$slug, 'slug'=>$slug, 'clinic_id'=>$this->clinic,
            'is_active'=>1, 'is_system'=>0, 'is_doctor'=>(int) $isDoctor, 'created_by'=>$this->actor]));
        $role = (int) $this->db->insertID();
        $this->visitRoles[] = $role;
        foreach ($grants as $module=>$actions) {
            foreach ($actions as $action) {
                $permission = $this->db->table('permissions')->where(compact('module','action'))->get()->getRow('id');
                self::assertNotNull($permission, "$module.$action");
                self::assertTrue($this->db->table('role_permissions')->insert(['role_id'=>$role,'permission_id'=>$permission,'granted'=>1]));
            }
        }
        $this->membership($user, $this->clinic, $role);
        return $user;
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['en'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['en', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ar', true])]
    public function testDoctorVisitStockInvoiceAndReceiptShareSourceRecords(string $locale, bool $handoff = false): void
    {
        $db = $this->db;
        $clinic = $this->clinic;
        if ($handoff) {
            $receptionist = $this->visitStaff('Receptionist', ['patients'=>['view','create'], 'appointments'=>['view','create']]);
            $doctor = $this->visitStaff('Doctor', ['patients'=>['view'], 'appointments'=>['view'],
                'treatments'=>['view','create','edit'], 'inventory'=>['view']], isDoctor: true);
            $cashier = $this->visitStaff('Cashier', ['finance'=>['view','create','edit']]);
            self::assertCount(3, array_unique([$receptionist, $doctor, $cashier]));
            $treatmentAuthor = $doctor;
        } else {
            $receptionist = $treatmentAuthor = $cashier = $this->actor;
            $this->allowTreatmentActions(['view','edit']);
            $doctor = $this->providers[0];
            $db->table('users')->where('id', $doctor)->update(['active'=>0,'username'=>null,'email'=>null,'password'=>null]);
            foreach (['patients'=>'create', 'treatments'=>'create', 'inventory'=>'view'] as $module=>$action) {
                $permission = $db->table('permissions')->where(compact('module','action'))->get()->getRow('id');
                $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
            }
        }
        $loginAs = function (int $user) use ($locale, $db): void {
            if ((int) session('user_id') !== $user) {
                // CI4 skips session destruction in tests. Keep each staff member's session separate.
                $_SESSION = [];
            }
            $this->login($locale);
            if ($user !== $this->actor) {
                $identity = $db->table('users')->where('id', $user)->get()->getRow('email');
                session()->set(['user_id'=>$user, 'identity'=>$identity]);
            }
        };
        $db->table('plans')->where('id', $this->plan)->update(['limits_json'=>'{"patients_active_max":10}']);
        $loginAs($receptionist);
        $this->setting('finance_auto_post_inventory_cogs', 1);
        $db->table('clinic_rooms')->insert(['clinic_id'=>$clinic, 'name'=>'A', 'is_active'=>1,
            'created_at'=>'2026-01-01 09:00:00', 'updated_at'=>'2026-01-01 09:00:00']);
        $room = (int) $db->insertID();
        $email = $this->prefix . '@example.test';
        $name = $locale === 'ar' ? 'تجربة' : 'Synthetic';
        $short = $handoff && \App\Services\PatientIntake::available();
        $intake = $this->postFinance('/patient/store', [
            'rendered_context' => \App\Libraries\StudioContext::marker(),
            'first_name'=>$name, 'last_name'=>$locale === 'ar' ? 'زيارة' : 'Visit', 'email'=>$email,
        ] + ($short ? ['short_intake'=>'1', 'no_phone'=>'1'] : [
            'phone'=>'0598123456', 'date_of_birth'=>'1988-10-20', 'gender'=>'female',
        ]));
        $intake->assertOK();
        $saved = json_decode($intake->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($saved['success']);
        $patient = (int) $saved['patient_id'];
        self::assertGreaterThan(0, $patient);
        self::assertNotSame($this->patient, $patient);
        $booking = $this->postFinance('/appointment/store', $this->payload([
            'patient_id'=>$patient, 'provider_user_id'=>$doctor, 'room_id'=>$room, 'appointment_date'=>date('Y-m-d'),
        ]));
        $booking->assertOK();
        $visit = json_decode($booking->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($visit['success'], $visit['code'] ?? '');
        $labels = require APPPATH . "Language/$locale/Studio.php";
        self::assertSame($labels['noticeAppointmentBooked'], $visit['message']);
        $db->table('inventory')->insert(['clinic_id'=>$clinic, 'item_name'=>'Synthetic supply', 'category'=>'supplies',
            'quantity'=>$handoff ? 1 : 5, 'unit'=>'pieces', 'min_quantity'=>1, 'unit_price'=>8, 'status'=>'active', 'created_by'=>$this->actor]);
        $item = (int) $db->insertID();
        $treatmentInput = [
            'patient_id'=>$patient, 'appointment_id'=>$visit['id'], 'source_schedule_revision'=>'0',
            'source_provider_user_id'=>$doctor, 'treating_user_id'=>$doctor, 'treatment_type'=>'comprehensive_oral_evaluation',
            'description'=>'Synthetic clinical workflow', 'start_date'=>date('Y-m-d'), 'estimated_duration'=>30,
            'procedure_intent'=>'start_now', 'usage_enabled'=>1, 'usage_date'=>date('Y-m-d'),
            'usage_items'=>[['item_id'=>$item,'quantity'=>2]], 'charge_enabled'=>1, 'charge_quantity'=>'1',
            'charge_unit_price'=>'100', 'charge_currency'=>'ILS', 'charge_status'=>'accepted',
            'charge_provider_type'=>'none',
        ];
        if ($handoff) {
            $this->postFinance('/treatment/store', $treatmentInput)->assertStatus(403);
            self::assertSame(0, $db->table('treatments')->where('clinic_id', $clinic)->countAllResults());
            $loginAs($doctor);
        }
        $this->postFinance('/treatment/store', $treatmentInput)->assertRedirectTo(base_url('appointment/' . $visit['id']));
        self::assertSame(0, $db->table('treatments')->where('clinic_id', $clinic)->countAllResults());
        $db->table('examinations')->insert([
            'clinic_id'=>$clinic, 'patient_id'=>$patient, 'appointment_id'=>$visit['id'], 'created_by'=>$treatmentAuthor,
            'examination_id'=>'EX-' . bin2hex(random_bytes(4)), 'examination_date'=>date('Y-m-d'),
            'examination_type'=>'follow_up', 'chief_complaint'=>'Synthetic visit', 'status'=>'pending',
        ]);
        $treatmentInput['examination_id'] = (int) $db->insertID();
        $this->postFinance('/treatment/store', $treatmentInput)->assertRedirect();
        $row = static function (string $table, array $where = []) use ($db, $clinic): array {
            $rows = $db->table($table)->where(['clinic_id'=>$clinic] + $where)->get()->getResultArray();
            self::assertCount(1, $rows, $table.' '.session()->getFlashdata('error'));
            return $rows[0];
        };
        $treatment = $row('treatments');
        self::assertSame($patient, (int) $treatment['patient_id']);
        self::assertSame($doctor, (int) $treatment['treating_user_id']);
        self::assertSame($treatmentAuthor, (int) $treatment['created_by']);
        $procedure = $row('clinical_procedures', ['treatment_id'=>$treatment['id']]);
        self::assertSame($patient, (int) $procedure['patient_id']);
        self::assertSame($treatmentAuthor, (int) $procedure['created_by']);
        self::assertSame($doctor, (int) $procedure['provider_user_id']);
        self::assertSame((int) $visit['id'], (int) $procedure['appointment_id']);
        $usage = $row('inventory_usage', ['treatment_id'=>$treatment['id']]);
        self::assertSame($treatmentAuthor, (int) $usage['recorded_by']);
        self::assertSame(16.0, (float) $usage['total_cost']);
        self::assertSame($handoff ? -1 : 3, (int) $row('inventory')['quantity']);
        $movement = $row('inventory_stock_movements', ['reference_type'=>'inventory_usage','reference_id'=>$usage['id']]);
        self::assertSame(-2, (int) $movement['quantity_change']);
        self::assertSame($handoff ? 1 : 5, (int) $movement['quantity_before']);
        self::assertSame($handoff ? -1 : 3, (int) $movement['quantity_after']);
        self::assertNull($movement['batch_id']);
        self::assertSame($treatmentAuthor, (int) $movement['created_by']);
        $cost = $row('finances', ['source_entity_type'=>'inventory_usage','source_entity_id'=>$usage['id']]);
        self::assertSame($treatmentAuthor, (int) $cost['created_by']);
        self::assertSame(16.0, (float) $cost['amount']);
        self::assertSame($patient, (int) $cost['patient_id']);
        self::assertSame($treatmentInput['examination_id'], (int) $treatment['examination_id']);
        $quote = $this->withSession(session()->get())->get("/patient/$patient/quotation");
        if ($handoff) {
            $quote->assertStatus(403);
        } else {
            $quote->assertOK();
            self::assertStringContainsString('100.00 ILS', $quote->getBody());
            self::assertStringContainsString(lang('Treatment.quotationScope'), html_entity_decode($quote->getBody()));
            self::assertStringNotContainsString('Synthetic clinical workflow', $quote->getBody());
        }
        $line = $row('clinical_charge_lines', ['treatment_id'=>$treatment['id']]);
        self::assertSame($treatmentAuthor, (int) $line['created_by']);
        self::assertSame($patient, (int) $line['patient_id']);
        self::assertSame((int) $line['id'], (int) $procedure['clinical_charge_line_id']);
        $invoiceInput = [
            'patient_id'=>$patient,'transaction_type'=>'invoice','currency'=>'ILS','exchange_rate'=>'1',
            'payment_method'=>'cash','service_type'=>'treatment','transaction_date'=>date('Y-m-d'),
            'description'=>'Synthetic linked invoice', 'clinical_charge_line_ids'=>[$line['id']],
            'provider_split_enabled'=>'1', 'provider_type'=>['user'], 'provider_user_id'=>[$doctor],
            'provider_split_mode'=>['percent'], 'provider_split_value'=>['20'], 'provider_mark_paid_now'=>['0'],
            'provider_earning_basis'=>['collected'],
        ];
        if ($handoff) {
            $this->postFinance('/finance/store', $invoiceInput)->assertStatus(403);
            self::assertSame(0, $db->table('finances')->where(['clinic_id'=>$clinic, 'transaction_type'=>'invoice'])->countAllResults());
            $loginAs($cashier);
            $this->postFinance('/treatment/store', $treatmentInput)->assertStatus(403);
            self::assertSame($treatment, $row('treatments'));
        }
        $this->postFinance('/finance/store', $invoiceInput)->assertRedirect();
        self::assertSame(0, $db->table('finances')->where(['clinic_id'=>$clinic, 'transaction_type'=>'invoice'])->countAllResults());
        $loginAs($treatmentAuthor);
        $path = '/treatment/' . $treatment['id'];
        $this->postFinance($path . '/complete', ['record_revision'=>$this->reviewedRevision($path, 'treatment-complete')])
            ->assertJSONFragment(['success'=>true]);
        self::assertSame('completed', $row('clinical_charge_lines')['status']);
        if ($this->db->tableExists('clinical_versions')) {
            $prior = $this->db->table('clinical_versions')->where(['clinic_id'=>$clinic, 'record_kind'=>'treatment',
                'record_id'=>$treatment['id'], 'changed_by'=>$treatmentAuthor])->orderBy('id','DESC')->get()->getRow('previous_json');
            self::assertSame($treatment['status'], json_decode($prior, true, 512, JSON_THROW_ON_ERROR)['status']);
        }
        $loginAs($cashier);
        if (!(new \App\Services\ProviderEarnings($db))->enabled()) {
            unset($invoiceInput['provider_earning_basis']);
        } elseif (!$db->tableExists('treatment_earning_terms')) {
            $this->creationRejection($this->postFinance('/finance/store', $invoiceInput), '/finance/create');
            self::assertSame(0, $db->table('finances')->where(['clinic_id'=>$clinic, 'transaction_type'=>'invoice'])->countAllResults());
            self::assertNull($row('clinical_charge_lines')['finance_id']);
            $invoiceInput['provider_split_mode'] = ['fixed'];
        }
        $this->postFinance('/finance/store', $invoiceInput)->assertRedirect();
        $invoice = $row('finances', ['transaction_type'=>'invoice']);
        self::assertSame($cashier, (int) $invoice['created_by']);
        self::assertSame((int) $invoice['id'], (int) $row('clinical_charge_lines')['finance_id']);
        self::assertSame(0.0, (float) $invoice['amount_paid']);
        self::assertSame(100.0, (float) $invoice['balance_due']);
        $invoiceId = (int) $invoice['id'];
        $config = config('InvoiceCorrections');
        $enabled = clone $config;
        $enabled->enabled = true;
        \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $enabled);
        try {
            $link = 'treatment/'.$treatment['id'];
            foreach (["/finance/$invoiceId", "/finance/$invoiceId/corrections"] as $document) {
                $page = $this->withSession(session()->get())->get($document);
                $page->assertOK();
                $html = html_entity_decode($page->response()->getBody());
                if ($handoff) self::assertStringNotContainsString('href="'.site_url($link), $html);
                else self::assertStringContainsString('href="'.site_url($link), $html);
                self::assertStringNotContainsString('name="destination_patient"', $html);
            }
        } finally {
            \CodeIgniter\Config\Factories::injectMock('config', 'InvoiceCorrections', $config);
        }
        if ($db->tableExists('clinical_versions')) {
            $loginAs($treatmentAuthor);
            $edit = $this->withSession(session()->get())->get($path.'/edit?amend=1');
            $edit->assertOK();
            self::assertSame(1, preg_match('~<form[^>]+action="[^"]+/amend".*?name="record_revision" value="([a-f0-9]{64})"~s',
                html_entity_decode($edit->response()->getBody()), $revision));
            $amend = ['description'=>'Corrected description after checkout', 'treatment_notes'=>'Corrected note',
                'record_revision'=>$revision[1], 'patient_id'=>$patient, 'compare_conflict'=>'1'];
            $evidence = fn()=>[$row('finances',['transaction_type'=>'invoice']),$row('clinical_charge_lines'),$row('inventory')];
            $before = $evidence();
            $this->postFinance($path.'/amend', ['charge_enabled'=>'1'] + $amend)->assertStatus(409);
            self::assertSame($treatment['treatment_description'], $row('treatments')['treatment_description']);
            $this->postFinance($path.'/amend', $amend)->assertRedirect();
            self::assertSame($amend['description'], $row('treatments')['treatment_description'], (string)session()->getFlashdata('error'));
            $this->postFinance($path.'/amend', ['description'=>'Outdated correction attempt'] + $amend)->assertStatus(409);
            self::assertSame($amend['description'], $row('treatments')['treatment_description']);
            self::assertSame($before, $evidence());
            $loginAs($cashier);
        }
        $paymentDate = date('Y-m-d');
        $settle = function (string $operation, int $id, string $path, string $amount, string $dateKey) use ($paymentDate, $loginAs, $cashier, $row): array {
            $loginAs($cashier);
            $context = $this->withSession(session()->get())->get('/finance/settlement-context?operation='.$operation.'&targets='.$id);
            $context->assertOK();
            $wire = json_decode($context->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
            $terms = ['amount'=>$amount, 'currency'=>'ILS', 'exchange_rate'=>'1', 'payment_method'=>'cash',
                'liquidity_account'=>'safe_cash', $dateKey=>$paymentDate]
                + array_intersect_key($wire, array_flip(['request_key','settlement_revision']));
            $results = [];
            foreach ([false, true] as $replay) {
                $response = $this->postFinance($path, $terms);
                $response->assertOK();
                $body = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
                self::assertTrue($body['success'], $operation);
                self::assertSame($replay, $body['request_replayed'], $operation);
                $results[] = $body['settlement_result'];
            }
            self::assertSame($results[0], $results[1]);
            self::assertSame($cashier, (int) $row('finance_settlement_requests', ['request_key'=>$wire['request_key']])['actor_id']);
            return $results[0]['receipts'];
        };
        $paid = $settle('payment', $invoiceId, '/finance/'.$invoiceId.'/payments', '100.00', 'payment_date');
        $invoice = $row('finances', ['transaction_type'=>'invoice']);
        $registered = $row('patients', ['email'=>$email]);
        self::assertSame($receptionist, (int) $registered['created_by']);
        self::assertSame($patient, (int) $registered['id']);
        self::assertSame($name, $registered['first_name']);
        if ($short) {
            foreach (['phone', 'date_of_birth', 'gender'] as $field) self::assertNull($registered[$field]);
        }
        $appointment = $row('appointments');
        self::assertSame($receptionist, (int) $appointment['created_by']);
        self::assertSame($doctor, (int) $appointment['provider_user_id']);
        self::assertSame((int) $visit['id'], (int) $appointment['id']);
        self::assertSame($patient, (int) $appointment['patient_id']);
        self::assertSame($patient, (int) $invoice['patient_id']);
        self::assertSame($invoiceId, (int) $invoice['id']);
        self::assertSame(0.0, (float) $invoice['balance_due']);
        self::assertSame(100.0, (float) $invoice['amount_paid']);
        $receipt = $row('finance_payments');
        self::assertSame($cashier, (int) $receipt['created_by']);
        self::assertSame([(int) $receipt['id']], array_map('intval', array_column($paid['finance'], 'id')));
        self::assertSame('payment', $receipt['type']);
        self::assertSame('ILS', $receipt['currency']);
        self::assertSame('cash', $receipt['payment_method']);
        self::assertSame($paymentDate, $receipt['payment_date']);
        self::assertSame((int) $invoice['id'], (int) $receipt['finance_id']);
        self::assertSame(100.0, (float) $receipt['amount']);
        $share = $row('provider_payouts', ['finance_id'=>$invoice['id']]);
        self::assertSame($cashier, (int) $share['created_by']);
        self::assertSame($doctor, (int) $share['provider_user_id']);
        self::assertSame($invoiceInput['provider_split_mode'][0], $share['split_mode']);
        self::assertSame(20.0, (float) $share['provider_share_amount']);
        $payout = $settle('provider_payment', (int) $share['id'], '/finance/payouts/'.$share['id'].'/payments', '20.00', 'paid_date');
        self::assertSame(0.0, (float) $row('provider_payouts')['provider_balance_due']);
        $providerReceipt = $row('provider_payout_payments', ['provider_payout_id'=>$share['id']]);
        self::assertSame($cashier, (int) $providerReceipt['created_by']);
        self::assertSame([(int) $providerReceipt['id']], array_map('intval', array_column($payout['provider'], 'id')));
        self::assertSame($paymentDate, $providerReceipt['paid_date']);
        self::assertSame('cash', $providerReceipt['payment_method']);
        self::assertSame(20.0, (float) $providerReceipt['amount']);
        if ($db->tableExists('clinical_versions')) {
            $replacement = $this->visitStaff('Dentist', [], isDoctor:true);
            if ($handoff) $db->table('clinical_procedures')->where(['clinic_id'=>$clinic,'treatment_id'=>$treatment['id']])
                ->update(['tooth_numbers'=>'21,22']);
            $loginAs($treatmentAuthor);
            $form = $this->withSession(session()->get())->get($path.'/edit?amend=1');
            $form->assertOK();
            $form->assertSee(lang('ClinicalReview.textEffect'));
            if ($handoff) {
                $form->assertDontSee(lang('ClinicalReview.paidSharesPreserved'));
                self::assertStringNotContainsString('name="tooth_number"', $form->response()->getBody());
            } else {
                $form->assertSee(lang('Treatment.already_billed'));
                $form->assertSee(lang('ClinicalReview.paidSharesPreserved'));
            }
            self::assertSame(1, preg_match('~<form[^>]+action="[^"]+/amend".*?name="record_revision" value="([a-f0-9]{64})"~s',
                html_entity_decode($form->response()->getBody()), $version));
            $clinical = ['record_revision'=>$version[1], 'original_patient_id'=>(string)$patient,
                'original_treating_user_id'=>(string)$doctor, 'treating_user_id'=>(string)$replacement,
                'treatment_type'=>'adult_prophylaxis','tooth_number'=>'21'] + $amend;
            $linked = fn()=>[$evidence(),$row('provider_payouts'),$row('provider_payout_payments'),$row('finance_payments'),$row('appointments')];
            $paidEvidence = $linked();
            if ($handoff) {
                $this->postFinance($path.'/amend', $clinical)->assertStatus(409);
                self::assertSame($doctor, (int)$row('clinical_procedures')['provider_user_id']);
                unset($clinical['tooth_number']);
            }
            $this->postFinance($path.'/amend', ['treating_user_id'=>'99999999'] + $clinical)->assertRedirect();
            self::assertSame($doctor, (int)$row('clinical_procedures')['provider_user_id']);
            $this->postFinance($path.'/amend', $clinical)->assertRedirect();
            self::assertSame($replacement, (int)$row('treatments')['treating_user_id'], (string)session()->getFlashdata('error'));
            $procedureAfter = $row('clinical_procedures');
            self::assertSame($replacement, (int)$procedureAfter['provider_user_id']);
            self::assertSame($handoff ? '21,22' : '21', $procedureAfter['tooth_numbers']);
            self::assertSame(\App\Libraries\TreatmentCatalog::nameFor('adult_prophylaxis'), $procedureAfter['procedure_name']);
            $prior = $db->table('clinical_versions')->where(['clinic_id'=>$clinic,'record_kind'=>'treatment',
                'record_id'=>$treatment['id'],'changed_by'=>$treatmentAuthor])->orderBy('id','DESC')->get()->getRow('previous_json');
            $prior = json_decode($prior,true,512,JSON_THROW_ON_ERROR);
            self::assertSame($doctor,(int)$prior['treating_user_id']);
            self::assertSame($doctor,(int)$prior['procedure']['provider_user_id']);
            if ($handoff) self::assertSame('21,22',$prior['procedure']['tooth_numbers']);
            self::assertSame($treatment['treatment_type'],$prior['treatment_type']);
            self::assertSame($paidEvidence, $linked());
            $loginAs($cashier);
        }
        if ($handoff) {
            // The paid handoff already has real stock movements, a receipt and settled provider compensation.
            $loginAs($treatmentAuthor);
            $examId = $treatmentInput['examination_id'];
            self::assertTrue($db->table('examinations')->where(['clinic_id'=>$clinic,'id'=>$examId])
                ->update(['status'=>'completed']));
            $this->markVisitAndCheckOriginals($examId,$treatmentAuthor);
            // The original operator cases cover corrections and payroll for a doctor without a login.
            return;
        }

        $context = new \App\Services\ClinicalAppointmentContextService($db);
        self::assertTrue($context->billed($clinic,'treatment',(int) $treatment['id']));
        $db->transBegin();
        try {
            $context->correction($clinic,'treatment',(int) $treatment['id'],$treatment,[
                'treating_user_id'=>(string) $this->providers[1], 'original_treating_user_id'=>(string) $doctor,
            ]);
            self::fail('Invoiced treatment allowed clinician changes');
        } catch (\DomainException $e) {
            self::assertSame(lang('DoctorScheduleSettings.billedDoctor'), $e->getMessage());
        } finally {
            $db->transRollback();
        }

        $ops = config('ClinicOperations');
        $prior = $ops->employeeSalaryPayees;
        $ops->employeeSalaryPayees = true;
        try {
            foreach (['view','edit'] as $action) {
                $permission = $db->table('permissions')->where(['module'=>'users','action'=>$action])->get()->getRow('id');
                $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$permission,'granted'=>1]);
            }
            $this->login($locale);
            $profile = new \App\Services\DoctorWorkspace($db);
            self::assertTrue($profile->linkEmployee($clinic,$doctor,null,$this->actor));
            $employee = $row('clinic_doctor_employees')['employee_id'];
            $this->postFinance('/finance/expenses/store', [
                'employee_id'=>(string) $employee, 'employee_request_key'=>bin2hex(random_bytes(16)),
                'expense_category'=>'salaries','currency'=>'ILS','exchange_rate'=>'1','amount_original'=>'800.00',
                'payment_status'=>'partial','payment_method'=>'cash','amount_paid'=>'250.00',
                'paid_date'=>date('Y-m-d'),'transaction_date'=>date('Y-m-d'),
            ])->assertRedirect();
            $salary=$profile->read($clinic,$doctor,'finance',1)['payroll']['summary'];
            self::assertCount(1,$salary);
            self::assertSame(250.0,(float) $salary[0]['paid']);
            self::assertSame(550.0,(float) $salary[0]['outstanding']);
            self::assertSame('ILS', $salary[0]['currency']);
            $staff = $this->staffFinanceTotals($doctor);
            self::assertSame([
                lang('DoctorScheduleSettings.paid', [], $locale)=>['250.00 ILS'],
                lang('DoctorScheduleSettings.outstanding', [], $locale)=>['550.00 ILS'],
                lang('Finance.providerShare', [], $locale)=>['20.00 ILS'],
                lang('Finance.paidToProvider', [], $locale)=>['20.00 ILS'],
                lang('Finance.providerPayable', [], $locale)=>['0.00 ILS'],
                lang('Finance.providerPayoutCount', [], $locale)=>['1'],
            ], $staff);
            $read = new \App\Services\FinanceStatementReadService($db);
            $today = date('Y-m-d');
            $statement = $read->statement($clinic, 'employee', (int) $employee, $today, $today, 'ILS', page: 1);
            self::assertSame(550.0, $statement['totals']['ILS']['closing']);
            self::assertSame([250.0], array_column($statement['events'], 'amount_base'));
            self::assertSame([$today], array_column($statement['events'], 'report_date'));
            self::assertSame(800.0, (float) $salary[0]['outstanding'] + (float) $salary[0]['paid']);
            $provider = $read->statement($clinic, 'provider', $doctor, $today, $today, 'ILS', page: 1);
            self::assertSame([20.0], array_column($provider['events'], 'amount_original'));
            self::assertSame([$today], array_column($provider['events'], 'report_date'));
            $this->changeBaseToUsd();
            $changed = $read->statement($clinic, 'employee', (int) $employee, '', '9999-12-31', 'USD', true, 1);
            self::assertSame(['ILS'], array_keys($changed['totals']));
            self::assertSame(550.0, $changed['totals']['ILS']['closing']);
            self::assertSame([], $changed['current_settlements']);
            self::assertSame($salary, $profile->read($clinic,$doctor,'finance',1)['payroll']['summary']);
            // Simulate a legacy payroll document without a recorded unit or a setting in effect at booking.
            $salaryId = $row('finance_employee_payees')['finance_id'];
            $auditKey = ['clinic_id'=>$clinic, 'entity_type'=>'finance', 'entity_id'=>$salaryId, 'action'=>'create'];
            $metadata = $db->table('activity_logs')->where($auditKey)->get()->getRow('metadata');
            $setting = ['clinic_id'=>$clinic, 'setting_key'=>'currency'];
            $changedAt = $db->table('settings')->where($setting)->get()->getRow('updated_at');
            $db->table('activity_logs')->where($auditKey)->update(['metadata'=>'{}']);
            $db->table('settings')->where(['clinic_id'=>$clinic, 'setting_key'=>'currency'])
                ->update(['updated_at'=>'2099-01-01 00:00:00']);
            $unproved = $read->statement($clinic, 'employee', (int) $employee, '', '9999-12-31', 'USD', true, 1);
            self::assertSame(['UNKNOWN'=>['opening'=>null, 'movement'=>null, 'closing'=>null]], $unproved['totals']);
            self::assertSame([], $unproved['current_settlements']);
            self::assertSame([['currency'=>'UNKNOWN', 'paid'=>null, 'outstanding'=>null]],
                $profile->read($clinic,$doctor,'finance',1)['payroll']['summary']);
            self::assertSame(20.0,(float) $row('provider_payout_payments')['amount']);
            self::assertSame(0.0,(float) $row('provider_payouts')['provider_balance_due']);

            // Restore this fixture's actual booking evidence, then record a second salary in the new unit.
            $db->table('activity_logs')->where($auditKey)->update(['metadata'=>$metadata]);
            $db->table('settings')->where($setting)->update(['updated_at'=>$changedAt]);
            $this->login($locale);
            $this->postFinance('/finance/expenses/store', [
                'employee_id'=>(string) $employee, 'employee_request_key'=>bin2hex(random_bytes(16)),
                'expense_category'=>'salaries', 'currency'=>'USD', 'exchange_rate'=>'1', 'amount_original'=>'62.50',
                'payment_status'=>'pending', 'transaction_date'=>$today,
            ])->assertRedirect();
            $usdSalary = $db->table('finances')->where([
                'clinic_id'=>$clinic, 'expense_category'=>'salaries', 'currency'=>'USD',
            ])->get()->getResultArray();
            self::assertCount(1, $usdSalary, 'The second salary must be posted in USD.');
            self::assertSame('pending', $usdSalary[0]['payment_status']);
            self::assertSame(62.50, (float) $usdSalary[0]['balance_due']);
            $both = $read->statement($clinic, 'employee', (int) $employee, '', '9999-12-31', 'USD', true, 1);
            self::assertCount(2, $both['totals']);
            self::assertSame(550.0, $both['totals']['ILS']['closing']);
            self::assertSame(62.5, $both['totals']['USD']['closing']);
            $mixed = $this->staffFinanceTotals($doctor);
            foreach (['paid' => '0.00 USD', 'outstanding' => '62.50 USD'] as $key => $usd) {
                $label = lang('DoctorScheduleSettings.' . $key, [], $locale);
                $staff[$label][] = $usd;
                sort($staff[$label]);
                sort($mixed[$label]);
            }
            self::assertSame($staff, $mixed, 'Each salary currency and the original ILS provider share must remain separate.');
        } finally {
            $ops->employeeSalaryPayees = $prior;
        }
    }

    private function stockSupplier(): array
    {
        $db = $this->db;
        foreach (['view', 'edit'] as $action) {
            $inventoryAccess = $db->table('permissions')->where(['module' => 'inventory', 'action' => $action])->get()->getRow('id');
            $db->table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $inventoryAccess, 'granted' => 1]);
        }
        $this->login();
        $db->table('suppliers')->insert(['clinic_id' => $this->clinic, 'name' => 'Synthetic bill supplier', 'is_active' => 1]);
        $supplier = (int) $db->insertID();
        $db->table('inventory')->insert([
            'clinic_id' => $this->clinic, 'item_name' => 'Synthetic receipt stock', 'category' => 'supplies',
            'quantity' => 0, 'unit' => 'pieces', 'min_quantity' => 1, 'unit_price' => 8,
            'status' => 'active', 'created_by' => $this->actor,
        ]);
        $item = (int) $db->insertID();
        return [$item, $supplier];
    }

    #[\PHPUnit\Framework\Attributes\TestWith([125,'1000.00','400.00','600.00','8.00'])]
    #[\PHPUnit\Framework\Attributes\TestWith([3,'100.00','40.00','60.00','33.33'])]
    #[\PHPUnit\Framework\Attributes\TestWith([3,'100.01','40.00','60.01','33.34'])]
    #[\PHPUnit\Framework\Attributes\TestWith([3,'100.00','40.00','60.00','33.33','bank_transfer'])]
    #[\PHPUnit\Framework\Attributes\TestWith([3,'100.01','40.00','60.01','33.34','card'])]
    public function testPurchaseCommitsStockBillAndPaymentTogetherOnce(int $units, string $total, string $paid, string $due, string $unitPrice, string $method = 'cash'): void
    {
        [$item,$supplier] = $this->stockSupplier();
        $db = $this->db;
        $stock = ['clinic_id'=>$this->clinic, 'inventory_id'=>$item];
        try {
            $get = $this->withSession()->withHeaders([])->get('finance/expenses/create?purchase_item='.$item);
            $get->assertOK();
            $doc = new \DOMDocument();
            $doc->loadHTML($get->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            $xpath = new \DOMXPath($doc);
            $terms = ['purchase_quantity'=>(string)$units, 'supplier_id'=>(string) $supplier, 'expense_category'=>'inventory_purchase',
                'payment_status'=>'partial','amount_original'=>$total,'amount_paid'=>$paid,'payment_method'=>$method,'liquidity_account'=>$method === 'cash' ? 'safe_cash' : 'bank',
                'paid_date'=>'2026-12-02','transaction_date'=>'2026-12-01','currency'=>'ILS','exchange_rate'=>'1'];
            foreach (['purchase_item','purchase_revision','creation_identity','request_key'] as $field) {
                $terms[$field] = $xpath->query("//input[@name='$field']")->item(0)->getAttribute('value');
            }
            self::assertSame((string)$item,$terms['purchase_item']);
            $url = 'finance/expenses/store';
            $count = fn () => $db->table('inventory_stock_movements')->where($stock)->countAllResults();
            $this->postFinance($url,['purchase_quantity'=>'0']+$terms)->assertRedirect();
            self::assertSame(0, $count());
            foreach ([FailedPurchaseCommit::class, FinalizedExpenseCommitFault::class] as $controller) {
                $this->withRoutes([['post', $url, '\\'.$controller.'::storeExpense',
                    ['filter'=>['auth','tenant','subscription','permission:finance,create']]]]);
                $retry = $this->retryLocation($this->postFinance($url,$terms), '/finance/expenses/create');
                $this->withRoutes(null);
                $committed = $controller === FailedPurchaseCommit::class ? 0 : 1;
                self::assertSame($committed, $count());
                foreach (['finances','finance_payments'] as $table) {
                    self::assertSame($committed, $db->table($table)->where('clinic_id',$this->clinic)->countAllResults());
                }
                self::assertSame($units * $committed, (int)$db->table('inventory')
                    ->where(['clinic_id'=>$this->clinic,'id'=>$item])->get()->getRow('quantity'));
                if ($committed) {
                    $db->table('inventory')->where(['clinic_id'=>$this->clinic,'id'=>$item])->update(['status'=>'inactive']);
                }
                $page = $this->retryPage($retry);
                $doc->loadHTML($page, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                $form = new \DOMXPath($doc);
                foreach ($terms as $name => $original) {
                    $control = $form->query("//input[@name='$name' and not(@disabled)] | //select[@name='$name' and not(@disabled)]/option[@selected]");
                    self::assertCount(1, $control, $name);
                    $value = $control->item(0)->getAttribute('value');
                    self::assertEquals($original, $value, $name);
                    $terms[$name] = $value;
                }
            }
            $this->postFinance($url,$terms)->assertRedirect();
            $this->postFinance($url,['purchase_quantity'=>'100']+$terms)->assertStatus(409);
            self::assertSame(1,$count());
            $movement = $db->table('inventory_stock_movements')->where($stock)->get()->getRowArray();
            self::assertSame($units,(int)$movement['quantity_after']);
            self::assertSame($unitPrice,$movement['unit_cost']);
            self::assertSame($total,$movement['total_cost']);
            $bills = (new \App\Models\FinanceModel($db))->stockReceiptBills($this->clinic, (int)$movement['id']);
            self::assertCount(1, $bills);
            $bill = $db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$bills[0]['id']])->get()->getRowArray();
            self::assertSame($supplier,(int)$bill['supplier_id']);
            self::assertSame($total,$bill['total_amount']);
            self::assertSame($due,$bill['balance_due']);
            self::assertSame([$paid],array_column($db->table('finance_payments')
                ->where(['clinic_id'=>$this->clinic,'finance_id'=>$bill['id']])->get()->getResultArray(),'amount'));
            $account = $terms['liquidity_account'];
            self::assertSame($account, $db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'finance_id'=>$bill['id']])->get()->getRow('liquidity_account'));
            if ($method !== 'cash') {
                $this->setting('finance_auto_post_inventory_cogs', 1);
                \Config\Services::resetSingle('settings');
                $db->table('inventory')->where(['clinic_id'=>$this->clinic,'id'=>$item])->update(['status'=>'active']);
                $usage = new \App\Services\InventoryUsageService($db);
                foreach ([1=>'33.34', 2=>$total === '100.00' ? '66.66' : '66.67'] as $quantity=>$expected) {
                    $result = $usage->record($this->clinic, ['usage_date'=>date('Y-m-d'),
                        'items'=>[['item_id'=>$item,'quantity'=>$quantity]]], $this->actor);
                    self::assertTrue($result['success']);
                    self::assertSame($expected, $db->table('finances')->where(['clinic_id'=>$this->clinic,
                        'source_entity_type'=>'inventory_usage','source_entity_id'=>$result['usage_id']])->get()->getRow('total_amount'));
                    self::assertSame($expected, $db->table('inventory_stock_movements')->where($stock + [
                        'reference_type'=>'inventory_usage','reference_id'=>$result['usage_id']])->get()->getRow('total_cost'));
                }
            } elseif ($units === 3) {
                $db->table('inventory')->where(['clinic_id'=>$this->clinic,'id'=>$item])->update(['status'=>'active']);
                $service = new \App\Services\InventoryMovementService($db);
                $parts = [];
                foreach ([1, 2] as $quantity) {
                    $result = $service->correct($this->clinic, $item, [
                        'source_movement_id'=>$movement['id'], 'adjustment'=>$quantity, 'correction_reason'=>'quantity',
                        'record_revision'=>$this->reviewedForm("/inventory/$item", 'receive')['record_revision'],
                    ]);
                    $parts[] = $db->table('inventory_stock_movements')->where($stock + ['id'=>$result['movement_id']])->get()->getRow('total_cost');
                }
                self::assertSame(['33.34', $total === '100.00' ? '66.66' : '66.67'], $parts);
                self::assertSame(0, $result['new_quantity']);
            }
        } finally {
            $this->withRoutes(null);
            $db->table('inventory_stock_movements')->where($stock)->delete();
            $db->table('inventory')->where(['clinic_id'=>$this->clinic,'id'=>$item])->delete();
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testReturnedAndUsedPurchaseUnitsShareRemainderWithReceiptCorrections(bool $missing): void
    {
        [$item] = $this->stockSupplier();
        $stock = new \App\Services\InventoryStockService($this->db);
        $revision = fn () => $this->reviewedForm("/inventory/$item", 'receive')['record_revision'];
        $receipt = $stock->receive($this->clinic, $item, 3, null, $revision(), '', 'ILS', purchaseCents:10000);
        $service = new \App\Services\InventoryMovementService($this->db);
        $correct = fn ($id, $reason) => $service->correct($this->clinic, $item, [
            'source_movement_id'=>$id, 'adjustment'=>1, 'correction_reason'=>$reason, 'record_revision'=>$revision(),
        ]);
        $use = fn ($quantity) => (new \App\Services\InventoryUsageService($this->db))->record($this->clinic,
            ['usage_date'=>date('Y-m-d'), 'items'=>[['item_id'=>$item,'quantity'=>$quantity]]], $this->actor);
        $first = $use(1);
        self::assertSame(33.34, $first['total_cost']);
        $movement = $this->db->table('inventory_stock_movements')->where(['clinic_id'=>$this->clinic,
            'inventory_id'=>$item,'reference_type'=>'inventory_usage','reference_id'=>$first['usage_id']])->get()->getRow('id');
        if ($missing) {
            $this->db->table('inventory_stock_movements')->where(['clinic_id'=>$this->clinic,'id'=>$movement])->update(['total_cost'=>null]);
            self::assertSame(66.66, $use(2)['total_cost']);
            return;
        }
        $correct($movement, 'unused');
        self::assertSame(66.67, $use(2)['total_cost']);
        $last = $correct($receipt['movement_id'], 'quantity');
        self::assertSame(0, $last['new_quantity']);
        self::assertSame(33.33, $last['total_cost']);
    }

    public function testStockReceiptBillHandoffDoesNotCreateDuplicateDocuments(): void
    {
        $db = $this->db;
        [$item, $supplier] = $this->stockSupplier();
        $receive = function (int $quantity = 3) use ($item): int {
            $delivery = ['quantity' => $quantity, 'unit_cost' => 8] + $this->reviewedForm("/inventory/$item", 'receive');
            try {
                $result = $this->withBody(json_encode($delivery))->withSession(session()->get())
                    ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'X-CSRF-TOKEN' => service('security')->getHash()])
                    ->post("/inventory/$item/receive");
                $result->assertOK();
                $received = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);
                self::assertTrue($received['success']);
                return (int) $received['movement_id'];
            } finally {
                $this->withBody('')->withHeaders([]);
            }
        };
        try {
            $bill = [
                'supplier_id' => (string) $supplier,
                'counterparty_name' => 'Synthetic bill supplier', 'expense_category' => 'inventory_purchase',
                'amount_original' => '24.00', 'currency' => 'ILS', 'exchange_rate' => '1',
                'transaction_date' => '2026-12-01',
            ];
            $this->assertUnpaidStockBillSettlement($item, $receive(), $bill);

            // A second delivery of the same item has its own bill and initial payment, even if confirmation is lost.
            $receipt = $receive(125);
            $terms = [
                'stock_receipt' => (string) $receipt, 'payment_status' => 'partial',
                'amount_original' => '1000.00', 'amount_paid' => '400.00', 'payment_method' => 'cash', 'paid_date' => '2026-12-02',
            ] + $bill;
            $this->withRoutes([['post', 'finance/expenses/store',
                '\\Tests\\unit\\FinalizedExpenseCommitFault::storeExpense',
                ['filter' => ['auth', 'tenant', 'subscription', 'permission:finance,create']]]]);
            try {
                $uncertain = $this->postFinance('/finance/expenses/store', $terms);
                $uncertain->assertRedirect();
                self::assertStringContainsString('?stock_receipt=' . $receipt, $uncertain->response()->getHeaderLine('Location'));
                self::assertSame(lang('Finance.receiptBillUnconfirmed'), $this->creationRejection($uncertain, '/finance/expenses/create')['error']);
            } finally {
                $this->withRoutes(null);
            }
            $this->postFinance('/finance/expenses/store', $terms)->assertRedirect();
            self::assertSame(409, $this->postFinance('/finance/expenses/store', ['amount_original' => '999.00'] + $terms)->response()->getStatusCode());
            $bills = (new \App\Models\FinanceModel($db))->stockReceiptBills($this->clinic, $receipt);
            self::assertCount(1, $bills);
            $get = $this->withSession(session()->get())->get('/finance/expenses/create?stock_receipt=' . $receipt);
            $get->assertRedirect();
            self::assertStringContainsString('/finance/' . $bills[0]['id'], (string) $get->response()->getHeaderLine('Location'));
            self::assertSame(409, $this->postFinance('/finance/expenses/store', ['amount_paid' => '9.00'] + $terms)->response()->getStatusCode());
            $receipts = $db->table('finance_payments')->where([
                'clinic_id' => $this->clinic, 'finance_id' => $bills[0]['id'],
            ])->get()->getResultArray();
            self::assertCount(1, $receipts);
            self::assertSame(400.0, (float) $receipts[0]['amount']);
            $stored = $db->table('finances')->where(['clinic_id'=>$this->clinic, 'id'=>$bills[0]['id']])->get()->getRowArray();
            self::assertSame('1000.00', $stored['total_amount']);
            self::assertSame('600.00', $stored['balance_due']);
            self::assertSame(128, (int) $db->table('inventory')->where(['clinic_id'=>$this->clinic, 'id'=>$item])->get()->getRow('quantity'));
            self::assertSame('2026-12-02', $receipts[0]['payment_date']);
        } finally {
            $db->table('inventory_stock_movements')->where(['clinic_id' => $this->clinic, 'inventory_id' => $item])->delete();
            $db->table('inventory')->where(['clinic_id' => $this->clinic, 'id' => $item])->delete();
        }
    }

    private function assertUnpaidStockBillSettlement(int $item, int $receipt, array $bill): void
    {
        $db = $this->db;
        $clinic = $this->clinic;
        $supplier = (int) $bill['supplier_id'];
        $only = static function (string $table) use ($db, $clinic): array {
            $rows = $db->table($table)->where('clinic_id', $clinic)->get()->getResultArray();
            self::assertCount(1, $rows, $table);
            return $rows[0];
        };
        $page = function (string $path): string {
            $result = $this->withSession(session()->get())->withHeaders([])->get($path);
            $result->assertOK();
            return html_entity_decode($result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        };
        $movement = $only('inventory_stock_movements');
        self::assertSame($receipt, (int) $movement['id']);
        self::assertSame($item, (int) $movement['inventory_id']);
        self::assertSame('receive_stock', $movement['movement_type']);
        self::assertSame(3, (int) $movement['quantity_change']);
        self::assertSame(3, (int) $only('inventory')['quantity']);
        self::assertSame(8.0, (float) $movement['unit_cost']);
        self::assertSame(24.0, (float) $movement['total_cost']);
        foreach (['finances', 'finance_payments'] as $table) {
            self::assertSame(0, $db->table($table)->where('clinic_id', $clinic)->countAllResults());
        }

        $source = "/inventory/$item?received=$receipt";
        $handoff = "/finance/expenses/create?stock_receipt=$receipt";
        self::assertStringContainsString($handoff, $page($source));
        self::assertStringContainsString('name="stock_receipt" value="' . $receipt . '"', $page($handoff));
        $terms = ['stock_receipt' => (string) $receipt, 'payment_status' => 'pending'] + $bill;
        $this->postFinance('/finance/expenses/store', $terms)->assertRedirect();
        $open = $only('finances');
        $id = (int) $open['id'];
        self::assertSame('expense', $open['transaction_type']);
        self::assertSame('inventory_purchase', $open['expense_category']);
        self::assertSame('inventory_receive', $open['source_entity_type']);
        self::assertSame($receipt, (int) $open['source_entity_id']);
        self::assertSame($supplier, (int) $open['supplier_id']);
        self::assertSame('2026-12-01', $open['transaction_date']);
        self::assertSame('ILS', $open['currency']);
        self::assertSame(1.0, (float) $open['exchange_rate']);
        self::assertSame((float) $movement['total_cost'], (float) $open['amount_original']);
        self::assertSame(24.0, (float) $open['total_amount']);
        self::assertSame('pending', $open['payment_status']);
        self::assertSame(0.0, (float) $open['amount_paid']);
        self::assertSame(24.0, (float) $open['balance_due']);
        self::assertNull($open['paid_date']);
        self::assertSame(0, $db->table('finance_payments')->where('clinic_id', $clinic)->countAllResults());
        $before = $page("/inventory/suppliers/$supplier");
        self::assertStringContainsString('data-supplier-pay="' . $id . '"', $before);
        self::assertStringContainsString('data-balance="24.00"', $before);

        $context = $this->withSession(session()->get())->get("/finance/settlement-context?operation=payment&targets=$id");
        $context->assertOK();
        $wire = json_decode($context->getJSON(), true, 512, JSON_THROW_ON_ERROR)['context'];
        self::assertSame('24.00', $wire['facts']['due']);
        $payment = [
            'amount' => '10.00', 'currency' => 'ILS', 'exchange_rate' => '1', 'payment_date' => '2026-12-02',
            'payment_method' => 'cash', 'liquidity_account' => 'safe_cash',
            'request_key' => $wire['request_key'], 'settlement_revision' => $wire['settlement_revision'],
        ];
        $results = [];
        foreach ([false, true] as $replay) {
            $response = $this->postFinance("/finance/$id/payments", $payment);
            $response->assertOK();
            $body = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($body['success']);
            self::assertSame($replay, $body['request_replayed']);
            $results[] = $body['settlement_result'];
        }
        self::assertSame($results[0], $results[1]);
        $request = $only('finance_settlement_requests');
        self::assertSame($wire['request_key'], $request['request_key']);
        self::assertSame($this->actor, (int) $request['actor_id']);
        self::assertSame($results[0], json_decode($request['result_json'], true, 512, JSON_THROW_ON_ERROR));
        $retry = $this->postFinance('/finance/expenses/store', $terms);
        $retry->assertRedirect();
        self::assertStringEndsWith("/finance/$id", parse_url($retry->response()->getHeaderLine('Location'), PHP_URL_PATH));
        $partial = $only('finances');
        $paid = $only('finance_payments');
        $paymentId = (int) $paid['id'];
        self::assertSame([$paymentId], array_map('intval', array_column($results[0]['receipts']['finance'], 'id')));
        self::assertSame($id, (int) $paid['finance_id']);
        self::assertSame($this->actor, (int) $paid['created_by']);
        self::assertSame('payment', $paid['type']);
        self::assertSame('2026-12-02', $paid['payment_date']);
        self::assertSame('cash', $paid['payment_method']);
        self::assertSame('safe_cash', $paid['liquidity_account']);
        self::assertSame('ILS', $paid['currency']);
        self::assertSame(1.0, (float) $paid['exchange_rate']);
        self::assertSame(10.0, (float) $paid['amount_original']);
        self::assertSame(10.0, (float) $paid['amount']);
        self::assertSame($id, (int) $partial['id']);
        self::assertSame('partial', $partial['payment_status']);
        self::assertSame((float) $paid['amount'], (float) $partial['amount_paid']);
        self::assertSame(14.0, (float) $partial['balance_due']);
        self::assertSame((float) $movement['total_cost'], (float) $paid['amount'] + (float) $partial['balance_due']);
        self::assertSame($movement, $only('inventory_stock_movements'));

        $detail = $page("/finance/$id");
        self::assertStringContainsString($source, $detail);
        self::assertStringContainsString('id="receipt-' . $paymentId . '"', $detail);
        $after = $page("/inventory/suppliers/$supplier");
        self::assertStringContainsString('data-balance="14.00"', $after);
        $cards = explode('class="supplier-payments">', $after)[1];
        self::assertSame(1, substr_count($cards, '<article>'));
        self::assertStringContainsString($open['transaction_id'], $cards);
        self::assertStringContainsString('10.00 ILS', $cards);
        self::assertStringContainsString($paid['payment_date'], $cards);

        $date = $paid['payment_date'];
        $statement = (new \App\Services\FinanceStatementReadService($db))->statement($clinic, 'supplier', $supplier, $date, $date, 'ILS');
        self::assertSame([$id], array_column($statement['rows'], 'finance_id'));
        self::assertSame(['opening' => 24.0, 'movement' => -10.0, 'closing' => 14.0], $statement['totals']['ILS']);
        $history = $page("/finance/statements?kind=supplier&account=$supplier&start_date=$date&end_date=$date");
        self::assertStringContainsString($open['transaction_id'] . ' / EXP-' . $paymentId, $history);
        self::assertStringContainsString('-10.00 ILS', $history);
        $cash = (new \App\Services\FinanceCashReadService($db))->ledger($clinic, $open['transaction_date'], $date);
        self::assertCount(1, $cash['rows']);
        self::assertSame($cash['rows'], $statement['events']);
        $event = $cash['rows'][0];
        self::assertSame('expense_settlement', $event['event_source']);
        self::assertSame($id, $event['finance_id']);
        self::assertSame($paymentId, $event['id']);
        self::assertSame($date, $event['report_date']);
        self::assertSame($paid['liquidity_account'], $event['liquidity_account']);
        self::assertSame($paid['currency'], $event['currency']);
        self::assertSame('ILS', $event['base_currency']);
        self::assertSame(-(float) $paid['amount'], $event['signed_amount_base']);
        self::assertSame((float) $paid['amount'], $cash['summary']['outflow_total']);

        // Reopen both days after replay. The payment must not move back to the bill date.
        foreach ([[$open['transaction_date'], 0.0, 24.0], [$date, 10.0, 14.0]] as [$day, $outflow, $due]) {
            $response = $this->withSession(session()->get())->get("/finance/stats?start_date=$day&end_date=$day");
            $response->assertOK();
            $stats = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertNotNull($stats['money_paid']);
            self::assertSame($outflow, (float) $stats['money_paid']);
            self::assertSame($due, (float) $stats['outstanding_payables_balance']);
        }
    }

    public function testUndatedExpenseIsUnknownAcrossWindowsUntilDatedOrSuperseded(): void
    {
        $db = $this->db;
        $base = ['clinic_id'=>$this->clinic, 'transaction_type'=>'expense', 'amount'=>100, 'total_amount'=>100,
            'amount_original'=>100, 'currency'=>'ILS', 'exchange_rate'=>1, 'payment_method'=>'cash',
            'payment_status'=>'partial', 'amount_paid'=>30, 'balance_due'=>70, 'service_type'=>'other',
            'transaction_date'=>'2026-01-31', 'created_at'=>'2026-01-31 09:00:00', 'created_by'=>$this->actor];
        $db->table('finances')->insert(['transaction_id'=>'C'.bin2hex(random_bytes(6))] + $base);
        $id = (int) $db->insertID();
        $db->table('finances')->insert(['transaction_id'=>'C'.bin2hex(random_bytes(6)), 'transaction_type'=>'payment',
            'transaction_date'=>'2026-02-01', 'paid_date'=>'2026-02-01'] + $base);
        $db->table('finances')->insert(['transaction_id'=>'C'.bin2hex(random_bytes(6)), 'source_entity_type'=>'inventory_usage',
            'source_entity_id'=>98765, 'expense_category'=>'inventory_cogs'] + $base);
        $model = new \App\Models\FinanceModel($db);
        $feb = [$this->clinic, '2026-02-01', '2026-02-28'];
        $jan = [$this->clinic, '2026-01-01', '2026-01-31'];
        foreach ([$jan, $feb] as $window) {
            $stats = $model->getFinanceStatsByClinic(...$window);
            foreach (['total_expenses', 'net_income', 'average_transaction'] as $field) {
                self::assertNull($stats[$field]);
            }
        }
        self::assertSame(100.0, $stats['total_revenue']);
        $cash = new \App\Services\FinanceCashReadService($db);
        $ledger = $cash->ledger(...$feb);
        self::assertNotContains($id, array_column($ledger['rows'], 'finance_id'));
        $controller = (new \ReflectionClass(\App\Controllers\Finance::class))->newInstanceWithoutConstructor();
        $csv = new \ReflectionMethod($controller, 'generateLedgerCSVContent');
        $output = implode('', iterator_to_array($csv->invoke($controller, $ledger['rows'], $feb[1], $feb[2], $ledger['summary']['undated_expense_cash'])));
        self::assertStringContainsString(lang('Finance.undatedExpenseCash'), $output);
        $bill = ['clinic_id'=>$this->clinic, 'id'=>$id];
        $db->table('finances')->where($bill)->update(['paid_date'=>'2026-02-01']);
        self::assertSame(30.0, $model->getFinanceStatsByClinic(...$feb)['total_expenses']);
        $db->table('finances')->where($bill)->update(['paid_date'=>'2026-01-31']);
        $db->table('finance_payments')->insert(['clinic_id'=>$this->clinic, 'finance_id'=>$id, 'amount'=>25,
            'type'=>'payment', 'payment_method'=>'cash', 'payment_date'=>'2026-02-01',
            'created_at'=>'2026-02-01 09:00:00', 'created_by'=>$this->actor]);
        self::assertSame(0.0, $model->getFinanceStatsByClinic(...$jan)['total_expenses']);
        self::assertSame(25.0, $model->getFinanceStatsByClinic(...$feb)['total_expenses']);
        self::assertFalse($cash->hasUndatedExpenseCash($this->clinic));
    }

    public function testEvidenceRecoveryUsesBookingDaysAndPreservesForeignTender(): void
    {
        $db = $this->db;
        $common = ['clinic_id'=>$this->clinic,'created_by'=>$this->actor,'amount'=>300,'currency'=>'USD',
            'amount_original'=>100,'exchange_rate'=>3,'payment_method'=>'cash'];
        $db->table('finances')->insert($common + ['transaction_id'=>'ST'.bin2hex(random_bytes(6)),
            'patient_id'=>$this->patient,'transaction_type'=>'invoice','service_type'=>'other',
            'payment_status'=>'paid','total_amount'=>300,'amount_paid'=>300,'balance_due'=>0,
            'transaction_date'=>'2024-08-01','created_at'=>'2025-01-01 10:00:00']);
        $id = (int) $db->insertID();
        $db->table('finance_payments')->insert($common + ['finance_id'=>$id,'type'=>'payment',
            'payment_date'=>'2024-08-02','created_at'=>'2025-01-01 23:30:00']);
        $receipt = (int) $db->insertID();
        $originals = fn () => [$db->table('finances')->where('id',$id)->get()->getRowArray(),
            $db->table('finance_payments')->where('id',$receipt)->get()->getRowArray()];
        $before = $originals();
        $range = ['clinic_id'=>$this->clinic,'from'=>'2025-01-01','through'=>'2025-01-02',
            'unit'=>'ILS','source'=>'synthetic signed history'];
        $recover = fn (...$ranges) => \App\Services\BookingCurrencyReview::recover($db, $this->clinic, $this->actor, $id,
            $ranges, new \DateTimeZone('UTC'), new \DateTimeZone('Asia/Hebron'));
        $units = new \App\Services\FinanceBookedCurrency($db);
        $preview = fn(array $history) => \App\Services\BookingCurrencyReview::recover($db, $this->clinic, $this->actor, $id,
            [$history], new \DateTimeZone('UTC'), new \DateTimeZone('Asia/Hebron'), previewOnly: true);
        $events = fn() => $db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'finance',
            'entity_id'=>$id,'action'=>'currency_evidence'])->countAllResults();
        $report = $preview($range);
        self::assertSame('inferable', $report['decision']);
        self::assertSame(['2025-01-01','2025-01-02'], array_column($report['rows'], 'booking_day'));
        self::assertSame($report, $preview($range));
        self::assertSame(0, $events());
        self::assertSame($before, $originals());
        self::assertSame('unresolved', $preview(['through'=>'2025-01-01']+$range)['decision']);
        self::assertSame('unresolved', $recover(['through'=>'2025-01-01']+$range));
        self::assertSame('contradictory', $recover($range, ['unit'=>'USD']+$range));
        self::assertNull($units->documentUnit($this->clinic, $id));
        try {
            $recover(['through'=>'2025-01-01']+$range, ['from'=>'2025-01-02','source'=>"\xff"]+$range);
            self::fail('Invalid source must fail before writing evidence.');
        } catch (\InvalidArgumentException) {
            self::assertSame(0, $events());
        }
        $inserts = 0;
        $fail = static function ($query) use (&$inserts) {
            $sql = str_replace('`', '', (string)$query);
            if (stripos($sql, 'INSERT INTO activity_logs') !== false && str_contains($sql, 'currency_evidence')
                && ++$inserts === 2) {
                throw new \RuntimeException('Synthetic second evidence failure');
            }
        };
        \CodeIgniter\Events\Events::on('DBQuery', $fail);
        try {
            $recover($range);
            self::fail('Expected second evidence failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('Synthetic second evidence failure', $error->getMessage());
        } finally {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $fail);
        }
        self::assertSame(2, $inserts);
        self::assertSame(0, $events());
        self::assertNull($units->documentUnit($this->clinic, $id));
        $payment = $db->table('finance_payments');
        $payment->where('id',$receipt)->update(['exchange_rate'=>2]);
        self::assertSame('unresolved', $recover($range));
        self::assertNull($units->documentUnit($this->clinic, $id));
        $payment->where('id',$receipt)->update(['exchange_rate'=>3]);
        self::assertSame('recovered', $recover($range));
        self::assertSame('verified', $preview($range)['decision']);
        self::assertSame(['audit','audit'], array_column($preview($range)['rows'], 'evidence'));
        self::assertSame('verified', $recover($range));
        self::assertSame('ILS', $units->documentUnit($this->clinic, $id));
        self::assertNull($units->documentUnit($this->otherClinic, $id));
        self::assertSame([$id=>true], $units->compatibleActions($this->clinic, [$before[0]], 'ILS'));
        self::assertSame($before, $originals());
        $event = ['clinic_id'=>$this->clinic,'entity_type'=>'finance','entity_id'=>$id,'action'=>'currency_evidence'];
        self::assertSame(2, $db->table('activity_logs')->where($event)->countAllResults());
        $paymentUnit = fn() => $db->table('finance_payments fp')->select($units->receipt($this->clinic, 'fp').' AS unit', false)
            ->where(['fp.clinic_id'=>$this->clinic,'fp.id'=>$receipt])->get()->getRow('unit');
        self::assertSame('ILS', $paymentUnit());
        foreach ([
            ['payment', '{"booked_currency":"ILS","receipt_id":"'.$receipt.' "}'],
            ['payment', '{"booked_currency":"ILS","receipt_id":9223372036854775808}'],
            ['create', '{"booked_currency":"ILS","receipt_id":'.$receipt.'}'],
            ['update', '{"booked_currency":"ILS","receipt_id":'.$receipt.'}'],
            ['refund', '{"booked_currency":"ILS","receipt_id":'.$receipt.'}'],
            ['void', '{"booked_currency":"ILS","receipt_id":'.$receipt.'}'],
            ['write_off', '{"booked_currency":"ILS","receipt_id":'.$receipt.'}'],
            ['currency_evidence', '{"booked_currency":null}'],
        ] as [$action,$metadata]) {
            $db->table('activity_logs')->insert(compact('action','metadata') + $event +
                ['user_id'=>$this->actor,'created_at'=>date('Y-m-d H:i:s')]);
            $bad = $db->insertID();
            self::assertSame('UNKNOWN', $units->documentUnit($this->clinic, $id));
            self::assertSame('UNKNOWN', $paymentUnit());
            self::assertSame([$id=>false], $units->compatibleActions($this->clinic, [$before[0]], 'ILS'));
            self::assertSame('unresolved', $preview($range)['decision']);
            $db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'id'=>$bad])->delete();
        }
        $db->table('activity_logs')->insert($event+['user_id'=>$this->actor,'metadata'=>'{"booked_currency":"EUR","receipt_id":null}','created_at'=>date('Y-m-d H:i:s')]);
        self::assertSame('UNKNOWN', $units->documentUnit($this->clinic, $id));
        self::assertSame([$id=>false], $units->compatibleActions($this->clinic, [$before[0]], 'ILS'));
        self::assertSame('contradictory', $recover($range));
    }

    public function testBookingConflictIncludesSettlementsBeyondTheReportDate(): void
    {
        $db = $this->db;
        $common = ['clinic_id'=>$this->clinic,'created_by'=>$this->actor,'currency'=>'USD',
            'amount'=>100,'amount_original'=>25,'exchange_rate'=>4,'payment_method'=>'cash'];
        $db->table('finances')->insert(['transaction_id'=>'ST'.bin2hex(random_bytes(6)),
            'patient_id'=>$this->patient,'transaction_type'=>'invoice','service_type'=>'other',
            'payment_status'=>'paid','amount'=>200,'amount_original'=>50,'total_amount'=>200,'amount_paid'=>200,
            'balance_due'=>0,'transaction_date'=>'2025-12-30','created_at'=>'2025-12-30 10:00:00'] + $common);
        $id = (int)$db->insertID();
        $parent = $db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$id])->get()->getRowArray();
        $add = function (string $day, string $stamp) use ($db,$id,$common): int {
            $db->table('finance_payments')->insert(['finance_id'=>$id,'type'=>'payment',
                'payment_date'=>$day,'created_at'=>$stamp] + $common);
            return (int)$db->insertID();
        };
        $first = $add('2025-12-31','2026-01-01 00:00:00'); // Exactly the setting timestamp.
        $units = new \App\Services\FinanceBookedCurrency($db);
        // Verify candidate selection against the actual action column collation.
        foreach (['update','UPDATE'] as $action) {
            foreach (['{"booked_currency":null,"receipt_id":null}'=>true, '{}'=>true,
                '{"receipt_id":null}'=>true, '{"booked_currency":null}'=>false, '[]'=>false] as $metadata=>$valid) {
                self::assertTrue($db->transBegin());
                try {
                    $db->table('finances')->insert(['transaction_id'=>'ST'.bin2hex(random_bytes(6)),
                        'transaction_type'=>'expense','service_type'=>'other','payment_status'=>'pending',
                        'total_amount'=>100,'amount_paid'=>0,'balance_due'=>100,
                        'transaction_date'=>'2026-01-02','created_at'=>'2026-01-02 10:00:00'] + $common);
                    $expense = (int)$db->insertID();
                    $db->table('activity_logs')->insert(compact('action','metadata') + ['clinic_id'=>$this->clinic,
                        'entity_type'=>'finance','entity_id'=>$expense,'user_id'=>$this->actor,'created_at'=>date('Y-m-d H:i:s')]);
                    $candidate = $db->table('activity_logs')->where(['clinic_id'=>$this->clinic,
                        'id'=>$db->insertID(),'action'=>'update'])->countAllResults();
                    $allowed = !$candidate || ($action === 'update' && $valid);
                    $document = $db->table('finances')->where(['clinic_id'=>$this->clinic,'id'=>$expense])->get()->getRowArray();
                    self::assertSame($allowed ? 'ILS' : 'UNKNOWN', $units->documentUnit($this->clinic, $expense));
                    self::assertSame([$expense=>$allowed], $units->compatibleActions($this->clinic, [$document], 'ILS'));
                } finally {
                    $db->transRollback();
                }
            }
        }
        $record = function (string $unit, ?int $receipt = null) use ($db,$id): void {
            $db->table('activity_logs')->insert(['clinic_id'=>$this->clinic,'entity_type'=>'finance','entity_id'=>$id,
                'action'=>$receipt ? 'payment' : 'create','user_id'=>$this->actor,'created_at'=>date('Y-m-d H:i:s'),
                'metadata'=>json_encode(['booked_currency'=>$unit,'receipt_id'=>$receipt], JSON_THROW_ON_ERROR)]);
        };
        $visible = fn() => $db->table('finance_payments fp')->select($units->receipt($this->clinic, 'fp').' AS unit', false)
            ->where(['fp.clinic_id'=>$this->clinic,'fp.finance_id'=>$id,'fp.payment_date <='=>'2025-12-31'])->get()->getRow('unit');
        $read = fn() => [$units->documentUnit($this->clinic,$id), $visible()];
        $record('EUR');
        self::assertSame(['EUR',null], $read());
        self::assertTrue($db->transBegin());
        try {
            $record('ILS',$first);
            self::assertSame(['UNKNOWN','UNKNOWN'], $read());
        } finally {
            $db->transRollback();
        }
        $record('EUR',$first);
        $record('EUR',$first);
        self::assertSame(['EUR','EUR'], $read());
        self::assertSame([$id=>false], $units->compatibleActions($this->clinic, [$parent], 'ILS'));
        $later = $add('2026-01-02','2026-01-02 10:00:00');
        $zone = new \DateTimeZone('UTC');
        $review = fn() => \App\Services\BookingCurrencyReview::recover($db, $this->clinic, $this->actor, $id,
            [], $zone, $zone, previewOnly: true);
        foreach ([['setting_value'=>'XYZ'], ['setting_key'=>'fixture_missing_currency']] as $change) {
            self::assertTrue($db->transBegin());
            try {
                $db->table('settings')->where(['clinic_id'=>$this->clinic,'setting_key'=>'currency'])->update($change);
                self::assertSame(['EUR','EUR'], $read());
                self::assertNull($db->table('finance_payments fp')->select($units->receipt($this->clinic, 'fp').' AS unit', false)
                    ->where(['fp.clinic_id'=>$this->clinic,'fp.id'=>$later])->get()->getRow('unit'));
                self::assertSame([], $units->compatibleActions($this->clinic, [$parent], 'EUR'));
                try {
                    $units->requireCompatible($this->clinic, $id, 'EUR');
                    self::fail('Accepted a missing or invalid currency setting.');
                } catch (\DomainException $error) {
                    self::assertSame(lang('Finance.settlementConflictHelp'), $error->getMessage());
                }
                foreach ([['2025-12-31',100,0,100], ['2026-01-02',100,1,200], ['2026-01-02',0,0,100]] as [$cutoff,$amount,$gap,$cash]) {
                    $db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'id'=>$later])->update(['amount'=>$amount]);
                    $sql = (new \App\Services\InvoiceCorrectionReadService($db))->datedReceivableProjection(
                        $this->clinic, $cutoff, [$id]);
                    $projected = $db->query($sql)->getRowArray();
                    self::assertSame('EUR', $projected['booked_currency']);
                    self::assertSame($gap, (int)$projected['currency_gap']);
                    self::assertSame($cash, (int)$projected['cash']);
                }
            } finally {
                $db->transRollback();
            }
        }
        foreach (['dated_setting','audit'] as $source) {
            if ($source === 'audit') $record('ILS',$later);
            self::assertSame(['UNKNOWN','UNKNOWN'], $read());
            $projection = (new \App\Services\InvoiceCorrectionReadService($db))->datedReceivableProjection(
                $this->clinic, '2025-12-31', [$id]);
            $row = $db->query($projection)->getRowArray();
            self::assertSame('UNKNOWN', $row['booked_currency']);
            self::assertSame(1, (int)$row['currency_gap']);
            self::assertSame(100.0, (float)$row['cash']);
            $report = $review();
            self::assertSame($source, $report['rows'][2]['evidence']);
            self::assertSame(['contradictory'=>3], $report['counts']);
            self::assertSame([], $report['totals_cents']);
            self::assertSame([$id=>false], $units->compatibleActions($this->clinic, [$parent], 'ILS'));
            self::assertTrue($db->transBegin());
            try {
                $units->requireCompatible($this->clinic, $id, 'ILS');
                self::fail('Accepted inconsistent booking evidence.');
            } catch (\DomainException $error) {
                self::assertSame(lang('Finance.settlementConflictHelp'), $error->getMessage());
            } finally {
                $db->transRollback();
            }
        }
    }

    public function testCashConsumersUseDatedLegacyReceiptsRefundVoidAndExcludeNoncashAndTransfers(): void
    {
        $db = $this->db;
        $base = [
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'amount'=>100,'total_amount'=>100,
            'currency'=>'USD','amount_original'=>25,'exchange_rate'=>4,'payment_method'=>'cash',
            'payment_status'=>'pending','transaction_date'=>'2026-10-03','created_at'=>'2026-12-01 09:00:00',
            'service_type'=>'other','created_by'=>$this->actor,
        ];
        $add = static function (array $change) use ($db, $base): int {
            $db->table('finances')->insert(['transaction_id'=>'ST'.bin2hex(random_bytes(6))]+$change+$base);
            return (int) $db->insertID();
        };
        $invoice = $add(['transaction_type'=>'invoice','amount_paid'=>40,'balance_due'=>60]);
        $legacy = $add(['transaction_type'=>'expense','patient_id'=>null,'paid_date'=>'2026-11-01',
            'amount_paid'=>30,'payment_status'=>'partial','balance_due'=>70]);
        $cogs = $add(['transaction_type'=>'expense','patient_id'=>null,'paid_date'=>'2026-11-01',
            'amount_paid'=>100,'payment_status'=>'paid','expense_category'=>'inventory_cogs']);
        $usage = $add(['transaction_type'=>'expense','patient_id'=>null,'paid_date'=>'2026-11-01','amount_paid'=>100,
            'payment_status'=>'paid','expense_category'=>'inventory_cogs','source_entity_type'=>'inventory_usage','source_entity_id'=>987654]);
        $direct = $add(['transaction_type'=>'payment','transaction_date'=>'2026-10-06','paid_date'=>'2026-11-06']);
        $types = $db->query("SHOW COLUMNS FROM finance_payments LIKE 'type'")->getRowArray();
        $supportsAdjustment = str_contains($types['Type'], "'adjustment'");
        foreach ([
            [$invoice,'payment',60,'2026-11-02'],
            [$invoice,'refund',10,'2026-11-03'],
            [$invoice,'void',10,'2026-11-04'],
            [$invoice,'adjustment',5,'2026-11-05'],
            [$invoice,'payment',25,'2026-12-02'],
            [$cogs,'payment',100,'2026-11-01'],
        ] as [$id,$type,$amount,$date]) {
            if ($type === 'adjustment' && !$supportsAdjustment) {
                continue;
            }
            $db->table('finance_payments')->insert(['clinic_id'=>$this->clinic, 'finance_id'=>$id,
                'amount'=>$amount,'type'=>$type,'payment_method'=>'cash','payment_date'=>$date,
                'created_at'=>'2026-12-01 09:00:00','created_by'=>$this->actor]);
        }
        $this->postFinance('/finance/transfers/store',['expected_currency'=>'ILS','from_account'=>'safe_cash','to_account'=>'bank',
            'amount'=>'5.00','transfer_date'=>'2026-11-07','transfer_type'=>'cash_deposit_to_bank'])->assertRedirect();
        $window = [$this->clinic, '2026-11-01', '2026-11-30'];
        $finance = (new \App\Services\FinanceCashReadService($db))->ledger(...$window);
        self::assertSame(160.0, $finance['summary']['inflow_total']);
        self::assertSame(150.0, $finance['summary']['outflow_total']);
        self::assertSame(10.0, $finance['summary']['net_total']);
        $correction = (new \App\Services\FinanceCashReadService($db))->ledger($this->clinic, '2026-11-04', '2026-11-04')['summary'];
        self::assertEquals([-10, 0, -10], [$correction['net_received'], $correction['net_paid'], $correction['net_total']]);
        $legacyEvent = array_values(array_filter($finance['rows'], static fn(array $row): bool => $row['finance_id'] === $legacy))[0];
        self::assertNull($legacyEvent['amount_original'], 'Do not copy the document original amount onto a partial legacy payment.');
        self::assertContains($cogs, array_column($finance['rows'], 'finance_id'));
        self::assertNotContains($usage, array_column($finance['rows'], 'finance_id'));
        self::assertSame('2026-11-06', array_column($finance['rows'], 'report_date', 'finance_id')[$direct]);
        $read = new \App\Services\FinanceCashReadService($db, $this->clinic);
        $overview = $read->receiptOverview(...$window);
        self::assertSame([['period'=>'2026-11-01', 'total_amount'=>160.0]], $overview['monthly']);
        $patientRows = array_filter($finance['rows'], fn($row) => ($row['patient_id'] ?? null) === $this->patient);
        self::assertContains($direct, array_column($patientRows, 'finance_id'));
        self::assertNotContains($legacy, array_column($patientRows, 'finance_id'));

        $this->login();
        $period = '?start_date=2026-11-01&end_date=2026-11-30';
        $landingStats = $this->withSession(session()->get())->get('/finance/stats' . $period);
        $landingStats->assertOK();
        $known = json_decode($landingStats->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        $breakdown = \App\Services\FinanceAnalysis::summarize($finance['rows']);
        self::assertSame([160.0,10.0,10.0], [$breakdown['gross_collections'],$breakdown['voided_receipts'],$breakdown['refunds_total']]);
        self::assertSame(150.0, (float) $known['money_received']);
        self::assertSame(140.0, (float) $known['money_paid']);
        self::assertSame(10.0, (float) $known['net_clinic_cash']);
        self::assertSame('2026-11-01', $known['start_date']);
        self::assertSame('2026-11-30', $known['end_date']);
        $landing = $this->withSession(session()->get())->get('/finance' . $period);
        $landing->assertOK();
        $html = (string) $landing->getBody();
        foreach (['money_received_formatted', 'money_paid_formatted', 'recorded_funds_formatted', 'patients_owe_formatted', 'clinic_owes_formatted'] as $key) {
            self::assertStringContainsString('data-money-stat="' . $key . '"', $html);
        }
        self::assertStringContainsString(lang('Finance.receiveInvoicePayment'), $html);
        self::assertStringContainsString('finance/statements?kind=patient', $html);
        $landingDom = new \DOMDocument();
        @$landingDom->loadHTML($html);
        $receive = (new \DOMXPath($landingDom))->query('//a[contains(@class,"money-task-choice") and contains(@href,"kind=patient")]')->item(0);
        self::assertNotNull($receive);
        $receiveQuery = parse_url($receive->getAttribute('href'), PHP_URL_QUERY);
        self::assertSame('kind=patient&task=receive', $receiveQuery, 'Receiving money uses current invoice balances, even while the overview shows an older period.');
        self::assertStringContainsString(lang('Finance.otherMoneyReceived'), $html);

        $undated = $add(['transaction_type'=>'expense', 'patient_id'=>null, 'amount_paid'=>30,
            'payment_status'=>'partial', 'balance_due'=>70, 'paid_date'=>null]);
        $incomplete = (new \App\Services\FinanceCashReadService($db))->ledger(...$window);
        self::assertNotContains($undated, array_column($incomplete['rows'], 'finance_id'));
        self::assertTrue($incomplete['summary']['undated_expense_cash']);
        self::assertSame(160.0, $incomplete['summary']['inflow_total']);
        self::assertNull($incomplete['summary']['outflow_total']);
        self::assertNull($incomplete['summary']['net_total']);
        $treasury = new \App\Services\FinanceTreasuryService();
        $closing = $treasury->summarizeClosingBalances($incomplete['treasury_rows'], $incomplete['summary']['undated_expense_accounts']);
        self::assertNull($closing['total_liquid_funds']);
        self::assertNull($closing['safe_cash']);
        self::assertSame($closing, (new \App\Services\FinanceCashReadService($db))->closingBalances($this->clinic, $window[2]));
        $landingStats = $this->withSession(session()->get())->get('/finance/stats' . $period);
        $landingStats->assertOK();
        $unknown = json_decode($landingStats->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(150.0, (float) $unknown['money_received'], 'Missing expense dates do not erase known inflows.');
        self::assertSame(160.0, (float) $unknown['gross_collections']);
        foreach (['expenses_paid', 'net_clinic_cash', 'money_paid', 'recorded_funds'] as $key) {
            self::assertNull($unknown[$key], $key . ' cannot be shown as a number when a cash date is unproven.');
        }
        $this->db->table('plans')->where('id', $this->plan)->update(['features_json' => '{"finance_reports":{"enabled":true}}']);
        $reportsPage = $this->withSession(session()->get())->get('/finance/reports' . $period);
        $reportsPage->assertOK();
        self::assertStringContainsString(lang('Finance.historicalBalanceUnavailable'), (string) $reportsPage->getBody());
        $financeStats = \App\Services\FinanceAnalysis::summarize($incomplete['rows'], $incomplete['summary']['undated_expense_cash']);
        self::assertSame($unknown['expenses_paid'], $financeStats['expenses_paid']);
        self::assertSame($unknown['net_clinic_cash'], $financeStats['net_clinic_cash']);

        $reportsView = $db->table('permissions')->where(['module' => 'reports', 'action' => 'view'])->get()->getRow('id');
        $db->table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $reportsView, 'granted' => 1]);
        $this->login();
        $overview = $this->withSession(session()->get())->get(
            '/reports?report_type=overview&date_mode=custom&custom_from=2026-11-01&custom_to=2026-11-30'
        );
        $overview->assertOK();
        // The overview shows gross inflow. The finance endpoint above reports 150 after correction.
        $text = html_entity_decode(strip_tags((string)$overview->getBody()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        self::assertMatchesRegularExpression('/160\.00\s*₪\s*'.preg_quote(lang('Reports.grossIncoming'), '/').'/u', $text);
        self::assertStringNotContainsString(lang('Finance.moneyReceived'), $text);

    }

    public function testReceivableUsesDatedRefundVoidAndCreditEvidence(): void
    {
        $this->db->table('finances')->insert([
            'clinic_id' => $this->clinic,
            'patient_id' => $this->patient,
            'transaction_id' => $this->prefix,
            'transaction_type' => 'invoice',
            'amount' => '120.00',
            'amount_original' => '30.00',
            'exchange_rate' => '4.00',
            'total_amount' => '120.00',
            'balance_due' => '95.00',
            'amount_paid' => '25.00',
            'currency' => 'USD',
            'payment_status' => 'partial',
            'payment_method' => 'cash',
            'transaction_date' => '2026-11-21',
            'created_at' => '2026-11-21 10:00:00',
        ]);
        $id = (int) $this->db->insertID();
        $first = null;
        $second = null;
        foreach ([
            ['payment', 50, '2026-11-23', null],
            ['payment', 70, '2026-11-25', null],
            ['refund', 25, '2026-12-02', 'first'],
            ['void', 70, '2026-12-05', 'second'],
        ] as [$type, $amount, $day, $related]) {
            $this->db->table('finance_payments')->insert([
                'clinic_id' => $this->clinic, 'finance_id' => $id, 'type' => $type,
                'amount' => $amount, 'amount_original' => $amount, 'currency' => 'ILS',
                'exchange_rate' => 1, 'payment_date' => $day, 'payment_method' => 'cash',
                'created_at' => $day . ' 12:00:00',
                'related_payment_id' => match ($related) {'first' => $first, 'second' => $second, default => null},
            ]);
            if ($type === 'payment') {
                if ($first === null) {
                    $first = (int) $this->db->insertID();
                } else {
                    $second = (int) $this->db->insertID();
                }
            }
        }
        $this->db->table('invoice_corrections')->insert([
            'clinic_id' => $this->clinic, 'finance_id' => $id, 'patient_id' => $this->patient,
            'document_number' => 'C-' . $this->prefix, 'amount_base' => 20, 'amount_original' => 5,
            'currency' => 'USD', 'exchange_rate' => 4, 'reason' => 'Synthetic credit',
            'idempotency_key' => $this->prefix, 'request_hash' => str_repeat('a',64),
            'source_hash' => str_repeat('b',64), 'snapshot_json' => '{}',
            'document_mode' => 'internal', 'created_by' => $this->actor,
            'issued_at' => '2026-12-08 14:00:00', 'created_at' => '2026-12-08 14:00:00',
        ]);

        $finance = new \App\Models\FinanceModel($this->db);
        $read = new \App\Services\FinanceObligationReadService($this->db);
        foreach (['2026-11-30' => 0.0, '2026-12-02' => 25.0, '2026-12-05' => 95.0, '2026-12-08' => 75.0] as $day => $expected) {
            self::assertSame($expected, $finance->getAccountsReceivableAgingSummaryByClinic($this->clinic, $day)['total_balance_due']);
            $summary = $read->summary($this->clinic, $day, true, '2026-11-21');
            self::assertSame($day < '2026-12-08' ? 120.0 : 100.0, $summary['billed']);
            $rows = $read->detail($this->clinic, $day, true, 1);
            self::assertSame($expected > 0 ? [$id] : [], array_map('intval', array_column($rows, 'id')));
            if ($expected > 0) {
                self::assertSame($expected, (float) $rows[0]['balance_due']);
            }
        }
        self::assertSame(0.0, $finance->getAccountsReceivableAgingSummaryByClinic($this->otherClinic, '2026-12-08')['total_balance_due']);
    }
}


/** The transaction commits, but the caller loses confirmation of its outcome. */
final class FailedPurchaseCommit extends \App\Controllers\Finance
{
    protected function commitExpenseCreation(): bool
    {
        return false;
    }
}

final class FinalizedExpenseCommitFault extends \App\Controllers\Finance
{
    protected function commitExpenseCreation(): bool
    {
        if (!parent::commitExpenseCreation()) {
            return false;
        }
        throw new \RuntimeException('Synthetic lost commit confirmation.');
    }
}
