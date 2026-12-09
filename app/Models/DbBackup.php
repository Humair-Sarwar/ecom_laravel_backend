<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DbBackup extends Model
{
    use HasUuids;

    protected $table = 'db_backups';

    protected $fillable = [
        'file_name',
        'disk',
        'file_path',
        'scope',
        'schema_name',
        'format',
        'size_bytes',
        'checksum',
        'duration_ms',
        'status',
        'trigger_type',
        'notes',
        'error_message',
        'created_by',
        'created_by_name',
        'completed_at',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'duration_ms' => 'integer',
        'completed_at' => 'datetime',
    ];
}
