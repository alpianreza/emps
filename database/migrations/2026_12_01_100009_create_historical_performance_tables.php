<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_performance_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->unsignedSmallInteger('year_index'); // 1, 2, 3, 4...
            $table->unsignedSmallInteger('assessment_year'); // e.g. 2024, 2025, 2026
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedSmallInteger('periods_count')->default(1);
            $table->decimal('average_score', 8, 4);
            $table->decimal('applied_weight_pct', 6, 2);
            $table->decimal('weighted_contribution', 8, 4);
            $table->decimal('cumulative_score', 8, 4);
            $table->string('trend_direction', 25)->default('insufficient_data'); // improving, stable, declining, insufficient_data
            $table->jsonb('positions_held_json')->default('[]');
            $table->jsonb('source_breakdown_json')->default('{}');
            $table->timestamp('synced_at');
            $table->timestamps();

            $table->unique(['employee_id', 'assessment_year'], 'uq_emp_perf_hist_year');
            $table->index(['employee_id', 'year_index'], 'idx_emp_perf_hist_idx');
            $table->index('trend_direction');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_performance_history');
    }
};
