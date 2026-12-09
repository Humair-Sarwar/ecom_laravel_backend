<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $createInSchema = function (string $schemaName): void {
            DB::statement("SET search_path TO \"{$schemaName}\", public");
            if (!Schema::hasTable('product_barcodes')) {
                Schema::create('product_barcodes', function (Blueprint $table) {
                    $table->uuid('id')->primary();
                    $table->uuid('product_id')->index();
                    $table->uuid('business_id')->nullable()->index();
                    $table->string('barcode', 150)->index();
                    $table->boolean('is_default')->default(false);
                    $table->timestamps();
                });
            }
        };

        $createInSchema('public');

        $schemas = DB::select("
            SELECT schema_name
            FROM information_schema.schemata
            WHERE schema_name NOT IN ('public', 'information_schema')
              AND schema_name NOT LIKE 'pg_%'
        ");

        foreach ($schemas as $row) {
            if (!empty($row->schema_name)) {
                $createInSchema($row->schema_name);
            }
        }

        DB::statement('SET search_path TO public');
    }

    public function down(): void
    {
        $dropInSchema = function (string $schemaName): void {
            DB::statement("SET search_path TO \"{$schemaName}\", public");
            Schema::dropIfExists('product_barcodes');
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
