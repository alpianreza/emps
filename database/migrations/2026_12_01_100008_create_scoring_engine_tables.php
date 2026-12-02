<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_periods', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 140);
            $table->string('period_type', 20)->default('monthly'); // monthly, quarterly, annual
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('open'); // open, calculating, locked, reopened
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('lock_reason')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reopen_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['start_date', 'end_date'], 'idx_period_dates');
            $table->index('status');
        });

        Schema::create('assessment_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('assessment_period_id')->constrained('assessment_periods')->restrictOnDelete();
            $table->foreignId('assessment_profile_id')->nullable()->constrained('assessment_profiles')->restrictOnDelete();
            $table->foreignId('department_id_at_period')->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id_at_period')->nullable()->constrained('sections')->restrictOnDelete();
            $table->foreignId('position_id_at_period')->constrained('positions')->restrictOnDelete();
            $table->decimal('hrd_score', 8, 4)->nullable();
            $table->decimal('production_score', 8, 4)->nullable();
            $table->decimal('qc_score', 8, 4)->nullable();
            $table->decimal('ie_score', 8, 4)->nullable();
            $table->decimal('hse_score', 8, 4)->nullable();
            $table->decimal('five_s_score', 8, 4)->nullable();
            $table->decimal('final_score', 8, 4)->nullable();
            $table->string('completeness_status', 30)->default('pending_assessment'); // complete, pending_assessment
            $table->jsonb('missing_sources')->default('[]');
            $table->jsonb('applied_weights_json')->default('{}');
            $table->timestamp('calculated_at');
            $table->string('calculation_run_id', 64);
            $table->foreignId('calculated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'assessment_period_id'], 'uq_result_emp_period');
            $table->index(['assessment_period_id', 'completeness_status'], 'idx_result_period_complete');
            $table->index(['assessment_period_id', 'final_score'], 'idx_result_period_score');
        });

        Schema::create('assessment_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_result_id')->constrained('assessment_results')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('assessment_period_id')->constrained('assessment_periods')->restrictOnDelete();
            $table->string('calculation_run_id', 64);
            $table->unsignedInteger('version_number')->default(1);
            $table->jsonb('formula_versions_json')->default('{}');
            $table->jsonb('source_metrics_json')->default('{}');
            $table->jsonb('indicator_breakdown_json')->default('{}');
            $table->jsonb('weights_snapshot_json')->default('{}');
            $table->decimal('final_score_snapshot', 8, 4)->nullable();
            $table->string('completeness_status', 30);
            $table->string('snapshot_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['assessment_result_id', 'version_number'], 'uq_snapshot_result_ver');
            $table->index(['employee_id', 'assessment_period_id'], 'idx_snapshot_emp_period');
            $table->index('snapshot_hash');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_assessment_snapshots_immutability()
                RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'assessment_snapshots records are strictly immutable and cannot be updated or deleted';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER trg_guard_assessment_snapshots
                BEFORE UPDATE OR DELETE ON assessment_snapshots
                FOR EACH ROW EXECUTE FUNCTION guard_assessment_snapshots_immutability();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_guard_assessment_snapshots ON assessment_snapshots;');
            DB::unprepared('DROP FUNCTION IF EXISTS guard_assessment_snapshots_immutability();');
        }

        Schema::dropIfExists('assessment_snapshots');
        Schema::dropIfExists('assessment_results');
        Schema::dropIfExists('assessment_periods');
    }
};
