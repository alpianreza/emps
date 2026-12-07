import { Head, router } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import { useLiveSearch } from '../../lib/useLiveSearch';

interface RankedItem {
    rank: number | null;
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    section_name: string | null;
    position_name: string;
    profile_code: string;
    tenure_months: number;
    tenure_label: string;
    period_score: string | null;
    cumulative_score: string | null;
    ranking_score: string | null;
    years_count: number;
    score_category_short: string;
    gap_to_average: string | null;
    percentile: string | null;
}

interface PageProps {
    periods: Array<{ id: number; code: string; name: string }>;
    selectedPeriodId: number | null;
    departments: Array<{ id: number; name: string }>;
    sections: Array<{ id: number; department_id: number; name: string }>;
    positions: Array<{ id: number; department_id: number; section_id: number | null; name: string }>;
    filters: {
        department_id: number | null;
        section_id: number | null;
        position_id: number | null;
        tenure_band: string;
        basis: string;
        search: string;
    };
    ranking: {
        basis: string;
        peer_count: number;
        pending_count: number;
        peer_average: string | null;
        top_score: string | null;
        ranked: RankedItem[];
        unranked_pending: RankedItem[];
    } | null;
}

export default function Ranking(props: PageProps) {
    const [search, setSearch] = useState(props.filters.search);
    const [showAllPending, setShowAllPending] = useState(false);
    const rank = props.ranking;

    useEffect(() => {
        setSearch(props.filters.search);
    }, [props.filters.search]);

    const visibleSections = props.filters.department_id
        ? props.sections.filter((s) => s.department_id === props.filters.department_id)
        : props.sections;
    const visiblePositions = props.positions.filter((p) => {
        if (props.filters.department_id && p.department_id !== props.filters.department_id) return false;
        if (props.filters.section_id && p.section_id && p.section_id !== props.filters.section_id) return false;
        return true;
    });

    const reload = (patch: Record<string, unknown>, replaceHistory = false) => {
        router.get(
            '/ranking',
            {
                period_id: props.selectedPeriodId ?? undefined,
                department_id: props.filters.department_id ?? undefined,
                section_id: props.filters.section_id ?? undefined,
                position_id: props.filters.position_id ?? undefined,
                tenure_band: props.filters.tenure_band || undefined,
                basis: props.filters.basis,
                search: props.filters.search || undefined,
                ...patch,
            },
            { preserveScroll: true, preserveState: true, replace: replaceHistory },
        );
    };

    useLiveSearch(search, props.filters.search, (next) => {
        reload({ search: next.trim() || undefined }, true);
    });

    const visiblePending = rank
        ? showAllPending
            ? rank.unranked_pending
            : rank.unranked_pending.slice(0, 12)
        : [];

    return (
        <>
            <Head title="Peringkat Karyawan (Peer Group) — EPMS" />
            <div className="min-h-screen bg-slate-50">
                <AppHeader active="ranking" />
                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div className="bg-white rounded-xl border border-slate-200 p-5 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h1 className="text-lg font-semibold text-slate-900">Peringkat Karyawan per Kelompok Sejawat</h1>
                            <p className="text-xs text-slate-500 mt-0.5">
                                Kompetisi adil antar peer group. Karyawan berstatus PENDING ASSESSMENT tidak pernah diberi nilai 0 dan dipisah pada daftar non-peringkat.
                            </p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <select
                                value={props.selectedPeriodId ?? ''}
                                onChange={(e) => reload({ period_id: e.target.value || undefined })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                            >
                                {props.periods.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.code} — {p.name}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={props.filters.basis}
                                onChange={(e) => reload({ basis: e.target.value })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium"
                            >
                                <option value="cumulative">Basis: Skor Kumulatif</option>
                                <option value="period">Basis: Skor Periode</option>
                            </select>
                        </div>
                    </div>

                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Masuk Peringkat</p>
                            <p className="mt-1 text-2xl font-bold text-emerald-700 tabular-nums">{rank?.peer_count ?? 0}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Pending (Dipisah)</p>
                            <p className="mt-1 text-2xl font-bold text-amber-600 tabular-nums">{rank?.pending_count ?? 0}</p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Rata-rata Kelompok</p>
                            <p className="mt-1 text-2xl font-bold text-slate-900 font-mono tabular-nums">
                                {rank?.peer_average ?? '—'}
                            </p>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4">
                            <p className="text-[11px] font-medium text-slate-500 uppercase">Skor Tertinggi</p>
                            <p className="mt-1 text-2xl font-bold text-indigo-700 font-mono tabular-nums">
                                {rank?.top_score ?? '—'}
                            </p>
                        </div>
                    </div>

                    <div className="bg-white rounded-xl border border-slate-200 p-4 grid grid-cols-1 md:grid-cols-5 gap-3">
                        <select
                            value={props.filters.department_id ?? ''}
                            onChange={(e) =>
                                reload({
                                    department_id: e.target.value || undefined,
                                    section_id: undefined,
                                    position_id: undefined,
                                })
                            }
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
                            value={props.filters.section_id ?? ''}
                            onChange={(e) => reload({ section_id: e.target.value || undefined, position_id: undefined })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Bagian</option>
                            {visibleSections.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}
                                </option>
                            ))}
                        </select>
                        <select
                            value={props.filters.position_id ?? ''}
                            onChange={(e) => reload({ position_id: e.target.value || undefined })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Jabatan</option>
                            {visiblePositions.map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.name}
                                </option>
                            ))}
                        </select>
                        <select
                            value={props.filters.tenure_band}
                            onChange={(e) => reload({ tenure_band: e.target.value || undefined })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Masa Kerja</option>
                            <option value="lt_1y">&lt; 1 Tahun</option>
                            <option value="1_2y">1 – 2 Tahun</option>
                            <option value="2_3y">2 – 3 Tahun</option>
                            <option value="gte_3y">&ge; 3 Tahun</option>
                        </select>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                reload({ search: search.trim() || undefined });
                            }}
                            className="relative"
                        >
                            <Search
                                className="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-slate-400"
                                aria-hidden="true"
                            />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari NIK / nama (otomatis)..."
                                className="w-full rounded-lg border border-slate-300 pl-8 pr-8 py-1.5 text-xs focus:border-[#1E4D8C] focus:outline-none"
                            />
                            {search && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setSearch('');
                                        reload({ search: undefined }, true);
                                    }}
                                    aria-label="Hapus pencarian"
                                    className="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                >
                                    <X className="h-3.5 w-3.5" aria-hidden="true" />
                                </button>
                            )}
                        </form>
                    </div>

                    <div className="bg-white rounded-xl border border-slate-200 overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="bg-slate-900 text-white">
                                <tr>
                                    <th className="px-3 py-2.5">Rank</th>
                                    <th className="px-3 py-2.5">Karyawan</th>
                                    <th className="px-3 py-2.5">Unit &amp; Jabatan</th>
                                    <th className="px-3 py-2.5">Masa Kerja</th>
                                    <th className="px-3 py-2.5 text-right">Periode</th>
                                    <th className="px-3 py-2.5 text-right">Kumulatif</th>
                                    <th className="px-3 py-2.5 text-right">Acuan</th>
                                    <th className="px-3 py-2.5 text-right">Selisih Avg</th>
                                    <th className="px-3 py-2.5 text-right">Persentil</th>
                                    <th className="px-3 py-2.5">Kategori</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200">
                                {(rank?.ranked.length ?? 0) === 0 && (
                                    <tr>
                                        <td colSpan={10} className="px-4 py-8 text-center text-slate-500">
                                            Belum ada karyawan yang memenuhi syarat peringkat pada filter ini.
                                        </td>
                                    </tr>
                                )}
                                {rank?.ranked.map((item) => (
                                    <tr key={item.employee_id} className="hover:bg-slate-50">
                                        <td className="px-3 py-2.5 font-mono font-bold text-indigo-700">#{item.rank}</td>
                                        <td className="px-3 py-2.5">
                                            <p className="font-semibold text-slate-900">{item.full_name}</p>
                                            <p className="text-[11px] font-mono text-slate-500">{item.employee_code}</p>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <p className="text-slate-800">{item.department_name}</p>
                                            <p className="text-[11px] text-slate-500">{item.position_name}</p>
                                        </td>
                                        <td className="px-3 py-2.5 text-slate-600">{item.tenure_label}</td>
                                        <td className="px-3 py-2.5 text-right font-mono">{item.period_score ?? '—'}</td>
                                        <td className="px-3 py-2.5 text-right font-mono">{item.cumulative_score ?? '—'}</td>
                                        <td className="px-3 py-2.5 text-right font-mono font-bold text-slate-900">
                                            {item.ranking_score ?? '—'}
                                        </td>
                                        <td
                                            className={`px-3 py-2.5 text-right font-mono ${
                                                (item.gap_to_average ?? '').startsWith('-')
                                                    ? 'text-rose-600'
                                                    : 'text-emerald-700'
                                            }`}
                                        >
                                            {item.gap_to_average
                                                ? (item.gap_to_average.startsWith('-') ? '' : '+') + item.gap_to_average
                                                : '—'}
                                        </td>
                                        <td className="px-3 py-2.5 text-right font-mono">
                                            {item.percentile ? `${item.percentile}%` : '—'}
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-700">
                                                {item.score_category_short}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {rank && rank.unranked_pending.length > 0 && (
                        <div className="bg-amber-50/70 rounded-xl border border-amber-200 p-4 space-y-2.5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="text-xs font-semibold text-amber-900 uppercase">
                                    Dipisahkan (Unranked — {rank.unranked_pending.length} PENDING ASSESSMENT)
                                </h2>
                                {rank.unranked_pending.length > 12 && (
                                    <button
                                        type="button"
                                        onClick={() => setShowAllPending((v) => !v)}
                                        className="rounded-md border border-amber-300 bg-white px-2.5 py-1 text-[11px] font-semibold text-amber-800 hover:bg-amber-100 cursor-pointer"
                                    >
                                        {showAllPending
                                            ? 'Ringkas (12 teratas)'
                                            : `Tampilkan semua (${rank.unranked_pending.length} karyawan)`}
                                    </button>
                                )}
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-2 text-xs">
                                {visiblePending.map((p) => (
                                    <div key={p.employee_id} className="rounded-lg bg-white border border-amber-200 px-3 py-2">
                                        <p className="font-semibold text-slate-900">
                                            {p.full_name} ({p.employee_code})
                                        </p>
                                        <p className="text-[11px] text-slate-500">
                                            {p.department_name} · {p.position_name}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </main>
            </div>
        </>
    );
}
