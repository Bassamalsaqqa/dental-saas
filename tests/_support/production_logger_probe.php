<?php

declare(strict_types=1);

use App\Libraries\SanitizingLogger;
use CodeIgniter\Boot;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\Debug\Exceptions;
use Config\Paths;
use Config\Services;

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !mkdir($argv[1] . '/logs', 0700)) {
    exit(1);
}

define('ENVIRONMENT', 'production');
define('FCPATH', dirname(__DIR__, 2) . '/public/');
require dirname(__DIR__, 2) . '/app/Config/Paths.php';
$paths = new Paths();
$paths->writableDirectory = $argv[1];
require $paths->systemDirectory . '/Boot.php';
require $paths->systemDirectory . '/Common.php';
$_SERVER['argv'] = ['probe', 'PRIVATE_ROUTE'];
$_GET = $_POST = ['key' => 'PRIVATE_REQUEST'];
Boot::preload($paths); // No dotenv, routes or application boot.

$logger = service('logger');
$fresh = Services::logger(false);
if (!$logger instanceof SanitizingLogger || $logger !== Services::logger()
    || !$fresh instanceof SanitizingLogger || $logger === $fresh || config(Config\Logger::class)->threshold !== 4) {
    throw new LogicException('Unexpected logger service');
}

Services::createRequest(config(Config\App::class), true);
if (service('request')->getPath() !== 'PRIVATE_ROUTE') {
    throw new LogicException('Missing synthetic request');
}
$config = new class extends Config\Exceptions {
    public function handler(int $statusCode, Throwable $exception): ExceptionHandlerInterface
    {
        // Stop after the real framework has logged the entire chain.
        throw new LogicException('handled');
    }
};
try {
    App\Libraries\DiagnosticAccess::requireTestProcess();
    throw new RuntimeException('Expected production denial');
} catch (CodeIgniter\Exceptions\PageNotFoundException $denial) {
    $previous = new LogicException('PRIVATE_PREVIOUS', 0, $denial);
}
try {
    (new Exceptions($config))->exceptionHandler(new RuntimeException("PRIVATE\nforged", 0, $previous));
    throw new RuntimeException('Expected handler');
} catch (LogicException $e) {
    if ($e->getMessage() !== 'handled') {
        throw $e;
    }
}

$context = [
    'message' => "PRIVATE\nin SYSTEMPATH/Database/MySQLi/Connection.php on line 999.\n 1 PRIVATE",
    'routeInfo' => 'PRIVATE_ROUTE',
    'exFile' => 'APPPATH/Controllers/Dashboard.php',
    'exLine' => 42,
    'trace' => 'PRIVATE_TRACE',
];
$template = ": {message}\n{routeInfo}\nin {exFile} on line {exLine}.\n{trace}";
$query = "{message}\nin {exFile} on line {exLine}.\n{trace}";
$private = new class implements Stringable {
    public int $conversions = 0;

    public function __toString(): string
    {
        ++$this->conversions;
        throw new RuntimeException('Private context was interpolated');
    }
};
log_message('critical', 'Error' . $template, ['message' => $private, 'trace' => $private] + $context);
log_message('error', '{get_vars} {post_vars}');
log_message('warning', 'PRIVATE_WARNING');
foreach (['error', 'critical', 'alert', 'emergency'] as $level) {
    log_message($level, 'event=SAFE target={id} budget=2 widget=3 TARGET=4 exception={exception}', ['id' => 1, 'exception' => 'LogicException']);
    log_message($level, 'event=STATUS detail={message}', ['message' => 'ready']);
    log_message($level, 'CustomFailure: {message}', ['message' => 'PRIVATE']);
    log_message($level, 'CustomFailure: {message}', ['message' => $private]);
    log_message($level, 'TypeError' . $template, $context);
    log_message($level, '[Caused by] Error: ' . $query, $context);
    log_message($level, "PRIVATE\0" . $template, ['exFile' => 'APPPATH/PRIVATE.php'] + $context);
    log_message($level, 'PRIVATE: {message}', ['trace' => [], 'message' => 'PRIVATE']);
    log_message($level, 'RuntimeException' . $template, ['exLine' => str_repeat('9', 4096)] + $context);
    foreach (['GET', 'http_get', 'httpGet', 'HTTPGET', 'httpget', 'v2Get', 'access_token', 'apiKey', 'patient_name', 'session_id', 'sessionId', 'patientName', 'userPassword'] as $key) {
        log_message($level, $key . '=PRIVATE');
    }
}
$db = ['exFile' => 'SYSTEMPATH/Database/MySQLi/Connection.php', 'exLine' => 294] + $context;
log_message('error', $query, $db);
log_message('critical', 'mysqli_sql_exception' . $template, $db);
log_message('error', $query, ['exLine' => str_repeat('9', 4096)] + $db);
log_message('error', '{message}', ['message' => $context['message']]);

if ($private->conversions !== 0) {
    throw new LogicException('Diagnostic context reached string conversion');
}
