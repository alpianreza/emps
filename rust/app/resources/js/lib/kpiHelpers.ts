export type SourceKey = 'hrd' | 'production' | 'qc' | 'ie' | 'hse' | 'five_s';

export interface SourceMeta {
    key: SourceKey;
    shortLabel: string;
    fullLabel: string;
    barColorClass: string;
    badgeClasses: string;
    defaultWeight: string;
    plainDescription: (smvEnabled: boolean) => string;
}

export const SOURCE_MODULES: SourceMeta[] = [
    {
        key: 'hrd',
        shortLabel: 'HRD',
        fullLabel: 'HRD (Absensi, Disiplin, Pelatihan)',
        barColorClass: 'bg-[#1E4D8C]',
        badgeClasses: 'bg-[#EEF4FC] text-[#1E4D8C] ring-[#1E4D8C]/20',
        defaultWeight: '20.00',
        plainDescription: () =>
            'Kehadiran fingerprint, ketepatan waktu, catatan disiplin (SP), kepatuhan jam kerja, dan pelatihan tambahan.',
    },
    {
        key: 'production',
        shortLabel: 'Kinerja / Produksi',
        fullLabel: 'Production / Operasional & SPV',
        barColorClass: 'bg-sky-600',
        badgeClasses: 'bg-sky-50 text-sky-700 ring-sky-600/20',
        defaultWeight: '25.00',
        plainDescription: (smv) =>
            smv
                ? 'Target produksi, produktivitas kerja aktual (SMV), dan rework produksi (tanpa downtime/fleksibilitas).'
                : 'Hasil kolektif per Line pada hari hadir: target produksi line, produktivitas manpower, dan konsistensi target harian.',
    },
    {
        key: 'qc',
        shortLabel: 'Kualitas / QC',
        fullLabel: 'Quality Control (QC)',
        barColorClass: 'bg-emerald-600',
        badgeClasses: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
        defaultWeight: '20.00',
        plainDescription: (smv) =>
            smv
                ? 'Persentase defect aktual, First Pass Yield, dan rework berdasarkan hasil inspeksi QC aktual.'
                : 'Kualitas output per Line murni dari inspeksi QC (defect aktual, First Pass Yield, rework) pada hari hadir.',
    },
    {
        key: 'ie',
        shortLabel: 'IE & Skill',
        fullLabel: 'Industrial Engineering & Skill Matrix',
        barColorClass: 'bg-violet-600',
        badgeClasses: 'bg-violet-50 text-violet-700 ring-violet-600/20',
        defaultWeight: '15.00',
        plainDescription: () =>
            'Evaluasi kompetensi berkala (Level L0–L4): standar kompetensi, penguasaan mesin, dan operasi.',
    },
    {
        key: 'hse',
        shortLabel: 'K3 / HSE',
        fullLabel: 'Keselamatan & Kesehatan Kerja (HSE)',
        barColorClass: 'bg-amber-500',
        badgeClasses: 'bg-amber-50 text-amber-800 ring-amber-600/25',
        defaultWeight: '10.00',
        plainDescription: () =>
            'Penggunaan APD, kepatuhan SOP, checklist keselamatan 6-item, dan pelanggaran K3 terverifikasi.',
    },
    {
        key: 'five_s',
        shortLabel: 'Audit 5R',
        fullLabel: 'Audit 5R (Ringkas–Rajin)',
        barColorClass: 'bg-teal-600',
        badgeClasses: 'bg-teal-50 text-teal-700 ring-teal-600/20',
        defaultWeight: '10.00',
        plainDescription: () =>
            'Kerapihan dan kebersihan area kerja individu berdasarkan 5 pilar 5R (Ringkas, Rapi, Resik, Rawat, Rajin).',
    },
];

export const SOURCE_META_MAP: Record<string, SourceMeta> = Object.fromEntries(
    SOURCE_MODULES.map((m) => [m.key, m]),
);

export const FORMULA_TYPES = [
    { key: 'percentage', label: 'Persentase Capaian' },
    { key: 'target_achievement', label: 'Pencapaian Target' },
    { key: 'defect_rate', label: 'Pengurangan Poin Cacat / Defect' },
    { key: 'productivity', label: 'Produktivitas Kerja (SMV)' },
    { key: 'skill_based', label: 'Penilaian Keahlian (Level L0–L4)' },
    { key: 'threshold', label: 'Batas Standar / Penalti Bertingkat' },
    { key: 'weighted_average', label: 'Rata-rata Berbobot' },
    { key: 'historical_weighted', label: 'Skor Historis Berbobot' },
] as const;

export const WEIGHT_PRESETS: Record<
    'production' | 'support' | 'non_production',
    Record<SourceKey, { weight: string; required: boolean }>
> = {
    production: {
        hrd: { weight: '20.00', required: true },
        production: { weight: '25.00', required: true },
        qc: { weight: '20.00', required: true },
        ie: { weight: '15.00', required: true },
        hse: { weight: '10.00', required: true },
        five_s: { weight: '10.00', required: true },
    },
    support: {
        hrd: { weight: '25.00', required: true },
        production: { weight: '35.00', required: true },
        qc: { weight: '15.00', required: true },
        ie: { weight: '5.00', required: true },
        hse: { weight: '10.00', required: true },
        five_s: { weight: '10.00', required: true },
    },
    non_production: {
        hrd: { weight: '30.00', required: true },
        production: { weight: '40.00', required: true },
        qc: { weight: '10.00', required: true },
        ie: { weight: '0.00', required: false },
        hse: { weight: '10.00', required: true },
        five_s: { weight: '10.00', required: true },
    },
};

export function formatPct(value: number | string): string {
    const num = typeof value === 'string' ? Number.parseFloat(value) : value;
    if (!Number.isFinite(num)) return '0';
    return num.toFixed(2).replace(/\.?0+$/, '');
}

const ID_MONTHS = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'Mei',
    'Jun',
    'Jul',
    'Agu',
    'Sep',
    'Okt',
    'Nov',
    'Des',
];

export function formatIdDate(ymd: string | null | undefined): string {
    if (!ymd) return '-';
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd.trim());
    if (!match) return ymd;
    const year = match[1];
    const mIdx = Number.parseInt(match[2], 10) - 1;
    const day = match[3];
    const rest = ymd.trim().slice(10);
    return `${day} ${ID_MONTHS[mIdx] ?? match[2]} ${year}${rest}`;
}

const DATA_SOURCE_MAP: Record<string, string> = {
    'attendance_records + leave_records': 'Log Fingerprint & Data Cuti/Sakit Resmi',
    'attendance_records + attendance_schedules': 'Log Fingerprint & Jadwal Shift',
    'attendance_records + working_hours': 'Log Fingerprint & Jam Kerja Efektif',
    attendance_records: 'Rekap Absensi Fingerprint',
    'disciplinary_records (status=active)': 'Catatan Surat Peringatan (SP Aktif)',
    disciplinary_records: 'Catatan Disiplin & Peraturan Perusahaan',
    'training_records (category=hse)': 'Catatan Pelatihan K3 / HSE (Arsip Lama)',
    training_records: 'Catatan Pelatihan Karyawan (3 Tingkat: Sertifikasi, Wajib/Drill, Rutin)',
    employee_documents: 'Kelengkapan Berkas Master Karyawan',
    'employee_contracts + employee_documents': 'Arsip Kontrak PKWT/PKWTT & Dokumen',
    'line_production_records + attendance_records':
        'Output Harian Line & Absensi Hadir (Non-SMV)',
    'line_qc_inspections + attendance_records': 'Inspeksi QC Harian Line & Absensi Hadir',
    'production_records + production_targets': 'Laporan Output & Target Harian',
    'production_records + working_hours + downtime_records':
        'Laporan Output & Jam Kerja (Arsip Lama + Downtime)',
    'production_records + working_hours': 'Laporan Output & Jam Kerja Aktual',
    'production_records.sop_compliance_flag': 'Checklist Kepatuhan SOP Harian (Arsip Lama)',
    production_records: 'Laporan Output Produksi Harian',
    'qc_inspections + defect_records (root_cause=operator)':
        'Inspeksi QC & Defect (Arsip Lama: Atribusi Operator)',
    'qc_inspections + defect_records': 'Hasil Inspeksi QC & Catatan Defect Aktual',
    qc_inspections: 'Catatan Inspeksi QC Harian',
    qc_audit_verification: 'Hasil Audit Verifikasi QA / SPV QC',
    'defect_records (root_cause=operator)':
        'Catatan Defect QC (Arsip Lama: Atribusi Operator)',
    defect_records: 'Catatan Defect Hasil Inspeksi QC',
    'rework_records + qc_inspections': 'Catatan Rework & Hasil Inspeksi QC',
    'rework_records + production_records': 'Catatan Perbaikan Ulang (Rework)',
    rework_records: 'Catatan Perbaikan Ulang (Rework)',
    'employee_skills + skill_assessments': 'Asesmen Skill Matrix Terverifikasi (IE)',
    skill_assessments: 'Asesmen Skill Matrix (IE)',
    efficiency_records: 'Catatan Efisiensi SMV & Line Balancing',
    smv_standards: 'Master Standar SMV Style (IE)',
    'safety_inspections (individual)': 'Inspeksi K3 Individu (APD & SOP)',
    'safety_inspections.checklist_results (6 items)':
        'Checklist Keselamatan Kerja (6 Item Terverifikasi)',
    safety_inspections: 'Catatan Inspeksi Keselamatan Kerja (K3)',
    'safety_violations (status=verified)': 'Log Pelanggaran K3 Terverifikasi',
    'safety_violations + safety_inspections': 'Log Pelanggaran & Inspeksi K3',
    safety_violations: 'Log Pelanggaran Keselamatan Kerja (K3)',
    'five_s_audits (attribution=individual)': 'Audit 5R Area Kerja Individu',
    'five_s_audits + audit_findings': 'Audit 5R Individu (Arsip Lama + Temuan)',
    cutting_qc_logs: 'Log Cek Akurasi Potong Cutting',
    cutting_marker_records: 'Laporan Efisiensi Marker & Kain',
    cutting_bundling_checks: 'Pengecekan Bundling Panel Cutting',
    production_sop_audits: 'Audit Kepatuhan SOP Produksi',
    finishing_handling_audits: 'Audit Penanganan Produk Finishing',
    packing_audit_logs: 'Log Audit Isi Karton & Packing List',
    warehouse_stock_audits: 'Hasil Cycle Count / Stock Opname Gudang',
    warehouse_picking_logs: 'Log Picking Roll Kain & Aksesoris',
    warehouse_dispatch_logs: 'Log Distribusi Material ke Lini',
    warehouse_activity_logs: 'Log Aktivitas Bongkar Muat Gudang',
    warehouse_storage_audits: 'Audit FIFO/FEFO & Label Rak Gudang',
    maintenance_work_orders: 'Log Work Order Perbaikan Mesin (MTTR)',
    preventive_maintenance_logs: 'Jadwal & Realisasi Preventive Maintenance',
    'downtime_records (category=machine_breakdown)': 'Log Machine Breakdown / Downtime Mesin',
    'production_orders + ppic_schedules': 'Jadwal Induk & Realisasi Produksi (PPIC)',
    ppic_material_readiness: 'Status Kesiapan Kain & Trim (PPIC)',
    ppic_wip_audits: 'Audit Stok WIP & Alokasi (PPIC)',
    ppic_compliance_logs: 'Log Kepatuhan Jadwal PPIC',
    qa_audit_records: 'Hasil Audit Teknis & Buyer (QA)',
    qa_capa_records: 'Catatan Penyelesaian CAPA (QA)',
    qa_sop_checks: 'Verifikasi SOP Mutu & Kalibrasi (QA)',
    purchasing_po_logs: 'Log Purchase Order & Pengiriman Supplier',
    purchasing_cost_records: 'Catatan Harga Pembelian vs Budget',
    purchasing_audits: 'Audit Akurasi & Kelengkapan Dokumen PO',
    engineering_uptime_logs: 'Log Uptime Listrik & Fasilitas Pabrik',
    engineering_projects: 'Realisasi Proyek Instalasi & Modifikasi',
    engineering_energy_logs: 'Log Efisiensi Konsumsi Energi Listrik',
    engineering_inspections: 'Uji Kelayakan Teknis Fasilitas',
    utility_operation_logs: 'Log Operasional Boiler & Kompresor',
    utility_env_logs: 'Uji Baku Mutu WWTP / IPAL & Lingkungan',
    utility_incident_logs: 'Log Respons Gangguan Utilitas',
    utility_consumption_logs: 'Log Pemakaian Air & Bahan Bakar Boiler',
    sample_approvals: 'Status Approval Sampel Buyer',
    sample_orders: 'Log Tenggat Pengiriman Sampel',
    sample_qc_checks: 'Pengecekan Ukuran & Pola Techpack',
    laundry_batch_logs: 'Log Resep Kimia, Suhu & Batch Cuci',
    security_patrol_logs: 'Log Patroli Pos & Buku Mutasi Shift',
    security_sop_audits: 'Checklist SOP Pemeriksaan Keluar-Masuk',
    security_incident_logs: 'Berita Acara Insiden Keamanan',
    driver_trip_logs: 'Log Ketepatan Waktu Pengiriman (Trip)',
    vehicle_check_logs: 'Checklist Pengecekan Kendaraan Harian',
    driver_delivery_audits: 'Audit Surat Jalan, BBM & Safety Driving',
    admin_document_audits: 'Audit Akurasi Laporan & Data Entry',
    admin_service_logs: 'Log Penyelesaian Tugas / Input Sesuai SLA',
    admin_compliance_checks: 'Checklist Kesiapan Arsip & Audit',
};

export function humanizeDataSource(raw: string): string {
    const key = raw.trim();
    if (DATA_SOURCE_MAP[key]) return DATA_SOURCE_MAP[key];
    return key
        .replace(/_/g, ' ')
        .replace(/\+/g, ' & ')
        .replace(/\b\w/g, (ch) => ch.toUpperCase());
}

export function defaultFormulaTemplateForType(type: string): {
    expression: string;
    paramsJson: string;
} {
    switch (type) {
        case 'target_achievement':
            return {
                expression: 'min(cap_max, (earned_standard_minutes / target_standard_minutes) * 100)',
                paramsJson: JSON.stringify({ cap_max: 100 }, null, 2),
            };
        case 'defect_rate':
            return {
                expression:
                    'max(0, 100 - ((actual_defect_qty / total_inspected_qty) * 100 * penalty_multiplier))',
                paramsJson: JSON.stringify({ penalty_multiplier: 12 }, null, 2),
            };
        case 'productivity':
            return {
                expression: 'min(cap_max, (earned_standard_minutes / actual_working_minutes) * 100)',
                paramsJson: JSON.stringify({ cap_max: 100 }, null, 2),
            };
        case 'skill_based':
            return {
                expression: 'avg(verified_skill_scores_L0_to_L4)',
                paramsJson: JSON.stringify({ scale: [0, 25, 50, 75, 100] }, null, 2),
            };
        case 'threshold':
            return {
                expression: 'max(0, 100 - (verified_incidents * 15))',
                paramsJson: JSON.stringify({ penalty_per_incident: 15 }, null, 2),
            };
        default:
            return {
                expression: '(realisasi / target) * 100',
                paramsJson: JSON.stringify({ cap_max: 100 }, null, 2),
            };
    }
}

export interface VisualRuleFields {
    cap_max: string;
    target_min: string;
    penalty_multiplier: string;
    grace_minutes: string;
    sp1_penalty: string;
    sp2_penalty: string;
    sp3_penalty: string;
    minor_penalty: string;
    major_penalty: string;
    critical_penalty: string;
    sla_minutes: string;
    penalty_per_case: string;
    consistency_threshold: string;
    training_cert_score: string;
    training_mandatory_score: string;
    training_routine_score: string;
}

export function hydrateVisualRuleFields(rawJson: string | null | undefined): VisualRuleFields {
    let params: Record<string, unknown> = {};
    if (rawJson) {
        try {
            const parsed = JSON.parse(rawJson);
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                params = parsed as Record<string, unknown>;
            }
        } catch {
            // ignore malformed json
        }
    }
    const str = (v: unknown, fallback: string) =>
        v !== undefined && v !== null && String(v).trim() !== '' ? String(v) : fallback;

    return {
        cap_max: str(params.cap_max, '100'),
        target_min: params.target_min !== undefined && params.target_min !== null ? String(params.target_min) : '',
        penalty_multiplier: str(params.penalty_multiplier, '12'),
        grace_minutes: str(params.grace_minutes, '5'),
        sp1_penalty: str(params.sp1_penalty, '15'),
        sp2_penalty: str(params.sp2_penalty, '30'),
        sp3_penalty: str(params.sp3_penalty, '50'),
        minor_penalty: str(params.minor, '10'),
        major_penalty: str(params.major, '25'),
        critical_penalty: str(params.critical, '50'),
        sla_minutes: str(params.sla_minutes, '30'),
        penalty_per_case: str(
            params.penalty_per_violation ?? params.penalty_per_incident,
            '10',
        ),
        consistency_threshold: str(params.consistency_threshold_pct, '95'),
        training_cert_score: str(params.certification_score, '100'),
        training_mandatory_score: str(params.mandatory_score, '80'),
        training_routine_score: str(params.routine_score, '60'),
    };
}

function toInt(v: string, minVal = 0): number {
    const n = Number.parseInt(v, 10);
    return Number.isFinite(n) ? Math.max(minVal, n) : minVal;
}

export function syncVisualRuleToFormula(
    formulaType: string,
    indicatorCode: string,
    rules: VisualRuleFields,
    currentExpression: string,
): { expression: string; parametersJson: string } {
    const code = indicatorCode.toUpperCase();
    let expr = currentExpression;
    let params: Record<string, unknown> = {};

    if (code === 'HRD-TRN') {
        const cert = Math.min(100, toInt(rules.training_cert_score, 1));
        const mand = Math.min(100, toInt(rules.training_mandatory_score, 1));
        const rout = Math.min(100, toInt(rules.training_routine_score, 1));
        params = {
            certification_score: cert,
            mandatory_score: mand,
            routine_score: rout,
            certification_weight: 3,
            mandatory_weight: 2,
            routine_weight: 1,
        };
    } else if (formulaType === 'defect_rate') {
        const mult = toInt(rules.penalty_multiplier, 1);
        params = { penalty_multiplier: mult };
        if (/\*\s*\d+\)\)$/.test(expr)) {
            expr = expr.replace(/\*\s*\d+\)\)$/, `* ${mult}))`);
        }
    } else if (formulaType === 'productivity' || formulaType === 'target_achievement') {
        params = { cap_max: toInt(rules.cap_max, 1) };
    } else if (formulaType === 'skill_based') {
        params = { scale: [0, 25, 50, 75, 100] };
    } else if (formulaType === 'threshold') {
        if (code === 'HRD-DSP') {
            params = {
                sp1_penalty: toInt(rules.sp1_penalty, 0),
                sp2_penalty: toInt(rules.sp2_penalty, 0),
                sp3_penalty: toInt(rules.sp3_penalty, 0),
            };
        } else if (code === 'HSE-VIO') {
            params = {
                minor: toInt(rules.minor_penalty, 0),
                major: toInt(rules.major_penalty, 0),
                critical: toInt(rules.critical_penalty, 0),
            };
        } else if (code.includes('MTTR') || code.includes('RSP')) {
            params = { sla_minutes: toInt(rules.sla_minutes, 1) };
        } else {
            params = { penalty_per_incident: toInt(rules.penalty_per_case, 0) };
        }
    } else if (code === 'HRD-PNC') {
        params = { grace_minutes: toInt(rules.grace_minutes, 0) };
    } else if (code === 'HRD-REG') {
        params = { penalty_per_violation: toInt(rules.penalty_per_case, 0) };
    } else if (code === 'PROD-CST') {
        params = {
            consistency_threshold_pct: Math.min(100, toInt(rules.consistency_threshold, 1)),
        };
    } else {
        params = { cap_max: toInt(rules.cap_max, 1) };
        const tMin = Number.parseFloat(rules.target_min);
        if (rules.target_min.trim() !== '' && Number.isFinite(tMin)) {
            params.target_min = tMin;
        }
    }

    return {
        expression: expr,
        parametersJson: JSON.stringify(params, null, 2),
    };
}

export function buildFormulaPreviewLines(
    formulaType: string,
    indicatorCode: string,
    rules: VisualRuleFields,
    smvEnabled: boolean,
): string[] {
    const code = indicatorCode.toUpperCase();
    const cap = toInt(rules.cap_max, 1);

    if (formulaType === 'defect_rate') {
        const mult = toInt(rules.penalty_multiplier, 1);
        return [
            'Cacat / rework aktual 0% → Skor sempurna 100',
            `Cacat / rework aktual 1% → 100 − (1 × ${mult}) = Skor ${Math.max(0, 100 - mult)}`,
            `Cacat / rework aktual 2% → 100 − (2 × ${mult}) = Skor ${Math.max(0, 100 - 2 * mult)}`,
            `Cacat / rework aktual 5% → 100 − (5 × ${mult}) = Skor ${Math.max(0, 100 - 5 * mult)}`,
            'Berbasis data aktual hasil inspeksi / produksi (tanpa atribusi dugaan penyebab)',
        ];
    }

    if (formulaType === 'threshold') {
        if (code === 'HRD-DSP') {
            const p1 = toInt(rules.sp1_penalty, 0);
            const p2 = toInt(rules.sp2_penalty, 0);
            const p3 = toInt(rules.sp3_penalty, 0);
            return [
                'Tanpa SP aktif → Skor 100',
                `SP1 aktif → Skor ${Math.max(0, 100 - p1)} (potongan -${p1})`,
                `SP2 aktif → Skor ${Math.max(0, 100 - p2)} (potongan -${p2})`,
                `SP3 aktif → Skor ${Math.max(0, 100 - p3)} (potongan -${p3})`,
            ];
        }
        if (code === 'HSE-VIO') {
            const m = toInt(rules.minor_penalty, 0);
            const mj = toInt(rules.major_penalty, 0);
            const cr = toInt(rules.critical_penalty, 0);
            return [
                'Tanpa pelanggaran K3 terverifikasi → Skor 100',
                `1 Pelanggaran Ringan → Skor ${Math.max(0, 100 - m)} (-${m})`,
                `1 Pelanggaran Sedang → Skor ${Math.max(0, 100 - mj)} (-${mj})`,
                `1 Pelanggaran Kritis → Skor ${Math.max(0, 100 - cr)} (-${cr})`,
            ];
        }
        if (code.includes('MTTR') || code.includes('RSP')) {
            const sla = toInt(rules.sla_minutes, 1);
            return [
                `Rata-rata penanganan ≤ ${sla} menit → Skor 100 (sesuai SLA)`,
                `Melebihi target ${sla * 2} menit → Skor turun bertahap`,
            ];
        }
        const pen = toInt(rules.penalty_per_case, 0);
        return [
            '0 kasus/insiden → Skor 100',
            `1 kasus terverifikasi → Skor ${Math.max(0, 100 - pen)} (potongan -${pen})`,
            `2 kasus terverifikasi → Skor ${Math.max(0, 100 - pen * 2)} (potongan -${pen * 2})`,
        ];
    }

    if (formulaType === 'skill_based') {
        return [
            'L0 (Belum bisa) = 0 · L1 (Dasar) = 25 · L2 (Dibimbing) = 50',
            'L3 (Mandiri & Sesuai Target) = 75 · L4 (Ahli / Bisa Melatih) = 100',
        ];
    }

    if (formulaType === 'productivity') {
        if (!smvEnabled) {
            return [
                `Produktivitas manpower line 95% (output per orang-jam aktual vs standar target line) → Skor 95 (maks. ${cap})`,
                'Ditarik hanya pada hari hadir operator di line (tanpa SMV dan tanpa pengurangan downtime manual)',
            ];
        }
        return [
            `Produktivitas kerja aktual 95% (Earned SMV ÷ Jam Kerja Aktual) → Skor 95 (maks. ${cap})`,
            'Berbasis data produksi & jam kerja aktual tercatat (tanpa pengurangan downtime manual)',
        ];
    }

    if (code === 'PROD-CST') {
        const thr = Math.min(100, toInt(rules.consistency_threshold, 1));
        return [
            `Target harian Line tercapai ≥ ${thr}% pada 20 dari 20 hari hadir → Skor 100`,
            `Target harian Line tercapai ≥ ${thr}% pada 18 dari 20 hari hadir → Skor 90.00`,
            'Hanya menghitung hari kerja di mana operator tercatat hadir (absensi HRD)',
        ];
    }

    if (code === 'HRD-TRN') {
        const cert = Math.min(100, toInt(rules.training_cert_score, 1));
        const mand = Math.min(100, toInt(rules.training_mandatory_score, 1));
        const rout = Math.min(100, toInt(rules.training_routine_score, 1));
        return [
            `Sertifikasi / Post-Test lulus (bobot 3×) → Nilai Tinggi (maks. ${cert}, memakai skor post-test aktual bila diisi)`,
            `Training / Drill Wajib lulus (bobot 2×) → Nilai Sedang (${mand})`,
            `Training Rutin Perusahaan lulus (bobot 1×) → Nilai Kecil (${rout})`,
            'Nilai tambahan: jika karyawan belum pernah mengikuti pelatihan, skor dimulai dari 0',
        ];
    }

    if (code === 'HRD-PNC') {
        const g = toInt(rules.grace_minutes, 0);
        return [
            `Scan masuk terlambat ≤ ${g} menit dari jadwal → masih dianggap tepat waktu`,
            '19 dari 20 hari tepat waktu → Skor 95.00',
        ];
    }

    if (code === 'HRD-REG') {
        const p = toInt(rules.penalty_per_case, 0);
        return [
            'Patuh penuh Peraturan Perusahaan → Skor 100',
            `1 pelanggaran terverifikasi → Skor ${Math.max(0, 100 - p)} (potongan -${p})`,
        ];
    }

    if (code === 'HRD-ADM') {
        return [
            `4 dari 4 berkas inti lengkap (KTP, KK, Ijazah, Kontrak/SK) → Skor ${cap}`,
            '3 dari 4 berkas lengkap → Skor 75.00',
            '2 dari 4 berkas lengkap → Skor 50.00',
        ];
    }

    if (code === 'HSE-CHK') {
        return [
            '6 dari 6 item checklist K3 terpenuhi → Skor 100',
            '5 dari 6 item terpenuhi → Skor 83.33 · 4 dari 6 item → Skor 66.67',
        ];
    }

    if (code.startsWith('5R-')) {
        return [
            '4 dari 4 item checklist pilar 5R terpenuhi → Skor 100',
            '3 dari 4 item terpenuhi → Skor 75.00 · 2 dari 4 item → Skor 50.00',
            'Temuan audit 5R disimpan sebagai catatan tindak lanjut (tidak memotong skor individu)',
        ];
    }

    const lines = [
        `Realisasi 100% sesuai target → Skor 100 (batas maksimal ${cap})`,
        'Realisasi 90% dari target → Skor 90.00',
        'Realisasi 75% dari target → Skor 75.00',
    ];
    if (rules.target_min.trim() !== '' && Number.isFinite(Number.parseFloat(rules.target_min))) {
        lines.push(`Standar minimal yang diharapkan: ≥ ${rules.target_min}%`);
    }
    return lines;
}

export interface IndicatorHumanExplanation {
    sumber: string;
    caraHitung: string;
    catatan?: string;
}

export function getIndicatorHumanExplanation(
    ind: {
        code: string;
        source_module: string;
        data_source: string;
        formula_type: string | null;
        formula_parameters?: string | null;
    },
    smvEnabled: boolean,
): IndicatorHumanExplanation {
    const code = ind.code.toUpperCase();
    const rules = hydrateVisualRuleFields(ind.formula_parameters);
    const sourceLabel = humanizeDataSource(ind.data_source);

    if (code === 'HRD-ATT') {
        return {
            sumber: 'Rekap absensi mesin fingerprint harian & catatan izin/cuti/sakit resmi di menu Penilaian HRD.',
            caraHitung:
                'Dihitung dari rasio hari hadir terhadap hari kerja efektif, dibatasi penalti progresif jika ada mangkir (Alpha): 0 Alpha = 100, 1 Alpha = 85, 2 Alpha = 65, 3 Alpha = 45, 4 Alpha = 25, ≥5 Alpha = 0.',
            catatan: 'Cuti & sakit dengan surat sah tidak mengurangi nilai (0 penalti).',
        };
    }
    if (code === 'HRD-PNC') {
        return {
            sumber: 'Jam scan masuk fingerprint dibandingkan jadwal shift kerja di menu Penilaian HRD.',
            caraHitung: `Persentase hari hadir yang tepat waktu. Scan masuk terlambat maksimal ${rules.grace_minutes} menit masih dianggap tepat waktu; lewat dari itu mengurangi nilai ketepatan waktu.`,
        };
    }
    if (code === 'HRD-DSP') {
        return {
            sumber: 'Catatan Surat Peringatan (SP) yang masih aktif pada periode berjalan di menu Penilaian HRD.',
            caraHitung: `Tanpa SP aktif = nilai 100. Jika ada SP aktif, skor dipotong sesuai tingkatnya: SP1 (-${rules.sp1_penalty} poin), SP2 (-${rules.sp2_penalty} poin), SP3 (-${rules.sp3_penalty} poin).`,
        };
    }
    if (code === 'HRD-WHC') {
        return {
            sumber: 'Catatan keterlambatan masuk & jadwal kerja efektif karyawan di menu Penilaian HRD.',
            caraHitung:
                'Membandingkan jam kerja efektif (dikurangi menit keterlambatan masuk) terhadap standar jam kerja harian. Keterlambatan masuk mengurangi skor.',
            catatan: 'Pulang lebih awal tidak dikenakan penalti; hanya keterlambatan masuk yang dihitung.',
        };
    }
    if (code === 'HRD-TRN') {
        return {
            sumber: 'Catatan keikutsertaan & kelulusan pelatihan karyawan (Sertifikasi, Wajib/Drill, atau Rutin) di menu Penilaian HRD.',
            caraHitung: `Skor tambahan sesuai jenis pelatihan yang diikuti & lulus (Sertifikasi maks. ${rules.training_cert_score}, Wajib ${rules.training_mandatory_score}, Rutin ${rules.training_routine_score}).`,
            catatan: 'Jika karyawan belum pernah mengikuti pelatihan, nilainya dimulai dari 0.',
        };
    }
    if (code === 'PROD-TGT' || ind.formula_type === 'target_achievement') {
        return {
            sumber: smvEnabled
                ? 'Laporan output harian & standar target SMV di menu Produksi.'
                : 'Upload Excel Target Mingguan & laporan output harian per Line di menu Produksi.',
            caraHitung: `Total hasil produksi aktual dibagi target produksi lalu dikali 100 (maksimal ${rules.cap_max}).`,
            catatan: 'Hanya dihitung pada hari kerja ketika karyawan tercatat hadir.',
        };
    }
    if (code === 'PROD-PRD' || ind.formula_type === 'productivity') {
        return {
            sumber: smvEnabled
                ? 'Laporan output produksi & jam kerja aktual karyawan di menu Produksi.'
                : 'Laporan output harian & jumlah tenaga kerja hadir di Line pada menu Produksi.',
            caraHitung: smvEnabled
                ? `Membandingkan menit standar yang dihasilkan (SMV) terhadap jam kerja aktual (maksimal ${rules.cap_max}).`
                : `Membandingkan hasil output per orang-jam aktual terhadap standar target Line (maksimal ${rules.cap_max}).`,
            catatan: 'Hanya dihitung pada hari kerja ketika karyawan tercatat hadir.',
        };
    }
    if (code === 'PROD-CST') {
        return {
            sumber: 'Riwayat pencapaian target harian Line di menu Produksi & absensi kehadiran HRD.',
            caraHitung: `Persentase jumlah hari hadir di mana Line berhasil mencapai minimal ${rules.consistency_threshold}% dari target harian.`,
        };
    }
    if (code === 'QC-DEF') {
        return {
            sumber: 'Upload Excel QC Endline & QC Finishing di menu Kualitas / QC (digabung dengan hari hadir karyawan).',
            caraHitung: `Dimulai dari nilai 100, lalu dikurangi persentase barang cacat (defect) dikali penalti ${rules.penalty_multiplier}×. Contoh: cacat 0% = skor 100; cacat 2% = 100 − (2 × ${rules.penalty_multiplier}) = ${Math.max(0, 100 - 2 * Number(rules.penalty_multiplier || 12))}.`,
        };
    }
    if (code === 'QC-FPY') {
        return {
            sumber: 'Hasil inspeksi QC Endline & QC Finishing di menu Kualitas / QC.',
            caraHitung:
                'Persentase barang yang langsung lolos inspeksi QC pada pemeriksaan pertama tanpa cacat maupun perbaikan ulang.',
        };
    }
    if (code === 'QC-RWK') {
        return {
            sumber: 'Catatan jumlah barang perbaikan ulang (rework) dari inspeksi QC di menu Kualitas / QC.',
            caraHitung: `Dimulai dari nilai 100, lalu dikurangi persentase barang rework dikali penalti ${rules.penalty_multiplier}×. Jika 0% rework = skor sempurna 100.`,
        };
    }
    if (ind.source_module === 'ie' || ind.formula_type === 'skill_based') {
        return {
            sumber: 'Penilaian Skill Matrix (Grade A–D / Level L0–L4) yang diinput tim IE di menu IE & Skill.',
            caraHitung:
                'Rata-rata nilai penguasaan mesin/operasi yang sudah diverifikasi (L0 = 0, L1 = 25, L2 = 50, L3 = 75, L4 = 100).',
        };
    }
    if (code === 'HSE-VIO') {
        return {
            sumber: 'Catatan pelanggaran keselamatan kerja (K3) terverifikasi di menu K3 / HSE.',
            caraHitung: `Tanpa pelanggaran = nilai 100. Setiap pelanggaran terverifikasi memotong skor: Ringan (-${rules.minor_penalty}), Sedang (-${rules.major_penalty}), Kritis (-${rules.critical_penalty}).`,
        };
    }
    if (code === 'HSE-CHK' || code === 'HSE-APD' || code === 'HSE-SOP' || ind.source_module === 'hse') {
        return {
            sumber: 'Checklist inspeksi keselamatan kerja (6 poin K3: APD, SOP, area aman) di menu K3 / HSE.',
            caraHitung:
                'Jumlah poin keselamatan yang dipenuhi saat inspeksi dibagi total poin pemeriksaan, lalu dikali 100.',
        };
    }
    if (code.startsWith('5R-') || ind.source_module === 'five_s') {
        return {
            sumber: 'Checklist Audit 5R (Ringkas, Rapi, Resik, Rawat, Rajin) area kerja individu di menu Audit 5R.',
            caraHitung:
                'Jumlah poin checklist 5R yang terpenuhi dibagi total poin penilaian, lalu dikali 100.',
        };
    }
    if (ind.formula_type === 'defect_rate') {
        return {
            sumber: `${sourceLabel}.`,
            caraHitung: `Dimulai dari nilai 100 lalu dikurangi persentase temuan/cacat dikali penalti ${rules.penalty_multiplier}×.`,
        };
    }
    if (ind.formula_type === 'threshold') {
        return {
            sumber: `${sourceLabel}.`,
            caraHitung: `Dimulai dari nilai 100; setiap kasus/pelanggaran terverifikasi memotong ${rules.penalty_per_case} poin.`,
        };
    }

    return {
        sumber: `${sourceLabel}.`,
        caraHitung: `Realisasi aktual dibandingkan target standar lalu dikali 100 (maksimal ${rules.cap_max}).`,
    };
}

export function prettyJson(raw: string | null | undefined): string {
    if (!raw) return '{}';
    try {
        const parsed = JSON.parse(raw);
        if (!parsed || (typeof parsed === 'object' && Object.keys(parsed).length === 0)) {
            return '';
        }
        return JSON.stringify(parsed, null, 2);
    } catch {
        return raw;
    }
}
