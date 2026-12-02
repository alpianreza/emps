<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Employee\Services\MasterlistExcelImportService;
use Illuminate\Console\Command;

class ImportMasterlistCommand extends Command
{
    protected $signature = 'epms:import-masterlist {path : Path lengkap berkas Masterlist Excel (.xls/.xlsx)} {--active-only : Hanya impor karyawan berstatus Kerja/Aktif}';

    protected $description = 'Impor Masterlist Karyawan PT YoungHyun Star (.xls / .xlsx) ke database EPMS secara idempoten';

    public function handle(MasterlistExcelImportService $importService): int
    {
        $path = (string) $this->argument('path');
        $includeExited = ! $this->option('active-only');
        $superAdmin = User::query()->where('email', 'superadmin@ptyhs.com')->first();

        $this->info("Memulai impor Masterlist: {$path}");
        $this->info($includeExited ? 'Mode: Seluruh Karyawan (Aktif Kerja + Historis Keluar)' : 'Mode: Hanya Karyawan Aktif (Kerja)');

        $start = microtime(true);
        $result = $importService->importFromPath($path, basename($path), $includeExited, $superAdmin?->id);
        $elapsed = number_format(microtime(true) - $start, 2);

        $this->newLine();
        $this->table(
            ['Metrik', 'Jumlah'],
            [
                ['Total Baris Dibaca', $result['total_read']],
                ['Karyawan Baru Ditambahkan', $result['created']],
                ['Karyawan Diperbarui', $result['updated']],
                ['Dilewati', $result['skipped']],
                ['Status Aktif (Kerja)', $result['active_imported']],
                ['Historis Keluar', $result['exited_imported']],
                ['Bagian/Line Baru Dibuat', $result['sections_created']],
                ['Jabatan Baru Dibuat', $result['positions_created']],
                ['Durasi', "{$elapsed} detik"],
            ]
        );

        if (! empty($result['errors'])) {
            $this->warn('Catatan baris dilewati:');
            foreach (array_slice($result['errors'], 0, 10) as $err) {
                $this->line(" - {$err}");
            }
        }

        return self::SUCCESS;
    }
}
