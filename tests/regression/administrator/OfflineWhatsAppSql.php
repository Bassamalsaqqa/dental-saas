<?php
declare(strict_types=1);

use App\Controllers\Webhooks\WhatsAppWebhook;
use App\Models\PlatformSecretModel;
use App\Services\WhatsAppDeliveryEvidence;
use CodeIgniter\Test\CIUnitTestCase;

final class OfflineWhatsAppSql extends CIUnitTestCase
{
    public function testHistoryAndInboundOwnership(): void
    {
        self::assertSame('1', getenv('OFFLINE_WHATSAPP'));
        verifyProviderCopy();
        $db = Config\Database::connect();
        config('Encryption')->key = bin2hex(random_bytes(16));
        self::assertTrue($db->transBegin());
        try {
            $clinics = [];
            foreach (['first', 'second'] as $slug) {
                self::assertTrue($db->table('clinics')->insert([
                    'name' => "Offline $slug", 'slug' => "offline-$slug",
                    'uuid' => bin2hex(random_bytes(16)), 'status' => 'active',
                ]));
                $clinics[] = (int) $db->insertID();
            }
            [$first, $second] = $clinics;
            session()->set('active_clinic_id', $first);
            $history = new WhatsAppDeliveryEvidence();
            $record = static function (int $clinic, string $status, mixed $marker = true,
                string $channel = 'whatsapp', string $recipient = 'external') use ($db): void {
                self::assertTrue($db->table('notifications')->insert([
                    'clinic_id' => $clinic, 'channel_type' => $channel, 'recipient_type' => $recipient,
                    'payload_json' => json_encode(['control_plane_test' => $marker], JSON_THROW_ON_ERROR),
                    'status' => $status, 'created_at' => date('Y-m-d H:i:s'),
                ]));
            };
            self::assertSame('none', $history->latestTest($first));
            $record($first, 'sent');
            foreach (['true', 1, false, null, [true]] as $marker) {
                $record($first, 'failed', $marker);
            }
            $record($first, 'failed', channel: 'email');
            $record($first, 'failed', recipient: 'patient');
            $record($second, 'blocked');
            self::assertSame('recorded', $history->latestTest($first));
            self::assertSame('none', $history->latestTest($second));
            session()->set('active_clinic_id', $second);
            self::assertSame('blocked', $history->latestTest($second));
            session()->set('active_clinic_id', $first);
            foreach (['pending' => 'pending', 'failed' => 'failed', 'delivered' => 'delivered', 'read' => 'delivered'] as $status => $expected) {
                $record($first, $status);
                self::assertSame($expected, $history->latestTest($first));
            }

            // Neutralize donor ciphertext on the copy before any configuration reads.
            self::assertTrue($db->table('clinic_notification_channels')->where('channel_type', 'whatsapp')
                ->update(['config_encrypted' => null]));
            session()->remove('active_clinic_id');
            $platform = new PlatformSecretModel();
            self::assertNotFalse($platform->setSecret('wa_phone_number_id', 'shared'));
            foreach ($clinics as $clinic) {
                self::assertTrue($db->table('clinic_notification_channels')->insert([
                    'clinic_id' => $clinic, 'channel_type' => 'whatsapp',
                ]));
            }
            $configure = static function (int $clinic, ?array $config) use ($db): void {
                $encoded = $config === null ? 'invalid!' : base64_encode(
                    Config\Services::encrypter()->encrypt(json_encode($config, JSON_THROW_ON_ERROR))
                );
                self::assertTrue($db->table('clinic_notification_channels')->where('clinic_id', $clinic)
                    ->where('channel_type', 'whatsapp')->update(['config_encrypted' => $encoded]));
            };
            $handler = new ReflectionMethod(WhatsAppWebhook::class, 'processInboundMessageEvent');
            $stop = static function (string $sender, ?int $owner) use ($db, $handler): void {
                static $sequence = 0;
                $number = '00000000' . ++$sequence;
                $applied = $handler->invoke(new WhatsAppWebhook(), ['payload' => [
                    'metadata' => ['phone_number_id' => $sender],
                    'message' => ['from' => $number, 'text' => ['body' => 'STOP']],
                ]]);
                self::assertSame($owner !== null, $applied);
                $rows = $db->table('whatsapp_optouts')->where('wa_number', $number)->get()->getResultArray();
                self::assertSame($owner === null ? [] : [$owner], array_map('intval', array_column($rows, 'clinic_id')));
            };
            $explicit = ['phone_number_id' => ' ', 'wa_phone_number_id' => 'shared'];
            $configure($first, $explicit);
            $stop('shared', $first);
            $configure($second, ['api_version' => 'offline']);
            $stop('shared', null);
            $configure($second, ['phone_number_id' => 'other']);
            $stop('shared', null);
            $stop('other', $second);
            $configure($first, null);
            $stop('other', null);
            $configure($first, ['phone_number_id' => 'other']);
            $configure($second, $explicit);
            $stop('shared', null);
            $stop('other', $first);
            self::assertTrue($db->table('platform_secrets')->where('secret_key', 'wa_phone_number_id')
                ->update(['secret_encrypted' => 'invalid!']));
            $stop('other', null);
        } finally {
            self::assertTrue($db->transRollback());
        }
        self::assertSame(0, $db->table('clinics')->whereIn('id', $clinics)->countAllResults());
    }
}
