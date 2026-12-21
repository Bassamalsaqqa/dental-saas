<?php

namespace App\Services;

use App\Libraries\ClinicSettingsReview;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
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
    public function save(int $clinic, array $fields, ?object $upload, bool $remove, ?string $revision = null): bool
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
            // Direct storage operations may have no form. The settings route always
            // supplies a revision, including an empty string for a missing field.
            if ($revision !== null) {
                $db->query('SELECT id FROM settings WHERE clinic_id = ? AND setting_key IN ? ORDER BY id FOR UPDATE',
                    [$clinic, array_keys(ClinicSettingsReview::PROFILE)])->getResultArray();
                $current = $this->settings->getAllSettings();
                $current['clinic_name'] ??= $db->query('SELECT name FROM clinics WHERE id = ?', [$clinic])->getRow('name');
                RecordRevision::check($revision, ClinicSettingsReview::revision('clinic', $clinic, $current));
            }
            $prior = $current['clinic_logo_path'] ?? null;
            if ($revision === null && ($upload || $remove)) {
                $prior = $this->settings->getSetting('clinic_logo_path');
            }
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
                $priorId = ClinicLogoReference::id($prior);
                if ($priorId !== null && $priorId !== ClinicLogoReference::id($fields['clinic_logo_path'])) {
                    $this->storage->retireLogo($db, $clinic, $priorId);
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
            if ($error === $denial || $error instanceof RecordChanged) {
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
