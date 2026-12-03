import { Head, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import AppHeader from '../../components/AppHeader';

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
    detailRec: RecRow | null;
}

export default function PermanentRecommendations(props: PageProps) {
    const pageCtx = usePage<{ flash?: { toast?: string }; errors?: Record<string, string> }>();
    const toast = pageCtx.props.flash?.toast;
    const errors = pageCtx.props.errors ?? {};

    const [search, setSearch] = useState(props.filters.search);
    const [deciding, setDeciding] = useState<RecRow | null>(null);
    const [decisionVal, setDecisionVal] = useState('approved_permanent');
    const [decreeNum, setDecreeNum] = useState('');
    const [decNotes, setDecNotes] = useState('');
    const [executeConv, setExecuteConv] = useState(true);

    const reload = (patch: Record<string, unknown>) => {
        router.get(
            '/permanent-recommendations',
            {
                period_id: props.selectedPeriodId ?? undefined,
                department_id: props.filters.department_id ?? undefined,
                system_rec: props.filters.system_rec || undefined,
                decision: props.filters.decision || undefined,
                search: props.filters.search || undefined,
                detail: props.detailRec?.id ?? undefined,
                ...patch,
            },
            { preserveScroll: true, preserveState: true },
        );
    };

    const generateNow = () => {
        if (!props.selectedPeriodId) return;
        router.post('/permanent-recommendations/generate', { period_id: props.selectedPeriodId });
    };

    const openModal = (rec: RecRow) => {
        setDeciding(rec);
        setDecisionVal(rec.is_data_complete && rec.eligibility_passed ? 'approved_permanent' : 'extend_contract');
        setDecreeNum(rec.decree_number ?? `SK-PKWTT-${new Date().getFullYear()}-${rec.employee_code}`);
        setDecNotes(rec.decision_notes ?? '');
        setExecuteConv(rec.is_data_complete && rec.eligibility_passed);
    };

    const submitDecision = (e: FormEvent) => {
        e.preventDefault();
        if (!deciding) return;
        router.post(
            `/permanent-recommendations/${deciding.id}/decide`,
            {
                management_decision: decisionVal,
                decree_number: decreeNum || null,
                decision_notes: decNotes,
                execute_pkwtt_conversion: executeConv,
            },
            { onSuccess: () => setDeciding(null) },
        );
    };

    return (
        <>
            <Head title="Rekomendasi Pengangkatan Karyawan Tetap (PKWTT) — EPMS" />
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
                                onChange={(e) => reload({ period_id: e.target.value || undefined, detail: undefined })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            >
                                {props.periods.map((p) => <option key={p.id} value={p.id}>{p.code} — {p.name}</option>)}
                            </select>
                            {props.canReview && (
                                <button type="button" onClick={generateNow} className="rounded-lg bg-slate-900 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-slate-800">
                                    Evaluasi Kelayakan PKWTT
                                </button>
                            )}
                        </div>
                    </div>

                    {toast && (
                        <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">{toast}</div>
                    )}
                    {Object.keys(errors).length > 0 && (
                        <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800 space-y-1">
                            {Object.entries(errors).map(([k, v]) => <p key={k}><strong>{k}:</strong> {v}</p>)}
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
                        <select value={props.filters.department_id ?? ''} onChange={(e) => reload({ department_id: e.target.value || undefined })} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                            <option value="">Semua Departemen</option>
                            {props.departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                        </select>
                        <select value={props.filters.system_rec} onChange={(e) => reload({ system_rec: e.target.value || undefined })} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                            <option value="">Semua Rekomendasi Sistem</option>
                            <option value="recommend_permanent">Rekomendasi PKWTT</option>
                            <option value="recommend_with_review">Perlu Review</option>
                            <option value="extend_contract">Perpanjang PKWT</option>
                            <option value="not_recommended">Belum Direkomendasikan</option>
                            <option value="blocked_incomplete_data">Diblokir (Pending)</option>
                        </select>
                        <select value={props.filters.decision} onChange={(e) => reload({ decision: e.target.value || undefined })} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                            <option value="">Semua Keputusan</option>
                            <option value="pending">Menunggu</option>
                            <option value="approved_permanent">Disetujui PKWTT</option>
                            <option value="extend_contract">Perpanjang PKWT</option>
                            <option value="deferred">Ditunda</option>
                            <option value="rejected">Ditolak</option>
                        </select>
                        <form onSubmit={(e) => { e.preventDefault(); reload({ search }); }} className="flex gap-2 flex-1">
                            <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Cari NIK atau nama..." className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs" />
                            <button type="submit" className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700">Cari</button>
                        </form>
                    </div>

                    {props.detailRec && (
                        <div className="bg-white rounded-xl border border-indigo-300 p-5 space-y-3">
                            <div className="flex items-center justify-between">
                                <h2 className="text-sm font-semibold text-slate-900">
                                    Audit 6 Kriteria Kelayakan PKWTT — {props.detailRec.full_name} ({props.detailRec.employee_code})
                                </h2>
                                <button type="button" onClick={() => reload({ detail: undefined })} className="rounded-lg border border-slate-300 px-2.5 py-1 text-xs">Tutup</button>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                {props.detailRec.eligibility_checks.map((c) => (
                                    <div key={c.code} className={`rounded-lg border p-3 text-xs ${c.passed ? 'border-emerald-200 bg-emerald-50/40' : 'border-rose-200 bg-rose-50/40'}`}>
                                        <div className="flex items-center justify-between font-semibold">
                                            <span>{c.label}</span>
                                            <span className={c.passed ? 'text-emerald-700' : 'text-rose-700'}>{c.passed ? 'LOLOS' : 'TIDAK LOLOS'}</span>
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
                                <button type="button" onClick={() => setDeciding(null)} className="text-xs text-slate-500">Batal</button>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                                <div>
                                    <label className="block text-[11px] font-medium text-slate-600 mb-1">Keputusan Resmi</label>
                                    <select value={decisionVal} onChange={(e) => setDecisionVal(e.target.value)} className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs">
                                        <option value="approved_permanent">Disetujui — Karyawan Tetap (PKWTT)</option>
                                        <option value="extend_contract">Perpanjang Kontrak (PKWT)</option>
                                        <option value="deferred">Tunda Evaluasi</option>
                                        <option value="rejected">Tidak Disetujui</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium text-slate-600 mb-1">Nomor SK</label>
                                    <input value={decreeNum} onChange={(e) => setDecreeNum(e.target.value)} className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs" />
                                </div>
                                <div className="flex items-center gap-2 pt-5">
                                    <input id="conv_pkwtt" type="checkbox" checked={executeConv} onChange={(e) => setExecuteConv(e.target.checked)} />
                                    <label htmlFor="conv_pkwtt" className="text-xs text-slate-700">Eksekusi mutasi &amp; kontrak PKWTT otomatis</label>
                                </div>
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-slate-600 mb-1">Catatan Resmi Keputusan Manajemen (min. 8 karakter)</label>
                                <textarea value={decNotes} onChange={(e) => setDecNotes(e.target.value)} rows={2} required minLength={8} className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs" />
                            </div>
                            <button type="submit" className="rounded-lg bg-slate-900 px-4 py-1.5 text-xs font-semibold text-white">Simpan Keputusan</button>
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
                                    <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-500">Belum ada evaluasi PKWTT pada periode ini. Klik "Evaluasi Kelayakan PKWTT".</td></tr>
                                )}
                                {props.rows.map((r) => (
                                    <tr key={r.id} className="hover:bg-slate-50">
                                        <td className="px-3 py-2.5">
                                            <p className="font-semibold text-slate-900">{r.full_name}</p>
                                            <p className="text-[11px] font-mono text-slate-500">{r.employee_code}</p>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <p className="text-slate-800">{r.department_name} · {r.position_name}</p>
                                            <p className="text-[11px] text-slate-500">{r.tenure_months} bulan · {r.years_evaluated} thn dinilai</p>
                                        </td>
                                        <td className="px-3 py-2.5 text-right font-mono">{r.latest_period_score ?? 'PENDING'}</td>
                                        <td className="px-3 py-2.5 text-right font-mono font-bold text-slate-900">{r.cumulative_score ?? 'PENDING'}</td>
                                        <td className="px-3 py-2.5">
                                            <span className={`inline-block rounded-full px-2 py-0.5 text-[10px] font-semibold ${r.eligibility_passed ? 'bg-emerald-100 text-emerald-800' : !r.is_data_complete ? 'bg-slate-200 text-slate-700' : 'bg-amber-100 text-amber-800'}`}>
                                                {r.system_recommendation_short}
                                            </span>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <p className="font-medium text-slate-800">{r.management_decision_short}</p>
                                            {r.decree_number && <p className="text-[10px] font-mono text-slate-500">{r.decree_number}</p>}
                                        </td>
                                        <td className="px-3 py-2.5 text-right space-x-1 whitespace-nowrap">
                                            <button type="button" onClick={() => reload({ detail: r.id })} className="rounded border border-slate-300 px-2 py-1 text-[11px] text-slate-700">6 Kriteria</button>
                                            {props.canDecide && (
                                                <button type="button" onClick={() => openModal(r)} className="rounded border border-indigo-300 bg-indigo-50 px-2 py-1 text-[11px] font-semibold text-indigo-700">Putuskan</button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </main>
            </div>
        </>
    );
}
