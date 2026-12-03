import { Head, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import AppHeader from '../../components/AppHeader';
import EmployeePicker from '../../components/EmployeePicker';
import OpScoreBoard, {
    type OpScoreBoardData,
    type OrgDeptOption,
    type OrgLocationOption,
    type OrgSectionOption,
    statusBadgeClass,
} from '../../components/OpScoreBoard';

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

const TODAY = new Date().toISOString().slice(0, 10);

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
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;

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
    const [findingDesc, setFindingDesc] = useState('');
    const [findingPillar, setFindingPillar] = useState('seiri');
    const [evidence, setEvidence] = useState<File | null>(null);

    function switchTab(tab: string) {
        router.get('/five-s', { month, tab }, { preserveScroll: true });
    }

    function submitAudit(e: FormEvent) {
        e.preventDefault();
        const fd = new FormData();
        fd.append('audit_date', auditDate);
        fd.append('attribution_scope', scope);
        if (scope === 'individual' && empId) fd.append('employee_id', String(empId));
        if (deptId) fd.append('department_id', deptId);
        if (locId) fd.append('work_location_id', locId);
        fd.append('checklist_json', JSON.stringify(checklist));
        if (findingDesc.trim()) {
            fd.append('finding_pillar', findingPillar);
            fd.append('finding_description', findingDesc);
        }
        if (evidence) fd.append('evidence_file', evidence);

        router.post('/five-s/audits', fd, {
            forceFormData: true,
            onSuccess: () => {
                setAuditModal(false);
                setFindingDesc('');
                setEvidence(null);
            },
        });
    }

    function closeFinding(f: AuditFindingRow) {
        router.post(
            `/five-s/findings/${f.id}/status`,
            { status: 'closed', notes: 'Temuan 5R ditindaklanjuti dan selesai.' },
            { preserveScroll: true },
        );
    }

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Audit 5R (Seiri–Shitsuke) — EPMS" />
            <AppHeader active="five_s" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Audit 5R (Ringkas–Rajin)</h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Checklist objektif 5 pilar × 4 item (20 item). Temuan operasional dicatat untuk tindak
                            lanjut tanpa penalti ganda pada skor.
                        </p>
                    </div>
                    {canManage && (
                        <button
                            type="button"
                            onClick={() => setAuditModal(true)}
                            className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
                        >
                            + Audit 5R (20-Item)
                        </button>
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

                <div className="flex gap-1 rounded-xl border border-slate-200 bg-white p-1 w-fit">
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
                                    ? 'bg-indigo-600 text-white'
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
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {audits.map((a) => (
                                    <tr key={a.id}>
                                        <td className="px-4 py-2.5 font-mono">{a.audit_date}</td>
                                        <td className="px-4 py-2.5 font-mono text-[11px]">{a.attribution_scope}</td>
                                        <td className="px-4 py-2.5">
                                            {a.employee_name
                                                ? `${a.employee_name} (${a.employee_code})`
                                                : `${a.department_name} · ${a.location_name}`}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono text-[11px]">
                                            {a.seiri_score} / {a.seiton_score} / {a.seiso_score} /{' '}
                                            {a.seiketsu_score} / {a.shitsuke_score}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono font-bold">{a.total_score}</td>
                                        <td className="px-4 py-2.5">
                                            {a.has_evidence ? (
                                                <a
                                                    href={`/five-s/audits/${a.id}/evidence`}
                                                    className="text-indigo-600 hover:underline"
                                                >
                                                    Unduh
                                                </a>
                                            ) : (
                                                '-'
                                            )}
                                        </td>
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
                                    <th className="px-4 py-2.5">Status</th>
                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {findings.map((f) => (
                                    <tr key={f.id}>
                                        <td className="px-4 py-2.5 font-mono">{f.audit_date}</td>
                                        <td className="px-4 py-2.5 font-mono">{f.pillar}</td>
                                        <td className="px-4 py-2.5">
                                            <p className="font-semibold">{f.finding_description}</p>
                                            <p className="text-[11px] text-slate-500">{f.corrective_action}</p>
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
                                            {canManage && f.status !== 'closed' && (
                                                <button
                                                    type="button"
                                                    onClick={() => closeFinding(f)}
                                                    className="rounded border border-emerald-400 bg-emerald-50 px-2.5 py-0.5 text-[11px] text-emerald-700 cursor-pointer"
                                                >
                                                    Tutup Temuan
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

            {/* 20-Item 5R Audit Modal */}
            {auditModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitAudit}
                        className="w-full max-w-2xl rounded-2xl bg-white p-6 shadow-xl space-y-3 max-h-[90vh] overflow-y-auto text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Audit 5R (5 Pilar × 4 Item)</h3>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Tanggal</label>
                                <input
                                    type="date"
                                    required
                                    value={auditDate}
                                    onChange={(e) => setAuditDate(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Scope Atribusi</label>
                                <select
                                    value={scope}
                                    onChange={(e) => setScope(e.target.value as 'individual' | 'area_only')}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="individual">Individual (Masuk Skor Karyawan)</option>
                                    <option value="area_only">Area Only (Tidak Memengaruhi Individu)</option>
                                </select>
                            </div>
                        </div>
                        {scope === 'individual' ? (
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
                        ) : (
                            <div className="grid grid-cols-2 gap-3">
                                <select
                                    value={deptId}
                                    onChange={(e) => setDeptId(e.target.value)}
                                    className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    {departments.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                                <select
                                    value={locId}
                                    onChange={(e) => setLocId(e.target.value)}
                                    className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    {locations.map((l) => (
                                        <option key={l.id} value={l.id}>
                                            {l.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}
                        <div className="space-y-2 max-h-60 overflow-y-auto border border-slate-200 rounded-lg p-3 bg-slate-50">
                            {pillarsMeta.map((p) => (
                                <div key={p.key} className="space-y-1">
                                    <p className="font-bold text-indigo-800">{p.label}</p>
                                    {p.items.map((it) => (
                                        <label key={it.key} className="flex items-start gap-2 pl-2">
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
                                            />
                                            <span>{it.label}</span>
                                        </label>
                                    ))}
                                </div>
                            ))}
                        </div>
                        <div className="grid grid-cols-3 gap-2">
                            <select
                                value={findingPillar}
                                onChange={(e) => setFindingPillar(e.target.value)}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            >
                                {pillarsMeta.map((p) => (
                                    <option key={p.key} value={p.key}>
                                        Temuan: {p.label}
                                    </option>
                                ))}
                            </select>
                            <input
                                type="text"
                                value={findingDesc}
                                onChange={(e) => setFindingDesc(e.target.value)}
                                placeholder="Temuan operasional (opsional)..."
                                className="col-span-2 rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            onChange={(e) => setEvidence(e.target.files?.[0] ?? null)}
                        />
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setAuditModal(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Audit 5R
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
}
