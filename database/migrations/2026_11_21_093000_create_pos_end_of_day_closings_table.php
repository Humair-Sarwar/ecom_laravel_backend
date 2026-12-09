<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pos_end_of_day_closings')) {
            Schema::create('pos_end_of_day_closings', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('business_id')->nullable()->index();
                $table->uuid('user_id')->nullable();
                $table->string('user_name')->nullable();
                $table->date('closing_date')->index();
                $table->decimal('actual_cash', 15, 2)->default(0);
                $table->decimal('actual_card', 15, 2)->default(0);
                $table->decimal('actual_bank', 15, 2)->default(0);
                $table->decimal('expected_cash', 15, 2)->default(0);
                $table->decimal('expected_card', 15, 2)->default(0);
                $table->decimal('expected_bank', 15, 2)->default(0);
                $table->decimal('variance_total', 15, 2)->default(0);
                $table->jsonb('summary_snapshot')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_end_of_day_closings');
    }
};
