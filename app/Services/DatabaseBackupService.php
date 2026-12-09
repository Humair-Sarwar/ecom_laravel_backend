<?php

namespace App\Services;

use App\Models\Business;
use App\Models\DbBackup;
use App\Models\DbBackupSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class DatabaseBackupService
{
    public function backupDirectory(): string
    {
        $dir = storage_path('app/backups');
        if (!File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }
        return $dir;
    }

    public function resolvePgDumpPath(): ?string
    {
        $configured = trim((string) env('PG_DUMP_PATH', ''));
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        $candidates = [
            '/usr/bin/pg_dump',
            '/usr/local/bin/pg_dump',
            '/opt/homebrew/bin/pg_dump',
        ];

        if (PHP_OS_FAMILY === 'Windows') {
            $windowsGlobs = glob('C:\\Program Files\\PostgreSQL\\*\\bin\\pg_dump.exe') ?: [];
            rsort($windowsGlobs);
            $candidates = array_merge($windowsGlobs, $candidates);
        }

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        $whichCmd = PHP_OS_FAMILY === 'Windows' ? ['where', 'pg_dump'] : ['which', 'pg_dump'];
        $probe = new Process($whichCmd);
        $probe->run();
        if ($probe->isSuccessful()) {
            $lines = preg_split('/\r\n|\r|\n/', trim($probe->getOutput()));
            $first = trim((string) ($lines[0] ?? ''));
            if ($first !== '' && is_file($first)) {
                return $first;
            }
        }

        return null;
    }

    public function listAvailableSchemas(): array
    {
        $rows = DB::connection('pgsql')->select("
            SELECT schema_name
            FROM information_schema.schemata
            WHERE schema_name NOT LIKE 'pg_%'
              AND schema_name <> 'information_schema'
            ORDER BY CASE WHEN schema_name = 'public' THEN 0 ELSE 1 END, schema_name ASC
        ");

        $businessMap = Business::query()
            ->whereNotNull('schema_name')
            ->pluck('name', 'schema_name')
            ->toArray();

        $schemas = [];
        foreach ($rows as $row) {
            $name = (string) $row->schema_name;
            $label = $name === 'public'
                ? 'public (System & Core)'
                : ($businessMap[$name] ?? null ? "{$name} ({$businessMap[$name]})" : $name);

            $schemas[] = [
                'schema_name' => $name,
                'label' => $label,
                'business_name' => $businessMap[$name] ?? null,
            ];
        }

        return $schemas;
    }

    public function getSettings(): DbBackupSetting
    {
        $setting = DbBackupSetting::query()->first();
        if (!$setting) {
            $setting = DbBackupSetting::create([
                'auto_enabled' => false,
                'frequency' => 'daily',
                'run_time' => '02:00',
                'retention_count' => 10,
                'default_scope' => 'full',
                'default_format' => 'sql.gz',
            ]);
        }
        return $setting;
    }

    public function createBackup(array $options = []): DbBackup
    {
        $scope = ($options['scope'] ?? 'full') === 'schema' ? 'schema' : 'full';
        $schemaName = $scope === 'schema' ? trim((string) ($options['schema_name'] ?? '')) : null;
        $format = ($options['format'] ?? 'sql.gz') === 'dump' ? 'dump' : 'sql.gz';
        $triggerType = ($options['trigger_type'] ?? 'manual') === 'scheduled' ? 'scheduled' : 'manual';
        $notes = isset($options['notes']) && trim((string) $options['notes']) !== ''
            ? trim((string) $options['notes'])
            : null;

        if ($scope === 'schema') {
            $validSchemas = array_column($this->listAvailableSchemas(), 'schema_name');
            if (!$schemaName || !in_array($schemaName, $validSchemas, true)) {
                throw new RuntimeException('Selected schema does not exist.');
            }
        }

        $pgDump = $this->resolvePgDumpPath();
        if (!$pgDump) {
            throw new RuntimeException('pg_dump binary was not found on the server. Set PG_DUMP_PATH in .env.');
        }

        $timestamp = now()->format('Ymd_His');
        $scopeSlug = $scope === 'schema' ? preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $schemaName) : 'full';
        $ext = $format === 'dump' ? 'dump' : 'sql.gz';
        $fileName = "backup_{$scopeSlug}_{$timestamp}.{$ext}";
        $relativePath = "backups/{$fileName}";
        $fullPath = $this->backupDirectory() . DIRECTORY_SEPARATOR . $fileName;

        $backup = DbBackup::create([
            'file_name' => $fileName,
            'disk' => 'local',
            'file_path' => $relativePath,
            'scope' => $scope,
            'schema_name' => $schemaName,
            'format' => $format,
            'size_bytes' => 0,
            'status' => 'running',
            'trigger_type' => $triggerType,
            'notes' => $notes,
            'created_by' => $options['created_by'] ?? null,
            'created_by_name' => $options['created_by_name'] ?? 'System',
        ]);

        $startedAt = microtime(true);
        $tempSqlPath = null;

        try {
            $conn = config('database.connections.pgsql');
            $host = (string) ($conn['host'] ?? '127.0.0.1');
            $port = (string) ($conn['port'] ?? '5432');
            $database = (string) ($conn['database'] ?? '');
            $username = (string) ($conn['username'] ?? '');
            $password = (string) ($conn['password'] ?? '');

            $targetDumpFile = $format === 'dump'
                ? $fullPath
                : ($tempSqlPath = $this->backupDirectory() . DIRECTORY_SEPARATOR . "tmp_{$backup->id}.sql");

            $args = [
                $pgDump,
                '--host=' . $host,
                '--port=' . $port,
                '--username=' . $username,
                '--no-password',
                '--no-owner',
                '--no-privileges',
            ];

            if ($format === 'dump') {
                $args[] = '--format=custom';
                $args[] = '--compress=9';
            } else {
                $args[] = '--format=plain';
            }

            if ($scope === 'schema' && $schemaName) {
                $args[] = '--schema=' . $schemaName;
            }

            $args[] = '--file=' . $targetDumpFile;
            $args[] = $database;

            $env = [];
            foreach (array_merge($_SERVER, $_ENV) as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $env[$k] = (string) $v;
                }
            }
            if (PHP_OS_FAMILY === 'Windows' && empty($env['SystemRoot'])) {
                $env['SystemRoot'] = getenv('SystemRoot') ?: 'C:\\Windows';
            }
            $env['PGPASSWORD'] = $password;

            $process = new Process($args, null, $env);
            $process->setTimeout(600);
            $process->run();

            if (!$process->isSuccessful()) {
                $errOut = trim($process->getErrorOutput() . "\n" . $process->getOutput());
                throw new RuntimeException($errOut !== '' ? $errOut : 'pg_dump exited with an error.');
            }

            if ($format === 'sql.gz') {
                $this->gzipFile($targetDumpFile, $fullPath);
                @unlink($targetDumpFile);
                $tempSqlPath = null;
            }

            if (!is_file($fullPath)) {
                throw new RuntimeException('Backup file was not created.');
            }

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $backup->update([
                'size_bytes' => (int) filesize($fullPath),
                'checksum' => hash_file('sha256', $fullPath) ?: null,
                'duration_ms' => $durationMs,
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            $settings = $this->getSettings();
            if ($settings->retention_count > 0) {
                $this->pruneOldBackups((int) $settings->retention_count);
            }

            return $backup->fresh();
        } catch (Throwable $e) {
            if ($tempSqlPath && is_file($tempSqlPath)) {
                @unlink($tempSqlPath);
            }
            if (is_file($fullPath)) {
                @unlink($fullPath);
            }

            $backup->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);

            throw $e;
        }
    }

    public function deleteBackup(DbBackup $backup): void
    {
        $fullPath = storage_path('app/' . ltrim($backup->file_path, '/'));
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
        $backup->delete();
    }

    public function pruneOldBackups(int $keepCount): int
    {
        if ($keepCount <= 0) {
            return 0;
        }

        $oldBackups = DbBackup::query()
            ->where('status', 'completed')
            ->orderByDesc('created_at')
            ->skip($keepCount)
            ->take(500)
            ->get();

        $deleted = 0;
        foreach ($oldBackups as $old) {
            $this->deleteBackup($old);
            $deleted++;
        }

        return $deleted;
    }

    private function gzipFile(string $sourcePath, string $destPath): void
    {
        $in = @fopen($sourcePath, 'rb');
        if (!$in) {
            throw new RuntimeException('Unable to read generated SQL dump.');
        }

        $out = @gzopen($destPath, 'wb9');
        if (!$out) {
            fclose($in);
            throw new RuntimeException('Unable to open compressed backup file for writing.');
        }

        try {
            while (!feof($in)) {
                $chunk = fread($in, 524288);
                if ($chunk === false) {
                    throw new RuntimeException('Failed while reading SQL dump.');
                }
                if ($chunk !== '') {
                    gzwrite($out, $chunk);
                }
            }
        } finally {
            fclose($in);
            gzclose($out);
        }
    }
}
