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
    canVerify: boolean;
    smvEnabled: boolean;
    month: string;
    monthLabel: string;
    activeTab: 'scores' | 'matrix' | 'assessments' | 'efficiency' | 'standards';
    filters: { search: string; departmentId: number | null; sectionId: number | null };
    board: OpScoreBoardData;
    matrix: Array<{
        id: number;
        employee_code: string;
        employee_name: string;
        category_code: string;
        category_name: string;
        skill_type: string;
        current_level: number;
        current_score: string;
        last_assessed_at: string;
    }>;
    assessments: Array<{
        id: number;
        assessment_date: string;
        employee_code: string;
        employee_name: string;
        category_code: string;
        category_name: string;
        previous_level: number;
        new_level: number;
        new_score: string;
        verification_status: string;
        evidence_notes: string | null;
        has_evidence: boolean;
    }>;
    efficiencies: Array<{
        id: number;
        period_date: string;
        employee_code: string;
        employee_name: string;
        earned_minutes: string;
        available_minutes: string;
        efficiency_pct: string;
        source_reference: string;
    }>;
    smvStandards: Array<{
        id: number;
        operation_code: string;
        operation_name: string;
        style_code: string;
        smv_minutes: string;
        effective_date: string;
        version: number;
        is_current: boolean;
    }>;
    skillCategories: Array<{ id: number; code: string; name: string; skill_type: string }>;
    operations: Array<{
        id: number;
        operation_code: string;
        operation_name: string;
        standard_smv: string;
    }>;
    departments: OrgDeptOption[];
    sections: OrgSectionOption[];
    errors?: Record<string, string>;
    [key: string]: unknown;
}

const TODAY = new Date().toISOString().slice(0, 10);

export default function IePage({
    canManage,
    canVerify,
    smvEnabled,
    month,
    monthLabel,
    activeTab,
    filters,
    board,
    matrix,
    assessments,
    efficiencies,
    smvStandards,
    skillCategories,
    operations,
    departments,
}: PageProps) {
    const page = usePage<PageProps>();
    const errors = page.props.errors ?? {};
    const flash = (page.flash ?? {}) as Record<string, unknown>;
    const toast = typeof flash.toast === 'string' ? flash.toast : null;

    const [asmModal, setAsmModal] = useState(false);
    const [asmEmpId, setAsmEmpId] = useState<number | null>(null);
    const [asmEmpLabel, setAsmEmpLabel] = useState<string | null>(null);
    const [asmCatId, setAsmCatId] = useState(skillCategories[0] ? String(skillCategories[0].id) : '');
    const [asmDate, setAsmDate] = useState(TODAY);
    const [asmLevel, setAsmLevel] = useState('3');
    const [asmNotes, setAsmNotes] = useState('');
    const [asmAutoVerify, setAsmAutoVerify] = useState(canVerify);
    const [asmEvidence, setAsmEvidence] = useState<File | null>(null);

    const [verifyTarget, setVerifyTarget] = useState<{ id: number; employee_name: string } | null>(null);
    const [verDecision, setVerDecision] = useState('verified');
    const [verNotes, setVerNotes] = useState('');

    const [smvModal, setSmvModal] = useState(false);
    const [smvForm, setSmvForm] = useState({
        operation_id: operations[0] ? String(operations[0].id) : '',
        style_code: '',
        smv_minutes: '1.25',
        effective_date: TODAY,
        sync_to_operation: true,
        notes: '',
    });

    function switchTab(tab: string) {
        router.get('/ie', { month, tab }, { preserveScroll: true });
    }

    function submitAssessment(e: FormEvent) {
        e.preventDefault();
        if (!asmEmpId) return;
        const fd = new FormData();
        fd.append('employee_id', String(asmEmpId));
        fd.append('skill_category_id', asmCatId);
        fd.append('assessment_date', asmDate);
        fd.append('new_level', asmLevel);
        fd.append('evidence_notes', asmNotes);
        if (canVerify && asmAutoVerify) fd.append('auto_verify', '1');
        if (asmEvidence) fd.append('evidence_file', asmEvidence);

        router.post('/ie/assessments', fd, {
            forceFormData: true,
            onSuccess: () => {
                setAsmModal(false);
                setAsmNotes('');
                setAsmEvidence(null);
            },
        });
    }

    function submitVerify(e: FormEvent) {
        e.preventDefault();
        if (!verifyTarget) return;
        router.post(
            `/ie/assessments/${verifyTarget.id}/verify`,
            { decision: verDecision, notes: verNotes },
            { onSuccess: () => setVerifyTarget(null) },
        );
    }

    function submitSmv(e: FormEvent) {
        e.preventDefault();
        router.post(
            '/ie/smv-standards',
            { ...smvForm, operation_id: Number(smvForm.operation_id) },
            { onSuccess: () => setSmvModal(false) },
        );
    }

    const tabs = smvEnabled
        ? [
              { key: 'scores', label: 'Skor IE Kompetensi' },
              { key: 'matrix', label: 'Skill Matrix Aktif' },
              { key: 'assessments', label: 'Asesmen Skill (Immutable)' },
              { key: 'efficiency', label: 'Efisiensi SMV' },
              { key: 'standards', label: 'Standar SMV & Kategori' },
          ]
        : [
              { key: 'scores', label: 'Skor IE Kompetensi' },
              { key: 'matrix', label: 'Skill Matrix Aktif' },
              { key: 'assessments', label: 'Asesmen Skill (Immutable)' },
              { key: 'standards', label: 'Standar SMV & Kategori' },
          ];

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title="Industrial Engineering & Skill Matrix — EPMS" />
            <AppHeader active="ie" />

            <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">
                            Industrial Engineering &amp; Skill Matrix (L0–L4)
                        </h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Level skill tidak pernah berubah tanpa catatan asesmen immutable dan bukti uji
                            terverifikasi. Hanya asesmen terverifikasi yang masuk skor.
                        </p>
                    </div>
                    {canManage && (
                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={() => setAsmModal(true)}
                                className="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white cursor-pointer"
                            >
                                + Asesmen Skill (L0–L4)
                            </button>
                            <button
                                type="button"
                                onClick={() => setSmvModal(true)}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium cursor-pointer"
                            >
                                + Standar SMV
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

                {activeTab === 'scores' && (
                    <OpScoreBoard
                        baseUrl="/ie"
                        month={month}
                        monthLabel={monthLabel}
                        activeTab={activeTab}
                        search={filters.search}
                        departmentId={filters.departmentId}
                        departments={departments}
                        board={board}
                    />
                )}

                {activeTab === 'matrix' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Karyawan</th>
                                    <th className="px-4 py-2.5">Kompetensi</th>
                                    <th className="px-4 py-2.5">Level / Skor</th>
                                    <th className="px-4 py-2.5">Tanggal Asesmen</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {matrix.map((m) => (
                                    <tr key={m.id}>
                                        <td className="px-4 py-2.5">
                                            {m.employee_name} ({m.employee_code})
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {m.category_code} · {m.category_name} ({m.skill_type})
                                        </td>
                                        <td className="px-4 py-2.5 font-mono font-bold">
                                            L{m.current_level} ({m.current_score}%)
                                        </td>
                                        <td className="px-4 py-2.5 font-mono">{m.last_assessed_at}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {activeTab === 'assessments' && (
                    <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tanggal</th>
                                    <th className="px-4 py-2.5">Karyawan</th>
                                    <th className="px-4 py-2.5">Kompetensi &amp; Perubahan</th>
                                    <th className="px-4 py-2.5">Status</th>
                                    <th className="px-4 py-2.5 text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {assessments.map((a) => (
                                    <tr key={a.id}>
                                        <td className="px-4 py-2.5 font-mono">{a.assessment_date}</td>
                                        <td className="px-4 py-2.5">
                                            {a.employee_name} ({a.employee_code})
                                        </td>
                                        <td className="px-4 py-2.5">
                                            {a.category_name} · L{a.previous_level} &rarr; L{a.new_level} (
                                            {a.new_score}%)
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <span
                                                className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ${statusBadgeClass(
                                                    a.verification_status,
                                                )}`}
                                            >
                                                {a.verification_status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2.5 text-right space-x-2">
                                            {a.has_evidence && (
                                                <a
                                                    href={`/ie/assessments/${a.id}/evidence`}
                                                    className="text-indigo-600 hover:underline"
                                                >
                                                    Bukti
                                                </a>
                                            )}
                                            {canVerify && a.verification_status === 'pending' && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setVerifyTarget({
                                                            id: a.id,
                                                            employee_name: a.employee_name,
                                                        });
                                                        setVerNotes('');
                                                    }}
                                                    className="rounded border border-slate-300 px-2.5 py-0.5 text-[11px] cursor-pointer"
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

                {activeTab === 'efficiency' && smvEnabled && (
                    <div className="space-y-3">
                        {canManage && (
                            <button
                                type="button"
                                onClick={() => router.post('/ie/efficiency/sync-production', { month })}
                                className="rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white cursor-pointer"
                            >
                                Sinkronkan Efisiensi SMV dari Produksi ({month})
                            </button>
                        )}
                        <div className="rounded-xl border border-slate-200 bg-white shadow-xs overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-500">
                                    <tr>
                                        <th className="px-4 py-2.5">Tanggal</th>
                                        <th className="px-4 py-2.5">Karyawan</th>
                                        <th className="px-4 py-2.5">Earned / Tersedia</th>
                                        <th className="px-4 py-2.5">Efisiensi (%)</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {efficiencies.map((ef) => (
                                        <tr key={ef.id}>
                                            <td className="px-4 py-2.5 font-mono">{ef.period_date}</td>
                                            <td className="px-4 py-2.5">
                                                {ef.employee_name} ({ef.employee_code})
                                            </td>
                                            <td className="px-4 py-2.5 font-mono">
                                                {ef.earned_minutes} / {ef.available_minutes}
                                            </td>
                                            <td className="px-4 py-2.5 font-mono font-bold">
                                                {ef.efficiency_pct}%
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {activeTab === 'standards' && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 text-xs">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-2">
                            <h3 className="font-bold">Standar SMV Terbaru</h3>
                            {smvStandards.map((s) => (
                                <p key={s.id} className="font-mono">
                                    {s.operation_code} · {s.style_code} · {s.smv_minutes}m (v{s.version})
                                </p>
                            ))}
                        </div>
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-2">
                            <h3 className="font-bold">Kategori Skill Matrix</h3>
                            {skillCategories.map((c) => (
                                <p key={c.id}>
                                    <span className="font-mono font-bold">{c.code}</span> · {c.name} ({c.skill_type})
                                </p>
                            ))}
                        </div>
                    </div>
                )}
            </main>

            {/* Skill Assessment Modal */}
            {asmModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitAssessment}
                        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Catat Asesmen Skill (L0–L4)</h3>
                        <EmployeePicker
                            value={asmEmpId}
                            selectedLabel={asmEmpLabel}
                            onChange={(id, lbl) => {
                                setAsmEmpId(id);
                                setAsmEmpLabel(lbl);
                            }}
                        />
                        <div className="grid grid-cols-2 gap-3">
                            <select
                                value={asmCatId}
                                onChange={(e) => setAsmCatId(e.target.value)}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            >
                                {skillCategories.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                            <select
                                value={asmLevel}
                                onChange={(e) => setAsmLevel(e.target.value)}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                            >
                                <option value="0">L0 (0%)</option>
                                <option value="1">L1 (25%)</option>
                                <option value="2">L2 (50%)</option>
                                <option value="3">L3 (75%)</option>
                                <option value="4">L4 (100%)</option>
                            </select>
                        </div>
                        <input
                            type="date"
                            required
                            value={asmDate}
                            onChange={(e) => setAsmDate(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                        <textarea
                            rows={2}
                            value={asmNotes}
                            onChange={(e) => setAsmNotes(e.target.value)}
                            placeholder="Catatan observasi uji skill (wajib jika tanpa file)..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                        {canVerify && (
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={asmAutoVerify}
                                    onChange={(e) => setAsmAutoVerify(e.target.checked)}
                                />
                                Verifikasi Langsung (Masuk Skor IE)
                            </label>
                        )}
                        <input
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            onChange={(e) => setAsmEvidence(e.target.files?.[0] ?? null)}
                        />
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setAsmModal(false)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Simpan Asesmen
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Verify Skill Modal */}
            {verifyTarget && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitVerify}
                        className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">
                            Verifikasi Asesmen #{verifyTarget.id} ({verifyTarget.employee_name})
                        </h3>
                        <select
                            value={verDecision}
                            onChange={(e) => setVerDecision(e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        >
                            <option value="verified">Terverifikasi (Update Skill Matrix)</option>
                            <option value="rejected">Ditolak</option>
                        </select>
                        <textarea
                            rows={2}
                            required
                            minLength={5}
                            value={verNotes}
                            onChange={(e) => setVerNotes(e.target.value)}
                            placeholder="Catatan verifikasi..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5"
                        />
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setVerifyTarget(null)}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 cursor-pointer"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                className="rounded-lg bg-indigo-600 px-4 py-1.5 font-semibold text-white cursor-pointer"
                            >
                                Konfirmasi
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {/* Publish SMV Modal */}
            {smvModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={submitSmv}
                        className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl space-y-3 text-xs"
                    >
                        <h3 className="text-sm font-bold text-slate-900">Publikasikan Standar SMV</h3>
                        <select
                            value={smvForm.operation_id}
                            onChange={(e) => setSmvForm({ ...smvForm, operation_id: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                        >
                            {operations.map((op) => (
                                <option key={op.id} value={op.id}>
                                    {op.operation_code} — {op.operation_name}
                                </option>
                            ))}
                        </select>
                        <div className="grid grid-cols-2 gap-3">
                            <input
                                type="text"
                                required
                                placeholder="Style Code"
                                value={smvForm.style_code}
                                onChange={(e) => setSmvForm({ ...smvForm, style_code: e.target.value })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                            <input
                                type="number"
                                step="0.0001"
                                required
                                value={smvForm.smv_minutes}
                                onChange={(e) => setSmvForm({ ...smvForm, smv_minutes: e.target.value })}
                                className="rounded-lg border border-slate-300 px-3 py-1.5 font-mono"
                            />
                        </div>
                        <input
                            type="date"
                            required
                            value={smvForm.effective_date}
                            onChange={(e) => setSmvForm({ ...smvForm, effective_date: e.target.value })}
                            className="w-full rounded-lg border border-slate-300 px-2.5 py-1.5"
                        />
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
                                Publikasikan
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </div>
    );
}
