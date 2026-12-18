<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\SanitizingFileHandler;
use CodeIgniter\Log\Handlers\FileHandler;
use CodeIgniter\Log\Logger;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Verifies Config\Logger uses SanitizingFileHandler and that production-equivalent
 * FileHandler logging redacts framework DB diagnostics (normal + adversarial)
 * while preserving ordinary structured application logs and handler options.
 */
final class SanitizingFileHandlerTest extends CIUnitTestCase
{
    private string $tempLogDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempLogDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
            . 'b09_sanitizing_file_handler_' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
        if (!is_dir($this->tempLogDir) && !mkdir($this->tempLogDir, 0700, true)) {
            self::fail('Unable to create temporary log directory.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->tempLogDir !== '' && is_dir($this->tempLogDir)) {
            foreach (glob($this->tempLogDir . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempLogDir);
        }
        parent::tearDown();
    }

    private function createProductionEquivalentLogger(string $fileExtension = '', int $filePermissions = 0644): Logger
    {
        $config = clone config(\Config\Logger::class);
        $config->threshold = 4;
        $config->handlers[SanitizingFileHandler::class]['path'] = $this->tempLogDir;
        $config->handlers[SanitizingFileHandler::class]['fileExtension'] = $fileExtension;
        $config->handlers[SanitizingFileHandler::class]['filePermissions'] = $filePermissions;

        return new Logger($config, false);
    }

    private function readAllTempLogs(): string
    {
        $chunks = [];
        foreach (glob($this->tempLogDir . 'log-*') ?: [] as $file) {
            $chunks[] = (string) file_get_contents($file);
        }

        return implode("\n", $chunks);
    }

    public function testProductionServiceInterceptsDiagnosticsBeforeInterpolation(): void
    {
        $process = proc_open(
            [PHP_BINARY, TESTPATH . '_support/production_logger_probe.php', $this->tempLogDir],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->tempLogDir,
            []
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $disk = '';
        $directory = $this->tempLogDir . 'logs/';
        foreach (glob($directory . 'log-*') ?: [] as $file) {
            $disk .= file_get_contents($file);
            unlink($file);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }

        self::assertSame(0, $status, $output);
        self::assertSame('', $output);
        self::assertStringNotContainsString('PRIVATE', $disk);
        self::assertStringNotContainsString(':999', $disk);
        self::assertStringNotContainsString('99999999', $disk);
        self::assertStringContainsString('cause=0 exception=RuntimeException source=unknown', $disk);
        self::assertStringContainsString('cause=1 exception=LogicException source=unknown', $disk);
        self::assertMatchesRegularExpression('~cause=1 exception=other source=APPPATH/Libraries/DiagnosticAccess.php:[1-9][0-9]*~', $disk);
        foreach (['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'] as $level) {
            foreach ([
                'event=STATUS detail=ready',
                'event=SAFE target=1 budget=2 widget=3 TARGET=4 exception=LogicException',
                'event=FRAMEWORK_EXCEPTION_FAILED cause=0 exception=TypeError source=APPPATH/Controllers/Dashboard.php:42',
                'event=FRAMEWORK_EXCEPTION_FAILED cause=1 exception=Error source=APPPATH/Controllers/Dashboard.php:42',
                'event=FRAMEWORK_EXCEPTION_FAILED cause=0 exception=other source=unknown',
                'event=SENSITIVE_DIAGNOSTIC_SUPPRESSED',
            ] as $expected) {
                self::assertMatchesRegularExpression('/^' . $level . ' - .* --> ' . preg_quote($expected, '/') . '$/m', $disk);
            }
        }
        self::assertStringContainsString('event=FRAMEWORK_DB_QUERY_FAILED driver=MySQLi source=SYSTEMPATH/Database/MySQLi/Connection.php:294', $disk);
        self::assertStringContainsString('event=FRAMEWORK_DB_EXCEPTION_FAILED exception=mysqli_sql_exception cause=0 source=SYSTEMPATH/Database/MySQLi/Connection.php:294', $disk);
    }

    public function testFlattenedQueryCannotRetainAnOversizedLine(): void
    {
        $logger = $this->createProductionEquivalentLogger();
        $logger->error("PRIVATE\nin SYSTEMPATH/Database/MySQLi/Connection.php on line " . str_repeat('9', 4096) . ".\n");
        $disk = $this->readAllTempLogs();
        self::assertStringContainsString('event=FRAMEWORK_EXCEPTION_FAILED', $disk);
        self::assertStringNotContainsString('PRIVATE', $disk);
        self::assertLessThan(200, strlen($disk));
    }

    public function testLoggerConfigRegistersSanitizingFileHandlerAndPreservesDefaults(): void
    {
        $config = config(\Config\Logger::class);

        self::assertArrayNotHasKey(FileHandler::class, $config->handlers);
        self::assertArrayHasKey(SanitizingFileHandler::class, $config->handlers);

        $handlerConfig = $config->handlers[SanitizingFileHandler::class];
        self::assertSame([
            'critical',
            'alert',
            'emergency',
            'debug',
            'error',
            'info',
            'notice',
            'warning',
        ], $handlerConfig['handles']);
        self::assertSame('', $handlerConfig['fileExtension']);
        self::assertSame(0644, $handlerConfig['filePermissions']);
        self::assertSame('', $handlerConfig['path']);
        self::assertSame('Y-m-d H:i:s', $config->dateFormat);
    }

    public function testProductionEquivalentLoggerThresholdAndNormalAppLogsSurvive(): void
    {
        $logger = $this->createProductionEquivalentLogger();

        $logger->info('SENTINEL_INFO_SUPPRESSED_AT_T4');
        $logger->warning('SENTINEL_WARNING_SUPPRESSED_AT_T4');
        $logger->error('Examination creation failed: event=EXAM_CREATE_FAILED fields=diagnosis');
        $logger->error("Application notice mentioning in app/Foo.php on line 10. and SQLSTATE[00000] text.");
        $logger->critical('Patient workflow critical alert: event=PATIENT_BILLING_SYNC_RETRY id=42');

        $disk = $this->readAllTempLogs();
        self::assertStringNotContainsString('SENTINEL_INFO_SUPPRESSED_AT_T4', $disk);
        self::assertStringNotContainsString('SENTINEL_WARNING_SUPPRESSED_AT_T4', $disk);
        self::assertMatchesRegularExpression(
            '/^ERROR - \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} --> Examination creation failed: event=EXAM_CREATE_FAILED fields=diagnosis$/m',
            $disk
        );
        self::assertStringContainsString('Application notice mentioning in app/Foo.php on line 10. and SQLSTATE[00000] text.', $disk);
        self::assertMatchesRegularExpression(
            '/^CRITICAL - \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} --> Patient workflow critical alert: event=PATIENT_BILLING_SYNC_RETRY id=42$/m',
            $disk
        );
    }

    public function testProductionLoggerRedactsNormalAndAdversarialFrameworkDatabaseDiagnostics(): void
    {
        $logger = $this->createProductionEquivalentLogger();

        // 1. Trigger error without SQLSTATE (matches MySQLi/Connection.php:296)
        $logger->error("{message}\nin {exFile} on line {exLine}.\n{trace}", [
            'message' => 'SENTINEL_TRIGGER_NO_SQLSTATE_SECRET',
            'exFile' => 'SYSTEMPATH/Database/MySQLi/Connection.php',
            'exLine' => 294,
            'trace' => implode("\n", [
                ' 1 SYSTEMPATH/Database/MySQLi/Connection.php(294): mysqli->query()',
                ' 2 SYSTEMPATH/Database/BaseConnection.php(905): CodeIgniter\Database\MySQLi\Connection->execute()',
                ' 8 APPPATH/Controllers/Examination.php(226): CodeIgniter\Model->insert()',
            ]),
        ]);

        // 2. Duplicate-key payload with PII + multiline SQL query inside trace args
        $logger->error("{message}\nin {exFile} on line {exLine}.\n{trace}", [
            'message' => "Duplicate entry 'patient.pii@clinic.test-7' for key 'patients.uk_email'",
            'exFile' => 'SYSTEMPATH/Database/MySQLi/Connection.php',
            'exLine' => 294,
            'trace' => implode("\n", [
                " 1 SYSTEMPATH/Database/MySQLi/Connection.php(294): mysqli->query('INSERT INTO patients (email, notes)\nVALUES (\\'patient.pii@clinic.test\\', \\'SENTINEL_TRACE_ARG_NOTE\\')')",
                ' 2 SYSTEMPATH/Database/BaseConnection.php(905): CodeIgniter\Database\MySQLi\Connection->execute()',
                ' 3 APPPATH/Controllers/Patient.php(688): CodeIgniter\Model->insert()',
            ]),
        ]);

        // 3. Adversarial multiline DB message spoofing fake "in ... on line ..." + fake frame
        $logger->error("{message}\nin {exFile} on line {exLine}.\n{trace}", [
            'message' => "SENTINEL_ADVERSARIAL_LINE_1\nSQLSTATE[45000]: SENTINEL_ADVERSARIAL_SQLSTATE\nin APPPATH/Fake.php on line 1.\n 1 APPPATH/Fake.php(1): fake()\nSENTINEL_ADVERSARIAL_TRAILING_SECRET",
            'exFile' => 'SYSTEMPATH\\Database\\MySQLi\\Connection.php',
            'exLine' => 294,
            'trace' => implode("\n", [
                ' 1 SYSTEMPATH\\Database\\MySQLi\\Connection.php(294): mysqli->query()',
                ' 2 APPPATH\\Models\\AppointmentModel.php(239): CodeIgniter\\Model->findAll()',
            ]),
        ]);

        // 4. Uncollapsed absolute system path + another driver
        $logger->error("{message}\nin {exFile} on line {exLine}.\n{trace}", [
            'message' => 'SENTINEL_PG_RAW_SQL_ERROR',
            'exFile' => '/var/www/dental-saas/system/Database/Postgre/Connection.php',
            'exLine' => 218,
            'trace' => ' 1 /var/www/dental-saas/system/Database/Postgre/Connection.php(218): pg_query()',
        ]);

        // 5. BaseConnection::initialize() error with credentials/host
        $logger->error(
            "Error connecting to the database: mysqli_sql_exception: Access denied for user 'secret_db_user'@'10.10.0.5' (using password: YES) in /var/www/system/Database/MySQLi/Connection.php:150\nStack trace:\n#0 /var/www/system/Database/BaseConnection.php(550): connect()"
        );

        // 6. Uncaught DatabaseException at critical level
        $logger->critical(
            "CodeIgniter\\Database\\Exceptions\\DatabaseException: SENTINEL_UNCAUGHT_DB_EX_SECRET\nin SYSTEMPATH/Database/MySQLi/PreparedQuery.php on line 42.\n 1 SYSTEMPATH/Database/MySQLi/PreparedQuery.php(42): mysqli->prepare()\n 2 APPPATH/Controllers/Inventory.php(489): CodeIgniter\\Database\\BaseConnection->query()"
        );

        // 7. Empty message + empty trace edge case
        $logger->error("\nin SYSTEMPATH/Database/SQLite3/Connection.php on line 159.\n");

        $disk = $this->readAllTempLogs();

        foreach ([
            'SENTINEL_TRIGGER_NO_SQLSTATE_SECRET',
            'patient.pii@clinic.test',
            'patients.uk_email',
            'SENTINEL_TRACE_ARG_NOTE',
            'SENTINEL_ADVERSARIAL_LINE_1',
            'SENTINEL_ADVERSARIAL_SQLSTATE',
            'SENTINEL_ADVERSARIAL_TRAILING_SECRET',
            'APPPATH/Fake.php',
            'SENTINEL_PG_RAW_SQL_ERROR',
            '/var/www/dental-saas',
            'secret_db_user',
            '10.10.0.5',
            'SENTINEL_UNCAUGHT_DB_EX_SECRET',
            'mysqli->query',
            'Stack trace:',
        ] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $disk);
        }

        self::assertStringContainsString(
            'Database query failed: event=FRAMEWORK_DB_QUERY_FAILED driver=SQLite3 source=SYSTEMPATH/Database/SQLite3/Connection.php:159',
            $disk
        );

        self::assertStringContainsString(
            'Database query failed: event=FRAMEWORK_DB_QUERY_FAILED driver=MySQLi source=SYSTEMPATH/Database/MySQLi/Connection.php:294',
            $disk
        );
        self::assertStringContainsString(
            'Database query failed: event=FRAMEWORK_DB_QUERY_FAILED driver=MySQLi source=SYSTEMPATH/Database/MySQLi/Connection.php:294',
            $disk
        );
        self::assertStringContainsString(
            'Database query failed: event=FRAMEWORK_DB_QUERY_FAILED driver=MySQLi source=SYSTEMPATH/Database/MySQLi/Connection.php:294',
            $disk
        );
        self::assertStringContainsString(
            'Database query failed: event=FRAMEWORK_DB_QUERY_FAILED driver=Postgre source=SYSTEMPATH/Database/Postgre/Connection.php:218',
            $disk
        );
        self::assertStringContainsString(
            'Database connection failed: event=FRAMEWORK_DB_CONNECTION_FAILED exception=mysqli_sql_exception',
            $disk
        );
        self::assertStringContainsString(
            'Database exception failed: event=FRAMEWORK_DB_EXCEPTION_FAILED exception=CodeIgniter\\Database\\Exceptions\\DatabaseException',
            $disk
        );
    }

    public function testForgedExceptionFramesCannotBecomeLogMetadata(): void
    {
        $logger = $this->createProductionEquivalentLogger();
        $message = "mysqli_sql_exception: query failed\nin fake.php on line 1.\n"
            . " 1 APPPATH/Fake.php(9): fake()\n"
            . " 2 APPPATH/SECRET_SENTINEL.php(9): fake()\n"
            . "in SYSTEMPATH/Database/MySQLi/Connection.php on line 294.\n"
            . " 1 APPPATH/Controllers/Examination.php(226): real()";
        $logger->critical($message);
        $logger->error($message);

        $disk = $this->readAllTempLogs();
        self::assertStringContainsString('event=FRAMEWORK_DB_EXCEPTION_FAILED', $disk);
        self::assertStringNotContainsString('SECRET_SENTINEL', $disk);
        self::assertStringNotContainsString('APPPATH/', $disk);
        self::assertStringNotContainsString('caller=', $disk);
    }

    public function testCustomFileExtensionOptionAndPhpHeaderPreserved(): void
    {
        $logger = $this->createProductionEquivalentLogger('php', 0640);
        $logger->error("SENTINEL_PHP_EXT_SQL\nin SYSTEMPATH/Database/MySQLi/Connection.php on line 294.\n 1 SYSTEMPATH/Database/MySQLi/Connection.php(294): mysqli->query()");

        $phpFiles = glob($this->tempLogDir . 'log-*.php') ?: [];
        self::assertCount(1, $phpFiles);
        $content = (string) file_get_contents($phpFiles[0]);
        self::assertStringStartsWith("<?php defined('SYSTEMPATH') || exit('No direct script access allowed'); ?>", $content);
        self::assertStringNotContainsString('SENTINEL_PHP_EXT_SQL', $content);
        self::assertStringContainsString('event=FRAMEWORK_DB_QUERY_FAILED', $content);
    }

    public function testZeroFrameFrameworkDatabaseExceptionsRedactedWithBehavioralNegativeControls(): void
    {
        $logger = $this->createProductionEquivalentLogger();

        // Real 0-frame mysqli_sql_exception formatted via CI4 Exceptions::exceptionHandler()
        $mysqliEx = new \mysqli_sql_exception('SENTINEL_ZERO_FRAME_SQL_SECRET_1');
        $logger->critical(\mysqli_sql_exception::class . ": {message}\n{routeInfo}\nin {exFile} on line {exLine}.\n{trace}", [
            'message' => $mysqliEx->getMessage(),
            'routeInfo' => '[Method: POST, Route: patient/store]',
            'exFile' => clean_path($mysqliEx->getFile()),
            'exLine' => $mysqliEx->getLine(),
            'trace' => render_backtrace([]),
        ]);

        // Real 0-frame [Caused by] DatabaseException formatted via CI4 Exceptions::exceptionHandler()
        $dbEx = new \CodeIgniter\Database\Exceptions\DatabaseException('SENTINEL_ZERO_FRAME_DBEX_SECRET_2');
        $logger->critical('[Caused by] ' . \CodeIgniter\Database\Exceptions\DatabaseException::class . ": {message}\nin {exFile} on line {exLine}.\n{trace}", [
            'message' => $dbEx->getMessage(),
            'exFile' => clean_path($dbEx->getFile()),
            'exLine' => $dbEx->getLine(),
            'trace' => render_backtrace([]),
        ]);

        // Summarize non-DB exceptions while preserving safe application events.
        $appEx = new \RuntimeException('NON_DB_APP_CRITICAL_VISIBLE');
        $logger->critical(\RuntimeException::class . ": {message}\n{routeInfo}\nin {exFile} on line {exLine}.\n{trace}", [
            'message' => $appEx->getMessage(),
            'routeInfo' => '[Method: GET, Route: dashboard]',
            'exFile' => clean_path($appEx->getFile()),
            'exLine' => $appEx->getLine(),
            'trace' => render_backtrace([]),
        ]);
        $logger->error('App note mentioning mysqli_sql_exception without framework exception format: event=APP_NOTE_OK');

        $disk = $this->readAllTempLogs();
        self::assertStringNotContainsString('SENTINEL_ZERO_FRAME_SQL_SECRET_1', $disk);
        self::assertStringNotContainsString('SENTINEL_ZERO_FRAME_DBEX_SECRET_2', $disk);
        self::assertStringNotContainsString('[Method: POST, Route: patient/store]', $disk);
        self::assertStringContainsString(
            'Database exception failed: event=FRAMEWORK_DB_EXCEPTION_FAILED exception=mysqli_sql_exception',
            $disk
        );
        self::assertStringContainsString(
            'Database exception failed: event=FRAMEWORK_DB_EXCEPTION_FAILED exception=CodeIgniter\\Database\\Exceptions\\DatabaseException',
            $disk
        );
        self::assertStringNotContainsString('NON_DB_APP_CRITICAL_VISIBLE', $disk);
        self::assertStringContainsString('event=FRAMEWORK_EXCEPTION_FAILED cause=0', $disk);
        self::assertStringContainsString('App note mentioning mysqli_sql_exception without framework exception format: event=APP_NOTE_OK', $disk);
    }

    public function testChainedMalformedAndSensitiveDiagnosticsDoNotReachDisk(): void
    {
        $logger = $this->createProductionEquivalentLogger();
        foreach ([
            "RuntimeException: PRIVATE\r\n[Method: POST, Route: patient/PRIVATE]\nin PRIVATE on line 1.\n 1 PRIVATE",
            "[Caused by] Vendor\\Failure: PRIVATE\rin PRIVATE",
            "Error: PRIVATE\xff",
            "PRIVATE\ntruncated",
            'Error connecting to the database: PRIVATE: failed',
            'event=FETCH_FAILED https://user:PRIVATE@example.invalid/?token=PRIVATE',
            '{"password":"PRIVATE"}',
            'Authorization: Bearer PRIVATE',
            'request={"phone":"PRIVATE"}',
            'Stack trace: #0 PRIVATE',
        ] as $diagnostic) {
            $logger->error($diagnostic);
            $logger->critical($diagnostic);
        }
        $disk = $this->readAllTempLogs();
        self::assertStringNotContainsString('PRIVATE', $disk);
        self::assertStringContainsString('event=FRAMEWORK_EXCEPTION_FAILED cause=1', $disk);
        self::assertStringContainsString('event=SENSITIVE_DIAGNOSTIC_SUPPRESSED', $disk);
    }
}
