<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skill_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->string('code', 40)->unique();
            $table->string('name', 150);
            $table->string('skill_type', 30); // operation, machine, quality, technical, administrative
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['department_id', 'section_id', 'skill_type'], 'idx_skill_cat_scope');
        });

        Schema::create('smv_standards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_id')->constrained('production_operations')->restrictOnDelete();
            $table->string('style_code', 60);
            $table->decimal('smv_minutes', 10, 4);
            $table->date('effective_date');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_current')->default(true);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['operation_id', 'style_code', 'version'], 'uq_smv_op_style_ver');
            $table->index(['operation_id', 'is_current'], 'idx_smv_op_current');
        });

        Schema::create('skill_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('skill_category_id')->constrained('skill_categories')->restrictOnDelete();
            $table->foreignId('assessor_id')->constrained('users')->restrictOnDelete();
            $table->date('assessment_date');
            $table->unsignedSmallInteger('previous_level')->default(0); // 0..4 (L0..L4)
            $table->unsignedSmallInteger('new_level'); // 0..4 (L0..L4)
            $table->decimal('previous_score', 6, 2)->default(0.00);
            $table->decimal('new_score', 6, 2);
            $table->string('evidence_path', 255)->nullable();
            $table->string('evidence_original_name', 255)->nullable();
            $table->text('evidence_notes')->nullable();
            $table->string('verification_status', 20)->default('pending'); // pending, verified, rejected
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_notes')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'assessment_date'], 'idx_skill_assess_emp_date');
            $table->index(['employee_id', 'skill_category_id'], 'idx_skill_assess_emp_cat');
            $table->index('verification_status');
        });

        Schema::create('employee_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('skill_category_id')->constrained('skill_categories')->restrictOnDelete();
            $table->unsignedSmallInteger('current_level')->default(0);
            $table->decimal('current_score', 6, 2)->default(0.00);
            $table->foreignId('last_assessment_id')->constrained('skill_assessments')->restrictOnDelete();
            $table->date('last_assessed_at');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'skill_category_id'], 'uq_emp_skill_cat');
            $table->index(['employee_id', 'current_level'], 'idx_emp_skill_level');
        });

        Schema::create('efficiency_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('period_date');
            $table->decimal('earned_minutes', 12, 4);
            $table->decimal('available_minutes', 12, 4);
            $table->decimal('efficiency_pct', 8, 4);
            $table->string('source_reference', 120)->default('ie_time_study');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_locked')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'period_date', 'source_reference'], 'uq_eff_emp_date_src');
            $table->index(['employee_id', 'period_date'], 'idx_eff_emp_date');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION guard_skill_assessments_immutability()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'skill_assessments records are immutable and cannot be deleted';
                    END IF;

                    IF TG_OP = 'UPDATE' THEN
                        IF OLD.employee_id IS DISTINCT FROM NEW.employee_id
                           OR OLD.skill_category_id IS DISTINCT FROM NEW.skill_category_id
                           OR OLD.assessor_id IS DISTINCT FROM NEW.assessor_id
                           OR OLD.assessment_date IS DISTINCT FROM NEW.assessment_date
                           OR OLD.previous_level IS DISTINCT FROM NEW.previous_level
                           OR OLD.new_level IS DISTINCT FROM NEW.new_level
                           OR OLD.previous_score IS DISTINCT FROM NEW.previous_score
                           OR OLD.new_score IS DISTINCT FROM NEW.new_score THEN
                            RAISE EXCEPTION 'skill_assessments core history columns are immutable';
                        END IF;

                        IF OLD.verification_status <> 'pending' AND OLD.verification_status IS DISTINCT FROM NEW.verification_status THEN
                            RAISE EXCEPTION 'skill_assessments verification_status cannot be altered after decision';
                        END IF;
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER trg_guard_skill_assessments
                BEFORE UPDATE OR DELETE ON skill_assessments
                FOR EACH ROW EXECUTE FUNCTION guard_skill_assessments_immutability();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_guard_skill_assessments ON skill_assessments;');
            DB::unprepared('DROP FUNCTION IF EXISTS guard_skill_assessments_immutability();');
        }

        Schema::dropIfExists('efficiency_records');
        Schema::dropIfExists('employee_skills');
        Schema::dropIfExists('skill_assessments');
        Schema::dropIfExists('smv_standards');
        Schema::dropIfExists('skill_categories');
    }
};
