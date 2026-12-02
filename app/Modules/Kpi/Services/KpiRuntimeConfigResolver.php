<?php

namespace App\Modules\Kpi\Services;

use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentFormula;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Single source of truth connecting KPI Profile configuration (weights, versioned formulas,
 * effective dates, and validated parameters) to the 5 non-HRD scoring services and snapshots.
 */
class KpiRuntimeConfigResolver
{
    /**
     * Canonical executable indicator registry per non-HRD assessment source.
     * Eliminates duplicated weights/parameters between seeders and scoring services.
     *
     * @var array<string, array<string, array{
     *   name: string,
     *   weight: string,
     *   formula_type: string,
     *   formula_expression: string,
     *   parameters: array<string, mixed>,
     *   column?: string
     * }>>
     */
    private const CANONICAL_REGISTRY = [
        'production' => [
            'PROD-TGT' => [
                'name' => 'Target Achievement',
                'weight' => '30.00',
                'formula_type' => FormulaType::TARGET_ACHIEVEMENT->value,
                'formula_expression' => 'min(cap_max, (earned_standard_minutes / target_standard_minutes) * 100)',
                'parameters' => ['cap_max' => 100],
            ],
            'PROD-PRD' => [
                'name' => 'Productivity (SMV Efficiency)',
                'weight' => '25.00',
                'formula_type' => FormulaType::PRODUCTIVITY->value,
                'formula_expression' => 'min(cap_max, (earned_standard_minutes / available_working_minutes) * 100)',
                'parameters' => ['cap_max' => 100],
            ],
            'PROD-UTL' => [
                'name' => 'Working Time Utilization',
                'weight' => '10.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'min(100, (active_production_minutes / available_working_minutes) * 100)',
                'parameters' => [],
            ],
            'PROD-CMP' => [
                'name' => 'Job Completion',
                'weight' => '10.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(on_time_records / total_records) * 100',
                'parameters' => [],
            ],
            'PROD-RWK' => [
                'name' => 'Rework Rate',
                'weight' => '10.00',
                'formula_type' => FormulaType::DEFECT_RATE->value,
                'formula_expression' => 'max(0, 100 - ((rework_qty / actual_output) * 100 * penalty_multiplier))',
                'parameters' => ['penalty_multiplier' => 8],
            ],
            'PROD-SOP' => [
                'name' => 'SOP Compliance',
                'weight' => '10.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(sop_compliant_records / total_records) * 100',
                'parameters' => [],
            ],
            'PROD-FLX' => [
                'name' => 'Work Flexibility',
                'weight' => '5.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'min(100, (distinct_productive_operations / target_ops) * 100)',
                'parameters' => ['target_ops' => 2],
            ],
        ],
        'qc' => [
            'QC-DEF' => [
                'name' => 'Defect Rate (Operator)',
                'weight' => '35.00',
                'formula_type' => FormulaType::DEFECT_RATE->value,
                'formula_expression' => 'max(0, 100 - ((weighted_operator_defect_qty / total_inspected_qty) * 100 * penalty_multiplier))',
                'parameters' => ['penalty_multiplier' => 12, 'operator_only' => true],
            ],
            'QC-RWK' => [
                'name' => 'Rework Rate (Operator)',
                'weight' => '20.00',
                'formula_type' => FormulaType::DEFECT_RATE->value,
                'formula_expression' => 'max(0, 100 - ((operator_rework_qty / total_inspected_qty) * 100 * penalty_multiplier))',
                'parameters' => ['penalty_multiplier' => 10, 'operator_only' => true],
            ],
            'QC-RPT' => [
                'name' => 'Repeated Defect',
                'weight' => '15.00',
                'formula_type' => FormulaType::THRESHOLD->value,
                'formula_expression' => 'max(0, 100 - (repeated_operator_events * penalty_per_event))',
                'parameters' => ['penalty_per_event' => 15],
            ],
            'QC-FPY' => [
                'name' => 'First Pass Yield',
                'weight' => '15.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '((total_inspected_qty - operator_defect_qty) / total_inspected_qty) * 100',
                'parameters' => [],
            ],
            'QC-CMP' => [
                'name' => 'Quality Compliance',
                'weight' => '10.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(compliant_inspections / total_inspections) * 100',
                'parameters' => [],
            ],
            'QC-SLF' => [
                'name' => 'Self Detection',
                'weight' => '5.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(self_detected_qty / (self_detected_qty + operator_defect_qty)) * 100',
                'parameters' => [],
            ],
        ],
        'ie' => [
            'IE-SKL' => [
                'name' => 'Skill Matrix',
                'weight' => '25.00',
                'formula_type' => FormulaType::SKILL_BASED->value,
                'formula_expression' => 'avg(verified_skill_scores_L0_to_L4)',
                'parameters' => ['scale' => [0, 25, 50, 75, 100]],
            ],
            'IE-EFF' => [
                'name' => 'Efficiency (SMV)',
                'weight' => '25.00',
                'formula_type' => FormulaType::PRODUCTIVITY->value,
                'formula_expression' => 'min(cap_max, (earned_minutes / available_minutes) * 100)',
                'parameters' => ['cap_max' => 100],
            ],
            'IE-MSK' => [
                'name' => 'Multi Skill (≥ L3)',
                'weight' => '15.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'min(100, (independent_or_above_skills / target_count) * 100)',
                'parameters' => ['target_count' => 3],
            ],
            'IE-MCH' => [
                'name' => 'Machine Competency',
                'weight' => '15.00',
                'formula_type' => FormulaType::SKILL_BASED->value,
                'formula_expression' => 'avg(verified_machine_skill_scores)',
                'parameters' => [],
            ],
            'IE-OPR' => [
                'name' => 'Operation Competency',
                'weight' => '10.00',
                'formula_type' => FormulaType::SKILL_BASED->value,
                'formula_expression' => 'avg(verified_operation_skill_scores)',
                'parameters' => [],
            ],
            'IE-IMP' => [
                'name' => 'Skill Improvement',
                'weight' => '10.00',
                'formula_type' => FormulaType::THRESHOLD->value,
                'formula_expression' => 'clamp(base_score + net_level_delta * step, 0, 100)',
                'parameters' => [
                    'base_score' => 75,
                    'upgrade_step' => 12.5,
                    'downgrade_step' => 25,
                    'ceiling_threshold' => 95,
                ],
            ],
        ],
        'hse' => [
            'HSE-PPE' => [
                'name' => 'PPE Compliance (APD)',
                'weight' => '30.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(ppe_compliant_checks / total_individual_checks) * 100',
                'parameters' => [],
            ],
            'HSE-SOP' => [
                'name' => 'Safety SOP Compliance',
                'weight' => '25.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(safety_sop_compliant_checks / total_individual_checks) * 100',
                'parameters' => [],
            ],
            'HSE-VIO' => [
                'name' => 'Safety Violation Record',
                'weight' => '20.00',
                'formula_type' => FormulaType::THRESHOLD->value,
                'formula_expression' => 'max(0, 100 - sum(verified_safety_violation_penalties))',
                'parameters' => ['minor' => 10, 'major' => 25, 'critical' => 50],
            ],
            'HSE-TRN' => [
                'name' => 'Safety Training',
                'weight' => '15.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(completed_hse_trainings_as_of_period_end / assigned_hse_trainings) * 100',
                'parameters' => [],
            ],
            'HSE-HZD' => [
                'name' => 'Hazard Reporting',
                'weight' => '10.00',
                'formula_type' => FormulaType::THRESHOLD->value,
                'formula_expression' => 'clamp(base_score + (bonus_per_report * hazard_reported) - (penalty_per_unreported * unreported_hazards), 0, 100)',
                'parameters' => [
                    'base_score' => 80,
                    'bonus_per_report' => 10,
                    'penalty_per_unreported' => 25,
                ],
            ],
        ],
        'five_s' => [
            '5S-SEIRI' => [
                'name' => 'Seiri (Ringkas)',
                'column' => 'seiri_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(seiri_score)',
                'parameters' => [],
            ],
            '5S-SEITON' => [
                'name' => 'Seiton (Rapi)',
                'column' => 'seiton_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(seiton_score)',
                'parameters' => [],
            ],
            '5S-SEISO' => [
                'name' => 'Seiso (Resik)',
                'column' => 'seiso_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(seiso_score)',
                'parameters' => [],
            ],
            '5S-SEIKETSU' => [
                'name' => 'Seiketsu (Rawat)',
                'column' => 'seiketsu_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(seiketsu_score)',
                'parameters' => [],
            ],
            '5S-SHITSUKE' => [
                'name' => 'Shitsuke (Rajin)',
                'column' => 'shitsuke_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(shitsuke_score)',
                'parameters' => [],
            ],
        ],
    ];

    /**
     * Whitelisted legacy template alias codes -> canonical executable codes for versioned formula parameter lookup
     * when a profile publishes v2+ on a legacy domain template indicator (e.g., SEW-DEF v2 penalty_multiplier=15).
     *
     * @var array<string, array<string, list<string>>>
     */
    private const LEGACY_PARAMETER_ALIASES = [
        'production' => [
            'PROD-TGT' => ['SEW-TGT', 'CUT-OUT', 'PCK-PRD', 'EMB-PRD', 'PRT-PRD', 'LND-PRD'],
            'PROD-PRD' => ['SEW-EFF', 'FIN-PRD'],
            'PROD-SOP' => ['SEW-SOP', 'CUT-SOP', 'FIN-SOP', 'PCK-SOP'],
        ],
        'qc' => [
            'QC-DEF' => ['SEW-DEF', 'CUT-DEF', 'FIN-DEF', 'EMB-DEF', 'PRT-DEF'],
            'QC-RWK' => ['SEW-RWK', 'FIN-RWK', 'LND-RWK'],
            'QC-FPY' => ['FIN-QLT', 'EMB-QLT', 'PRT-QLT'],
        ],
        'ie' => [
            'IE-SKL' => ['SEW-SKL', 'MTC-TEC'],
            'IE-MCH' => ['EMB-MCH'],
        ],
        'hse' => [
            'HSE-HZD' => ['HSE-HZR'],
        ],
        'five_s' => [],
    ];

    /**
     * Return canonical indicator definitions for a non-HRD source module.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function canonicalRegistryFor(AssessmentSource $source): array
    {
        return self::CANONICAL_REGISTRY[$source->value] ?? [];
    }

    /**
     * Resolve effective weights, bounds, and versioned formula parameters for a non-HRD scoring module
     * strictly respecting the profile's active indicators and each formula's effective_date <= $asOfDate.
     *
     * @return array{
     *   is_valid: bool,
     *   error: ?string,
     *   config_source: string,
     *   profile_code: ?string,
     *   profile_version: ?int,
     *   weight_sum: string,
     *   indicators: array<string, array{
     *     code: string,
     *     name: string,
     *     column: ?string,
     *     weight_pct: string,
     *     min_score: string,
     *     max_score: string,
     *     formula_version: int,
     *     formula_type: string,
     *     formula_expression: string,
     *     effective_date: string,
     *     parameters: array<string, mixed>,
     *     source_indicator_code: string,
     *     config_source: string
     *   }>
     * }
     */
    public function resolveForModule(
        ?AssessmentProfile $profile,
        AssessmentSource $source,
        CarbonInterface|string $asOfDate,
    ): array {
        $targetDate = $asOfDate instanceof CarbonInterface
            ? $asOfDate->toDateString()
            : Carbon::parse($asOfDate)->toDateString();

        $canonical = self::CANONICAL_REGISTRY[$source->value] ?? [];
        if ($canonical === []) {
            return [
                'is_valid' => false,
                'error' => "Sumber penilaian {$source->value} tidak memiliki registri indikator kanonik.",
                'config_source' => 'invalid',
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'weight_sum' => '0.00',
                'indicators' => [],
            ];
        }

        $profileIndicators = collect();
        if ($profile !== null) {
            $profileIndicators = AssessmentIndicator::query()
                ->where('assessment_profile_id', $profile->id)
                ->where('source_module', $source->value)
                ->where('is_active', true)
                ->whereDate('effective_date', '<=', $targetDate)
                ->orderBy('id')
                ->get()
                ->keyBy('code');
        }

        $matchedCanonical = [];
        foreach (array_keys($canonical) as $code) {
            if ($profileIndicators->has($code)) {
                $matchedCanonical[$code] = $profileIndicators->get($code);
            }
        }

        // Case 1: Profile defines canonical indicators for this module -> Profile is AUTHORITATIVE!
        if ($matchedCanonical !== []) {
            $weightSum = '0.00';
            foreach ($matchedCanonical as $ind) {
                $weightSum = bcadd($weightSum, number_format((float) $ind->weight_pct, 2, '.', ''), 2);
            }

            if (bccomp($weightSum, '100.00', 2) !== 0) {
                return [
                    'is_valid' => false,
                    'error' => sprintf(
                        'Konfigurasi KPI tidak valid: total bobot indikator modul %s pada profil %s adalah %s%% (harus tepat 100.00%%).',
                        $source->shortLabel(),
                        $profile?->code ?? '—',
                        $weightSum
                    ),
                    'config_source' => 'invalid_profile_weights',
                    'profile_code' => $profile?->code,
                    'profile_version' => $profile?->version,
                    'weight_sum' => $weightSum,
                    'indicators' => [],
                ];
            }

            $resolved = [];
            foreach ($canonical as $code => $defaults) {
                /** @var AssessmentIndicator|null $ind */
                $ind = $matchedCanonical[$code] ?? null;

                if ($ind !== null) {
                    /** @var AssessmentFormula|null $formula */
                    $formula = $ind->resolveFormulaAt($targetDate);
                    $params = array_merge($defaults['parameters'], is_array($formula?->parameters_json) ? $formula->parameters_json : []);

                    $resolved[$code] = [
                        'code' => $code,
                        'name' => $ind->name,
                        'column' => $defaults['column'] ?? null,
                        'weight_pct' => number_format((float) $ind->weight_pct, 2, '.', ''),
                        'min_score' => number_format((float) $ind->min_score, 2, '.', ''),
                        'max_score' => number_format((float) $ind->max_score, 2, '.', ''),
                        'formula_version' => (int) ($formula?->version ?? 1),
                        'formula_type' => $formula?->formula_type->value ?? $defaults['formula_type'],
                        'formula_expression' => $formula?->formula_expression ?? $defaults['formula_expression'],
                        'effective_date' => $formula?->effective_date?->toDateString() ?? $ind->effective_date->toDateString(),
                        'parameters' => $params,
                        'source_indicator_code' => $ind->code,
                        'config_source' => 'profile',
                    ];
                } else {
                    // Canonical indicator not present while active canonical indicators sum to 100.00% -> 0.00% weight
                    $resolved[$code] = [
                        'code' => $code,
                        'name' => $defaults['name'],
                        'column' => $defaults['column'] ?? null,
                        'weight_pct' => '0.00',
                        'min_score' => '0.00',
                        'max_score' => '100.00',
                        'formula_version' => 1,
                        'formula_type' => $defaults['formula_type'],
                        'formula_expression' => $defaults['formula_expression'],
                        'effective_date' => $profile?->effective_date?->toDateString() ?? '2023-01-01',
                        'parameters' => $defaults['parameters'],
                        'source_indicator_code' => $code,
                        'config_source' => 'profile_excluded_zero_weight',
                    ];
                }
            }

            return [
                'is_valid' => true,
                'error' => null,
                'config_source' => 'profile_canonical',
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'weight_sum' => $weightSum,
                'indicators' => $resolved,
            ];
        }

        // Case 2: Profile uses legacy domain-descriptive codes (e.g. SEW-DEF) or no profile ->
        // Use canonical 100% standard weights, AND honor any explicitly published v2+ formula parameters
        // on whitelisted alias indicators effective at $targetDate!
        $aliases = self::LEGACY_PARAMETER_ALIASES[$source->value] ?? [];
        $resolved = [];
        $usedAlias = false;

        foreach ($canonical as $code => $defaults) {
            $params = $defaults['parameters'];
            $formulaVersion = 1;
            $formulaType = $defaults['formula_type'];
            $formulaExpr = $defaults['formula_expression'];
            $effectiveDate = $profile?->effective_date?->toDateString() ?? '2023-01-01';
            $sourceCode = $code;
            $indSource = 'default_canonical';
            $minScore = '0.00';
            $maxScore = '100.00';

            foreach ($aliases[$code] ?? [] as $aliasCode) {
                if (! $profileIndicators->has($aliasCode)) {
                    continue;
                }
                /** @var AssessmentIndicator $aliasInd */
                $aliasInd = $profileIndicators->get($aliasCode);
                $formula = $aliasInd->resolveFormulaAt($targetDate);

                // Honor explicitly versioned (v2+) formula overrides on legacy alias indicators
                if ($formula !== null && $formula->version >= 2) {
                    $params = array_merge($params, is_array($formula->parameters_json) ? $formula->parameters_json : []);
                    $formulaVersion = (int) $formula->version;
                    $formulaType = $formula->formula_type->value;
                    $formulaExpr = $formula->formula_expression;
                    $effectiveDate = $formula->effective_date->toDateString();
                    $sourceCode = $aliasInd->code;
                    $indSource = 'profile_alias_override';
                    $minScore = number_format((float) $aliasInd->min_score, 2, '.', '');
                    $maxScore = number_format((float) $aliasInd->max_score, 2, '.', '');
                    $usedAlias = true;
                    break;
                }
            }

            $resolved[$code] = [
                'code' => $code,
                'name' => $defaults['name'],
                'column' => $defaults['column'] ?? null,
                'weight_pct' => $defaults['weight'],
                'min_score' => $minScore,
                'max_score' => $maxScore,
                'formula_version' => $formulaVersion,
                'formula_type' => $formulaType,
                'formula_expression' => $formulaExpr,
                'effective_date' => $effectiveDate,
                'parameters' => $params,
                'source_indicator_code' => $sourceCode,
                'config_source' => $indSource,
            ];
        }

        return [
            'is_valid' => true,
            'error' => null,
            'config_source' => $usedAlias ? 'profile_alias_merged' : 'default_canonical',
            'profile_code' => $profile?->code,
            'profile_version' => $profile?->version,
            'weight_sum' => '100.00',
            'indicators' => $resolved,
        ];
    }

    /**
     * Extract a validated positive/non-negative numeric parameter as a BCMath string.
     *
     * @param  array<string, mixed>  $params
     */
    public function numericParam(array $params, string $key, string $default, string $min = '0', string $max = '1000'): string
    {
        if (! array_key_exists($key, $params) || ! is_numeric($params[$key])) {
            return $default;
        }

        $val = number_format((float) $params[$key], 4, '.', '');
        if (bccomp($val, $min, 4) < 0 || bccomp($val, $max, 4) > 0) {
            return $default;
        }

        return $val;
    }

    /**
     * Build snapshot-ready executed formula metadata map from resolved module indicators.
     *
     * @param  array<string, array<string, mixed>>  $resolvedIndicators
     * @return array<string, array<string, mixed>>
     */
    public function toExecutedFormulaSnapshot(array $resolvedIndicators): array
    {
        $out = [];
        foreach ($resolvedIndicators as $code => $meta) {
            $out[$code] = [
                'indicator_name' => $meta['name'],
                'source_indicator_code' => $meta['source_indicator_code'],
                'weight_pct' => $meta['weight_pct'],
                'version' => $meta['formula_version'],
                'formula_type' => $meta['formula_type'],
                'formula_expression' => $meta['formula_expression'],
                'parameters' => $meta['parameters'],
                'effective_date' => $meta['effective_date'],
                'config_source' => $meta['config_source'],
            ];
        }

        return $out;
    }
}
