<?php

namespace App\Modules\Kpi\Services;

use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentFormula;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Single source of truth connecting KPI Profile configuration (weights, versioned formulas,
 * effective dates, and validated parameters) to the 5 simplified evidence-based non-HRD scoring
 * services (Production, QC, IE, HSE, and 5R) and immutable snapshots.
 */
class KpiRuntimeConfigResolver
{
    /**
     * Canonical simplified evidence-based indicator registry per non-HRD assessment source.
     *
     * - Production (25%): PROD-TGT (45%), PROD-PRD (35%), PROD-RWK (20%) — zero downtime/flexibility/manual flags.
     * - QC (20%):         QC-DEF (50%), QC-FPY (30%), QC-RWK (20%) — actual inspection totals, zero blame attribution.
     * - IE (15%):         IE-SKL (40%), IE-MCH (30%), IE-OPR (30%) — periodic L0–L4 competency, zero baseline delta.
     * - HSE (10%):        HSE-PPE (30%), HSE-SOP (25%), HSE-CHK (25%), HSE-VIO (20%) — zero hazard reporting.
     * - 5R (10%):         5R-RINGKAS (20%), 5R-RAPI (20%), 5R-RESIK (20%), 5R-RAWAT (20%), 5R-RAJIN (20%) — 20-item checklist.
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
                'name' => 'Pencapaian Target Produksi',
                'weight' => '45.00',
                'formula_type' => FormulaType::TARGET_ACHIEVEMENT->value,
                'formula_expression' => 'min(cap_max, (earned_standard_minutes / target_standard_minutes) * 100)',
                'parameters' => ['cap_max' => 100],
            ],
            'PROD-PRD' => [
                'name' => 'Produktivitas Kerja Aktual (SMV)',
                'weight' => '35.00',
                'formula_type' => FormulaType::PRODUCTIVITY->value,
                'formula_expression' => 'min(cap_max, (earned_standard_minutes / actual_working_minutes) * 100)',
                'parameters' => ['cap_max' => 100],
            ],
            'PROD-RWK' => [
                'name' => 'Kualitas Output / Rework Produksi',
                'weight' => '20.00',
                'formula_type' => FormulaType::DEFECT_RATE->value,
                'formula_expression' => 'max(0, 100 - ((rework_qty / actual_output) * 100 * penalty_multiplier))',
                'parameters' => ['penalty_multiplier' => 8],
            ],
        ],
        'qc' => [
            'QC-DEF' => [
                'name' => 'Persentase Defect Aktual',
                'weight' => '50.00',
                'formula_type' => FormulaType::DEFECT_RATE->value,
                'formula_expression' => 'max(0, 100 - ((actual_defect_qty / total_inspected_qty) * 100 * penalty_multiplier))',
                'parameters' => ['penalty_multiplier' => 12],
            ],
            'QC-FPY' => [
                'name' => 'First Pass Yield Aktual',
                'weight' => '30.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '((total_inspected_qty - actual_defect_qty) / total_inspected_qty) * 100',
                'parameters' => [],
            ],
            'QC-RWK' => [
                'name' => 'Persentase Rework Aktual',
                'weight' => '20.00',
                'formula_type' => FormulaType::DEFECT_RATE->value,
                'formula_expression' => 'max(0, 100 - ((actual_rework_qty / total_inspected_qty) * 100 * penalty_multiplier))',
                'parameters' => ['penalty_multiplier' => 10],
            ],
        ],
        'ie' => [
            'IE-SKL' => [
                'name' => 'Standar Kompetensi (Skill Matrix L0–L4)',
                'weight' => '40.00',
                'formula_type' => FormulaType::SKILL_BASED->value,
                'formula_expression' => 'avg(verified_skill_scores_L0_to_L4)',
                'parameters' => ['scale' => [0, 25, 50, 75, 100]],
            ],
            'IE-MCH' => [
                'name' => 'Penguasaan Mesin',
                'weight' => '30.00',
                'formula_type' => FormulaType::SKILL_BASED->value,
                'formula_expression' => 'avg(verified_machine_skill_scores)',
                'parameters' => [],
            ],
            'IE-OPR' => [
                'name' => 'Penguasaan Operasi / Pekerjaan',
                'weight' => '30.00',
                'formula_type' => FormulaType::SKILL_BASED->value,
                'formula_expression' => 'avg(verified_operation_skill_scores)',
                'parameters' => [],
            ],
        ],
        'hse' => [
            'HSE-PPE' => [
                'name' => 'Penggunaan APD (PPE)',
                'weight' => '30.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(ppe_compliant_checks / total_individual_checks) * 100',
                'parameters' => [],
            ],
            'HSE-SOP' => [
                'name' => 'Kepatuhan SOP Keselamatan',
                'weight' => '25.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(safety_sop_compliant_checks / total_individual_checks) * 100',
                'parameters' => [],
            ],
            'HSE-CHK' => [
                'name' => 'Checklist Keselamatan Kerja (6 Item)',
                'weight' => '25.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(six_item_checklist_compliance_score)',
                'parameters' => [],
            ],
            'HSE-VIO' => [
                'name' => 'Pelanggaran K3 Terverifikasi',
                'weight' => '20.00',
                'formula_type' => FormulaType::THRESHOLD->value,
                'formula_expression' => 'max(0, 100 - sum(verified_safety_violation_penalties))',
                'parameters' => ['minor' => 10, 'major' => 25, 'critical' => 50],
            ],
        ],
        'five_s' => [
            '5R-RINGKAS' => [
                'name' => 'Ringkas (Seiri)',
                'column' => 'seiri_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(seiri_score)',
                'parameters' => [],
            ],
            '5R-RAPI' => [
                'name' => 'Rapi (Seiton)',
                'column' => 'seiton_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(seiton_score)',
                'parameters' => [],
            ],
            '5R-RESIK' => [
                'name' => 'Resik (Seiso)',
                'column' => 'seiso_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(seiso_score)',
                'parameters' => [],
            ],
            '5R-RAWAT' => [
                'name' => 'Rawat (Seiketsu)',
                'column' => 'seiketsu_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(seiketsu_score)',
                'parameters' => [],
            ],
            '5R-RAJIN' => [
                'name' => 'Rajin (Shitsuke)',
                'column' => 'shitsuke_score',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => 'avg(shitsuke_score)',
                'parameters' => [],
            ],
        ],
    ];

    /**
     * Retired/legacy indicator codes removed from scoring under evidence-based simplification.
     * If a legacy DB profile still contains retired codes (pre-migration), the resolver safely
     * ignores the legacy weight layout and runs the simplified canonical registry while still
     * respecting versioned v2+ formula parameter overrides.
     *
     * @var array<string, list<string>>
     */
    private const RETIRED_CODES = [
        'production' => ['PROD-UTL', 'PROD-CMP', 'PROD-SOP', 'PROD-FLX'],
        'qc' => ['QC-RPT', 'QC-CMP', 'QC-SLF'],
        'ie' => ['IE-EFF', 'IE-MSK', 'IE-IMP'],
        'hse' => ['HSE-TRN', 'HSE-HZD', 'HSE-HZR'],
        'five_s' => [],
    ];

    /**
     * Direct backward-compatible 1:1 code aliases (e.g., legacy 5S-* codes mapped cleanly to 5R-*).
     *
     * @var array<string, array<string, string>>
     */
    private const DIRECT_CODE_ALIASES = [
        'five_s' => [
            '5R-RINGKAS' => '5S-SEIRI',
            '5R-RAPI' => '5S-SEITON',
            '5R-RESIK' => '5S-SEISO',
            '5R-RAWAT' => '5S-SEIKETSU',
            '5R-RAJIN' => '5S-SHITSUKE',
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
            'PROD-RWK' => ['SEW-PRW'],
        ],
        'qc' => [
            'QC-DEF' => ['SEW-DEF', 'CUT-DEF', 'FIN-DEF', 'EMB-DEF', 'PRT-DEF'],
            'QC-RWK' => ['SEW-RWK', 'FIN-RWK', 'LND-RWK'],
            'QC-FPY' => ['SEW-FPY', 'FIN-QLT', 'EMB-QLT', 'PRT-QLT'],
        ],
        'ie' => [
            'IE-SKL' => ['SEW-SKL', 'MTC-TEC'],
            'IE-MCH' => ['SEW-MCH', 'EMB-MCH'],
            'IE-OPR' => ['SEW-OPR'],
        ],
        'hse' => [],
        'five_s' => [
            '5R-RINGKAS' => ['5S-SEIRI'],
            '5R-RAPI' => ['5S-SEITON'],
            '5R-RESIK' => ['5S-SEISO'],
            '5R-RAWAT' => ['5S-SEIKETSU'],
            '5R-RAJIN' => ['5S-SHITSUKE'],
        ],
    ];

    /**
     * Canonical simplified Line-Based Non-SMV registry (active when enable_smv_module = false).
     * - Production (25%): PROD-TGT (45%), PROD-PRD (35% manpower productivity), PROD-CST (20% target consistency)
     * - QC (20%):         QC-DEF (50%), QC-FPY (30%), QC-RWK (20%) from actual Line QC inspections on attended days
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
    private const LINE_NON_SMV_REGISTRY = [
        'production' => [
            'PROD-TGT' => [
                'name' => 'Pencapaian Target Produksi Line',
                'weight' => '45.00',
                'formula_type' => FormulaType::TARGET_ACHIEVEMENT->value,
                'formula_expression' => 'min(cap_max, (total_line_actual_output / total_line_target_output) * 100)',
                'parameters' => ['cap_max' => 100],
            ],
            'PROD-PRD' => [
                'name' => 'Produktivitas Manpower Line',
                'weight' => '35.00',
                'formula_type' => FormulaType::PRODUCTIVITY->value,
                'formula_expression' => 'min(cap_max, avg_daily_manpower_productivity_pct)',
                'parameters' => ['cap_max' => 100],
            ],
            'PROD-CST' => [
                'name' => 'Konsistensi Pencapaian Target Line',
                'weight' => '20.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '(achieved_target_days / active_attended_line_days) * 100',
                'parameters' => ['consistency_threshold_pct' => 95],
            ],
        ],
        'qc' => [
            'QC-DEF' => [
                'name' => 'Persentase Defect Aktual Line',
                'weight' => '50.00',
                'formula_type' => FormulaType::DEFECT_RATE->value,
                'formula_expression' => 'max(0, 100 - ((line_actual_defect_qty / line_total_inspected_qty) * 100 * penalty_multiplier))',
                'parameters' => ['penalty_multiplier' => 12],
            ],
            'QC-FPY' => [
                'name' => 'First Pass Yield Aktual Line',
                'weight' => '30.00',
                'formula_type' => FormulaType::PERCENTAGE->value,
                'formula_expression' => '((line_total_inspected_qty - line_actual_defect_qty) / line_total_inspected_qty) * 100',
                'parameters' => [],
            ],
            'QC-RWK' => [
                'name' => 'Persentase Rework Aktual Line',
                'weight' => '20.00',
                'formula_type' => FormulaType::DEFECT_RATE->value,
                'formula_expression' => 'max(0, 100 - ((line_actual_rework_qty / line_total_inspected_qty) * 100 * penalty_multiplier))',
                'parameters' => ['penalty_multiplier' => 10],
            ],
        ],
    ];

    /**
     * Return canonical indicator definitions for a non-HRD source module,
     * automatically respecting the reversible enable_smv_module feature flag.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function canonicalRegistryFor(AssessmentSource $source, ?bool $smvEnabled = null): array
    {
        $useSmv = $smvEnabled ?? SystemSetting::isSmvEnabled();

        if (! $useSmv && isset(self::LINE_NON_SMV_REGISTRY[$source->value])) {
            return self::LINE_NON_SMV_REGISTRY[$source->value];
        }

        return self::CANONICAL_REGISTRY[$source->value] ?? [];
    }

    /**
     * Return retired indicator codes removed from scoring for audit verification.
     *
     * @return list<string>
     */
    public static function retiredCodesFor(AssessmentSource $source, ?bool $smvEnabled = null): array
    {
        $useSmv = $smvEnabled ?? SystemSetting::isSmvEnabled();
        $base = self::RETIRED_CODES[$source->value] ?? [];

        if ($source === AssessmentSource::PRODUCTION) {
            // In Non-SMV Line mode, PROD-RWK is inactive (replaced by PROD-CST); in SMV mode, PROD-CST is inactive.
            $base[] = $useSmv ? 'PROD-CST' : 'PROD-RWK';
        }

        return $base;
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

        $canonical = self::canonicalRegistryFor($source);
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

        // Detect whether the DB profile still carries retired / opposite-mode indicators
        $retiredList = self::retiredCodesFor($source);
        $hasRetiredIndicators = false;
        foreach ($retiredList as $retiredCode) {
            if ($profileIndicators->has($retiredCode)) {
                $hasRetiredIndicators = true;
                break;
            }
        }

        $directAliases = self::DIRECT_CODE_ALIASES[$source->value] ?? [];
        $matchedCanonical = [];
        foreach (array_keys($canonical) as $code) {
            if ($profileIndicators->has($code)) {
                $matchedCanonical[$code] = $profileIndicators->get($code);
            } elseif (isset($directAliases[$code]) && $profileIndicators->has($directAliases[$code])) {
                $matchedCanonical[$code] = $profileIndicators->get($directAliases[$code]);
            }
        }

        // Case 1: Profile defines current canonical indicators (without retired legacy layout) -> Profile is AUTHORITATIVE!
        if ($matchedCanonical !== [] && ! $hasRetiredIndicators) {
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
                        'name' => $source === AssessmentSource::FIVE_S ? $defaults['name'] : $ind->name,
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

        // Case 2: Profile uses domain-descriptive codes (e.g. SEW-DEF), retired legacy layout, or no profile ->
        // Use simplified canonical 100% standard weights, AND honor any explicitly published v2+ formula parameters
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

            $candidateCodes = array_merge([$code], $aliases[$code] ?? []);
            foreach ($candidateCodes as $aliasCode) {
                if (! $profileIndicators->has($aliasCode)) {
                    continue;
                }
                /** @var AssessmentIndicator $aliasInd */
                $aliasInd = $profileIndicators->get($aliasCode);
                $formula = $aliasInd->resolveFormulaAt($targetDate);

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
