<?php

namespace App\Modules\Kpi\Enums;

use App\Modules\Governance\Models\SystemSetting;

enum AssessmentSource: string
{
    case HRD = 'hrd';
    case PRODUCTION = 'production';
    case QC = 'qc';
    case IE = 'ie';
    case HSE = 'hse';
    case FIVE_S = 'five_s';

    public function label(): string
    {
        return match ($this) {
            self::HRD => 'HRD (Absensi, Disiplin, Pelatihan)',
            self::PRODUCTION => 'Production / Operasional & SPV',
            self::QC => 'Quality Control (QC)',
            self::IE => 'Industrial Engineering & Skill Matrix',
            self::HSE => 'Keselamatan & Kesehatan Kerja (HSE)',
            self::FIVE_S => 'Audit 5R (Ringkas–Rajin)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::HRD => 'HRD',
            self::PRODUCTION => 'Kinerja / Produksi',
            self::QC => 'Kualitas / QC',
            self::IE => 'IE & Skill',
            self::HSE => 'K3 / HSE',
            self::FIVE_S => 'Audit 5R',
        };
    }

    public function plainDescription(): string
    {
        $smvEnabled = SystemSetting::isSmvEnabled();

        return match ($this) {
            self::HRD => 'Kehadiran fingerprint, ketepatan waktu, disiplin SP, pelatihan, dan berkas.',
            self::PRODUCTION => $smvEnabled
                ? 'Target produksi, produktivitas kerja aktual (SMV), dan rework produksi (tanpa downtime/fleksibilitas).'
                : 'Hasil kolektif per Line pada hari hadir: target produksi line, produktivitas manpower, dan konsistensi target harian.',
            self::QC => $smvEnabled
                ? 'Persentase defect aktual, First Pass Yield, dan rework berdasarkan hasil inspeksi QC aktual.'
                : 'Kualitas output per Line murni dari inspeksi QC (defect aktual, First Pass Yield, rework) pada hari hadir.',
            self::IE => 'Evaluasi kompetensi berkala (Level L0–L4): standar kompetensi, penguasaan mesin, dan operasi.',
            self::HSE => 'Penggunaan APD, kepatuhan SOP, checklist keselamatan 6-item, dan pelanggaran K3 terverifikasi.',
            self::FIVE_S => 'Kerapihan dan kebersihan area kerja individu berdasarkan 5 pilar 5R (Ringkas, Rapi, Resik, Rawat, Rajin).',
        };
    }

    public function barColorClass(): string
    {
        return match ($this) {
            self::HRD => 'bg-indigo-600',
            self::PRODUCTION => 'bg-blue-600',
            self::QC => 'bg-emerald-600',
            self::IE => 'bg-violet-600',
            self::HSE => 'bg-amber-500',
            self::FIVE_S => 'bg-teal-600',
        };
    }

    public function defaultWeight(): string
    {
        return match ($this) {
            self::HRD => '20.00',
            self::PRODUCTION => '25.00',
            self::QC => '20.00',
            self::IE => '15.00',
            self::HSE => '10.00',
            self::FIVE_S => '10.00',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::HRD => 'bg-indigo-50 text-indigo-700 ring-indigo-600/20',
            self::PRODUCTION => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::QC => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::IE => 'bg-violet-50 text-violet-700 ring-violet-600/20',
            self::HSE => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::FIVE_S => 'bg-teal-50 text-teal-700 ring-teal-600/20',
        };
    }
}
