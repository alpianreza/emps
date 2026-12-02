<?php

namespace App\Modules\Ie\Services;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Enums\SkillType;
use App\Modules\Ie\Enums\VerificationStatus;
use App\Modules\Ie\Models\EfficiencyRecord;
use App\Modules\Ie\Models\EmployeeSkill;
use App\Modules\Ie\Models\SkillAssessment;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Models\SmvStandard;
use App\Modules\Production\Models\DowntimeRecord;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Models\WorkingHour;
use App\Modules\Scoring\Services\PeriodLockGuard;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IeService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly ?PeriodLockGuard $periodLockGuard = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveSkillCategory(?SkillCategory $category, array $data, ?int $actorId = null): SkillCategory
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($category, $data, $actorId): SkillCategory {
            $isNew = $category === null;
            $old = $category?->only(['code', 'name', 'department_id', 'section_id', 'skill_type', 'is_active']);

            $skillType = $data['skill_type'] instanceof SkillType
                ? $data['skill_type']
                : SkillType::from((string) $data['skill_type']);

            $payload = [
                'department_id' => ! empty($data['department_id']) ? (int) $data['department_id'] : null,
                'section_id' => ! empty($data['section_id']) ? (int) $data['section_id'] : null,
                'code' => strtoupper(trim((string) $data['code'])),
                'name' => trim((string) $data['name']),
                'skill_type' => $skillType,
                'description' => $data['description'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ];

            if ($isNew) {
                $category = SkillCategory::query()->create($payload);
            } else {
                $category->update($payload);
            }

            $this->auditLogService->record(
                action: $isNew ? 'ie_skill_category_created' : 'ie_skill_category_updated',
                auditable: $category,
                oldValues: $old,
                newValues: $category->only(['code', 'name', 'department_id', 'section_id', 'skill_type', 'is_active']),
                reason: $data['notes'] ?? 'Pengelolaan master kategori skill IE',
                userId: $actorId,
            );

            return $category->fresh(['department', 'section']);
        });
    }

    /**
     * Publish a new versioned SMV Standard for an operation and style.
     *
     * @param  array<string, mixed>  $data
     */
    public function publishSmvStandard(
        ProductionOperation $operation,
        array $data,
        ?int $actorId = null,
    ): SmvStandard {
        $actorId ??= Auth::id();

        $smv = number_format((float) $data['smv_minutes'], 4, '.', '');
        if (bccomp($smv, '0.0000', 4) <= 0) {
            throw ValidationException::withMessages([
                'smv_minutes' => 'Nilai SMV standar harus lebih besar dari nol.',
            ]);
        }

        return DB::transaction(function () use ($operation, $data, $smv, $actorId): SmvStandard {
            $styleCode = strtoupper(trim((string) $data['style_code']));
            $effectiveDate = Carbon::parse($data['effective_date'])->toDateString();

            $latestVersion = (int) SmvStandard::query()
                ->where('operation_id', $operation->id)
                ->where('style_code', $styleCode)
                ->max('version');

            SmvStandard::query()
                ->where('operation_id', $operation->id)
                ->where('style_code', $styleCode)
                ->where('is_current', true)
                ->update(['is_current' => false]);

            $standard = SmvStandard::query()->create([
                'operation_id' => $operation->id,
                'style_code' => $styleCode,
                'smv_minutes' => $smv,
                'effective_date' => $effectiveDate,
                'version' => $latestVersion + 1,
                'is_current' => true,
                'approved_by' => $actorId,
                'notes' => $data['notes'] ?? null,
            ]);

            if (! empty($data['sync_to_operation'])) {
                $operation->update(['standard_smv' => $smv]);
            }

            $this->auditLogService->record(
                action: 'ie_smv_standard_published',
                auditable: $standard,
                newValues: $standard->only(['operation_id', 'style_code', 'smv_minutes', 'effective_date', 'version']),
                reason: $data['notes'] ?? "Publikasi standar SMV v{$standard->version} untuk {$styleCode}",
                userId: $actorId,
            );

            return $standard->load(['operation', 'approvedByUser']);
        });
    }

    /**
     * Record a mandatory immutable Skill Assessment.
     * STRICT SECTION 10 RULE: Skill levels may NEVER change without an immutable assessment record
     * capturing assessor, assessment date, previous level, new level, evidence, and verification status.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordSkillAssessment(
        Employee $employee,
        SkillCategory $skillCategory,
        array $data,
        ?UploadedFile $evidenceFile = null,
        bool $autoVerify = false,
        ?int $actorId = null,
    ): SkillAssessment {
        $actorId ??= Auth::id();

        $evidenceNotes = trim((string) ($data['evidence_notes'] ?? ''));
        if ($evidenceNotes === '' && ! $evidenceFile) {
            throw ValidationException::withMessages([
                'evidence_notes' => 'Bukti hasil uji skill (catatan observasi time-study atau berkas bukti) wajib dilampirkan.',
            ]);
        }

        $newLevel = $data['new_level'] instanceof SkillLevel
            ? $data['new_level']
            : SkillLevel::from((int) $data['new_level']);

        $assessmentDate = Carbon::parse($data['assessment_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($assessmentDate, 'assessment_date');

        // Anti-manipulation & duplicate guard: reject identical skill assessment on same date & target level
        $duplicateExists = SkillAssessment::query()
            ->where('employee_id', $employee->id)
            ->where('skill_category_id', $skillCategory->id)
            ->whereDate('assessment_date', $assessmentDate)
            ->where('new_level', $newLevel->value)
            ->whereIn('verification_status', [VerificationStatus::PENDING->value, VerificationStatus::VERIFIED->value])
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'assessment_date' => 'Asesmen skill duplikat untuk karyawan, kompetensi, tanggal, dan level yang sama sudah tercatat.',
            ]);
        }

        return DB::transaction(function () use ($employee, $skillCategory, $data, $assessmentDate, $evidenceFile, $evidenceNotes, $newLevel, $autoVerify, $actorId): SkillAssessment {

            // Determine previous verified level automatically from existing EmployeeSkill (default L0)
            $existingSkill = EmployeeSkill::query()
                ->where('employee_id', $employee->id)
                ->where('skill_category_id', $skillCategory->id)
                ->lockForUpdate()
                ->first();

            $previousLevel = $existingSkill ? $existingSkill->current_level : SkillLevel::L0;

            $evidencePath = null;
            $evidenceOriginalName = null;
            if ($evidenceFile) {
                $evidencePath = $evidenceFile->store("ie-evidence/{$employee->employee_code}", 'local');
                $evidenceOriginalName = $evidenceFile->getClientOriginalName();
            }

            $status = $autoVerify ? VerificationStatus::VERIFIED : VerificationStatus::PENDING;

            $assessment = SkillAssessment::query()->create([
                'employee_id' => $employee->id,
                'skill_category_id' => $skillCategory->id,
                'assessor_id' => $actorId,
                'assessment_date' => $assessmentDate,
                'previous_level' => $previousLevel,
                'new_level' => $newLevel,
                'previous_score' => $previousLevel->score(),
                'new_score' => $newLevel->score(),
                'evidence_path' => $evidencePath,
                'evidence_original_name' => $evidenceOriginalName,
                'evidence_notes' => $evidenceNotes !== '' ? $evidenceNotes : null,
                'verification_status' => $status,
                'verified_by' => $autoVerify ? $actorId : null,
                'verified_at' => $autoVerify ? now() : null,
                'verification_notes' => $autoVerify ? ($data['verification_notes'] ?? 'Terverifikasi langsung oleh asesor berwenang IE.') : null,
                'notes' => $data['notes'] ?? null,
            ]);

            if ($autoVerify) {
                $this->syncEmployeeSkillFromVerifiedAssessment($assessment, $actorId);
            }

            $this->auditLogService->record(
                action: 'ie_skill_assessment_recorded',
                auditable: $assessment,
                newValues: [
                    'employee_id' => $employee->id,
                    'skill_category_id' => $skillCategory->id,
                    'assessment_date' => $assessmentDate,
                    'previous_level' => $previousLevel->code(),
                    'new_level' => $newLevel->code(),
                    'verification_status' => $status->value,
                ],
                reason: $evidenceNotes !== '' ? $evidenceNotes : 'Pencatatan asesmen kompetensi skill IE',
                userId: $actorId,
            );

            return $assessment->load(['employee', 'skillCategory', 'assessor', 'verifiedByUser']);
        });
    }

    /**
     * Verify or reject a pending Skill Assessment. Only verified assessments update EmployeeSkill.
     */
    public function verifySkillAssessment(
        SkillAssessment $assessment,
        VerificationStatus $decision,
        string $verificationNotes,
        ?int $verifierId = null,
    ): SkillAssessment {
        $verifierId ??= Auth::id();

        if ($assessment->verification_status !== VerificationStatus::PENDING) {
            throw ValidationException::withMessages([
                'verification_status' => 'Asesmen skill ini sudah diputuskan sebelumnya dan tidak dapat diubah ulang.',
            ]);
        }

        if ($decision === VerificationStatus::PENDING) {
            throw ValidationException::withMessages([
                'verification_status' => 'Keputusan verifikasi harus Terverifikasi atau Ditolak.',
            ]);
        }

        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($assessment->assessment_date, 'verification_status');

        return DB::transaction(function () use ($assessment, $decision, $verificationNotes, $verifierId): SkillAssessment {
            $oldStatus = $assessment->verification_status->value;

            $assessment->update([
                'verification_status' => $decision,
                'verified_by' => $verifierId,
                'verified_at' => now(),
                'verification_notes' => trim($verificationNotes),
            ]);

            if ($decision === VerificationStatus::VERIFIED) {
                $this->syncEmployeeSkillFromVerifiedAssessment($assessment->fresh(), $verifierId);
            }

            $this->auditLogService->record(
                action: $decision === VerificationStatus::VERIFIED
                    ? 'ie_skill_assessment_verified'
                    : 'ie_skill_assessment_rejected',
                auditable: $assessment,
                oldValues: ['verification_status' => $oldStatus],
                newValues: [
                    'verification_status' => $decision->value,
                    'verified_by' => $verifierId,
                    'new_level' => $assessment->new_level->code(),
                ],
                reason: $verificationNotes,
                userId: $verifierId,
            );

            return $assessment->fresh(['employee', 'skillCategory', 'assessor', 'verifiedByUser']);
        });
    }

    /**
     * Record an IE Efficiency measurement (time study or synced SMV efficiency) with bcmath precision.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordEfficiency(
        Employee $employee,
        array $data,
        ?int $actorId = null,
    ): EfficiencyRecord {
        $actorId ??= Auth::id();

        $earned = number_format((float) $data['earned_minutes'], 4, '.', '');
        $available = number_format((float) $data['available_minutes'], 4, '.', '');

        if (bccomp($available, '0.0000', 4) <= 0) {
            throw ValidationException::withMessages([
                'available_minutes' => 'Menit kerja tersedia (available_minutes) harus lebih besar dari nol.',
            ]);
        }

        if (bccomp($earned, '0.0000', 4) < 0) {
            throw ValidationException::withMessages([
                'earned_minutes' => 'Earned minutes tidak boleh bernilai negatif.',
            ]);
        }

        $effPct = bcdiv(bcmul($earned, '100', 6), $available, 4);
        $sourceRef = trim((string) ($data['source_reference'] ?? 'ie_time_study'));
        $periodDate = Carbon::parse($data['period_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($periodDate, 'period_date');

        return DB::transaction(function () use ($employee, $data, $periodDate, $earned, $available, $effPct, $sourceRef, $actorId): EfficiencyRecord {

            $existing = EfficiencyRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('period_date', $periodDate)
                ->where('source_reference', $sourceRef)
                ->first();

            if ($existing && $existing->is_locked) {
                throw ValidationException::withMessages([
                    'period_date' => 'Catatan efisiensi periode terkunci tidak dapat diubah; ajukan Correction Request.',
                ]);
            }

            $record = EfficiencyRecord::query()->updateOrCreate(
                [
                    'employee_id' => $employee->id,
                    'period_date' => $periodDate,
                    'source_reference' => $sourceRef,
                ],
                [
                    'earned_minutes' => $earned,
                    'available_minutes' => $available,
                    'efficiency_pct' => $effPct,
                    'recorded_by' => $actorId,
                    'notes' => $data['notes'] ?? null,
                ]
            );

            $this->auditLogService->record(
                action: 'ie_efficiency_recorded',
                auditable: $record,
                newValues: [
                    'employee_id' => $employee->id,
                    'period_date' => $periodDate,
                    'earned_minutes' => $earned,
                    'available_minutes' => $available,
                    'efficiency_pct' => $effPct,
                    'source_reference' => $sourceRef,
                ],
                reason: $data['notes'] ?? 'Pencatatan efisiensi SMV oleh Industrial Engineering',
                userId: $actorId,
            );

            return $record;
        });
    }

    /**
     * Synchronize verified Production SMV output & net available minutes into IE efficiency_records
     * for a given period so IE never manually re-keys production efficiency.
     */
    public function syncEfficiencyFromProduction(
        string $periodStart,
        string $periodEnd,
        ?int $actorId = null,
    ): int {
        $actorId ??= Auth::id();
        $start = Carbon::parse($periodStart)->toDateString();
        $end = Carbon::parse($periodEnd)->toDateString();

        $employeeIds = ProductionRecord::query()
            ->whereDate('record_date', '>=', $start)
            ->whereDate('record_date', '<=', $end)
            ->distinct()
            ->pluck('employee_id');

        $syncedCount = 0;

        foreach ($employeeIds as $empId) {
            $employee = Employee::query()
                ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
                ->find($empId);

            if (! $employee) {
                continue;
            }

            $records = ProductionRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('record_date', '>=', $start)
                ->whereDate('record_date', '<=', $end)
                ->get();

            if ($records->isEmpty()) {
                continue;
            }

            $earnedTotal = '0.0000';
            foreach ($records as $r) {
                $earnedTotal = bcadd($earnedTotal, (string) $r->earned_standard_minutes, 4);
            }

            $recordDates = $records->pluck('record_date')
                ->map(static fn ($d): string => $d->toDateString())
                ->unique()
                ->values()
                ->all();

            $workingHours = WorkingHour::query()
                ->where('employee_id', $employee->id)
                ->whereIn('work_date', $recordDates)
                ->get()
                ->keyBy(static fn (WorkingHour $wh): string => $wh->work_date->toDateString());

            $nonOpDowntime = (int) DowntimeRecord::query()
                ->where('attributable_to_operator', false)
                ->whereIn('record_date', $recordDates)
                ->where(function ($q) use ($employee): void {
                    $q->where('employee_id', $employee->id);
                    if ($employee->section_id !== null) {
                        $q->orWhere(function ($secQ) use ($employee): void {
                            $secQ->whereNull('employee_id')
                                ->where('section_id', $employee->section_id);
                        });
                    }
                })
                ->sum('downtime_minutes');

            $effectiveMinutes = 0;
            foreach ($recordDates as $dateKey) {
                /** @var WorkingHour|null $wh */
                $wh = $workingHours->get($dateKey);
                $effectiveMinutes += $wh ? ($wh->effective_working_minutes + $wh->overtime_minutes) : 480;
            }

            $availableMinutes = max(1, $effectiveMinutes - $nonOpDowntime);

            $this->recordEfficiency($employee, [
                'period_date' => $end,
                'earned_minutes' => $earnedTotal,
                'available_minutes' => (string) $availableMinutes,
                'source_reference' => 'production_smv_sync',
                'notes' => "Sinkronisasi otomatis SMV Produksi periode {$start} s/d {$end} (non-operator downtime {$nonOpDowntime} mnt dikecualikan).",
            ], $actorId);

            $syncedCount++;
        }

        return $syncedCount;
    }

    private function syncEmployeeSkillFromVerifiedAssessment(SkillAssessment $assessment, int $verifierId): void
    {
        EmployeeSkill::query()->updateOrCreate(
            [
                'employee_id' => $assessment->employee_id,
                'skill_category_id' => $assessment->skill_category_id,
            ],
            [
                'current_level' => $assessment->new_level,
                'current_score' => $assessment->new_score,
                'last_assessment_id' => $assessment->id,
                'last_assessed_at' => $assessment->assessment_date->toDateString(),
                'verified_by' => $verifierId,
            ]
        );
    }
}
