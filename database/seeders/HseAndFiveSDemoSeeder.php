<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\InspectionStatus;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationType;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Services\HseService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class HseAndFiveSDemoSeeder extends Seeder
{
    public function run(): void
    {
        $hseOfficer = User::query()->updateOrCreate(
            ['email' => 'hse.officer@ptyhs.com'],
            [
                'name' => 'Rizky Ramadhan (HSE Officer)',
                'username' => 'YHS10117',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $hseOfficer->syncRoles([RoleName::HSE_OFFICER->value]);

        $hseEmp = Employee::query()->where('employee_code', 'YHS10117')->first();
        if ($hseEmp && ! $hseOfficer->employee_id) {
            $hseOfficer->update(['employee_id' => $hseEmp->id]);
        }

        $fiveSAuditor = User::query()->updateOrCreate(
            ['email' => 'fives.auditor@ptyhs.com'],
            [
                'name' => 'Tim Auditor 5S PT YoungHyun Star',
                'username' => 'YHS5SAUD',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $fiveSAuditor->syncRoles([RoleName::FIVE_S_AUDITOR->value]);

        $empByCode = Employee::query()->get()->keyBy('employee_code');
        $prodDept = Department::query()->where('code', 'PROD')->first();
        $sewSec = Section::query()->where('code', 'PROD-SEW')->first();
        $cutSec = Section::query()->where('code', 'PROD-CUT')->first();
        $plant1 = WorkLocation::query()->where('code', 'PLANT-01')->first();

        /** @var HseService $hseService */
        $hseService = app(HseService::class);

        if (! SafetyInspection::query()->exists() && $prodDept && $plant1) {
            // 1. Area-Only HSE Inspection (MUST NOT penalize any individual employee!)
            $hseService->recordInspection([
                'inspection_date' => '2026-11-05',
                'work_location_id' => $plant1->id,
                'department_id' => $prodDept->id,
                'section_id' => $sewSec?->id,
                'attribution_scope' => AttributionScope::AREA_ONLY,
                'ppe_compliant' => true,
                'safety_sop_compliant' => false,
                'findings' => 'Area lorong belakang Line Sewing A sempat terhalang troli karton kosong (temuan area — bukan kesalahan individu).',
                'corrective_action' => 'Koordinator logistik telah menata ulang jalur parkir troli.',
                'status' => InspectionStatus::CLOSED,
            ], [
                'ppe_worn' => true,
                'machine_guard' => true,
                'safety_sop' => false,
                'cable_electrical' => true,
                'ergonomic_posture' => true,
                'emergency_access' => false,
            ], null, $hseOfficer->id);

            // 2. Individual HSE Inspections for the 8 core production operators (Nov 2026)
            $individualHse = [
                ['YHS12345', '2026-11-06', true, true, 2, 'APD lengkap, pelindung jarum aktif, proaktif melaporkan kabel pedal aus sebelum terjadi insiden.'],
                ['YHS10102', '2026-11-06', true, true, 1, 'Sarung tangan besi cutting dipakai konsisten, melaporkan kelonggaran baut meja potong.'],
                ['YHS10103', '2026-11-07', true, true, 0, 'Patuh APD dan Safety SOP stasiun obras.'],
                ['YHS10104', '2026-11-07', true, true, 1, 'Patuh APD lengkap, melaporkan lampu meja berkedip ke tim Maintenance.'],
                ['YHS10105', '2026-11-09', true, true, 0, 'Pengoperasian setrika uap sesuai prosedur pengaman panas.'],
                ['YHS10106', '2026-11-09', false, true, 0, 'Tidak mengenakan masker saat area berdebu karton; telah diberi pembinaan langsung.'],
                ['YHS10107', '2026-11-10', true, true, 1, 'Earplug dan pelindung sensor bordir dipatuhi penuh.'],
                ['YHS10108', '2026-11-10', true, false, 0, 'Penanganan wadah tinta sablon belum ditutup rapat setelah tuang.'],
            ];

            foreach ($individualHse as $row) {
                if ($emp = $empByCode->get($row[0])) {
                    $hseService->recordInspection([
                        'employee_id' => $emp->id,
                        'inspection_date' => $row[1],
                        'attribution_scope' => AttributionScope::INDIVIDUAL,
                        'ppe_compliant' => $row[2],
                        'safety_sop_compliant' => $row[3],
                        'hazard_reported_count' => $row[4],
                        'findings' => $row[5],
                        'status' => InspectionStatus::CLOSED,
                    ], HseService::defaultChecklist($row[2], $row[3]), null, $hseOfficer->id);
                }
            }

            // 3. Individual Safety Violations (1 Verified for Fajar, 1 Reported pending review for Taufik)
            if ($fajar = $empByCode->get('YHS10106')) {
                $hseService->recordViolation($fajar, [
                    'violation_date' => '2026-11-09',
                    'violation_type' => ViolationType::PPE,
                    'severity' => ViolationSeverity::MINOR,
                    'description' => 'Tidak menggunakan masker pelindung debu di area packing karton saat inspeksi rutin.',
                    'corrective_action' => 'Penggunaan masker langsung dipatuhi dan dicatat dalam briefing pagi.',
                ], null, true, $hseOfficer->id);
            }

            if ($taufik = $empByCode->get('YHS10108')) {
                $hseService->recordViolation($taufik, [
                    'violation_date' => '2026-11-12',
                    'violation_type' => ViolationType::SAFETY_SOP,
                    'severity' => ViolationSeverity::MINOR,
                    'description' => 'Wadah solvent pembersih screen belum ditutup setelah pemakaian (menunggu verifikasi supervisor/HSE).',
                    'corrective_action' => 'Pelatihan singkat penanganan B3 area printing.',
                ], null, false, $hseOfficer->id);
            }
        }

        /** @var FiveSService $fiveSService */
        $fiveSService = app(FiveSService::class);

        if (! FiveSAudit::query()->exists() && $prodDept && $plant1) {
            $allPass = static function (): array {
                $map = [];
                foreach (FiveSPillar::cases() as $p) {
                    foreach (array_keys($p->checklistItems()) as $k) {
                        $map[$p->value][$k] = true;
                    }
                }

                return $map;
            };

            // 1. Area-Only 5S Audit with LOW score (65.00%) — MUST NOT affect individual operator scores!
            $areaChecklist = $allPass();
            $areaChecklist['seiri']['aisle_clear'] = false;
            $areaChecklist['seiri']['reject_bin_clear'] = false;
            $areaChecklist['seiton']['wip_aligned'] = false;
            $areaChecklist['seiton']['chair_cable_neat'] = false;
            $areaChecklist['seiso']['floor_clean'] = false;
            $areaChecklist['seiketsu']['visual_std_followed'] = false;
            $areaChecklist['shitsuke']['daily_habit'] = false;

            $fiveSService->recordAudit([
                'audit_date' => '2026-11-08',
                'work_location_id' => $plant1->id,
                'department_id' => $prodDept->id,
                'section_id' => $cutSec?->id,
                'attribution_scope' => AttributionScope::AREA_ONLY,
                'findings_summary' => 'Audit area umum gudang potong sementara — penumpukan sisa kain di zona transit (bukan atribusi individu).',
            ], $areaChecklist, [
                [
                    'pillar' => FiveSPillar::SEIRI,
                    'finding_description' => 'Sisa potongan kain di jalur transit Cutting belum diangkut ke area scrap.',
                    'corrective_action' => 'Penjadwalan angkut scrap dua kali sehari oleh tim kebersihan area.',
                    'due_date' => '2026-11-25',
                ],
            ], null, $fiveSAuditor->id);

            // 2. Individual 5S Audits for the 8 core production operators (Nov 2026)
            $makeChecklistWithFails = static function (array $fails) use ($allPass): array {
                $c = $allPass();
                foreach ($fails as [$pillar, $key]) {
                    $c[$pillar][$key] = false;
                }

                return $c;
            };

            // Ani Lestari (YHS12345): Perfect 100.00 across all 5 pillars!
            if ($ani = $empByCode->get('YHS12345')) {
                $fiveSService->recordAudit([
                    'employee_id' => $ani->id,
                    'audit_date' => '2026-11-11',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                    'findings_summary' => 'Stasiun jahit sangat bersih, tertata rapi, checklist harian lengkap — teladan 5S Line A.',
                ], $allPass(), [], null, $fiveSAuditor->id);
            }

            // Dedi Kurniawan (YHS10102): 95.00 (1 Seiso fail)
            if ($dedi = $empByCode->get('YHS10102')) {
                $fiveSService->recordAudit([
                    'employee_id' => $dedi->id,
                    'audit_date' => '2026-11-11',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                    'findings_summary' => 'Meja cutting rapi; terdapat sedikit debu kain di bawah meja potong.',
                ], $makeChecklistWithFails([['seiso', 'floor_clean']]), [], null, $fiveSAuditor->id);
            }

            // Rina Marlina (YHS10103): 85.00 + 1 Open Finding
            if ($rina = $empByCode->get('YHS10103')) {
                $fiveSService->recordAudit([
                    'employee_id' => $rina->id,
                    'audit_date' => '2026-11-12',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                    'findings_summary' => 'Bundle WIP melewati garis batas kuning dan sisa benang belum dibersihkan.',
                ], $makeChecklistWithFails([
                    ['seiton', 'wip_aligned'],
                    ['seiso', 'floor_clean'],
                    ['seiketsu', 'checklist_updated'],
                ]), [
                    [
                        'pillar' => FiveSPillar::SEITON,
                        'finding_description' => 'Tumpukan bundle WIP keluar dari kotak garis marking stasiun obras.',
                        'corrective_action' => 'Menata ulang keranjang WIP tepat di dalam kotak marking dan mengisi checklist harian.',
                        'due_date' => '2026-11-28',
                    ],
                ], null, $fiveSAuditor->id);
            }

            // Yulia Puspita (YHS10104): 95.00
            if ($yulia = $empByCode->get('YHS10104')) {
                $fiveSService->recordAudit([
                    'employee_id' => $yulia->id,
                    'audit_date' => '2026-11-12',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                    'findings_summary' => 'Penataan alat jahit baik, perlu perapihan sedikit kabel pedal.',
                ], $makeChecklistWithFails([['seiton', 'chair_cable_neat']]), [], null, $fiveSAuditor->id);
            }

            // Nurhayati (YHS10105): 90.00
            if ($nur = $empByCode->get('YHS10105')) {
                $fiveSService->recordAudit([
                    'employee_id' => $nur->id,
                    'audit_date' => '2026-11-13',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                    'findings_summary' => 'Area setrika bersih dan teratur.',
                ], $makeChecklistWithFails([
                    ['seiri', 'reject_bin_clear'],
                    ['seiketsu', 'checklist_updated'],
                ]), [], null, $fiveSAuditor->id);
            }

            // Fajar Nugroho (YHS10106): 75.00 + 1 Open Finding
            if ($fajar = $empByCode->get('YHS10106')) {
                $fiveSService->recordAudit([
                    'employee_id' => $fajar->id,
                    'audit_date' => '2026-11-13',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                    'findings_summary' => 'Meja packing masih tercampur label ukuran lama dan bekas lakban.',
                ], $makeChecklistWithFails([
                    ['seiri', 'no_unused_items'],
                    ['seiton', 'tools_labeled'],
                    ['seiso', 'floor_clean'],
                    ['seiketsu', 'prev_finding_sustained'],
                    ['shitsuke', 'daily_habit'],
                ]), [
                    [
                        'pillar' => FiveSPillar::SEIRI,
                        'finding_description' => 'Stiker barcode order sebelumnya masih menumpuk di meja packing aktif.',
                        'corrective_action' => 'Singkirkan seluruh label order selesai sebelum memulai lot baru.',
                        'due_date' => '2026-11-26',
                    ],
                ], null, $fiveSAuditor->id);
            }

            // Wahyu Hidayat (YHS10107): 95.00 & Taufik Rahman (YHS10108): 85.00
            if ($wahyu = $empByCode->get('YHS10107')) {
                $fiveSService->recordAudit([
                    'employee_id' => $wahyu->id,
                    'audit_date' => '2026-11-14',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                    'findings_summary' => 'Stasiun bordir rapi dan terawat.',
                ], $makeChecklistWithFails([['seiso', 'machine_clean']]), [], null, $fiveSAuditor->id);
            }

            if ($taufik = $empByCode->get('YHS10108')) {
                $fiveSService->recordAudit([
                    'employee_id' => $taufik->id,
                    'audit_date' => '2026-11-14',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                    'findings_summary' => 'Area rakel sablon perlu pembersihan lebih rutin setelah ganti warna.',
                ], $makeChecklistWithFails([
                    ['seiso', 'machine_clean'],
                    ['seiso', 'cleaning_tools_ready'],
                    ['shitsuke', 'daily_habit'],
                ]), [], null, $fiveSAuditor->id);
            }
        }
    }
}
