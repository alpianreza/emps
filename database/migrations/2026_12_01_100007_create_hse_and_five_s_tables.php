<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('safety_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inspector_id')->constrained('users')->restrictOnDelete();
            $table->date('inspection_date');
            $table->foreignId('work_location_id')->constrained('work_locations')->restrictOnDelete();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('attribution_scope', 20)->default('area_only'); // individual, area_only
            $table->boolean('ppe_compliant')->default(true);
            $table->boolean('safety_sop_compliant')->default(true);
            $table->unsignedSmallInteger('hazard_reported_count')->default(0);
            $table->jsonb('checklist_results')->default('{}');
            $table->decimal('compliance_score', 6, 2)->default(100.00);
            $table->string('evidence_path', 255)->nullable();
            $table->string('evidence_original_name', 255)->nullable();
            $table->text('findings')->nullable();
            $table->text('corrective_action')->nullable();
            $table->string('status', 20)->default('closed'); // open, in_progress, closed
            $table->boolean('is_locked')->default(false);
            $table->timestamps();

            $table->index(['employee_id', 'inspection_date', 'attribution_scope'], 'idx_safety_insp_emp_date_scope');
            $table->index(['attribution_scope', 'inspection_date'], 'idx_safety_insp_scope_date');
        });

        Schema::create('safety_violations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('violation_date');
            $table->string('violation_type', 30); // ppe, safety_sop, unsafe_act, hazard_unreported
            $table->string('severity', 20)->default('minor'); // minor, major, critical
            $table->decimal('penalty_points', 6, 2)->default(10.00);
            $table->text('description');
            $table->text('corrective_action')->nullable();
            $table->string('evidence_path', 255)->nullable();
            $table->string('evidence_original_name', 255)->nullable();
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('status', 20)->default('reported'); // reported, verified, dismissed
            $table->text('verification_notes')->nullable();
            $table->boolean('is_locked')->default(false);
            $table->timestamps();

            $table->index(['employee_id', 'violation_date', 'status'], 'idx_safety_vio_emp_date_status');
        });

        Schema::create('five_s_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('auditor_id')->constrained('users')->restrictOnDelete();
            $table->date('audit_date');
            $table->foreignId('work_location_id')->constrained('work_locations')->restrictOnDelete();
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('attribution_scope', 20)->default('area_only'); // individual, area_only
            $table->decimal('seiri_score', 6, 2);
            $table->decimal('seiton_score', 6, 2);
            $table->decimal('seiso_score', 6, 2);
            $table->decimal('seiketsu_score', 6, 2);
            $table->decimal('shitsuke_score', 6, 2);
            $table->decimal('total_score', 6, 2);
            $table->jsonb('checklist_json')->default('{}');
            $table->string('evidence_path', 255)->nullable();
            $table->string('evidence_original_name', 255)->nullable();
            $table->text('findings_summary')->nullable();
            $table->text('corrective_action')->nullable();
            $table->string('status', 20)->default('closed'); // open, closed
            $table->boolean('is_locked')->default(false);
            $table->timestamps();

            $table->index(['employee_id', 'audit_date', 'attribution_scope'], 'idx_fives_emp_date_scope');
            $table->index(['attribution_scope', 'audit_date'], 'idx_fives_scope_date');
        });

        Schema::create('audit_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('five_s_audit_id')->constrained('five_s_audits')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('pillar', 20); // seiri, seiton, seiso, seiketsu, shitsuke
            $table->text('finding_description');
            $table->text('corrective_action');
            $table->date('due_date')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('evidence_path', 255)->nullable();
            $table->string('evidence_original_name', 255)->nullable();
            $table->string('status', 20)->default('open'); // open, in_progress, closed, dismissed
            $table->timestamps();

            $table->index(['employee_id', 'status'], 'idx_audit_find_emp_status');
            $table->index('pillar');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_findings');
        Schema::dropIfExists('five_s_audits');
        Schema::dropIfExists('safety_violations');
        Schema::dropIfExists('safety_inspections');
    }
};
