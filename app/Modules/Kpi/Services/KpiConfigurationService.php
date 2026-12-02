<?php

namespace App\Modules\Kpi\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentFormula;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Models\AssessmentWeight;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KpiConfigurationService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Create a KPI Assessment Profile along with validated initial source weights summing to 100.00%.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array{weight_pct: string|int|float, is_required?: bool}>|null  $weights
     */
    public function createProfile(array $data, ?array $weights = null, ?int $actorId = null): AssessmentProfile
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($data, $weights, $actorId): AssessmentProfile {
            $effectiveDate = ! empty($data['effective_date'])
                ? Carbon::parse($data['effective_date'])->toDateString()
                : now()->toDateString();

            $weightMap = $weights ?? $this->defaultWeightMap();
            $this->assertWeightSumIsHundred($weightMap);

            $profile = AssessmentProfile::query()->create([
                'code' => strtoupper(trim((string) $data['code'])),
                'name' => trim((string) $data['name']),
                'department_id' => ! empty($data['department_id']) ? (int) $data['department_id'] : null,
                'section_id' => ! empty($data['section_id']) ? (int) $data['section_id'] : null,
                'position_id' => ! empty($data['position_id']) ? (int) $data['position_id'] : null,
                'job_family' => strtolower(trim((string) $data['job_family'])),
                'description' => $data['description'] ?? null,
                'effective_date' => $effectiveDate,
                'version' => 1,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            foreach (AssessmentSource::cases() as $source) {
                $entry = $weightMap[$source->value] ?? ['weight_pct' => '0.00', 'is_required' => false];
                $weightPct = number_format((float) $entry['weight_pct'], 2, '.', '');
                $isRequired = array_key_exists('is_required', $entry)
                    ? (bool) $entry['is_required']
                    : (bccomp($weightPct, '0.00', 2) > 0);

                AssessmentWeight::query()->create([
                    'assessment_profile_id' => $profile->id,
                    'source_module' => $source,
                    'weight_pct' => $weightPct,
                    'is_required' => $isRequired,
                    'version' => 1,
                    'effective_date' => $effectiveDate,
                    'is_active' => true,
                    'change_notes' => 'Konfigurasi bobot awal profil KPI.',
                    'created_by' => $actorId,
                ]);
            }

            $this->auditLogService->record(
                action: 'kpi_profile_created',
                auditable: $profile,
                newValues: array_merge(
                    $profile->only(['code', 'name', 'department_id', 'section_id', 'position_id', 'job_family', 'effective_date', 'is_active']),
                    ['weights' => $weightMap]
                ),
                reason: $data['reason'] ?? 'Pembuatan profil konfigurasi KPI baru',
                userId: $actorId,
            );

            return $profile->load('activeWeights');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateProfile(AssessmentProfile $profile, array $data, string $reason, ?int $actorId = null): AssessmentProfile
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($profile, $data, $reason, $actorId): AssessmentProfile {
            $old = $profile->only(['code', 'name', 'department_id', 'section_id', 'position_id', 'job_family', 'description', 'is_active']);

            $profile->fill([
                'code' => strtoupper(trim((string) ($data['code'] ?? $profile->code))),
                'name' => trim((string) ($data['name'] ?? $profile->name)),
                'department_id' => array_key_exists('department_id', $data) ? (! empty($data['department_id']) ? (int) $data['department_id'] : null) : $profile->department_id,
                'section_id' => array_key_exists('section_id', $data) ? (! empty($data['section_id']) ? (int) $data['section_id'] : null) : $profile->section_id,
                'position_id' => array_key_exists('position_id', $data) ? (! empty($data['position_id']) ? (int) $data['position_id'] : null) : $profile->position_id,
                'job_family' => strtolower(trim((string) ($data['job_family'] ?? $profile->job_family))),
                'description' => array_key_exists('description', $data) ? $data['description'] : $profile->description,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $profile->is_active,
                'updated_by' => $actorId,
            ]);
            $profile->save();

            $this->auditLogService->record(
                action: 'kpi_profile_updated',
                auditable: $profile,
                oldValues: $old,
                newValues: $profile->only(['code', 'name', 'department_id', 'section_id', 'position_id', 'job_family', 'description', 'is_active']),
                reason: $reason,
                userId: $actorId,
            );

            return $profile->fresh();
        });
    }

    /**
     * Publish a new versioned set of Assessment Source Weights without mutating historical versions.
     *
     * @param  array<string, array{weight_pct: string|int|float, is_required?: bool}>  $weightMap
     */
    public function updateSourceWeights(
        AssessmentProfile $profile,
        array $weightMap,
        string $effectiveDate,
        string $changeNotes,
        ?int $actorId = null,
    ): int {
        $actorId ??= Auth::id();
        $this->assertWeightSumIsHundred($weightMap);

        return DB::transaction(function () use ($profile, $weightMap, $effectiveDate, $changeNotes, $actorId): int {
            $parsedDate = Carbon::parse($effectiveDate)->toDateString();

            $activeWeights = AssessmentWeight::query()
                ->where('assessment_profile_id', $profile->id)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get();

            $oldSummary = $activeWeights->mapWithKeys(static fn (AssessmentWeight $w): array => [
                $w->source_module->value => [
                    'weight_pct' => (string) $w->weight_pct,
                    'is_required' => $w->is_required,
                    'version' => $w->version,
                ],
            ])->all();

            $nextVersion = ((int) AssessmentWeight::query()
                ->where('assessment_profile_id', $profile->id)
                ->max('version')) + 1;

            // Supersede old weight version (only flips is_active true -> false; preserves historical rows)
            foreach ($activeWeights as $oldWeight) {
                $oldWeight->is_active = false;
                $oldWeight->save();
            }

            $newSummary = [];
            foreach (AssessmentSource::cases() as $source) {
                $entry = $weightMap[$source->value] ?? ['weight_pct' => '0.00', 'is_required' => false];
                $weightPct = number_format((float) $entry['weight_pct'], 2, '.', '');
                $isRequired = array_key_exists('is_required', $entry)
                    ? (bool) $entry['is_required']
                    : (bccomp($weightPct, '0.00', 2) > 0);

                AssessmentWeight::query()->create([
                    'assessment_profile_id' => $profile->id,
                    'source_module' => $source,
                    'weight_pct' => $weightPct,
                    'is_required' => $isRequired,
                    'version' => $nextVersion,
                    'effective_date' => $parsedDate,
                    'is_active' => true,
                    'change_notes' => trim($changeNotes),
                    'created_by' => $actorId,
                ]);

                $newSummary[$source->value] = [
                    'weight_pct' => $weightPct,
                    'is_required' => $isRequired,
                    'version' => $nextVersion,
                ];
            }

            $profile->increment('version');
            $profile->update(['updated_by' => $actorId]);

            $this->auditLogService->record(
                action: 'kpi_weights_version_published',
                auditable: $profile,
                oldValues: $oldSummary,
                newValues: ['effective_date' => $parsedDate, 'version' => $nextVersion, 'weights' => $newSummary],
                reason: $changeNotes,
                userId: $actorId,
            );

            return $nextVersion;
        });
    }

    /**
     * Create a KPI indicator together with its initial immutable formula (version 1).
     *
     * @param  array<string, mixed>  $indicatorData
     * @param  array<string, mixed>  $formulaData
     */
    public function createIndicator(
        AssessmentProfile $profile,
        array $indicatorData,
        array $formulaData,
        ?int $actorId = null,
    ): AssessmentIndicator {
        $actorId ??= Auth::id();

        $minScore = number_format((float) ($indicatorData['min_score'] ?? 0), 2, '.', '');
        $maxScore = number_format((float) ($indicatorData['max_score'] ?? 100), 2, '.', '');
        $weightPct = number_format((float) $indicatorData['weight_pct'], 2, '.', '');

        if (bccomp($minScore, $maxScore, 2) >= 0) {
            throw ValidationException::withMessages([
                'max_score' => 'Skor maksimum harus lebih besar dari skor minimum.',
            ]);
        }

        if (bccomp($weightPct, '0.00', 2) <= 0 || bccomp($weightPct, '100.00', 2) > 0) {
            throw ValidationException::withMessages([
                'weight_pct' => 'Bobot indikator harus berada di antara 0.01% hingga 100.00%.',
            ]);
        }

        $this->assertFormulaExpressionSafe((string) ($formulaData['formula_expression'] ?? ''));

        return DB::transaction(function () use ($profile, $indicatorData, $formulaData, $minScore, $maxScore, $weightPct, $actorId): AssessmentIndicator {
            $source = $indicatorData['source_module'] instanceof AssessmentSource
                ? $indicatorData['source_module']
                : AssessmentSource::from((string) $indicatorData['source_module']);

            $formulaType = $formulaData['formula_type'] instanceof FormulaType
                ? $formulaData['formula_type']
                : FormulaType::from((string) $formulaData['formula_type']);

            $effectiveDate = ! empty($indicatorData['effective_date'])
                ? Carbon::parse($indicatorData['effective_date'])->toDateString()
                : $profile->effective_date->toDateString();

            $indicator = AssessmentIndicator::query()->create([
                'assessment_profile_id' => $profile->id,
                'source_module' => $source,
                'code' => strtoupper(trim((string) $indicatorData['code'])),
                'name' => trim((string) $indicatorData['name']),
                'description' => $indicatorData['description'] ?? null,
                'data_source' => trim((string) $indicatorData['data_source']),
                'weight_pct' => $weightPct,
                'min_score' => $minScore,
                'max_score' => $maxScore,
                'applicable_position_id' => ! empty($indicatorData['applicable_position_id']) ? (int) $indicatorData['applicable_position_id'] : null,
                'effective_date' => $effectiveDate,
                'version' => 1,
                'is_active' => (bool) ($indicatorData['is_active'] ?? true),
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            $formula = AssessmentFormula::query()->create([
                'assessment_indicator_id' => $indicator->id,
                'formula_type' => $formulaType,
                'formula_expression' => trim((string) $formulaData['formula_expression']),
                'parameters_json' => $formulaData['parameters_json'] ?? [],
                'version' => 1,
                'effective_date' => $effectiveDate,
                'is_current' => true,
                'change_notes' => trim((string) ($formulaData['change_notes'] ?? 'Inisialisasi formula standar versi 1.')),
                'created_by' => $actorId,
            ]);

            $this->auditLogService->record(
                action: 'kpi_indicator_created',
                auditable: $indicator,
                newValues: array_merge(
                    $indicator->only(['code', 'name', 'source_module', 'data_source', 'weight_pct', 'min_score', 'max_score', 'effective_date']),
                    ['formula_v1' => $formula->only(['formula_type', 'formula_expression', 'parameters_json'])]
                ),
                reason: 'Penambahan indikator KPI dan formula awal v1',
                userId: $actorId,
            );

            $indicator->setRelation('currentFormula', $formula);

            return $indicator;
        });
    }

    /**
     * Update non-formula metadata of an indicator (name, description, weight, position, status).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateIndicatorMetadata(
        AssessmentIndicator $indicator,
        array $data,
        string $reason,
        ?int $actorId = null,
    ): AssessmentIndicator {
        $actorId ??= Auth::id();

        $minScore = number_format((float) ($data['min_score'] ?? $indicator->min_score), 2, '.', '');
        $maxScore = number_format((float) ($data['max_score'] ?? $indicator->max_score), 2, '.', '');
        $weightPct = number_format((float) ($data['weight_pct'] ?? $indicator->weight_pct), 2, '.', '');

        if (bccomp($minScore, $maxScore, 2) >= 0) {
            throw ValidationException::withMessages([
                'max_score' => 'Skor maksimum harus lebih besar dari skor minimum.',
            ]);
        }

        if (bccomp($weightPct, '0.00', 2) <= 0 || bccomp($weightPct, '100.00', 2) > 0) {
            throw ValidationException::withMessages([
                'weight_pct' => 'Bobot indikator harus berada di antara 0.01% hingga 100.00%.',
            ]);
        }

        return DB::transaction(function () use ($indicator, $data, $minScore, $maxScore, $weightPct, $reason, $actorId): AssessmentIndicator {
            $old = $indicator->only(['name', 'description', 'data_source', 'weight_pct', 'min_score', 'max_score', 'applicable_position_id', 'is_active']);

            $indicator->fill([
                'name' => trim((string) ($data['name'] ?? $indicator->name)),
                'description' => array_key_exists('description', $data) ? $data['description'] : $indicator->description,
                'data_source' => trim((string) ($data['data_source'] ?? $indicator->data_source)),
                'weight_pct' => $weightPct,
                'min_score' => $minScore,
                'max_score' => $maxScore,
                'applicable_position_id' => array_key_exists('applicable_position_id', $data)
                    ? (! empty($data['applicable_position_id']) ? (int) $data['applicable_position_id'] : null)
                    : $indicator->applicable_position_id,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $indicator->is_active,
                'updated_by' => $actorId,
            ]);
            $indicator->save();

            $this->auditLogService->record(
                action: 'kpi_indicator_updated',
                auditable: $indicator,
                oldValues: $old,
                newValues: $indicator->only(['name', 'description', 'data_source', 'weight_pct', 'min_score', 'max_score', 'applicable_position_id', 'is_active']),
                reason: $reason,
                userId: $actorId,
            );

            return $indicator->fresh(['currentFormula', 'applicablePosition']);
        });
    }

    /**
     * Publish a new immutable version of an indicator's formula.
     * Old versions remain permanently intact so historical scoring periods never change retroactively.
     *
     * @param  array<string, mixed>  $formulaData
     */
    public function publishFormulaVersion(
        AssessmentIndicator $indicator,
        array $formulaData,
        ?int $actorId = null,
    ): AssessmentFormula {
        $actorId ??= Auth::id();
        $this->assertFormulaExpressionSafe((string) ($formulaData['formula_expression'] ?? ''));

        return DB::transaction(function () use ($indicator, $formulaData, $actorId): AssessmentFormula {
            $effectiveDate = Carbon::parse($formulaData['effective_date'])->startOfDay();

            /** @var AssessmentFormula|null $currentFormula */
            $currentFormula = AssessmentFormula::query()
                ->where('assessment_indicator_id', $indicator->id)
                ->where('is_current', true)
                ->lockForUpdate()
                ->first();

            if ($currentFormula && $effectiveDate->lt($currentFormula->effective_date->startOfDay())) {
                throw ValidationException::withMessages([
                    'effective_date' => sprintf(
                        'Tanggal efektif formula baru (%s) tidak boleh lebih awal dari versi aktif saat ini (%s) agar histori periode lalu tidak terganggu.',
                        $effectiveDate->format('d/m/Y'),
                        $currentFormula->effective_date->format('d/m/Y')
                    ),
                ]);
            }

            $oldSnapshot = $currentFormula?->only(['version', 'formula_type', 'formula_expression', 'parameters_json', 'effective_date']);

            if ($currentFormula) {
                $currentFormula->is_current = false;
                $currentFormula->save();
            }

            $nextVersion = ((int) AssessmentFormula::query()
                ->where('assessment_indicator_id', $indicator->id)
                ->max('version')) + 1;

            $formulaType = $formulaData['formula_type'] instanceof FormulaType
                ? $formulaData['formula_type']
                : FormulaType::from((string) $formulaData['formula_type']);

            $newFormula = AssessmentFormula::query()->create([
                'assessment_indicator_id' => $indicator->id,
                'formula_type' => $formulaType,
                'formula_expression' => trim((string) $formulaData['formula_expression']),
                'parameters_json' => $formulaData['parameters_json'] ?? [],
                'version' => $nextVersion,
                'effective_date' => $effectiveDate->toDateString(),
                'is_current' => true,
                'change_notes' => trim((string) $formulaData['change_notes']),
                'created_by' => $actorId,
            ]);

            $indicator->update([
                'version' => $nextVersion,
                'updated_by' => $actorId,
            ]);

            $this->auditLogService->record(
                action: 'kpi_formula_version_published',
                auditable: $newFormula,
                oldValues: $oldSnapshot,
                newValues: $newFormula->only(['assessment_indicator_id', 'version', 'formula_type', 'formula_expression', 'parameters_json', 'effective_date']),
                reason: $newFormula->change_notes,
                userId: $actorId,
            );

            return $newFormula;
        });
    }

    /**
     * Resolve the exact KPI Profile applicable to an employee on a historical date
     * by consulting their immutable employment movement history.
     */
    public function resolveProfileForEmployeeAt(Employee $employee, CarbonInterface|string $date): ?AssessmentProfile
    {
        $targetDate = $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString();
        $assignment = $employee->assignmentAt($targetDate);

        $positionId = $assignment ? $assignment->to_position_id : $employee->position_id;
        $sectionId = $assignment ? $assignment->to_section_id : $employee->section_id;
        $departmentId = $assignment ? $assignment->to_department_id : $employee->department_id;
        $jobFamily = $assignment?->toPosition?->job_family ?? $employee->position?->job_family;

        $baseQuery = AssessmentProfile::query()
            ->where('is_active', true)
            ->whereDate('effective_date', '<=', $targetDate);

        // Priority 1: Exact position profile
        $byPosition = (clone $baseQuery)->where('position_id', $positionId)->orderByDesc('effective_date')->first();
        if ($byPosition) {
            return $byPosition;
        }

        // Priority 2: Exact section profile
        if ($sectionId) {
            $bySection = (clone $baseQuery)
                ->where('section_id', $sectionId)
                ->whereNull('position_id')
                ->orderByDesc('effective_date')
                ->first();
            if ($bySection) {
                return $bySection;
            }
        }

        // Priority 3: Exact Department profile (takes precedence over generic job_family fallback)
        if ($departmentId) {
            $byDept = (clone $baseQuery)
                ->where('department_id', $departmentId)
                ->whereNull('section_id')
                ->whereNull('position_id')
                ->orderByDesc('effective_date')
                ->first();
            if ($byDept) {
                return $byDept;
            }
        }

        // Priority 4: Job family template (supports both canonical and Masterlist job_family aliases)
        if ($jobFamily) {
            $familyCandidates = array_values(array_unique(array_filter([
                $jobFamily,
                $this->normalizeJobFamilyAlias($jobFamily),
            ])));

            $byFamily = (clone $baseQuery)
                ->whereIn('job_family', $familyCandidates)
                ->orderByDesc('effective_date')
                ->first();
            if ($byFamily) {
                return $byFamily;
            }
        }

        return null;
    }

    private function normalizeJobFamilyAlias(string $jobFamily): ?string
    {
        return match (strtolower(trim($jobFamily))) {
            'production_sewing' => 'sewing',
            'production_cutting' => 'cutting',
            'production_finishing' => 'finishing',
            'production_packing' => 'packing',
            'maintenance_tech' => 'maintenance',
            'admin_staff' => 'administration',
            'hrd_staff' => 'hrd',
            'qc_inspector' => 'qc',
            'ie_staff' => 'ie',
            'warehouse_staff' => 'warehouse',
            'sample_maker' => 'sample_room',
            'general_affairs' => 'driver',
            default => null,
        };
    }

    /**
     * @return array<string, array{weight_pct: string, is_required: bool}>
     */
    public function defaultWeightMap(): array
    {
        $map = [];
        foreach (AssessmentSource::cases() as $source) {
            $map[$source->value] = [
                'weight_pct' => $source->defaultWeight(),
                'is_required' => true,
            ];
        }

        return $map;
    }

    /**
     * Strictly validate using bcmath that source weights are non-negative and total EXACTLY 100.00%.
     *
     * @param  array<string, array{weight_pct: string|int|float, is_required?: bool}>  $weightMap
     */
    private function assertWeightSumIsHundred(array $weightMap): void
    {
        $sum = '0.00';

        foreach (AssessmentSource::cases() as $source) {
            $raw = $weightMap[$source->value]['weight_pct'] ?? '0';
            if (! is_numeric($raw)) {
                throw ValidationException::withMessages([
                    "weights.{$source->value}" => "Bobot sumber {$source->shortLabel()} harus berupa angka.",
                ]);
            }

            $val = number_format((float) $raw, 2, '.', '');
            if (bccomp($val, '0.00', 2) < 0 || bccomp($val, '100.00', 2) > 0) {
                throw ValidationException::withMessages([
                    "weights.{$source->value}" => "Bobot sumber {$source->shortLabel()} harus antara 0% sampai 100%.",
                ]);
            }

            $sum = bcadd($sum, $val, 2);
        }

        if (bccomp($sum, '100.00', 2) !== 0) {
            throw ValidationException::withMessages([
                'weights' => "Total bobot seluruh sumber penilaian harus tepat 100.00% (saat ini: {$sum}%).",
            ]);
        }
    }

    /**
     * Validate that active canonical indicators for a profile & source module sum to exactly 100.00%.
     *
     * @return array{is_valid: bool, weight_sum: string, indicator_count: int}
     */
    public function validateModuleIndicatorWeights(AssessmentProfile $profile, AssessmentSource $source): array
    {
        $indicators = AssessmentIndicator::query()
            ->where('assessment_profile_id', $profile->id)
            ->where('source_module', $source->value)
            ->where('is_active', true)
            ->get();

        $sum = '0.00';
        foreach ($indicators as $ind) {
            $sum = bcadd($sum, number_format((float) $ind->weight_pct, 2, '.', ''), 2);
        }

        return [
            'is_valid' => $indicators->isNotEmpty() && bccomp($sum, '100.00', 2) === 0,
            'weight_sum' => $sum,
            'indicator_count' => $indicators->count(),
        ];
    }

    /**
     * Reject unsafe code-injection tokens in stored formula expressions (never allow eval / PHP syntax).
     */
    private function assertFormulaExpressionSafe(string $expression): void
    {
        $trimmed = trim($expression);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'formula_expression' => 'Ekspresi formula wajib diisi.',
            ]);
        }

        if (preg_match('/(\b(eval|exec|system|shell_exec|passthru|popen|proc_open|phpinfo|unlink|file_get_contents)\b|<\?|\$|;|`)/i', $trimmed) === 1) {
            throw ValidationException::withMessages([
                'formula_expression' => 'Ekspresi formula mengandung token atau perintah yang tidak diizinkan demi keamanan.',
            ]);
        }
    }
}
