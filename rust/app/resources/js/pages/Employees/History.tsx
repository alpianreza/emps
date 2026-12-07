import { Head, router } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { useState } from 'react';
import AppHeader from '../../components/AppHeader';
import { useLiveSearch } from '../../lib/useLiveSearch';

interface SimpleOption {
    id: number;
    code: string;
    name: string;
}

interface MovementRow {
    id: number;
    employee_id: number;
    employee_code: string;
    full_name: string;
    movement_type: string;
    movement_type_label: string;
    effective_date: string;
    end_date: string | null;
    from_department_name: string | null;
    to_department_name: string;
    from_position_name: string | null;
    to_position_name: string;
    to_employment_type_label: string;
    to_employment_status_label: string;
    decree_number: string | null;
    reason: string;
}

interface PageProps {
    filters: {
        search: string;
        departmentId: number | null;
        movementType: string | null;
        page: number;
    };
    movements: {
        rows: MovementRow[];
        page: number;
        last_page: number;
        total: number;
    };
    departments: SimpleOption[];
    [key: string]: unknown;
}

const MOVEMENT_TYPES = [
    { value: '', label: 'Semua Jenis Mutasi' },
    { value: 'hiring', label: 'Penerimaan Awal' },
    { value: 'mutation', label: 'Mutasi Departemen' },
    { value: 'transfer', label: 'Transfer Bagian' },
    { value: 'promotion', label: 'Promosi Jabatan' },
    { value: 'demotion', label: 'Demosi Jabatan' },
    { value: 'status_change', label: 'Perubahan Status Kerja' },
    { value: 'contract_renewal', label: 'Perpanjangan Kontrak' },
    { value: 'kartap_conversion', label: 'Pengangkatan Karyawan Tetap (PKWTT)' },
];

export default function EmploymentHistory({ filters, movements, departments }: PageProps) {
    const [searchInput, setSearchInput] = useState(filters.search);

    function visitHistory(
        overrides: Record<string, string | number | null | undefined>,
        options?: { replace?: boolean },
    ) {
        const params: Record<string, string | number> = {};
        const q = overrides.search !== undefined ? overrides.search : searchInput;
        const d =
            overrides.department_id !== undefined ? overrides.department_id : filters.departmentId;
        const mt =
            overrides.movement_type !== undefined ? overrides.movement_type : filters.movementType;
        const pg = overrides.page !== undefined ? overrides.page : 1;

        if (q) params.search = String(q).trim();
        if (d) params.department_id = d;
        if (mt) params.movement_type = mt;
        if (Number(pg) > 1) params.page = Number(pg);

        router.get('/employment-history', params, {
            preserveState: true,
            preserveScroll: true,
            replace: options?.replace ?? false,
        });
    }

    useLiveSearch(searchInput, filters.search, (next) => {
        visitHistory({ search: next, page: 1 }, { replace: true });
    });

    return (
        <>
            <Head title="Riwayat Mutasi — EPMS | PT YoungHyun Star" />
            <div className="min-h-screen bg-slate-50 text-slate-900">
                <AppHeader active="history" />

                <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-5">
                    <div>
                        <h1 className="text-xl font-semibold text-slate-900">
                            Riwayat Mutasi &amp; Penugasan Historis
                        </h1>
                        <p className="text-xs text-slate-500 mt-0.5">
                            Catatan kronologis immutable seluruh penerimaan, mutasi, promosi, dan
                            perubahan status kerja (basis resolusi KPI historis).
                        </p>
                    </div>

                    <div className="bg-white rounded-xl border border-slate-200 overflow-hidden">
                        <div className="border-b border-slate-200 p-4 flex flex-wrap items-center gap-2">
                            <select
                                value={filters.departmentId ?? ''}
                                onChange={(e) =>
                                    visitHistory({
                                        department_id: e.target.value
                                            ? Number(e.target.value)
                                            : null,
                                        page: 1,
                                    })
                                }
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs bg-white max-w-48"
                            >
                                <option value="">Semua Departemen Tujuan</option>
                                {departments.map((d) => (
                                    <option key={d.id} value={d.id}>
                                        {d.name}
                                    </option>
                                ))}
                            </select>

                            <select
                                value={filters.movementType ?? ''}
                                onChange={(e) =>
                                    visitHistory({
                                        movement_type: e.target.value || null,
                                        page: 1,
                                    })
                                }
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs bg-white"
                            >
                                {MOVEMENT_TYPES.map((t) => (
                                    <option key={t.value} value={t.value}>
                                        {t.label}
                                    </option>
                                ))}
                            </select>

                            <div className="relative flex items-center ml-auto">
                                <Search
                                    className="pointer-events-none absolute left-2.5 h-3.5 w-3.5 text-slate-400"
                                    aria-hidden="true"
                                />
                                <input
                                    type="text"
                                    value={searchInput}
                                    onChange={(e) => setSearchInput(e.target.value)}
                                    placeholder="Cari Nama / NIK / No. SK..."
                                    className="rounded-lg border border-slate-300 bg-white pl-8 pr-7 py-1.5 text-xs w-56 focus:border-[#1E4D8C] focus:outline-none focus:ring-1 focus:ring-[#1E4D8C]"
                                />
                                {searchInput && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setSearchInput('');
                                            visitHistory({ search: '', page: 1 }, { replace: true });
                                        }}
                                        aria-label="Hapus pencarian"
                                        className="absolute right-2 text-slate-400 hover:text-slate-600 cursor-pointer"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                    </button>
                                )}
                            </div>
                        </div>

                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="bg-slate-50 border-b border-slate-200 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-4 py-3">Periode Berlaku</th>
                                        <th className="px-4 py-3">Karyawan</th>
                                        <th className="px-4 py-3">Jenis &amp; SK</th>
                                        <th className="px-4 py-3">Perubahan Penugasan</th>
                                        <th className="px-4 py-3">Alasan</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {movements.rows.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={5}
                                                className="px-4 py-8 text-center text-slate-500"
                                            >
                                                Belum ada data riwayat mutasi sesuai filter.
                                            </td>
                                        </tr>
                                    ) : (
                                        movements.rows.map((m) => (
                                            <tr key={m.id} className="hover:bg-slate-50/70">
                                                <td className="px-4 py-2.5 font-mono text-slate-700 whitespace-nowrap">
                                                    <p>{m.effective_date}</p>
                                                    <p className="text-[11px] text-slate-400">
                                                        s/d {m.end_date ?? 'Sekarang'}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <p className="font-semibold text-slate-900">
                                                        {m.full_name}
                                                    </p>
                                                    <p className="text-[11px] font-mono text-slate-500">
                                                        {m.employee_code}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <p className="font-semibold text-indigo-700">
                                                        {m.movement_type_label}
                                                    </p>
                                                    <p className="text-[11px] font-mono text-slate-500">
                                                        {m.decree_number ?? '—'}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-2.5">
                                                    <p className="text-slate-800">
                                                        {m.from_department_name
                                                            ? `${m.from_department_name} → `
                                                            : ''}
                                                        <strong>{m.to_department_name}</strong>
                                                    </p>
                                                    <p className="text-[11px] text-slate-500">
                                                        {m.to_position_name} ·{' '}
                                                        {m.to_employment_type_label} (
                                                        {m.to_employment_status_label})
                                                    </p>
                                                </td>
                                                <td className="px-4 py-2.5 text-slate-600 max-w-xs">
                                                    {m.reason}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>

                        {movements.total > 0 && (
                            <div className="border-t border-slate-200 px-4 py-3 flex items-center justify-between text-xs text-slate-600">
                                <span>
                                    Halaman <strong className="font-mono">{movements.page}</strong>{' '}
                                    dari{' '}
                                    <strong className="font-mono">{movements.last_page}</strong> (
                                    {movements.total} riwayat)
                                </span>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        disabled={movements.page <= 1}
                                        onClick={() =>
                                            visitHistory({ page: movements.page - 1 })
                                        }
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-medium hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                    >
                                        Sebelumnya
                                    </button>
                                    <button
                                        type="button"
                                        disabled={movements.page >= movements.last_page}
                                        onClick={() =>
                                            visitHistory({ page: movements.page + 1 })
                                        }
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-medium hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                                    >
                                        Berikutnya
                                    </button>
                                </div>
                            </div>
                        )}
                    </div>
                </main>
            </div>
        </>
    );
}
