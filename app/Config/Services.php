<?php

namespace Config;

use App\Libraries\SanitizingLogger;
use CodeIgniter\Config\BaseService;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to work as cleanly as possible.
 */
class Services extends BaseService
{
    public static function session(?Session $config = null, bool $getShared = true)
    {
        if ($getShared) {
            return static::getSharedInstance('session', $config);
        }
        $session = \CodeIgniter\Config\Services::session($config, false);
        if (isset($_SESSION['user_id'])) {
            \App\Services\ReleaseAccountRevocation::installed()->enforce($_SESSION);
        }
        return $session;
    }

    // Keep CodeIgniter's shared service and mock contract. Notification delivery
    // additionally needs to distinguish refusal from a lost SMTP acknowledgement.
    public static function email($config = null, bool $getShared = true)
    {
        if ($getShared) {
            return static::getSharedInstance('email', $config);
        }
        if (!$config instanceof Email && (!is_array($config) || $config === [])) {
            $config = config(Email::class);
        }
        return new \App\Libraries\DeliveryAwareEmail($config);
    }

    public static function logger(bool $getShared = true)
    {
        if ($getShared) {
            return static::getSharedInstance('logger');
        }

        return new SanitizingLogger(config(Logger::class));
    }

    /**
     * Settings Service
     */
    public static function settings($getShared = true)
    {
        if ($getShared) {
            return static::getSharedInstance('settings');
        }

        return new \App\Services\SettingsService();
    }

    /**
     * Storage Service
     */
    public static function storage($getShared = true)
    {
        if ($getShared) {
            return static::getSharedInstance('storage');
        }

        return new \App\Services\StorageService();
    }

    /**
     * Locale Resolver Service
     */
    public static function localeResolver($getShared = true)
    {
        if ($getShared) {
            return static::getSharedInstance('localeResolver');
        }

        return new \App\Services\LocaleResolverService();
    }

    public static function navigation($getShared = true)
    {
        if ($getShared) {
            return static::getSharedInstance('navigation');
        }

        return new \App\Services\NavigationService();
    }

}
