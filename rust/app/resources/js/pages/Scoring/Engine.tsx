import { Head, router, usePage } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import CircularProgressOverlay from '../../components/CircularProgressOverlay';
import { useLiveSearch } from '../../lib/useLiveSearch';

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

interface MissingSourceItem {
    source?: string;
    label?: string;
    weight_pct?: string;
    reasons?: string[];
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
    missing_sources: MissingSourceItem[];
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
    weights_snapshot_json: Record<
        string,
        {
            label?: string;
            weight_pct?: string;
            source_score?: string | null;
            weighted_contribution?: string | null;
            is_complete?: boolean;
        }
    >;
    formula_versions_json: Record<string, unknown>;
    source_metrics_json: Record<string, unknown>;
}

interface ScoringProgressPayload {
    progress_key: string;
    total: number;
    processed: number;
    complete: number;
    pending: number;
    percent: number;
    current_employee: string | null;
    status: string;
    message: string;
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
    detailMissingSources?: MissingSourceItem[];
    detailSnapshots: SnapshotDetailRow[];
    selectedSnapshotId: number | null;
    activeProgressKey?: string | null;
    errors?: Record<string, string>;
}

const MODULE_ORDER: Record<string, number> = {
    hrd: 0,
    production: 1,
    qc: 2,
    ie: 3,
    hse: 4,
    five_s: 5,
};

export default function Engine(props: PageProps) {
    const pageCtx = usePage<{ errors?: Record<string, string> }>();
    const flash = (pageCtx.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;
    const errors = pageCtx.props.errors ?? {};

    const [search, setSearch] = useState(props.filters.search);
    const [calcReason, setCalcReason] = useState(
        'Eksekusi kalkulasi otomatis dari data transaksi operasional terverifikasi.',
    );
    const [showCalcForm, setShowCalcForm] = useState(false);
    const [showNewPeriod, setShowNewPeriod] = useState(false);
    const [lockMode, setLockMode] = useState<'lock' | 'unlock' | null>(null);
    const [lockReason, setLockReason] = useState('');
    const [submittingPeriod, setSubmittingPeriod] = useState(false);
    const [submittingLock, setSubmittingLock] = useState(false);

    // Circular progress overlay state for batch & single recalculation
    const [runningCalc, setRunningCalc] = useState(false);
    const [runningSingleName, setRunningSingleName] = useState<string | null>(null);
    const [progressState, setProgressState] = useState<ScoringProgressPayload | null>(null);
    const [asyncBanner, setAsyncBanner] = useState<{ tone: 'success' | 'error'; text: string } | null>(
        null,
    );
    const pollRef = useRef<number | null>(null);

    const [perCode, setPerCode] = useState('PER-2026-12');
    const [perName, setPerName] = useState('Penilaian Kinerja Desember 2026');
    const [perType, setPerType] = useState('monthly');
    const [perStart, setPerStart] = useState('2026-12-01');
    const [perEnd, setPerEnd] = useState('2026-12-31');

    useEffect(() => {
        setSearch(props.filters.search);
    }, [props.filters.search]);

    const stopPolling = () => {
        if (pollRef.current !== null) {
            window.clearInterval(pollRef.current);
            pollRef.current = null;
        }
    };

    const startPolling = (jobKey: string) => {
        stopPolling();
        setRunningCalc(true);
        setRunningSingleName(null);
        setProgressState((prev) =>
            prev && prev.progress_key === jobKey
                ? prev
                : {
                      progress_key: jobKey,
                      total: 0,
                      processed: 0,
                      complete: 0,
                      pending: 0,
                      percent: 0,
                      current_employee: null,
                      status: 'running',
                      message: 'Menyiapkan data HRD, penugasan & profil KPI periode...',
                  },
        );

        let missedPolls = 0;
        const pollOnce = async () => {
            try {
                const resp = await fetch(`/scoring/progress/${encodeURIComponent(jobKey)}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!resp.ok) return;
                const data = (await resp.json()) as ScoringProgressPayload | null;
                if (!data) {
                    missedPolls += 1;
                    if (missedPolls >= 20) {
                        stopPolling();
                        setRunningCalc(false);
                        setProgressState(null);
                    }
                    return;
                }
                missedPolls = 0;
                setProgressState(data);
                if (data.status === 'done') {
                    stopPolling();
                    window.setTimeout(() => {
                        setRunningCalc(false);
                        setProgressState(null);
                        setAsyncBanner({ tone: 'success', text: data.message });
                        router.reload();
                    }, 350);
                } else if (data.status === 'error') {
                    stopPolling();
                    setRunningCalc(false);
                    setProgressState(null);
                    setAsyncBanner({ tone: 'error', text: data.message });
                }
            } catch {
                // ignore transient network poll errors while background job runs
            }
        };

        void pollOnce();
        pollRef.current = window.setInterval(() => {
            void pollOnce();
        }, 300);
    };

    useEffect(() => {
        if (props.activeProgressKey && pollRef.current === null) {
            startPolling(props.activeProgressKey);
        }
        return () => {
            stopPolling();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [props.activeProgressKey]);

    const activeSnap = props.selectedSnapshotId
        ? props.detailSnapshots.find((s) => s.id === props.selectedSnapshotId) ?? props.detailSnapshots[0]
        : props.detailSnapshots[0];

    const reload = (patch: Record<string, unknown>, replaceHistory = false) => {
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
            { preserveScroll: true, preserveState: true, replace: replaceHistory },
        );
    };

    useLiveSearch(search, props.filters.search, (next) => {
        reload({ search: next.trim() || undefined, page: 1 }, true);
    });

    const submitCreatePeriod = (e: FormEvent) => {
        e.preventDefault();
        if (submittingPeriod) return;
        setSubmittingPeriod(true);
        router.post(
            '/scoring/periods',
            {
                code: perCode,
                name: perName,
                period_type: perType,
                start_date: perStart,
                end_date: perEnd,
            },
            {
                onSuccess: () => setShowNewPeriod(false),
                onFinish: () => setSubmittingPeriod(false),
            },
        );
    };

    const submitCalc = (e: FormEvent) => {
        e.preventDefault();
        if (!props.selectedPeriodId || runningCalc) return;

        const key = `SC-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
        setAsyncBanner(null);
        setRunningCalc(true);
        setRunningSingleName(null);
        setProgressState({
            progress_key: key,
            total: 0,
            processed: 0,
            complete: 0,
            pending: 0,
            percent: 0,
            current_employee: null,
            status: 'running',
            message: 'Memulai eksekusi batch mesin skor...',
        });

        router.post(
            '/scoring/calculate',
            {
                period_id: props.selectedPeriodId,
                reason: calcReason,
                progress_key: key,
                async_mode: true,
            },
            {
                preserveScroll: true,
                onSuccess: (nextPage) => {
                    setShowCalcForm(false);
                    const nextFlash = (nextPage.flash ?? {}) as Record<string, unknown>;
                    const activeKey =
                        typeof nextFlash.scoringJobKey === 'string' && nextFlash.scoringJobKey
                            ? nextFlash.scoringJobKey
                            : key;
                    startPolling(activeKey);
                },
                onError: () => {
                    stopPolling();
                    setRunningCalc(false);
                    setProgressState(null);
                },
            },
        );
    };

    const recalcSingle = (row: ResultRow) => {
        if (runningCalc) return;
        setRunningCalc(true);
        setRunningSingleName(`${row.full_name} (${row.employee_code})`);
        setProgressState(null);
        router.post(
            `/scoring/recalculate/${row.id}`,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setRunningCalc(false);
                    setRunningSingleName(null);
                },
            },
        );
    };

    const submitLock = (e: FormEvent) => {
        e.preventDefault();
        if (!props.selectedPeriodId || !lockMode || submittingLock) return;
        setSubmittingLock(true);
        const url = lockMode === 'unlock' ? '/scoring/unlock' : '/scoring/lock';
        router.post(
            url,
            { period_id: props.selectedPeriodId, reason: lockReason },
            {
                onSuccess: () => {
                    setLockMode(null);
                    setLockReason('');
                },
                onFinish: () => setSubmittingLock(false),
            },
        );
    };

    const orderedWeightEntries = activeSnap
        ? Object.entries(activeSnap.weights_snapshot_json).sort(
              ([a], [b]) => (MODULE_ORDER[a] ?? 99) - (MODULE_ORDER[b] ?? 99),
          )
        : [];

    const missingList = props.detailMissingSources ?? [];

    return (
        <>
            <Head title="Mesin Skor Otomatis & Snapshot SHA-256 — EPMS" />
            <CircularProgressOverlay
                open={runningCalc}
                percent={progressState?.percent ?? 0}
                indeterminate={
                    runningSingleName !== null ||
                    !progressState ||
                    (progressState.total === 0 && progressState.percent === 0)
                }
                title={
                    runningSingleName
                        ? 'Menghitung Ulang Skor Individu'
                        : 'Menjalankan Mesin Skor Otomatis'
                }
                subtitle={
                    runningSingleName
                        ? runningSingleName
                        : progressState?.message ?? 'Menghitung skor 6 sumber & membuat snapshot SHA-256...'
                }
                processed={progressState?.processed}
                total={progressState?.total}
                complete={progressState && progressState.total > 0 ? progressState.complete : undefined}
                pending={progressState && progressState.total > 0 ? progressState.pending : undefined}
                currentItem={progressState?.current_employee ?? null}
            />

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
                                onChange={(e) =>
                                    reload({ period_id: e.target.value || undefined, page: 1, detail: undefined })
                                }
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
                                    className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                    + Periode Baru
                                </button>
                            )}

                            {props.canRun && props.selectedPeriodStatus !== 'locked' && (
                                <button
                                    type="button"
                                    disabled={runningCalc}
                                    onClick={() => setShowCalcForm((v) => !v)}
                                    className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50 cursor-pointer"
                                >
                                    Jalankan Mesin Skor
                                </button>
                            )}

                            {props.canLock && props.selectedPeriodId && props.selectedPeriodStatus !== 'locked' && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setLockMode('lock');
                                        setLockReason('');
                                    }}
                                    className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700 cursor-pointer"
                                >
                                    Kunci Periode
                                </button>
                            )}

                            {props.canUnlock && props.selectedPeriodId && props.selectedPeriodStatus === 'locked' && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setLockMode('unlock');
                                        setLockReason('');
                                    }}
                                    className="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700 cursor-pointer"
                                >
                                    Buka Kunci (Super Admin)
                                </button>
                            )}
                        </div>
                    </div>

                    {asyncBanner && (
                        <div
                            className={`rounded-xl border px-4 py-3 text-xs font-medium ${
                                asyncBanner.tone === 'success'
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                    : 'border-rose-200 bg-rose-50 text-rose-800'
                            }`}
                        >
                            {asyncBanner.text}
                        </div>
                    )}
                    {toast && (
                        <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">
                            {toast}
                        </div>
                    )}
                    {Object.keys(errors).length > 0 && (
                        <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800 space-y-1">
                            {Object.entries(errors).map(([k, v]) => (
                                <p key={k}>
                                    <span className="font-semibold">{k}:</span> {v}
                                </p>
                            ))}
                        </div>
                    )}

                    {showNewPeriod && (
                        <form
                            onSubmit={submitCreatePeriod}
                            className="bg-white rounded-xl border border-slate-200 p-4 grid grid-cols-1 md:grid-cols-6 gap-3 items-end"
                        >
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Kode Periode</label>
                                <input
                                    value={perCode}
                                    onChange={(e) => setPerCode(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                                    required
                                />
                            </div>
                            <div className="md:col-span-2">
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Nama Periode</label>
                                <input
                                    value={perName}
                                    onChange={(e) => setPerName(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                                    required
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Tipe</label>
                                <select
                                    value={perType}
                                    onChange={(e) => setPerType(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                                >
                                    <option value="monthly">Bulanan</option>
                                    <option value="quarterly">Kuartalan</option>
                                    <option value="annual">Tahunan</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Mulai</label>
                                <input
                                    type="date"
                                    value={perStart}
                                    onChange={(e) => setPerStart(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                                    required
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Selesai</label>
                                <div className="flex gap-2">
                                    <input
                                        type="date"
                                        value={perEnd}
                                        onChange={(e) => setPerEnd(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs"
                                        required
                                    />
                                    <button
                                        type="submit"
                                        disabled={submittingPeriod}
                                        className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white shrink-0 disabled:opacity-50 cursor-pointer"
                                    >
                                        {submittingPeriod ? 'Menyimpan...' : 'Simpan'}
                                    </button>
                                </div>
                            </div>
                        </form>
                    )}

                    {showCalcForm && (
                        <form
                            onSubmit={submitCalc}
                            className="bg-white rounded-xl border border-indigo-200 p-4 flex flex-wrap items-end gap-3"
                        >
                            <div className="flex-1 min-w-[260px]">
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">
                                    Alasan Kalkulasi / Rekalkulasi (Audit Trail)
                                </label>
                                <input
                                    value={calcReason}
                                    onChange={(e) => setCalcReason(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                    required
                                    minLength={5}
                                />
                            </div>
                            <button
                                type="submit"
                                disabled={runningCalc}
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50 cursor-pointer"
                            >
                                {runningCalc ? 'Menghitung...' : 'Eksekusi Batch Sekarang'}
                            </button>
                        </form>
                    )}

                    {lockMode && (
                        <form
                            onSubmit={submitLock}
                            className="bg-white rounded-xl border border-amber-300 p-4 flex flex-wrap items-end gap-3"
                        >
                            <div className="flex-1 min-w-[260px]">
                                <label className="block text-[11px] font-medium text-slate-700 mb-1">
                                    Alasan Resmi {lockMode === 'unlock' ? 'Pembukaan Kunci Super Admin' : 'Penguncian Periode'} (min. 8 karakter)
                                </label>
                                <input
                                    value={lockReason}
                                    onChange={(e) => setLockReason(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                    required
                                    minLength={8}
                                />
                            </div>
                            <button
                                type="submit"
                                disabled={submittingLock}
                                className="rounded-lg bg-amber-600 px-4 py-1.5 text-xs font-semibold text-white disabled:opacity-50 cursor-pointer"
                            >
                                {submittingLock ? 'Memproses...' : 'Konfirmasi'}
                            </button>
                            <button
                                type="button"
                                onClick={() => setLockMode(null)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-600 cursor-pointer"
                            >
                                Batal
                            </button>
                        </form>
                    )}

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Status Lengkap</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">
                                {props.stats.complete_count}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Pending Assessment</p>
                            <p className="mt-1 text-2xl font-bold text-amber-600 tabular-nums">
                                {props.stats.pending_count}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Rata-rata Final</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 font-mono tabular-nums">
                                {props.stats.avg_final_score ?? '—'}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Snapshot SHA-256</p>
                            <p className="mt-1 text-2xl font-bold text-indigo-700 tabular-nums">
                                {props.stats.snapshots_count}
                            </p>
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
                                <option key={d.id} value={d.id}>
                                    {d.name}
                                </option>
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
                            onSubmit={(e) => {
                                e.preventDefault();
                                reload({ search: search.trim() || undefined, page: 1 });
                            }}
                            className="relative flex-1 min-w-[220px]"
                        >
                            <Search
                                className="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-slate-400"
                                aria-hidden="true"
                            />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari NIK atau nama (otomatis)..."
                                className="w-full rounded-lg border border-slate-300 pl-8 pr-8 py-1.5 text-xs focus:border-[#1E4D8C] focus:outline-none"
                            />
                            {search && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setSearch('');
                                        reload({ search: undefined, page: 1 }, true);
                                    }}
                                    aria-label="Hapus pencarian"
                                    className="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                >
                                    <X className="h-3.5 w-3.5" aria-hidden="true" />
                                </button>
                            )}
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
                                        Run: {activeSnap.calculation_run_id} · Dibuat: {activeSnap.created_at} · Hash:{' '}
                                        {activeSnap.snapshot_hash}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <span
                                        className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${
                                            activeSnap.integrity_valid
                                                ? 'bg-emerald-100 text-emerald-800'
                                                : 'bg-rose-100 text-rose-800'
                                        }`}
                                    >
                                        {activeSnap.integrity_valid
                                            ? 'SHA-256 TERVERIFIKASI UTUH'
                                            : 'SHA-256 TIDAK COCOK'}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => reload({ detail: undefined, snapshot_id: undefined })}
                                        className="rounded-lg border border-slate-300 px-2.5 py-1 text-xs text-slate-600 cursor-pointer"
                                    >
                                        Tutup
                                    </button>
                                </div>
                            </div>

                            {activeSnap.completeness_status !== 'complete' && missingList.length > 0 && (
                                <div className="rounded-lg border border-amber-200 bg-amber-50/70 p-3 text-xs text-amber-900 space-y-1">
                                    <p className="font-semibold">
                                        Penyebab Status PENDING ASSESSMENT ({missingList.length} sumber belum lengkap):
                                    </p>
                                    <ul className="list-disc pl-5 space-y-0.5 text-[11px]">
                                        {missingList.map((m, idx) => (
                                            <li key={idx}>
                                                <strong>{m.label ?? m.source}</strong>
                                                {m.weight_pct ? ` (${m.weight_pct}%)` : ''}:{' '}
                                                {(m.reasons ?? []).join(' ')}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            <div className="flex flex-wrap gap-1.5">
                                {props.detailSnapshots.map((s) => (
                                    <button
                                        key={s.id}
                                        type="button"
                                        onClick={() => reload({ snapshot_id: s.id })}
                                        className={`rounded-lg px-2.5 py-1 text-xs font-mono border cursor-pointer ${
                                            s.id === activeSnap.id
                                                ? 'bg-slate-900 text-white border-slate-900'
                                                : 'bg-slate-50 text-slate-700 border-slate-300'
                                        }`}
                                    >
                                        v{s.version_number} ({s.final_score_snapshot ?? 'PENDING'})
                                    </button>
                                ))}
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                                {orderedWeightEntries.map(([key, info]) => (
                                    <div key={key} className="rounded-lg border border-slate-200 p-3 text-xs">
                                        <div className="flex items-center justify-between font-semibold text-slate-900">
                                            <span>{info.label ?? key}</span>
                                            <span className="font-mono">{info.weight_pct ?? '0'}%</span>
                                        </div>
                                        <p className="mt-1 text-slate-600 font-mono">
                                            Skor: {info.source_score ?? 'PENDING'} · Kontribusi:{' '}
                                            {info.weighted_contribution ?? '—'}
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
                                            Belum ada hasil penilaian sesuai filter pada periode ini.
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
                                            <p className="text-[11px] text-slate-500">
                                                {r.position_name} · {r.profile_code}
                                            </p>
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
                                            <span
                                                title={
                                                    r.completeness_status !== 'complete' && r.missing_sources.length > 0
                                                        ? r.missing_sources
                                                              .map((m) => `${m.label ?? m.source}: ${(m.reasons ?? []).join(' ')}`)
                                                              .join('\n')
                                                        : undefined
                                                }
                                                className={`inline-block rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                                                    r.completeness_status === 'complete'
                                                        ? 'bg-emerald-100 text-emerald-800'
                                                        : 'bg-amber-100 text-amber-800'
                                                }`}
                                            >
                                                {r.completeness_status === 'complete'
                                                    ? `COMPLETE (${r.score_category})`
                                                    : `PENDING (${r.missing_sources.length} kurang)`}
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
                                                className="rounded border border-slate-300 px-2 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                                            >
                                                Snapshot
                                            </button>
                                            {props.canRun && props.selectedPeriodStatus !== 'locked' && (
                                                <button
                                                    type="button"
                                                    disabled={runningCalc}
                                                    onClick={() => recalcSingle(r)}
                                                    className="rounded border border-indigo-300 bg-indigo-50 px-2 py-1 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-100 disabled:opacity-50 cursor-pointer"
                                                >
                                                    Hitung Ulang
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {props.lastPage > 1 && (
                        <div className="flex items-center justify-between text-xs text-slate-600">
                            <span>
                                Menampilkan halaman {props.page} dari {props.lastPage} ({props.total} data)
                            </span>
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    disabled={props.page <= 1}
                                    onClick={() => reload({ page: props.page - 1 })}
                                    className="rounded border border-slate-300 bg-white px-3 py-1 disabled:opacity-40 cursor-pointer"
                                >
                                    Sebelumnya
                                </button>
                                <button
                                    type="button"
                                    disabled={props.page >= props.lastPage}
                                    onClick={() => reload({ page: props.page + 1 })}
                                    className="rounded border border-slate-300 bg-white px-3 py-1 disabled:opacity-40 cursor-pointer"
                                >
                                    Berikutnya
                                </button>
                            </div>
                        </div>
                    )}
                </main>
            </div>
        </>
    );
}
