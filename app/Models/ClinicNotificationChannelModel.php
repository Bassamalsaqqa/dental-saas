<?php

namespace App\Models;

use App\Services\ClinicChannelSettings;
use App\Services\WhatsAppClient;

class ClinicNotificationChannelModel extends TenantAwareModel
{
    protected $table = 'clinic_notification_channels';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'clinic_id',
        'channel_type',
        'enabled_by_superadmin',
        'configured_by_clinic',
        'validated',
        'provider_type',
        'config_encrypted',
        'last_tested_at'
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $beforeInsert = ['setClinicId'];

    /**
     * Set configuration for a channel (encrypts data)
     */
    public function setConfig(int $clinicId, string $channelType, array $config, bool $invalidate = false)
    {
        $encrypter = \Config\Services::encrypter();
        $encrypted = $encrypter->encrypt(json_encode($config, JSON_THROW_ON_ERROR));

        // Upsert logic manually since we need tenant check safety
        $existing = $this->where('clinic_id', $clinicId)
                         ->where('channel_type', $channelType)
                         ->first();

        $data = [
            'clinic_id' => $clinicId,
            'channel_type' => $channelType,
            'config_encrypted' => base64_encode($encrypted), // Ensure safe storage if binary
            'configured_by_clinic' => 1,
            'updated_at' => date('Y-m-d H:i:s')
        ];

        if ($existing) {
            // Validation belongs to a destination, never to a replacement mail server or gateway.
            if ($invalidate) $data['validated'] = 0;
            return $this->update($existing['id'], $data);
        } else {
            // New record - might be created by superadmin enable first, but if not:
            $data['enabled_by_superadmin'] = 0; // Default off until enabled
            $data['validated'] = 0;
            return $this->insert($data);
        }
    }

    /**
     * Get configuration for a channel (decrypts data)
     */
    public function getConfig(int $clinicId, string $channelType)
    {
        $row = $this->where('clinic_id', $clinicId)
                    ->where('channel_type', $channelType)
                    ->first();

        return $row ? $this->decodeConfigRow($row) : null;
    }

    public function editor(int $clinic, string $type): array
    {
        $row = $this->where('clinic_id', $clinic)->where('channel_type', $type)->first();
        $decoded = $row ? $this->decodeConfigRow($row) : null;
        return $this->editorState($clinic, $type, $row, $decoded);
    }

    private function editorState(int $clinic, string $type, ?array $row, ?array $decoded): array
    {
        $visible = ClinicChannelSettings::visible($type, $decoded ?? []);
        $host = $type === 'sms' ? 'base_url' : 'smtp_host';
        return [
            'config' => $visible,
            'validated' => !empty($row['validated']),
            'protectedAddress' => !empty($decoded[$host]) && !isset($visible[$host]),
            'revision' => ClinicChannelSettings::revision($clinic, $type, $row),
            'readable' => $decoded !== null || ($row['config_encrypted'] ?? '') === '',
        ];
    }

    /** Compare and merge under the existing unique (clinic, channel) index. */
    public function saveFromEditor(int $clinic, string $type, array $input, string $revision, bool $confirmChange): array
    {
        if ($clinic <= 0 || $clinic !== (int) session('active_clinic_id') || !in_array($type, ['email','sms'], true)
            || $this->db->transDepth !== 0 || !$this->db->transBegin()) {
            throw new \RuntimeException('Unable to open channel settings.');
        }
        try {
            $table = $this->db->escapeIdentifiers($this->db->prefixTable($this->table));
            $row = $this->db->query("SELECT id, config_encrypted, validated, enabled_by_superadmin FROM {$table}
                WHERE clinic_id=? AND channel_type=? FOR UPDATE", [$clinic, $type])->getRowArray();
            if (!hash_equals(ClinicChannelSettings::revision($clinic, $type, $row), $revision)) {
                throw new \DomainException('revision');
            }
            $config = ($row['config_encrypted'] ?? '') === '' ? [] : $this->decodeConfigRow($row);
            if ($config === null) throw new \DomainException('unreadable');
            $merged = ClinicChannelSettings::merge($type, $config, $input);
            $invalidate = !empty($row['validated']) && ClinicChannelSettings::destinationChanged($type, $config, $merged);
            if ($invalidate && !$confirmChange) throw new \DomainException('confirm');
            if (!$this->setConfig($clinic, $type, $merged, $invalidate)) {
                throw new \RuntimeException('Unable to save channel settings.');
            }
            $saved = $this->where('clinic_id', $clinic)->where('channel_type', $type)->first();
            if (!$saved || ($invalidate && !empty($saved['validated'])) || $this->decodeConfigRow($saved) !== $merged
                || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Channel settings could not be confirmed.');
            }
            $editor = $this->editorState($clinic, $type, $saved, $merged);
            return ['replaced'=>$invalidate] + array_intersect_key($editor, array_flip(['revision','protectedAddress','validated']));
        } catch (\Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }

    public function whatsAppOwner(string $phoneNumberId, bool $isPlatform): int
    {
        $rows = $this
            ->withoutTenantScope()
            ->where('channel_type', 'whatsapp')
            ->findAll();

        $owner = 0;
        $platformCandidate = 0;
        foreach ($rows as $row) {
            $clinicId = (int) ($row['clinic_id'] ?? 0);
            if ($clinicId <= 0) {
                continue;
            }

            $encoded = $row['config_encrypted'] ?? null;
            if ($encoded === null || $encoded === '') {
                continue;
            }

            // An unreadable channel could be a second owner of this sender.
            $config = $this->decodeConfigRow($row);
            if ($config === null) {
                return 0;
            }

            // Historical platform fallback traffic can still produce callbacks.
            // A potential fallback is a veto only, never evidence of ownership.
            if ($isPlatform && $config !== []) {
                if ($platformCandidate !== 0 && $platformCandidate !== $clinicId) {
                    return 0;
                }
                $platformCandidate = $clinicId;
            }
            $configured = WhatsAppClient::configuredSender($config);
            if ($configured === null) {
                return 0;
            }
            if ($configured !== '' && hash_equals($configured, $phoneNumberId)) {
                if ($owner !== 0 && $owner !== $clinicId) {
                    return 0;
                }
                $owner = $clinicId;
            }
        }

        return $owner;
    }

    public function decodeConfigRow(array $row): ?array
    {
        $encoded = $row['config_encrypted'] ?? null;
        if ($encoded === null || $encoded === '') {
            return null;
        }

        try {
            $ciphertext = base64_decode($encoded, true);
            if ($ciphertext === false) {
                return null;
            }
            $json = \Config\Services::encrypter()->decrypt($ciphertext);
            $config = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            return is_array($config) ? $config : null;
        } catch (\Throwable) {
            log_message('error', 'clinic_notification_config_decrypt_failed');
            return null;
        }
    }
}
