import { Head, Link, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

import AppHeader from '../../components/AppHeader';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';

interface PeriodOpt {
    id: number;
    code: string;
    name: string;
    start_date: string;
    end_date: string;
}

interface AlertRow {
    id: number;
    assessment_period_id: number;
    period_code: string;
    employee_id: number;
    employee_code: string;
    employee_name: string;
    department_name: string;
    anomaly_type: string;
    severity: string;
    summary: string;
    details: Record<string, unknown>;
    status: string;
    resolution_notes: string | null;
    resolved_by_name: string | null;
    resolved_at: string | null;
    created_at: string;
}

interface PageProps {
    canResolve: boolean;
    periods: PeriodOpt[];
    selectedPeriodId: number | null;
    filters: { status: string | null; severity: string | null };
    alerts: AlertRow[];
    stats: { open: number; investigating: number; resolved: number; high_critical: number };
    snapshotHealth: { total: number; intact: number; corrupted: number };
    flash?: { toast?: string };
    errors: Record<string, string>;
    [key: string]: unknown;
}

const SEV_BADGE: Record<string, string> = {
    critical: 'bg-red-100 text-red-800 border-red-200',
    high: 'bg-orange-100 text-orange-800 border-orange-200',
    medium: 'bg-amber-100 text-amber-800 border-amber-200',
    low: 'bg-slate-100 text-slate-700 border-slate-200',
};

const ST_BADGE: Record<string, string> = {
    open: 'bg-red-50 text-red-700',
    investigating: 'bg-blue-50 text-blue-700',
    resolved: 'bg-emerald-50 text-emerald-700',
    dismissed: 'bg-slate-100 text-slate-600',
};

export default function Anomalies() {
    const page = usePage<PageProps>();
    const {
        canResolve,
        periods,
        selectedPeriodId,
        filters,
        alerts,
        stats,
        snapshotHealth,
        errors,
    } = page.props;
    const flash = (page.flash ?? page.props.flash ?? {}) as { toast?: string };

    const [scanning, setScanning] = useState(false);
    const [resolvingId, setResolvingId] = useState<number | null>(null);
    const [newStatus, setNewStatus] = useState('resolved');
    const [notes, setNotes] = useState('');
    const [busyResolve, setBusyResolve] = useState(false);

    function applyFilter(next: { period_id?: number | null; status?: string; severity?: string }) {
        router.get(
            '/anomalies',
            {
                period_id: next.period_id ?? selectedPeriodId ?? '',
                status: next.status ?? filters.status ?? '',
                severity: next.severity ?? filters.severity ?? '',
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }

    function runScan() {
        if (!selectedPeriodId) return;
        setScanning(true);
        router.post(
            '/anomalies/scan',
            { period_id: selectedPeriodId },
            { onFinish: () => setScanning(false) },
        );
    }

    function submitResolve(e: FormEvent) {
        e.preventDefault();
        if (!resolvingId) return;
        setBusyResolve(true);
        router.post(
            `/anomalies/${resolvingId}/resolve`,
            { new_status: newStatus, resolution_notes: notes },
            {
                onSuccess: () => {
                    setResolvingId(null);
                    setNotes('');
                },
                onFinish: () => setBusyResolve(false),
            },
        );
    }

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Integritas Data & Anomali — EPMS" />
            <AppHeader active="anomalies" />

            <main className="max-w-7xl mx-auto px-4 sm:px-6 py-6 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-bold text-slate-900">
                            Integritas Data &amp; Deteksi Anomali
                        </h1>
                        <InfoTooltip text="Pemeriksaan kesesuaian data lintas modul (Absensi, Produksi, QC, dan Skor) untuk mendeteksi ketidaksesuaian lebih awal." />
                    </div>

                    <div className="flex items-center gap-2">
                        <select
                            value={selectedPeriodId ?? ''}
                            onChange={(e) =>
                                applyFilter({
                                    period_id: e.target.value ? Number(e.target.value) : null,
                                })
                            }
                            className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium"
                        >
                            {periods.map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.code} — {p.name}
                                </option>
                            ))}
                        </select>
                        {canResolve && (
                            <button
                                type="button"
                                onClick={runScan}
                                disabled={scanning || !selectedPeriodId}
                                className="rounded-lg bg-slate-900 text-white px-4 py-2 text-xs font-semibold hover:bg-slate-800 disabled:opacity-50 cursor-pointer"
                            >
                                {scanning ? 'Memindai...' : 'Jalankan Pemindaian Periode'}
                            </button>
                        )}
                    </div>
                </div>

                {flash?.toast && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">
                        {flash.toast}
                    </div>
                )}

                <div className="grid grid-cols-2 lg:grid-cols-5 gap-3">
                    <div className="bg-white rounded-xl border border-slate-200 p-4">
                        <p className="text-[11px] font-medium text-slate-500">Anomali Terbuka</p>
                        <p className="text-2xl font-bold text-red-600 mt-1">{stats.open}</p>
                    </div>
                    <div className="bg-white rounded-xl border border-slate-200 p-4">
                        <p className="text-[11px] font-medium text-slate-500">Dalam Investigasi</p>
                        <p className="text-2xl font-bold text-blue-600 mt-1">{stats.investigating}</p>
                    </div>
                    <div className="bg-white rounded-xl border border-slate-200 p-4">
                        <p className="text-[11px] font-medium text-slate-500">High / Critical Open</p>
                        <p className="text-2xl font-bold text-orange-600 mt-1">
                            {stats.high_critical}
                        </p>
                    </div>
                    <div className="bg-white rounded-xl border border-slate-200 p-4">
                        <p className="text-[11px] font-medium text-slate-500">Selesai / Ditutup</p>
                        <p className="text-2xl font-bold text-emerald-600 mt-1">{stats.resolved}</p>
                    </div>
                    <div className="bg-white rounded-xl border border-slate-200 p-4">
                        <p className="text-[11px] font-medium text-slate-500">
                            Integritas SHA-256 Snapshot
                        </p>
                        <p className="text-lg font-bold text-slate-900 mt-1">
                            {snapshotHealth.intact}/{snapshotHealth.total}{' '}
                            <span
                                className={`text-xs font-semibold ${
                                    snapshotHealth.corrupted > 0
                                        ? 'text-red-600'
                                        : 'text-emerald-600'
                                }`}
                            >
                                ({snapshotHealth.corrupted} korup)
                            </span>
                        </p>
                    </div>
                </div>

                <div className="bg-white rounded-xl border border-slate-200 shadow-xs overflow-hidden">
                    <div className="px-4 py-3 border-b border-slate-200 flex flex-wrap items-center gap-3">
                        <select
                            value={filters.status ?? ''}
                            onChange={(e) => applyFilter({ status: e.target.value })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Status</option>
                            <option value="open">Open</option>
                            <option value="investigating">Investigating</option>
                            <option value="resolved">Resolved</option>
                            <option value="dismissed">Dismissed</option>
                        </select>
                        <select
                            value={filters.severity ?? ''}
                            onChange={(e) => applyFilter({ severity: e.target.value })}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Tingkat Keparahan</option>
                            <option value="critical">Critical</option>
                            <option value="high">High</option>
                            <option value="medium">Medium</option>
                            <option value="low">Low</option>
                        </select>
                    </div>

                    <div className="overflow-x-auto">
                        <table className="w-full text-xs">
                            <thead className="bg-slate-50 text-slate-600 border-b border-slate-200">
                                <tr>
                                    <th className="px-4 py-2.5 text-left font-semibold">Severity</th>
                                    <th className="px-4 py-2.5 text-left font-semibold">Karyawan</th>
                                    <th className="px-4 py-2.5 text-left font-semibold">Tipe</th>
                                    <th className="px-4 py-2.5 text-left font-semibold">Ringkasan Temuan</th>
                                    <th className="px-4 py-2.5 text-left font-semibold">Status</th>
                                    <th className="px-4 py-2.5 text-right font-semibold">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {alerts.length === 0 && (
                                    <tr>
                                        <td colSpan={6} className="px-4 py-8 text-center text-slate-400">
                                            Tidak ada temuan anomali pada filter periode ini.
                                        </td>
                                    </tr>
                                )}
                                {alerts.map((a) => (
                                    <tr key={a.id} className="hover:bg-slate-50/60">
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span
                                                className={`inline-block rounded-full border px-2 py-0.5 text-[10px] font-bold uppercase ${
                                                    SEV_BADGE[a.severity] ?? SEV_BADGE.low
                                                }`}
                                            >
                                                {a.severity}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3">
                                            <Link
                                                href={`/employees/${a.employee_id}`}
                                                className="font-semibold text-slate-900 hover:underline"
                                            >
                                                {a.employee_name}
                                            </Link>
                                            <p className="text-[11px] font-mono text-slate-500">
                                                {a.employee_code} · {a.department_name}
                                            </p>
                                        </td>
                                        <td className="px-4 py-3 font-mono text-[11px] text-slate-700">
                                            {a.anomaly_type}
                                        </td>
                                        <td className="px-4 py-3 text-slate-700 max-w-md">
                                            <p>{a.summary}</p>
                                            {a.resolution_notes && (
                                                <p className="text-[11px] text-slate-500 mt-1">
                                                    Catatan: {a.resolution_notes}
                                                    {a.resolved_by_name ? ` (${a.resolved_by_name})` : ''}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <span
                                                className={`inline-block rounded-full px-2.5 py-0.5 text-[11px] font-medium ${
                                                    ST_BADGE[a.status] ?? ST_BADGE.open
                                                }`}
                                            >
                                                {a.status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap">
                                            {canResolve && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setResolvingId(a.id);
                                                        setNewStatus('resolved');
                                                        setNotes(a.resolution_notes ?? '');
                                                    }}
                                                    className="rounded border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                                >
                                                    Tindak Lanjut
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>

                <Modal
                    open={resolvingId !== null}
                    onClose={() => setResolvingId(null)}
                    preventClose={busyResolve}
                    size="sm"
                    tone="warning"
                    title={resolvingId !== null ? `Tindak Lanjut Anomali #${resolvingId}` : ''}
                    subtitle="Catat status resolusi dan temuan verifikasi untuk jejak audit."
                >
                    <form onSubmit={submitResolve} className="space-y-4">
                        <div>
                            <label className="block text-xs font-medium text-slate-700 mb-1">
                                Status Baru
                            </label>
                            <select
                                value={newStatus}
                                onChange={(e) => setNewStatus(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                            >
                                <option value="investigating">Investigating</option>
                                <option value="resolved">Resolved (Selesai)</option>
                                <option value="dismissed">Dismissed (False Positive)</option>
                            </select>
                        </div>
                        <div>
                            <label className="block text-xs font-medium text-slate-700 mb-1">
                                Catatan Tindak Lanjut Audit (min. 5 karakter)
                            </label>
                            <textarea
                                rows={3}
                                value={notes}
                                onChange={(e) => setNotes(e.target.value)}
                                required
                                minLength={5}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                            />
                            {errors.resolution_notes && (
                                <p className="text-xs text-red-600 mt-1">{errors.resolution_notes}</p>
                            )}
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setResolvingId(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={busyResolve}
                                className="rounded-lg bg-[#1E4D8C] text-white px-4 py-1.5 text-xs font-semibold hover:bg-[#173D70] disabled:opacity-50 cursor-pointer"
                            >
                                {busyResolve ? 'Menyimpan...' : 'Simpan'}
                            </button>
                        </div>
                    </form>
                </Modal>
            </main>
        </div>
    );
}
