<?php

declare(strict_types=1);

// No framework bootstrap, DB connection or SQL execution.
namespace CodeIgniter\Database {
    abstract class Migration
    {
        public function __construct(protected object $db) {}
    }
}

namespace {
    use App\Database\Migrations\WhatsAppStaffCommands;
    use App\Database\Migrations\WhatsAppStaffLinks;

    if (PHP_SAPI !== 'cli') exit;

    $dir = dirname(__DIR__, 2) . '/app/Database/StagedMigrations/';
    require $dir . '2026-12-18-000002_WhatsAppStaffLinks.php';
    require $dir . '2026-12-18-000003_WhatsAppStaffCommands.php';

    foreach (['WhatsAppStaffLinks', 'WhatsAppStaffCommands'] as $name) {
        if (glob(dirname(__DIR__, 2) . "/app/Database/Migrations/*_$name.php") !== []) {
            throw new RuntimeException("Unexpected automatic discovery of $name");
        }
    }

    function check(bool $ok, string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }

    function capture(string $class, string $table): string
    {
        $recorder = new class {
            public array $queries = [];
            public bool $accept = true;
            public function query(string $sql): bool
            {
                $this->queries[] = $sql;
                return $this->accept;
            }
        };
        $migration = new $class($recorder);
        $migration->up();
        check(count($recorder->queries) === 1, 'One change per migration');
        $ddl = preg_replace('/\s+/', ' ', trim($recorder->queries[0]));
        check(str_starts_with($ddl, "CREATE TABLE $table (") && str_ends_with($ddl, ') ENGINE=InnoDB')
            && !str_contains($ddl, ';'), 'Only additive storage');
        check(!preg_match('/\b(JSON|TEXT|VARCHAR|CASCADE|DROP|DELETE|ALTER|INSERT|UPDATE)\b/i', $ddl),
            'No free text, payloads or existing data changes');
        $recorder->accept = false;
        foreach (['up', 'down'] as $operation) {
            try {
                $migration->$operation();
                throw new LogicException('Failed write or destructive reversal accepted');
            } catch (RuntimeException) {
                check(count($recorder->queries) === 2, 'No retry or rollback DDL');
            }
        }
        $throwing = new class {
            public function query(string $sql): never { throw new LogicException('source fixture'); }
        };
        try {
            (new $class($throwing))->up();
            throw new RuntimeException('DDL exception swallowed');
        } catch (LogicException $error) {
            check($error->getMessage() === 'source fixture', 'Original exception propagated');
        }
        return $ddl;
    }

    $links = capture(WhatsAppStaffLinks::class, 'whatsapp_staff_links');
    $jobs = capture(WhatsAppStaffCommands::class, 'whatsapp_staff_commands');
    foreach ([$links, $jobs] as $ddl) {
        check(str_contains($ddl, 'sender_digest BINARY(32) NOT NULL') && str_contains($ddl, 'clinic_id > 0'),
            'Clinic and keyed sender reference');
    }
    foreach (['PRIMARY KEY (clinic_id, sender_digest)', "state = 'suppressed' OR user_id IS NOT NULL",
        'challenge_expires_at > changed_at', 'challenge_digest IS NULL AND challenge_expires_at IS NULL',
        'revision > 0'] as $rule) {
        check(str_contains($links, $rule), "Missing binding rule $rule");
    }
    foreach (['event_id INT UNSIGNED NOT NULL', 'message_digest BINARY(32) NOT NULL', 'notification_id INT UNSIGNED NULL',
        'UNIQUE KEY staff_message (message_digest)', 'PRIMARY KEY (event_id)', 'UNIQUE KEY staff_reply (notification_id)', 'link_revision > 0',
        'KEY staff_due (status, available_at, event_id)', 'KEY staff_expired_claim (status, claim_until)',
        'claim_until <= expires_at', 'claim_token IS NULL AND claim_until IS NULL',
        "status = 'completed' AND notification_id IS NOT NULL", 'expires_at > created_at'] as $rule) {
        check(str_contains($jobs, $rule), "Missing job rule $rule");
    }
    if (($argv[1] ?? '') === '--fixture') {
        require $dir . '2026-12-18-000001_WhatsAppProviderCalls.php';
        $calls = new class {
            public array $queries = [];
            public function query(string $sql): bool
            {
                $this->queries[] = $sql;
                return true;
            }
        };
        (new App\Database\Migrations\WhatsAppProviderCalls($calls))->up();
        check(count($calls->queries) === 2
            && str_starts_with($calls->queries[0], 'CREATE TABLE whatsapp_provider_calls (')
            && str_ends_with($calls->queries[0], ') ENGINE=InnoDB')
            && !str_contains($calls->queries[0], ';')
            && $calls->queries[1] === 'ALTER TABLE whatsapp_tenant_policies ADD COLUMN quota_history_verified_at DATETIME(6) NULL',
            'Expected staged quota statements');
        echo json_encode([$links, $jobs, ...$calls->queries], JSON_THROW_ON_ERROR);
        exit;
    }
    echo "Staff link and command migration source checks passed (no SQL executed).\n";
}
