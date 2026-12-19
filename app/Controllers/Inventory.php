<?php

namespace App\Controllers;

use App\Libraries\FormRetry;
use App\Models\InventoryModel;
use App\Models\InventoryItemTemplateModel;
use App\Models\InventoryBatchModel;
use App\Models\InventoryReorderItemModel;
use App\Models\InventorySupplierLinkModel;
use App\Models\InventoryStockMovementModel;
use App\Models\InventoryUsageModel;
use App\Models\SupplierModel;
use App\Services\ActivityLogger;
use App\Services\InventoryMovementService;
use App\Services\InventoryStockService;
use App\Services\InventoryUsageService;

class Inventory extends BaseController
{
    protected $inventoryModel;
    protected $activityLogger;
    protected $storageService;
    protected $db;
    protected $supplierModel;
    protected $supplierLinkModel;
    protected $reorderItemModel;
    protected $batchModel;
    protected InventoryUsageModel $usageModel;
    protected InventoryUsageService $usageService;

    public function __construct()
    {
        $this->inventoryModel = new InventoryModel();
        $this->storageService = new \App\Services\StorageService();
        $this->db = \Config\Database::connect();
        $this->activityLogger = new ActivityLogger(new \App\Models\ActivityLogModel($this->db));
        $this->supplierModel = new SupplierModel();
        $this->supplierLinkModel = new InventorySupplierLinkModel();
        $this->reorderItemModel = new InventoryReorderItemModel();
        $this->batchModel = new InventoryBatchModel();
        $this->usageModel = new InventoryUsageModel();
        $this->usageService = new InventoryUsageService($this->db);
    }

    public function index()
    {
        try {
            // Check if user is logged in
            if (!$this->isLoggedIn()) {
                return redirect()->to('/auth/login');
            }

            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return redirect()->to('/clinic/select');
            }

            $data = [
                'title' => 'Inventory Management',
                'categories' => $this->getCategories(),
                'suppliers' => $this->getSuppliers(),
                'supplier_directory' => $this->supplierModel->getActiveOptionsByClinic((int) $clinicId),
                'currencies' => ['ILS', 'USD', 'EUR', 'GBP', 'JOD'],
                'loadSelect2' => true,
            ];

            // Check if inventory table exists first
            $tables = $this->db->listTables();
            if (!in_array('inventory', $tables)) {
                $data['inventory'] = [];
                $data['available_categories'] = [];
                $data['total_items'] = 0;
                $data['low_stock_items'] = 0;
                $data['out_of_stock_items'] = 0;
                $data['open_reorder_count'] = 0;
                $data['error'] = 'Inventory table not found';
            } else {
                // The registry is server-paginated; the view consumes no full item/category arrays.
                $data['inventory'] = [];
                $data['available_categories'] = [];
                $data = array_merge($data, $this->inventoryModel->getListStatsByClinic((int) $clinicId));
                $data['open_reorder_count'] = $this->reorderItemModel->where('clinic_id', $clinicId)->whereIn('status', ['draft', 'ordered'])->countAllResults();
            }

            return $this->view('inventory/index', $data);
        } catch (\Exception $e) {
            // Log the error
            log_message('error', 'Inventory index load failed: event=INVENTORY_INDEX_LOAD_FAILED exception={exception}', ['exception' => get_class($e)]);
            
            // Return a simplified version with user data
            $data = [
                'title' => 'Inventory Management',
                'inventory' => [],
                'available_categories' => [],
                'total_items' => 0,
                'in_stock_items' => 0,
                'low_stock_items' => 0,
                'out_of_stock_items' => 0,
                'open_reorder_count' => 0,
                'categories' => $this->getCategories(),
                'suppliers' => $this->getSuppliers(),
                'supplier_directory' => [],
                'currencies' => ['ILS', 'USD', 'EUR', 'GBP', 'JOD'],
                'loadSelect2' => true,
                'error' => 'Unable to load inventory data. Please check the database connection.'
            ];

            return $this->view('inventory/index', $data);
        }
    }

    public function templates()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $category = trim((string) $this->request->getGet('category'));
        $q = trim((string) $this->request->getGet('q'));
        $templateModel = new InventoryItemTemplateModel();

        $templates = $templateModel->getCatalog($category !== '' ? $category : null, $q !== '' ? $q : null);

        return $this->view('inventory/templates', [
            'title' => 'Inventory Starter Templates',
            'templates' => $templates,
            'categories' => $this->getCategories(),
            'selected_category' => $category,
            'search_query' => $q,
        ]);
    }

    public function importTemplates()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId) {
            return redirect()->back()->with('error', 'Clinic context is required.');
        }

        $templateIds = $this->request->getPost('template_ids');
        if (!is_array($templateIds) || empty($templateIds)) {
            return redirect()->back()->with('error', 'Select at least one template to import.');
        }

        $ids = array_values(array_unique(array_filter(array_map(static function ($v) {
            return is_numeric($v) ? (int) $v : 0;
        }, $templateIds))));

        if (empty($ids)) {
            return redirect()->back()->with('error', 'No valid templates selected.');
        }

        $templateModel = new InventoryItemTemplateModel();
        $templates = $templateModel->whereIn('id', $ids)->where('is_active', 1)->findAll();
        if (empty($templates)) {
            return redirect()->back()->with('error', 'Selected templates were not found.');
        }

        $currentUserId = $this->getCurrentUser()->id ?? 0;
        if ($currentUserId < 1) {
            return redirect()->back()->with('error', lang('Inventory.stockOperationFailed'));
        }
        $imported = 0;
        $skipped = 0;

        foreach ($templates as $tpl) {
            $exists = $this->inventoryModel
                ->where('clinic_id', $clinicId)
                ->where('item_name', $tpl['name'])
                ->where('category', $tpl['category'])
                ->first();
            if ($exists || !is_numeric($tpl['default_unit_price'] ?? null)
                || !is_finite((float) $tpl['default_unit_price']) || (float) $tpl['default_unit_price'] < 0
                || (float) $tpl['default_unit_price'] > 99999999.99) {
                $skipped++;
                continue;
            }

            $payload = [
                'clinic_id' => $clinicId,
                'item_name' => $tpl['name'],
                'category' => $tpl['category'],
                'description' => $tpl['description'] ?? null,
                'quantity' => 0,
                'min_quantity' => (int) ($tpl['default_min_quantity'] ?? 0),
                'unit_price' => (float) $tpl['default_unit_price'],
                'unit' => $tpl['unit'] ?: 'pieces',
                'supplier' => null,
                'supplier_id' => null,
                'purchase_date' => null,
                'expiry_date' => null,
                'location' => null,
                'notes' => 'Imported from starter template catalog.',
                'status' => 'active',
                'created_by' => $currentUserId,
                'created_at' => date('Y-m-d H:i:s'),
            ];

            if ($this->inventoryModel->insert($payload) && (int) $this->inventoryModel->getInsertID() > 0) {
                $inventoryId = (int) $this->inventoryModel->getInsertID();
                $imported++;
                $this->activityLogger->logInventoryActivity(
                    'create',
                    $inventoryId,
                    "Inventory item '{$payload['item_name']}' imported from starter template catalog."
                );
            }
        }

        return redirect()->to(base_url('inventory'))->with(
            'success',
            "Template import complete. Imported: {$imported}" . ($skipped > 0 ? ", skipped duplicates: {$skipped}" : '')
        );
    }

    public function create()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        $data = [
            'title' => 'Add New Item',
            'categories' => $this->getCategories(),
            'suppliers' => $this->getSuppliers(),
            'supplier_directory' => $clinicId ? $this->supplierModel->getActiveOptionsByClinic($clinicId) : [],
            'currencies' => ['ILS', 'USD', 'EUR', 'GBP', 'JOD'],
            'loadSelect2' => true,
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['inventory']),
        ];

        return $this->view('inventory/create', $data);
    }

    public function store()
    {
        $rules = [
            'item_name' => 'required|min_length[2]|max_length[100]',
            'category' => 'required|in_list[medication,equipment,supplies,consumables,other]',
            'description' => 'permit_empty|max_length[500]',
            'quantity' => 'required|integer|greater_than_equal_to[0]',
            'min_quantity' => 'required|integer|greater_than_equal_to[0]',
            'unit_price' => 'required|decimal|greater_than_equal_to[0]',
            'unit' => 'permit_empty|in_list[pieces,boxes,bottles,tubes,packs,sets]',
            'supplier' => 'permit_empty|max_length[100]',
            'supplier_id' => 'permit_empty|integer',
            'purchase_date' => 'permit_empty|valid_date',
            'expiry_date' => 'permit_empty|valid_date',
            'location' => 'permit_empty|max_length[100]',
            'notes' => 'permit_empty|max_length[1000]',
        ];

        if (!$this->validate($rules)) {
            if ($this->request->getPost('source_modal') === 'inventory_quick_create') {
                $returnTo = $this->workflowReturnTo(['inventory']) ?? 'inventory';

                return redirect()->to(base_url($returnTo))
                    ->withInput()
                    ->with('errors', $this->validator->getErrors())
                    ->with('error', 'Please review the highlighted fields.');
            }

            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $currentUser = $this->getCurrentUser();
        $currentUserId = $currentUser->id ?? null;
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        [$supplierId, $supplierName] = $this->resolveSupplierSelection($clinicId);

        $inventoryData = [
            'item_name' => $this->request->getPost('item_name'),
            'category' => $this->request->getPost('category'),
            'description' => $this->request->getPost('description'),
            'quantity' => $this->request->getPost('quantity'),
            'min_quantity' => $this->request->getPost('min_quantity'),
            'unit_price' => $this->request->getPost('unit_price'),
            'unit' => $this->request->getPost('unit') ?: 'pieces',
            'supplier' => $supplierName,
            'supplier_id' => $supplierId,
            'purchase_date' => $this->request->getPost('purchase_date') ?: null,
            'expiry_date' => $this->request->getPost('expiry_date') ?: null,
            'location' => $this->request->getPost('location'),
            'notes' => $this->request->getPost('notes'),
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
            'created_by' => $currentUserId,
        ];

        try {
            $stock = new InventoryStockService($this->inventoryModel->db);
            $stock->transaction($clinicId,function () use ($clinicId,$inventoryData,$supplierId,$currentUserId) {
                InventoryStockService::unitCost($inventoryData['unit_price']);
                $initialQty = InventoryStockService::integer($inventoryData['quantity'],true);
                if (!$this->inventoryModel->insert($inventoryData) || $this->inventoryModel->db->affectedRows() !== 1) {
                    $rawErrors = $this->inventoryModel->errors();
                    $errorFields = is_array($rawErrors) ? array_keys($rawErrors) : [];
                    log_message('error', 'Inventory item insert failed: event=INVENTORY_INSERT_FAILED fields={fields}', [
                        'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
                    ]);
                    throw new \RuntimeException('Failed to add item.');
                }
                $inventoryId = InventoryStockService::integer($this->inventoryModel->getInsertID());
                $this->saveItemSupplierTerms($clinicId, $inventoryId, $supplierId, $currentUserId);
                if ($initialQty > 0) {
                    (new InventoryMovementService($this->inventoryModel->db))->record($clinicId,$inventoryId,'initial_stock',$initialQty,0,$initialQty,(float)$inventoryData['unit_price'],'inventory_item',$inventoryId,'Initial quantity on item creation',$currentUserId);
                }
                $this->activityLogger->logInventoryActivity('create',$inventoryId,"New inventory item '{$inventoryData['item_name']}' added - Category: {$inventoryData['category']}, Quantity: {$initialQty}, Price: ".settings()->getCurrencySymbol().number_format((float)$inventoryData['unit_price'],2));
            });
            $returnTo = $this->workflowReturnTo(['inventory']) ?? 'inventory';
            return $this->redirectAfterWorkflow($returnTo,['inventory'])->with('success','Item added successfully!');
        } catch (\Throwable $e) {
            log_message('error', 'Inventory creation failed: event=INVENTORY_CREATE_FAILED exception={exception}', ['exception' => get_class($e)]);
            if ($this->request->getPost('source_modal') === 'inventory_quick_create') {
                return redirect()->to(base_url($this->workflowReturnTo(['inventory'])??'inventory'))->withInput()->with('error',InventoryStockService::failureMessage($e));
            }
            return redirect()->back()->withInput()->with('error',InventoryStockService::failureMessage($e));
        }
    }

    public function show($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $item = $this->inventoryModel
            ->select('inventory.*, users.first_name as creator_first_name, users.last_name as creator_last_name')
            ->join('users', 'users.id = inventory.created_by', 'left')
            ->where('inventory.clinic_id', $clinicId)
            ->where('inventory.id', $id)
            ->first();
        
        if (!$item) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Item not found');
        }

        $movementModel = new InventoryStockMovementModel();
        $receiptId = $this->request->getGet('received');
        $receipt = is_string($receiptId) && ctype_digit($receiptId)
            ? $movementModel->findReceipt((int) $clinicId, (int) $receiptId) : null;
        $receipt = (int) ($receipt['inventory_id'] ?? 0) === (int) $id ? $receipt : null;
        $receiptBills = $receipt && (has_permission('finance', 'view') || has_permission('finance', 'create'))
            ? (new \App\Models\FinanceModel($this->db))->stockReceiptBills((int) $clinicId, (int) $receipt['id'])
            : [];
        $batchPage = max(1, min(100000, (int) $this->request->getGet('batch_page')));
        $batchSize = 100;
        $batches = $this->batchModel->getByInventory((int) $clinicId, (int) $id, $batchSize, ($batchPage - 1) * $batchSize);
        if (!$batches && $batchPage > 1) {
            $batchPage = 1;
            $batches = $this->batchModel->getByInventory((int) $clinicId, (int) $id, $batchSize);
        }
        if ($batches && (int) $batches[0]['recorded_qty'] !== (int) $item['quantity']) {
            // Do not combine the old item total with balances read after a concurrent stock change.
            $batches = null;
        }
        $reorder = null;
        if (has_permission('inventory', 'edit')) {
            $reorder = $this->reorderDefaults((int) $clinicId, (int) $id, $item);
            if ($reorder !== null) {
                $draft = $this->reorderItemModel->findExistingDraft((int) $clinicId, (int) $id, $reorder['supplier_id']);
                $reorder['pending_qty'] = (int) ($draft['requested_qty'] ?? 0);
            }
        }
        $today = $this->clinicToday();
        $data = [
            'received_stock' => $receipt,
            'clinicToday' => $today,
            'expiryAlerts' => $batches === null ? [] : InventoryBatchModel::expiryAlerts($item + ($batches[0] ?? []), $today),
            'receipt_bills' => $receiptBills,
            'title' => 'Item Details',
            'item' => $item,
            'movements' => $movementModel->getRecentByInventory((int) $clinicId, (int) $id, 100),
            'supplier_links' => $this->supplierLinkModel->getByInventory((int) $clinicId, (int) $id),
            'supplier_directory' => $this->supplierModel->getActiveOptionsByClinic((int) $clinicId),
            'reorder' => $reorder,
            'batches' => $batches,
            'batchPage' => $batchPage,
            'batchSize' => $batchSize,
            'currencies' => ['ILS', 'USD', 'EUR', 'GBP', 'JOD'],
            'return_to' => $this->sanitizeInternalReturnTo($this->request->getGet('return_to'), ['inventory']),
        ];

        return $this->view('inventory/show', $data);
    }

    public function edit($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select')->with('error', 'Please select a clinic to edit inventory.');
        }

        $item = $this->inventoryModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$item) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Item not found');
        }

        $retry = FormRetry::take(session(), 'inventory/'.(int) $id.'/edit', $this->request->getGet('retry'));
        $data = [
            'languageRetry' => $retry['languageRetry'] ?? null,
            'title' => 'Edit Item',
            'item' => $item,
            'categories' => $this->getCategories(),
            'supplier_directory' => $this->supplierModel->getActiveOptionsByClinic((int) $clinicId),
            'preferred_supplier_link' => !empty($item['supplier_id'])
                ? $this->supplierLinkModel->getPreferredForInventory((int) $clinicId, (int) $id) : null,
            'allow_initial_terms' => empty($item['supplier_id']) && !$this->hasSupplierLinks((int) $clinicId, (int) $id),
            'currencies' => ['ILS', 'USD', 'EUR', 'GBP', 'JOD'],
            'return_to' => $this->sanitizeInternalReturnTo($retry['return_to'] ?? $this->request->getGet('return_to'), ['inventory']),
        ];

        return FormRetry::render(session(), $retry, fn() => $this->view('inventory/edit', $data));
    }

    public function update($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $item = $this->inventoryModel->where('clinic_id', $clinicId)->find($id);
        
        if (!$item) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Item not found');
        }

        $rules = [
            'item_name' => 'required|min_length[2]|max_length[100]',
            'category' => 'required|in_list[medication,equipment,supplies,consumables,other]',
            'description' => 'permit_empty|max_length[500]',
            'quantity' => 'required|integer|greater_than_equal_to[0]',
            'min_quantity' => 'required|integer|greater_than_equal_to[0]',
            'unit_price' => 'required|decimal|greater_than_equal_to[0]',
            'unit' => 'permit_empty|in_list[pieces,boxes,bottles,tubes,packs,sets]',
            'supplier' => 'permit_empty|max_length[100]',
            'supplier_id' => 'permit_empty|integer',
            'purchase_date' => 'permit_empty|valid_date',
            'expiry_date' => 'permit_empty|valid_date',
            'location' => 'permit_empty|max_length[100]',
            'notes' => 'permit_empty|max_length[1000]',
            'status' => 'required|in_list[active,inactive,discontinued]',
        ];

        if (!$this->validate($rules)) {
            return $this->retryItemEdit((int) $id, $rules, $this->validator->getErrors());
        }

        [$supplierId, $supplierName] = $this->resolveSupplierSelection((int) $clinicId);

        $inventoryData = [
            'item_name' => $this->request->getPost('item_name'),
            'category' => $this->request->getPost('category'),
            'description' => $this->request->getPost('description'),
            'quantity' => $this->request->getPost('quantity'),
            'min_quantity' => $this->request->getPost('min_quantity'),
            'unit_price' => $this->request->getPost('unit_price'),
            'unit' => $this->request->getPost('unit') ?: 'pieces',
            'supplier' => $supplierName,
            'supplier_id' => $supplierId,
            'purchase_date' => $this->request->getPost('purchase_date') ?: null,
            'expiry_date' => $this->request->getPost('expiry_date') ?: null,
            'location' => $this->request->getPost('location'),
            'notes' => $this->request->getPost('notes'),
            'status' => $this->request->getPost('status'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        try {
            $stock = new InventoryStockService($this->inventoryModel->db);
            $stock->transaction((int)$clinicId,function () use ($stock,$clinicId,$id,$inventoryData,$supplierId) {
                InventoryStockService::unitCost($inventoryData['unit_price']);
                $itemId = InventoryStockService::integer($id);
                $row = $stock->lockRow((int)$clinicId,$itemId);
                $postedSupplier = $this->request->getPost('supplier_id');
                if (!empty($row['supplier_id']) && ($postedSupplier === null || (!$supplierId && $postedSupplier === (string) $row['supplier_id']))) {
                    // Keep an unresolved historical association. An explicit empty selection still unlinks it.
                    $inventoryData['supplier_id'] = $row['supplier_id'];
                    $inventoryData['supplier'] = $row['supplier'];
                }
                $quantity = InventoryStockService::integer($inventoryData['quantity'],true);
                $expected = $this->request->getPost('expected_quantity');
                if ($expected !== null && $expected !== '') {
                    if (InventoryStockService::integer($expected,true) !== (int)$row['quantity']) {
                        throw new \DomainException(lang('Inventory.stockChangedRefresh'));
                    }
                } elseif ($quantity !== (int)$row['quantity']) {
                    throw new \DomainException(lang('Inventory.stockChangedRefresh'));
                }
                $actor = (int)(session()->get('user_id')??0);
                $this->saveItemSupplierTerms((int) $clinicId, $itemId, $supplierId, $actor, $row);
                if (!$this->inventoryModel->where('clinic_id',(int)$clinicId)->update($itemId,$inventoryData)
                    || ($quantity !== (int) $row['quantity'] && $this->inventoryModel->db->affectedRows() !== 1)) {
                    throw new \RuntimeException('Failed to update inventory item.');
                }
                $delta = $quantity-(int)$row['quantity'];
                if ($delta !== 0) {
                    (new InventoryMovementService($this->inventoryModel->db))->record((int)$clinicId,$itemId,$delta>0?'manual_adjust_in':'manual_adjust_out',$delta,(int)$row['quantity'],$quantity,(float)$inventoryData['unit_price'],'inventory_item',$itemId,'Quantity correction from item edit',$actor?:null);
                }
                $this->activityLogger->logInventoryActivity('update',$itemId,"Inventory item '{$inventoryData['item_name']}' updated - Category: {$inventoryData['category']}, Quantity: {$quantity}, Status: {$inventoryData['status']}");
            });
            FormRetry::discard(session(), 'inventory/'.(int) $id.'/edit');
            return $this->redirectAfterWorkflow('inventory/'.(int)$id,['inventory'])->with('success','Item updated successfully!');
        } catch (\Throwable $e) {
            return $this->retryItemEdit((int) $id, $rules, [], InventoryStockService::failureMessage($e));
        }
    }

    public function delete($id)
    {
        $expectsJson = $this->request->isAJAX() || stripos((string)$this->request->getHeaderLine('Accept'),'application/json') !== false;
        $clinicId = (int)(session()->get('active_clinic_id')??0);
        if (!$clinicId) {
            return $expectsJson ? $this->response->setStatusCode(403)->setJSON(['error'=>'TENANT_CONTEXT_REQUIRED']) : redirect()->to(base_url('inventory'))->with('error','Clinic context is required.');
        }
        try {
            $id = InventoryStockService::integer($id);
            $stock = new InventoryStockService();
            $stock->transaction($clinicId,function () use ($stock,$clinicId,$id) {
                $row = $stock->lockRow($clinicId,$id);
                if ((int)$row['quantity'] !== 0) {
                    throw new \DomainException('This item has stock. Mark it inactive instead of deleting it.');
                }
                // Preserve receipts, supplier/reorder links and usage/financial history.
                foreach (['inventory_stock_movements','inventory_batches','inventory_supplier_links','inventory_reorder_items'] as $table) {
                    if ($this->db->tableExists($table) && $this->db->table($table)->where('clinic_id',$clinicId)->where('inventory_id',$id)->countAllResults() > 0) {
                        throw new \DomainException('This item has history. Mark it inactive instead of deleting it.');
                    }
                }
                $usageTable = $this->db->escapeIdentifiers($this->db->prefixTable('inventory_usage'));
                $idListPattern = '^[[:space:]]*\\[([[:space:]]*("[1-9][0-9]*"|[1-9][0-9]*)[[:space:]]*(,[[:space:]]*("[1-9][0-9]*"|[1-9][0-9]*)[[:space:]]*)*)?\\][[:space:]]*$';
                $history = $this->db->query(
                    'SELECT id FROM '.$usageTable.' WHERE clinic_id = ? AND CASE '
                    . 'WHEN items_used IS NULL OR JSON_VALID(items_used) = 0 THEN 1 '
                    . "WHEN JSON_TYPE(items_used) <> 'ARRAY' THEN 1 "
                    . "WHEN JSON_LENGTH(items_used) <> COALESCE(JSON_LENGTH(JSON_EXTRACT(items_used, '$[*].item_id')), 0) THEN 1 "
                    . "WHEN COALESCE(JSON_EXTRACT(items_used, '$[*].item_id'), '[]') NOT REGEXP ? THEN 1 "
                    . "ELSE JSON_CONTAINS(items_used, JSON_OBJECT('item_id', ?), '$') OR JSON_CONTAINS(items_used, JSON_OBJECT('item_id', CAST(? AS CHAR)), '$') END = 1 LIMIT 1",
                    [$clinicId,$idListPattern,$id,$id]
                );
                if ($history === false || $history->getRowArray()) {
                    throw new \DomainException('This item may have usage history. Mark it inactive instead of deleting it.');
                }
                if (!$this->inventoryModel->where('clinic_id',$clinicId)->delete($id)) {
                    throw new \RuntimeException('Failed to delete item.');
                }
                $this->activityLogger->logInventoryActivity('delete',$id,"Unused inventory item '{$row['item_name']}' deleted");
            });
            return $expectsJson ? $this->response->setJSON(['success'=>true,'message'=>'Item deleted successfully']) : redirect()->to(base_url('inventory'))->with('success','Item deleted successfully.');
        } catch (\Throwable $e) {
            return $expectsJson ? $this->response->setJSON(['success'=>false,'message'=>InventoryStockService::failureMessage($e)]) : redirect()->to(base_url('inventory'))->with('error',InventoryStockService::failureMessage($e));
        }
    }

    public function adjust($id)
    {
        $this->response->setContentType('application/json');
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error'=>'TENANT_CONTEXT_REQUIRED']);
        }
        try {
            $input = json_decode($this->request->getBody(),true,512,JSON_THROW_ON_ERROR);
            if (!is_array($input) || !is_string($input['type']??'add')) {
                throw new \DomainException('Invalid adjustment payload.');
            }
            $reason = trim((string)($input['reason']??'Manual adjustment'));
            $stock = new InventoryStockService();
            $after = $stock->transaction($clinicId,function () use ($stock,$clinicId,$id,$input,$reason) {
                $after = $stock->adjust($clinicId,$id,$input['adjustment']??null,$input['type']??'add',$reason,(int)(session()->get('user_id')??0)?:null);
                $this->logAdjustment($id,$input['adjustment'],$input['type']??'add',$reason);
                return $after;
            });
            return $this->response->setJSON(['success'=>true,'message'=>'Inventory adjusted successfully','new_quantity'=>$after]);
        } catch (\Throwable $e) {
            return $this->response->setJSON(['success'=>false,'message'=>InventoryStockService::failureMessage($e)]);
        }
    }

    public function lowStock()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $data = [
            'title' => 'Low Stock Items',
            'open_reorder_count' => $this->reorderItemModel->where('clinic_id', (int) $clinicId)->whereIn('status', ['draft', 'ordered'])->countAllResults(),
        ];

        return $this->view('inventory/low_stock', $data);
    }

    private function clinicToday(): string
    {
        // BaseController already applied the current clinic's validated timezone.
        return \CodeIgniter\I18n\Time::now(date_default_timezone_get())->format('Y-m-d');
    }

    public function expired()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $today = $this->clinicToday();
        $titles = ['expired'=>'expiredItems', 'review'=>'expiryReview', 'history'=>'expiryHistory'];
        $scope = $this->request->getGet('scope');
        if (!is_string($scope) || !isset($titles[$scope])) {
            $scope = 'expired';
        }
        $search = $this->request->getGet('search');
        $search = is_string($search) ? trim($search) : '';
        $size = filter_var($this->request->getGet('size'), FILTER_VALIDATE_INT);
        $size = in_array($size, [10, 25, 50, 100], true) ? $size : 100;
        $page = max(1, filter_var($this->request->getGet('page'), FILTER_VALIDATE_INT));
        $items = $this->batchModel->expiryReview((int) $clinicId, $today, false, $scope, $page, $size, $search);
        $total = (int) ($items[0]['item_count'] ?? 0);
        $pages = max(1, (int) ceil($total / $size));
        $page = min($page, $pages);
        if ($scope !== 'history') {
            foreach ($items as $key=>$item) {
                $items[$key]['alerts'] = InventoryBatchModel::expiryAlerts($item, $today);
            }
        }
        $data = compact('items', 'scope', 'titles', 'search', 'size', 'page', 'pages', 'total') + [
            'title' => lang('Inventory.'.$titles[$scope]),
            'clinicToday' => $today,
        ];

        return $this->view('inventory/expired', $data);
    }

    public function getInventoryStats()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $stats = $this->inventoryModel->select("
            COUNT(*) AS total_items,
            COUNT(CASE WHEN status = 'active' THEN 1 END) AS active_items,
            COUNT(CASE WHEN status = 'active' AND quantity <= min_quantity THEN 1 END) AS low_stock_items,
            COUNT(CASE WHEN status = 'active' AND quantity = 0 THEN 1 END) AS out_of_stock_items,
            SUM(CASE WHEN status = 'active' THEN quantity * unit_price END) AS total_value", false)
            ->where('clinic_id', $clinicId)->first();
        $stats['total_value'] ??= 0;
        foreach (['total_items', 'active_items', 'low_stock_items', 'out_of_stock_items'] as $count) {
            $stats[$count] = (int) $stats[$count];
        }
        $stats += $this->batchModel->expiryReview((int) $clinicId, $this->clinicToday(), true);

        return $this->response->setJSON($stats);
    }

    private function getCategories()
    {
        return [
            'medication' => 'Medication',
            'equipment' => 'Equipment',
            'supplies' => 'Supplies',
            'consumables' => 'Consumables',
            'other' => 'Other',
        ];
    }

    private function getSuppliers()
    {
        return [
            'dental_supply_co' => 'Dental Supply Co.',
            'medical_equipment_ltd' => 'Medical Equipment Ltd.',
            'pharmaceutical_corp' => 'Pharmaceutical Corp.',
            'local_supplier' => 'Local Supplier',
            'other' => 'Other',
        ];
    }

    public function showSupplier($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $supplier = $this->supplierModel->where('clinic_id', $clinicId)->find((int) $id);
        if (!$supplier) {
            throw new \CodeIgniter\Exceptions\PageNotFoundException('Supplier not found');
        }

        if (!has_permission('finance', 'view')) {
            return $this->view('inventory/supplier_show', ['title' => 'Supplier Details', 'supplier' => $supplier]);
        }

        $expenses = $this->supplierModel->billsForClinic($clinicId, (int) $id);
        $totalBills = 0.0;
        $totalPaid = 0.0;
        $openPayables = 0.0;
        $transactionCount = count($expenses);
        $paymentRows = $this->db->table('finance_payments fp')
            ->select('COUNT(*) OVER () AS payment_count', false)
            ->select((new \App\Services\FinanceBookedCurrency($this->db))->receipt((int) $clinicId, 'fp') . ' AS booked_currency', false)
            ->select("
                fp.id,
                fp.finance_id,
                fp.amount,
                fp.payment_method,
                fp.liquidity_account,
                fp.payment_date,
                fp.notes,
                f.transaction_id,
                f.transaction_date,
                f.expense_category
            ")
            ->join('finances f', 'f.id = fp.finance_id AND f.clinic_id = fp.clinic_id', 'inner')
            ->where('fp.clinic_id', $clinicId)
            ->where('f.transaction_type', 'expense')
            ->where('f.supplier_id', (int) $id)
            ->where('fp.type', 'payment')
            ->orderBy('fp.payment_date', 'DESC')
            ->orderBy('fp.id', 'DESC')
            ->limit(5)
            ->get()
            ->getResultArray();

        $unknownTotals = false;
        $unknownBalance = false;
        $candidates = array_filter($expenses, static fn(array $bill) => !$bill['unavailable'] && $bill['open_balance'] > 0);
        $actions = (new \App\Services\FinanceObligationReadService($this->db))->payableActions((int) $clinicId, array_column($candidates, 'id'));
        foreach ($expenses as &$expense) {
            $expense['can_record_payment'] = !$expense['unavailable'] && $expense['open_balance'] > 0 && !empty($actions[$expense['id']]);
            if ($expense['payment_status'] !== 'cancelled') {
                $unknownTotals = $unknownTotals || $expense['unavailable'];
                $unknownBalance = $unknownBalance || $expense['open_balance'] === null;
                $totalBills += (float) $expense['gross'];
                $totalPaid += (float) $expense['settled_total'];
                $openPayables += (float) $expense['open_balance'];
            }
            if ($expense['unavailable']) {
                $expense['gross'] = $expense['settled_total'] = null;
            }
        }
        unset($expense);

        return $this->view('inventory/supplier_show', [
            'title' => 'Supplier Details',
            'supplier' => $supplier,
            'expenses' => $expenses,
            'summary' => [
                'total_bills' => $unknownTotals ? null : round($totalBills, 2),
                'total_paid' => $unknownTotals ? null : round($totalPaid, 2),
                'open_payables' => $unknownBalance ? null : round($openPayables, 2),
                'transaction_count' => $transactionCount,
                'last_payment_date' => $paymentRows[0]['payment_date'] ?? null,
                'payment_count' => (int) ($paymentRows[0]['payment_count'] ?? 0),
            ],
            'payment_rows' => $paymentRows,
            'currency_symbol' => settings()->getCurrencySymbol(),
            'currency_position' => settings()->get('currency_position', 'before'),
        ]);
    }


    public function quickCreateSupplier()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId || !$this->getCurrentUser()) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $name = trim((string) $this->request->getPost('name'));
        if ($name === '' || mb_strlen($name) < 2) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => 'Supplier name is required.']);
        }

        $existing = $this->supplierModel->findByClinicAndName($clinicId, $name);
        if ($existing) {
            return $this->response->setJSON([
                'success' => true,
                'supplier' => [
                    'id' => (int) $existing['id'],
                    'name' => (string) $existing['name'],
                ],
                'duplicate' => true,
            ]);
        }

        $payload = [
            'clinic_id' => $clinicId,
            'name' => $name,
            'contact_person' => trim((string) $this->request->getPost('contact_person')) ?: null,
            'phone' => trim((string) $this->request->getPost('phone')) ?: null,
            'email' => trim((string) $this->request->getPost('email')) ?: null,
            'whatsapp' => trim((string) $this->request->getPost('whatsapp')) ?: null,
            'is_active' => 1,
            'created_by' => (int) (session()->get('user_id') ?? 0),
        ];

        if (!$this->supplierModel->insert($payload)) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => implode(', ', $this->supplierModel->errors())]);
        }

        return $this->response->setJSON([
            'success' => true,
            'supplier' => [
                'id' => (int) $this->supplierModel->getInsertID(),
                'name' => $name,
            ],
        ]);
    }

    public function upsertSupplierLink($inventoryId)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId || !$this->getCurrentUser()) {
            return $this->returnToItem((int) $inventoryId)->with('error', 'Clinic context is required.');
        }

        $item = $this->inventoryModel->where('clinic_id', $clinicId)->find($inventoryId);
        if (!$item) {
            return $this->returnToItem((int) $inventoryId)->with('error', 'Inventory item not found.');
        }

        $supplierId = (int) ($this->request->getPost('link_supplier_id') ?? 0);
        if ($supplierId <= 0) {
            return $this->returnToItem((int) $inventoryId)->with('error', 'Supplier is required.');
        }

        $supplier = $this->supplierModel->where('clinic_id', $clinicId)->find($supplierId);
        if (!$supplier) {
            return $this->returnToItem((int) $inventoryId)->with('error', 'Supplier not found in this clinic.');
        }

        $isPreferred = $this->request->getPost('is_preferred') ? 1 : 0;
        $payload = [
            'clinic_id' => $clinicId,
            'inventory_id' => (int) $inventoryId,
            'supplier_id' => $supplierId,
            'supplier_sku' => trim((string) $this->request->getPost('supplier_sku')) ?: null,
            'pack_size_label' => trim((string) $this->request->getPost('pack_size_label')) ?: null,
            'preferred_order_qty' => $this->request->getPost('preferred_order_qty') !== '' ? (int) $this->request->getPost('preferred_order_qty') : null,
            'last_unit_price' => $this->request->getPost('last_unit_price') !== '' ? (float) $this->request->getPost('last_unit_price') : null,
            'currency' => strtoupper(trim((string) ($this->request->getPost('link_currency') ?: 'ILS'))),
            'is_preferred' => $isPreferred,
            'notes' => trim((string) $this->request->getPost('link_notes')) ?: null,
            'created_by' => (int) (session()->get('user_id') ?? 0),
        ];

        return $this->changeSupplierLink($clinicId, (int) $inventoryId, function () use ($clinicId, $inventoryId, $supplierId, $payload) {
            $existing = $this->supplierLinkModel->findLink($clinicId, (int) $inventoryId, $supplierId);
            $ok = $existing
                ? $this->supplierLinkModel->where('clinic_id', $clinicId)->update((int) $existing['id'], $payload)
                : $this->supplierLinkModel->insert($payload);
            if (!$ok) {
                throw new \RuntimeException('Supplier mapping rejected.');
            }
            if ($payload['is_preferred']) {
                $this->supplierLinkModel->clearOtherPreferences($clinicId, (int) $inventoryId, $supplierId);
            }
            return lang('Studio.noticeSupplierLinked');
        });
    }

    public function deleteSupplierLink($inventoryId, $linkId)
    {
        $clinicId = (int) session()->get('active_clinic_id');
        if (!$clinicId || !$this->getCurrentUser()) {
            return redirect()->to(base_url('inventory'))->with('error', 'Clinic context is required.');
        }
        return $this->changeSupplierLink($clinicId, (int) $inventoryId, function () use ($clinicId, $inventoryId, $linkId) {
            $deleted = $this->supplierLinkModel->where('clinic_id', $clinicId)
                ->where('inventory_id', (int) $inventoryId)->delete((int) $linkId);
            if (!$deleted || $this->inventoryModel->db->affectedRows() !== 1) {
                throw new \DomainException(lang('Inventory.supplierTermsChanged'));
            }
            return lang('Studio.noticeSupplierUnlinked');
        });
    }

    /** Supplier Details and the item editor must serialize changes to the same purchasing terms. */
    private function changeSupplierLink(int $clinicId, int $id, callable $change)
    {
        $stock = new InventoryStockService($this->inventoryModel->db);
        try {
            $message = $stock->transaction($clinicId, static function () use ($stock, $clinicId, $id, $change) {
                $stock->lockRow($clinicId, $id);
                return $change();
            });
        } catch (\Throwable $e) {
            return $this->returnToItem($id)->with('error', InventoryStockService::failureMessage($e));
        }
        return $this->returnToItem($id)->with('success', $message);
    }

    private function returnToItem(int $id)
    {
        $back = $this->workflowReturnTo(['inventory']);
        return redirect()->to(base_url('inventory/'.$id.($back ? '?'.http_build_query(['return_to'=>$back]) : '')));
    }

    public function reorderList()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $items = $this->reorderItemModel->getOpenByClinic($clinicId);

        return $this->view('inventory/reorder_list', [
            'title' => 'Reorder List',
            'reorder_items' => $items,
        ]);
    }

    public function markReorderSupplierContacted($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId || !$this->getCurrentUser()) {
            return redirect()->back()->with('error', 'Clinic context is required.');
        }

        $row = $this->reorderItemModel->where('clinic_id', $clinicId)->find((int) $id);
        if (!$row) {
            return redirect()->back()->with('error', 'Reorder item not found.');
        }

        $method = strtolower(trim((string) $this->request->getPost('method')));
        if (!in_array($method, ['phone', 'email', 'whatsapp', 'other'], true)) {
            $method = 'other';
        }

        $this->reorderItemModel->update((int) $id, [
            'supplier_contacted_at' => date('Y-m-d H:i:s'),
            'supplier_contact_method' => $method,
            'supplier_contacted_by' => (int) (session()->get('user_id') ?? 0) ?: null,
        ]);

        return redirect()->back()->with('success', lang('Studio.noticeSupplierContactSaved'));
    }

    // Both the item preview and the POST use the marked link, never the item's supplier text.
    private function reorderDefaults(int $clinicId, int $inventoryId, array $item): ?array
    {
        $preferredLink = $this->supplierLinkModel->getPreferredForInventory($clinicId, $inventoryId);
        // A broken preference is different from deliberately having no supplier.
        $supplierId = (int) ($preferredLink['matched_supplier_id'] ?? 0) ?: null;
        if ($preferredLink !== null && $supplierId === null) {
            return null;
        }
        $name = trim((string) ($preferredLink['supplier_name'] ?? ''));
        $suggestedQty = $preferredLink && !empty($preferredLink['preferred_order_qty'])
            ? (int) $preferredLink['preferred_order_qty']
            : max(1, ((int) ($item['min_quantity'] ?? 0)) - ((int) ($item['quantity'] ?? 0)));
        if ($suggestedQty <= 0) {
            $suggestedQty = max(1, (int) ($item['min_quantity'] ?? 1));
        }

        return [
            'supplier_id' => $supplierId,
            'supplier' => $supplierId === null ? lang('Inventory.noSupplier')
                : ($name !== '' ? $name : lang('Inventory.reorderSupplierUnavailable')),
            'suggested_qty' => $suggestedQty,
        ];
    }

    public function addToReorder()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId || !$this->getCurrentUser()) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $inventoryId = (int) ($this->request->getPost('inventory_id') ?? 0);
        $item = $this->inventoryModel->where('clinic_id', $clinicId)->find($inventoryId);
        if (!$item) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => lang('Studio.stockUnavailableItem')]);
        }

        $reorder = $this->reorderDefaults($clinicId, $inventoryId, $item);
        if ($reorder === null) {
            return $this->response->setStatusCode(409)->setJSON(['success' => false, 'message' => lang('Inventory.reviewReorderSupplier')]);
        }
        $requestedQty = $this->request->getPost('requested_qty');
        $requestedQty = ($requestedQty !== null && $requestedQty !== '') ? (int) $requestedQty : $reorder['suggested_qty'];
        if ($requestedQty <= 0) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => lang('Inventory.enterValidQuantity')]);
        }

        $existing = $this->reorderItemModel->findExistingDraft($clinicId, $inventoryId, $reorder['supplier_id']);
        if ($existing) {
            $newQty = (int) $existing['requested_qty'] + $requestedQty;
            $id = (int) $existing['id'];
            $saved = $this->reorderItemModel->update($id, [
                'requested_qty' => $newQty,
                'notes' => trim((string) ($this->request->getPost('notes') ?? $existing['notes'])) ?: null,
            ]);
        } else {
            $newQty = $requestedQty;
            $saved = $this->reorderItemModel->insert([
                'clinic_id' => $clinicId,
                'inventory_id' => $inventoryId,
                'supplier_id' => $reorder['supplier_id'],
                'requested_qty' => $requestedQty,
                'status' => 'draft',
                'notes' => trim((string) $this->request->getPost('notes')) ?: null,
                'created_by' => (int) (session()->get('user_id') ?? 0),
            ]);
        }
        if (!$saved) {
            return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => lang('Inventory.failedToAddToReorderList')]);
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => lang('Inventory.reorderDraftSaved', [
                'supplier' => $reorder['supplier'], 'added' => (string) $requestedQty, 'total' => (string) $newQty,
            ]),
            'reorder_item_id' => $id ?? (int) $this->reorderItemModel->getInsertID(),
            'reorder_supplier' => $reorder['supplier'],
            'requested_qty' => $newQty,
        ]);
    }

    public function updateReorderItemStatus($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId || !$this->getCurrentUser()) {
            return redirect()->back()->with('error', 'Clinic context is required.');
        }

        $row = $this->reorderItemModel->where('clinic_id', $clinicId)->find((int) $id);
        if (!$row) {
            return redirect()->back()->with('error', 'Reorder item not found.');
        }

        $status = (string) $this->request->getPost('status');
        if (!in_array($status, ['draft', 'ordered', 'received', 'cancelled'], true)) {
            return redirect()->back()->with('error', 'Invalid reorder status.');
        }

        $update = ['status' => $status];
        if ($status === 'ordered') {
            $update['ordered_at'] = date('Y-m-d H:i:s');
        }
        if ($this->request->getPost('requested_qty') !== null && $this->request->getPost('requested_qty') !== '') {
            $qty = (int) $this->request->getPost('requested_qty');
            if ($qty > 0) {
                $update['requested_qty'] = $qty;
            }
        }
        if ($this->request->getPost('notes') !== null) {
            $update['notes'] = trim((string) $this->request->getPost('notes')) ?: null;
        }

        $this->reorderItemModel->update((int) $id, $update);
        return redirect()->back()->with('success', lang('Studio.noticeReorderUpdated'));
    }

    public function deleteReorderItem($id)
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId || !$this->getCurrentUser()) {
            return redirect()->back()->with('error', 'Clinic context is required.');
        }
        $row = $this->reorderItemModel->where('clinic_id', $clinicId)->find((int) $id);
        if (!$row) {
            return redirect()->back()->with('error', 'Reorder item not found.');
        }
        $this->reorderItemModel->delete((int) $id);
        return redirect()->back()->with('success', lang('Studio.noticeReorderRemoved'));
    }

    public function movements()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $ledger = new InventoryStockMovementModel();
        if ($this->request->getGet('lookup') === 'items') {
            return $this->response->setJSON($ledger->ledgerItems(
                $clinicId, trim((string) $this->request->getGet('q')), (int) $this->request->getGet('page')
            ));
        }
        $filters = [
            'movement_type' => trim((string) $this->request->getGet('movement_type')),
            'inventory_id' => (int) ($this->request->getGet('inventory_id') ?? 0),
            'date_from' => $this->normalizeDateOnly((string) $this->request->getGet('date_from')),
            'date_to' => $this->normalizeDateOnly((string) $this->request->getGet('date_to')),
            'q' => trim((string) $this->request->getGet('q')),
            'limit' => (int) ($this->request->getGet('limit') ?? 100),
        ];

        $result = $ledger->getLedgerByClinic($clinicId, $filters + ['page' => $this->request->getGet('page')]);
        $filters['limit'] = $result['limit'];
        $selected = $filters['inventory_id'] > 0 ? $this->inventoryModel->select('id, item_name')
            ->where('clinic_id', $clinicId)->find($filters['inventory_id']) : null;

        return $this->view('inventory/movements', [
            'title' => 'Inventory Movement Ledger',
            'movements' => $result['rows'],
            'ledger' => $result,
            'filters' => $filters,
            'selected_item' => $selected,
            'movement_types' => [
                '' => 'All Types',
                'initial_stock' => 'Initial Stock',
                'receive_stock' => 'Receive Stock',
                'manual_adjust_in' => 'Manual Adjust In',
                'manual_adjust_out' => 'Manual Adjust Out',
                'usage_consume' => 'Usage Consume',
            ],
        ]);
    }

    public function receiveStock($id)
    {
        $this->response->setContentType('application/json');
        $clinicId = (int)(session()->get('active_clinic_id')??0);
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['success'=>false,'message'=>'TENANT_CONTEXT_REQUIRED']);
        }
        try {
            $input = json_decode($this->request->getBody(),true,512,JSON_THROW_ON_ERROR);
            if (!is_array($input)) {
                throw new \DomainException('Invalid receipt payload.');
            }
            $id = InventoryStockService::integer($id);
            $quantity = InventoryStockService::integer($input['quantity']??null);
            $reason = trim((string)($input['reason']??'Stock received'));
            $lotNumber = trim((string)($input['lot_number']??''));
            $expiry = $this->normalizeDateOnly((string)($input['batch_expiry_date']??''));
            if (($input['batch_expiry_date']??'') !== '' && !$expiry) {
                throw new \DomainException('Invalid batch expiry date.');
            }
            $currency = $this->sanitizeSupplierLinkCurrency((string)($input['batch_currency']??'ILS'));
            $actor = (int)(session()->get('user_id')??0)?:null;
            $stock = new InventoryStockService($this->inventoryModel->db);
            $result = $stock->transaction($clinicId,function () use ($stock,$clinicId,$id,$quantity,$reason,$lotNumber,$expiry,$currency,$actor,$input) {
                $row = $stock->lockRow($clinicId,$id);
                $cost = $input['unit_cost']??$row['unit_price'];
                if ($cost === '') $cost = $row['unit_price'];
                if (!is_scalar($cost) || is_bool($cost) || !is_numeric($cost) || !is_finite((float)$cost) || (float)$cost < 0 || (float)$cost > 99999999.99) {
                    throw new \DomainException('Invalid unit cost.');
                }
                $cost = round((float)$cost,2);
                $before = (int)$row['quantity'];
                $after = $before+$quantity;
                InventoryStockService::integer($after,true);
                $stock->writeQuantity($clinicId,$row,$after,['unit_price'=>$cost]);
                $movement = (new InventoryMovementService($this->inventoryModel->db))->record($clinicId,$id,'receive_stock',$quantity,$before,$after,$cost,'inventory_receive',$id,$reason,$actor);
                $batchId = null;
                if ($lotNumber !== '' || $expiry) {
                    $db = $this->inventoryModel->db;
                    if ($this->batchModel->db !== $db || !$this->batchModel->insert(['clinic_id'=>$clinicId,'inventory_id'=>$id,'lot_number'=>$lotNumber!==''?$lotNumber:null,'expiry_date'=>$expiry?:null,'received_qty'=>$quantity,'remaining_qty'=>$quantity,'unit_cost'=>$cost,'currency'=>$currency,'source_movement_id'=>$movement,'notes'=>$reason!==''?$reason:null,'created_by'=>$actor]) || $db->affectedRows() !== 1) {
                        $rawErrors = $this->batchModel->errors();
                        $errorFields = is_array($rawErrors) ? array_keys($rawErrors) : [];
                        log_message('error', 'Inventory batch insert failed: event=INVENTORY_BATCH_INSERT_FAILED fields={fields}', [
                            'fields' => $errorFields !== [] ? implode(',', $errorFields) : 'none',
                        ]);
                        throw new \RuntimeException('Failed to record received batch.');
                    }
                    $batchId = InventoryStockService::integer($this->batchModel->getInsertID());
                    if (!(new InventoryStockMovementModel($db))->where(['clinic_id'=>$clinicId,'inventory_id'=>$id,
                        'movement_type'=>'receive_stock','batch_id'=>null])->update($movement,['batch_id'=>$batchId])
                        || $db->affectedRows() !== 1) {
                        throw new \RuntimeException('Failed to link receipt movement to batch.');
                    }
                }
                $this->activityLogger->logInventoryActivity('receive_stock',$id,"Stock received for '{$row['item_name']}' - Qty: {$quantity}, Unit Cost: ".settings()->getCurrencySymbol().number_format($cost,2).($reason!==''?", Ref: {$reason}":''));
                return ['new_quantity'=>$after,'batch_id'=>$batchId,'movement_id'=>$movement];
            });
            return $this->response->setJSON(array_merge(['success'=>true,'message'=>'Stock received successfully'],$result));
        } catch (\Throwable $e) {
            return $this->response->setJSON(['success'=>false,'message'=>InventoryStockService::failureMessage($e)]);
        }
    }

    public function usage()
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        // Get all active inventory items (scoped)
        $inventoryItems = $this->inventoryModel->where('status', 'active')
            ->where('clinic_id', $clinicId)
            ->where('quantity >', 0)
            ->orderBy('item_name', 'ASC')
            ->findAll();
        
        // Get all active treatments for dropdown
        $treatmentModel = new \App\Models\TreatmentModel();
        
        // Get treatments with patients (scoped)
        $treatments = $treatmentModel->join('patients', 'patients.id = treatments.patient_id AND patients.clinic_id = treatments.clinic_id')
            ->select('treatments.*, patients.first_name, patients.last_name')
            ->where('treatments.clinic_id', $clinicId) // Scope treatments
            ->orderBy('treatments.start_date', 'DESC')
            ->findAll();
        
        $data = [
            'title' => 'Inventory Usage',
            'inventory_items' => $inventoryItems,
            'treatments' => $treatments,
            'validation' => \Config\Services::validation()
        ];

        return $this->view('inventory/usage', $data);
    }

    public function recordUsage()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $rules = [
            'treatment_id' => 'permit_empty|integer',
            'usage_date' => 'required|valid_date',
            'items' => 'required',
            'notes' => 'permit_empty|max_length[500]'
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        try {
            $result = $this->usageService->record(
                $clinicId,
                [
                    'treatment_id' => $this->request->getPost('treatment_id'),
                    'usage_date' => $this->request->getPost('usage_date'),
                    'notes' => $this->request->getPost('notes'),
                    'items' => $this->request->getPost('items'),
                ],
                (int) ($this->getCurrentUser()->id ?? 0),
                audit: $this->logUsage(...)
            );
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Inventory usage insert failed: event=INVENTORY_USAGE_RECORD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return redirect()->back()->withInput()->with('error', lang('Inventory.stockOperationFailed'));
        }

        if (!$result['success']) {
            return redirect()->back()->withInput()->with('error', (string) ($result['message'] ?? lang('Inventory.stockOperationFailed')));
        }
        return redirect()->to(base_url('inventory/usage-history'))->with('success', lang('Studio.noticeUsageSaved'));
    }

    private function logUsage(array $result): bool
    {
        $items = $result['usage_data'];
        $count = count($items);
        $units = array_sum(array_column($items, 'quantity_used'));
        $cost = settings()->getCurrencySymbol() . number_format($result['total_cost'], 2);
        $patient = empty($result['patient_name']) ? '' : ' for ' . $result['patient_name'];
        $names = implode(', ', array_column($items, 'item_name'));
        $description = "Inventory usage recorded{$patient} - {$count} item(s): {$names} (Total: {$units} units, Cost: {$cost})";
        // Full item names remain on the linked usage when the activity field is too short.
        if (mb_strlen($description) > 255) {
            $description = "Inventory usage recorded - {$count} item(s) (Total: {$units} units, Cost: {$cost})";
        }
        return (bool) $this->activityLogger->logInventoryActivity('usage', $result['usage_id'], $description);
    }

    public function usageHistory()
    {
        $clinicId = (int) (session()->get('active_clinic_id') ?? 0);
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        // The Studio table loads the requested page through getUsageHistoryData().
        return $this->view('inventory/usage_history', ['title' => 'Usage History']);
    }

    public function usageDetails($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
        }

        $usage = $this->usageModel->historyRecord((int) $clinicId, (int) $id, has_permission('finance', 'view'));
        if (!$usage) {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Usage record not found'
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'usage' => $usage
        ]);
    }

    use ClinicalPrint;

    public function usagePrint($id)
    {
        $clinicId = session()->get('active_clinic_id');
        if (!$clinicId) {
            return redirect()->to('/clinic/select');
        }

        $usage = $this->usageModel->historyRecord((int) $clinicId, (int) $id, false);
        if (!$usage) {
            return redirect()->to(base_url('inventory/usage-history'))->with('error', 'Usage record not found');
        }

        $html = view('inventory/usage_print', ['usage' => $usage, 'clinic' => settings()->getClinicInfo()]);
        return $this->recordPrint($html, "inventory_usage_$id.html", (int) $clinicId,
            'inventory_usage', (int) $id, 'usage_print', "inventory/usage-print/$id", $usage);
    }

    private function tableRequest(string $defaultDirection): array
    {
        $input = fn (string $key) => $this->request->getPost($key) ?? $this->request->getGet($key);
        $search = $input('search')['value'] ?? '';
        $order = $input('order')[0] ?? [];
        $direction = $order['dir'] ?? $defaultDirection;

        return [
            (int) ($input('draw') ?? 1),
            max(0, (int) $input('start')),
            max(1, min(200, (int) ($input('length') ?? 100))),
            is_string($search) ? trim($search) : '',
            (int) ($order['column'] ?? 0),
            is_string($direction) && in_array(strtolower($direction), ['asc', 'desc'], true)
                ? strtolower($direction) : $defaultDirection,
        ];
    }

    public function getInventoryData()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            [$draw, $start, $length, $searchValue, $orderColumn, $orderDir] = $this->tableRequest('asc');

            // Column mapping for ordering
            $columns = [
                'id',
                'item_name',
                'category',
                'quantity',
                'unit_price',
                'supplier',
                'expiry_date',
                'status'
            ];
            
            $orderColumnName = $columns[$orderColumn] ?? 'id';
            
            // Get total records count (scoped)
            $totalRecords = $this->inventoryModel->countInventoryByClinic($clinicId);
            
            // If no inventory items exist, return empty result with proper structure
            if ($totalRecords == 0) {
                return $this->response->setJSON([
                    'draw' => $draw,
                    'clinic_today' => $this->clinicToday(),
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => [],
                    'message' => 'No inventory items found. Add some items to see them here.'
                ]);
            }
            
            $filteredRecords = $searchValue === '' ? $totalRecords : $this->inventoryModel->countInventoryByClinic($clinicId, $searchValue);
            // Studio builds authorized row actions locally. Keep legacy table HTML for other consumers.
            $studio = ($this->request->getPost('presentation') ?? $this->request->getGet('presentation')) === 'studio';
            
            // Get data with ordering and pagination
            $items = $this->inventoryModel->getInventoryByClinic($clinicId, $length, $start, $searchValue, $orderColumnName, $orderDir);
            $batchDates = $this->batchModel->expiryByItem((int) $clinicId, array_column($items, 'id'));
            $today = $this->clinicToday();
            $expiryAlerts = [];
            
            // Format data for DataTables (array format)
            $data = [];
            foreach ($items as $item) {
                // A receipt or withdrawal may have committed since the catalogue page was read.
                $id = $item['id'];
                if (isset($batchDates[$id]) && (int) $batchDates[$id]['recorded_qty'] !== (int) $item['quantity']) {
                    $batchDates[$id] = ['stock_changed' => true];
                } else {
                    $alerts = InventoryBatchModel::expiryAlerts($item + ($batchDates[$id] ?? []), $today);
                    if ($alerts) {
                        $expiryAlerts[$id] = $alerts;
                    }
                }
                unset($batchDates[$id]['recorded_qty'], $batchDates[$id]['dated_qty'], $batchDates[$id]['depleted_expiry']);

                // Simple currency formatting without helper function
                $unitPrice = '$' . number_format($item['unit_price'] ?? 0, 2);
                
                // Simple date formatting without helper function
                $expiryDate = 'N/A';
                if (!empty($item['expiry_date'])) {
                    try {
                        $date = new \DateTime($item['expiry_date']);
                        $expiryDate = $date->format('Y-m-d');
                    } catch (\Exception $e) {
                        $expiryDate = $item['expiry_date'];
                    }
                }
                
                $data[] = [
                    intval($item['id'] ?? 0), // ID (hidden)
                    $item['item_name'] ?? '', // Item Name
                    $item['category'] ?? '', // Category
                    $item['quantity'] . ' ' . ($item['unit'] ?: 'pieces'), // Quantity
                    $unitPrice, // Unit Price
                    $item['supplier'] ?? '', // Supplier
                    $expiryDate, // Expiry Date
                    $this->getStatusBadge($item['status'] ?? '', $studio),
                    $studio ? '' : $this->getActionButtons($item['id'])
                ];
            }
            
            return $this->response->setJSON([
                'draw' => $draw,
                'clinic_today' => $today,
                'batch_dates' => $batchDates,
                'expiry_alerts' => $expiryAlerts,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'data' => $data
            ]);
            
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Inventory list load failed: event=INVENTORY_LIST_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => lang('Inventory.errorLoadingData'),
            ]);
        }
    }

    public function getUsageHistoryData()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            [$draw, $start, $length, $searchValue, $orderColumn, $orderDir] = $this->tableRequest('desc');

        // Column mapping
        $columns = ['inventory_usage.id', 'inventory_usage.usage_date', 'patients.first_name', 'CASE WHEN patients.id IS NOT NULL THEN treatments.treatment_name END', 'inventory_usage.total_cost', 'users.first_name', 'inventory_usage.created_at'];
        $orderColumnName = $columns[$orderColumn] ?? 'inventory_usage.created_at';
        
        $usageModel = $this->usageModel;
        
        $baseBuilder = $usageModel->historyQuery((int) $clinicId);

        // Apply search filter
        if ($searchValue !== '') {
            $baseBuilder->groupStart()
                ->groupStart()
                    ->where('patients.id IS NOT NULL')
                    ->groupStart()
                        ->like('treatments.treatment_id', $searchValue)
                        ->orLike('treatments.treatment_name', $searchValue)
                    ->groupEnd()
                ->groupEnd()
                ->orLike('patients.first_name', $searchValue)
                ->orLike('patients.last_name', $searchValue)
                ->orLike('users.first_name', $searchValue)
                ->groupEnd();
        }
        
        // Get total count (scoped, no joins needed)
        $totalRecords = $usageModel->where('inventory_usage.clinic_id', $clinicId)->countAllResults();
        
        // Get filtered count
        $countBuilder = clone $baseBuilder;
        $filteredRecords = $countBuilder->countAllResults();
        
        // Get data
        $direction = strtolower((string) $orderDir) === 'asc' ? 'ASC' : 'DESC';
        $baseBuilder->orderBy($orderColumnName, $direction, $orderColumn !== 3);
        if ($orderColumnName !== 'inventory_usage.id') {
            $baseBuilder->orderBy('inventory_usage.id', $direction);
        }
        $data = $baseBuilder->limit($length, $start)
            ->get()
            ->getResultArray();
        
        // Format data for DataTables
        $formattedData = [];
        foreach ($usageModel->historyEvidence((int) $clinicId, $data, has_permission('finance', 'view')) as $usage) {
            $items = json_decode((string) $usage['items_used'], true);
            $names = is_array($items) ? array_filter(array_column($items, 'item_name'), 'is_string') : [];
            $formattedData[] = [
                formatDate($usage['usage_date']),
                trim($usage['first_name'] . ' ' . $usage['last_name']) ?: '—',
                trim($usage['treatment_name'] . ' ' . $usage['treatment_reference']),
                $names ? implode(', ', array_slice($names, 0, 2)) . (count($names) > 2 ? ' +' . (count($names) - 2) : '')
                    : lang('Inventory.unreadableItems'),
                is_numeric($usage['total_cost']) ? number_format((float) $usage['total_cost'], 2) . ' '
                    . ($usage['cost_currency'] ?? lang('Finance.providerCurrencyUnknown')) : '—',
                $usage['recorded_by_name'] ?? '—',
                $this->getUsageActionButtons($usage['id'], $usage['finance_entry_id'] ?? null),
            ];
        }

        return $this->response->setJSON([
            'draw' => intval($draw),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $filteredRecords,
            'data' => $formattedData
        ]);
        
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Inventory usage history load failed: event=INVENTORY_USAGE_LIST_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => lang('Inventory.errorLoadingData'),
            ]);
        }
    }

    public function getLowStockData()
    {
        try {
            $clinicId = session()->get('active_clinic_id');
            if (!$clinicId) {
                return $this->response->setStatusCode(403)->setJSON(['error' => 'TENANT_CONTEXT_REQUIRED']);
            }

            [$draw, $start, $length, $searchValue, $orderColumn, $orderDir] = $this->tableRequest('asc');

            // Column mapping for ordering
            $columns = [
                'inventory.id',
                'inventory.item_name',
                'inventory.category',
                'inventory.quantity',
                'inventory.min_quantity',
                'inventory.unit_price',
                'supplier_display_name',
                'inventory.expiry_date'
            ];
            
            $orderColumnName = $columns[$orderColumn] ?? 'inventory.id';
            
            // Get total records count for low stock items (scoped)
            // Use model builder to avoid raw query
            $totalRecords = $this->inventoryModel->where('clinic_id', $clinicId)->where('quantity <= min_quantity', null, false)->countAllResults();
            
            // If no low stock items exist, return empty result
            if ($totalRecords == 0) {
                return $this->response->setJSON([
                    'draw' => $draw,
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => []
                ]);
            }
            
            // Build query for low stock items
            $builder = $this->inventoryModel->builder();
            $builder->select('inventory.*, COALESCE(ps.name, inventory.supplier) as supplier_display_name, isl.supplier_sku as preferred_supplier_sku, isl.pack_size_label as preferred_pack_size_label, ps.phone as supplier_phone, ps.email as supplier_email, ps.whatsapp as supplier_whatsapp')
                ->join('inventory_supplier_links isl', 'isl.clinic_id = inventory.clinic_id AND isl.inventory_id = inventory.id AND isl.is_preferred = 1', 'left')
                ->join('suppliers ps', 'ps.id = isl.supplier_id AND ps.clinic_id = inventory.clinic_id', 'left')
                ->where('inventory.clinic_id', $clinicId)
                ->where('inventory.quantity <= inventory.min_quantity', null, false);
            
            // Apply search filter
            if ($searchValue !== '') {
                $builder->groupStart()
                    ->like('item_name', $searchValue)
                    ->orLike('category', $searchValue)
                    ->orLike('supplier', $searchValue)
                    ->orLike('ps.name', $searchValue)
                    ->orLike('isl.supplier_sku', $searchValue)
                    ->groupEnd();
            }
            
            // Get filtered count
            $filteredRecords = $builder->countAllResults(false);
            
            // Get data with ordering and pagination
            $builder->orderBy($orderColumnName, $orderDir);
            if ($orderColumnName !== 'inventory.id') {
                $builder->orderBy('inventory.id', $orderDir);
            }
            $items = $builder->limit($length, $start)
                ->get()
                ->getResultArray();
            
            // Format data for DataTables (array format)
            $data = [];
            foreach ($items as $item) {
                $stockLevel = $this->getStockLevel($item['quantity'], $item['min_quantity']);
                
                $supplierParts = [];
                $supplierName = (string) ($item['supplier_display_name'] ?? '');
                if ($supplierName !== '') {
                    $supplierParts[] = '<div class="font-medium text-slate-900">' . esc($supplierName) . '</div>';
                } else {
                    $supplierParts[] = '<div class="text-slate-500">N/A</div>';
                }
                $meta = [];
                if (!empty($item['preferred_supplier_sku'])) {
                    $meta[] = 'SKU: ' . esc((string) $item['preferred_supplier_sku']);
                }
                if (!empty($item['preferred_pack_size_label'])) {
                    $meta[] = 'Pack: ' . esc((string) $item['preferred_pack_size_label']);
                }
                if (!empty($meta)) {
                    $supplierParts[] = '<div class="text-xs text-slate-500">' . implode(' • ', $meta) . '</div>';
                }
                $contactButtons = [];
                if (!empty($item['supplier_phone'])) {
                    $contactButtons[] = '<a href="tel:' . esc((string) $item['supplier_phone']) . '" class="inline-flex items-center px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px]">Call</a>';
                }
                if (!empty($item['supplier_email'])) {
                    $contactButtons[] = '<a href="mailto:' . esc((string) $item['supplier_email']) . '" class="inline-flex items-center px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 text-[11px]">Email</a>';
                }
                if (!empty($item['supplier_whatsapp'])) {
                    $wa = preg_replace('/\D+/', '', (string) $item['supplier_whatsapp']);
                    $contactButtons[] = '<a href="https://wa.me/' . esc($wa) . '" target="_blank" rel="noopener noreferrer" class="inline-flex items-center px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-700 text-[11px]">WhatsApp</a>';
                }
                if (!empty($contactButtons)) {
                    $supplierParts[] = '<div class="flex flex-wrap gap-1 mt-1">' . implode('', $contactButtons) . '</div>';
                }

                $data[] = [
                    intval($item['id'] ?? 0), // ID (hidden)
                    $item['item_name'] ?? '', // Item Name
                    $item['category'] ?? '', // Category
                    '<span class="' . $stockLevel['class'] . '">' . $item['quantity'] . '</span>', // Current Stock
                    $item['min_quantity'] ?? 0, // Minimum Required
                    '$' . number_format($item['unit_price'] ?? 0, 2), // Unit Price
                    implode('', $supplierParts), // Supplier
                    $item['expiry_date'] ? date('M j, Y', strtotime($item['expiry_date'])) : 'N/A', // Expiry Date
                    $this->getLowStockActionButtons($item['id']) // Actions
                ];
            }
            
            return $this->response->setJSON([
                'draw' => $draw,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $filteredRecords,
                'data' => $data
            ]);
            
        } catch (\Throwable $e) {
            if ($e instanceof \CodeIgniter\Exceptions\PageNotFoundException) {
                throw $e;
            }
            log_message('error', 'Inventory low stock load failed: event=INVENTORY_LOW_STOCK_LOAD_FAILED exception={exception}', [
                'exception' => get_class($e),
            ]);
            return $this->response->setJSON([
                'draw' => 1,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => lang('Inventory.errorLoadingData'),
            ]);
        }
    }

    private function getStatusBadge($status, bool $plain = false): string
    {
        [$label, $color] = match ($status) {
            'active' => ['statusActive', 'green'],
            'inactive' => ['statusInactive', 'gray'],
            'discontinued' => ['statusDiscontinued', 'gray'],
            'expired' => ['expiredLabel', 'red'],
            default => ['unknown', 'gray'],
        };
        $text = esc(lang('Inventory.' . $label));
        return $plain ? $text : '<span class="px-2 py-1 text-xs font-semibold rounded-full bg-' . $color
            . '-100 text-' . $color . '-800">' . $text . '</span>';
    }

    private function getActionButtons($id)
    {
        return '
            <div class="flex space-x-2">
                <a href="' . base_url() . 'inventory/' . $id . '" class="text-blue-600 hover:text-blue-900" title="' . esc(lang('Inventory.viewDetails')) . '">
                    <i class="fas fa-eye"></i>
                </a>
                <a href="' . base_url() . 'inventory/' . $id . '/edit" class="text-green-600 hover:text-green-900" title="' . esc(lang('Inventory.edit')) . '">
                    <i class="fas fa-edit"></i>
                </a>
                <button onclick="confirmDelete(\''. base_url() . 'inventory/' . $id . '\', \'' . esc(lang('Inventory.deleteInventoryConfirm')) . '\')" class="text-red-600 hover:text-red-900" title="' . esc(lang('Inventory.delete')) . '">
                    <i class="fas fa-trash"></i>
                </button>
            </div>
        ';
    }

    private function getUsageActionButtons($id, ?int $financeEntryId = null)
    {
        $financeButton = '';
        if ($financeEntryId) {
            $financeButton = '
                <a href="' . base_url() . 'finance/' . $financeEntryId . '" class="text-rose-600 hover:text-rose-900" title="' . esc(lang('Inventory.viewFinanceEntry')) . '">
                    <i class="fas fa-file-invoice-dollar"></i>
                </a>
            ';
        }

        return '
            <div class="flex space-x-2">
                <button onclick="viewUsageDetails(' . $id . ')" class="text-blue-600 hover:text-blue-900" title="' . esc(lang('Inventory.viewDetails')) . '">
                    <i class="fas fa-eye"></i>
                </button>
                <button onclick="printUsageRecord(' . $id . ')" class="text-green-600 hover:text-green-900" title="' . esc(lang('Inventory.printRecord')) . '">
                    <i class="fas fa-print"></i>
                </button>
                ' . $financeButton . '
            </div>
        ';
    }

    private function getLowStockActionButtons($id)
    {
        // Keep the legacy action column read-only. Stock changes start on the item.
        return '<a href="' . esc(base_url('inventory/' . (int) $id), 'attr') . '">'
            . esc(lang('Inventory.viewDetails')) . '</a>';
    }

    private function getStockLevel($quantity, $minQuantity)
    {
        if ($quantity <= 0) {
            return ['class' => 'text-red-600 font-bold', 'level' => lang('Inventory.outOfStock')];
        } elseif ($quantity <= $minQuantity) {
            return ['class' => 'text-red-600 font-bold', 'level' => lang('Inventory.critical')];
        } elseif ($quantity <= ($minQuantity * 1.5)) {
            return ['class' => 'text-yellow-600 font-bold', 'level' => lang('Inventory.low')];
        } else {
            return ['class' => 'text-green-600 font-bold', 'level' => lang('Inventory.good')];
        }
    }

    private function logAdjustment($itemId, $adjustment, $type, $reason)
    {
        // Get item details for the activity log
        $item = $this->inventoryModel->find($itemId);
        if (!$item) return false;
        
        $action = $type === 'add' ? 'stock_add' : 'stock_subtract';
        $description = "Inventory stock {$type}ed for '{$item['item_name']}' - Amount: {$adjustment} units, Reason: {$reason}";
        
        // Log the inventory adjustment activity
        $this->activityLogger->logInventoryActivity(
            $action,
            $itemId,
            $description
        );
        
        return true;
    }

    protected function getCurrentUser()
    {
        $id = \App\Services\ClinicSchedulingSettings::positiveInt(session()->get('user_id'));
        return $id === null ? null : (object) ['id' => $id];
    }

    private function hasSupplierLinks(int $clinicId, int $itemId): bool
    {
        return $this->supplierLinkModel->select('id')->where('clinic_id', $clinicId)
            ->where('inventory_id', $itemId)->first() !== null;
    }

    private function retryItemEdit(int $id, array $rules, array $errors, ?string $error = null)
    {
        $path = "inventory/$id/edit";
        $terms = ['supplier_sku', 'pack_size_label', 'preferred_order_qty', 'supplier_last_unit_price', 'supplier_price_currency'];
        $fields = array_merge(array_keys($rules), ['expected_quantity', 'purchasing_link_id'], $terms,
            array_map(static fn($name) => 'original_'.$name, $terms));
        $draft = [];
        foreach ($fields as $field) {
            $input = $this->request->getPost($field);
            if (is_string($input) && strlen($input) <= 4096) {
                $draft[$field] = $input;
            }
        }
        $token = FormRetry::issue(session(), $path, [
            'draft' => $draft, 'errors' => $errors, 'error' => $error,
            'return_to' => $this->workflowReturnTo(['inventory']),
        ]);
        $response = redirect()->to(base_url($path.'?retry='.$token));
        return $error === null ? $response : $response->with('error', $error);
    }

    private function saveItemSupplierTerms(int $clinicId, int $inventoryId, ?int $supplierId, ?int $createdBy, ?array $existingItem = null): void
    {
        if (!$supplierId) {
            return;
        }

        // Item supplier and preferred reorder supplier are independent. The detail form changes preferences.
        $link = null;
        if (!empty($existingItem['supplier_id'])) {
            if ($supplierId !== (int) $existingItem['supplier_id'] || !$this->request->getPost('purchasing_link_id')) {
                return;
            }
            $link = $this->supplierLinkModel->getPreferredForInventory($clinicId, $inventoryId);
            if ((int) ($link['matched_supplier_id'] ?? 0) !== $supplierId
                || $this->request->getPost('purchasing_link_id') !== (string) $link['id']) {
                throw new \DomainException(lang('Inventory.supplierTermsChanged'));
            }
        } elseif ($existingItem && $this->hasSupplierLinks($clinicId, $inventoryId)) {
            if ($this->request->getPost('supplier_sku') !== null) {
                throw new \DomainException(lang('Inventory.supplierTermsChanged'));
            }
            return;
        }

        $supplier = $this->supplierModel->where('clinic_id', $clinicId)->find($supplierId);
        if (!$supplier || empty($supplier['is_active'])) {
            return;
        }

        $preferredQtyRaw = $this->request->getPost('preferred_order_qty');
        $lastUnitPriceRaw = $this->request->getPost('supplier_last_unit_price');
        $terms = [
            'supplier_sku' => ($term = trim((string) $this->request->getPost('supplier_sku'))) === '' ? null : $term,
            'pack_size_label' => ($term = trim((string) $this->request->getPost('pack_size_label'))) === '' ? null : $term,
            'preferred_order_qty' => ($preferredQtyRaw !== null && $preferredQtyRaw !== '') ? max(1, (int) $preferredQtyRaw) : null,
            'last_unit_price' => ($lastUnitPriceRaw !== null && $lastUnitPriceRaw !== '') ? max(0, (float) $lastUnitPriceRaw) : null,
            'currency' => $this->sanitizeSupplierLinkCurrency((string) $this->request->getPost('supplier_price_currency')),
        ];
        if ($link) {
            // Preserve notes, attribution and the preference itself. Skip unchanged terms entirely.
            $changed = [];
            foreach ($terms as $key => $value) {
                $field = match ($key) {
                    'currency' => 'supplier_price_currency',
                    'last_unit_price' => 'supplier_last_unit_price',
                    default => $key,
                };
                $input = $this->request->getPost($field);
                $original = $this->request->getPost('original_'.$field);
                if ($input === null || $input === $original || (string) $value === (string) $link[$key]) {
                    continue;
                }
                if ($original !== (string) $link[$key]) {
                    throw new \DomainException(lang('Inventory.supplierTermsChanged'));
                }
                $changed[$key] = $value;
            }
            // A new amount cannot be saved in a currency the operator did not see, or vice versa.
            if ((array_key_exists('last_unit_price', $changed) || isset($changed['currency']))
                && ($this->request->getPost('original_supplier_last_unit_price') !== (string) $link['last_unit_price']
                    || $this->request->getPost('original_supplier_price_currency') !== (string) $link['currency'])) {
                throw new \DomainException(lang('Inventory.supplierTermsChanged'));
            }
            if (!$changed) {
                return;
            }
            $saved = $this->supplierLinkModel->where('clinic_id', $clinicId)->where('inventory_id', $inventoryId)
                ->where('supplier_id', $supplierId)->where('is_preferred', 1)->update((int) $link['id'], $changed);
        } else {
            // The initial supplier on a new or previously unassigned item.
            $saved = $this->supplierLinkModel->insert($terms + [
                'clinic_id' => $clinicId, 'inventory_id' => $inventoryId, 'supplier_id' => $supplierId,
                'is_preferred' => 1, 'notes' => trim((string) $this->request->getPost('supplier_link_notes')) ?: null,
                'created_by' => $createdBy ?: ((int) (session()->get('user_id') ?? 0) ?: null),
            ]);
        }
        if (!$saved) {
            throw new \DomainException('Invalid supplier link details. Check SKU, pack label and notes.');
        }
    }

    private function resolveSupplierSelection(int $clinicId): array
    {
        $supplierIdRaw = $this->request->getPost('supplier_id');
        $supplierId = is_numeric($supplierIdRaw) && (int) $supplierIdRaw > 0 ? (int) $supplierIdRaw : null;
        $supplierText = trim((string) $this->request->getPost('supplier'));
        if ($supplierText === 'other') {
            $supplierText = '';
        }

        if ($supplierId) {
            $supplier = $this->supplierModel->where('clinic_id', $clinicId)->find($supplierId);
            if ($supplier) {
                return [$supplierId, (string) $supplier['name']];
            }
            return [null, $supplierText !== '' ? $supplierText : null];
        }

        return [null, $supplierText !== '' ? $supplierText : null];
    }

    private function sanitizeSupplierLinkCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if ($currency === '') {
            return 'ILS';
        }
        return preg_match('/^[A-Z]{3,10}$/', $currency) ? $currency : 'ILS';
    }

}
