<?php
declare(strict_types=1);

namespace App\Services;

use App\Libraries\FormRetry;
use App\Models\InventoryModel;
use App\Models\InventorySupplierLinkModel;
use App\Models\SupplierModel;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/** One explicitly reviewed stock line. No document bytes, supplier creation or ledger writes. */
final class ClinicPurchaseDraft
{
    private static function identity(int $clinic, int $supplier, string $reference): string
    {
        // Different items, tabs and operators must claim the same supplier document.
        return 'stockdoc_'.hash('sha256', $clinic.':'.$supplier.':'.strtoupper(trim($reference)));
    }

    public static function checkLocked(BaseConnection $db, int $clinic, int $supplier, mixed $reference, string $key): void
    {
        if (!str_starts_with($key, 'stockdoc_')) return;
        if ($db->transDepth !== 1 || !is_string($reference) || !hash_equals(self::identity($clinic,$supplier,$reference), $key)) {
            throw new FinanceSettlementConflict('SETTLEMENT_STALE');
        }
        $sql = $db->table('finances')->select('id')->where(['clinic_id'=>$clinic,'supplier_id'=>$supplier,
            'transaction_type'=>'expense','description'=>trim($reference)])->limit(1)->getCompiledSelect();
        if ($db->query($sql.' FOR UPDATE')->getRowArray()) throw new FinanceSettlementConflict('SETTLEMENT_STALE');
    }

    public static function verifyBill(int $total, mixed $bill): int
    {
        if (!is_array($bill) || count($bill) !== 4 || !is_string($bill['quantity'] ?? null)
            || !preg_match('/^[1-9][0-9]{0,8}$/D', $bill['quantity'])) throw new DomainException();
        $quantity = (int)$bill['quantity'];
        foreach (['price','tax','discount'] as $key) {
            if (!is_string($bill[$key] ?? null)) throw new DomainException();
            $bill[$key] = ClinicAssistantLanguage::cents($bill[$key]);
        }
        // An overflowing product becomes a float and fails strict equality.
        if ($quantity * $bill['price'] !== $total + $bill['discount'] - $bill['tax']) throw new DomainException();
        return $quantity;
    }

    public static function review(BaseConnection $db, int $clinic, array $query, array $fields, string $today): array
    {
        $expected = ['supplier','reference','item','quantity','date','method'];
        if (count($fields) !== count($expected) || array_diff(array_keys($fields), $expected)
            || $query['paid'] === null || $query['currency'] !== settings()->get('currency')) {
            throw new DomainException();
        }
        foreach ($fields as $key=>$value) {
            if (!is_string($value) || mb_strlen($value) > 150 || trim($value) === '' || preg_match('/[[:cntrl:]]/', $value)) {
                throw new DomainException();
            }
            $fields[$key] = trim($value);
        }
        $method = $fields['method'];
        if (!preg_match('/^[a-zA-Z0-9-]{1,48}$/D', $fields['reference'])
            || !ClinicSchedulingSettings::validDate($fields['date']) || $fields['date'] > $today
            || !in_array($method, $query['paid'] ? ['cash','bank_transfer'] : ['unpaid'], true)) {
            throw new DomainException();
        }
        $quantity = InventoryStockService::integer(SettingsService::normalizeToLatinDigits($fields['quantity']));
        if (isset($query['importedQuantity']) && $quantity !== $query['importedQuantity']) throw new DomainException();
        $suppliers = (new SupplierModel($db))->where(['clinic_id'=>$clinic,'name'=>$fields['supplier'],'is_active'=>1])->findAll(2);
        $inventory = new InventoryModel($db);
        $items = $inventory->where(['clinic_id'=>$clinic,'item_name'=>$fields['item'],'status'=>'active'])->findAll(2);
        if (count($suppliers) !== 1 || count($items) !== 1) throw new DomainException();
        $supplier = (int)$suppliers[0]['id'];
        $item = (int)$items[0]['id'];
        $row = $inventory->forReview($clinic, $item);
        if (!$row || $row['status'] !== 'active' || $row['item_name'] !== $items[0]['item_name']) throw new DomainException();
        $links = (new InventorySupplierLinkModel($db))->getByInventory($clinic, $item);
        $reference = $fields['reference'];
        if ($db->table('finances')->where(['clinic_id'=>$clinic,'supplier_id'=>$supplier,
            'transaction_type'=>'expense','description'=>$reference])->countAllResults()) throw new DomainException();
        $draft = [
            'request_key'=>self::identity($clinic, $supplier, $reference),
            'purchase_item'=>(string)$item, 'purchase_quantity'=>(string)$quantity,
            'purchase_revision'=>InventoryItemReview::revision($row, $links), 'supplier_id'=>(string)$supplier,
            'expense_category'=>'inventory_purchase', 'description'=>$reference, 'transaction_date'=>$fields['date'],
            'currency'=>$query['currency'], 'exchange_rate'=>'1', 'amount_original'=>ClinicAssistantLanguage::amount($query['total']),
            'payment_status'=>$query['paid'] === 0 ? 'pending' : ($query['paid'] === $query['total'] ? 'paid' : 'partial'),
            'amount_paid'=>ClinicAssistantLanguage::amount($query['paid']),
        ];
        if ($query['paid']) {
            $draft += ['payment_method'=>$method,'paid_date'=>$fields['date'],
                'liquidity_account'=>(new FinanceTreasuryService())->defaultLiquidityAccount($method, 'out')];
        }
        $path = 'finance/expenses/create';
        $token = FormRetry::issue(session(), $path, ['draft'=>$draft,'receipt'=>null,'return_to'=>'finance','errors'=>[]]);
        return ['text'=>implode(' · ', [lang('Assistant.draft'),$suppliers[0]['name'],$reference,$fields['date'],
            $row['item_name'], $quantity.' '.lang('Inventory.unit'.ucfirst($row['unit'])),
            $draft['amount_original'].' '.$query['currency'],lang('Assistant.paid').' '.$draft['amount_paid'].' '.$query['currency'],
            lang('Assistant.due').' '.ClinicAssistantLanguage::amount($query['total']-$query['paid']).' '.$query['currency']]),
            'path'=>base_url($path.'?retry='.$token)];
    }
}
