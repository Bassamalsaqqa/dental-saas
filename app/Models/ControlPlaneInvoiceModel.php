<?php

namespace App\Models;

use App\Services\PlatformInvoiceOverview;
use CodeIgniter\Model;

class ControlPlaneInvoiceModel extends Model
{
    protected $table = 'control_plane_invoices';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $allowedFields = [
        'clinic_id',
        'invoice_number',
        'status',
        'issue_date',
        'due_date',
        'paid_at',
        'currency',
        'subtotal',
        'tax_percentage',
        'tax_amount',
        'total_amount',
        'items_json',
        'notes',
        'private_notes',
        'created_by',
    ];

    /** One statement gives the receipt history and invoice a single, consistent read point. */
    public function document(int $id): ?array
    {
        $columns = ControlPlaneInvoicePaymentModel::COLUMNS;
        $select = array_map(static fn($field) => "p.$field AS receipt_$field", $columns);
        $rows = $this->db->table('control_plane_invoices AS i')
            ->select(['i.*', ...$select])
            ->join('control_plane_invoice_payments AS p', 'p.invoice_id = i.id', 'left')
            ->where('i.id', $id)->orderBy('p.paid_at', 'DESC')->orderBy('p.id', 'DESC')
            ->get()->getResultArray();
        if (!$rows) return null;

        $invoice = $rows[0];
        foreach ($columns as $field) unset($invoice['receipt_'.$field]);
        $payments = [];
        foreach ($rows as $row) {
            if ($row['receipt_id'] === null) continue;
            $payment = [];
            foreach ($columns as $field) $payment[$field] = $row['receipt_'.$field];
            $payments[] = $payment;
        }
        return [$invoice, $payments];
    }

    public function generateInvoiceNumber(): string
    {
        $year = date('Y');
        $prefix = "SAAS-{$year}-";
        // Caller owns the platform numbering lock. Gaps after deleted drafts must not collide.
        $row = $this->db->query(
            "SELECT MAX(CAST(SUBSTRING_INDEX(invoice_number, '-', -1) AS UNSIGNED)) AS last_number
             FROM control_plane_invoices WHERE invoice_number REGEXP ?", ['^' . $prefix . '[0-9]+$']
        )->getRowArray();
        $last = (int) ($row['last_number'] ?? 0);
        // An authorized draft removal can leave the highest issued number only in the audit trail.
        $removed = $this->db->table('control_plane_audits')->select('metadata_json')
            ->where('event_type', 'invoice_delete')->like('metadata_json', $prefix)->get()->getResultArray();
        foreach ($removed as $audit) {
            $number = json_decode($audit['metadata_json'], true)['invoice_number'] ?? null;
            if (is_string($number) && preg_match('/^' . $prefix . '([0-9]+)$/D', $number, $match)) {
                $last = max($last, (int) $match[1]);
            }
        }
        $sequence = $last + 1;
        if (!is_int($sequence) || $sequence <= 0) throw new \OverflowException('Invalid invoice sequence.');
        return sprintf('%s%04d', $prefix, $sequence);
    }

    public function getInvoicesWithClinic(array $filters = []): array
    {
        $payments = $this->db->table('control_plane_invoice_payments')
            ->select("invoice_id, COUNT(*) AS payment_count,
                SUM(CASE WHEN status = 'completed' AND amount > 0 THEN amount ELSE 0 END) AS payment_total,
                SUM(CASE WHEN status = 'failed' OR (status = 'completed' AND amount > 0) THEN 0 ELSE 1 END) AS payment_issues", false)
            ->groupBy('invoice_id')->getCompiledSelect();
        $builder = $this->select('control_plane_invoices.id, control_plane_invoices.clinic_id, invoice_number,
                            control_plane_invoices.status, issue_date, due_date, paid_at, control_plane_invoices.currency,
                            p.payment_count, p.payment_total, p.payment_issues,
                            total_amount, clinics.name as clinic_name, clinics.domain as clinic_domain')
                        ->join("($payments) p", 'p.invoice_id = control_plane_invoices.id', 'left', false)
                        ->join('clinics', 'clinics.id = control_plane_invoices.clinic_id', 'left')
                        ->orderBy('issue_date', 'DESC')->orderBy('control_plane_invoices.id', 'DESC');

        if (!empty($filters['status'])) {
            $builder->where('control_plane_invoices.status', $filters['status']);
        }

        if (!empty($filters['clinic_id'])) {
            $builder->where('control_plane_invoices.clinic_id', $filters['clinic_id']);
        }

        if (!empty($filters['from'])) {
            $builder->where('issue_date >=', $filters['from']);
        }

        if (!empty($filters['to'])) {
            $builder->where('issue_date <=', $filters['to']);
        }

        return $builder->findAll();
    }

    /** Whole quantities and two decimal places. Reject overflow before it reaches a DECIMAL column. */
    public function calculateTotals(array $items, string $taxPercentage): ?array
    {
        $maximum = 999999999999;
        $subtotal = 0;
        foreach ($items as $item) {
            $price = PlatformInvoiceOverview::cents($item['unit_price']);
            $quantity = $item['quantity'];
            if ($price === null || $price < 0 || $quantity < 0
                || ($price && $quantity > intdiv($maximum - $subtotal, $price))) return null;
            $subtotal += $quantity * $price;
        }
        $rate = PlatformInvoiceOverview::cents($taxPercentage);
        if ($rate === null || $rate < 0 || $rate > 99999) return null;
        // Round the tax once, half up, as on the composition form.
        $tax = intdiv($subtotal * $rate + 5000, 10000);
        if ($tax > $maximum) return null;
        $money = static fn(int $cents) => str_replace(',', '', PlatformInvoiceOverview::amount($cents));
        return [
            'subtotal'=>$money($subtotal),
            'tax_amount'=>$money($tax),
            'total_amount'=>$money($subtotal + $tax),
        ];
    }
}
