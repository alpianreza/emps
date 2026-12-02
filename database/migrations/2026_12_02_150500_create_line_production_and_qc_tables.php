<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('line_production_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->nullOnDelete();
            $table->foreignId('production_order_id')->nullable()->constrained('production_orders')->nullOnDelete();
            $table->string('style_code', 60)->nullable();
            $table->date('record_date');
            $table->unsignedInteger('target_output');
            $table->unsignedInteger('actual_output');
            $table->unsignedSmallInteger('standard_manpower');
            $table->unsignedSmallInteger('actual_manpower');
            $table->unsignedSmallInteger('standard_working_minutes')->default(480);
            $table->unsignedSmallInteger('actual_working_minutes')->default(480);
            $table->unsignedInteger('rework_qty')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['department_id', 'record_date'], 'idx_line_prod_dept_date');
            $table->index('record_date', 'idx_line_prod_date');
        });

        Schema::create('line_qc_inspections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->nullOnDelete();
            $table->foreignId('production_order_id')->nullable()->constrained('production_orders')->nullOnDelete();
            $table->string('style_code', 60)->nullable();
            $table->date('inspection_date');
            $table->string('stage', 20)->default('endline');
            $table->unsignedInteger('inspection_qty');
            $table->unsignedInteger('defect_qty')->default(0);
            $table->unsignedInteger('rework_qty')->default(0);
            $table->foreignId('defect_category_id')->nullable()->constrained('defect_categories')->nullOnDelete();
            $table->foreignId('inspector_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['department_id', 'inspection_date'], 'idx_line_qc_dept_date');
            $table->index('inspection_date', 'idx_line_qc_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('line_qc_inspections');
        Schema::dropIfExists('line_production_records');
    }
};
