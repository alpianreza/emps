<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
            QcMasterSeeder::class,
            IeMasterSeeder::class,
            DemoEmployeeAndUserSeeder::class,
            HrdDemoSeeder::class,
            ProductionDemoSeeder::class,
            QcDemoSeeder::class,
            IeDemoSeeder::class,
            HseAndFiveSDemoSeeder::class,
            ScoringDemoSeeder::class,
            HistoricalPerformanceDemoSeeder::class,
            PermanentRecommendationDemoSeeder::class,
            GovernanceDemoSeeder::class,
        ]);
    }
}
