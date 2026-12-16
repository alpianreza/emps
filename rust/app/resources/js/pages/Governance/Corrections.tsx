import { Head, router, usePage } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';
import AppHeader, { type SharedUser } from '../../components/AppHeader';
import InfoTooltip from '../../components/InfoTooltip';
import EmployeePicker from '../../components/EmployeePicker';
import Modal from '../../components/Modal';
import { useLiveSearch } from '../../lib/useLiveSearch';

interface WorkflowStepView {
    step_order: number;
    required_role: string;
    status: string;
    approver_name: string | null;
    notes: string | null;
    acted_at: string | null;
}

interface EvidenceView {
    id: number;
    original_filename: string;
    sha256_hash: string;
    file_size: number;
}

interface CorrectionRow {
    id: number;
    request_number: string;
    employee_id: number;
    employee_code: string;
    employee_name: string;
    department_name: string;
    requester_id: number;
    requester_name: string;
    period_code: string | null;
    target_table: string;
    target_record_id: number;
    proposed_changes: Record<string, string | number | boolean | null>;
    reason: string;
    status: string;
    applied_at: string | null;
    recalculated_snapshot_hash: string | null;
    decision_notes: string | null;
    created_at: string;
    steps: WorkflowStepView[];
    evidence: EvidenceView[];
}

interface PeriodOption {
    id: number;
    code: string;
    name: string;
}

interface SourceRecordOption {
    id: number;
    label: string;
}

interface PageProps {
    auth?: { user?: SharedUser };
    capabilities: {
        canSubmit: boolean;
        canViewAny: boolean;
        canApprove: boolean;
        selfEmployeeId: number | null;
        selfEmployeeLabel: string | null;
        currentUserId: number;
    };
    filters: {
        status: string | null;
        search: string;
        detailId: number | null;
    };
    stats: {
        pending_l1: number;
        pending_l2: number;
        approved_applied: number;
        rejected: number;
    };
    requests: CorrectionRow[];
    periods: PeriodOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TARGET_TABLES = [
    { key: 'attendance_records', label: 'Absensi (attendance_records)' },
    { key: 'production_records', label: 'Produksi (production_records)' },
    { key: 'qc_inspections', label: 'Inspeksi QC (qc_inspections)' },
    { key: 'safety_violations', label: 'Pelanggaran K3 (safety_violations)' },
] as const;

const ALLOWED_FIELDS: Record<string, Array<{ key: string; label: string }>> = {
    attendance_records: [
        { key: 'status', label: 'status (present/late/excused_leave/sick_verified/unexcused_absent/holiday)' },
        { key: 'late_minutes', label: 'late_minutes (Menit Terlambat)' },
        { key: 'actual_work_minutes', label: 'actual_work_minutes (Menit Kerja)' },
        { key: 'notes', label: 'notes (Catatan)' },
    ],
    production_records: [
        { key: 'actual_output', label: 'actual_output (Output Pcs)' },
        { key: 'rework_qty', label: 'rework_qty (Qty Rework)' },
        { key: 'sop_compliance_flag', label: 'sop_compliance_flag (true/false)' },
        { key: 'order_completed_on_time', label: 'order_completed_on_time (true/false)' },
        { key: 'notes', label: 'notes (Catatan)' },
    ],
    qc_inspections: [
        { key: 'inspection_qty', label: 'inspection_qty (Total Inspeksi)' },
        { key: 'passed_first_pass_qty', label: 'passed_first_pass_qty (Lolos FPY)' },
        { key: 'defect_qty', label: 'defect_qty (Qty Defect)' },
        { key: 'notes', label: 'notes (Catatan)' },
    ],
    safety_violations: [
        { key: 'status', label: 'status (reported/verified/dismissed)' },
        { key: 'verification_notes', label: 'verification_notes (Catatan Verifikasi)' },
    ],
};

function statusClass(status: string): string {
    switch (status) {
        case 'approved_applied':
            return 'bg-emerald-50 text-emerald-700 ring-emerald-600/20';
        case 'pending_l1':
        case 'pending_l2':
            return 'bg-amber-50 text-amber-700 ring-amber-600/20';
        case 'rejected':
            return 'bg-red-50 text-red-700 ring-red-600/20';
        default:
            return 'bg-slate-100 text-slate-700 ring-slate-500/20';
    }
}

export default function Corrections({
    capabilities,
    filters,
    stats,
    requests,
    periods,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;

    const [searchInput, setSearchInput] = useState(filters.search);
    const [showForm, setShowForm] = useState(false);

    const [empId, setEmpId] = useState<number | null>(
        capabilities.canViewAny ? null : capabilities.selfEmployeeId,
    );
    const [empLabel, setEmpLabel] = useState<string | null>(
        capabilities.canViewAny ? null : capabilities.selfEmployeeLabel,
    );
    const [periodId, setPeriodId] = useState<string>(periods[0] ? String(periods[0].id) : '');
    const [targetTable, setTargetTable] = useState<string>('attendance_records');
    const [sourceOptions, setSourceOptions] = useState<SourceRecordOption[]>([]);
    const [targetRecordId, setTargetRecordId] = useState<string>('');
    const [fieldName, setFieldName] = useState<string>('status');
    const [fieldValue, setFieldValue] = useState<string>('');
    const [reason, setReason] = useState<string>('');
    const [evidenceFile, setEvidenceFile] = useState<File | null>(null);
    const [submitting, setSubmitting] = useState(false);

    const [reviewModal, setReviewModal] = useState<{
        mode: 'approve' | 'reject';
        row: CorrectionRow;
    } | null>(null);
    const [reviewNotes, setReviewNotes] = useState('');

    useEffect(() => {
        setTargetRecordId('');
        if (!empId || !targetTable) {
            setSourceOptions([]);
            return;
        }
        const ctrl = new AbortController();
        (async () => {
            try {
                const params = new URLSearchParams({
                    employee_id: String(empId),
                    target_table: targetTable,
                });
                const res = await fetch(`/corrections/sources?${params.toString()}`, {
                    headers: { Accept: 'application/json' },
                    signal: ctrl.signal,
                });
                if (res.ok && !ctrl.signal.aborted) {
                    const items: SourceRecordOption[] = await res.json();
                    setSourceOptions(items);
                    if (items.length > 0) {
                        setTargetRecordId(String(items[0].id));
                    }
                }
            } catch {
                // aborted or network error
            }
        })();
        return () => {
            ctrl.abort();
        };
    }, [empId, targetTable]);

    function applyFilter(
        nextStatus: string | null = filters.status,
        nextSearch = searchInput,
        replace = false,
    ) {
        const params: Record<string, string> = {};
        if (nextStatus) params.status = nextStatus;
        if (nextSearch.trim()) params.search = nextSearch.trim();
        router.get('/corrections', params, { preserveState: true, preserveScroll: true, replace });
    }

    useLiveSearch(searchInput, filters.search, (next) => {
        applyFilter(filters.status, next, true);
    });

    function handleSubmitCorrection(e: FormEvent) {
        e.preventDefault();
        if (!empId) return;
        setSubmitting(true);
        const fd = new FormData();
        fd.append('employee_id', String(empId));
        if (periodId) fd.append('assessment_period_id', periodId);
        fd.append('target_table', targetTable);
        fd.append('target_record_id', targetRecordId);
        fd.append('field_name', fieldName);
        fd.append('field_value', fieldValue);
        fd.append('reason', reason);
        if (evidenceFile) {
            fd.append('evidence_file', evidenceFile);
        }

        router.post('/corrections', fd, {
            forceFormData: true,
            onFinish: () => setSubmitting(false),
            onSuccess: () => {
                setShowForm(false);
                setFieldValue('');
                setReason('');
                setEvidenceFile(null);
            },
        });
    }

    function handleReviewSubmit(e: FormEvent) {
        e.preventDefault();
        if (!reviewModal) return;
        router.post(
            `/corrections/${reviewModal.row.id}/${reviewModal.mode}`,
            { notes: reviewNotes },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReviewModal(null);
                    setReviewNotes('');
                },
            },
        );
    }

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Permintaan Koreksi Data — EPMS" />
            <AppHeader active="corrections" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-bold text-slate-900">
                            Pengajuan Koreksi Data
                        </h1>
                        <InfoTooltip text="Koreksi data resmi dengan lampiran bukti pendukung dan persetujuan berjenjang dari HRD Manager hingga Manajemen." />
                    </div>
                    {capabilities.canSubmit && (
                        <button
                            type="button"
                            onClick={() => setShowForm((v) => !v)}
                            className="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                        >
                            {showForm ? 'Tutup Form Koreksi' : '+ Ajukan Koreksi Data'}
                        </button>
                    )}
                </div>

                {toast && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">
                        {toast}
                    </div>
                )}
                {Object.keys(errors).length > 0 && (
                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700">
                        <p className="font-semibold">Pengajuan / Aksi ditolak:</p>
                        <ul className="mt-1 list-disc pl-5">
                            {Object.entries(errors).map(([k, v]) => (
                                <li key={k}>
                                    <span className="font-mono text-[11px]">{k}</span>: {v}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {/* Stats Cards */}
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <p className="text-[11px] text-slate-500">Menunggu Tahap 1 (HRD Manager)</p>
                        <p className="mt-1 text-2xl font-bold text-amber-600">{stats.pending_l1}</p>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <p className="text-[11px] text-slate-500">Menunggu Tahap 2 (Manajemen)</p>
                        <p className="mt-1 text-2xl font-bold text-indigo-600">{stats.pending_l2}</p>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <p className="text-[11px] text-slate-500">Disetujui & Diterapkan</p>
                        <p className="mt-1 text-2xl font-bold text-emerald-600">{stats.approved_applied}</p>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <p className="text-[11px] text-slate-500">Ditolak</p>
                        <p className="mt-1 text-2xl font-bold text-red-600">{stats.rejected}</p>
                    </div>
                </div>

                {/* Submission Form */}
                {showForm && capabilities.canSubmit && (
                    <form
                        onSubmit={handleSubmitCorrection}
                        className="rounded-xl border border-indigo-200 bg-white p-5 shadow-xs space-y-4 text-xs"
                    >
                        <h2 className="text-sm font-bold text-slate-900">Formulir Koreksi Data Transaksi Sumber</h2>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label className="block font-medium mb-1">Karyawan Terkait</label>
                                {capabilities.canViewAny ? (
                                    <EmployeePicker
                                        value={empId}
                                        selectedLabel={empLabel}
                                        onChange={(id, lbl) => {
                                            setEmpId(id);
                                            setEmpLabel(lbl);
                                        }}
                                    />
                                ) : (
                                    <input
                                        type="text"
                                        readOnly
                                        value={empLabel ?? 'Profil akun belum tertaut ke data karyawan'}
                                        className="w-full rounded-lg border border-slate-300 bg-slate-100 px-3 py-1.5"
                                    />
                                )}
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Periode Penilaian (Opsional)</label>
                                <select
                                    value={periodId}
                                    onChange={(e) => setPeriodId(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                >
                                    <option value="">-- Tidak dipilih --</option>
                                    {periods.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.code} — {p.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                            <div>
                                <label className="block font-medium mb-1">Tabel Sumber (Whitelist)</label>
                                <select
                                    value={targetTable}
                                    onChange={(e) => {
                                        const tbl = e.target.value;
                                        setTargetTable(tbl);
                                        const firstField = ALLOWED_FIELDS[tbl]?.[0]?.key ?? 'status';
                                        setFieldName(firstField);
                                    }}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                >
                                    {TARGET_TABLES.map((t) => (
                                        <option key={t.key} value={t.key}>
                                            {t.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Rekaman Sumber (#ID)</label>
                                {sourceOptions.length > 0 ? (
                                    <select
                                        value={targetRecordId}
                                        onChange={(e) => setTargetRecordId(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                    >
                                        {sourceOptions.map((opt) => (
                                            <option key={opt.id} value={opt.id}>
                                                {opt.label}
                                            </option>
                                        ))}
                                    </select>
                                ) : (
                                    <input
                                        type="number"
                                        required
                                        min={1}
                                        value={targetRecordId}
                                        onChange={(e) => setTargetRecordId(e.target.value)}
                                        placeholder="Masukkan ID rekaman sumber"
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                    />
                                )}
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Kolom Dikoreksi</label>
                                <select
                                    value={fieldName}
                                    onChange={(e) => setFieldName(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                >
                                    {(ALLOWED_FIELDS[targetTable] ?? []).map((f) => (
                                        <option key={f.key} value={f.key}>
                                            {f.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <div>
                                <label className="block font-medium mb-1">Nilai Baru</label>
                                <input
                                    type="text"
                                    required
                                    value={fieldValue}
                                    onChange={(e) => setFieldValue(e.target.value)}
                                    placeholder="Masukkan nilai koreksi yang valid..."
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">
                                    Lampiran Bukti Wajib (PDF/JPG/PNG, maks 5 MB)
                                </label>
                                <input
                                    type="file"
                                    required
                                    accept=".pdf,.jpg,.jpeg,.png"
                                    onChange={(e) => setEvidenceFile(e.target.files?.[0] ?? null)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1"
                                />
                            </div>
                        </div>

                        <div>
                            <label className="block font-medium mb-1">
                                Alasan & Kronologi Koreksi (min 10 karakter)
                            </label>
                            <textarea
                                rows={2}
                                required
                                minLength={10}
                                value={reason}
                                onChange={(e) => setReason(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>

                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setShowForm(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={submitting || !empId}
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white hover:bg-indigo-700 disabled:opacity-60 cursor-pointer"
                            >
                                {submitting ? 'Mengunggah...' : 'Ajukan Permintaan Koreksi'}
                            </button>
                        </div>
                    </form>
                )}

                {/* Filters */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex flex-wrap gap-1.5">
                        {[
                            { key: null, label: 'Semua' },
                            { key: 'pending_l1', label: 'Tahap 1 (HRD)' },
                            { key: 'pending_l2', label: 'Tahap 2 (Manajemen)' },
                            { key: 'approved_applied', label: 'Selesai' },
                            { key: 'rejected', label: 'Ditolak' },
                        ].map((tab) => (
                            <button
                                key={tab.key ?? 'all'}
                                type="button"
                                onClick={() => applyFilter(tab.key, searchInput)}
                                className={`rounded-full px-3 py-1 text-xs font-medium cursor-pointer ${
                                    filters.status === tab.key
                                        ? 'bg-indigo-600 text-white'
                                        : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'
                                }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>
                    <div className="relative flex items-center text-xs">
                        <Search
                            className="pointer-events-none absolute left-2.5 h-3.5 w-3.5 text-slate-400"
                            aria-hidden="true"
                        />
                        <input
                            type="text"
                            value={searchInput}
                            onChange={(e) => setSearchInput(e.target.value)}
                            placeholder="Cari nomor COR / NIK / nama..."
                            className="rounded-lg border border-slate-300 bg-white pl-8 pr-7 py-1.5 w-60 focus:border-[#1E4D8C] focus:outline-none focus:ring-1 focus:ring-[#1E4D8C]"
                        />
                        {searchInput && (
                            <button
                                type="button"
                                onClick={() => {
                                    setSearchInput('');
                                    applyFilter(filters.status, '', true);
                                }}
                                aria-label="Hapus pencarian"
                                className="absolute right-2 text-slate-400 hover:text-slate-600 cursor-pointer"
                            >
                                <X className="h-3.5 w-3.5" />
                            </button>
                        )}
                    </div>
                </div>

                {/* Requests Table */}
                <div className="space-y-3">
                    {requests.map((r) => (
                        <div
                            key={r.id}
                            className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-3 text-xs"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-mono font-bold text-indigo-700">
                                            {r.request_number}
                                        </span>
                                        <span
                                            className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ring-1 ${statusClass(
                                                r.status,
                                            )}`}
                                        >
                                            {r.status}
                                        </span>
                                        <span className="text-[11px] text-slate-500">
                                            Diajukan oleh {r.requester_name} pada {r.created_at}
                                        </span>
                                    </div>
                                    <p className="mt-1 font-semibold text-slate-900">
                                        {r.employee_name} ({r.employee_code}) · {r.department_name}
                                    </p>
                                    <p className="mt-0.5 text-slate-600">
                                        Target:{' '}
                                        <span className="font-mono text-[11px]">
                                            {r.target_table} #{r.target_record_id}
                                        </span>{' '}
                                        &rarr;{' '}
                                        <span className="font-mono text-[11px] text-indigo-700">
                                            {JSON.stringify(r.proposed_changes)}
                                        </span>
                                    </p>
                                    <p className="mt-1 text-slate-700">{r.reason}</p>
                                </div>

                                <div className="flex flex-wrap items-center gap-2">
                                    {r.evidence.map((ev) => (
                                        <a
                                            key={ev.id}
                                            href={`/governance/evidence/${ev.id}/download`}
                                            className="rounded-lg border border-slate-300 bg-slate-50 px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100"
                                            title={`SHA-256: ${ev.sha256_hash}`}
                                        >
                                            Unduh Bukti ({ev.original_filename})
                                        </a>
                                    ))}
                                    {capabilities.canApprove &&
                                        (r.status === 'pending_l1' || r.status === 'pending_l2') && (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setReviewModal({ mode: 'approve', row: r });
                                                        setReviewNotes('');
                                                    }}
                                                    className="rounded-lg bg-emerald-600 px-3 py-1 font-semibold text-white hover:bg-emerald-700 cursor-pointer"
                                                >
                                                    Setujui
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setReviewModal({ mode: 'reject', row: r });
                                                        setReviewNotes('');
                                                    }}
                                                    className="rounded-lg bg-red-600 px-3 py-1 font-semibold text-white hover:bg-red-700 cursor-pointer"
                                                >
                                                    Tolak
                                                </button>
                                            </>
                                        )}
                                </div>
                            </div>

                            {/* Approval Steps Timeline */}
                            <div className="grid grid-cols-1 gap-2 border-t border-slate-100 pt-2 sm:grid-cols-2">
                                {r.steps.map((s) => (
                                    <div
                                        key={s.step_order}
                                        className="rounded-lg bg-slate-50 px-3 py-2 flex items-center justify-between gap-2"
                                    >
                                        <div>
                                            <span className="font-semibold">
                                                Tahap {s.step_order} ({s.required_role})
                                            </span>
                                            {s.approver_name && (
                                                <p className="text-[11px] text-slate-500">
                                                    {s.approver_name} · {s.acted_at}
                                                </p>
                                            )}
                                            {s.notes && (
                                                <p className="text-[11px] text-slate-600 italic">"{s.notes}"</p>
                                            )}
                                        </div>
                                        <span className="rounded bg-white px-2 py-0.5 font-mono text-[10px] border border-slate-200">
                                            {s.status}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    ))}
                    {requests.length === 0 && (
                        <div className="rounded-xl border border-slate-200 bg-white p-8 text-center text-xs text-slate-500">
                            Belum ada permintaan koreksi pada filter ini.
                        </div>
                    )}
                </div>
            </main>

            {/* Approve / Reject Modal */}
            <Modal
                open={reviewModal !== null}
                onClose={() => setReviewModal(null)}
                size="sm"
                tone={reviewModal?.mode === 'reject' ? 'danger' : 'default'}
                title={
                    reviewModal
                        ? `${reviewModal.mode === 'approve' ? 'Setujui' : 'Tolak'} Koreksi ${reviewModal.row.request_number}`
                        : ''
                }
                subtitle="Keputusan dan catatan akan dicatat permanen pada jejak audit persetujuan."
            >
                {reviewModal && (
                    <form onSubmit={handleReviewSubmit} className="space-y-4">
                        <div>
                            <label className="block font-medium mb-1">
                                Catatan Keputusan (min 5 karakter)
                            </label>
                            <textarea
                                rows={3}
                                required
                                minLength={5}
                                value={reviewNotes}
                                onChange={(e) => setReviewNotes(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setReviewModal(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className={`rounded-lg px-4 py-1.5 text-xs font-semibold text-white cursor-pointer ${
                                    reviewModal.mode === 'approve'
                                        ? 'bg-emerald-600 hover:bg-emerald-700'
                                        : 'bg-red-600 hover:bg-red-700'
                                }`}
                            >
                                {reviewModal.mode === 'approve' ? 'Konfirmasi Setujui' : 'Konfirmasi Tolak'}
                            </button>
                        </div>
                    </form>
                )}
            </Modal>
        </div>
    );
}
