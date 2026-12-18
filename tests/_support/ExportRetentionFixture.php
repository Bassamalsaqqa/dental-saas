<?php
declare(strict_types=1);

namespace Tests\Support;

/** Only inside an independently verified, private synthetic database. */
final class ExportRetentionFixture
{
    public static function keepTwo(\CodeIgniter\Database\BaseConnection $db, callable $exercise): void
    {
        if ($db->transDepth !== 0 || !$db->transStatus()) {
            throw new \RuntimeException('Exports must own their transactions.');
        }
        $restore = [];
        try {
            foreach (['retention_mode'=>'keep_last_n','retention_last_n'=>'2'] as $key=>$value) {
                $old = $db->table('settings')->where('clinic_id',null)->where('setting_key',$key)->get()->getRowArray();
                if ($old) {
                    $restore[$old['id']] = $old;
                    $db->table('settings')->where('id',$old['id'])->update(['setting_value'=>$value,'setting_type'=>'string']);
                } else {
                    $db->table('settings')->insert(['clinic_id'=>null,'setting_key'=>$key,'setting_value'=>$value,'setting_type'=>'string']);
                    $restore[$db->insertID()] = null;
                }
            }
            $exercise();
        } finally {
            foreach ($restore as $id=>$row) {
                $builder = $db->table('settings')->where('id',$id)->where('clinic_id',null);
                if ($row === null) {
                    $builder->delete();
                } else {
                    $builder->update($row);
                }
            }
        }
    }
}
