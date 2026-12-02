<?php

namespace Database\Seeders;

use App\Modules\Ie\Enums\SkillType;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use Illuminate\Database\Seeder;

class IeMasterSeeder extends Seeder
{
    public function run(): void
    {
        $prodDept = Department::query()->where('code', 'PROD')->first();
        $sections = Section::query()->get()->keyBy('code');

        $secId = static fn (?string $code): ?int => $code && isset($sections[$code]) ? $sections[$code]->id : null;

        $skills = [
            ['SKL-MCH-SNLS', 'Mesin Single Needle Lockstitch (Jarum 1)', SkillType::MACHINE, 'PROD-SEW', 'Pengoperasian, kontrol kecepatan, dan perawatan dasar mesin jarum 1'],
            ['SKL-MCH-OVL', 'Mesin Overlock 4/5 Benang (Obras)', SkillType::MACHINE, 'PROD-SEW', 'Pengoperasian, threading, dan kontrol tension mesin obras'],
            ['SKL-MCH-FLT', 'Mesin Flatlock / Coverstitch (Kam)', SkillType::MACHINE, 'PROD-SEW', 'Pengoperasian mesin kam untuk kelim rajut/knitwear presisi'],
            ['SKL-MCH-BRTK', 'Mesin Bartack & Buttonhole', SkillType::MACHINE, 'PROD-SEW', 'Pengoperasian mesin bartack penguat dan lubang kancing'],
            ['SKL-MCH-CUT', 'Mesin Straight Knife & Band Knife Cutting', SkillType::MACHINE, 'PROD-CUT', 'Pemotongan tumpukan kain akurat mengikuti garis marker'],
            ['SKL-MCH-EMB', 'Mesin Bordir Multi-Head Komputer', SkillType::MACHINE, 'PROD-EMB', 'Setting frame, benang, dan pemantauan program bordir multi-head'],
            ['SKL-MCH-PRT', 'Mesin Screen Printing Otomatis', SkillType::MACHINE, 'PROD-PRT', 'Setting screen, registrasi warna, dan curing hasil sablon'],
            ['SKL-OPR-COL', 'Operasi Pasang Kerah & Manset Presisi', SkillType::OPERATION, 'PROD-SEW', 'Penjahitan kerah/manset simetris dengan toleransi ≤ 2 mm'],
            ['SKL-OPR-ZIP', 'Operasi Pasang Resleting & Welt Pocket', SkillType::OPERATION, 'PROD-SEW', 'Operasi tingkat kesulitan tinggi (critical SMV) pada jaket/celana'],
            ['SKL-OPR-SLV', 'Operasi Pasang Lengan & Side Seam', SkillType::OPERATION, 'PROD-SEW', 'Penyatuan kerung lengan dan jahitan samping tanpa puckering'],
            ['SKL-OPR-MRK', 'Operasi Spreading, Marker & Bundling', SkillType::OPERATION, 'PROD-CUT', 'Penggelaran kain bebas tarikan, penomoran panel, dan bundling akurat'],
            ['SKL-OPR-FIN', 'Operasi Steam Press, Trimming & Spot Cleaning', SkillType::OPERATION, 'PROD-FIN', 'Penyetrikaan uap, pemotongan benang sisa, dan pembersihan noda'],
            ['SKL-OPR-PCK', 'Operasi Folding, Barcode Labeling & Carton Packing', SkillType::OPERATION, 'PROD-PCK', 'Pelipatan standar buyer, ketepatan hangtag/barcode, dan assortmen karton'],
            ['SKL-QLT-SLF', 'Self-Inspection & Deteksi Dini Cacat Jahitan', SkillType::QUALITY, null, 'Kemampuan mendeteksi cacat mandiri sebelum meneruskan ke stasiun berikutnya'],
        ];

        foreach ($skills as $s) {
            SkillCategory::query()->updateOrCreate(
                ['code' => $s[0]],
                [
                    'department_id' => $prodDept?->id,
                    'section_id' => $secId($s[3]),
                    'name' => $s[1],
                    'skill_type' => $s[2],
                    'description' => $s[4],
                    'is_active' => true,
                ]
            );
        }
    }
}
