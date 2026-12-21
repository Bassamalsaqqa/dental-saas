<?php

namespace App\Models;

use CodeIgniter\Model;

class EmailTemplateModel extends Model
{
    protected $table = 'email_templates';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';
    protected $allowedFields = [
        'name',
        'slug',
        'subject',
        'body_html',
        'body_text',
        'status',
        'created_at',
        'updated_at',
    ];

    public function findForUpdate(int $id): ?array
    {
        if (!$this->db->transDepth) throw new \LogicException('Template lock requires a transaction.');
        $table = $this->db->escapeIdentifiers($this->db->prefixTable($this->table));
        return $this->db->query("SELECT * FROM {$table} WHERE id = ? FOR UPDATE", [$id])->getRowArray();
    }
}
