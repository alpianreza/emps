import { Head, router, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import EmployeePicker from '../../components/EmployeePicker';
import Modal from '../../components/Modal';
import OpScoreBoard, {
    type OpScoreBoardData,
    type OrgDeptOption,
    type OrgLocationOption,
    type OrgSectionOption,
    statusBadgeClass,
} from '../../components/OpScoreBoard';

interface ChecklistMeta {
    key: string;
    label: string;
}

interface SafetyInspectionRow {
    id: number;
    inspection_date: string;
    attribution_scope: string;
    employee_code: string | null;
    employee_name: string | null;
    department_name: string;
    location_name: string;
    ppe_compliant: boolean;
    safety_sop_compliant: boolean;
    compliance_score: string;
    status: string;
    findings: string | null;
    has_evidence: boolean;
}

interface SafetyViolationRow {
    id: number;
    violation_date: string;
    employee_code: string;
    employee_name: string;
    violation_type: string;
    severity: string;
    penalty_points: string;
    description: string;
    status: string;
    verification_notes: string | null;
    has_evidence: boolean;
}

interface PageProps {
    canManage: boolean;
    month: string;
    monthLabel: string;
    activeTab: 'scores' | 'inspections' | 'violations';
    filters: {
        search: string;
        departmentId: number | null;
        sectionId: number | null;
        scope: string | null;
        status: string | null;
    };
    board: OpScoreBoardData;
    inspections: SafetyInspectionRow[];
    violations: SafetyViolationRow[];
    checklistItems: ChecklistMeta[];
    departments: OrgDeptOption[];
    sections: OrgSectionOption[];
    locations: OrgLocationOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = new Date().toISOString().slice(0, 10);

export default function HsePage({
    canManage,
    month,
    monthLabel,
    activeTab,
    filters,
    board,
    inspections,
    violations,
    checklistItems,
    departments,
    locations,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);

    // Modal 1: HSE Inspection (6-Item + Hazard Report + Corrective Action) — Full Blade Parity
    const [inspModal, setInspModal] = useState(false);
    const [inspDate, setInspDate] = useState(TODAY);
    const [inspScope, setInspScope] = useState<'individual' | 'area_only'>('individual');
    const [inspEmpId, setInspEmpId] = useState<number | null>(null);
    const [inspEmpLabel, setInspEmpLabel] = useState<string | null>(null);
    const [inspDeptId, setInspDeptId] = useState(departments[0] ? String(departments[0].id) : '');
    const [inspLocId, setInspLocId] = useState(locations[0] ? String(locations[0].id) : '');
    const [inspHazardCount, setInspHazardCount] = useState('0');
    const [checklist, setChecklist] = useState<Record<string, boolean>>(() =>
        Object.fromEntries(checklistItems.map((i) => [i.key, true])),
    );
    const [inspFindings, setInspFindings] = useState('');
    const [inspCorrectiveAction, setInspCorrectiveAction] = useState('');
    const [inspEvidence, setInspEvidence] = useState<File | null>(null);

    const checklistScorePreview = useMemo(() => {
        const total = checklistItems.length;
        if (total === 0) return { passed: 0, total: 0, pct: '0.00' };
        const passed = checklistItems.filter((i) => checklist[i.key]).length;
        return { passed, total, pct: ((passed / total) * 100).toFixed(2) };
    }, [checklistItems, checklist]);

    // Modal 2: Safety Violation — Full Blade Parity
    const [vioModal, setVioModal] = useState(false);
    const [vioEmpId, setVioEmpId] = useState<number | null>(null);
    const [vioEmpLabel, setVioEmpLabel] = useState<string | null>(null);
    const [vioDate, setVioDate] = useState(TODAY);
    const [vioType, setVioType] = useState('ppe');
    const [vioSeverity, setVioSeverity] = useState('minor');
    const [vioPenalty, setVioPenalty] = useState('');
    const [vioDesc, setVioDesc] = useState('');
    const [vioCorrectiveAction, setVioCorrectiveAction] = useState('');
    const [vioAutoVerify, setVioAutoVerify] = useState(true);
    const [vioEvidence, setVioEvidence] = useState<File | null>(null);

    // Modal 3: Review Violation
    const [reviewVio, setReviewVio] = useState<SafetyViolationRow | null>(null);
    const [revStatus, setRevStatus] = useState('verified');
    const [revNotes, setRevNotes] = useState('');

    function switchTab(tab: string) {
        router.get('/hse', { month, tab }, { preserveState: true, preserveScroll: true });
    }

    function submitInspection(e: FormEvent) {
        e.preventDefault();
        const fd = new FormData();
        fd.append('inspection_date', inspDate);
        fd.append('attribution_scope', inspScope);
        if (inspScope === 'individual' && inspEmpId) {
            fd.append('employee_id', String(inspEmpId));
        } else {
            if (inspDeptId) fd.append('department_id', inspDeptId);
            if (inspLocId) fd.append('work_location_id', inspLocId);
        }
        fd.append('hazard_reported_count', String(Math.max(0, Number(inspHazardCount || 0))));
        fd.append('checklist_json', JSON.stringify(checklist));
        if (inspFindings.trim()) fd.append('findings', inspFindings);
        if (inspCorrectiveAction.trim()) fd.append('corrective_action', inspCorrectiveAction);
        if (inspEvidence) fd.append('evidence_file', inspEvidence);

        router.post('/hse/inspections', fd, {
            forceFormData: true,
            onSuccess: () => {
                setInspModal(false);
                setInspFindings('');
                setInspCorrectiveAction('');
                setInspHazardCount('0');
                setInspEvidence(null);
            },
        });
    }

    function submitViolation(e: FormEvent) {
        e.preventDefault();
        if (!vioEmpId) return;
        const fd = new FormData();
        fd.append('employee_id', String(vioEmpId));
        fd.append('violation_date', vioDate);
        fd.append('violation_type', vioType);
        fd.append('severity', vioSeverity);
        if (vioPenalty.trim()) fd.append('penalty_points', vioPenalty);
        fd.append('description', vioDesc);
        if (vioCorrectiveAction.trim()) fd.append('corrective_action', vioCorrectiveAction);
        fd.append('auto_verify', vioAutoVerify ? '1' : '0');
        if (vioEvidence) fd.append('evidence_file', vioEvidence);

        router.post('/hse/violations', fd, {
            forceFormData: true,
            onSuccess: () => {
                setVioModal(false);
                setVioDesc('');
                setVioCorrectiveAction('');
                setVioEvidence(null);
            },
        });
    }

    function submitReview(e: FormEvent) {
        e.preventDefault();
        if (!reviewVio) return;
        router.post(
            `/hse/violations/${reviewVio.id}/review`,
            { status: revStatus, notes: revNotes },
            { onSuccess: () => setReviewVio(null) },
        );
    }

    const otherChecklistItems = checklistItems.filter(
        (i) => i.key !== 'ppe_worn' && i.key !== 'safety_sop',
    );
    const ppeItem = checklistItems.find((i) => i.key === 'ppe_worn');
    const sopItem = checklistItems.find((i) => i.key === 'safety_sop');

    return (
        <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
            <Head title="Penilaian K3 / HSE — EPMS" />
            <AppHeader active="hse" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-semibold tracking-[-0.015em] text-slate-900">
                            Keselamatan &amp; Kesehatan Kerja (HSE)
                        </h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Inspeksi K3 berbasis 6-item checklist eksplisit &amp; catatan pelanggaran
                            terverifikasi. Audit <span className="font-mono">area_only</span> tidak pernah
                            memengaruhi skor individu.
                        </p>
                    </div>
                    {canManage && (
                        <div className="flex flex-wrap gap-2">
                            <button
                                type="button"
                                onClick={() => setInspModal(true)}
                                className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                + Inspeksi K3 (6-Item)
                            </button>
                            <button
                                type="button"
                                onClick={() => setVioModal(true)}
                                className="rounded-lg border border-red-300 bg-red-50 px-3.5 py-2 text-xs font-semibold text-red-700 hover:bg-red-100 cursor-pointer"
                            >
                                + Catat Pelanggaran
                            </button>
                        </div>
                    )}
                </div>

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
                    {[
                        { key: 'scores', label: 'Skor K3 Karyawan' },
                        { key: 'inspections', label: 'Log Inspeksi K3' },
                        { key: 'violations', label: 'Pelanggaran K3' },
                    ].map((t) => (
                        <button
                            key={t.key}
                            type="button"
                            onClick={() => switchTab(t.key)}
                            className={`rounded-lg px-3 py-1.5 text-xs font-medium cursor-pointer ${
                                activeTab === t.key
                                    ? 'bg-[#1E4D8C] text-white'
                                    : 'text-slate-600 hover:bg-slate-100'
                            }`}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>

                {activeTab === 'scores' && (
                    <OpScoreBoard
                        baseUrl="/hse"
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
                                    <th className="px-4 py-2.5">Scope</th>
                                    <th className="px-4 py-2.5">Objek / Karyawan</th>
                                    <th className="px-4 py-2.5">Skor Checklist</th>
                                    <th className="px-4 py-2.5">Bukti</th>
                                    {canManage && <th className="px-4 py-2.5 text-right">Aksi</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {inspections.map((r) => (
                                    <tr key={r.id}>
                                        <td className="px-4 py-2.5 font-mono">{r.inspection_date}</td>
                                        <td className="px-4 py-2.5">
                                            <span className="rounded bg-slate-100 px-2 py-0.5 font-mono text-[11px]">
                                                {r.attribution_scope}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {r.employee_name
                                                ? `${r.employee_name} (${r.employee_code})`
                                                : `${r.department_name} · ${r.location_name}`}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono font-bold">
                                            {r.compliance_score}%
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {r.has_evidence ? (
                                                <a
                                                    href={`/hse/inspections/${r.id}/evidence`}
                                                    className="text-[#1E4D8C] hover:underline font-medium"
                                                >
                                                    Unduh
                                                </a>
                                            ) : (
                                                '-'
                                            )}
                                        </td>
                                        {canManage && (
                                            <td className="px-4 py-2.5 text-right">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setDeleteTarget({
                                                            url: `/hse/inspections/${r.id}/delete`,
                                                            title: 'Hapus Inspeksi K3',
                                                            description: `Hapus catatan inspeksi K3 (${r.employee_name ?? r.department_name}) pada ${r.inspection_date}?`,
                                                        })
                                                    }
                                                    className="inline-flex items-center gap-1 rounded border border-red-200 bg-red-50/70 px-2 py-0.5 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                >
                                                    <Trash2 className="h-3 w-3" aria-hidden="true" />
                                                    Hapus
                                                </button>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {activeTab === 'violations' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Karyawan</th>
                                    <th className="px-4 py-2.5">Pelanggaran</th>
                                    <th className="px-4 py-2.5">Penalti</th>
                                    <th className="px-4 py-2.5">Status</th>
                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {violations.map((v) => (
                                    <tr key={v.id}>
                                        <td className="px-4 py-2.5 font-mono">{v.violation_date}</td>
                                        <td className="px-4 py-2.5">
                                            {v.employee_name} ({v.employee_code})
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <span className="font-mono text-[11px]">{v.severity}</span> ·{' '}
                                            {v.description}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono text-red-700">
                                            -{v.penalty_points}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${statusBadgeClass(
                                                    v.status,
                                                )}`}
                                            >
                                                {v.status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                                            {v.has_evidence && (
                                                <a
                                                    href={`/hse/violations/${v.id}/evidence`}
                                                    className="text-[#1E4D8C] hover:underline"
                                                >
                                                    Bukti
                                                </a>
                                            )}
                                            {canManage && v.status === 'reported' && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setReviewVio(v);
                                                        setRevNotes('');
                                                    }}
                                                    className="rounded border border-slate-300 px-2 py-0.5 text-[11px] hover:bg-slate-50 cursor-pointer"
                                                >
                                                    Verifikasi
                                                </button>
                                            )}
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setDeleteTarget({
                                                            url: `/hse/violations/${v.id}/delete`,
                                                            title: 'Hapus Pelanggaran K3',
                                                            description: `Hapus catatan pelanggaran K3 milik ${v.employee_name} pada ${v.violation_date}?`,
                                                        })
                                                    }
                                                    className="inline-flex items-center gap-1 rounded border border-red-200 bg-red-50/70 px-2 py-0.5 text-[11px] font-medium text-red-700 hover:bg-red-100 cursor-pointer"
                                                >
                                                    <Trash2 className="h-3 w-3" aria-hidden="true" />
                                                    Hapus
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </main>

            {/* MODAL 1: HSE Inspection — Full Blade Parity */}
            <Modal
                open={inspModal}
                onClose={() => setInspModal(false)}
                size="lg"
                title="Catat Inspeksi K3 (Checklist 6-Item Wajib)"
                subtitle="Verifikasi kepatuhan APD, Safety SOP, dan 6 item keselamatan kerja secara eksplisit."
            >
                <form onSubmit={submitInspection} className="space-y-4">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Cakupan Atribusi *</label>
                            <select
                                value={inspScope}
                                onChange={(e) =>
                                    setInspScope(e.target.value as 'individual' | 'area_only')
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="individual">
                                    Individu (Masuk Skor K3 Karyawan)
                                </option>
                                <option value="area_only">
                                    Area Only (Audit Area — Tidak Masuk Skor Individu)
                                </option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tanggal Inspeksi *</label>
                            <input
                                type="date"
                                required
                                value={inspDate}
                                onChange={(e) => setInspDate(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    {inspScope === 'area_only' && (
                        <div className="rounded-lg border border-[#C7DCF5] bg-[#EEF4FC]/70 px-3.5 py-2.5 text-xs text-slate-700">
                            <strong>Prinsip Keadilan Area-Only:</strong> Inspeksi area/departemen
                            dicatat sebagai laporan keselamatan fasilitas dan tidak pernah
                            memotong atau memengaruhi skor individu karyawan.
                        </div>
                    )}

                    {inspScope === 'individual' ? (
                        <div>
                            <label className="block font-medium mb-1">Karyawan *</label>
                            <EmployeePicker
                                value={inspEmpId}
                                selectedLabel={inspEmpLabel}
                                onChange={(id, lbl) => {
                                    setInspEmpId(id);
                                    setInspEmpLabel(lbl);
                                }}
                            />
                        </div>
                    ) : (
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div>
                                <label className="block font-medium mb-1">Lokasi Kerja *</label>
                                <select
                                    value={inspLocId}
                                    onChange={(e) => setInspLocId(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {locations.map((l) => (
                                        <option key={l.id} value={l.id}>
                                            {l.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Departemen *</label>
                                <select
                                    value={inspDeptId}
                                    onChange={(e) => setInspDeptId(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                                >
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                    )}

                    {/* Primary Compliance Highlights (APD & Safety SOP) + Remaining 4 Checklist Items */}
                    <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 space-y-3">
                        <div className="flex items-center justify-between">
                            <p className="text-xs font-semibold text-slate-900">
                                Checklist 6-Item Keselamatan Kerja (Wajib Diisi Eksplisit)
                            </p>
                            <span className="rounded-md bg-white border border-slate-200 px-2 py-0.5 text-[11px] font-mono font-semibold text-[#1E4D8C]">
                                {checklistScorePreview.passed}/{checklistScorePreview.total} (
                                {checklistScorePreview.pct}%)
                            </span>
                        </div>

                        {(ppeItem || sopItem) && (
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                {ppeItem && (
                                    <label className="flex items-start gap-2 rounded-lg border border-[#C7DCF5] bg-white p-2.5 text-xs cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={checklist[ppeItem.key] ?? false}
                                            onChange={(e) =>
                                                setChecklist({
                                                    ...checklist,
                                                    [ppeItem.key]: e.target.checked,
                                                })
                                            }
                                            className="mt-0.5 rounded border-slate-300"
                                        />
                                        <span>
                                            <strong className="block text-slate-900">
                                                Patuh APD / PPE Lengkap
                                            </strong>
                                            <span className="text-[11px] text-slate-500">
                                                {ppeItem.label}
                                            </span>
                                        </span>
                                    </label>
                                )}
                                {sopItem && (
                                    <label className="flex items-start gap-2 rounded-lg border border-[#C7DCF5] bg-white p-2.5 text-xs cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={checklist[sopItem.key] ?? false}
                                            onChange={(e) =>
                                                setChecklist({
                                                    ...checklist,
                                                    [sopItem.key]: e.target.checked,
                                                })
                                            }
                                            className="mt-0.5 rounded border-slate-300"
                                        />
                                        <span>
                                            <strong className="block text-slate-900">
                                                Patuh Safety SOP Stasiun
                                            </strong>
                                            <span className="text-[11px] text-slate-500">
                                                {sopItem.label}
                                            </span>
                                        </span>
                                    </label>
                                )}
                            </div>
                        )}

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-1">
                            {otherChecklistItems.map((item) => (
                                <label
                                    key={item.key}
                                    className="flex items-start gap-2 rounded-lg border border-slate-200 bg-white px-2.5 py-2 text-xs text-slate-700 cursor-pointer"
                                >
                                    <input
                                        type="checkbox"
                                        checked={checklist[item.key] ?? false}
                                        onChange={(e) =>
                                            setChecklist({
                                                ...checklist,
                                                [item.key]: e.target.checked,
                                            })
                                        }
                                        className="mt-0.5 rounded border-slate-300"
                                    />
                                    <span>{item.label}</span>
                                </label>
                            ))}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">
                                Laporan Bahaya (Log Operasional — Tidak Masuk Skor)
                            </label>
                            <input
                                type="number"
                                min={0}
                                max={100}
                                value={inspHazardCount}
                                onChange={(e) => setInspHazardCount(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Lampiran Foto / Bukti (Opsional)
                            </label>
                            <input
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png"
                                onChange={(e) => setInspEvidence(e.target.files?.[0] ?? null)}
                                className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                            />
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Temuan Inspeksi</label>
                            <textarea
                                rows={2}
                                value={inspFindings}
                                onChange={(e) => setInspFindings(e.target.value)}
                                placeholder="Kosongkan jika kondisi aman / nihil temuan..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Tindakan Perbaikan (Corrective Action)
                            </label>
                            <textarea
                                rows={2}
                                value={inspCorrectiveAction}
                                onChange={(e) => setInspCorrectiveAction(e.target.value)}
                                placeholder="Tindakan perbaikan yang disarankan / dilakukan..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setInspModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Inspeksi K3
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 2: Safety Violation — Full Blade Parity */}
            <Modal
                open={vioModal}
                onClose={() => setVioModal(false)}
                size="md"
                tone="danger"
                title="Catat Pelanggaran K3"
                subtitle="Pelanggaran terverifikasi akan memotong poin keselamatan pada periode berjalan."
            >
                <form onSubmit={submitViolation} className="space-y-3.5">
                    <div>
                        <label className="block font-medium mb-1">Karyawan *</label>
                        <EmployeePicker
                            value={vioEmpId}
                            selectedLabel={vioEmpLabel}
                            onChange={(id, lbl) => {
                                setVioEmpId(id);
                                setVioEmpLabel(lbl);
                            }}
                        />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Tanggal *</label>
                            <input
                                type="date"
                                required
                                value={vioDate}
                                onChange={(e) => setVioDate(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Jenis Pelanggaran *</label>
                            <select
                                value={vioType}
                                onChange={(e) => setVioType(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                <option value="ppe">APD (PPE)</option>
                                <option value="safety_sop">Safety SOP</option>
                                <option value="unsafe_act">Tindakan Tidak Aman</option>
                                <option value="hazard_unreported">Bahaya Tidak Dilaporkan</option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tingkat *</label>
                            <select
                                value={vioSeverity}
                                onChange={(e) => setVioSeverity(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white"
                            >
                                <option value="minor">Ringan / Minor (-10)</option>
                                <option value="major">Sedang / Major (-25)</option>
                                <option value="critical">Kritis / Critical (-50)</option>
                            </select>
                        </div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block font-medium mb-1">Poin Penalti (Opsional)</label>
                            <input
                                type="number"
                                step="0.01"
                                value={vioPenalty}
                                onChange={(e) => setVioPenalty(e.target.value)}
                                placeholder="Default sesuai tingkat"
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <div className="flex items-end pb-1.5">
                            <label className="flex items-center gap-2 text-xs cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={vioAutoVerify}
                                    onChange={(e) => setVioAutoVerify(e.target.checked)}
                                    className="rounded border-slate-300"
                                />
                                <span>Langsung Verifikasi (Masuk Skor)</span>
                            </label>
                        </div>
                    </div>
                    <div>
                        <label className="block font-medium mb-1">
                            Deskripsi Pelanggaran (min 5 karakter) *
                        </label>
                        <textarea
                            rows={2}
                            required
                            minLength={5}
                            value={vioDesc}
                            onChange={(e) => setVioDesc(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium mb-1">
                            Tindakan Perbaikan (Corrective Action)
                        </label>
                        <input
                            type="text"
                            value={vioCorrectiveAction}
                            onChange={(e) => setVioCorrectiveAction(e.target.value)}
                            placeholder="Teguran langsung / coaching APD di lokasi..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>
                    <div>
                        <label className="block font-medium mb-1">Bukti Foto (Opsional)</label>
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            onChange={(e) => setVioEvidence(e.target.files?.[0] ?? null)}
                            className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                        />
                    </div>
                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setVioModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-red-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-red-700 cursor-pointer"
                        >
                            Simpan Pelanggaran
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 3: Review Violation */}
            <Modal
                open={reviewVio !== null}
                onClose={() => setReviewVio(null)}
                size="sm"
                tone="warning"
                title={reviewVio ? `Verifikasi Pelanggaran #${reviewVio.id}` : ''}
                subtitle={
                    reviewVio
                        ? `${reviewVio.employee_name} (${reviewVio.employee_code}) · ${reviewVio.violation_date} · ${reviewVio.severity}`
                        : undefined
                }
            >
                {reviewVio && (
                    <form onSubmit={submitReview} className="space-y-3.5">
                        <div>
                            <label className="block font-medium mb-1">Keputusan Verifikasi *</label>
                            <select
                                value={revStatus}
                                onChange={(e) => setRevStatus(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="verified">Terverifikasi (Masuk Penalti)</option>
                                <option value="dismissed">Dibatalkan / Tidak Terbukti</option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Catatan Verifikasi (min 5 karakter) *
                            </label>
                            <textarea
                                rows={2}
                                required
                                minLength={5}
                                value={revNotes}
                                onChange={(e) => setRevNotes(e.target.value)}
                                placeholder="Catatan verifikasi HSE..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setReviewVio(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                Simpan Keputusan
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            <ConfirmDeleteModal target={deleteTarget} onClose={() => setDeleteTarget(null)} />
        </div>
    );
}
