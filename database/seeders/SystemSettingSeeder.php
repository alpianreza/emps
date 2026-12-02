<?php

namespace Database\Seeders;

use App\Modules\Governance\Models\SystemSetting;
use Illuminate\Database\Seeder;

class SystemSettingSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['group' => 'company', 'key' => 'company_name', 'value' => 'PT YoungHyun Star', 'value_type' => 'string', 'description' => 'Nama resmi perusahaan pada laporan dan header'],
            ['group' => 'company', 'key' => 'company_code', 'value' => 'YHS', 'value_type' => 'string', 'description' => 'Kode perusahaan untuk NIK karyawan dan penomoran dokumen'],
            ['group' => 'company', 'key' => 'company_email_domain', 'value' => 'ptyhs.com', 'value_type' => 'string', 'description' => 'Domain resmi alamat email perusahaan'],
            ['group' => 'assessment', 'key' => 'historical_weight_latest_12m', 'value' => '50', 'value_type' => 'integer', 'description' => 'Bobot historis 12 bulan terakhir (%)'],
            ['group' => 'assessment', 'key' => 'historical_weight_prev_12m', 'value' => '30', 'value_type' => 'integer', 'description' => 'Bobot historis 12 bulan sebelumnya (%)'],
            ['group' => 'assessment', 'key' => 'historical_weight_earlier', 'value' => '20', 'value_type' => 'integer', 'description' => 'Bobot historis periode lebih awal (%)'],
            ['group' => 'assessment', 'key' => 'enable_smv_module', 'value' => 'false', 'value_type' => 'boolean', 'description' => 'Aktifkan modul SMV (Standard Minute Value) & input produksi per operator; nonaktifkan untuk mode Penilaian per Line (Non-SMV)'],
            ['group' => 'permanent_employment', 'key' => 'min_tenure_months_for_kartap', 'value' => '24', 'value_type' => 'integer', 'description' => 'Masa kerja minimum (bulan) untuk kelayakan rekomendasi pengangkatan karyawan tetap (PKWTT)'],
            ['group' => 'permanent_employment', 'key' => 'contract_expiry_warning_days', 'value' => '60', 'value_type' => 'integer', 'description' => 'Ambang hari peringatan kontrak PKWT mendekati berakhir'],
            ['group' => 'governance', 'key' => 'require_complete_data_for_kartap', 'value' => 'true', 'value_type' => 'boolean', 'description' => 'Blokir rekomendasi pengangkatan karyawan tetap apabila data sumber wajib belum lengkap'],
        ];

        foreach ($settings as $item) {
            SystemSetting::query()->updateOrCreate(['key' => $item['key']], $item);
        }
    }
}
