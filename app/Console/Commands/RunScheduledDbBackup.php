<?php

namespace App\Console\Commands;

use App\Services\DatabaseBackupService;
use Illuminate\Console\Command;
use Throwable;

class RunScheduledDbBackup extends Command
{
    protected $signature = 'db:backup-scheduled {--force : Run even if auto backup is disabled}';
    protected $description = 'Run scheduled PostgreSQL database backup based on system backup settings';

    public function handle(DatabaseBackupService $backupService): int
    {
        $settings = $backupService->getSettings();

        if (!$this->option('force') && !$settings->auto_enabled) {
            $this->info('Scheduled backups are disabled.');
            return self::SUCCESS;
        }

        if (!$this->option('force') && $settings->last_run_at) {
            $minHours = $settings->frequency === 'weekly' ? 167 : 23;
            if ($settings->last_run_at->gt(now()->subHours($minHours))) {
                $this->info('Backup already ran within the configured interval.');
                return self::SUCCESS;
            }
        }

        try {
            $backup = $backupService->createBackup([
                'scope' => $settings->default_scope ?: 'full',
                'format' => $settings->default_format ?: 'sql.gz',
                'trigger_type' => 'scheduled',
                'notes' => 'Automated scheduled backup',
                'created_by_name' => 'Scheduler',
            ]);

            $settings->update(['last_run_at' => now()]);
            $this->info("Scheduled backup created: {$backup->file_name}");
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error("Scheduled backup failed: {$e->getMessage()}");
            return self::FAILURE;
        }
    }
}
