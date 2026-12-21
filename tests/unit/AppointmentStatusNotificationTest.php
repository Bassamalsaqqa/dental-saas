<?php

namespace Tests\Unit;

use App\Models\ActivityLogModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Events\Events;
use Config\Database;

final class AppointmentStatusNotificationTest extends CIUnitTestCase
{
    public function testBellReadsTwentyActivitiesInTwoQueriesWithNoForeignPatientOrRestrictedDetails(): void
    {
        $db = Database::connect(['DBDriver'=>'SQLite3', 'database'=>':memory:', 'DBPrefix'=>'', 'DBDebug'=>true], false);
        $db->initialize();
        $queries = [];
        $capture = static function ($query) use (&$queries): void { $queries[] = (string) $query; };
        try {
            $db->query('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT)');
            $db->query('CREATE TABLE activity_logs (id INTEGER PRIMARY KEY, clinic_id INTEGER, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, description TEXT, created_at TEXT)');
            $db->query('CREATE TABLE appointments (id INTEGER PRIMARY KEY, clinic_id INTEGER, patient_id INTEGER, appointment_type TEXT)');
            $db->query('CREATE TABLE patients (id INTEGER PRIMARY KEY, clinic_id INTEGER, first_name TEXT, last_name TEXT)');
            $db->query("INSERT INTO users VALUES (1,'Lina','Test')");
            $db->query("INSERT INTO patients VALUES (1,7,'Local','Test'), (2,8,'Foreign','Test')");
            $db->query("INSERT INTO appointments VALUES (1,7,1,'consultation'), (2,7,2,'consultation')");
            for ($i = 1; $i <= 21; ++$i) {
                $db->table('activity_logs')->insert(['id'=>$i, 'clinic_id'=>$i === 21 ? 8 : 7, 'user_id'=>1,
                    'action'=>'create', 'entity_type'=>'appointment', 'entity_id'=>$i === 20 ? 2 : 1,
                    'description'=>'audit', 'created_at'=>'2025-01-01 09:00:00']);
            }
            $model = new ActivityLogModel($db);
            session()->set(['user_id'=>1, 'last_notification_read_time'=>time()]);
            Events::on('DBQuery', $capture);
            foreach ([3, 20] as $limit) {
                $queries = [];
                $rows = $model->getRecentActivities(7, static fn ($module, $action) => $module === 'appointments' && $action === 'view', $limit);
                self::assertCount(2, $queries, 'One activity read plus one appointment read');
                self::assertCount($limit, $rows);
                self::assertSame(20, (int) $rows[0]['id']);
                self::assertStringContainsString(lang('UI.notificationUnknownPatient'), $rows[0]['message']);
                self::assertStringContainsString('Local Test', $rows[1]['message']);
                self::assertStringNotContainsString('Foreign', json_encode($rows, JSON_THROW_ON_ERROR));
                self::assertTrue($rows[1]['is_read']);
                self::assertStringEndsWith('/appointment/1', $rows[1]['entity_url']);
            }
            $queries = [];
            self::assertSame([], $model->getRecentActivities(7, static fn () => false));
            self::assertCount(1, $queries);
            self::assertSame([], $model->getRecentActivities(0, static fn () => true));
            self::assertCount(1, $queries);
            $auditOnly = $model->getRecentActivities(7, static fn ($module) => $module === 'activity_log');
            self::assertSame('', $auditOnly[0]['entity_url']);
        } finally {
            Events::removeListener('DBQuery', $capture);
            session()->remove(['user_id', 'last_notification_read_time']);
            $db->close();
        }
    }

    public function testStatusNeverFallsBackToPrivateAuditText(): void
    {
        $model = (new \ReflectionClass(ActivityLogModel::class))->newInstanceWithoutConstructor();
        $message = new \ReflectionMethod($model, 'buildMessage');
        $language = service('language');
        $locale = $language->getLocale();
        try {
            foreach (['en', 'ar'] as $lang) {
                $language->setLocale($lang);
                foreach ([null, 999999] as $id) {
                    $activity = [
                        'entity_type' => 'appointment', 'action' => 'status', 'entity_id' => $id,
                        'first_name' => 'Sam', 'description' => 'charges_uninvoiced private سبب خاص',
                    ];
                    self::assertSame(lang('UI.notificationMessageAppointmentUpdate', ['name' => 'Sam']),
                        $message->invoke($model, $activity, []));
                }
            }
        } finally {
            $language->setLocale($locale);
        }
    }
}
