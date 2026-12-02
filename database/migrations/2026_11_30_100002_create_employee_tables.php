<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('employee_code', 30)->unique();
            $table->string('nik', 32)->unique();
            $table->string('full_name', 150);
            $table->string('gender', 1); // L / P
            $table->date('join_date');
            $table->foreignId('department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->foreignId('position_id')->constrained('positions')->restrictOnDelete();
            $table->string('employment_type', 30); // pkwt, pkwtt, probation, daily
            $table->date('contract_start')->nullable();
            $table->date('contract_end')->nullable();
            $table->foreignId('supervisor_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('work_location_id')->constrained('work_locations')->restrictOnDelete();
            $table->string('employment_status', 30)->default('active'); // active, probation, suspended, resigned, terminated, retired
            $table->string('photo_path', 255)->nullable();
            $table->string('email', 150)->nullable()->unique();
            $table->string('phone', 30)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['department_id', 'section_id', 'employment_status'], 'idx_emp_dept_sec_status');
            $table->index(['employment_type', 'contract_end'], 'idx_emp_type_contract_end');
            $table->index('supervisor_id');
            $table->index('full_name');
        });

        Schema::create('employee_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('contract_number', 60)->unique();
            $table->string('contract_type', 30); // probation, pkwt_1, pkwt_2, pkwt_3, pkwtt
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('status', 30)->default('active'); // active, completed, renewed, converted_kartap, terminated
            $table->string('document_path', 255)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
            $table->index(['end_date', 'status']);
        });

        Schema::create('employee_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('movement_type', 40); // hiring, transfer, promotion, demotion, mutation, status_change, contract_renewal, kartap_conversion
            $table->date('effective_date');
            $table->date('end_date')->nullable();

            $table->foreignId('from_department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('to_department_id')->constrained('departments')->restrictOnDelete();
            $table->foreignId('from_section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->foreignId('to_section_id')->nullable()->constrained('sections')->restrictOnDelete();
            $table->foreignId('from_position_id')->nullable()->constrained('positions')->restrictOnDelete();
            $table->foreignId('to_position_id')->constrained('positions')->restrictOnDelete();
            $table->foreignId('from_work_location_id')->nullable()->constrained('work_locations')->restrictOnDelete();
            $table->foreignId('to_work_location_id')->constrained('work_locations')->restrictOnDelete();
            $table->string('from_employment_status', 30)->nullable();
            $table->string('to_employment_status', 30);
            $table->string('from_employment_type', 30)->nullable();
            $table->string('to_employment_type', 30);
            $table->foreignId('from_supervisor_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('to_supervisor_id')->nullable()->constrained('employees')->restrictOnDelete();

            $table->string('decree_number', 80)->nullable();
            $table->text('reason');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'effective_date', 'end_date'], 'idx_mov_emp_period');
            $table->index('movement_type');
        });

        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('document_type', 40); // ktp, kk, ijazah, pkwt, sk_pengangkatan, sertifikat, skck, surat_kesehatan, lainnya
            $table->string('title', 150);
            $table->string('document_number', 80)->nullable();
            $table->string('file_path', 255);
            $table->string('original_filename', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('file_size');
            $table->date('issued_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'document_type']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION epms_guard_employee_movements()
                RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'employee_movements bersifat immutable dan tidak boleh dihapus.';
                    END IF;

                    IF TG_OP = 'UPDATE' THEN
                        IF OLD.end_date IS NULL
                           AND NEW.end_date IS NOT NULL
                           AND NEW.employee_id = OLD.employee_id
                           AND NEW.movement_type = OLD.movement_type
                           AND NEW.effective_date = OLD.effective_date
                           AND NEW.to_department_id = OLD.to_department_id
                           AND NEW.to_section_id IS NOT DISTINCT FROM OLD.to_section_id
                           AND NEW.to_position_id = OLD.to_position_id
                           AND NEW.to_work_location_id = OLD.to_work_location_id
                           AND NEW.to_employment_status = OLD.to_employment_status
                           AND NEW.to_employment_type = OLD.to_employment_type
                           AND NEW.to_supervisor_id IS NOT DISTINCT FROM OLD.to_supervisor_id
                           AND NEW.reason = OLD.reason
                        THEN
                            RETURN NEW;
                        END IF;

                        RAISE EXCEPTION 'Histori employee_movements bersifat immutable dan hanya end_date aktif yang boleh ditutup saat mutasi baru.';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                DROP TRIGGER IF EXISTS trg_guard_employee_movements ON employee_movements;
                CREATE TRIGGER trg_guard_employee_movements
                    BEFORE UPDATE OR DELETE ON employee_movements
                    FOR EACH ROW
                    EXECUTE FUNCTION epms_guard_employee_movements();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_guard_employee_movements ON employee_movements;');
            DB::unprepared('DROP FUNCTION IF EXISTS epms_guard_employee_movements();');
        }

        Schema::dropIfExists('employee_documents');
        Schema::dropIfExists('employee_movements');
        Schema::dropIfExists('employee_contracts');
        Schema::dropIfExists('employees');
    }
};
