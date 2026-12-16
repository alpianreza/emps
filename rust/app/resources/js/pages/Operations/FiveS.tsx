import { Head, router, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import ConfirmDeleteModal, { type DeleteTarget } from '../../components/ConfirmDeleteModal';
import EmployeePicker from '../../components/EmployeePicker';
import InfoTooltip from '../../components/InfoTooltip';
import Modal from '../../components/Modal';
import OpScoreBoard, {
    type OpScoreBoardData,
    type OrgDeptOption,
    type OrgLocationOption,
    type OrgSectionOption,
    statusBadgeClass,
} from '../../components/OpScoreBoard';
import { todayIsoLocal } from '../../lib/dateFormat';

interface PillarMeta {
    key: string;
    label: string;
    items: Array<{ key: string; label: string }>;
}

interface FiveSAuditRow {
    id: number;
    audit_date: string;
    attribution_scope: string;
    employee_code: string | null;
    employee_name: string | null;
    department_name: string;
    location_name: string;
    seiri_score: string;
    seiton_score: string;
    seiso_score: string;
    seiketsu_score: string;
    shitsuke_score: string;
    total_score: string;
    status: string;
    has_evidence: boolean;
}

interface AuditFindingRow {
    id: number;
    audit_date: string;
    employee_code: string | null;
    employee_name: string | null;
    pillar: string;
    finding_description: string;
    corrective_action: string;
    due_date: string | null;
    status: string;
}

interface PageProps {
    canManage: boolean;
    month: string;
    monthLabel: string;
    activeTab: 'scores' | 'audits' | 'findings';
    filters: {
        search: string;
        departmentId: number | null;
        sectionId: number | null;
        scope: string | null;
        status: string | null;
    };
    board: OpScoreBoardData;
    audits: FiveSAuditRow[];
    findings: AuditFindingRow[];
    pillarsMeta: PillarMeta[];
    departments: OrgDeptOption[];
    sections: OrgSectionOption[];
    locations: OrgLocationOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = todayIsoLocal();

export default function FiveSPage({
    canManage,
    month,
    monthLabel,
    activeTab,
    filters,
    board,
    audits,
    findings,
    pillarsMeta,
    departments,
    locations,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);

    // Modal 1: 20-Item 5R Audit — Full Blade Parity
    const [auditModal, setAuditModal] = useState(false);
    const [auditDate, setAuditDate] = useState(TODAY);
    const [scope, setScope] = useState<'individual' | 'area_only'>('individual');
    const [empId, setEmpId] = useState<number | null>(null);
    const [empLabel, setEmpLabel] = useState<string | null>(null);
    const [deptId, setDeptId] = useState(departments[0] ? String(departments[0].id) : '');
    const [locId, setLocId] = useState(locations[0] ? String(locations[0].id) : '');
    const [checklist, setChecklist] = useState<Record<string, Record<string, boolean>>>(() => {
        const init: Record<string, Record<string, boolean>> = {};
        for (const p of pillarsMeta) {
            init[p.key] = Object.fromEntries(p.items.map((it) => [it.key, true]));
        }
        return init;
    });
    const [findingsSummary, setFindingsSummary] = useState('');
    const [findingPillar, setFindingPillar] = useState(pillarsMeta[0]?.key ?? 'seiri');
    const [findingDue, setFindingDue] = useState('');
    const [findingDesc, setFindingDesc] = useState('');
    const [findingAction, setFindingAction] = useState('');
    const [evidence, setEvidence] = useState<File | null>(null);

    const liveTotalPreview = useMemo(() => {
        if (pillarsMeta.length === 0) return '0.00';
        let sum = 0;
        for (const p of pillarsMeta) {
            const passed = p.items.filter((it) => checklist[p.key]?.[it.key]).length;
            sum += p.items.length > 0 ? (passed / p.items.length) * 100 : 0;
        }
        return (sum / pillarsMeta.length).toFixed(2);
    }, [pillarsMeta, checklist]);

    // Modal 2 (Restored from Blade): Update Finding Status
    const [findingTarget, setFindingTarget] = useState<AuditFindingRow | null>(null);
    const [findStatus, setFindStatus] = useState('closed');
    const [findNotes, setFindNotes] = useState('');

    function switchTab(tab: string) {
        router.get('/five-s', { month, tab }, { preserveState: true, preserveScroll: true });
    }

    function submitAudit(e: FormEvent) {
        e.preventDefault();
        const fd = new FormData();
        fd.append('audit_date', auditDate);
        fd.append('attribution_scope', scope);
        if (scope === 'individual' && empId) {
            fd.append('employee_id', String(empId));
        } else {
            if (deptId) fd.append('department_id', deptId);
            if (locId) fd.append('work_location_id', locId);
        }
        fd.append('checklist_json', JSON.stringify(checklist));
        if (findingsSummary.trim()) fd.append('findings_summary', findingsSummary);
        if (findingDesc.trim()) {
            fd.append('finding_pillar', findingPillar);
            fd.append('finding_description', findingDesc);
            if (findingAction.trim()) fd.append('finding_corrective_action', findingAction);
            if (findingDue.trim()) fd.append('finding_due_date', findingDue);
        }
        if (evidence) fd.append('evidence_file', evidence);

        router.post('/five-s/audits', fd, {
            forceFormData: true,
            onSuccess: () => {
                setAuditModal(false);
                setFindingsSummary('');
                setFindingDesc('');
                setFindingAction('');
                setFindingDue('');
                setEvidence(null);
            },
        });
    }

    function submitFindingStatus(e: FormEvent) {
        e.preventDefault();
        if (!findingTarget) return;
        router.post(
            `/five-s/findings/${findingTarget.id}/status`,
            { status: findStatus, notes: findNotes },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setFindingTarget(null);
                    setFindNotes('');
                },
            },
        );
    }

    return (
        <div className="min-h-screen bg-[#F6F7F9] text-slate-900">
            <Head title="Audit 5R (Seiri–Shitsuke) — EPMS" />
            <AppHeader active="five_s" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-2">
                        <h1 className="text-xl font-semibold tracking-[-0.015em] text-slate-900">
                            Audit 5R (Ringkas–Rajin)
                        </h1>
                        <InfoTooltip text="Penilaian 5 pilar × 4 item (20 item). Temuan operasional dicatat untuk tindak lanjut tanpa pengurangan ganda pada skor." />
                    </div>
                    {canManage && (
                        <button
                            type="button"
                            onClick={() => setAuditModal(true)}
                            className="rounded-lg bg-[#1E4D8C] px-3.5 py-2 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            + Audit 5R (20-Item)
                        </button>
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
                        { key: 'scores', label: 'Skor 5R Karyawan' },
                        { key: 'audits', label: 'Log Audit 5R' },
                        { key: 'findings', label: 'Temuan & Tindak Lanjut' },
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
                        baseUrl="/five-s"
                        month={month}
                        monthLabel={monthLabel}
                        activeTab={activeTab}
                        search={filters.search}
                        departmentId={filters.departmentId}
                        departments={departments}
                        board={board}
                    />
                )}

                {activeTab === 'audits' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Scope</th>
                                    <th className="px-4 py-2.5">Objek</th>
                                    <th className="px-4 py-2.5">5 Pilar (%)</th>
                                    <th className="px-4 py-2.5">Total</th>
                                    <th className="px-4 py-2.5">Bukti</th>
                                    {canManage && <th className="px-4 py-2.5 text-right">Aksi</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {audits.map((a) => (
                                    <tr key={a.id}>
                                        <td className="px-4 py-2.5 font-mono">{a.audit_date}</td>
                                        <td className="px-4 py-2.5 font-mono text-[11px]">
                                            {a.attribution_scope}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {a.employee_name
                                                ? `${a.employee_name} (${a.employee_code})`
                                                : `${a.department_name} · ${a.location_name}`}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono text-[11px]">
                                            {a.seiri_score} / {a.seiton_score} / {a.seiso_score} /{' '}
                                            {a.seiketsu_score} / {a.shitsuke_score}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono font-bold">
                                            {a.total_score}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {a.has_evidence ? (
                                                <a
                                                    href={`/five-s/audits/${a.id}/evidence`}
                                                    className="text-[#1E4D8C] hover:underline"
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
                                                            url: `/five-s/audits/${a.id}/delete`,
                                                            title: 'Hapus Audit 5R',
                                                            description: `Hapus data audit 5R (${a.employee_name ?? a.department_name}, skor ${a.total_score}) pada ${a.audit_date} beserta temuannya?`,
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

                {activeTab === 'findings' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Pilar</th>
                                    <th className="px-4 py-2.5">Temuan &amp; Perbaikan</th>
                                    <th className="px-4 py-2.5">Target</th>
                                    <th className="px-4 py-2.5">Status</th>
                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {findings.map((f) => (
                                    <tr key={f.id}>
                                        <td className="px-4 py-2.5 font-mono">{f.audit_date}</td>
                                        <td className="px-4 py-2.5 font-mono uppercase">{f.pillar}</td>
                                        <td className="px-4 py-2.5">
                                            <p className="font-semibold text-slate-900">
                                                {f.finding_description}
                                            </p>
                                            <p className="text-[11px] text-slate-500">
                                                {f.corrective_action}
                                            </p>
                                        </td>
                                        <td className="px-4 py-2.5 font-mono text-slate-500">
                                            {f.due_date ?? '—'}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${statusBadgeClass(
                                                    f.status,
                                                )}`}
                                            >
                                                {f.status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2.5 text-right">
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setFindingTarget(f);
                                                        setFindStatus(
                                                            f.status === 'open'
                                                                ? 'in_progress'
                                                                : 'closed',
                                                        );
                                                        setFindNotes('');
                                                    }}
                                                    className="rounded border border-slate-300 bg-white px-2.5 py-0.5 text-[11px] text-slate-700 hover:bg-slate-50 cursor-pointer"
                                                >
                                                    Perbarui Status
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

            {/* MODAL 1: 20-Item 5R Audit — Full Blade Parity */}
            <Modal
                open={auditModal}
                onClose={() => setAuditModal(false)}
                size="xl"
                title="Catat Audit 5R (Checklist Objektif 5 Pilar)"
                subtitle="4 Kriteria × 25 Poin per Pilar (Ringkas, Rapi, Resik, Rawat, Rajin)."
            >
                <form onSubmit={submitAudit} className="space-y-4">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label className="block font-medium mb-1">Cakupan Atribusi *</label>
                            <select
                                value={scope}
                                onChange={(e) =>
                                    setScope(e.target.value as 'individual' | 'area_only')
                                }
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="individual">
                                    Individu (Masuk Skor 5R Karyawan)
                                </option>
                                <option value="area_only">
                                    Area Only (Audit Area — Tidak Memengaruhi Individu)
                                </option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Tanggal Audit *</label>
                            <input
                                type="date"
                                required
                                value={auditDate}
                                onChange={(e) => setAuditDate(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                    </div>

                    {scope === 'individual' ? (
                        <div>
                            <label className="block font-medium mb-1">Operator / Karyawan *</label>
                            <EmployeePicker
                                value={empId}
                                selectedLabel={empLabel}
                                onChange={(id, lbl) => {
                                    setEmpId(id);
                                    setEmpLabel(lbl);
                                }}
                            />
                        </div>
                    ) : (
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div>
                                <label className="block font-medium mb-1">Lokasi Kerja *</label>
                                <select
                                    value={locId}
                                    onChange={(e) => setLocId(e.target.value)}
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
                                    value={deptId}
                                    onChange={(e) => setDeptId(e.target.value)}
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

                    {/* Objective 5-Pillar 2-Column Grid matching Blade */}
                    <div className="space-y-2.5">
                        <div className="flex items-center justify-between">
                            <h4 className="text-xs font-semibold uppercase tracking-wider text-slate-700">
                                Checklist Objektif 5 Pilar (4 Kriteria × 25 Poin per Pilar)
                            </h4>
                            <span className="rounded-md border border-[#C7DCF5] bg-[#EEF4FC] px-2.5 py-0.5 text-xs font-mono font-semibold text-[#1E4D8C]">
                                Pratinjau Skor: {liveTotalPreview}
                            </span>
                        </div>
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                            {pillarsMeta.map((p) => {
                                const passed = p.items.filter(
                                    (it) => checklist[p.key]?.[it.key],
                                ).length;
                                const pillarPct =
                                    p.items.length > 0
                                        ? Math.round((passed / p.items.length) * 100)
                                        : 0;
                                return (
                                    <div
                                        key={p.key}
                                        className="rounded-lg bg-slate-50 border border-slate-200 p-3 space-y-1.5"
                                    >
                                        <div className="flex items-center justify-between">
                                            <p className="text-xs font-semibold text-slate-900">
                                                {p.label}
                                            </p>
                                            <span className="font-mono text-[11px] font-semibold text-[#1E4D8C]">
                                                {pillarPct}%
                                            </span>
                                        </div>
                                        {p.items.map((it) => (
                                            <label
                                                key={it.key}
                                                className="flex items-start gap-2 text-[11px] text-slate-700 cursor-pointer"
                                            >
                                                <input
                                                    type="checkbox"
                                                    checked={checklist[p.key]?.[it.key] ?? false}
                                                    onChange={(e) =>
                                                        setChecklist((prev) => ({
                                                            ...prev,
                                                            [p.key]: {
                                                                ...prev[p.key],
                                                                [it.key]: e.target.checked,
                                                            },
                                                        }))
                                                    }
                                                    className="mt-0.5 rounded border-slate-300"
                                                />
                                                <span>{it.label}</span>
                                            </label>
                                        ))}
                                    </div>
                                );
                            })}
                        </div>
                    </div>

                    <div>
                        <label className="block font-medium mb-1">Ringkasan Hasil Audit</label>
                        <textarea
                            rows={2}
                            value={findingsSummary}
                            onChange={(e) => setFindingsSummary(e.target.value)}
                            placeholder="Ringkasan kondisi kebersihan dan kerapihan stasiun kerja..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                    </div>

                    {/* Optional Finding & Corrective Action Panel matching Blade */}
                    <div className="rounded-xl border border-amber-200 bg-amber-50/40 p-3.5 space-y-3">
                        <p className="text-xs font-semibold text-amber-900">
                            Catat Temuan &amp; Corrective Action (Opsional — isi bila ada temuan)
                        </p>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block text-[11px] font-medium mb-1">
                                    Pilar Temuan
                                </label>
                                <select
                                    value={findingPillar}
                                    onChange={(e) => setFindingPillar(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                >
                                    {pillarsMeta.map((p) => (
                                        <option key={p.key} value={p.key}>
                                            {p.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium mb-1">
                                    Target Selesai (Due Date)
                                </label>
                                <input
                                    type="date"
                                    value={findingDue}
                                    onChange={(e) => setFindingDue(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium mb-1">
                                    Deskripsi Temuan
                                </label>
                                <input
                                    type="text"
                                    value={findingDesc}
                                    onChange={(e) => setFindingDesc(e.target.value)}
                                    placeholder="Kosongkan jika nihil temuan"
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium mb-1">
                                    Tindakan Perbaikan
                                </label>
                                <input
                                    type="text"
                                    value={findingAction}
                                    onChange={(e) => setFindingAction(e.target.value)}
                                    placeholder="Langkah perbaikan yang diperlukan..."
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                />
                            </div>
                        </div>
                    </div>

                    <div>
                        <label className="block font-medium mb-1">
                            Lampiran Foto Bukti 5R (Opsional)
                        </label>
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            onChange={(e) => setEvidence(e.target.files?.[0] ?? null)}
                            className="w-full text-xs text-slate-600 file:mr-2.5 file:rounded-md file:border-0 file:bg-[#EEF4FC] file:px-2.5 file:py-1.5 file:text-xs file:font-semibold file:text-[#1E4D8C] hover:file:bg-[#DCEAF9]"
                        />
                    </div>

                    <div className="epms-modal-footer">
                        <button
                            type="button"
                            onClick={() => setAuditModal(false)}
                            className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                        >
                            Simpan Audit 5R
                        </button>
                    </div>
                </form>
            </Modal>

            {/* MODAL 2 (Restored from Blade): Update Finding Status */}
            <Modal
                open={findingTarget !== null}
                onClose={() => setFindingTarget(null)}
                size="sm"
                title="Perbarui Status Temuan 5R"
                subtitle={
                    findingTarget
                        ? `${findingTarget.pillar.toUpperCase()} · ${findingTarget.finding_description}`
                        : undefined
                }
            >
                {findingTarget && (
                    <form onSubmit={submitFindingStatus} className="space-y-3.5">
                        <div>
                            <label className="block font-medium mb-1">Status Baru *</label>
                            <select
                                value={findStatus}
                                onChange={(e) => setFindStatus(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5 bg-white"
                            >
                                <option value="open">Terbuka (Open)</option>
                                <option value="in_progress">Dalam Perbaikan (In Progress)</option>
                                <option value="closed">Selesai / Ditutup (Closed)</option>
                                <option value="dismissed">Dibatalkan (Dismissed)</option>
                            </select>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">
                                Catatan Tindakan Perbaikan *
                            </label>
                            <textarea
                                rows={3}
                                required
                                minLength={3}
                                value={findNotes}
                                onChange={(e) => setFindNotes(e.target.value)}
                                placeholder="Jelaskan hasil tindak lanjut perbaikan 5R..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div className="epms-modal-footer">
                            <button
                                type="button"
                                onClick={() => setFindingTarget(null)}
                                className="rounded-lg border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-[#1E4D8C] px-4 py-1.5 text-xs font-semibold text-white hover:bg-[#173D70] cursor-pointer"
                            >
                                Simpan Status
                            </button>
                        </div>
                    </form>
                )}
            </Modal>

            <ConfirmDeleteModal target={deleteTarget} onClose={() => setDeleteTarget(null)} />
        </div>
    );
}
