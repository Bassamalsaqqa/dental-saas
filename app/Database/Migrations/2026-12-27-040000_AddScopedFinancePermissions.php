<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddScopedFinancePermissions extends Migration
{
    public function up()
    {
        // Publish choices to the role editor without assigning them to existing roles.
        foreach ([
            'patient_balance' => 'View patient balance',
            'correct_receipts' => 'Correct earlier and other staff receipts',
        ] as $action => $name) {
            $key = ['module'=>'finance', 'action'=>$action];
            if (!$this->db->table('permissions')->where($key)->countAllResults()
                && !$this->db->table('permissions')->insert($key + ['name'=>$name, 'description'=>$name])) {
                throw new \RuntimeException('Finance permission unavailable.');
            }
        }
    }

    public function down()
    {
        throw new \RuntimeException('Keep assigned permissions and change access through reviewed role edits.');
    }
}
