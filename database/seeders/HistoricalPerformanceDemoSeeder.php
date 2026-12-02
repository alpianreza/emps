<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Historical\Services\HistoricalPerformanceService;
use App\Modules\Scoring\Enums\PeriodStatus;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Illuminate\Database\Seeder;

class HistoricalPerformanceDemoSeeder extends Seeder
{
    public function run(): void
    {
        $actor = User::query()->where('email', 'hrd.manager@ptyhs.com')->first()
            ?? User::query()->where('email', 'superadmin@ptyhs.com')->first();

        /** @var AutomatedScoringEngine $engine */
        $engine = app(AutomatedScoringEngine::class);
        /** @var HistoricalPerformanceService $historicalService */
        $historicalService = app(HistoricalPerformanceService::class);

        $empByCode = Employee::query()->get()->keyBy('employee_code');

        $historicalSpecs = [
            'PER-2023-ANNUAL' => [
                'name' => 'Evaluasi Tahunan 2023 (Arsip Terverifikasi)',
                'start_date' => '2023-01-01',
                'end_date' => '2023-12-31',
                'scores' => [
                    // Ani Lestari (Cutting Operator in 2023 -> KPI-CUTTING!)
                    'YHS12345' => ['hrd' => '84.00', 'production' => '76.00', 'qc' => '78.00', 'ie' => '74.00', 'hse' => '82.00', 'five_s' => '80.00'],
                ],
            ],
            'PER-2024-ANNUAL' => [
                'name' => 'Evaluasi Tahunan 2024 (Arsip Terverifikasi)',
                'start_date' => '2024-01-01',
                'end_date' => '2024-12-31',
                'scores' => [
                    // Ani Lestari (Cutting -> Sewing Jul 2024): Improving
                    'YHS12345' => ['hrd' => '90.00', 'production' => '83.00', 'qc' => '85.00', 'ie' => '80.00', 'hse' => '88.00', 'five_s' => '86.00'],
                    // Dedi Kurniawan (Cutting): Improving
                    'YHS10102' => ['hrd' => '92.00', 'production' => '88.00', 'qc' => '86.00', 'ie' => '85.00', 'hse' => '90.00', 'five_s' => '88.00'],
                    // Rina Marlina (Sewing): Improving
                    'YHS10103' => ['hrd' => '88.00', 'production' => '80.00', 'qc' => '79.00', 'ie' => '70.00', 'hse' => '88.00', 'five_s' => '80.00'],
                    // Yulia Puspita (Sewing): Improving
                    'YHS10104' => ['hrd' => '91.00', 'production' => '87.00', 'qc' => '90.00', 'ie' => '78.00', 'hse' => '92.00', 'five_s' => '88.00'],
                    // Nurhayati (Finishing): Stable High
                    'YHS10105' => ['hrd' => '94.00', 'production' => '92.00', 'qc' => '92.00', 'ie' => '80.00', 'hse' => '95.00', 'five_s' => '90.00'],
                    // Fajar Nugroho (Packing): Declining trajectory (82.5 -> 77.6 -> 70.6)
                    'YHS10106' => ['hrd' => '88.00', 'production' => '84.00', 'qc' => '80.00', 'ie' => '76.00', 'hse' => '84.00', 'five_s' => '82.00'],
                    // Wahyu Hidayat (Embroidery): Improving
                    'YHS10107' => ['hrd' => '92.00', 'production' => '86.00', 'qc' => '88.00', 'ie' => '82.00', 'hse' => '92.00', 'five_s' => '88.00'],
                ],
            ],
            'PER-2025-ANNUAL' => [
                'name' => 'Evaluasi Tahunan 2025 (Arsip Terverifikasi)',
                'start_date' => '2025-01-01',
                'end_date' => '2025-12-31',
                'scores' => [
                    'YHS12345' => ['hrd' => '96.00', 'production' => '91.00', 'qc' => '93.00', 'ie' => '86.00', 'hse' => '95.00', 'five_s' => '92.00'],
                    'YHS10102' => ['hrd' => '96.00', 'production' => '93.00', 'qc' => '91.00', 'ie' => '91.00', 'hse' => '95.00', 'five_s' => '92.00'],
                    'YHS10103' => ['hrd' => '93.00', 'production' => '85.00', 'qc' => '82.00', 'ie' => '72.00', 'hse' => '93.00', 'five_s' => '84.00'],
                    'YHS10104' => ['hrd' => '95.00', 'production' => '92.00', 'qc' => '95.00', 'ie' => '82.00', 'hse' => '96.00', 'five_s' => '92.00'],
                    'YHS10105' => ['hrd' => '96.00', 'production' => '93.00', 'qc' => '93.00', 'ie' => '79.00', 'hse' => '96.00', 'five_s' => '90.00'],
                    'YHS10106' => ['hrd' => '84.00', 'production' => '81.00', 'qc' => '74.00', 'ie' => '68.00', 'hse' => '78.00', 'five_s' => '78.00'],
                    'YHS10107' => ['hrd' => '95.00', 'production' => '90.00', 'qc' => '91.00', 'ie' => '84.00', 'hse' => '96.00', 'five_s' => '92.00'],
                    // Taufik Rahman (2-year tenure: 2025 & 2026 -> normalized 37.50% / 62.50%)
                    'YHS10108' => ['hrd' => '88.00', 'production' => '86.00', 'qc' => '84.00', 'ie' => '66.00', 'hse' => '78.00', 'five_s' => '84.00'],
                ],
            ],
        ];

        foreach ($historicalSpecs as $code => $spec) {
            $period = AssessmentPeriod::query()->where('code', $code)->first();
            if (! $period) {
                $period = $engine->createPeriod([
                    'code' => $code,
                    'name' => $spec['name'],
                    'period_type' => PeriodType::ANNUAL,
                    'start_date' => $spec['start_date'],
                    'end_date' => $spec['end_date'],
                ], $actor?->id);

                foreach ($spec['scores'] as $empCode => $scores) {
                    if ($emp = $empByCode->get($empCode)) {
                        $engine->archiveVerifiedHistoricalResult(
                            $emp,
                            $period,
                            $scores,
                            "Arsip terverifikasi evaluasi kinerja tahunan {$code}",
                            $actor?->id
                        );
                    }
                }

                // Mark historical annual period formally locked
                $period->update([
                    'status' => PeriodStatus::LOCKED,
                    'locked_at' => $period->end_date->copy()->endOfDay(),
                    'locked_by' => $actor?->id,
                    'lock_reason' => "Penutupan buku evaluasi kinerja tahunan {$code}.",
                ]);
            }
        }

        // Synchronize multi-year weighted historical performance for all active employees
        $historicalService->syncAllEmployees($actor?->id);
    }
}
