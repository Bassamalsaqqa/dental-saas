<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$root = $argv[1] ?? dirname(__DIR__);
if (!is_dir($root . '/system') || is_file($root . '/.env')) {
    throw new RuntimeException('Expected isolated source without .env');
}
define('ENVIRONMENT', 'production');
define('CI_DEBUG', false);
define('FCPATH', $root . '/public/');
require $root . '/app/Config/Paths.php';
$paths = new Config\Paths();
$ownedBase = sys_get_temp_dir() . '/denta-framework-' . bin2hex(random_bytes(8));
if (!mkdir($ownedBase, 0700)) {
    throw new RuntimeException('Could not create private framework fixture');
}
register_shutdown_function(static function () use ($ownedBase): void {
    foreach (glob($ownedBase . '/*', GLOB_ONLYDIR) as $dir) {
        foreach (glob($dir . '/*') as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($dir);
    }
    rmdir($ownedBase);
});
foreach (['cache', 'logs', 'session'] as $directory) {
    mkdir($ownedBase . '/' . $directory, 0700);
}
$paths->writableDirectory = $ownedBase;
require $root . '/system/Boot.php';
CodeIgniter\Boot::bootConsole($paths);
