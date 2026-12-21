<?php

namespace App\Libraries;

/** Keys are stored values. Archive codes stay stable across interface languages. */
final class PatientAttachmentCatalog
{
    private const GROUPS = [
        'Dental Imaging' => [
            'CBCT (3D) Imaging' => 'CBCT3D',
            'Panoramic X-Ray (OPG)' => 'PANORAMIC',
            'Cephalometric X-Ray' => 'CEPH',
            'Periapical X-Ray' => 'PERIAPICAL',
            'Bitewing X-Ray' => 'BITEWING',
            'Occlusal X-Ray' => 'OCCLUSAL',
            'TMJ CT' => 'TMJ_CT',
            'TMJ X-Ray' => 'TMJ_XRAY',
            'Sinus CT' => 'SINUS_CT',
        ],
        'Clinical Records' => [
            'Intraoral Photos' => 'INTRAORAL_PHOTO',
            'Extraoral Photos' => 'EXTRAORAL_PHOTO',
            'Intraoral Scan' => 'INTRAORAL_SCAN',
            'STL Model File' => 'STL',
        ],
        'Lab and Reports' => [
            'Lab Prescription' => 'LAB_RX',
            'Lab Case Sheet' => 'LAB_CASE',
            'Pathology / Biopsy Report' => 'PATHOLOGY',
            'Blood Test / Lab Work' => 'LAB_WORK',
            'Referral Letter' => 'REFERRAL',
        ],
        'Other' => [
            'Insurance Document' => 'INSURANCE',
            'Consent or External Record' => 'CONSENT',
            'Other Dental Record' => 'DENTAL_RECORD',
        ],
    ];

    public static function options(): array
    {
        return array_map('array_keys', self::GROUPS);
    }

    public static function archiveCode(string $category): string
    {
        foreach (self::GROUPS as $options) {
            if (isset($options[$category])) {
                return $options[$category];
            }
        }
        return 'GENERAL';
    }

    public static function label(string $category): string
    {
        $code = self::archiveCode($category);
        if ($code === 'GENERAL') {
            return $category;
        }
        return lang('UI.attachmentCategory'.$code);
    }

    public static function groupLabel(string $group): string
    {
        return isset(self::GROUPS[$group]) ? lang('UI.attachmentGroup'.str_replace(' ', '', $group)) : $group;
    }

    /** The patient summary also includes photos and scans. Timeline X-rays use Dental Imaging only. */
    public static function latestImage(array $newestFirst): ?array
    {
        foreach ($newestFirst as $file) {
            $category = $file['category'] ?? '';
            if (isset(self::GROUPS['Dental Imaging'][$category])
                || in_array($category, ['Intraoral Photos', 'Extraoral Photos', 'Intraoral Scan'], true)) {
                return $file;
            }
        }
        return null;
    }

    /** Display hint only. FileController checks permissions, stored type and file bytes. */
    public static function canPreview(array $file): bool
    {
        return in_array(strtolower(trim((string) ($file['mime_type'] ?? ''))), [
            'image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp',
        ], true);
    }
}
