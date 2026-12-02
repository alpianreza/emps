<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Illuminate\Database\Seeder;

class ScoringDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (AssessmentPeriod::query()->where('code', 'PER-2026-11')->exists()) {
            return;
        }

        $actor = User::query()->where('email', 'hrd.manager@ptyhs.com')->first()
            ?? User::query()->where('email', 'superadmin@ptyhs.com')->first();

        /** @var AutomatedScoringEngine $engine */
        $engine = app(AutomatedScoringEngine::class);

        $period = $engine->createPeriod([
            'code' => 'PER-2026-11',
            'name' => 'Penilaian Kinerja November 2026',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $actor?->id);

        $engine->calculatePeriod(
            $period,
            $actor?->id,
            'Kalkulasi otomatis perdana seluruh 6 sumber data periode November 2026.'
        );
    }
}
