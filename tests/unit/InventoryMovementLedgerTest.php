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
        $form = ['inventory_id'=>(string) $item];
        $this->postInventory($path, $form)->assertJSONFragment([
            'success'=>true, 'reorder_supplier'=>'Original supplier', 'requested_qty'=>8,
        ], true);
        $originalDraft = $this->inventoryRows('inventory_reorder_items')[0];

        // The preferred mapping can change independently of the supplier recorded on the item.
        $this->postInventory("/inventory/$item/supplier-link", [
            'link_supplier_id'=>(string) $preferred, 'is_preferred'=>'1', 'preferred_order_qty'=>'5', 'last_unit_price'=>'',
        ])->assertRedirect();
        $links = $this->inventoryRows('inventory_supplier_links');
        self::assertSame([$original, $preferred], array_map('intval', array_column($links, 'supplier_id')));
        self::assertSame([0, 1], array_map('intval', array_column($links, 'is_preferred')));
        self::assertSame(5, (int) $links[1]['preferred_order_qty']);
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

        $invalid = $this->postInventory($path, $form + ['requested_qty'=>'0']);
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
        $this->postInventory('/inventory/reorder-list/add', ['inventory_id'=>$item])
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
        self::assertSame('New room', $this->inventoryRows('inventory')[0]['location']);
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
            lang('Inventory.supplierTermsChanged'));
        self::assertSame('Conflicting edit', $reopened['location']);
        self::assertSame('12', $reopened['preferred_order_qty']);
        self::assertSame('New room', $this->inventoryRows('inventory')[0]['location']);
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
            $reopened = $this->itemFormValues($item, "/inventory/$item/edit$query", lang('Inventory.supplierTermsChanged'));
            self::assertSame('New record A', $reopened['location']);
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
        $params = ['link_supplier_id'=>(string) $recorded, 'is_preferred'=>'1',
            'preferred_order_qty'=>'4', 'last_unit_price'=>'12.00', 'link_currency'=>'EUR'];
        $failed = $this->postInventory($path, ['supplier_sku'=>str_repeat('X', 101)] + $params);
        $failed->assertRedirect();
        self::assertSame($links, $this->inventoryRows('inventory_supplier_links'));
        $this->postInventory($path, $params)->assertRedirectTo(base_url("inventory/$item"));
        $current = $this->inventoryRows('inventory_supplier_links');
        self::assertSame([1, 0], array_map('intval', array_column($current, 'is_preferred')));
        self::assertSame('EUR', $current[0]['currency']);
        self::assertSame('12.00', $current[0]['last_unit_price']);
        self::assertSame($preferred, (int) $current[1]['supplier_id']);
        $this->postInventory("$path/".$current[1]['id'].'/delete', [])->assertRedirectTo(base_url("inventory/$item"));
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
            'link_supplier_id'=>(string) $foreign, 'is_preferred'=>'1', 'preferred_order_qty'=>'5',
        ]);
        $mapping->assertRedirect();
        $mapping->assertSessionHas('error', 'Supplier not found in this clinic.');
        self::assertSame([], $this->inventoryRows('inventory_supplier_links'));

        $path = '/inventory/reorder-list/add';
        $form = ['inventory_id'=>(string) $item, 'supplier_id'=>(string) $foreign];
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

    public function testReceiptsConsumptionAndMixedBatchReview(): void
    {
        $this->grantInventory('view', 'edit');
        $this->db->table('inventory')->insert(['clinic_id'=>$this->clinic, 'item_name'=>'Batch fixture',
            'category'=>'supplies', 'quantity'=>0, 'unit_price'=>0, 'status'=>'active']);
        $item = (int) $this->db->insertID();
        $receive = function (string $lot, string $expiry = '2020-01-01') use ($item): int {
            $this->login();
            try {
                $response = $this->withBody(json_encode(['quantity'=>4, 'lot_number'=>$lot, 'batch_expiry_date'=>$expiry]))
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
