<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('db_backups')) {
            Schema::create('db_backups', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('file_name');
                $table->string('disk', 32)->default('local');
                $table->string('file_path');
                $table->string('scope', 20)->default('full'); // full | schema
                $table->string('schema_name', 120)->nullable();
                $table->string('format', 20)->default('sql.gz'); // sql.gz | dump
                $table->unsignedBigInteger('size_bytes')->default(0);
                $table->string('checksum', 64)->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->string('status', 20)->default('running'); // running | completed | failed
                $table->string('trigger_type', 20)->default('manual'); // manual | scheduled
                $table->text('notes')->nullable();
                $table->text('error_message')->nullable();
                $table->uuid('created_by')->nullable();
                $table->string('created_by_name')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
                $table->index(['scope', 'schema_name']);
            });
        }

        if (!Schema::hasTable('db_backup_settings')) {
            Schema::create('db_backup_settings', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->boolean('auto_enabled')->default(false);
                $table->string('frequency', 20)->default('daily'); // daily | weekly
                $table->string('run_time', 10)->default('02:00');
                $table->unsignedInteger('retention_count')->default(10);
                $table->string('default_scope', 20)->default('full');
                $table->string('default_format', 20)->default('sql.gz');
                $table->timestamp('last_run_at')->nullable();
                $table->uuid('updated_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('db_backup_settings');
        Schema::dropIfExists('db_backups');
    }
};
