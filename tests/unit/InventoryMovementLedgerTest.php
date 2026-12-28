<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Models\InventoryBatchModel;
use App\Models\InventoryStockMovementModel;
use App\Services\InventoryStockService;
use App\Services\InventoryUsageService;
use CodeIgniter\Test\TestResponse;
use Scripts\TestDatabasePreflight;

require_once dirname(__DIR__).'/_support/PhaseBFixture.php';
require_once dirname(__DIR__, 2).'/scripts/TestDatabasePreflight.php';

/** Requires the owned synthetic schema and scripts/safe_test_runner.php. */
final class InventoryMovementLedgerTest extends \Tests\Support\PhaseBFixture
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
        $this->db->transBegin();
    }

    private function grantInventory(string ...$actions): void
    {
        foreach ($actions as $action) {
            $permission = $this->db->table('permissions')->where(['module'=>'inventory', 'action'=>$action])->get()->getRow('id');
            self::assertGreaterThan(0, (int) $permission);
            $this->db->table('role_permissions')->insert(['role_id'=>$this->role, 'permission_id'=>$permission, 'granted'=>1]);
        }
    }

    private function postInventory(string $path, array $fields, bool $json = false): TestResponse
    {
        $this->login();
        $this->withSession(); // retain other tabs' tempdata, excluded by session()->get()
        $security = config('Security');
        $hash = service('security')->getHash();
        $this->withHeaders(['X-Requested-With'=>'XMLHttpRequest', $security->headerName=>$hash,
            'Cookie'=>$security->cookieName . '=' . $hash]);
        try {
            if ($json) {
                return $this->withBody(json_encode($fields, JSON_THROW_ON_ERROR))->post($path);
            }
            return $this->post($path, $fields + [$security->tokenName=>$hash]);
        } finally {
            $this->withBody('')->withHeaders([]);
        }
    }

    private function inventoryRows(string $table): array
    {
        return $this->db->table($table)->where('clinic_id', $this->clinic)->orderBy('id')->get()->getResultArray();
    }

    private function inventorySnapshot(): array
    {
        $snapshot = [];
        foreach (['inventory', 'inventory_stock_movements', 'inventory_usage', 'inventory_batches',
            'inventory_supplier_links', 'inventory_reorder_items'] as $table) {
            $snapshot[$table] = $this->inventoryRows($table);
        }
        return $snapshot;
    }

    private function reorderForm(int $item, ?int $line = null): array
    {
        $revision = $this->formRevision($line ? '/inventory/reorder-list' : "/inventory/$item", $line ? "line-$line" : 'stock-reorder');
        return ['inventory_id'=>(string) $item, 'record_revision'=>$revision];
    }

    private function formRevision(string $path, string $scope): string
    {
        $this->login();
        $page = $this->withSession()->get($path);
        $page->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $revision = (new \DOMXPath($doc))->evaluate("string(//*[@id='$scope']//input[@name='record_revision']/@value)");
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $revision);
        return $revision;
    }

    public function testRejectedItemCreationReturnsOnlyToItsOwnForm(): void
    {
        $this->grantInventory('view', 'create', 'edit');
        $this->db->table('suppliers')->insert(['clinic_id'=>$this->clinic, 'name'=>'Local supplier', 'is_active'=>1]);
        $supplier = (string) $this->db->insertID();
        $before = $this->inventorySnapshot();
        $fields = ['category'=>'supplies', 'quantity'=>'-1', 'min_quantity'=>'0', 'unit_price'=>'0.00',
            'supplier_id'=>$supplier, 'supplier_sku'=>'Retained SKU', 'supplier_price_currency'=>'USD'];
        $full = $this->postInventory('/inventory/store', $fields + [
            'item_name'=>'Full draft', 'return_to'=>'inventory/low-stock?page=2',
        ])->getRedirectUrl();
        $dialog = $this->postInventory('/inventory/store', $fields + [
            'item_name'=>'Dialog draft', 'source_modal'=>'inventory_quick_create', 'return_to'=>'https://invalid.example/',
        ])->getRedirectUrl();
        self::assertMatchesRegularExpression('~/inventory/create\?retry=[a-f0-9]{32}$~D', $full);
        self::assertMatchesRegularExpression('~/inventory\?retry=[a-f0-9]{32}$~D', $dialog);
        foreach (['_ci_old_input','errors','error'] as $key) self::assertNull(session($key));
        service('superglobals')->setGlobalArray('post', []);
        $query = '?'.parse_url($full, PHP_URL_QUERY);
        try {
            $this->withSession()->get('/inventory'.$query);
            self::fail('The inventory list accepted a full-page draft.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            self::assertSame(404, $e->getCode());
        }
        session()->set(['_ci_old_input'=>['post'=>['item_name'=>'Unrelated tab', 'source_modal'=>'inventory_quick_create']],
            'error'=>'Unrelated error', 'errors'=>['notes'=>'Unrelated notes']]);
        $clean = $this->withSession()->get('/inventory/create');
        $clean->assertOK();
        self::assertStringNotContainsString('Unrelated', $clean->getBody());
        foreach ([
            ['/inventory/create'.$query.'&return_to=inventory', 'Full draft', 'Dialog draft', 'inventory/low-stock?page=2'],
            ['/inventory?'.parse_url($dialog, PHP_URL_QUERY), 'Dialog draft', 'Full draft', 'inventory'],
        ] as [$path, $name, $other, $back]) {
            $page = $this->withSession()->get($path);
            $page->assertOK();
            self::assertStringNotContainsString('Unrelated', $page->getBody());
            self::assertStringNotContainsString($other, $page->getBody());
            self::assertStringNotContainsString('invalid.example', $page->getBody());
            $doc = new \DOMDocument();
            $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
            $xp = new \DOMXPath($doc);
            $form = '//form[contains(@action,"/inventory/store")]';
            self::assertSame($name, $xp->evaluate("string($form//input[@name='item_name']/@value)"));
            self::assertSame($back, $xp->evaluate("string($form/input[@name='return_to']/@value)"));
            self::assertSame($supplier, $xp->evaluate("string($form//select[@name='supplier_id']/option[@selected]/@value)"));
            self::assertSame('Retained SKU', $xp->evaluate("string($form//input[@name='supplier_sku']/@value)"));
            self::assertSame('USD', $xp->evaluate("string($form//select[@name='supplier_price_currency']/option[@selected]/@value)"));
            self::assertSame('true', $xp->evaluate("string($form//input[@name='quantity']/@aria-invalid)"));
            self::assertTrue($xp->evaluate('boolean(//section[@role="alert" and @tabindex="-1"]//a[@href="#quantity"])'));
            self::assertSame($name === 'Dialog draft', $xp->evaluate('boolean(//dialog[@data-open-on-load="true"])'));
        }
        self::assertSame($before, $this->inventorySnapshot());
    }

    public function testStaleSupplierConfirmationDoesNotCreateASupplier(): void
    {
        $this->grantInventory('view', 'create', 'edit');
        $before = $this->inventoryRows('suppliers');
        $denied = $this->postInventory('/inventory/suppliers/quick-create', [
            'name'=>'Rejected supplier', 'rendered_context'=>'stale',
        ]);
        $denied->assertStatus(403);
        $denied->assertJSONFragment(['error'=>['code'=>'tenant_context_changed']], true);
        self::assertSame($before, $this->inventoryRows('suppliers'));
    }

    public function testReorderTopsUpOnlyThePreferredSupplierDraft(): void
    {
        $this->grantInventory('view', 'create', 'edit');
        foreach (['Original supplier', 'Preferred supplier'] as $name) {
            $this->db->table('suppliers')->insert(['clinic_id'=>$this->clinic, 'name'=>$name, 'is_active'=>1]);
            $suppliers[] = (int) $this->db->insertID();
        }
        [$original, $preferred] = $suppliers;
        $this->postInventory('/inventory/store', [
            'item_name'=>'Reorder fixture', 'category'=>'supplies', 'quantity'=>'3', 'min_quantity'=>'9',
            'unit_price'=>'0.00', 'supplier_id'=>(string) $original, 'preferred_order_qty'=>'8',
        ])->assertRedirect();
        $items = $this->inventoryRows('inventory');
        self::assertCount(1, $items);
        $item = (int) $items[0]['id'];
        self::assertSame($original, (int) $items[0]['supplier_id']);
        $path = '/inventory/reorder-list/add';
        $form = $this->reorderForm($item);
        $this->postInventory($path, $form)->assertJSONFragment([
            'success'=>true, 'reorder_supplier'=>'Original supplier', 'requested_qty'=>8,
        ], true);
        $originalDraft = $this->inventoryRows('inventory_reorder_items')[0];

        // The preferred mapping can change independently of the supplier recorded on the item.
        $this->postInventory("/inventory/$item/supplier-link", [
            'record_revision'=>$this->formRevision("/inventory/$item", 'stock-mapping'),
            'link_supplier_id'=>(string) $preferred, 'is_preferred'=>'1', 'preferred_order_qty'=>'5', 'last_unit_price'=>'',
        ])->assertRedirect();
        $links = $this->inventoryRows('inventory_supplier_links');
        self::assertSame([$original, $preferred], array_map('intval', array_column($links, 'supplier_id')));
        self::assertSame([0, 1], array_map('intval', array_column($links, 'is_preferred')));
        self::assertSame(5, (int) $links[1]['preferred_order_qty']);
        $this->postInventory($path, $form)->assertStatus(409);
        self::assertSame([$originalDraft], $this->inventoryRows('inventory_reorder_items'));
        $form = $this->reorderForm($item);
        $first = $this->postInventory($path, $form + ['notes'=>'Keep this note']);
        $first->assertStatus(200);
        $drafts = $this->inventoryRows('inventory_reorder_items');
        self::assertCount(2, $drafts);
        $draftId = (int) $drafts[1]['id'];
        $first->assertJSONFragment(['success'=>true, 'reorder_item_id'=>$draftId,
            'reorder_supplier'=>'Preferred supplier', 'requested_qty'=>5], true);

        $detail = $this->get("/inventory/$item");
        $detail->assertStatus(200);
        $detail->assertSee('Preferred supplier', 'dl#reorder-context');
        $detail->assertSeeInField('requested_qty', '5');
        $detail->assertSee('10', 'output#reorder-total');
        $this->postInventory($path, $form)->assertStatus(409);
        $lineForm = $this->reorderForm($item, $draftId);
        $form = $this->reorderForm($item);
        $topUp = $this->postInventory($path, $form + ['supplier_id'=>(string) $original, 'requested_qty'=>'2']);
        $topUp->assertStatus(200);
        $topUp->assertJSONFragment(['success'=>true, 'reorder_item_id'=>$draftId, 'requested_qty'=>7,
            'reorder_supplier'=>'Preferred supplier', 'message'=>lang('Inventory.reorderDraftSaved', [
                'supplier'=>'Preferred supplier', 'added'=>'2', 'total'=>'7',
            ])], true);
        $saved = $this->inventorySnapshot();
        $drafts = $saved['inventory_reorder_items'];
        self::assertCount(2, $drafts);
        self::assertSame($originalDraft, $drafts[0]);
        self::assertSame([$draftId, $item, $preferred, 7, $this->actor], [
            (int) $drafts[1]['id'], (int) $drafts[1]['inventory_id'], (int) $drafts[1]['supplier_id'],
            (int) $drafts[1]['requested_qty'], (int) $drafts[1]['created_by'],
        ]);
        self::assertSame('draft', $drafts[1]['status']);
        self::assertSame('Keep this note', $drafts[1]['notes']);
        self::assertSame($items, $saved['inventory']);
        self::assertSame(['initial_stock'], array_column($saved['inventory_stock_movements'], 'movement_type'));
        $this->get("/inventory/$item")->assertSee('12', 'output#reorder-total');

        $this->postInventory($path, $form)->assertStatus(409);
        $this->postInventory($path, ['inventory_id'=>$item])->assertStatus(409);
        foreach (['status'=>['status'=>'received'], 'contacted'=>['method'=>'phone'], 'delete'=>[]] as $action=>$fields) {
            $this->postInventory("/inventory/reorder-list/$draftId/$action", $lineForm + $fields)
                ->assertSessionHas('error', lang('Inventory.reorderLineChanged'));
            self::assertSame($saved, $this->inventorySnapshot());
        }
        $invalid = $this->postInventory($path, $this->reorderForm($item) + ['requested_qty'=>'0']);
        $invalid->assertStatus(400);
        $invalid->assertJSONFragment(['success'=>false], true);
        self::assertSame($saved, $this->inventorySnapshot());
    }

    private function linkedStockItem(): array
    {
        $this->grantInventory('view', 'edit');
        $suppliers = [];
        foreach (['Past supplier', 'Reorder supplier'] as $name) {
            $this->db->table('suppliers')->insert(['clinic_id'=>$this->clinic, 'name'=>$name, 'is_active'=>1]);
            $suppliers[] = (int) $this->db->insertID();
        }
        [$recorded, $preferred] = $suppliers;
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Supply',
            'supplier_id'=>$recorded, 'supplier'=>'Past supplier', 'category'=>'supplies', 'quantity'=>3,
            'min_quantity'=>9, 'unit_price'=>'0.00', 'unit'=>'boxes', 'status'=>'active', 'location'=>'Room 1']);
        $item = (int) $this->db->insertID();
        foreach ([$recorded, $preferred] as $supplier) {
            $isMain = $supplier === $preferred;
            $this->db->table('inventory_supplier_links')->insert([
                'clinic_id'=>$this->clinic, 'inventory_id'=>$item, 'supplier_id'=>$supplier,
                'is_preferred'=>(int) $isMain, 'preferred_order_qty'=>$isMain ? 8 : 4,
                'supplier_sku'=>$isMain ? 'CURRENT' : 'EARLIER', 'currency'=>$isMain ? 'USD' : 'ILS',
                'last_unit_price'=>$isMain ? '5.00' : '3.00',
                'notes'=>$isMain ? 'Keep the current terms' : 'Keep the earlier terms',
            ]);
        }
        return [$item, $recorded, $preferred];
    }

    private function itemFormValues(int $item, ?string $url = null, ?string $expectedError = null): array
    {
        $this->login();
        service('superglobals')->setGlobalArray('post', []);
        // CI Session::get() excludes all tempdata, including the target-bound recovery entry.
        $page = $this->withSession()->get($url ?? "/inventory/$item/edit");
        $page->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($page->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $xp = new \DOMXPath($doc);
        $message = trim($xp->evaluate('string(//section[@role="alert"]/p)'));
        self::assertSame($expectedError ?? '', $message);
        $values = [];
        foreach ($xp->query('//form[contains(@action,"/inventory/'.$item.'/update")]//*[@name and not(@disabled or ancestor::fieldset[@disabled])]') as $field) {
            $name = $field->getAttribute('name');
            if ($name === config('Security')->tokenName) continue;
            $values[$name] = match ($field->nodeName) {
                'select' => $xp->evaluate('string((option[@selected] | option[1][not(../option[@selected])])[1]/@value)', $field),
                'textarea' => $field->textContent,
                default => $field->getAttribute('value'),
            };
        }
        return $values;
    }

    public function testLocationEditPreservesRecordedSupplierAndSeparateReorderTerms(): void
    {
        [$item, $recorded, $preferred] = $this->linkedStockItem();
        $links = $this->inventoryRows('inventory_supplier_links');
        foreach ([0=>'Room 2', 1=>'Room 3'] as $active=>$room) {
            $this->db->table('suppliers')->where(['clinic_id'=>$this->clinic,'id'=>$recorded])->update(['is_active'=>$active]);
            $fields = $this->itemFormValues($item);
            self::assertSame((string) $recorded, $fields['supplier_id']);
            $fields['location'] = $room;
            $this->postInventory("/inventory/$item/update", $fields)->assertRedirect();
            $saved = $this->inventoryRows('inventory')[0];
            self::assertSame($room, $saved['location'], (string) session('error'));
            self::assertSame($recorded, (int) $saved['supplier_id']);
            self::assertSame($links, $this->inventoryRows('inventory_supplier_links'));
            self::assertSame($room, $this->itemFormValues($item)['location']);
            $this->get("/inventory/$item")->assertSee('Reorder supplier', 'dl#reorder-context');
        }
        $this->postInventory('/inventory/reorder-list/add', $this->reorderForm($item))
            ->assertJSONFragment(['success'=>true, 'requested_qty'=>8, 'reorder_supplier'=>'Reorder supplier'], true);
        self::assertSame($preferred, (int) $this->inventoryRows('inventory_reorder_items')[0]['supplier_id']);

        // Once the recorded supplier matches the active preference, only its own purchasing fields are editable here.
        $this->db->table('inventory')->where('clinic_id', $this->clinic)->where('id', $item)
            ->update(['supplier_id'=>$preferred, 'supplier'=>'Reorder supplier']);
        $fields = $this->itemFormValues($item);
        self::assertSame('CURRENT', $fields['supplier_sku']);
        self::assertSame('8', $fields['preferred_order_qty']);
        self::assertSame('USD', $fields['supplier_price_currency']);
        $fields['location'] = 'Room 4';
        $this->postInventory("/inventory/$item/update", $fields)->assertRedirect();
        self::assertSame('Room 4', $this->itemFormValues($item)['location']);
        self::assertSame($links, $this->inventoryRows('inventory_supplier_links'));
        $fields = $this->itemFormValues($item);
        $fields['preferred_order_qty'] = '12';
        $fields['supplier_sku'] = '0';
        unset($fields['supplier_price_currency'], $fields['supplier_last_unit_price']);
        $this->postInventory("/inventory/$item/update", $fields)->assertRedirect();
        $reopened = $this->itemFormValues($item);
        self::assertSame('12', $reopened['preferred_order_qty']);
        self::assertSame('0', $reopened['supplier_sku']);
        $linksAfter = $this->inventoryRows('inventory_supplier_links');
        foreach ($links as $index=>$link) {
            if ((int) $link['supplier_id'] === $preferred) {
                $link['preferred_order_qty'] = $linksAfter[$index]['preferred_order_qty'];
                $link['supplier_sku'] = '0';
                $link['updated_at'] = $linksAfter[$index]['updated_at'];
            }
            self::assertSame($link, $linksAfter[$index]);
        }
    }

    public function testLocationEditPreservesAnUnresolvedSupplierUntilExplicitUnlink(): void
    {
        [$item] = $this->linkedStockItem();
        $missing = 2147483500;
        self::assertSame(0, $this->db->table('suppliers')->where('id', $missing)->countAllResults());
        $this->db->table('inventory')->where('clinic_id', $this->clinic)->where('id', $item)->update(['supplier_id'=>$missing]);
        $before = $this->inventoryRows('inventory_supplier_links');
        $form = $this->itemFormValues($item);
        self::assertSame((string) $missing, $form['supplier_id']);
        $form['location'] = 'New room';
        $this->postInventory("/inventory/$item/update", $form)->assertRedirect();
        $now = $this->inventoryRows('inventory')[0];
        self::assertSame('New room', $now['location']);
        self::assertSame($missing, (int) $now['supplier_id']);
        self::assertSame('Past supplier', $now['supplier']);
        $form = $this->itemFormValues($item);
        $form['supplier_id'] = '';
        $this->postInventory("/inventory/$item/update", $form)->assertRedirect();
        self::assertNull($this->inventoryRows('inventory')[0]['supplier_id']);
        self::assertSame($before, $this->inventoryRows('inventory_supplier_links'));
    }

    public function testLocationEditCannotUndoNewerTermsForTheSameSupplier(): void
    {
        [$item, , $preferred] = $this->linkedStockItem();
        $this->db->table('inventory')->where('clinic_id', $this->clinic)->where('id', $item)
            ->update(['supplier_id'=>$preferred, 'supplier'=>'Reorder supplier']);
        $form = $this->itemFormValues($item);
        self::assertSame('8', $form['preferred_order_qty']);
        $this->db->table('inventory_supplier_links')->where(['clinic_id'=>$this->clinic, 'inventory_id'=>$item, 'supplier_id'=>$preferred])
            ->update(['preferred_order_qty'=>12, 'last_unit_price'=>7, 'supplier_sku'=>'REVISED']);
        $newer = $this->inventoryRows('inventory_supplier_links');
        $form['location'] = 'New room';
        $this->postInventory("/inventory/$item/update", $form)->assertRedirect();
        self::assertSame('Room 1', $this->inventoryRows('inventory')[0]['location']);
        self::assertSame($newer, $this->inventoryRows('inventory_supplier_links'));
        $form['preferred_order_qty'] = '9';
        $form['location'] = 'Conflicting edit';
        session()->set('_ci_previous_url', base_url('inventory/'.($item+1).'/edit'));
        $failed = $this->postInventory("/inventory/$item/update", $form);
        self::assertNull(session()->get('error'), 'Errors belong only to the rejected item');
        $retry = $failed->getRedirectUrl();
        self::assertSame("/inventory/$item/edit", parse_url($retry, PHP_URL_PATH));
        self::assertNull(session()->get('_ci_old_input')['post']['location'] ?? null);
        $reopened = $this->itemFormValues($item, "/inventory/$item/edit?".parse_url($retry, PHP_URL_QUERY),
            lang('Inventory.itemChanged'));
        self::assertSame('Room 1', $reopened['location']);
        self::assertSame('12', $reopened['preferred_order_qty']);
        self::assertSame('Room 1', $this->inventoryRows('inventory')[0]['location']);
        self::assertSame($newer, $this->inventoryRows('inventory_supplier_links'));
    }

    public function testInventoryEditDoesNotCombineTwoOperatorsPriceAndCurrency(): void
    {
        [$item, , $preferred] = $this->linkedStockItem();
        $this->db->table('inventory')->where(['clinic_id'=>$this->clinic,'id'=>$item])
            ->update(['supplier_id'=>$preferred, 'supplier'=>'Reorder supplier']);
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic,'item_name'=>'Other item',
            'category'=>'supplies','quantity'=>3,'min_quantity'=>2,'unit_price'=>'1.00','unit'=>'boxes',
            'status'=>'active','location'=>'Other room']);
        $other = (int) $this->db->insertID();
        $where = ['clinic_id'=>$this->clinic,'inventory_id'=>$item,'supplier_id'=>$preferred];
        foreach ([['currency','EUR','supplier_last_unit_price','6.00'],['last_unit_price','7.00','supplier_price_currency','GBP']] as [$key,$updated,$field,$input]) {
            $form = $this->itemFormValues($item);
            $this->itemFormValues($other);
            session()->set('_ci_previous_url', base_url("inventory/$other/edit"));
            $this->db->table('inventory_supplier_links')->where($where)->update([$key=>$updated]);
            $links = $this->inventoryRows('inventory_supplier_links');
            $items = $this->inventoryRows('inventory');
            $form['location'] = 'New record A';
            $form[$field] = $input;
            $failed = $this->postInventory("/inventory/$item/update", $form);
            self::assertNull(session()->get('error'), 'Errors belong only to the rejected item');
            self::assertSame($items, $this->inventoryRows('inventory'));
            self::assertSame($links, $this->inventoryRows('inventory_supplier_links'));
            $retry = $failed->getRedirectUrl();
            self::assertSame("/inventory/$item/edit", parse_url($retry, PHP_URL_PATH));
            $query = '?'.parse_url($retry, PHP_URL_QUERY);
            self::assertMatchesRegularExpression('/^\?retry=[0-9a-f]{32}$/D', $query);
            self::assertNull(session()->get('_ci_old_input')['post']['item_name'] ?? null);
            try {
                $this->withSession()->get("/inventory/$other/edit$query");
                self::fail('A different item accepted the retry token');
            } catch (\CodeIgniter\Exceptions\PageNotFoundException $error) {
                self::assertSame(404, $error->getCode());
            }
            $untouched = $this->itemFormValues($other);
            self::assertSame('Other item', $untouched['item_name']);
            self::assertSame('Other room', $untouched['location']);
            $reopened = $this->itemFormValues($item, "/inventory/$item/edit$query", lang('Inventory.itemChanged'));
            self::assertSame('Room 1', $reopened['location']);
            $stored = $this->db->table('inventory_supplier_links')->where($where)->get()->getRowArray();
            self::assertSame($stored['currency'], $reopened['supplier_price_currency']);
            self::assertSame($stored['last_unit_price'], $reopened['supplier_last_unit_price']);
        }
    }

    public function testRejectedSupplierDetailsCannotClearThePreferredMapping(): void
    {
        [$item, $recorded, $preferred] = $this->linkedStockItem();
        $links = $this->inventoryRows('inventory_supplier_links');
        $path = "/inventory/$item/supplier-link";
        $params = ['record_revision'=>$this->formRevision("/inventory/$item", 'stock-mapping'),
            'link_supplier_id'=>(string) $recorded, 'is_preferred'=>'1',
            'preferred_order_qty'=>'4', 'last_unit_price'=>'12.00', 'link_currency'=>'EUR'];
        $this->postInventory($path, ['rendered_context'=>'other-clinic'] + $params)->assertStatus(403);
        self::assertSame($links, $this->inventoryRows('inventory_supplier_links'));
        $failed = $this->postInventory($path, ['supplier_sku'=>str_repeat('X', 101)] + $params);
        $failed->assertRedirect();
        self::assertSame($links, $this->inventoryRows('inventory_supplier_links'));
        $this->postInventory($path, $params)->assertRedirectTo(base_url("inventory/$item"));
        $current = $this->inventoryRows('inventory_supplier_links');
        self::assertSame([1, 0], array_map('intval', array_column($current, 'is_preferred')));
        self::assertSame('EUR', $current[0]['currency']);
        self::assertSame('12.00', $current[0]['last_unit_price']);
        self::assertSame($preferred, (int) $current[1]['supplier_id']);
        $unlink = "$path/".$current[1]['id'].'/delete';
        $this->postInventory($unlink, [
            'rendered_context'=>'other-clinic', 'record_revision'=>$this->formRevision("/inventory/$item", 'stock-mapping'),
        ])->assertStatus(403);
        self::assertSame($current, $this->inventoryRows('inventory_supplier_links'));
        $this->postInventory($unlink, ['record_revision'=>$params['record_revision']])->assertRedirect();
        $this->postInventory($path, ['link_notes'=>'Stale'] + $params)->assertRedirect();
        self::assertSame($current, $this->inventoryRows('inventory_supplier_links'));
        $this->postInventory($unlink, ['record_revision'=>$this->formRevision("/inventory/$item", 'stock-mapping')])
            ->assertRedirectTo(base_url("inventory/$item"));
        self::assertSame([$current[0]], $this->inventoryRows('inventory_supplier_links'));
    }

    public function testLocationEditKeepsUnpreferredLinksSeparateFromInitialSetup(): void
    {
        [$item, $recorded] = $this->linkedStockItem();
        $this->db->table('inventory')->where('clinic_id', $this->clinic)->where('id', $item)
            ->update(['supplier_id'=>null, 'supplier'=>null]);
        $links = fn() => $this->db->table('inventory_supplier_links')->where(['clinic_id'=>$this->clinic,'inventory_id'=>$item]);
        $links()->update(['is_preferred'=>0]);
        $form = $this->itemFormValues($item);
        self::assertArrayNotHasKey('preferred_order_qty', $form);
        self::assertArrayNotHasKey('supplier_sku', $form);
        $links()->delete();
        $form = $this->itemFormValues($item);
        self::assertSame('', $form['supplier_sku']);
        $form['supplier_id'] = (string) $recorded;
        $form['supplier_sku'] = 'INITIAL';
        $form['preferred_order_qty'] = '4';
        $this->postInventory("/inventory/$item/update", $form)->assertRedirect();
        $reopened = $this->itemFormValues($item);
        self::assertSame('INITIAL', $reopened['supplier_sku']);
        self::assertSame('4', $reopened['preferred_order_qty']);
        self::assertSame(1, (int) $links()->get()->getRow('is_preferred'));
    }

    public function testReorderDistinguishesUnassignedAndForeignPreferredSupplier(): void
    {
        $this->grantInventory('view', 'edit');
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Unassigned stock',
            'category'=>'supplies', 'quantity'=>3, 'min_quantity'=>9, 'status'=>'active']);
        $item = (int) $this->db->insertID();
        $this->db->table('suppliers')->insert(['clinic_id'=>$this->otherClinic, 'name'=>'Foreign supplier', 'is_active'=>1]);
        $foreign = (int) $this->db->insertID();
        $mapping = $this->postInventory("/inventory/$item/supplier-link", [
            'record_revision'=>$this->formRevision("/inventory/$item", 'stock-mapping'),
            'link_supplier_id'=>(string) $foreign, 'is_preferred'=>'1', 'preferred_order_qty'=>'5',
        ]);
        $mapping->assertRedirect();
        $destination = $mapping->getRedirectUrl();
        self::assertSame("/inventory/$item", parse_url($destination, PHP_URL_PATH));
        self::assertSame('suppliers', parse_url($destination, PHP_URL_FRAGMENT));
        $retry = $this->withSession()->get("/inventory/$item?".parse_url($destination, PHP_URL_QUERY));
        $retry->assertOK();
        $retry->assertSee(lang('Inventory.chooseLocalSupplier'));
        $retry->assertDontSee('Foreign supplier');
        $doc = new \DOMDocument();
        $doc->loadHTML($retry->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($doc);
        self::assertSame('true', $xpath->evaluate("string(//*[@id='detail-link_supplier_id']/@aria-invalid)"));
        self::assertSame('5', $xpath->evaluate("string(//*[@id='stock-mapping']//input[@name='preferred_order_qty']/@value)"));
        self::assertSame([], $this->inventoryRows('inventory_supplier_links'));

        $path = '/inventory/reorder-list/add';
        $form = $this->reorderForm($item) + ['supplier_id'=>(string) $foreign];
        $unassigned = $this->postInventory($path, $form);
        $unassigned->assertStatus(200);
        $unassigned->assertJSONFragment(['success'=>true, 'reorder_supplier'=>lang('Inventory.noSupplier'), 'requested_qty'=>6], true);
        $drafts = $this->inventoryRows('inventory_reorder_items');
        self::assertCount(1, $drafts);
        self::assertNull($drafts[0]['supplier_id']);
        self::assertSame(6, (int) $drafts[0]['requested_qty']);

        // Simulate a previously stored link that can no longer resolve in this clinic.
        $key = ['clinic_id'=>$this->clinic, 'inventory_id'=>$item, 'supplier_id'=>$foreign];
        $this->db->table('inventory_supplier_links')->insert($key + ['is_preferred'=>1, 'preferred_order_qty'=>5]);
        $this->db->table('inventory_reorder_items')->insert($key + ['status'=>'draft', 'requested_qty'=>11]);
        $before = $this->inventorySnapshot();
        $response = $this->postInventory($path, ['inventory_id'=>(string) $item, 'requested_qty'=>'2']);
        $response->assertStatus(409);
        $response->assertJSONFragment(['success'=>false], true);
        self::assertStringNotContainsString('Foreign supplier', $response->getJSON());
        self::assertSame($before, $this->inventorySnapshot());
    }

    public function testUsageOnlyLoadsTheReviewedRowsAndKeepsRejectedSelectionsSeparate(): void
    {
        $this->grantInventory('view', 'edit');
        $this->login('ar');
        $item = ['clinic_id'=>$this->clinic, 'category'=>'supplies', 'unit'=>'pieces',
            'quantity'=>5, 'min_quantity'=>1, 'unit_price'=>'1.35', 'status'=>'active', 'created_by'=>$this->actor];
        for ($i = 1; $i <= 7; $i++) {
            $this->db->table('inventory')->insert(['item_name'=>"Test supplies $i", 'expiry_date'=>'2022-01-01'] + $item);
            $ids[] = (int) $this->db->insertID();
        }
        foreach ([['clinic_id'=>$this->otherClinic], ['quantity'=>0], ['status'=>'inactive']] as $offset=>$extra) {
            $this->db->table('inventory')->insert($extra + ['item_name'=>"Test supplies 0$offset"] + $item);
            // Active zero-stock items stay selectable for recorded shortages.
            if ($offset === 1) $emptyItem = (int)$this->db->insertID();
        }
        $treatment = ['clinic_id'=>$this->clinic, 'patient_id'=>$this->patient, 'created_by'=>$this->actor,
            'treatment_type'=>'comprehensive_oral_evaluation', 'treatment_name'=>'Synthetic procedure', 'status'=>'active'];
        $this->db->table('treatments')->insert(['treatment_id'=>'TX'.bin2hex(random_bytes(4))] + $treatment);
        $linked = (int) $this->db->insertID();
        $this->db->table('treatments')->insert(['treatment_id'=>'TX'.bin2hex(random_bytes(4)), 'deleted_at'=>date('Y-m-d H:i:s')] + $treatment);
        $page = $this->get('/inventory/usage');
        $page->assertOK();
        self::assertStringNotContainsString('Test supplies', $page->getBody());
        self::assertStringNotContainsString('Synthetic procedure', $page->getBody());
        $lookup = function (string $args): array {
            $page = $this->withSession()->get('/inventory/usage?lookup='.$args);
            $page->assertOK();
            $page->assertHeader('Cache-Control', 'no-store, private');
            return json_decode($page->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        };
        $first = $lookup('stock');
        $last = $lookup('stock&q=supplies&page=2');
        self::assertTrue($first['pagination']['more']);
        self::assertFalse($last['pagination']['more']);
        self::assertCount(5, $first['results']);
        self::assertSame(0, $first['results'][0]['quantity']);
        self::assertSame([$emptyItem,...$ids], array_map('intval', array_column([...$first['results'], ...$last['results']], 'id')));
        self::assertStringContainsString('2022-01-01', $last['results'][0]['warning']);
        self::assertSame('1.35', $last['results'][0]['price']);
        self::assertSame(5, $last['results'][0]['quantity']);
        $matches = $lookup('treatments&q=Synthetic%20Patient');
        self::assertCount(1, $matches['results']);
        self::assertSame(['id','text'], array_keys($matches['results'][0]));
        self::assertSame($linked, (int) $matches['results'][0]['id']);
        $this->get('/inventory/usage?lookup=stock&page=0')->assertStatus(400);
        $selected = $this->get('/inventory/usage?item_id='.$ids[6]);
        $selected->assertOK();
        self::assertStringContainsString('Test supplies 7', $selected->getBody());
        self::assertStringNotContainsString('Test supplies 6', $selected->getBody());

        $snapshot = $this->inventorySnapshot();
        $payload = ['request_key'=>'00000000'.bin2hex(random_bytes(20)), 'usage_date'=>date('Y-m-d'), 'treatment_id'=>$linked, 'items'=>[
            ['item_id'=>$ids[0], 'quantity'=>'3'], ['item_id'=>$ids[0], 'quantity'=>'4'],
        ]];
        // An active shortage is a valid, warned usage. Force a real validation failure instead.
        $payload['usage_date'] = '2099-02-30';
        foreach (['First notes', 'Second notes'] as $notes) {
            $failed = $this->postInventory('/inventory/record-usage', $payload + ['notes'=>$notes]);
            $failed->assertRedirect();
            $queries[] = parse_url($failed->getRedirectUrl(), PHP_URL_QUERY);
        }
        self::assertSame($snapshot, $this->inventorySnapshot());
        self::assertNotSame($queries[0], $queries[1]);
        $retry = $this->withSession()->get('/inventory/usage?'.$queries[0].'&item_id='.$ids[6]);
        $retry->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($retry->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $xp = new \DOMXPath($doc);
        $rows = [];
        foreach ($xp->query('//*[@data-usage-row and not(ancestor::template)]') as $node) {
            $rows[] = [
                $xp->evaluate('string(.//select/option[@selected]/@value)', $node),
                $xp->evaluate('string(.//input[@class="quantity-input"]/@value)', $node),
            ];
        }
        self::assertSame([[(string) $ids[0], '3'], [(string) $ids[0], '4']], $rows);
        $retry->assertSee('Test supplies 1');
        $retry->assertSee('First notes');
        $retry->assertDontSee('Second notes');
        $retry->assertDontSee('Test supplies 7');
        $retry->assertSee('Synthetic procedure');
        $this->db->table('inventory')->where('id', $ids[0])->update(['status'=>'inactive']);
        $this->db->table('treatments')->where('id', $linked)->update(['deleted_at'=>date('Y-m-d H:i:s')]);
        $retry = $this->withSession()->get('/inventory/usage?'.$queries[1]);
        $retry->assertOK();
        $retry->assertSee('Second notes');
        $retry->assertDontSee('Synthetic procedure');
        self::assertSame(2, substr_count($retry->getBody(), 'data-stock-unavailable'));
        self::assertStringContainsString('data-unlink-treatment', $retry->getBody());
        self::assertStringContainsString('id="treatment_id" required', $retry->getBody());
    }

    public function testInventoryViewerCannotReorderReceiveUseOrAdjustStock(): void
    {
        $this->grantInventory('view');
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Restricted stock',
            'category'=>'supplies', 'quantity'=>3, 'min_quantity'=>9, 'unit_price'=>0, 'status'=>'active']);
        $item = (int) $this->db->insertID();
        $this->db->table('inventory_stock_movements')->insert(['clinic_id'=>$this->clinic, 'inventory_id'=>$item,
            'movement_type'=>'initial_stock', 'quantity_change'=>3, 'quantity_before'=>0, 'quantity_after'=>3,
            'reference_type'=>'inventory_item', 'reference_id'=>$item, 'created_by'=>$this->actor]);
        $detail = $this->get("/inventory/$item");
        $detail->assertStatus(200);
        $detail->assertDontSeeElement('dialog#stock-reorder');
        self::assertStringNotContainsString('inventory/usage?item_id=', $detail->getBody());
        $this->get('/inventory/usage')->assertRedirectTo(base_url('inventory/usage-history'));
        foreach (['stock', 'treatments'] as $lookup) {
            $this->get('/inventory/usage?lookup='.$lookup)->assertStatus(403);
        }
        $before = $this->inventorySnapshot();
        foreach ([
            ['/inventory/reorder-list/add', ['inventory_id'=>$item, 'requested_qty'=>'2'], false],
            ["/inventory/$item/receive", ['quantity'=>2, 'lot_number'=>'Denied lot'], true],
            ['/inventory/record-usage', ['usage_date'=>date('Y-m-d'), 'items'=>[['item_id'=>$item, 'quantity'=>1]]], false],
            ["/inventory/$item/adjust", ['adjustment'=>1, 'type'=>'subtract', 'reason'=>'Stock count'], true],
        ] as [$path, $fields, $json]) {
            $denied = $this->postInventory($path, $fields, $json);
            $denied->assertStatus(403);
            $denied->assertJSONFragment(['error'=>['code'=>'forbidden']], true);
            self::assertSame($before, $this->inventorySnapshot(), $path);
        }
    }

    public function testUsageWarningsFollowClinicMidnightAndKeepReplayEvidence(): void
    {
        $this->setting('timezone', 'Asia/Tokyo');
        $this->login();
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Midnight',
            'category'=>'supplies', 'quantity'=>4, 'unit_price'=>0, 'status'=>'active', 'expiry_date'=>'2030-01-07']);
        $id = (int)$this->db->insertID();
        $service = new InventoryUsageService($this->db);
        $payload = ['usage_date'=>'2030-01-06', 'items'=>[['item_id'=>$id, 'quantity'=>1]]];
        $options = ['request_key'=>$service->requestKey($this->clinic)];
        try {
            \CodeIgniter\I18n\Time::setTestNow('2030-01-07 14:59:59', 'UTC');
            $selected = fn()=>\App\Services\TreatmentStock::selected($this->clinic, $payload['items'])[$id]['warning'];
            self::assertSame('', $selected());
            $before = $service->record($this->clinic, $payload, $this->actor, $options);
            self::assertTrue($before['success']);
            self::assertSame('', $before['warning']);
            \CodeIgniter\I18n\Time::setTestNow('2030-01-07 15:00:00', 'UTC');
            self::assertStringContainsString('2030-01-07', $selected());
            $replay = $service->record($this->clinic, $payload, $this->actor, $options);
            self::assertTrue($replay['replayed']);
            self::assertSame($before['usage_id'], $replay['usage_id']);
            self::assertSame('', $replay['warning']);
            $fresh = ['request_key'=>$service->requestKey($this->clinic)];
            $after = $service->record($this->clinic, $payload, $this->actor, $fresh);
            self::assertTrue($after['success']);
            self::assertStringContainsString('2030-01-07', $after['warning']);
            $this->setting('timezone', 'UTC');
            self::assertSame('', $selected());
            self::assertSame($after['warning'], $service->record($this->clinic, $payload, $this->actor, $fresh)['warning']);
            self::assertSame(2, (int)$this->db->table('inventory')->where('id', $id)->get()->getRow('quantity'));
        } finally {
            \CodeIgniter\I18n\Time::setTestNow();
        }
    }

    public function testLegacyTimezoneUsageDatesAndExpense(): void
    {
        $this->grantInventory('view', 'edit');
        $this->setting('timezone', 'Etc/GMT+5');
        $this->login();
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Clinic midnight',
            'category'=>'supplies', 'quantity'=>4, 'unit_price'=>5, 'status'=>'active', 'expiry_date'=>'2030-01-07']);
        $id = (int)$this->db->insertID();
        $service = new InventoryUsageService($this->db);
        try {
            foreach (['04:59:59'=>['2030-01-07','2030-01-07'], '05:00:00'=>['2030-01-08','2030-01-06']] as $utc=>[$today,$date]) {
                \CodeIgniter\I18n\Time::setTestNow('2030-01-08 '.$utc, 'UTC');
                self::assertStringContainsString('id="usage_date" min="1000-01-01" value="'.$today.'"', (string)$this->get('/inventory/usage')->response()->getBody());
                $options = ['request_key'=>$service->requestKey($this->clinic)];
                $payload = ['usage_date'=>$date, 'items'=>[['item_id'=>$id, 'quantity'=>1]]];
                $saved = $service->record($this->clinic, $payload, $this->actor, $options);
                self::assertTrue($saved['success']);
                self::assertSame($today === '2030-01-08', str_contains($saved['warning'], '2030-01-07'));
                $retry = $service->record($this->clinic, $payload, $this->actor, $options);
                self::assertTrue($retry['replayed']);
                self::assertSame($saved['warning'], $retry['warning']);
                self::assertSame($date, $this->db->table('inventory_usage')->where(['clinic_id'=>$this->clinic,
                    'id'=>$saved['usage_id']])->get()->getRow('usage_date'));
                $expense = $this->db->table('finances')->select('transaction_date,paid_date,total_amount')
                    ->where(['clinic_id'=>$this->clinic, 'source_entity_type'=>'inventory_usage',
                        'source_entity_id'=>$saved['usage_id']])->get()->getResultArray();
                self::assertSame([['transaction_date'=>$date, 'paid_date'=>$date, 'total_amount'=>'5.00']], $expense);
            }
        } finally {
            \CodeIgniter\I18n\Time::setTestNow();
        }
    }

    public function testExpiryChangesAtClinicMidnight(): void
    {
        $this->grantInventory('view');
        $this->setting('timezone', 'Asia/Tokyo');
        $ids = [];
        foreach (['Inactive'=>'2030-01-01', 'Empty'=>'2030-01-01', 'Yesterday'=>'2030-01-06', 'Today'=>'2030-01-07', 'Unknown'=>null, 'ForeignSentinel'=>'2030-01-01'] as $name=>$expiry) {
            $this->db->table('inventory')->insert([
                'clinic_id'=>$name === 'ForeignSentinel' ? $this->otherClinic : $this->clinic,
                'item_name'=>'Expiry' . $name, 'category'=>'supplies', 'quantity'=>$name === 'Empty' ? 0 : 1,
                'expiry_date'=>$expiry, 'status'=>$name === 'Inactive' ? 'inactive' : 'active',
            ]);
            $ids[$name] = $this->db->insertID();
        }

        // Tokyo crosses midnight while UTC and the application fallback remain on January 7.
        foreach (['14:59:59'=>1, '15:00:00'=>2] as $utc=>$count) {
            \CodeIgniter\I18n\Time::setTestNow('2030-01-07 ' . $utc, 'UTC');
            $this->login();
            $stats = $this->get('/inventory/stats');
            $stats->assertStatus(200);
            self::assertSame($count, (int) json_decode($stats->getJSON(), true, 512, JSON_THROW_ON_ERROR)['expired_items']);
            $list = $this->get('/inventory/expired');
            $list->assertStatus(200);
            $list->assertSee('ExpiryYesterday');
            $list->assertDontSee('ExpiryInactive');
            $list->assertDontSee('ExpiryEmpty');
            $history = $this->get('/inventory/expired?scope=history');
            $history->assertSee('ExpiryInactive');
            $history->assertSee('ExpiryEmpty');
            $history->assertDontSee('ForeignSentinel');
            $catalogue = $this->get('/inventory/getInventoryData');
            $catalogue->assertStatus(200);
            $data = json_decode($catalogue->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($count === 1 ? '2030-01-07' : '2030-01-08', $data['clinic_today']);
            self::assertContains('ExpiryToday', array_column($data['data'], 1));
            self::assertCount($count, $data['expiry_alerts']);
            self::assertArrayNotHasKey($ids['Empty'], $data['expiry_alerts']);
            self::assertArrayNotHasKey($ids['Inactive'], $data['expiry_alerts']);
            $this->get('/inventory/' . $ids['Empty'])->assertDontSee('record-expired-notice');
            $list->assertDontSee('ExpiryUnknown');
            $list->assertDontSee('ForeignSentinel');
            $detail = $this->get('/inventory/' . $ids['Today']);
            $detail->assertStatus(200);
            if ($count === 1) {
                $list->assertDontSee('ExpiryToday');
                $detail->assertDontSee('record-expired-notice');
            } else {
                $list->assertSee('ExpiryToday');
                $detail->assertSee('record-expired-notice');
            }
        }
        $this->db->table('inventory')->where(['id'=>$ids['Inactive'], 'clinic_id'=>$this->clinic])->update(['status'=>'active']);
        $this->get('/inventory/expired')->assertSee('ExpiryInactive');
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([3, 0], [$stats['expired_items'], $stats['batch_review_items']]);
    }

    private function reviewedReceiptCorrection(): array
    {
        $this->grantInventory('view', 'edit');
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Batch fixture',
            'category'=>'supplies', 'quantity'=>0, 'unit_price'=>0, 'status'=>'active']);
        $item = (int) $this->db->insertID();
        $path = "/inventory/$item";
        $this->postInventory("$path/receive", [
            'record_revision'=>$this->formRevision($path, 'stock-receive'),
            'quantity'=>4, 'lot_number'=>'Delivery', 'unit_cost'=>'2.50',
        ], true)->assertJSONFragment(['success'=>true, 'new_quantity'=>4], true);
        $receipt = $this->inventoryRows('inventory_stock_movements')[0];
        $source = (int) $receipt['id'];
        $input = [
            'record_revision'=>$this->formRevision("$path?movement=$source", 'stock-correction'),
            'source_movement_id'=>(string) $source, 'batch_page'=>'1', 'adjustment'=>'2',
            'correction_reason'=>'return', 'reason'=>'Damaged packaging',
        ];
        return [$path, $receipt, $input];
    }

    public function testReceiptCorrectionLinksOriginalAndBatchAndRejectsReplay(): void
    {
        [$path, $receipt, $input] = $this->reviewedReceiptCorrection();
        $result = $this->postInventory("$path/adjust", $input, true);
        $result->assertOK();
        $after = $this->inventorySnapshot();
        self::assertCount(2, $after['inventory_stock_movements']);
        [$original, $correction] = $after['inventory_stock_movements'];
        self::assertSame($receipt, $original);
        $result->assertJSONFragment(['success'=>true, 'movement_id'=>(int) $correction['id'], 'new_quantity'=>2], true);
        self::assertSame('stock_correction', $correction['reference_type']);
        self::assertSame((int) $receipt['id'], (int) $correction['reference_id']);
        self::assertSame('manual_adjust_out', $correction['movement_type']);
        self::assertSame(4, (int) $correction['quantity_before']);
        self::assertSame(-2, (int) $correction['quantity_change']);
        self::assertSame(2, (int) $correction['quantity_after']);
        self::assertSame(2.5, (float) $correction['unit_cost']);
        self::assertSame(5.0, (float) $correction['total_cost']);
        self::assertSame($this->actor, (int) $correction['created_by']);
        self::assertStringContainsString($input['reason'], $correction['notes']);
        self::assertSame(2, (int) $after['inventory'][0]['quantity']);
        self::assertCount(1, $after['inventory_batches']);
        $batch = $after['inventory_batches'][0];
        self::assertSame((int) $batch['id'], (int) $receipt['batch_id']);
        self::assertSame((int) $batch['id'], (int) $correction['batch_id']);
        self::assertSame(4, (int) $batch['received_qty']);
        self::assertSame(2, (int) $batch['remaining_qty']);

        // The remaining two units could still be returned with a fresh review.
        $replay = $this->postInventory("$path/adjust", $input, true);
        $replay->assertStatus(409);
        $replay->assertJSONFragment(['success'=>false, 'review_required'=>true], true);
        self::assertSame($after, $this->inventorySnapshot());

        $this->login();
        $review = $this->withSession()->get("$path?movement=".$receipt['id']);
        $review->assertOK();
        $doc = new \DOMDocument();
        $doc->loadHTML($review->getBody(), LIBXML_NONET | LIBXML_NOERROR);
        $xpath = new \DOMXPath($doc);
        self::assertSame('2', $xpath->evaluate("string(//*[@id='correction-qty']/@max)"));
        $historyText = $xpath->evaluate("string(//*[@id='stock-correction']//ul[@data-correction-history])");
        self::assertStringContainsString('#' . $correction['id'], $historyText);
        self::assertStringContainsString((string) $correction['quantity_change'], $historyText);
        self::assertStringContainsString($input['reason'], $historyText);
    }

    public function testDepletedUsageCorrectionRestoresOnlyProvenLotAndPreservesCogs(): void
    {
        $this->setting('finance_auto_post_inventory_cogs', 1);
        [$path, $receipt] = $this->reviewedReceiptCorrection();
        $item = (int) $receipt['inventory_id'];
        $this->login();
        $usage = (new InventoryUsageService($this->db))->record($this->clinic, [
            'usage_date'=>'2026-12-19', 'items'=>[['item_id'=>$item, 'quantity'=>4]],
        ], $this->actor);
        self::assertTrue($usage['success']);
        $before = $this->inventorySnapshot();
        $source = $before['inventory_stock_movements'][1];
        self::assertSame($receipt['batch_id'], $source['batch_id']);
        self::assertSame(0, (int) $before['inventory_batches'][0]['remaining_qty']);
        $finance = $this->inventoryRows('finances');
        self::assertContains('inventory_cogs', array_column($finance, 'expense_category'));
        $input = [
            'record_revision'=>$this->formRevision("$path?movement=".$source['id'], 'stock-correction'),
            'source_movement_id'=>$source['id'], 'adjustment'=>2, 'correction_reason'=>'unused',
        ];
        $this->postInventory("$path/adjust", $input, true)->assertJSONFragment(['success'=>true, 'new_quantity'=>2], true);
        $after = $this->inventorySnapshot();
        self::assertSame($before['inventory_usage'], $after['inventory_usage']);
        self::assertSame($finance, $this->inventoryRows('finances'));
        self::assertSame([$receipt, $source], array_slice($after['inventory_stock_movements'], 0, 2));
        $correction = $after['inventory_stock_movements'][2];
        self::assertSame((int) $source['id'], (int) $correction['reference_id']);
        self::assertSame($receipt['batch_id'], $correction['batch_id']);
        self::assertSame(5.0, (float) $correction['total_cost']);
        $lots = new InventoryBatchModel($this->db);
        self::assertSame(2, (int) $lots->getByInventory($this->clinic, $item)[0]['balance_qty']);
        $this->postInventory("$path/adjust", $input, true)->assertStatus(409);
        self::assertSame($after, $this->inventorySnapshot());
        (new InventoryStockService($this->db))->adjust($this->clinic, $item, 1, 'subtract', 'Count', $this->actor);
        self::assertSame(1, (int) $lots->getByInventory($this->clinic, $item)[0]['remaining_qty']);
    }

    public function testMovementCorrectionFindsReceiptBeyondFirstHundredLots(): void
    {
        [$path, $receipt, $input] = $this->reviewedReceiptCorrection();
        $item = (int) $receipt['inventory_id'];
        $batch = $this->inventoryRows('inventory_batches')[0];
        $move = $receipt;
        unset($batch['id'], $move['id']);
        // Dated receipts sort before the original undated lot. Keep a continuous ledger.
        for ($index = 1; $index <= 100; $index++) {
            $this->db->table('inventory_stock_movements')->insert([
                'batch_id'=>null, 'quantity_before'=>4 * $index, 'quantity_after'=>4 * ($index + 1),
            ] + $move);
            $movementId = $this->db->insertID();
            $this->db->table('inventory_batches')->insert([
                'source_movement_id'=>$movementId, 'expiry_date'=>'2099-01-01', 'lot_number'=>"Later $index",
            ] + $batch);
            $batchId = $this->db->insertID();
            $this->db->table('inventory_stock_movements')->where(['clinic_id'=>$this->clinic, 'id'=>$movementId])
                ->update(['batch_id'=>$batchId]);
        }
        $this->db->table('inventory')->where(['clinic_id'=>$this->clinic, 'id'=>$item])->update(['quantity'=>404]);
        $lots = new InventoryBatchModel($this->db);
        self::assertSame($receipt['batch_id'], $lots->getByInventory($this->clinic, $item, 100, 100)[0]['id']);
        $input['record_revision'] = $this->formRevision("$path?movement=".$receipt['id'], 'stock-correction');
        $this->postInventory("$path/adjust", $input, true)->assertJSONFragment(['success'=>true, 'new_quantity'=>402], true);
        $rows = $this->inventoryRows('inventory_batches');
        self::assertSame(2, (int) $rows[0]['remaining_qty']);
        self::assertSame(402, array_sum(array_column($rows, 'remaining_qty')));
    }

    public function testMissingOriginalCostBlocksOtherwiseCorrectableReceipt(): void
    {
        [$path, $receipt, $input] = $this->reviewedReceiptCorrection();
        $this->db->table('inventory_stock_movements')->where(['clinic_id'=>$this->clinic, 'id'=>$receipt['id']])
            ->update(['unit_cost'=>null]);
        $this->assertBlockedCorrection($path, $input, 'unknownCost');
    }

    public function testUnassignedUsageCannotBeCorrectedEvenWithFreshRevision(): void
    {
        [$path, $receipt, $input] = $this->reviewedReceiptCorrection();
        $item = (int) $receipt['inventory_id'];
        $this->postInventory("$path/receive", [
            'record_revision'=>$this->formRevision($path, 'stock-receive'), 'quantity'=>4, 'lot_number'=>'Second',
        ], true)->assertJSONFragment(['success'=>true], true);
        $this->login();
        $usage = (new InventoryUsageService($this->db))->record($this->clinic, [
            'usage_date'=>'2026-12-19', 'items'=>[['item_id'=>$item, 'quantity'=>1]],
        ], $this->actor);
        self::assertTrue($usage['success']);
        $source = $this->inventoryRows('inventory_stock_movements')[2];
        self::assertNull($source['batch_id']);
        $input['source_movement_id'] = $source['id'];
        $input['adjustment'] = 1;
        $input['correction_reason'] = 'unused';
        $this->assertBlockedCorrection($path, $input, 'unassigned');
    }

    private function assertBlockedCorrection(string $path, array $input, string $reason): void
    {
        $before = $this->inventorySnapshot();
        $input['record_revision'] = $this->formRevision($path, 'stock-adjust');
        $this->login();
        $review = $this->withSession()->get("$path?movement=".$input['source_movement_id']);
        $review->assertSee(lang('StockCorrection.'.$reason));
        $review->assertDontSeeElement('#correction-qty');
        $this->postInventory("$path/adjust", $input, true)->assertJSONFragment(['success'=>false], true);
        self::assertSame($before, $this->inventorySnapshot());
    }

    public function testReceiptCorrectionRejectsExcessQuantityWithoutChangingStock(): void
    {
        [$path, , $input] = $this->reviewedReceiptCorrection();
        $before = $this->inventorySnapshot();
        $input['adjustment'] = '5';
        $result = $this->postInventory("$path/adjust", $input, true);
        $result->assertOK();
        $result->assertJSONFragment(['success'=>false, 'review_required'=>false], true);
        self::assertSame($before, $this->inventorySnapshot());
    }

    public function testStockReviewRejectsReplayEvenAfterQuantityAndItemReturnToOriginal(): void
    {
        [$item] = $this->linkedStockItem();
        $path = "/inventory/$item";
        $original = $this->inventoryRows('inventory')[0];
        $edit = $this->itemFormValues($item);
        $receive = ['record_revision'=>$this->formRevision($path, 'stock-receive'), 'quantity'=>2, 'lot_number'=>'Delivery'];
        $adjust = ['record_revision'=>$this->formRevision($path, 'stock-adjust'), 'type'=>'subtract', 'adjustment'=>2];
        $this->postInventory("$path/receive", $receive, true)->assertJSONFragment(['success'=>true, 'new_quantity'=>5], true);
        $this->postInventory("$path/adjust", $adjust, true)->assertStatus(409);
        $fresh = ['record_revision'=>$this->formRevision($path, 'stock-adjust')] + $adjust;
        $this->postInventory("$path/adjust", $fresh, true)->assertJSONFragment(['success'=>true, 'new_quantity'=>3], true);
        $this->db->table('inventory')->where(['clinic_id'=>$this->clinic, 'id'=>$item])->update(['updated_at'=>$original['updated_at']]);
        self::assertSame($original, $this->inventoryRows('inventory')[0]);
        $before = $this->inventorySnapshot();
        self::assertCount(2, $before['inventory_stock_movements']);
        self::assertCount(1, $before['inventory_batches']);
        foreach (['receive'=>$receive, 'adjust'=>$adjust] as $action=>$payload) {
            foreach ([$payload, array_diff_key($payload, ['record_revision'=>true])] as $input) {
                $result = $this->postInventory("$path/$action", $input, true);
                $result->assertStatus(409);
                $result->assertJSONFragment(['success'=>false, 'review_required'=>true], true);
            }
        }
        $this->postInventory("$path/update", ['location'=>'Outdated'] + $edit)->assertRedirect();
        self::assertSame($before, $this->inventorySnapshot());
    }

    public function testEditRetryCannotRebaseARejectedDraftOntoNewerItemDetails(): void
    {
        [$item] = $this->linkedStockItem();
        $form = $this->itemFormValues($item);
        $path = "/inventory/$item";
        $invalid = ['location'=>'My draft', 'item_name'=>'X'] + $form;
        $first = $this->postInventory("$path/update", $invalid)->getRedirectUrl();
        $draft = $this->itemFormValues($item, "$path/edit?".parse_url($first, PHP_URL_QUERY));
        self::assertSame('My draft', $draft['location']);
        $later = $this->postInventory("$path/update", $invalid)->getRedirectUrl();
        $this->db->table('inventory')->where(['clinic_id'=>$this->clinic, 'id'=>$item])
            ->update(['location'=>'New room','unit_price'=>'2.50']);
        $before = $this->inventorySnapshot();
        $this->postInventory("$path/update", $form)->assertRedirect();
        $result = $this->itemFormValues($item, "$path/edit?".parse_url($later, PHP_URL_QUERY), lang('Inventory.itemChanged'));
        self::assertSame('New room', $result['location']);
        self::assertSame('2.50', $result['unit_price']);
        self::assertSame($before, $this->inventorySnapshot());
    }

    public function testDeleteReviewsTheSameItemInCatalogueAndDetail(): void
    {
        $this->grantInventory('view', 'delete');
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Unused',
            'category'=>'supplies', 'quantity'=>0, 'unit_price'=>0, 'status'=>'active']);
        $item = (int) $this->db->insertID();
        $path = "/inventory/$item";
        $revision = $this->formRevision($path, 'stock-delete');
        $catalogue = json_decode($this->get('/inventory/getInventoryData?presentation=studio')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($revision, $catalogue['delete_revisions'][$item]);
        $this->db->table('inventory')->where(['clinic_id'=>$this->clinic,'id'=>$item])->update(['notes'=>'Keep this']);
        $attempt = function (string $value) use ($path): TestResponse {
            $this->login();
            $security = config('Security');
            $hash = service('security')->getHash();
            return $this->withHeaders(['X-Requested-With'=>'XMLHttpRequest', 'X-Record-Revision'=>$value,
                $security->headerName=>$hash, 'Cookie'=>$security->cookieName.'='.$hash])->delete($path);
        };
        $attempt($revision)->assertStatus(409);
        self::assertSame('Keep this', $this->inventoryRows('inventory')[0]['notes']);
        $attempt($this->formRevision($path, 'stock-delete'))->assertJSONFragment(['success'=>true], true);
        self::assertSame([], $this->inventoryRows('inventory'));
    }

    public function testReceiptsConsumptionAndMixedBatchReview(): void
    {
        $this->grantInventory('view', 'edit');
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Batch fixture',
            'category'=>'supplies', 'quantity'=>0, 'unit_price'=>0, 'status'=>'active']);
        $item = (int) $this->db->insertID();
        $receive = function (string $lot, string $expiry = '2020-01-01') use ($item): int {
            $this->login();
            try {
                $revision = $this->formRevision("/inventory/$item", 'stock-receive');
                $response = $this->withBody(json_encode(['record_revision'=>$revision, 'quantity'=>4, 'lot_number'=>$lot, 'batch_expiry_date'=>$expiry]))
                    ->withHeaders(['X-Requested-With'=>'XMLHttpRequest', 'X-CSRF-TOKEN'=>service('security')->getHash()])
                    ->post("/inventory/$item/receive");
                $response->assertOK();
                $data = json_decode($response->getJSON(), true, 512, JSON_THROW_ON_ERROR);
                self::assertTrue($data['success']);
                return (int) $data['batch_id'];
            } finally {
                $this->withBody('')->withHeaders([]);
            }
        };
        $batchId = $receive('Only source');
        $stock = new InventoryStockService($this->db);
        $batches = new InventoryBatchModel($this->db);
        $rows = fn() => $batches->getByInventory($this->clinic, $item);
        $usage = (new InventoryUsageService($this->db))->record($this->clinic, [
            'usage_date'=>'2026-12-19', 'items'=>[['item_id'=>$item, 'quantity'=>2]],
        ], $this->actor);
        self::assertTrue($usage['success']);
        self::assertSame(2, (int) $rows()[0]['remaining_qty']);
        $history = (new InventoryStockMovementModel($this->db))->getLedgerByClinic($this->clinic, ['inventory_id'=>$item]);
        self::assertSame($batchId, (int) $history['rows'][0]['batch_id']);
        self::assertSame(1, $stock->adjust($this->clinic, $item, 1, 'subtract', 'Count', $this->actor));
        self::assertSame(1, (int) $rows()[0]['balance_qty']);
        $this->login();
        $this->get('/inventory/expired')->assertSee('Batch fixture');
        $this->get("/inventory/$item")->assertSee('Expired batch');
        $receive('Other source');
        self::assertSame(4, $stock->adjust($this->clinic, $item, 1, 'subtract', 'Count', $this->actor));
        self::assertSame([null, null], array_column($rows(), 'balance_qty'));
        self::assertSame(4, (int) $rows()[0]['unallocated_qty']);
        $this->login('ar');
        $this->get("/inventory/$item")->assertSee('غير معروفة');
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([0, 1], [$stats['expired_items'], $stats['batch_review_items']]);
        $this->get('/inventory/expired')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=review')->assertSee('Batch fixture');
        self::assertSame(0, $stock->adjust($this->clinic, $item, 4, 'subtract', 'Count', $this->actor));
        self::assertSame([0, 0], array_map('intval', array_column($rows(), 'remaining_qty')));
        $this->get('/inventory/expired')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=review')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=history')->assertSee('Batch fixture');

        $key = ['id'=>$item, 'clinic_id'=>$this->clinic];
        $this->db->table('inventory')->where($key)->update(['expiry_date'=>'2020-01-01']);
        $receive('Replacement', '2099-01-01');
        $this->get('/inventory/expired')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=review')->assertDontSee('Batch fixture');
        $this->get('/inventory/expired?scope=history')->assertSee('Batch fixture');
        $this->get("/inventory/$item")->assertDontSee('record-expired-notice');
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([0, 0], [$stats['expired_items'], $stats['batch_review_items']]);
        self::assertSame('2020-01-01', $this->db->table('inventory')->where($key)->get()->getRow('expiry_date'));
        self::assertSame([4, 0, 0], array_map('intval', array_column($rows(), 'remaining_qty')));
        self::assertSame(5, $stock->adjust($this->clinic, $item, 1, 'add', 'Loose', $this->actor));
        $this->get('/inventory/expired?scope=review')->assertSee('Batch fixture');
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([0, 1], [$stats['expired_items'], $stats['batch_review_items']]);
    }

    public function testActiveShortagesAndLocalizedHistoryKeepDistinctScopes(): void
    {
        $this->grantInventory('view');
        $this->login('ar');
        $category = lang('Inventory.categorySupplies', [], 'ar');
        foreach (['active', 'inactive', 'discontinued'] as $status) {
            $this->db->table('inventory')->insert([
                'clinic_id'=>$this->clinic, 'item_name'=>'Stock '.$status, 'category'=>'supplies',
                'quantity'=>0, 'min_quantity'=>1, 'unit_price'=>1, 'status'=>$status,
            ]);
            $ids[$status] = (int) $this->db->insertID();
        }
        $stats = json_decode($this->get('/inventory/stats')->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([3, 1, 1, 1], [
            $stats['total_items'], $stats['active_items'], $stats['low_stock_items'], $stats['out_of_stock_items'],
        ]);
        foreach (['getInventoryData'=>3, 'getLowStockData'=>1] as $endpoint=>$expected) {
            $result = $this->get('/inventory/'.$endpoint.'?'.http_build_query(['search'=>['value'=>$category]]));
            $data = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame([$expected, $expected, $expected], [$data['recordsTotal'], $data['recordsFiltered'], count($data['data'])]);
            if ($expected === 1) self::assertSame($ids['active'], $data['data'][0][0]);
        }
        $item = $ids['inactive'];
        $base = ['clinic_id'=>$this->clinic, 'inventory_id'=>$item, 'reference_id'=>$item,
            'quantity_change'=>1, 'quantity_before'=>0, 'quantity_after'=>1, 'created_at'=>'2026-12-01 12:00:00'];
        $this->db->table('inventory_stock_movements')->insert($base + ['movement_type'=>'receive_stock', 'reference_type'=>'inventory_receive']);
        $receipt = (int) $this->db->insertID();
        $this->db->table('inventory_stock_movements')->insertBatch(array_fill(0, 100,
            $base + ['movement_type'=>'manual_adjust_in', 'reference_type'=>'inventory_adjustment']));
        $ledger = $this->get('/inventory/movements?'.http_build_query(['q'=>$category, 'page'=>2]));
        $ledger->assertOK();
        self::assertStringContainsString("?received=$receipt", $ledger->getBody());
        self::assertStringContainsString('#stock-received', $ledger->getBody());
        $page = $this->get("/inventory/$item?received=$receipt");
        $page->assertSeeElement('#stock-received');
        self::assertStringNotContainsString('finance/expenses/create?stock_receipt', $page->getBody());
        $this->get('/inventory/'.$ids['active'].'?received='.$receipt)->assertDontSeeElement('#stock-received');
    }

    public function testTiedPagesAndHistoricalOptionsAreClinicScoped(): void
    {
        $ledger = new InventoryStockMovementModel($this->db);
        foreach ([$this->clinic => 237, $this->otherClinic => 13] as $clinic => $count) {
            $items = array_fill(0, 106, [
                'clinic_id'=>$clinic, 'item_name'=>'Same name', 'category'=>'supplies', 'quantity'=>0,
            ]);
            $items[105]['item_name'] = 'Zinc نهاية';
            $this->db->table('inventory')->insertBatch($items);
            $ids = array_column($this->db->table('inventory')->where('clinic_id', $clinic)
                ->orderBy('id')->get()->getResultArray(), 'id');
            if ($clinic === $this->clinic) $ours = $ids;
            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'clinic_id'=>$clinic, 'inventory_id'=>$ids[$i === 0 ? 105 : 0],
                    'movement_type'=>'usage_consume', 'quantity_change'=>-1,
                    'quantity_before'=>1, 'quantity_after'=>0, 'notes'=>'Movement '.$i,
                    'created_at'=>'2026-12-10 23:59:59',
                ];
            }
            $this->db->table('inventory_stock_movements')->insertBatch($rows);
        }

        self::assertSame(0, $ledger->getLedgerByClinic($this->otherClinic)['total']);
        self::assertSame([], $ledger->ledgerItems($this->otherClinic, '', 1)['results']);
        $filters = ['date_from'=>'2026-12-10', 'date_to'=>'2026-12-10', 'movement_type'=>'usage_consume', 'q'=>'Movement'];
        $all = [];
        foreach ([1=>100, 2=>100, 3=>37] as $page=>$count) {
            $result = $ledger->getLedgerByClinic($this->clinic, $filters + compact('page'));
            self::assertSame(237, $result['total']);
            self::assertCount($count, $result['rows']);
            array_push($all, ...array_column($result['rows'], 'notes'));
        }
        self::assertSame(array_map(static fn($i) => 'Movement '.$i, range(236, 0)), $all);
        self::assertSame(0, $ledger->getLedgerByClinic($this->clinic, ['date_from'=>'2026-12-11'])['total']);
        self::assertSame(0, $ledger->getLedgerByClinic($this->clinic, ['inventory_id'=>$ids[0]])['total']);
        $last = $ledger->getLedgerByClinic($this->clinic, ['inventory_id'=>$ours[105], 'page'=>99]);
        self::assertSame(1, $last['total']);
        self::assertSame('Zinc نهاية', $last['rows'][0]['item_name']);
        self::assertCount(37, $ledger->getLedgerByClinic($this->clinic, ['limit'=>200, 'page'=>2])['rows']);
        self::assertSame(array_map('intval', array_slice($ours, 5, 5)),
            array_column($ledger->ledgerItems($this->clinic, '', 2)['results'], 'id'));
        self::assertSame([(int) $ours[105]], array_column($ledger->ledgerItems($this->clinic, 'نهاية', 1)['results'], 'id'));
        // A historical item no longer in this clinic cannot supply its current label.
        $this->db->table('inventory')->where('id', $ours[105])->update(['clinic_id'=>$this->otherClinic]);
        $orphan = $ledger->getLedgerByClinic($this->clinic, ['inventory_id'=>$ours[105]]);
        self::assertSame(1, $orphan['total']);
        self::assertNull($orphan['rows'][0]['item_name']);
        self::assertNull($orphan['rows'][0]['batch_lot_number']);
    }
}
