<?php

namespace App\Http\Controllers\SystemUser;

use App\Http\Controllers\Controller;
use App\Models\DbBackup;
use App\Services\DatabaseBackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

class DbBackupController extends Controller
{
    public function __construct(private readonly DatabaseBackupService $backupService)
    {
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $scope = trim((string) $request->query('scope', ''));
        $status = trim((string) $request->query('status', ''));
        $perPage = min(50, max(5, (int) $request->query('per_page', 15)));

        $query = DbBackup::query()->orderByDesc('created_at');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('file_name', 'ilike', "%{$search}%")
                    ->orWhere('schema_name', 'ilike', "%{$search}%")
                    ->orWhere('created_by_name', 'ilike', "%{$search}%")
                    ->orWhere('notes', 'ilike', "%{$search}%");
            });
        }

        if (in_array($scope, ['full', 'schema'], true)) {
            $query->where('scope', $scope);
        }

        if (in_array($status, ['running', 'completed', 'failed'], true)) {
            $query->where('status', $status);
        }

        $backups = $query->paginate($perPage);

        $completedQuery = DbBackup::query()->where('status', 'completed');
        $summary = [
            'total_backups' => DbBackup::query()->count(),
            'completed_count' => (clone $completedQuery)->count(),
            'failed_count' => DbBackup::query()->where('status', 'failed')->count(),
            'total_size_bytes' => (int) (clone $completedQuery)->sum('size_bytes'),
            'last_backup' => (clone $completedQuery)->orderByDesc('created_at')->first(),
            'pg_dump_available' => $this->backupService->resolvePgDumpPath() !== null,
        ];

        return response()->json([
            'status' => true,
            'data' => [
                'backups' => $backups,
                'summary' => $summary,
                'schemas' => $this->backupService->listAvailableSchemas(),
                'settings' => $this->backupService->getSettings(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'scope' => 'required|in:full,schema',
            'schema_name' => 'nullable|required_if:scope,schema|string|max:120',
            'format' => 'nullable|in:sql.gz,dump',
            'notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $user = $request->user();

        try {
            $backup = $this->backupService->createBackup([
                'scope' => $request->input('scope', 'full'),
                'schema_name' => $request->input('schema_name'),
                'format' => $request->input('format', 'sql.gz'),
                'notes' => $request->input('notes'),
                'trigger_type' => 'manual',
                'created_by' => $user?->id,
                'created_by_name' => $user?->name ?? $user?->email ?? 'System User',
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Database backup created successfully.',
                'data' => $backup,
            ], 201);
        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'Failed to create database backup.',
            ], 500);
        }
    }

    public function download(string $id)
    {
        $backup = DbBackup::query()->find($id);
        if (!$backup || $backup->status !== 'completed') {
            return response()->json([
                'status' => false,
                'message' => 'Completed backup not found.',
            ], 404);
        }

        $fullPath = storage_path('app/' . ltrim($backup->file_path, '/'));
        if (!is_file($fullPath)) {
            return response()->json([
                'status' => false,
                'message' => 'Backup file is missing from storage.',
            ], 404);
        }

        return response()->download($fullPath, $backup->file_name);
    }

    public function destroy(string $id)
    {
        $backup = DbBackup::query()->find($id);
        if (!$backup) {
            return response()->json([
                'status' => false,
                'message' => 'Backup not found.',
            ], 404);
        }

        $this->backupService->deleteBackup($backup);

        return response()->json([
            'status' => true,
            'message' => 'Backup deleted successfully.',
        ]);
    }

    public function updateSettings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'auto_enabled' => 'required|boolean',
            'frequency' => 'required|in:daily,weekly',
            'run_time' => ['required', 'regex:/^\d{2}:\d{2}$/'],
            'retention_count' => 'required|integer|min:1|max:365',
            'default_scope' => 'required|in:full,schema',
            'default_format' => 'required|in:sql.gz,dump',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $settings = $this->backupService->getSettings();
        $settings->update([
            'auto_enabled' => (bool) $request->input('auto_enabled'),
            'frequency' => $request->input('frequency'),
            'run_time' => $request->input('run_time'),
            'retention_count' => (int) $request->input('retention_count'),
            'default_scope' => $request->input('default_scope'),
            'default_format' => $request->input('default_format'),
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Backup schedule settings updated.',
            'data' => $settings->fresh(),
        ]);
    }
}
