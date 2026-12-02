<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Governance\Services\DataReconciliationAndAnomalyService;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;

class GovernanceDemoSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('email', 'superadmin@ptyhs.com')->first();
        if ($admin) {
            Auth::login($admin);
        }

        $period = AssessmentPeriod::query()->where('code', 'PER-2026-11')->first();
        if ($period) {
            app(DataReconciliationAndAnomalyService::class)->runReconciliationScan($period);
        }

        Auth::logout();
    }
}
