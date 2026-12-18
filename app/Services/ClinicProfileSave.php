<?php

namespace App\Services;

use App\Models\SettingsModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;

final class ClinicProfileSave
{
    public function __construct(
        private BaseConnection $db,
        private SettingsModel $settings,
        private StorageService $storage
    ) {}

    /** False means the caller must verify the outcome before retrying. */
    public function save(int $clinic, array $fields, ?object $upload, bool $remove): bool
    {
        $db = $this->db;
        unset($fields['clinic_logo_path']);
        if (!$this->settings->usesConnection($db) || $clinic <= 0 || $db->transDepth !== 0 || !$db->transStatus() || !$db->transBegin()) {
            return false;
        }

        $undo = $denial = null;
        $committing = false;
        try {
            $this->storage->lockUploadClinic($db, $clinic);
            $this->checkOwner($clinic);
            $prior = ($upload || $remove) ? $this->settings->getSetting('clinic_logo_path') : null;
            if ($upload) {
                try {
                    $logo = $this->storage->storeInTransaction($db, $upload, $clinic, 'logo', null, null, [
                        'onQuotaDenied' => static function (PageNotFoundException $error) use (&$denial) {
                            $denial = $error;
                        },
                    ], $undo);
                } catch (PageNotFoundException $error) {
                    // Only PlanGuard has written at this point. Preserve its denial audit.
                    if ($denial === $error && !$undo) {
                        $this->checkOwner($clinic);
                        $committing = true;
                        $this->commit();
                    }
                    throw $error;
                }
                $fields['clinic_logo_path'] = 'file/download/' . $logo['id'];
            } elseif ($remove) {
                $fields['clinic_logo_path'] = '';
            }

            foreach ($fields as $key => $value) {
                $this->checkOwner($clinic);
                if (!$this->settings->setSetting($key, $value, 'string')) {
                    throw new \RuntimeException('Clinic setting refused.');
                }
            }
            if (isset($fields['clinic_logo_path'])) {
                $this->checkOwner($clinic);
                if ($this->settings->getSetting('clinic_logo_path') !== $fields['clinic_logo_path']) {
                    throw new \RuntimeException('Logo linkage unavailable.');
                }
                if (is_string($prior) && preg_match('~^file/download/([1-9][0-9]*)$~D', $prior, $match)
                    && (string) (int) $match[1] === $match[1] && $prior !== $fields['clinic_logo_path']) {
                    $this->storage->retireLogo($db, $clinic, (int) $match[1]);
                }
            }
            $this->checkOwner($clinic);
            $undo = null;
            $committing = true;
            $this->commit();
            return true;
        } catch (\Throwable $error) {
            if ($db->transDepth === 1 && $db->transRollback() && $db->transDepth === 0 && !$committing && $undo) {
                $undo();
            }
            if ($error === $denial) {
                throw $error;
            }
            return false;
        }
    }

    private function checkOwner(int $clinic): void
    {
        if ($this->db->transDepth !== 1 || !$this->db->transStatus()
            || (string) session()->get('active_clinic_id') !== (string) $clinic) {
            throw new \RuntimeException('Clinic transaction unavailable.');
        }
    }

    private function commit(): void
    {
        if (!$this->db->transCommit() || $this->db->transDepth !== 0 || !$this->db->transStatus()) {
            throw new \RuntimeException('Clinic commit unconfirmed.');
        }
    }
}
