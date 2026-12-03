import { Head, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import EmployeePicker from '../../components/EmployeePicker';
import OpScoreBoard, {
    type OpScoreBoardData,
    type OrgDeptOption,
    type OrgSectionOption,
    statusBadgeClass,
} from '../../components/OpScoreBoard';

interface PageProps {
    canManage: boolean;
    canInvestigate: boolean;
    smvEnabled: boolean;
    month: string;
    monthLabel: string;
    activeTab: 'lines' | 'scores' | 'inspections' | 'defects' | 'reference';
    filters: { search: string; departmentId: number | null; sectionId: number | null };
    board: OpScoreBoardData;
    lineSummaries: Array<{
        department_id: number;
        department_code: string;
        department_name: string;
        summary: {
            has_data: boolean;
            inspections_count: number;
            inspected_days_count: number;
            total_inspected_qty: number;
            actual_defect_qty: number;
            actual_rework_qty: number;
            defect_rate_pct: string | null;
            fpy_pct: string | null;
            rework_rate_pct: string | null;
            total_score: string | null;
        };
    }>;
    lineLogs: Array<{
        id: number;
        inspection_date: string;
        department_name: string;
        stage: string;
        inspection_qty: number;
        defect_qty: number;
        rework_qty: number;
    }>;
    inspections: Array<{
        id: number;
        inspection_date: string;
        employee_code: string;
        employee_name: string;
        order_number: string;
        operation_code: string;
        inspection_qty: number;
        passed_first_pass_qty: number;
        defect_qty: number;
    }>;
    defects: Array<{
        id: number;
        inspection_date: string;
        employee_code: string;
        employee_name: string;
        category_name: string;
        root_cause_name: string;
        cause_group: string;
        defect_qty: number;
        investigation_status: string;
    }>;
    defectCategories: Array<{ id: number; code: string; name: string; severity: string }>;
    rootCauses: Array<{ id: number; code: string; name: string; cause_group: string }>;
    orders: Array<{ id: number; order_number: string; style_code: string }>;
    operations: Array<{ id: number; operation_code: string; operation_name: string }>;
    departments: OrgDeptOption[];
    sections: OrgSectionOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = new Date().toISOString().slice(0, 10);

export default function QcPage({
    canManage,
    canInvestigate,
    smvEnabled,
    month,
    monthLabel,
    activeTab,
    filters,
    board,
    lineSummaries,
    lineLogs,
    inspections,
    defects,
    defectCategories,
    rootCauses,
    orders,
    operations,
    departments,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;

    const [lineModal, setLineModal] = useState(false);
    const [lineForm, setLineForm] = useState({
        department_id: departments[0] ? String(departments[0].id) : '',
        inspection_date: TODAY,
        stage: 'endline',
        style_code: '',
        inspection_qty: '200',
        defect_qty: '0',
        rework_qty: '0',
        defect_category_id: '',
        notes: '',
    });

    const [smvModal, setSmvModal] = useState(false);
    const [empId, setEmpId] = useState<number | null>(null);
    const [empLabel, setEmpLabel] = useState<string | null>(null);
    const [smvForm, setSmvForm] = useState({
        production_order_id: orders[0] ? String(orders[0].id) : '',
        operation_id: operations[0] ? String(operations[0].id) : '',
        inspection_date: TODAY,
        inspection_qty: '100',
        defect_qty: '0',
        rework_qty: '0',
        defect_category_id: '',
        root_cause_id: '',
        notes: '',
    });

    const [invTarget, setInvTarget] = useState<{ id: number; employee_name: string } | null>(null);
    const [invForm, setInvForm] = useState({
        root_cause_id: rootCauses[0] ? String(rootCauses[0].id) : '',
        investigation_status: 'reattributed',
        investigation_notes: '',
    });

    function switchTab(tab: string) {
        router.get('/qc', { month, tab }, { preserveScroll: true });
    }

    function submitLineQc(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/qc/line-inspections',
            {
                ...lineForm,
                department_id: Number(lineForm.department_id),
                inspection_qty: Number(lineForm.inspection_qty),
                defect_qty: Number(lineForm.defect_qty),
                rework_qty: Number(lineForm.rework_qty),
                defect_category_id: lineForm.defect_category_id
                    ? Number(lineForm.defect_category_id)
                    : null,
            },
            { onSuccess: () => setLineModal(false) },
        );
    }

    function submitSmvQc(e: FormEvent) {
        e.preventDefault();
        if (!empId) return;
        router.post(
            '/qc/inspections',
            {
                ...smvForm,
                employee_id: empId,
                production_order_id: Number(smvForm.production_order_id),
                operation_id: Number(smvForm.operation_id),
                inspection_qty: Number(smvForm.inspection_qty),
                defect_qty: Number(smvForm.defect_qty),
                rework_qty: Number(smvForm.rework_qty),
                defect_category_id: smvForm.defect_category_id
                    ? Number(smvForm.defect_category_id)
                    : null,
                root_cause_id: smvForm.root_cause_id ? Number(smvForm.root_cause_id) : null,
            },
            { onSuccess: () => setSmvModal(false) },
        );
    }

    function submitInvestigation(e: FormEvent) {
        e.preventDefault();
        if (!invTarget) return;
        router.post(
            `/qc/defects/${invTarget.id}/investigate`,
            {
                root_cause_id: Number(invForm.root_cause_id),
                investigation_status: invForm.investigation_status,
                investigation_notes: invForm.investigation_notes,
            },
            { onSuccess: () => setInvTarget(null) },
        );
    }

    const tabs = smvEnabled
        ? [
              { key: 'scores', label: 'Skor Kualitas (SMV)' },
              { key: 'inspections', label: 'Log Inspeksi QC' },
              { key: 'defects', label: 'Defect & Investigasi RCA' },
              { key: 'reference', label: 'Referensi Kategori & RCA' },
          ]
        : [
              { key: 'lines', label: 'Inspeksi QC Line (Non-SMV)' },
              { key: 'scores', label: 'Skor Kualitas Karyawan' },
              { key: 'inspections', label: 'Log Inspeksi Individu' },
              { key: 'reference', label: 'Referensi Kategori & RCA' },
          ];

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Penilaian Quality Control (QC) — EPMS" />
            <AppHeader active="qc" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Quality Control (QC)</h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Diinput murni oleh Inspektor QC tanpa self-detection. Dihitung dari Defect Aktual,
                            First Pass Yield (FPY), dan Rework.
                        </p>
                    </div>
                    {canManage && (
                        <div>
                            {!smvEnabled ? (
                                <button
                                    type="button"
                                    onClick={() => setLineModal(true)}
                                    className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white cursor-pointer"
                                >
                                    + Inspeksi QC Line
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setSmvModal(true)}
                                    className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white cursor-pointer"
                                >
                                    + Inspeksi QC Individu
                                </button>
                            )}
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
                                    className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-1.5"
                                >
                                    <div className="flex items-center justify-between">
                                        <span className="font-bold">{ls.department_name}</span>
                                        <span className="font-mono text-indigo-700 font-bold text-sm">
                                            {ls.summary.total_score ?? '—'}
                                        </span>
                                    </div>
                                    <p className="text-[11px] text-slate-600">
                                        Diperiksa: {ls.summary.total_inspected_qty} · Defect:{' '}
                                        {ls.summary.actual_defect_qty} ({ls.summary.defect_rate_pct ?? '0'}%) ·
                                        FPY: {ls.summary.fpy_pct ?? '0'}%
                                    </p>
                                </div>
                            ))}
                        </div>
                        <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-4 py-2.5">Tanggal</th>
                                        <th className="px-4 py-2.5">Line / Stage</th>
                                        <th className="px-4 py-2.5">Diperiksa</th>
                                        <th className="px-4 py-2.5">Defect / Rework</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {lineLogs.map((l) => (
                                        <tr key={l.id}>
                                            <td className="px-4 py-2.5 font-mono">{l.inspection_date}</td>
                                            <td className="px-4 py-2.5">
                                                {l.department_name} ({l.stage})
                                            </td>
                                            <td className="px-4 py-2.5 font-mono">{l.inspection_qty}</td>
                                            <td className="px-4 py-2.5 font-mono">
                                                {l.defect_qty} def / {l.rework_qty} rwk
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {activeTab === 'scores' && (
                    <OpScoreBoard
                        baseUrl="/qc"
                        month={month}
                        monthLabel={monthLabel}
                        activeTab={activeTab}
                        search={filters.search}
                        departmentId={filters.departmentId}
                        departments={departments}
                        board={board}
                    />
                )}

                {activeTab === 'inspections' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Karyawan</th>
                                    <th className="px-4 py-2.5">Order / Operasi</th>
                                    <th className="px-4 py-2.5">Qty / FPY / Defect</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {inspections.map((i) => (
                                    <tr key={i.id}>
                                        <td className="px-4 py-2.5 font-mono">{i.inspection_date}</td>
                                        <td className="px-4 py-2.5">
                                            {i.employee_name} ({i.employee_code})
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {i.order_number} · {i.operation_code}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">
                                            {i.inspection_qty} / {i.passed_first_pass_qty} FPY / {i.defect_qty}{' '}
                                            def
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {activeTab === 'defects' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Karyawan</th>
                                    <th className="px-4 py-2.5">Kategori / Root Cause</th>
                                    <th className="px-4 py-2.5">Qty</th>
                                    <th className="px-4 py-2.5">Status</th>
                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {defects.map((d) => (
                                    <tr key={d.id}>
                                        <td className="px-4 py-2.5 font-mono">{d.inspection_date}</td>
                                        <td className="px-4 py-2.5">
                                            {d.employee_name} ({d.employee_code})
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {d.category_name} ·{' '}
                                            <span className="text-slate-500">{d.root_cause_name}</span>
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">{d.defect_qty}</td>
                                        <td className="px-4 py-2.5">
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${statusBadgeClass(
                                                    d.investigation_status,
                                                )}`}
                                            >
                                                {d.investigation_status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2.5 text-right">
                                            {canInvestigate && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setInvTarget({
                                                            id: d.id,
                                                            employee_name: d.employee_name,
                                                        })
                                                    }
                                                    className="rounded border border-slate-300 px-2.5 py-0.5 text-[11px] cursor-pointer"
                                                >
                                                    Investigasi
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {activeTab === 'reference' && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 text-xs">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-2">
                            <h3 className="font-bold">Kategori Defect Aktif</h3>
                            {defectCategories.map((c) => (
                                <p key={c.id}>
                                    <span className="font-mono font-bold">{c.code}</span> · {c.name} ({c.severity})
                                </p>
                            ))}
                        </div>
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-2">
                            <h3 className="font-bold">Master Root Cause Analisis</h3>
                            {rootCauses.map((rc) => (
                                <p key={rc.id}>
                                    <span className="font-mono font-bold">{rc.code}</span> · {rc.name} (
                                    {rc.cause_group})
                                </p>
                            ))}
                        </div>
                    </div>
                )}
            </main>

            {/* Line QC Modal */}
            {lineModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitLineQc}
                        className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Inspeksi QC Line</h3>
                        <select
                            value={lineForm.department_id}
                            onChange={(e) => setLineForm({ ...lineForm, department_id: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                        >
                            {departments.map((d) => (
                                <option key={d.id} value={d.id}>
                                    {d.name}
                                </option>
                            ))}
                        </select>
                        <div className="grid grid-cols-2 gap-3">
                            <input
                                type="date"
                                required
                                value={lineForm.inspection_date}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, inspection_date: e.target.value })
                                }
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            />
                            <select
                                value={lineForm.stage}
                                onChange={(e) => setLineForm({ ...lineForm, stage: e.target.value })}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            >
                                <option value="inline">Inline</option>
                                <option value="endline">Endline</option>
                                <option value="final_aql">Final AQL</option>
                            </select>
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <input
                                type="number"
                                required
                                min={1}
                                value={lineForm.inspection_qty}
                                onChange={(e) =>
                                    setLineForm({ ...lineForm, inspection_qty: e.target.value })
                                }
                                placeholder="Diperiksa"
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                            <input
                                type="number"
                                min={0}
                                value={lineForm.defect_qty}
                                onChange={(e) => setLineForm({ ...lineForm, defect_qty: e.target.value })}
                                placeholder="Defect"
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                            <input
                                type="number"
                                min={0}
                                value={lineForm.rework_qty}
                                onChange={(e) => setLineForm({ ...lineForm, rework_qty: e.target.value })}
                                placeholder="Rework"
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div className="flex justify-end gap-2">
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
                                Simpan Inspeksi Line
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* SMV QC Modal */}
            {smvModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitSmvQc}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Inspeksi QC Individu</h3>
                        <EmployeePicker
                            value={empId}
                            selectedLabel={empLabel}
                            onChange={(id, lbl) => {
                                setEmpId(id);
                                setEmpLabel(lbl);
                            }}
                        />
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
                                        {o.order_number}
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
                                        {op.operation_code}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid grid-cols-4 gap-2">
                            <input
                                type="date"
                                required
                                value={smvForm.inspection_date}
                                onChange={(e) => setSmvForm({ ...smvForm, inspection_date: e.target.value })}
                                className="rounded-lg border border-slate-300 px-2 py-1.5"
                            />
                            <input
                                type="number"
                                required
                                min={1}
                                value={smvForm.inspection_qty}
                                onChange={(e) => setSmvForm({ ...smvForm, inspection_qty: e.target.value })}
                                placeholder="Qty"
                                className="rounded-lg border border-slate-300 px-2 py-1.5 font-mono"
                            />
                            <input
                                type="number"
                                min={0}
                                value={smvForm.defect_qty}
                                onChange={(e) => setSmvForm({ ...smvForm, defect_qty: e.target.value })}
                                placeholder="Def"
                                className="rounded-lg border border-slate-300 px-2 py-1.5 font-mono"
                            />
                            <input
                                type="number"
                                min={0}
                                value={smvForm.rework_qty}
                                onChange={(e) => setSmvForm({ ...smvForm, rework_qty: e.target.value })}
                                placeholder="Rwk"
                                className="rounded-lg border border-slate-300 px-2 py-1.5 font-mono"
                            />
                        </div>
                        <div className="flex justify-end gap-2">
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
                                Simpan Inspeksi
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Investigate Modal */}
            {invTarget && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitInvestigation}
                        className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">
                            Investigasi RCA Defect #{invTarget.id} ({invTarget.employee_name})
                        </h3>
                        <select
                            value={invForm.root_cause_id}
                            onChange={(e) => setInvForm({ ...invForm, root_cause_id: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        >
                            {rootCauses.map((rc) => (
                                <option key={rc.id} value={rc.id}>
                                    {rc.name} ({rc.cause_group})
                                </option>
                            ))}
                        </select>
                        <select
                            value={invForm.investigation_status}
                            onChange={(e) =>
                                setInvForm({ ...invForm, investigation_status: e.target.value })
                            }
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        >
                            <option value="reattributed">Re-attributed (Dialihkan Root Cause)</option>
                            <option value="verified">Verified</option>
                            <option value="dismissed">Dismissed (Kesalahan Input / Dikecualikan)</option>
                        </select>
                        <textarea
                            rows={2}
                            required
                            minLength={5}
                            value={invForm.investigation_notes}
                            onChange={(e) =>
                                setInvForm({ ...invForm, investigation_notes: e.target.value })
                            }
                            placeholder="Catatan investigasi RCA..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setInvTarget(null)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Investigasi
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
}
