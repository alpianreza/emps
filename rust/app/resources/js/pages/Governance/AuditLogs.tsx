import { Head, router } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import AppHeader, { type SharedUser } from '../../components/AppHeader';

interface AuditLogRow {
    id: number;
    actor_name: string | null;
    actor_email: string | null;
    action: string;
    auditable_type: string;
    auditable_id: number | null;
    reason: string | null;
    approval_reference: string | null;
    ip_address: string | null;
    user_agent: string | null;
    old_values: unknown;
    new_values: unknown;
    created_at: string;
}

interface PageProps {
    auth?: { user?: SharedUser };
    filters: {
        search: string;
        action: string | null;
        page: number;
    };
    logs: {
        rows: AuditLogRow[];
        page: number;
        last_page: number;
        total: number;
    };
    actions: string[];
    selectedLog: AuditLogRow | null;
    [key: string]: unknown;
}

export default function AuditLogs({ filters, logs, actions, selectedLog }: PageProps) {
    const [searchInput, setSearchInput] = useState(filters.search);
    const [actionInput, setActionInput] = useState(filters.action ?? '');
    const [modalLog, setModalLog] = useState<AuditLogRow | null>(selectedLog);

    function applyFilters(page = 1, nextAction = actionInput, nextSearch = searchInput) {
        const params: Record<string, string | number> = { page };
        if (nextSearch.trim()) params.search = nextSearch.trim();
        if (nextAction) params.action = nextAction;
        router.get('/audit-logs', params, { preserveScroll: true });
    }

    function handleFilterSubmit(e: FormEvent) {
        e.preventDefault();
        applyFilters(1);
    }

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Audit Log Sistem (Immutable) — EPMS" />
            <AppHeader active="audit" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Jejak Audit Sistem (Immutable)</h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Menampilkan {logs.total} catatan aktivitas permanen yang dilindungi trigger database.
                        </p>
                    </div>
                </div>

                <form
                    onSubmit={handleFilterSubmit}
                    className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs flex flex-wrap items-center gap-3 text-xs"
                >
                    <input
                        type="text"
                        value={searchInput}
                        onChange={(e) => setSearchInput(e.target.value)}
                        placeholder="Cari aksi, model, alasan, aktor..."
                        className="flex-1 min-w-[220px] rounded-lg border border-slate-300 px-3 py-1.5 focus:border-indigo-500 focus:outline-none"
                    />
                    <select
                        value={actionInput}
                        onChange={(e) => {
                            setActionInput(e.target.value);
                            applyFilters(1, e.target.value, searchInput);
                        }}
                        className="rounded-lg border border-slate-300 px-3 py-1.5"
                    >
                        <option value="">Semua Aksi</option>
                        {actions.map((a) => (
                            <option key={a} value={a}>
                                {a}
                            </option>
                        ))}
                    </select>
                    <button
                        type="submit"
                        className="rounded-lg bg-slate-900 px-4 py-1.5 font-medium text-white hover:bg-slate-800 cursor-pointer"
                    >
                        Terapkan Filter
                    </button>
                </form>

                <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                            <tr>
                                <th className="px-4 py-2.5">Waktu</th>
                                <th className="px-4 py-2.5">Aktor</th>
                                <th className="px-4 py-2.5">Aksi</th>
                                <th className="px-4 py-2.5">Entitas</th>
                                <th className="px-4 py-2.5">Alasan / Referensi</th>
                                <th className="px-4 py-2.5 text-right">Detail Diff</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {logs.rows.map((row) => (
                                <tr key={row.id} className="hover:bg-slate-50">
                                    <td className="px-4 py-2.5 font-mono text-[11px] whitespace-nowrap">
                                        {row.created_at}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        <p className="font-medium text-slate-900">{row.actor_name ?? 'Sistem'}</p>
                                        {row.actor_email && (
                                            <p className="text-[11px] text-slate-500">{row.actor_email}</p>
                                        )}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        <span className="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-medium text-indigo-700">
                                            {row.action}
                                        </span>
                                    </td>
                                    <td className="px-4 py-2.5 font-mono text-[11px] text-slate-600">
                                        {row.auditable_type.split('\\').pop()} #{row.auditable_id ?? '-'}
                                    </td>
                                    <td className="px-4 py-2.5 text-slate-700 max-w-xs truncate">
                                        {row.reason ?? '-'}
                                    </td>
                                    <td className="px-4 py-2.5 text-right">
                                        <button
                                            type="button"
                                            onClick={() => setModalLog(row)}
                                            className="rounded border border-slate-300 px-2.5 py-1 text-[11px] font-medium hover:bg-slate-100 cursor-pointer"
                                        >
                                            Lihat JSON
                                        </button>
                                    </td>
                                </tr>
                            ))}
                            {logs.rows.length === 0 && (
                                <tr>
                                    <td colSpan={6} className="px-4 py-8 text-center text-slate-500">
                                        Tidak ada catatan audit pada filter ini.
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Pagination */}
                <div className="flex items-center justify-between text-xs text-slate-600">
                    <span>
                        Halaman {logs.page} dari {logs.last_page} (Total {logs.total} log)
                    </span>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            disabled={logs.page <= 1}
                            onClick={() => applyFilters(logs.page - 1)}
                            className="rounded-lg border border-slate-300 bg-white px-3 py-1 disabled:opacity-50 cursor-pointer"
                        >
                            Sebelumnya
                        </button>
                        <button
                            type="button"
                            disabled={logs.page >= logs.last_page}
                            onClick={() => applyFilters(logs.page + 1)}
                            className="rounded-lg border border-slate-300 bg-white px-3 py-1 disabled:opacity-50 cursor-pointer"
                        >
                            Berikutnya
                        </button>
                    </div>
                </div>
            </main>

            {/* JSON Diff Detail Modal */}
            {modalLog && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <div className="w-full max-w-3xl rounded-2xl bg-white p-6 shadow-xl space-y-4 max-h-[90vh] overflow-y-auto text-xs">
                        <div className="flex items-center justify-between border-b border-slate-200 pb-3">
                            <div>
                                <h3 className="text-sm font-bold text-slate-900">
                                    Audit #{modalLog.id} · {modalLog.action}
                                </h3>
                                <p className="text-[11px] text-slate-500">
                                    {modalLog.created_at} · IP: {modalLog.ip_address ?? '-'} · Ref:{' '}
                                    {modalLog.approval_reference ?? '-'}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setModalLog(null)}
                                className="rounded-lg border border-slate-300 px-3 py-1 cursor-pointer"
                            >
                                Tutup
                            </button>
                        </div>

                        {modalLog.reason && (
                            <p className="rounded-lg bg-slate-50 p-3 text-slate-700">
                                <span className="font-semibold">Alasan:</span> {modalLog.reason}
                            </p>
                        )}

                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                            <div>
                                <p className="font-semibold text-slate-700 mb-1">Nilai Sebelum (old_values)</p>
                                <pre className="rounded-lg bg-slate-900 p-3 text-[11px] text-amber-200 overflow-x-auto max-h-72">
                                    {JSON.stringify(modalLog.old_values, null, 2)}
                                </pre>
                            </div>
                            <div>
                                <p className="font-semibold text-slate-700 mb-1">Nilai Sesudah (new_values)</p>
                                <pre className="rounded-lg bg-slate-900 p-3 text-[11px] text-emerald-200 overflow-x-auto max-h-72">
                                    {JSON.stringify(modalLog.new_values, null, 2)}
                                </pre>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
