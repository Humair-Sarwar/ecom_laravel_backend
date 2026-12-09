<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_orders') && !Schema::hasColumn('pos_orders', 'order_discount_amount')) {
            Schema::table('pos_orders', function (Blueprint $table) {
                $table->decimal('order_discount_amount', 15, 2)->default(0.00)->after('discount_amount');
            });
        }

        $schemas = collect(DB::select("
            SELECT schema_name
            FROM information_schema.schemata
            WHERE schema_name NOT IN ('information_schema', 'pg_catalog', 'pg_toast', 'public')
              AND schema_name NOT LIKE 'pg_%'
        "))->pluck('schema_name')->toArray();

        foreach ($schemas as $schemaName) {
            $tableExists = DB::selectOne("
                SELECT table_name
                FROM information_schema.tables
                WHERE table_schema = ? AND table_name = 'pos_orders'
            ", [$schemaName]);

            if ($tableExists) {
                $hasCol = DB::selectOne("
                    SELECT column_name
                    FROM information_schema.columns
                    WHERE table_schema = ? AND table_name = 'pos_orders' AND column_name = 'order_discount_amount'
                ", [$schemaName]);

                if (!$hasCol) {
                    DB::statement("ALTER TABLE \"{$schemaName}\".\"pos_orders\" ADD COLUMN \"order_discount_amount\" numeric(15,2) NOT NULL DEFAULT 0.00");
                }
            }
        }
    }

    public function down(): void
    {
        // Non-destructive
    }
};
