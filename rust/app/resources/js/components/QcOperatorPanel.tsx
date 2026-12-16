import { Link, router } from '@inertiajs/react';
import { Pencil, Plus, Search, Trash2, Upload } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';
import type { DeleteTarget } from './ConfirmDeleteModal';
import InfoTooltip from './InfoTooltip';
import Modal from './Modal';

export interface QcOperatorWeeklyBreakdown {
    endline?: number[];
    finishing?: number[];
    ukur?: number[];
    matched_excel_names?: string[];
    sheets?: string[];
}

export interface QcOperatorBoardRow {
    record_id: number | null;
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    position_name: string | null;
    employment_status: string;
    join_date: string | null;
    tenure_days: number | null;
    is_new_hire: boolean;
    has_record: boolean;
    endline_defect: number;
    finishing_defect: number;
    ukur_defect: number;
    total_defect: number;
    fingerprint_days: number;
    fallback_working_days: number;
    manual_absence_days: number;
    effective_days: number;
    total_checks: number;
    max_defect_limit: number;
    avg_defect_per_day: string | null;
    score: string | null;
    grade: 'A' | 'B' | 'C' | 'D' | null;
    grade_label: string | null;
    grade_color: 'emerald' | 'green' | 'amber' | 'red' | null;
    needs_attendance_check: boolean;
    low_sample: boolean;
    flags: string[];
    weekly_breakdown_json?: QcOperatorWeeklyBreakdown | null;
    source_label: string | null;
    notes: string | null;
}

export interface QcOperatorBoardSummary {
    total_operators: number;
    recorded_count: number;
    scored_count: number;
    avg_score: string | null;
    grade_a_count: number;
    grade_b_count: number;
    grade_c_count: number;
    grade_d_count: number;
    needs_attendance_check_count: number;
    low_sample_count: number;
    new_hire_tolerance_count: number;
    total_endline_defect: number;
    total_finishing_defect: number;
    total_ukur_defect: number;
    total_defect: number;
}

export interface QcOperatorEmployeeOption {
    id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    position_name: string | null;
    join_date: string | null;
    is_new_hire: boolean;
    fingerprint_days: number;
    effective_days: number;
}

export interface QcOperatorBoardData {
    review_month: string;
    summary: QcOperatorBoardSummary;
    rows: QcOperatorBoardRow[];
    qc_employees: QcOperatorEmployeeOption[];
}

export interface QcOperatorDhuImportReport {
    filename: string;
    sheets_scanned: number;
    months_imported: string[];
    rows_parsed: number;
    operators_saved: number;
    duplicate_merges: number;
    broken_totals_corrected: number;
    broken_total_samples: string[];
    skipped_locked_months: number;
    unmatched_names: string[];
    warnings: string[];
}

interface Props {
    canManage: boolean;
    month: string;
    monthLabel: string;
    resolvedYear: number;
    operatorBoard: QcOperatorBoardData;
    importReport: QcOperatorDhuImportReport | null;
    errors: Record<string, string>;
    openManualSignal: number;
    openImportSignal: number;
    onRequestDelete: (target: DeleteTarget) => void;
}

type FilterKey =
    | 'all'
    | 'A'
    | 'B'
    | 'C'
    | 'D'
    | 'check_att'
    | 'low_sample'
    | 'new_hire'
    | 'recorded'
    | 'unrecorded';

function gradeBadgeClass(grade: 'A' | 'B' | 'C' | 'D' | null): string {
    switch (grade) {
        case 'A':
            return 'border-emerald-300 bg-emerald-50 text-emerald-800';
        case 'B':
            return 'border-green-300 bg-green-50 text-green-700';
        case 'C':
            return 'border-amber-300 bg-amber-50 text-amber-800';
        case 'D':
            return 'border-red-300 bg-red-50 text-red-700';
        default:
            return 'border-slate-200 bg-slate-50 text-slate-500';
    }
}

function flagPillClass(flag: string): string {
    if (flag.includes('Cek Absen')) {
        return 'border-red-300 bg-red-50 text-red-700';
    }
    if (flag.includes('Sampel')) {
        return 'border-amber-300 bg-amber-50 text-amber-800';
    }
    return 'border-sky-300 bg-sky-50 text-sky-800';
}

function previewScore(totalDefect: number, effectiveDays: number, isNewHire: boolean) {
    const d = Math.max(0, Math.floor(totalDefect));
    const h = Math.max(0, Math.floor(effectiveDays));
    const totalChecks = h * 30;
    const maxLimit = h * 5;
    const flags: string[] = [];
    if (isNewHire) flags.push('Toleransi Karyawan Baru (<=30 hari)');

    if (h === 0) {
        const needsCheck = !isNewHire && d > 0;
        if (needsCheck) flags.push('Perlu Cek Absen');
        return {
            totalChecks: 0,
            maxLimit: 0,
            score: null as string | null,
            grade: null as 'A' | 'B' | 'C' | 'D' | null,
            gradeLabel: null as string | null,
            needsCheck,
            flags,
        };
    }

    if (h < 5) flags.push('Sampel Belum Cukup');
    const den = h * 5;
    const tenths =
        d >= den
            ? 0
            : Math.min(1000, Math.max(0, Math.floor(((den - d) * 1000 * 2 + den) / (den * 2))));
    const score = `${Math.floor(tenths / 10)}.${tenths % 10}`;
    let grade: 'A' | 'B' | 'C' | 'D';
    let gradeLabel: string;
    if (tenths >= 850) {
        grade = 'A';
        gradeLabel = 'Hijau (A)';
    } else if (tenths >= 750) {
        grade = 'B';
        gradeLabel = 'Hijau (B)';
    } else if (tenths >= 601) {
        grade = 'C';
        gradeLabel = 'Kuning (C)';
    } else {
        grade = 'D';
        gradeLabel = 'Merah (D)';
    }

    return {
        totalChecks,
        maxLimit,
        score,
        grade,
        gradeLabel,
        needsCheck: false,
        flags,
    };
}

function formatWeeklyTooltip(w?: QcOperatorWeeklyBreakdown | null): string | null {
    if (!w) return null;
    const parts: string[] = [];
    if (w.endline && w.endline.some((v) => v > 0)) {
        parts.push(`Endline: ${w.endline.map((v, i) => `W${i + 1}=${v}`).join(', ')}`);
    }
    if (w.finishing && w.finishing.some((v) => v > 0)) {
        parts.push(`Finishing: ${w.finishing.map((v, i) => `W${i + 1}=${v}`).join(', ')}`);
    }
    if (w.ukur && w.ukur.some((v) => v > 0)) {
        parts.push(`Ukur: ${w.ukur.map((v, i) => `W${i + 1}=${v}`).join(', ')}`);
    }
    if (w.matched_excel_names && w.matched_excel_names.length > 0) {
        parts.push(`Nama di Excel: ${w.matched_excel_names.join(', ')}`);
    }
    return parts.length > 0 ? parts.join(' · ') : null;
}

export default function QcOperatorPanel({
    canManage,
    month,
    monthLabel,
    resolvedYear,
    operatorBoard,
    importReport,
    errors,
    openManualSignal,
    openImportSignal,
    onRequestDelete,
}: Props) {
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState<FilterKey>('all');

    // Manual Input / Edit Modal
    const [manualOpen, setManualOpen] = useState(false);
    const [lastManualSig, setLastManualSig] = useState(0);
    const [empSearch, setEmpSearch] = useState('');
    const [formEmpId, setFormEmpId] = useState<number>(operatorBoard.qc_employees[0]?.id ?? 0);
    const [formEndline, setFormEndline] = useState('0');
    const [formFinishing, setFormFinishing] = useState('0');
    const [formUkur, setFormUkur] = useState('0');
    const [formNotes, setFormNotes] = useState('');
    const [savingManual, setSavingManual] = useState(false);

    // Import DHU Modal
    const [importOpen, setImportOpen] = useState(false);
    const [lastImportSig, setLastImportSig] = useState(0);
    const [dhuFile, setDhuFile] = useState<File | null>(null);
    const [dhuFileKey, setDhuFileKey] = useState(0);
    const [filterActiveMonthOnly, setFilterActiveMonthOnly] = useState(false);
    const [fallbackYear, setFallbackYear] = useState(String(resolvedYear));
    const [importingDhu, setImportingDhu] = useState(false);

    if (openManualSignal !== lastManualSig) {
        setLastManualSig(openManualSignal);
        if (openManualSignal > 0) {
            setEmpSearch('');
            setFormEmpId(operatorBoard.qc_employees[0]?.id ?? 0);
            setFormEndline('0');
            setFormFinishing('0');
            setFormUkur('0');
            setFormNotes('');
            setManualOpen(true);
        }
    }

    if (openImportSignal !== lastImportSig) {
        setLastImportSig(openImportSignal);
        if (openImportSignal > 0) {
            setFallbackYear(String(resolvedYear));
            setImportOpen(true);
        }
    }

    function openEditRow(row: QcOperatorBoardRow) {
        setEmpSearch('');
        setFormEmpId(row.employee_id);
        setFormEndline(String(row.endline_defect));
        setFormFinishing(String(row.finishing_defect));
        setFormUkur(String(row.ukur_defect));
        setFormNotes(row.notes ?? '');
        setManualOpen(true);
    }

    const filteredRows = useMemo(() => {
        const q = search.trim().toLowerCase();
        return operatorBoard.rows.filter((r) => {
            if (q) {
                const hay = `${r.employee_code} ${r.full_name} ${r.position_name ?? ''}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            switch (filter) {
                case 'A':
                    return r.grade === 'A';
                case 'B':
                    return r.grade === 'B';
                case 'C':
                    return r.grade === 'C';
                case 'D':
                    return r.grade === 'D';
                case 'check_att':
                    return r.needs_attendance_check;
                case 'low_sample':
                    return r.has_record && r.low_sample;
                case 'new_hire':
                    return r.is_new_hire;
                case 'recorded':
                    return r.has_record;
                case 'unrecorded':
                    return !r.has_record;
                default:
                    return true;
            }
        });
    }, [operatorBoard.rows, search, filter]);

    const filteredModalEmployees = useMemo(() => {
        const q = empSearch.trim().toLowerCase();
        if (!q) return operatorBoard.qc_employees;
        return operatorBoard.qc_employees.filter(
            (e) =>
                e.employee_code.toLowerCase().includes(q) ||
                e.full_name.toLowerCase().includes(q),
        );
    }, [operatorBoard.qc_employees, empSearch]);

    const selectedEmpOption = useMemo(
        () => operatorBoard.qc_employees.find((e) => e.id === formEmpId) ?? null,
        [operatorBoard.qc_employees, formEmpId],
    );

    const endlineNum = Math.max(0, Number(formEndline) || 0);
    const finishingNum = Math.max(0, Number(formFinishing) || 0);
    const ukurNum = Math.max(0, Number(formUkur) || 0);
    const totalDefectPreview = endlineNum + finishingNum + ukurNum;
    const livePreview = previewScore(
        totalDefectPreview,
        selectedEmpOption?.effective_days ?? 0,
        selectedEmpOption?.is_new_hire ?? false,
    );

    function submitManual(e: FormEvent) {
        e.preventDefault();
        if (!formEmpId || savingManual) return;
        setSavingManual(true);
        router.post(
            '/qc/operator-records',
            {
                employee_id: formEmpId,
                review_month: month,
                endline_defect: endlineNum,
                finishing_defect: finishingNum,
                ukur_defect: ukurNum,
                notes: formNotes,
            },
            {
                preserveScroll: true,
                onSuccess: () => setManualOpen(false),
                onFinish: () => setSavingManual(false),
            },
        );
    }

    function submitImportDhu(e: FormEvent) {
        e.preventDefault();
        if (!dhuFile || importingDhu) return;
        setImportingDhu(true);
        const fd = new FormData();
        fd.append('dhu_file', dhuFile);
        if (filterActiveMonthOnly && month) {
            fd.append('filter_month', month);
        }
        if (fallbackYear.trim()) {
            fd.append('year', fallbackYear.trim());
        }
        router.post('/qc/import-operator-dhu', fd, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setImportOpen(false);
                setDhuFile(null);
                setDhuFileKey((k) => k + 1);
            },
            onFinish: () => setImportingDhu(false),
        });
    }

    const s = operatorBoard.summary;

    const filterPills: Array<{ key: FilterKey; label: string; count?: number }> = [
        { key: 'all', label: 'Semua', count: s.total_operators },
        { key: 'recorded', label: 'Sudah Dinilai', count: s.recorded_count },
        { key: 'A', label: 'Hijau (A)', count: s.grade_a_count },
        { key: 'B', label: 'Hijau (B)', count: s.grade_b_count },
        { key: 'C', label: 'Kuning (C)', count: s.grade_c_count },
        { key: 'D', label: 'Merah (D)', count: s.grade_d_count },
        { key: 'check_att', label: 'Perlu Cek Absen', count: s.needs_attendance_check_count },
        { key: 'low_sample', label: 'Sampel <5 hr', count: s.low_sample_count },
        { key: 'new_hire', label: 'Karyawan Baru', count: s.new_hire_tolerance_count },
        { key: 'unrecorded', label: 'Belum Diinput', count: s.total_operators - s.recorded_count },
    ];

    return (
        <div className="space-y-4">
            {/* Import Report Banner */}
            {importReport && (
                <div className="rounded-xl border border-emerald-200 bg-emerald-50/75 px-4 py-3.5 text-xs text-emerald-950 space-y-2">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="rounded-md border border-emerald-300 bg-emerald-100 px-2 py-0.5 text-[10px] font-bold uppercase text-emerald-900">
                                Impor DHU Operator QC
                            </span>
                            <p className="font-semibold text-emerald-900">{importReport.filename}</p>
                        </div>
                        {importReport.months_imported.length > 0 && (
                            <span className="rounded-md border border-emerald-200 bg-white px-2 py-0.5 font-mono text-[11px] text-emerald-800">
                                Bulan: {importReport.months_imported.join(', ')}
                            </span>
                        )}
                    </div>
                    <div className="flex flex-wrap gap-x-4 gap-y-1 text-[11px]">
                        <span>
                            Operator tersimpan:{' '}
                            <strong className="font-mono">{importReport.operators_saved}</strong>
                        </span>
                        <span>
                            Baris mingguan diproses:{' '}
                            <strong className="font-mono">{importReport.rows_parsed}</strong>
                        </span>
                        {importReport.duplicate_merges > 0 && (
                            <span>
                                Baris ganda digabung per NIK:{' '}
                                <strong className="font-mono">{importReport.duplicate_merges}</strong>
                            </span>
                        )}
                        {importReport.broken_totals_corrected > 0 && (
                            <span className="font-semibold text-amber-900">
                                Rumus TOTAL Excel terpotong dikoreksi dari WEEKLY 1–5:{' '}
                                <strong className="font-mono">
                                    {importReport.broken_totals_corrected}
                                </strong>{' '}
                                baris
                            </span>
                        )}
                    </div>
                    {importReport.broken_total_samples.length > 0 && (
                        <div className="rounded-lg border border-amber-200 bg-amber-50/80 px-3 py-2 text-[11px] text-amber-900 space-y-0.5">
                            <p className="font-semibold">
                                Contoh koreksi otomatis (kolom TOTAL Excel diabaikan):
                            </p>
                            {importReport.broken_total_samples.slice(0, 5).map((item, idx) => (
                                <p key={idx} className="font-mono text-[10.5px]">
                                    • {item}
                                </p>
                            ))}
                        </div>
                    )}
                    {importReport.unmatched_names.length > 0 && (
                        <div className="rounded-lg border border-red-200 bg-red-50/80 px-3 py-2 text-[11px] text-red-900 space-y-1">
                            <p className="font-semibold">
                                Nama belum cocok dengan master NIK ({importReport.unmatched_names.length}):
                            </p>
                            <p className="font-mono text-[10.5px] leading-relaxed">
                                {importReport.unmatched_names.slice(0, 20).join(' · ')}
                                {importReport.unmatched_names.length > 20
                                    ? ` ... (+${importReport.unmatched_names.length - 20} lainnya)`
                                    : ''}
                            </p>
                        </div>
                    )}
                </div>
            )}

            {/* 5 Compact Summary Cards */}
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                <div className="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-xs">
                    <div className="flex items-center gap-1 text-[11px] font-medium text-slate-500">
                        <span>Operator QC Dinilai</span>
                        <InfoTooltip text="Khusus jabatan Operator QC (tidak termasuk SPV/Manager/Inhouse/Staf QC). 100% berbasis kualitas temuan defect (Endline + Finishing + Ukur) tanpa bobot absensi karena absen dinilai terpisah oleh HRD." />
                    </div>
                    <p className="mt-1 font-mono text-xl font-bold text-slate-900">
                        {s.scored_count}
                        <span className="text-xs font-normal text-slate-400">
                            {' '}
                            / {s.total_operators}
                        </span>
                    </p>
                    <p className="mt-0.5 text-[11px] text-slate-500">
                        Total temuan D: <strong className="font-mono">{s.total_defect}</strong> pcs
                    </p>
                </div>

                <div className="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-xs">
                    <div className="flex items-center gap-1 text-[11px] font-medium text-slate-500">
                        <span>Rata-Rata Nilai QC</span>
                        <InfoTooltip text="Rumus: MAX(0, ROUND((1 - D / (H × 5)) × 100, 1)). Batas maksimal 5 pcs/hari dari 30 pcs cek SPV/hari (Total Cek = H × 30)." />
                    </div>
                    <p className="mt-1 font-mono text-xl font-bold text-[#1E4D8C]">
                        {s.avg_score ?? '—'}
                    </p>
                    <p className="mt-0.5 text-[11px] text-slate-500">
                        End {s.total_endline_defect} · Fin {s.total_finishing_defect} · Ukr{' '}
                        {s.total_ukur_defect}
                    </p>
                </div>

                <div className="rounded-xl border border-emerald-200 bg-emerald-50/40 px-4 py-3 shadow-xs">
                    <div className="flex items-center gap-1 text-[11px] font-medium text-emerald-800">
                        <span>Grade Hijau (A &amp; B)</span>
                        <InfoTooltip text="Hijau (A): >= 85,0 · Hijau (B): 75,0 – 84,9." />
                    </div>
                    <p className="mt-1 font-mono text-xl font-bold text-emerald-700">
                        {s.grade_a_count + s.grade_b_count}
                    </p>
                    <p className="mt-0.5 text-[11px] text-emerald-700">
                        A: <strong className="font-mono">{s.grade_a_count}</strong> · B:{' '}
                        <strong className="font-mono">{s.grade_b_count}</strong>
                    </p>
                </div>

                <div className="rounded-xl border border-amber-200 bg-amber-50/40 px-4 py-3 shadow-xs">
                    <div className="flex items-center gap-1 text-[11px] font-medium text-amber-800">
                        <span>Grade Kuning (C)</span>
                        <InfoTooltip text="Kuning (C): 60,1 – 74,9." />
                    </div>
                    <p className="mt-1 font-mono text-xl font-bold text-amber-700">
                        {s.grade_c_count}
                    </p>
                    <p className="mt-0.5 text-[11px] text-amber-700">
                        Sampel &lt;5 hr: <strong className="font-mono">{s.low_sample_count}</strong>
                    </p>
                </div>

                <div className="rounded-xl border border-red-200 bg-red-50/40 px-4 py-3 shadow-xs">
                    <div className="flex items-center gap-1 text-[11px] font-medium text-red-800">
                        <span>Merah (D) / Cek Absen</span>
                        <InfoTooltip text="Merah (D): <= 60,0 (>= 2 pcs/hari). Karyawan lama dengan D > 0 tapi H = 0 ditandai 'Perlu Cek Absen' agar tidak #DIV/0! atau langsung 0." />
                    </div>
                    <p className="mt-1 font-mono text-xl font-bold text-red-700">
                        {s.grade_d_count}
                    </p>
                    <p className="mt-0.5 text-[11px] text-red-700">
                        Perlu Cek Absen:{' '}
                        <strong className="font-mono">{s.needs_attendance_check_count}</strong>
                    </p>
                </div>
            </div>

            {/* Search & Quick Filter Bar */}
            <div className="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-xs space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="relative flex-1 min-w-[220px] max-w-md">
                        <Search
                            className="pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400"
                            aria-hidden="true"
                        />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari NIK atau nama Operator QC..."
                            className="w-full rounded-lg border border-slate-300 bg-white pl-8 pr-3 py-1.5 text-xs focus:border-[#1E4D8C] focus:outline-none"
                        />
                    </div>
                    <div className="flex flex-wrap items-center gap-2 text-[11px] text-slate-500">
                        <span>
                            Menampilkan <strong className="text-slate-800">{filteredRows.length}</strong>{' '}
                            dari {s.total_operators} operator QC ({monthLabel})
                        </span>
                    </div>
                </div>

                <div className="flex flex-wrap gap-1.5">
                    {filterPills.map((p) => {
                        const active = filter === p.key;
                        return (
                            <button
                                key={p.key}
                                type="button"
                                onClick={() => setFilter(p.key)}
                                className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-[11px] font-medium cursor-pointer transition ${
                                    active
                                        ? 'border-[#1E4D8C] bg-[#1E4D8C] text-white'
                                        : 'border-slate-200 bg-slate-50 text-slate-600 hover:bg-slate-100'
                                }`}
                            >
                                <span>{p.label}</span>
                                {p.count !== undefined && (
                                    <span
                                        className={`rounded-full px-1.5 py-0.2 font-mono text-[10px] ${
                                            active ? 'bg-white/20 text-white' : 'bg-white text-slate-700'
                                        }`}
                                    >
                                        {p.count}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>
            </div>

            {/* Data Table */}
            <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-xs">
                <table className="min-w-full divide-y divide-slate-200 text-xs">
                    <thead className="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3 text-left font-semibold">Operator QC (NIK)</th>
                            <th className="px-4 py-3 text-left font-semibold">
                                <span className="inline-flex items-center gap-1">
                                    Rincian Temuan (D)
                                    <InfoTooltip text="Gabungan lintas bagian QC per 1 NIK: D = Endline + Finishing + Ukur. Impor Excel menjumlahkan kolom WEEKLY 1–5 langsung." />
                                </span>
                            </th>
                            <th className="px-4 py-3 text-left font-semibold">
                                <span className="inline-flex items-center gap-1">
                                    Hadir (H) &amp; Cek
                                    <InfoTooltip text="Karyawan >30 hari: H dari fingerprint. Karyawan baru <=30 hari: MAX(fingerprint, hari kerja sejak masuk - sakit/izin/alfa). Total Cek = H × 30 pcs." />
                                </span>
                            </th>
                            <th className="px-4 py-3 text-right font-semibold">Rata-rata / Hr</th>
                            <th className="px-4 py-3 text-right font-semibold">
                                <span className="inline-flex items-center gap-1">
                                    Nilai QC &amp; Grade
                                    <InfoTooltip text="100% Kualitas: MAX(0, ROUND((1 - D/(H×5))×100, 1)). Hijau A >=85,0 · Hijau B 75,0–84,9 · Kuning C 60,1–74,9 · Merah D <=60,0." />
                                </span>
                            </th>
                            <th className="px-4 py-3 text-left font-semibold">Flag / Status</th>
                            {canManage && <th className="px-4 py-3 text-right font-semibold">Aksi</th>}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {filteredRows.length === 0 ? (
                            <tr>
                                <td
                                    colSpan={canManage ? 7 : 6}
                                    className="px-4 py-10 text-center text-xs text-slate-500"
                                >
                                    Tidak ada data Operator QC yang sesuai filter pada {monthLabel}.
                                </td>
                            </tr>
                        ) : (
                            filteredRows.map((row) => {
                                const weeklyTip = formatWeeklyTooltip(row.weekly_breakdown_json);
                                const avgNum = row.avg_defect_per_day
                                    ? Number(row.avg_defect_per_day)
                                    : null;
                                return (
                                    <tr key={row.employee_id} className="hover:bg-slate-50/70">
                                        <td className="px-4 py-2.5 align-middle">
                                            <div className="flex flex-col">
                                                <Link
                                                    href={`/employees/${row.employee_id}`}
                                                    className="font-semibold text-slate-900 hover:text-[#1E4D8C] hover:underline"
                                                >
                                                    {row.full_name}
                                                </Link>
                                                <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-slate-500">
                                                    <span className="font-mono font-medium text-slate-700">
                                                        {row.employee_code}
                                                    </span>
                                                    {row.position_name && (
                                                        <span>· {row.position_name}</span>
                                                    )}
                                                    {row.employment_status !== 'active' && (
                                                        <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600">
                                                            {row.employment_status}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        </td>

                                        <td className="px-4 py-2.5 align-middle">
                                            {row.has_record ? (
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <span className="font-mono text-sm font-bold text-slate-900">
                                                        {row.total_defect} pcs
                                                    </span>
                                                    <span className="rounded-md border border-slate-200 bg-slate-50 px-1.5 py-0.5 font-mono text-[10.5px] text-slate-600">
                                                        End {row.endline_defect} · Fin{' '}
                                                        {row.finishing_defect} · Ukr {row.ukur_defect}
                                                    </span>
                                                    {weeklyTip && <InfoTooltip text={weeklyTip} />}
                                                </div>
                                            ) : (
                                                <span className="text-[11px] text-slate-400">
                                                    Belum ada data DHU
                                                </span>
                                            )}
                                        </td>

                                        <td className="px-4 py-2.5 align-middle">
                                            <div className="flex items-center gap-1">
                                                <span className="font-mono font-semibold text-slate-800">
                                                    {row.effective_days} hr
                                                </span>
                                                <span className="text-[11px] text-slate-500">
                                                    ({row.total_checks.toLocaleString('id-ID')} cek)
                                                </span>
                                                {row.is_new_hire && (
                                                    <InfoTooltip
                                                        text={`Karyawan baru (masuk ${row.join_date ?? '—'}, masa kerja ${row.tenure_days ?? 0} hari). Fingerprint: ${row.fingerprint_days} hr, Hari kerja sejak masuk dikurangi absen manual (${row.manual_absence_days} hr): ${row.fallback_working_days} hr -> H efektif = ${row.effective_days} hr.`}
                                                    />
                                                )}
                                            </div>
                                        </td>

                                        <td className="px-4 py-2.5 text-right align-middle font-mono">
                                            {row.avg_defect_per_day ? (
                                                <span
                                                    className={
                                                        avgNum !== null && avgNum >= 2
                                                            ? 'font-bold text-red-700'
                                                            : 'text-slate-700'
                                                    }
                                                >
                                                    {row.avg_defect_per_day} pcs/hr
                                                </span>
                                            ) : (
                                                <span className="text-slate-400">—</span>
                                            )}
                                        </td>

                                        <td className="px-4 py-2.5 text-right align-middle">
                                            {row.needs_attendance_check ? (
                                                <span className="inline-flex items-center rounded-md border border-red-300 bg-red-50 px-2 py-0.5 text-[11px] font-semibold text-red-700">
                                                    Perlu Cek Absen
                                                </span>
                                            ) : row.score !== null && row.grade ? (
                                                <div className="inline-flex items-center justify-end gap-2">
                                                    <span className="font-mono text-sm font-bold text-slate-900">
                                                        {row.score}
                                                    </span>
                                                    <span
                                                        className={`rounded-md border px-2 py-0.5 text-[11px] font-bold ${gradeBadgeClass(row.grade)}`}
                                                    >
                                                        {row.grade_label ?? row.grade}
                                                    </span>
                                                </div>
                                            ) : (
                                                <span className="text-slate-400">—</span>
                                            )}
                                        </td>

                                        <td className="px-4 py-2.5 align-middle">
                                            {row.flags.length > 0 ? (
                                                <div className="flex flex-wrap gap-1">
                                                    {row.flags.map((fl) => (
                                                        <span
                                                            key={fl}
                                                            className={`rounded-md border px-2 py-0.5 text-[10.5px] font-medium ${flagPillClass(fl)}`}
                                                        >
                                                            {fl}
                                                        </span>
                                                    ))}
                                                </div>
                                            ) : row.has_record ? (
                                                <span className="text-[11px] text-emerald-700">
                                                    Normal
                                                </span>
                                            ) : (
                                                <span className="text-[11px] text-slate-400">—</span>
                                            )}
                                        </td>

                                        {canManage && (
                                            <td className="px-4 py-2.5 text-right align-middle">
                                                <div className="inline-flex items-center justify-end gap-1">
                                                    <button
                                                        type="button"
                                                        onClick={() => openEditRow(row)}
                                                        title={
                                                            row.has_record
                                                                ? 'Ubah temuan'
                                                                : 'Input temuan'
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2 py-1 text-[11px] font-medium text-slate-700 hover:border-[#1E4D8C] hover:text-[#1E4D8C] cursor-pointer"
                                                    >
                                                        {row.has_record ? (
                                                            <>
                                                                <Pencil className="h-3 w-3" />
                                                                Edit
                                                            </>
                                                        ) : (
                                                            <>
                                                                <Plus className="h-3 w-3" />
                                                                Input
                                                            </>
                                                        )}
                                                    </button>
                                                    {row.record_id !== null && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                onRequestDelete({
                                                                    title: 'Hapus Rekap Temuan Operator QC',
                                                                    description: `${row.employee_code} — ${row.full_name} (${month}) · Total D = ${row.total_defect} pcs`,
                                                                    url: `/qc/operator-records/${row.record_id}/delete`,
                                                                })
                                                            }
                                                            title="Hapus data bulan ini"
                                                            className="rounded-md border border-red-200 bg-white p-1 text-red-600 hover:bg-red-50 cursor-pointer"
                                                        >
                                                            <Trash2 className="h-3.5 w-3.5" />
                                                        </button>
                                                    )}
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>

            {/* MODAL A: Manual Input / Edit Operator QC Monthly Defects */}
            <Modal
                open={manualOpen}
                onClose={() => !savingManual && setManualOpen(false)}
                size="md"
                title="Input / Ubah Temuan Bulanan Operator QC"
                subtitle={`Periode ${monthLabel} (${month}) · Penilaian 100% kualitas (D = Endline + Finishing + Ukur).`}
            >
                <form onSubmit={submitManual} className="space-y-4 text-xs">
                    <div>
                        <label className="block font-medium mb-1">Pilih Operator QC (NIK) *</label>
                        <input
                            type="text"
                            value={empSearch}
                            onChange={(e) => setEmpSearch(e.target.value)}
                            placeholder="Ketik NIK atau nama untuk menyaring..."
                            className="mb-1.5 w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                        />
                        <select
                            required
                            value={formEmpId}
                            onChange={(e) => setFormEmpId(Number(e.target.value))}
                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                        >
                            <option value={0}>— Pilih Operator QC —</option>
                            {filteredModalEmployees.map((emp) => (
                                <option key={emp.id} value={emp.id}>
                                    {emp.employee_code} — {emp.full_name} (H: {emp.effective_days}{' '}
                                    hr{emp.is_new_hire ? ', Baru <=30 hr' : ''})
                                </option>
                            ))}
                        </select>
                        {errors.employee_id && (
                            <p className="mt-1 text-red-600">{errors.employee_id}</p>
                        )}
                    </div>

                    <div className="grid grid-cols-3 gap-3">
                        <div>
                            <label className="block font-medium mb-1">QC Endline (pcs)</label>
                            <input
                                type="number"
                                min={0}
                                value={formEndline}
                                onChange={(e) => setFormEndline(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono text-xs"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">QC Finishing (pcs)</label>
                            <input
                                type="number"
                                min={0}
                                value={formFinishing}
                                onChange={(e) => setFormFinishing(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono text-xs"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">QC Ukur (pcs)</label>
                            <input
                                type="number"
                                min={0}
                                value={formUkur}
                                onChange={(e) => setFormUkur(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono text-xs"
                            />
                        </div>
                    </div>

                    {/* Live Formula Preview */}
                    <div className="rounded-xl border border-slate-200 bg-slate-50 px-3.5 py-3 space-y-1.5">
                        <div className="flex items-center justify-between text-[11px]">
                            <span className="text-slate-600">
                                Total Temuan (D):{' '}
                                <strong className="font-mono text-slate-900">
                                    {totalDefectPreview} pcs
                                </strong>
                            </span>
                            <span className="text-slate-600">
                                Hadir (H):{' '}
                                <strong className="font-mono text-slate-900">
                                    {selectedEmpOption?.effective_days ?? 0} hr
                                </strong>{' '}
                                ({livePreview.totalChecks.toLocaleString('id-ID')} cek)
                            </span>
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-2 pt-1 border-t border-slate-200">
                            <span className="font-semibold text-slate-700">
                                Pratinjau Nilai QC:
                            </span>
                            {livePreview.needsCheck ? (
                                <span className="rounded-md border border-red-300 bg-red-50 px-2 py-0.5 text-[11px] font-bold text-red-700">
                                    Perlu Cek Absen (H = 0)
                                </span>
                            ) : livePreview.score !== null && livePreview.grade ? (
                                <div className="inline-flex items-center gap-2">
                                    <span className="font-mono text-base font-bold text-slate-900">
                                        {livePreview.score}
                                    </span>
                                    <span
                                        className={`rounded-md border px-2 py-0.5 text-[11px] font-bold ${gradeBadgeClass(livePreview.grade)}`}
                                    >
                                        {livePreview.gradeLabel}
                                    </span>
                                </div>
                            ) : (
                                <span className="text-slate-500">Menunggu hari hadir (H &gt; 0)</span>
                            )}
                        </div>
                        {livePreview.flags.length > 0 && (
                            <div className="flex flex-wrap gap-1 pt-1">
                                {livePreview.flags.map((fl) => (
                                    <span
                                        key={fl}
                                        className={`rounded border px-1.5 py-0.5 text-[10px] font-medium ${flagPillClass(fl)}`}
                                    >
                                        {fl}
                                    </span>
                                ))}
                            </div>
                        )}
                    </div>

                    <div>
                        <label className="block font-medium mb-1">Catatan (Opsional)</label>
                        <input
                            type="text"
                            value={formNotes}
                            onChange={(e) => setFormNotes(e.target.value)}
                            placeholder="Catatan verifikasi SPV QC..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        />
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            disabled={savingManual}
                            onClick={() => setManualOpen(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={!formEmpId || savingManual}
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                        >
                            {savingManual ? 'Menyimpan...' : 'Simpan Nilai QC'}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL B: Import DHU Excel Workbook (.xls / .xlsx) */}
            <Modal
                open={importOpen}
                onClose={() => !importingDhu && setImportOpen(false)}
                size="md"
                title="Impor Rekap DHU Operator QC (.xls / .xlsx)"
                subtitle="Otomatis menggabungkan Endline + Finishing + Ukur per NIK karyawan dengan menjumlahkan kolom WEEKLY 1–5 langsung."
            >
                <form onSubmit={submitImportDhu} className="space-y-4 text-xs">
                    <div>
                        <label className="flex items-center gap-1.5 font-medium mb-1">
                            <span>Berkas Excel DHU SPV QC (.xls / .xlsx) *</span>
                            <InfoTooltip text="Mendukung format 'DEFECT HUNDRED UNIT (SPV QC)' dengan sheet bulanan (June–December). Kolom TOTAL Excel yang rumusnya terpotong diabaikan dan dihitung ulang otomatis dari WEEKLY 1–5." />
                        </label>
                        <input
                            key={dhuFileKey}
                            type="file"
                            required
                            accept=".xls,.xlsx"
                            onChange={(e) => setDhuFile(e.target.files?.[0] ?? null)}
                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs file:mr-3 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-3 py-1 file:text-xs file:font-semibold file:text-[#1E4D8C]"
                        />
                        {errors.dhu_file && (
                            <p className="mt-1.5 text-xs text-red-600">{errors.dhu_file}</p>
                        )}
                    </div>

                    <div className="grid grid-cols-2 gap-3 items-end">
                        <div>
                            <label className="flex items-center gap-1 font-medium mb-1">
                                <span>Tahun Cadangan</span>
                                <InfoTooltip text="Digunakan hanya jika judul sheet tidak mencantumkan tahun." />
                            </label>
                            <input
                                type="number"
                                min={2020}
                                max={2099}
                                value={fallbackYear}
                                onChange={(e) => setFallbackYear(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono text-xs"
                            />
                        </div>
                        <label className="flex items-start gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={filterActiveMonthOnly}
                                onChange={(e) => setFilterActiveMonthOnly(e.target.checked)}
                                className="mt-0.5"
                            />
                            <span className="text-[11px] text-slate-700">
                                Hanya bulan <strong className="font-mono">{month}</strong>
                            </span>
                        </label>
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            disabled={importingDhu}
                            onClick={() => setImportOpen(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={!dhuFile || importingDhu}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                        >
                            <Upload className="h-3.5 w-3.5" aria-hidden="true" />
                            {importingDhu ? 'Mengimpor...' : 'Impor DHU Operator QC'}
                        </button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}
