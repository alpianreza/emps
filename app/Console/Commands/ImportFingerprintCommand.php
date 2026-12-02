<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Hrd\Services\RawFingerprintCsvImportService;
use Illuminate\Console\Command;

class ImportFingerprintCommand extends Command
{
    protected $signature = 'epms:import-fingerprint {path : Path absolut file CSV export mesin fingerprint}';

    protected $description = 'Impor log mesin fingerprint CSV PT YoungHyun Star (reguler 07:30-16:30, lembur pagi <06:30, lembur hari libur, & Security 3 shift)';

    public function handle(RawFingerprintCsvImportService $service): int
    {
        $path = (string) $this->argument('path');
        if (! is_file($path)) {
            $this->error("File tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $this->info("Memproses file fingerprint: {$path}");
        $started = microtime(true);

        $res = $service->importFromPath($path, basename($path), null);

        $elapsed = round(microtime(true) - $started, 2);

        $this->newLine();
        $this->table(
            ['Metrik Impor Fingerprint', 'Jumlah'],
            [
                ['Periode Tanggal', ($res['date_from'] ?? '—').' s/d '.($res['date_to'] ?? '—')],
                ['Total Baris Mentah CSV', number_format($res['total_raw_lines'])],
                ['Baris Scan Valid', number_format($res['valid_scans'])],
                ['Baris Noise / PIN=0 Diabaikan', number_format($res['ignored_noise_lines'])],
                ['Karyawan Cocok (Total / Security)', number_format($res['matched_employees']).' ('.$res['security_employees'].' Security)'],
                ['Jadwal Kerja Ditulis', number_format($res['schedules_written'])],
                ['Absensi Harian Ditulis', number_format($res['imported'])],
                ['  • Hadir Tepat Waktu', number_format($res['present_days'])],
                ['  • Terlambat (>07:35 / >5 mnt shift)', number_format($res['late_days'])],
                ['  • Tidak Hadir / Tanpa Scan Hari Kerja', number_format($res['absent_days'])],
                ['  • Lembur Pagi (<06:30)', number_format($res['morning_overtime_days'])],
                ['  • Lembur Hari Libur (Sabtu/Minggu)', number_format($res['holiday_overtime_days'])],
                ['  • Shift Security (3 Shift 24/7)', number_format($res['security_shifts_imported'])],
                ['PIN Tidak Terdaftar', $res['unmatched_pins'] === [] ? '0' : implode(', ', $res['unmatched_pins'])],
                ['Waktu Proses', "{$elapsed} detik"],
            ]
        );

        return self::SUCCESS;
    }
}
