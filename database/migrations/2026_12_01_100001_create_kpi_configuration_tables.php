<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 150);
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->foreignId('position_id')->nullable()->constrained('positions')->restrictOnDelete();
            $table->string('job_family', 40);
            $table->text('description')->nullable();
            $table->date('effective_date');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['job_family', 'is_active', 'effective_date'], 'idx_prof_family_active');
            $table->index(['department_id', 'section_id', 'position_id'], 'idx_prof_org');
        });

        Schema::create('assessment_weights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_profile_id')->constrained('assessment_profiles')->restrictOnDelete();
            $table->string('source_module', 30); // hrd, production, qc, ie, hse, five_s
            $table->decimal('weight_pct', 6, 2);
            $table->boolean('is_required')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->date('effective_date');
            $table->boolean('is_active')->default(true);
            $table->text('change_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['assessment_profile_id', 'source_module', 'version'], 'uq_weight_profile_src_ver');
            $table->index(['assessment_profile_id', 'is_active'], 'idx_weight_profile_active');
        });

        Schema::create('assessment_indicators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_profile_id')->constrained('assessment_profiles')->restrictOnDelete();
            $table->string('source_module', 30); // hrd, production, qc, ie, hse, five_s
            $table->string('code', 60);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->string('data_source', 150);
            $table->decimal('weight_pct', 6, 2);
            $table->decimal('min_score', 6, 2)->default(0.00);
            $table->decimal('max_score', 6, 2)->default(100.00);
            $table->foreignId('applicable_position_id')->nullable()->constrained('positions')->restrictOnDelete();
            $table->date('effective_date');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['assessment_profile_id', 'code', 'version'], 'uq_ind_profile_code_ver');
            $table->index(['assessment_profile_id', 'source_module', 'is_active'], 'idx_ind_profile_src_active');
        });

        Schema::create('assessment_formulas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_indicator_id')->constrained('assessment_indicators')->restrictOnDelete();
            $table->string('formula_type', 40); // percentage, target_achievement, defect_rate, productivity, skill_based, threshold, weighted_average, historical_weighted
            $table->text('formula_expression');
            $table->jsonb('parameters_json')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->date('effective_date');
            $table->boolean('is_current')->default(true);
            $table->text('change_notes');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['assessment_indicator_id', 'version'], 'uq_formula_ind_ver');
            $table->index(['assessment_indicator_id', 'is_current', 'effective_date'], 'idx_formula_ind_curr');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION epms_guard_assessment_formulas()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'assessment_formulas bersifat immutable (version history tidak boleh dihapus).';
                    END IF;

                    IF TG_OP = 'UPDATE' THEN
                        IF OLD.is_current = TRUE
                           AND NEW.is_current = FALSE
                           AND NEW.assessment_indicator_id = OLD.assessment_indicator_id
                           AND NEW.formula_type = OLD.formula_type
                           AND NEW.formula_expression = OLD.formula_expression
                           AND NEW.parameters_json IS NOT DISTINCT FROM OLD.parameters_json
                           AND NEW.version = OLD.version
                           AND NEW.effective_date = OLD.effective_date
                           AND NEW.change_notes = OLD.change_notes
                        THEN
                            RETURN NEW;
                        END IF;

                        RAISE EXCEPTION 'assessment_formulas bersifat immutable; buat versi formula baru alih-alih mengubah versi lama.';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                DROP TRIGGER IF EXISTS trg_guard_assessment_formulas ON assessment_formulas;
                CREATE TRIGGER trg_guard_assessment_formulas
                    BEFORE UPDATE OR DELETE ON assessment_formulas
                    FOR EACH ROW
                    EXECUTE FUNCTION epms_guard_assessment_formulas();

                CREATE OR REPLACE FUNCTION epms_guard_assessment_weights()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'assessment_weights bersifat immutable (histori bobot tidak boleh dihapus).';
                    END IF;

                    IF TG_OP = 'UPDATE' THEN
                        IF OLD.is_active = TRUE
                           AND NEW.is_active = FALSE
                           AND NEW.assessment_profile_id = OLD.assessment_profile_id
                           AND NEW.source_module = OLD.source_module
                           AND NEW.weight_pct = OLD.weight_pct
                           AND NEW.is_required = OLD.is_required
                           AND NEW.version = OLD.version
                           AND NEW.effective_date = OLD.effective_date
                        THEN
                            RETURN NEW;
                        END IF;

                        RAISE EXCEPTION 'assessment_weights bersifat immutable; buat versi bobot baru agar histori penilaian lama tidak berubah.';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                DROP TRIGGER IF EXISTS trg_guard_assessment_weights ON assessment_weights;
                CREATE TRIGGER trg_guard_assessment_weights
                    BEFORE UPDATE OR DELETE ON assessment_weights
                    FOR EACH ROW
                    EXECUTE FUNCTION epms_guard_assessment_weights();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_guard_assessment_weights ON assessment_weights;');
            DB::unprepared('DROP FUNCTION IF EXISTS epms_guard_assessment_weights();');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_guard_assessment_formulas ON assessment_formulas;');
            DB::unprepared('DROP FUNCTION IF EXISTS epms_guard_assessment_formulas();');
        }

        Schema::dropIfExists('assessment_formulas');
        Schema::dropIfExists('assessment_indicators');
        Schema::dropIfExists('assessment_weights');
        Schema::dropIfExists('assessment_profiles');
    }
};
