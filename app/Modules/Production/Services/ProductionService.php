<?php

namespace App\Modules\Production\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Enums\ProductionOrderStatus;
use App\Modules\Production\Models\DowntimeRecord;
use App\Modules\Production\Models\LineProductionRecord;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Models\ProductionTarget;
use App\Modules\Production\Models\WorkingHour;
use App\Modules\Scoring\Services\PeriodLockGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductionService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly ?PeriodLockGuard $periodLockGuard = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveOrder(?ProductionOrder $order, array $data, ?int $actorId = null): ProductionOrder
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($order, $data, $actorId): ProductionOrder {
            $old = $order?->only(['order_number', 'buyer_name', 'style_code', 'style_name', 'order_qty', 'difficulty_factor', 'start_date', 'due_date', 'status']);
            $isNew = $order === null;

            $status = isset($data['status'])
                ? ($data['status'] instanceof ProductionOrderStatus ? $data['status'] : ProductionOrderStatus::from((string) $data['status']))
                : ProductionOrderStatus::IN_PROGRESS;

            $model = $order ?? new ProductionOrder(['created_by' => $actorId]);
            $model->fill([
                'order_number' => strtoupper(trim((string) $data['order_number'])),
                'buyer_name' => trim((string) $data['buyer_name']),
                'style_code' => strtoupper(trim((string) $data['style_code'])),
                'style_name' => trim((string) $data['style_name']),
                'order_qty' => (int) $data['order_qty'],
                'completed_qty' => (int) ($data['completed_qty'] ?? ($order?->completed_qty ?? 0)),
                'difficulty_factor' => number_format((float) ($data['difficulty_factor'] ?? 1.0), 4, '.', ''),
                'start_date' => $data['start_date'],
                'due_date' => $data['due_date'],
                'completed_date' => ! empty($data['completed_date']) ? $data['completed_date'] : ($status === ProductionOrderStatus::COMPLETED ? now()->toDateString() : null),
                'status' => $status,
            ]);
            $model->save();

            $this->auditLogService->record(
                action: $isNew ? 'production_order_created' : 'production_order_updated',
                auditable: $model,
                oldValues: $old,
                newValues: $model->only(['order_number', 'buyer_name', 'style_code', 'order_qty', 'difficulty_factor', 'status']),
                reason: $data['notes'] ?? 'Pengelolaan Production Order',
                userId: $actorId,
            );

            return $model;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveOperation(?ProductionOperation $operation, array $data, ?int $actorId = null): ProductionOperation
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($operation, $data, $actorId): ProductionOperation {
            $old = $operation?->only(['operation_code', 'operation_name', 'standard_smv', 'difficulty_level', 'difficulty_multiplier', 'is_active']);
            $isNew = $operation === null;

            $diffLevel = isset($data['difficulty_level'])
                ? ($data['difficulty_level'] instanceof OperationDifficulty ? $data['difficulty_level'] : OperationDifficulty::from((string) $data['difficulty_level']))
                : OperationDifficulty::MEDIUM;

            $multiplier = isset($data['difficulty_multiplier']) && $data['difficulty_multiplier'] !== ''
                ? number_format((float) $data['difficulty_multiplier'], 4, '.', '')
                : $diffLevel->defaultMultiplier();

            $model = $operation ?? new ProductionOperation;
            $model->fill([
                'department_id' => (int) $data['department_id'],
                'section_id' => ! empty($data['section_id']) ? (int) $data['section_id'] : null,
                'operation_code' => strtoupper(trim((string) $data['operation_code'])),
                'operation_name' => trim((string) $data['operation_name']),
                'machine_type' => ! empty($data['machine_type']) ? trim((string) $data['machine_type']) : null,
                'standard_smv' => number_format((float) $data['standard_smv'], 4, '.', ''),
                'difficulty_level' => $diffLevel,
                'difficulty_multiplier' => $multiplier,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $model->save();

            $this->auditLogService->record(
                action: $isNew ? 'production_operation_created' : 'production_operation_updated',
                auditable: $model,
                oldValues: $old,
                newValues: $model->only(['operation_code', 'operation_name', 'standard_smv', 'difficulty_level', 'difficulty_multiplier']),
                reason: 'Pengelolaan standar operasi & SMV produksi',
                userId: $actorId,
            );

            return $model;
        });
    }

    /**
     * Record downtime with strict operator vs non-operator attribution fairness.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordDowntime(array $data, ?int $actorId = null): DowntimeRecord
    {
        $actorId ??= Auth::id();
        $date = Carbon::parse($data['record_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'record_date');

        $minutes = (int) $data['downtime_minutes'];
        if ($minutes <= 0 || $minutes > 1440) {
            throw ValidationException::withMessages([
                'downtime_minutes' => 'Durasi downtime harus berada di antara 1 hingga 1440 menit.',
            ]);
        }

        $employeeId = ! empty($data['employee_id']) ? (int) $data['employee_id'] : null;
        $sectionId = ! empty($data['section_id']) ? (int) $data['section_id'] : null;

        if ($employeeId !== null) {
            $employee = Employee::query()->find($employeeId);
            if (! $employee) {
                throw ValidationException::withMessages([
                    'employee_id' => 'Karyawan tidak ditemukan untuk pencatatan downtime.',
                ]);
            }
            if ($sectionId !== null && $employee->section_id !== null && $sectionId !== (int) $employee->section_id) {
                throw ValidationException::withMessages([
                    'section_id' => 'Section downtime tidak sesuai dengan section karyawan yang dipilih.',
                ]);
            }
            $sectionId ??= $employee->section_id;
        } elseif ($sectionId !== null && ! Section::query()->whereKey($sectionId)->exists()) {
            throw ValidationException::withMessages([
                'section_id' => 'Section downtime tidak ditemukan.',
            ]);
        }

        return DB::transaction(function () use ($data, $date, $minutes, $employeeId, $sectionId, $actorId): DowntimeRecord {
            $category = $data['category'] instanceof DowntimeCategory
                ? $data['category']
                : DowntimeCategory::from((string) $data['category']);

            $attributable = array_key_exists('attributable_to_operator', $data)
                ? (bool) $data['attributable_to_operator']
                : $category->isAttributableToOperator();

            $record = DowntimeRecord::query()->create([
                'employee_id' => $employeeId,
                'section_id' => $sectionId,
                'production_order_id' => ! empty($data['production_order_id']) ? (int) $data['production_order_id'] : null,
                'record_date' => $date,
                'downtime_minutes' => $minutes,
                'category' => $category,
                'attributable_to_operator' => $attributable,
                'reason' => trim((string) $data['reason']),
                'verified_by' => $actorId,
            ]);

            $this->auditLogService->record(
                action: 'production_downtime_recorded',
                auditable: $record,
                newValues: $record->only(['employee_id', 'section_id', 'record_date', 'downtime_minutes', 'category', 'attributable_to_operator']),
                reason: $record->reason,
                userId: $actorId,
            );

            return $record;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordWorkingHour(Employee $employee, array $data, ?int $actorId = null): WorkingHour
    {
        $actorId ??= Auth::id();
        $date = Carbon::parse($data['work_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'work_date');

        $scheduledMinutes = (int) ($data['scheduled_minutes'] ?? 480);
        $effectiveMinutes = (int) ($data['effective_working_minutes'] ?? 480);
        $overtimeMinutes = (int) ($data['overtime_minutes'] ?? 0);
        $idleNonOpMinutes = (int) ($data['idle_non_operator_minutes'] ?? 0);

        if ($scheduledMinutes <= 0 || $effectiveMinutes <= 0 || $effectiveMinutes > 1440) {
            throw ValidationException::withMessages([
                'effective_working_minutes' => 'Jam kerja efektif harus berada di antara 1 hingga 1440 menit.',
            ]);
        }
        if ($overtimeMinutes < 0 || $overtimeMinutes > 720) {
            throw ValidationException::withMessages([
                'overtime_minutes' => 'Durasi lembur harus berada di antara 0 hingga 720 menit.',
            ]);
        }
        if ($idleNonOpMinutes < 0 || $idleNonOpMinutes > 1440) {
            throw ValidationException::withMessages([
                'idle_non_operator_minutes' => 'Durasi idle non-operator tidak valid.',
            ]);
        }

        return DB::transaction(function () use ($employee, $date, $data, $scheduledMinutes, $effectiveMinutes, $overtimeMinutes, $idleNonOpMinutes, $actorId): WorkingHour {
            $wh = WorkingHour::query()->updateOrCreate(
                ['employee_id' => $employee->id, 'work_date' => $date],
                [
                    'scheduled_minutes' => $scheduledMinutes,
                    'effective_working_minutes' => $effectiveMinutes,
                    'overtime_minutes' => $overtimeMinutes,
                    'idle_non_operator_minutes' => $idleNonOpMinutes,
                    'notes' => $data['notes'] ?? null,
                    'recorded_by' => $actorId,
                ]
            );

            $this->auditLogService->record(
                action: 'production_working_hours_recorded',
                auditable: $wh,
                newValues: $wh->only(['employee_id', 'work_date', 'scheduled_minutes', 'effective_working_minutes', 'overtime_minutes', 'idle_non_operator_minutes']),
                reason: $data['notes'] ?? 'Pencatatan jam kerja efektif produksi',
                userId: $actorId,
            );

            return $wh;
        });
    }

    /**
     * Record actual daily production output with automatic SMV-calibrated Earned Standard Minutes
     * and non-operator downtime adjusted target calculation.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordProductionOutput(Employee $employee, array $data, ?int $actorId = null): ProductionRecord
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $actorId): ProductionRecord {
            $date = Carbon::parse($data['record_date'])->toDateString();
            ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'record_date');
            $order = ProductionOrder::query()->findOrFail((int) $data['production_order_id']);
            $operation = ProductionOperation::query()->findOrFail((int) $data['operation_id']);

            $actualOutput = (int) $data['actual_output'];
            $reworkQty = (int) ($data['rework_qty'] ?? 0);

            if ($actualOutput < 0 || $reworkQty < 0) {
                throw ValidationException::withMessages([
                    'actual_output' => 'Output aktual dan jumlah rework tidak boleh bernilai negatif.',
                ]);
            }

            if ($reworkQty > $actualOutput && $actualOutput > 0) {
                throw ValidationException::withMessages([
                    'rework_qty' => 'Jumlah rework tidak boleh melebihi output aktual.',
                ]);
            }

            // Effective SMV = Operation Standard SMV × Order Difficulty Factor
            $smvApplied = isset($data['smv_applied']) && $data['smv_applied'] !== ''
                ? number_format((float) $data['smv_applied'], 4, '.', '')
                : bcmul((string) $operation->standard_smv, (string) $order->difficulty_factor, 4);

            if (bccomp($smvApplied, '0.0000', 4) <= 0) {
                throw ValidationException::withMessages([
                    'operation_id' => 'SMV operasi harus lebih besar dari nol.',
                ]);
            }

            // Ensure working_hours row exists for the day with valid bounds
            $workingMinutes = (int) ($data['effective_working_minutes'] ?? 480);
            if ($workingMinutes <= 0 || $workingMinutes > 1440) {
                throw ValidationException::withMessages([
                    'effective_working_minutes' => 'Jam kerja efektif harus berada di antara 1 hingga 1440 menit.',
                ]);
            }
            $wh = WorkingHour::query()->firstOrCreate(
                ['employee_id' => $employee->id, 'work_date' => $date],
                [
                    'scheduled_minutes' => 480,
                    'effective_working_minutes' => $workingMinutes,
                    'overtime_minutes' => 0,
                    'idle_non_operator_minutes' => 0,
                    'recorded_by' => $actorId,
                ]
            );

            $totalWorkingMinutes = $wh->effective_working_minutes + $wh->overtime_minutes;

            // Earned Standard Minutes = Actual Output × SMV Applied (bcmath exact)
            $earnedMinutes = bcmul((string) $actualOutput, $smvApplied, 4);

            // Target Snapshot calibrated purely to recorded working minutes (regular + overtime) & SMV
            // Downtime records remain stored as operational logs only and NEVER alter scoring targets.
            $adjustedTarget = isset($data['adjusted_target_qty']) && $data['adjusted_target_qty'] !== ''
                ? number_format((float) $data['adjusted_target_qty'], 2, '.', '')
                : bcdiv((string) $totalWorkingMinutes, $smvApplied, 2);

            $baseTargetQty = max(1, (int) round((float) bcdiv((string) $totalWorkingMinutes, $smvApplied, 2)));

            $target = ProductionTarget::query()->create([
                'production_order_id' => $order->id,
                'operation_id' => $operation->id,
                'employee_id' => $employee->id,
                'section_id' => $employee->section_id,
                'target_date' => $date,
                'base_target_qty' => $baseTargetQty,
                'adjusted_target_qty' => $adjustedTarget,
                'smv_used' => $smvApplied,
                'working_minutes_planned' => $totalWorkingMinutes,
                'version' => 1,
                'change_reason' => 'Target standar berbasis SMV, jam kerja aktual, & faktor kesulitan style',
                'created_by' => $actorId,
            ]);

            $record = ProductionRecord::query()->create([
                'employee_id' => $employee->id,
                'production_order_id' => $order->id,
                'operation_id' => $operation->id,
                'production_target_id' => $target->id,
                'record_date' => $date,
                'actual_output' => $actualOutput,
                'rework_qty' => $reworkQty,
                'smv_applied' => $smvApplied,
                'earned_standard_minutes' => $earnedMinutes,
                'adjusted_target_snapshot' => $adjustedTarget,
                'sop_compliance_flag' => (bool) ($data['sop_compliance_flag'] ?? true),
                'order_completed_on_time' => (bool) ($data['order_completed_on_time'] ?? true),
                'is_locked' => false,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => $actorId,
            ]);

            $order->increment('completed_qty', $actualOutput);

            $this->auditLogService->record(
                action: 'production_output_recorded',
                auditable: $record,
                newValues: $record->only([
                    'employee_id', 'production_order_id', 'operation_id', 'record_date',
                    'actual_output', 'rework_qty', 'smv_applied', 'earned_standard_minutes', 'adjusted_target_snapshot',
                ]),
                reason: $data['notes'] ?? 'Pencatatan output produksi harian berbasis SMV',
                userId: $actorId,
            );

            return $record->load(['order', 'operation', 'target']);
        });
    }

    /**
     * Record daily Line / Department production output (Mode Per-Line Non-SMV).
     *
     * @param  array<string, mixed>  $data
     */
    public function recordLineProduction(array $data, ?int $actorId = null): LineProductionRecord
    {
        $actorId ??= Auth::id();
        $date = Carbon::parse((string) $data['record_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'record_date');

        $department = Department::query()->findOrFail((int) $data['department_id']);
        $targetOutput = (int) $data['target_output'];
        $actualOutput = (int) $data['actual_output'];
        $stdManpower = (int) $data['standard_manpower'];
        $actManpower = (int) $data['actual_manpower'];
        $stdMinutes = (int) ($data['standard_working_minutes'] ?? 480);
        $actMinutes = (int) ($data['actual_working_minutes'] ?? 480);
        $reworkQty = (int) ($data['rework_qty'] ?? 0);

        if ($targetOutput <= 0) {
            throw ValidationException::withMessages([
                'target_output' => 'Target produksi line harus lebih besar dari 0 pcs.',
            ]);
        }
        if ($actualOutput < 0 || $reworkQty < 0) {
            throw ValidationException::withMessages([
                'actual_output' => 'Realisasi output dan rework tidak boleh bernilai negatif.',
            ]);
        }
        if ($stdManpower <= 0 || $actManpower <= 0) {
            throw ValidationException::withMessages([
                'actual_manpower' => 'Jumlah manpower standar dan hadir aktual harus lebih besar dari 0.',
            ]);
        }
        if ($stdMinutes <= 0 || $actMinutes <= 0 || $actMinutes > 960) {
            throw ValidationException::withMessages([
                'actual_working_minutes' => 'Jam kerja aktual line harus antara 1 hingga 960 menit.',
            ]);
        }

        return DB::transaction(function () use (
            $department, $data, $date, $targetOutput, $actualOutput,
            $stdManpower, $actManpower, $stdMinutes, $actMinutes, $reworkQty, $actorId
        ): LineProductionRecord {
            $orderId = ! empty($data['production_order_id']) ? (int) $data['production_order_id'] : null;
            $styleCode = ! empty($data['style_code']) ? strtoupper(trim((string) $data['style_code'])) : null;

            $record = LineProductionRecord::query()->create([
                'department_id' => $department->id,
                'section_id' => ! empty($data['section_id']) ? (int) $data['section_id'] : null,
                'production_order_id' => $orderId,
                'style_code' => $styleCode,
                'record_date' => $date,
                'target_output' => $targetOutput,
                'actual_output' => $actualOutput,
                'standard_manpower' => $stdManpower,
                'actual_manpower' => $actManpower,
                'standard_working_minutes' => $stdMinutes,
                'actual_working_minutes' => $actMinutes,
                'rework_qty' => $reworkQty,
                'notes' => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
                'recorded_by' => $actorId,
            ]);

            if ($orderId !== null && $actualOutput > 0) {
                ProductionOrder::query()->whereKey($orderId)->increment('completed_qty', $actualOutput);
            }

            $this->auditLogService->record(
                action: 'line_production_recorded',
                auditable: $record,
                newValues: $record->only([
                    'department_id', 'record_date', 'target_output', 'actual_output',
                    'standard_manpower', 'actual_manpower', 'standard_working_minutes', 'actual_working_minutes', 'style_code',
                ]),
                reason: ! empty($data['notes']) ? (string) $data['notes'] : "Pencatatan output harian line {$department->name} (Non-SMV)",
                userId: $actorId,
            );

            return $record->load(['department', 'order']);
        });
    }
}
