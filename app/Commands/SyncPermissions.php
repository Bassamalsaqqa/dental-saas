<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use App\Services\PermissionSyncService;

class SyncPermissions extends BaseCommand
{
    protected $group       = 'rbac';
    protected $name        = 'rbac:sync';
    protected $description = 'Sync permissions and roles from config to database';

    public function run(array $params)
    {
        CLI::write('🔄 Starting RBAC synchronization...', 'yellow');
        
        $syncService = new PermissionSyncService();
        
        try {
            $this->showStatus('Before sync', $syncService->getSyncStatus());
            $result = $syncService->fullSync();
            CLI::write("New permissions: {$result['permissions_synced']}");
            CLI::write("New roles: {$result['roles_synced']}");
            CLI::write("Missing defaults on existing roles left unassigned: {$result['missing_defaults']}");
            $this->showStatus('After sync', $syncService->getSyncStatus());
        } catch (\Exception $e) {
            CLI::write("❌ Error during synchronization: " . $e->getMessage(), 'red');
            return EXIT_ERROR;
        }
        
        return EXIT_SUCCESS;
    }

    private function showStatus(string $title, array $status): void
    {
        CLI::write($title . ' (system permission keys and global system role slugs only)', 'blue');
        foreach (['permissions', 'roles'] as $type) {
            $configured = $status['config_' . $type];
            $stored = $status['db_' . $type];
            $comparison = $status[$type . '_synced'] ? 'match' : 'differ';
            CLI::write("  {$type}: {$configured} configured, {$stored} stored, identifiers {$comparison}");
            foreach (['missing', 'extra'] as $difference) {
                $keys = $status[$difference . '_' . $type];
                if ($keys) {
                    CLI::write("    {$difference}: " . json_encode($keys), 'yellow');
                }
            }
        }
        CLI::write('Role settings and effective access are not checked.');
    }
}
