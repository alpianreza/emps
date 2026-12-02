<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\PermanentEmployment\Services\PermanentRecommendationService;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Database\Seeder;

class PermanentRecommendationDemoSeeder extends Seeder
{
    public function run(): void
    {
        $period = AssessmentPeriod::query()->where('code', 'PER-2026-11')->first();
        if (! $period) {
            return;
        }

        $actor = User::query()->where('email', 'hrd.manager@ptyhs.com')->first()
            ?? User::query()->where('email', 'superadmin@ptyhs.com')->first();

        app(PermanentRecommendationService::class)->generateForPeriod($period, $actor?->id);
    }
}
