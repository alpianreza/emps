<?php

namespace App\Modules\FiveS\Enums;

enum FiveSPillar: string
{
    case SEIRI = 'seiri';
    case SEITON = 'seiton';
    case SEISO = 'seiso';
    case SEIKETSU = 'seiketsu';
    case SHITSUKE = 'shitsuke';

    public function label(): string
    {
        return match ($this) {
            self::SEIRI => 'Seiri (Ringkas)',
            self::SEITON => 'Seiton (Rapi)',
            self::SEISO => 'Seiso (Resik)',
            self::SEIKETSU => 'Seiketsu (Rawat)',
            self::SHITSUKE => 'Shitsuke (Rajin)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::SEIRI => 'Seiri',
            self::SEITON => 'Seiton',
            self::SEISO => 'Seiso',
            self::SEIKETSU => 'Seiketsu',
            self::SHITSUKE => 'Shitsuke',
        };
    }

    /**
     * Standard 4-item objective garment floor checklist per 5S pillar (25 points each = 100%).
     *
     * @return array<string, string>
     */
    public function checklistItems(): array
    {
        return match ($this) {
            self::SEIRI => [
                'no_unused_items' => 'Tidak ada barang/kain/alat tidak terpakai di meja kerja',
                'reject_bin_clear' => 'Kain sisa / reject dipisahkan pada wadah khusus berlabel',
                'tools_essential_only' => 'Hanya peralatan operasi aktif yang berada di area kerja',
                'aisle_clear' => 'Jalur lintasan kerja bebas dari tumpukan material',
            ],
            self::SEITON => [
                'tools_labeled' => 'Gunting, meteran, & jarum tersimpan di tempat bertanda',
                'wip_aligned' => 'Bundle WIP tertata rapi di dalam garis batas (marking)',
                'doc_in_holder' => 'Techpack & kartu bundle diletakkan pada holder standar',
                'chair_cable_neat' => 'Kabel mesin, pedal, & kursi tersusun rapi dan aman',
            ],
            self::SEISO => [
                'machine_clean' => 'Kepala mesin & meja bebas debu benang dan ceceran oli',
                'floor_clean' => 'Lantai area stasiun bersih dari potongan benang/kain',
                'needle_tray_clean' => 'Wadah jarum patah & tempat sampah tidak meluap',
                'cleaning_tools_ready' => 'Peralatan kebersihan stasiun bersih & siap pakai',
            ],
            self::SEIKETSU => [
                'visual_std_followed' => 'Standar visual 5S & batas warna area dipatuhi konsisten',
                'checklist_updated' => 'Checklist kebersihan harian stasiun terisi lengkap',
                'lighting_ergonomic' => 'Pencahayaan & penataan stasiun sesuai standar perawatan',
                'prev_finding_sustained' => 'Tidak ada pengulangan temuan 5S dari audit sebelumnya',
            ],
            self::SHITSUKE => [
                'daily_habit' => 'Kebiasaan membersihkan stasiun 5 menit sebelum pulang dijalankan',
                'uniform_badge' => 'Seragam, ID card, & atribut kerja sesuai ketentuan perusahaan',
                'audit_cooperation' => 'Responsif & proaktif menindaklanjuti masukan auditor 5S',
                'discipline_rules' => 'Tidak makan/minum/meletakkan barang pribadi di meja produksi',
            ],
        };
    }

    /**
     * Build a complete, explicit 5-pillar × 4-item (20-item) boolean checklist.
     *
     * @return array<string, array<string, bool>>
     */
    public static function allPassedChecklist(bool $defaultValue = true): array
    {
        $map = [];
        foreach (self::cases() as $pillar) {
            foreach (array_keys($pillar->checklistItems()) as $itemKey) {
                $map[$pillar->value][$itemKey] = $defaultValue;
            }
        }

        return $map;
    }

    /**
     * Verify that a checklist payload contains all 5 pillars and all 20 explicit boolean items
     * (never treating omitted/null items as passed).
     *
     * @return list<string> List of missing/invalid item descriptors (empty when 100% valid).
     */
    public static function validateChecklistCompleteness(mixed $checklist): array
    {
        if (! is_array($checklist) || $checklist === []) {
            return ['Seluruh 20 item checklist 5S (5 pilar) wajib diisi secara eksplisit.'];
        }

        $errors = [];
        $allowedPillars = array_map(static fn (self $p): string => $p->value, self::cases());
        foreach (array_keys($checklist) as $pKey) {
            if (! in_array((string) $pKey, $allowedPillars, true)) {
                $errors[] = "Pilar checklist 5S tidak dikenal: '{$pKey}'.";
            }
        }

        foreach (self::cases() as $pillar) {
            if (! array_key_exists($pillar->value, $checklist) || ! is_array($checklist[$pillar->value])) {
                $errors[] = "Pilar {$pillar->label()} belum diisi.";

                continue;
            }

            $expectedKeys = array_keys($pillar->checklistItems());
            foreach (array_keys($checklist[$pillar->value]) as $givenKey) {
                if (! in_array((string) $givenKey, $expectedKeys, true)) {
                    $errors[] = "Item checklist tidak dikenal pada pilar {$pillar->value}: '{$givenKey}'.";
                }
            }

            foreach ($expectedKeys as $itemKey) {
                if (! array_key_exists($itemKey, $checklist[$pillar->value])) {
                    $errors[] = "Item checklist {$pillar->value}.{$itemKey} belum dinilai.";
                } elseif (! is_bool($checklist[$pillar->value][$itemKey])) {
                    $errors[] = "Item checklist {$pillar->value}.{$itemKey} harus bernilai boolean (true/false), bukan kosong/null.";
                }
            }
        }

        return $errors;
    }
}
