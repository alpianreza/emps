<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correction_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('request_number', 40)->unique();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('assessment_period_id')->nullable()->constrained('assessment_periods')->restrictOnDelete();
            $table->string('target_table', 60);
            $table->unsignedBigInteger('target_record_id');
            $table->jsonb('proposed_changes');
            $table->text('reason');
            $table->string('status', 30)->default('pending_l1');
            $table->timestamp('applied_at')->nullable();
            $table->string('recalculated_snapshot_hash', 64)->nullable();
            $table->text('decision_notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['employee_id', 'assessment_period_id']);
        });

        Schema::create('approval_workflows', function (Blueprint $table): void {
            $table->id();
            $table->string('approvable_type', 160);
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedSmallInteger('step_order');
            $table->string('required_role', 60);
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 25)->default('waiting');
            $table->text('notes')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->timestamps();

            $table->unique(['approvable_type', 'approvable_id', 'step_order'], 'approval_wf_target_step_uniq');
            $table->index(['required_role', 'status']);
        });

        Schema::create('evidence_attachments', function (Blueprint $table): void {
            $table->id();
            $table->string('attachable_type', 160);
            $table->unsignedBigInteger('attachable_id');
            $table->string('file_path', 500);
            $table->string('original_filename', 255);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('file_size');
            $table->string('sha256_hash', 64);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['attachable_type', 'attachable_id']);
        });

        Schema::create('anomaly_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_period_id')->constrained('assessment_periods')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('anomaly_type', 50);
            $table->string('severity', 20)->default('medium');
            $table->string('fingerprint_key', 120)->unique();
            $table->string('summary', 255);
            $table->jsonb('details_json');
            $table->string('status', 25)->default('open');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();

            $table->index(['assessment_period_id', 'status']);
            $table->index(['severity', 'status']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION epms_guard_evidence_attachments() RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'evidence_attachments bersifat immutable (SHA-256 bukti audit tidak dapat diubah atau dihapus).';
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_guard_evidence_attachments ON evidence_attachments;
CREATE TRIGGER trg_guard_evidence_attachments
BEFORE UPDATE OR DELETE ON evidence_attachments
FOR EACH ROW EXECUTE FUNCTION epms_guard_evidence_attachments();
SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_guard_evidence_attachments ON evidence_attachments;');
            DB::unprepared('DROP FUNCTION IF EXISTS epms_guard_evidence_attachments();');
        }

        Schema::dropIfExists('anomaly_alerts');
        Schema::dropIfExists('evidence_attachments');
        Schema::dropIfExists('approval_workflows');
        Schema::dropIfExists('correction_requests');
    }
};
