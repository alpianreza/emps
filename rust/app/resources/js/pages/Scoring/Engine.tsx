import { Head, Link, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import AppHeader from '../../components/AppHeader';

interface PeriodRow {
    id: number;
    code: string;
    name: string;
    period_type: string;
    start_date: string;
    end_date: string;
    status: string;
}

interface DeptOption {
    id: number;
    code: string;
    name: string;
}

interface ResultRow {
    id: number;
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    section_name: string | null;
    position_name: string;
    profile_code: string;
    hrd_score: string | null;
    production_score: string | null;
    qc_score: string | null;
    ie_score: string | null;
    hse_score: string | null;
    five_s_score: string | null;
    final_score: string | null;
    completeness_status: string;
    score_category: string;
    latest_snapshot_version: number | null;
    latest_snapshot_hash: string | null;
    missing_sources: Array<{ source?: string; label?: string; weight_pct?: string; reasons?: string[] }>;
}

interface SnapshotDetailRow {
    id: number;
    version_number: number;
    calculation_run_id: string;
    completeness_status: string;
    final_score_snapshot: string | null;
    snapshot_hash: string;
    integrity_valid: boolean;
    created_at: string;
    weights_snapshot_json: Record<string, { label?: string; weight_pct?: string; source_score?: string | null; weighted_contribution?: string | null; is_complete?: boolean }>;
    formula_versions_json: Record<string, unknown>;
    source_metrics_json: Record<string, unknown>;
}

interface PageProps {
    canRun: boolean;
    canManagePeriods: boolean;
    canLock: boolean;
    canUnlock: boolean;
    periods: PeriodRow[];
    selectedPeriodId: number | null;
    selectedPeriodStatus: string | null;
    departments: DeptOption[];
    filters: {
        department_id: number | null;
        completeness: string;
        search: string;
    };
    stats: {
        complete_count: number;
        pending_count: number;
        avg_final_score: string | null;
        snapshots_count: number;
    };
    rows: ResultRow[];
    page: number;
    lastPage: number;
    total: number;
    detailResultId: number | null;
    detailEmployeeName: string | null;
    detailSnapshots: SnapshotDetailRow[];
    selectedSnapshotId: number | null;
    flash?: { toast?: string };
    errors?: Record<string, string>;
}

export default function Engine(props: PageProps) {
    const pageCtx = usePage<{ flash?: { toast?: string }; errors?: Record<string, string> }>();
    const toast = pageCtx.props.flash?.toast;
    const errors = pageCtx.props.errors ?? {};

    const [search, setSearch] = useState(props.filters.search);
    const [calcReason, setCalcReason] = useState('Eksekusi kalkulasi otomatis dari data transaksi operasional terverifikasi.');
    const [showCalcForm, setShowCalcForm] = useState(false);
    const [showNewPeriod, setShowNewPeriod] = useState(false);
    const [lockMode, setLockMode] = useState<'lock' | 'unlock' | null>(null);
    const [lockReason, setLockReason] = useState('');

    const [perCode, setPerCode] = useState('PER-2026-12');
    const [perName, setPerName] = useState('Penilaian Kinerja Desember 2026');
    const [perType, setPerType] = useState('monthly');
    const [perStart, setPerStart] = useState('2026-12-01');
    const [perEnd, setPerEnd] = useState('2026-12-31');

    const activeSnap = props.selectedSnapshotId
        ? props.detailSnapshots.find((s) => s.id === props.selectedSnapshotId) ?? props.detailSnapshots[0]
        : props.detailSnapshots[0];

    const reload = (patch: Record<string, unknown>) => {
        router.get(
            '/scoring',
            {
                period_id: props.selectedPeriodId ?? undefined,
                department_id: props.filters.department_id ?? undefined,
                completeness: props.filters.completeness || undefined,
                search: props.filters.search || undefined,
                page: props.page,
                detail: props.detailResultId ?? undefined,
                ...patch,
            },
            { preserveScroll: true, preserveState: true },
        );
    };

    const submitCreatePeriod = (e: FormEvent) => {
        e.preventDefault();
        router.post(
            '/scoring/periods',
            {
                code: perCode,
                name: perName,
                period_type: perType,
                start_date: perStart,
                end_date: perEnd,
            },
            { onSuccess: () => setShowNewPeriod(false) },
        );
    };

    const submitCalc = (e: FormEvent) => {
        e.preventDefault();
        if (!props.selectedPeriodId) return;
        router.post(
            '/scoring/calculate',
            { period_id: props.selectedPeriodId, reason: calcReason },
            { onSuccess: () => setShowCalcForm(false) },
        );
    };

    const submitLock = (e: FormEvent) => {
        e.preventDefault();
        if (!props.selectedPeriodId || !lockMode) return;
        const url = lockMode === 'unlock' ? '/scoring/unlock' : '/scoring/lock';
        router.post(
            url,
            { period_id: props.selectedPeriodId, reason: lockReason },
            { onSuccess: () => { setLockMode(null); setLockReason(''); } },
        );
    };

    return (
        <>
            <Head title="Mesin Skor Otomatis & Snapshot SHA-256 — EPMS" />
            <div className="min-h-screen bg-slate-50">
                <AppHeader active="scoring" />
                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="bg-white rounded-xl border border-slate-200 p-5 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h1 className="text-lg font-semibold text-slate-900">
                                Mesin Skor Otomatis &amp; Snapshot SHA-256
                            </h1>
                            <p className="text-xs text-slate-500 mt-0.5">
                                Agregasi otomatis 6 sumber penilaian eksak, gate kelengkapan data ketat, &amp; versi snapshot immutable.
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                value={props.selectedPeriodId ?? ''}
                                onChange={(e) => reload({ period_id: e.target.value || undefined, page: 1, detail: undefined })}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800"
                            >
                                {props.periods.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.code} — {p.name} ({p.status.toUpperCase()})
                                    </option>
                                ))}
                            </select>

                            {props.canManagePeriods && (
                                <button
                                    type="button"
                                    onClick={() => setShowNewPeriod((v) => !v)}
                                    className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                >
                                    + Periode Baru
                                </button>
                            )}

                            {props.canRun && props.selectedPeriodStatus !== 'locked' && (
                                <button
                                    type="button"
                                    onClick={() => setShowCalcForm((v) => !v)}
                                    className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800"
                                >
                                    Jalankan Mesin Skor
                                </button>
                            )}

                            {props.canLock && props.selectedPeriodId && props.selectedPeriodStatus !== 'locked' && (
                                <button
                                    type="button"
                                    onClick={() => { setLockMode('lock'); setLockReason(''); }}
                                    className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700"
                                >
                                    Kunci Periode
                                </button>
                            )}

                            {props.canUnlock && props.selectedPeriodId && props.selectedPeriodStatus === 'locked' && (
                                <button
                                    type="button"
                                    onClick={() => { setLockMode('unlock'); setLockReason(''); }}
                                    className="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700"
                                >
                                    Buka Kunci (Super Admin)
                                </button>
                            )}
                        </div>
                    </div>

                    {toast && (
                        <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">
                            {toast}
                        </div>
                    )}
                    {Object.keys(errors).length > 0 && (
                        <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800 space-y-1">
                            {Object.entries(errors).map(([k, v]) => (
                                <p key={k}><span className="font-semibold">{k}:</span> {v}</p>
                            ))}
                        </div>
                    )}

                    {showNewPeriod && (
                        <form onSubmit={submitCreatePeriod} className="bg-white rounded-xl border border-slate-200 p-4 grid grid-cols-1 md:grid-cols-6 gap-3 items-end">
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Kode Periode</label>
                                <input value={perCode} onChange={(e) => setPerCode(e.target.value)} className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs" required />
                            </div>
                            <div className="md:col-span-2">
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Nama Periode</label>
                                <input value={perName} onChange={(e) => setPerName(e.target.value)} className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs" required />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Tipe</label>
                                <select value={perType} onChange={(e) => setPerType(e.target.value)} className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs">
                                    <option value="monthly">Bulanan</option>
                                    <option value="quarterly">Kuartalan</option>
                                    <option value="annual">Tahunan</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Mulai</label>
                                <input type="date" value={perStart} onChange={(e) => setPerStart(e.target.value)} className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs" required />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Selesai</label>
                                <div className="flex gap-2">
                                    <input type="date" value={perEnd} onChange={(e) => setPerEnd(e.target.value)} className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs" required />
                                    <button type="submit" className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white shrink-0">Simpan</button>
                                </div>
                            </div>
                        </form>
                    )}

                    {showCalcForm && (
                        <form onSubmit={submitCalc} className="bg-white rounded-xl border border-indigo-200 p-4 flex flex-wrap items-end gap-3">
                            <div className="flex-1 min-w-[260px]">
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Alasan Kalkulasi / Rekalkulasi (Audit Trail)</label>
                                <input value={calcReason} onChange={(e) => setCalcReason(e.target.value)} className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs" required minLength={5} />
                            </div>
                            <button type="submit" className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">
                                Eksekusi Batch Sekarang
                            </button>
                        </form>
                    )}

                    {lockMode && (
                        <form onSubmit={submitLock} className="bg-white rounded-xl border border-amber-300 p-4 flex flex-wrap items-end gap-3">
                            <div className="flex-1 min-w-[260px]">
                                <label className="block text-[11px] font-medium text-slate-700 mb-1">
                                    Alasan Resmi {lockMode === 'unlock' ? 'Pembukaan Kunci Super Admin' : 'Penguncian Periode'} (min. 8 karakter)
                                </label>
                                <input value={lockReason} onChange={(e) => setLockReason(e.target.value)} className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs" required minLength={8} />
                            </div>
                            <button type="submit" className="rounded-lg bg-amber-600 px-4 py-1.5 text-xs font-semibold text-white">Konfirmasi</button>
                            <button type="button" onClick={() => setLockMode(null)} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-600">Batal</button>
                        </form>
                    )}

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Status Lengkap</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">{props.stats.complete_count}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Pending Assessment</p>
                            <p className="mt-1 text-2xl font-bold text-amber-600 tabular-nums">{props.stats.pending_count}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Rata-rata Final</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 font-mono tabular-nums">{props.stats.avg_final_score ?? '—'}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Snapshot SHA-256</p>
                            <p className="mt-1 text-2xl font-bold text-indigo-700 tabular-nums">{props.stats.snapshots_count}</p>
                        </div>
                    </div>

                    <div className="bg-white rounded-xl border border-slate-200 p-4 flex flex-wrap gap-3 items-center">
                        <select
                            value={props.filters.department_id ?? ''}
                            onChange={(e) => reload({ department_id: e.target.value || undefined, page: 1 })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Departemen</option>
                            {props.departments.map((d) => (
                                <option key={d.id} value={d.id}>{d.name}</option>
                            ))}
                        </select>
                        <select
                            value={props.filters.completeness}
                            onChange={(e) => reload({ completeness: e.target.value || undefined, page: 1 })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Status</option>
                            <option value="complete">COMPLETE</option>
                            <option value="pending_assessment">PENDING ASSESSMENT</option>
                        </select>
                        <form
                            onSubmit={(e) => { e.preventDefault(); reload({ search, page: 1 }); }}
                            className="flex gap-2 flex-1 min-w-[200px]"
                        >
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari NIK atau nama..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            />
                            <button type="submit" className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700">Cari</button>
                        </form>
                    </div>

                    {props.detailResultId && props.detailSnapshots.length > 0 && activeSnap && (
                        <div className="bg-white rounded-xl border border-indigo-300 p-5 space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h2 className="text-sm font-semibold text-slate-900">
                                        Inspektor Snapshot Immutable — {props.detailEmployeeName}
                                    </h2>
                                    <p className="text-xs text-slate-500 font-mono">
                                        Run: {activeSnap.calculation_run_id} · Hash: {activeSnap.snapshot_hash}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${activeSnap.integrity_valid ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'}`}>
                                        {activeSnap.integrity_valid ? 'SHA-256 TERVERIFIKASI UTUH' : 'SHA-256 TIDAK COCOK'}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => reload({ detail: undefined, snapshot_id: undefined })}
                                        className="rounded-lg border border-slate-300 px-2.5 py-1 text-xs text-slate-600"
                                    >
                                        Tutup
                                    </button>
                                </div>
                            </div>

                            <div className="flex flex-wrap gap-1.5">
                                {props.detailSnapshots.map((s) => (
                                    <button
                                        key={s.id}
                                        type="button"
                                        onClick={() => reload({ snapshot_id: s.id })}
                                        className={`rounded-lg px-2.5 py-1 text-xs font-mono border ${s.id === activeSnap.id ? 'bg-slate-900 text-white border-slate-900' : 'bg-slate-50 text-slate-700 border-slate-300'}`}
                                    >
                                        v{s.version_number} ({s.final_score_snapshot ?? 'PENDING'})
                                    </button>
                                ))}
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                                {Object.entries(activeSnap.weights_snapshot_json).map(([key, info]) => (
                                    <div key={key} className="rounded-lg border border-slate-200 p-3 text-xs">
                                        <div className="flex items-center justify-between font-semibold text-slate-900">
                                            <span>{info.label ?? key}</span>
                                            <span className="font-mono">{info.weight_pct ?? '0'}%</span>
                                        </div>
                                        <p className="mt-1 text-slate-600 font-mono">
                                            Skor: {info.source_score ?? 'PENDING'} · Kontribusi: {info.weighted_contribution ?? '—'}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    <div className="bg-white rounded-xl border border-slate-200 overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="bg-slate-900 text-white">
                                <tr>
                                    <th className="px-3 py-2.5">Karyawan</th>
                                    <th className="px-3 py-2.5">Departemen &amp; Profil</th>
                                    <th className="px-2 py-2.5 text-right">HRD</th>
                                    <th className="px-2 py-2.5 text-right">Prod</th>
                                    <th className="px-2 py-2.5 text-right">QC</th>
                                    <th className="px-2 py-2.5 text-right">IE</th>
                                    <th className="px-2 py-2.5 text-right">HSE</th>
                                    <th className="px-2 py-2.5 text-right">5R</th>
                                    <th className="px-3 py-2.5 text-right">Final</th>
                                    <th className="px-3 py-2.5">Status &amp; Snapshot</th>
                                    <th className="px-3 py-2.5 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200">
                                {props.rows.length === 0 && (
                                    <tr>
                                        <td colSpan={11} className="px-4 py-8 text-center text-slate-500">
                                            Belum ada hasil penilaian tersimpan pada periode ini. Klik "Jalankan Mesin Skor".
                                        </td>
                                    </tr>
                                )}
                                {props.rows.map((r) => (
                                    <tr key={r.id} className="hover:bg-slate-50">
                                        <td className="px-3 py-2.5">
                                            <p className="font-semibold text-slate-900">{r.full_name}</p>
                                            <p className="text-[11px] font-mono text-slate-500">{r.employee_code}</p>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <p className="text-slate-800">{r.department_name}</p>
                                            <p className="text-[11px] text-slate-500">{r.position_name} · {r.profile_code}</p>
                                        </td>
                                        <td className="px-2 py-2.5 text-right font-mono">{r.hrd_score ?? '—'}</td>
                                        <td className="px-2 py-2.5 text-right font-mono">{r.production_score ?? '—'}</td>
                                        <td className="px-2 py-2.5 text-right font-mono">{r.qc_score ?? '—'}</td>
                                        <td className="px-2 py-2.5 text-right font-mono">{r.ie_score ?? '—'}</td>
                                        <td className="px-2 py-2.5 text-right font-mono">{r.hse_score ?? '—'}</td>
                                        <td className="px-2 py-2.5 text-right font-mono">{r.five_s_score ?? '—'}</td>
                                        <td className="px-3 py-2.5 text-right font-mono font-bold text-slate-900">
                                            {r.final_score ?? 'PENDING'}
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <span className={`inline-block rounded-full px-2 py-0.5 text-[10px] font-semibold ${r.completeness_status === 'complete' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>
                                                {r.completeness_status === 'complete' ? `COMPLETE (${r.score_category})` : 'PENDING ASSESSMENT'}
                                            </span>
                                            {r.latest_snapshot_version && (
                                                <p className="mt-0.5 text-[10px] font-mono text-slate-500">
                                                    v{r.latest_snapshot_version} · {r.latest_snapshot_hash?.slice(0, 12)}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-3 py-2.5 text-right space-x-1 whitespace-nowrap">
                                            <button
                                                type="button"
                                                onClick={() => reload({ detail: r.id, snapshot_id: undefined })}
                                                className="rounded border border-slate-300 px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100"
                                            >
                                                Snapshot
                                            </button>
                                            {props.canRun && props.selectedPeriodStatus !== 'locked' && (
                                                <Link
                                                    href={`/scoring/recalculate/${r.id}`}
                                                    method="post"
                                                    as="button"
                                                    className="rounded border border-indigo-300 bg-indigo-50 px-2 py-1 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-100"
                                                >
                                                    Hitung Ulang
                                                </Link>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {props.lastPage > 1 && (
                        <div className="flex items-center justify-between text-xs text-slate-600">
                            <span>Menampilkan halaman {props.page} dari {props.lastPage} ({props.total} data)</span>
                            <div className="flex gap-2">
                                <button type="button" disabled={props.page <= 1} onClick={() => reload({ page: props.page - 1 })} className="rounded border border-slate-300 bg-white px-3 py-1 disabled:opacity-40">Sebelumnya</button>
                                <button type="button" disabled={props.page >= props.lastPage} onClick={() => reload({ page: props.page + 1 })} className="rounded border border-slate-300 bg-white px-3 py-1 disabled:opacity-40">Berikutnya</button>
                            </div>
                        </div>
                    )}
                </main>
            </div>
        </>
    );
}
