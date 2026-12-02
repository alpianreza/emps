<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kartap_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('assessment_period_id')->constrained('assessment_periods')->restrictOnDelete();
            $table->decimal('latest_period_score', 8, 4)->nullable();
            $table->decimal('cumulative_score', 8, 4)->nullable();
            $table->unsignedSmallInteger('years_evaluated')->default(0);
            $table->unsignedInteger('tenure_months')->default(0);
            $table->string('score_category', 40)->default('pending_data');
            $table->boolean('is_data_complete')->default(false);
            $table->boolean('eligibility_passed')->default(false);
            $table->jsonb('eligibility_checks_json')->default('[]');
            $table->string('system_recommendation', 40)->default('blocked_incomplete_data');
            $table->string('management_decision', 40)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_notes')->nullable();
            $table->string('decree_number', 80)->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'assessment_period_id'], 'uq_perm_rec_emp_period');
            $table->index(['assessment_period_id', 'system_recommendation'], 'idx_perm_rec_period_sys');
            $table->index(['assessment_period_id', 'management_decision'], 'idx_perm_rec_period_dec');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kartap_recommendations');
    }
};
