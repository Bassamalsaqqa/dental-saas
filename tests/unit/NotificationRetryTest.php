<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\NotificationDrivers\EmailDriver;
use App\Services\NotificationService;
use App\Services\DispatchService;
use App\Models\NotificationAttemptModel;
use Config\Database;
use Config\Services;
use Scripts\TestDatabasePreflight;
use Tests\Support\PhaseBFixture;

require_once ROOTPATH . 'tests/_support/PhaseBFixture.php';
require_once ROOTPATH . 'scripts/TestDatabasePreflight.php';

final class NotificationRetryTest extends PhaseBFixture
{
    protected function setUp(): void
    {
        $config = new Database();
        self::assertSame('tests', $config->defaultGroup);
        self::assertSame([], TestDatabasePreflight::validateConfigBeforeConnection($config->tests, $config->default));
        $db = Database::connect('tests');
        self::assertSame([], TestDatabasePreflight::validateLiveConnection($db));
        self::assertTrue($db->tableExists('_test_db_marker') && TestDatabasePreflight::verifyOwnershipForReset($db)['allowed']);
        parent::setUp();
        $this->db->table('plans')->where('id', $this->plan)->update([
            'features_json' => '{"notifications":{"email":{"enabled":true}}}',
            'limits_json' => '{"notifications_email":10}',
        ]);
        $this->db->table('clinic_notification_channels')->insert([
            'clinic_id' => $this->clinic, 'channel_type' => 'email',
            'enabled_by_superadmin' => 1, 'configured_by_clinic' => 1, 'validated' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Services::resetSingle('email');
        if (isset($this->clinic)) {
            foreach (['notification_attempts', 'notifications', 'clinic_notification_channels', 'plan_usage', 'plan_audits'] as $table) {
                $this->db->table($table)->where('clinic_id', $this->clinic)->delete();
            }
        }
        parent::tearDown();
    }

    public function testRetryChargesOnlyOnePendingChildAndPreservesTheFailure(): void
    {
        $service = new NotificationService();
        $this->db->table('notifications')->insert([
            'clinic_id' => $this->clinic, 'channel_type' => 'email', 'recipient_type' => 'user',
            'recipient_id' => $this->providers[0], 'status' => 'failed', 'payload_json' => '{}',
            'initiated_by_user_id' => $this->actor, 'failure_reason' => 'SMTP_SEND_FAILED',
        ]);
        $id = (int) $this->db->insertID();
        $this->db->table('notification_attempts')->insert([
            'clinic_id' => $this->clinic, 'notification_id' => $id, 'channel_type' => 'email',
            'status' => 'failed', 'error_code' => 'SMTP_SEND_FAILED', 'idempotency_key' => 'definite-' . $id,
        ]);
        $usage = fn() => (int) $this->db->table('plan_usage')
            ->where(['clinic_id' => $this->clinic, 'metric_key' => 'notifications_email'])->get()->getRow('metric_value');
        $children = fn() => $this->db->table('notifications')
            ->where(['clinic_id' => $this->clinic, 'parent_notification_id' => $id])->get()->getResultArray();

        foreach ([0, 1, 1] as $step => $ready) {
            $this->db->table('clinic_notification_channels')->where('clinic_id', $this->clinic)->update(['validated' => $ready]);
            try {
                $result = $service->retryNotification($id, $this->actor, $this->clinic);
                self::assertSame(1, $step, 'Only the first eligible retry can succeed.');
                self::assertSame(1, $result['pending']);
            } catch (\RuntimeException $error) {
                self::assertNotSame(1, $step, $error->getMessage());
                self::assertStringContainsString($step === 0 ? 'blocked' : 'already retried', $error->getMessage());
            }
            self::assertSame($ready, $usage());
            self::assertCount($ready, $children());
        }
        self::assertSame('pending', $children()[0]['status']);
        self::assertSame('SMTP_SEND_FAILED', $this->db->table('notifications')->where('id', $id)->get()->getRow('failure_reason'));
        foreach ([['whatsapp','user'], ['whatsapp','external'], ['sms','patient'], ['email','external']] as [$channel, $type]) {
            self::assertFalse(NotificationService::supportsTenantRetry(['channel_type' => $channel, 'recipient_type' => $type]));
        }
    }

    public function testExceptionAndLegacyAttemptsCannotQueueOrChargeAnotherMessage(): void
    {
        $service = new NotificationService();
        foreach ([
            ['SMTP_EXCEPTION', null, null],
            ['SMTP_EXCEPTION: private diagnostic', null, null],
            ['SMTP_SEND_FAILED', 'SMTP_EXCEPTION', 'failed'],
            ['SMTP_SEND_FAILED', 'SMTP_EXCEPTION: provider details', 'failed'],
            ['SMTP_SEND_FAILED', null, 'sending'],
            ['SMTP_SEND_FAILED', null, 'sent'],
        ] as [$reason, $attemptCode, $status]) {
            $note = [
                'clinic_id' => $this->clinic, 'channel_type' => 'email', 'recipient_type' => 'user',
                'recipient_id' => $this->providers[0], 'status' => 'failed', 'payload_json' => '{}',
                'initiated_by_user_id' => $this->actor, 'failure_reason' => $reason,
            ];
            $this->db->table('notifications')->insert($note);
            $id = (int) $this->db->insertID();
            if ($status) {
                $this->db->table('notification_attempts')->insert([
                    'clinic_id' => $this->clinic, 'notification_id' => $id, 'channel_type' => 'email',
                    'status' => $status, 'error_code' => $attemptCode, 'idempotency_key' => 'mail-check-' . $id,
                ]);
                $this->db->table('notification_attempts')->insert([
                    'clinic_id' => $this->clinic, 'notification_id' => $id, 'channel_type' => 'email',
                    'status' => 'failed', 'error_code' => 'SMTP_SEND_FAILED', 'idempotency_key' => 'later-' . $id,
                ]);
            }
            $attempts = (new NotificationAttemptModel())->deliveryHistory($this->clinic, [$id]);
            $attempt = $attempts[$id]['email'] ?? [];
            self::assertCount($status ? 2 : 0, $attempt);
            self::assertTrue(NotificationService::requiresDeliveryCheck($note, $attempt));
            self::assertFalse(NotificationService::supportsTenantRetry($note, $attempt));
            try {
                $service->retryNotification($id, $this->actor, $this->clinic);
                self::fail('An unknown send outcome must not create another message.');
            } catch (\RuntimeException $error) {
                self::assertSame('Check delivery before sending again.', $error->getMessage());
            }
            self::assertSame(0, $this->db->table('notifications')->where([
                'clinic_id' => $this->clinic, 'parent_notification_id' => $id,
            ])->countAllResults());
        }
        self::assertSame(0, $this->db->table('plan_usage')->where([
            'clinic_id' => $this->clinic, 'metric_key' => 'notifications_email',
        ])->countAllResults());
    }

    public function testStaleSendCannotBeReclaimedWhileDeliveryIsUnresolved(): void
    {
        $dispatcher = new DispatchService();
        foreach (['sending' => 'failed', 'sent' => 'sent'] as $status => $expected) {
            $this->db->table('notifications')->insert([
                'clinic_id' => $this->clinic, 'channel_type' => 'email', 'recipient_type' => 'user',
                'recipient_id' => $this->providers[0], 'status' => 'processing', 'payload_json' => '{}',
                'initiated_by_user_id' => $this->actor, 'locked_by' => 'original', 'locked_at' => '2020-01-01 12:00:00',
            ]);
            $id = (int) $this->db->insertID();
            $scope = ['clinic_id' => $this->clinic, 'notification_id' => $id, 'channel_type' => 'email'];
            $this->db->table('notification_attempts')->insert($scope + [
                'status' => $status, 'idempotency_key' => 'stale-' . $id,
            ]);
            self::assertFalse($dispatcher->claimNotification($id, $this->clinic, 'new-worker', 'email'));
            $parent = $this->db->table('notifications')->where('id', $id)->get()->getRowArray();
            self::assertSame($expected, $parent['status']);
            self::assertSame($expected === 'sent' ? null : 'DISPATCH_OUTCOME_UNKNOWN', $parent['failure_reason']);
            self::assertNull($parent['locked_by']);
            self::assertSame(1, $this->db->table('notification_attempts')->where($scope)->countAllResults());
        }
        foreach (['WA_OUTCOME_UNKNOWN','WA_NETWORK_EXCEPTION'] as $code) {
            self::assertTrue(NotificationService::requiresDeliveryCheck(['channel_type' => 'whatsapp'], [
                ['status' => 'failed'], ['status' => 'failed', 'error_code' => $code],
            ]));
        }
    }

    public function testMailRechecksActiveStaffAndKeepsProviderDiagnosticsPrivate(): void
    {
        $sink = new class extends \CodeIgniter\Email\Email {
            public int $calls = 0;
            public function send($autoClear = true) { ++$this->calls; throw new \RuntimeException('Private diagnostic'); }
        };
        Services::injectMock('email', $sink);
        $staff = $this->providers[0];
        $note = ['recipient_type' => 'user', 'recipient_id' => $staff, 'payload_json' => '{}'];
        $driver = new EmailDriver();
        $send = fn(string $sender) => $driver->send($note, $this->clinic, ['smtp_user' => $sender]);
        self::assertSame('failed', $send('invalid')['notification_status']);
        self::assertSame(0, $sink->calls);
        $result = $send('local@example.test');
        self::assertSame('SMTP_EXCEPTION', $result['failure_reason']);
        self::assertStringNotContainsString('Private diagnostic', $result['error_message']);
        $this->db->table('users')->where('id', $staff)->update(['active' => 0]);
        self::assertSame('blocked', $send('local@example.test')['notification_status']);
        $this->db->table('users')->where('id', $staff)->update(['active' => 1]);
        $this->db->table('clinic_users')->where(['clinic_id' => $this->clinic, 'user_id' => $staff])->update(['status' => 'inactive']);
        self::assertSame('blocked', $send('local@example.test')['notification_status']);
        $queued = (new NotificationService())->enqueue($this->clinic, 'email', [['type'=>'user', 'id'=>$staff]], [], $this->actor);
        self::assertSame(1, $queued['blocked']);
        self::assertSame(1, $sink->calls);
    }
}
