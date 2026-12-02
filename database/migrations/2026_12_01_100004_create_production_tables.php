<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 60)->unique();
            $table->string('buyer_name', 120);
            $table->string('style_code', 60);
            $table->string('style_name', 160);
            $table->unsignedInteger('order_qty');
            $table->unsignedInteger('completed_qty')->default(0);
            $table->decimal('difficulty_factor', 6, 4)->default(1.0000);
            $table->date('start_date');
            $table->date('due_date');
            $table->date('completed_date')->nullable();
            $table->string('status', 30)->default('in_progress'); // planned, in_progress, completed, delayed, cancelled
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'due_date']);
            $table->index('style_code');
        });

        Schema::create('production_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->string('operation_code', 50)->unique();
            $table->string('operation_name', 160);
            $table->string('machine_type', 100)->nullable();
            $table->decimal('standard_smv', 10, 4); // Standard Minute Value per unit
            $table->string('difficulty_level', 30)->default('medium'); // easy, medium, hard, critical
            $table->decimal('difficulty_multiplier', 6, 4)->default(1.0000);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['department_id', 'section_id', 'is_active'], 'idx_prod_op_org');
        });

        Schema::create('production_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('production_orders')->restrictOnDelete();
            $table->foreignId('operation_id')->constrained('production_operations')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->date('target_date');
            $table->unsignedInteger('base_target_qty');
            $table->decimal('adjusted_target_qty', 10, 2);
            $table->decimal('smv_used', 10, 4);
            $table->unsignedSmallInteger('working_minutes_planned')->default(480);
            $table->unsignedInteger('version')->default(1);
            $table->text('change_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'target_date'], 'idx_prod_tgt_emp_date');
            $table->index(['production_order_id', 'operation_id', 'target_date'], 'idx_prod_tgt_ord_op');
        });

        Schema::create('production_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained('production_orders')->restrictOnDelete();
            $table->foreignId('operation_id')->constrained('production_operations')->restrictOnDelete();
            $table->foreignId('production_target_id')->nullable()->constrained('production_targets')->nullOnDelete();
            $table->date('record_date');
            $table->unsignedInteger('actual_output');
            $table->unsignedInteger('rework_qty')->default(0);
            $table->decimal('smv_applied', 10, 4);
            $table->decimal('earned_standard_minutes', 12, 4); // actual_output * smv_applied
            $table->decimal('adjusted_target_snapshot', 10, 2); // target calibrated for SMV, difficulty & non-operator downtime
            $table->boolean('sop_compliance_flag')->default(true);
            $table->boolean('order_completed_on_time')->default(true);
            $table->boolean('is_locked')->default(false);
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'record_date'], 'idx_prod_rec_emp_date');
            $table->index(['production_order_id', 'operation_id'], 'idx_prod_rec_ord_op');
        });

        Schema::create('working_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('work_date');
            $table->unsignedSmallInteger('scheduled_minutes')->default(480);
            $table->unsignedSmallInteger('effective_working_minutes')->default(480);
            $table->unsignedSmallInteger('overtime_minutes')->default(0);
            $table->unsignedSmallInteger('idle_non_operator_minutes')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'work_date'], 'uq_work_hours_emp_date');
        });

        Schema::create('downtime_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->foreignId('production_order_id')->nullable()->constrained('production_orders')->restrictOnDelete();
            $table->date('record_date');
            $table->unsignedSmallInteger('downtime_minutes');
            $table->string('category', 40); // machine_breakdown, material_wait, power_outage, style_changeover, quality_hold, operator_caused
            $table->boolean('attributable_to_operator')->default(false);
            $table->text('reason');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'record_date', 'attributable_to_operator'], 'idx_dwn_emp_date_attr');
            $table->index(['section_id', 'record_date'], 'idx_dwn_sec_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('downtime_records');
        Schema::dropIfExists('working_hours');
        Schema::dropIfExists('production_records');
        Schema::dropIfExists('production_targets');
        Schema::dropIfExists('production_operations');
        Schema::dropIfExists('production_orders');
    }
};
