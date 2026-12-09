<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addInSchema = function (string $schemaName): void {
            DB::statement("SET search_path TO \"{$schemaName}\", public");
            if (Schema::hasTable('products') && !Schema::hasColumn('products', 'specs')) {
                Schema::table('products', function (Blueprint $table) {
                    $table->jsonb('specs')->nullable();
                });
            }
        };

        $addInSchema('public');

        $schemas = DB::select("
            SELECT schema_name
            FROM information_schema.schemata
            WHERE schema_name NOT IN ('public', 'information_schema')
              AND schema_name NOT LIKE 'pg_%'
        ");

        foreach ($schemas as $row) {
            if (!empty($row->schema_name)) {
                $addInSchema($row->schema_name);
            }
        }

        DB::statement('SET search_path TO public');
    }

    public function down(): void
    {
        $dropInSchema = function (string $schemaName): void {
            DB::statement("SET search_path TO \"{$schemaName}\", public");
            if (Schema::hasTable('products') && Schema::hasColumn('products', 'specs')) {
                Schema::table('products', function (Blueprint $table) {
                    $table->dropColumn('specs');
                });
            }
        };

        $schemas = DB::select("
            SELECT schema_name
            FROM information_schema.schemata
            WHERE schema_name NOT IN ('public', 'information_schema')
              AND schema_name NOT LIKE 'pg_%'
        ");

        foreach ($schemas as $row) {
            if (!empty($row->schema_name)) {
                $dropInSchema($row->schema_name);
            }
        }

        $dropInSchema('public');
        DB::statement('SET search_path TO public');
    }
};
