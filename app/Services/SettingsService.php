<?php

namespace App\Services;

use App\Models\SettingsModel;

class SettingsService
{
    private ?int $loadedClinicId = null;
    protected $settings;
    protected $currencySymbols = [
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'JPY' => '¥',
        'CAD' => 'C$',
        'AUD' => 'A$',
        'CHF' => 'CHF',
        'CNY' => '¥',
        'SEK' => 'kr',
        'NOK' => 'kr',
        'DKK' => 'kr',
        'PLN' => 'zł',
        'CZK' => 'Kč',
        'HUF' => 'Ft',
        'RUB' => '₽',
        'INR' => '₹',
        'BRL' => 'R$',
        'MXN' => '$',
        'KRW' => '₩',
        'SGD' => 'S$',
        'HKD' => 'HK$',
        'NZD' => 'NZ$',
        'TRY' => '₺',
        'ZAR' => 'R',
        'AED' => 'د.إ',
        'SAR' => 'ر.س',
        'QAR' => 'ر.ق',
        'KWD' => 'د.ك',
        'BHD' => 'د.ب',
        'OMR' => 'ر.ع.',
        'JOD' => 'د.ا',
        'LBP' => 'ل.ل',
        'EGP' => 'ج.م',
        'ILS' => '₪',
        'THB' => '฿',
        'MYR' => 'RM',
        'IDR' => 'Rp',
        'PHP' => '₱',
        'VND' => '₫',
        'PKR' => '₨',
        'BDT' => '৳',
        'LKR' => '₨',
        'NPR' => '₨',
        'MMK' => 'K',
        'KHR' => '៛',
        'LAK' => '₭',
        'BND' => 'B$',
        'FJD' => 'FJ$',
        'TOP' => 'T$',
        'WST' => 'WS$',
        'VUV' => 'Vt',
        'SBD' => 'SI$',
        'PGK' => 'K',
        'ARS' => '$',
        'CLP' => '$',
        'COP' => '$',
        'PEN' => 'S/',
        'UYU' => '$U',
        'BOB' => 'Bs',
        'PYG' => '₲',
        'VES' => 'Bs.S',
        'GYD' => 'G$',
        'SRD' => 'Sr$',
        'TTD' => 'TT$',
        'JMD' => 'J$',
        'BBD' => 'Bds$',
        'BZD' => 'BZ$',
        'XCD' => 'EC$',
        'DOP' => 'RD$',
        'HTG' => 'G',
        'CUP' => '$',
        'CRC' => '₡',
        'GTQ' => 'Q',
        'HNL' => 'L',
        'NIO' => 'C$',
        'PAB' => 'B/.',
        'SVC' => '₡',
        'BMD' => 'BD$',
        'KYD' => 'CI$',
        'AWG' => 'ƒ',
        'ANG' => 'ƒ',
        'BSD' => 'B$',
        'RON' => 'lei',
        'BGN' => 'лв',
        'HRK' => 'kn',
        'RSD' => 'дин',
        'MKD' => 'ден',
        'BAM' => 'КМ',
        'ALL' => 'L',
        'ISK' => 'kr',
        'MDL' => 'L',
        'UAH' => '₴',
        'BYN' => 'Br',
        'GEL' => '₾',
        'AMD' => '֏',
        'AZN' => '₼',
        'KZT' => '₸',
        'KGS' => 'с',
        'TJS' => 'SM',
        'TMT' => 'T',
        'UZS' => 'сўм',
        'MNT' => '₮',
        'AFN' => '؋',
        'IRR' => '﷼',
        'IQD' => 'د.ع',
        'SYP' => 'ل.س',
        'YER' => '﷼',
        'LYD' => 'ل.د',
        'TND' => 'د.ت',
        'DZD' => 'د.ج',
        'MAD' => 'د.م.',
        'ETB' => 'Br',
        'KES' => 'KSh',
        'UGX' => 'USh',
        'TZS' => 'TSh',
        'RWF' => 'RF',
        'MWK' => 'MK',
        'ZMW' => 'ZK',
        'BWP' => 'P',
        'SZL' => 'L',
        'LSL' => 'L',
        'NAD' => 'N$',
        'AOA' => 'Kz',
        'MZN' => 'MT',
        'MGA' => 'Ar',
        'MUR' => '₨',
        'SCR' => '₨',
        'KMF' => 'CF',
        'DJF' => 'Fdj',
        'SOS' => 'S',
        'ERN' => 'Nfk',
        'STN' => 'Db',
        'CVE' => '$',
        'GMD' => 'D',
        'GHS' => '₵',
        'NGN' => '₦',
        'XOF' => 'CFA',
        'XAF' => 'FCFA'
    ];

    public function __construct()
    {
        $this->loadSettings();
    }

    /**
     * Load all settings from database
     */
    private function loadSettings()
    {
        try {
            $session = service('session');
            $this->loadedClinicId = (int) ($session?->get('active_clinic_id') ?? 0);
            // Global reads disable tenant scoping on that model instance.
            $model = new SettingsModel();
            $this->settings = $this->loadedClinicId > 0
                ? $model->getAllSettings()
                : $model->withoutTenantScope()->getGlobalSettings();
        } catch (\Exception $e) {
            log_message('error', 'SETTINGS_LOAD_FAILED');
            $this->settings = [];
        }
    }

    /**
     * Get a specific setting value
     */
    public function get($key, $default = null)
    {
        if ($this->loadedClinicId !== null
            && $this->loadedClinicId !== (int) (service('session')?->get('active_clinic_id') ?? 0)) {
            $this->loadSettings();
        }
        return $this->settings[$key] ?? $default;
    }

    /**
     * Get currency symbol
     */
    public function getCurrencySymbol()
    {
        $currency = $this->get('currency', 'ILS');
        return $this->currencySymbols[$currency] ?? '$';
    }

    /**
     * Format currency amount
     */
    public function formatCurrency($amount, $showSymbol = true)
    {
        $symbol = $showSymbol ? $this->getCurrencySymbol() : '';
        $formattedAmount = number_format($amount, 2);
        $position = $this->get('currency_position', 'after');
        
        // Apply user's currency position preference
        if ($position === 'after') {
            return self::normalizeToLatinDigits($formattedAmount . ' ' . $symbol);
        } else {
            return self::normalizeToLatinDigits($symbol . $formattedAmount);
        }
    }

    /**
     * Format date according to user preference
     */
    public function formatDate($date, $format = null)
    {
        if (empty($date)) {
            return '';
        }

        $format = $format ?? $this->get('date_format', 'd/m/Y');
        
        try {
            // Handle Unix timestamp (integer)
            if (is_numeric($date)) {
                $dateObj = new \DateTime();
                $dateObj->setTimestamp($date);
                $date = $dateObj;
            }
            // Convert to DateTime object if it's a string
            elseif (is_string($date)) {
                $date = new \DateTime($date);
            }

            return self::normalizeToLatinDigits($date->format($format));
        } catch (\Exception $e) {
            log_message('error', 'SETTINGS_DATE_FORMAT_FAILED');
            return $date; // Return original value if formatting fails
        }
    }

    /**
     * Format time according to user preference
     */
    public function formatTime($time, $format = null)
    {
        if (empty($time)) {
            return '';
        }

        $timeFormat = (string) $this->get('time_format', '12');
        
        if ($format) {
            $formatToUse = $format;
        } else {
            $formatToUse = ($timeFormat === '24') ? 'H:i' : 'g:i A';
        }

        try {
            // Handle Unix timestamp (integer)
            if (is_numeric($time)) {
                $timeObj = new \DateTime();
                $timeObj->setTimestamp($time);
                $time = $timeObj;
            }
            // Convert to DateTime object if it's a string
            elseif (is_string($time)) {
                $time = new \DateTime($time);
            }

            return self::normalizeToLatinDigits($time->format($formatToUse));
        } catch (\Exception $e) {
            log_message('error', 'SETTINGS_TIME_FORMAT_FAILED');
            return $time; // Return original value if formatting fails
        }
    }

    /**
     * Format datetime according to user preferences
     */
    public function formatDateTime($datetime, $dateFormat = null, $timeFormat = null)
    {
        if (empty($datetime)) {
            return '';
        }

        try {
            $dateFormatted = $this->formatDate($datetime, $dateFormat);
            $timeFormatted = $this->formatTime($datetime, $timeFormat);

            return self::normalizeToLatinDigits($dateFormatted . ' ' . $timeFormatted);
        } catch (\Exception $e) {
            log_message('error', 'SETTINGS_DATETIME_FORMAT_FAILED');
            return $datetime; // Return original value if formatting fails
        }
    }

    /**
     * Force Western numerals (0-9) even in Arabic UI.
     */
    public static function normalizeToLatinDigits(string $value): string
    {
        return strtr($value, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }

    /**
     * Get timezone
     */
    public function getTimezone()
    {
        return $this->get('timezone', 'Asia/Jerusalem');
    }

    /**
     * Convert datetime to user's timezone
     */
    public function convertToUserTimezone($datetime, $fromTimezone = 'UTC')
    {
        if (empty($datetime)) {
            return null;
        }

        try {
            $userTimezone = $this->getTimezone();
            
            if (is_string($datetime)) {
                $datetime = new \DateTime($datetime, new \DateTimeZone($fromTimezone));
            }
            
            $datetime->setTimezone(new \DateTimeZone($userTimezone));
            
            return $datetime;
        } catch (\Exception $e) {
            log_message('error', 'SETTINGS_TIMEZONE_CONVERSION_FAILED');
            return $datetime;
        }
    }

    /**
     * Get working hours
     */
    public function getWorkingHours()
    {
        return [
            'start' => $this->get('working_hours_start', '09:00'),
            'end' => $this->get('working_hours_end', '17:00'),
            'days' => $this->get('working_days', ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'])
        ];
    }

    /**
     * Get appointment duration
     */
    public function getAppointmentDuration()
    {
        return (int) $this->get('appointment_duration', 30);
    }

    /**
     * Check if a day is a working day
     */
    public function isWorkingDay($day)
    {
        $workingDays = $this->getWorkingHours()['days'];
        return in_array(strtolower($day), $workingDays);
    }

    /**
     * Get clinic information
     */
    public function getClinicInfo()
    {
        $clinicName = $this->get('clinic_name', '');
        if (trim((string) $clinicName) === '') {
            $clinicId = $this->loadedClinicId ?? 0;
            $clinic = $clinicId > 0 ? (new \App\Models\ClinicModel())->find($clinicId) : null;
            $clinicName = $clinic['name'] ?? '';
        }

        return [
            'name' => (string) $clinicName,
            'address' => $this->get('clinic_address', ''),
            'phone' => $this->get('clinic_phone', ''),
            'email' => $this->get('clinic_email', ''),
            'website' => $this->get('clinic_website', ''),
            'logo_path' => $this->get('clinic_logo_path', ''),
            'tagline' => $this->get('clinic_tagline', '')
        ];
    }

    /**
     * Generate time slots based on working hours and appointment duration
     */
    public function generateTimeSlots($date = null, $excludeTimes = [])
    {
        $workingHours = $this->getWorkingHours();
        $duration = $this->getAppointmentDuration();
        
        $timeSlots = [];
        $startTime = strtotime($workingHours['start']);
        $endTime = strtotime($workingHours['end']);
        $slotDuration = $duration * 60; // Convert to seconds

        for ($time = $startTime; $time < $endTime; $time += $slotDuration) {
            $timeSlot = date('H:i', $time);
            
            if (!in_array($timeSlot, $excludeTimes)) {
                $timeSlots[] = [
                    'value' => $timeSlot,
                    'display' => $this->formatTime($timeSlot)
                ];
            }
        }

        return $timeSlots;
    }

    /**
     * Generate database backup content.
     *
     * @throws \RuntimeException Database backup generation is disabled from the application layer.
     */
    public function generateDatabaseBackup(): string
    {
        throw new \RuntimeException('Database backup generation is disabled.');
    }

    /**
     * Reload settings (useful after updates)
     */
    public function reloadSettings()
    {
        $this->loadSettings();
    }
}
