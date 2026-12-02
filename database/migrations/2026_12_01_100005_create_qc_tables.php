<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('defect_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 140);
            $table->string('severity', 20)->default('major'); // minor, major, critical
            $table->decimal('weight_multiplier', 6, 4)->default(1.0000);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('defect_root_causes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 140);
            $table->string('cause_group', 30); // operator, machine, material, method, previous_process, environment
            $table->boolean('affects_operator_score')->default(false);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['cause_group', 'affects_operator_score'], 'idx_rca_group_affects');
        });

        Schema::create('qc_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained('production_orders')->restrictOnDelete();
            $table->foreignId('operation_id')->constrained('production_operations')->restrictOnDelete();
            $table->date('inspection_date');
            $table->unsignedInteger('inspection_qty');
            $table->unsignedInteger('passed_first_pass_qty');
            $table->unsignedInteger('defect_qty')->default(0);
            $table->unsignedInteger('self_detected_qty')->default(0);
            $table->boolean('quality_compliance_flag')->default(true);
            $table->foreignId('inspector_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_locked')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'inspection_date'], 'idx_qc_insp_emp_date');
            $table->index(['production_order_id', 'operation_id'], 'idx_qc_insp_ord_op');
        });

        Schema::create('defect_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('qc_inspection_id')->constrained('qc_inspections')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('defect_category_id')->constrained('defect_categories')->restrictOnDelete();
            $table->foreignId('root_cause_id')->constrained('defect_root_causes')->restrictOnDelete();
            $table->unsignedInteger('defect_qty');
            $table->boolean('is_repeated_defect')->default(false);
            $table->string('investigation_status', 30)->default('verified'); // verified, under_investigation, reattributed, dismissed
            $table->text('investigation_notes')->nullable();
            $table->foreignId('investigated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('investigated_at')->nullable();
            $table->string('evidence_path', 255)->nullable();
            $table->boolean('affects_operator_score')->default(false);
            $table->timestamps();

            $table->index(['employee_id', 'affects_operator_score'], 'idx_def_emp_affects');
            $table->index('investigation_status');
        });

        Schema::create('rework_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('qc_inspection_id')->nullable()->constrained('qc_inspections')->restrictOnDelete();
            $table->foreignId('defect_record_id')->nullable()->constrained('defect_records')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('root_cause_id')->constrained('defect_root_causes')->restrictOnDelete();
            $table->unsignedInteger('rework_qty');
            $table->unsignedInteger('completed_qty')->default(0);
            $table->date('rework_date');
            $table->boolean('affects_operator_score')->default(false);
            $table->text('notes')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'rework_date', 'affects_operator_score'], 'idx_rwk_emp_date_affects');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rework_records');
        Schema::dropIfExists('defect_records');
        Schema::dropIfExists('qc_inspections');
        Schema::dropIfExists('defect_root_causes');
        Schema::dropIfExists('defect_categories');
    }
};
