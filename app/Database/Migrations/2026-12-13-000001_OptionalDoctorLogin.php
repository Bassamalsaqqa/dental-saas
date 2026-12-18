<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/** Existing person IDs stay valid for bookings, amendments and settlements. */
final class OptionalDoctorLogin extends Migration
{
    public function up()
    {
        $columns = $this->db->query("SHOW COLUMNS FROM users WHERE Field IN ('email','password','active','username')")->getResultArray();
        $fields = array_column($columns, null, 'Field');
        $guard = $this->db->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND CONSTRAINT_NAME = 'ck_person_login'")->getRowArray();
        $unique = $this->db->query("SHOW INDEX FROM users WHERE Key_name = 'uc_email'")->getResultArray();
        if (count($fields) !== 4 || $fields['email']['Type'] !== 'varchar(254)' || $fields['password']['Type'] !== 'varchar(255)'
            || count($unique) !== 1 || $unique[0]['Column_name'] !== 'email' || (int) $unique[0]['Non_unique'] !== 0
            || $fields['email']['Null'] !== $fields['password']['Null']) {
            throw new RuntimeException('Unexpected person schema.');
        }
        $condition = 'email IS NOT NULL AND password IS NOT NULL OR email IS NULL AND password IS NULL AND username IS NULL AND active <=> 0';
        if ($guard || $fields['email']['Null'] === 'YES') {
            $normalize = static fn(string $sql) => strtolower(preg_replace('/[\\s`]+/', '', $sql));
            if ($fields['email']['Null'] !== 'YES' || $normalize($guard['CHECK_CLAUSE'] ?? '') !== $normalize($condition)) {
                throw new RuntimeException('Incompatible login constraint.');
            }
            return;
        }
        $this->db->query("ALTER TABLE users MODIFY email VARCHAR(254) NULL, MODIFY password VARCHAR(255) NULL,
            ADD CONSTRAINT ck_person_login CHECK ($condition)");
    }

    public function down()
    {
        throw new RuntimeException('Doctor records may have no login. Use the verified recovery procedure.');
    }
}
