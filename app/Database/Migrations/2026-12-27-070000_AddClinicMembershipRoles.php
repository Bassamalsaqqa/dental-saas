<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddClinicMembershipRoles extends Migration
{
    public function up()
    {
        $id = ['type'=>'INT', 'unsigned'=>true];
        $this->forge->addField(['id'=>$id + ['auto_increment'=>true], 'membership_id'=>$id, 'role_id'=>$id]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['membership_id','role_id']);
        $this->forge->addForeignKey('membership_id', 'clinic_users', 'id', 'RESTRICT', 'CASCADE');
        $this->forge->addForeignKey('role_id', 'roles', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('clinic_membership_roles', true);
    }

    public function down()
    {
        if ($this->db->table('clinic_membership_roles')->countAllResults()) {
            throw new \RuntimeException('Review and remove additional roles before rollback.');
        }
        $this->forge->dropTable('clinic_membership_roles');
    }
}
