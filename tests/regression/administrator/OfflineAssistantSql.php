<?php

declare(strict_types=1);

use App\Libraries\FormRetry;
use App\Libraries\StudioContext;
use App\Services\ClinicAssistantSession;
use App\Services\FinanceCashReadService;
use Tests\Support\ScheduleImpactFixture;

require_once __DIR__.'/../../_support/PhaseBFixture.php';
require_once __DIR__.'/../../_support/ScheduleImpactFixture.php';

/** Only administrator/run.py --assistant, with a fresh, preflighted synthetic copy. */
final class OfflineAssistantSql extends ScheduleImpactFixture
{
    protected function setUp(): void
    {
        if (PHP_SAPI !== 'cli' || getenv('PERF_WORKLOAD') !== 'administrator' || !function_exists('verifyProviderCopy')
            || getenv('assistant.synthetic') !== 'true') throw new RuntimeException('Isolated assistant runner required');
        verifyProviderCopy();
        \Config\Services::resetSingle('settings');
        parent::setUp();
        $this->setting('currency','ILS');
        $this->db->table('settings')->where(['clinic_id'=>$this->clinic,'setting_key'=>'currency'])
            ->update(['created_at'=>'2026-01-01 00:00:00','updated_at'=>'2026-01-01 00:00:00']);
        $this->db->table('plans')->where('id',$this->plan)->update(['features_json'=>'{"reports":true}']);
        foreach (['view','edit','reports'] as $action) {
            $id = $this->db->table('permissions')->where(['module'=>'finance','action'=>$action])->get()->getRow('id');
            self::assertNotEmpty($id);
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$id,'granted'=>1]);
        }
        $membership = $this->db->table('clinic_users')->where(['user_id'=>$this->actor,'clinic_id'=>$this->clinic])->get()->getRow('id');
        session()->set(['active_clinic_membership_id'=>(int)$membership,'active_clinic_role_id'=>$this->role]);
        self::assertNotNull(ClinicAssistantSession::current());
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) return;
        if (isset($this->clinic)) {
            foreach (['finance_settlement_requests','finance_payments','finances','inventory_batches','inventory_stock_movements','inventory','suppliers'] as $table) {
                $this->db->table($table)->where('clinic_id',$this->clinic)->delete();
            }
        }
        parent::tearDown();
    }

    private function submit(string $path, array $fields, int $status = 200): array
    {
        $hash = csrf_hash();
        $marker = StudioContext::marker();
        $result = $this->withSession()->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash,
            'X-CSRF-TOKEN'=>$hash,'X-Requested-With'=>'XMLHttpRequest','X-Studio-Context'=>$marker])
            ->post('assistant/'.$path, $fields + ['marker'=>$marker,csrf_token()=>$hash]);
        $result->assertStatus($status);
        return json_decode($result->getJSON(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testReviewedPurchase(): void
    {
        $db = $this->db;
        $scope = ['clinic_id'=>$this->clinic];
        foreach ([['inventory','view'],['inventory','edit'],['finance','create']] as [$module,$action]) {
            $id = $db->table('permissions')->where(compact('module','action'))->get()->getRow('id');
            self::assertNotEmpty($id);
            $db->table('role_permissions')->insert(['role_id'=>$this->role,'permission_id'=>$id,'granted'=>1]);
        }
        $this->login('ar');
        $db->table('suppliers')->insert($scope + ['name'=>'Demo Lab', 'is_active'=>1]);
        $supplier = (int)$db->insertID();
        $db->table('inventory')->insert($scope + ['item_name'=>'Gloves', 'category'=>'supplies',
            'quantity'=>0, 'unit'=>'boxes', 'min_quantity'=>1, 'unit_price'=>8,'status'=>'active','created_by'=>$this->actor]);
        $item = (int)$db->insertID();
        $unknown = $this->submit('turn',['message'=>'Stock purchase 1000 ILS']);
        self::assertFalse($unknown['document']);
        $bill = ['price'=>'8','quantity'=>'125','tax'=>'1.25','discount'=>'1.25'];
        $draft = $this->submit('turn',['token'=>$unknown['token'],'message'=>'شراء مخزون ١٠٠٠ شيكل دفعت ٤٠٠','bill'=>$bill]);
        self::assertTrue($draft['document']);
        $fields = ['date'=>'2026-12-01','supplier'=>'Demo Lab','reference'=>'SYN-17',
            'item'=>'Gloves','quantity'=>'١٢٥','method'=>'cash'];
        $changed = $this->submit('turn',['token'=>$draft['token'],'document'=>['quantity'=>'126'] + $fields]);
        self::assertArrayNotHasKey('path',$changed);
        $bad = $this->submit('turn',['token'=>$draft['token'],'document'=>['supplier'=>'Missing'] + $fields]);
        self::assertArrayNotHasKey('path',$bad);
        $review = $this->submit('turn',['token'=>$draft['token'],'document'=>$fields]);
        self::assertStringContainsString('600.00 ILS',$review['text']);
        self::assertSame(0,$db->table('finances')->where($scope)->countAllResults());
        self::assertSame(0,$db->table('inventory_stock_movements')->where($scope)->countAllResults());
        $db->table('inventory')->insert($scope + ['item_name'=>'Masks', 'category'=>'supplies',
            'quantity'=>0, 'unit'=>'boxes', 'min_quantity'=>1, 'unit_price'=>8,'status'=>'active','created_by'=>$this->actor]);
        $other = $this->submit('turn',['message'=>'Stock purchase 1000 ILS paid 400']);
        $parallel = $this->submit('turn',['token'=>$other['token'],'document'=>['item'=>'Masks']+$fields]);
        parse_str(parse_url($parallel['path'],PHP_URL_QUERY),$params);
        $second = FormRetry::take(session(),'finance/expenses/create',$params['retry'],false)['draft'];
        $page = $this->withSession()->withHeaders([])->get('finance/expenses/create?'.parse_url($review['path'], PHP_URL_QUERY));
        $page->assertOK();
        $doc = new DOMDocument();
        $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $form = new DOMXPath($doc);
        $terms = [];
        foreach (['purchase_item','purchase_revision','creation_identity','request_key','purchase_quantity','supplier_id',
            'expense_category','amount_original','amount_paid','currency','payment_status','payment_method',
            'liquidity_account','paid_date','transaction_date','exchange_rate','description'] as $field) {
            $control = $form->query("//input[@name='$field' and not(@disabled)] | //select[@name='$field']/option[@selected] | //textarea[@name='$field']");
            self::assertCount(1,$control,$field);
            $node = $control->item(0);
            $terms[$field] = $node->nodeName === 'textarea' ? $node->textContent : $node->getAttribute('value');
        }
        self::assertSame([(string)$item,(string)$supplier,'125','SYN-17','partial','safe_cash'],[
            $terms['purchase_item'],$terms['supplier_id'],$terms['purchase_quantity'],$terms['description'],$terms['payment_status'],$terms['liquidity_account'],
        ]);
        foreach ([1,2] as $attempt) {
            $hash = csrf_hash();
            $this->withSession()->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash,
                'X-CSRF-TOKEN'=>$hash,'X-Requested-With'=>'XMLHttpRequest'])
                ->post('finance/expenses/store',$terms+[csrf_token()=>$hash])->assertRedirect();
        }
        self::assertNotSame($terms['purchase_item'],$second['purchase_item']);
        self::assertSame($terms['request_key'],$second['request_key']);
        $hash = csrf_hash();
        $this->withSession()->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash,
            'X-CSRF-TOKEN'=>$hash,'X-Requested-With'=>'XMLHttpRequest'])
            ->post('finance/expenses/store',$second + ['creation_identity'=>'1',csrf_token()=>$hash])->assertStatus(409);
        $moves = $db->table('inventory_stock_movements')->where($scope)->get()->getResultArray();
        self::assertCount(1,$moves);
        self::assertSame(125,(int)$moves[0]['quantity_after']);
        $bills = $db->table('finances')->where($scope)->get()->getResultArray();
        self::assertCount(1,$bills);
        self::assertSame(['1000.00','600.00',(int)$moves[0]['id']],[
            $bills[0]['total_amount'],$bills[0]['balance_due'],(int)$bills[0]['source_entity_id'],
        ]);
        self::assertSame(['400.00'],array_column($db->table('finance_payments')->where($scope)->get()->getResultArray(),'amount'));

        $id = (int)$bills[0]['id'];
        $context = $this->withSession()->withHeaders([])->get('finance/settlement-context?operation=payment&targets='.$id);
        $context->assertOK();
        $wire = json_decode($context->getJSON(),true,flags:JSON_THROW_ON_ERROR)['context'];
        $payment = ['amount'=>'600.00','currency'=>'ILS','exchange_rate'=>'1','payment_method'=>'cash',
            'liquidity_account'=>'safe_cash','payment_date'=>'2026-12-02','notes'=>'Synthetic balance']
            + array_intersect_key($wire, ['request_key'=>true, 'settlement_revision'=>true]);
        foreach ([false,true] as $replay) {
            $hash = csrf_hash();
            $result = $this->withSession()->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash,
                'X-CSRF-TOKEN'=>$hash,'X-Requested-With'=>'XMLHttpRequest','X-Studio-Context'=>StudioContext::marker()])
                ->post('finance/'.$id.'/payments', $payment+[csrf_token()=>$hash]);
            $result->assertOK();
            $body = json_decode($result->getJSON(), true, flags:JSON_THROW_ON_ERROR);
            self::assertTrue($body['success']);
            self::assertSame($replay, $body['request_replayed'] ?? false);
        }
        self::assertSame('0.00', $db->table('finances')->where($scope+['id'=>$id])->get()->getRow('balance_due'));
        self::assertSame(['400.00','600.00'], array_column($db->table('finance_payments')
            ->where($scope+['finance_id'=>$id])->orderBy('id')->get()->getResultArray(), 'amount'));
        self::assertSame(1, $db->table('inventory_stock_movements')->where($scope)->countAllResults());
    }

    public function testEnglish(): void { $this->workflow(false); }
    public function testArabic(): void { $this->workflow(true); }

    private function workflow(bool $ar): void
    {
        $this->login($ar ? 'ar' : 'en');
        $this->db->table('patients')->where(['clinic_id'=>$this->clinic,'id'=>$this->patient])
            ->update(['first_name'=>$ar ? 'نور':'Noor','last_name'=>$ar ? 'سالم':'Salem']);
        $this->db->table('users')->where('id',$this->providers[0])->update(['first_name'=>$ar?'ليلى':'Layla']);
        $this->withSession()->get('assistant')->assertStatus(200);
        $this->db->table('finances')->insert([
            'clinic_id'=>$this->clinic,'patient_id'=>$this->patient,'created_by'=>$this->actor,
            'transaction_id'=>'E5-'.substr($this->prefix,-12),'transaction_type'=>'invoice',
            'amount'=>'120.00','total_amount'=>'120.00','amount_original'=>'120.00','amount_paid'=>'0.00',
            'balance_due'=>'120.00','payment_status'=>'pending','currency'=>'ILS','exchange_rate'=>'1',
            'payment_method'=>'cash','transaction_date'=>'2026-11-01','created_at'=>'2026-11-01 10:00:00',
        ]);
        $id = (int)$this->db->insertID();
        session()->setTempdata('clinic_assistant', 'truncated!', 600);
        $this->submit('payment', ['token'=>'invalid'], 409);
        self::assertNull(session()->getTempdata('clinic_assistant'));
        self::assertNotEmpty($this->submit('turn', ['message'=>'remaining visits today'])['token']);
        $this->submit('turn', ['message'=>'']);
        $token = '';
        $ask = function ($input) use (&$token) {
            $reply = $this->submit('turn', ['token'=>$token] + (is_string($input) ? ['message'=>$input] : ['choice'=>(string)$input]));
            $token = $reply['token'] ?? '';
            return $reply;
        };
        $patient = $ask($ar ? 'قبضت من نور مية و عشرين شيكل كاش عالفاتورة' : 'Received from Noor 120 ILS cash');
        self::assertCount(1,$patient['choices']);
        $invoices = $ask(0);
        self::assertNotEmpty($invoices['choices'] ?? null, $invoices['text']);
        self::assertStringContainsString('120.00 ILS',$invoices['choices'][0]);
        $old = $ask(0);
        $new = $ask($ar ? 'لا، خمسة و سبعين و نص بالبطاقة' : 'No, 75.50 card');
        self::assertStringContainsString('44.50 ILS',$new['text']);
        $this->submit('payment',['token'=>$old['token']],409);
        $payments = fn() => $this->db->table('finance_payments')->where(['clinic_id'=>$this->clinic,'finance_id'=>$id])->get()->getResultArray();
        self::assertCount(0,$payments());
        // Simulate an account that changed between review and confirmation.
        $context = ClinicAssistantSession::current();
        $raw = session()->getTempdata('clinic_assistant');
        $reviewed = json_decode(service('encrypter')->decrypt(base64_decode($raw)), true, flags: JSON_THROW_ON_ERROR);
        $stale = $reviewed;
        $stale['wire']['liquidity_account'] = 'safe_cash';
        $changed = ClinicAssistantSession::save($context, $reviewed['day'], $stale);
        $this->submit('payment', ['token'=>$changed], 409);
        self::assertCount(0, $payments());
        self::assertNull(ClinicAssistantSession::reconcile($context, null));
        // A failed commit left only the lookup record. An unavailable check must preserve it.
        ClinicAssistantSession::rememberAttempt($id, $reviewed);
        $this->db->transBegin();
        try {
            $held = ClinicAssistantSession::reconcile($context, $reviewed['token']);
            self::assertStringContainsString('#payment-history', $held['path']);
            self::assertArrayNotHasKey('dismiss', $held);
            self::assertNotEmpty(session()->getTempdata('clinic_assistant_attempt_'.$context['replay']));
        } finally {
            $this->db->transRollback();
        }
        self::assertNull(ClinicAssistantSession::reconcile($context, null));
        self::assertNull(session()->getTempdata('clinic_assistant_attempt_'.$context['replay']));
        $token = ClinicAssistantSession::save($context, $reviewed['day'], $reviewed);
        $first = $this->submit('payment',['token'=>$token,'amount'=>'9999']);
        $retry = $this->submit('payment',['token'=>$token]);
        self::assertTrue($retry['request_replayed']);
        self::assertSame($first['settlement_result'],$retry['settlement_result']);
        $rows = $payments();
        self::assertCount(1,$rows);
        self::assertSame(['75.50','card','bank'],[$rows[0]['amount'],$rows[0]['payment_method'],$rows[0]['liquidity_account']]);
        self::assertSame(1,$this->db->table('activity_logs')->where(['clinic_id'=>$this->clinic,'entity_type'=>'finance','action'=>'payment'])->countAllResults());
        $totals = (new FinanceCashReadService($this->db))->dailyPatientReceipts($this->clinic,$rows[0]['payment_date']);
        self::assertSame([75.5,0.0],[$totals['total'],$totals['cash']]);
        $date = new DateTimeImmutable($rows[0]['payment_date']);
        $from = $date->modify('-2 days')->format('Y-m-d');
        $through = $date->modify('+1 day')->format('Y-m-d');
        $days = (new FinanceCashReadService($this->db))->patientReceiptDays($this->clinic, $from, $through);
        self::assertSame([$from, $date->modify('-1 day')->format('Y-m-d'), $rows[0]['payment_date'], $through], array_keys($days));
        self::assertSame([0.0, 0.0, 75.5, 0.0], array_column($days, 'total'));
        self::assertSame([0.0, 0.0, 0.0, 0.0], array_column($days, 'cash'));
        // Returning to this membership rotates the visit. A stale draft cannot authorize a payment.
        foreach (['active_clinic_id', 'active_clinic_membership_id', 'user_id'] as $key) {
            $original = session($key);
            session()->set($key, (int)$original + 1);
            try {
                $other = ['replay'=>StudioContext::membershipReplayMarker()] + $context;
                self::assertNull(ClinicAssistantSession::reconcile($other, null));
            } finally {
                session()->set($key, $original);
            }
        }
        $switcher = new \App\Services\ClinicService();
        $home = $switcher->getMembership($this->actor, $this->clinic);
        $switcher->clearContext();
        self::assertNull(ClinicAssistantSession::current());
        $switcher->setContext($home);
        self::assertNotSame($context['marker'], StudioContext::marker());
        $this->submit('payment', ['token'=>$token], 409);
        $token = '';
        $again = $ask($ar ? 'قبضت من نور ٢٠ شيكل كاش' : 'Received from Noor 20 ILS cash');
        self::assertStringContainsString('#receipt-'.$rows[0]['id'], $again['path']);
        self::assertArrayNotHasKey('token', $again);
        ClinicAssistantSession::clear();
        $recovered = $this->submit('turn',['message'=>'']);
        self::assertStringContainsString('#receipt-'.$rows[0]['id'], $recovered['path']);
        self::assertStringContainsString('#'.$rows[0]['id'], $recovered['text']);
        self::assertCount(1, $payments());
        self::assertArrayNotHasKey('token',$recovered);
        self::assertNotSame($token, $recovered['dismiss']);
        $wrong = $this->submit('turn',['message'=>'','acknowledged'=>'different-attempt']);
        self::assertSame($recovered['path'], $wrong['path']);
        $ack = $this->submit('turn',['message'=>'','acknowledged'=>$recovered['dismiss']]);
        self::assertArrayNotHasKey('path',$ack);
        $token = '';
        $report = $ask($ar ? 'قديش قبضنا من المرضى اليوم، وشو ضل إلنا عليهم؟' : 'Patient collections today and what is outstanding?');
        self::assertStringContainsString('75.50 ILS',$report['text']);
        self::assertStringContainsString('44.50 ILS',$report['text']);
        $comparison = $ask($ar ? 'بس الكاش، وقارنه بمبارح' : 'Cash only compare with yesterday');
        self::assertStringContainsString('0.00 ILS',$comparison['text']);
        self::assertStringContainsString('44.50 ILS',$comparison['text']);
        $week = $ask($ar ? 'قديش قبضنا من المرضى هالأسبوع؟' : 'Patient collections this week');
        self::assertStringContainsString('75.50 ILS', $week['text']);
        $cash = $ask($ar ? 'طيب بس نقدي؟' : 'Just cash');
        self::assertStringContainsString('0.00 ILS', $cash['text']);
        $periods = $ask($ar ? 'وقارنها بالأسبوع اللي قبله' : 'Compare with last week');
        self::assertSame(2, substr_count($periods['text'], '0.00 ILS'));
        self::assertArrayNotHasKey('path', $periods);
        $details = $ask(0);
        self::assertStringNotContainsString('75.50 ILS', $details['text']);
        self::assertGreaterThan(2, substr_count($details['text'], '0.00 ILS'));
        $when = $ask($ar ? 'احجز لنور سالم بكرا بعد العصر عند د. ليلى، نص ساعة.' : 'Book Noor Salem tomorrow afternoon with Dr. Layla, 30 minutes.');
        self::assertSame(lang('Assistant.startTime'), $when['text']);
        self::assertArrayNotHasKey('choices', $when);
        self::assertNotEmpty($ask($ar ? '١٥:٣٠' : '15:30')['choices']);
        self::assertNotEmpty($ask(0)['choices']);
        $review = $ask(0);
        $page = $this->withSession()->withHeaders([])->get('appointment/create?'.parse_url($review['path'], PHP_URL_QUERY));
        $page->assertOK();
        $doc = new DOMDocument();
        self::assertTrue($doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $dom = new DOMXPath($doc);
        $form = '//form[@method="post" and @action="'.base_url('appointment/store').'"]';
        $fields = [];
        foreach ($dom->query("$form//*[@name and not(@disabled) and not(@type='checkbox' and not(@checked))]") as $node) {
            $fields[$node->getAttribute('name')] = match ($node->tagName) {
                'select' => $dom->evaluate('string(option[@selected]/@value)', $node),
                'textarea' => $node->textContent,
                default => $node->getAttribute('value'),
            };
        }
        self::assertNotEmpty($fields[csrf_token()]);
        self::assertSame([(string)$this->patient,(string)$this->providers[0],(string)$this->room,'30'],
            [$fields['patient_id'],$fields['provider_user_id'],$fields['room_id'],$fields['duration']]);
        $config = json_decode($dom->evaluate("string($form//script[@id='booking-config'])"),true,flags:JSON_THROW_ON_ERROR);
        self::assertNotEmpty($config['selectedTime']);
        self::assertGreaterThanOrEqual('15:30', $config['selectedTime']);
        self::assertStringContainsString($config['selectedTime'], $review['text']);
        $slots = $this->withSession()->withHeaders([])->get('appointment/available-time-slots?'.http_build_query([
            'date'=>$fields['appointment_date'],'duration'=>$fields['duration'],
            'provider_user_id'=>$fields['provider_user_id'],'room_id'=>$fields['room_id'],
        ]));
        $slots->assertOK();
        self::assertContains($config['selectedTime'], array_column(json_decode($slots->getJSON(),true,flags:JSON_THROW_ON_ERROR),'value'));
        $fields['appointment_time'] = $config['selectedTime'];
        $fields['appointment_type'] = $dom->evaluate("string($form//select[@name='appointment_type']/option[@value='consultation']/@value)");
        $submit = function () use ($fields) {
            $hash = csrf_hash();
            return $this->withSession()->withHeaders(['Cookie'=>config('Security')->cookieName.'='.$hash,
                'X-CSRF-TOKEN'=>$hash,'X-Requested-With'=>'XMLHttpRequest','X-Studio-Context'=>StudioContext::marker()])
                ->post('appointment/store', [csrf_token()=>$hash]+$fields);
        };
        $saved = $submit();
        $saved->assertOK();
        $result = json_decode($saved->getJSON(),true,flags:JSON_THROW_ON_ERROR);
        self::assertTrue($result['success']);
        $repeat = $submit();
        $repeat->assertStatus(422);
        $repeat->assertJSONFragment(['success'=>false,'code'=>'SLOT_UNAVAILABLE']);
        self::assertSame(1,$this->db->table('appointments')->where(['clinic_id'=>$this->clinic,
            'patient_id'=>$this->patient,'appointment_date'=>$fields['appointment_date'],
            'appointment_time'=>$fields['appointment_time']])->countAllResults());
        $visit = $this->db->table('appointments')->where(['clinic_id'=>$this->clinic,'id'=>$result['id']])->get()->getRowArray();
        self::assertSame([$this->patient,$this->providers[0],$this->room],[(int)$visit['patient_id'],(int)$visit['provider_user_id'],(int)$visit['room_id']]);
    }
}
