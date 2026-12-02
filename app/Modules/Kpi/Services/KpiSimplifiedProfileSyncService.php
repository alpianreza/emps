<?php

namespace App\Modules\Kpi\Services;

use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Non-destructive, idempotent synchronization service aligning existing KPI profiles
 * with the approved 18 simplified evidence-based non-HRD indicators and 5R terminology.
 *
 * Guarantees:
 * - ZERO rows deleted from assessment_indicators, assessment_formulas, assessment_weights, or assessment_snapshots.
 * - Historical v1 formula rows remain strictly immutable (PostgreSQL trigger safe).
 * - HRD indicators (source_module = 'hrd') and source weights (HRD 20% .. 5R 10%) are NEVER modified.
 * - Re-running is 100% idempotent (0 writes and no version bump when already aligned).
 */
class KpiSimplifiedProfileSyncService
{
    /**
     * Garment production-floor job families evaluated by canonical Production, QC, and IE scoring engines.
     *
     * @var list<string>
     */
    public const PRODUCTION_FLOOR_FAMILIES = [
        'cutting',
        'sewing',
        'finishing',
        'packing',
        'embroidery',
        'printing',
        'laundry',
        'sample_room',
        'ironing',
    ];

    /**
     * Authoritative descriptions & data sources for the 18 simplified canonical non-HRD indicators.
     *
     * @var array<string, array{description: string, data_source: string}>
     */
    private const INDICATOR_METADATA = [
        'PROD-TGT' => [
            'description' => 'Pencapaian output aktual (Earned SMV) terhadap target jam kerja aktual tanpa pengurangan downtime manual.',
            'data_source' => 'production_records + working_hours',
        ],
        'PROD-PRD' => [
            'description' => 'Produktivitas kerja aktual (Earned SMV dibagi Actual Working Minutes efektif + lembur).',
            'data_source' => 'production_records + working_hours',
        ],
        'PROD-RWK' => [
            'description' => 'Kualitas output produksi berdasarkan rasio rework terhadap output aktual.',
            'data_source' => 'production_records',
        ],
        'QC-DEF' => [
            'description' => 'Persentase defect aktual berdasarkan hasil inspeksi QC tanpa atribusi dugaan penyebab.',
            'data_source' => 'qc_inspections + defect_records',
        ],
        'QC-FPY' => [
            'description' => 'Persentase produk lolos inspeksi QC pertama kali berdasarkan hasil inspeksi aktual.',
            'data_source' => 'qc_inspections',
        ],
        'QC-RWK' => [
            'description' => 'Persentase rework aktual dari total produk terinspeksi QC.',
            'data_source' => 'rework_records + qc_inspections',
        ],
        'IE-SKL' => [
            'description' => 'Rata-rata kompetensi terverifikasi berkala skala baku L0–L4 pada tanggal akhir periode.',
            'data_source' => 'employee_skills + skill_assessments',
        ],
        'IE-MCH' => [
            'description' => 'Rata-rata kompetensi penguasaan mesin terverifikasi (fallback ke IE-SKL bila belum ada kategori mesin khusus).',
            'data_source' => 'employee_skills + skill_assessments',
        ],
        'IE-OPR' => [
            'description' => 'Rata-rata kompetensi penguasaan operasi pekerjaan terverifikasi (fallback ke IE-SKL bila belum ada kategori operasi khusus).',
            'data_source' => 'employee_skills + skill_assessments',
        ],
        'HSE-PPE' => [
            'description' => 'Kepatuhan penggunaan APD wajib sesuai risiko area kerja pada inspeksi K3 individu.',
            'data_source' => 'safety_inspections (individual)',
        ],
        'HSE-SOP' => [
            'description' => 'Kepatuhan prosedur keselamatan kerja operasional mesin & alat pada inspeksi K3 individu.',
            'data_source' => 'safety_inspections (individual)',
        ],
        'HSE-CHK' => [
            'description' => 'Rata-rata pemenuhan seluruh 6 item checklist keselamatan kerja terverifikasi.',
            'data_source' => 'safety_inspections.checklist_results (6 items)',
        ],
        'HSE-VIO' => [
            'description' => 'Catatan pelanggaran keselamatan kerja terverifikasi pada periode berjalan.',
            'data_source' => 'safety_violations (status=verified)',
        ],
        '5R-RINGKAS' => [
            'description' => 'Pemilahan barang perlu dan tidak perlu di area kerja individu (4 item checklist objektif).',
            'data_source' => 'five_s_audits (attribution=individual)',
        ],
        '5R-RAPI' => [
            'description' => 'Penataan alat kerja & komponen sesuai tempat dan label standar (4 item checklist objektif).',
            'data_source' => 'five_s_audits (attribution=individual)',
        ],
        '5R-RESIK' => [
            'description' => 'Kebersihan mesin, meja kerja, dan lingkungan stasiun kerja (4 item checklist objektif).',
            'data_source' => 'five_s_audits (attribution=individual)',
        ],
        '5R-RAWAT' => [
            'description' => 'Konsistensi standar visual 5R dan pemeliharaan kebersihan harian (4 item checklist objektif).',
            'data_source' => 'five_s_audits (attribution=individual)',
        ],
        '5R-RAJIN' => [
            'description' => 'Kedisiplinan menjalankan budaya 5R sesuai checklist audit (4 item checklist objektif).',
            'data_source' => 'five_s_audits (attribution=individual)',
        ],
    ];

    /**
     * Mode Per-Line Non-SMV indicator metadata overrides (used when enable_smv_module = false).
     *
     * @var array<string, array{description: string, data_source: string}>
     */
    private const LINE_NON_SMV_METADATA = [
        'PROD-TGT' => [
            'description' => 'Pencapaian output aktual Line (pcs) terhadap target harian Line pada hari hadir operator.',
            'data_source' => 'line_production_records + attendance_records',
        ],
        'PROD-PRD' => [
            'description' => 'Produktivitas manpower Line (output per orang-jam aktual dibanding standar target Line pada hari hadir).',
            'data_source' => 'line_production_records + attendance_records',
        ],
        'PROD-CST' => [
            'description' => 'Konsistensi pencapaian target harian Line (persentase hari hadir saat Line mencapai ≥ 95% target harian).',
            'data_source' => 'line_production_records + attendance_records',
        ],
        'QC-DEF' => [
            'description' => 'Persentase defect aktual Line murni dari inspeksi Tim QC pada hari hadir operator (tanpa atribusi dugaan).',
            'data_source' => 'line_qc_inspections + attendance_records',
        ],
        'QC-FPY' => [
            'description' => 'Persentase produk Line lolos inspeksi QC pertama kali (First Pass Yield) pada hari hadir operator.',
            'data_source' => 'line_qc_inspections + attendance_records',
        ],
        'QC-RWK' => [
            'description' => 'Persentase rework aktual Line dari total produk diperiksa Tim QC pada hari hadir operator.',
            'data_source' => 'line_qc_inspections + attendance_records',
        ],
    ];

    /**
     * @param  array<string, mixed>  $spec
     * @return array{description: string, data_source: string}
     */
    private function resolveIndicatorMetadata(string $code, array $spec, AssessmentSource $source): array
    {
        if (! SystemSetting::isSmvEnabled() && isset(self::LINE_NON_SMV_METADATA[$code])) {
            return self::LINE_NON_SMV_METADATA[$code];
        }

        return self::INDICATOR_METADATA[$code] ?? [
            'description' => (string) $spec['name'],
            'data_source' => $source->value,
        ];
    }

    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Synchronize KPI profiles non-destructively to the simplified evidence-based 18-indicator & 5R layout.
     *
     * @param  list<string>  $profileCodes  Optional filter of specific profile codes. Empty = all active profiles.
     * @return array{
     *   dry_run: bool,
     *   profiles_scanned: int,
     *   profiles_updated: int,
     *   profiles_skipped: int,
     *   indicators_deactivated: int,
     *   indicators_created: int,
     *   indicators_updated: int,
     *   formulas_published: int,
     *   details: list<array{
     *     profile_code: string,
     *     job_family: string,
     *     modules_synced: list<string>,
     *     status: string,
     *     version_before: int,
     *     version_after: int,
     *     deactivated: list<string>,
     *     created: list<string>,
     *     updated: list<string>,
     *     formulas_published: list<string>
     *   }>
     * }
     */
    public function syncProfiles(
        bool $dryRun = false,
        array $profileCodes = [],
        bool $syncAllModulesOnSupport = false,
        string $effectiveDate = '2023-01-01',
        ?int $actorId = null,
    ): array {
        $parsedDate = Carbon::parse($effectiveDate)->toDateString();

        $query = AssessmentProfile::query()
            ->where('is_active', true)
            ->orderBy('id');

        if ($profileCodes !== []) {
            $upperCodes = array_map(static fn (string $c): string => strtoupper(trim($c)), $profileCodes);
            $query->whereIn('code', $upperCodes);
        }

        $profiles = $query->get();

        $summary = [
            'dry_run' => $dryRun,
            'profiles_scanned' => $profiles->count(),
            'profiles_updated' => 0,
            'profiles_skipped' => 0,
            'indicators_deactivated' => 0,
            'indicators_created' => 0,
            'indicators_updated' => 0,
            'formulas_published' => 0,
            'details' => [],
        ];

        foreach ($profiles as $profile) {
            $detail = $this->syncSingleProfile($profile, $dryRun, $syncAllModulesOnSupport, $parsedDate, $actorId);
            $summary['details'][] = $detail;

            if ($detail['status'] === 'updated' || $detail['status'] === 'would_update') {
                $summary['profiles_updated']++;
                $summary['indicators_deactivated'] += count($detail['deactivated']);
                $summary['indicators_created'] += count($detail['created']);
                $summary['indicators_updated'] += count($detail['updated']);
                $summary['formulas_published'] += count($detail['formulas_published']);
            } else {
                $summary['profiles_skipped']++;
            }
        }

        return $summary;
    }

    /**
     * @return array{
     *   profile_code: string,
     *   job_family: string,
     *   modules_synced: list<string>,
     *   status: string,
     *   version_before: int,
     *   version_after: int,
     *   deactivated: list<string>,
     *   created: list<string>,
     *   updated: list<string>,
     *   formulas_published: list<string>
     * }
     */
    private function syncSingleProfile(
        AssessmentProfile $profile,
        bool $dryRun,
        bool $syncAllModulesOnSupport,
        string $effectiveDate,
        ?int $actorId,
    ): array {
        $isProductionFloor = in_array(strtolower((string) $profile->job_family), self::PRODUCTION_FLOOR_FAMILIES, true);

        // HSE & 5R are standardized across ALL 26+ company profiles.
        // Production, QC, and IE are synced to canonical 3+3+3 indicators on all garment production-floor profiles
        // (or on all profiles when --all-modules is explicitly requested). HRD is NEVER touched.
        $targetSources = ($isProductionFloor || $syncAllModulesOnSupport)
            ? [
                AssessmentSource::PRODUCTION,
                AssessmentSource::QC,
                AssessmentSource::IE,
                AssessmentSource::HSE,
                AssessmentSource::FIVE_S,
            ]
            : [
                AssessmentSource::HSE,
                AssessmentSource::FIVE_S,
            ];

        $plan = $this->buildProfileSyncPlan($profile, $targetSources);
        $hasChanges = $plan['deactivated'] !== []
            || $plan['created'] !== []
            || $plan['updated'] !== []
            || $plan['formulas_published'] !== [];

        $versionBefore = (int) $profile->version;
        $modulesSynced = array_map(static fn (AssessmentSource $s): string => $s->value, $targetSources);

        if (! $hasChanges) {
            return [
                'profile_code' => $profile->code,
                'job_family' => (string) $profile->job_family,
                'modules_synced' => $modulesSynced,
                'status' => 'up_to_date',
                'version_before' => $versionBefore,
                'version_after' => $versionBefore,
                'deactivated' => [],
                'created' => [],
                'updated' => [],
                'formulas_published' => [],
            ];
        }

        if ($dryRun) {
            return [
                'profile_code' => $profile->code,
                'job_family' => (string) $profile->job_family,
                'modules_synced' => $modulesSynced,
                'status' => 'would_update',
                'version_before' => $versionBefore,
                'version_after' => $versionBefore + 1,
                'deactivated' => $plan['deactivated'],
                'created' => $plan['created'],
                'updated' => $plan['updated'],
                'formulas_published' => $plan['formulas_published'],
            ];
        }

        $versionAfter = DB::transaction(function () use ($profile, $targetSources, $effectiveDate, $actorId, $plan, $versionBefore): int {
            $reason = 'Sinkronisasi non-destruktif profil KPI ke 18 indikator Evidence-Based & standar 5R (versi historis v1 dipertahankan).';

            foreach ($targetSources as $source) {
                $canonical = KpiRuntimeConfigResolver::canonicalRegistryFor($source);
                $canonicalCodes = array_keys($canonical);

                $existingByModule = AssessmentIndicator::query()
                    ->with('currentFormula')
                    ->where('assessment_profile_id', $profile->id)
                    ->where('source_module', $source->value)
                    ->orderBy('id')
                    ->get();

                // 1. Deactivate any active non-canonical / retired legacy indicators (NEVER delete!)
                foreach ($existingByModule as $ind) {
                    if ($ind->is_active && ! in_array($ind->code, $canonicalCodes, true)) {
                        $this->kpiConfigurationService->updateIndicatorMetadata(
                            $ind,
                            ['is_active' => false],
                            "Penonaktifan non-destruktif indikator lama {$ind->code} (digantikan standar Evidence-Based & 5R).",
                            $actorId
                        );
                    }
                }

                // 2. Create or align each canonical indicator in this source module
                foreach ($canonical as $code => $spec) {
                    $meta = $this->resolveIndicatorMetadata($code, $spec, $source);

                    /** @var AssessmentIndicator|null $existing */
                    $existing = $existingByModule->firstWhere('code', $code);

                    if ($existing === null) {
                        $this->kpiConfigurationService->createIndicator(
                            $profile,
                            [
                                'source_module' => $source,
                                'code' => $code,
                                'name' => (string) $spec['name'],
                                'description' => $meta['description'],
                                'data_source' => $meta['data_source'],
                                'weight_pct' => (string) $spec['weight'],
                                'min_score' => '0.00',
                                'max_score' => '100.00',
                                'effective_date' => $effectiveDate,
                                'is_active' => true,
                            ],
                            [
                                'formula_type' => FormulaType::from((string) $spec['formula_type']),
                                'formula_expression' => (string) $spec['formula_expression'],
                                'parameters_json' => $spec['parameters'],
                                'effective_date' => $effectiveDate,
                                'change_notes' => 'Formula standar Evidence-Based & 5R (sinkronisasi non-destruktif).',
                            ],
                            $actorId
                        );

                        continue;
                    }

                    if ($this->needsMetadataUpdate($existing, $spec, $meta)) {
                        $this->kpiConfigurationService->updateIndicatorMetadata(
                            $existing,
                            [
                                'name' => (string) $spec['name'],
                                'description' => $meta['description'],
                                'data_source' => $meta['data_source'],
                                'weight_pct' => (string) $spec['weight'],
                                'is_active' => true,
                            ],
                            $reason,
                            $actorId
                        );
                    }

                    if ($this->needsFormulaPublish($existing, $spec)) {
                        $currEffective = $existing->currentFormula?->effective_date?->toDateString() ?? $effectiveDate;
                        $publishDate = $effectiveDate >= $currEffective ? $effectiveDate : $currEffective;

                        $this->kpiConfigurationService->publishFormulaVersion(
                            $existing,
                            [
                                'formula_type' => FormulaType::from((string) $spec['formula_type']),
                                'formula_expression' => (string) $spec['formula_expression'],
                                'parameters_json' => $spec['parameters'],
                                'effective_date' => $publishDate,
                                'change_notes' => 'Penyelarasan formula ke standar Evidence-Based & 5R (versi historis tetap utuh).',
                            ],
                            $actorId
                        );
                    }
                }
            }

            $profile->increment('version');
            $profile->update(['updated_by' => $actorId]);
            $newVersion = (int) $profile->fresh()->version;

            $this->auditLogService->record(
                action: 'kpi_profile_simplified_synced',
                auditable: $profile,
                oldValues: ['version' => $versionBefore, 'deactivated_indicators' => $plan['deactivated']],
                newValues: [
                    'version' => $newVersion,
                    'created_indicators' => $plan['created'],
                    'updated_indicators' => $plan['updated'],
                    'formulas_published' => $plan['formulas_published'],
                ],
                reason: $reason,
                userId: $actorId,
            );

            return $newVersion;
        });

        return [
            'profile_code' => $profile->code,
            'job_family' => (string) $profile->job_family,
            'modules_synced' => $modulesSynced,
            'status' => 'updated',
            'version_before' => $versionBefore,
            'version_after' => $versionAfter,
            'deactivated' => $plan['deactivated'],
            'created' => $plan['created'],
            'updated' => $plan['updated'],
            'formulas_published' => $plan['formulas_published'],
        ];
    }

    /**
     * Inspect what changes a profile needs without mutating any state.
     *
     * @param  list<AssessmentSource>  $targetSources
     * @return array{
     *   deactivated: list<string>,
     *   created: list<string>,
     *   updated: list<string>,
     *   formulas_published: list<string>
     * }
     */
    private function buildProfileSyncPlan(AssessmentProfile $profile, array $targetSources): array
    {
        $deactivated = [];
        $created = [];
        $updated = [];
        $formulasPublished = [];

        foreach ($targetSources as $source) {
            $canonical = KpiRuntimeConfigResolver::canonicalRegistryFor($source);
            $canonicalCodes = array_keys($canonical);

            $existingByModule = AssessmentIndicator::query()
                ->with('currentFormula')
                ->where('assessment_profile_id', $profile->id)
                ->where('source_module', $source->value)
                ->orderBy('id')
                ->get();

            foreach ($existingByModule as $ind) {
                if ($ind->is_active && ! in_array($ind->code, $canonicalCodes, true)) {
                    $deactivated[] = $ind->code;
                }
            }

            foreach ($canonical as $code => $spec) {
                $meta = $this->resolveIndicatorMetadata($code, $spec, $source);

                /** @var AssessmentIndicator|null $existing */
                $existing = $existingByModule->firstWhere('code', $code);

                if ($existing === null) {
                    $created[] = $code;

                    continue;
                }

                if ($this->needsMetadataUpdate($existing, $spec, $meta)) {
                    $updated[] = $code;
                }

                if ($this->needsFormulaPublish($existing, $spec)) {
                    $formulasPublished[] = $code;
                }
            }
        }

        return [
            'deactivated' => $deactivated,
            'created' => $created,
            'updated' => $updated,
            'formulas_published' => $formulasPublished,
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array{description: string, data_source: string}  $meta
     */
    private function needsMetadataUpdate(AssessmentIndicator $existing, array $spec, array $meta): bool
    {
        $currentWeight = number_format((float) $existing->weight_pct, 2, '.', '');
        $targetWeight = number_format((float) $spec['weight'], 2, '.', '');

        return ! $existing->is_active
            || $existing->name !== (string) $spec['name']
            || (string) $existing->description !== $meta['description']
            || (string) $existing->data_source !== $meta['data_source']
            || bccomp($currentWeight, $targetWeight, 2) !== 0;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function needsFormulaPublish(AssessmentIndicator $existing, array $spec): bool
    {
        $formula = $existing->currentFormula;
        if ($formula === null) {
            return true;
        }

        $currParams = is_array($formula->parameters_json) ? $formula->parameters_json : [];
        $targetParams = is_array($spec['parameters']) ? $spec['parameters'] : [];
        ksort($currParams);
        ksort($targetParams);

        return $formula->formula_type->value !== (string) $spec['formula_type']
            || trim((string) $formula->formula_expression) !== trim((string) $spec['formula_expression'])
            || $currParams != $targetParams;
    }
}
