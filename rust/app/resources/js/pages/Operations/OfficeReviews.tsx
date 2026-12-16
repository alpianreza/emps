import { Head, Link, router, usePage } from '@inertiajs/react';
import { Pencil, Search, Trash2, X } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import DateInputDdMmYyyy from '../../components/DateInputDdMmYyyy';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';
import { formatDateId, todayIsoLocal } from '../../lib/dateFormat';
import { useLiveSearch } from '../../lib/useLiveSearch';

interface DeptOption {
    id: number;
    code: string;
    name: string;
}

interface OfficeReviewRow {
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_id: number;
    department_name: string;
    position_name: string;
    employment_status: string;
    review_id: number | null;
    review_date: string | null;
    task_timeliness_score: string | null;
    work_quality_score: string | null;
    initiative_teamwork_score: string | null;
    total_score: string | null;
    notes: string | null;
    reviewer_name: string | null;
}

interface PageProps {
    canManage: boolean;
    month: string;
    monthLabel: string;
    filters: {
        search: string;
        departmentId: number | null;
        status: 'all' | 'reviewed' | 'pending';
    };
    stats: {
        totalEmployees: number;
        reviewedCount: number;
        pendingCount: number;
        avgScore: string | null;
    };
    rows: OfficeReviewRow[];
    page: number;
    lastPage: number;
    total: number;
    departments: DeptOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

function defaultReviewDateForMonth(month: string): string {
    const today = todayIsoLocal();
    if (today.startsWith(month)) return today;
    const [yStr, mStr] = month.split('-');
    const y = Number(yStr);
    const m = Number(mStr);
    if (!Number.isFinite(y) || !Number.isFinite(m) || m < 1 || m > 12) return today;
    const lastDay = new Date(y, m, 0).getDate();
    return `${month}-${String(lastDay).padStart(2, '0')}`;
}

function scoreColorClass(val: number): string {
    if (val >= 90) return 'text-emerald-700 bg-emerald-50 border-emerald-200';
    if (val >= 75) return 'text-[#1E4D8C] bg-[#EEF4FC] border-[#C7DCF5]';
    if (val >= 60) return 'text-amber-700 bg-amber-50 border-amber-200';
    return 'text-red-700 bg-red-50 border-red-200';
}

export default function OfficeReviews({
    canManage,
    month,
    monthLabel,
    filters,
    stats,
    rows,
    page: currentPage,
    lastPage,
    total,
    departments,
}: PageProps) {
    const pageCtx = usePage<PageProps>();
    const errors = pageCtx.props.errors ?? {};

    const [searchInput, setSearchInput] = useState(filters.search);
    const [reviewTarget, setReviewTarget] = useState<OfficeReviewRow | null>(null);
    const [reviewDate, setReviewDate] = useState(() => defaultReviewDateForMonth(month));
    const [timeliness, setTimeliness] = useState('85');
    const [quality, setQuality] = useState('85');
    const [initiative, setInitiative] = useState('85');
    const [notes, setNotes] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);

    function visit(
        patch: {
            month?: string;
            department_id?: number | null;
            status?: string;
            search?: string;
            page?: number;
        },
        replace = false,
    ) {
        const params: Record<string, string | number> = {
            month: patch.month ?? month,
        };
        const d = patch.department_id !== undefined ? patch.department_id : filters.departmentId;
        const st = patch.status !== undefined ? patch.status : filters.status;
        const q = patch.search !== undefined ? patch.search : searchInput;
        const pg = patch.page !== undefined ? patch.page : 1;
        if (d) params.department_id = d;
        if (st && st !== 'all') params.status = st;
        if (q.trim()) params.search = q.trim();
        if (pg > 1) params.page = pg;
        router.get('/office-reviews', params, {
            preserveState: true,
            preserveScroll: true,
            replace,
        });
    }

    useLiveSearch(searchInput, filters.search, (next) => {
        visit({ search: next, page: 1 }, true);
    });

    function openReviewModal(row: OfficeReviewRow) {
        setReviewTarget(row);
        setReviewDate(row.review_date ?? defaultReviewDateForMonth(month));
        setTimeliness(row.task_timeliness_score ? String(Math.round(Number(row.task_timeliness_score))) : '85');
        setQuality(row.work_quality_score ? String(Math.round(Number(row.work_quality_score))) : '85');
        setInitiative(
            row.initiative_teamwork_score ? String(Math.round(Number(row.initiative_teamwork_score))) : '85',
        );
        setNotes(row.notes ?? '');
    }

    const previewTotal = useMemo(() => {
        const t = Math.min(100, Math.max(0, Number(timeliness) || 0));
        const q = Math.min(100, Math.max(0, Number(quality) || 0));
        const i = Math.min(100, Math.max(0, Number(initiative) || 0));
        return t * 0.35 + q * 0.35 + i * 0.3;
    }, [timeliness, quality, initiative]);

    function submitReview(e: FormEvent) {
        e.preventDefault();
        if (!reviewTarget || submitting) return;
        setSubmitting(true);
        router.post(
            '/office-reviews',
            {
                employee_id: reviewTarget.employee_id,
                review_month: month,
                review_date: reviewDate,
                task_timeliness_score: timeliness,
                work_quality_score: quality,
                initiative_teamwork_score: initiative,
                notes,
            },
            {
                preserveScroll: true,
                onSuccess: () => setReviewTarget(null),
                onFinish: () => setSubmitting(false),
            },
        );
    }

    return (
        <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
            <Head title="Penilaian Kinerja Office & Staf — EPMS | PT YoungHyun Star" />
            <AppHeader active="office_reviews" />

            <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                {/* Header & Month Picker */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-semibold text-slate-900">
                            Penilaian Kinerja Office &amp; Staf
                        </h1>
                        <InfoTooltip text="Penilaian kinerja bulanan dari atasan untuk departemen non-produksi (Office, HRD, Warehouse, Maintenance, Security, Driver, QC/IE staf). Terdiri dari 3 aspek: Ketepatan Tugas/SLA (35%), Kualitas Kerja (35%), dan Inisiatif & Koordinasi (30%). Nilai otomatis masuk ke Mesin Skor." />
                    </div>

                    <div className="flex items-center gap-2">
                        <label htmlFor="office-month" className="text-xs font-medium text-slate-600">
                            Bulan:
                        </label>
                        <input
                            id="office-month"
                            type="month"
                            value={month}
                            onChange={(e) => e.target.value && visit({ month: e.target.value, page: 1 })}
                            className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800"
                        />
                    </div>
                </div>

                {/* KPI Summary Cards */}
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    <div className="rounded-xl border border-slate-200 bg-white p-4">
                        <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                            Staf Non-Produksi
                        </p>
                        <p className="mt-1 text-2xl font-bold font-mono tabular-nums text-slate-900">
                            {stats.totalEmployees}
                        </p>
                        <p className="text-[11px] text-slate-500 mt-0.5">{monthLabel}</p>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4">
                        <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                            Sudah Dinilai
                        </p>
                        <p className="mt-1 text-2xl font-bold font-mono tabular-nums text-emerald-700">
                            {stats.reviewedCount}
                        </p>
                        <p className="text-[11px] text-slate-500 mt-0.5">
                            {stats.totalEmployees > 0
                                ? `${Math.round((stats.reviewedCount / stats.totalEmployees) * 100)}% selesai`
                                : '0%'}
                        </p>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4">
                        <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                            Belum Dinilai
                        </p>
                        <p className="mt-1 text-2xl font-bold font-mono tabular-nums text-amber-700">
                            {stats.pendingCount}
                        </p>
                        <p className="text-[11px] text-slate-500 mt-0.5">Menunggu penilaian atasan</p>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4">
                        <p className="text-[11px] font-medium uppercase tracking-wider text-slate-500">
                            Rata-Rata Skor
                        </p>
                        <p className="mt-1 text-2xl font-bold font-mono tabular-nums text-[#1E4D8C]">
                            {stats.avgScore ?? '—'}
                        </p>
                        <p className="text-[11px] text-slate-500 mt-0.5">Skala 0 – 100</p>
                    </div>
                </div>

                {/* Filter Bar */}
                <div className="rounded-xl border border-slate-200 bg-white p-3.5 flex flex-wrap items-center gap-3">
                    <div className="relative flex-1 min-w-[220px]">
                        <Search className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-slate-400" />
                        <input
                            type="text"
                            value={searchInput}
                            onChange={(e) => setSearchInput(e.target.value)}
                            placeholder="Cari nama atau NIK karyawan..."
                            className="w-full rounded-lg border border-slate-300 bg-white pl-8 pr-8 py-1.5 text-xs focus:border-[#1E4D8C] focus:outline-none"
                        />
                        {searchInput && (
                            <button
                                type="button"
                                onClick={() => setSearchInput('')}
                                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                            >
                                <X className="h-3.5 w-3.5" />
                            </button>
                        )}
                    </div>

                    <select
                        value={filters.departmentId ?? ''}
                        onChange={(e) =>
                            visit({
                                department_id: e.target.value ? Number(e.target.value) : null,
                                page: 1,
                            })
                        }
                        className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700"
                    >
                        <option value="">Semua Departemen Non-Produksi</option>
                        {departments.map((d) => (
                            <option key={d.id} value={d.id}>
                                {d.name}
                            </option>
                        ))}
                    </select>

                    <div className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5 text-xs">
                        {(
                            [
                                { id: 'all', label: 'Semua' },
                                { id: 'pending', label: 'Belum Dinilai' },
                                { id: 'reviewed', label: 'Sudah Dinilai' },
                            ] as const
                        ).map((opt) => (
                            <button
                                key={opt.id}
                                type="button"
                                onClick={() => visit({ status: opt.id, page: 1 })}
                                className={`rounded-md px-2.5 py-1 font-medium transition cursor-pointer ${
                                    filters.status === opt.id
                                        ? 'bg-white text-[#1E4D8C] shadow-xs'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>
                </div>

                {/* Employee Review Table */}
                <div className="rounded-xl border border-slate-200 bg-white overflow-hidden shadow-xs">
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th className="px-4 py-3">Karyawan</th>
                                    <th className="px-3 py-3">Departemen</th>
                                    <th className="px-3 py-3 text-right">SLA (35%)</th>
                                    <th className="px-3 py-3 text-right">Kualitas (35%)</th>
                                    <th className="px-3 py-3 text-right">Inisiatif (30%)</th>
                                    <th className="px-3 py-3 text-right">Total</th>
                                    <th className="px-3 py-3">Status</th>
                                    {canManage && <th className="px-4 py-3 text-right">Aksi</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {rows.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={canManage ? 8 : 7}
                                            className="px-4 py-10 text-center text-slate-500"
                                        >
                                            Tidak ada data karyawan non-produksi yang sesuai filter.
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((row) => (
                                        <tr key={row.employee_id} className="hover:bg-slate-50/70">
                                            <td className="px-4 py-3">
                                                <Link
                                                    href={`/employees/${row.employee_id}`}
                                                    className="font-semibold text-slate-900 hover:text-[#1E4D8C]"
                                                >
                                                    {row.full_name}
                                                </Link>
                                                <p className="text-[11px] text-slate-500">
                                                    <span className="font-mono">{row.employee_code}</span> ·{' '}
                                                    {row.position_name}
                                                </p>
                                            </td>
                                            <td className="px-3 py-3 text-slate-700">{row.department_name}</td>
                                            <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">
                                                {row.task_timeliness_score ?? '—'}
                                            </td>
                                            <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">
                                                {row.work_quality_score ?? '—'}
                                            </td>
                                            <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-700">
                                                {row.initiative_teamwork_score ?? '—'}
                                            </td>
                                            <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-[#1E4D8C]">
                                                {row.total_score ?? '—'}
                                            </td>
                                            <td className="px-3 py-3">
                                                {row.review_id ? (
                                                    <div>
                                                        <span className="inline-flex rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700 ring-1 ring-emerald-200">
                                                            Dinilai
                                                        </span>
                                                        {row.review_date && (
                                                            <p className="text-[10px] text-slate-400 mt-0.5">
                                                                {formatDateId(row.review_date)}
                                                                {row.reviewer_name ? ` · ${row.reviewer_name}` : ''}
                                                            </p>
                                                        )}
                                                    </div>
                                                ) : (
                                                    <span className="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700 ring-1 ring-amber-200">
                                                        Belum Dinilai
                                                    </span>
                                                )}
                                            </td>
                                            {canManage && (
                                                <td className="px-4 py-3 text-right">
                                                    <div className="inline-flex items-center gap-1.5">
                                                        <button
                                                            type="button"
                                                            onClick={() => openReviewModal(row)}
                                                            className="inline-flex items-center gap-1 rounded-lg border border-[#C7DCF5] bg-[#EEF4FC] px-2.5 py-1 text-[11px] font-semibold text-[#1E4D8C] hover:bg-[#DCEAF9] cursor-pointer"
                                                        >
                                                            <Pencil className="h-3 w-3" aria-hidden="true" />
                                                            {row.review_id ? 'Ubah' : 'Nilai'}
                                                        </button>
                                                        {row.review_id && (
                                                            <button
                                                                type="button"
                                                                title="Hapus penilaian"
                                                                onClick={() =>
                                                                    setDeleteTarget({
                                                                        url: `/office-reviews/${row.review_id}/delete`,
                                                                        title: 'Hapus Penilaian Kinerja Office',
                                                                        description: `Hapus nilai kinerja ${row.full_name} (${row.employee_code}) untuk bulan ${monthLabel}?`,
                                                                    })
                                                                }
                                                                className="inline-flex items-center justify-center rounded-lg border border-slate-200 bg-white p-1.5 text-slate-400 hover:border-red-200 hover:bg-red-50 hover:text-red-600 cursor-pointer"
                                                            >
                                                                <Trash2 className="h-3.5 w-3.5" aria-hidden="true" />
                                                            </button>
                                                        )}
                                                    </div>
                                                </td>
                                            )}
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    {/* Pagination */}
                    {lastPage > 1 && (
                        <div className="flex items-center justify-between border-t border-slate-200 bg-slate-50/70 px-4 py-2.5 text-xs text-slate-600">
                            <span>
                                Menampilkan halaman <strong>{currentPage}</strong> dari{' '}
                                <strong>{lastPage}</strong> ({total} karyawan)
                            </span>
                            <div className="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    disabled={currentPage <= 1}
                                    onClick={() => visit({ page: currentPage - 1 })}
                                    className="rounded-lg border border-slate-300 bg-white px-3 py-1 font-medium disabled:opacity-40 cursor-pointer"
                                >
                                    Sebelumnya
                                </button>
                                <button
                                    type="button"
                                    disabled={currentPage >= lastPage}
                                    onClick={() => visit({ page: currentPage + 1 })}
                                    className="rounded-lg border border-slate-300 bg-white px-3 py-1 font-medium disabled:opacity-40 cursor-pointer"
                                >
                                    Berikutnya
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            </main>

            {/* Modal: Input / Edit Office Performance Review */}
            <Modal
                open={reviewTarget !== null}
                onClose={() => !submitting && setReviewTarget(null)}
                preventClose={submitting}
                size="md"
                title={
                    reviewTarget
                        ? `Penilaian Kinerja — ${reviewTarget.full_name}`
                        : 'Penilaian Kinerja'
                }
                subtitle={
                    reviewTarget
                        ? `${reviewTarget.employee_code} · ${reviewTarget.department_name} (${reviewTarget.position_name}) · Periode ${monthLabel}`
                        : ''
                }
            >
                {reviewTarget && (
                    <form onSubmit={submitReview} className="space-y-4 text-xs">
                        {/* Live Weighted Preview */}
                        <div
                            className={`flex items-center justify-between rounded-xl border px-4 py-3 ${scoreColorClass(previewTotal)}`}
                        >
                            <div>
                                <p className="text-[11px] font-semibold uppercase tracking-wide">
                                    Pratinjau Skor Kinerja Bulan {monthLabel}
                                </p>
                                <p className="text-[11px] opacity-80 mt-0.5">
                                    SLA (35%) + Kualitas (35%) + Inisiatif (30%)
                                </p>
                            </div>
                            <span className="text-2xl font-bold font-mono tabular-nums">
                                {previewTotal.toFixed(2)}
                            </span>
                        </div>

                        <div className="space-y-3">
                            {/* Aspect 1 */}
                            <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3 space-y-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <label className="flex items-center gap-1.5 font-semibold text-slate-800">
                                        <span>1. Ketepatan Waktu Tugas / SLA (35%)</span>
                                        <InfoTooltip text="Ketepatan penyelesaian laporan, dokumen, atau pekerjaan rutin sesuai jadwal & tenggat waktu yang ditetapkan." />
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        step="0.5"
                                        required
                                        value={timeliness}
                                        onChange={(e) => setTimeliness(e.target.value)}
                                        className="w-20 rounded-md border border-slate-300 bg-white px-2 py-1 text-right font-mono font-semibold"
                                    />
                                </div>
                                <input
                                    type="range"
                                    min={0}
                                    max={100}
                                    step={1}
                                    value={Math.min(100, Math.max(0, Number(timeliness) || 0))}
                                    onChange={(e) => setTimeliness(e.target.value)}
                                    className="w-full accent-[#1E4D8C]"
                                />
                                {errors.task_timeliness_score && (
                                    <p className="text-red-600">{errors.task_timeliness_score}</p>
                                )}
                            </div>

                            {/* Aspect 2 */}
                            <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3 space-y-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <label className="flex items-center gap-1.5 font-semibold text-slate-800">
                                        <span>2. Kualitas &amp; Akurasi Kerja (35%)</span>
                                        <InfoTooltip text="Ketelitian data/dokumen, minim revisi/kesalahan kerja, dan kepatuhan terhadap prosedur departemen." />
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        step="0.5"
                                        required
                                        value={quality}
                                        onChange={(e) => setQuality(e.target.value)}
                                        className="w-20 rounded-md border border-slate-300 bg-white px-2 py-1 text-right font-mono font-semibold"
                                    />
                                </div>
                                <input
                                    type="range"
                                    min={0}
                                    max={100}
                                    step={1}
                                    value={Math.min(100, Math.max(0, Number(quality) || 0))}
                                    onChange={(e) => setQuality(e.target.value)}
                                    className="w-full accent-[#1E4D8C]"
                                />
                                {errors.work_quality_score && (
                                    <p className="text-red-600">{errors.work_quality_score}</p>
                                )}
                            </div>

                            {/* Aspect 3 */}
                            <div className="rounded-lg border border-slate-200 bg-slate-50/60 p-3 space-y-1.5">
                                <div className="flex items-center justify-between gap-2">
                                    <label className="flex items-center gap-1.5 font-semibold text-slate-800">
                                        <span>3. Inisiatif &amp; Koordinasi Tim (30%)</span>
                                        <InfoTooltip text="Responsif terhadap kendala kerja, komunikasi lintas bagian, dan sikap tanggung jawab terhadap pekerjaan." />
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        step="0.5"
                                        required
                                        value={initiative}
                                        onChange={(e) => setInitiative(e.target.value)}
                                        className="w-20 rounded-md border border-slate-300 bg-white px-2 py-1 text-right font-mono font-semibold"
                                    />
                                </div>
                                <input
                                    type="range"
                                    min={0}
                                    max={100}
                                    step={1}
                                    value={Math.min(100, Math.max(0, Number(initiative) || 0))}
                                    onChange={(e) => setInitiative(e.target.value)}
                                    className="w-full accent-[#1E4D8C]"
                                />
                                {errors.initiative_teamwork_score && (
                                    <p className="text-red-600">{errors.initiative_teamwork_score}</p>
                                )}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Tanggal Penilaian *
                                </label>
                                <DateInputDdMmYyyy
                                    value={reviewDate}
                                    onChange={setReviewDate}
                                    required
                                />
                                {errors.review_date && (
                                    <p className="mt-1 text-red-600">{errors.review_date}</p>
                                )}
                            </div>
                            <div>
                                <label className="block font-medium text-slate-700 mb-1">
                                    Catatan Evaluasi (Opsional)
                                </label>
                                <input
                                    type="text"
                                    value={notes}
                                    onChange={(e) => setNotes(e.target.value)}
                                    placeholder="Catatan pencapaian / saran perbaikan..."
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                        </div>

                        {(errors.employee_id || errors.review_month) && (
                            <p className="text-red-600">{errors.employee_id ?? errors.review_month}</p>
                        )}

                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                disabled={submitting}
                                onClick={() => setReviewTarget(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={submitting}
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                            >
                                {submitting ? 'Menyimpan...' : 'Simpan Penilaian'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            <ConfirmDeleteModal target={deleteTarget} onClose={() => setDeleteTarget(null)} />
        </div>
    );
}
