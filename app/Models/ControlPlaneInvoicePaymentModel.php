<?php

namespace App\Models;

use CodeIgniter\Model;

class ControlPlaneInvoicePaymentModel extends Model
{
    protected $table = 'control_plane_invoice_payments';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    private const FIELDS = [
        'invoice_id',
        'amount',
        'payment_method',
        'status',
        'transaction_reference',
        'notes',
        'paid_at',
        'created_by',
    ];

    public const COLUMNS = ['id', ...self::FIELDS, 'created_at', 'updated_at'];
    protected $allowedFields = self::FIELDS;

    public function getPaymentsForInvoice(int $invoiceId): array
    {
        return $this->where('invoice_id', $invoiceId)
                    ->orderBy('paid_at', 'DESC')->orderBy('id', 'DESC')
                    ->findAll();
    }
}
