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
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;

    const [inspModal, setInspModal] = useState(false);
    const [inspDate, setInspDate] = useState(TODAY);
    const [inspScope, setInspScope] = useState<'individual' | 'area_only'>('individual');
    const [inspEmpId, setInspEmpId] = useState<number | null>(null);
    const [inspEmpLabel, setInspEmpLabel] = useState<string | null>(null);
    const [inspDeptId, setInspDeptId] = useState(departments[0] ? String(departments[0].id) : '');
    const [inspLocId, setInspLocId] = useState(locations[0] ? String(locations[0].id) : '');
    const [checklist, setChecklist] = useState<Record<string, boolean>>(() =>
        Object.fromEntries(checklistItems.map((i) => [i.key, true])),
    );
    const [inspFindings, setInspFindings] = useState('');
    const [inspEvidence, setInspEvidence] = useState<File | null>(null);

    const [vioModal, setVioModal] = useState(false);
    const [vioEmpId, setVioEmpId] = useState<number | null>(null);
    const [vioEmpLabel, setVioEmpLabel] = useState<string | null>(null);
    const [vioDate, setVioDate] = useState(TODAY);
    const [vioType, setVioType] = useState('ppe');
    const [vioSeverity, setVioSeverity] = useState('minor');
    const [vioPenalty, setVioPenalty] = useState('');
    const [vioDesc, setVioDesc] = useState('');
    const [vioAutoVerify, setVioAutoVerify] = useState(true);
    const [vioEvidence, setVioEvidence] = useState<File | null>(null);

    const [reviewVio, setReviewVio] = useState<SafetyViolationRow | null>(null);
    const [revStatus, setRevStatus] = useState('verified');
    const [revNotes, setRevNotes] = useState('');

    function switchTab(tab: string) {
        router.get('/hse', { month, tab }, { preserveScroll: true });
    }

    function submitInspection(e: FormEvent) {
        e.preventDefault();
        const fd = new FormData();
        fd.append('inspection_date', inspDate);
        fd.append('attribution_scope', inspScope);
        if (inspScope === 'individual' && inspEmpId) {
            fd.append('employee_id', String(inspEmpId));
        }
        if (inspDeptId) fd.append('department_id', inspDeptId);
        if (inspLocId) fd.append('work_location_id', inspLocId);
        fd.append('checklist_json', JSON.stringify(checklist));
        if (inspFindings.trim()) fd.append('findings', inspFindings);
        if (inspEvidence) fd.append('evidence_file', inspEvidence);

        router.post('/hse/inspections', fd, {
            forceFormData: true,
            onSuccess: () => {
                setInspModal(false);
                setInspFindings('');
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
        fd.append('auto_verify', vioAutoVerify ? '1' : '0');
        if (vioEvidence) fd.append('evidence_file', vioEvidence);

        router.post('/hse/violations', fd, {
            forceFormData: true,
            onSuccess: () => {
                setVioModal(false);
                setVioDesc('');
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

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Penilaian K3 / HSE — EPMS" />
            <AppHeader active="hse" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">
                            Keselamatan &amp; Kesehatan Kerja (HSE)
                        </h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Inspeksi K3 berbasis 6-item checklist eksplisit &amp; catatan pelanggaran terverifikasi.
                            Audit <span className="font-mono">area_only</span> tidak pernah memengaruhi skor individu.
                        </p>
                    </div>
                    {canManage && (
                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={() => setInspModal(true)}
                                className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700 cursor-pointer"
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
                                        <td className="px-4 py-2.5 font-mono font-bold">{r.compliance_score}%</td>
                                        <td className="px-4 py-2.5">
                                            {r.has_evidence ? (
                                                <a
                                                    href={`/hse/inspections/${r.id}/evidence`}
                                                    className="text-indigo-600 hover:underline font-medium"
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
                                            <span className="font-mono text-[11px]">{v.severity}</span> · {v.description}
                                        </td>
                                        <td className="px-4 py-2.5 font-mono text-red-700">-{v.penalty_points}</td>
                                        <td className="px-4 py-2.5">
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${statusBadgeClass(
                                                    v.status,
                                                )}`}
                                            >
                                                {v.status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2.5 text-right space-x-2">
                                            {v.has_evidence && (
                                                <a
                                                    href={`/hse/violations/${v.id}/evidence`}
                                                    className="text-indigo-600 hover:underline"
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
                                                    className="rounded border border-slate-300 px-2 py-0.5 text-[11px] cursor-pointer"
                                                >
                                                    Verifikasi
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

            {/* Inspection Modal */}
            {inspModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitInspection}
                        className="w-full max-w-xl rounded-2xl bg-white p-6 shadow-xl space-y-3 max-h-[90vh] overflow-y-auto text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Inspeksi K3 (6-Item Wajib)</h3>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Tanggal</label>
                                <input
                                    type="date"
                                    required
                                    value={inspDate}
                                    onChange={(e) => setInspDate(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Scope Atribusi</label>
                                <select
                                    value={inspScope}
                                    onChange={(e) =>
                                        setInspScope(e.target.value as 'individual' | 'area_only')
                                    }
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="individual">Individual (Masuk Skor Karyawan)</option>
                                    <option value="area_only">Area Only (Tidak Memengaruhi Individu)</option>
                                </select>
                            </div>
                        </div>
                        {inspScope === 'individual' ? (
                            <div>
                                <label className="block font-medium mb-1">Karyawan</label>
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
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block font-medium mb-1">Departemen</label>
                                    <select
                                        value={inspDeptId}
                                        onChange={(e) => setInspDeptId(e.target.value)}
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
                                    <label className="block font-medium mb-1">Lokasi</label>
                                    <select
                                        value={inspLocId}
                                        onChange={(e) => setInspLocId(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                    >
                                        {locations.map((l) => (
                                            <option key={l.id} value={l.id}>
                                                {l.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                        )}
                        <div className="rounded-lg border border-slate-200 p-3 space-y-2 bg-slate-50">
                            <p className="font-semibold">Checklist 6-Item Keselamatan Kerja:</p>
                            {checklistItems.map((item) => (
                                <label key={item.key} className="flex items-start gap-2">
                                    <input
                                        type="checkbox"
                                        checked={checklist[item.key] ?? false}
                                        onChange={(e) =>
                                            setChecklist({ ...checklist, [item.key]: e.target.checked })
                                        }
                                    />
                                    <span>{item.label}</span>
                                </label>
                            ))}
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Temuan / Catatan</label>
                            <textarea
                                rows={2}
                                value={inspFindings}
                                onChange={(e) => setInspFindings(e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                            />
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Foto / Bukti (Opsional)</label>
                            <input
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png"
                                onChange={(e) => setInspEvidence(e.target.files?.[0] ?? null)}
                                className="w-full"
                            />
                        </div>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setInspModal(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Inspeksi K3
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Violation Modal */}
            {vioModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitViolation}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Pelanggaran K3</h3>
                        <div>
                            <label className="block font-medium mb-1">Karyawan</label>
                            <EmployeePicker
                                value={vioEmpId}
                                selectedLabel={vioEmpLabel}
                                onChange={(id, lbl) => {
                                    setVioEmpId(id);
                                    setVioEmpLabel(lbl);
                                }}
                            />
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Tanggal</label>
                                <input
                                    type="date"
                                    required
                                    value={vioDate}
                                    onChange={(e) => setVioDate(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                />
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Jenis</label>
                                <select
                                    value={vioType}
                                    onChange={(e) => setVioType(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="ppe">APD (PPE)</option>
                                    <option value="safety_sop">Safety SOP</option>
                                    <option value="unsafe_act">Tindakan Tidak Aman</option>
                                </select>
                            </div>
                            <div>
                                <label className="block font-medium mb-1">Tingkat</label>
                                <select
                                    value={vioSeverity}
                                    onChange={(e) => setVioSeverity(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                                >
                                    <option value="minor">Minor (-10)</option>
                                    <option value="major">Major (-25)</option>
                                    <option value="critical">Critical (-50)</option>
                                </select>
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium mb-1">Poin Penalti (Opsional)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    value={vioPenalty}
                                    onChange={(e) => setVioPenalty(e.target.value)}
                                    placeholder="Default sesuai tingkat"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                                />
                            </div>
                            <div className="flex items-end pb-1.5">
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={vioAutoVerify}
                                        onChange={(e) => setVioAutoVerify(e.target.checked)}
                                    />
                                    Langsung Verifikasi
                                </label>
                            </div>
                        </div>
                        <div>
                            <label className="block font-medium mb-1">Deskripsi Pelanggaran (min 5 karakter)</label>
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
                            <label className="block font-medium mb-1">Bukti Foto (Opsional)</label>
                            <input
                                type="file"
                                accept=".pdf,.jpg,.jpeg,.png"
                                onChange={(e) => setVioEvidence(e.target.files?.[0] ?? null)}
                            />
                        </div>
                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setVioModal(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-red-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Pelanggaran
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Review Violation Modal */}
            {reviewVio && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitReview}
                        className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">
                            Verifikasi Pelanggaran #{reviewVio.id}
                        </h3>
                        <select
                            value={revStatus}
                            onChange={(e) => setRevStatus(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        >
                            <option value="verified">Terverifikasi (Masuk Penalti)</option>
                            <option value="dismissed">Dibatalkan / Tidak Terbukti</option>
                        </select>
                        <textarea
                            rows={2}
                            required
                            minLength={5}
                            value={revNotes}
                            onChange={(e) => setRevNotes(e.target.value)}
                            placeholder="Catatan verifikasi..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setReviewVio(null)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Keputusan
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
}
