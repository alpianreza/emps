import { router } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useLiveSearch } from '../lib/useLiveSearch';
import Modal from './Modal';

export interface ModuleIndicatorScore {
    code: string;
    name: string;
    weight_pct: string;
    score: string | null;
    weighted_score: string | null;
    detail: string;
}

export interface ModuleEvaluation {
    is_complete: boolean;
    status: string;
    total_score: string | null;
    missing_reasons: string[];
    indicators: ModuleIndicatorScore[];
    profile_code: string | null;
}

export interface OpScoreRow {
    employee: {
        id: number;
        employee_code: string;
        full_name: string;
        department_id: number;
        department_name: string;
        section_id: number | null;
        section_name: string | null;
        position_name: string | null;
        employment_status: string;
    };
    evaluation: ModuleEvaluation;
}

export interface OpScoreBoardData {
    rows: OpScoreRow[];
    page: number;
    last_page: number;
    total: number;
    complete_count: number;
    pending_count: number;
    avg_score: string | null;
    detail: OpScoreRow | null;
}

export interface OrgDeptOption {
    id: number;
    code: string;
    name: string;
}

export interface OrgSectionOption {
    id: number;
    department_id: number;
    code: string;
    name: string;
}

export interface OrgLocationOption {
    id: number;
    code: string;
    name: string;
}

interface OpFilterProps {
    baseUrl: string;
    month: string;
    monthLabel: string;
    periodScope?: 'monthly' | 'yearly';
    year?: number;
    hidePeriodFilter?: boolean;
    hideDepartmentFilter?: boolean;
    activeTab: string;
    search: string;
    departmentId: number | null;
    departments: OrgDeptOption[];
    board: OpScoreBoardData;
}

export function statusLabelId(status: string): string {
    switch (status) {
        case 'COMPLETE':
        case 'complete':
            return 'Lengkap';
        case 'PENDING ASSESSMENT':
        case 'pending_assessment':
            return 'Menunggu Data';
        case 'INVALID KPI CONFIGURATION':
            return 'KPI Belum Valid';
        case 'open':
        case 'OPEN':
            return 'Terbuka';
        case 'locked':
        case 'LOCKED':
            return 'Terkunci';
        case 'reopened':
        case 'REOPENED':
            return 'Dibuka Ulang';
        case 'verified':
            return 'Terverifikasi';
        case 'under_investigation':
            return 'Sedang Dicek';
        case 'reattributed':
            return 'Dialihkan';
        case 'dismissed':
            return 'Dibatalkan';
        case 'pending':
            return 'Menunggu';
        case 'approved':
            return 'Disetujui';
        case 'rejected':
            return 'Ditolak';
        case 'closed':
            return 'Selesai';
        case 'in_progress':
            return 'Berjalan';
        case 'present':
            return 'Hadir';
        case 'late':
            return 'Terlambat';
        case 'sick_verified':
            return 'Sakit (Sah)';
        case 'excused_leave':
            return 'Izin / Cuti';
        case 'unexcused_absent':
            return 'Alpa';
        case 'holiday':
            return 'Libur';
        default:
            return status;
    }
}

export function statusBadgeClass(status: string): string {
    switch (status) {
        case 'COMPLETE':
        case 'verified':
        case 'closed':
            return 'bg-emerald-50 text-emerald-700 ring-emerald-600/20';
        case 'PENDING ASSESSMENT':
        case 'pending':
        case 'reported':
        case 'open':
        case 'in_progress':
        case 'under_investigation':
            return 'bg-amber-50 text-amber-700 ring-amber-600/20';
        case 'reattributed':
            return 'bg-sky-50 text-sky-700 ring-sky-600/20';
        default:
            return 'bg-red-50 text-red-700 ring-red-600/20';
    }
}

export default function OpScoreBoard({
    baseUrl,
    month,
    monthLabel,
    periodScope,
    year,
    hidePeriodFilter = false,
    hideDepartmentFilter = false,
    activeTab,
    search,
    departmentId,
    departments,
    board,
}: OpFilterProps) {
    const [searchInput, setSearchInput] = useState(search);
    const [monthInput, setMonthInput] = useState(month);
    const [deptInput, setDeptInput] = useState(departmentId ? String(departmentId) : '');
    const [modalRow, setModalRow] = useState<OpScoreRow | null>(board.detail);

    useEffect(() => {
        setSearchInput(search);
    }, [search]);

    useEffect(() => {
        setMonthInput(month);
    }, [month]);

    useEffect(() => {
        setDeptInput(departmentId ? String(departmentId) : '');
    }, [departmentId]);

    useEffect(() => {
        setModalRow(board.detail);
    }, [board.detail]);

    function applyFilter(
        page = 1,
        nextDept = deptInput,
        nextMonth = monthInput,
        nextSearch = searchInput,
        replace = false,
    ) {
        const params: Record<string, string | number> = {
            month: nextMonth,
            tab: activeTab,
            page,
        };
        if (periodScope) params.scope = periodScope;
        if (year) params.year = year;
        if (nextSearch.trim()) params.search = nextSearch.trim();
        if (!hideDepartmentFilter && nextDept) params.department_id = Number(nextDept);
        router.get(baseUrl, params, { preserveState: true, preserveScroll: true, replace });
    }

    useLiveSearch(searchInput, search, (next) => {
        applyFilter(1, deptInput, monthInput, next, true);
    });

    return (
        <div className="space-y-4">
            {/* Summary Tiles */}
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 text-xs">
                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <p className="text-[11px] text-slate-500">Periode Penilaian</p>
                    <p className="mt-1 text-base font-bold text-slate-900">{monthLabel}</p>
                </div>
                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <p className="text-[11px] text-slate-500">Data Lengkap (Halaman Ini)</p>
                    <p className="mt-1 text-2xl font-bold text-emerald-600">{board.complete_count}</p>
                </div>
                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <p className="text-[11px] text-slate-500">Menunggu Data</p>
                    <p className="mt-1 text-2xl font-bold text-amber-600">{board.pending_count}</p>
                </div>
                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <p className="text-[11px] text-slate-500">Rata-rata Skor Modul</p>
                    <p className="mt-1 text-2xl font-bold text-indigo-600">
                        {board.avg_score ?? '—'}
                    </p>
                </div>
            </div>

            {/* Filter Bar */}
            <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs flex flex-wrap items-center gap-3 text-xs">
                {!hidePeriodFilter && (
                    <input
                        type="month"
                        value={monthInput}
                        onChange={(e) => {
                            setMonthInput(e.target.value);
                            applyFilter(1, deptInput, e.target.value, searchInput);
                        }}
                        className="rounded-lg border border-slate-300 px-3 py-1.5"
                    />
                )}
                {!hideDepartmentFilter && (
                    <select
                        value={deptInput}
                        onChange={(e) => {
                            setDeptInput(e.target.value);
                            applyFilter(1, e.target.value, monthInput, searchInput);
                        }}
                        className="rounded-lg border border-slate-300 px-3 py-1.5"
                    >
                        <option value="">Semua Departemen / Line</option>
                        {departments.map((d) => (
                            <option key={d.id} value={d.id}>
                                {d.name}
                            </option>
                        ))}
                    </select>
                )}
                <div className="relative flex-1 min-w-[200px]">
                    <Search
                        className="pointer-events-none absolute left-2.5 top-2 h-3.5 w-3.5 text-slate-400"
                        aria-hidden="true"
                    />
                    <input
                        type="text"
                        value={searchInput}
                        onChange={(e) => setSearchInput(e.target.value)}
                        placeholder="Cari Nama / NIK Karyawan..."
                        className="w-full rounded-lg border border-slate-300 bg-white pl-8 pr-7 py-1.5 focus:border-[#1E4D8C] focus:outline-none focus:ring-1 focus:ring-[#1E4D8C]"
                    />
                    {searchInput && (
                        <button
                            type="button"
                            onClick={() => {
                                setSearchInput('');
                                applyFilter(1, deptInput, monthInput, '', true);
                            }}
                            aria-label="Hapus pencarian"
                            className="absolute right-2 top-2 text-slate-400 hover:text-slate-600 cursor-pointer"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    )}
                </div>
            </div>

            {/* Employee Score Table */}
            <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                <table className="w-full text-left text-xs">
                    <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                        <tr>
                            <th className="px-4 py-2.5">Karyawan</th>
                            <th className="px-4 py-2.5">Departemen / Jabatan</th>
                            <th className="px-4 py-2.5">Status</th>
                            <th className="px-4 py-2.5">Skor Akhir</th>
                            <th className="px-4 py-2.5 text-right">Rincian</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {board.rows.map((row) => (
                            <tr key={row.employee.id} className="hover:bg-slate-50">
                                <td className="px-4 py-2.5">
                                    <p className="font-semibold text-slate-900">{row.employee.full_name}</p>
                                    <p className="font-mono text-[11px] text-slate-500">
                                        {row.employee.employee_code}
                                    </p>
                                </td>
                                <td className="px-4 py-2.5">
                                    <p>{row.employee.department_name}</p>
                                    <p className="text-[11px] text-slate-500">
                                        {row.employee.position_name ?? '-'}
                                    </p>
                                </td>
                                <td className="px-4 py-2.5">
                                    <span
                                        className={`rounded-full px-2.5 py-0.5 text-[10px] font-semibold ring-1 ${statusBadgeClass(
                                            row.evaluation.status,
                                        )}`}
                                    >
                                        {statusLabelId(row.evaluation.status)}
                                    </span>
                                </td>
                                <td className="px-4 py-2.5 font-mono text-sm font-bold text-slate-900">
                                    {row.evaluation.total_score ?? '—'}
                                </td>
                                <td className="px-4 py-2.5 text-right">
                                    <button
                                        type="button"
                                        onClick={() => setModalRow(row)}
                                        className="rounded border border-slate-300 px-2.5 py-1 text-[11px] font-medium hover:bg-slate-100 cursor-pointer"
                                    >
                                        Lihat Indikator
                                    </button>
                                </td>
                            </tr>
                        ))}
                        {board.rows.length === 0 && (
                            <tr>
                                <td colSpan={5} className="px-4 py-8 text-center text-slate-500">
                                    Tidak ada karyawan pada filter ini.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <div className="flex items-center justify-between text-xs text-slate-600">
                <span>
                    Halaman {board.page} dari {board.last_page} ({board.total} karyawan)
                </span>
                <div className="flex gap-2">
                    <button
                        type="button"
                        disabled={board.page <= 1}
                        onClick={() => applyFilter(board.page - 1)}
                        className="rounded-lg border border-slate-300 bg-white px-3 py-1 disabled:opacity-50 cursor-pointer"
                    >
                        Sebelumnya
                    </button>
                    <button
                        type="button"
                        disabled={board.page >= board.last_page}
                        onClick={() => applyFilter(board.page + 1)}
                        className="rounded-lg border border-slate-300 bg-white px-3 py-1 disabled:opacity-50 cursor-pointer"
                    >
                        Berikutnya
                    </button>
                </div>
            </div>

            {/* Indicator Breakdown Modal */}
            <Modal
                open={modalRow !== null}
                onClose={() => setModalRow(null)}
                size="lg"
                title={
                    modalRow
                        ? `${modalRow.employee.full_name} (${modalRow.employee.employee_code})`
                        : ''
                }
                subtitle={
                    modalRow
                        ? `Profil KPI: ${modalRow.evaluation.profile_code ?? 'Standar'} · Skor: ${modalRow.evaluation.total_score ?? 'Menunggu Data'}`
                        : undefined
                }
                footer={
                    <button
                        type="button"
                        onClick={() => setModalRow(null)}
                        className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                    >
                        Tutup
                    </button>
                }
            >
                {modalRow && (
                    <div className="space-y-4">
                        {modalRow.evaluation.missing_reasons.length > 0 && (
                            <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800 space-y-1">
                                {modalRow.evaluation.missing_reasons.map((m, i) => (
                                    <p key={i}>{m}</p>
                                ))}
                            </div>
                        )}

                        <div className="overflow-x-auto">
                            <table className="w-full text-left">
                                <thead className="border-b border-slate-200 text-[11px] uppercase tracking-wider text-slate-500">
                                    <tr>
                                        <th className="py-2 pr-3">Indikator</th>
                                        <th className="py-2 pr-3">Bobot</th>
                                        <th className="py-2 pr-3">Nilai</th>
                                        <th className="py-2">Kontribusi</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {modalRow.evaluation.indicators.map((ind) => (
                                        <tr key={ind.code}>
                                            <td className="py-2.5 pr-3">
                                                <p className="font-semibold text-slate-900">
                                                    <span className="font-mono text-[#1E4D8C]">{ind.code}</span> ·{' '}
                                                    {ind.name}
                                                </p>
                                                <p className="text-[11px] text-slate-500">{ind.detail}</p>
                                            </td>
                                            <td className="py-2.5 pr-3 font-mono">{ind.weight_pct}%</td>
                                            <td className="py-2.5 pr-3 font-mono font-bold">{ind.score ?? '—'}</td>
                                            <td className="py-2.5 font-mono">{ind.weighted_score ?? '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
}
