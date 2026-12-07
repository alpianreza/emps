import { Head, router, usePage } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import CircularProgressOverlay from '../../components/CircularProgressOverlay';
import { useLiveSearch } from '../../lib/useLiveSearch';

interface PeriodRow {
    id: number;
    code: string;
    name: string;
}

interface CheckItem {
    code: string;
    label: string;
    passed: boolean;
    detail: string;
}

interface RecRow {
    id: number;
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    section_name: string | null;
    position_name: string;
    employment_type: string;
    latest_period_score: string | null;
    cumulative_score: string | null;
    years_evaluated: number;
    tenure_months: number;
    score_category: string;
    score_category_label: string;
    is_data_complete: boolean;
    eligibility_passed: boolean;
    eligibility_checks: CheckItem[];
    system_recommendation: string;
    system_recommendation_short: string;
    management_decision: string;
    management_decision_short: string;
    decree_number: string | null;
    decision_notes: string | null;
}

interface PageProps {
    canReview: boolean;
    canDecide: boolean;
    periods: PeriodRow[];
    selectedPeriodId: number | null;
    departments: Array<{ id: number; name: string }>;
    filters: { department_id: number | null; system_rec: string; decision: string; search: string };
    stats: { total: number; eligible: number; blocked: number; approved: number };
    rows: RecRow[];
    page?: number;
    lastPage?: number;
    total?: number;
    detailRec: RecRow | null;
}

export default function PermanentRecommendations(props: PageProps) {
    const pageCtx = usePage<{ errors?: Record<string, string> }>();
    const flash = (pageCtx.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;
    const errors = pageCtx.props.errors ?? {};

    const [search, setSearch] = useState(props.filters.search);
    const [generating, setGenerating] = useState(false);
    const [savingDecision, setSavingDecision] = useState(false);
    const [deciding, setDeciding] = useState<RecRow | null>(null);
    const [decisionVal, setDecisionVal] = useState('approved_permanent');
    const [decreeNum, setDecreeNum] = useState('');
    const [decNotes, setDecNotes] = useState('');
    const [executeConv, setExecuteConv] = useState(true);

    const curPage = props.page ?? 1;
    const lastPage = props.lastPage ?? 1;
    const total = props.total ?? props.stats.total;

    useEffect(() => {
        setSearch(props.filters.search);
    }, [props.filters.search]);

    const reload = (patch: Record<string, unknown>, replaceHistory = false) => {
        router.get(
            '/permanent-recommendations',
            {
                period_id: props.selectedPeriodId ?? undefined,
                department_id: props.filters.department_id ?? undefined,
                system_rec: props.filters.system_rec || undefined,
                decision: props.filters.decision || undefined,
                search: props.filters.search || undefined,
                page: curPage,
                detail: props.detailRec?.id ?? undefined,
                ...patch,
            },
            { preserveScroll: true, preserveState: true, replace: replaceHistory },
        );
    };

    useLiveSearch(search, props.filters.search, (next) => {
        reload({ search: next.trim() || undefined, page: 1 }, true);
    });

    const generateNow = () => {
        if (!props.selectedPeriodId || generating) return;
        setGenerating(true);
        router.post(
            '/permanent-recommendations/generate',
            { period_id: props.selectedPeriodId },
            {
                preserveScroll: true,
                onFinish: () => setGenerating(false),
            },
        );
    };

    const openModal = (rec: RecRow) => {
        setDeciding(rec);
        const defaultDec = rec.is_data_complete && rec.eligibility_passed ? 'approved_permanent' : 'extend_contract';
        setDecisionVal(defaultDec);
        setDecreeNum(rec.decree_number ?? `SK-PKWTT-${new Date().getFullYear()}-${rec.employee_code}`);
        setDecNotes(rec.decision_notes ?? '');
        setExecuteConv(defaultDec === 'approved_permanent');
    };

    const handleDecisionChange = (nextVal: string) => {
        setDecisionVal(nextVal);
        if (nextVal !== 'approved_permanent') {
            setExecuteConv(false);
        }
    };

    const submitDecision = (e: FormEvent) => {
        e.preventDefault();
        if (!deciding || savingDecision) return;
        setSavingDecision(true);
        router.post(
            `/permanent-recommendations/${deciding.id}/decide`,
            {
                management_decision: decisionVal,
                decree_number: decreeNum || null,
                decision_notes: decNotes,
                execute_pkwtt_conversion: decisionVal === 'approved_permanent' && executeConv,
            },
            {
                preserveScroll: true,
                onSuccess: () => setDeciding(null),
                onFinish: () => setSavingDecision(false),
            },
        );
    };

    return (
        <>
            <Head title="Rekomendasi Pengangkatan Karyawan Tetap (PKWTT) — EPMS" />
            <CircularProgressOverlay
                open={generating}
                percent={0}
                indeterminate
                title="Mengevaluasi Kelayakan PKWTT"
                subtitle="Memeriksa 6 kriteria kelayakan & sinkronisasi skor kumulatif karyawan kontrak..."
            />

            <div className="min-h-screen bg-slate-50">
                <AppHeader active="permanent" />
                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="bg-white rounded-xl border border-slate-200 p-5 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h1 className="text-lg font-semibold text-slate-900">
                                Rekomendasi Pengangkatan Karyawan Tetap (PKWTT)
                            </h1>
                            <p className="text-xs text-slate-500 mt-0.5">
                                Gate kelayakan 6 kriteria terukur + keputusan resmi manajemen dengan konversi kontrak PKWT → Karyawan Tetap (PKWTT).
                            </p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                value={props.selectedPeriodId ?? ''}
                                onChange={(e) => reload({ period_id: e.target.value || undefined, page: 1, detail: undefined })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            >
                                {props.periods.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.code} — {p.name}
                                    </option>
                                ))}
                            </select>
                            {props.canReview && (
                                <button
                                    type="button"
                                    disabled={generating}
                                    onClick={generateNow}
                                    className="rounded-lg bg-slate-900 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50 cursor-pointer"
                                >
                                    {generating ? 'Mengevaluasi...' : 'Evaluasi Kelayakan PKWTT'}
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
                                <p key={k}>
                                    <strong>{k}:</strong> {v}
                                </p>
                            ))}
                        </div>
                    )}

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Total Dievaluasi</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 tabular-nums">{props.stats.total}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Layak PKWTT (6/6)</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">{props.stats.eligible}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Diblokir Data Pending</p>
                            <p className="mt-1 text-2xl font-bold text-amber-600 tabular-nums">{props.stats.blocked}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Disetujui PKWTT</p>
                            <p className="mt-1 text-2xl font-bold text-indigo-700 tabular-nums">{props.stats.approved}</p>
                        </div>
                    </div>

                    <div className="bg-white rounded-xl border border-slate-200 p-4 flex flex-wrap gap-3">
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
                            value={props.filters.system_rec}
                            onChange={(e) => reload({ system_rec: e.target.value || undefined, page: 1 })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Rekomendasi Sistem</option>
                            <option value="recommend_permanent">Rekomendasi PKWTT</option>
                            <option value="recommend_with_review">Perlu Review</option>
                            <option value="extend_contract">Perpanjang PKWT</option>
                            <option value="not_recommended">Belum Direkomendasikan</option>
                            <option value="blocked_incomplete_data">Diblokir (Pending)</option>
                        </select>
                        <select
                            value={props.filters.decision}
                            onChange={(e) => reload({ decision: e.target.value || undefined, page: 1 })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Keputusan</option>
                            <option value="pending">Menunggu</option>
                            <option value="approved_permanent">Disetujui PKWTT</option>
                            <option value="extend_contract">Perpanjang PKWT</option>
                            <option value="deferred">Ditunda</option>
                            <option value="rejected">Ditolak</option>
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

                    {props.detailRec && (
                        <div className="bg-white rounded-xl border border-indigo-300 p-5 space-y-3">
                            <div className="flex items-center justify-between">
                                <h2 className="text-sm font-semibold text-slate-900">
                                    Audit 6 Kriteria Kelayakan PKWTT — {props.detailRec.full_name} ({props.detailRec.employee_code})
                                </h2>
                                <button
                                    type="button"
                                    onClick={() => reload({ detail: undefined })}
                                    className="rounded-lg border border-slate-300 px-2.5 py-1 text-xs cursor-pointer"
                                >
                                    Tutup
                                </button>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                {props.detailRec.eligibility_checks.map((c) => (
                                    <div
                                        key={c.code}
                                        className={`rounded-lg border p-3 text-xs ${
                                            c.passed ? 'border-emerald-200 bg-emerald-50/40' : 'border-rose-200 bg-rose-50/40'
                                        }`}
                                    >
                                        <div className="flex items-center justify-between font-semibold">
                                            <span>{c.label}</span>
                                            <span className={c.passed ? 'text-emerald-700' : 'text-rose-700'}>
                                                {c.passed ? 'LOLOS' : 'TIDAK LOLOS'}
                                            </span>
                                        </div>
                                        <p className="mt-1 text-slate-600">{c.detail}</p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {deciding && (
                        <form onSubmit={submitDecision} className="bg-white rounded-xl border border-indigo-400 p-5 space-y-4">
                            <div className="flex items-center justify-between">
                                <h2 className="text-sm font-semibold text-slate-900">
                                    Keputusan Manajemen — {deciding.full_name} ({deciding.employee_code})
                                </h2>
                                <button
                                    type="button"
                                    onClick={() => setDeciding(null)}
                                    className="text-xs text-slate-500 hover:text-slate-800 cursor-pointer"
                                >
                                    Batal
                                </button>
                            </div>
                            {!deciding.is_data_complete && (
                                <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                                    Data penilaian karyawan ini masih <strong>PENDING ASSESSMENT</strong> sehingga persetujuan PKWTT diblokir oleh sistem sampai seluruh sumber wajib lengkap.
                                </p>
                            )}
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                                <div>
                                    <label className="block text-[11px] font-medium text-slate-600 mb-1">Keputusan Resmi</label>
                                    <select
                                        value={decisionVal}
                                        onChange={(e) => handleDecisionChange(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                    >
                                        <option value="approved_permanent" disabled={!deciding.is_data_complete}>
                                            Disetujui — Karyawan Tetap (PKWTT)
                                        </option>
                                        <option value="extend_contract">Perpanjang Kontrak (PKWT)</option>
                                        <option value="deferred">Tunda Evaluasi</option>
                                        <option value="rejected">Tidak Disetujui</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium text-slate-600 mb-1">Nomor SK</label>
                                    <input
                                        value={decreeNum}
                                        onChange={(e) => setDecreeNum(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                    />
                                </div>
                                {decisionVal === 'approved_permanent' && (
                                    <div className="flex items-center gap-2 pt-5">
                                        <input
                                            id="conv_pkwtt"
                                            type="checkbox"
                                            checked={executeConv}
                                            onChange={(e) => setExecuteConv(e.target.checked)}
                                        />
                                        <label htmlFor="conv_pkwtt" className="text-xs text-slate-700">
                                            Eksekusi mutasi &amp; kontrak PKWTT otomatis
                                        </label>
                                    </div>
                                )}
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">
                                    Catatan Resmi Keputusan Manajemen (min. 8 karakter)
                                </label>
                                <textarea
                                    value={decNotes}
                                    onChange={(e) => setDecNotes(e.target.value)}
                                    rows={2}
                                    required
                                    minLength={8}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                />
                            </div>
                            <button
                                type="submit"
                                disabled={savingDecision}
                                className="rounded-lg bg-slate-900 px-4 py-1.5 text-xs font-semibold text-white disabled:opacity-50 cursor-pointer"
                            >
                                {savingDecision ? 'Menyimpan...' : 'Simpan Keputusan'}
                            </button>
                        </form>
                    )}

                    <div className="bg-white rounded-xl border border-slate-200 overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="bg-slate-900 text-white">
                                <tr>
                                    <th className="px-3 py-2.5">Karyawan</th>
                                    <th className="px-3 py-2.5">Unit &amp; Masa Kerja</th>
                                    <th className="px-3 py-2.5 text-right">Periode</th>
                                    <th className="px-3 py-2.5 text-right">Kumulatif</th>
                                    <th className="px-3 py-2.5">Rekomendasi Sistem</th>
                                    <th className="px-3 py-2.5">Keputusan Manajemen</th>
                                    <th className="px-3 py-2.5 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200">
                                {props.rows.length === 0 && (
                                    <tr>
                                        <td colSpan={7} className="px-4 py-8 text-center text-slate-500">
                                            Belum ada evaluasi PKWTT sesuai filter pada periode ini.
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
                                            <p className="text-slate-800">
                                                {r.department_name} · {r.position_name}
                                            </p>
                                            <p className="text-[11px] text-slate-500">
                                                {r.tenure_months} bulan · {r.years_evaluated} thn dinilai
                                            </p>
                                        </td>
                                        <td className="px-3 py-2.5 text-right font-mono">{r.latest_period_score ?? 'PENDING'}</td>
                                        <td className="px-3 py-2.5 text-right font-mono font-bold text-slate-900">
                                            {r.cumulative_score ?? 'PENDING'}
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <span
                                                className={`inline-block rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                                                    r.eligibility_passed
                                                        ? 'bg-emerald-100 text-emerald-800'
                                                        : !r.is_data_complete
                                                          ? 'bg-slate-200 text-slate-700'
                                                          : 'bg-amber-100 text-amber-800'
                                                }`}
                                            >
                                                {r.system_recommendation_short}
                                            </span>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <p className="font-medium text-slate-800">{r.management_decision_short}</p>
                                            {r.decree_number && (
                                                <p className="text-[10px] font-mono text-slate-500">{r.decree_number}</p>
                                            )}
                                        </td>
                                        <td className="px-3 py-2.5 text-right space-x-1 whitespace-nowrap">
                                            <button
                                                type="button"
                                                onClick={() => reload({ detail: r.id })}
                                                className="rounded border border-slate-300 px-2 py-1 text-[11px] text-slate-700 hover:bg-slate-100 cursor-pointer"
                                            >
                                                6 Kriteria
                                            </button>
                                            {props.canDecide && (
                                                <button
                                                    type="button"
                                                    onClick={() => openModal(r)}
                                                    className="rounded border border-indigo-300 bg-indigo-50 px-2 py-1 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-100 cursor-pointer"
                                                >
                                                    Putuskan
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {lastPage > 1 && (
                        <div className="flex items-center justify-between text-xs text-slate-600">
                            <span>
                                Menampilkan halaman {curPage} dari {lastPage} ({total} rekomendasi)
                            </span>
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    disabled={curPage <= 1}
                                    onClick={() => reload({ page: curPage - 1 })}
                                    className="rounded border border-slate-300 bg-white px-3 py-1 disabled:opacity-40 cursor-pointer"
                                >
                                    Sebelumnya
                                </button>
                                <button
                                    type="button"
                                    disabled={curPage >= lastPage}
                                    onClick={() => reload({ page: curPage + 1 })}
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
