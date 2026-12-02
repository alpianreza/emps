<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Models\SkillAssessment;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Models\SmvStandard;
use App\Modules\Ie\Services\IeService;
use App\Modules\Production\Models\ProductionOperation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class IeDemoSeeder extends Seeder
{
    public function run(): void
    {
        $ieAdmin = User::query()->updateOrCreate(
            ['email' => 'ie.admin@ptyhs.com'],
            [
                'name' => 'Dimas Prasetyo (IE Admin)',
                'username' => 'YHS10111',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $ieAdmin->syncRoles([RoleName::IE_ADMIN->value]);

        $ieEmp = Employee::query()->where('employee_code', 'YHS10111')->first();
        if ($ieEmp && ! $ieAdmin->employee_id) {
            $ieAdmin->update(['employee_id' => $ieEmp->id]);
        }

        /** @var IeService $ieService */
        $ieService = app(IeService::class);

        // 1. Seed Versioned SMV Standards
        if (! SmvStandard::query()->exists()) {
            $ops = ProductionOperation::query()->get()->keyBy('operation_code');
            $smvRows = [
                ['OP-SEW-01', 'JKT-2026-88', '3.5000', '2026-01-15', 'Time study GSD standar pemasangan kerah jaket'],
                ['OP-SEW-02', 'JKT-2026-88', '2.8000', '2026-01-15', 'Time study GSD standar pemasangan resleting utama'],
                ['OP-SEW-03', 'TEE-2026-01', '1.2000', '2026-01-15', 'Time study GSD standar jahitan samping kaos'],
                ['OP-SEW-04', 'HDY-2026-14', '2.0000', '2026-02-01', 'Time study GSD standar pasang lengan hoodie'],
                ['OP-CUT-01', 'TEE-2026-01', '0.8000', '2026-01-15', 'Standar pemotongan tumpukan 60 ply'],
                ['OP-FIN-01', 'TEE-2026-01', '0.9000', '2026-01-15', 'Standar steam press & trimming akhir'],
                ['OP-PCK-01', 'TEE-2026-01', '0.7500', '2026-01-15', 'Standar folding, barcode & polybag'],
                ['OP-EMB-01', 'HDY-2026-14', '1.8000', '2026-02-01', 'Standar bordir dada 8.500 stitch'],
                ['OP-PRT-01', 'HDY-2026-14', '1.4000', '2026-02-01', 'Standar sablon plastisol 4 warna'],
            ];

            foreach ($smvRows as $row) {
                if (isset($ops[$row[0]])) {
                    $ieService->publishSmvStandard($ops[$row[0]], [
                        'style_code' => $row[1],
                        'smv_minutes' => $row[2],
                        'effective_date' => $row[3],
                        'notes' => $row[4],
                    ], $ieAdmin->id);
                }
            }
        }

        if (SkillAssessment::query()->exists()) {
            return;
        }

        $empByCode = Employee::query()->get()->keyBy('employee_code');
        $skills = SkillCategory::query()->get()->keyBy('code');

        if ($skills->isEmpty()) {
            return;
        }

        $record = static function (string $empCode, string $skillCode, SkillLevel $level, string $date, string $evidence, bool $verified = true) use ($empByCode, $skills, $ieService, $ieAdmin): void {
            $emp = $empByCode->get($empCode);
            $cat = $skills->get($skillCode);
            if (! $emp || ! $cat) {
                return;
            }

            $ieService->recordSkillAssessment($emp, $cat, [
                'new_level' => $level,
                'assessment_date' => $date,
                'evidence_notes' => $evidence,
                'verification_notes' => $verified ? 'Diverifikasi IE berdasarkan uji praktik lini.' : null,
            ], null, $verified, $ieAdmin->id);
        };

        // 1. Ani Lestari (YHS12345): Baseline L3 (June) -> Upgraded to Expert/Trainer L4 in Nov 2026!
        $record('YHS12345', 'SKL-MCH-SNLS', SkillLevel::L3, '2026-06-15', 'Uji kecepatan jarum 1 stabil 95% SMV tanpa cacat.');
        $record('YHS12345', 'SKL-MCH-OVL', SkillLevel::L3, '2026-06-15', 'Mampu mengoperasikan mesin obras 5 benang secara mandiri.');
        $record('YHS12345', 'SKL-OPR-COL', SkillLevel::L3, '2026-06-15', 'Pemasangan kerah jaket presisi toleransi < 2 mm.');
        $record('YHS12345', 'SKL-OPR-ZIP', SkillLevel::L3, '2026-06-15', 'Pemasangan resleting jaket mandiri tanpa rework.');
        $record('YHS12345', 'SKL-QLT-SLF', SkillLevel::L3, '2026-06-15', 'Konsisten melakukan self-check sebelum kirim ke stasiun berikutnya.');
        // Nov 2026 upgrades (shows positive Skill Improvement!)
        $record('YHS12345', 'SKL-MCH-SNLS', SkillLevel::L4, '2026-11-08', 'Lulus sertifikasi Trainer L4 — membimbing 3 operator baru Line A dengan efisiensi > 102%.');
        $record('YHS12345', 'SKL-OPR-COL', SkillLevel::L4, '2026-11-08', 'Kecepatan pasang kerah melampaui standar GSD 104% dengan zero defect.');

        // 2. Dedi Kurniawan (YHS10102 — Cutting)
        $record('YHS10102', 'SKL-MCH-CUT', SkillLevel::L4, '2026-06-20', 'Ahli mesin straight knife & band knife 60 ply.');
        $record('YHS10102', 'SKL-OPR-MRK', SkillLevel::L3, '2026-06-20', 'Spreading & bundling rapi dan akurat.');
        $record('YHS10102', 'SKL-QLT-SLF', SkillLevel::L2, '2026-06-20', 'Pemeriksaan panel awal masih dibantu QC.');
        $record('YHS10102', 'SKL-OPR-MRK', SkillLevel::L4, '2026-11-10', 'Memimpin efisiensi penggunaan kain (fabric utilization) > 98.5%.');
        $record('YHS10102', 'SKL-QLT-SLF', SkillLevel::L3, '2026-11-10', 'Mandiri melakukan verifikasi shade & nomor bundling.');

        // 3. Rina Marlina (YHS10103 — Sewing): Has 1 PENDING verification upgrade!
        $record('YHS10103', 'SKL-MCH-SNLS', SkillLevel::L3, '2026-07-05', 'Mandiri mengoperasikan mesin jarum 1 untuk operasi standar.');
        $record('YHS10103', 'SKL-MCH-OVL', SkillLevel::L2, '2026-07-05', 'Masih membutuhkan pengawasan supervisor pada kain elastis.');
        $record('YHS10103', 'SKL-OPR-SLV', SkillLevel::L3, '2026-07-05', 'Pasang lengan kaos sesuai standar SMV.');
        // Pending verification (will NOT change EmployeeSkill until IE verifies!)
        $record('YHS10103', 'SKL-MCH-OVL', SkillLevel::L3, '2026-11-18', 'Pengajuan naik level obras L2 → L3 setelah uji praktik 100 pcs dengan efisiensi 92%.', false);

        // 4. Yulia Puspita (YHS10104 — Sewing)
        $record('YHS10104', 'SKL-MCH-SNLS', SkillLevel::L3, '2026-07-10', 'Mandiri pada operasi jarum 1.');
        $record('YHS10104', 'SKL-MCH-FLT', SkillLevel::L3, '2026-07-10', 'Mandiri pada mesin flatlock/coverstitch.');
        $record('YHS10104', 'SKL-OPR-SLV', SkillLevel::L2, '2026-07-10', 'Perlu supervisi pada pasang lengan hoodie.');
        $record('YHS10104', 'SKL-OPR-SLV', SkillLevel::L3, '2026-11-09', 'Lulus uji operasi pasang lengan hoodie mandiri dengan efisiensi 96%.');

        // 5. Nurhayati (YHS10105 — Finishing)
        $record('YHS10105', 'SKL-OPR-FIN', SkillLevel::L3, '2026-07-15', 'Steam press dan spot cleaning mandiri sesuai standar buyer.');
        $record('YHS10105', 'SKL-QLT-SLF', SkillLevel::L3, '2026-07-15', 'Teliti memeriksa benang sisa sebelum packing.');

        // 6. Fajar Nugroho (YHS10106 — Packing)
        $record('YHS10106', 'SKL-OPR-PCK', SkillLevel::L2, '2026-07-20', 'Masih memerlukan pengecekan ulang kesesuaian label ukuran.');
        $record('YHS10106', 'SKL-QLT-SLF', SkillLevel::L1, '2026-07-20', 'Memerlukan bimbingan deteksi ketidaksesuaian barcode.');

        // 7. Wahyu Hidayat (YHS10107 — Embroidery)
        $record('YHS10107', 'SKL-MCH-EMB', SkillLevel::L4, '2026-06-25', 'Ahli pengoperasian & troubleshooting benang mesin bordir multi-head.');
        $record('YHS10107', 'SKL-QLT-SLF', SkillLevel::L3, '2026-06-25', 'Mandiri memeriksa kerapatan dan posisi bordir.');

        // 8. Taufik Rahman (YHS10108 — Printing)
        $record('YHS10108', 'SKL-MCH-PRT', SkillLevel::L3, '2026-07-01', 'Mandiri setting screen dan registrasi sablon 4 warna.');
        $record('YHS10108', 'SKL-QLT-SLF', SkillLevel::L2, '2026-07-01', 'Pemeriksaan konsistensi warna masih dibantu QC.');

        // 2. Automatically sync Nov 2026 Efficiency Records directly from Production SMV data
        $ieService->syncEfficiencyFromProduction('2026-11-01', '2026-11-30', $ieAdmin->id);
    }
}
