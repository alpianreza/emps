<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('work_date');
            $table->string('shift_code', 30)->default('SHIFT-1');
            $table->time('scheduled_start')->default('07:30:00');
            $table->time('scheduled_end')->default('16:30:00');
            $table->unsignedSmallInteger('scheduled_minutes')->default(480); // net working minutes excl. 60m break
            $table->unsignedSmallInteger('break_minutes')->default(60);
            $table->boolean('is_working_day')->default(true);
            $table->string('source', 40)->default('shift_generator');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'work_date'], 'uq_att_sched_emp_date');
            $table->index(['work_date', 'is_working_day']);
        });

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('attendance_date');
            $table->time('clock_in')->nullable();
            $table->time('clock_out')->nullable();
            $table->unsignedSmallInteger('late_minutes')->default(0);
            $table->unsignedSmallInteger('early_leave_minutes')->default(0);
            $table->unsignedSmallInteger('actual_work_minutes')->default(0);
            $table->string('status', 30); // present, late, excused_leave, sick_verified, unexcused_absent, holiday
            $table->string('fingerprint_device_id', 60)->nullable();
            $table->string('source', 40)->default('fingerprint_import'); // fingerprint_import, manual_verified, leave_sync
            $table->jsonb('raw_payload')->nullable();
            $table->boolean('is_locked')->default(false);
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'attendance_date'], 'uq_att_rec_emp_date');
            $table->index(['attendance_date', 'status']);
            $table->index(['employee_id', 'status']);
        });

        Schema::create('leave_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('leave_type', 30); // annual, sick_doctor, maternity, paternity, official_duty, bereavement, unpaid, other
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedSmallInteger('total_days');
            $table->string('approval_status', 30)->default('pending'); // pending, approved, rejected, cancelled
            $table->boolean('is_excused')->default(true);
            $table->string('document_path', 255)->nullable();
            $table->text('reason');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('approval_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'start_date', 'end_date'], 'idx_leave_emp_range');
            $table->index('approval_status');
        });

        Schema::create('disciplinary_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('letter_type', 30); // coaching, sp1, sp2, sp3, regulation_violation, suspension
            $table->string('letter_number', 80)->unique();
            $table->date('issued_date');
            $table->date('valid_until')->nullable();
            $table->string('violation_category', 100);
            $table->text('description');
            $table->string('document_path', 255)->nullable();
            $table->string('status', 30)->default('active'); // active, expired, revoked
            $table->text('revocation_reason')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'status', 'issued_date'], 'idx_disc_emp_status');
            $table->index('letter_type');
        });

        Schema::create('training_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('training_code', 50);
            $table->string('training_name', 160);
            $table->string('category', 30)->default('hrd'); // hrd, sop, hse, technical, five_s
            $table->date('scheduled_date');
            $table->date('completed_date')->nullable();
            $table->boolean('is_mandatory')->default(true);
            $table->string('completion_status', 30)->default('assigned'); // assigned, in_progress, completed, failed, excused
            $table->decimal('score', 6, 2)->nullable();
            $table->string('certificate_path', 255)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'scheduled_date', 'is_mandatory'], 'idx_trn_emp_sched');
            $table->index(['category', 'completion_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_records');
        Schema::dropIfExists('disciplinary_records');
        Schema::dropIfExists('leave_records');
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('attendance_schedules');
    }
};
