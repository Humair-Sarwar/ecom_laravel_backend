<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DbBackupSetting extends Model
{
    use HasUuids;

    protected $table = 'db_backup_settings';

    protected $fillable = [
        'auto_enabled',
        'frequency',
        'run_time',
        'retention_count',
        'default_scope',
        'default_format',
        'last_run_at',
        'updated_by',
    ];

    protected $casts = [
        'auto_enabled' => 'boolean',
        'retention_count' => 'integer',
        'last_run_at' => 'datetime',
    ];
}
