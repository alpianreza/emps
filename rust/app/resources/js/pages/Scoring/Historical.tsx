import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AppHeader from '../../components/AppHeader';

interface HistRow {
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    position_name: string;
    years_count: number;
    cumulative_score: string | null;
    trend_direction: string;
    trend_label: string;
    weighting_scheme_label: string;
}

interface TimelineEntry {
    year_index: number;
    assessment_year: number;
    period_start: string;
    period_end: string;
    periods_count: number;
    average_score: string;
    applied_weight_pct: string;
    weighted_contribution: string;
    positions_held: Array<{ department?: string; section?: string; position?: string; kpi_profile?: string; from?: string; to?: string }>;
}

interface HistoricalSummary {
    has_history: boolean;
    years_count: number;
    cumulative_score: string | null;
    trend_label?: string;
    trend_delta: string | null;
    weighting_scheme_label: string;
    timeline: TimelineEntry[];
}

interface PageProps {
    canRun: boolean;
    departments: Array<{ id: number; name: string }>;
    filters: { department_id: number | null; trend: string; search: string };
    stats: {
        with_history_count: number;
        multi_year_3plus: number;
        improving_count: number;
        avg_cumulative: string | null;
    };
    rows: HistRow[];
    page: number;
    lastPage: number;
    total: number;
    detailEmployeeId: number | null;
    detailSummary: HistoricalSummary | null;
}

export default function Historical(props: PageProps) {
    const pageCtx = usePage<{ flash?: { toast?: string } }>();
    const toast = pageCtx.props.flash?.toast;
    const [search, setSearch] = useState(props.filters.search);

    const reload = (patch: Record<string, unknown>) => {
        router.get(
            '/historical-performance',
            {
                department_id: props.filters.department_id ?? undefined,
                trend: props.filters.trend || undefined,
                search: props.filters.search || undefined,
                page: props.page,
                detail: props.detailEmployeeId ?? undefined,
                ...patch,
            },
            { preserveScroll: true, preserveState: true },
        );
    };

    return (
        <>
            <Head title="Histori Kinerja Multi-Tahun — EPMS" />
            <div className="min-h-screen bg-slate-50">
                <AppHeader active="historical" />
                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="bg-white rounded-xl border border-slate-200 p-5 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h1 className="text-lg font-semibold text-slate-900">
                                Histori Kinerja Multi-Tahun (Pembobotan 50% / 30% / 20%)
                            </h1>
                            <p className="text-xs text-slate-500 mt-0.5">
                                Akumulasi rata-rata skor tahunan lengkap dengan normalisasi otomatis (&lt; 3 tahun) &amp; pelacakan mutasi jabatan.
                            </p>
                        </div>
                        {props.canRun && (
                            <Link
                                href="/historical-performance/sync"
                                method="post"
                                as="button"
                                className="rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                            >
                                Sinkronkan Histori Multi-Tahun
                            </Link>
                        )}
                    </div>

                    {toast && (
                        <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">
                            {toast}
                        </div>
                    )}

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Karyawan Memiliki Histori</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 tabular-nums">{props.stats.with_history_count}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Multi-Tahun (3+ Thn)</p>
                            <p className="mt-1 text-2xl font-bold text-indigo-700 tabular-nums">{props.stats.multi_year_3plus}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Tren Meningkat</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">{props.stats.improving_count}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Rata-rata Kumulatif</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 font-mono tabular-nums">{props.stats.avg_cumulative ?? '—'}</p>
                        </div>
                    </div>

                    <div className="bg-white rounded-xl border border-slate-200 p-4 flex flex-wrap gap-3">
                        <select
                            value={props.filters.department_id ?? ''}
                            onChange={(e) => reload({ department_id: e.target.value || undefined, page: 1 })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Departemen</option>
                            {props.departments.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                        </select>
                        <select
                            value={props.filters.trend}
                            onChange={(e) => reload({ trend: e.target.value || undefined, page: 1 })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Tren</option>
                            <option value="improving">Meningkat</option>
                            <option value="stable">Stabil</option>
                            <option value="declining">Menurun</option>
                            <option value="insufficient_data">Data Tunggal</option>
                        </select>
                        <form onSubmit={(e) => { e.preventDefault(); reload({ search, page: 1 }); }} className="flex gap-2 flex-1">
                            <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Cari NIK atau nama..." className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs" />
                            <button type="submit" className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700">Cari</button>
                        </form>
                    </div>

                    {props.detailEmployeeId && props.detailSummary && (
                        <div className="bg-white rounded-xl border border-indigo-300 p-5 space-y-3">
                            <div className="flex items-center justify-between">
                                <div>
                                    <h2 className="text-sm font-semibold text-slate-900">
                                        Timeline Histori ({props.detailSummary.weighting_scheme_label})
                                    </h2>
                                    <p className="text-xs text-slate-500">
                                        Skor Kumulatif: <span className="font-mono font-semibold text-slate-900">{props.detailSummary.cumulative_score ?? '—'}</span>
                                        {props.detailSummary.trend_delta && ` · Delta: ${props.detailSummary.trend_delta}`}
                                    </p>
                                </div>
                                <button type="button" onClick={() => reload({ detail: undefined })} className="rounded-lg border border-slate-300 px-2.5 py-1 text-xs">Tutup</button>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                                {props.detailSummary.timeline.map((t) => (
                                    <div key={t.assessment_year} className="rounded-lg border border-slate-200 p-3 text-xs space-y-1">
                                        <div className="flex justify-between font-semibold text-slate-900">
                                            <span>Tahun {t.assessment_year} ({t.periods_count} prd)</span>
                                            <span className="font-mono">{t.average_score}</span>
                                        </div>
                                        <p className="text-[11px] text-slate-500 font-mono">
                                            Bobot {t.applied_weight_pct}% → Kontribusi {t.weighted_contribution}
                                        </p>
                                        {t.positions_held.map((ph, i) => (
                                            <p key={i} className="text-[11px] text-slate-600">
                                                • {ph.department} / {ph.position} ({ph.kpi_profile ?? 'Canonical'})
                                            </p>
                                        ))}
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
                                    <th className="px-3 py-2.5">Departemen &amp; Jabatan</th>
                                    <th className="px-3 py-2.5 text-center">Tahun</th>
                                    <th className="px-3 py-2.5">Skema Bobot</th>
                                    <th className="px-3 py-2.5 text-right">Kumulatif</th>
                                    <th className="px-3 py-2.5">Tren</th>
                                    <th className="px-3 py-2.5 text-right">Detail</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200">
                                {props.rows.length === 0 && (
                                    <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-500">Belum ada catatan histori terverifikasi. Jalankan kalkulasi &amp; sinkronisasi.</td></tr>
                                )}
                                {props.rows.map((r) => (
                                    <tr key={r.employee_id} className="hover:bg-slate-50">
                                        <td className="px-3 py-2.5">
                                            <p className="font-semibold text-slate-900">{r.full_name}</p>
                                            <p className="text-[11px] font-mono text-slate-500">{r.employee_code}</p>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <p className="text-slate-800">{r.department_name}</p>
                                            <p className="text-[11px] text-slate-500">{r.position_name}</p>
                                        </td>
                                        <td className="px-3 py-2.5 text-center font-mono">{r.years_count}</td>
                                        <td className="px-3 py-2.5 text-slate-600">{r.weighting_scheme_label}</td>
                                        <td className="px-3 py-2.5 text-right font-mono font-bold text-slate-900">{r.cumulative_score ?? '—'}</td>
                                        <td className="px-3 py-2.5">
                                            <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-700">{r.trend_label}</span>
                                        </td>
                                        <td className="px-3 py-2.5 text-right">
                                            <button type="button" onClick={() => reload({ detail: r.employee_id })} className="rounded border border-slate-300 px-2.5 py-1 text-[11px] font-medium text-slate-700">Timeline</button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {props.lastPage > 1 && (
                        <div className="flex items-center justify-between text-xs text-slate-600">
                            <span>Halaman {props.page} dari {props.lastPage} ({props.total} karyawan)</span>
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
