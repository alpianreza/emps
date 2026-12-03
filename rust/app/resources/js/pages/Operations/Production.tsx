import { Head, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import EmployeePicker from '../../components/EmployeePicker';
import OpScoreBoard, {
    type OpScoreBoardData,
    type OrgDeptOption,
    type OrgSectionOption,
} from '../../components/OpScoreBoard';

interface LineProductionSummary {
    has_data: boolean;
    working_days_count: number;
    records_count: number;
    total_target_output: number;
    total_actual_output: number;
    target_achievement_score: string | null;
    manpower_productivity_score: string | null;
    target_consistency_score: string | null;
    total_score: string | null;
    consistent_days: number;
    avg_actual_manpower: string;
    avg_standard_manpower: string;
}

interface PageProps {
    canManage: boolean;
    smvEnabled: boolean;
    month: string;
    monthLabel: string;
    activeTab: 'lines' | 'scores' | 'outputs' | 'orders' | 'downtime';
    filters: { search: string; departmentId: number | null; sectionId: number | null };
    board: OpScoreBoardData;
    lineSummaries: Array<{
        department_id: number;
        department_code: string;
        department_name: string;
        summary: LineProductionSummary;
    }>;
    lineLogs: Array<{
        id: number;
        record_date: string;
        department_name: string;
        style_code: string | null;
        target_output: number;
        actual_output: number;
        standard_manpower: number;
        actual_manpower: number;
        rework_qty: number;
        notes: string | null;
    }>;
    outputs: Array<{
        id: number;
        record_date: string;
        employee_code: string;
        employee_name: string;
        order_number: string;
        operation_code: string;
        actual_output: number;
        rework_qty: number;
        smv_applied: string;
        earned_standard_minutes: string;
    }>;
    orders: Array<{
        id: number;
        order_number: string;
        buyer_name: string;
        style_code: string;
        style_name: string;
        order_qty: number;
        completed_qty: number;
        difficulty_factor: string;
        start_date: string;
        due_date: string;
        status: string;
    }>;
    operations: Array<{
        id: number;
        department_name: string;
        operation_code: string;
        operation_name: string;
        standard_smv: string;
        difficulty_level: string;
        is_active: boolean;
    }>;
    downtimes: Array<{
        id: number;
        record_date: string;
        employee_name: string | null;
        section_name: string | null;
        downtime_minutes: number;
        category: string;
        attributable_to_operator: boolean;
        reason: string;
    }>;
    departments: OrgDeptOption[];
    sections: OrgSectionOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = new Date().toISOString().slice(0, 10);

export default function ProductionPage({
    canManage,
    smvEnabled,
    month,
    monthLabel,
    activeTab,
    filters,
    board,
    lineSummaries,
    lineLogs,
    outputs,
    orders,
    operations,
    downtimes,
    departments,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;

    const [lineModal, setLineModal] = useState(false);
    const [lineForm, setLineForm] = useState({
        department_id: departments[0] ? String(departments[0].id) : '',
        style_code: '',
        record_date: TODAY,
        target_output: '400',
        actual_output: '400',
        standard_manpower: '25',
        actual_manpower: '25',
        standard_working_minutes: '480',
        actual_working_minutes: '480',
        rework_qty: '0',
        notes: '',
    });

    const [smvModal, setSmvModal] = useState(false);
    const [empId, setEmpId] = useState<number | null>(null);
    const [empLabel, setEmpLabel] = useState<string | null>(null);
    const [smvForm, setSmvForm] = useState({
        production_order_id: orders[0] ? String(orders[0].id) : '',
        operation_id: operations[0] ? String(operations[0].id) : '',
        record_date: TODAY,
        actual_output: '120',
        rework_qty: '0',
        effective_working_minutes: '480',
        notes: '',
    });

    const [orderModal, setOrderModal] = useState(false);
    const [ordForm, setOrdForm] = useState({
        order_number: '',
        buyer_name: '',
        style_code: '',
        style_name: '',
        order_qty: '500',
        start_date: TODAY,
        due_date: TODAY,
    });

    const [dwnModal, setDwnModal] = useState(false);
    const [dwnEmpId, setDwnEmpId] = useState<number | null>(null);
    const [dwnEmpLabel, setDwnEmpLabel] = useState<string | null>(null);
    const [dwnForm, setDwnForm] = useState({
        record_date: TODAY,
        downtime_minutes: '30',
        category: 'machine_breakdown',
        reason: '',
    });

    function switchTab(tab: string) {
        router.get('/production', { month, tab }, { preserveScroll: true });
    }

    function submitLineOutput(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/production/line-outputs',
            {
                ...lineForm,
                department_id: Number(lineForm.department_id),
                target_output: Number(lineForm.target_output),
                actual_output: Number(lineForm.actual_output),
                standard_manpower: Number(lineForm.standard_manpower),
                actual_manpower: Number(lineForm.actual_manpower),
                standard_working_minutes: Number(lineForm.standard_working_minutes),
                actual_working_minutes: Number(lineForm.actual_working_minutes),
                rework_qty: Number(lineForm.rework_qty),
            },
            { onSuccess: () => setLineModal(false) },
        );
    }

    function submitSmvOutput(e: FormEvent) {
        e.preventDefault();
        if (!empId) return;
        router.post(
            '/production/outputs',
            {
                ...smvForm,
                employee_id: empId,
                production_order_id: Number(smvForm.production_order_id),
                operation_id: Number(smvForm.operation_id),
                actual_output: Number(smvForm.actual_output),
                rework_qty: Number(smvForm.rework_qty),
                effective_working_minutes: Number(smvForm.effective_working_minutes),
            },
            { onSuccess: () => setSmvModal(false) },
        );
    }

    function submitOrder(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/production/orders',
            { ...ordForm, order_qty: Number(ordForm.order_qty) },
            { onSuccess: () => setOrderModal(false) },
        );
    }

    function submitDowntime(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/production/downtime',
            {
                ...dwnForm,
                employee_id: dwnEmpId,
                downtime_minutes: Number(dwnForm.downtime_minutes),
            },
            { onSuccess: () => setDwnModal(false) },
        );
    }

    const tabs = smvEnabled
        ? [
              { key: 'scores', label: 'Skor Produksi (SMV)' },
              { key: 'outputs', label: 'Log Output SMV' },
              { key: 'orders', label: 'Order & Operasi' },
              { key: 'downtime', label: 'Log Downtime' },
          ]
        : [
              { key: 'lines', label: 'Performa Line (Non-SMV)' },
              { key: 'scores', label: 'Skor Karyawan (Line)' },
              { key: 'outputs', label: 'Log Output SMV' },
              { key: 'orders', label: 'Order & Operasi' },
              { key: 'downtime', label: 'Log Downtime' },
          ];

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Penilaian Produksi — EPMS" />
            <AppHeader active="production" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">
                            Produksi &amp; Operasional Line
                        </h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Mode aktif:{' '}
                            <span className="font-semibold">
                                {smvEnabled
                                    ? 'SMV Individu (Earned SMV / Jam Kerja)'
                                    : 'Line Produksi & SPV Non-SMV'}
                            </span>
                            . Downtime dicatat terpisah (0% penalti skor).
                        </p>
                    </div>
                    {canManage && (
                        <div className="flex flex-wrap gap-2">
                            {!smvEnabled ? (
                                <button
                                    type="button"
                                    onClick={() => setLineModal(true)}
                                    className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                                >
                                    + Output Harian Line
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setSmvModal(true)}
                                    className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                                >
                                    + Output Individu SMV
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => setOrderModal(true)}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium cursor-pointer"
                            >
                                + Production Order
                            </button>
                            <button
                                type="button"
                                onClick={() => setDwnModal(true)}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium cursor-pointer"
                            >
                                + Downtime
                            </button>
                        </div>
                    )}
                </div>

                {toast && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">
                        {toast}
                    </div>
                )}
                {Object.keys(errors).length > 0 && (
                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700">
                        {Object.entries(errors).map(([k, v]) => (
                            <p key={k}>
                                <span className="font-mono">{k}</span>: {v}
                            </p>
                        ))}
                    </div>
                )}

                <div className="flex flex-wrap gap-1 rounded-xl border border-slate-200 bg-white p-1 w-fit">
                    {tabs.map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            onClick={() => switchTab(t.key)}
                            className={`rounded-lg px-3 py-1.5 text-xs font-medium cursor-pointer ${
                                activeTab === t.key
                                    ? 'bg-indigo-600 text-white'
                                    : 'text-slate-600 hover:bg-slate-100'
                            }`}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>

                {activeTab === 'lines' && !smvEnabled && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-3 text-xs">
                            {lineSummaries.map((ls) => (
                                <div
                                    key={ls.department_id}
                                    className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-2"
                                >
                                    <div className="flex items-center justify-between">
                                        <span className="font-bold text-slate-900">
                                            {ls.department_name}
                                        </span>
                                        <span className="font-mono text-indigo-700 font-bold text-sm">
                                            {ls.summary.total_score ?? '—'}
                                        </span>
                                    </div>
                                    <p className="text-[11px] text-slate-600">
                                        Output: {ls.summary.total_actual_output} /{' '}
                                        {ls.summary.total_target_output} pcs ·{' '}
                                        {ls.summary.working_days_count} hr
                                    </p>
                                    <p className="text-[11px] font-mono text-slate-500">
                                        TGT {ls.summary.target_achievement_score ?? '-'} | PRD{' '}
                                        {ls.summary.manpower_productivity_score ?? '-'} | CST{' '}
                                        {ls.summary.target_consistency_score ?? '-'}
                                    </p>
                                </div>
                            ))}
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-4 py-2.5">Tanggal</th>
                                        <th className="px-4 py-2.5">Line</th>
                                        <th className="px-4 py-2.5">Target / Aktual</th>
                                        <th className="px-4 py-2.5">MP Std / Hadir</th>
                                        <th className="px-4 py-2.5">Style</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {lineLogs.map((l) => (
                                        <tr key={l.id}>
                                            <td className="px-4 py-2.5 font-mono">{l.record_date}</td>
                                            <td className="px-4 py-2.5 font-semibold">{l.department_name}</td>
                                            <td className="px-4 py-2.5 font-mono">
                                                {l.actual_output} / {l.target_output}
                                            </td>
                                            <td className="px-4 py-2.5 font-mono">
                                                {l.actual_manpower} / {l.standard_manpower}
                                            </td>
                                            <td className="px-4 py-2.5 font-mono">{l.style_code ?? '-'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {activeTab === 'scores' && (
                    <OpScoreBoard
                        baseUrl="/production"
                        month={month}
                        monthLabel={monthLabel}
                        activeTab={activeTab}
                        search={filters.search}
                        departmentId={filters.departmentId}
                        departments={departments}
                        board={board}
                    />
                )}

                {activeTab === 'outputs' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Karyawan</th>
                                    <th className="px-4 py-2.5">Order / Operasi</th>
                                    <th className="px-4 py-2.5">Output / Rework</th>
                                    <th className="px-4 py-2.5">Earned SMV</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {outputs.map((o) => (
                                    <tr key={o.id}>
                                        <td className="px-4 py-2.5 font-mono">{o.record_date}</td>
                                        <td className="px-4 py-2.5">
                                            {o.employee_name} ({o.employee_code})
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {o.order_number} · {o.operation_code}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {o.actual_output} ({o.rework_qty} rwk)
                                        </td>
                                        <td className="px-4 py-2.5 font-mono font-bold">
                                            {o.earned_standard_minutes}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {activeTab === 'orders' && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 text-xs">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-2">
                            <h3 className="font-bold text-slate-900">Production Orders</h3>
                            {orders.map((ord) => (
                                <div key={ord.id} className="border border-slate-200 rounded-lg p-3">
                                    <p className="font-mono font-bold text-indigo-700">
                                        {ord.order_number} · {ord.style_code}
                                    </p>
                                    <p>
                                        {ord.buyer_name} — {ord.style_name}
                                    </p>
                                    <p className="text-[11px] text-slate-500">
                                        Progress: {ord.completed_qty} / {ord.order_qty} pcs · Faktor{' '}
                                        {ord.difficulty_factor} · {ord.status}
                                    </p>
                                </div>
                            ))}
                        </div>
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-2">
                            <h3 className="font-bold text-slate-900">Master Operasi &amp; SMV</h3>
                            {operations.map((op) => (
                                <div key={op.id} className="border border-slate-200 rounded-lg p-3">
                                    <p className="font-mono font-bold text-slate-900">
                                        {op.operation_code} · SMV {op.standard_smv}
                                    </p>
                                    <p>
                                        {op.operation_name} ({op.department_name})
                                    </p>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {activeTab === 'downtime' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Kategori</th>
                                    <th className="px-4 py-2.5">Durasi</th>
                                    <th className="px-4 py-2.5">Atribusi Operator?</th>
                                    <th className="px-4 py-2.5">Alasan</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {downtimes.map((d) => (
                                    <tr key={d.id}>
                                        <td className="px-4 py-2.5 font-mono">{d.record_date}</td>
                                        <td className="px-4 py-2.5 font-mono">{d.category}</td>
                                        <td className="px-4 py-2.5 font-mono">{d.downtime_minutes} mnt</td>
                                        <td className="px-4 py-2.5">
                                            {d.attributable_to_operator ? 'Ya' : 'Non-Operator'}
                                        </td>
                                        <td className="px-4 py-2.5">{d.reason}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </main>

            {/* Line Output Modal */}
            {lineModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitLineOutput}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Output Line (Non-SMV)</h3>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Line / Departemen</label>
                                <select
                                    value={lineForm.department_id}
                                    onChange={(e) =>
                                        setLineForm({ ...lineForm, department_id: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tanggal</label>
                                <input
                                    type="date"
                                    required
                                    value={lineForm.record_date}
                                    onChange={(e) =>
                                        setLineForm({ ...lineForm, record_date: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Target Line (Pcs)</label>
                                <input
                                    type="number"
                                    required
                                    min={1}
                                    value={lineForm.target_output}
                                    onChange={(e) =>
                                        setLineForm({ ...lineForm, target_output: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Output Aktual Line (Pcs)</label>
                                <input
                                    type="number"
                                    required
                                    min={0}
                                    value={lineForm.actual_output}
                                    onChange={(e) =>
                                        setLineForm({ ...lineForm, actual_output: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Manpower Standar</label>
                                <input
                                    type="number"
                                    required
                                    min={1}
                                    value={lineForm.standard_manpower}
                                    onChange={(e) =>
                                        setLineForm({ ...lineForm, standard_manpower: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Manpower Hadir Aktual</label>
                                <input
                                    type="number"
                                    required
                                    min={1}
                                    value={lineForm.actual_manpower}
                                    onChange={(e) =>
                                        setLineForm({ ...lineForm, actual_manpower: e.target.value })
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                                />
                            </div>
                        </div>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setLineModal(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Output Line
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* SMV Output Modal */}
            {smvModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitSmvOutput}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Output Produksi SMV</h3>
                        <div>
                            <label className="block font-medium mb-1">Karyawan</label>
                            <EmployeePicker
                                value={empId}
                                selectedLabel={empLabel}
                                onChange={(id, lbl) => {
                                    setEmpId(id);
                                    setEmpLabel(lbl);
                                }}
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <select
                                value={smvForm.production_order_id}
                                onChange={(e) =>
                                    setSmvForm({ ...smvForm, production_order_id: e.target.value })
                                }
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            >
                                {orders.map((o) => (
                                    <option key={o.id} value={o.id}>
                                        {o.order_number} ({o.style_code})
                                    </option>
                                ))}
                            </select>
                            <select
                                value={smvForm.operation_id}
                                onChange={(e) => setSmvForm({ ...smvForm, operation_id: e.target.value })}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            >
                                {operations.map((op) => (
                                    <option key={op.id} value={op.id}>
                                        {op.operation_code} ({op.standard_smv}m)
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <input
                                type="date"
                                required
                                value={smvForm.record_date}
                                onChange={(e) => setSmvForm({ ...smvForm, record_date: e.target.value })}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            />
                            <input
                                type="number"
                                required
                                min={0}
                                value={smvForm.actual_output}
                                onChange={(e) => setSmvForm({ ...smvForm, actual_output: e.target.value })}
                                placeholder="Output Pcs"
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                            <input
                                type="number"
                                min={0}
                                value={smvForm.rework_qty}
                                onChange={(e) => setSmvForm({ ...smvForm, rework_qty: e.target.value })}
                                placeholder="Rework"
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setSmvModal(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Output
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Production Order Modal */}
            {orderModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitOrder}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Buat Production Order</h3>
                        <div className="grid grid-cols-2 gap-3">
                            <input
                                type="text"
                                required
                                placeholder="No. PO / Order"
                                value={ordForm.order_number}
                                onChange={(e) => setOrdForm({ ...ordForm, order_number: e.target.value })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                            <input
                                type="text"
                                required
                                placeholder="Nama Buyer"
                                value={ordForm.buyer_name}
                                onChange={(e) => setOrdForm({ ...ordForm, buyer_name: e.target.value })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <input
                                type="text"
                                required
                                placeholder="Kode Style"
                                value={ordForm.style_code}
                                onChange={(e) => setOrdForm({ ...ordForm, style_code: e.target.value })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                            <input
                                type="text"
                                required
                                placeholder="Nama Style"
                                value={ordForm.style_name}
                                onChange={(e) => setOrdForm({ ...ordForm, style_name: e.target.value })}
                                className="col-span-2 rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <input
                                type="number"
                                required
                                min={1}
                                placeholder="Qty"
                                value={ordForm.order_qty}
                                onChange={(e) => setOrdForm({ ...ordForm, order_qty: e.target.value })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                            <input
                                type="date"
                                required
                                value={ordForm.start_date}
                                onChange={(e) => setOrdForm({ ...ordForm, start_date: e.target.value })}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            />
                            <input
                                type="date"
                                required
                                value={ordForm.due_date}
                                onChange={(e) => setOrdForm({ ...ordForm, due_date: e.target.value })}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            />
                        </div>
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setOrderModal(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Order
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Downtime Modal */}
            {dwnModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitDowntime}
                        className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Downtime Operasional</h3>
                        <EmployeePicker
                            value={dwnEmpId}
                            selectedLabel={dwnEmpLabel}
                            onChange={(id, lbl) => {
                                setDwnEmpId(id);
                                setDwnEmpLabel(lbl);
                            }}
                        />
                        <div className="grid grid-cols-2 gap-3">
                            <input
                                type="date"
                                required
                                value={dwnForm.record_date}
                                onChange={(e) => setDwnForm({ ...dwnForm, record_date: e.target.value })}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            />
                            <input
                                type="number"
                                required
                                min={1}
                                max={1440}
                                value={dwnForm.downtime_minutes}
                                onChange={(e) =>
                                    setDwnForm({ ...dwnForm, downtime_minutes: e.target.value })
                                }
                                placeholder="Menit"
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <select
                            value={dwnForm.category}
                            onChange={(e) => setDwnForm({ ...dwnForm, category: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                        >
                            <option value="machine_breakdown">Kerusakan Mesin (Non-Operator)</option>
                            <option value="material_wait">Menunggu Material (Non-Operator)</option>
                            <option value="style_changeover">Ganti Style (Non-Operator)</option>
                            <option value="operator_caused">Idle Operator</option>
                        </select>
                        <textarea
                            rows={2}
                            required
                            minLength={3}
                            placeholder="Penyebab downtime..."
                            value={dwnForm.reason}
                            onChange={(e) => setDwnForm({ ...dwnForm, reason: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setDwnModal(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Downtime
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
}
