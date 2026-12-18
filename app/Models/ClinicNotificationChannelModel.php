<?php

namespace App\Models;

use CodeIgniter\Model;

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
    public function setConfig(int $clinicId, string $channelType, array $config)
    {
        $encrypter = \Config\Services::encrypter();
        $encrypted = $encrypter->encrypt(json_encode($config)); // encrypt returns generic string (base64 encoded usually)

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
