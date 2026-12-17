<?php

ini_set('display_errors', '0');
if (version_compare(PHP_VERSION, '8.2', '<')) {
    header('HTTP/1.1 503 Service Unavailable', true, 503);
    echo 'Service unavailable.';
    exit(1);
}

// Shim for missing intl extension Locale class
if (!class_exists('Locale')) {
    class Locale
    {
        public static function getDefault()
        {
            return 'en';
        }
        public static function setDefault($locale)
        {
            return true;
        }
    }
}

// Load polyfills for missing PHP extensions
require __DIR__ . '/../app/Config/Polyfills.php';

use CodeIgniter\Boot;
use Config\Paths;

/*
 *---------------------------------------------------------------
 * SET THE CURRENT DIRECTORY
 *---------------------------------------------------------------
 */

// Path to the front controller (this file)
define('FCPATH', __DIR__ . DIRECTORY_SEPARATOR);

// Ensure the current directory is pointing to the front controller's directory
if (getcwd() . DIRECTORY_SEPARATOR !== FCPATH) {
    chdir(FCPATH);
}

/*
 *---------------------------------------------------------------
 * BOOTSTRAP THE APPLICATION
 *---------------------------------------------------------------
 * This process sets up the path constants, loads and registers
 * our autoloader, along with Composer's, loads our constants
 * and fires up an environment-specific bootstrapping.
 */

// LOAD OUR PATHS CONFIG FILE
// This is the line that might need to be changed, depending on your folder structure.
require FCPATH . '../app/Config/Paths.php';
// ^^^ Change this line if you move your application folder

$paths = new Paths();

// LOAD THE FRAMEWORK BOOTSTRAP FILE
require $paths->systemDirectory . '/Boot.php';

exit(Boot::bootWeb($paths));
