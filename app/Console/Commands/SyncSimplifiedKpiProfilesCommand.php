<?php

namespace App\Console\Commands;

use App\Modules\Kpi\Services\KpiSimplifiedProfileSyncService;
use Illuminate\Console\Command;

class SyncSimplifiedKpiProfilesCommand extends Command
{
    protected $signature = 'kpi:sync-simplified-5r
        {--dry-run : Simulasikan perubahan tanpa menulis ke database}
        {--profile=* : Batasi ke kode profil KPI tertentu (opsional)}
        {--all-modules : Sinkronkan juga Production/QC/IE pada profil support non-produksi}
        {--effective-date=2023-01-01 : Tanggal efektif indikator kanonik baru (YYYY-MM-DD)}';

    protected $description = 'Sinkronisasi non-destruktif profil KPI eksisting ke 18 indikator Evidence-Based & standar 5R tanpa menghapus histori v1 atau mengubah HRD';

    public function handle(KpiSimplifiedProfileSyncService $syncService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $profiles = array_values(array_filter((array) $this->option('profile'), static fn ($v): bool => is_string($v) && trim($v) !== ''));
        $allModules = (bool) $this->option('all-modules');
        $effectiveDate = (string) $this->option('effective-date');

        $this->info($dryRun
            ? '=== DRY-RUN: Simulasi Sinkronisasi Profil KPI Evidence-Based & 5R ==='
            : '=== Sinkronisasi Non-Destruktif Profil KPI Evidence-Based & 5R ===');

        $result = $syncService->syncProfiles(
            dryRun: $dryRun,
            profileCodes: $profiles,
            syncAllModulesOnSupport: $allModules,
            effectiveDate: $effectiveDate,
            actorId: null,
        );

        $rows = [];
        foreach ($result['details'] as $d) {
            $rows[] = [
                $d['profile_code'],
                $d['job_family'],
                implode(',', $d['modules_synced']),
                $d['status'],
                "v{$d['version_before']} -> v{$d['version_after']}",
                count($d['deactivated']),
                count($d['created']),
                count($d['updated']),
                count($d['formulas_published']),
            ];
        }

        $this->table(
            ['Profil', 'Job Family', 'Modul Disinkron', 'Status', 'Versi', 'Nonaktif', 'Baru', 'Diperbarui', 'Formula Baru'],
            $rows
        );

        $this->newLine();
        $this->info(sprintf(
            'Ringkasan: %d profil dipindai | %d diperbarui | %d sudah sinkron | %d dinonaktifkan (non-destruktif) | %d dibuat | %d metadata diselaraskan | %d formula dipublikasikan | HRD: 0 perubahan.',
            $result['profiles_scanned'],
            $result['profiles_updated'],
            $result['profiles_skipped'],
            $result['indicators_deactivated'],
            $result['indicators_created'],
            $result['indicators_updated'],
            $result['formulas_published']
        ));

        return self::SUCCESS;
    }
}
