<?php
declare(strict_types=1);

use App\Services\AppointmentEffectiveSchedule;
use App\Services\ClinicWorkflowFormatter;
use App\Services\DispatchService;
use App\Services\WhatsAppWorkflowService;
use CodeIgniter\Test\CIUnitTestCase;

// Dedicated process only. Replace the client class before even constructing the dispatcher.
final class RecordingTransport
{
    public static array $calls = [];

    public function sendTemplate(int $clinic, array $config, array $recipient, string $name, string $language, array $components): array
    {
        self::$calls[] = [$clinic, $recipient, $name, $language, $components];
        return ['attempt_status' => 'sent', 'provider_message_id' => 'offline-confirmation'];
    }

    public function sendText(...$args): never
    {
        self::$calls[] = ['unexpected text'];
        throw new LogicException('Template required');
    }
}

final class OfflineRegistry
{
    public function isGlobalTriggerEnabled(string $trigger): bool { return $trigger === 'appointment_confirmation'; }

    public function getGlobalTriggerTemplates(): array
    {
        return ['appointment_confirmation' => [
            'name' => 'offline_confirmation', 'language' => 'ar',
            'body_param_keys' => ['appointment_date', 'appointment_time'],
        ]];
    }
}

final class OfflinePlan
{
    public function isFeatureEnabled(): bool { return true; }
    public function assertFeature(): void {}
    public function assertQuota(): void {}
}

final class OfflineChannel
{
    public function withoutTenantScope(): self { return $this; }
    public function where(): self { return $this; }
    public function first(): array
    {
        return ['enabled_by_superadmin' => 1, 'configured_by_clinic' => 1, 'validated' => 1];
    }
    public function getConfig(): array { return ['offline' => true]; }
}

final class OfflineDispatchSql extends CIUnitTestCase
{
    public function testRevisionAndLateOptout(): void
    {
        self::assertSame('1', getenv('OFFLINE_DISPATCH'));
        verifyProviderCopy();
        foreach ([
            App\Services\WhatsAppClient::class => RecordingTransport::class,
            App\Services\WhatsAppTemplateRegistryService::class => OfflineRegistry::class,
            App\Services\PlanGuard::class => OfflinePlan::class,
            App\Models\ClinicNotificationChannelModel::class => OfflineChannel::class,
        ] as $target => $fake) {
            self::assertFalse(class_exists($target, false));
            self::assertTrue(class_alias($fake, $target));
            self::assertSame($fake, (new ReflectionClass($target))->getName());
        }

        $db = Config\Database::connect();
        session()->set(['active_clinic_id' => 1, 'is_background_job' => true]);
        self::assertTrue((new AppointmentEffectiveSchedule($db))->ready());
        self::assertSame(0, $db->table('notifications')->where('clinic_id', 1)->where('channel_type', 'whatsapp')
            ->whereIn('status', ['pending', 'processing'])->countAllResults());
        self::assertSame(1, $db->table('clinics')->where('id', 1)->countAllResults());
        $actor = (int) $db->table('users')->orderBy('id')->get(1)->getRow('id');
        self::assertGreaterThan(0, $actor);
        self::assertTrue($db->table('patients')->insert([
            'clinic_id' => 1, 'patient_id' => 'OfflineQA', 'first_name' => 'Synthetic', 'last_name' => 'Fixture',
            'gender' => 'other', 'status' => 'active', 'created_by' => $actor,
        ]));
        $patient = (int) $db->insertID();
        $appointment = [
            'clinic_id' => 1, 'patient_id' => $patient, 'appointment_id' => 'OfflineQA',
            'status' => 'scheduled', 'appointment_type' => 'consultation',
            'appointment_date' => gmdate('Y-m-d', strtotime('+30 days')),
            'appointment_time' => '13:05:00', 'duration' => 30,
        ];
        self::assertTrue($db->table('appointments')->insert($appointment));
        $id = (int) $db->insertID();
        $identity = ['clinic_id' => 1, 'patient_id' => $patient, 'bsuid' => 'offline_subject'];
        self::assertTrue($db->table('patient_whatsapp')->insert($identity));
        $formatter = ClinicWorkflowFormatter::forClinic($db, 1);
        $start = $formatter->instant($appointment['appointment_date'], $appointment['appointment_time']);
        $workflow = new WhatsAppWorkflowService();
        $dispatcher = new DispatchService();
        $audit = static fn() => array_map(static fn($table) => $db->table($table)->countAllResults(),
            ['activity_logs', 'job_audits', 'whatsapp_delivery_events']);
        $before = $audit();
        $calls = [];
        $queue = static function (int $revision) use ($workflow, $actor, $id, $db, $appointment, $patient): array {
            $result = $workflow->queueAppointmentConfirmation(1, $id, $actor);
            self::assertSame(1, $result['result']['pending'] ?? $result['reason'] ?? null);
            $row = $db->table('notifications')->where('id', $result['result']['notification_ids'][0])->get()->getRowArray();
            self::assertSame(1, (int) $row['clinic_id']);
            self::assertSame('patient', $row['recipient_type']);
            self::assertSame($patient, (int) $row['recipient_id']);
            $payload = json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
            $key = "appointment_confirmation:$id:{$appointment['appointment_date']}:13:05:00";
            self::assertSame($key . ($revision ? ":r$revision" : ''), $payload['workflow_key']);
            return $row;
        };
        // A duration-only change leaves the date and time in the workflow key untouched.
        $amend = static function (int $revision) use ($db, $id, $actor, &$appointment, $formatter, $start): void {
            $prior = array_intersect_key($appointment, array_flip(AppointmentEffectiveSchedule::FIELDS));
            $key = bin2hex(random_bytes(16));
            self::assertTrue($db->table(AppointmentEffectiveSchedule::TABLE)->insert([
                'clinic_id' => 1, 'appointment_id' => $id, 'actor_user_id' => $actor,
                'revision' => $revision, 'previous_revision' => $revision - 1,
                'reason' => 'Synthetic duration adjustment', 'duration' => 30 + $revision,
                'request_key' => $key, 'request_fingerprint' => hash('sha256', $key),
                'recorded_at' => gmdate('Y-m-d H:i:s'), 'prior_schedule' => json_encode($prior, JSON_THROW_ON_ERROR),
                'timezone' => $formatter->timezone->getName(), 'start_utc' => gmdate('Y-m-d H:i:s', $start->getTimestamp()),
                'end_utc' => gmdate('Y-m-d H:i:s', $start->getTimestamp() + (30 + $revision) * 60),
            ] + $prior));
            $appointment['duration'] = 30 + $revision;
        };

        $dispatch = static function (array $note, string $status, ?string $reason, ?array $destination = null) use (
            $dispatcher, $db, $actor, &$calls, $audit, $before
        ): void {
            $claimed = $status !== 'rejected';
            self::assertSame($calls, RecordingTransport::$calls);
            $summary = $dispatcher->dispatchPendingForClinic(1, 'whatsapp', 10, 'offline');
            $stored = $db->table('notifications')->where('id', $note['id'])->get()->getRowArray();
            $attempts = $db->table('notification_attempts')->where('notification_id', $note['id'])->get()->getResultArray();
            self::assertSame($status, $stored['status'], $stored['failure_reason'] ?? '');
            self::assertSame($reason, $stored['failure_reason']);
            self::assertNull($stored['locked_at']);
            self::assertNull($stored['locked_by']);
            self::assertSame((int) $note['recipient_id'], (int) $stored['recipient_id']);
            self::assertSame($note['payload_json'], $stored['payload_json']);
            self::assertSame($actor, (int) $stored['initiated_by_user_id']);
            self::assertNull($stored['job_audit_id']);
            self::assertSame(1, $summary['processed']);
            self::assertSame((int) $claimed, $summary['claimed']);
            self::assertSame(0, $summary['failed']);
            self::assertSame(1, $summary[$claimed ? $status : 'skipped_claim']);
            self::assertSame((int) $claimed, $summary['attempts_created']);
            self::assertCount($summary['attempts_created'], $attempts);
            if ($claimed) {
                $attempt = $attempts[0];
                self::assertSame(1, (int) $attempt['clinic_id']);
                self::assertSame('whatsapp', $attempt['channel_type']);
                self::assertSame($status === 'sent' ? 'sent' : 'failed_permanent', $attempt['status']);
                self::assertSame($reason, $attempt['error_code']);
                self::assertNull($attempt['next_retry_at']);
                self::assertSame($status === 'sent' ? 'offline-confirmation' : null, $attempt['provider_message_id']);
            }
            if ($status === 'sent') {
                $payload = json_decode($note['payload_json'], true, flags: JSON_THROW_ON_ERROR);
                $calls[] = [1, ['ok' => true] + $destination, 'offline_confirmation', 'ar', $payload['template_components']];
            }
            self::assertSame($calls, RecordingTransport::$calls);
            self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
            self::assertSame($calls, RecordingTransport::$calls);
            self::assertSame($stored, $db->table('notifications')->where('id', $note['id'])->get()->getRowArray());
            self::assertSame($attempts, $db->table('notification_attempts')->where('notification_id', $note['id'])->get()->getResultArray());
            self::assertSame($before, $audit());
        };

        $original = $queue(0);
        $amend(1);
        $dispatch($original, 'rejected', 'WORKFLOW_STALE_OR_INVALID');
        $dispatch($queue(1), 'sent', null, ['wa_number' => null, 'bsuid' => 'offline_subject', 'parent_bsuid' => null]);

        self::assertTrue($db->table('clinics')->insert([
            'name' => 'Offline foreign', 'slug' => 'offline-foreign', 'uuid' => bin2hex(random_bytes(16)), 'status' => 'active',
        ]));
        $foreign = (int) $db->insertID();
        self::assertGreaterThan(1, $foreign);
        $identities = new App\Models\PatientWhatsAppModel();
        $address = static fn(int $n) => [
            'wa_number' => str_repeat('0', 8) . $n, 'bsuid' => "offline_subject_$n", 'parent_bsuid' => "offline_parent_$n",
        ];
        $optout = static function (int $clinic, array $fields) use ($db): void {
            self::assertTrue($db->table('whatsapp_optouts')->insert([
                'clinic_id' => $clinic, 'source' => 'manual',
            ] + $fields));
        };

        // Use the original identity before any STOP rows exist.
        $policy = new App\Models\WhatsAppTenantPolicyModel();
        $suspend = static function (int $clinic, bool $paused) use ($policy): void {
            self::assertNotFalse($policy->upsertForControlPlane($clinic, [
                'suspended' => (int) $paused,
                'suspended_reason' => $paused ? 'Offline policy check' : null,
            ]));
            self::assertSame((int) $paused, (int) $policy->getByClinicForControlPlane($clinic)['suspended']);
        };
        $amend(2);
        $pausedNote = $queue(2);
        $suspend(1, true);
        $dispatch($pausedNote, 'blocked', 'WHATSAPP_TENANT_SUSPENDED');
        $blockedRows = static fn() => [
            $db->table('notifications')->where('id', $pausedNote['id'])->get()->getRowArray(),
            $db->table('notification_attempts')->where('notification_id', $pausedNote['id'])->get()->getResultArray(),
        ];
        $blocked = $blockedRows();
        $suspend(1, false);
        self::assertSame(0, $dispatcher->dispatchPendingForClinic(1, 'whatsapp')['processed']);
        self::assertSame($calls, RecordingTransport::$calls);
        self::assertSame($blocked, $blockedRows());

        $amend(3);
        $control = $queue(3);
        $suspend($foreign, true);
        $foreignPolicy = $policy->getByClinicForControlPlane($foreign);
        $dispatch($control, 'sent', null, ['wa_number' => null, 'bsuid' => 'offline_subject', 'parent_bsuid' => null]);
        self::assertSame($foreignPolicy, $policy->getByClinicForControlPlane($foreign));
        self::assertSame($blocked, $blockedRows());
        $suspend($foreign, false);

        // Change all identifiers after queueing. Only the foreign clinic has a matching STOP.
        $amend(4);
        $current = $queue(4);
        self::assertTrue($identities->upsertForPatient(1, $patient, $address(4)));
        $optout($foreign, $address(4));
        $dispatch($current, 'sent', null, $address(4));

        // Exercise each current identifier independently, without a patient link.
        foreach ([5 => 'wa_number', 6 => 'bsuid', 7 => 'parent_bsuid'] as $revision => $field) {
            $amend($revision);
            $current = $queue($revision);
            $next = $address($revision);
            self::assertTrue($identities->upsertForPatient(1, $patient, $next));
            $optout(1, [$field => $next[$field]]);
            $dispatch($current, 'blocked', 'WHATSAPP_RECIPIENT_OPTOUT');
        }

        $amend(8);
        self::assertTrue($identities->upsertForPatient(1, $patient, $address(8)));
        $current = $queue(8);
        $optout(1, ['patient_id' => $patient] + $address(8));
        $dispatch($current, 'blocked', 'WHATSAPP_RECIPIENT_OPTOUT');

        $amend(9);
        $current = $queue(9);
        self::assertTrue($identities->upsertForPatient(1, $patient, $address(9)));
        self::assertSame(1, $db->table('whatsapp_optouts')->where('clinic_id', 1)->where('patient_id', $patient)->countAllResults());
        // Characterization only. No documented transfer rule for a STOP on the old identifiers.
        $dispatch($current, 'sent', null, $address(9));

        // A different, resolvable patient must never receive the appointment confirmation.
        self::assertTrue($db->table('patients')->insert([
            'clinic_id' => 1, 'patient_id' => 'OfflineOther', 'first_name' => 'Other', 'last_name' => 'Fixture',
            'gender' => 'other', 'status' => 'active', 'created_by' => $actor,
        ]));
        $other = (int) $db->insertID();
        self::assertNotSame($patient, $other);
        self::assertTrue($db->table('patient_whatsapp')->insert(['clinic_id' => 1, 'patient_id' => $other] + $address(10)));
        $amend(10);
        $current = $queue(10);
        self::assertTrue($db->table('notifications')->where('clinic_id', 1)->where('id', $current['id'])
            ->update(['recipient_id' => $other]));
        $current['recipient_id'] = $other;
        $dispatch($current, 'rejected', 'WORKFLOW_STALE_OR_INVALID');
    }
}
